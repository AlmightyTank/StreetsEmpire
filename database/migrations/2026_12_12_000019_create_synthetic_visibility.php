<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='74845cc874e9db4e12ca363e1755ca48778cb25ade630327d621a90c7e488f98';
    private const DOWN_HASH='5f7b23117f24a4dcc47bd995acdab66c69e25121975ed59b50d9c9cdf39dbb29';

    public function up(): void { $this->applySql('000019_visibility_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000019_visibility_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Visibility migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
