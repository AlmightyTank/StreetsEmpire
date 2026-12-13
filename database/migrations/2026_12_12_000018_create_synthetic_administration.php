<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='c81d5bfc98a08b18d3079c02b391aa6706a86bb7cf85ad36101f425ab61d9beb';
    private const DOWN_HASH='61511fda653547fef24ad162264b7ea016f19dfb23dca6ec99bdda0feca251cf';

    public function up(): void { $this->applySql('000018_administration_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000018_administration_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql!==false) { $sql=str_replace("\r\n","\n",$sql); }
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Administration migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
