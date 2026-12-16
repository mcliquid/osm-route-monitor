-- Fix for trg_reference_no_delete from 001_init.sql.
--
-- SQLite deletes the parent row BEFORE its ON DELETE CASCADE actions run. When a soft-deleted
-- route is purged, the trigger therefore no longer finds the route row, reads deleted_at as NULL
-- and aborts the cascade ("confirmed reference cannot be deleted"). The purge in ARCHITECTURE §5
-- ("Löschen einer Route") could never succeed.
--
-- New rule, same protection:
--   * A confirmed/superseded reference can be deleted directly only if its route is soft-deleted.
--   * During a cascade the route row is already gone, so the reference may go. The guard for
--     that case moves to a trigger on routes: a route without deleted_at cannot be purged while
--     it still has confirmed/superseded references.

DROP TRIGGER trg_reference_no_delete;

CREATE TRIGGER trg_reference_no_delete
BEFORE DELETE ON reference_routes
WHEN OLD.status IN ('confirmed','superseded')
 AND EXISTS (SELECT 1 FROM routes WHERE id = OLD.route_id AND deleted_at IS NULL)
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference cannot be deleted');
END;

CREATE TRIGGER trg_route_no_purge
BEFORE DELETE ON routes
WHEN OLD.deleted_at IS NULL
 AND EXISTS (SELECT 1 FROM reference_routes WHERE route_id = OLD.id AND status IN ('confirmed','superseded'))
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference cannot be deleted');
END;
