<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds live rules and rounds beside the test-only ones. Storage guards now depend on the kind of round:
 * live rounds may run in any database, test-only rounds still only in the disposable test database.
 */
return new class extends Migration {
    private const OLD="current_database()<>'streetsempire_test'";

    public function up(): void
    {
        $this->constraints("'reference','synthetic','live'"," OR (kind='live' AND edition='streetsempire')","'synthetic','live'",1000);
        DB::unprepared(<<<'SQL'
-- One unfinished live round at a time.
CREATE UNIQUE INDEX rounds_one_live_idx ON rounds(ruleset_kind) WHERE ruleset_kind='live' AND state NOT IN ('FINALIZED','ARCHIVED');
CREATE FUNCTION se_storage_denied(rid bigint) RETURNS boolean LANGUAGE sql STABLE AS $$
 SELECT current_database()<>'streetsempire_test' AND NOT EXISTS(SELECT 1 FROM rounds WHERE id=rid AND ruleset_kind='live');
$$;
CREATE FUNCTION se_round_kind_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.ruleset_kind<>'live' AND current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Test-only rules cannot run here'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER rounds_kind_guard BEFORE INSERT ON rounds FOR EACH ROW EXECUTE FUNCTION se_round_kind_guard();
SQL);
        $this->swapGuards(self::OLD,'se_storage_denied(NEW.round_id)');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
LOCK TABLE rulesets, rounds IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM rulesets WHERE kind='live') OR EXISTS(SELECT 1 FROM rounds WHERE ruleset_kind='live')
 THEN RAISE EXCEPTION 'Live round data exists; forward migration required'; END IF;
END; $$;
DROP TRIGGER rounds_kind_guard ON rounds;
DROP FUNCTION se_round_kind_guard();
DROP INDEX rounds_one_live_idx;
-- Fifteen-minute counters, not player data.
DELETE FROM account_login_buckets;
SQL);
        $this->swapGuards('se_storage_denied(NEW.round_id)',self::OLD);
        DB::unprepared('DROP FUNCTION se_storage_denied(bigint);');
        $this->constraints("'reference','synthetic'",'',"'synthetic'",30);
    }

    private function constraints(string $kinds,string $edition,string $roundKinds,int $attempts): void
    {
        foreach ([['rulesets','%kind%'],['rounds','%ruleset_kind%'],['account_login_buckets','%attempts%']] as [$table,$like]) {
            $found=DB::select("select conname from pg_constraint where conrelid=to_regclass(?) and contype='c' and pg_get_constraintdef(oid) like ?",[$table,$like]);
            if (count($found)!==($table==='rulesets'?2:1)) { throw new \LogicException("Unexpected constraints on $table."); }
            foreach ($found as $c) { DB::statement("ALTER TABLE $table DROP CONSTRAINT \"{$c->conname}\""); }
        }
        DB::unprepared("
ALTER TABLE rulesets ADD CONSTRAINT rulesets_kind_check CHECK (kind IN ($kinds)),
 ADD CONSTRAINT rulesets_edition_check CHECK ((kind='reference' AND edition='pw5-july-2001') OR (kind='synthetic' AND edition='synthetic-only')$edition);
ALTER TABLE rounds ADD CONSTRAINT rounds_ruleset_kind_check CHECK (ruleset_kind IN ($roundKinds));
ALTER TABLE account_login_buckets ADD CONSTRAINT account_bucket_check CHECK (bucket_key COLLATE \"C\" ~ '^[0-9a-f]{64}$' AND window_start >= 0 AND attempts BETWEEN 0 AND $attempts);");
    }

    /** Rewrites one condition inside the existing guard functions and leaves the rest of each untouched. */
    private function swapGuards(string $from,string $to): void
    {
        $guards=DB::select("select p.oid, p.proname, pg_get_functiondef(p.oid) as def from pg_proc p
            where p.pronamespace=current_schema()::regnamespace and p.prokind='f' and p.prorettype='trigger'::regtype
              and p.proname<>'se_round_kind_guard' and strpos(p.prosrc,?)>0",[$from]);
        if (count($guards)<5) { throw new \LogicException('Storage guards not found.'); }
        foreach ($guards as $g) { DB::unprepared(str_replace($from,$to,$g->def)); }
    }
};
