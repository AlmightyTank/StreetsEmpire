<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE empire_income_receipts (
 round_id bigint NOT NULL, empire_id bigint NOT NULL, event_id bigint NOT NULL,
 pre_crew bigint NOT NULL CHECK(pre_crew>=0),
 spent_turns integer NOT NULL CHECK(spent_turns BETWEEN 1 AND 200),
 payout_percent smallint NOT NULL CHECK(payout_percent BETWEEN 1 AND 99),
 rate_cents integer NOT NULL CHECK(rate_cents=250),
 gross_cents bigint NOT NULL CHECK(gross_cents>=0),
 crew_share_cents bigint NOT NULL CHECK(crew_share_cents>=0),
 retained_cents bigint NOT NULL CHECK(retained_cents>=0),
 cash_before bigint NOT NULL CHECK(cash_before>=0),
 cash_after bigint NOT NULL CHECK(cash_after>=0),
 PRIMARY KEY(round_id,empire_id,event_id),
 FOREIGN KEY(round_id,empire_id,event_id) REFERENCES empire_scout_receipts(round_id,empire_id,event_id),
 CHECK(gross_cents::numeric=pre_crew::numeric*spent_turns*rate_cents),
 CHECK(crew_share_cents::numeric=floor(gross_cents::numeric*payout_percent/100)),
 CHECK(retained_cents=gross_cents-crew_share_cents),
 CHECK(cash_after::numeric=cash_before::numeric+retained_cents)
);
CREATE TRIGGER empire_income_receipts_immutable BEFORE UPDATE OR DELETE ON empire_income_receipts FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE OR REPLACE FUNCTION se_empire_reward_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; v_revision text; now_epoch bigint; start_epoch bigint; x record; l synthetic_login_events%ROWTYPE; inc empire_income_receipts%ROWTYPE;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Empire deletion disabled'; END IF;
 IF current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Synthetic empire storage only'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 now_epoch := floor(extract(epoch from clock_timestamp()))::bigint;
 start_epoch := extract(epoch from r.starts_at)::bigint;
 IF v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-EMPIRE-01','SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01') OR r.state<>'ACTIVE'
   OR now_epoch<start_epoch OR now_epoch>=extract(epoch from r.ends_at)
   OR NEW.turn_boundary<start_epoch OR NEW.turn_boundary>now_epoch OR (NEW.turn_boundary-start_epoch)%600<>0
 THEN RAISE EXCEPTION 'Empire round fence denied'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.revision<>0 OR NEW.turn_boundary<>start_epoch OR NEW.cash_cents<>10000 OR NEW.turns<>0
     OR NEW.payout_percent<>35 OR NEW.crew_morale<>100 OR NEW.enforcer_morale<>100
  THEN RAISE EXCEPTION 'Invalid synthetic initialization'; END IF;
  RETURN NEW;
 END IF;
 IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.crew_morale,NEW.enforcer_morale)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.crew_morale,OLD.enforcer_morale)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Immutable empire state or stale revision'; END IF;
 IF NEW.turn_boundary>OLD.turn_boundary THEN
  IF NEW.cash_cents<>OLD.cash_cents OR NEW.payout_percent<>OLD.payout_percent OR NEW.turns<>least(200,OLD.turns+2*((NEW.turn_boundary-OLD.turn_boundary)/600))
  THEN RAISE EXCEPTION 'Invalid ordinary reconciliation'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.turn_boundary<>OLD.turn_boundary OR v_revision NOT IN ('SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01') THEN RAISE EXCEPTION 'Reward policy unavailable'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01') AND EXISTS (SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary
  INTO x FROM empire_scout_receipts q JOIN empire_events e ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
  IF NOT FOUND OR x.event_kind<>'scout' OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary
     OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
     OR NEW.turns<>OLD.turns-x.spent_turns OR NEW.payout_percent<>OLD.payout_percent
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=-x.spent_turns)
     OR (SELECT count(*) FROM empire_asset_deltas d JOIN empire_inventory i ON i.round_id=d.round_id AND i.empire_id=d.empire_id AND i.resource_id=d.asset_id
         WHERE d.round_id=NEW.round_id AND d.empire_id=NEW.id AND d.event_id=x.event_id AND i.quantity=d.after_amount
         AND ((d.asset_id='RES-003' AND d.delta=x.crew_recruited) OR (d.asset_id='RES-004' AND d.delta=x.enforcers_recruited)))<>2
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>(CASE WHEN v_revision='SE-SYNTHETIC-INCOME-01' THEN 4 ELSE 3 END)
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Scouting ledger mismatch'; END IF;
  IF v_revision='SE-SYNTHETIC-INCOME-01' THEN
   SELECT * INTO inc FROM empire_income_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id;
   IF NOT FOUND OR inc.spent_turns<>x.spent_turns OR inc.payout_percent<>OLD.payout_percent
      OR inc.cash_before<>OLD.cash_cents OR inc.cash_after<>NEW.cash_cents
      OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-003' AND before_amount=inc.pre_crew)
      OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-001' AND before_amount=OLD.cash_cents AND after_amount=NEW.cash_cents AND delta=inc.retained_cents)
   THEN RAISE EXCEPTION 'Income ledger mismatch'; END IF;
  ELSE
   IF NEW.cash_cents<>OLD.cash_cents OR EXISTS(SELECT 1 FROM empire_income_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)
   THEN RAISE EXCEPTION 'Income policy unavailable'; END IF;
  END IF;
  RETURN NEW;
 END IF;
 IF NEW.cash_cents<>OLD.cash_cents THEN RAISE EXCEPTION 'Cash change outside income settlement'; END IF;
 SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary,e.intervals AS event_intervals
 INTO x FROM empire_reward_receipts q JOIN empire_events e
 ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
 WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
 IF NOT FOUND OR x.turn_before<>OLD.turns OR x.turn_after<>NEW.turns
    OR x.payout_before<>OLD.payout_percent OR x.payout_after<>NEW.payout_percent
    OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary OR x.event_intervals<>0
    OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
    OR x.event_kind<>(CASE x.kind WHEN 'inactivity' THEN 'reward_inactivity' WHEN 'poll' THEN 'reward_poll' ELSE 'payout_preference' END)
 THEN RAISE EXCEPTION 'Matching reward receipt required'; END IF;
 IF EXISTS(SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id) THEN RAISE EXCEPTION 'Conflicting command request'; END IF;
 IF x.kind='inactivity' THEN
  SELECT * INTO l FROM synthetic_login_events WHERE id=x.login_event_id AND account_id=NEW.account_id;
  IF NOT FOUND OR l.previous_login_epoch IS NULL OR l.login_epoch-l.previous_login_epoch<21600
     OR l.login_epoch<>x.eligible_epoch OR l.login_epoch<start_epoch OR l.login_epoch>x.occurred_epoch
     OR EXISTS(SELECT 1 FROM synthetic_login_events WHERE account_id=NEW.account_id AND id>l.id)
  THEN RAISE EXCEPTION 'Inactivity evidence denied'; END IF;
 ELSE
  IF x.eligible_epoch<>x.occurred_epoch THEN RAISE EXCEPTION 'Invalid reward eligibility time'; END IF;
 END IF;
 IF x.kind<>'payout' THEN
  IF NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id
      AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=x.granted)
     OR EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id<>'RES-002')
  THEN RAISE EXCEPTION 'Reward ledger mismatch'; END IF;
 ELSE
  IF EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)
  THEN RAISE EXCEPTION 'Payout preference cannot change assets'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_scout_inventory_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e empires%ROWTYPE; r rounds%ROWTYPE; v_revision text;
BEGIN
 IF TG_OP='DELETE' OR current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Inventory mutation denied'; END IF;
 IF ROW(NEW.round_id,NEW.empire_id,NEW.resource_id) IS DISTINCT FROM ROW(OLD.round_id,OLD.empire_id,OLD.resource_id)
   OR NEW.resource_id NOT IN ('RES-003','RES-004') THEN RAISE EXCEPTION 'Inventory identity immutable'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT * INTO e FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id FOR UPDATE;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 IF e.id IS NULL OR (v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01')) OR r.state<>'ACTIVE'
    OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
    OR NOT EXISTS(SELECT 1 FROM empire_scout_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
      WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
        AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
        AND d.delta=(CASE NEW.resource_id WHEN 'RES-003' THEN q.crew_recruited ELSE q.enforcers_recruited END))
 THEN RAISE EXCEPTION 'Recruitment receipt required'; END IF;
 RETURN NEW;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM empire_income_receipts) OR EXISTS(SELECT 1 FROM empires e JOIN rounds r ON r.id=e.round_id JOIN rulesets s ON s.id=r.ruleset_id WHERE s.revision='SE-SYNTHETIC-INCOME-01')
 THEN RAISE EXCEPTION 'Income data exists; forward migration required'; END IF;
END; $$;
CREATE OR REPLACE FUNCTION se_empire_reward_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; v_revision text; now_epoch bigint; start_epoch bigint; x record; l synthetic_login_events%ROWTYPE;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Empire deletion disabled'; END IF;
 IF current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Synthetic empire storage only'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 now_epoch := floor(extract(epoch from clock_timestamp()))::bigint;
 start_epoch := extract(epoch from r.starts_at)::bigint;
 IF v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-EMPIRE-01','SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01') OR r.state<>'ACTIVE'
   OR now_epoch<start_epoch OR now_epoch>=extract(epoch from r.ends_at)
   OR NEW.turn_boundary<start_epoch OR NEW.turn_boundary>now_epoch OR (NEW.turn_boundary-start_epoch)%600<>0
 THEN RAISE EXCEPTION 'Empire round fence denied'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.revision<>0 OR NEW.turn_boundary<>start_epoch OR NEW.cash_cents<>10000 OR NEW.turns<>0
     OR NEW.payout_percent<>35 OR NEW.crew_morale<>100 OR NEW.enforcer_morale<>100
  THEN RAISE EXCEPTION 'Invalid synthetic initialization'; END IF;
  RETURN NEW;
 END IF;
 IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.crew_morale,NEW.enforcer_morale)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.crew_morale,OLD.enforcer_morale)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Immutable empire state or stale revision'; END IF;
 IF NEW.turn_boundary>OLD.turn_boundary THEN
  IF NEW.payout_percent<>OLD.payout_percent OR NEW.turns<>least(200,OLD.turns+2*((NEW.turn_boundary-OLD.turn_boundary)/600))
  THEN RAISE EXCEPTION 'Invalid ordinary reconciliation'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.turn_boundary<>OLD.turn_boundary OR v_revision NOT IN ('SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01') THEN RAISE EXCEPTION 'Reward policy unavailable'; END IF;
 IF v_revision='SE-SYNTHETIC-SCOUT-01' AND EXISTS (SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary
  INTO x FROM empire_scout_receipts q JOIN empire_events e ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
  IF NOT FOUND OR x.event_kind<>'scout' OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary
     OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
     OR NEW.turns<>OLD.turns-x.spent_turns OR NEW.payout_percent<>OLD.payout_percent
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=-x.spent_turns)
     OR (SELECT count(*) FROM empire_asset_deltas d JOIN empire_inventory i ON i.round_id=d.round_id AND i.empire_id=d.empire_id AND i.resource_id=d.asset_id
         WHERE d.round_id=NEW.round_id AND d.empire_id=NEW.id AND d.event_id=x.event_id AND i.quantity=d.after_amount
         AND ((d.asset_id='RES-003' AND d.delta=x.crew_recruited) OR (d.asset_id='RES-004' AND d.delta=x.enforcers_recruited)))<>2
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>3
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Scouting ledger mismatch'; END IF;
  RETURN NEW;
 END IF;
 SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary,e.intervals AS event_intervals
 INTO x FROM empire_reward_receipts q JOIN empire_events e
 ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
 WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
 IF NOT FOUND OR x.turn_before<>OLD.turns OR x.turn_after<>NEW.turns
    OR x.payout_before<>OLD.payout_percent OR x.payout_after<>NEW.payout_percent
    OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary OR x.event_intervals<>0
    OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
    OR x.event_kind<>(CASE x.kind WHEN 'inactivity' THEN 'reward_inactivity' WHEN 'poll' THEN 'reward_poll' ELSE 'payout_preference' END)
 THEN RAISE EXCEPTION 'Matching reward receipt required'; END IF;
 IF EXISTS(SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id) THEN RAISE EXCEPTION 'Conflicting command request'; END IF;
 IF x.kind='inactivity' THEN
  SELECT * INTO l FROM synthetic_login_events WHERE id=x.login_event_id AND account_id=NEW.account_id;
  IF NOT FOUND OR l.previous_login_epoch IS NULL OR l.login_epoch-l.previous_login_epoch<21600
     OR l.login_epoch<>x.eligible_epoch OR l.login_epoch<start_epoch OR l.login_epoch>x.occurred_epoch
     OR EXISTS(SELECT 1 FROM synthetic_login_events WHERE account_id=NEW.account_id AND id>l.id)
  THEN RAISE EXCEPTION 'Inactivity evidence denied'; END IF;
 ELSE
  IF x.eligible_epoch<>x.occurred_epoch THEN RAISE EXCEPTION 'Invalid reward eligibility time'; END IF;
 END IF;
 IF x.kind<>'payout' THEN
  IF NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id
      AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=x.granted)
     OR EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id<>'RES-002')
  THEN RAISE EXCEPTION 'Reward ledger mismatch'; END IF;
 ELSE
  IF EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)
  THEN RAISE EXCEPTION 'Payout preference cannot change assets'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_scout_inventory_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e empires%ROWTYPE; r rounds%ROWTYPE; v_revision text;
BEGIN
 IF TG_OP='DELETE' OR current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Inventory mutation denied'; END IF;
 IF ROW(NEW.round_id,NEW.empire_id,NEW.resource_id) IS DISTINCT FROM ROW(OLD.round_id,OLD.empire_id,OLD.resource_id)
   OR NEW.resource_id NOT IN ('RES-003','RES-004') THEN RAISE EXCEPTION 'Inventory identity immutable'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT * INTO e FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id FOR UPDATE;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 IF e.id IS NULL OR v_revision IS DISTINCT FROM 'SE-SYNTHETIC-SCOUT-01' OR r.state<>'ACTIVE'
    OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
    OR NOT EXISTS(SELECT 1 FROM empire_scout_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
      WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
        AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
        AND d.delta=(CASE NEW.resource_id WHEN 'RES-003' THEN q.crew_recruited ELSE q.enforcers_recruited END))
 THEN RAISE EXCEPTION 'Recruitment receipt required'; END IF;
 RETURN NEW;
END;
$$;
DROP TABLE empire_income_receipts;
SQL);
    }
};
