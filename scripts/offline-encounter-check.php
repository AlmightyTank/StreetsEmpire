<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','ProductionPolicy','ProductionFixture','ConsumptionPolicy','ConsumptionFixture','RetentionPolicy','RetentionFixture'] as $n) { require __DIR__.'/../app/Domain/Empire/'.$n.'.php'; }
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','PurchaseFixture','SalePolicy','SaleFixture'] as $n) { require __DIR__.'/../app/Domain/Store/'.$n.'.php'; }
require __DIR__.'/../app/Domain/Rounds/RoundPolicy.php';
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
require __DIR__.'/../app/Domain/Competition/EncounterPolicy.php';
require __DIR__.'/../app/Domain/Competition/EncounterFixture.php';
use App\Domain\Competition\EncounterPolicy as P;
use App\Domain\Competition\EncounterFixture as F;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Encounter check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
$a=['round'=>1,'id'=>1,'account'=>10,'active'=>true,'revision'=>4,'turns'=>2];$b=['round'=>1,'id'=>2,'account'=>20,'active'=>true,'revision'=>5,'turns'=>0];
$args=[1,'ACTIVE',100,200,100,$a,$b,'PVP-001','encounter-request-01',4,5,1];
check(P::eligible(...$args));
foreach (array_keys(P::CATEGORIES) as $category) { for ($t=0;$t<=200;$t++) { for ($v=0;$v<=2;$v++) { $x=$args;$x[5]['turns']=$t;$x[7]=$category;$x[11]=$v;check(P::eligible(...$x)===($t>=2 && ($category!=='PVP-001'||$v>=1))); } } }
for ($t=2;$t<=200;$t++) { check(P::remaining($t)===$t-2); }
foreach ([-1,0,1,201,PHP_INT_MAX] as $t) { check(rejects(fn()=>P::remaining($t))); }
foreach ([[0,0],[1,'CLOSING'],[2,-1],[3,100],[4,99],[4,200],[7,'PVP-999'],[8,'short'],[9,3],[10,6],[11,-1]] as [$i,$v]) { $x=$args;$x[$i]=$v;check(!P::eligible(...$x)); }
foreach ([5,6] as $i) { foreach (['round'=>2,'id'=>0,'account'=>0,'active'=>false,'revision'=>0] as $key=>$v) { $x=$args;$x[$i][$key]=$v;check(!P::eligible(...$x)); } }
$x=$args;$x[6]['id']=1;check(!P::eligible(...$x));$x=$args;$x[6]['account']=10;check(!P::eligible(...$x));
$hash=F::hash();$record=['target_empire_id'=>2,'category'=>'PVP-001','actor_revision'=>4,'target_revision'=>5,'competition_hash'=>$hash];
check(P::replayMatches($record,2,'PVP-001',4,5,$hash));
foreach ([[3,'PVP-001',4,5,$hash],[2,'PVP-002',4,5,$hash],[2,'PVP-001',3,5,$hash],[2,'PVP-001',4,6,$hash],[2,'PVP-001',4,5,str_repeat('0',64)]] as $x) { check(!P::replayMatches($record,...$x)); }
check(P::lifecycle(100,100,200,'ACTIVE',4,5,4,5)==='UNSETTLED');check(P::lifecycle(100,199,200,'ACTIVE',4,5,5,5)==='STALE');check(P::lifecycle(100,199,200,'ACTIVE',4,5,4,6)==='STALE');check(P::lifecycle(100,200,200,'ACTIVE',4,5,4,5)==='EXPIRED');check(P::lifecycle(100,150,200,'CLOSING',4,5,4,5)==='EXPIRED');check(rejects(fn()=>P::lifecycle(100,99,200,'ACTIVE',4,5,4,5)));check(rejects(fn()=>P::lifecycle(100,100,200,'ACTIVE',4,5,3,5)));
$m=F::manifest();check(!$m->live_activation && !$m->roundEligible && !$m->settlementEnabled && !P::settlementAllowed());check($m->range===null && $m->protection===null && $m->outcome===null && $m->counterWindow===null && $m->losses===null && $m->rewards===null);check(F::hash()===$hash);check($m->economyHash===\App\Domain\Rules\CanonicalJson::hash(\App\Domain\Store\SaleFixture::manifest()));
echo "PASS: $n encounter assertions; manifest $hash\n";
