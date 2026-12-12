<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='3a2d39102e78c7747a3e051ba48e3b322d17ef36961d74915261031b55eddea4';
    private const DOWN_HASH='61511fda653547fef24ad162264b7ea016f19dfb23dca6ec99bdda0feca251cf';

    public function up(): void { $this->applySql('000018_administration_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000018_administration_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Administration migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
