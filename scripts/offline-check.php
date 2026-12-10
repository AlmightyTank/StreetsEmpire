<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Rules/ActivationGate.php';
$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents($root.'/rules/reference/pw5-july-2001.json'), true, 512, JSON_THROW_ON_ERROR);
$gate = new App\Domain\Rules\ActivationGate();
if ($gate->allowsLiveRound($manifest) || $gate->allowsLiveRound(['live_activation'=>true])) {
    fwrite(STDERR, "FAIL: live activation gate\n"); exit(1);
}
$composer = json_decode(file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (($composer['require']['laravel/framework'] ?? null) !== '13.46.0' || is_dir($root.'/.github/workflows')) {
    fwrite(STDERR, "FAIL: framework pin or unexpected workflow\n"); exit(1);
}
echo "PASS: foundation activation gate, manifest JSON, framework pin, no workflow directory\n";
