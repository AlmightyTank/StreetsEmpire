<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets players join live rounds, before or after the start, and gives each one an empire.
 * Starting resources are checked against the round's own published rules, never against numbers written here.
 * Live empires cannot change after creation until v0.2G adds actions.
 */
return new class extends Migration {
    private const DENIED='IF se_storage_denied(NEW.round_id)';
    private const ON_TIME='AND now_at<OLD.ends_at)';
    private const CATCH_UP="AND (now_at<OLD.ends_at OR OLD.ruleset_kind='live'))";
    private const SKIP='IF se_live_round(NEW.round_id) THEN RETURN NEW; END IF; ';

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Live rounds may keep sign-up open after the start. Test-only rounds keep the old rule.
ALTER TABLE rounds DROP CONSTRAINT rounds_check, ADD CONSTRAINT rounds_check CHECK (
 registration_opens_at>=to_timestamp(0) AND registration_opens_at<registration_closes_at AND starts_at<ends_at AND ends_at<=to_timestamp(253402300799)
 AND registration_opens_at<=starts_at AND registration_closes_at<=(CASE WHEN ruleset_kind='live' THEN ends_at ELSE starts_at END));
-- The limit comes from each round's rules. This is only the most any rules may allow.
ALTER TABLE empires DROP CONSTRAINT empires_turns_check, ADD CONSTRAINT empires_turns_check CHECK (turns BETWEEN 0 AND 10000);
-- An empire created before the start has its first turn period begin at the start.
ALTER TABLE empire_events DROP CONSTRAINT empire_events_check, ADD CONSTRAINT empire_events_check
 CHECK (boundary_after>=boundary_before AND (boundary_after<=occurred_epoch OR kind='initialize'));
-- A finished round waiting for final standings no longer blocks the next one.
DROP INDEX rounds_one_live_idx;
CREATE UNIQUE INDEX rounds_one_live_idx ON rounds(ruleset_kind) WHERE ruleset_kind='live' AND state IN ('SCHEDULED','REGISTRATION','ACTIVE');

CREATE FUNCTION se_live_round(rid bigint) RETURNS boolean LANGUAGE sql STABLE AS $$
 SELECT EXISTS(SELECT 1 FROM rounds WHERE id=rid AND ruleset_kind='live');
$$;
CREATE FUNCTION se_live_rules(rid bigint) RETURNS jsonb LANGUAGE sql STABLE AS $$
 SELECT s.canonical_manifest::jsonb FROM rounds r JOIN rulesets s ON s.id=r.ruleset_id WHERE r.id=rid AND r.ruleset_kind='live';
$$;

CREATE OR REPLACE FUNCTION se_reservation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; a_status text; now_at timestamptz;
BEGIN
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT status INTO a_status FROM accounts WHERE id=NEW.account_id FOR UPDATE;
 now_at := clock_timestamp();
 IF a_status IS DISTINCT FROM 'active'
    OR NOT (r.state='REGISTRATION' OR (r.state='ACTIVE' AND r.ruleset_kind='live'))
    OR now_at<r.registration_opens_at OR now_at>=r.registration_closes_at
    OR (SELECT count(*) FROM round_registrations WHERE round_id=r.id)>=r.capacity
 THEN RAISE EXCEPTION 'Reservation denied'; END IF;
 NEW.reserved_at := now_at;
 RETURN NEW;
END;
$$;

CREATE FUNCTION se_live_empire_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; i jsonb; step bigint; now_epoch bigint; start_epoch bigint; due bigint;
BEGIN
 IF NOT se_live_round(NEW.round_id) THEN RETURN NEW; END IF;
 IF TG_OP='UPDATE' THEN RAISE EXCEPTION 'Live empire actions are not enabled'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 i := se_live_rules(r.id)->'initial';
 step := (se_live_rules(r.id) #>> '{ordinaryTurns,intervalSeconds}')::bigint;
 now_epoch := floor(extract(epoch from clock_timestamp()))::bigint;
 start_epoch := extract(epoch from r.starts_at)::bigint;
 due := start_epoch + greatest(0,(now_epoch-start_epoch)/step)*step;
 IF r.state NOT IN ('REGISTRATION','ACTIVE') OR now_epoch>=extract(epoch from r.registration_closes_at)
 THEN RAISE EXCEPTION 'Live empire creation closed'; END IF;
 -- The clock may pass one boundary between the service's reading and this one.
 IF NEW.turn_boundary<>due AND NOT (NEW.turn_boundary=due-step AND NEW.turn_boundary>=start_epoch)
 THEN RAISE EXCEPTION 'Invalid first turn boundary'; END IF;
 IF NEW.revision<>0 OR NEW.cash_cents<>(i->>'cashCents')::bigint OR NEW.turns<>(i->>'turns')::int OR NEW.city_id<>i->>'city'
    OR NEW.payout_percent<>(i->>'payoutPercent')::int OR NEW.crew_morale<>(i->>'crewMorale')::int OR NEW.enforcer_morale<>(i->>'enforcerMorale')::int
 THEN RAISE EXCEPTION 'Starting resources differ from the round rules'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER live_empire_guard BEFORE INSERT OR UPDATE ON empires FOR EACH ROW EXECUTE FUNCTION se_live_empire_guard();

CREATE FUNCTION se_live_event_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.kind<>'initialize' AND se_live_round(NEW.round_id) THEN RAISE EXCEPTION 'Live empire actions are not enabled'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER live_event_guard BEFORE INSERT ON empire_events FOR EACH ROW EXECUTE FUNCTION se_live_event_guard();

CREATE FUNCTION se_live_inventory_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT se_live_round(NEW.round_id) THEN RETURN NEW; END IF;
 IF NEW.quantity IS DISTINCT FROM (se_live_rules(NEW.round_id) #>> ARRAY['initial','stock',NEW.resource_id])::bigint
 THEN RAISE EXCEPTION 'Starting resources differ from the round rules'; END IF;
 RETURN NEW;
END;
$$;
-- Updates and deletions of live stock are already refused by the existing inventory guard.
CREATE TRIGGER live_inventory_guard BEFORE INSERT ON empire_inventory FOR EACH ROW EXECUTE FUNCTION se_live_inventory_guard();

-- Checked at commit: an empire cannot exist without all its stock and a ledger entry for every starting amount.
CREATE FUNCTION se_live_empire_complete() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE ev bigint; stock bigint; matched bigint; total bigint;
BEGIN
 IF NOT se_live_round(NEW.round_id) THEN RETURN NULL; END IF;
 SELECT id INTO ev FROM empire_events WHERE round_id=NEW.round_id AND empire_id=NEW.id AND revision=0 AND kind='initialize'
  AND boundary_before=NEW.turn_boundary AND boundary_after=NEW.turn_boundary;
 SELECT count(*) INTO stock FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id;
 SELECT count(*) INTO total FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id;
 SELECT count(*) INTO matched FROM empire_asset_deltas d
  JOIN (SELECT resource_id AS asset,quantity FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id
        UNION ALL VALUES ('RES-001',NEW.cash_cents),('RES-002',NEW.turns::bigint)) a ON a.asset=d.asset_id
  WHERE d.round_id=NEW.round_id AND d.empire_id=NEW.id AND d.event_id=ev AND d.before_amount=0 AND d.after_amount=a.quantity;
 IF ev IS NULL OR stock<>11 OR total<>13 OR matched<>13 THEN RAISE EXCEPTION 'Incomplete live empire'; END IF;
 RETURN NULL;
END;
$$;
CREATE CONSTRAINT TRIGGER live_empire_complete AFTER INSERT ON empires DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION se_live_empire_complete();
SQL);
        $this->swap('se_empire_reward_guard',self::DENIED,self::SKIP.self::DENIED,1);
        // A live round missed while the scheduler was off can still move on to closing, instead of blocking the next one.
        $this->swap('se_round_guard',self::ON_TIME,self::CATCH_UP,2);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
LOCK TABLE rounds, round_registrations, empires, empire_events, empire_inventory IN ACCESS EXCLUSIVE MODE;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM rounds WHERE ruleset_kind='live')
 THEN RAISE EXCEPTION 'Live round data exists; forward migration required'; END IF;
END; $$;
SQL);
        $this->swap('se_round_guard',self::CATCH_UP,self::ON_TIME,2);
        $this->swap('se_empire_reward_guard',self::SKIP.self::DENIED,self::DENIED,1);
        DB::unprepared(<<<'SQL'
DROP TRIGGER live_empire_complete ON empires; DROP FUNCTION se_live_empire_complete();
DROP TRIGGER live_inventory_guard ON empire_inventory; DROP FUNCTION se_live_inventory_guard();
DROP TRIGGER live_event_guard ON empire_events; DROP FUNCTION se_live_event_guard();
DROP TRIGGER live_empire_guard ON empires; DROP FUNCTION se_live_empire_guard();
DROP FUNCTION se_live_rules(bigint); DROP FUNCTION se_live_round(bigint);
CREATE OR REPLACE FUNCTION se_reservation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; a_status text; now_at timestamptz;
BEGIN
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT status INTO a_status FROM accounts WHERE id=NEW.account_id FOR UPDATE;
 now_at := clock_timestamp();
 IF a_status IS DISTINCT FROM 'active' OR r.state<>'REGISTRATION'
    OR now_at<r.registration_opens_at OR now_at>=r.registration_closes_at
    OR (SELECT count(*) FROM round_registrations WHERE round_id=r.id)>=r.capacity
 THEN RAISE EXCEPTION 'Reservation denied'; END IF;
 NEW.reserved_at := now_at;
 RETURN NEW;
END;
$$;
DROP INDEX rounds_one_live_idx;
CREATE UNIQUE INDEX rounds_one_live_idx ON rounds(ruleset_kind) WHERE ruleset_kind='live' AND state NOT IN ('FINALIZED','ARCHIVED');
ALTER TABLE empire_events DROP CONSTRAINT empire_events_check, ADD CONSTRAINT empire_events_check CHECK (boundary_after>=boundary_before AND boundary_after<=occurred_epoch);
ALTER TABLE empires DROP CONSTRAINT empires_turns_check, ADD CONSTRAINT empires_turns_check CHECK (turns BETWEEN 0 AND 200);
ALTER TABLE rounds DROP CONSTRAINT rounds_check, ADD CONSTRAINT rounds_check CHECK (registration_opens_at>=to_timestamp(0) AND registration_opens_at<registration_closes_at
 AND registration_closes_at<=starts_at AND starts_at<ends_at AND ends_at<=to_timestamp(253402300799));
SQL);
    }

    /** Changes one condition inside an existing guard and leaves the rest untouched. */
    private function swap(string $guard,string $from,string $to,int $times): void
    {
        $def=DB::selectOne("select pg_get_functiondef(p.oid) as def from pg_proc p where p.pronamespace=current_schema()::regnamespace and p.proname=?",[$guard])?->def??'';
        if (substr_count($def,$from)!==$times) { throw new \LogicException("Unexpected guard: $guard."); }
        DB::unprepared(str_replace($from,$to,$def));
    }
};
