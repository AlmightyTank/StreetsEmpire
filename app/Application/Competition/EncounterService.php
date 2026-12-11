<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Empire\LedgerReader;
use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\EncounterPolicy;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Store\SaleFixture;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Internal non-settling fixture. The actor is obtained exclusively from authentication. */
final class EncounterService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function record(int $round,int $target,int $actorRevision,int $targetRevision,string $request,string $category,int $competitionId,string $hash): ?array
    {
        $this->rules->requireTestDatabase();
        if (min($round,$target,$competitionId)<=0 || min($actorRevision,$targetRevision)<0
            || !RewardPolicy::validRequest($request) || !isset(EncounterPolicy::CATEGORIES[$category]) || !hash_equals(EncounterFixture::hash(),$hash)) { return null; }
        try {
            return DB::transaction(function () use ($round,$target,$actorRevision,$targetRevision,$request,$category,$competitionId,$hash): ?array {
                // Exclusive round fence serializes preflights with same-round economy changes.
                $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
                if (!$r || !$this->validRound($r) || !hash_equals($this->rules->verifiedEncounter($competitionId),$hash)) { return null; }
                $account=$this->auth->currentAccount();
                if (!$account) { return null; }
                $a=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
                if (!$a) { return null; }
                $prior=DB::table('synthetic_encounters')->where('round_id',$round)->where('actor_empire_id',$a->id)->where('request_id',$request)->first();
                if ($prior) {
                    $record=self::receipt($prior);
                    return EncounterPolicy::replayMatches($record,$target,$category,$actorRevision,$targetRevision,$hash) ? $record : null;
                }
                $b=DB::table('empires')->where('round_id',$round)->where('id',$target)->first();
                if (!$b || (int)$b->id===(int)$a->id) { return null; }
                // NOWAIT prevents opposite account-lock order across different rounds.
                $opponent=DB::table('accounts')->where('id',$b->account_id)->lock('FOR SHARE NOWAIT')->first();
                if (!$opponent || $opponent->status!=='active') { return null; }
                $rows=DB::table('empires')->where('round_id',$round)->whereIn('id',[$a->id,$b->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $a=$rows->get($a->id);$b=$rows->get($b->id);
                if (!$a || !$b) { return null; }
                LedgerReader::verify($r,$a);LedgerReader::verify($r,$b);
                $vehicles=DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$a->id)->where('resource_id','RES-009')->value('quantity');
                if ($vehicles===null) { return null; }
                $now=self::clock();
                $latest=DB::table('empire_events')->where('round_id',$round)->whereIn('empire_id',[$a->id,$b->id])->max('occurred_epoch');
                if ($latest===null || $now<(int)$latest || !EncounterPolicy::eligible($round,$r->state,(int)$r->starts,(int)$r->ends,$now,self::participant($a,true),self::participant($b,true),$category,$request,$actorRevision,$targetRevision,(int)$vehicles)) { return null; }
                EncounterPolicy::remaining((int)$a->turns); // Reference only: no turn debit or reservation.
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
        $this->rules->requireTestDatabase();
        if (min($round,$id)<=0) { return null; }
        return DB::transaction(function () use ($round,$id): ?string {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || !$this->validRound($r)) { return null; }
            $account=$this->auth->currentAccount();
            if (!$account) { return null; }
            $a=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->first();
            if (!$a) { return null; }
            $q=DB::table('synthetic_encounters')->where('round_id',$round)->where('id',$id)->where('actor_empire_id',$a->id)->first();
            if (!$q || !hash_equals($q->competition_hash,$this->rules->verifiedEncounter((int)$q->competition_ruleset_id))) { return null; }
            $rows=DB::table('empires')->where('round_id',$round)->whereIn('id',[$q->actor_empire_id,$q->target_empire_id])->orderBy('id')->sharedLock()->get()->keyBy('id');
            $a=$rows->get($q->actor_empire_id);$b=$rows->get($q->target_empire_id);
            if (!$a || !$b) { return null; }
            return EncounterPolicy::lifecycle((int)$q->occurred_epoch,self::clock(),(int)$r->ends,$r->state,(int)$q->actor_revision,(int)$q->target_revision,(int)$a->revision,(int)$b->revision);
        },1);
    }

    private function validRound(object $r): bool
    {
        if ($r->ruleset_kind!=='synthetic' || !hash_equals(EncounterFixture::manifest()->economyHash,$r->manifest_hash)) { return false; }
        $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
        return $rule && $rule->revision===SaleFixture::REVISION && hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id));
    }
    private static function participant(object $e,bool $active): array
    {
        return ['round'=>(int)$e->round_id,'id'=>(int)$e->id,'account'=>(int)$e->account_id,'active'=>$active,'revision'=>(int)$e->revision,'turns'=>(int)$e->turns];
    }
    private static function clock(): int { return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n; }
    private static function receipt(object $row): array
    {
        $r=(array)$row;
        foreach (['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','competition_ruleset_id','occurred_epoch','turn_cost_reference','turns_charged'] as $key) { $r[$key]=(int)$r[$key]; }
        return $r;
    }
}
