<?php
declare(strict_types=1);
namespace App\Application\Alliance;

use App\Application\Competition\EncounterEligibility;
use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Alliance\AlliancePolicy;
use App\Domain\Alliance\AdministrationPolicy as Administration;
use App\Domain\Alliance\InvitationPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Closed synthetic fixture API. No HTTP route or historical admission command. */
final class InvitationService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function issue(int $round,int $alliance,int $recipient,int $roundRevision,int $allianceRevision,int $actorRevision,int $peerRevision,string $request): ?array
    {
        return $this->mutate($round,$alliance,$recipient,null,'issue',0,$roundRevision,$allianceRevision,$actorRevision,$peerRevision,$request);
    }

    public function resolve(int $round,int $invitation,string $action,int $invitationRevision,int $roundRevision,int $allianceRevision,int $actorRevision,int $peerRevision,string $request): ?array
    {
        if (!in_array($action,['accept','reject','cancel'],true)) { return null; }
        return $this->mutate($round,null,null,$invitation,$action,$invitationRevision,$roundRevision,$allianceRevision,$actorRevision,$peerRevision,$request);
    }

    private function mutate(int $round,?int $alliance,?int $recipient,?int $invitation,string $action,int $invitationRevision,int $roundRevision,int $allianceRevision,int $actorRevision,int $peerRevision,string $request): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || min($roundRevision,$allianceRevision,$actorRevision,$peerRevision)<0 || $invitationRevision!==0 || !AlliancePolicy::validRequest($request)
            || ($action==='issue'?min($alliance??0,$recipient??0)<=0:($invitation??0)<=0)) { return null; }
        return DB::transaction(function () use ($round,$alliance,$recipient,$invitation,$action,$roundRevision,$allianceRevision,$actorRevision,$peerRevision,$request): ?array {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$viewer=(int)$actor->id;$issuer=$viewer;
            if ((int)$r->revision!==$roundRevision || (int)$actor->revision!==$actorRevision ||
                !RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
            $prior=null;
            if ($action!=='issue') {
                $root=$this->root($round,$viewer,$invitation);
                if (!$root) { return null; }
                $prior=$this->project($r,$viewer,(int)$root->id);
                if ($prior===null || $prior['status']!=='issue') { return null; }
                $alliance=$prior['alliance_id'];$issuer=$prior['issuer_id'];$recipient=$prior['recipient_id'];
            }
            $state=DB::table('synthetic_alliances')->where('round_id',$round)->where('alliance_id',$alliance)->first();
            if (!$state || (int)$state->founder_empire_id!==$issuer || (int)$state->revision!==$allianceRevision) { return null; }
            $issuerMember=DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('alliance_id',$alliance)->where('empire_id',$issuer)->exists();
            $role=Administration::role($issuer,(int)$state->founder_empire_id,$issuerMember);
            if (!Administration::allows($action==='cancel'?'cancel_invitation':'issue_invitation',$role)) { return null; }
            $count=DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('alliance_id',$alliance)->count();
            $member=DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('empire_id',$recipient)->exists();
            if (!InvitationPolicy::allowed($action,$viewer,$issuer,$recipient,$prior['status']??null,$count,$member)
                || ($action==='accept' && $allianceRevision===PHP_INT_MAX)
                || DB::table('synthetic_invitation_events')->where('round_id',$round)->where('request_id',$request)->exists()) { return null; }
            if ($action==='issue' && DB::table('synthetic_invitation_pending')->where('round_id',$round)->where('alliance_id',$alliance)->where('recipient_id',$recipient)->exists()) { return null; }
            $peerId=$viewer===$issuer?$recipient:$issuer;
            $peer=DB::table('empires')->where('round_id',$round)->where('id',$peerId)->first();
            if (!$peer || (int)$peer->revision!==$peerRevision || (int)$peer->account_id===(int)$actor->account_id) { return null; }
            $account=DB::table('accounts')->where('id',$peer->account_id)->lock('FOR SHARE NOWAIT')->first();
            if (!$account || $account->status!=='active') { return null; }
            LedgerReader::verify($r,$peer);
            $id=(int)DB::table('synthetic_invitation_events')->insertGetId([
                'round_id'=>$round,'invitation_id'=>$invitation,'alliance_id'=>$alliance,'issuer_id'=>$issuer,'recipient_id'=>$recipient,
                'actor_id'=>$viewer,'revision'=>$action==='issue'?0:1,'round_revision'=>$roundRevision,'alliance_revision'=>$allianceRevision,
                'actor_revision'=>$actorRevision,'peer_revision'=>$peerRevision,'request_id'=>$request,'action'=>$action,
            ]);
            $result=$this->project($r,$viewer,$invitation??$id);
            if ($result===null || $result['status']!==$action) { throw new \DomainException('Invitation write mismatch'); }
            if ($action==='accept') {
                $joined=DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('empire_id',$recipient)->first();
                if (!$joined || (int)$joined->alliance_id!==$alliance || (int)$joined->joined_event_id!==$result['join_event_id']) { throw new \DomainException('Invitation settlement mismatch'); }
            }
            return $result;
        },1);
    }

    public function view(int $round,int $invitation): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$invitation)<=0) { return null; }
        return DB::transaction(function () use ($round,$invitation): ?array {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$viewer=(int)$actor->id;
            return $this->root($round,$viewer,$invitation)?$this->project($r,$viewer,$invitation):null;
        },1);
    }

    public function page(int $round,int $after=0,int $limit=25): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $after<0 || $limit<1 || $limit>25) { return null; }
        return DB::transaction(function () use ($round,$after,$limit): ?array {
            $ctx=$this->context($round);if (!$ctx) { return null; }
            [$r,$actor]=$ctx;$viewer=(int)$actor->id;
            $ids=DB::table('synthetic_invitation_events')->where('round_id',$round)->where('revision',0)
                ->where(fn($q)=>$q->where('issuer_id',$viewer)->orWhere('recipient_id',$viewer))
                ->where('id','>',$after)->orderBy('id')->limit($limit+1)->pluck('id')->all();
            $more=count($ids)>$limit;if ($more) { array_pop($ids); }
            $items=[];foreach ($ids as $id) { $item=$this->project($r,$viewer,(int)$id);if (!$item) { throw new \DomainException('Invitation scope mismatch'); }$items[]=$item; }
            return ['items'=>$items,'next_after'=>$more?(int)end($ids):null,'gameplay_allowed'=>false];
        },1);
    }

    private function root(int $round,int $viewer,int $invitation): ?object
    {
        return DB::table('synthetic_invitation_events')->where('round_id',$round)->where('id',$invitation)->where('revision',0)
            ->where(fn($q)=>$q->where('issuer_id',$viewer)->orWhere('recipient_id',$viewer))->first();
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

    private function project(object $r,int $viewer,int $invitation): ?array
    {
        $round=(int)$r->id;$events=[];$now=EncounterEligibility::clock();
        foreach (DB::table('synthetic_invitation_events')->where('round_id',$round)->where('invitation_id',$invitation)->orderBy('revision')->get() as $row) {
            $e=(array)$row;
            foreach (['id','round_id','invitation_id','alliance_id','issuer_id','recipient_id','actor_id','revision','round_revision','alliance_revision','actor_revision','peer_revision','occurred_epoch','join_event_id'] as $key) {
                if ($e[$key]!==null) { $e[$key]=(int)$e[$key]; }
            }
            $peer=$e['actor_id']===$e['issuer_id']?$e['recipient_id']:$e['issuer_id'];
            foreach ([[$e['actor_id'],$e['actor_revision']],[$peer,$e['peer_revision']]] as [$id,$rev]) {
                $epoch=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$id)->where('revision',$rev)->value('occurred_epoch');
                if ($epoch===null || (int)$epoch>$e['occurred_epoch']) { throw new \DomainException('Invitation participant history missing'); }
            }
            $prior=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('alliance_id',$e['alliance_id'])->where('revision',$e['alliance_revision'])->first();
            if (!$prior || (int)$prior->occurred_epoch>$e['occurred_epoch'] || $e['round_revision']>(int)$r->revision || $e['occurred_epoch']>$now) { throw new \DomainException('Invitation chronology mismatch'); }
            if ($e['action']==='accept') {
                $join=DB::table('synthetic_alliance_events')->where('id',$e['join_event_id'])->first();
                if (!$join || (int)$join->round_id!==$round || (int)$join->alliance_id!==$e['alliance_id'] || (int)$join->empire_id!==$e['recipient_id']
                    || $e['alliance_revision']===PHP_INT_MAX || (int)$join->revision!==$e['alliance_revision']+1
                    || (int)$join->empire_revision!==$e['actor_revision'] || (int)$join->round_revision!==$e['round_revision']
                    || (int)$join->occurred_epoch<$e['occurred_epoch'] || (int)$join->occurred_epoch>$now
                    || $join->kind!=='fixture_join' || !in_array($join->request_id,['invite-accept-'.$e['id'],'invite-accept-event-'.$e['id']],true)) { throw new \DomainException('Invitation join reference mismatch'); }
            }
            $events[]=$e;
        }
        $s=InvitationPolicy::view($round,$viewer,$events,(int)$r->starts,(int)$r->ends);
        if ($s===null) { return null; }
        $pending=DB::table('synthetic_invitation_pending')->where('round_id',$round)->where('invitation_id',$invitation)->first();
        if (($pending!==null)!==($s['status']==='issue') || ($pending && ((int)$pending->alliance_id!==$s['alliance_id'] || (int)$pending->recipient_id!==$s['recipient_id']))) { throw new \DomainException('Invitation pending projection mismatch'); }
        return $s;
    }
}
