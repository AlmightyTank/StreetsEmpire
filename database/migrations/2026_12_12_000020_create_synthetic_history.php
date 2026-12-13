<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='e38da9c9ef96b87c3269bf9c1600e24a73c468e6e2127be95fbb755ca31ff53e';
    private const DOWN_HASH='6484ad9ab8daac4eb6ead06677ba9364a1ba145b408a65e9fa5196209905541a';

    public function up(): void { $this->applySql('000020_history_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000020_history_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql!==false) { $sql=str_replace("\r\n","\n",$sql); }
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('History migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
