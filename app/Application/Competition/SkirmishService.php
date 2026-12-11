<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\SkirmishFixture;
use App\Domain\Competition\SkirmishPolicy;
use App\Domain\Competition\ParticipationPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Closed-development settlement of a single immutable preflight, with no combat effects. */
final class SkirmishService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function settle(int $round,int $encounter,int $actorRevision,int $targetRevision,int $resolutionId,string $hash): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$encounter,$resolutionId)<=0 || min($actorRevision,$targetRevision)<0 || !hash_equals(SkirmishFixture::hash(),$hash)) { return null; }
        try { if (!hash_equals($this->rules->verifiedSkirmish($resolutionId),$hash)) { return null; } }
        catch (\LogicException) { return null; }
        try {
            return DB::transaction(function () use ($round,$encounter,$actorRevision,$targetRevision,$resolutionId,$hash): ?array {
                $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
                if (!$r || !EncounterEligibility::validRound($this->rules,$r)) { return null; }
                $account=$this->auth->currentAccount();
                if (!$account) { return null; }
                $a=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
                if (!$a) { return null; }
                $enc=DB::table('synthetic_encounters')->where('round_id',$round)->where('actor_empire_id',$a->id)->where('id',$encounter)->first();
                if (!$enc || $enc->category!=='PVP-001' || $enc->economy_hash!==$r->manifest_hash
                    || !EncounterEligibility::validCompetition($this->rules,(int)$enc->competition_ruleset_id,$enc->competition_hash)
                    || (int)$enc->actor_revision!==$actorRevision || (int)$enc->target_revision!==$targetRevision) { return null; }
                LedgerReader::verify($r,$a);
                $scope=fn()=>DB::table('empire_skirmish_receipts')->where('round_id',$round)->where('empire_id',$a->id)->where('encounter_id',$encounter);
                $prior=$scope()->first();
                if ($prior) {
                    return (int)$prior->requested_revision===$actorRevision && (int)$prior->target_revision===$targetRevision
                        && (int)$prior->resolution_ruleset_id===$resolutionId && $prior->resolution_hash===$hash ? self::receipt($prior) : null;
                }
                $prepared=EncounterEligibility::prepare($r,$a,(int)$enc->target_empire_id,$actorRevision,$targetRevision,$enc->request_id,$enc->category);
                if (!$prepared) { return null; }
                [$a,$b,$now]=$prepared;
                $vehicles=DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$a->id)->where('resource_id','RES-009')->value('quantity');
                if ($vehicles===null) { return null; }
                $record=(array)$enc;
                foreach (['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','occurred_epoch','turn_cost_reference','turns_charged'] as $k) { $record[$k]=(int)$record[$k]; }
                try { $out=SkirmishPolicy::settle((int)$a->turns,(int)$vehicles,$actorRevision,$targetRevision,$record,$now,$hash); }
                catch (\DomainException) { return null; }
                $stock=fn($participant)=>DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$participant->id)
                    ->orderBy('resource_id')->pluck('quantity','resource_id')->map(fn($v)=>(int)$v)->all();
                $participation=ParticipationPolicy::snapshot($record,$stock($a),$stock($b));
                $event=DB::table('empire_events')->insertGetId([
                    'round_id'=>$round,'empire_id'=>$a->id,'revision'=>$out['result_revision'],'kind'=>'skirmish_test','occurred_epoch'=>$now,
                    'boundary_before'=>$a->turn_boundary,'boundary_after'=>$a->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
                ]);
                DB::table('empire_skirmish_receipts')->insert($out+['round_id'=>$round,'empire_id'=>$a->id,'event_id'=>$event,'resolution_ruleset_id'=>$resolutionId,
                    'participation_version'=>ParticipationPolicy::VERSION,'participation_payload'=>json_encode($participation,JSON_THROW_ON_ERROR)]);
                DB::table('empire_asset_deltas')->insert(['round_id'=>$round,'empire_id'=>$a->id,'event_id'=>$event,'asset_id'=>'RES-002','before_amount'=>$out['turn_before'],'after_amount'=>$out['turn_after'],'delta'=>-2]);
                if (DB::table('empires')->where('round_id',$round)->where('id',$a->id)->where('revision',$actorRevision)
                    ->update(['turns'=>$out['turn_after'],'revision'=>$out['result_revision']])!==1) { throw new \LogicException('Stale skirmish revision.'); }
                LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$a->id)->first());
                LedgerReader::verify($r,$b);
                return self::receipt($scope()->first());
            },1);
        } catch (QueryException $e) {
            if ((string)$e->getCode()==='55P03') { return null; }
            throw $e;
        }
    }

    private static function receipt(object $row): array
    {
        $q=(array)$row;
        // The actor-facing receipt must not disclose target inventory.
        unset($q['participation_payload']);
        foreach (['round_id','empire_id','event_id','encounter_id','target_empire_id','target_revision','requested_revision','result_revision','occurred_epoch','resolution_ruleset_id','turn_cost','turn_before','turn_after','participation_version'] as $k) { $q[$k]=(int)$q[$k]; }
        return $q;
    }
}
