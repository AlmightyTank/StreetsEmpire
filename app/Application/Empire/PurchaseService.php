<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Rounds\RoundPolicy;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Store\PurchasePolicy;
use Illuminate\Support\Facades\DB;

final class PurchaseService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function buy(int $round,int $revision,string $request,string $catalogHash,string $store,string $resource,mixed $quantity): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $revision<0 || !RewardPolicy::validRequest($request) || !is_int($quantity) || $quantity<1 || $quantity>PurchasePolicy::MAX_QUANTITY || !hash_equals(PurchasePolicy::catalogHash(),$catalogHash)) { return null; }
        return DB::transaction(function () use ($round,$revision,$request,$catalogHash,$store,$resource,$quantity): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || !in_array($rule->revision,[PurchaseFixture::REVISION,SaleFixture::REVISION],true) || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e) { return null; }
            LedgerReader::verify($r,$e);
            $scope=fn(string $table)=>DB::table($table)->where('round_id',$round)->where('empire_id',$e->id);
            $prior=$scope('empire_purchase_receipts')->where('request_id',$request)->first();
            if ($prior) {
                return (int)$prior->requested_revision===$revision && $prior->catalog_hash===$catalogHash && $prior->store_id===$store && $prior->resource_id===$resource && (int)$prior->quantity===$quantity ? (array)$prior : null;
            }
            foreach (['empire_reward_receipts','empire_scout_receipts','empire_production_receipts','empire_sale_receipts'] as $table) {
                if ($scope($table)->where('request_id',$request)->exists()) { return null; }
            }
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $last=$scope('empire_events')->orderByDesc('revision')->first();
            if ((int)$e->revision!==$revision || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends) || !$last || $now<(int)$last->occurred_epoch || $now<(int)$e->turn_boundary) { return null; }
            $stock=$scope('empire_inventory')->orderBy('resource_id')->lockForUpdate()->pluck('quantity','resource_id')->map(fn($v)=>(int)$v)->all();
            try { $out=PurchasePolicy::settle((int)$e->cash_cents,$stock,(int)$e->payout_percent,(int)$e->crew_morale,(int)$e->enforcer_morale,$catalogHash,$store,$resource,$quantity); }
            catch (\DomainException $ex) { return null; }
            $next=CheckedAmount::add($revision,1);
            $event=DB::table('empire_events')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'revision'=>$next,'kind'=>'purchase','occurred_epoch'=>$now,
                'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
            ]);
            $scope('empire_purchase_receipts')->insert($out+[
                'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'request_id'=>$request,
                'requested_revision'=>$revision,'result_revision'=>$next,'occurred_epoch'=>$now,
            ]);
            foreach (['RES-001'=>[$out['cash_before'],$out['cash_after']],$resource=>[$out['stock_before'],$out['stock_after']]] as $asset=>[$before,$after]) {
                DB::table('empire_asset_deltas')->insert(['round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'asset_id'=>$asset,'before_amount'=>$before,'after_amount'=>$after,'delta'=>$after-$before]);
            }
            if ($scope('empire_inventory')->where('resource_id',$resource)->update(['quantity'=>$out['stock_after']])!==1) { throw new \LogicException('Purchase inventory update denied.'); }
            if (DB::table('empires')->where('round_id',$round)->where('id',$e->id)->where('revision',$revision)
                ->update(['cash_cents'=>$out['cash_after'],'crew_morale'=>$out['crew_morale_after'],'enforcer_morale'=>$out['enforcer_morale_after'],'revision'=>$next])!==1) { throw new \LogicException('Stale purchase revision.'); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$e->id)->first());
            return (array)$scope('empire_purchase_receipts')->where('event_id',$event)->first();
        },1);
    }
}
