DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM synthetic_invitation_events) OR EXISTS(SELECT 1 FROM synthetic_invitation_pending)
 THEN RAISE EXCEPTION 'Invitation history exists; forward migration required'; END IF;
END; $$;
DROP TABLE synthetic_invitation_pending;
DROP TABLE synthetic_invitation_events;
DROP FUNCTION se_invitation_project();
DROP FUNCTION se_invitation_pending_guard();
DROP FUNCTION se_invitation_guard();
CREATE OR REPLACE FUNCTION se_alliance_membership_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF current_database()<>'streetsempire_test' OR pg_trigger_depth()<>2 OR TG_OP='UPDATE'
 THEN RAISE EXCEPTION 'Direct alliance membership mutation denied'; END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END;
$$;
