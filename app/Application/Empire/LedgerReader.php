<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Domain\Empire\LedgerAudit;
use App\Domain\Competition\SkirmishFixture;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\ParticipationPolicy;
use App\Domain\Empire\EmpireFixture;
use App\Domain\Empire\RewardFixture;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Empire\ScoutFixture;
use App\Domain\Empire\IncomeFixture;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use Illuminate\Support\Facades\DB;

/** Must be called under round/account/empire transaction locks. Synthetic only. */
final class LedgerReader
{
    public static function verify(object $round,object $empire): void
    {
        if (DB::transactionLevel()<1 || (int)$empire->round_id!==(int)$round->id) { throw new \LogicException('Ledger scope or transaction mismatch.'); }
        $scope=fn(string $table)=>DB::table($table)->where('round_id',$round->id)->where('empire_id',$empire->id);
        $stock=[]; $events=[]; $deltas=[]; $receipts=[]; $scouts=[]; $incomes=[]; $productions=[]; $consumptions=[]; $departures=[]; $purchases=[]; $sales=[]; $skirmishes=[];
        foreach ($scope('empire_inventory')->get() as $r) { $stock[$r->resource_id]=(int)$r->quantity; }
        foreach ($scope('empire_events')->orderBy('revision')->get() as $r) {
            $events[]=self::numbers((array)$r,['id','revision','occurred_epoch','boundary_before','boundary_after','intervals','discarded_turns']);
        }
        foreach ($scope('empire_asset_deltas')->get() as $r) {
            $deltas[(int)$r->event_id][$r->asset_id]=[(int)$r->before_amount,(int)$r->after_amount,(int)$r->delta];
        }
        foreach ($scope('empire_reward_receipts')->get() as $r) {
            $q=self::numbers((array)$r,['requested_revision','result_revision','occurred_epoch','eligible_epoch','login_event_id','turn_before','turn_after','nominal','granted','discarded','payout_before','payout_after']);
            if ($q['kind']==='inactivity') {
                $login=DB::table('synthetic_login_events')->where('id',$q['login_event_id'])->where('account_id',$empire->account_id)->first();
                if (!$login || (int)$login->login_epoch!==$q['eligible_epoch'] || !RewardPolicy::inactive($login->previous_login_epoch===null?null:(int)$login->previous_login_epoch,(int)$login->login_epoch,$q['occurred_epoch'],(int)$round->starts,(int)$round->ends)) {
                    throw new \DomainException('Invalid historical login evidence.');
                }
            }
            $receipts[(int)$r->event_id]=$q;
        }
        foreach ($scope('empire_scout_receipts')->get() as $r) {
            $scouts[(int)$r->event_id]=self::numbers((array)$r,['requested_revision','result_revision','occurred_epoch','spent_turns','crew_recruited','enforcers_recruited']);
        }
        foreach ($scope('empire_income_receipts')->get() as $r) {
            $incomes[(int)$r->event_id]=self::numbers((array)$r,['pre_crew','spent_turns','payout_percent','rate_cents','gross_cents','crew_share_cents','retained_cents','cash_before','cash_after']);
        }
        foreach ($scope('empire_production_receipts')->get() as $r) {
            $productions[(int)$r->event_id]=self::numbers((array)$r,['requested_revision','result_revision','occurred_epoch','spent_turns','pre_enforcers','pre_morale','rate_hundredths','produced','pre_crew','payout_percent','rate_cents','gross_cents','crew_share_cents','retained_cents','cash_before','cash_after']);
        }
        foreach ($scope('empire_consumption_receipts')->get() as $r) {
            $consumptions[(int)$r->event_id]=['action_event_id'=>(int)$r->action_event_id,'result_revision'=>(int)$r->result_revision,'payload'=>json_decode($r->payload,true,32,JSON_THROW_ON_ERROR)];
        }
        foreach ($scope('empire_departure_receipts')->get() as $r) {
            $departures[(int)$r->event_id]=['activity_event_id'=>(int)$r->activity_event_id,'checkpoint_slot'=>(int)$r->checkpoint_slot,'requested_revision'=>(int)$r->requested_revision,'result_revision'=>(int)$r->result_revision,'payload'=>json_decode($r->payload,true,32,JSON_THROW_ON_ERROR)];
        }
        foreach ($scope('empire_purchase_receipts')->get() as $r) {
            $purchases[(int)$r->event_id]=self::numbers((array)$r,['requested_revision','result_revision','occurred_epoch','quantity','unit_cents','cost_cents','cash_before','cash_after','stock_before','stock_after','turn_cost','crew_morale_before','enforcer_morale_before','crew_morale_after','enforcer_morale_after']);
        }
        foreach ($scope('empire_sale_receipts')->get() as $r) {
            $sales[(int)$r->event_id]=self::numbers((array)$r,['requested_revision','result_revision','occurred_epoch','quantity','unit_cents','proceeds_cents','cash_before','cash_after','stock_before','stock_after','turn_cost','crew_morale_before','enforcer_morale_before','crew_morale_after','enforcer_morale_after']);
        }
        foreach ($scope('empire_skirmish_receipts')->get() as $r) {
            $enc=DB::table('synthetic_encounters')->where('id',$r->encounter_id)->where('round_id',$round->id)->where('actor_empire_id',$empire->id)->first();
            $rule=DB::table('rulesets')->where('id',$r->resolution_ruleset_id)->first();
            $preflight=$enc?DB::table('rulesets')->where('id',$enc->competition_ruleset_id)->first():null;
            if (!$enc || !$rule || !$preflight || $enc->economy_hash!==$round->manifest_hash
                || $preflight->revision!==EncounterFixture::REVISION || $preflight->kind!=='synthetic' || $preflight->edition!=='synthetic-only'
                || $preflight->canonical_manifest!==\App\Domain\Rules\CanonicalJson::encode(EncounterFixture::manifest()) || $preflight->manifest_hash!==EncounterFixture::hash()
                || $rule->revision!==SkirmishFixture::REVISION || $rule->kind!=='synthetic' || $rule->edition!=='synthetic-only'
                || $rule->canonical_manifest!==\App\Domain\Rules\CanonicalJson::encode(SkirmishFixture::manifest()) || $rule->manifest_hash!==$r->resolution_hash
                || !hash_equals(SkirmishFixture::hash(),$r->resolution_hash)) { throw new \DomainException('Invalid skirmish receipt scope or fixture.'); }
            $skirmishes[(int)$r->event_id]=self::numbers((array)$r,['encounter_id','target_empire_id','target_revision','requested_revision','result_revision','occurred_epoch','turn_cost','turn_before','turn_after'])
                +['encounter'=>self::numbers((array)$enc,['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','occurred_epoch','turn_cost_reference','turns_charged'])];
            $q=&$skirmishes[(int)$r->event_id];
            $q['participation_version']=(int)$r->participation_version;
            if ($q['participation_version']===ParticipationPolicy::VERSION) {
                if (!is_string($r->participation_payload)) { throw new \DomainException('Missing participation payload.'); }
                $q['participation']=json_decode($r->participation_payload,true,32,JSON_THROW_ON_ERROR);
                $q['target_history']=self::participationHistory((int)$round->id,(int)$enc->target_empire_id,(int)$enc->target_revision);
            } elseif ($q['participation_version']!==0 || $r->participation_payload!==null) {
                throw new \DomainException('Invalid participation receipt format.');
            }
            unset($q);
        }
        $state=self::numbers((array)$empire,['revision','cash_cents','turns','turn_boundary','payout_percent','crew_morale','enforcer_morale']);
        $revision=DB::table('rulesets')->where('id',$round->ruleset_id)->value('revision');
        $rewards=in_array($revision,[RewardFixture::REVISION,ScoutFixture::REVISION,IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true);
        LedgerAudit::verify((int)$round->starts,(int)$round->ends,$state,$stock,$events,$deltas,$receipts,$rewards,$scouts,in_array($revision,[ScoutFixture::REVISION,IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true),$incomes,in_array($revision,[IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true),$productions,in_array($revision,[ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true),$consumptions,in_array($revision,[ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true),$departures,in_array($revision,[RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true),$purchases,in_array($revision,[PurchaseFixture::REVISION,SaleFixture::REVISION],true),$sales,$revision===SaleFixture::REVISION,$skirmishes);
    }

    /** Immutable target inventory prefix; never current target stock or recursive ledger verification. */
    private static function participationHistory(int $round,int $empire,int $revision): array
    {
        $events=[];$deltas=[];
        foreach (DB::table('empire_events')->where('round_id',$round)->where('empire_id',$empire)
            ->where('revision','<=',$revision)->orderBy('revision')->get(['id','revision','kind']) as $row) {
            $events[]=['id'=>(int)$row->id,'revision'=>(int)$row->revision,'kind'=>$row->kind];
        }
        foreach (DB::table('empire_asset_deltas as d')->join('empire_events as ev',function ($join) {
            $join->on('d.round_id','=','ev.round_id')->on('d.empire_id','=','ev.empire_id')->on('d.event_id','=','ev.id');
        })->where('d.round_id',$round)->where('d.empire_id',$empire)->where('ev.revision','<=',$revision)
            ->whereIn('d.asset_id',array_keys(EmpireFixture::STOCK))->get(['d.event_id','d.asset_id','d.before_amount','d.after_amount','d.delta']) as $row) {
            $deltas[(int)$row->event_id][$row->asset_id]=[(int)$row->before_amount,(int)$row->after_amount,(int)$row->delta];
        }
        return ['events'=>$events,'deltas'=>$deltas];
    }

    private static function numbers(array $row,array $keys): array
    {
        foreach ($keys as $key) { if ($row[$key]!==null) { $row[$key]=(int)$row[$key]; } }
        return $row;
    }
}
