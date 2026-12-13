<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE empire_events DROP CONSTRAINT empire_events_kind_v12, DROP CONSTRAINT empire_events_shape_v12;
ALTER TABLE empire_events ADD CONSTRAINT empire_events_kind_v14 CHECK(kind IN ('initialize','ordinary_turns','reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale','skirmish_test'));
ALTER TABLE empire_events ADD CONSTRAINT empire_events_shape_v14 CHECK(
 (kind='initialize' AND revision=0 AND intervals=0)
 OR (kind='ordinary_turns' AND revision>0 AND intervals>0)
 OR (kind IN ('reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale','skirmish_test') AND revision>0 AND intervals=0 AND discarded_turns=0));
CREATE TABLE empire_skirmish_receipts (
 round_id bigint NOT NULL, empire_id bigint NOT NULL, event_id bigint NOT NULL,
 encounter_id bigint NOT NULL UNIQUE REFERENCES synthetic_encounters(id),
 target_empire_id bigint NOT NULL, target_revision bigint NOT NULL CHECK(target_revision>=0),
 requested_revision bigint NOT NULL CHECK(requested_revision>=0),
 result_revision bigint NOT NULL CHECK(result_revision-requested_revision=1),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 resolution_ruleset_id bigint NOT NULL REFERENCES rulesets(id),
 resolution_hash varchar(64) NOT NULL CHECK(resolution_hash='92afe6ed2c942b01041c1b276aecf76def168d64620c53bf216a8840e7405d76'),
 outcome varchar(32) NOT NULL CHECK(outcome='TEST_NO_EFFECT'),
 turn_cost integer NOT NULL CHECK(turn_cost=2),
 turn_before integer NOT NULL CHECK(turn_before BETWEEN 2 AND 200),
 turn_after integer NOT NULL CHECK(turn_after=turn_before-2),
 CHECK(empire_id<>target_empire_id),
 PRIMARY KEY(round_id,empire_id,event_id), UNIQUE(round_id,empire_id,result_revision),
 FOREIGN KEY(round_id,empire_id,event_id) REFERENCES empire_events(round_id,empire_id,id),
 FOREIGN KEY(round_id,target_empire_id,target_revision) REFERENCES empire_events(round_id,empire_id,revision)
);
CREATE TRIGGER empire_skirmish_receipts_immutable BEFORE UPDATE OR DELETE ON empire_skirmish_receipts FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE FUNCTION se_check_skirmish(prev empires,nxt empires,start_epoch bigint,now_epoch bigint) RETURNS void LANGUAGE plpgsql AS $$
DECLARE q empire_skirmish_receipts%ROWTYPE; enc synthetic_encounters%ROWTYPE; ev empire_events%ROWTYPE; target empires%ROWTYPE;
BEGIN
 SELECT * INTO q FROM empire_skirmish_receipts WHERE round_id=nxt.round_id AND empire_id=nxt.id AND result_revision=nxt.revision;
 IF NOT FOUND THEN RAISE EXCEPTION 'Missing synthetic outcome'; END IF;
 SELECT * INTO enc FROM synthetic_encounters WHERE id=q.encounter_id;
 SELECT * INTO ev FROM empire_events WHERE round_id=q.round_id AND empire_id=q.empire_id AND id=q.event_id;
 SELECT * INTO target FROM empires WHERE round_id=q.round_id AND id=q.target_empire_id;
 IF enc.id IS NULL OR ev.id IS NULL OR target.id IS NULL
 OR enc.round_id<>nxt.round_id OR enc.actor_empire_id<>nxt.id OR enc.target_empire_id<>q.target_empire_id
 OR enc.category<>'PVP-001' OR enc.actor_revision<>prev.revision OR enc.target_revision<>q.target_revision
 OR target.revision<>q.target_revision OR target.account_id=prev.account_id
 OR q.requested_revision<>prev.revision OR q.turn_before<>prev.turns OR q.turn_after<>nxt.turns
 OR ev.kind<>'skirmish_test' OR ev.revision<>nxt.revision OR ev.occurred_epoch<>q.occurred_epoch
 OR ev.boundary_before<>prev.turn_boundary OR ev.boundary_after<>prev.turn_boundary
 OR q.occurred_epoch<enc.occurred_epoch OR q.occurred_epoch<start_epoch OR q.occurred_epoch>now_epoch
 OR NOT EXISTS(SELECT 1 FROM accounts WHERE id=prev.account_id AND status='active')
 OR NOT EXISTS(SELECT 1 FROM accounts WHERE id=target.account_id AND status='active')
 OR NOT EXISTS(SELECT 1 FROM rulesets WHERE id=q.resolution_ruleset_id AND kind='synthetic' AND edition='synthetic-only' AND revision='SE-SYNTHETIC-SKIRMISH-01' AND manifest_hash=q.resolution_hash)
 OR NOT EXISTS(SELECT 1 FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-009' AND quantity>=1)
 OR EXISTS(SELECT 1 FROM empire_events WHERE round_id=q.round_id AND ((empire_id=q.empire_id AND revision<q.result_revision) OR empire_id=q.target_empire_id) AND occurred_epoch>enc.occurred_epoch)
 OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=q.round_id AND empire_id=q.empire_id AND event_id=q.event_id)<>1
 OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=q.round_id AND empire_id=q.empire_id AND event_id=q.event_id AND asset_id='RES-002' AND before_amount=q.turn_before AND after_amount=q.turn_after AND delta=-2)
 THEN RAISE EXCEPTION 'Synthetic outcome ledger mismatch'; END IF;
END;
$$;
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
 IF v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-EMPIRE-01','SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') OR r.state<>'ACTIVE'
   OR now_epoch<start_epoch OR now_epoch>=extract(epoch from r.ends_at)
   OR NEW.turn_boundary<start_epoch OR NEW.turn_boundary>now_epoch OR (NEW.turn_boundary-start_epoch)%600<>0
 THEN RAISE EXCEPTION 'Empire round fence denied'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.revision<>0 OR NEW.turn_boundary<>start_epoch OR NEW.cash_cents<>10000 OR NEW.turns<>0
     OR NEW.payout_percent<>35 OR NEW.crew_morale<>100 OR NEW.enforcer_morale<>100
  THEN RAISE EXCEPTION 'Invalid synthetic initialization'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision='SE-SYNTHETIC-SALE-01' AND EXISTS(SELECT 1 FROM empire_skirmish_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turn_boundary,NEW.payout_percent,NEW.crew_morale,NEW.enforcer_morale)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turn_boundary,OLD.payout_percent,OLD.crew_morale,OLD.enforcer_morale)
   OR NEW.revision<>OLD.revision+1 OR NEW.turns<>OLD.turns-2 THEN RAISE EXCEPTION 'Synthetic settlement state mismatch'; END IF;
  PERFORM se_check_skirmish(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision='SE-SYNTHETIC-SALE-01' AND EXISTS(SELECT 1 FROM empire_sale_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Sale state fence denied'; END IF;
  PERFORM se_check_sale(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_purchase_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Purchase state fence denied'; END IF;
  PERFORM se_check_purchase(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_departure_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Departure state fence denied'; END IF;
  PERFORM se_check_departure(NEW.round_id,NEW.id,OLD.revision,NEW.revision,OLD.crew_morale,OLD.enforcer_morale,NEW.crew_morale,NEW.enforcer_morale,OLD.payout_percent,start_epoch,now_epoch,OLD.turn_boundary);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Consumption state fence denied'; END IF;
  PERFORM se_check_consumption(NEW.round_id,NEW.id,OLD.revision,NEW.revision,OLD.crew_morale,OLD.enforcer_morale,NEW.crew_morale,NEW.enforcer_morale,OLD.payout_percent);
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
 IF NEW.turn_boundary<>OLD.turn_boundary OR v_revision NOT IN ('SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN RAISE EXCEPTION 'Reward policy unavailable'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary
  INTO x FROM empire_production_receipts q JOIN empire_events e ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
  IF NOT FOUND OR x.event_kind<>'produce' OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary
     OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
     OR NEW.turns<>OLD.turns-x.spent_turns OR NEW.payout_percent<>OLD.payout_percent
     OR x.pre_morale<>OLD.enforcer_morale OR x.payout_percent<>OLD.payout_percent OR x.cash_before<>OLD.cash_cents OR x.cash_after<>NEW.cash_cents
     OR NOT EXISTS(SELECT 1 FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id AND resource_id='RES-003' AND quantity=x.pre_crew)
     OR NOT EXISTS(SELECT 1 FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id AND resource_id='RES-004' AND quantity=x.pre_enforcers)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-001' AND before_amount=OLD.cash_cents AND after_amount=NEW.cash_cents AND delta=x.retained_cents)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=-x.spent_turns)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas d JOIN empire_inventory i ON i.round_id=d.round_id AND i.empire_id=d.empire_id AND i.resource_id=d.asset_id
         WHERE d.round_id=NEW.round_id AND d.empire_id=NEW.id AND d.event_id=x.event_id AND d.asset_id='RES-006' AND d.delta=x.produced AND i.quantity=d.after_amount)
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>3
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
     OR EXISTS(SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Production ledger mismatch'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS (SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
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
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>(CASE WHEN v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN 4 ELSE 3 END)
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
     OR EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Scouting ledger mismatch'; END IF;
  IF v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN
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
 IF EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id) THEN RAISE EXCEPTION 'Conflicting production request'; END IF;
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
CREATE FUNCTION se_require_skirmish_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF TG_TABLE_NAME='empire_events' THEN
  IF NEW.kind<>'skirmish_test' THEN RETURN NEW; END IF;
  IF NOT EXISTS(SELECT 1 FROM empire_skirmish_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
     WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision AND e.revision>=NEW.revision)
  THEN RAISE EXCEPTION 'Unsettled synthetic skirmish event'; END IF;
 ELSE
  IF NOT EXISTS(SELECT 1 FROM empire_events ev JOIN empires e ON e.round_id=ev.round_id AND e.id=ev.empire_id
     WHERE ev.round_id=NEW.round_id AND ev.empire_id=NEW.empire_id AND ev.id=NEW.event_id AND ev.kind='skirmish_test' AND ev.revision=NEW.result_revision AND e.revision>=ev.revision)
  THEN RAISE EXCEPTION 'Orphan synthetic skirmish receipt'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE CONSTRAINT TRIGGER skirmish_event_required AFTER INSERT ON empire_events DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION se_require_skirmish_receipt();
CREATE CONSTRAINT TRIGGER skirmish_receipt_required AFTER INSERT ON empire_skirmish_receipts DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION se_require_skirmish_receipt();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM empire_skirmish_receipts) OR EXISTS(SELECT 1 FROM empire_events WHERE kind='skirmish_test') THEN RAISE EXCEPTION 'Synthetic outcome history exists; forward migration required'; END IF;
END; $$;
DROP TRIGGER skirmish_event_required ON empire_events;
DROP TRIGGER skirmish_receipt_required ON empire_skirmish_receipts;
DROP FUNCTION se_require_skirmish_receipt();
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
 IF v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-EMPIRE-01','SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') OR r.state<>'ACTIVE'
   OR now_epoch<start_epoch OR now_epoch>=extract(epoch from r.ends_at)
   OR NEW.turn_boundary<start_epoch OR NEW.turn_boundary>now_epoch OR (NEW.turn_boundary-start_epoch)%600<>0
 THEN RAISE EXCEPTION 'Empire round fence denied'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.revision<>0 OR NEW.turn_boundary<>start_epoch OR NEW.cash_cents<>10000 OR NEW.turns<>0
     OR NEW.payout_percent<>35 OR NEW.crew_morale<>100 OR NEW.enforcer_morale<>100
  THEN RAISE EXCEPTION 'Invalid synthetic initialization'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision='SE-SYNTHETIC-SALE-01' AND EXISTS(SELECT 1 FROM empire_sale_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Sale state fence denied'; END IF;
  PERFORM se_check_sale(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_purchase_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Purchase state fence denied'; END IF;
  PERFORM se_check_purchase(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_departure_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Departure state fence denied'; END IF;
  PERFORM se_check_departure(NEW.round_id,NEW.id,OLD.revision,NEW.revision,OLD.crew_morale,OLD.enforcer_morale,NEW.crew_morale,NEW.enforcer_morale,OLD.payout_percent,start_epoch,now_epoch,OLD.turn_boundary);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Consumption state fence denied'; END IF;
  PERFORM se_check_consumption(NEW.round_id,NEW.id,OLD.revision,NEW.revision,OLD.crew_morale,OLD.enforcer_morale,NEW.crew_morale,NEW.enforcer_morale,OLD.payout_percent);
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
 IF NEW.turn_boundary<>OLD.turn_boundary OR v_revision NOT IN ('SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN RAISE EXCEPTION 'Reward policy unavailable'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  SELECT q.*,e.kind AS event_kind,e.occurred_epoch AS event_epoch,e.boundary_before AS event_boundary
  INTO x FROM empire_production_receipts q JOIN empire_events e ON e.round_id=q.round_id AND e.empire_id=q.empire_id AND e.id=q.event_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.id AND q.result_revision=NEW.revision AND e.revision=NEW.revision;
  IF NOT FOUND OR x.event_kind<>'produce' OR x.event_epoch<>x.occurred_epoch OR x.event_boundary<>OLD.turn_boundary
     OR x.occurred_epoch<start_epoch OR x.occurred_epoch>now_epoch OR x.occurred_epoch>=extract(epoch from r.ends_at)
     OR NEW.turns<>OLD.turns-x.spent_turns OR NEW.payout_percent<>OLD.payout_percent
     OR x.pre_morale<>OLD.enforcer_morale OR x.payout_percent<>OLD.payout_percent OR x.cash_before<>OLD.cash_cents OR x.cash_after<>NEW.cash_cents
     OR NOT EXISTS(SELECT 1 FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id AND resource_id='RES-003' AND quantity=x.pre_crew)
     OR NOT EXISTS(SELECT 1 FROM empire_inventory WHERE round_id=NEW.round_id AND empire_id=NEW.id AND resource_id='RES-004' AND quantity=x.pre_enforcers)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-001' AND before_amount=OLD.cash_cents AND after_amount=NEW.cash_cents AND delta=x.retained_cents)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id AND asset_id='RES-002' AND before_amount=OLD.turns AND after_amount=NEW.turns AND delta=-x.spent_turns)
     OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas d JOIN empire_inventory i ON i.round_id=d.round_id AND i.empire_id=d.empire_id AND i.resource_id=d.asset_id
         WHERE d.round_id=NEW.round_id AND d.empire_id=NEW.id AND d.event_id=x.event_id AND d.asset_id='RES-006' AND d.delta=x.produced AND i.quantity=d.after_amount)
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>3
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
     OR EXISTS(SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Production ledger mismatch'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS (SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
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
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>(CASE WHEN v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN 4 ELSE 3 END)
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
     OR EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Scouting ledger mismatch'; END IF;
  IF v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN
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
 IF EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id) THEN RAISE EXCEPTION 'Conflicting production request'; END IF;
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
DROP FUNCTION se_check_skirmish(empires,empires,bigint,bigint);
DROP TABLE empire_skirmish_receipts;
ALTER TABLE empire_events DROP CONSTRAINT empire_events_kind_v14, DROP CONSTRAINT empire_events_shape_v14;
ALTER TABLE empire_events ADD CONSTRAINT empire_events_kind_v12 CHECK(kind IN ('initialize','ordinary_turns','reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale'));
ALTER TABLE empire_events ADD CONSTRAINT empire_events_shape_v12 CHECK((kind='initialize' AND revision=0 AND intervals=0) OR (kind='ordinary_turns' AND revision>0 AND intervals>0) OR (kind IN ('reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale') AND revision>0 AND intervals=0 AND discarded_turns=0));
SQL);
    }
};
