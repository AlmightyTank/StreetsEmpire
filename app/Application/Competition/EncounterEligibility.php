<?php
declare(strict_types=1);
namespace App\Application\Competition;

use App\Application\Empire\LedgerReader;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\EncounterPolicy;
use App\Domain\Competition\OpponentPolicy;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Store\SaleFixture;
use Illuminate\Support\Facades\DB;

/** Internal shared validator. Caller holds exclusive round lock and authenticated actor account lock. */
final class EncounterEligibility
{
    public static function validRequest(int $round,int $target,int $actorRevision,int $targetRevision,string $request,string $category,int $competitionId,string $hash): bool
    {
        return min($round,$target,$competitionId)>0 && min($actorRevision,$targetRevision)>=0
            && RewardPolicy::validRequest($request) && isset(EncounterPolicy::CATEGORIES[$category]) && hash_equals(EncounterFixture::hash(),$hash);
    }

    public static function validRound(RulesetStore $rules,object $r): bool
    {
        if ($r->ruleset_kind!=='synthetic' || !hash_equals(EncounterFixture::manifest()->economyHash,$r->manifest_hash)) { return false; }
        $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
        return $rule && $rule->revision===SaleFixture::REVISION && hash_equals($r->manifest_hash,$rules->verifiedSynthetic((int)$r->ruleset_id));
    }

    public static function validCompetition(RulesetStore $rules,int $id,string $hash): bool
    {
        if ($id<=0 || !hash_equals(EncounterFixture::hash(),$hash)) { return false; }
        try { return hash_equals($rules->verifiedEncounter($id),$hash); }
        catch (\LogicException) { return false; }
    }

    public static function prior(int $round,int $actor,string $request): ?object
    {
        return DB::table('synthetic_encounters')->where('round_id',$round)->where('actor_empire_id',$actor)->where('request_id',$request)->first();
    }

    public static function prepare(object $r,object $a,int $target,int $actorRevision,int $targetRevision,string $request,string $category): ?array
    {
        if (DB::transactionLevel()<1 || (int)$a->round_id!==(int)$r->id) { throw new \LogicException('Encounter scope or transaction mismatch.'); }
        $round=(int)$r->id;
        $b=DB::table('empires')->where('round_id',$round)->where('id',$target)->first();
        if (!$b || (int)$b->id===(int)$a->id) { return null; }
        // NOWAIT avoids opposing account-lock order across rounds.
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
        if (!OpponentPolicy::preflight($round,$r->state,(int)$r->starts,(int)$r->ends,$now,$latest===null?null:(int)$latest,self::participant($a),self::participant($b),$category,$request,$actorRevision,$targetRevision,(int)$vehicles)) { return null; }
        EncounterPolicy::remaining((int)$a->turns);
        return [$a,$b,$now];
    }

    private static function participant(object $e): array
    {
        return ['round'=>(int)$e->round_id,'id'=>(int)$e->id,'account'=>(int)$e->account_id,'active'=>true,'revision'=>(int)$e->revision,'turns'=>(int)$e->turns];
    }

    public static function clock(): int { return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n; }
}
