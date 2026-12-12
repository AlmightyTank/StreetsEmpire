-- Synthetic-only invitation events; never historical recruitment authority.
CREATE TABLE synthetic_invitation_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY CHECK(id>0),
 round_id bigint NOT NULL REFERENCES rounds(id),
 invitation_id bigint NOT NULL CHECK(invitation_id>0),
 alliance_id bigint NOT NULL CHECK(alliance_id>0),
 issuer_id bigint NOT NULL CHECK(issuer_id>0),
 recipient_id bigint NOT NULL CHECK(recipient_id>0 AND recipient_id<>issuer_id),
 actor_id bigint NOT NULL CHECK(actor_id>0),
 revision smallint NOT NULL CHECK(revision IN (0,1)),
 round_revision bigint NOT NULL CHECK(round_revision>=0),
 alliance_revision bigint NOT NULL CHECK(alliance_revision>=0),
 actor_revision bigint NOT NULL CHECK(actor_revision>=0),
 peer_revision bigint NOT NULL CHECK(peer_revision>=0),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 request_id varchar(64) NOT NULL CHECK(request_id COLLATE "C" ~ '^[A-Za-z0-9_-]{16,64}$'),
 action varchar(8) NOT NULL CHECK(action IN ('issue','accept','reject','cancel')),
 join_event_id bigint UNIQUE,
 CHECK((action='issue' AND revision=0 AND id=invitation_id AND actor_id=issuer_id) OR
       (action IN ('accept','reject') AND revision=1 AND id<>invitation_id AND actor_id=recipient_id) OR
       (action='cancel' AND revision=1 AND id<>invitation_id AND actor_id=issuer_id)),
 CHECK((action='accept')=(join_event_id IS NOT NULL)),
 UNIQUE(round_id,id), UNIQUE(round_id,invitation_id,revision), UNIQUE(round_id,request_id),
 UNIQUE(round_id,alliance_id,recipient_id,id),
 FOREIGN KEY(round_id,invitation_id) REFERENCES synthetic_invitation_events(round_id,id),
 FOREIGN KEY(round_id,alliance_id,alliance_revision) REFERENCES synthetic_alliance_events(round_id,alliance_id,revision),
 FOREIGN KEY(round_id,issuer_id) REFERENCES empires(round_id,id),
 FOREIGN KEY(round_id,recipient_id) REFERENCES empires(round_id,id),
 FOREIGN KEY(round_id,actor_id,actor_revision) REFERENCES empire_events(round_id,empire_id,revision),
 FOREIGN KEY(round_id,alliance_id,recipient_id,join_event_id) REFERENCES synthetic_alliance_events(round_id,alliance_id,empire_id,id)
);
CREATE INDEX synthetic_invite_issuer_idx ON synthetic_invitation_events(round_id,issuer_id,id) WHERE revision=0;
CREATE INDEX synthetic_invite_recipient_idx ON synthetic_invitation_events(round_id,recipient_id,id) WHERE revision=0;
CREATE TABLE synthetic_invitation_pending (
 round_id bigint NOT NULL, alliance_id bigint NOT NULL, recipient_id bigint NOT NULL, invitation_id bigint NOT NULL UNIQUE,
 PRIMARY KEY(round_id,alliance_id,recipient_id),
 FOREIGN KEY(round_id,alliance_id,recipient_id,invitation_id) REFERENCES synthetic_invitation_events(round_id,alliance_id,recipient_id,id)
);
-- Existing v0.5A guard allowed only a direct alliance event projection (depth 2).
-- An invitation acceptance inserts an alliance event from its own guard (depth 3).
CREATE OR REPLACE FUNCTION se_alliance_membership_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF current_database()<>'streetsempire_test' OR TG_OP='UPDATE' OR
    (pg_trigger_depth()<>2 AND NOT (pg_trigger_depth()=3 AND TG_OP='INSERT'))
 THEN RAISE EXCEPTION 'Direct alliance membership mutation denied'; END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 IF NOT EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id
     AND empire_id=NEW.empire_id AND id=NEW.joined_event_id AND kind IN ('fixture_create','fixture_join'))
 THEN RAISE EXCEPTION 'Membership projection origin missing'; END IF;
 RETURN NEW;
END;
$$;

CREATE FUNCTION se_invitation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; root synthetic_invitation_events%ROWTYPE; a empires%ROWTYPE; b empires%ROWTYPE;
 founder bigint; current_rev bigint; roster_count bigint; peer bigint; now_epoch bigint; latest bigint; active_count bigint;
BEGIN
 IF current_database()<>'streetsempire_test' OR NEW.occurred_epoch IS NOT NULL OR NEW.join_event_id IS NOT NULL
 THEN RAISE EXCEPTION 'Synthetic invitation server-owned fields'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND OR r.state<>'ACTIVE' OR NEW.round_revision IS DISTINCT FROM r.revision
 OR r.manifest_hash<>'76999473ecf6bb5ccc6ce02d7c45d2032ffd758257bc9c354bafc6cf809d51b2'
 OR NOT EXISTS(SELECT 1 FROM rulesets WHERE id=r.ruleset_id AND revision='SE-SYNTHETIC-SALE-01' AND kind='synthetic')
 THEN RAISE EXCEPTION 'Invitation round fence denied'; END IF;
 IF NEW.issuer_id IS NULL OR NEW.recipient_id IS NULL OR NEW.issuer_id=NEW.recipient_id
 OR NEW.action IS NULL OR NEW.action NOT IN ('issue','accept','reject','cancel')
 THEN RAISE EXCEPTION 'Invalid invitation parties or action'; END IF;
 IF NEW.action IN ('issue','cancel') THEN
  IF NEW.actor_id IS DISTINCT FROM NEW.issuer_id THEN RAISE EXCEPTION 'Invitation issuer required'; END IF;
  peer:=NEW.recipient_id;
 ELSE
  IF NEW.actor_id IS DISTINCT FROM NEW.recipient_id THEN RAISE EXCEPTION 'Invitation recipient required'; END IF;
  peer:=NEW.issuer_id;
 END IF;
 SELECT * INTO a FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id;
 SELECT * INTO b FROM empires WHERE round_id=NEW.round_id AND id=peer;
 IF a.id IS NULL OR b.id IS NULL OR a.account_id=b.account_id THEN RAISE EXCEPTION 'Invitation participants missing'; END IF;
 PERFORM 1 FROM accounts WHERE id IN (a.account_id,b.account_id) AND status='active' ORDER BY id FOR SHARE NOWAIT;
 GET DIAGNOSTICS active_count=ROW_COUNT;
 IF active_count<>2 THEN RAISE EXCEPTION 'Invitation participant inactive'; END IF;
 PERFORM 1 FROM empires WHERE round_id=NEW.round_id AND id IN (a.id,b.id) ORDER BY id FOR UPDATE;
 SELECT * INTO a FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id;
 SELECT * INTO b FROM empires WHERE round_id=NEW.round_id AND id=peer;
 IF NEW.actor_revision IS DISTINCT FROM a.revision OR NEW.peer_revision IS DISTINCT FROM b.revision
 THEN RAISE EXCEPTION 'Invitation participant revision mismatch'; END IF;
 now_epoch:=floor(extract(epoch from clock_timestamp()))::bigint;
 SELECT max(occurred_epoch) INTO latest FROM empire_events WHERE round_id=NEW.round_id AND empire_id IN (a.id,b.id);
 IF now_epoch<extract(epoch from r.starts_at) OR now_epoch>=extract(epoch from r.ends_at) OR latest IS NULL OR latest>now_epoch
 THEN RAISE EXCEPTION 'Invitation time fence denied'; END IF;
 SELECT founder_empire_id,revision INTO founder,current_rev FROM synthetic_alliances WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id;
 IF NOT FOUND OR founder IS DISTINCT FROM NEW.issuer_id OR current_rev IS DISTINCT FROM NEW.alliance_revision
 OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.issuer_id)
 THEN RAISE EXCEPTION 'Synthetic founder or alliance revision mismatch'; END IF;
 IF EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND occurred_epoch>now_epoch)
 THEN RAISE EXCEPTION 'Alliance chronology mismatch'; END IF;
 IF NEW.action='issue' THEN
  IF NEW.invitation_id IS NOT NULL OR NEW.revision IS DISTINCT FROM 0::smallint THEN RAISE EXCEPTION 'Invalid invitation identity'; END IF;
  NEW.invitation_id:=NEW.id;
 ELSE
  SELECT * INTO root FROM synthetic_invitation_events WHERE round_id=NEW.round_id AND id=NEW.invitation_id AND revision=0;
  IF NOT FOUND OR NEW.revision IS DISTINCT FROM 1::smallint OR root.alliance_id<>NEW.alliance_id
    OR root.issuer_id<>NEW.issuer_id OR root.recipient_id<>NEW.recipient_id OR root.occurred_epoch>now_epoch
    OR root.round_revision>NEW.round_revision OR root.alliance_revision>NEW.alliance_revision
    OR root.actor_revision>(CASE WHEN NEW.action='cancel' THEN NEW.actor_revision ELSE NEW.peer_revision END)
    OR root.peer_revision>(CASE WHEN NEW.action='cancel' THEN NEW.peer_revision ELSE NEW.actor_revision END)
    OR NOT EXISTS(SELECT 1 FROM synthetic_invitation_pending WHERE round_id=NEW.round_id AND invitation_id=root.id)
  THEN RAISE EXCEPTION 'Invitation not pending or scope mismatch'; END IF;
 END IF;
 IF NEW.action IN ('issue','accept') THEN
  SELECT count(*) INTO roster_count FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id;
  IF roster_count<1 OR roster_count>=20 OR EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND empire_id=NEW.recipient_id)
  THEN RAISE EXCEPTION 'Invitation capacity or membership denied'; END IF;
 END IF;
 NEW.occurred_epoch:=now_epoch;
 IF NEW.action='accept' THEN
  IF current_rev=9223372036854775807 THEN RAISE EXCEPTION 'Alliance revision exhausted'; END IF;
  INSERT INTO synthetic_alliance_events(round_id,alliance_id,revision,round_revision,empire_id,empire_revision,request_id,kind)
  VALUES(NEW.round_id,NEW.alliance_id,current_rev+1,NEW.round_revision,NEW.recipient_id,NEW.actor_revision,'invite-accept-'||NEW.id,'fixture_join')
  RETURNING id INTO NEW.join_event_id;
 END IF;
 RETURN NEW;
END;
$$;

CREATE FUNCTION se_invitation_pending_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF current_database()<>'streetsempire_test' OR pg_trigger_depth()<>2 OR TG_OP='UPDATE'
 THEN RAISE EXCEPTION 'Direct invitation projection mutation denied'; END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END;
$$;
CREATE FUNCTION se_invitation_project() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE affected bigint;
BEGIN
 IF NEW.action='issue' THEN
  INSERT INTO synthetic_invitation_pending(round_id,alliance_id,recipient_id,invitation_id)
  VALUES(NEW.round_id,NEW.alliance_id,NEW.recipient_id,NEW.id);
 ELSE
  DELETE FROM synthetic_invitation_pending WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id
   AND recipient_id=NEW.recipient_id AND invitation_id=NEW.invitation_id;
  GET DIAGNOSTICS affected=ROW_COUNT;
  IF affected<>1 THEN RAISE EXCEPTION 'Invitation projection mismatch'; END IF;
 END IF;
 RETURN NULL;
END;
$$;
CREATE TRIGGER synthetic_invitation_guard BEFORE INSERT ON synthetic_invitation_events FOR EACH ROW EXECUTE FUNCTION se_invitation_guard();
CREATE TRIGGER synthetic_invitation_project AFTER INSERT ON synthetic_invitation_events FOR EACH ROW EXECUTE FUNCTION se_invitation_project();
CREATE TRIGGER synthetic_invitation_immutable BEFORE UPDATE OR DELETE ON synthetic_invitation_events FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_invitation_no_truncate BEFORE TRUNCATE ON synthetic_invitation_events FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_invitation_pending_guard BEFORE INSERT OR UPDATE OR DELETE ON synthetic_invitation_pending FOR EACH ROW EXECUTE FUNCTION se_invitation_pending_guard();
CREATE TRIGGER synthetic_invitation_pending_no_truncate BEFORE TRUNCATE ON synthetic_invitation_pending FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
