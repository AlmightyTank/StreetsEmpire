<?php
declare(strict_types=1);
namespace App\Application\Rounds;
use App\Application\Rules\RulesetStore;
use App\Domain\Rounds\RoundPolicy as P;
use App\Domain\Rules\ActivationGate;
use Illuminate\Support\Facades\DB;

final class RoundService
{
    public function __construct(private readonly RulesetStore $rules) {}

    public function scheduleSynthetic(int $opens,int $closes,int $starts,int $ends,int $capacity,bool $empireFixture=false,bool $rewardFixture=false,bool $scoutFixture=false,bool $incomeFixture=false,bool $productionFixture=false,bool $consumptionFixture=false,bool $retentionFixture=false,bool $purchaseFixture=false,bool $saleFixture=false): int
    {
        $this->rules->requireTestDatabase();
        if (!P::validSchedule($opens,$closes,$starts,$ends,$capacity)) {
            throw new \InvalidArgumentException('Invalid UTC schedule.');
        }
        $id=$this->rules->synthetic($empireFixture,$rewardFixture,$scoutFixture,$incomeFixture,$productionFixture,$consumptionFixture,$retentionFixture,$purchaseFixture,$saleFixture);
        $hash=$this->rules->verifiedSynthetic($id);
        return (int)DB::table('rounds')->insertGetId([
            'ruleset_id'=>$id,'ruleset_kind'=>'synthetic','manifest_hash'=>$hash,'state'=>'SCHEDULED','revision'=>0,
            'registration_opens_at'=>gmdate('Y-m-d\TH:i:s\Z',$opens),
            'registration_closes_at'=>gmdate('Y-m-d\TH:i:s\Z',$closes),
            'starts_at'=>gmdate('Y-m-d\TH:i:s\Z',$starts),'ends_at'=>gmdate('Y-m-d\TH:i:s\Z',$ends),
            'capacity'=>$capacity,
        ]);
    }

    /** No public adapter. Even approved references cannot activate a live round. */
    public function allowsLiveActivation(): bool
    {
        return (new ActivationGate())->allowsLiveRound([]);
    }

    public function advanceSynthetic(int $roundId,int $expectedRevision): bool
    {
        $this->rules->requireTestDatabase();
        return DB::transaction(function () use ($roundId,$expectedRevision): bool {
            $r=$this->lockedRound($roundId);
            if (!$r || (int)$r->revision!==$expectedRevision || $expectedRevision===PHP_INT_MAX) { return false; }
            // No standings subsystem exists. Only an empty synthetic fixture may finalize.
            $empty=!DB::table('round_registrations')->where('round_id',$roundId)->exists();
            $next=P::next($r->state,$this->clock(),(int)$r->opens,(int)$r->starts,(int)$r->ends,$empty);
            if ($next===null) { return false; }
            return DB::table('rounds')->where('id',$roundId)->where('revision',$expectedRevision)
                ->update(['state'=>$next,'revision'=>$expectedRevision+1])===1;
        },1);
    }

    /** One idempotent reservation per active account; no empire or starting grant. */
    public function reserveSynthetic(int $roundId,int $accountId): ?int
    {
        $this->rules->requireTestDatabase();
        return DB::transaction(function () use ($roundId,$accountId): ?int {
            $r=$this->lockedRound($roundId);
            if (!$r) { return null; }
            $account=DB::table('accounts')->where('id',$accountId)->lockForUpdate()->first();
            if (!$account || $account->status!=='active') { return null; }
            $existing=DB::table('round_registrations')->where('round_id',$roundId)->where('account_id',$accountId)->first();
            if ($existing) { return (int)$existing->id; }
            $count=DB::table('round_registrations')->where('round_id',$roundId)->count();
            if (!P::canReserve($r->state,$this->clock(),(int)$r->opens,(int)$r->closes,$count,(int)$r->capacity)) { return null; }
            return (int)DB::table('round_registrations')->insertGetId(['round_id'=>$roundId,'account_id'=>$accountId]);
        },1);
    }

    private function lockedRound(int $id): ?object
    {
        $r=DB::table('rounds')->where('id',$id)->selectRaw('rounds.*, extract(epoch from registration_opens_at)::bigint as opens, extract(epoch from registration_closes_at)::bigint as closes, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->lockForUpdate()->first();
        if (!$r) { return null; }
        if ($r->ruleset_kind!=='synthetic' || !hash_equals($this->rules->verifiedSynthetic((int)$r->ruleset_id),$r->manifest_hash)) {
            throw new \LogicException('Invalid round manifest pin.');
        }
        return $r;
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }
}
