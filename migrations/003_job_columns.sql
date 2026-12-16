-- Columns needed by the job runner, comparison, findings and notifications (SPECIFICATION steps 6-10).
-- 001_init.sql and 002_fix_purge_triggers.sql stay unchanged.
--
-- * data_fingerprint: DataVersion fingerprint ("tile@Last-Modified,...") of the probe that preceded the routing.
--   The skip rule of SPECIFICATION section 8.3 compares it with the comparison base (last completed run or the
--   reference). data_timestamp keeps the snapshotTime estimate used for T1/T2 of the attribution (section 11.2).
--   Not covered by trg_reference_immutable on purpose: it is set once when the candidate is inserted.
-- * check_chunks.error_class: ErrorClass of the last failure; ROUTING_FAILURE is retried exactly once (section 10.1).
-- * notifications.data: JSON {"findings": {"<finding id>": <deviation id>}} so that notified_deviation_id and the
--   "notified" event can be written after the mail was actually sent (section 12.1).

ALTER TABLE check_runs ADD COLUMN data_fingerprint TEXT;
ALTER TABLE reference_routes ADD COLUMN data_fingerprint TEXT;
ALTER TABLE check_chunks ADD COLUMN error_class TEXT;
ALTER TABLE notifications ADD COLUMN data TEXT;

CREATE INDEX idx_dev_finding ON deviations(finding_id);
CREATE INDEX idx_notifications_status ON notifications(status, created_at);
CREATE INDEX idx_attr_status ON attributions(status, next_attempt_at);
