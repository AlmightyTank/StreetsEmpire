<?php
declare(strict_types=1);
namespace App\Application\Alliance;

use App\Application\Competition\EncounterEligibility;
use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Alliance\LifecyclePolicy;
use App\Domain\Alliance\VisibilityPolicy;
use Illuminate\Support\Facades\DB;

/** Read-only personal history. Full internal replay never leaves this service. */
final class LifecycleService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function page(int $round,int $after=0,int $limit=25): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || !VisibilityPolicy::page($after,$limit)) { return null; }
        return DB::transaction(function () use ($round,$after,$limit): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
            if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !in_array($r->state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true)) { return null; }
            $account=$this->auth->currentAccount();if (!$account) { return null; }
            $actor=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
            if (!$actor) { return null; }
            LedgerReader::verify($r,$actor);
            $now=EncounterEligibility::clock();
            $events=$this->rows('synthetic_alliance_events',$round,'round_sequence');
            $inv=$this->rows('synthetic_invitation_events',$round,'id');
            $admin=$this->rows('synthetic_administration_events',$round,'id');
            $vis=$this->rows('synthetic_alliance_visibility_events',$round,'id');
            foreach ([$events,$inv,$admin,$vis] as $group) foreach ($group as $e) {
                if ($e['round_revision']>(int)$r->revision || $e['occurred_epoch']>$now) { throw new \DomainException('Future alliance history'); }
                $pairs=isset($e['empire_id'])?[[$e['empire_id'],$e['empire_revision']]]:[[$e['actor_id'],$e['actor_revision']]];
                if (isset($e['peer_revision'])) { $pairs[]=[$e['actor_id']===$e['issuer_id']?$e['recipient_id']:$e['issuer_id'],$e['peer_revision']]; }
                if (isset($e['target_revision'])) { $pairs[]=[$e['target_id'],$e['target_revision']]; }
                foreach ($pairs as [$id,$rev]) {
                    $epoch=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$id)->where('revision',$rev)->value('occurred_epoch');
                    if ($epoch===null || (int)$epoch>$e['occurred_epoch']) { throw new \DomainException('Missing participant chronology'); }
                }
            }
            $state=LifecyclePolicy::reconcile($round,(int)$r->starts,(int)$r->ends,$events,$inv,$admin,$vis);
            $actual=[];foreach (DB::table('synthetic_alliance_memberships')->where('round_id',$round)->orderBy('empire_id')->get() as $m) {
                $i=$state['intervals'][(int)$m->joined_event_id]??null;
                if (!$i || $i['departure_event_id']!==null || $i['empire_id']!==(int)$m->empire_id || $i['alliance_id']!==(int)$m->alliance_id) { throw new \DomainException('Current membership mismatch'); }
                $actual[(int)$m->empire_id]=(int)$m->alliance_id;
            }
            if ($actual!==$state['active_memberships']) { throw new \DomainException('Membership projection mismatch'); }
            $pending=[];foreach (DB::table('synthetic_invitation_pending')->where('round_id',$round)->get() as $m) { $pending[$m->alliance_id.':'.$m->recipient_id]=(int)$m->invitation_id; }ksort($pending);
            $enemies=[];foreach (DB::table('synthetic_alliance_enemy_list')->where('round_id',$round)->get() as $m) { $enemies[$m->alliance_id.':'.$m->target_id]=(int)$m->relationship_id; }ksort($enemies);
            if ($pending!==$state['pending'] || $enemies!==$state['enemies']) { throw new \DomainException('Relationship or invitation projection mismatch'); }
            $intervals=$this->rows('synthetic_alliance_membership_intervals',$round,'interval_id');
            if ($intervals!==array_values($state['intervals'])) {
                // PostgreSQL column order is stable but compare named fields independently.
                if (count($intervals)!==count($state['intervals'])) { throw new \DomainException('Interval count mismatch'); }
                foreach ($intervals as $i) { $expected=$state['intervals'][$i['interval_id']]??null;if (!$expected || $i!=$expected) { throw new \DomainException('Interval projection mismatch'); } }
            }
            $notifications=$this->rows('synthetic_alliance_membership_notifications',$round,'id');
            $expected=[];foreach ($events as $e) { $expected[]=['id'=>$e['id'],'round_id'=>$round,'alliance_id'=>$e['alliance_id'],'empire_id'=>$e['empire_id'],'alliance_revision'=>$e['revision'],'occurred_epoch'=>$e['occurred_epoch'],'kind'=>$e['kind']]; }
            usort($expected,fn($a,$b)=>$a['id']<=>$b['id']);
            if ($notifications!=$expected) { throw new \DomainException('Notification projection mismatch'); }
            $page=LifecyclePolicy::personalPage($state['intervals'],(int)$actor->id,$after,$limit);
            return $page+['lifecycle'=>LifecyclePolicy::lifecycle($r->state,$now,(int)$r->starts,(int)$r->ends)];
        },1);
    }

    private function rows(string $table,int $round,string $order): array
    {
        $out=[];foreach (DB::table($table)->where('round_id',$round)->orderBy($order)->get() as $row) {
            $e=(array)$row;
            foreach ($e as $k=>$v) {
                if ($v!==null && (in_array($k,['id','round_sequence','revision','occurred_epoch'],true) || ($k!=='request_id' && preg_match('/_(id|revision|epoch)$/D',$k)===1))) { $e[$k]=(int)$v; }
            }
            $out[]=$e;
        }
        return $out;
    }
}
