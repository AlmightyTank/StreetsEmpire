<?php
declare(strict_types=1);
/**
 * One contender in ConcurrencyTest: its own process and database connection.
 * argv: isolated schema name, JSON job {op, args, as?, ip}. Waits for "go" on stdin before acting.
 */
use App\Application\Alliance\AdministrationService;
use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\InvitationService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\SaleService;
use App\Application\Empire\ScoutService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\JoinService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI!=='cli') { exit(1); }
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$schema=$argv[1]??'';
if (preg_match('/\Ase_iso_[0-9a-f]{12}\z/D',$schema)!==1) { throw new RuntimeException('Isolated schema required.'); }
config(['database.connections.pgsql.search_path'=>$schema]);
$rules=new RulesetStore();$rules->requireTestDatabase();
app('session')->driver()->start();
$job=json_decode($argv[2]??'',true,16,JSON_THROW_ON_ERROR);
$auth=new AuthenticationService();
if (isset($job['as']) && !$auth->login($job['as'],'a long local passphrase',$job['ip'])) { throw new RuntimeException('Setup login failed.'); }
$run=match($job['op']) {
    'login'=>fn(...$a)=>$auth->login(...$a),
    'register'=>fn(...$a)=>(new AccountService())->register(...$a),
    'join'=>fn(...$a)=>(new JoinService($rules))->join(...$a),
    'reserve'=>fn(...$a)=>(new RoundService($rules))->reserveSynthetic(...$a),
    'buy'=>fn(...$a)=>(new PurchaseService($rules,$auth))->buy(...$a),
    'sell'=>fn(...$a)=>(new SaleService($rules,$auth))->sell(...$a),
    'scout'=>fn(...$a)=>(new ScoutService($rules,$auth))->scout(...$a),
    'issue'=>fn(...$a)=>(new InvitationService($rules,$auth))->issue(...$a),
    'resolve'=>fn(...$a)=>(new InvitationService($rules,$auth))->resolve(...$a),
    'member'=>fn(...$a)=>(new AllianceFoundationService($rules,$auth))->appendFixture(...$a),
    'remove'=>fn(...$a)=>(new AdministrationService($rules,$auth))->remove(...$a),
};
DB::selectOne('select 1');
echo "ready\n";
if (fgets(STDIN)!=="go\n") { exit(1); }
$from=microtime(true);$value=null;$error=null;
try { $value=$run(...$job['args']); }
catch (Throwable $e) { $error=$e::class.' '.$e->getCode().' '.$e->getMessage(); }
echo json_encode(['value'=>$value,'error'=>$error,'from'=>$from,'to'=>microtime(true)],JSON_THROW_ON_ERROR)."\n";
