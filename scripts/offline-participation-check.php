<?php
declare(strict_types=1);
// Reuse the exact funded v0.4C replay fixture; it also executes its own assertions.
ob_start();require __DIR__.'/offline-skirmish-check.php';ob_end_clean();
require __DIR__.'/../app/Domain/Empire/EquipmentInventory.php';
require __DIR__.'/../app/Domain/Competition/ParticipationPolicy.php';
use App\Domain\Competition\ParticipationPolicy as Part;
use App\Domain\Empire\EmpireFixture as Base;
use App\Domain\Empire\LedgerAudit as Audit;
$n=0;
$enc=$q['encounter'];$enc['round_id']=1;$enc['actor_empire_id']=1;
$target=Base::STOCK;$targetEvents=[];$targetDeltas=[];
for ($i=0;$i<=5;$i++) { $targetEvents[]=['id'=>100+$i,'revision'=>$i,'kind'=>$i===0?'initialize':'ordinary_turns']; }
foreach ($target as $asset=>$v) { $targetDeltas[100][$asset]=[0,$v,$v]; }
$receipt=$q;$receipt['encounter']=$enc;$receipt['participation_version']=1;$receipt['participation']=Part::snapshot($enc,$stock,$target);$receipt['target_history']=['events'=>$targetEvents,'deltas'=>$targetDeltas];
$args[22][$id]=$receipt;Audit::verify(...$args);check(true);
check($receipt['participation']['actor']['vehicles']===1 && $receipt['participation']['actor']['theoretical_capacity']===6 && $receipt['participation']['target']['vehicles']===0);
foreach (['actor','target'] as $side) {
    foreach ($receipt['participation'][$side] as $key=>$value) {
        $bad=$args;$bad[22][$id]['participation'][$side][$key]=is_int($value)?$value+1:(is_bool($value)?!$value:[]);check(rejects(fn()=>Audit::verify(...$bad)));
    }
}
foreach (['version','round_id','encounter_id','allocation','effectiveness','combat_modifiers','equipment_losses','vehicle_losses','actual_vehicle_participation'] as $key) { $bad=$args;$bad[22][$id]['participation'][$key]=1+($receipt['participation'][$key]??0);check(rejects(fn()=>Audit::verify(...$bad))); }
foreach (['participation','target_history'] as $key) { $bad=$args;unset($bad[22][$id][$key]);check(rejects(fn()=>Audit::verify(...$bad))); }
$bad=$args;$bad[22][$id]['participation_version']=0;check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;$bad[22][$id]['participation_version']=2;check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;unset($bad[22][$id]['target_history']['events'][3]);check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;$bad[22][$id]['target_history']['deltas'][102]['RES-009']=[0,1,1];check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;$bad[22][$id]['target_history']['deltas'][102]['RES-009']=[1,2,1];check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;$bad[22][$id]['target_history']['deltas'][999]['RES-009']=[0,1,1];check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;$bad[22][$id]['target_history']['deltas'][100]['RES-010']=[0,2,2];check(rejects(fn()=>Audit::verify(...$bad)));
$bad=$args;unset($bad[22][$id]['target_history']['deltas'][100]['RES-010']);check(rejects(fn()=>Audit::verify(...$bad)));
$legacy=$args;unset($legacy[22][$id]['participation'],$legacy[22][$id]['target_history']);$legacy[22][$id]['participation_version']=0;Audit::verify(...$legacy);check(true);
for ($e=0;$e<=100;$e++) { for ($v=0;$v<=100;$v++) {
    $s=Base::STOCK;$s['RES-004']=$e;$s['RES-009']=$v;$s['RES-010']=$v;$s['RES-011']=2;$s['RES-012']=3;$s['RES-013']=4;
    $p=Part::snapshot($enc,$s,$target);$a=$p['actor'];check($a['total_equipment']===$v+9 && $a['equipment_covered_count']===min($e,$v+9) && $a['theoretical_capacity']===$v*6 && $a['capacity_covered_count']===min($e,$v*6) && $a['capacity_shortage']===max(0,$e-$v*6));
} }
$s=Base::STOCK;$s['RES-009']=intdiv(PHP_INT_MAX,6)+1;$s['RES-004']=PHP_INT_MAX;$s['RES-010']=PHP_INT_MAX;
$p=Part::snapshot($enc,$s,$target);check($p['actor']['capacity_overflow'] && $p['actor']['theoretical_capacity']===null && $p['actor']['capacity_covered_count']===PHP_INT_MAX && $p['actor']['total_equipment']===PHP_INT_MAX);
$s['RES-011']=1;check(rejects(fn()=>Part::snapshot($enc,$s,$target)));
foreach (['round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','id'] as $key) { $bad=$enc;$bad[$key]=-1;check(rejects(fn()=>Part::snapshot($bad,$stock,$target))); }
$bad=$enc;$bad['target_empire_id']=$bad['actor_empire_id'];check(rejects(fn()=>Part::snapshot($bad,$stock,$target)));
$bad=$enc;$bad['category']='PVP-002';check(rejects(fn()=>Part::snapshot($bad,$stock,$target)));
$targetDeltas[102]['RES-009']=[0,2,2];$targetDeltas[105]['RES-009']=[2,1,-1];check(Part::historicalStock(5,$targetEvents,$targetDeltas)['RES-009']===1);
// Later changes do not alter an earlier captured prefix.
$targetEvents[]=['id'=>106,'revision'=>6,'kind'=>'purchase'];$targetDeltas[106]['RES-009']=[1,3,2];check(Part::historicalStock(6,$targetEvents,$targetDeltas)['RES-009']===3);unset($targetDeltas[106]);array_pop($targetEvents);check(Part::historicalStock(5,$targetEvents,$targetDeltas)['RES-009']===1);
echo "PASS: $n participation assertions (legacy skirmish fixture replayed separately)\n";
