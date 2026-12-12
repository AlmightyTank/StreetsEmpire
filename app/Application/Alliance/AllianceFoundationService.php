<?php
declare(strict_types=1);
namespace App\Application\Alliance;

use App\Application\Competition\EncounterEligibility;
use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Alliance\AlliancePolicy as Policy;
use App\Domain\Alliance\AdministrationPolicy as Administration;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Closed disposable-test fixture writer and private roster reader. No gameplay command. */
final class AllianceFoundationService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function appendFixture(int $round,?int $alliance,string $kind,?int $expectedAlliance,int $expectedRound,int $expectedEmpire,string $request): ?array
    {
        $this->rules->requireTestDatabase();
        $next=Policy::nextRevision($kind,$alliance,$expectedAlliance);
        if ($round<=0 || min($expectedRound,$expectedEmpire)<0 || $next===null || $kind==='fixture_remove' || !Policy::validRequest($request) || preg_match('/\A(?:invite-accept-(?:event-)?|admin-removal-event-)[0-9]+\z/D',$request)===1) { return null; }
        return DB::transaction(function () use ($round,$alliance,$kind,$expectedAlliance,$expectedRound,$expectedEmpire,$request,$next): ?array {
            $context=$this->context($round);
            if (!$context) { return null; }
            [$r,$actor]=$context;$id=(int)$actor->id;
            if ((int)$r->revision!==$expectedRound || (int)$actor->revision!==$expectedEmpire
                || !RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
            $before=$this->verifiedRound($r);
            if (DB::table('synthetic_alliance_events')->where('round_id',$round)->where('request_id',$request)->exists()) { return null; }
            $membership=$before['active_memberships'][$id]??null;
            $state=$alliance===null?null:($before['alliances'][$alliance]??null);
            if ($kind==='fixture_create') {
                if ($membership!==null) { return null; }
            } else {
                if ($state===null || $state['revision']!==$expectedAlliance) { return null; }
                if ($kind==='fixture_join' && ($membership!==null || count($state['members'])>=Policy::CAP)) { return null; }
                if ($kind==='fixture_leave' && !Administration::allows('leave',Administration::role($id,$state['founder_empire_id'],$membership===$alliance))) { return null; }
            }
            $event=(int)DB::table('synthetic_alliance_events')->insertGetId([
                'round_id'=>$round,'alliance_id'=>$alliance,'revision'=>$next,'round_revision'=>$expectedRound,
                'empire_id'=>$id,'empire_revision'=>$expectedEmpire,'request_id'=>$request,'kind'=>$kind,
            ]);
            $alliance??=$event;
            $after=$this->verifiedRound($r);
            if (($after['alliances'][$alliance]['revision']??null)!==$next
                || ($kind==='fixture_leave' ? isset($after['active_memberships'][$id]) : ($after['active_memberships'][$id]??null)!==$alliance)) {
                throw new \DomainException('Alliance persistence mismatch.');
            }
            return ['event_id'=>$event,'round_id'=>$round,'alliance_id'=>$alliance,'revision'=>$next,'kind'=>$kind,'gameplay_allowed'=>false];
        },1);
    }

    public function view(int $round,int $alliance): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$alliance)<=0) { return null; }
        return DB::transaction(function () use ($round,$alliance): ?array {
            $context=$this->context($round);
            if (!$context) { return null; }
            [$r,$viewer]=$context;$id=(int)$viewer->id;
            if (!DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('alliance_id',$alliance)->where('empire_id',$id)->exists()) { return null; }
            $state=$this->verifiedRound($r);
            return isset($state['alliances'][$alliance]) && \App\Domain\Alliance\VisibilityPolicy::allows('roster',Administration::role($id,$state['alliances'][$alliance]['founder_empire_id'],($state['active_memberships'][$id]??null)===$alliance)) ? $state['alliances'][$alliance] : null;
        },1);
    }

    private function context(int $round): ?array
    {
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !in_array($r->state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true)) { return null; }
        $account=$this->auth->currentAccount();
        if (!$account) { return null; }
        $empire=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
        if (!$empire) { return null; }
        LedgerReader::verify($r,$empire);
        return [$r,$empire];
    }

    private function verifiedRound(object $r): array
    {
        $round=(int)$r->id;$now=EncounterEligibility::clock();$events=[];$joins=[];
        $rows=DB::table('synthetic_alliance_events as a')->join('empire_events as e',function ($join): void {
            $join->on('e.round_id','=','a.round_id')->on('e.empire_id','=','a.empire_id')->on('e.revision','=','a.empire_revision');
        })->where('a.round_id',$round)->orderBy('a.round_sequence')->get(['a.*','e.occurred_epoch as participant_epoch']);
        // FK requires every referenced empire revision; compare counts too, to fail closed on broken data.
        if ($rows->count()!==DB::table('synthetic_alliance_events')->where('round_id',$round)->count()) { throw new \DomainException('Alliance event reference missing.'); }
        foreach ($rows as $row) {
            $e=(array)$row;
            foreach (['id','round_id','alliance_id','revision','round_sequence','round_revision','empire_id','empire_revision','occurred_epoch'] as $key) { $e[$key]=(int)$e[$key]; }
            if ($e['round_revision']>(int)$r->revision || $e['occurred_epoch']>$now || (int)$row->participant_epoch>$e['occurred_epoch']) { throw new \DomainException('Alliance event chronology mismatch.'); }
            if (in_array($e['kind'],['fixture_leave','fixture_remove'],true)) { unset($joins[$e['empire_id']]); }
            else { $joins[$e['empire_id']]=[$e['alliance_id'],$e['id']]; }
            $events[]=$e;
        }
        $state=Policy::reconcileRound($round,$events,(int)$r->starts,(int)$r->ends);
        $actual=[];
        foreach (DB::table('synthetic_alliance_memberships')->where('round_id',$round)->orderBy('empire_id')->get() as $m) {
            $actual[(int)$m->empire_id]=[(int)$m->alliance_id,(int)$m->joined_event_id];
        }
        ksort($joins,SORT_REGULAR);
        if ($actual!==$joins) { throw new \DomainException('Alliance membership projection mismatch.'); }
        return $state;
    }
}
