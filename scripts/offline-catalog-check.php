<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Empire/CheckedAmount.php';
require __DIR__.'/../app/Domain/Empire/EmpireFixture.php';
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
require __DIR__.'/../app/Domain/Rules/ActivationGate.php';
require __DIR__.'/../app/Domain/Store/ResourceCatalog.php';
require __DIR__.'/../app/Domain/Store/CatalogFixture.php';
use App\Domain\Store\ResourceCatalog as C;
use App\Domain\Store\CatalogFixture as F;
use App\Domain\Rules\CanonicalJson as J;
use App\Domain\Rules\ActivationGate;
use App\Domain\Empire\EmpireFixture;
$n=0;
function check(bool $ok,string $why): void { global $n; if (!$ok) { throw new RuntimeException('FAIL: '.$why); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException|LogicException) { return true; } }
$expected=['RES-005'=>[100,null,100,null],'RES-008'=>[2000,null,2000,null],'RES-007'=>[200,null,200,null],'RES-004'=>[100000,null,100000,null],
    'RES-010'=>[5000,3800,25000,18800],'RES-011'=>[45000,33800,125000,39800],'RES-012'=>[125000,93800,250000,187500],
    'RES-013'=>[350000,262500,550000,412500],'RES-009'=>[500000,300000,500000,300000],'RES-006'=>[1000,300,1000,300]];
check(count(C::RESOURCES)===14,'resource count');
check(array_keys(array_filter(C::RESOURCES,fn($r)=>$r[2]==='inventory'))===array_keys(EmpireFixture::STOCK),'inventory IDs');
check(count(C::STORES)===4,'store count');
foreach ([C::JUNE,C::JULY] as $edition) {
    $rows=C::entries($edition);$offset=$edition===C::JULY?2:0;
    check(count($rows)===10,'catalog entries');
    check(array_keys($rows)===array_keys($expected),'exact membership');
    foreach ($rows as $id=>$r) {
        check([$r['buy'],$r['sell']]==array_slice($expected[$id],$offset,2),'edition prices');
        check($r['salePermitted']===($r['sell']!==null),'sale direction');
        check(isset(C::STORES[$r['store']]),'store identity');
        foreach (['buy','sell'] as $direction) {
            $p=$r[$direction];$quote=fn($q)=>C::referenceTotal($edition,$r['store'],$id,$direction,$q);
            if ($p===null) { check(rejects(fn()=>$quote(1)),'buy-only'); continue; }
            for ($q=1;$q<=100;$q++) { check($quote($q)===$p*$q,'checked reference total'); }
            $max=intdiv(PHP_INT_MAX,$p);check($quote($max)===$p*$max,'maximum quantity');check(rejects(fn()=>$quote($max+1)),'overflow');
            foreach ([0,-1,1.5,'1',true,null,[],PHP_INT_MAX] as $bad) { check(rejects(fn()=>$quote($bad)),'invalid quantity'); }
        }
        foreach (array_keys(C::STORES) as $store) { if ($store!==$r['store']) { check(rejects(fn()=>C::referenceTotal($edition,$store,$id,'buy',1)),'wrong store'); } }
    }
    foreach (['RES-001','RES-002','RES-003','RES-014','RES-999'] as $id) { check(rejects(fn()=>C::referenceTotal($edition,'STORE-001',$id,'buy',1)),'not tradable'); }
    check(rejects(fn()=>C::referenceTotal($edition,'STORE-001','RES-005','trade',1)),'invalid direction');
    $policy=C::policies($edition);check($policy['recordedPurchaseTurnCost']===($edition===C::JUNE?0:null),'edition charge evidence');
    check($policy['recordedSaleTurnCost']===null && $policy['quantityLimits']===null && $policy['executablePurchaseTurnCost']===null && $policy['executableSaleTurnCost']===null,'unknown policies');
    check($policy['transactionsEnabled']===false && rejects(fn()=>C::requireTransactions($edition)),'fail closed');
}
check(rejects(fn()=>C::entries('unknown')),'unknown edition');
check(C::referenceTotal(C::JULY,'STORE-002','RES-011','sell',2)===79600,'preserve anomaly');
check(C::referenceTotal(C::JUNE,'STORE-002','RES-011','sell',2)===67600,'June separation');
check(C::entries(C::JULY)['RES-011']['anomaly']!==null && C::entries(C::JUNE)['RES-011']['anomaly']===null,'anomaly metadata');
$m=F::manifest();$bytes=J::encode($m);$hash=J::hash($m);F::verify($bytes,$hash);check(true,'canonical verification');
check(J::encode(F::manifest())===$bytes,'deterministic manifest');
check(!$m->roundEligible && !$m->transactionsEnabled && !(new ActivationGate())->allowsLiveRound((array)$m),'nonplayable revision');
$m->editions[1]->entries[5]->sell=93750;check(rejects(fn()=>F::verify(J::encode($m),J::hash($m))),'forged anomaly');
check(rejects(fn()=>F::verify($bytes,str_repeat('0',64))),'bad hash');
check(rejects(fn()=>F::verify($bytes.' ',$hash)),'noncanonical bytes');
check(J::encode(F::manifest())===$bytes,'no mutation of constant catalog');
if (!in_array('--pure-only',$argv,true)) {
    $root=dirname(__DIR__);$p=$root.'/docs/pw5-reconstruction/';
    $rc=file_get_contents($p.'v0.0K.6-ruleset-rc1.json');$evidence=file_get_contents($p.'v0.0C-economy-resources-stores.md');
    check(sha1('blob '.strlen($rc)."\0".$rc)===C::RC1_BLOB,'frozen RC1 bytes');
    check(sha1('blob '.strlen($evidence)."\0".$evidence)===C::EVIDENCE_BLOB,'pinned evidence bytes');
    $j=json_decode($rc,true,512,JSON_THROW_ON_ERROR);$rows=C::entries(C::JULY);
    check(count($j['historicalReference']['values']['catalogCents'])===count($rows),'RC1 catalog count');
    foreach ($j['historicalReference']['values']['catalogCents'] as $r) { check(array_intersect_key($rows[$r['resource']],$r)===$r,'exact RC1 price and sale restriction'); }
    check($j['live_activation']===false,'RC1 gate');
}
echo "PASS: $n catalog assertions; manifest SHA-256 $hash\n";
