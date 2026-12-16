PRAGMA foreign_keys = ON;

CREATE TABLE schema_migrations (
  version     INTEGER PRIMARY KEY,
  applied_at  TEXT NOT NULL
);

-- Eine überwachte Strecke
CREATE TABLE routes (
  id                    INTEGER PRIMARY KEY,
  name                  TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
  description           TEXT NOT NULL DEFAULT '',
  status                TEXT NOT NULL DEFAULT 'draft'
                        CHECK (status IN ('draft','setup_running','awaiting_confirmation','active','paused','setup_failed')),
  profile               TEXT NOT NULL DEFAULT 'fastbike',
  check_interval_days   INTEGER NOT NULL DEFAULT 7 CHECK (check_interval_days BETWEEN 2 AND 60),
  next_check_at         TEXT,                       -- NULL solange nicht 'active'
  last_check_at         TEXT,
  last_run_id           INTEGER,
  current_reference_id  INTEGER REFERENCES reference_routes(id),
  gpx_path              TEXT NOT NULL,              -- relativ zu data/, z.B. gpx/3/ab12….gpx
  gpx_sha256            TEXT NOT NULL,
  gpx_original_name     TEXT NOT NULL,              -- nur Anzeige, nie als Pfad verwendet
  gpx_geometry          TEXT NOT NULL,              -- vereinfachter Track (Encoded Polyline)
  gpx_length_m          REAL NOT NULL,
  is_loop               INTEGER NOT NULL DEFAULT 0,
  bbox                  TEXT NOT NULL,              -- JSON [minLon,minLat,maxLon,maxLat]
  created_at            TEXT NOT NULL,
  updated_at            TEXT NOT NULL,
  deleted_at            TEXT                        -- Soft-Delete, endgültiges Löschen per Aktion
);
CREATE INDEX idx_routes_due ON routes(status, next_check_at);

-- Stützpunktsätze (versioniert, unveränderlich)
CREATE TABLE waypoint_sets (
  id           INTEGER PRIMARY KEY,
  route_id     INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  version      INTEGER NOT NULL,
  source       TEXT NOT NULL CHECK (source IN ('auto','refined','manual')),
  waypoints    TEXT NOT NULL,   -- JSON [{"lat":..,"lon":..,"gpx_pos_m":..,"ref_pos_m":..|null,"locked":0|1}]
  created_at   TEXT NOT NULL,
  UNIQUE(route_id, version)
);

-- Referenzrouten: Kandidaten und bestätigte (bestätigte sind unveränderlich)
CREATE TABLE reference_routes (
  id               INTEGER PRIMARY KEY,
  route_id         INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  waypoint_set_id  INTEGER NOT NULL REFERENCES waypoint_sets(id),
  status           TEXT NOT NULL CHECK (status IN ('candidate','confirmed','superseded','discarded')),
  geometry         TEXT NOT NULL,          -- Encoded Polyline, vollständige Route
  length_m         REAL NOT NULL,
  chunks           TEXT NOT NULL,          -- JSON [{"index":0,"wp_from":0,"wp_to":10,"ref_from_m":0,"ref_to_m":49870}]
  way_segments     TEXT NOT NULL,          -- JSON [{"from_m":..,"to_m":..,"waytags":"highway=secondary surface=asphalt"}]
  waypoint_snaps   TEXT NOT NULL,          -- JSON [{"wp":0,"ref_pos_m":..,"snap_dist_m":..}]
  gpx_divergence   TEXT NOT NULL,          -- JSON Liste der GPX↔Referenz-Abweichungen (Anzeige bei Bestätigung)
  engine_version   TEXT NOT NULL,          -- BRouter "creator"
  profile          TEXT NOT NULL,
  profile_hash     TEXT,                   -- sha256 des .brf, NULL wenn nicht ermittelbar
  data_timestamp   TEXT,                   -- Last-Modified der .rd5-Kachel(n), max
  created_run_id   INTEGER,
  created_at       TEXT NOT NULL,
  confirmed_at     TEXT,
  confirm_note     TEXT NOT NULL DEFAULT ''
);
CREATE INDEX idx_ref_route ON reference_routes(route_id, status);

-- Schutz: bestätigte Referenz-Geometrie ist unveränderlich (Anforderung 19)
CREATE TRIGGER trg_reference_immutable
BEFORE UPDATE OF geometry, chunks, way_segments, waypoint_set_id, length_m ON reference_routes
WHEN OLD.confirmed_at IS NOT NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference is immutable');
END;
CREATE TRIGGER trg_reference_no_delete
BEFORE DELETE ON reference_routes
WHEN OLD.status IN ('confirmed','superseded')
 AND (SELECT deleted_at FROM routes WHERE id = OLD.route_id) IS NULL
BEGIN
  SELECT RAISE(ABORT, 'confirmed reference cannot be deleted');
END;

-- Prüfläufe (auch Setup-Läufe)
CREATE TABLE check_runs (
  id               INTEGER PRIMARY KEY,
  route_id         INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  reference_id     INTEGER REFERENCES reference_routes(id),   -- NULL bei Setup
  waypoint_set_id  INTEGER NOT NULL REFERENCES waypoint_sets(id),
  trigger          TEXT NOT NULL CHECK (trigger IN ('scheduled','manual','setup','recheck')),
  status           TEXT NOT NULL CHECK (status IN ('queued','probing','routing','comparing','attributing','completed','skipped_unchanged','failed_technical','cancelled')),
  outcome          TEXT CHECK (outcome IN ('clean','deviations','routing_failure')),
  queued_at        TEXT NOT NULL,
  started_at       TEXT,
  finished_at      TEXT,
  data_timestamp   TEXT,
  engine_version   TEXT,
  profile_hash     TEXT,
  chunks_total     INTEGER NOT NULL DEFAULT 0,
  chunks_done      INTEGER NOT NULL DEFAULT 0,
  geometry         TEXT,                    -- zusammengesetztes aktuelles Routing
  length_m         REAL,
  waypoint_snaps   TEXT,
  error_class      TEXT,                    -- siehe SPECIFICATION §10
  error_message    TEXT,
  summary          TEXT                     -- JSON: Anzahl Abweichungen, Δ Länge etc.
);
CREATE INDEX idx_runs_route ON check_runs(route_id, queued_at);
CREATE INDEX idx_runs_status ON check_runs(status);
-- Nur ein aktiver Lauf pro Route (Anforderung: keine doppelten Prüfprozesse)
CREATE UNIQUE INDEX uq_runs_active ON check_runs(route_id)
  WHERE status IN ('queued','probing','routing','comparing','attributing');

CREATE TABLE check_chunks (
  id              INTEGER PRIMARY KEY,
  run_id          INTEGER NOT NULL REFERENCES check_runs(id) ON DELETE CASCADE,
  chunk_index     INTEGER NOT NULL,
  wp_from         INTEGER NOT NULL,
  wp_to           INTEGER NOT NULL,
  status          TEXT NOT NULL CHECK (status IN ('pending','done','failed_transient','failed_routing')),
  attempts        INTEGER NOT NULL DEFAULT 0,
  next_attempt_at TEXT,
  http_status     INTEGER,
  error_message   TEXT,
  geometry        TEXT,
  way_segments    TEXT,
  engine_version  TEXT,
  duration_ms     INTEGER,
  UNIQUE(run_id, chunk_index)
);

-- Einzelne in einem Lauf erkannte Abweichung (Beobachtung)
CREATE TABLE deviations (
  id                 INTEGER PRIMARY KEY,
  run_id             INTEGER NOT NULL REFERENCES check_runs(id) ON DELETE CASCADE,
  finding_id         INTEGER REFERENCES findings(id),
  kind               TEXT NOT NULL CHECK (kind IN ('detour','geometry_shift','waypoint_shift','routing_failure')),
  ref_from_m         REAL NOT NULL,
  ref_to_m           REAL NOT NULL,
  ref_length_m       REAL NOT NULL,
  cur_length_m       REAL NOT NULL,
  delta_length_m     REAL NOT NULL,
  max_distance_m     REAL NOT NULL,
  ref_part           TEXT NOT NULL,        -- Encoded Polyline
  cur_part           TEXT NOT NULL,
  bbox               TEXT NOT NULL,        -- JSON, gepuffert
  ref_waytags        TEXT NOT NULL,        -- JSON Liste dominanter Way-Tags
  cur_waytags        TEXT NOT NULL,
  severity           TEXT NOT NULL CHECK (severity IN ('minor','major')),
  fingerprint        TEXT NOT NULL
);
CREATE INDEX idx_dev_run ON deviations(run_id);

-- Meldung (über Läufe hinweg verfolgt)
CREATE TABLE findings (
  id                  INTEGER PRIMARY KEY,
  route_id            INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  reference_id        INTEGER NOT NULL REFERENCES reference_routes(id),
  kind                TEXT NOT NULL CHECK (kind IN ('detour','geometry_shift','waypoint_shift','routing_failure')),
  state               TEXT NOT NULL CHECK (state IN ('open','accepted','ignored','osm_error','resolved','superseded')),
  severity            TEXT NOT NULL CHECK (severity IN ('minor','major')),
  title               TEXT NOT NULL,
  ref_from_m          REAL NOT NULL,
  ref_to_m            REAL NOT NULL,
  first_run_id        INTEGER NOT NULL REFERENCES check_runs(id),
  last_seen_run_id    INTEGER NOT NULL REFERENCES check_runs(id),
  resolved_run_id     INTEGER REFERENCES check_runs(id),
  latest_deviation_id INTEGER REFERENCES deviations(id),
  fingerprint         TEXT NOT NULL,
  notified_deviation_id INTEGER REFERENCES deviations(id), -- zuletzt per Mail gemeldete Abweichung
  ignore_until        TEXT,
  resolved_at         TEXT,
  likely_cause        TEXT NOT NULL DEFAULT 'unknown'
                      CHECK (likely_cause IN ('unknown','osm_change','engine_or_profile_change','no_osm_change_found')),
  created_at          TEXT NOT NULL,
  updated_at          TEXT NOT NULL
);
CREATE INDEX idx_findings_route ON findings(route_id, state);

CREATE TABLE finding_events (
  id          INTEGER PRIMARY KEY,
  finding_id  INTEGER NOT NULL REFERENCES findings(id) ON DELETE CASCADE,
  at          TEXT NOT NULL,
  type        TEXT NOT NULL CHECK (type IN ('detected','changed','seen','state_changed','resolved','reopened','notified','note','recheck_requested')),
  from_state  TEXT,
  to_state    TEXT,
  actor       TEXT NOT NULL CHECK (actor IN ('system','user')),
  run_id      INTEGER REFERENCES check_runs(id),
  note        TEXT NOT NULL DEFAULT '',
  data        TEXT                          -- JSON
);
CREATE INDEX idx_events_finding ON finding_events(finding_id, at);
CREATE INDEX idx_events_at ON finding_events(at);

-- Ursachenermittlung je Abweichung
CREATE TABLE attributions (
  id             INTEGER PRIMARY KEY,
  deviation_id   INTEGER NOT NULL UNIQUE REFERENCES deviations(id) ON DELETE CASCADE,
  status         TEXT NOT NULL CHECK (status IN ('pending','done','failed','skipped_limit','skipped_disabled')),
  t1             TEXT NOT NULL,
  t2             TEXT NOT NULL,
  bbox           TEXT NOT NULL,
  query_hash     TEXT NOT NULL,
  attempts       INTEGER NOT NULL DEFAULT 0,
  next_attempt_at TEXT,
  fetched_at     TEXT,
  error_message  TEXT
);

CREATE TABLE candidate_objects (
  id               INTEGER PRIMARY KEY,
  attribution_id   INTEGER NOT NULL REFERENCES attributions(id) ON DELETE CASCADE,
  osm_type         TEXT NOT NULL CHECK (osm_type IN ('node','way','relation')),
  osm_id           INTEGER NOT NULL,
  action           TEXT NOT NULL CHECK (action IN ('create','modify','delete')),
  old_version      INTEGER,
  new_version      INTEGER,
  changeset_id     INTEGER,
  osm_user         TEXT,
  changed_at       TEXT,
  tag_diff         TEXT NOT NULL,     -- JSON {"added":{},"removed":{},"changed":{"k":["alt","neu"]}}
  geometry_changed INTEGER NOT NULL,
  old_geometry     TEXT,              -- Encoded Polyline / Punkt
  new_geometry     TEXT,
  distance_m       REAL NOT NULL,     -- Abstand zum betroffenen Abschnitt
  score            REAL NOT NULL,
  reasons          TEXT NOT NULL      -- JSON Liste lesbarer Gründe
);
CREATE INDEX idx_cand_attr ON candidate_objects(attribution_id, score DESC);

-- Cache geschlossener Changesets (unveränderlich)
CREATE TABLE changesets (
  id          INTEGER PRIMARY KEY,   -- OSM-Changeset-ID
  osm_user    TEXT,
  created_at  TEXT,
  closed_at   TEXT,
  comment     TEXT,
  source      TEXT,
  created_by  TEXT,
  fetched_at  TEXT NOT NULL
);

-- Generischer HTTP-Cache (Profil-Datei, Overpass-Antworten)
CREATE TABLE http_cache (
  cache_key   TEXT PRIMARY KEY,      -- sha256(method+url+body)
  url         TEXT NOT NULL,
  status      INTEGER NOT NULL,
  headers     TEXT NOT NULL,         -- JSON
  body        BLOB,                  -- gzcompress
  fetched_at  TEXT NOT NULL,
  expires_at  TEXT NOT NULL
);

-- Verbrauchszähler und Limits
CREATE TABLE api_usage (
  day         TEXT NOT NULL,         -- YYYY-MM-DD (UTC)
  provider    TEXT NOT NULL,         -- brouter | brouter_probe | overpass | osm_api
  requests    INTEGER NOT NULL DEFAULT 0,
  bytes       INTEGER NOT NULL DEFAULT 0,
  errors      INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (day, provider)
);

CREATE TABLE provider_state (
  provider              TEXT PRIMARY KEY,
  consecutive_failures  INTEGER NOT NULL DEFAULT 0,
  backoff_until         TEXT,          -- keine Requests vor diesem Zeitpunkt
  circuit_open_until    TEXT,
  last_request_at       TEXT,          -- für Mindestpause zwischen Requests
  last_error            TEXT
);

CREATE TABLE manual_checks (
  id         INTEGER PRIMARY KEY,
  route_id   INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE,
  at         TEXT NOT NULL
);
CREATE INDEX idx_manual_at ON manual_checks(at);

CREATE TABLE locks (
  name        TEXT PRIMARY KEY,
  owner       TEXT NOT NULL,         -- zufällige ID des Requests
  acquired_at TEXT NOT NULL,
  expires_at  TEXT NOT NULL
);

CREATE TABLE notifications (
  id          INTEGER PRIMARY KEY,
  run_id      INTEGER REFERENCES check_runs(id) ON DELETE CASCADE,  -- Sammelmail pro Lauf
  kind        TEXT NOT NULL CHECK (kind IN ('run_summary','technical_alert')),
  alert_type  TEXT,                  -- bei technical_alert: circuit_open | blocked_403 | technical_failures | backup_integrity | limit_reached
  status      TEXT NOT NULL CHECK (status IN ('pending','sent','failed','suppressed')),
  subject     TEXT NOT NULL,
  body        TEXT NOT NULL,
  attempts    INTEGER NOT NULL DEFAULT 0,
  created_at  TEXT NOT NULL,
  sent_at     TEXT,
  error_message TEXT
);

CREATE TABLE login_attempts (
  id        INTEGER PRIMARY KEY,
  ip_hash   TEXT NOT NULL,           -- sha256(ip + secret), keine Klartext-IP
  at        TEXT NOT NULL,
  success   INTEGER NOT NULL
);

CREATE TABLE maintenance (
  task        TEXT PRIMARY KEY,      -- backup | cleanup
  last_run_at TEXT NOT NULL
);