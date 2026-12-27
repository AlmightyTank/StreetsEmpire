<?php
declare(strict_types=1);
namespace Tests\Support;

/** Runs jobs at the same moment in separate processes. Needs IsolatedSchema. */
trait Races
{
    private bool $overlapped=false;

    /**
     * Starts every contender, waits until all are connected and signed in, then releases them together.
     * Any exception in a contender fails the test. @return list<mixed> results in job order
     */
    private function race(array $jobs): array
    {
        $workers=[];
        try {
            foreach (array_values($jobs) as $i=>$job) {
                // Setup logins use their own addresses, so they never meet the attempt limit.
                static $address=0;$address++;
                // A malformed request ID would lose for the wrong reason and hide a real race.
                foreach ($job['args'] as $arg) {
                    if (is_string($arg) && str_starts_with($arg,'race-')) { self::assertGreaterThanOrEqual(16,strlen($arg),$arg); }
                }
                $job+=['ip'=>'10.9.'.intdiv($address,250).'.'.($address%250+1)];
                $p=proc_open([PHP_BINARY,__DIR__.'/race-worker.php',$this->schema,json_encode($job,JSON_THROW_ON_ERROR)],
                    [['pipe','r'],['pipe','w'],STDERR],$pipes);
                self::assertIsResource($p);
                stream_set_timeout($pipes[1],60);
                $workers[$i]=[$p,$pipes];
            }
            foreach ($workers as [$p,$pipes]) { self::assertSame("ready\n",fgets($pipes[1]),'Contender did not start.'); }
            foreach ($workers as [$p,$pipes]) { fwrite($pipes[0],"go\n"); }
            $out=[];
            foreach ($workers as $i=>[$p,$pipes]) {
                $line=fgets($pipes[1]);
                self::assertIsString($line,'Contender gave no result.');
                $out[$i]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
                self::assertNull($out[$i]['error'],$jobs[$i]['op'].': '.$out[$i]['error']);
            }
        } finally {
            foreach ($workers as [$p,$pipes]) { fclose($pipes[0]);fclose($pipes[1]);proc_terminate($p);proc_close($p); }
        }
        $spans=array_map(fn($o)=>[$o['from'],$o['to']],$out);sort($spans);
        for ($i=1;$i<count($spans);$i++) { if ($spans[$i][0]<$spans[$i-1][1]) { $this->overlapped=true; } }
        return array_column($out,'value');
    }
}
