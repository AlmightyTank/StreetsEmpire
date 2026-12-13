<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='19944f844e15405378fa75c08f6e347a06ec4632e5480309de883a1b5c7eee8c';
    private const DOWN_HASH='5f7b23117f24a4dcc47bd995acdab66c69e25121975ed59b50d9c9cdf39dbb29';

    public function up(): void { $this->applySql('000019_visibility_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000019_visibility_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql!==false) { $sql=str_replace("\r\n","\n",$sql); }
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Visibility migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
