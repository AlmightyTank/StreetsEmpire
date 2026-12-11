<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\IncomePolicy;
use App\Domain\Empire\OrdinaryTurns;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Empire\ProductionPolicy;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

final class ProductionService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function produce(int $round,int $revision,string $request,int $turns): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $revision<0 || !RewardPolicy::validRequest($request) || $turns<1 || $turns>OrdinaryTurns::CAP) { return null; }
        return DB::transaction(function () use ($round,$revision,$request,$turns): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || !in_array($rule->revision,[ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true) || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $consumptionEnabled=in_array($rule->revision,[ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true);
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e) { return null; }
            LedgerReader::verify($r,$e);
            $scope=fn(string $table)=>DB::table($table)->where('round_id',$round)->where('empire_id',$e->id);
            $prior=$scope('empire_production_receipts')->where('request_id',$request)->first();
            if ($prior) { return (int)$prior->spent_turns===$turns && (int)$prior->requested_revision===$revision ? ConsumptionSettlement::result((array)$prior,$consumptionEnabled) : null; }
            foreach (['empire_reward_receipts','empire_scout_receipts'] as $table) {
                if ($scope($table)->where('request_id',$request)->exists()) { return null; }
            }
            if ($scope('empire_purchase_receipts')->where('request_id',$request)->exists()) { return null; }
            if ($scope('empire_sale_receipts')->where('request_id',$request)->exists()) { return null; }
            $now=$this->clock();
            if ((int)$e->revision!==$revision || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends) || $now<(int)$e->turn_boundary) { return null; }
            if (OrdinaryTurns::reconcile((int)$e->turns,(int)$e->turn_boundary,$now)['balance']<$turns) { return null; }
            if ((new EmpireService($this->rules))->reconcileSynthetic($round,(int)$account->id,$revision)===null) { throw new \LogicException('Ordinary reconciliation denied.'); }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            $now=$this->clock();
            if (!$e || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends) || $now<(int)$e->turn_boundary) { throw new \LogicException('Production time fence denied.'); }
            $stock=$scope('empire_inventory')->whereIn('resource_id',['RES-003','RES-004','RES-006'])->orderBy('resource_id')->lockForUpdate()->pluck('quantity','resource_id');
            if (count($stock)!==3) { throw new \LogicException('Missing production stock.'); }
            $out=ProductionPolicy::settle((int)$e->turns,(int)$stock['RES-006'],(int)$stock['RES-004'],(int)$e->enforcer_morale,$turns);
            $income=IncomePolicy::settle((int)$e->cash_cents,(int)$stock['RES-003'],$turns,(int)$e->payout_percent);
            $next=A::add((int)$e->revision,1);
            $event=DB::table('empire_events')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'revision'=>$next,'kind'=>'produce','occurred_epoch'=>$now,
                'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
            ]);
            DB::table('empire_production_receipts')->insert([
                'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'request_id'=>$request,
                'requested_revision'=>$revision,'result_revision'=>$next,'occurred_epoch'=>$now,'spent_turns'=>$turns,
                'pre_enforcers'=>$stock['RES-004'],'pre_morale'=>$e->enforcer_morale,'rate_hundredths'=>ProductionPolicy::RATE_HUNDREDTHS,'produced'=>$out['produced'],
                'pre_crew'=>$stock['RES-003'],'payout_percent'=>$e->payout_percent,'rate_cents'=>IncomePolicy::RATE_CENTS,'gross_cents'=>$income['gross'],
                'crew_share_cents'=>$income['crew_share'],'retained_cents'=>$income['retained'],'cash_before'=>$e->cash_cents,'cash_after'=>$income['cash'],
            ]);
            foreach (['RES-001'=>[(int)$e->cash_cents,$income['cash']],'RES-002'=>[(int)$e->turns,$out['turns']],'RES-006'=>[(int)$stock['RES-006'],$out['goods']]] as $asset=>[$before,$after]) {
                DB::table('empire_asset_deltas')->insert(['round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'asset_id'=>$asset,'before_amount'=>$before,'after_amount'=>$after,'delta'=>$after-$before]);
            }
            if ($scope('empire_inventory')->where('resource_id','RES-006')->update(['quantity'=>$out['goods']])!==1) { throw new \LogicException('Production inventory update denied.'); }
            if (DB::table('empires')->where('round_id',$round)->where('id',$e->id)->where('revision',$e->revision)->update(['turns'=>$out['turns'],'cash_cents'=>$income['cash'],'revision'=>$next])!==1) { throw new \LogicException('Stale production revision.'); }
            if ($consumptionEnabled) { ConsumptionSettlement::apply($round,(int)$e->id,(int)$event,(int)$stock['RES-003'],(int)$stock['RES-004'],$turns,$now); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$e->id)->first());
            return ConsumptionSettlement::result((array)$scope('empire_production_receipts')->where('event_id',$event)->first(),$consumptionEnabled);
        },1);
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }
}
