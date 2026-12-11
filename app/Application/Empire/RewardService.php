<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\RewardFixture as F;
use App\Domain\Empire\ScoutFixture;
use App\Domain\Empire\IncomeFixture;
use App\Domain\Empire\ProductionFixture;
use App\Domain\Empire\ConsumptionFixture;
use App\Domain\Empire\RetentionFixture;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\SaleFixture;
use App\Domain\Empire\RewardPolicy as P;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class RewardService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function inactivity(int $round,int $revision,string $request): ?array
    {
        return $this->apply($round,$revision,$request,'inactivity','');
    }

    public function vote(int $round,int $revision,string $request,string $choice): ?array
    {
        if (!P::validChoice($choice)) { return null; }
        return $this->apply($round,$revision,$request,'poll',$choice);
    }

    public function payout(int $round,int $revision,string $request,int $percent): ?array
    {
        if (!P::validPayout($percent)) { return null; }
        return $this->apply($round,$revision,$request,'payout',(string)$percent);
    }

    private function apply(int $round,int $revision,string $request,string $kind,string $payload): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $revision<0 || !P::validRequest($request)) { return null; }
        return DB::transaction(function () use ($round,$revision,$request,$kind,$payload): ?array {
            // Round shared fence -> authenticated account/session -> empire. No client actor or clock.
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || !in_array($rule->revision,[F::REVISION,ScoutFixture::REVISION,IncomeFixture::REVISION,ProductionFixture::REVISION,ConsumptionFixture::REVISION,RetentionFixture::REVISION,PurchaseFixture::REVISION,SaleFixture::REVISION],true) || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e) { return null; }
            LedgerReader::verify($r,$e);
            $prior=DB::table('empire_reward_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('request_id',$request)->first();
            if ($prior) {
                return $prior->kind===$kind && $prior->payload===$payload && (int)$prior->requested_revision===$revision
                    ? (array)$prior : null;
            }
            if (DB::table('empire_scout_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('request_id',$request)->exists()) { return null; }
            if (DB::table('empire_production_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('request_id',$request)->exists()) { return null; }
            if (DB::table('empire_purchase_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('request_id',$request)->exists()) { return null; }
            if (DB::table('empire_sale_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('request_id',$request)->exists()) { return null; }
            $now=$this->clock();
            if ((int)$e->revision!==$revision || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)) { return null; }
            $login=null;
            if ($kind==='inactivity') {
                $login=DB::table('synthetic_login_events')->where('account_id',$account->id)->orderByDesc('id')->first();
                if (!$login || !hash_equals($login->session_hash,hash('sha256',Auth::guard('web')->getSession()->getId()))
                    || !P::inactive($login->previous_login_epoch===null?null:(int)$login->previous_login_epoch,(int)$login->login_epoch,$now,(int)$r->starts,(int)$r->ends)
                    || DB::table('empire_reward_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('login_event_id',$login->id)->exists()) { return null; }
            }
            if ($kind==='poll' && DB::table('empire_reward_receipts')->where('round_id',$round)->where('empire_id',$e->id)->where('kind','poll')->exists()) { return null; }

            // Atomic with reward settlement; rejected eligibility never advances ordinary turns.
            $ordinary=(new EmpireService($this->rules))->reconcileSynthetic($round,(int)$account->id,$revision);
            if ($ordinary===null) { throw new \LogicException('Ordinary reconciliation denied.'); }
            $e=DB::table('empires')->where('round_id',$round)->where('id',$e->id)->lockForUpdate()->first();
            $now=$this->clock();
            if (!$e || !RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)
                || $now<(int)$e->turn_boundary || ($login && $now<(int)$login->login_epoch)) { throw new \LogicException('Reward time fence denied.'); }
            $before=(int)$e->turns;
            $oldPayout=(int)$e->payout_percent;
            $g=$kind==='payout' ? ['nominal'=>0,'granted'=>0,'discarded'=>0,'balance'=>$before] : P::grant($before,$kind);
            $newPayout=$kind==='payout'?(int)$payload:$oldPayout;
            $next=A::add((int)$e->revision,1);
            $eventKind=match($kind) {'inactivity'=>'reward_inactivity','poll'=>'reward_poll','payout'=>'payout_preference'};
            $event=DB::table('empire_events')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'revision'=>$next,'kind'=>$eventKind,'occurred_epoch'=>$now,
                'boundary_before'=>$e->turn_boundary,'boundary_after'=>$e->turn_boundary,'intervals'=>0,'discarded_turns'=>0,
            ]);
            if ($kind!=='payout') {
                DB::table('empire_asset_deltas')->insert([
                    'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'asset_id'=>'RES-002',
                    'before_amount'=>$before,'after_amount'=>$g['balance'],'delta'=>$g['granted'],
                ]);
            }
            $receipt=DB::table('empire_reward_receipts')->insertGetId([
                'round_id'=>$round,'empire_id'=>$e->id,'event_id'=>$event,'request_id'=>$request,'kind'=>$kind,'payload'=>$payload,
                'requested_revision'=>$revision,'result_revision'=>$next,'login_event_id'=>$login?->id,
                'eligible_epoch'=>$login ? (int)$login->login_epoch : $now,'occurred_epoch'=>$now,
                'turn_before'=>$before,'turn_after'=>$g['balance'],'nominal'=>$g['nominal'],'granted'=>$g['granted'],'discarded'=>$g['discarded'],
                'payout_before'=>$oldPayout,'payout_after'=>$newPayout,
            ]);
            if (DB::table('empires')->where('round_id',$round)->where('id',$e->id)->where('revision',$e->revision)
                ->update(['turns'=>$g['balance'],'payout_percent'=>$newPayout,'revision'=>$next])!==1) { throw new \LogicException('Stale reward revision.'); }
            LedgerReader::verify($r,DB::table('empires')->where('round_id',$round)->where('id',$e->id)->first());
            return (array)DB::table('empire_reward_receipts')->where('id',$receipt)->first();
        },1);
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }
}
