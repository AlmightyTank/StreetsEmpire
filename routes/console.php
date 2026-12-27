<?php
declare(strict_types=1);
use App\Application\Rounds\LiveRoundService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('rounds:schedule {rules : File in rules/live} {--opens=now} {--starts=+7 days} {--ends=+35 days} {--closes= : When joining stops; the end of the round if left out} {--capacity=10000}', function (LiveRoundService $rounds): int {
    $name = basename((string) $this->argument('rules'));
    $json = is_file($path = base_path('rules/live/'.$name)) ? file_get_contents($path) : false;
    $times = array_map(fn (string $o) => strtotime((string) $this->option($o)), ['opens', 'starts', 'ends']);
    $closes = $this->option('closes') === null ? null : strtotime((string) $this->option('closes'));
    $capacity = filter_var($this->option('capacity'), FILTER_VALIDATE_INT);
    if ($json === false || in_array(false, $times, true) || $closes === false || $capacity === false) {
        $this->error('Unknown rules file, or a time or capacity that cannot be read.');
        return 1;
    }
    try { $id = $rounds->schedule($json, $times[0], $times[1], $times[2], $capacity, $closes); }
    catch (Illuminate\Database\UniqueConstraintViolationException) { $this->error('Another live round has not finished yet.'); return 1; }
    catch (InvalidArgumentException|LogicException $e) { $this->error($e->getMessage()); return 1; }
    $rounds->advanceDue();
    $this->info("Round $id scheduled. Starts ".gmdate('Y-m-d H:i', $times[1]).' UTC, ends '.gmdate('Y-m-d H:i', $times[2]).' UTC.');
    return 0;
})->purpose('Schedule a live round');

Artisan::command('rounds:advance', function (LiveRoundService $rounds): int {
    $this->info($rounds->advanceDue().' change(s) applied.');
    return 0;
})->purpose('Open, start and close live rounds that are due');

Schedule::command('rounds:advance')->everyMinute();
