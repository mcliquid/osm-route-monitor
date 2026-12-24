PRAGMA foreign_keys = ON;

CREATE TABLE schema_migrations (
  version     INTEGER PRIMARY KEY,
  applied_at  TEXT NOT NULL
);

-- Key/value bootstrap state (schema version, cron stamps, provider backoff, maintenance)
CREATE TABLE meta (
  key    TEXT PRIMARY KEY,
  value  TEXT NOT NULL
);

INSERT INTO meta (key, value) VALUES ('schema_version', '1');

CREATE TABLE routes (
  id                    INTEGER PRIMARY KEY,
  name                  TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
  description           TEXT NOT NULL DEFAULT '',
  status                TEXT NOT NULL DEFAULT 'draft'
                        CHECK (status IN ('draft','setup_running','awaiting_confirmation','active','paused','setup_failed')),
  profile               TEXT NOT NULL DEFAULT 'fastbike',
  check_interval_days   INTEGER NOT NULL DEFAULT 7 CHECK (check_interval_days BETWEEN 2 AND 60),
  paused                INTEGER NOT NULL DEFAULT 0,
  reference_id          INTEGER REFERENCES reference_routes(id),
  next_check_at         TEXT,
  last_ok_at            TEXT,
  gpx_original          BLOB NOT NULL,
  gpx_original_name     TEXT NOT NULL,
  gpx_sha256            TEXT NOT NULL,
  gpx_geometry          TEXT NOT NULL,
  gpx_length_m          REAL NOT NULL,
  is_loop               INTEGER NOT NULL DEFAULT 0,
  bbox                  TEXT NOT NULL,
  deleted_at            TEXT,
  created_at            TEXT NOT NULL,
  updated_at            TEXT NOT NULL
);
CREATE INDEX idx_routes_due ON routes(status, next_check_at) WHERE deleted_at IS NULL;

CREATE TRIGGER trg_route_soft_delete_required
BEFORE DELETE ON routes
WHEN OLD.deleted_at IS NULL
BEGIN
  SELECT RAISE(ABORT, 'route must be soft-deleted before purge');
END;

CREATE TABLE reference_routes (
  id               INTEGER PRIMARY KEY,
  route_id         INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  waypoints        TEXT NOT NULL,
  geometry         TEXT NOT NULL,
  length_m         REAL NOT NULL,
  chunks           TEXT NOT NULL,
  way_segments     TEXT NOT NULL,
  waypoint_snaps   TEXT NOT NULL,
  gpx_divergence   TEXT NOT NULL DEFAULT '[]',
  engine_version   TEXT NOT NULL,
  profile          TEXT NOT NULL,
  profile_hash     TEXT,
  status           TEXT NOT NULL CHECK (status IN ('candidate','confirmed','superseded','discarded')),
  created_run_id   INTEGER,
  created_at       TEXT NOT NULL,
  confirmed_at     TEXT
);
CREATE INDEX idx_ref_route ON reference_routes(route_id, status);

CREATE TRIGGER trg_reference_immutable
BEFORE UPDATE OF geometry, chunks, way_segments, waypoints, length_m ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference is immutable');
END;

CREATE TRIGGER trg_reference_confirmed_at_no_clear
BEFORE UPDATE OF confirmed_at ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL AND NEW.confirmed_at IS NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed_at cannot be cleared');
END;

CREATE TRIGGER trg_reference_confirmed_status
BEFORE UPDATE OF status ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL AND OLD.status = 'confirmed' AND NEW.status NOT IN ('confirmed', 'superseded')
BEGIN
  SELECT RAISE(ABORT, 'invalid confirmed reference status transition');
END;

CREATE TRIGGER trg_reference_immutable_meta
BEFORE UPDATE OF engine_version, profile, profile_hash ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference metadata is immutable');
END;

CREATE TRIGGER trg_reference_no_delete
BEFORE DELETE ON reference_routes
WHEN OLD.status = 'confirmed'
 AND EXISTS (SELECT 1 FROM routes WHERE id = OLD.route_id AND deleted_at IS NULL)
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference cannot be deleted');
END;

CREATE TRIGGER trg_reference_no_direct_confirm
BEFORE INSERT ON reference_routes
WHEN NEW.status = 'confirmed' OR NEW.confirmed_at IS NOT NULL
BEGIN
  SELECT RAISE(ABORT, 'reference must be confirmed from candidate');
END;

CREATE TABLE runs (
  id               INTEGER PRIMARY KEY,
  route_id         INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  reference_id     INTEGER REFERENCES reference_routes(id),
  kind             TEXT NOT NULL CHECK (kind IN ('setup','check')),
  trigger          TEXT NOT NULL CHECK (trigger IN ('scheduled','manual','recheck','setup')),
  waypoints        TEXT NOT NULL,
  pass             INTEGER NOT NULL DEFAULT 0,
  status           TEXT NOT NULL CHECK (status IN ('waiting','running','completed','failed','cancelled')),
  outcome          TEXT CHECK (outcome IN ('clean','deviations','routing_failure')),
  local_attempts   INTEGER NOT NULL DEFAULT 0,
  profile_hash     TEXT,
  engine_version   TEXT,
  error_message    TEXT,
  summary          TEXT NOT NULL DEFAULT '{}',
  chunks_total     INTEGER NOT NULL DEFAULT 0,
  chunks_done      INTEGER NOT NULL DEFAULT 0,
  queued_at        TEXT NOT NULL,
  started_at       TEXT,
  finished_at      TEXT
);
CREATE INDEX idx_runs_route ON runs(route_id, queued_at);
CREATE INDEX idx_runs_status ON runs(status);
CREATE UNIQUE INDEX uq_runs_active ON runs(route_id)
  WHERE status IN ('waiting','running');

CREATE TABLE run_chunks (
  id              INTEGER PRIMARY KEY,
  run_id          INTEGER NOT NULL REFERENCES runs(id) ON DELETE CASCADE,
  chunk_index     INTEGER NOT NULL,
  wp_from         INTEGER NOT NULL,
  wp_to           INTEGER NOT NULL,
  status          TEXT NOT NULL CHECK (status IN ('open','done','no_route','failed')),
  attempts        INTEGER NOT NULL DEFAULT 0,
  next_attempt_at TEXT,
  error_class     TEXT,
  http_status     INTEGER,
  error_message   TEXT,
  geometry        TEXT,
  way_segments    TEXT,
  engine_version  TEXT,
  duration_ms     INTEGER,
  UNIQUE(run_id, chunk_index)
);
CREATE INDEX idx_chunks_run ON run_chunks(run_id, status, next_attempt_at);

CREATE TABLE findings (
  id                  INTEGER PRIMARY KEY,
  route_id            INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  reference_id        INTEGER NOT NULL REFERENCES reference_routes(id),
  kind                TEXT NOT NULL CHECK (kind IN ('detour','geometry_shift','waypoint_shift','routing_failure','road_class')),
  state               TEXT NOT NULL CHECK (state IN ('open','ignored','resolved')),
  severity            TEXT NOT NULL CHECK (severity IN ('minor','major')),
  title               TEXT NOT NULL,
  ref_from_m          REAL NOT NULL,
  ref_to_m            REAL NOT NULL,
  ref_geometry        TEXT NOT NULL DEFAULT '',
  cur_geometry        TEXT NOT NULL DEFAULT '',
  delta_length_m      REAL NOT NULL DEFAULT 0,
  max_distance_m      REAL NOT NULL DEFAULT 0,
  fingerprint         TEXT NOT NULL,
  last_reported_at    TEXT,
  mail_pending        INTEGER NOT NULL DEFAULT 0,
  note                TEXT NOT NULL DEFAULT '',
  first_run_id        INTEGER NOT NULL REFERENCES runs(id),
  last_seen_run_id    INTEGER NOT NULL REFERENCES runs(id),
  resolved_run_id     INTEGER REFERENCES runs(id),
  created_at          TEXT NOT NULL,
  updated_at          TEXT NOT NULL
);
CREATE INDEX idx_findings_route ON findings(route_id, state);
CREATE INDEX idx_findings_mail ON findings(mail_pending) WHERE mail_pending = 1;

CREATE TABLE api_usage (
  day       TEXT NOT NULL,
  requests  INTEGER NOT NULL DEFAULT 0,
  errors    INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (day)
);

CREATE TABLE login_attempts (
  id        INTEGER PRIMARY KEY,
  ip_hash   TEXT NOT NULL,
  at        TEXT NOT NULL,
  success   INTEGER NOT NULL
);
