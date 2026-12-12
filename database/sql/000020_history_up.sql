-- Read-only lifecycle and membership interval projections; no new mutation authority.
CREATE VIEW synthetic_alliance_lifecycle AS
 SELECT a.*, CASE WHEN r.state='ARCHIVED' THEN 'archived'
 WHEN r.state='ACTIVE' AND clock_timestamp()<r.ends_at AND clock_timestamp()>=r.starts_at THEN 'active'
 ELSE 'closed' END AS lifecycle
 FROM synthetic_alliances a JOIN rounds r ON r.id=a.round_id;
CREATE VIEW synthetic_alliance_membership_intervals AS
 SELECT j.id AS interval_id,j.round_id,j.alliance_id,j.empire_id,j.revision AS joined_revision,
 j.occurred_epoch AS joined_epoch,j.kind AS admission_kind,
 x.id AS departure_event_id,x.revision AS departed_revision,x.occurred_epoch AS departed_epoch,x.kind AS departure_kind,
 i.invitation_id,d.id AS administration_id
 FROM synthetic_alliance_events j
 LEFT JOIN LATERAL (
 SELECT e.* FROM synthetic_alliance_events e WHERE e.round_id=j.round_id AND e.alliance_id=j.alliance_id
 AND e.empire_id=j.empire_id AND e.revision>j.revision ORDER BY e.revision LIMIT 1
 ) x ON true
 LEFT JOIN synthetic_invitation_events i ON i.round_id=j.round_id AND i.join_event_id=j.id
 LEFT JOIN synthetic_administration_events d ON d.round_id=j.round_id AND d.removal_event_id=x.id
 WHERE j.kind IN ('fixture_create','fixture_join');
CREATE INDEX synthetic_membership_interval_idx ON synthetic_alliance_events(round_id,empire_id,alliance_id,revision);
