<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Identity\AuthenticationService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\PartialValuation;
use App\Domain\Rounds\RoundPolicy;
use App\Domain\Store\SaleFixture;
use Illuminate\Support\Facades\DB;

/** Read-only economy projection; authentication may refresh the session grant. */
final class PartialValuationService
{
    public function __construct(private readonly RulesetStore $rules,private readonly AuthenticationService $auth) {}

    public function snapshot(int $round,int $expectedRevision): ?array
    {
        $this->rules->requireTestDatabase();
        if ($round<=0 || $expectedRevision<0) { return null; }
        return DB::transaction(function () use ($round,$expectedRevision): ?array {
            $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->sharedLock()->first();
            if (!$r || $r->ruleset_kind!=='synthetic') { return null; }
            $rule=DB::table('rulesets')->where('id',$r->ruleset_id)->first();
            if (!$rule || $rule->revision!==SaleFixture::REVISION || !hash_equals($r->manifest_hash,$this->rules->verifiedSynthetic((int)$r->ruleset_id))) { return null; }
            $account=$this->auth->currentAccount();
            if (!$account || !DB::table('round_registrations')->where('round_id',$round)->where('account_id',$account->id)->exists()) { return null; }
            $e=DB::table('empires')->where('round_id',$round)->where('account_id',$account->id)->lockForUpdate()->first();
            if (!$e || (int)$e->revision!==$expectedRevision) { return null; }
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            if (!RoundPolicy::actionWindow($r->state,$now,(int)$r->starts,(int)$r->ends)) { return null; }
            LedgerReader::verify($r,$e);
            $stock=DB::table('empire_inventory')->where('round_id',$round)->where('empire_id',$e->id)->orderBy('resource_id')->pluck('quantity','resource_id')->map(fn($v)=>(int)$v)->all();
            return ['round_id'=>$round,'empire_id'=>(int)$e->id,'revision'=>(int)$e->revision,'ruleset_revision'=>$rule->revision,
                'manifest_hash'=>$r->manifest_hash]+PartialValuation::project((int)$e->cash_cents,$stock);
        },1);
    }
}
