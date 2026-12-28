<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the empire name and character type, chosen when joining and fixed for the round. */
return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Empty only for empires created before this version and for test-only rounds.
ALTER TABLE empires ADD COLUMN name varchar(24) CHECK (name COLLATE "C" ~ '^[A-Za-z0-9]([A-Za-z0-9 ''-]*[A-Za-z0-9])?$'),
 ADD COLUMN name_key varchar(24) GENERATED ALWAYS AS (lower(regexp_replace(name,'[^A-Za-z0-9]','','g') COLLATE "C")) STORED CHECK (length(name_key)>=3),
 ADD COLUMN character_type varchar(8);
CREATE UNIQUE INDEX empires_name_idx ON empires(round_id,name_key);

CREATE FUNCTION se_character_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE types jsonb;
BEGIN
 IF NOT se_live_round(NEW.round_id) THEN
  IF NEW.name IS NOT NULL OR NEW.character_type IS NOT NULL THEN RAISE EXCEPTION 'Test-only empires have no character'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.name IS NULL THEN RAISE EXCEPTION 'Empire name required'; END IF;
 types := se_live_rules(NEW.round_id)->'characters';
 IF (types IS NULL AND NEW.character_type IS NOT NULL) OR (types IS NOT NULL AND (NEW.character_type IS NULL OR NOT types ? NEW.character_type))
 THEN RAISE EXCEPTION 'Character type is not in the round rules'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER character_guard BEFORE INSERT ON empires FOR EACH ROW EXECUTE FUNCTION se_character_guard();

-- Stays in force when later versions allow other changes to an empire.
CREATE FUNCTION se_character_fixed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'Empire name and type are fixed for the round'; END;
$$;
CREATE TRIGGER character_fixed BEFORE UPDATE ON empires FOR EACH ROW
 WHEN (ROW(OLD.name,OLD.character_type) IS DISTINCT FROM ROW(NEW.name,NEW.character_type)) EXECUTE FUNCTION se_character_fixed();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
LOCK TABLE rounds, empires IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM rounds WHERE ruleset_kind='live')
 THEN RAISE EXCEPTION 'Live round data exists; forward migration required'; END IF;
END; $$;
DROP TRIGGER character_fixed ON empires; DROP FUNCTION se_character_fixed();
DROP TRIGGER character_guard ON empires; DROP FUNCTION se_character_guard();
DROP INDEX empires_name_idx;
ALTER TABLE empires DROP COLUMN character_type, DROP COLUMN name_key, DROP COLUMN name;
SQL);
    }
};
