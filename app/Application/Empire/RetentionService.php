<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Empire\RetentionPolicy;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

final class RetentionService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function checkpoint(int $round,int $revision,int $slot): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $revision<0 || $slot<0) { return null; }
        return DB::transaction(function () use ($round,$revision,$slot): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || !in_array($rule->revision,[RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true) || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e) { return null; }
            LedgerReader::verify($r,$e);
            $scope=fn(string $table)=>DB::table($table)->where('round_id',$round)->where('empire_id',$e->id);
            $prior=$scope('empire_departure_receipts')->where('checkpoint_slot',$slot)->first();
            if ($prior) { return (int)$prior->requested_revision===$revision ? (array)$prior : null; }
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            if ((int)$e->revision!==$revision || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)
                || $now<(int)$e->turn_boundary || RetentionPolicy::slot((int)$r->starts,(int)$r->ends,$now)!==$slot) { return null; }
            $last=$scope('empire_events')->orderByDesc('revision')->first();
            $activity=$scope('empire_events')->where('kind','consume')->orderByDesc('revision')->first();
            if (!$last || $now<(int)$last->occurred_epoch || !$activity || (int)$activity->occurred_epoch>$now
                || RetentionPolicy::slot((int)$r->starts,(int)$r->ends,(int)$activity->occurred_epoch)!==$slot) { return null; }
            $stock=$scope('empire_inventory')->orderBy('resource_id')->lockForUpdate()->pluck('quantity','resource_id')->map(fn($v)=>(int)$v)->all();
            $out=RetentionPolicy::settle($stock,(int)$e->payout_percent,(int)$e->crew_morale,(int)$e->enforcer_morale);
            $next=CheckedAmount::add($revision,1);
            $event=DB::table('empire_events')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'revision'=>$next,'kind'=>'depart','occurred_epoch'=>$now,
                'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
            ]);
            DB::table('empire_departure_receipts')->insert([
                'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'activity_event_id'=>$activity->id,
                'checkpoint_slot'=>$slot,'requested_revision'=>$revision,'result_revision'=>$next,'payload'=>json_encode($out,JSON_THROW_ON_ERROR),
            ]);
            foreach (['RES-003'=>[$out['crew_before'],$out['crew_after']],'RES-004'=>[$out['enforcers_before'],$out['enforcers_after']]] as $asset=>[$before,$after]) {
                DB::table('empire_asset_deltas')->insert(['round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'asset_id'=>$asset,'before_amount'=>$before,'after_amount'=>$after,'delta'=>$after-$before]);
                if ($scope('empire_inventory')->where('resource_id',$asset)->update(['quantity'=>$after])!==1) { throw new \LogicException('Departure stock update denied.'); }
            }
            if (DB::table('empires')->where('round_id',$round)->where('id',$e->id)->where('revision',$revision)
                ->update(['crew_morale'=>$out['crew_morale_after'],'enforcer_morale'=>$out['enforcer_morale_after'],'revision'=>$next])!==1) { throw new \LogicException('Stale checkpoint revision.'); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$e->id)->first());
            return (array)$scope('empire_departure_receipts')->where('event_id',$event)->first();
        },1);
    }
}
