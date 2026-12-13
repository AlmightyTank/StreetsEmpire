<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE empire_events DROP CONSTRAINT empire_events_kind_v11, DROP CONSTRAINT empire_events_shape_v11;
ALTER TABLE empire_events ADD CONSTRAINT empire_events_kind_v12 CHECK(kind IN ('initialize','ordinary_turns','reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale'));
ALTER TABLE empire_events ADD CONSTRAINT empire_events_shape_v12 CHECK(
 (kind='initialize' AND revision=0 AND intervals=0)
 OR (kind='ordinary_turns' AND revision>0 AND intervals>0)
 OR (kind IN ('reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase','sale') AND revision>0 AND intervals=0 AND discarded_turns=0));
CREATE TABLE empire_sale_receipts (
 round_id bigint NOT NULL, empire_id bigint NOT NULL, event_id bigint NOT NULL,
 request_id varchar(64) NOT NULL CHECK(request_id COLLATE "C" ~ '^[A-Za-z0-9_-]{16,64}$'),
 requested_revision bigint NOT NULL CHECK(requested_revision>=0), result_revision bigint NOT NULL CHECK(result_revision-requested_revision=1),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 catalog_hash varchar(64) NOT NULL CHECK(catalog_hash='ae8bcde4cb93444bfb3388d8fbf863e3b39d84beb082d77e29682feced4f8924'),
 store_id varchar(9) NOT NULL, resource_id varchar(7) NOT NULL,
 quantity bigint NOT NULL CHECK(quantity BETWEEN 1 AND 1000000),
 unit_cents bigint NOT NULL CHECK(unit_cents>0), proceeds_cents bigint NOT NULL CHECK(proceeds_cents>0),
 cash_before bigint NOT NULL CHECK(cash_before>=0), cash_after bigint NOT NULL CHECK(cash_after>=0),
 stock_before bigint NOT NULL CHECK(stock_before>=0), stock_after bigint NOT NULL CHECK(stock_after>=0),
 turn_cost integer NOT NULL CHECK(turn_cost=0),
 crew_morale_before smallint NOT NULL CHECK(crew_morale_before BETWEEN 0 AND 100),
 enforcer_morale_before smallint NOT NULL CHECK(enforcer_morale_before BETWEEN 0 AND 100),
 crew_morale_after smallint NOT NULL CHECK(crew_morale_after BETWEEN 0 AND 100),
 enforcer_morale_after smallint NOT NULL CHECK(enforcer_morale_after BETWEEN 0 AND 100),
 PRIMARY KEY(round_id,empire_id,event_id), UNIQUE(round_id,empire_id,request_id), UNIQUE(round_id,empire_id,result_revision),
 FOREIGN KEY(round_id,empire_id,event_id) REFERENCES empire_events(round_id,empire_id,id),
 CHECK((store_id,resource_id,unit_cents) IN (
 ('STORE-002','RES-010',18800),('STORE-002','RES-011',39800),
 ('STORE-002','RES-012',187500),('STORE-002','RES-013',412500),
 ('STORE-003','RES-009',300000),('STORE-004','RES-006',300))),
 CHECK(proceeds_cents::numeric=unit_cents::numeric*quantity),
 CHECK(cash_after::numeric=cash_before::numeric+proceeds_cents),
 CHECK(stock_after::numeric=stock_before::numeric-quantity)
);
CREATE TRIGGER empire_sale_receipts_immutable BEFORE UPDATE OR DELETE ON empire_sale_receipts FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE FUNCTION se_check_sale(prev empires,nxt empires,start_epoch bigint,now_epoch bigint) RETURNS void LANGUAGE plpgsql AS $$
DECLARE q empire_sale_receipts%ROWTYPE; ev empire_events%ROWTYPE; c numeric; e numeric; supplies numeric; goods numeric; beverages numeric; eq numeric; cov_c numeric; cov_e numeric;
BEGIN
 SELECT * INTO q FROM empire_sale_receipts WHERE round_id=nxt.round_id AND empire_id=nxt.id AND result_revision=nxt.revision;
 IF NOT FOUND THEN RAISE EXCEPTION 'Sale receipt missing'; END IF;
 SELECT * INTO ev FROM empire_events WHERE round_id=q.round_id AND empire_id=q.empire_id AND id=q.event_id;
 IF NOT FOUND OR ev.kind<>'sale' OR ev.revision<>nxt.revision OR ev.occurred_epoch<>q.occurred_epoch
    OR q.requested_revision<>prev.revision OR ev.occurred_epoch<start_epoch OR ev.occurred_epoch>now_epoch
    OR ev.boundary_before<>prev.turn_boundary OR ev.boundary_after<>prev.turn_boundary
    OR q.cash_before<>prev.cash_cents OR q.cash_after<>nxt.cash_cents
    OR q.crew_morale_before<>prev.crew_morale OR q.enforcer_morale_before<>prev.enforcer_morale
    OR q.crew_morale_after<>nxt.crew_morale OR q.enforcer_morale_after<>nxt.enforcer_morale
    OR EXISTS(SELECT 1 FROM empire_events WHERE round_id=q.round_id AND empire_id=q.empire_id AND revision<nxt.revision AND occurred_epoch>ev.occurred_epoch)
    OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=q.round_id AND empire_id=q.empire_id AND event_id=q.event_id)<>2
    OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas WHERE round_id=q.round_id AND empire_id=q.empire_id AND event_id=q.event_id AND asset_id='RES-001' AND before_amount=q.cash_before AND after_amount=q.cash_after AND delta=q.proceeds_cents)
    OR NOT EXISTS(SELECT 1 FROM empire_asset_deltas d JOIN empire_inventory i ON i.round_id=d.round_id AND i.empire_id=d.empire_id AND i.resource_id=d.asset_id
        WHERE d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id AND d.asset_id=q.resource_id
        AND d.before_amount=q.stock_before AND d.after_amount=q.stock_after AND d.delta=-q.quantity AND i.quantity=q.stock_after)
 THEN RAISE EXCEPTION 'Sale ledger mismatch'; END IF;
 SELECT quantity INTO c FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-003';
 SELECT quantity INTO e FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-004';
 SELECT quantity INTO supplies FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-005';
 SELECT quantity INTO goods FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-006';
 SELECT quantity INTO beverages FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id='RES-007';
 SELECT sum(quantity::numeric) INTO eq FROM empire_inventory WHERE round_id=q.round_id AND empire_id=q.empire_id AND resource_id IN ('RES-010','RES-011','RES-012','RES-013');
 IF c IS NULL OR e IS NULL OR supplies IS NULL OR goods IS NULL OR beverages IS NULL OR eq IS NULL OR eq>9223372036854775807 THEN RAISE EXCEPTION 'Coverage stock invalid'; END IF;
 cov_c:=least(100,div(prev.payout_percent::numeric*100,35),CASE WHEN c=0 THEN 100 ELSE div(supplies*10,c) END,CASE WHEN c=0 THEN 100 ELSE div(goods*100,c) END);
 cov_e:=greatest(0,100-greatest(0,e-beverages)-greatest(0,e-eq));
 IF nxt.crew_morale<>cov_c OR nxt.enforcer_morale<>cov_e THEN RAISE EXCEPTION 'Sale coverage mismatch'; END IF;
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
CREATE OR REPLACE FUNCTION se_scout_inventory_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e empires%ROWTYPE; r rounds%ROWTYPE; v_revision text;
BEGIN
 IF TG_OP='DELETE' OR current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Inventory mutation denied'; END IF;
 IF ROW(NEW.round_id,NEW.empire_id,NEW.resource_id) IS DISTINCT FROM ROW(OLD.round_id,OLD.empire_id,OLD.resource_id)
   OR NEW.resource_id NOT IN ('RES-003','RES-004','RES-005','RES-006','RES-007','RES-008','RES-009','RES-010','RES-011','RES-012','RES-013') THEN RAISE EXCEPTION 'Inventory identity immutable'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT * INTO e FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id FOR UPDATE;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 IF v_revision='SE-SYNTHETIC-SALE-01' AND EXISTS(
  SELECT 1 FROM empire_sale_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
  WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND q.resource_id=NEW.resource_id
    AND d.asset_id=NEW.resource_id AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
    AND q.stock_before=OLD.quantity AND q.stock_after=NEW.quantity AND d.delta=-q.quantity
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Sale window denied'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND EXISTS(
  SELECT 1 FROM empire_purchase_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
  WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND q.resource_id=NEW.resource_id
    AND d.asset_id=NEW.resource_id AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
    AND q.stock_before=OLD.quantity AND q.stock_after=NEW.quantity AND d.delta=q.quantity
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Purchase window denied'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.resource_id NOT IN ('RES-003','RES-004','RES-005','RES-006','RES-007') THEN RAISE EXCEPTION 'Purchase receipt required'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND NEW.resource_id IN ('RES-003','RES-004') AND EXISTS(
  SELECT 1 FROM empire_departure_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
  WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
    AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta<=0
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Departure window denied'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') AND NEW.resource_id IN ('RES-005','RES-006','RES-007') AND EXISTS(
   SELECT 1 FROM empire_consumption_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
   WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
   AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta<=0
   AND (q.payload::jsonb->'flows'->NEW.resource_id->>'used')::bigint=-d.delta
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Consumption window denied'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.resource_id IN ('RES-005','RES-007') THEN RAISE EXCEPTION 'Consumption receipt required'; END IF;
 IF NEW.resource_id='RES-006' THEN
  IF e.id IS NULL OR (v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01')) OR r.state<>'ACTIVE'
     OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
     OR NOT EXISTS(SELECT 1 FROM empire_production_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
       WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id='RES-006'
       AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta=q.produced)
  THEN RAISE EXCEPTION 'Production receipt required'; END IF;
  RETURN NEW;
 END IF;
 IF e.id IS NULL OR (v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01')) OR r.state<>'ACTIVE'
    OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
    OR NOT EXISTS(SELECT 1 FROM empire_scout_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
      WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
        AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
        AND d.delta=(CASE NEW.resource_id WHEN 'RES-003' THEN q.crew_recruited ELSE q.enforcers_recruited END))
 THEN RAISE EXCEPTION 'Recruitment receipt required'; END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_consumption_pair() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE rev text; q empire_consumption_receipts%ROWTYPE;
BEGIN
 SELECT s.revision INTO rev FROM rounds r JOIN rulesets s ON s.id=r.ruleset_id WHERE r.id=NEW.round_id;
 IF rev IS NULL OR rev NOT IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01') THEN
  IF NEW.kind='consume' THEN RAISE EXCEPTION 'Consumption fixture unavailable'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.kind IN ('scout','produce') THEN
  SELECT * INTO q FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND action_event_id=NEW.id;
  IF NOT FOUND OR q.result_revision<>NEW.revision+1 OR NOT EXISTS(SELECT 1 FROM empire_events WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND id=q.event_id AND kind='consume' AND revision=q.result_revision)
     OR NOT EXISTS(SELECT 1 FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id AND revision>=q.result_revision)
  THEN RAISE EXCEPTION 'Economic action missing settled consumption'; END IF;
 ELSIF NEW.kind='consume' THEN
  IF NOT EXISTS(SELECT 1 FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id AND result_revision=NEW.revision)
  THEN RAISE EXCEPTION 'Unpaired consumption event'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_departure_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.kind='depart' AND NOT EXISTS(
 SELECT 1 FROM empire_departure_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
 JOIN rounds r ON r.id=q.round_id JOIN rulesets s ON s.id=r.ruleset_id
 WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision
 AND e.revision>=q.result_revision AND s.revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01')
 ) THEN RAISE EXCEPTION 'Unsettled departure event'; END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_purchase_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE req text; n bigint;
BEGIN
 IF NEW.kind='sale' THEN
  SELECT q.request_id INTO req FROM empire_sale_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
  JOIN rounds r ON r.id=q.round_id JOIN rulesets s ON s.id=r.ruleset_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision
    AND e.revision>=q.result_revision AND s.revision='SE-SYNTHETIC-SALE-01';
  IF NOT FOUND THEN RAISE EXCEPTION 'Unsettled sale event'; END IF;
 ELSIF NEW.kind='purchase' THEN
  SELECT q.request_id INTO req FROM empire_purchase_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
  JOIN rounds r ON r.id=q.round_id JOIN rulesets s ON s.id=r.ruleset_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision
    AND e.revision>=q.result_revision AND s.revision IN ('SE-SYNTHETIC-PURCHASE-01','SE-SYNTHETIC-SALE-01');
  IF NOT FOUND THEN RAISE EXCEPTION 'Unsettled purchase event'; END IF;
 ELSIF NEW.kind='scout' THEN
  SELECT request_id INTO req FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 ELSIF NEW.kind='produce' THEN
  SELECT request_id INTO req FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 ELSIF NEW.kind IN ('reward_inactivity','reward_poll','payout_preference') THEN
  SELECT request_id INTO req FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 END IF;
 IF req IS NOT NULL THEN
  SELECT count(*) INTO n FROM (
   SELECT request_id FROM empire_purchase_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_sale_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
  ) AS requests;
  IF n<>1 THEN RAISE EXCEPTION 'Duplicate command request'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM empire_sale_receipts) OR EXISTS(SELECT 1 FROM empires e JOIN rounds r ON r.id=e.round_id JOIN rulesets s ON s.id=r.ruleset_id WHERE s.revision='SE-SYNTHETIC-SALE-01')
 THEN RAISE EXCEPTION 'Sale data exists; forward migration required'; END IF;
END; $$;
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
 IF v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-EMPIRE-01','SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') OR r.state<>'ACTIVE'
   OR now_epoch<start_epoch OR now_epoch>=extract(epoch from r.ends_at)
   OR NEW.turn_boundary<start_epoch OR NEW.turn_boundary>now_epoch OR (NEW.turn_boundary-start_epoch)%600<>0
 THEN RAISE EXCEPTION 'Empire round fence denied'; END IF;
 IF TG_OP='INSERT' THEN
  IF NEW.revision<>0 OR NEW.turn_boundary<>start_epoch OR NEW.cash_cents<>10000 OR NEW.turns<>0
     OR NEW.payout_percent<>35 OR NEW.crew_morale<>100 OR NEW.enforcer_morale<>100
  THEN RAISE EXCEPTION 'Invalid synthetic initialization'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision='SE-SYNTHETIC-PURCHASE-01' AND EXISTS(SELECT 1 FROM empire_purchase_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Purchase state fence denied'; END IF;
  PERFORM se_check_purchase(OLD,NEW,start_epoch,now_epoch);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND EXISTS(SELECT 1 FROM empire_departure_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
  IF ROW(NEW.id,NEW.round_id,NEW.account_id,NEW.city_id,NEW.cash_cents,NEW.turns,NEW.turn_boundary,NEW.payout_percent)
   IS DISTINCT FROM ROW(OLD.id,OLD.round_id,OLD.account_id,OLD.city_id,OLD.cash_cents,OLD.turns,OLD.turn_boundary,OLD.payout_percent)
   OR NEW.revision<>OLD.revision+1 THEN RAISE EXCEPTION 'Departure state fence denied'; END IF;
  PERFORM se_check_departure(NEW.round_id,NEW.id,OLD.revision,NEW.revision,OLD.crew_morale,OLD.enforcer_morale,NEW.crew_morale,NEW.enforcer_morale,OLD.payout_percent,start_epoch,now_epoch,OLD.turn_boundary);
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND EXISTS(SELECT 1 FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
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
 IF NEW.turn_boundary<>OLD.turn_boundary OR v_revision NOT IN ('SE-SYNTHETIC-REWARDS-01','SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') THEN RAISE EXCEPTION 'Reward policy unavailable'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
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
 IF v_revision IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND EXISTS (SELECT 1 FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND result_revision=NEW.revision) THEN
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
     OR (SELECT count(*) FROM empire_asset_deltas WHERE round_id=NEW.round_id AND empire_id=NEW.id AND event_id=x.event_id)<>(CASE WHEN v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') THEN 4 ELSE 3 END)
     OR EXISTS(SELECT 1 FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
     OR EXISTS(SELECT 1 FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.id AND request_id=x.request_id)
  THEN RAISE EXCEPTION 'Scouting ledger mismatch'; END IF;
  IF v_revision IN ('SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') THEN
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
CREATE OR REPLACE FUNCTION se_scout_inventory_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE e empires%ROWTYPE; r rounds%ROWTYPE; v_revision text;
BEGIN
 IF TG_OP='DELETE' OR current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Inventory mutation denied'; END IF;
 IF ROW(NEW.round_id,NEW.empire_id,NEW.resource_id) IS DISTINCT FROM ROW(OLD.round_id,OLD.empire_id,OLD.resource_id)
   OR NEW.resource_id NOT IN ('RES-003','RES-004','RES-005','RES-006','RES-007','RES-008','RES-009','RES-010','RES-011','RES-012','RES-013') THEN RAISE EXCEPTION 'Inventory identity immutable'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR SHARE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Round unavailable'; END IF;
 SELECT * INTO e FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id FOR UPDATE;
 SELECT revision INTO v_revision FROM rulesets WHERE id=r.ruleset_id;
 IF v_revision='SE-SYNTHETIC-PURCHASE-01' AND EXISTS(
  SELECT 1 FROM empire_purchase_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
  WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND q.resource_id=NEW.resource_id
    AND d.asset_id=NEW.resource_id AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
    AND q.stock_before=OLD.quantity AND q.stock_after=NEW.quantity AND d.delta=q.quantity
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Purchase window denied'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.resource_id NOT IN ('RES-003','RES-004','RES-005','RES-006','RES-007') THEN RAISE EXCEPTION 'Purchase receipt required'; END IF;
 IF v_revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND NEW.resource_id IN ('RES-003','RES-004') AND EXISTS(
  SELECT 1 FROM empire_departure_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
  WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
    AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta<=0
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Departure window denied'; END IF;
  RETURN NEW;
 END IF;
 IF v_revision IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') AND NEW.resource_id IN ('RES-005','RES-006','RES-007') AND EXISTS(
   SELECT 1 FROM empire_consumption_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
   WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
   AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta<=0
   AND (q.payload::jsonb->'flows'->NEW.resource_id->>'used')::bigint=-d.delta
 ) THEN
  IF r.state<>'ACTIVE' OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at THEN RAISE EXCEPTION 'Consumption window denied'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.resource_id IN ('RES-005','RES-007') THEN RAISE EXCEPTION 'Consumption receipt required'; END IF;
 IF NEW.resource_id='RES-006' THEN
  IF e.id IS NULL OR (v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01')) OR r.state<>'ACTIVE'
     OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
     OR NOT EXISTS(SELECT 1 FROM empire_production_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
       WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id='RES-006'
       AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity AND d.delta=q.produced)
  THEN RAISE EXCEPTION 'Production receipt required'; END IF;
  RETURN NEW;
 END IF;
 IF e.id IS NULL OR (v_revision IS NULL OR v_revision NOT IN ('SE-SYNTHETIC-SCOUT-01','SE-SYNTHETIC-INCOME-01','SE-SYNTHETIC-PRODUCTION-01','SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01')) OR r.state<>'ACTIVE'
    OR clock_timestamp()<r.starts_at OR clock_timestamp()>=r.ends_at
    OR NOT EXISTS(SELECT 1 FROM empire_scout_receipts q JOIN empire_asset_deltas d ON d.round_id=q.round_id AND d.empire_id=q.empire_id AND d.event_id=q.event_id
      WHERE q.round_id=e.round_id AND q.empire_id=e.id AND q.result_revision=e.revision+1 AND d.asset_id=NEW.resource_id
        AND d.before_amount=OLD.quantity AND d.after_amount=NEW.quantity
        AND d.delta=(CASE NEW.resource_id WHEN 'RES-003' THEN q.crew_recruited ELSE q.enforcers_recruited END))
 THEN RAISE EXCEPTION 'Recruitment receipt required'; END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_consumption_pair() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE rev text; q empire_consumption_receipts%ROWTYPE;
BEGIN
 SELECT s.revision INTO rev FROM rounds r JOIN rulesets s ON s.id=r.ruleset_id WHERE r.id=NEW.round_id;
 IF rev IS NULL OR rev NOT IN ('SE-SYNTHETIC-CONSUMPTION-01','SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01') THEN
  IF NEW.kind='consume' THEN RAISE EXCEPTION 'Consumption fixture unavailable'; END IF;
  RETURN NEW;
 END IF;
 IF NEW.kind IN ('scout','produce') THEN
  SELECT * INTO q FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND action_event_id=NEW.id;
  IF NOT FOUND OR q.result_revision<>NEW.revision+1 OR NOT EXISTS(SELECT 1 FROM empire_events WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND id=q.event_id AND kind='consume' AND revision=q.result_revision)
     OR NOT EXISTS(SELECT 1 FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id AND revision>=q.result_revision)
  THEN RAISE EXCEPTION 'Economic action missing settled consumption'; END IF;
 ELSIF NEW.kind='consume' THEN
  IF NOT EXISTS(SELECT 1 FROM empire_consumption_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id AND result_revision=NEW.revision)
  THEN RAISE EXCEPTION 'Unpaired consumption event'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_departure_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.kind='depart' AND NOT EXISTS(
 SELECT 1 FROM empire_departure_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
 JOIN rounds r ON r.id=q.round_id JOIN rulesets s ON s.id=r.ruleset_id
 WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision
 AND e.revision>=q.result_revision AND s.revision IN ('SE-SYNTHETIC-RETENTION-01','SE-SYNTHETIC-PURCHASE-01')
 ) THEN RAISE EXCEPTION 'Unsettled departure event'; END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_require_purchase_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE req text; n bigint;
BEGIN
 IF NEW.kind='purchase' THEN
  SELECT q.request_id INTO req FROM empire_purchase_receipts q JOIN empires e ON e.round_id=q.round_id AND e.id=q.empire_id
  JOIN rounds r ON r.id=q.round_id JOIN rulesets s ON s.id=r.ruleset_id
  WHERE q.round_id=NEW.round_id AND q.empire_id=NEW.empire_id AND q.event_id=NEW.id AND q.result_revision=NEW.revision
    AND e.revision>=q.result_revision AND s.revision='SE-SYNTHETIC-PURCHASE-01';
  IF NOT FOUND THEN RAISE EXCEPTION 'Unsettled purchase event'; END IF;
 ELSIF NEW.kind='scout' THEN
  SELECT request_id INTO req FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 ELSIF NEW.kind='produce' THEN
  SELECT request_id INTO req FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 ELSIF NEW.kind IN ('reward_inactivity','reward_poll','payout_preference') THEN
  SELECT request_id INTO req FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND event_id=NEW.id;
 END IF;
 IF req IS NOT NULL THEN
  SELECT count(*) INTO n FROM (
   SELECT request_id FROM empire_purchase_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_reward_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_scout_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
   UNION ALL SELECT request_id FROM empire_production_receipts WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id AND request_id=req
  ) AS requests;
  IF n<>1 THEN RAISE EXCEPTION 'Duplicate command request'; END IF;
 END IF;
 RETURN NEW;
END;
$$;
DROP FUNCTION se_check_sale(empires,empires,bigint,bigint);
DROP TABLE empire_sale_receipts;
ALTER TABLE empire_events DROP CONSTRAINT empire_events_kind_v12, DROP CONSTRAINT empire_events_shape_v12;
ALTER TABLE empire_events ADD CONSTRAINT empire_events_kind_v11 CHECK(kind IN ('initialize','ordinary_turns','reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase'));
ALTER TABLE empire_events ADD CONSTRAINT empire_events_shape_v11 CHECK((kind='initialize' AND revision=0 AND intervals=0) OR (kind='ordinary_turns' AND revision>0 AND intervals>0) OR (kind IN ('reward_inactivity','reward_poll','payout_preference','scout','produce','consume','depart','purchase') AND revision>0 AND intervals=0 AND discarded_turns=0));
SQL);
    }
};
