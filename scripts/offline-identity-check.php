<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Identity/AccountPolicy.php';
use App\Domain\Identity\AccountPolicy as P;
$count = 0;
function check(bool $ok, string $name): void {
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL: '.$name); }
    ++$count;
}
check(P::login('Player_01') === 'player_01', 'normalized login');
foreach (['ab', ' player', 'player ', 'a-b', 'écho', 'Admin123', 'STAFF_team', 'root', str_repeat('a',33), "abc\0"] as $bad) {
    check(P::login($bad) === null, 'invalid or reserved login');
}
check(P::login(str_repeat('A',32)) === str_repeat('a',32), 'maximum login');
check(!P::validPassword('short'), 'short password');
check(!P::validPassword('passwordpassword'), 'local denylist');
check(!P::validPassword(str_repeat('x',1025)), 'byte limit');
check(!P::validPassword("long password abc\0"), 'NUL');
check(!P::validPassword("long password abc\xff"), 'invalid UTF-8');
check(P::validPassword(str_repeat('é',128)), '128 Unicode characters');
check(P::validPassword(str_repeat('a',1024)), '1024 byte boundary');
$pw = '  a long passphrase é  ';
$h = P::hash($pw); $h2 = P::hash($pw);
check($h !== $h2, 'unique salts');
check(password_get_info($h)['options'] === P::PASSWORD_OPTIONS, 'Argon2id costs');
check(P::verify($pw,$h), 'correct password');
check(!P::verify(trim($pw),$h), 'no trimming');
check(!P::verify('incorrect password',$h), 'wrong password');
check(!P::verify($pw,password_hash($pw,PASSWORD_BCRYPT)), 'reject alternate hash');
check(!password_needs_rehash($h,PASSWORD_ARGON2ID,P::PASSWORD_OPTIONS), 'rehash policy');
$long = str_repeat('é',128); $longHash = P::hash($long);
check(P::verify($long,$longHash) && !P::verify($long.'x',$longHash), 'long password not truncated');
check(P::sessionValid(100,100,7299), 'idle before boundary');
check(!P::sessionValid(100,100,7300), 'idle boundary');
check(P::sessionValid(100,86499,86499), 'absolute before boundary');
check(!P::sessionValid(100,86500,86500), 'absolute boundary');
check(!P::sessionValid(100,99,101), 'invalid issuance');
check(!P::sessionValid(100,110,109), 'clock regression');
check(P::window(899)===0 && P::window(900)===900 && P::window(1799)===900, 'window boundary');
echo "PASS: $count identity policy assertions\n";
