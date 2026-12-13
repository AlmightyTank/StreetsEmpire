<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='3b1e4b300d7226a3ef1c2870c20921c8d9fcba1ef72103ab8883c9806101a587';
    private const DOWN_HASH='f4d299fea36cae22b4b00b68dee62a902b8b5e751af1a361d36d13e407d13e6b';

    public function up(): void { $this->applySql('000016_alliance_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000016_alliance_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql!==false) { $sql=str_replace("\r\n","\n",$sql); }
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Alliance migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
