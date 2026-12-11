<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\OpponentPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Internal candidate discovery and non-settling, revision-bound preview. */
final class OpponentDiscoveryService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function page(int $round,int $actorRevision,int $competitionId,string $hash,int $after=0,int $limit=25): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $actorRevision<0 || !OpponentPolicy::validPage($after,$limit)) { return null; }
        return DB::transaction(function () use ($round,$actorRevision,$competitionId,$hash,$after,$limit): ?array {
            $context=$this->context($round,$competitionId,$hash);
            if (!$context) { return null; }
            [$r,$a]=$context;
            if ((int)$a->revision!==$actorRevision) { return null; }
            // Explicit allowlist; no account details, private balances, ranking or stock.
            $rows=DB::table('empires as e')->join('accounts as a','a.id','=','e.account_id')
                ->where('e.round_id',$round)->where('e.id','<>',$a->id)->where('e.account_id','<>',$a->account_id)
                ->where('a.status','active')->where('e.id','>',$after)->orderBy('e.id')->limit($limit+1)
                ->get(['e.id','e.revision'])->map(fn($row)=>['id'=>(int)$row->id,'revision'=>(int)$row->revision])->all();
            if (!RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
            return ['round_id'=>$round,'actor_empire_id'=>(int)$a->id,'actor_revision'=>$actorRevision,'competition_hash'=>$hash]+OpponentPolicy::page($rows,$after,$limit);
        },1);
    }

    public function check(int $round,int $target,int $actorRevision,int $targetRevision,string $request,string $category,int $competitionId,string $hash): ?array
    {
        $this->rules->requireTestDatabase();
        if (!EncounterEligibility::validRequest($round,$target,$actorRevision,$targetRevision,$request,$category,$competitionId,$hash)) { return null; }
        try {
            return DB::transaction(function () use ($round,$target,$actorRevision,$targetRevision,$request,$category,$competitionId,$hash): ?array {
                $context=$this->context($round,$competitionId,$hash);
                if (!$context) { return null; }
                [$r,$a]=$context;
                if (EncounterEligibility::prior($round,(int)$a->id,$request)) { return null; }
                $prepared=EncounterEligibility::prepare($r,$a,$target,$actorRevision,$targetRevision,$request,$category);
                if (!$prepared) { return null; }
                [$a,$b,$now]=$prepared;
                return ['round_id'=>$round,'actor_empire_id'=>(int)$a->id,'target_empire_id'=>(int)$b->id,
                    'actor_revision'=>$actorRevision,'target_revision'=>$targetRevision,'category'=>$category,'competition_hash'=>$hash,
                    'request_id'=>$request,'checked_epoch'=>$now,'synthetic_preflight'=>true,'settlement_allowed'=>false];
            },1);
        } catch (QueryException $e) {
            if ((string)$e->getCode()==='55P03') { return null; }
            throw $e;
        }
    }

    private function context(int $round,int $competitionId,string $hash): ?array
    {
        // Same round/account lock ordering as encounter recording. Bounded test-only read.
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r || !EncounterEligibility::validRound($this->rules,$r) || !EncounterEligibility::validCompetition($this->rules,$competitionId,$hash)) { return null; }
        $account=$this->auth->currentAccount();
        if (!$account || !RoundPolicy::actionWindow($r->state,EncounterEligibility::clock(),(int)$r->starts,(int)$r->ends)) { return null; }
        // Reservation is enforced by the empire's existing composite foreign key.
        $a=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
        return $a?[$r,$a]:null;
    }
}
