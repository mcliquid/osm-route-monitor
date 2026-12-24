# OSM Route Monitor – Architektur

Stand: 2026-12-24 (Block R0) · Status: Zielstand, Entwurf bis zur Abnahme von R0

> Die Entscheidungen ADR-18 bis ADR-27 sind **geplant und nicht umgesetzt**. Ausführlich, mit Messwerten und Vorrang für diese Themen: [REAUDIT_ARCHITECTURE.md](REAUDIT_ARCHITECTURE.md) („Arch“). Schnittstellen und Schema in §5 und §6 beschreiben den heutigen Code, soweit nicht anders vermerkt.

Fachliche Regeln und Algorithmen: [SPECIFICATION.md](SPECIFICATION.md) · Begründungen und Quellen: [FEASIBILITY.md](FEASIBILITY.md)

---

## 1. Systemüberblick

```
 Browser (Admin)                         ALL-INKL Shared Hosting                         Externe Dienste
 ─────────────────                       ──────────────────────────                      ─────────────────
 Leaflet + Vanilla JS  ──HTTPS──▶  public/index.php (Front Controller)                    
                                     │  Controller → Services → Repositories → SQLite      
 Feedreader ──HTTPS──▶ public/feed.php (Token)                                             
 KAS-Cronjob ─HTTPS──▶ public/cron.php (Token + opt. Basic Auth)                           
                                     │                                                    
                                     └─ JobRunner (Zeitbudget 20 s, Lease-Lock)            
                                          ├─ RoutingProvider ──────sequentiell──────▶ BRouter (brouter.de)
                                          ├─ DataVersionProbe ──HEAD .rd5──────────▶ brouter.de/segments4
                                          ├─ OverpassClient ──nur bei Abweichung───▶ overpass-api.de
                                          ├─ OsmApiClient ──Changeset-Metadaten────▶ api.openstreetmap.org
                                          └─ Mailer ──mail()──────────────────────▶ ALL-INKL MTA
 Browser lädt Kacheln direkt ─────────────────────────────────────────────────────▶ tile.openstreetmap.org
 JOSM-Links ───────────────────────────────────────────────────────────────────────▶ http://127.0.0.1:8111
```

Es gibt **keinen** dauerhaft laufenden Prozess. Jede Arbeit passiert in kurzen, fortsetzbaren Schritten innerhalb eines HTTP-Requests (Cron oder Nutzeraktion).

---

## 2. Architekturentscheidungen (ADR, verbindlich)

| ID | Entscheidung | Begründung | Verworfene Alternativen |
|---|---|---|---|
| ADR-01 | **PHP 8.1+ ohne Framework**, PSR-4-Autoloader selbst geschrieben, `declare(strict_types=1)` überall | Shared Hosting, SFTP-Deployment, minimale Angriffsfläche | Laravel/Symfony (zu schwer), Slim (unnötige Abhängigkeit) |
| ADR-02 | **Keine Laufzeitabhängigkeiten über Composer**. Composer nur lokal für PHPUnit/PHPStan (`require-dev`). Release enthält kein `vendor/`. | Upload per SFTP ohne Build auf dem Server | PHPMailer, Guzzle |
| ADR-03 | **SQLite** via PDO, `journal_mode=DELETE`, `foreign_keys=ON`, `busy_timeout=5000` | Kein DB-Setup, eine Datei, ausreichend für 1 Nutzer. DELETE-Journal statt WAL, weil Webspace evtl. auf Netzwerkspeicher liegt. | MariaDB (bessere Hoster-Backups, aber Setup und zweite Konfiguration; nicht im MVP) |
| ADR-04 | **Routing über externen BRouter**, gekapselt hinter `RoutingProvider` mit konfigurierbarer Basis-URL | Keine eigene Engine möglich; Austauschbarkeit bei Ablehnung durch Betreiber | OSRM/GraphHopper selbst gehostet (nicht auf Shared Hosting) |
| ADR-05 | **Vergleich gegen eine unveränderliche, bestätigte Referenzroute**, nie gegen das GPX | Deterministisch, weniger False Positives | Vergleich mit Vorlauf (Drift unbemerkt), Vergleich mit GPX (Dauerrauschen) |
| ADR-06 | **Multi-Stützpunkt-Requests in Chunks ≤ 50 km**, nicht ein Request pro Leg | Weniger Requests, gleiche Rechenlast für den Server; Chunks halten Laufzeit < maxRunningTime und machen Retries billig | Ein Request für 312 km (Timeout-Risiko), ein Request je Leg (60+ Requests) |
| ADR-07 | **HTTP-Cron + Work Slices** (Zeitbudget 20 s, Zustand nach jedem externen Request in DB) | ALL-INKL-Cron ruft nur URLs auf; Timeout unbekannt | CLI-Cron (nicht verfügbar), Pseudo-Cron bei Seitenaufruf |
| ADR-08 | **Lease in SQLite für lokale Schreibzugriffe**, ab R3 mit Epoche; für externe Anfragen zusätzlich ADR-20 | Ablauf überlebt Abbrüche; Epoche hindert abgelöste Prozesse am Schreiben. Ein Ablauf kann das Senden nicht schützen | nur Lease (erlaubt überlappende Anfragen), nur `flock` (kein Fencing in der Datenbank) |
| ADR-09 | **Aufgehoben (R6).** Früher: Skip bei unverändertem Datenstand | Ein gleicher Zeitstempel beweist keinen gleichen Datenstand; jede Prüfung routet vollständig, auch jeder Setup-Durchgang | Skip mit Zusatzprüfungen, Wiederverwendung im selben Lauf |
| ADR-10 | **Ursachenermittlung via Overpass `adiff`**, OSM-API nur für Changeset-Metadaten | BRouter liefert keine Way-IDs; OSM-API ist laut OSMF nicht für Read-only-Projekte gedacht | OSM-API `map`/History pro Way |
| ADR-11 | **Geometrien als Encoded Polyline (Präzision 6)** in TEXT-Spalten | Kompakt (~8× kleiner als JSON), trivial in PHP und JS zu (de)kodieren | GeoJSON-Text, SpatiaLite (nicht verfügbar) |
| ADR-12 | **Server-Rendering mit PHP-Templates + kleine JSON-Endpoints** für Kartendaten | Kein Build-Schritt, kein SPA | React/Vue |
| ADR-13 | **Leaflet lokal ausgeliefert** (`public/assets/vendor/leaflet/`, Version 1.9.4) | CSP `script-src 'self'`, kein CDN-Tracking | CDN |
| ADR-14 | **E-Mail über PHP `mail()`** hinter `Mailer`-Interface; Outbox-Tabelle; Zustellung mindestens versucht, Doppel möglich (R9) | Keine Abhängigkeit; SMTP später nachrüstbar | PHPMailer, zugesagte genau einmalige Zustellung (nicht erreichbar) |
| ADR-15 | **Single-User-Authentifizierung** (Passwort-Hash in Konfig), optional zusätzlich KAS-Verzeichnisschutz | Persönliches Werkzeug | Benutzerverwaltung |
| ADR-16 | **Keinerlei Schreibzugriff auf OSM.** Nur Links (OSM, OSMCha, JOSM, iD) | Anforderung; Routingabweichung ≠ OSM-Fehler | – |
| ADR-17 | **Uhrzeiten intern in UTC** (ISO 8601 `Y-m-d\TH:i:s\Z` als TEXT), Anzeige in `Europe/Berlin` | Eindeutig, sortierbar | Unix-Timestamps (schlechter lesbar in DB) |
| ADR-18 | **Datengenerationen**: Datenbank und GPX als ein Stand, Auswahl in einer nie ausgetauschten Kontrolldatenbank; Upgrade und Wiederherstellung auf einer Kopie (R2a, R10) | ein Umschaltpunkt, nach jedem Prozessabbruch ganz alt oder ganz neu | mehrere Umbenennungen, Zeigerdatei, symbolischer Link |
| ADR-19 | **Ein Veröffentlichungspunkt** je Lauf, Status `publishing` und `blocked` (R4a) | kein halbes Ergebnis sichtbar, kein endloser Neuversuch | mehrere Transaktionen, neuer Lauf bei jedem Fehler |
| ADR-20 | **Sendesperre je Host** (`flock`) von der letzten Prüfung bis zum gespeicherten Ausgang, Anfragejournal als einzige Zählung (R5a) | verhindert überlappende Anfragen auch bei angehaltenen Prozessen; ohne verlässliches `flock` keine Freigabe für das Hosting | Zeitablauf und Übernahme, Zählung nach dem Senden |
| ADR-21 | **Tages- und Wochenmenge mit Vorrang für reguläre Prüfungen**, Aufnahme neuer Routen nur bei freier Last (R5a, R6) | Schonung des Betreibers ist technisch begrenzt statt geschätzt | nur Tageslimit |
| ADR-22 | **Umfang, Datenkonsistenz und Bearbeitung getrennt** (R2b, R6) | „alles abgerufen“ beweist keinen gemeinsamen Kartenstand | ein Kennzeichen „vollständig“ |
| ADR-23 | **Ordnungstreue Zuordnung mit größtem Gewinn** statt schrittweiser Suche (R7) | richtungsgleich, für Rundkurse und Stichfahrten geeignet, Aufwand begrenzt | Mengenabstand, Fréchet/DTW (zu teuer), schrittweise Suche mit Fenster |
| ADR-24 | **Unveränderlichkeit über erlaubte Übergänge** statt über einzelne Spalten, Schutz auch gegen `REPLACE` (R2b) | neue Spalten sind von selbst geschützt oder fallen im Test auf | Sperrliste |
| ADR-25 | **Ereignisse und Mails als unveränderliche Schnappschüsse** (R4a, R9) | Feed und Mail ändern sich nachträglich nicht | Text aus heutigem Stand |
| ADR-26 | **Hosting-Prüfung standardmäßig aus**, eigenes Geheimnis, höchstens 24 h (R11) | kleinste Angriffsfläche | Cron-Token |
| ADR-27 | **Echte Sender während des Umbaus fest abgeschaltet** (`App\Release`, R2a bis R9) | Zwischenstände können fremde Dienste nicht belasten | reines Verbot des Deployments |

---

## 3. Verzeichnisstruktur (verbindlich)

```
osm-route-monitor/
├── AGENTS.md
├── README.md                     # Installationsanleitung (in Schritt 1 anzulegen)
├── composer.json                 # nur require-dev: phpunit/phpunit ^10, phpstan/phpstan
├── phpunit.xml
├── phpstan.neon                  # level 6
├── docs/
├── config/
│   ├── config.example.php        # im Repo, kommentiert, alle Schlüssel mit Defaults
│   └── config.php                # NICHT im Repo (.gitignore), auf Server angelegt
├── migrations/
│   ├── 001_init.sql
│   ├── …                         # fortlaufend, nie nachträglich ändern
│   └── control/                  # geplant ab R2a: eigene Migrationen der Kontrolldatenbank
├── public/                       # EINZIGER Webroot (Domain im KAS hierauf zeigen lassen)
│   ├── .htaccess                 # Rewrite auf index.php, Security-Header, Dotfiles sperren
│   ├── index.php                 # Front Controller (UI + JSON-API)
│   ├── cron.php                  # Cron-Einstieg
│   ├── feed.php                  # RSS 2.0
│   └── assets/
│       ├── css/app.css
│       ├── js/
│       │   ├── polyline.js       # Encoded-Polyline-Decoder
│       │   ├── map-common.js     # Leaflet-Initialisierung, Layer-Helfer, Attribution
│       │   ├── route-editor.js   # Stützpunkte verschieben/hinzufügen/löschen, Referenz bestätigen
│       │   ├── run-view.js       # Referenz vs. aktuell, Abweichungen
│       │   └── finding-view.js   # Kandidatenobjekte, JOSM-Links
│       └── vendor/leaflet/       # leaflet.js, leaflet.css, images/
├── src/
│   ├── bootstrap.php             # Autoloader, Config, Fehlerbehandlung, Zeitzone
│   ├── App/                      # Kernel, Container (einfaches Array), Router
│   ├── Http/                     # Request, Response, Session, Csrf, Auth, RateLimit (Login)
│   ├── Controller/               # RouteController, RunController, FindingController, AuthController, ApiController
│   ├── Db/                       # Database (PDO-Wrapper), Migrator, Tx
│   ├── Repository/               # je Tabelle eine Klasse; nur hier SQL
│   ├── Geo/                      # LatLon, Projection, Polyline (Codec), Resampler, GeoMath, SegmentIndex
│   ├── Gpx/                      # GpxParser, GpxValidator, GpxWriter
│   ├── Routing/                  # RoutingProvider, RoutingRequest, RoutingResult, RoutingException, BRouterProvider, DataVersionProbe
│   ├── Planning/                 # WaypointPlanner, ChunkPlanner, ReferenceBuilder
│   ├── Compare/                  # RouteComparator, DeviationDetector, DeviationClassifier, Fingerprint, WaypointShiftDetector
│   ├── Finding/                  # FindingService, FindingStateMachine, FindingMatcher
│   ├── Attribution/              # OverpassClient, AdiffParser, CandidateRanker, OsmApiClient, LinkBuilder
│   ├── Job/                      # JobRunner, Scheduler, Step-Klassen, Lease
│   ├── Net/                      # HttpClient (cURL), HttpResponse, UsageLimiter, CircuitBreaker, Backoff
│   ├── Notify/                   # Mailer, MailFunctionMailer, NullMailer, Notifier, FeedBuilder
│   └── Support/                  # Clock (injizierbar), Logger, Html (e()), Json, Ids
├── templates/                    # PHP-Templates, nur Ausgabe, alle Werte über e()
│   ├── layout.php
│   ├── login.php
│   ├── routes/index.php, routes/new.php, routes/show.php, routes/setup.php
│   ├── runs/show.php
│   └── findings/index.php, findings/show.php
├── data/                         # NICHT im Repo; schreibbar; außerhalb Webroot
│   ├── .htaccess                 # "Require all denied" (Fallback)
│   ├── app.sqlite, gpx/          # heute; ab R2a Generation „legacy“ bzw. generations/<id>/
│   ├── control.sqlite, *.lock    # geplant ab R2a, wird nie ausgetauscht
│   ├── generations/, incoming/   # geplant ab R2a
│   ├── backups/                  # heute *.sqlite; ab R2a vollständige *.zip
│   └── logs/app-YYYY-MM.log
├── tests/
│   ├── Unit/ …                   # spiegelt src/
│   ├── Integration/ …            # SQLite in-memory, FakeRoutingProvider, FakeHttpClient
│   └── fixtures/                 # GPX, BRouter-GeoJSON, Overpass-adiff-XML
└── tools/
    ├── smoke_test.php            # Hosting-Prüfung (FEASIBILITY §8), nach Prüfung löschen
    ├── hash_password.php         # CLI lokal: erzeugt password_hash
    └── build_release.php         # CLI lokal: erzeugt release.zip ohne tests/, docs/, vendor/
```

Falls die Domain nicht auf `public/` zeigen kann: Fallback-Layout, bei dem alle Nicht-`public`-Verzeichnisse eine `.htaccess` mit `Require all denied` erhalten (bereits vorgesehen für `data/`; für `src/`, `config/`, `templates/`, `migrations/`, `tools/` ebenfalls anlegen). `bootstrap.php` prüft beim Start, ob `config/config.php` per HTTP erreichbar wäre, nicht – dies ist Teil des Smoke-Tests.

---

## 4. Schichten und Abhängigkeitsregeln

```
Controller ──▶ Service (Planning, Compare, Finding, Attribution, Job, Notify) ──▶ Repository ──▶ Db
                    │
                    └──▶ Routing / Net / Geo / Gpx (zustandslos oder über Interfaces injiziert)
```

- `Geo`, `Gpx`, `Compare` sind **rein funktional** (keine DB, kein HTTP, keine Zeit) → vollständig unit-testbar.
- Zeit nur über `Support\Clock` (Interface `now(): DateTimeImmutable`), damit Scheduler und Backoff testbar sind.
- HTTP nur über `Net\HttpClient` (Interface). Tests verwenden `FakeHttpClient` mit Fixtures.
- SQL nur in `Repository\*`.
- Templates erhalten fertige Arrays/DTOs, keine Repositories.

---

## 5. Datenbankschema (`migrations/001_init.sql`)

> Gezeigt ist 001. Es gelten zusätzlich 002–004. Geplant sind 005 (R2b), 006 (R5a) und die Kontrolldatenbank (R2a); vollständige Entwürfe im [Umsetzungsplan](REAUDIT_IMPLEMENTATION_PLAN.md), Anhänge A–C, Regeln in Arch §5.

Konventionen: `id INTEGER PRIMARY KEY`, Zeitstempel als TEXT UTC ISO 8601, JSON als TEXT, Geometrien als Encoded Polyline (Präzision 6) TEXT, Strecken in Metern (REAL), Booleans als INTEGER 0/1.

```sql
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
```

**Löschen einer Route** (Anforderung 1): Soft-Delete setzt `deleted_at` und `status='paused'`; „Endgültig löschen“ (zweite Bestätigung) löscht die Zeile per Kaskade, danach GPX-Verzeichnis. Die Trigger `trg_reference_no_delete` und `trg_route_no_purge` lassen das nur zu, wenn `deleted_at` gesetzt ist.

**Korrektur durch Migration `002_fix_purge_triggers.sql`:** Im Schema oben löscht SQLite die Elternzeile (`routes`) *vor* den Kaskaden-Aktionen. `trg_reference_no_delete` fand die Route dann nicht mehr, las `deleted_at` als `NULL` und brach das Endgültig-Löschen immer ab (aufgefallen bei T-DB-03). `002` ersetzt den Trigger: Eine bestätigte/ersetzte Referenz ist direkt nur löschbar, wenn die Route existiert **und** `deleted_at` gesetzt ist, oder wenn die Route bereits entfernt wird (Kaskade). Der Schutz gegen versehentliches Löschen einer nicht soft-gelöschten Route liegt nun im neuen Trigger `trg_route_no_purge` auf `routes`. `001_init.sql` bleibt unverändert (siehe AGENTS.md: bestehende Migrationen nie ändern).

**Aufbewahrung:** Geometrien aus `check_runs`/`check_chunks` werden nach 90 Tagen auf NULL gesetzt, außer für Läufe, die von einer nicht-`resolved`-Meldung referenziert werden. `http_cache` wird nach `expires_at` gelöscht. `deviations`, `findings`, `finding_events` werden nie automatisch gelöscht (Historie, Anforderung 16).

---

## 6. Interne Schnittstellen

### 6.1 Routing-Provider-Abstraktion

```php
namespace App\Routing;

interface RoutingProvider
{
    /** Eindeutiger Name für Limits/Logs, z.B. "brouter". */
    public function name(): string;

    /**
     * Berechnet eine Route durch alle Punkte in Reihenfolge.
     * @throws RoutingException (mit Klassifikation, siehe SPECIFICATION §10)
     */
    public function route(RoutingRequest $request): RoutingResult;

    /**
     * Liefert einen Datenstands-Fingerprint für ein Gebiet ohne Routing,
     * oder null, wenn der Provider das nicht kann (dann wird nie übersprungen).
     */
    public function dataVersion(BoundingBox $bbox): ?DataVersion;

    /** sha256 des Profils oder null, wenn nicht ermittelbar. Darf gecacht sein. */
    public function profileHash(string $profile): ?string;

    /** Max. Anzahl Punkte pro Request (BRouter: Konfigwert, ORS: 50). */
    public function maxPointsPerRequest(): int;
}

final class RoutingRequest
{
    public function __construct(
        /** @var list<LatLon> */ public readonly array $points,
        public readonly string $profile,
        /** @var array<string,string> Profilparameter-Overrides */ public readonly array $profileParams = [],
    ) {}
}

final class RoutingResult
{
    public function __construct(
        /** @var list<LatLon> */ public readonly array $geometry,
        public readonly float $lengthM,
        /** @var list<WaySegment> from_m, to_m, waytags (string) */ public readonly array $waySegments,
        public readonly string $engineVersion,
        public readonly int $durationMs,
        public readonly int $responseBytes,
    ) {}
}

final class DataVersion
{
    public function __construct(
        public readonly string $fingerprint,       // z.B. "E0_N35.rd5@2026-12-16T00:03:00Z"
        public readonly ?\DateTimeImmutable $snapshotTime, // bestmögliche Schätzung des OSM-Datenstands
    ) {}
}

final class RoutingException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ErrorClass $class,         // enum, siehe SPECIFICATION §10
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
    ) { parent::__construct($message); }
}
```

`BRouterProvider`:
- Request: `GET {base_url}/brouter?lonlats={lon,lat|…}&profile={p}&alternativeidx=0&format=geojson&timode=0` plus `&profile:{k}={v}` je Override. Koordinaten mit 6 Nachkommastellen, Dezimalpunkt (`sprintf('%.6F')`, locale-unabhängig).
- Antwort parsen: erstes Feature `geometry.coordinates` → `LatLon` (Höhe verwerfen); `properties.track-length`; `properties.creator` → `engineVersion`; `properties.messages` (erste Zeile = Header, Spalten über Header-Namen auflösen, nicht über Index) → `WaySegment` aus `Distance` und `WayTags` (ob `Distance` Segmentlänge oder kumuliert ist, wird im Smoke-Test an einer echten Antwort bestimmt, siehe SPECIFICATION §5.4).
- `dataVersion()`: berechnet die 5°-Kacheln, die die Bounding Box schneidet (Name `E{lon5}_N{lat5}.rd5` bzw. `W…`/`S…`; lon5 = floor(lon/5)*5), HEAD auf `{segments_url}/{tile}`; Fingerprint = sortierte Liste `tile@Last-Modified`; `snapshotTime` = ältester Last-Modified minus `brouter.snapshot_lag_hours` (Default 48). Ergebnis 6 h gecacht; ab R6 wird je Lauf neu gelesen, weil sonst ein Wechsel unbemerkt bliebe. Es ist eine Schätzung, kein Beweis eines gemeinsamen Datenstands.
- Engine-Version: Fehlt `creator`, ist der Wert ab R2b `null` („unbekannt“), nie ein Ersatztext.
- `profileHash()`: GET `{profiles_url}/{profile}.brf`, sha256 über den Body, 24 h im `http_cache`. Bei 404 → `null`.

### 6.2 HTTP-Client und Höflichkeitsschicht

```php
interface HttpClient
{
    /** @param array<string,string> $headers */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutS = 30): HttpResponse;
}
```

Heute nutzen alle Provider-Clients `PoliteHttp` mit Tageslimit, Schutzschalter und Mindestpause. **Ab R5a** gibt es genau einen Weg nach außen, `PoliteHttp::send()`:

1. Dateisperre des Hosts nehmen; belegt → Einheit zurückstellen.
2. In der Kontrolldatenbank Schutzschalter, Wartezeit, Pause ab Ende, Tages- und Wochenmenge, Reserve und Versuche prüfen und die Anfrage buchen.
3. Lease und Restzeit erneut prüfen, senden (`User-Agent: OSM-Route-Monitor/<version> (+<contact_url>)`, `Accept-Encoding: gzip`).
4. Ausgang speichern, dann Sperre freigeben. Endet der Prozess vorher, gilt der Ausgang als unbekannt und die Anfrage zählt.

Ablauf und Messwerte: Arch §3.3.

### 6.3 Weitere Service-Schnittstellen (Signaturen verbindlich)

```php
// Planning
WaypointPlanner::plan(Track $gpx, PlannerConfig $c): WaypointPlan;            // rein funktional
WaypointPlanner::refine(Track $gpx, Track $reference, WaypointPlan $p, PlannerConfig $c): ?WaypointPlan; // null = nichts zu verfeinern
ChunkPlanner::chunks(WaypointPlan $p, ChunkConfig $c): list<Chunk>;
ReferenceBuilder::assemble(list<RoutingResult> $chunkResults, WaypointPlan $p): AssembledRoute;

// Compare (rein funktional)
RouteComparator::compare(AssembledRoute $reference, AssembledRoute $current, CompareConfig $c): ComparisonResult; // list<DeviationDto>, WaypointShift[], summary
DeviationClassifier::classify(DeviationDto $d, CompareConfig $c): DeviationDto;  // kind, severity
Fingerprint::of(DeviationDto $d): string;

// Finding
FindingMatcher::match(DeviationDto $d, list<Finding> $openOrSuppressed): ?Finding;
FindingStateMachine::apply(Finding $f, Transition $t, Actor $a): Finding;     // wirft InvalidTransition
FindingService::ingestRun(int $runId): IngestSummary;                         // erzeugt/aktualisiert/löst Meldungen

// Attribution
OverpassClient::adiff(BoundingBox $b, \DateTimeImmutable $t1, \DateTimeImmutable $t2): string; // XML
AdiffParser::parse(string $xml): list<OsmChange>;
CandidateRanker::rank(list<OsmChange> $changes, DeviationDto $d, RankConfig $c): list<Candidate>;
OsmApiClient::changeset(int $id): ?ChangesetMeta;                             // via Cache
LinkBuilder::osm(string $type, int $id): string; ::osmcha(int $changesetId): string;
LinkBuilder::josmLoadAndZoom(BoundingBox $b, list<string> $select): string; ::josmLoadObject(list<string> $objs): string;
LinkBuilder::idEditor(BoundingBox $b): string; ::brouterWeb(list<LatLon> $pts, string $profile): string;

// Job
JobRunner::runSlice(\DateTimeImmutable $deadline): SliceReport;               // siehe SPECIFICATION §9
Scheduler::enqueueDue(): int; Scheduler::enqueueManual(int $routeId): EnqueueResult;

// Notify
Notifier::queueForRun(int $runId): ?int;   // Sammelmail, null wenn nichts mail-würdig
Notifier::queueTechnicalAlert(string $alertType, string $text): void;  // max. 1 je Typ/24 h
Notifier::flush(int $max): int;
FeedBuilder::rss(int $limit): string;
```

### 6.4 HTTP-Endpunkte (UI und JSON)

Alle UI-Routen außer `/login` erfordern Session-Login. Alle `POST` erfordern CSRF-Token (`_csrf` Feld oder Header `X-CSRF-Token`).

| Methode | Pfad | Zweck |
|---|---|---|
| GET/POST | `/login`, POST `/logout` | Anmeldung |
| GET | `/` | Übersicht Routen (Status, nächster Termin, offene Meldungen) |
| GET | `/routes/new` · POST `/routes` | GPX hochladen + Name |
| GET | `/routes/{id}` | Detail: Karte, Läufe, Meldungen, Buttons |
| POST | `/routes/{id}/rename` | Name/Beschreibung/Intervall ändern |
| GET | `/routes/{id}/setup` | Stützpunkte + Referenzkandidat anzeigen/bearbeiten |
| POST | `/routes/{id}/setup/waypoints` | Geänderten Stützpunktsatz speichern (JSON) → neuer Setup-Lauf |
| POST | `/routes/{id}/setup/confirm` | Kandidat bestätigen (Feld `reference_id` + Bestätigungs-Checkbox) |
| POST | `/routes/{id}/check` | Manuelle Prüfung einreihen |
| POST | `/routes/{id}/pause`, `/routes/{id}/resume` | |
| POST | `/routes/{id}/rebase` | Neuen Referenzkandidaten aus letztem Lauf erzeugen (führt zur Bestätigungsseite) |
| POST | `/routes/{id}/delete`, `/routes/{id}/purge` | Soft-/Endgültig löschen |
| GET | `/runs/{id}` | Laufdetail |
| GET | `/findings` | Alle Meldungen, Filter Zustand/Route |
| GET | `/findings/{id}` | Detail mit Karte, Kandidaten, Links, Historie |
| POST | `/findings/{id}/transition` | `action` ∈ accept, ignore, mark_osm_error, reopen, recheck; optional `note`, `ignore_until` |
| GET | `/api/routes/{id}/map` | JSON: GPX, Referenz, letzter Lauf, Stützpunkte, Abweichungen (Encoded Polylines) |
| GET | `/api/runs/{id}/map`, `/api/findings/{id}/map` | JSON für Karten |
| GET | `/download/routes/{id}/{kind}.gpx` | kind ∈ original, reference, current (GpxWriter) |
| GET | `/export` | ZIP: DB-Snapshot + GPX-Dateien (Backup-Download) |
| GET | `/feed.php?t={feed_token}` | RSS (eigener Einstieg, kein Session-Login) |
| GET | `/cron.php?t={cron_token}` | Cron (eigener Einstieg) |

---

Geplant: Wiederherstellung und Verwaltung der Generationen (R2a, R10), „Weiterarbeiten“ als POST (R12), `smoke.php` nur eingeschaltet und per POST (R11).

---

## 7. Ablauf: Lebenszyklus einer Route

```
Upload GPX ─▶ draft ─(Setup-Lauf eingereiht)─▶ setup_running
   setup_running ─(Chunks geroutet, ggf. Verfeinerung)─▶ awaiting_confirmation (Kandidat)
   awaiting_confirmation ─(Nutzer verschiebt Stützpunkte)─▶ setup_running
   awaiting_confirmation ─(Nutzer bestätigt)─▶ active  [next_check_at = now + interval]
   setup_running ─(technischer Fehler nach Retries)─▶ setup_failed ─(Nutzer: erneut)─▶ setup_running
   active ─(pause)─▶ paused ─(resume)─▶ active [next_check_at = now + 1 h]
   jeder Abbruch eines Setups ─▶ Status davor (ab R4b)
   active ─(rebase: neuer Kandidat)─▶ active + Kandidat; erst Bestätigung ersetzt current_reference_id,
          alte Referenz → superseded, offene Meldungen → superseded
```

## 8. Ablauf: Cron-Slice

```
cron.php
 ├─ Token prüfen (hash_equals) → sonst 403, kein Body
 ├─ Zugangssperre und aktive Generation (ab R2a) → sonst 503
 ├─ ignore_user_abort(true); set_time_limit nur als Versuch; maßgeblich ist die eigene Frist
 ├─ Lease "worker" holen (90 s, ab R3 mit Epoche) → belegt: 204, zählt nicht als Erfolg
 ├─ JobRunner::runSlice(deadline)       (SPECIFICATION §9, Arch §4)
 ├─ Lease freigeben, nur die eigene
 └─ 204 No Content (Normalfall) | 500 + Text "ORM-CRON-FEHLER: …" (unerwartete Exception)
```

Der Cron wird im KAS **alle 10 Minuten** eingerichtet. Dauer eines Laufs: mehrere Slices, abhängig von Chunkzahl, Antwortzeit und Pausen; ein Wert für das echte Hosting liegt nicht vor (G1, G3).

Manuelle Prüfung aus der UI: Der POST reiht ein und führt anschließend **einen** Slice (max. 15 s) aus. Das Polling zeigt nur den Stand und startet nie Arbeit.

---

## 9. Sicherheitsarchitektur

| Bedrohung | Maßnahme (verbindlich) |
|---|---|
| Unbefugter Zugriff | Session-Login (Passwort-Hash in Konfig, `password_verify`), Session-ID-Regeneration nach Login, Idle-Timeout 8 h; Cookie `Secure; HttpOnly; SameSite=Strict`; Login-Throttling 5 Fehlversuche/15 min pro IP-Hash, dann 15 min Sperre. Optional KAS-Verzeichnisschutz für die gesamte App. |
| CSRF | Synchronizer-Token pro Session, Pflicht auf allen POST (auch JSON); `SameSite=Strict` als zweite Linie. Keine zustandsändernden GET. |
| XSS | Alle Ausgaben über `e()` (`htmlspecialchars(…, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8')`). JS setzt Fremddaten nur via `textContent`/`L.DomUtil.create`, nie `innerHTML`/`bindPopup(string)` mit Fremddaten. Fremddaten = Routenname, GPX-Inhalte, OSM-Tags, Nutzernamen, Changeset-Kommentare. JSON-Ausgaben mit `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`. |
| CSP | `default-src 'self'; img-src 'self' data: https://tile.openstreetmap.org; script-src 'self'; style-src 'self'; connect-src 'self' http://127.0.0.1:8111; frame-ancestors 'none'; base-uri 'none'; form-action 'self'`. Zusätzlich `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` (Tile-Policy verlangt Referer), `Strict-Transport-Security`. |
| Upload / XML | Max. 15 MB (`gpx.max_bytes`); MIME nicht vertrauen; Parser `XMLReader` mit `LIBXML_NONET`, **ohne** `LIBXML_NOENT`/`LIBXML_DTDLOAD`; Dokument mit `DOCTYPE` → Ablehnung; Wurzelelement muss `gpx` sein; max. 200 000 Punkte; Koordinaten-Bereichsprüfung; Datei wird unter `data/gpx/<route_id>/<sha256>.gpx` abgelegt (nie Originalname). |
| SSRF | Externe Basis-URLs ausschließlich aus `config.php`; kein Endpoint nimmt URLs entgegen; cURL mit `CURLOPT_PROTOCOLS = HTTPS` (und HTTP nur, wenn in Konfig ausdrücklich so gesetzt), `CURLOPT_FOLLOWLOCATION=false`. |
| Missbrauch der Prüfungen | Cron nur mit Token aus 32 zufälligen Bytes (64 Hex-Zeichen, Konfig) + optional Basic Auth; manuelle Prüfung nur eingeloggt + CSRF + Limits (2/Route/Tag, 10 global/Tag, Mindestabstand 30 min pro Route); Tages- und ab R5a Wochenmengen pro Provider unabhängig vom Auslöser. Hosting-Prüfung ab R11 aus, mit eigenem Geheimnis. |
| Parallele Läufe | Lease `worker` (ab R3 mit Epoche) + Unique-Index `uq_runs_active` (max. ein aktiver Lauf pro Route) + ab R5a Sendesperre je Host. |
| Zugangsdaten | `config/config.php` außerhalb Webroot, Rechte 0600 (sofern möglich), nicht im Repo; Tokens aus `random_bytes(32)`; keine Secrets in Logs (URL-Logging maskiert `t=`). |
| Feed | Eigener read-only Token; Feed enthält nur Routenname, Kurztext, Link in die (login-geschützte) App – keine Koordinatenlisten. |
| Fehlerausgabe | `display_errors=0` in Produktion; Exceptions → Log + generische Fehlerseite. |
| Abhängigkeiten | Nur Leaflet (vendored, Versionsnummer in `AGENTS.md` dokumentiert). |

---

## 10. Backup und Wiederherstellung

**Heute (Code auf `fa5e895`):** tägliche Kopie der Datenbank ohne GPX-Dateien; Export-ZIP mit Datenbank und GPX. Eine fehlende GPX-Datei wird nicht gemeldet. Eine Wiederherstellung durch Austausch von `data/app.sqlite` ist **nicht absturzfest** und kann alte Mails erneut auslösen; Anleitung und Warnung im README.

**Geplant (R2a, R10):** Arch §2. Ein Format für Tagessicherung, Export und Wiederherstellung (ZIP mit Datenbank, GPX, Manifest). Wiederhergestellt wird in eine neue Generation, die nach vollständiger Prüfung in einem Schritt aktiv wird. Mengen, Sperrzeiten und Versandjournal bleiben dabei erhalten. Rotation 14 täglich, 8 wöchentlich.

Für beides gilt: Die Hoster-Sicherung (Dateien etwa 14-tägig) ist nur die letzte Linie. Gegen Stromausfall und Plattenschaden hilft nur eine heruntergeladene Sicherung.

---

## 11. Deployment

1. Lokal: `php tools/build_release.php` → `release.zip` (ohne `tests/`, `docs/`, `vendor/`, `data/`, `config/config.php`).
2. Per SFTP nach `/osm-route-monitor/` hochladen und entpacken (bzw. Ordner hochladen).
3. KAS: Subdomain anlegen, Zielverzeichnis `/osm-route-monitor/public/`, PHP-Version ≥ 8.2, Let's Encrypt aktivieren.
4. `config/config.php` aus `config.example.php` anlegen (Passwort-Hash mit `tools/hash_password.php` lokal erzeugen, Tokens mit `bin2hex(random_bytes(32))`).
5. `data/` anlegen, beschreibbar. Erster Aufruf führt Migrationen aus; ab R2a legt nur die ausdrückliche Ersteinrichtung eine Datenbank an.
6. Hosting-Prüfung nach [HOSTING_SMOKE.md](HOSTING_SMOKE.md) – Ergebnisse dokumentieren.
7. KAS-Cronjob: URL `https://<subdomain>/cron.php?t=<cron_token>`, alle 10 min, E-Mail-Ausgabe an Admin aktivieren (leere Ausgabe = keine Mail).

Updates: `data/` und `config/config.php` nie überschreiben. Heute laufen Migrationen beim nächsten Request unter dem Lease `migrate`. Ab R2a wird eine Kopie migriert, geprüft und umgeschaltet; der Rückweg ist die vorige Generation **zusammen** mit dem vorigen Code.

**Freigabe:** Kein Zwischenstand des Umbaus wird produktiv eingesetzt. Architektur-, Code-, Hosting-, Betreiber- und Produktionsfreigabe sind getrennte Entscheidungen (Arch §13).
