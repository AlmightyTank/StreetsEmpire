-- Closed synthetic administration; no historical removal policy or new gameplay authority.
ALTER TABLE synthetic_alliance_events DROP CONSTRAINT synthetic_alliance_events_kind_check;
ALTER TABLE synthetic_alliance_events ADD CONSTRAINT synthetic_alliance_events_kind_check
 CHECK(kind IN ('fixture_create','fixture_join','fixture_leave','fixture_remove'));

CREATE VIEW synthetic_alliance_roles AS
 SELECT m.round_id,m.alliance_id,m.empire_id,m.joined_event_id,
 CASE WHEN m.empire_id=a.founder_empire_id THEN 'founder' ELSE 'member' END AS role
 FROM synthetic_alliance_memberships m JOIN synthetic_alliances a ON a.round_id=m.round_id AND a.alliance_id=m.alliance_id;
CREATE FUNCTION se_alliance_role(rid bigint,aid bigint,eid bigint) RETURNS text LANGUAGE sql STABLE AS $$
 SELECT role FROM synthetic_alliance_roles WHERE round_id=rid AND alliance_id=aid AND empire_id=eid
$$;
CREATE OR REPLACE FUNCTION se_alliance_event_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; p empires%ROWTYPE; root synthetic_alliance_events%ROWTYPE;
 prior_round synthetic_alliance_events%ROWTYPE; prior_alliance synthetic_alliance_events%ROWTYPE;
 account_status text; now_epoch bigint; prior_epoch bigint;
BEGIN
 IF current_database()<>'streetsempire_test' THEN RAISE EXCEPTION 'Synthetic alliance storage only'; END IF;
 IF NEW.kind='fixture_remove' AND (pg_trigger_depth()<>2 OR NEW.request_id COLLATE "C" !~ '^admin-removal-event-[0-9]+ OR NEW.occurred_epoch IS NOT NULL THEN RAISE EXCEPTION 'Server-owned alliance chronology'; END IF;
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
 ELSIF NEW.kind IN ('fixture_leave','fixture_remove') THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;)
 THEN RAISE EXCEPTION 'Administrative receipt required'; END IF;
 IF NEW.request_id COLLATE "C" ~ '^(invite-accept-(event-)?|admin-removal-event-)[0-9]+ OR NEW.occurred_epoch IS NOT NULL THEN RAISE EXCEPTION 'Server-owned alliance chronology'; END IF;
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
 ELSIF NEW.kind IN ('fixture_leave','fixture_remove') THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;
 AND NOT (pg_trigger_depth()=2 AND ((NEW.kind='fixture_join' AND NEW.request_id COLLATE "C" ~ '^invite-accept-event-[0-9]+ OR NEW.occurred_epoch IS NOT NULL THEN RAISE EXCEPTION 'Server-owned alliance chronology'; END IF;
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
 ELSIF NEW.kind IN ('fixture_leave','fixture_remove') THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;)
 OR (NEW.kind='fixture_remove' AND NEW.request_id COLLATE "C" ~ '^admin-removal-event-[0-9]+ OR NEW.occurred_epoch IS NOT NULL THEN RAISE EXCEPTION 'Server-owned alliance chronology'; END IF;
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
 ELSIF NEW.kind IN ('fixture_leave','fixture_remove') THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;)))
 THEN RAISE EXCEPTION 'Reserved membership request namespace'; END IF;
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
 ELSIF NEW.kind IN ('fixture_leave','fixture_remove') THEN
  IF root.empire_id=NEW.empire_id OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.empire_id)
  THEN RAISE EXCEPTION 'Alliance departure denied'; END IF;
 ELSE RAISE EXCEPTION 'Unknown synthetic alliance event';
 END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_alliance_membership_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF current_database()<>'streetsempire_test' OR TG_OP='UPDATE' OR
    (pg_trigger_depth()<>2 AND NOT (pg_trigger_depth()=3 AND TG_OP IN ('INSERT','DELETE')))
 THEN RAISE EXCEPTION 'Direct alliance membership mutation denied'; END IF;
 IF TG_OP='DELETE' THEN
  IF pg_trigger_depth()=3 AND NOT EXISTS(
   SELECT 1 FROM synthetic_alliance_events e WHERE e.round_id=OLD.round_id AND e.alliance_id=OLD.alliance_id
    AND e.empire_id=OLD.empire_id AND e.kind='fixture_remove'
    AND e.revision=(SELECT max(revision) FROM synthetic_alliance_events WHERE round_id=OLD.round_id AND alliance_id=OLD.alliance_id)
  ) THEN RAISE EXCEPTION 'Administrative removal projection missing'; END IF;
  RETURN OLD;
 END IF;
 IF NOT EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id
     AND empire_id=NEW.empire_id AND id=NEW.joined_event_id AND kind IN ('fixture_create','fixture_join'))
 THEN RAISE EXCEPTION 'Membership projection origin missing'; END IF;
 RETURN NEW;
END;
$$;
CREATE OR REPLACE FUNCTION se_invitation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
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
 OR se_alliance_role(NEW.round_id,NEW.alliance_id,NEW.issuer_id) IS DISTINCT FROM 'founder'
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
  VALUES(NEW.round_id,NEW.alliance_id,current_rev+1,NEW.round_revision,NEW.recipient_id,NEW.actor_revision,'invite-accept-event-'||NEW.id,'fixture_join')
  RETURNING id INTO NEW.join_event_id;
 END IF;
 RETURN NEW;
END;
$$;

CREATE TABLE synthetic_administration_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY CHECK(id>0),
 round_id bigint NOT NULL REFERENCES rounds(id),
 alliance_id bigint NOT NULL CHECK(alliance_id>0),
 actor_id bigint NOT NULL CHECK(actor_id>0),
 target_id bigint NOT NULL CHECK(target_id>0 AND target_id<>actor_id),
 round_revision bigint NOT NULL CHECK(round_revision>=0),
 alliance_revision bigint NOT NULL CHECK(alliance_revision>=0),
 actor_revision bigint NOT NULL CHECK(actor_revision>=0),
 target_revision bigint NOT NULL CHECK(target_revision>=0),
 joined_event_id bigint NOT NULL UNIQUE,
 removal_event_id bigint NOT NULL UNIQUE CHECK(removal_event_id<>joined_event_id),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 request_id varchar(64) NOT NULL CHECK(request_id COLLATE "C" ~ '^[A-Za-z0-9_-]{16,64}$'),
 action varchar(16) NOT NULL CHECK(action='remove_member'),
 UNIQUE(round_id,request_id),
 FOREIGN KEY(round_id,alliance_id,alliance_revision) REFERENCES synthetic_alliance_events(round_id,alliance_id,revision),
 FOREIGN KEY(round_id,actor_id,actor_revision) REFERENCES empire_events(round_id,empire_id,revision),
 FOREIGN KEY(round_id,target_id,target_revision) REFERENCES empire_events(round_id,empire_id,revision),
 FOREIGN KEY(round_id,alliance_id,target_id,joined_event_id) REFERENCES synthetic_alliance_events(round_id,alliance_id,empire_id,id),
 FOREIGN KEY(round_id,alliance_id,target_id,removal_event_id) REFERENCES synthetic_alliance_events(round_id,alliance_id,empire_id,id)
);
CREATE INDEX synthetic_admin_actor_idx ON synthetic_administration_events(round_id,actor_id,id);
CREATE INDEX synthetic_admin_target_idx ON synthetic_administration_events(round_id,target_id,id);
CREATE FUNCTION se_administration_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; a empires%ROWTYPE; b empires%ROWTYPE; current_rev bigint; now_epoch bigint; latest bigint; active_count bigint;
BEGIN
 IF current_database()<>'streetsempire_test' OR NEW.action IS DISTINCT FROM 'remove_member'
 OR NEW.joined_event_id IS NOT NULL OR NEW.removal_event_id IS NOT NULL OR NEW.occurred_epoch IS NOT NULL
 THEN RAISE EXCEPTION 'Synthetic administration fields denied'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND OR r.state<>'ACTIVE' OR NEW.round_revision IS DISTINCT FROM r.revision
 OR r.manifest_hash<>'76999473ecf6bb5ccc6ce02d7c45d2032ffd758257bc9c354bafc6cf809d51b2'
 OR NOT EXISTS(SELECT 1 FROM rulesets WHERE id=r.ruleset_id AND revision='SE-SYNTHETIC-SALE-01' AND kind='synthetic')
 THEN RAISE EXCEPTION 'Administration round fence denied'; END IF;
 IF NEW.actor_id IS NULL OR NEW.target_id IS NULL OR NEW.actor_id=NEW.target_id
 OR se_alliance_role(NEW.round_id,NEW.alliance_id,NEW.actor_id) IS DISTINCT FROM 'founder'
 OR se_alliance_role(NEW.round_id,NEW.alliance_id,NEW.target_id) IS DISTINCT FROM 'member'
 THEN RAISE EXCEPTION 'Administration authority denied'; END IF;
 SELECT revision INTO current_rev FROM synthetic_alliances WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id;
 IF NOT FOUND OR current_rev=9223372036854775807 OR NEW.alliance_revision IS DISTINCT FROM current_rev
 THEN RAISE EXCEPTION 'Administration revision denied'; END IF;
 SELECT * INTO a FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id;
 SELECT * INTO b FROM empires WHERE round_id=NEW.round_id AND id=NEW.target_id;
 IF a.id IS NULL OR b.id IS NULL OR a.account_id=b.account_id THEN RAISE EXCEPTION 'Administration participants missing'; END IF;
 PERFORM 1 FROM accounts WHERE id IN (a.account_id,b.account_id) AND status='active' ORDER BY id FOR SHARE NOWAIT;
 GET DIAGNOSTICS active_count=ROW_COUNT;
 IF active_count<>2 THEN RAISE EXCEPTION 'Administration participant inactive'; END IF;
 PERFORM 1 FROM empires WHERE round_id=NEW.round_id AND id IN (a.id,b.id) ORDER BY id FOR UPDATE;
 SELECT * INTO a FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id;
 SELECT * INTO b FROM empires WHERE round_id=NEW.round_id AND id=NEW.target_id;
 IF NEW.actor_revision IS DISTINCT FROM a.revision OR NEW.target_revision IS DISTINCT FROM b.revision
 THEN RAISE EXCEPTION 'Administration participant revision mismatch'; END IF;
 now_epoch:=floor(extract(epoch from clock_timestamp()))::bigint;
 SELECT max(occurred_epoch) INTO latest FROM empire_events WHERE round_id=NEW.round_id AND empire_id IN (a.id,b.id);
 IF now_epoch<extract(epoch from r.starts_at) OR now_epoch>=extract(epoch from r.ends_at) OR latest IS NULL OR latest>now_epoch
 OR EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND occurred_epoch>now_epoch)
 THEN RAISE EXCEPTION 'Administration chronology denied'; END IF;
 SELECT joined_event_id INTO NEW.joined_event_id FROM synthetic_alliance_memberships
 WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.target_id;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE id=NEW.joined_event_id AND kind='fixture_join')
 THEN RAISE EXCEPTION 'Administration membership reference missing'; END IF;
 NEW.occurred_epoch:=now_epoch;
 INSERT INTO synthetic_alliance_events(round_id,alliance_id,revision,round_revision,empire_id,empire_revision,request_id,kind)
 VALUES(NEW.round_id,NEW.alliance_id,current_rev+1,NEW.round_revision,NEW.target_id,NEW.target_revision,'admin-removal-event-'||NEW.id,'fixture_remove')
 RETURNING id INTO NEW.removal_event_id;
 IF EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND empire_id=NEW.target_id)
 THEN RAISE EXCEPTION 'Administration projection mismatch'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER synthetic_administration_guard BEFORE INSERT ON synthetic_administration_events FOR EACH ROW EXECUTE FUNCTION se_administration_guard();
CREATE TRIGGER synthetic_administration_immutable BEFORE UPDATE OR DELETE ON synthetic_administration_events FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_administration_no_truncate BEFORE TRUNCATE ON synthetic_administration_events FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
