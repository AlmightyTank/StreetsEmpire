<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const UP_HASH='9fd31dc775e4eaa85d01b17e288efa60de9f0329de2a934eb5f7b79e68ffe3a2';
    private const DOWN_HASH='fb1236ecfa6a2a43bcf2ef2fbd5486c86b3176371681585948fd481c284190dd';

    public function up(): void { $this->applySql('000017_invitation_up.sql',self::UP_HASH); }
    public function down(): void { $this->applySql('000017_invitation_down.sql',self::DOWN_HASH); }

    private function applySql(string $file,string $hash): void
    {
        $path=__DIR__.'/../sql/'.$file;
        $sql=is_file($path)?file_get_contents($path):false;
        if ($sql!==false) { $sql=str_replace("\r\n","\n",$sql); }
        if ($sql===false || !hash_equals($hash,hash('sha256',$sql))) {
            throw new \LogicException('Invitation migration checksum mismatch.');
        }
        DB::unprepared($sql);
    }
};
