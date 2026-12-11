<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\OrdinaryTurns;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Empire\ScoutFixture;
use App\Domain\Empire\IncomeFixture;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Empire\IncomePolicy;
use App\Domain\Empire\ScoutPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

final class ScoutService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth,private readonly ?\Closure $seedSource=null) {}

    public function scout(int $round,int $revision,string $request,string $district,int $turns): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $revision<0 || !RewardPolicy::validRequest($request) || !ScoutPolicy::valid($district,$turns)) { return null; }
        return DB::transaction(function () use ($round,$revision,$request,$district,$turns): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || !in_array($rule->revision,[ScoutFixture::REVISION,IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true) || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $consumptionEnabled=in_array($rule->revision,[ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true);
            $incomeEnabled=in_array($rule->revision,[IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true);
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e) { return null; }
            LedgerReader::verify($r,$e);
            $scope=fn(string $table)=>DB::table($table)->where('round_id',$round)->where('empire_id',$e->id);
            $prior=$scope('empire_scout_receipts')->where('request_id',$request)->first();
            if ($prior) {
                return $prior->district===$district && (int)$prior->spent_turns===$turns && (int)$prior->requested_revision===$revision ? ConsumptionSettlement::result($this->result($prior,$incomeEnabled),$consumptionEnabled) : null;
            }
            if ($scope('empire_reward_receipts')->where('request_id',$request)->exists()) { return null; }
            if ($scope('empire_production_receipts')->where('request_id',$request)->exists()) { return null; }
            if ($scope('empire_purchase_receipts')->where('request_id',$request)->exists()) { return null; }
            if ($scope('empire_sale_receipts')->where('request_id',$request)->exists()) { return null; }
            $now=$this->clock();
            if ((int)$e->revision!==$revision || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends) || $now<(int)$e->turn_boundary) { return null; }
            // Reject insufficient funds before writing accrual or invoking RNG.
            $projected=OrdinaryTurns::reconcile((int)$e->turns,(int)$e->turn_boundary,$now);
            if ($projected['balance']<$turns) { return null; }
            $ordinary=(new EmpireService($this->rules))->reconcileSynthetic($round,(int)$account->id,$revision);
            if ($ordinary===null) { throw new \LogicException('Ordinary reconciliation denied.'); }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            $now=$this->clock();
            if (!$e || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends) || $now<(int)$e->turn_boundary) { throw new \LogicException('Scouting time fence denied.'); }
            $stock=DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$e->id)->whereIn('resource_id',['RES-003','RES-004'])->orderBy('resource_id')->lockForUpdate()->pluck('quantity','resource_id');
            if (count($stock)!==2) { throw new \LogicException('Missing recruitment stock.'); }
            $income=$incomeEnabled?IncomePolicy::settle((int)$e->cash_cents,(int)$stock['RES-003'],$turns,(int)$e->payout_percent):null;
            $seed=$this->seedSource===null?bin2hex(random_bytes(32)):($this->seedSource)();
            $draw=ScoutPolicy::recruit($district,$turns,$seed);
            $before=['RES-002'=>(int)$e->turns,'RES-003'=>(int)$stock['RES-003'],'RES-004'=>(int)$stock['RES-004']];
            $after=ScoutPolicy::settle($before['RES-002'],$before['RES-003'],$before['RES-004'],$turns,$draw);
            $values=['RES-002'=>$after['turns'],'RES-003'=>$after['crew'],'RES-004'=>$after['enforcers']];
            if ($income!==null) { $before['RES-001']=(int)$e->cash_cents; $values['RES-001']=$income['cash']; }
            $next=A::add((int)$e->revision,1);
            $event=DB::table('empire_events')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'revision'=>$next,'kind'=>'scout','occurred_epoch'=>$now,
                'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
            ]);
            $receipt=DB::table('empire_scout_receipts')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'request_id'=>$request,'district'=>$district,
                'requested_revision'=>$revision,'result_revision'=>$next,'occurred_epoch'=>$now,'spent_turns'=>$turns,
                'seed'=>$seed,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers'],
            ]);
            if ($income!==null) {
                DB::table('empire_income_receipts')->insert([
                    'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,
                    'pre_crew'=>$before['RES-003'],'spent_turns'=>$turns,'payout_percent'=>$e->payout_percent,
                    'rate_cents'=>IncomePolicy::RATE_CENTS,'gross_cents'=>$income['gross'],
                    'crew_share_cents'=>$income['crew_share'],'retained_cents'=>$income['retained'],
                    'cash_before'=>$before['RES-001'],'cash_after'=>$income['cash'],
                ]);
            }
            foreach ($values as $asset=>$value) {
                DB::table('empire_asset_deltas')->insert([
                    'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'asset_id'=>$asset,
                    'before_amount'=>$before[$asset],'after_amount'=>$value,'delta'=>$value-$before[$asset],
                ]);
                if (in_array($asset,['RES-003','RES-004'],true) && DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$e->id)->where('resource_id',$asset)->update(['quantity'=>$value])!==1) { throw new \LogicException('Inventory update denied.'); }
            }
            if (DB::table('empires')->where('round_id',$round)->where('id',$e->id)->where('revision',$e->revision)->update(['turns'=>$after['turns'],'cash_cents'=>$income['cash']??$e->cash_cents,'revision'=>$next])!==1) { throw new \LogicException('Stale scouting revision.'); }
            if ($consumptionEnabled) { ConsumptionSettlement::apply($round,(int)$e->id,(int)$event,$before['RES-003'],$before['RES-004'],$turns,$now); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$e->id)->first());
            return ConsumptionSettlement::result($this->result(DB::table('empire_scout_receipts')->where('id',$receipt)->first(),$incomeEnabled),$consumptionEnabled);
        },1);
    }

    private function result(object $receipt,bool $incomeEnabled): array
    {
        $out=(array)$receipt;
        if ($incomeEnabled) {
            $row=DB::table('empire_income_receipts')->where('round_id',$receipt->round_id)->where('empire_id',$receipt->empire_id)->where('event_id',$receipt->event_id)->first();
            if (!$row) { throw new \LogicException('Income receipt missing.'); }
            $out['income']=(array)$row;
        }
        return $out;
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }
}
