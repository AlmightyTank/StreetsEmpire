-- Synthetic, informational relationships and private fixture messages. No competition integration.
CREATE TABLE synthetic_alliance_visibility_events (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY CHECK(id>0),
 round_id bigint NOT NULL REFERENCES rounds(id), alliance_id bigint NOT NULL CHECK(alliance_id>0),
 actor_id bigint NOT NULL CHECK(actor_id>0), target_id bigint CHECK(target_id>0 AND target_id<>actor_id),
 actor_joined_event_id bigint NOT NULL,
 relationship_id bigint, relationship_revision smallint,
 stream_revision bigint NOT NULL CHECK(stream_revision>=0),
 round_revision bigint NOT NULL CHECK(round_revision>=0),
 alliance_revision bigint NOT NULL CHECK(alliance_revision>=0),
 actor_revision bigint NOT NULL CHECK(actor_revision>=0),
 occurred_epoch bigint NOT NULL CHECK(occurred_epoch BETWEEN 0 AND 253402300799),
 request_id varchar(64) NOT NULL CHECK(request_id COLLATE "C" ~ '^[A-Za-z0-9_-]{16,64}$'),
 action varchar(16) NOT NULL CHECK(action IN ('enemy_add','enemy_remove','message_send')),
 body varchar(500),
 CHECK((action='enemy_add' AND target_id IS NOT NULL AND relationship_id IS NOT NULL AND relationship_id=id AND relationship_revision IS NOT DISTINCT FROM 0::smallint AND body IS NULL)
 OR (action='enemy_remove' AND target_id IS NOT NULL AND relationship_id IS NOT NULL AND relationship_id<>id AND relationship_revision IS NOT DISTINCT FROM 1::smallint AND body IS NULL)
 OR (action='message_send' AND target_id IS NULL AND relationship_id IS NULL AND relationship_revision IS NULL AND body IS NOT NULL AND body COLLATE "C" ~ '^[ -~]{1,500}$' AND btrim(body)<>'') ),
 UNIQUE(round_id,id), UNIQUE(round_id,alliance_id,stream_revision), UNIQUE(round_id,request_id), UNIQUE(round_id,relationship_id,relationship_revision),
 FOREIGN KEY(round_id,relationship_id) REFERENCES synthetic_alliance_visibility_events(round_id,id),
 FOREIGN KEY(round_id,alliance_id,alliance_revision) REFERENCES synthetic_alliance_events(round_id,alliance_id,revision),
 FOREIGN KEY(round_id,alliance_id,actor_id,actor_joined_event_id) REFERENCES synthetic_alliance_events(round_id,alliance_id,empire_id,id),
 FOREIGN KEY(round_id,actor_id,actor_revision) REFERENCES empire_events(round_id,empire_id,revision),
 FOREIGN KEY(round_id,target_id) REFERENCES empires(round_id,id)
);
CREATE INDEX synthetic_visibility_target_idx ON synthetic_alliance_visibility_events(round_id,alliance_id,target_id,stream_revision DESC) WHERE target_id IS NOT NULL;
CREATE INDEX synthetic_visibility_page_idx ON synthetic_alliance_visibility_events(round_id,alliance_id,action,id);
CREATE VIEW synthetic_alliance_enemy_list AS
 SELECT e.round_id,e.alliance_id,e.relationship_id,e.target_id,e.stream_revision
 FROM synthetic_alliance_visibility_events e
 WHERE e.action='enemy_add' AND NOT EXISTS(SELECT 1 FROM synthetic_alliance_visibility_events x
 WHERE x.round_id=e.round_id AND x.relationship_id=e.relationship_id AND x.action='enemy_remove');
-- Notification identity and payload are derived from the existing immutable membership event itself.
-- No delivery queue, external notification, or duplicate mutable notification state.
CREATE VIEW synthetic_alliance_membership_notifications AS
 SELECT id,round_id,alliance_id,empire_id,revision AS alliance_revision,occurred_epoch,kind
 FROM synthetic_alliance_events WHERE kind IN ('fixture_create','fixture_join','fixture_leave','fixture_remove');

CREATE FUNCTION se_visibility_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r rounds%ROWTYPE; p empires%ROWTYPE; tail synthetic_alliance_visibility_events%ROWTYPE;
 root synthetic_alliance_visibility_events%ROWTYPE; role_name text; ar bigint; now_epoch bigint; prior_epoch bigint; account_status text;
BEGIN
 IF current_database()<>'streetsempire_test' OR NEW.occurred_epoch IS NOT NULL OR NEW.actor_joined_event_id IS NOT NULL
 THEN RAISE EXCEPTION 'Synthetic visibility fields denied'; END IF;
 SELECT * INTO r FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND OR r.state<>'ACTIVE' OR NEW.round_revision IS DISTINCT FROM r.revision
 OR r.manifest_hash<>'76999473ecf6bb5ccc6ce02d7c45d2032ffd758257bc9c354bafc6cf809d51b2'
 OR NOT EXISTS(SELECT 1 FROM rulesets WHERE id=r.ruleset_id AND revision='SE-SYNTHETIC-SALE-01' AND kind='synthetic')
 THEN RAISE EXCEPTION 'Visibility round fence denied'; END IF;
 SELECT * INTO p FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'Visibility participant missing'; END IF;
 SELECT status INTO account_status FROM accounts WHERE id=p.account_id FOR SHARE NOWAIT;
 IF account_status IS DISTINCT FROM 'active' THEN RAISE EXCEPTION 'Visibility participant inactive'; END IF;
 SELECT * INTO p FROM empires WHERE round_id=NEW.round_id AND id=NEW.actor_id FOR UPDATE;
 IF NOT FOUND OR NEW.actor_revision IS DISTINCT FROM p.revision THEN RAISE EXCEPTION 'Visibility participant revision denied'; END IF;
 SELECT revision INTO ar FROM synthetic_alliances WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id;
 IF NOT FOUND OR NEW.alliance_revision IS DISTINCT FROM ar THEN RAISE EXCEPTION 'Visibility alliance revision denied'; END IF;
 role_name:=se_alliance_role(NEW.round_id,NEW.alliance_id,NEW.actor_id);
 IF role_name IS NULL OR role_name NOT IN ('founder','member') OR NEW.action IS NULL
 OR NEW.action NOT IN ('enemy_add','enemy_remove','message_send') OR (NEW.action<>'message_send' AND role_name<>'founder')
 THEN RAISE EXCEPTION 'Visibility authority denied'; END IF;
 SELECT joined_event_id INTO NEW.actor_joined_event_id FROM synthetic_alliance_memberships
 WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.actor_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'Visibility membership missing'; END IF;
 now_epoch:=floor(extract(epoch from clock_timestamp()))::bigint;
 SELECT max(occurred_epoch) INTO prior_epoch FROM empire_events WHERE round_id=NEW.round_id AND empire_id=NEW.actor_id;
 IF now_epoch<extract(epoch from r.starts_at) OR now_epoch>=extract(epoch from r.ends_at) OR prior_epoch IS NULL OR prior_epoch>now_epoch
 OR EXISTS(SELECT 1 FROM synthetic_alliance_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND occurred_epoch>now_epoch)
 THEN RAISE EXCEPTION 'Visibility chronology denied'; END IF;
 SELECT * INTO tail FROM synthetic_alliance_visibility_events WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id ORDER BY stream_revision DESC LIMIT 1;
 IF FOUND THEN
  IF tail.stream_revision=9223372036854775807 OR NEW.stream_revision IS DISTINCT FROM tail.stream_revision+1
  OR tail.occurred_epoch>now_epoch OR tail.round_revision>NEW.round_revision OR tail.alliance_revision>NEW.alliance_revision
  THEN RAISE EXCEPTION 'Visibility stream revision denied'; END IF;
 ELSIF NEW.stream_revision IS DISTINCT FROM 0::bigint THEN RAISE EXCEPTION 'Visibility initial revision denied';
 END IF;
 NEW.occurred_epoch:=now_epoch;
 IF NEW.action='message_send' THEN
  IF NEW.relationship_id IS NOT NULL OR NEW.relationship_revision IS NOT NULL OR NEW.target_id IS NOT NULL
  OR NEW.body IS NULL OR NEW.body COLLATE "C" !~ '^[ -~]{1,500}$' OR btrim(NEW.body)=''
  THEN RAISE EXCEPTION 'Invalid fixture message'; END IF;
 ELSE
  IF NEW.target_id IS NULL OR NEW.target_id=NEW.actor_id OR NEW.body IS NOT NULL
  OR NOT EXISTS(SELECT 1 FROM empires WHERE round_id=NEW.round_id AND id=NEW.target_id)
  THEN RAISE EXCEPTION 'Invalid enemy target'; END IF;
  IF NEW.action='enemy_add' THEN
   IF NEW.relationship_id IS NOT NULL OR NEW.relationship_revision IS DISTINCT FROM 0::smallint
   OR EXISTS(SELECT 1 FROM synthetic_alliance_memberships WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND empire_id=NEW.target_id)
   OR EXISTS(SELECT 1 FROM synthetic_alliance_enemy_list WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND target_id=NEW.target_id)
   THEN RAISE EXCEPTION 'Duplicate or invalid enemy relationship'; END IF;
   NEW.relationship_id:=NEW.id;
  ELSE
   SELECT * INTO root FROM synthetic_alliance_visibility_events WHERE round_id=NEW.round_id AND id=NEW.relationship_id AND action='enemy_add';
   IF NOT FOUND OR NEW.relationship_revision IS DISTINCT FROM 1::smallint OR root.alliance_id<>NEW.alliance_id OR root.target_id<>NEW.target_id
   OR root.actor_id<>NEW.actor_id OR root.actor_revision>NEW.actor_revision
   OR NOT EXISTS(SELECT 1 FROM synthetic_alliance_enemy_list WHERE round_id=NEW.round_id AND alliance_id=NEW.alliance_id AND relationship_id=root.id)
   THEN RAISE EXCEPTION 'Enemy relationship not active'; END IF;
  END IF;
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER synthetic_visibility_guard BEFORE INSERT ON synthetic_alliance_visibility_events FOR EACH ROW EXECUTE FUNCTION se_visibility_guard();
CREATE TRIGGER synthetic_visibility_immutable BEFORE UPDATE OR DELETE ON synthetic_alliance_visibility_events FOR EACH ROW EXECUTE FUNCTION se_immutable_row();
CREATE TRIGGER synthetic_visibility_no_truncate BEFORE TRUNCATE ON synthetic_alliance_visibility_events FOR EACH STATEMENT EXECUTE FUNCTION se_immutable_row();
