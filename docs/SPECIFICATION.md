# OSM Route Monitor – Spezifikation

Stand: 2026-12-24 (Scope-Reset, Block A) · **Maßgeblich für Umfang und Zielbild:** [SCOPE_RESET.md](SCOPE_RESET.md)

Dieses Dokument beschreibt den **aktuellen Zwischenstand** des Codes und wird in den Blöcken B–D schrittweise an das Ziel in SCOPE_RESET angeglichen. Abschnitte zu RSS, automatischer Ursachensuche (Overpass/OSM-API), Papierkorb, Export-ZIP und Skip-Logik sind **obsolet** (entfernt in Block A).

Architektur (teilweise veraltet): [ARCHITECTURE.md](ARCHITECTURE.md) · Hintergrund: [FEASIBILITY.md](FEASIBILITY.md) · Alte Testinventare: [TEST_PLAN.md](TEST_PLAN.md) (historisch)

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
| Umfang (`coverage`) | Welche Abschnitte in einem Lauf wirklich geroutet wurden. |
| Datenkonsistenz | Ob die Antworten eines Laufs nachweislich zu einem Kartenstand gehören; meist unbekannt. |
| Generation | Vollständiger, zusammengehöriger Stand aus Datenbank und GPX-Dateien. |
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
| `cron.token` | – (Pflicht) | 32 zufällige Bytes = 64 Hex-Zeichen. Ab R11 Warnung bei kürzeren vorhandenen Werten; unter 32 Zeichen wie bisher Fehler |
| `cron.time_budget_s` | 20 | weiches Ende, danach kein Start |
| `cron.hard_limit_s` | 28 | hartes Ziel je Aufruf; Wert erst nach G1/G3 (R5) |
| `cron.lease_s` | 90 | Lease-Dauer; mindestens hartes Ziel + 30 s (R3) |
| `cron.scheduled_window` | `01:00-08:00` | Lokale Zeit, in der **geplante** Läufe gestartet werden |
| `feed.token` | – (Pflicht) | wie `cron.token`, anderer Wert |
| `paths.data_dir` | `__DIR__.'/../data'` | |
| `gpx.max_bytes` | 15728640 | 15 MB |
| `gpx.max_points` | 200000 | |
| `gpx.max_length_m` | 1000000 | 1000 km |
| `gpx.loop_tolerance_m` | 300 | Start–Ende-Abstand für Rundkurs; zusätzlich Länge > 1 000 m (R7) |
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
| `compare.enter_threshold_m` | 25 | größter seitlicher Abstand einer Zuordnung |
| `compare.exit_threshold_m` | 12 | Ränder einer Lücke |
| `compare.gap_m` | 30 | kürzeste Lücke (R7) |
| `compare.merge_gap_m` | 50 | |
| `compare.min_stretch_m` | 50 | gemeldete Mindestlänge |
| `compare.max_visits` | 8000000 | Aufwandsgrenze (R7) |
| `compare.max_pairs` | 1000000 | Speichergrenze (R7) |
| `compare.max_row` | 2000 | entartete Linien (R7) |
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
| `schedule.technical_retry_hours` | `[6, 24]` | |
| `manual.per_route_per_day` | 2 | |
| `manual.global_per_day` | 10 | |
| `manual.min_gap_minutes` | 30 | |
| `limits.brouter_per_day` | 50 | Routing-Requests je UTC-Tag; Vorschlag, nicht vom Betreiber bestätigt (R5) |
| `limits.brouter_per_week` | 150 | je sieben Tage rollend (R5) |
| `limits.brouter_probe_per_day` / `_per_week` | 20 / 60 | HEAD/Profil (R5) |
| `limits.overpass_per_day` / `_per_week` | 20 / 60 | (Woche R5) |
| `limits.osm_api_per_day` / `_per_week` | 5 / 60 | (Woche R5); Hardcap 5 für Ursachenanalyse |
| `limits.mail_per_day` / `_per_week` | 10 / 40 | (Woche R5) |
| `limits.brouter_free_per_week` | 25 | Teil der Wochenmenge, den Routen nicht belegen dürfen (R6) |
| `net.pause_s.brouter` | 5 | Mindestpause ab **Ende** des letzten Requests |
| `net.pause_s.overpass` | 10 | |
| `net.pause_s.osm_api` | 2 | |
| `net.max_attempts` | 3 | pro Chunk/Attribution |
| `net.backoff_base_s` | 60 | |
| `net.backoff_max_s` | 21600 | |
| `net.quarantine_s` / `net.quarantine_overpass_s` | 60 / 120 | Wartezeit nach unbekanntem Ausgang (R5) |
| `net.circuit_failures` | 5 | |
| `net.circuit_open_s` | 3600 | verdoppelt bis 86400 |
| `overpass.url` | `https://overpass-api.de/api/interpreter` | |
| `overpass.timeout_s` | 20 | Query-`[timeout]`; muss in `cron.hard_limit_s` passen (R5; bisher 60) |
| `overpass.maxsize` | 16777216 | 16 MiB (R5; bisher 64 MiB) |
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
| `smoke.enabled` / `smoke.token` / `smoke.expires_at` | false / – / – | eigenes Geheimnis, höchstens 24 h gültig (R11) |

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
- `is_loop` nur aus dem GPX: Abstand Start–Ende ≤ `gpx.loop_tolerance_m` **und** Länge > 1 000 m (R7). Werte bestätigter Routen bleiben. Rundkurse haben einen festen Startpunkt und eine feste Richtung.
- Referenz: `reference_routes.geometry`; aktuelles Routing: `check_runs.geometry` (plus Chunks).
- Das aktuelle Routing gibt es nur, wenn ein Lauf für **diese** Referenz den vollen Umfang belegt; sonst heißt es „früherer Stand“ und ist nicht herunterladbar (R6).
- Downloads: Original (Bytes unverändert), Referenz und aktuelles Routing als neu erzeugtes GPX 1.1 (`GpxWriter`, ein `trk`).

### 4.3 Bearbeiten und Löschen

- Umbenennen, Beschreibung, Intervall jederzeit. Intervalländerung setzt `next_check_at = last_check_at + neues Intervall` (mindestens `now + 1 h`) und wird abgelehnt, wenn die Wochenmenge nicht reicht (§8.4).
- Profiländerung ist **nur** über „Neue Referenz erstellen“ möglich (sonst wären Vergleiche ungültig).
- Löschen: Soft-Delete (`deleted_at`, Status `paused`, laufende Läufe → `cancelled`). Aus dem Papierkorb: „Wiederherstellen“ oder „Endgültig löschen“ (Bestätigungsdialog mit Eingabe des Routennamens). Endgültig löscht die DB-Daten; die GPX-Dateien entfernt der Wartungsschritt frühestens 24 h später (R2a).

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
- In **jedem** Durchgang werden alle Chunks neu geroutet; Ergebnisse werden nie übernommen (R6). Satz, Durchgang und Chunks wechseln in einer Transaktion (R4b).
- Datenkonsistenz: Bei widersprüchlichem Kartenstand beginnt das Setup einmal vollständig neu und scheitert danach technisch (R4b, §8.3).
- Ergebnis: `reference_routes`-Zeile mit `status = 'candidate'`, `gpx_divergence` = verbleibende Divergenzen (mit Länge und max. Abstand), `waypoint_snaps`, `way_segments`, `engine_version`, `profile_hash`, `data_timestamp`. Route-Status → `awaiting_confirmation`.
- Verbrauch Mallorca 312: bei 7 Chunks je Durchgang 7, 14 oder 21 BRouter-Requests, bei einem Neustart wegen widersprüchlicher Daten bis zu 42, zuzüglich Wiederholungen.

### 5.4 Chunk-Bildung (`ChunkPlanner`)

- Stützpunkte `w_0 … w_N` werden gierig in Chunks gruppiert: Ein Chunk beginnt am letzten Punkt des Vorgängers; er wird erweitert, solange (a) die GPX-Länge zwischen erstem und letztem Punkt ≤ `chunk.max_length_m` und (b) die Punktzahl ≤ `brouter.max_points_per_request`. Ein einzelnes Leg > `chunk.max_length_m` wird vor dem Senden geteilt oder abgelehnt (R6; bisher nur Warnung).
- Chunk-Grenzen werden in `reference_routes.chunks` gespeichert und bei Prüfungen identisch verwendet.
- Zusammensetzen: Chunk-Geometrien verketten; der erste Punkt eines Folge-Chunks entfällt, wenn er < 1 m vom letzten Punkt des Vorgängers liegt. Way-Segmente werden um die kumulierte Länge verschoben.
- Way-Segmente aus BRouter-`messages`: Spalten **über den Header-Namen** auflösen. Die Semantik der Spalte `Distance` (Segmentlänge oder kumuliert) ist beim Smoke-Test anhand einer echten Antwort zu bestimmen und als Fixture `tests/fixtures/brouter/palma_2pts.geojson` festzuhalten; der Parser MUSS beides über einen Test abgesichert behandeln.

### 5.5 Bestätigung

- UI zeigt GPX (grau gestrichelt), Kandidat (blau), Stützpunkte (nummeriert; `risky` gelb; „falscher Weg?“ rot), GPX-Divergenzen (rot hinterlegt, Liste mit km und Länge).
- Nutzer kann Stützpunkte **ziehen, hinzufügen (Klick auf Linie), löschen** (Fixpunkte nur verschieben). Speichern erzeugt neuen Stützpunktsatz (`source = 'manual'`) und startet einen Setup-Lauf mit allen Chunks ohne automatische Verfeinerung. Setup-Läufe zählen gegen `manual.*`-Limits **nicht**, aber gegen Tages- und Wochenmenge.
- „Referenz bestätigen“ erfordert eine angehakte Checkbox „Ich habe die Referenz geprüft“ und bei unbekanntem gemeinsamem Kartenstand eine zweite ausdrückliche Zustimmung. Ein nachweislich widersprüchlicher Kandidat kann nicht bestätigt werden (R2b). Danach, in **einer Transaktion**, mit Prüfung von Stützpunktsatz, Profil, GPX-Prüfsumme und lückenlosen Chunks: Kandidat `confirmed` + `confirmed_at`; bisherige bestätigte Referenz → `superseded`; alle Meldungen der alten Referenz in Zuständen ≠ `resolved` → `superseded` (Event); `routes.current_reference_id` setzen; Status `active`; `next_check_at = now + interval + jitter(0…schedule.jitter_max_minutes)`.
- Kandidaten, die nicht bestätigt wurden, werden beim nächsten Setup auf `discarded` gesetzt.
- **Neue Referenz („Rebase“)**: Aus Routendetail; startet Setup-Lauf mit dem aktuellen Stützpunktsatz (pass 1 ohne Verfeinerung). Die alte Referenz bleibt bis zur Bestätigung aktiv und wird weiter geprüft.
- Eine bestätigte Referenz wird **niemals** durch System-Code verändert. Die DB-Trigger (ARCHITECTURE §5, vollständig ab 005) sind Pflicht; zusätzlich darf kein Repository eine `UPDATE`-Methode auf Geometriefelder für bestätigte Referenzen anbieten.

---

## 6. Geometrievergleich (`RouteComparator`)

### 6.1 Projektion und Resampling

- Lokale äquirektanguläre Projektion pro Vergleich: Ursprung = Mittelpunkt der Bounding Box der Referenz; `x = R · Δλ · cos φ0`, `y = R · Δφ` (Bogenmaß, R = 6 371 008,8 m). Fehler < 1 % für Ausdehnungen < 500 km Nord-Süd; ausreichend, weil nur lokale Abstände im Bereich 10–100 m bewertet werden.
- Beide Linien auf `compare.resample_step_m` resamplen. Ergebnis: unterschiedliche Punktdichten der Quellen sind neutralisiert.

### 6.2 Zuordnung (R7)

Verfahren, Grenzfälle und Messwerte: Arch §6. Verbindlich ist:

1. Beide Linien werden alle 10 m abgetastet, der Endpunkt bleibt erhalten.
2. Zwei Punkte passen zusammen, wenn ihr **seitlicher** Abstand ≤ `compare.enter_threshold_m` ist und Ein- oder Ausfahrtsrichtung übereinstimmen.
3. Gesucht wird die streng fortschreitende Zuordnung mit dem größten Gewinn über den **ganzen** zusammenhängenden Prüfbereich, nicht je Leg.
4. Vertauschen von Referenz und aktueller Linie ergibt genau das gespiegelte Ergebnis.
5. Überschreitet die Rechnung `compare.max_visits`, `max_pairs`, `max_row` oder den Speicherrahmen, endet sie mit `COMPARE_TOO_LARGE` technisch, nie als „unauffällig“. Dieselbe Eingabe wird nicht erneut gerechnet.

### 6.3 Stützpunktpositionen auf einer Route (R7)

- `p_0 = 0`, `p_N = Länge(P)`. Alle anderen Punkte erhalten gemeinsam eine streng steigende Lösung mit den kleinsten Abständen. Gibt es keine, wird mit Nennung des Punkts abgelehnt.
- **Waypoint-Shift:** `snap_cur − snap_ref > compare.waypoint_shift_m` → Abweichung `kind = 'waypoint_shift'` an `R_k` (Intervall `[R_k − 50, R_k + 50]`), auch wenn beide Linien gleich sind.
- Nicht zuordenbar im Vergleich → `waypoint_shift` mit unbekanntem Abstand.

### 6.4 Länge, Art, Unsicherheit (R7)

- Längen sind echte Bogenlängen, keine Vielfachen von 10 m. Gemeldet wird ab `compare.min_stretch_m`.
- Arten: zusätzlich, entfallen, ersetzt, verschoben; dazu der reine Hinweis „Strecke wurde länger oder kürzer“ ohne Mail.
- Ist die Lage nicht eindeutig, speichert und zeigt das Tool alle möglichen Bereiche (höchstens fünf, darüber „Lage nicht bestimmbar“).

### 6.5 Teilprüfung und Kennzahlen (R7)

- Verglichen wird je zusammenhängendem Bereich erfolgreicher Chunks. Über eine Lücke wird nichts verbunden. Bereiche innerhalb von 100 m um einen offenen Rand gelten als nicht geprüft.
- Kennzahlen je Abweichung: `ref_from_m`, `ref_to_m`, `ref_length_m`, `cur_length_m`, `delta_length_m`, `max_distance_m` (mit Kennzeichen „mindestens“, wenn nur eine Schranke bekannt ist), `ref_part`/`cur_part` (Geometrie inkl. 100 m Kontext), `bbox`, dominante Way-Tags beider Teile.

### 6.6 Klassifikation (`DeviationClassifier`)

| Bedingung | `kind` |
|---|---|
| Stützpunktverschiebung (§6.3) | `waypoint_shift` |
| Art „verschoben“: `max_distance ≤ compare.shift_max_distance_m` **und** `|delta| ≤ max(30 m, shift_max_delta_ratio × ref_length)` **und** gleicher, auf beiden Seiten bekannter `highway`-Wert | `geometry_shift` |
| Hinweis „länger oder kürzer“ (§6.4) | `geometry_shift`, immer `minor` |
| sonst | `detour` |
| Chunk mit bestätigtem Routingfehler (§10) | `routing_failure` |

`severity = 'major'`, wenn eine der Bedingungen gilt: `kind ∈ {routing_failure, waypoint_shift}`; `|delta| ≥ compare.major_delta_m`; `ref_length ≥ compare.major_ref_length_m`; im aktuellen Teil kommt `highway ∈ {track, path, footway, bridleway, steps}` oder `surface ∈ {unpaved, gravel, dirt, ground, grass, sand, compacted, fine_gravel}` vor, das im Referenzteil nicht vorkommt. Sonst `minor`.

Titel (für UI/Mail), z. B. „Umleitung km 123,4–125,0 (+1,8 km), statt highway=secondary jetzt highway=track“.

### 6.7 Verhältnis zu harmlosen Änderungen

- Verschobene Straßengeometrie < 25 m: unterhalb der Schwelle → keine Abweichung.
- 25–60 m ohne Längenänderung und gleiche Straßenklasse → `geometry_shift` (keine Mail, keine Attribution per Default).
- Neue Kreisverkehre, Kreuzungsumbauten: typischerweise kurze Strecken < 50 m oder `geometry_shift`.
- Zusätzliche Strecken unter 50 m werden nicht gemeldet.

---

## 7. Meldungen (Findings) und Zustände

### 7.1 Zuordnung Abweichung → Meldung (`FindingMatcher`)

Kandidaten: Meldungen derselben Route und Referenz im Zustand `open`, `accepted`, `ignored`, `osm_error` sowie `resolved` mit `resolved_at ≥ now − findings.reopen_window_days`.
Treffer, wenn gleiche Kind-Gruppe (`{detour, geometry_shift}` bilden eine Gruppe; `waypoint_shift` und `routing_failure` je eigene) **und**
- beide Intervalle Länge > 0: Überlappung / min(Länge A, Länge B) ≥ `findings.match_overlap_ratio`, oder
- mindestens ein Intervall Länge 0: Abstand der Intervalle ≤ `findings.match_point_distance_m`.
Zugeordnet wird eins zu eins: zuerst möglichst viele Paare, dann größte Übereinstimmung, dann kleinste ID (R7). Der Unsicherheitsbereich (§6.4) darf ein Paar zulassen, verschmilzt aber nie zwei Meldungen. Weitere Abweichungen werden eigene Meldungen.
Wird nach einem Wechsel des Vergleichsverfahrens eine alte Meldung nicht wiedergefunden, schließt sie mit Grund „Verfahren geändert“ ohne Mail (R7).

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

Eine Meldung darf nur aufgelöst werden, wenn im aktuellen Lauf **alle Chunks**, die ihr Referenzintervall (± 100 m) überdecken, Status `done` haben. Liegen Chunks im Status `failed_transient` darüber oder berührt sie einen offenen Rand (§6.5), bleibt die Meldung unverändert (kein `seen`, kein `resolved`).

### 7.5 Historie

Jede Zustandsänderung, jedes Wiedersehen (`seen`, höchstens ein Event pro Lauf), jede Mail (`notified`) und jede Nutzernotiz erzeugt ein `finding_events`-Event. Events werden nie geändert und nur mit der endgültigen Löschung der Route entfernt. Jedes Event trägt ab R4a eine dauerhafte Kennung und einen unveränderlichen Schnappschuss. Die Meldungsseite zeigt die Historie chronologisch; Läufe sind verlinkt.

---

## 8. Zeitplanung

### 8.1 Automatische Prüfung

- Fällig: `routes.status = 'active'` ∧ `deleted_at IS NULL` ∧ `next_check_at ≤ now` ∧ kein aktiver Lauf ∧ aktuelle lokale Zeit im `cron.scheduled_window`.
- Pro Slice wird höchstens **ein** neuer Lauf eingereiht; global läuft höchstens **eine** externe Anfrage zugleich. Mehrere wartende Läufe dürfen nebeneinander bestehen, damit eine gestörte Route die anderen nicht aufhält (R4b).
- Nach Abschluss eines Laufs ohne technische Lücke (egal ob geplant oder manuell): `last_check_at = finished_at`, `next_check_at = finished_at + check_interval_days` (Anforderung 8).
- Nach technischen Lücken, teilweise **oder** vollständig: Folgeprüfung nach `schedule.technical_retry_hours` (+6 h, +24 h, gemeinsam gezählt), danach normales Intervall + `technical_alert` (R6).
- Nach einem gesperrten Lauf (`blocked`): frühestens nach 24 h erneut; nach drei Sperren in Folge erst nach Entscheidung des Nutzers (R4a).
- Jitter (0 … `schedule.jitter_max_minutes`) nur bei Bestätigung einer Referenz, damit Routen sich verteilen; danach driftet der Termin nicht mehr.

### 8.2 Manuelle Prüfung

- Button „Jetzt prüfen“ (Routendetail) und „Erneut prüfen“ (Meldung). Jede Prüfung routet vollständig.
- Abgelehnt mit Meldung, wenn: Route nicht `active`; aktiver Lauf für die Route existiert („Prüfung läuft bereits“); letzte manuelle Prüfung dieser Route < `manual.min_gap_minutes`; ≥ `manual.per_route_per_day` heute für die Route; ≥ `manual.global_per_day` heute global; Provider-Circuit offen; oder Tages- bzw. Wochenmenge reicht nach Abzug der Reserve für reguläre Prüfungen nicht für **alle** Chunks. Die Ablehnung nennt den frühesten Termin; auf Menge wird nie gewartet (R4b).
- Wird die reguläre Prüfung fällig, während eine manuelle noch wartet, wird diese zur regulären (R4b).
- Ein manueller Lauf überholt geplante Läufe in der Warteschlange, aber keinen laufenden und keinen, der schon länger als 24 h wartet (R4b).
- Die POST-Aktion führt danach einen Slice synchron aus (§9, max. 15 s); die Seite zeigt den Fortschritt per Polling.

### 8.3 Datenstand: kein Überspringen, keine Wiederverwendung (R6)

- **Jede** Prüfung und **jeder** Setup-Durchgang routet alle Chunks neu. Ein gleicher Datenstand, eine gleiche Engine oder ein gleiches Profil spart nichts ein. Bisherige Läufe `skipped_unchanged` bleiben lesbar.
- Drei getrennte Aussagen je Lauf: Bearbeitung (Status), Umfang (`coverage`: `full`, `partial`, `none`, `unknown`) und Datenkonsistenz (`data_consistency`: `proven`, `unknown`, `contradictory`). „Unauffällig“ verlangt vollen Umfang.
- Kachelzeit und Profil werden vor dem Routing gelesen, nach dem Routing nur bei Setup und bei neuen oder geänderten Abweichungen. Unterschiede oder verschiedene Engine-Versionen bedeuten `contradictory`. Gleiche Werte beweisen **keinen** gemeinsamen Stand und bedeuten `unknown`.
- Engine und Profil werden immer mit der **Referenz** verglichen, nie mit dem letzten Lauf. Fehlt eine Seite, lautet das Ergebnis „unbekannt“.

### 8.4 Aufnahme von Routen und Mengen (R5, R6)

Last je Woche = Σ Chunks × 7 / Intervall × 1,1. Bestätigen, Fortsetzen und Verkürzen des Intervalls sind nur zulässig, wenn die Last ≤ `limits.brouter_per_week` − `limits.brouter_free_per_week` ist. Die Übersicht zeigt Last, Verbrauch, Rest und Rückstand. Reguläre Prüfungen haben Vorrang vor manuellen, Setups und Hosting-Prüfungen. Einzelheiten: Arch §7.

## 9. Job-Ausführung (`JobRunner::runSlice`)

Vollständige Übergangstabelle mit Abbruchverhalten: Arch §4.3. Verbindlich ist (R3–R5):

```
runSlice(deadline):
  Lease nehmen (Epoche + 1)                                  # belegt -> Ende
  überfällige Sicherung -> höchstens jeder zweite Slice
  Scheduler::enqueueDue()                                    # max. 1
  Mail älter als 10 min zuerst
  solange weiches Ende nicht erreicht:
     Lauf wählen: > 24 h wartend | begonnener mit Fortschritt | manuell/Setup | geplant
     Versuch zählen (eigene Transaktion)                      # 6. Eintritt ohne Fortschritt -> blocked
     GENAU EINE Einheit: Probe | Chunk | Auswertung | Attribution | Changeset | Veröffentlichung
     Ergebnis und nächster Zustand in EINER Transaktion
  Mail senden, wenn Zeit bleibt
  Lease freigeben (nur eigene Epoche)
```

- **Phasen:** `queued → probing → routing → comparing → attributing → publishing → completed`. Weitere Enden: `failed_technical`, `cancelled`, `blocked`.
- **Veröffentlichung:** Meldungen, Ereignisse, Termin, Mailauftrag und Abschluss entstehen in einer Transaktion. Vorher ist kein Ergebnis eines Laufs sichtbar.
- **Lease:** jede Schreibtransaktion prüft Besitzer, Epoche und Ablauf nach Erhalt der Schreibsperre. Ein abgelöster Prozess ändert nichts.
- **Senden:** jede externe Anfrage braucht zusätzlich die Dateisperre des Hosts, gehalten von der letzten Prüfung bis zum gespeicherten Ausgang. Jede Anfrage ist vorher gebucht.
- **Zeit:** Start nur, wenn der Mindestrest reicht (BRouter 8 s, Overpass 22 s, sonst 5 s); HTTP-Zeitlimit höchstens Rest bis `cron.hard_limit_s` minus 3 s.
- **Grenzen:** fünf Versuche ohne Fortschritt, 48 h je Lauf, 1 h in `probing`, `attribution.wait_hours` ab dem ersten Warten.
- **Abbruch durch Nutzer** (Pausieren, Löschen, neue Referenz): Lauf `cancelled` in derselben Transaktion, Meldungen unverändert.
- Doppelte Läufe verhindert zusätzlich `uq_runs_active`.

## 10. Fehlerbehandlung und Unterscheidung technisch ↔ fachlich

### 10.1 Fehlerklassen (`enum ErrorClass`)

| Klasse | Erkennung | Behandlung | Erzeugt Meldung? |
|---|---|---|---|
| `NETWORK` | cURL-Fehler (DNS, Connect, TLS, Timeout) | Retry mit Backoff | nein |
| `HTTP_429` | Status 429 | `not_before = now + max(Retry-After, backoff)`, Retry-After als Sekunden oder HTTP-Datum, **ungekürzt** (R5) | nein |
| `HTTP_5XX` | 500–599 (inkl. Overpass 504) | Retry mit Backoff | nein |
| `HTTP_403` | 403 | Host gesperrt bis zur Freigabe durch den Nutzer + `technical_alert` („Möglicherweise gesperrt – User-Agent/Volumen prüfen“), kein Retry (R5) | nein |
| `ENGINE_TIMEOUT` | BRouter 400/500 mit Body enthält `operation killed` oder `timeout` (case-insensitiv) | wie transient | nein |
| `ROUTING_FAILURE` | BRouter 400 mit Body enthält `not mapped`, `island`, `no track`, `no route` (case-insensitiv); Liste in Konfig-Konstante | **ein** Retry nach 15 min; antwortet er auf dieselbe Anfrage wieder fachlich → Chunk `failed_routing`; gemischte Folgen gelten als technisch. Zählt nicht als Ausfall des Hosts (R5) | **ja**, `routing_failure` |
| `INVALID_RESPONSE` | Kein JSON, kein Feature, < 2 Koordinaten, Koordinaten außerhalb, `track-length` passt nicht zur Linie, Start/Ende oder ein Pflichtpunkt zu weit entfernt oder in falscher Reihenfolge (Arch §7.6, R5) | transient | nein |
| `COMPARE_TOO_LARGE` | Vergleich überschreitet die Aufwandsgrenze (§6.2) | Lauf endet technisch, keine Wiederholung derselben Eingabe (R7) | nein |
| `UNKNOWN_RESULT` | Prozess endete zwischen Senden und Speichern | zählt als Anfrage, Wartezeit `net.quarantine_s`, dann Wiederholung (R5) | nein |
| `HTTP_4XX_OTHER` | sonstige 4xx | transient (max_attempts), danach technisch | nein |
| `LIMIT_REACHED` | eigene Tages- oder Wochenmenge | regulärer Lauf wartet, bis wieder Menge frei ist | nein |
| `CIRCUIT_OPEN` | `provider_state` | Schritt aufschieben bis `circuit_open_until` | nein |

Hinweis: Eine plausible, aber stark veränderte Länge (z. B. +80 %) ist **keine** ungültige Antwort, sondern eine Abweichung. `INVALID_RESPONSE` greift nur bei strukturell kaputten Antworten.

### 10.2 Backoff und Circuit Breaker

- Backoff je Versuch `n` (ab 1): `min(net.backoff_base_s × 2^(n−1), net.backoff_max_s)` × Zufallsfaktor 0,8–1,2.
- `net.max_attempts` je Chunk; danach `failed_transient`.
- Circuit: `consecutive_failures ≥ net.circuit_failures` → offen für `net.circuit_open_s`, bei erneutem Fehlschlag nach Halb-Öffnung verdoppelt bis 24 h. Öffnen erzeugt höchstens eine `technical_alert`-Mail pro 24 h.
- Erfolg setzt `consecutive_failures = 0`. Nach dem Öffnen ist genau **eine** Probeanfrage erlaubt; endet ihr Prozess, gilt sie als gescheitert (R5).

### 10.3 Laufausgang

- Alle Chunks `done` → normaler Vergleich.
- Mindestens ein Chunk `failed_routing` → für diese Chunks Abweichung `routing_failure` (Referenzintervall = Chunk-Bereich), restliche Chunks normal.
- Mindestens ein Chunk `failed_transient`, aber nicht alle → Vergleich der übrigen Chunks; Lauf `completed` mit `coverage = partial`, nie „unauffällig“; Meldungen in nicht geprüften Bereichen unverändert (§7.4); Folgeprüfung nach §8.1.
- Alle Chunks `failed_transient` → `failed_technical`, keine Meldungsänderung. Nur bestätigte Routingfehler sind dagegen ein fachliches Ergebnis (`completed`, `routing_failure`), auch wenn kein Chunk `done` ist (R6).
- Leerer oder widersprüchlicher Chunkplan → technisch.
- Engine-Version im Lauf ≠ Referenz **oder** Profil-Hash ≠ Referenz → `summary.engine_changed = true`; alle neuen Meldungen des Laufs erhalten den Hinweis „Engine/Profil geändert – Abweichung kann ohne OSM-Änderung entstanden sein“; `likely_cause` wird nach Attribution gesetzt (§11.3).

---

## 11. Ursachenermittlung (Attribution)

### 11.1 Auslöser

Für jede Abweichung mit `kind ∈ {detour, waypoint_shift, routing_failure}` (und `geometry_shift`, wenn `attribution.for_geometry_shift`), die zu einer **neuen**, **wesentlich veränderten** oder **wiedereröffneten** Meldung gehört. Nicht bei bloßem `seen`. Gleiche Anbieter-, Abfrageversions-, Fenster- und Gebietskennung → vollständig geprüfte Antwort wiederverwenden (R8).

### 11.2 Zeitfenster und Bereich

- `T1` = `data_timestamp`-Schätzung (`snapshotTime`) des letzten veröffentlichten Laufs derselben Referenz und desselben Verfahrens, in dem **dieses** Intervall ±100 m vollständig geprüft, unauffällig und nicht widersprüchlich war (sonst der Referenz), minus `attribution.t1_margin_hours`.
- `T2` = `snapshotTime` des aktuellen Laufs plus `attribution.t2_margin_hours`, höchstens `now`. `T1 ≥ T2` oder unbekannte Grundlage → Ursache `unknown` (R8).
- BBox = Hülle von `ref_part` ∪ `cur_part`, gepuffert. Fläche > `attribution.max_bbox_deg2` → nur Puffer um `ref_part` plus 500 m um die Endpunkte von `cur_part`; immer noch zu groß → `skipped_limit` (UI: „Bereich zu groß für automatische Analyse“).

### 11.3 Overpass-Abfrage

```
[out:xml][timeout:20][maxsize:16777216][adiff:"{T1}","{T2}"];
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

Zeiten im Format `YYYY-MM-DDTHH:MM:SSZ`. Request per `POST` mit `data=`-Parameter, `Content-Type: application/x-www-form-urlencoded`. Nur eine bis zum Dateiende geprüfte Antwort wird im `http_cache` 30 Tage gecacht; abgeschnittene Antworten und solche mit Fehlervermerk sind technische Fehler (R8).

**Parser (`AdiffParser`)**: `<action type="create|modify|delete">` mit `<old>`/`<new>`-Kindern (bei `create` nur das Element). Gelöschte Elemente haben `visible="false"`. Pro Element: Typ, ID, Versionen, Changeset, Nutzer, Zeitstempel, Tags alt/neu, Geometrie alt/neu (`<nd lat lon>` bzw. `lat/lon`, bei Relationen Mitglieder mit Rolle und Koordinaten, R8). Der Parser MUSS mit `XMLReader` streamen (Antworten können mehrere MB groß sein) und mit Fixtures getestet sein; die genaue Elementstruktur wird bei der ersten Implementierung gegen eine echte Antwort verifiziert und als Fixture gespeichert.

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

- `distance_m` = minimaler Abstand Strecke gegen Strecke der alten oder neuen Geometrie zu `ref_part` ∪ `cur_part`; Abbiegeverbote über ihr Via-Mitglied; ohne belegten Ort kein Abstand und kein Punktwert (R8); `proximity = max(0, 1 − distance_m / 100)`.
- `score = relevance × proximity`, +0,2 wenn das Element den inneren Teil von `ref_part` (nicht nur die Enden) berührt (Bonus max. bis 1,0).
- `reasons`: lesbare Sätze, z. B. „Tag access=no hinzugefügt (auf Referenzabschnitt)“, „Weg gelöscht (lag auf Referenzabschnitt)“, „highway=track → highway=unclassified (auf neuer Route)“.
- Top `attribution.max_candidates` speichern; nach Changeset gruppieren; für die Top `attribution.max_changesets` Changesets Metadaten über `OsmApiClient::changeset()` (Cache-Tabelle `changesets`, geschlossene Changesets nie erneut abrufen).
- `likely_cause` der Meldung: `osm_change`, wenn ein Kandidat `score ≥ 0,5`; sonst `engine_or_profile_change`, wenn Engine oder Profil nachweislich von der Referenz abweichen; sonst `no_osm_change_found`, **nur** bei vollständiger Abfrage mit belegtem Zeitfenster; sonst `unknown` (R8). Das UI formuliert immer „mögliche Ursache“.
- Aus dem Gebiet verschobene Objekte sind nicht gelöscht. Fehlt die neue Version, werden Changeset und Nutzer nicht genannt (R8).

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
- Outbox (R4a, R9): Der Auftrag entsteht zusammen mit dem Laufergebnis und speichert Betreff, Text, Empfänger und Message-ID unveränderlich. `pending → claimed → sent`; bei unbekanntem Ausgang Wiederholung mit derselben Message-ID, höchstens drei Versuche, danach `unclear`. **Doppelte Zustellung ist möglich.** Bei erreichtem Limit bleibt der Auftrag wartend und ist sichtbar.
- Nach Versand: je Ursprungsereignis genau ein Event `notified`, `findings.notified_deviation_id` aktualisieren.

### 12.2 RSS

- `feed.php?t={feed.token}` → RSS 2.0, `Content-Type: application/rss+xml; charset=UTF-8`.
- Einträge: die letzten 50 `finding_events` der Typen `detected`, `changed`, `reopened`, `resolved` (unabhängig von Mail-Regeln, inkl. `minor`, ohne `geometry_shift`, wenn `mail.notify_geometry_shift = false`).
- Inhalt nur aus dem Schnappschuss des Events; ältere Events ohne Schnappschuss heißen „älterer Eintrag, rekonstruiert“ (R9).
- `guid` = `orm-event-{uid}`, für Events von vor R2b unverändert `orm-event-{id}` (isPermaLink=false), `link` = Meldungsseite, `title` wie Mail-Titelzeile, `description` = Klartext (escaped), `pubDate` RFC 2822.
- `ETag`/`Last-Modified` setzen, `304` bei `If-None-Match`.
- Falscher Token → 404 (nicht 403, um Existenz nicht zu verraten).

---

## 13. Benutzeroberfläche

Sprache Deutsch. Server-gerendert, JS nur für Karten und Fortschritts-Polling. Ohne JS bleiben alle Aktionen per Formular nutzbar (außer Kartenbearbeitung).

### 13.1 Übersicht `/`
Tabelle: Name, Status, Länge, Rundkurs ja/nein, letzte Prüfung (Ergebnis), nächster Termin, offene Meldungen (major/minor), Button „Jetzt prüfen“. Kopfbereich: Provider-Status (Circuit, heutiger Verbrauch vs. Limit), letzter Cron-Lauf mit getrennten Zuständen „nie“, „aktuell“, „überfällig“ (> 1 h), „fehlerhaft“, „läuft, kommt nicht voran“ (R12). Dazu Rückstand, unklare Mails und gesperrte Läufe.

### 13.2 Setup `/routes/{id}/setup`
Karte (§5.5), Stützpunktliste, Fortschrittsanzeige während Setup-Läufen (Polling löst nie Arbeit aus; ohne Cron hilft der Knopf „Weiterarbeiten“, R12), Divergenzliste, Buttons „Stützpunkte speichern & neu berechnen“, „Referenz bestätigen“.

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

> Die Schritte 0–11 beschreiben den ursprünglichen Aufbau und sind abgeschlossen. **Für die Sanierung gilt ausschließlich** [REAUDIT_IMPLEMENTATION_PLAN.md](REAUDIT_IMPLEMENTATION_PLAN.md) (R0–R13). Schritt 12 folgt erst danach und nach den externen Toren G1–G5.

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
| 8 | Prüfläufe, Scheduler, Skip-Logik (entfällt mit R6), manuelle Prüfung + Limits, `FindingService`/Zustandsautomat, Meldungs-UI | T-SCHED-*, T-FIND-* |
| 9 | Attribution (Overpass, Parser, Ranker, OSM-API, Links), Meldungsdetail mit Kandidaten | T-ATTR-* |
| 10 | Notifier (Mail-Outbox), RSS | T-NOTIFY-* |
| 11 | Backup, Export, Cleanup, Retention, Übersicht mit Provider-Status | T-OPS-* |
| 12 | End-to-End-Abnahme mit Mallorca-312-GPX gegen echten Provider (nach Go-Bedingung G2) | Abnahmeszenarien TEST_PLAN §6 |
