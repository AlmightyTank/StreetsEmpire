<?php
declare(strict_types=1);
namespace App\Application\Alliance;

use App\Application\Competition\EncounterEligibility;
use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Alliance\AdministrationPolicy as Policy;
use App\Domain\Alliance\AlliancePolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Authenticated synthetic administration only. */
final class AdministrationService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function remove(int $round,int $alliance,int $target,int $roundRevision,int $allianceRevision,int $actorRevision,int $targetRevision,string $request): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$alliance,$target)<=0 || min($roundRevision,$allianceRevision,$actorRevision,$targetRevision)<0 || !AlliancePolicy::validRequest($request)) { return null; }
        return DB::transaction(function () use ($round,$alliance,$target,$roundRevision,$allianceRevision,$actorRevision,$targetRevision,$request): ?array {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$id=(int)$actor->id;
            if ((int)$r->revision!==$roundRevision || (int)$actor->revision!==$actorRevision ||
                !RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
            $foundation=new AllianceFoundationService($this->rules,$this->auth);
            $state=$foundation->view($round,$alliance);
            if (!$state || $state['revision']!==$allianceRevision || !Policy::removalAllowed($id,$target,$state['founder_empire_id'],in_array($id,$state['members'],true),in_array($target,$state['members'],true),$allianceRevision)
                || DB::table('synthetic_administration_events')->where('round_id',$round)->where('request_id',$request)->exists()) { return null; }
            $peer=DB::table('empires')->where('round_id',$round)->where('id',$target)->first();
            if (!$peer || (int)$peer->revision!==$targetRevision || (int)$peer->account_id===(int)$actor->account_id) { return null; }
            $account=DB::table('accounts')->where('id',$peer->account_id)->lock('FOR SHARE NOWAIT')->first();
            if (!$account || $account->status!=='active') { return null; }
            LedgerReader::verify($r,$peer);
            $receipt=(int)DB::table('synthetic_administration_events')->insertGetId([
                'round_id'=>$round,'alliance_id'=>$alliance,'actor_id'=>$id,'target_id'=>$target,
                'round_revision'=>$roundRevision,'alliance_revision'=>$allianceRevision,'actor_revision'=>$actorRevision,'target_revision'=>$targetRevision,
                'request_id'=>$request,'action'=>'remove_member',
            ]);
            $result=$this->project($r,$id,$receipt);$after=$foundation->view($round,$alliance);
            if (!$result || !$after || $after['revision']!==$allianceRevision+1 || in_array($target,$after['members'],true)
                || DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('empire_id',$target)->exists()) { throw new \DomainException('Administration settlement mismatch'); }
            return $result;
        },1);
    }

    public function role(int $round,int $alliance): ?string
    {
        $this->rules->requireTestDatabase();
        if (min($round,$alliance)<=0) { return null; }
        return DB::transaction(function () use ($round,$alliance): ?string {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$state=(new AllianceFoundationService($this->rules,$this->auth))->view($round,$alliance);
            return $state?Policy::role((int)$actor->id,$state['founder_empire_id'],in_array((int)$actor->id,$state['members'],true)):null;
        },1);
    }

    public function view(int $round,int $receipt): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$receipt)<=0) { return null; }
        return DB::transaction(function () use ($round,$receipt): ?array {
            $ctx=$this->context($round);return $ctx?$this->project($ctx[0],(int)$ctx[1]->id,$receipt):null;
        },1);
    }

    public function page(int $round,int $after=0,int $limit=25): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $after<0 || $limit<1 || $limit>25) { return null; }
        return DB::transaction(function () use ($round,$after,$limit): ?array {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$id=(int)$actor->id;
            $ids=$this->scope($round,$id)->where('id','>',$after)->orderBy('id')->limit($limit+1)->pluck('id')->all();
            $more=count($ids)>$limit;if ($more) { array_pop($ids); }
            $items=[];foreach ($ids as $rid) { $item=$this->project($r,$id,(int)$rid);if (!$item) { throw new \DomainException('Administration history scope mismatch'); }$items[]=$item; }
            return ['items'=>$items,'next_after'=>$more?(int)end($ids):null,'gameplay_allowed'=>false];
        },1);
    }

    private function scope(int $round,int $viewer): \Illuminate\Database\Query\Builder
    {
        return DB::table('synthetic_administration_events')->where('round_id',$round)
            ->where(fn($q)=>$q->where('actor_id',$viewer)->orWhere('target_id',$viewer));
    }

    private function context(int $round): ?array
    {
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !in_array($r->state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true)) { return null; }
        $account=$this->auth->currentAccount();if (!$account) { return null; }
        $actor=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
        if (!$actor) { return null; }
        LedgerReader::verify($r,$actor);return [$r,$actor];
    }

    private function project(object $r,int $viewer,int $receipt): ?array
    {
        $round=(int)$r->id;$row=$this->scope($round,$viewer)->where('id',$receipt)->first();if (!$row) { return null; }
        $a=(array)$row;
        foreach (['id','round_id','alliance_id','actor_id','target_id','round_revision','alliance_revision','actor_revision','target_revision','joined_event_id','removal_event_id','occurred_epoch'] as $k) { $a[$k]=(int)$a[$k]; }
        $root=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('id',$a['alliance_id'])->where('kind','fixture_create')->first();
        $joined=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('id',$a['joined_event_id'])->first();
        $removed=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('id',$a['removal_event_id'])->first();
        $now=EncounterEligibility::clock();
        if (!$root || !$joined || !$removed || $a['round_revision']>(int)$r->revision || $a['occurred_epoch']>$now || (int)$removed->occurred_epoch>$now) { throw new \DomainException('Administration history references missing'); }
        foreach ([[$a['actor_id'],$a['actor_revision']],[$a['target_id'],$a['target_revision']]] as [$id,$rev]) {
            $epoch=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$id)->where('revision',$rev)->value('occurred_epoch');
            if ($epoch===null || (int)$epoch>$a['occurred_epoch']) { throw new \DomainException('Administration participant chronology mismatch'); }
        }
        // Verify that the referenced join was the current membership immediately before removal.
        $last=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('alliance_id',$a['alliance_id'])->where('empire_id',$a['target_id'])
            ->where('revision','<=',$a['alliance_revision'])->orderByDesc('revision')->first();
        if (!$last || (int)$last->id!==$a['joined_event_id']) { throw new \DomainException('Administration historical membership mismatch'); }
        $records=[];foreach ([$joined,$removed] as $m) {
            $v=(array)$m;foreach (['id','round_id','alliance_id','empire_id','revision','round_revision','empire_revision','occurred_epoch'] as $k) { $v[$k]=(int)$v[$k]; }$records[]=$v;
        }
        return Policy::project($round,$viewer,(int)$root->empire_id,$a,$records[0],$records[1],(int)$r->starts,(int)$r->ends);
    }
}
