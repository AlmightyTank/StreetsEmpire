<?php
declare(strict_types=1);
namespace App\Application\Rounds;

use App\Application\Rules\RulesetStore;
use App\Domain\Rounds\RoundPolicy as P;
use Illuminate\Support\Facades\DB;

/** Real rounds. Staff schedule them from the command line; time alone moves them forward. */
final class LiveRoundService
{
    public function __construct(private readonly RulesetStore $rules) {}

    /** Publishes the rules if new, then schedules a round that is fixed to that exact version. */
    public function schedule(string $rulesJson,int $opens,int $starts,int $ends,int $capacity): int
    {
        if (PHP_SAPI!=='cli') { throw new \LogicException('Rounds are scheduled from the command line only.'); }
        // Sign-up runs until the round starts.
        if (!P::validSchedule($opens,$starts,$starts,$ends,$capacity)) { throw new \InvalidArgumentException('Invalid round schedule.'); }
        return DB::transaction(function () use ($rulesJson,$opens,$starts,$ends,$capacity): int {
            $id=$this->rules->publishLive($rulesJson);
            $at=fn(int $t)=>gmdate('Y-m-d\TH:i:s\Z',$t);
            return (int)DB::table('rounds')->insertGetId([
                'ruleset_id'=>$id,'ruleset_kind'=>'live','manifest_hash'=>$this->rules->verifiedLive($id)['hash'],
                'state'=>'SCHEDULED','revision'=>0,'registration_opens_at'=>$at($opens),'registration_closes_at'=>$at($starts),
                'starts_at'=>$at($starts),'ends_at'=>$at($ends),'capacity'=>$capacity,
            ]);
        },1);
    }

    /** Applies every transition that is due. Safe to run at any time, repeatedly or in parallel. */
    public function advanceDue(): int
    {
        $moved=0;
        foreach (DB::table('rounds')->where('ruleset_kind','live')->where('state','<>','ARCHIVED')->orderBy('id')->pluck('id') as $id) {
            while ($this->advance((int)$id)) { $moved++; }
        }
        return $moved;
    }

    /** The round players should see: the one not yet finished, if any. */
    public function current(): ?object
    {
        $r=$this->query()->where('ruleset_kind','live')->whereNotIn('state',['FINALIZED','ARCHIVED'])->first();
        if ($r) { $this->rules->verifiedLive((int)$r->ruleset_id,$r->manifest_hash); }
        return $r;
    }

    private function advance(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $r=$this->query()->where('id',$id)->lockForUpdate()->first();
            if (!$r) { return false; }
            $this->rules->verifiedLive((int)$r->ruleset_id,$r->manifest_hash);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            // Final standings arrive in v0.7C. Until then only a round nobody joined can be finalized.
            $empty=!DB::table('round_registrations')->where('round_id',$id)->exists();
            $next=P::next($r->state,$now,(int)$r->opens,(int)$r->starts,(int)$r->ends,$empty);
            if ($next===null) { return false; }
            return DB::table('rounds')->where('id',$id)->where('revision',$r->revision)
                ->update(['state'=>$next,'revision'=>(int)$r->revision+1])===1;
        },1);
    }

    private function query(): \Illuminate\Database\Query\Builder
    {
        return DB::table('rounds')->selectRaw('rounds.*, extract(epoch from registration_opens_at)::bigint as opens, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends');
    }
}
