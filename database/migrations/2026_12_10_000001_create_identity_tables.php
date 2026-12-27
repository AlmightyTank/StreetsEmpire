<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t): void {
            $t->id();
            $t->string('login_key',32)->unique();
            $t->string('display_name',32);
            $t->string('password',255);
            $t->string('status',16)->default('active');
            $t->bigInteger('credential_version')->default(1);
            $t->timestampsTz();
        });
        DB::statement(<<<'SQL'
ALTER TABLE accounts ADD CONSTRAINT accounts_identity_check CHECK (
    login_key COLLATE "C" ~ '^[a-z0-9][a-z0-9_]{2,31}$'
    AND login_key COLLATE "C" !~ '^(admin|administrator|moderator|staff|operator|support|system|streetsempire|root|official)'
    AND display_name COLLATE "C" ~ '^[A-Za-z0-9][A-Za-z0-9_]{2,31}$'
    AND lower(display_name COLLATE "C") = login_key
    AND status IN ('active','suspended') AND credential_version >= 1
)
SQL);
        Schema::create('account_sessions', function (Blueprint $t): void {
            $t->string('session_hash',64)->primary();
            $t->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->bigInteger('credential_version');
            $t->bigInteger('issued_at');
            $t->bigInteger('last_seen_at')->index();
            $t->index('account_id');
        });
        DB::statement("ALTER TABLE account_sessions ADD CONSTRAINT account_session_check CHECK (session_hash COLLATE \"C\" ~ '^[0-9a-f]{64}$' AND credential_version >= 1 AND issued_at >= 0 AND last_seen_at >= issued_at)");
        Schema::create('account_login_buckets', function (Blueprint $t): void {
            $t->string('bucket_key',64)->primary();
            $t->bigInteger('window_start')->index();
            $t->integer('attempts');
        });
        DB::statement("ALTER TABLE account_login_buckets ADD CONSTRAINT account_bucket_check CHECK (bucket_key COLLATE \"C\" ~ '^[0-9a-f]{64}$' AND window_start >= 0 AND attempts BETWEEN 0 AND 30)");
    }
    public function down(): void
    {
        // Never drop player data. Lock first so no row can arrive between the check and the drop.
        DB::unprepared(<<<'SQL'
LOCK TABLE accounts IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM accounts)
 THEN RAISE EXCEPTION 'Account data exists; forward migration required'; END IF;
END; $$;
SQL);
        Schema::dropIfExists('account_login_buckets');
        Schema::dropIfExists('account_sessions');
        Schema::dropIfExists('accounts');
    }
};
