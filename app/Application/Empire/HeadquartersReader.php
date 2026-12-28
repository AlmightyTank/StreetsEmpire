<?php
declare(strict_types=1);
namespace App\Application\Empire;

use App\Application\Rounds\LiveRoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\CharacterTypes;
use App\Domain\Empire\OrdinaryTurns;
use App\Domain\Store\ResourceCatalog;
use Illuminate\Support\Facades\DB;

/** What a player sees of their own empire. Reads only: opening a page never changes anything. */
final class HeadquartersReader
{
    public function __construct(private readonly LiveRoundService $rounds,private readonly RulesetStore $rules) {}

    public function read(int $accountId): ?array
    {
        $round=$this->rounds->current();
        $e=$round?DB::table('empires')->where('round_id',$round->id)->where('account_id',$accountId)->first():null;
        if (!$e) { return null; }
        $rules=$this->rules->verifiedLive((int)$round->ruleset_id,$round->manifest_hash)['rules'];$t=$rules->ordinaryTurns;
        $now=(int)$round->now;
        // Turns earned since the last action, worked out from the server's clock and not stored yet.
        $turns=OrdinaryTurns::reconcile((int)$e->turns,(int)$e->turn_boundary,min($now,(int)$round->ends-1),$t->grant,$t->intervalSeconds,$t->cap);
        $next=$turns['boundary']+$t->intervalSeconds;
        $stock=DB::table('empire_inventory')->where('round_id',$round->id)->where('empire_id',$e->id)->pluck('quantity','resource_id');
        $items=[];
        foreach (ResourceCatalog::RESOURCES as $id=>[$name]) { if (isset($stock[$id])) { $items[$id]=[$name,(int)$stock[$id]]; } }
        return [
            'name'=>$e->name,'type'=>CharacterTypes::describe($rules->characters??null)[$e->character_type]??null,
            'round'=>$round,'cash'=>(int)$e->cash_cents,'turns'=>$turns['balance'],'cap'=>$t->cap,'grant'=>$t->grant,
            'next'=>$turns['balance']<$t->cap && $next<(int)$round->ends?$next:null,
            'crewMorale'=>(int)$e->crew_morale,'enforcerMorale'=>(int)$e->enforcer_morale,'payout'=>(int)$e->payout_percent,'items'=>$items,
        ];
    }
}
