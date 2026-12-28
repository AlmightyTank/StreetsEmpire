<?php
declare(strict_types=1);
namespace App\Application\Rounds;

use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CharacterTypes;
use App\Domain\Empire\EmpireName;
use App\Domain\Empire\OrdinaryTurns;
use App\Domain\Rounds\RoundPolicy;
use Illuminate\Support\Facades\DB;

/** Takes a place in a live round and creates the player's empire, both or neither. */
final class JoinService
{
    public function __construct(private readonly RulesetStore $rules) {}

    /**
     * The account must come from the session, never from the request.
     * @return 'joined'|'already'|'closed'|'full'|'type'|'name'|'taken'
     */
    public function join(int $roundId,int $accountId,string $name,?string $type=null): string
    {
        return DB::transaction(function () use ($roundId,$accountId,$name,$type): string {
            // Round first, then account: the same order everywhere, so two joins cannot deadlock.
            $r=DB::table('rounds')->where('id',$roundId)->where('ruleset_kind','live')
                ->selectRaw('rounds.*, extract(epoch from registration_opens_at)::bigint as opens, extract(epoch from registration_closes_at)::bigint as closes, extract(epoch from starts_at)::bigint as starts')
                ->lockForUpdate()->first();
            $account=DB::table('accounts')->where('id',$accountId)->lockForUpdate()->first();
            if (!$r || !$account || $account->status!=='active') { return 'closed'; }
            if (DB::table('empires')->where('round_id',$roundId)->where('account_id',$accountId)->exists()) { return 'already'; }
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            if (!RoundPolicy::canJoin($r->state,$now,(int)$r->opens,(int)$r->closes)) { return 'closed'; }
            if (DB::table('round_registrations')->where('round_id',$roundId)->count()>=(int)$r->capacity) { return 'full'; }
            $rules=$this->rules->verifiedLive((int)$r->ruleset_id,$r->manifest_hash)['rules'];
            // Rounds on older rules have no types, and then none may be sent.
            $types=CharacterTypes::describe($rules->characters??null);
            if ($type===null ? $types!==[] : !isset($types[$type])) { return 'type'; }
            $clean=EmpireName::clean($name);
            if ($clean===null) { return 'name'; }
            // Exact, because joins to one round take turns. The database has a unique index as well.
            if (DB::table('empires')->where('round_id',$roundId)->where('name_key',EmpireName::key($clean))->exists()) { return 'taken'; }
            DB::table('round_registrations')->insert(['round_id'=>$roundId,'account_id'=>$accountId]);
            $this->create($roundId,$accountId,$rules,OrdinaryTurns::boundary((int)$r->starts,$now,$rules->ordinaryTurns->intervalSeconds),$now,$clean,$type);
            return 'joined';
        },1);
    }

    /** Everything the join page needs, or null when this player cannot join now. @return ?array{round:int,types:array} */
    public function options(int $accountId): ?array
    {
        $s=(new LiveRoundService($this->rules))->summary($accountId);
        if (!$s || $s['joined'] || !$s['open'] || $s['full']) { return null; }
        $rules=$this->rules->verifiedLive((int)$s['round']->ruleset_id,$s['round']->manifest_hash)['rules'];
        return ['round'=>(int)$s['round']->id,'types'=>CharacterTypes::describe($rules->characters??null)];
    }

    private function create(int $round,int $account,\stdClass $rules,int $boundary,int $now,string $name,?string $type): void
    {
        $i=$rules->initial;
        $scope=['round_id'=>$round,'empire_id'=>(int)DB::table('empires')->insertGetId([
            'round_id'=>$round,'account_id'=>$account,'cash_cents'=>$i->cashCents,'turns'=>$i->turns,'city_id'=>$i->city,
            'crew_morale'=>$i->crewMorale,'enforcer_morale'=>$i->enforcerMorale,'payout_percent'=>$i->payoutPercent,
            'turn_boundary'=>$boundary,'revision'=>0,'name'=>$name,'character_type'=>$type,
        ])];
        $event=(int)DB::table('empire_events')->insertGetId($scope+['revision'=>0,'kind'=>'initialize','occurred_epoch'=>$now,
            'boundary_before'=>$boundary,'boundary_after'=>$boundary,'intervals'=>0,'discarded_turns'=>0]);
        $stock=(array)$i->stock;$inventory=[];$deltas=[];
        foreach ($stock as $id=>$n) { $inventory[]=$scope+['resource_id'=>$id,'quantity'=>$n]; }
        foreach (['RES-001'=>$i->cashCents,'RES-002'=>$i->turns]+$stock as $id=>$n) {
            $deltas[]=$scope+['event_id'=>$event,'asset_id'=>$id,'before_amount'=>0,'after_amount'=>$n,'delta'=>$n];
        }
        DB::table('empire_inventory')->insert($inventory);
        DB::table('empire_asset_deltas')->insert($deltas);
    }
}
