<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Existing v0.4C receipts retain their original meaning and have no historical snapshot.
ALTER TABLE empire_skirmish_receipts ADD COLUMN participation_version smallint NOT NULL DEFAULT 0,
 ADD COLUMN participation_payload text;
ALTER TABLE empire_skirmish_receipts ALTER COLUMN participation_version SET DEFAULT 1;
ALTER TABLE empire_skirmish_receipts ADD CONSTRAINT skirmish_participation_format CHECK(
 (participation_version=0 AND participation_payload IS NULL) OR
 (participation_version=1 AND participation_payload IS NOT NULL AND jsonb_typeof(participation_payload::jsonb)='object'));
CREATE FUNCTION se_participation_side(rid bigint,eid bigint,rev bigint) RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE n bigint; v bigint; t1 bigint; t2 bigint; t3 bigint; t4 bigint; total numeric; cap numeric; covered numeric; overflowed boolean; rows_found bigint;
BEGIN
 IF NOT EXISTS(SELECT 1 FROM empires WHERE round_id=rid AND id=eid AND revision=rev) THEN RAISE EXCEPTION 'Participation revision mismatch'; END IF;
 SELECT count(*),max(quantity) FILTER(WHERE resource_id='RES-004'),max(quantity) FILTER(WHERE resource_id='RES-009'),
  max(quantity) FILTER(WHERE resource_id='RES-010'),max(quantity) FILTER(WHERE resource_id='RES-011'),
  max(quantity) FILTER(WHERE resource_id='RES-012'),max(quantity) FILTER(WHERE resource_id='RES-013')
 INTO rows_found,n,v,t1,t2,t3,t4 FROM empire_inventory WHERE round_id=rid AND empire_id=eid;
 IF rows_found<>11 OR n IS NULL OR v IS NULL OR t1 IS NULL OR t2 IS NULL OR t3 IS NULL OR t4 IS NULL OR least(n,v,t1,t2,t3,t4)<0
 THEN RAISE EXCEPTION 'Participation inventory mismatch'; END IF;
 total:=t1::numeric+t2+t3+t4;
 IF total>9223372036854775807 THEN RAISE EXCEPTION 'Participation equipment overflow'; END IF;
 cap:=v::numeric*6;
 overflowed:=cap>9223372036854775807;
 covered:=least(n::numeric,cap);
 RETURN jsonb_build_object(
  'empire_id',eid,'revision',rev,'tiers',jsonb_build_object('RES-010',t1,'RES-011',t2,'RES-012',t3,'RES-013',t4),
  'total_equipment',total,'enforcers',n,'equipment_covered_count',least(total,n::numeric),
  'equipment_shortage',greatest(0,n::numeric-total),'equipment_coverage_percent',CASE WHEN n=0 THEN 100 ELSE least(100,div(total*100,n)) END,
  'vehicles',v,'capacity_per_vehicle',6,'theoretical_capacity',CASE WHEN overflowed THEN NULL ELSE cap END,
  'capacity_overflow',overflowed,'capacity_covered_count',covered,'capacity_shortage',n::numeric-covered);
END;
$$;
CREATE FUNCTION se_check_participation_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE enc synthetic_encounters%ROWTYPE; expected jsonb; locked_count bigint;
BEGIN
 IF current_database()<>'streetsempire_test' OR NEW.participation_version<>1 OR NEW.participation_payload IS NULL
 THEN RAISE EXCEPTION 'New synthetic settlement requires participation snapshot'; END IF;
 PERFORM 1 FROM rounds WHERE id=NEW.round_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Participation round missing'; END IF;
 SELECT * INTO enc FROM synthetic_encounters WHERE id=NEW.encounter_id;
 IF NOT FOUND OR enc.round_id<>NEW.round_id OR enc.actor_empire_id<>NEW.empire_id
  OR enc.target_empire_id<>NEW.target_empire_id OR enc.actor_revision<>NEW.requested_revision
  OR enc.target_revision<>NEW.target_revision OR enc.category<>'PVP-001' OR enc.actor_empire_id=enc.target_empire_id
 THEN RAISE EXCEPTION 'Participation encounter mismatch'; END IF;
 -- Serialize with the existing round/empire state guards before reading either inventory.
 PERFORM 1 FROM empires WHERE round_id=NEW.round_id AND id IN (NEW.empire_id,NEW.target_empire_id) ORDER BY id FOR UPDATE;
 GET DIAGNOSTICS locked_count=ROW_COUNT;
 IF locked_count<>2 THEN RAISE EXCEPTION 'Participation participants missing'; END IF;
 expected:=jsonb_build_object('version',1,'round_id',NEW.round_id,'encounter_id',NEW.encounter_id,
  'actor',se_participation_side(NEW.round_id,NEW.empire_id,NEW.requested_revision),
  'target',se_participation_side(NEW.round_id,NEW.target_empire_id,NEW.target_revision),
  'allocation',NULL,'effectiveness',NULL,'combat_modifiers',NULL,'equipment_losses',NULL,'vehicle_losses',NULL,'actual_vehicle_participation',NULL);
 IF NEW.participation_payload::jsonb IS DISTINCT FROM expected THEN RAISE EXCEPTION 'Participation snapshot mismatch'; END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER skirmish_participation_insert_guard BEFORE INSERT ON empire_skirmish_receipts
 FOR EACH ROW EXECUTE FUNCTION se_check_participation_insert();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM empire_skirmish_receipts WHERE participation_version<>0 OR participation_payload IS NOT NULL)
 THEN RAISE EXCEPTION 'Participation history exists; forward migration required'; END IF;
END; $$;
DROP TRIGGER skirmish_participation_insert_guard ON empire_skirmish_receipts;
DROP FUNCTION se_check_participation_insert();
DROP FUNCTION se_participation_side(bigint,bigint,bigint);
ALTER TABLE empire_skirmish_receipts DROP CONSTRAINT skirmish_participation_format,
 DROP COLUMN participation_payload,DROP COLUMN participation_version;
SQL);
    }
};
