<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\RewardFixture;
use App\Domain\Empire\ScoutFixture;
use App\Domain\Empire\IncomeFixture;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Rounds\RoundPolicy as P;
use Illuminate\Support\Facades\DB;

/** Test database only. No client actor, clock, resource grant, or public command. */
final class EmpireService
{
    public function __construct(private readonly RulesetStore $rules) {}

    public function initializeSynthetic(int $roundId,int $accountId): ?int
    {
        $this->rules->requireTestDatabase();
        return DB::transaction(function () use ($roundId,$accountId): ?int {
            $r=$this->round($roundId);
            if (!$r || !$this->eligible($roundId,$accountId)) { return null; }
            $existing=DB::table('empires')->where('round_id',$roundId)->where('account_id',$accountId)->lockForUpdate()->first();
            if ($existing) { LedgerReader::verify($r,$existing); return (int)$existing->id; }
            $now=$this->clock();
            if (!P::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)) { return null; }
            $f=F::manifest()->initial;
            $id=(int)DB::table('empires')->insertGetId([
                'round_id'=>$roundId,'account_id'=>$accountId,'cash_cents'=>$f->cashCents,'turns'=>$f->turns,
                'city_id'=>$f->city,'crew_morale'=>$f->crewMorale,'enforcer_morale'=>$f->enforcerMorale,
                'payout_percent'=>$f->payoutPercent,'turn_boundary'=>(int)$r->starts,'revision'=>0,
            ]);
            $event=$this->event($roundId,$id,0,'initialize',$now,(int)$r->starts,(int)$r->starts,0,0);
            $this->delta($roundId,$id,$event,'RES-001',0,$f->cashCents);
            $this->delta($roundId,$id,$event,'RES-002',0,$f->turns);
            foreach (F::STOCK as $resource=>$quantity) {
                DB::table('empire_inventory')->insert(['round_id'=>$roundId,'empire_id'=>$id,'resource_id'=>$resource,'quantity'=>$quantity]);
                $this->delta($roundId,$id,$event,$resource,0,$quantity);
            }
            LedgerReader::verify($r,DB::table('empires')->where('id',$id)->where('round_id',$roundId)->first());
            return $id;
        },1);
    }

    /** No action spending here. At capacity still consume elapsed ordinary boundaries. */
    public function reconcileSynthetic(int $roundId,int $accountId,int $expectedRevision): ?array
    {
        $this->rules->requireTestDatabase();
        return DB::transaction(function () use ($roundId,$accountId,$expectedRevision): ?array {
            $r=$this->round($roundId);
            if (!$r || !$this->eligible($roundId,$accountId)) { return null; }
            $e=DB::table('empires')->where('round_id',$roundId)->where('account_id',$accountId)->lockForUpdate()->first();
            $now=$this->clock();
            if (!$e || (int)$e->revision!==$expectedRevision || !P::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)) { return null; }
            LedgerReader::verify($r,$e);
            $old=(int)$e->turn_boundary;
            if ($old<(int)$r->starts || $old>=(int)$r->ends || ($old-(int)$r->starts)%T::INTERVAL!==0) {
                throw new \LogicException('Invalid ordinary boundary.');
            }
            $next=T::reconcile((int)$e->turns,$old,$now);
            if ($next['intervals']===0) { return $next+['revision'=>(int)$e->revision]; }
            $revision=A::add((int)$e->revision,1);
            $event=$this->event($roundId,(int)$e->id,$revision,'ordinary_turns',$now,$old,$next['boundary'],$next['intervals'],$next['discarded']);
            $this->delta($roundId,(int)$e->id,$event,'RES-002',(int)$e->turns,$next['balance']);
            $updated=DB::table('empires')->where('round_id',$roundId)->where('id',$e->id)->where('revision',$expectedRevision)
                ->update(['turns'=>$next['balance'],'turn_boundary'=>$next['boundary'],'revision'=>$revision]);
            if ($updated!==1) { throw new \LogicException('Stale empire revision.'); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$roundId)->where('id',$e->id)->first());
            return $next+['revision'=>$revision];
        },1);
    }

    private function round(int $id): ?object
    {
        $r=DB::table('rounds')->where('id',$id)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
        if (!$r) { return null; }
        $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
        if (!$rule || !in_array($rule->revision,[F::REVISION,RewardFixture::REVISION,ScoutFixture::REVISION,IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true) || $r->ruleset_kind!=='synthetic'
            || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) {
            return null;
        }
        return $r;
    }

    private function eligible(int $roundId,int $accountId): bool
    {
        $a=DB::table('accounts')->where('id',$accountId)->lockForUpdate()->first();
        return $a && $a->status==='active' && DB::table('round_registrations')->where('round_id',$roundId)->where('account_id',$accountId)->exists();
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }

    private function event(int $round,int $empire,int $revision,string $kind,int $now,int $before,int $after,int $intervals,int $discarded): int
    {
        return (int)DB::table('empire_events')->insertGetId([
            'round_id'=>$round,'empire_id'=>$empire,'revision'=>$revision,'kind'=>$kind,'occurred_epoch'=>$now,
            'boundary_before'=>$before,'boundary_after'=>$after,'intervals'=>$intervals,'discarded_turns'=>$discarded,
        ]);
    }

    private function delta(int $round,int $empire,int $event,string $asset,int $before,int $after): void
    {
        if ($before<0 || $after<0) { throw new \LogicException('Negative asset.'); }
        DB::table('empire_asset_deltas')->insert([
            'round_id'=>$round,'empire_id'=>$empire,'event_id'=>$event,'asset_id'=>$asset,
            'before_amount'=>$before,'after_amount'=>$after,'delta'=>$after-$before,
        ]);
    }
}
