<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('sessions', function (Blueprint $t): void {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary(); $t->mediumText('value'); $t->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t): void {
            $t->string('key')->primary(); $t->string('owner'); $t->integer('expiration');
        });
        Schema::create('jobs', function (Blueprint $t): void {
            $t->bigIncrements('id'); $t->string('queue')->index(); $t->longText('payload');
            $t->unsignedTinyInteger('attempts'); $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at'); $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $t): void {
            $t->id(); $t->string('uuid')->unique(); $t->text('connection'); $t->text('queue');
            $t->longText('payload'); $t->longText('exception'); $t->timestamp('failed_at')->useCurrent();
        });
    }
    public function down(): void
    {
        // Never drop player data. Lock first so no row can arrive between the check and the drop.
        DB::unprepared(<<<'SQL'
LOCK TABLE jobs, failed_jobs IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM jobs) OR EXISTS(SELECT 1 FROM failed_jobs)
 THEN RAISE EXCEPTION 'Queue data exists; forward migration required'; END IF;
END; $$;
SQL);
        foreach (['failed_jobs','jobs','cache_locks','cache','sessions'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
