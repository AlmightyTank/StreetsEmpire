<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Internal non-settling fixture. The actor is obtained exclusively from authentication. */
final class EncounterService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function record(int $round,int $target,int $actorRevision,int $targetRevision,string $request,string $category,int $competitionId,string $hash): ?array
    {
        $this->rules->requireTestDatabase();
        if (!EncounterEligibility::validRequest($round,$target,$actorRevision,$targetRevision,$request,$category,$competitionId,$hash)) { return null; }
        try {
            return DB::transaction(function () use ($round,$target,$actorRevision,$targetRevision,$request,$category,$competitionId,$hash): ?array {
                // Exclusive round fence serializes preflights with same-round economy changes.
                $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
                if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !EncounterEligibility::validCompetition($this->rules,$competitionId,$hash)) { return null; }
                $account=$this->auth->currentAccount();
                if (!$account) { return null; }
                $a=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
                if (!$a) { return null; }
                $prior=EncounterEligibility::prior($round,(int)$a->id,$request);
                if ($prior) {
                    $record=self::receipt($prior);
                    return EncounterPolicy::replayMatches($record,$target,$category,$actorRevision,$targetRevision,$hash) ? $record : null;
                }
                $prepared=EncounterEligibility::prepare($r,$a,$target,$actorRevision,$targetRevision,$request,$category);
                if (!$prepared) { return null; }
                [$a,$b,$now]=$prepared;
                $id=DB::table('synthetic_encounters')->insertGetId([
                    'round_id'=>$round,'actor_empire_id'=>$a->id,'target_empire_id'=>$b->id,'request_id'=>$request,
                    'actor_revision'=>$actorRevision,'target_revision'=>$targetRevision,'competition_ruleset_id'=>$competitionId,
                    'competition_hash'=>$hash,'economy_hash'=>$r->manifest_hash,'category'=>$category,
                    'occurred_epoch'=>$now,'turn_cost_reference'=>EncounterPolicy::COST,'turns_charged'=>0,
                    'record_status'=>'UNSETTLED',
                ]);
                return self::receipt(DB::table('synthetic_encounters')->where('id',$id)->first());
            },1);
        } catch (QueryException $e) {
            if ((string)$e->getCode()==='55P03') { return null; }
            throw $e;
        }
    }

    /** Derived state, not a mutable record or permission to settle. Actor-only. */
    public function status(int $round,int $id): ?string
    {
        return (new EncounterHistoryService($this->rules,$this->auth))->outgoingStatus($round,$id);
    }

    private static function receipt(object $row): array
    {
        $r=(array)$row;
        foreach (['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','competition_ruleset_id','occurred_epoch','turn_cost_reference','turns_charged'] as $key) { $r[$key]=(int)$r[$key]; }
        return $r;
    }
}
