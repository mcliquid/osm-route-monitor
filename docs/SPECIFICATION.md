# OSM Route Monitor – Spezifikation (MVP)

Stand: 2026-12-16 · Status: verbindlich
Architektur, Schema, Schnittstellen: [ARCHITECTURE.md](ARCHITECTURE.md) · Begründungen: [FEASIBILITY.md](FEASIBILITY.md) · Tests: [TEST_PLAN.md](TEST_PLAN.md)

Schlüsselwörter **MUSS**, **DARF NICHT**, **SOLL**, **KANN** sind normativ.

---

## 1. Zweck und Abgrenzung

Das Tool überwacht < 10 Rennradrouten. Es berechnet regelmäßig mit BRouter das Routing entlang fester Stützpunkte und vergleicht es mit einer vom Nutzer bestätigten Referenz. Abweichungen werden abschnittsweise gemeldet, mit möglichen verursachenden OSM-Änderungen angereichert und per E-Mail/RSS gemeldet.

Nicht-Ziele: Bearbeiten von OSM-Daten (das Tool **DARF NICHT** schreibend auf OSM zugreifen), Mehrbenutzerbetrieb, Navigation, eigene Routing-Engine, Prüfung anderer Routing-Engines als des konfigurierten Providers.

**Begriffe**

| Begriff | Bedeutung |
|---|---|
| Route | Vom Nutzer hochgeladene, benannte Strecke (Original-GPX). |
| Stützpunkt (Waypoint) | Punkt, durch den das Routing gezwungen wird. Stützpunktsätze sind versioniert. |
| Chunk | Folge aufeinanderfolgender Stützpunkte, die in **einem** Routing-Request berechnet wird. |
| Leg | Abschnitt zwischen zwei aufeinanderfolgenden Stützpunkten. |
| Referenz | Vom Nutzer bestätigtes Routing-Ergebnis eines Stützpunktsatzes. Unveränderlich. |
| Lauf (Run) | Eine Prüfung einer Route (oder ein Setup-Routing). |
| Abweichung (Deviation) | In einem Lauf gefundener Abschnitt, in dem aktuelles Routing und Referenz differieren. |
| Meldung (Finding) | Über Läufe hinweg verfolgte Abweichung mit Zustand und Historie. |
| Position `s` | Entfernung in Metern entlang einer Linie ab deren Anfang („km-Angabe“). |

---

## 2. Anforderungsabdeckung

| # | Anforderung | Abschnitt |
|---|---|---|
| 1 | GPX hochladen, benennen, verwalten, löschen | §4, §13 |
| 2 | Stützpunkte automatisch generieren | §5.2 |
| 3 | Lange Strecken und Rundkurse | §5.1, §5.2, §5.4, §6 |
| 4 | Initiales Referenzrouting + visuelle Bestätigung | §5.3, §13 |
| 5 | Original-GPX, Referenz, aktuelles Routing getrennt speichern | §4.2, ARCHITECTURE §5 |
| 6 | Automatische Prüfung alle 7 Tage | §8.1 |
| 7 | Manueller Check-Button | §8.2 |
| 8 | Nächster Termin nach manueller Prüfung +7 Tage | §8.1 |
| 9 | Abschnittsweise Abweichungserkennung | §6 |
| 10 | Karte: Referenz, aktuell, betroffene Abschnitte | §13.3 |
| 11 | Verantwortliche OSM-Objekte und Changesets ermitteln | §11 |
| 12 | Tag- und Geometrieänderungen darstellen | §11.4, §13.4 |
| 13 | Links OSM, OSMCha, JOSM | §11.5 |
| 14 | E-Mail bei neuen/wesentlich veränderten Abweichungen | §12.1 |
| 15 | RSS-Feed | §12.2 |
| 16 | Meldungshistorie | §7.5 |
| 17 | Akzeptieren, ignorieren, OSM-Fehler, erneut prüfen | §7 |
| 18 | Verschwundene Abweichung automatisch erkennen | §7.3 |
| 19 | Referenz nie ohne Nutzeraktion überschreiben | §5.5, ARCHITECTURE §5 (Trigger) |
| 20 | API-Fehler ≠ Routingabweichung | §10 |

---

## 3. Konfiguration (`config/config.php`)

`config.php` gibt ein PHP-Array zurück. Fehlende Schlüssel werden mit den Defaults aus `config.example.php` gemischt (`array_replace_recursive`). Ungültige Werte führen beim Start zu einer Exception mit verständlicher Meldung. Alle Längen in Metern, Zeiten in Sekunden, sofern nicht anders benannt.

| Schlüssel | Default | Bedeutung |
|---|---|---|
| `app.base_url` | – (Pflicht) | z. B. `https://orm.example.de` |
| `app.timezone_display` | `Europe/Berlin` | Anzeigezeitzone |
| `app.contact_url` | – (Pflicht) | Kontakt im User-Agent (URL oder `mailto:`) |
| `app.version` | aus `src/version.php` | |
| `auth.password_hash` | – (Pflicht) | `password_hash()`-Ergebnis |
| `auth.session_idle_s` | 28800 | |
| `auth.login_max_failures` | 5 | pro 15 min und IP-Hash |
| `auth.ip_hash_secret` | – (Pflicht) | |
| `cron.token` | – (Pflicht, ≥ 32 Hex) | |
| `cron.time_budget_s` | 20 | Arbeitszeit pro Slice |
| `cron.lease_s` | 90 | Lease-Dauer |
| `cron.scheduled_window` | `01:00-08:00` | Lokale Zeit, in der **geplante** Läufe gestartet werden |
| `feed.token` | – (Pflicht) | |
| `paths.data_dir` | `__DIR__.'/../data'` | |
| `gpx.max_bytes` | 15728640 | 15 MB |
| `gpx.max_points` | 200000 | |
| `gpx.max_length_m` | 1000000 | 1000 km |
| `gpx.loop_tolerance_m` | 300 | Start–Ende-Abstand für Rundkurs |
| `app.env` | `prod` | `prod` oder `dev` |
| `routing.provider` | `brouter` | `brouter`; `fake` (FakeRoutingProvider mit Szenario-Datei) nur bei `app.env = dev` erlaubt |
| `routing.profile_default` | `fastbike` | |
| `brouter.base_url` | `https://brouter.de` | Request: `{base_url}/brouter?...` |
| `brouter.segments_url` | `https://brouter.de/brouter/segments4` | `null` = kein Datenstands-Check |
| `brouter.profiles_url` | `https://brouter.de/brouter/profiles2` | `null` = kein Profil-Hash |
| `brouter.snapshot_lag_hours` | 48 | Kartenstand ≈ Dateizeit − Lag |
| `brouter.timeout_s` | 45 | HTTP-Timeout pro Request |
| `brouter.max_points_per_request` | 15 | |
| `planner.waypoint_spacing_m` | 5000 | Zielabstand |
| `planner.min_spacing_m` | 1500 | Mindestabstand automatischer Punkte |
| `planner.refine_min_spacing_m` | 300 | Mindestabstand bei Verfeinerung |
| `planner.search_window_m` | 1000 | Suche nach sicherer Position ± |
| `planner.self_proximity_m` | 40 | Parallel-/Kreuzungserkennung |
| `planner.self_proximity_min_along_m` | 300 | |
| `planner.turn_window_m` | 50 | |
| `planner.turn_max_deg` | 35 | |
| `planner.unsafe_buffer_m` | 100 | |
| `planner.max_refine_iterations` | 2 | |
| `planner.max_inserted_per_iteration` | 20 | |
| `chunk.max_length_m` | 50000 | |
| `compare.resample_step_m` | 10 | |
| `compare.enter_threshold_m` | 25 | Hysterese Beginn |
| `compare.exit_threshold_m` | 12 | Hysterese Ende |
| `compare.match_radius_m` | 15 | „Treffer“ für Fortschrittszuordnung |
| `compare.search_radius_m` | 60 | Kandidatensuche |
| `compare.backtrack_tolerance_m` | 50 | |
| `compare.merge_gap_m` | 50 | |
| `compare.min_stretch_m` | 50 | |
| `compare.gpx_enter_threshold_m` | 30 | GPX↔Referenz (Setup) |
| `compare.gpx_min_stretch_m` | 150 | |
| `compare.shift_max_distance_m` | 60 | Grenze `geometry_shift` |
| `compare.shift_max_delta_ratio` | 0.05 | |
| `compare.major_delta_m` | 500 | |
| `compare.major_ref_length_m` | 1000 | |
| `compare.waypoint_shift_m` | 15 | |
| `findings.match_overlap_ratio` | 0.5 | |
| `findings.match_point_distance_m` | 200 | |
| `findings.change_delta_m` | 200 | „wesentlich verändert“ |
| `findings.change_delta_ratio` | 0.25 | |
| `findings.change_geometry_m` | 50 | |
| `findings.reopen_window_days` | 60 | |
| `schedule.interval_days_default` | 7 | |
| `schedule.jitter_max_minutes` | 120 | |
| `schedule.force_full_check_days` | 28 | Spätestens dann trotz unverändertem Datenstand routen |
| `schedule.technical_retry_hours` | `[6, 24]` | |
| `manual.per_route_per_day` | 2 | |
| `manual.global_per_day` | 10 | |
| `manual.min_gap_minutes` | 30 | |
| `limits.brouter_per_day` | 150 | harte Obergrenze Routing-Requests |
| `limits.brouter_probe_per_day` | 50 | HEAD/Profil |
| `limits.overpass_per_day` | 20 | |
| `limits.osm_api_per_day` | 20 | |
| `limits.mail_per_day` | 10 | |
| `net.pause_s.brouter` | 5 | Mindestpause zwischen Requests |
| `net.pause_s.overpass` | 10 | |
| `net.pause_s.osm_api` | 2 | |
| `net.max_attempts` | 3 | pro Chunk/Attribution |
| `net.backoff_base_s` | 60 | |
| `net.backoff_max_s` | 21600 | |
| `net.retry_after_cap_s` | 86400 | |
| `net.circuit_failures` | 5 | |
| `net.circuit_open_s` | 3600 | verdoppelt bis 86400 |
| `overpass.url` | `https://overpass-api.de/api/interpreter` | |
| `overpass.timeout_s` | 60 | Query-`[timeout]` und HTTP-Timeout +15 |
| `overpass.maxsize` | 67108864 | 64 MiB |
| `attribution.enabled` | true | |
| `attribution.bbox_buffer_m` | 100 | |
| `attribution.max_bbox_deg2` | 0.05 | |
| `attribution.t1_margin_hours` | 72 | |
| `attribution.t2_margin_hours` | 24 | |
| `attribution.max_candidates` | 20 | |
| `attribution.max_changesets` | 5 | |
| `attribution.wait_hours` | 2 | Danach Mail ohne Ursachen |
| `attribution.for_geometry_shift` | false | |
| `osm_api.enabled` | true | |
| `osm_api.base_url` | `https://api.openstreetmap.org` | |
| `mail.enabled` | true | |
| `mail.to` | – (Pflicht) | |
| `mail.from` | – (Pflicht, Domain-Postfach) | |
| `mail.notify_minor` | false | |
| `mail.notify_geometry_shift` | false | |
| `mail.notify_resolved` | true | nur für `open`/`osm_error` |
| `retention.run_geometry_days` | 90 | |
| `backup.keep_daily` | 14 | |
| `backup.keep_weekly` | 8 | |
| `backup.hour_local` | 3 | |

---

## 4. Routenverwaltung und GPX

### 4.1 Upload

- Formular: Name (1–120 Zeichen, Pflicht), Beschreibung (optional), Datei, Profil (Auswahl aus Konfig-Whitelist, Default `fastbike`), Prüfintervall (2–60 Tage, Default 7).
- Validierung in dieser Reihenfolge, Abbruch beim ersten Fehler mit deutscher Fehlermeldung:
  1. Upload-Fehlercode, Größe ≤ `gpx.max_bytes`, Datei nicht leer.
  2. Inhalt enthält kein `<!DOCTYPE` (case-insensitiv, auch nach BOM/Whitespace) → „GPX mit DOCTYPE wird aus Sicherheitsgründen nicht akzeptiert“.
  3. `XMLReader::XML($content, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)`; Wurzelelement lokal `gpx` (Namespace egal, GPX 1.0 und 1.1).
  4. Punkte: alle `trk/trkseg/trkpt` in Dokumentreihenfolge; falls keine, alle `rte/rtept`. `lat` ∈ [−90, 90], `lon` ∈ [−180, 180], numerisch. Ungültige Punkte → Fehler mit Punktnummer.
  5. ≥ 2 Punkte, ≤ `gpx.max_points`, Länge 1 km ≤ L ≤ `gpx.max_length_m`.
- Mehrere Tracks/Segmente werden in Dokumentreihenfolge verkettet. Lücke > 500 m zwischen Segmenten → Warnung im UI (kein Fehler).

### 4.2 Speicherung

- Original-Datei unverändert unter `data/gpx/<route_id>/<sha256>.gpx` (Anforderung 5). `gpx_sha256` gespeichert.
- Bereinigter Track (§5.1) vereinfacht (Douglas-Peucker, 2 m) als `routes.gpx_geometry`.
- `is_loop` = Abstand Start–Ende ≤ `gpx.loop_tolerance_m`.
- Referenz: `reference_routes.geometry`; aktuelles Routing: `check_runs.geometry` (plus Chunks).
- Downloads: Original (Bytes unverändert), Referenz und aktuelles Routing als neu erzeugtes GPX 1.1 (`GpxWriter`, ein `trk`).

### 4.3 Bearbeiten und Löschen

- Umbenennen, Beschreibung, Intervall jederzeit. Intervalländerung setzt `next_check_at = last_check_at + neues Intervall` (mindestens `now + 1 h`).
- Profiländerung ist **nur** über „Neue Referenz erstellen“ möglich (sonst wären Vergleiche ungültig).
- Löschen: Soft-Delete (`deleted_at`, Status `paused`, laufende Läufe → `cancelled`). Aus dem Papierkorb: „Wiederherstellen“ oder „Endgültig löschen“ (Bestätigungsdialog mit Eingabe des Routennamens). Endgültig löscht DB-Daten und GPX-Verzeichnis.

---

## 5. Stützpunkte, Chunks, Referenz

### 5.1 Track-Bereinigung und Resampling

1. Aufeinanderfolgende Duplikate (< 0,5 m) entfernen.
2. Ausreißer entfernen: Punkt `p_i` wird entfernt, wenn `d(p_{i−1},p_i) > 200 m` **und** `d(p_i,p_{i+1}) > 200 m` **und** `d(p_{i−1},p_{i+1}) < 50 m`.
3. Kumulative Länge mit Haversine (Erdradius 6 371 008,8 m).
4. Resampling auf `compare.resample_step_m` (10 m) entlang der Linie (lineare Interpolation in einer lokalen äquidistanten Projektion, §6.1). Erster und letzter Originalpunkt bleiben erhalten.

### 5.2 Automatische Stützpunktwahl (`WaypointPlanner::plan`)

Eingabe: resampelter GPX-Track `G` (Positionen `s ∈ [0, L]`).

1. **Unsichere Zonen** bestimmen (Menge von Intervallen auf `s`):
   - *Selbstnähe:* Für jede Stichprobe `g(s)`: existiert `g(s')` mit `|s − s'| > planner.self_proximity_min_along_m` und `d(g(s), g(s')) < planner.self_proximity_m` → `s` ist unsicher. (Erfasst Kreuzungen, Hin-und-zurück, parallele Führung, Start/Ziel-Bereich von Rundkursen.) Implementierung mit Gitterindex (Zellgröße 50 m).
   - *Richtungswechsel:* Kursänderung zwischen `g(s − w)`→`g(s)` und `g(s)`→`g(s + w)` mit `w = planner.turn_window_m` größer `planner.turn_max_deg` → unsicher.
   - Jedes unsichere Intervall um `planner.unsafe_buffer_m` beidseitig erweitern, überlappende vereinigen.
2. Fixpunkte: `s = 0` und `s = L` (immer, auch bei Rundkursen; Start und Ziel dürfen nahe beieinander liegen).
3. `n = max(1, ceil(L / planner.waypoint_spacing_m))`; Zielpositionen `t_k = k · L / n` für `k = 1 … n−1`.
4. Für jede Zielposition die nächstgelegene sichere Position im Intervall `[t_k − search_window, t_k + search_window]` suchen (Schrittweite 10 m, bei Gleichstand die kleinere). Keine sichere Position → `t_k` verwenden und `risky = true` markieren (UI zeigt Warnsymbol).
5. Punkte, die näher als `planner.min_spacing_m` am Vorgänger liegen, entfernen (Fixpunkte bleiben).
6. Ausgabe: Liste `{lat, lon, gpx_pos_m, ref_pos_m: null, locked: 0, risky}`; Fixpunkte `locked = 1`.

Beispiel Mallorca 312: L ≈ 312 km → n = 63 → 62 Zwischenpunkte + 2 Fixpunkte = 64 Stützpunkte, mittlerer Abstand ~4,95 km.

### 5.3 Setup-Lauf und Verfeinerung

Setup ist ein Lauf mit `trigger = 'setup'` und nutzt dieselben Job-Schritte wie Prüfungen (§9), aber ohne Vergleich gegen eine Referenz.

```
pass 0:  Stützpunktsatz v1 (auto)                       → Chunks routen → Route R0
pass 1:  v2 = Projektion aller Punkte von v1 auf R0
             + Verfeinerungspunkte aus GPX↔R0-Divergenzen → betroffene + alle Chunks routen → R1
pass 2:  nur wenn GPX↔R1 noch korrigierbare Divergenzen hat und max_refine_iterations nicht erreicht:
         v3 analog                                       → R2
Kandidat = letzte Route, mit genau dem Stützpunktsatz, mit dem sie berechnet wurde.
```

- **Projektion:** Ein Stützpunkt wird durch den nächstgelegenen Punkt der Route im Bereich seiner erwarteten Position ersetzt (§6.3 Zuordnung). Damit liegt er exakt auf dem gewählten Weg und ist robust gegen neu gemappte Parallelwege. `ref_pos_m` wird gesetzt.
- **Verfeinerung:** GPX↔Route mit dem Vergleich aus §6 (Schwellen `compare.gpx_enter_threshold_m`, `compare.gpx_min_stretch_m`). Für jede Divergenz `[a, b]` auf dem GPX: Enthält `[a, b]` bereits einen Stützpunkt → kein neuer Punkt, sondern Kennzeichnung „Stützpunkt möglicherweise auf falschem Weg“. Sonst einen Punkt an der sicheren GPX-Position nächst `(a+b)/2` einfügen, sofern Abstand zu Nachbarn ≥ `planner.refine_min_spacing_m`. Max. `planner.max_inserted_per_iteration` je Iteration.
- In pass 1 werden **alle** Chunks neu geroutet (weil alle Punkte projiziert wurden), in pass 2 nur Chunks mit neuen Punkten; unveränderte Chunk-Ergebnisse werden übernommen.
- Ergebnis: `reference_routes`-Zeile mit `status = 'candidate'`, `gpx_divergence` = verbleibende Divergenzen (mit Länge und max. Abstand), `waypoint_snaps`, `way_segments`, `engine_version`, `profile_hash`, `data_timestamp`. Route-Status → `awaiting_confirmation`.
- Verbrauch Mallorca 312: pass 0 = 7, pass 1 = 7, pass 2 ≤ 7 → **≤ 21 BRouter-Requests einmalig**.

### 5.4 Chunk-Bildung (`ChunkPlanner`)

- Stützpunkte `w_0 … w_N` werden gierig in Chunks gruppiert: Ein Chunk beginnt am letzten Punkt des Vorgängers; er wird erweitert, solange (a) die GPX-Länge zwischen erstem und letztem Punkt ≤ `chunk.max_length_m` und (b) die Punktzahl ≤ `brouter.max_points_per_request`. Ein einzelnes Leg > `chunk.max_length_m` bildet einen eigenen Chunk (Warnung im Setup: „Stützpunktabstand > 50 km“).
- Chunk-Grenzen werden in `reference_routes.chunks` gespeichert und bei Prüfungen identisch verwendet.
- Zusammensetzen: Chunk-Geometrien verketten; der erste Punkt eines Folge-Chunks entfällt, wenn er < 1 m vom letzten Punkt des Vorgängers liegt. Way-Segmente werden um die kumulierte Länge verschoben.
- Way-Segmente aus BRouter-`messages`: Spalten **über den Header-Namen** auflösen. Die Semantik der Spalte `Distance` (Segmentlänge oder kumuliert) ist beim Smoke-Test anhand einer echten Antwort zu bestimmen und als Fixture `tests/fixtures/brouter/palma_2pts.geojson` festzuhalten; der Parser MUSS beides über einen Test abgesichert behandeln.

### 5.5 Bestätigung

- UI zeigt GPX (grau gestrichelt), Kandidat (blau), Stützpunkte (nummeriert; `risky` gelb; „falscher Weg?“ rot), GPX-Divergenzen (rot hinterlegt, Liste mit km und Länge).
- Nutzer kann Stützpunkte **ziehen, hinzufügen (Klick auf Linie), löschen** (Fixpunkte nur verschieben). Speichern erzeugt neuen Stützpunktsatz (`source = 'manual'`) und startet einen Setup-Lauf (nur pass 1-Logik für betroffene Chunks, ohne automatische Verfeinerung). Manuelle Setup-Läufe zählen gegen `manual.*`-Limits **nicht**, aber gegen `limits.brouter_per_day`.
- „Referenz bestätigen“ erfordert eine angehakte Checkbox „Ich habe die Referenz geprüft“. Danach, in **einer Transaktion**: Kandidat `confirmed` + `confirmed_at`; bisherige bestätigte Referenz → `superseded`; alle Meldungen der alten Referenz in Zuständen ≠ `resolved` → `superseded` (Event); `routes.current_reference_id` setzen; Status `active`; `next_check_at = now + interval + jitter(0…schedule.jitter_max_minutes)`.
- Kandidaten, die nicht bestätigt wurden, werden beim nächsten Setup auf `discarded` gesetzt.
- **Neue Referenz („Rebase“)**: Aus Routendetail; startet Setup-Lauf mit dem aktuellen Stützpunktsatz (pass 1 ohne Verfeinerung). Die alte Referenz bleibt bis zur Bestätigung aktiv und wird weiter geprüft.
- Eine bestätigte Referenz wird **niemals** durch System-Code verändert. Die DB-Trigger in ARCHITECTURE §5 sind Pflicht; zusätzlich darf kein Repository eine `UPDATE`-Methode auf Geometriefelder für bestätigte Referenzen anbieten.

---

## 6. Geometrievergleich (`RouteComparator`)

### 6.1 Projektion und Resampling

- Lokale äquirektanguläre Projektion pro Vergleich: Ursprung = Mittelpunkt der Bounding Box der Referenz; `x = R · Δλ · cos φ0`, `y = R · Δφ` (Bogenmaß, R = 6 371 008,8 m). Fehler < 1 % für Ausdehnungen < 500 km Nord-Süd; ausreichend, weil nur lokale Abstände im Bereich 10–100 m bewertet werden.
- Beide Linien auf `compare.resample_step_m` resamplen. Ergebnis: unterschiedliche Punktdichten der Quellen sind neutralisiert.

### 6.2 Anker: Stützpunkte

Beide Routen laufen durch dieselben Stützpunkte in derselben Reihenfolge. Daher wird **legweise** verglichen: Leg `k` der Referenz `[R_k, R_{k+1}]` gegen Leg `k` des aktuellen Routings `[C_k, C_{k+1}]`. Das verhindert Fehlzuordnungen bei Rundkursen, Selbstkreuzungen und Hin-und-zurück-Abschnitten vollständig über Leg-Grenzen hinweg.

### 6.3 Stützpunktpositionen auf einer Route

Für Stützpunkt `w_k` und Route `P` (resampelt), ausgehend von der Position `p_{k−1}` des Vorgängers:
- `p_0 = 0`, `p_N = Länge(P)` (Fixpunkte).
- Sonst: erste Stichprobe mit Position `≥ p_{k−1}`, deren Abstand zu `w_k` < `max(snap_ref_k + 5 m, 30 m)` ist; danach dem lokalen Minimum folgen und darauf projizieren (`snap_ref_k` = Snap-Abstand in der Referenz, beim Setup 30 m).
- Nicht gefunden → `waypoint_unmatched` für `k` (wird als `waypoint_shift` mit `max_distance = ∞` behandelt; Legs `k−1` und `k` werden zusammengelegt).
- Snap-Abstand = Abstand `w_k` zur Position. **Waypoint-Shift:** `snap_cur − snap_ref > compare.waypoint_shift_m` → Abweichung `kind = 'waypoint_shift'` an `R_k` (Intervall `[R_k − 50, R_k + 50]`).

### 6.4 Fortschrittstreue Abstände (je Leg)

Gegeben Referenz-Stichproben `r_i` (Positionen `s_i`) und aktuelle Polylinie `C` mit Positionen `u`:

```
u_last := 0
für jedes r_i:
  K := Segmente von C im Umkreis compare.search_radius_m (Gitterindex, Zelle 50 m),
       projiziert: (u_c, d_c), gefiltert auf u_c ≥ u_last − compare.backtrack_tolerance_m
  T := {c ∈ K : d_c ≤ compare.match_radius_m}
  wenn T ≠ ∅:  c* := argmin_{c∈T} u_c ;  d_i := d_c* ; u_last := u_c* ; matched_i := true
  sonst:       d_i := min_{c∈K} d_c   (oder: exakter Abstand zur gesamten Leg-Linie, wenn K = ∅)
               matched_i := false
```

Dasselbe symmetrisch für `C` gegen `R` → `e_j`. Komplexität O(n) mit konstanter Kandidatenzahl.

Begründung der Regel „kleinstes `u` unter den Treffern“: Bei Serpentinen (z. B. Sa Calobra) oder engen Parallelführungen ist der früher befahrene Ast durch `u_last` ausgeschlossen; nach einer Umleitung wird der Wiedereintrittspunkt korrekt gefunden.

### 6.5 Abweichungsstrecken

1. Auf jeder Seite: Beginn, wenn `d > compare.enter_threshold_m`; Fortsetzung, solange `d > compare.exit_threshold_m` (Hysterese).
2. Strecken mit Lücke < `compare.merge_gap_m` vereinigen; Strecken < `compare.min_stretch_m` verwerfen – **außer** `max d > 3 × enter_threshold`.
3. **Paarung:** Jede Referenzstrecke `[a, b]` wird über die letzten/ersten zugeordneten Stichproben davor/danach (`u` dieser Anker) auf den aktuellen Bereich `[c, d]` abgebildet und umgekehrt. Überlappende Paare in Referenzkoordinaten vereinigen. Eine reine Aktuell-Strecke ohne Referenzstrecke (Stichschleife) erhält das Referenzintervall `[s_anker, s_anker]`.
4. Leg-übergreifend: Abweichungen, die an derselben Leg-Grenze enden bzw. beginnen, werden vereinigt.
5. Kennzahlen je Abweichung: `ref_from_m`, `ref_to_m` (in Referenz-Gesamtkoordinaten), `ref_length_m`, `cur_length_m`, `delta_length_m = cur − ref`, `max_distance_m = max(d, e)` im Bereich, `ref_part`/`cur_part` (Geometrie inkl. 100 m Kontext), `bbox` (gepuffert um `attribution.bbox_buffer_m`), dominante Way-Tags (längengewichtet, max. 3 Einträge) beider Teile aus den Way-Segmenten.

### 6.6 Klassifikation (`DeviationClassifier`)

| Bedingung | `kind` |
|---|---|
| Stützpunktverschiebung (§6.3) | `waypoint_shift` |
| `max_distance ≤ compare.shift_max_distance_m` **und** `|delta| ≤ max(30 m, shift_max_delta_ratio × ref_length)` **und** gleicher dominanter `highway`-Wert | `geometry_shift` |
| sonst | `detour` |
| Chunk mit bestätigtem Routingfehler (§10) | `routing_failure` |

`severity = 'major'`, wenn eine der Bedingungen gilt: `kind ∈ {routing_failure, waypoint_shift}`; `|delta| ≥ compare.major_delta_m`; `ref_length ≥ compare.major_ref_length_m`; im aktuellen Teil kommt `highway ∈ {track, path, footway, bridleway, steps}` oder `surface ∈ {unpaved, gravel, dirt, ground, grass, sand, compacted, fine_gravel}` vor, das im Referenzteil nicht vorkommt. Sonst `minor`.

Titel (für UI/Mail), z. B. „Umleitung km 123,4–125,0 (+1,8 km), statt highway=secondary jetzt highway=track“.

### 6.7 Verhältnis zu harmlosen Änderungen

- Verschobene Straßengeometrie < 25 m: unterhalb der Schwelle → keine Abweichung.
- 25–60 m ohne Längenänderung und gleiche Straßenklasse → `geometry_shift` (keine Mail, keine Attribution per Default).
- Neue Kreisverkehre, Kreuzungsumbauten: typischerweise kurze Strecken < 50 m oder `geometry_shift`.

---

## 7. Meldungen (Findings) und Zustände

### 7.1 Zuordnung Abweichung → Meldung (`FindingMatcher`)

Kandidaten: Meldungen derselben Route und Referenz im Zustand `open`, `accepted`, `ignored`, `osm_error` sowie `resolved` mit `resolved_at ≥ now − findings.reopen_window_days`.
Treffer, wenn gleiche Kind-Gruppe (`{detour, geometry_shift}` bilden eine Gruppe; `waypoint_shift` und `routing_failure` je eigene) **und**
- beide Intervalle Länge > 0: Überlappung / min(Länge A, Länge B) ≥ `findings.match_overlap_ratio`, oder
- mindestens ein Intervall Länge 0: Abstand der Intervalle ≤ `findings.match_point_distance_m`.
Mehrere Treffer → größte Überlappung. Eine Meldung nimmt pro Lauf höchstens eine Abweichung auf (weitere werden eigene Meldungen).

### 7.2 „Wesentlich verändert“

Verglichen wird die neue Abweichung mit der Abweichung, die zuletzt gemeldet wurde (`findings.notified_deviation_id`; ohne Mail: der ersten). Wesentlich, wenn **eine** Bedingung gilt:
- `|Δ delta_length| > max(findings.change_delta_m, findings.change_delta_ratio × |delta_alt|)`
- diskrete Hausdorff-Distanz der `cur_part`-Geometrien (auf 20 m resampelt) > `findings.change_geometry_m`
- `severity` steigt von `minor` auf `major`
- `kind` wechselt innerhalb der Gruppe von `geometry_shift` zu `detour`.

### 7.3 Zustandsautomat

Zustände: `open`, `accepted`, `ignored`, `osm_error`, `resolved`, `superseded` (terminal).

| Von | Ereignis | Nach | Auslöser | Mail |
|---|---|---|---|---|
| – | neue Abweichung | `open` | System | ja¹ |
| `open`, `osm_error` | erneut gesehen, unverändert | gleich (Event `seen`) | System | nein |
| `open`, `osm_error` | erneut gesehen, wesentlich verändert | gleich (Event `changed`) | System | ja¹ |
| `accepted`, `ignored` | erneut gesehen, unverändert | gleich | System | nein |
| `accepted`, `ignored` | wesentlich verändert | `open` (Event `changed`) | System | ja¹ |
| `ignored` | `ignore_until` überschritten und noch vorhanden | `open` | System | ja¹ |
| `open`, `accepted`, `ignored`, `osm_error` | in vollständig geprüftem Bereich nicht mehr gefunden | `resolved` | System | ja für `open`/`osm_error`, wenn `mail.notify_resolved` |
| `resolved` | innerhalb Reopen-Fenster wieder gefunden | `open` (Event `reopened`) | System | ja |
| `open`, `osm_error` | Akzeptieren | `accepted` | Nutzer | nein |
| `open`, `osm_error` | Ignorieren (optional bis Datum) | `ignored` | Nutzer | nein |
| `open`, `accepted`, `ignored` | Als OSM-Fehler markieren | `osm_error` | Nutzer | nein |
| `accepted`, `ignored`, `osm_error`, `resolved` | Wieder öffnen | `open` | Nutzer | nein |
| alle außer `superseded` | Erneut prüfen | unverändert (Event `recheck_requested`) + manuelle Prüfung einreihen (§8.2) | Nutzer | – |
| alle außer `resolved`, `superseded` | neue Referenz bestätigt | `superseded` | Nutzer (indirekt) | nein |

¹ Mail nur, wenn §12.1-Regeln es erlauben (Schweregrad/Kind).
Unzulässige Übergänge → `InvalidTransition` (HTTP 409 im UI mit Meldung).

**Bedeutungen für den Nutzer (UI-Hilfetexte):**
- *Akzeptieren:* „Die Abweichung ist in Ordnung (z. B. echte Straßenänderung). Nicht erneut melden, solange sie sich nicht wesentlich ändert. Die Referenz bleibt unverändert – für eine neue Referenz ‚Neue Referenz erstellen‘ verwenden.“
- *Ignorieren:* „Vorübergehend nicht relevant (z. B. Baustelle). Optional mit Ablaufdatum.“
- *OSM-Fehler:* „Ich halte das für einen Mappingfehler. Das Tool meldet, sobald die Abweichung verschwunden ist.“

### 7.4 Auflösung – Bedingung „vollständig geprüft“

Eine Meldung darf nur aufgelöst werden, wenn im aktuellen Lauf **alle Chunks**, die ihr Referenzintervall (± 100 m) überdecken, Status `done` haben. Liegen Chunks im Status `failed_transient` darüber, bleibt die Meldung unverändert (kein `seen`, kein `resolved`).

### 7.5 Historie

Jede Zustandsänderung, jedes Wiedersehen (`seen`, höchstens ein Event pro Lauf), jede Mail (`notified`) und jede Nutzernotiz erzeugt ein `finding_events`-Event. Events werden nie gelöscht. Die Meldungsseite zeigt die Historie chronologisch; Läufe sind verlinkt.

---

## 8. Zeitplanung

### 8.1 Automatische Prüfung

- Fällig: `routes.status = 'active'` ∧ `deleted_at IS NULL` ∧ `next_check_at ≤ now` ∧ kein aktiver Lauf ∧ aktuelle lokale Zeit im `cron.scheduled_window`.
- Pro Slice wird höchstens **ein** neuer Lauf eingereiht; global ist immer höchstens **ein** Lauf in `probing`/`routing` (strikt sequentiell über alle Routen).
- Nach Abschluss eines Laufs (Status `completed` oder `skipped_unchanged`, egal ob geplant oder manuell): `last_check_at = finished_at`, `next_check_at = finished_at + check_interval_days` (Anforderung 8).
- Nach `failed_technical`: `next_check_at = now + schedule.technical_retry_hours[n]` (n = Anzahl aufeinanderfolgender technischer Fehlschläge − 1); nach Ausschöpfen: normales Intervall + `technical_alert`.
- Jitter (0 … `schedule.jitter_max_minutes`) nur bei Bestätigung einer Referenz, damit Routen sich verteilen; danach driftet der Termin nicht mehr.

### 8.2 Manuelle Prüfung

- Button „Jetzt prüfen“ (Routendetail) und „Erneut prüfen“ (Meldung). Optional Checkbox „Auch bei unverändertem Datenstand neu routen“.
- Abgelehnt mit Meldung, wenn: Route nicht `active`; aktiver Lauf für die Route existiert („Prüfung läuft bereits“); letzte manuelle Prüfung dieser Route < `manual.min_gap_minutes`; ≥ `manual.per_route_per_day` heute für die Route; ≥ `manual.global_per_day` heute global; Provider-Circuit offen oder Tageslimit erreicht.
- Ein manueller Lauf überholt geplante Läufe in der Warteschlange (Priorität), aber nie einen laufenden.
- Die POST-Aktion führt danach einen Slice synchron aus (§9, max. 15 s); die Seite zeigt den Fortschritt per Polling.

### 8.3 Überspringen bei unverändertem Datenstand

Im Schritt `probing`:
1. `DataVersion` für die Route-BBox abfragen (gecacht 6 h).
2. Profil-Hash abfragen (gecacht 24 h).
3. Vergleichsbasis = letzter Lauf mit Status `completed` (sonst die Referenz).
4. Übersprungen (`skipped_unchanged`), wenn **alle** gelten:
   - `DataVersion` ist nicht `null` und der Fingerprint gleicht dem der Vergleichsbasis (letzter Lauf mit Status `completed`, sonst Referenz);
   - Profil-Hash gleich der Vergleichsbasis (wenn auf einer Seite `null`, nur skip wenn auf beiden `null`);
   - `engine_version` der Vergleichsbasis ist gesetzt und gleich `reference_routes.engine_version` der aktuellen Referenz (Engine-Updates ohne erneutes Routing erkennen: letzter `completed`-Lauf speichert `check_runs.engine_version`; weicht er von der Referenz ab → nicht überspringen);
   - letzter vollständiger Routing-Lauf (`completed`, nicht `skipped_unchanged`) jünger als `schedule.force_full_check_days`;
   - Trigger ist nicht manuell mit Option „Auch bei unverändertem Datenstand neu routen“.
5. Ist `DataVersion` `null` (Provider unterstützt es nicht, HEAD/Profil-Probe fehlgeschlagen, fehlendes `Last-Modified` auf einer Kachel, nicht alle Kacheln abrufbar) → **nie** überspringen (keine fälschliche Entwarnung).
Meldungen bleiben bei `skipped_unchanged` unverändert.

---

## 9. Job-Ausführung (`JobRunner::runSlice`)

Jeder Schritt ist **idempotent** und speichert seinen Fortschritt, bevor der nächste externe Request beginnt.

```
runSlice(deadline):
  if budget_left > 10 s: Maintenance (Backup/Cleanup, je 1×/Tag; §ARCHITECTURE 10)
  Scheduler::enqueueDue()                                   # max 1
  run := ältester Lauf in (probing, routing, comparing, attributing), sonst ältester 'queued'
         (manuelle vor geplanten)
  while run and budget_left > 0:
     step(run)  -> führt GENAU EINE Einheit aus:
        queued      → probing (Status setzen, started_at)
        probing     → DataVersion/Profil (≤ 2 Requests) → skipped_unchanged | routing (Chunks anlegen)
        routing     → nächster fälliger Chunk (status pending, next_attempt_at ≤ now): 1 Request
                      kein Chunk fällig, aber pending vorhanden → Slice für diesen Lauf beenden
                      alle Chunks final → comparing
        comparing   → Zusammensetzen + Vergleich + FindingService::ingestRun (lokal, kein HTTP)
                      → attributing (wenn Attributionen nötig) | completed
        attributing → nächste pending Attribution: 1 Overpass-Request (+ ≤ max_changesets OSM-API-Requests,
                      jeweils mit Budgetprüfung); alle fertig oder wait_hours überschritten → completed
        completed   → Notifier::queueForRun(run); Termin setzen
     vor jedem externen Request: budget_left ≥ erwartete Dauer (timeout) + Pause? sonst Abbruch
     nach jedem Schritt: Commit, Lease verlängern
  Notifier::flush(max 5)
```

- **Erwartete Dauer**: Für einen BRouter-Request wird `brouter.timeout_s` nicht vollständig reserviert; stattdessen gilt: Request nur starten, wenn `budget_left ≥ 12 s`. Der HTTP-Timeout ist zusätzlich auf `min(brouter.timeout_s, budget_left + 30 s)` begrenzt, damit ein Hängen die PHP-Laufzeit nicht sprengt. Wird der Request durch das PHP-Limit abgebrochen, bleibt der Chunk `pending` mit `attempts+1` (Attempts werden **vor** dem Request erhöht und committet).
- **Lease**: `locks`-Zeile `worker`; Erwerb mit `BEGIN IMMEDIATE`: `INSERT … ON CONFLICT(name) DO UPDATE … WHERE locks.expires_at < now`; Owner = `bin2hex(random_bytes(8))`. Verlängerung nach jedem Schritt; Freigabe in `finally`. Abgebrochene Prozesse geben die Sperre durch Ablauf (`cron.lease_s`) frei.
- **Doppelte Läufe** werden zusätzlich durch `uq_runs_active` verhindert (Insert schlägt fehl → „läuft bereits“).
- **Abbruch eines Laufs** (Route gelöscht/pausiert): Status `cancelled`, offene Chunks verworfen, Meldungen unverändert.

---

## 10. Fehlerbehandlung und Unterscheidung technisch ↔ fachlich

### 10.1 Fehlerklassen (`enum ErrorClass`)

| Klasse | Erkennung | Behandlung | Erzeugt Meldung? |
|---|---|---|---|
| `NETWORK` | cURL-Fehler (DNS, Connect, TLS, Timeout) | Retry mit Backoff | nein |
| `HTTP_429` | Status 429 | `backoff_until = now + max(Retry-After, backoff)`, Retry-After als Sekunden oder HTTP-Datum, begrenzt auf `net.retry_after_cap_s` | nein |
| `HTTP_5XX` | 500–599 (inkl. Overpass 504) | Retry mit Backoff | nein |
| `HTTP_403` | 403 | Circuit sofort 24 h offen + `technical_alert` („Möglicherweise gesperrt – User-Agent/Volumen prüfen“), kein Retry | nein |
| `ENGINE_TIMEOUT` | BRouter 400/500 mit Body enthält `operation killed` oder `timeout` (case-insensitiv) | wie transient | nein |
| `ROUTING_FAILURE` | BRouter 400 mit Body enthält `not mapped`, `island`, `no track`, `no route` (case-insensitiv); Liste in Konfig-Konstante | **ein** Retry nach 15 min; besteht er erneut → Chunk `failed_routing` | **ja**, `routing_failure` |
| `INVALID_RESPONSE` | Kein JSON, kein Feature, < 2 Koordinaten, `track-length` ≤ 0, Länge < 50 % oder > 300 % der Referenz-Chunk-Länge **ohne** dass Koordinaten plausibel sind | transient | nein |
| `HTTP_4XX_OTHER` | sonstige 4xx | transient (max_attempts), danach technisch | nein |
| `LIMIT_REACHED` | eigenes Tageslimit | Lauf pausiert bis nächster Tag (Chunk bleibt `pending`, `next_attempt_at` = morgen 00:05 UTC) | nein |
| `CIRCUIT_OPEN` | `provider_state` | Schritt aufschieben bis `circuit_open_until` | nein |

Hinweis: Eine plausible, aber stark veränderte Länge (z. B. +80 %) ist **keine** ungültige Antwort, sondern eine Abweichung. `INVALID_RESPONSE` greift nur bei strukturell kaputten Antworten.

### 10.2 Backoff und Circuit Breaker

- Backoff je Versuch `n` (ab 1): `min(net.backoff_base_s × 2^(n−1), net.backoff_max_s)` × Zufallsfaktor 0,8–1,2.
- `net.max_attempts` je Chunk; danach `failed_transient`.
- Circuit: `consecutive_failures ≥ net.circuit_failures` → offen für `net.circuit_open_s`, bei erneutem Fehlschlag nach Halb-Öffnung verdoppelt bis 24 h. Öffnen erzeugt höchstens eine `technical_alert`-Mail pro 24 h.
- Erfolg setzt `consecutive_failures = 0`.

### 10.3 Laufausgang

- Alle Chunks `done` → normaler Vergleich.
- Mindestens ein Chunk `failed_routing` → für diese Chunks Abweichung `routing_failure` (Referenzintervall = Chunk-Bereich), restliche Chunks normal.
- Mindestens ein Chunk `failed_transient`, aber nicht alle → Vergleich der übrigen Chunks; Lauf `completed` mit `summary.partial = true`; Meldungen in nicht geprüften Bereichen unverändert (§7.4); `next_check_at = now + technical_retry_hours[0]`.
- Alle Chunks `failed_transient` → `failed_technical`, keine Meldungsänderung.
- Engine-Version im Lauf ≠ Referenz **oder** Profil-Hash ≠ Referenz → `summary.engine_changed = true`; alle neuen Meldungen des Laufs erhalten den Hinweis „Engine/Profil geändert – Abweichung kann ohne OSM-Änderung entstanden sein“; `likely_cause` wird nach Attribution gesetzt (§11.3).

---

## 11. Ursachenermittlung (Attribution)

### 11.1 Auslöser

Für jede Abweichung mit `kind ∈ {detour, waypoint_shift, routing_failure}` (und `geometry_shift`, wenn `attribution.for_geometry_shift`), die zu einer **neuen**, **wesentlich veränderten** oder **wiedereröffneten** Meldung gehört. Nicht bei bloßem `seen`. Gleiche `query_hash` (BBox+T1+T2) → Ergebnis wiederverwenden.

### 11.2 Zeitfenster und Bereich

- `T1` = `data_timestamp`-Schätzung (`snapshotTime`) des letzten Laufs, in dem das Intervall geprüft und unauffällig war (sonst der Referenz), minus `attribution.t1_margin_hours`.
- `T2` = `snapshotTime` des aktuellen Laufs plus `attribution.t2_margin_hours`, höchstens `now`.
- BBox = Hülle von `ref_part` ∪ `cur_part`, gepuffert. Fläche > `attribution.max_bbox_deg2` → nur Puffer um `ref_part` plus 500 m um die Endpunkte von `cur_part`; immer noch zu groß → `skipped_limit` (UI: „Bereich zu groß für automatische Analyse“).

### 11.3 Overpass-Abfrage

```
[out:xml][timeout:60][maxsize:67108864][adiff:"{T1}","{T2}"];
(
  way["highway"]({s},{w},{n},{e});
  way["route"="ferry"]({s},{w},{n},{e});
  node["barrier"]({s},{w},{n},{e});
  node["access"]({s},{w},{n},{e});
  node["bicycle"]({s},{w},{n},{e});
  relation["type"="restriction"]({s},{w},{n},{e});
);
out geom meta;
```

Zeiten im Format `YYYY-MM-DDTHH:MM:SSZ`. Request per `POST` mit `data=`-Parameter, `Content-Type: application/x-www-form-urlencoded`. Antwort im `http_cache` 30 Tage gecacht.

**Parser (`AdiffParser`)**: `<action type="create|modify|delete">` mit `<old>`/`<new>`-Kindern (bei `create` nur das Element). Gelöschte Elemente haben `visible="false"`. Pro Element: Typ, ID, Versionen, Changeset, Nutzer, Zeitstempel, Tags alt/neu, Geometrie alt/neu (`<nd lat lon>` bzw. `lat/lon`, bei Relationen nur Mitglieder-IDs). Der Parser MUSS mit `XMLReader` streamen (Antworten können mehrere MB groß sein) und mit Fixtures getestet sein; die genaue Elementstruktur wird bei der ersten Implementierung gegen eine echte Antwort verifiziert und als Fixture gespeichert.

### 11.4 Bewertung (`CandidateRanker`)

Für jede Änderung:
- `tag_diff`: hinzugefügt/entfernt/geändert.
- `relevance` = Maximum über die geänderten Schlüssel:

| Schlüssel | Gewicht |
|---|---|
| Löschung/Neuanlage eines `highway`-Wegs | 1,0 |
| `highway`, `access`, `bicycle`, `vehicle`, `oneway`, `oneway:bicycle`, `barrier`, `junction`, `restriction*`, `except`, `construction`, `route`(ferry) | 1,0 |
| `motor_vehicle`, `motorroad`, `cycleway*`, `bicycle_road`, `cyclestreet` | 0,8 |
| `surface`, `smoothness`, `tracktype` | 0,7 |
| nur Geometrie geändert | 0,5 |
| `maxspeed`, `lanes`, `lit` | 0,4 |
| sonstige | 0,1 |

- `distance_m` = minimaler Abstand der alten oder neuen Geometrie zu `ref_part` ∪ `cur_part`; `proximity = max(0, 1 − distance_m / 100)`.
- `score = relevance × proximity`, +0,2 wenn das Element den inneren Teil von `ref_part` (nicht nur die Enden) berührt (Bonus max. bis 1,0).
- `reasons`: lesbare Sätze, z. B. „Tag access=no hinzugefügt (auf Referenzabschnitt)“, „Weg gelöscht (lag auf Referenzabschnitt)“, „highway=track → highway=unclassified (auf neuer Route)“.
- Top `attribution.max_candidates` speichern; nach Changeset gruppieren; für die Top `attribution.max_changesets` Changesets Metadaten über `OsmApiClient::changeset()` (Cache-Tabelle `changesets`, geschlossene Changesets nie erneut abrufen).
- `likely_cause` der Meldung: `osm_change`, wenn ein Kandidat `score ≥ 0,5`; sonst `engine_or_profile_change`, wenn `summary.engine_changed`; sonst `no_osm_change_found`. Das UI formuliert immer „mögliche Ursache“.

### 11.5 Links (`LinkBuilder`)

| Ziel | URL |
|---|---|
| OSM-Objekt | `https://www.openstreetmap.org/{node|way|relation}/{id}` |
| Objekt-Historie | `https://www.openstreetmap.org/{type}/{id}/history` |
| Changeset | `https://www.openstreetmap.org/changeset/{id}` |
| OSMCha | `https://osmcha.org/changesets/{id}` |
| Augmented Diff (Changeset) | `https://adiffs.osmcha.org/changesets/{id}.adiff` (nur als Link) |
| JOSM Bereich laden | `http://127.0.0.1:8111/load_and_zoom?left={w}&right={e}&top={n}&bottom={s}&select={w123,n45}` |
| JOSM Objekt laden | `http://127.0.0.1:8111/load_object?new_layer=false&objects={w123}` (nicht für gelöschte Objekte) |
| iD | `https://www.openstreetmap.org/edit?editor=id#map=17/{lat}/{lon}` |
| OSM-Karte | `https://www.openstreetmap.org/#map=17/{lat}/{lon}` |
| brouter-web (Nachstellen) | `https://brouter.de/brouter-web/#map=13/{lat}/{lon}/standard&lonlats={lon,lat;…}&profile={p}` – nur Legs der Abweichung ± 1 |

JOSM-Links werden per `fetch(url, {mode: 'no-cors'})` aus JS ausgelöst (CSP erlaubt `http://127.0.0.1:8111`); Hinweis bei Fehlschlag: „JOSM mit aktivierter Fernsteuerung starten“. Der Server ruft diese URLs nie auf.

---

## 12. Benachrichtigungen

### 12.1 E-Mail

- Nach Abschluss eines Laufs **eine** Sammelmail pro Lauf, wenn mindestens ein mail-würdiges Ereignis vorliegt:
  - neu/wesentlich verändert/wiedereröffnet: `severity = 'major'` oder `mail.notify_minor`; `kind = 'geometry_shift'` nur mit `mail.notify_geometry_shift`.
  - aufgelöst: für vorherige Zustände `open`/`osm_error`, wenn `mail.notify_resolved`.
- `technical_alert`: eigene Mail, je Typ höchstens 1 pro 24 h.
- Betreff: `[OSM Route Monitor] {Routenname}: {n} neue, {m} geänderte, {k} behobene Abweichungen` (MIME-kodiert via `mb_encode_mimeheader`).
- Text (UTF-8, `text/plain`): je Meldung Titel, km-Bereich, Δ Länge, Way-Tags vorher/nachher, Top-3 mögliche Ursachen (Changeset-ID, Nutzer, Kommentar gekürzt auf 120 Zeichen), Link zur Meldung, Hinweise (Engine geändert, Teilprüfung).
- Header: `From: mail.from`, `Content-Type: text/plain; charset=UTF-8`, `Content-Transfer-Encoding: 8bit`, `Auto-Submitted: auto-generated`. Zeilenumbrüche in Header-Werten werden entfernt (Header-Injection).
- Outbox: `notifications` mit `pending` → `sent`/`failed` (max. 3 Versuche über Slices). Limit `limits.mail_per_day`, darüber `suppressed` + Hinweis in der UI.
- Nach Versand: `findings.notified_deviation_id` aktualisieren, Event `notified`.

### 12.2 RSS

- `feed.php?t={feed.token}` → RSS 2.0, `Content-Type: application/rss+xml; charset=UTF-8`.
- Einträge: die letzten 50 `finding_events` der Typen `detected`, `changed`, `reopened`, `resolved` (unabhängig von Mail-Regeln, inkl. `minor`, ohne `geometry_shift`, wenn `mail.notify_geometry_shift = false`).
- `guid` = `orm-event-{id}` (isPermaLink=false), `link` = Meldungsseite, `title` wie Mail-Titelzeile, `description` = Klartext (escaped), `pubDate` RFC 2822.
- `ETag`/`Last-Modified` setzen, `304` bei `If-None-Match`.
- Falscher Token → 404 (nicht 403, um Existenz nicht zu verraten).

---

## 13. Benutzeroberfläche

Sprache Deutsch. Server-gerendert, JS nur für Karten und Fortschritts-Polling. Ohne JS bleiben alle Aktionen per Formular nutzbar (außer Kartenbearbeitung).

### 13.1 Übersicht `/`
Tabelle: Name, Status, Länge, Rundkurs ja/nein, letzte Prüfung (Ergebnis), nächster Termin, offene Meldungen (major/minor), Button „Jetzt prüfen“. Kopfbereich: Provider-Status (Circuit, heutiger Verbrauch vs. Limit), letzter Cron-Lauf (Warnung, wenn > 1 h her).

### 13.2 Setup `/routes/{id}/setup`
Karte (§5.5), Stützpunktliste, Fortschrittsanzeige während Setup-Läufen, Divergenzliste, Buttons „Stützpunkte speichern & neu berechnen“, „Referenz bestätigen“.

### 13.3 Routendetail und Laufdetail
Karte mit Layern (umschaltbar): Original-GPX (grau, gestrichelt), Referenz (blau, 4 px), aktuelles Routing (orange, 3 px), Abweichungen: Referenzteil rot (6 px, halbtransparent), aktueller Teil magenta; Stützpunkte nummeriert. Legende. Liste der Läufe (Datum, Trigger, Status, Ergebnis, Datenstand, Engine-Version, Requests). Buttons: Jetzt prüfen, Pausieren/Fortsetzen, Neue Referenz erstellen, Downloads, Löschen.

### 13.4 Meldungsdetail
Kopf: Titel, Zustand, Schweregrad, mögliche Ursache, km-Bereich, Kennzahlen. Karte: Ausschnitt mit Referenzteil, aktuellem Teil, Kandidatenobjekten (alte Geometrie gestrichelt grau, neue Geometrie grün; gelöschte rot gestrichelt). Kandidatentabelle: Objekt (Typ/ID), Aktion, Tag-Diff (alt → neu, farbig), Geometrie geändert ja/nein, Abstand, Score, Changeset (ID, Nutzer, Datum, Kommentar), Links (OSM, Historie, OSMCha, JOSM). Aktionen (§7.3) mit optionaler Notiz. Historie.

### 13.5 Kartenbasis
Leaflet 1.9.4 lokal; Kacheln `https://tile.openstreetmap.org/{z}/{x}/{y}.png`, Attribution „© OpenStreetMap-Mitwirkende“ sichtbar unten rechts (Tile-Policy). Kein Vorladen von Kacheln, `maxZoom 19`.

---

## 14. Logging

- `data/logs/app-YYYY-MM.log`, eine Zeile JSON pro Ereignis: `ts`, `level`, `msg`, `ctx` (Run-ID, Provider, Status, Dauer, Bytes). Tokens und Passwörter werden nie geloggt; URLs werden mit maskiertem `t=` geloggt.
- Jeder externe Request wird geloggt (Methode, Host, Pfad ohne Query bei OSM-API, Status, Dauer, Bytes).
- Logs älter als 12 Monate werden beim Cleanup gelöscht.

---

## 15. Implementierungsreihenfolge (verbindlich)

Jeder Schritt endet mit grünen Tests (TEST_PLAN) und lauffähigem Stand. Kein Schritt beginnt, bevor der vorherige abgenommen ist.

| Schritt | Inhalt | Abnahme |
|---|---|---|
| 0 | `tools/smoke_test.php` schreiben und auf dem Hosting ausführen (FEASIBILITY §8); echte BRouter-Antwort als Fixture speichern | Protokoll in `docs/SMOKE_TEST_RESULT.md` |
| 1 | Grundgerüst: Autoloader, Config + Validierung, Db + Migrator + `001_init.sql`, Clock, Logger, Html-Escaping, Router, Layout, Login/Logout, CSRF, Security-Header, README-Installationsteil | T-SEC-*, T-DB-* |
| 2 | `Geo` (Haversine, Projektion, Resampler, Polyline-Codec, Gitterindex), `Gpx` (Parser/Validator/Writer) | T-GEO-*, T-GPX-* |
| 3 | Routenverwaltung: Upload, Liste, Detail (Karte nur GPX), Umbenennen, Löschen, Downloads | T-ROUTE-* |
| 4 | `Net` (HttpClient, PoliteHttp, UsageLimiter, CircuitBreaker, Backoff), `BRouterProvider` inkl. `dataVersion`/`profileHash`, `FakeRoutingProvider` | T-NET-*, T-BR-* |
| 5 | `WaypointPlanner`, `ChunkPlanner`, `ReferenceBuilder` (rein funktional) | T-PLAN-* |
| 6 | Lease, `JobRunner`, Setup-Lauf, Cron-Endpoint, Setup-UI mit Stützpunktbearbeitung und Bestätigung | T-JOB-*, T-SETUP-* |
| 7 | `RouteComparator`, `DeviationClassifier` | T-CMP-* (wichtigste Testgruppe) |
| 8 | Prüfläufe, Scheduler, Skip-Logik, manuelle Prüfung + Limits, `FindingService`/Zustandsautomat, Meldungs-UI | T-SCHED-*, T-FIND-* |
| 9 | Attribution (Overpass, Parser, Ranker, OSM-API, Links), Meldungsdetail mit Kandidaten | T-ATTR-* |
| 10 | Notifier (Mail-Outbox), RSS | T-NOTIFY-* |
| 11 | Backup, Export, Cleanup, Retention, Übersicht mit Provider-Status | T-OPS-* |
| 12 | End-to-End-Abnahme mit Mallorca-312-GPX gegen echten Provider (nach Go-Bedingung G2) | Abnahmeszenarien TEST_PLAN §6 |
