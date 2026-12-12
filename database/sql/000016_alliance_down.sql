DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM synthetic_alliance_events) OR EXISTS(SELECT 1 FROM synthetic_alliance_memberships)
 THEN RAISE EXCEPTION 'Alliance history exists; forward migration required'; END IF;
END; $$;
DROP VIEW synthetic_alliances;
DROP TABLE synthetic_alliance_memberships;
DROP TABLE synthetic_alliance_events;
DROP FUNCTION se_alliance_project_event();
DROP FUNCTION se_alliance_membership_guard();
DROP FUNCTION se_alliance_event_guard();
