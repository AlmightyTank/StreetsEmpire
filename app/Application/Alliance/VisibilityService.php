<?php
declare(strict_types=1);
namespace App\Application\Alliance;

use App\Application\Competition\EncounterEligibility;
use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Alliance\AdministrationPolicy;
use App\Domain\Alliance\AlliancePolicy;
use App\Domain\Alliance\VisibilityPolicy as Policy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Private closed-development fixtures; never public chat or combat authorization. */
final class VisibilityService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function append(int $round,int $alliance,string $action,int $roundRevision,int $allianceRevision,int $actorRevision,int $expectedStream,string $request,?int $target=null,?int $relationship=null,?string $body=null): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$alliance)<=0 || min($roundRevision,$allianceRevision,$actorRevision)<0 || $expectedStream< -1 || $expectedStream===PHP_INT_MAX
            || !AlliancePolicy::validRequest($request) || !in_array($action,['enemy_add','enemy_remove','message_send'],true)) { return null; }
        return DB::transaction(function () use ($round,$alliance,$action,$roundRevision,$allianceRevision,$actorRevision,$expectedStream,$request,$target,$relationship,$body): ?array {
            $ctx=$this->context($round,$alliance);if (!$ctx) { return null; }
            [$r,$actor,$state,$role]=$ctx;$id=(int)$actor->id;
            if (!Policy::allows($action,$role) || (int)$r->revision!==$roundRevision || $state['revision']!==$allianceRevision || (int)$actor->revision!==$actorRevision
                || !RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
            $tail=DB::table('synthetic_alliance_visibility_events')->where('round_id',$round)->where('alliance_id',$alliance)->max('stream_revision');
            if (($tail===null?-1:(int)$tail)!==$expectedStream || DB::table('synthetic_alliance_visibility_events')->where('round_id',$round)->where('request_id',$request)->exists()) { return null; }
            if ($action==='message_send') {
                if ($target!==null || $relationship!==null || $body===null || !Policy::message($body)) { return null; }
            } else {
                if ($target===null || $body!==null || !DB::table('empires')->where('round_id',$round)->where('id',$target)->exists()) { return null; }
                $active=DB::table('synthetic_alliance_enemy_list')->where('round_id',$round)->where('alliance_id',$alliance)->where('target_id',$target)->value('relationship_id');
                if (!Policy::relationship($action,$role,$id,$target,in_array($target,$state['members'],true),$active===null?null:(int)$active,$relationship)) { return null; }
            }
            $event=(int)DB::table('synthetic_alliance_visibility_events')->insertGetId([
                'round_id'=>$round,'alliance_id'=>$alliance,'actor_id'=>$id,'target_id'=>$target,'relationship_id'=>$relationship,
                'relationship_revision'=>$action==='message_send'?null:($action==='enemy_add'?0:1),'stream_revision'=>$expectedStream+1,
                'round_revision'=>$roundRevision,'alliance_revision'=>$allianceRevision,'actor_revision'=>$actorRevision,'request_id'=>$request,'action'=>$action,'body'=>$body,
            ]);
            if ($action==='message_send') { return ['id'=>$event,'stream_revision'=>$expectedStream+1,'gameplay_allowed'=>false]; }
            return $this->relationshipState($r,$alliance,$relationship??$event)+['id'=>$event,'stream_revision'=>$expectedStream+1];
        },1);
    }

    public function page(int $round,int $alliance,string $kind,int $after=0,int $limit=25): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$alliance)<=0 || !Policy::page($after,$limit) || !in_array($kind,['enemy_list','enemy_history','messages','notifications'],true)) { return null; }
        return DB::transaction(function () use ($round,$alliance,$kind,$after,$limit): ?array {
            $ctx=$this->context($round,$alliance);if (!$ctx) { return null; }
            [$r,$actor,$state,$role,$joined]=$ctx;
            if (!Policy::allows($kind,$role)) { return null; }
            if ($kind==='notifications') {
                $q=DB::table('synthetic_alliance_membership_notifications')->where('round_id',$round)->where('alliance_id',$alliance)
                    ->where('alliance_revision','>=',$joined)->where('id','>',$after)->orderBy('id');
            } else {
                $q=DB::table('synthetic_alliance_visibility_events as e')->where('e.round_id',$round)->where('e.alliance_id',$alliance)->where('e.id','>',$after)->orderBy('e.id')->select('e.*');
                if ($kind==='messages') { $q->where('e.action','message_send')->where('e.alliance_revision','>=',$joined); }
                else {
                    $q->where('e.action','enemy_add');
                    if ($kind==='enemy_list') { $q->whereExists(fn($s)=>$s->selectRaw('1')->from('synthetic_alliance_enemy_list as a')->whereColumn('a.round_id','e.round_id')->whereColumn('a.relationship_id','e.id')); }
                }
            }
            $rows=$q->limit($limit+1)->get()->all();$more=count($rows)>$limit;if ($more) { array_pop($rows); }
            $items=[];
            foreach ($rows as $row) {
                if ($kind==='enemy_list' || $kind==='enemy_history') { $item=$this->relationshipState($r,$alliance,(int)$row->id); }
                elseif ($kind==='messages') {
                    if (!Policy::visibleSince((int)$row->alliance_revision,$joined,$role) || !Policy::message($row->body)) { throw new \DomainException('Invalid message projection'); }
                    $this->verifyEvent($r,$row);
                    $item=['id'=>(int)$row->id,'actor_id'=>(int)$row->actor_id,'body'=>$row->body,'occurred_epoch'=>(int)$row->occurred_epoch];
                } else {
                    if (!Policy::visibleSince((int)$row->alliance_revision,$joined,$role)) { throw new \DomainException('Invalid notification scope'); }
                    $item=['id'=>(int)$row->id,'empire_id'=>(int)$row->empire_id,'kind'=>$row->kind,'alliance_revision'=>(int)$row->alliance_revision,'occurred_epoch'=>(int)$row->occurred_epoch];
                }
                $items[]=$item;
            }
            return ['items'=>$items,'next_after'=>$more?(int)end($rows)->id:null,'gameplay_allowed'=>false];
        },1);
    }

    private function context(int $round,int $alliance): ?array
    {
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !in_array($r->state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true)) { return null; }
        $account=$this->auth->currentAccount();if (!$account) { return null; }
        $actor=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
        if (!$actor) { return null; }
        LedgerReader::verify($r,$actor);
        $state=(new AllianceFoundationService($this->rules,$this->auth))->view($round,$alliance);
        if (!$state) { return null; }
        $role=AdministrationPolicy::role((int)$actor->id,$state['founder_empire_id'],in_array((int)$actor->id,$state['members'],true));
        if (!Policy::allows('roster',$role)) { return null; }
        $membership=DB::table('synthetic_alliance_memberships')->where('round_id',$round)->where('alliance_id',$alliance)->where('empire_id',$actor->id)->first();
        $join=$membership?DB::table('synthetic_alliance_events')->where('round_id',$round)->where('id',$membership->joined_event_id)->first():null;
        if (!$join || (int)$join->alliance_id!==$alliance || (int)$join->empire_id!==(int)$actor->id || !in_array($join->kind,['fixture_join','fixture_create'],true)) { throw new \DomainException('Visibility join reference missing'); }
        return [$r,$actor,$state,$role,(int)$join->revision];
    }

    private function verifyEvent(object $r,object $e): void
    {
        $round=(int)$r->id;$epoch=(int)$e->occurred_epoch;$now=EncounterEligibility::clock();
        $participant=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$e->actor_id)->where('revision',$e->actor_revision)->value('occurred_epoch');
        $last=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('alliance_id',$e->alliance_id)->where('empire_id',$e->actor_id)->where('revision','<=',$e->alliance_revision)->orderByDesc('revision')->first();
        $rev=DB::table('synthetic_alliance_events')->where('round_id',$round)->where('alliance_id',$e->alliance_id)->where('revision',$e->alliance_revision)->first();
        if (!$last || !$rev || (int)$last->id!==(int)$e->actor_joined_event_id || !in_array($last->kind,['fixture_create','fixture_join'],true)
            || (int)$rev->occurred_epoch>$epoch || $participant===null || (int)$participant>$epoch || (int)$e->round_revision>(int)$r->revision
            || $epoch<(int)$r->starts || $epoch>=(int)$r->ends || $epoch>$now
            || ($e->action!=='message_send' && $last->kind!=='fixture_create')) { throw new \DomainException('Visibility historical authorization mismatch'); }
    }

    private function relationshipState(object $r,int $alliance,int $relationship): array
    {
        $events=[];$round=(int)$r->id;
        foreach (DB::table('synthetic_alliance_visibility_events')->where('round_id',$round)->where('alliance_id',$alliance)->where('relationship_id',$relationship)->orderBy('relationship_revision')->get() as $row) {
            $this->verifyEvent($r,$row);$e=(array)$row;
            foreach (['id','round_id','alliance_id','actor_id','target_id','relationship_id','relationship_revision','stream_revision','round_revision','alliance_revision','actor_revision','occurred_epoch'] as $k) { $e[$k]=(int)$e[$k]; }
            $events[]=$e;
        }
        return Policy::replay($round,$alliance,$events,(int)$r->starts,(int)$r->ends);
    }
}
