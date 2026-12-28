<?php
declare(strict_types=1);
/**
 * Compares character types over a 28-day round. Usage: php scripts/simulate-character-types.php [rules file]
 * Economy only, using average results of the current formulas. Attack, defence and spying have no formulas yet (v0.4).
 */
$rules = json_decode(file_get_contents(__DIR__.'/../rules/live/'.basename($argv[1] ?? 'SE-LIVE-0003.json')), true, 16, JSON_THROW_ON_ERROR);
$run = function (int $income, int $recruiting, bool $make) use ($rules): array {
    $cash = $rules['initial']['cashCents'] / 100; $crew = $enforcers = $goods = 1.0;
    $keep = 1 - $rules['initial']['payoutPercent'] / 100;
    for ($i = 0; $i < 28 * 6; $i++) {                       // 288 turns a day in six visits
        foreach ([[$make ? 32 : 48, true], [$make ? 16 : 0, false]] as [$turns, $scout]) {
            $cash += $crew * $turns * 2.5 * (1 + $income / 100) * $keep;
            $need = 0.1 * $crew * $turns;                   // supplies at $1, goods at $10
            $cash -= $need + 0.1 * $enforcers * $turns * 2; // beverages at $2
            if (!$scout) { $goods += $enforcers * $turns; }
            $used = min($goods, $need); $goods -= $used; $cash -= ($need - $used) * 10;
            if ($scout) { $crew += 0.52 * $turns * (1 + $recruiting / 100); $enforcers += 0.15 * $turns * (1 + $recruiting / 100); }
        }
    }
    return [$cash, $crew + $enforcers];
};
foreach (['Makes own goods' => true, 'Buys goods' => false] as $style => $make) {
    $base = $run(0, 0, $make);
    printf("%s (no type: $%s, %s people)\n", $style, number_format($base[0]), number_format($base[1]));
    foreach ($rules['characters'] as $t) {
        $x = $run($t['percent']['income'], $t['percent']['recruiting'], $make);
        printf("  %-10s cash %+6.1f%%  people %+5.1f%%\n", $t['name'], 100 * ($x[0] / $base[0] - 1), 100 * ($x[1] / $base[1] - 1));
    }
}
