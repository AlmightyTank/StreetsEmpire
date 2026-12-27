<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE FUNCTION se_ordinary_ledger_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e empire_events%ROWTYPE;
BEGIN
 IF NEW.turn_boundary<=OLD.turn_boundary THEN RETURN NEW; END IF;
 SELECT * INTO e FROM empire_events WHERE round_id=OLD.round_id AND empire_id=OLD.id AND revision=NEW.revision;
 IF NOT FOUND OR e.kind<>'ordinary_turns' OR e.boundary_before<>OLD.turn_boundary OR e.boundary_after<>NEW.turn_boundary
    OR e.intervals<>(NEW.turn_boundary-OLD.turn_boundary)/600
    OR e.intervals<>(e.occurred_epoch-OLD.turn_boundary)/600
    OR e.occurred_epoch>floor(extract(epoch from clock_timestamp()))::bigint
    OR e.discarded_turns<>2*e.intervals-(NEW.turns-OLD.turns)
    OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=OLD.round_id AND empire_id=OLD.id AND event_id=e.id
      AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=NEW.turns-OLD.turns)
    OR EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=OLD.round_id AND empire_id=OLD.id AND event_id=e.id AND asset_id<>'RES-002')
 THEN RAISE EXCEPTION 'Matching ordinary turn ledger required'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER ordinary_ledger_guard BEFORE UPDATE ON empires FOR EACH ROW EXECUTE FUNCTION se_ordinary_ledger_guard();
SQL);
    }

    public function down(): void
    {
        // Never drop player data. Lock first so no row can arrive between the check and the drop.
        DB::unprepared(<<<'SQL'
LOCK TABLE empires IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM empires)
 THEN RAISE EXCEPTION 'Empire data exists; forward migration required'; END IF;
END; $$;
SQL);
        DB::unprepared('DROP TRIGGER ordinary_ledger_guard ON empires; DROP FUNCTION se_ordinary_ledger_guard();');
    }
};
