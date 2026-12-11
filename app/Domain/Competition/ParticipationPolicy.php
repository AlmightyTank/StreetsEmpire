<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Empire\EquipmentInventory;
use App\Domain\Empire\EmpireFixture;

/** Synthetic ownership reference only; never an allocation or combat modifier. */
final class ParticipationPolicy
{
    public const VERSION=1;

    public static function snapshot(array $encounter,array $actorStock,array $targetStock): array
    {
        foreach (['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision'] as $key) {
            if (!is_int($encounter[$key]??null) || $encounter[$key]<(str_ends_with($key,'revision')?0:1)) { throw new \DomainException('Invalid participation identity.'); }
        }
        if ($encounter['actor_empire_id']===$encounter['target_empire_id'] || ($encounter['category']??null)!=='PVP-001' || ($encounter['competition_hash']??null)!==EncounterFixture::hash()) { throw new \DomainException('Invalid participation encounter.'); }
        return ['version'=>self::VERSION,'round_id'=>$encounter['round_id'],'encounter_id'=>$encounter['id'],
            'actor'=>self::side($encounter['actor_empire_id'],$encounter['actor_revision'],$actorStock),
            'target'=>self::side($encounter['target_empire_id'],$encounter['target_revision'],$targetStock),
            'allocation'=>null,'effectiveness'=>null,'combat_modifiers'=>null,'equipment_losses'=>null,'vehicle_losses'=>null,'actual_vehicle_participation'=>null];
    }

    private static function side(int $id,int $revision,array $stock): array
    {
        $p=EquipmentInventory::project($stock);
        $keys=['tiers','total_equipment','enforcers','equipment_covered_count','equipment_shortage','equipment_coverage_percent','vehicles','capacity_per_vehicle','theoretical_capacity','capacity_overflow','capacity_covered_count','capacity_shortage'];
        $out=['empire_id'=>$id,'revision'=>$revision];
        foreach ($keys as $key) { $out[$key]=$p[$key]; }
        return $out;
    }

    /** Reconstruct inventory at the immutable target revision, not the latest snapshot.
     * The caller supplies the scoped event prefix and all of its inventory deltas.
     * This validates the inventory chain, not a recursive full opponent ledger audit.
     */
    public static function historicalStock(int $revision,array $events,array $deltas): array
    {
        if ($revision<0 || !array_is_list($events) || count($events)-1!==$revision) { throw new \DomainException('Invalid participation history length.'); }
        $stock=array_fill_keys(array_keys(EmpireFixture::STOCK),0);$seen=[];
        foreach ($events as $rev=>$event) {
            $id=$event['id']??null;
            if (!is_int($id) || $id<=0 || isset($seen[$id]) || ($event['revision']??null)!==$rev || ($rev===0 && ($event['kind']??null)!=='initialize')) { throw new \DomainException('Invalid participation history event.'); }
            $seen[$id]=true;$changes=$deltas[$id]??[];unset($deltas[$id]);
            foreach ($changes as $asset=>$delta) {
                if (!array_key_exists($asset,$stock) || !is_array($delta) || !array_is_list($delta) || count($delta)!==3 || !is_int($delta[0]) || !is_int($delta[1]) || !is_int($delta[2]) || $delta[0]!==$stock[$asset] || $delta[1]<0 || $delta[1]-$delta[0]!==$delta[2]) { throw new \DomainException('Invalid participation history delta.'); }
                $stock[$asset]=$delta[1];
            }
            if ($rev===0 && (count($changes)!==count($stock) || $stock!==EmpireFixture::STOCK)) { throw new \DomainException('Invalid participation initial inventory.'); }
        }
        if ($deltas!==[]) { throw new \DomainException('Orphan participation history delta.'); }
        return $stock;
    }

    public static function verify(array $receipt,array $actorStock): void
    {
        $version=$receipt['participation_version']??0;
        if ($version===0 && !isset($receipt['participation'],$receipt['target_history']) && !array_key_exists('participation',$receipt) && !array_key_exists('target_history',$receipt)) { return; }
        if ($version!==self::VERSION || !is_array($receipt['participation']??null) || !is_array($receipt['target_history']??null)) { throw new \DomainException('Missing or invalid participation version.'); }
        $enc=$receipt['encounter'];$history=$receipt['target_history'];
        if (!is_array($history['events']??null) || !is_array($history['deltas']??null)) { throw new \DomainException('Missing participation target history.'); }
        $target=self::historicalStock($enc['target_revision'],$history['events'],$history['deltas']);
        if ($receipt['participation']!==self::snapshot($enc,$actorStock,$target)) { throw new \DomainException('Participation snapshot mismatch.'); }
    }
}
