-- Audit remediation (Codex 2026-12-23). Prior migrations stay unchanged.

-- One summary mail row per finished check run (AUDIT-002).
CREATE UNIQUE INDEX IF NOT EXISTS idx_notifications_run_summary_unique
ON notifications(run_id)
WHERE kind = 'run_summary' AND run_id IS NOT NULL;

-- confirmed_at cannot be cleared; status transitions guarded (AUDIT-021).
CREATE TRIGGER IF NOT EXISTS trg_reference_confirmed_at_no_clear
BEFORE UPDATE OF confirmed_at ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL AND NEW.confirmed_at IS NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed_at cannot be cleared');
END;

CREATE TRIGGER IF NOT EXISTS trg_reference_confirmed_status
BEFORE UPDATE OF status ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL AND OLD.status = 'confirmed' AND NEW.status NOT IN ('confirmed', 'superseded')
BEGIN
  SELECT RAISE(ABORT, 'invalid confirmed reference status transition');
END;

-- Immutable comparison fields after confirmation (AUDIT-021).
CREATE TRIGGER IF NOT EXISTS trg_reference_immutable_meta
BEFORE UPDATE OF engine_version, profile, profile_hash, data_timestamp, data_fingerprint ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference metadata is immutable');
END;

-- Sub-second pause tracking for provider politeness (AUDIT-019).
ALTER TABLE provider_state ADD COLUMN last_request_subsec INTEGER NOT NULL DEFAULT 0;