<?php
declare(strict_types=1);
foreach (['CheckedAmount','RewardPolicy'] as $n) { require __DIR__.'/../app/Domain/Empire/'.$n.'.php'; }
require __DIR__.'/../app/Domain/Rounds/RoundPolicy.php';
require __DIR__.'/../app/Domain/Competition/EncounterPolicy.php';
require __DIR__.'/../app/Domain/Competition/OpponentPolicy.php';
use App\Domain\Competition\OpponentPolicy as P;
use App\Domain\Competition\EncounterPolicy as E;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Opponent check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
// Exhaust every page size with empty, single, exact, extra and multiple page populations.
for ($limit=1;$limit<=P::MAX_PAGE;$limit++) {
    for ($count=0;$count<=100;$count++) {
        $rows=[];for ($i=1;$i<=$count;$i++) { $rows[]=['id'=>$i*3,'revision'=>$i%7,'account_id'=>900+$i,'cash_cents'=>123,'turns'=>200,'password'=>'private']; }
        $after=0;$seen=[];
        do {
            $window=array_slice(array_values(array_filter($rows,fn($r)=>$r['id']>$after)),0,$limit+1);
            $page=P::page($window,$after,$limit);
            check(count($page['items'])<= $limit && !$page['settlement_allowed']);
            foreach ($page['items'] as $item) { check(array_keys($item)===['empire_id','revision'] && $item['empire_id']>$after);$seen[]=$item; }
            if ($page['next_after']!==null) { check($page['next_after']===end($page['items'])['empire_id'] && count($page['items'])===$limit);$after=$page['next_after']; }
        } while ($page['next_after']!==null);
        check($seen===array_map(fn($r)=>['empire_id'=>$r['id'],'revision'=>$r['revision']],$rows));
    }
}
foreach ([[-1,1],[0,0],[0,26],[0,PHP_INT_MAX]] as [$after,$limit]) { check(!P::validPage($after,$limit));check(rejects(fn()=>P::page([],$after,$limit))); }
foreach ([[['id'=>0,'revision'=>0]],[['id'=>1,'revision'=>-1]],[['id'=>'1','revision'=>0]],[['id'=>1,'revision'=>'0']],[['id'=>1]],[null],[['id'=>2,'revision'=>0],['id'=>1,'revision'=>0]],[['id'=>1,'revision'=>0],['id'=>1,'revision'=>0]],[2=>['id'=>1,'revision'=>0]]] as $bad) { check(rejects(fn()=>P::page($bad,0,2))); }
check(rejects(fn()=>P::page([['id'=>1,'revision'=>0],['id'=>2,'revision'=>0],['id'=>3,'revision'=>0]],0,1)));
check(P::page([['id'=>PHP_INT_MAX,'revision'=>PHP_INT_MAX]],PHP_INT_MAX-1,1)['next_after']===null);
check(rejects(fn()=>P::page([['id'=>1,'revision'=>0]],1,1)));
$a=['round'=>1,'id'=>1,'account'=>10,'active'=>true,'revision'=>4,'turns'=>2];$b=['round'=>1,'id'=>2,'account'=>20,'active'=>true,'revision'=>5,'turns'=>0];
$args=[1,'ACTIVE',100,200,150,100,$a,$b,'PVP-001','opponent-request-01',4,5,1];
check(P::preflight(...$args));
foreach (array_keys(E::CATEGORIES) as $cat) { for ($t=0;$t<=200;$t++) { for ($v=0;$v<=2;$v++) { $x=$args;$x[6]['turns']=$t;$x[8]=$cat;$x[12]=$v;$expected=$x;array_splice($expected,5,1);check(P::preflight(...$x)===E::eligible(...$expected)); } } }
foreach ([[0,0],[1,'CLOSING'],[2,-1],[3,100],[4,99],[4,200],[5,null],[5,99],[5,151],[8,'PVP-999'],[9,'short'],[10,3],[11,6],[12,-1]] as [$i,$v]) { $x=$args;$x[$i]=$v;check(!P::preflight(...$x)); }
foreach ([6,7] as $i) { foreach (['round'=>2,'id'=>0,'account'=>0,'active'=>false,'revision'=>0] as $key=>$v) { $x=$args;$x[$i][$key]=$v;check(!P::preflight(...$x)); } }
$x=$args;$x[7]['id']=1;check(!P::preflight(...$x));$x=$args;$x[7]['account']=10;check(!P::preflight(...$x));
check(!E::settlementAllowed());
echo "PASS: $n opponent discovery and preflight assertions\n";
