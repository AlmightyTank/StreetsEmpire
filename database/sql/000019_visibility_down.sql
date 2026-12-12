DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM synthetic_alliance_visibility_events)
 THEN RAISE EXCEPTION 'Visibility history exists; forward migration required'; END IF;
END; $$;
DROP VIEW synthetic_alliance_membership_notifications;
DROP VIEW synthetic_alliance_enemy_list;
DROP TABLE synthetic_alliance_visibility_events;
DROP FUNCTION se_visibility_guard();
