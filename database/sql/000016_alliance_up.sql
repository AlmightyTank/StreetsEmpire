-- Synthetic-only alliance history. No historical creation/admission/exit policy is executable.
CREATE TABLE synthetic_alliance_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY CHECK(id>0),
 round_id bigint NOT NULL REFERENCES rounds(id),
 alliance_id bigint NOT NULL CHECK(alliance_id>0),
 revision bigint NOT NULL CHECK(revision>=0),
 round_sequence bigint NOT NULL CHECK(round_sequence>=0),
 round_revision bigint NOT NULL CHECK(round_revision>=0),
 empire_id bigint NOT NULL CHECK(empire_id>0),
 empire_revision bigint NOT NULL CHECK(empire_revision>=0),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 request_id varchar(64) NOT NULL CHECK(request_id COLLATE "C" ~ '^[A-Za-z0-9_-]{16,64}$'),
 kind varchar(24) NOT NULL CHECK(kind IN ('fixture_create','fixture_join','fixture_leave')),
 CHECK((kind='fixture_create' AND revision=0 AND id=alliance_id) OR (kind<>'fixture_create' AND revision>0 AND id<>alliance_id)),
 UNIQUE(round_id,id), UNIQUE(round_id,alliance_id,empire_id,id), UNIQUE(round_id,alliance_id,revision),
 UNIQUE(round_id,round_sequence), UNIQUE(round_id,request_id),
 FOREIGN KEY(round_id,alliance_id) REFERENCES synthetic_alliance_events(round_id,id),
 FOREIGN KEY(round_id,empire_id,empire_revision) REFERENCES empire_events(round_id,empire_id,revision)
);
CREATE INDEX synthetic_alliance_subject_idx ON synthetic_alliance_events(round_id,empire_id,round_sequence);

-- Derived current membership; uniqueness is a proposed safety constraint, not verified PW5 behavior.
CREATE TABLE synthetic_alliance_memberships (
 round_id bigint NOT NULL, alliance_id bigint NOT NULL, empire_id bigint NOT NULL, joined_event_id bigint NOT NULL,
 PRIMARY KEY(round_id,empire_id),
 FOREIGN KEY(round_id,alliance_id,empire_id,joined_event_id) REFERENCES synthetic_alliance_events(round_id,alliance_id,empire_id,id)
);
CREATE INDEX synthetic_alliance_roster_idx ON synthetic_alliance_memberships(round_id,alliance_id,empire_id);

CREATE VIEW synthetic_alliances AS
 SELECT root.round_id,root.alliance_id,root.empire_id AS founder_empire_id,root.occurred_epoch AS created_epoch,
 tail.revision,tail.occurred_epoch AS revised_epoch
 FROM synthetic_alliance_events root
 JOIN LATERAL (SELECT e.revision,e.occurred_epoch FROM synthetic_alliance_events e
  WHERE e.round_id=root.round_id AND e.alliance_id=root.alliance_id ORDER BY e.revision DESC LIMIT 1) tail ON true
 WHERE root.kind='fixture_create';

CREATE FUNCTION se_alliance_event_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; p empires%ROWTYPE; root synthetic_alliance_events%ROWTYPE;
 prior_round synthetic_alliance_events%ROWTYPE; prior_alliance synthetic_alliance_events%ROWTYPE;
 account_status text; now_epoch bigint; prior_epoch bigint;
BEGIN
 IF current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Synthetic alliance storage only'; END IF;
 IF NEW.round_sequence IS NOT NULL OR NEW.occurred_epoch IS NOT NULL THEN RAISE EXCEPTION 'Server-owned alliance chronology'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND OR r.state<>'ACTIVE' OR NEW.round_revision IS DISTINCT FROM r.revision
  OR r.manifest_hash<>'76999473ecf6bb5ccc6ce02d7c45d2032ffd758257bc9c354bafc6cf809d51b2'
  OR NOT EXISTS(SELECT 1 FROM rulesets WHERE id=r.ruleset_id AND revision='SE-SYNTHETIC-SALE-01' AND kind='synthetic')
 THEN RAISE EXCEPTION 'Alliance round fence denied'; END IF;
 SELECT * INTO p FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'Alliance participant missing'; END IF;
 SELECT status INTO account_status FROM accounts WHERE id=p.account_id FOR SHARE NOWAIT;
 IF account_status IS DISTINCT FROM 'active' THEN RAISE EXCEPTION 'Alliance participant inactive'; END IF;
 SELECT * INTO p FROM empires WHERE round_id=NEW.round_id AND id=NEW.empire_id FOR UPDATE;
 IF NOT FOUND OR NEW.empire_revision IS DISTINCT FROM p.revision THEN RAISE EXCEPTION 'Alliance participant revision mismatch'; END IF;
 now_epoch:=floor(extract(epoch from clock_timestamp()))::bigint;
 IF now_epoch<extract(epoch from r.starts_at) OR now_epoch>=extract(epoch from r.ends_at) THEN RAISE EXCEPTION 'Alliance round expired'; END IF;
 SELECT max(occurred_epoch) INTO prior_epoch FROM empire_events WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id;
 IF prior_epoch IS NULL OR prior_epoch>now_epoch THEN RAISE EXCEPTION 'Alliance participant chronology mismatch'; END IF;
 SELECT * INTO prior_round FROM synthetic_alliance_events WHERE round_id=NEW.round_id ORDER BY round_sequence DESC LIMIT 1;
 IF FOUND THEN
  IF prior_round.round_sequence=9223372036854775807 OR prior_round.occurred_epoch>now_epoch OR prior_round.round_revision>r.revision
  THEN RAISE EXCEPTION 'Alliance round chronology exhausted or regressed'; END IF;
  NEW.round_sequence:=prior_round.round_sequence+1;
 ELSE NEW.round_sequence:=0;
 END IF;
 NEW.occurred_epoch:=now_epoch;
 IF NEW.kind='fixture_create' THEN
  IF NEW.alliance_id IS NOT NULL OR NEW.revision IS DISTINCT FROM 0::bigint THEN RAISE EXCEPTION 'Invalid synthetic alliance identity'; END IF;
  NEW.alliance_id:=NEW.id;
 ELSE
  SELECT * INTO root FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND id=NEW.alliance_id AND kind='fixture_create';
  IF NOT FOUND THEN RAISE EXCEPTION 'Alliance identity missing'; END IF;
  SELECT * INTO prior_alliance FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id ORDER BY revision DESC LIMIT 1;
  IF NOT FOUND OR prior_alliance.revision=9223372036854775807 THEN RAISE EXCEPTION 'Alliance revision exhausted'; END IF;
  IF NEW.revision IS DISTINCT FROM prior_alliance.revision+1 THEN RAISE EXCEPTION 'Alliance revision mismatch'; END IF;
 END IF;
 IF NEW.kind IN ('fixture_create','fixture_join') THEN
  IF EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND empire_id=NEW.empire_id)
   OR (SELECT count(*) FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id)>=20
  THEN RAISE EXCEPTION 'Alliance membership denied'; END IF;
 ELSIF NEW.kind='fixture_leave' THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;

CREATE FUNCTION se_alliance_membership_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 -- Defense in depth: only the event projection trigger may maintain this table.
 -- The dedicated database and application gate are required; no privileged-DB security claim.
 IF current_database()<>'streetsempire_test' OR pg_trigger_depth()<>2 OR TG_OP='UPDATE'
 THEN RAISE EXCEPTION 'Direct alliance membership mutation denied'; END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END;
$$;

CREATE FUNCTION se_alliance_project_event() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE affected bigint;
BEGIN
 IF NEW.kind IN ('fixture_create','fixture_join') THEN
  -- Recheck on projection too: AFTER triggers for multirow inserts can be deferred to statement end.
  IF (SELECT count(*) FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id)>=20
  THEN RAISE EXCEPTION 'Alliance capacity exceeded'; END IF;
  INSERT INTO synthetic_alliance_memberships(round_id,alliance_id,empire_id,joined_event_id)
   VALUES(NEW.round_id,NEW.alliance_id,NEW.empire_id,NEW.id);
 ELSE
  DELETE FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id;
  GET DIAGNOSTICS affected=ROW_COUNT;
  IF affected<>1 THEN RAISE EXCEPTION 'Alliance projection mismatch'; END IF;
 END IF;
 RETURN NULL;
END;
$$;

CREATE TRIGGER synthetic_alliance_event_guard BEFORE INSERT ON synthetic_alliance_events FOR EACH ROW EXECUTE FUNCTION se_alliance_event_guard();
CREATE TRIGGER synthetic_alliance_event_projection AFTER INSERT ON synthetic_alliance_events FOR EACH ROW EXECUTE FUNCTION se_alliance_project_event();
CREATE TRIGGER synthetic_alliance_events_immutable BEFORE UPDATE OR DELETE ON synthetic_alliance_events FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_alliance_events_no_truncate BEFORE TRUNCATE ON synthetic_alliance_events FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_alliance_membership_guard BEFORE INSERT OR UPDATE OR DELETE ON synthetic_alliance_memberships FOR EACH ROW EXECUTE FUNCTION se_alliance_membership_guard();
CREATE TRIGGER synthetic_alliance_memberships_no_truncate BEFORE TRUNCATE ON synthetic_alliance_memberships FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
