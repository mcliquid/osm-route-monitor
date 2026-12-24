> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# OSM Route Monitor – Testplan

Stand: 2026-12-24 (Block R0) · Status: Zielstand, Entwurf bis zur Abnahme von R0

> Ergänzend und bei Widerspruch vorrangig: [REAUDIT_TEST_PLAN.md](REAUDIT_TEST_PLAN.md). Mit „(R…)“ gekennzeichnete Erwartungen gelten ab diesem Block; vorher prüfen die vorhandenen Tests das bisherige Verhalten.

Bezug: [SPECIFICATION.md](SPECIFICATION.md) (Abschnittsnummern in Klammern) · [ARCHITECTURE.md](ARCHITECTURE.md)

---

## 1. Teststrategie

| Ebene | Werkzeug | Umfang | Externe Dienste |
|---|---|---|---|
| Unit | PHPUnit 10 | `Geo`, `Gpx`, `Planning`, `Compare`, `Finding\FindingStateMachine`, `Attribution\AdiffParser`/`CandidateRanker`/`LinkBuilder`, `Net\Backoff`/`CircuitBreaker`, Config-Validierung | keine |
| Integration | PHPUnit + SQLite `:memory:` (bzw. temp. Datei für Lock-Tests) | Repositories, Migrator, Trigger, JobRunner, Scheduler, FindingService, Notifier, Controller (über Kernel mit simuliertem Request) | `FakeHttpClient` / `FakeRoutingProvider` mit Fixtures |
| Statische Analyse | PHPStan Level 6, `php -l` | gesamtes `src/` | – |
| Manuelle Abnahme | Browser + Hosting | UI, Karten, JOSM-Links, Mail, Cron | echte Dienste, nur Schritt 12 |
| Smoke-Test Hosting | `tools/smoke_test.php`, ab R11 `smoke.php` | FEASIBILITY §8, Arch §10.1 | echte Dienste, wenige Requests, nur nach eigener Freigabe |

**Regeln**
- Automatisierte Tests machen **niemals** echte Netzwerk-Requests. `HttpClient` ist in Tests immer ein Fake; ein Test-Bootstrap sperrt HTTP(S)-Streams. Das erfasst cURL nicht; ab R1a sperrt CI das Netz auf Betriebssystemebene.
- Zeit nur über `FrozenClock`.
- Zufall (Jitter, Tokens) über injizierbaren `Random`-Dienst mit festem Seed in Tests.
- Ziel-Abdeckung: `Geo`, `Compare`, `Planning`, `Finding` ≥ 90 % Zeilen; gesamt ≥ 75 %.
- Ausführung: `vendor/bin/phpunit` und `vendor/bin/phpstan analyse` lokal; beide grün ist Voraussetzung für jeden Implementierungsschritt. Bekannte Fehler während der Sanierung stehen ausschließlich in der geprüften Ausnahmeliste (REAUDIT_TEST_PLAN §2).

---

## 2. Fixtures (`tests/fixtures/`)

| Datei | Inhalt | Herkunft |
|---|---|---|
| `gpx/simple_line.gpx` | 3 km gerade Linie, 1 Punkt/10 m | generiert |
| `gpx/loop_10km.gpx` | Rundkurs, Start=Ziel | generiert |
| `gpx/figure_eight.gpx` | Acht mit Selbstkreuzung | generiert |
| `gpx/out_and_back.gpx` | 5 km hin und zurück auf gleicher Linie | generiert |
| `gpx/hairpins.gpx` | Serpentinen, Äste 30 m Abstand | generiert |
| `gpx/multi_segment_gap.gpx` | 2 Segmente, 800 m Lücke | generiert |
| `gpx/spike.gpx` | Linie mit GPS-Ausreißer 2 km daneben | generiert |
| `gpx/gpx10.gpx`, `gpx/route_only.gpx` | GPX 1.0 bzw. nur `rte` | generiert |
| `gpx/xxe.gpx` | `<!DOCTYPE … <!ENTITY xxe SYSTEM "file:///etc/passwd">` | manuell |
| `gpx/billion_laughs.gpx` | Entity-Expansion | manuell |
| `gpx/not_gpx.xml`, `gpx/empty.gpx`, `gpx/bad_coords.gpx`, `gpx/huge_points.gpx` (Generator) | Negativfälle | generiert |
| `gpx/mallorca312.gpx` | Echte Strecke (vom Nutzer bereitgestellt, **nicht** im Repo, falls Lizenz unklar) | Nutzer |
| `brouter/palma_2pts.geojson` | Echte BRouter-Antwort aus Smoke-Test | Smoke-Test |
| `brouter/error_island.txt`, `brouter/error_not_mapped.txt`, `brouter/error_killed.txt` | Fehlerbodies | aus Quelltext/Smoke-Test |
| `brouter/invalid.json`, `brouter/empty_feature.json` | kaputte Antworten | manuell |
| `overpass/adiff_modify_access.xml`, `overpass/adiff_delete_way.xml`, `overpass/adiff_create_way.xml`, `overpass/adiff_restriction.xml` | Augmented Diffs | erste echte Antwort + manuell abgeleitet |
| `osmapi/changeset_123.json` | Changeset-Metadaten | manuell nach API v0.6 |

`FakeRoutingProvider` erzeugt deterministische Routen aus einer **Szenario-Geometrie**: Er gibt für eine Punktfolge die Teilstrecke einer hinterlegten Polylinie zwischen den Projektionen der Punkte zurück; Szenarien können pro Bereich eine Umleitungs-Polylinie, einen Fehler oder eine Verschiebung einsetzen. Damit sind Vergleich, Meldungen und Zustandswechsel ohne Netzwerk testbar.

---

## 3. Testfälle

Format: ID – Beschreibung – erwartetes Ergebnis. (P1 = muss vor Abnahme des jeweiligen Schritts grün sein.)

### 3.1 Sicherheit und Grundgerüst (Schritt 1)

| ID | Fall | Erwartung |
|---|---|---|
| T-SEC-01 | Login mit falschem Passwort 5× | 6. Versuch blockiert (429-Seite), Eintrag in `login_attempts`, keine Klartext-IP |
| T-SEC-02 | Login korrekt | Session-ID ändert sich; Cookie `Secure; HttpOnly; SameSite=Strict` |
| T-SEC-03 | POST ohne/mit falschem CSRF-Token auf jede POST-Route (Datenprovider über Routing-Tabelle) | 403, keine Zustandsänderung |
| T-SEC-04 | GET auf zustandsändernde Pfade | 405 |
| T-SEC-05 | Routenname `<script>alert(1)</script>` und Changeset-Kommentar mit HTML in allen Templates rendern | ausschließlich escaped ausgegeben; JSON-Endpunkte mit `JSON_HEX_*` |
| T-SEC-06 | Response-Header | CSP exakt wie ARCHITECTURE §9, `nosniff`, `frame-ancestors 'none'`, HSTS |
| T-SEC-07 | `cron.php` ohne/mit falschem Token | 403 ohne Body, kein Lock, kein Lauf; Vergleich via `hash_equals` (Code-Review) |
| T-SEC-08 | `feed.php` mit falschem Token | 404 |
| T-SEC-09 | Nicht eingeloggt: alle UI-/API-Routen | Redirect auf `/login` bzw. 401 JSON |
| T-SEC-10 | Logzeilen nach Cron-Aufruf | Token nicht im Log (`t=***`) |
| T-SEC-11 | Header-Injection: Routenname mit `\r\nBcc:` im Mail-Betreff | Zeilenumbrüche entfernt |
| T-SEC-12 | `HttpClient`-Konfiguration | nur HTTPS-Protokoll erlaubt, kein Follow-Location; keine Request-URL aus Nutzereingaben (Code-Review-Checkliste) |
| T-DB-01 | Migrator auf leerer DB | alle Tabellen; jede Migrationsdatei (`001_init`, `002_fix_purge_triggers`, …) in `schema_migrations` eingetragen; zweiter Lauf idempotent |
| T-DB-02 | Update **jeder** Spalte einer bestätigten Referenz, auch über `REPLACE` (R2b) | Exception; erlaubt ist nur `confirmed → superseded` |
| T-DB-03 | Löschen einer bestätigten Referenz ohne Soft-Delete der Route | Exception; mit `deleted_at` → Kaskade erfolgreich |
| T-DB-04 | Zweiter aktiver Lauf für gleiche Route | Unique-Verletzung → Service meldet „läuft bereits“ |
| T-CFG-01 | Pflichtschlüssel fehlt / Token zu kurz / Intervall außerhalb | verständliche Exception beim Start |

### 3.2 Geo und GPX (Schritt 2)

| ID | Fall | Erwartung |
|---|---|---|
| T-GEO-01 | Haversine Palma–Sóller (bekannte Referenzwerte) | Abweichung < 0,1 % |
| T-GEO-02 | Polyline-Codec Präzision 6, Roundtrip 10 000 Punkte | max. Fehler ≤ 1e-6° |
| T-GEO-03 | Resampler: Linie 1003 m, Schritt 10 m | 101 Punkte + Endpunkt, Abstände 10 m ± 0,01 m |
| T-GEO-04 | Resampler: Eingabe mit 1 Punkt/500 m und 1 Punkt/1 m | gleiche resampelte Geometrie (± 0,5 m) |
| T-GEO-05 | Projektion: Abstand Punkt–Segment bei 39,5° N | Abweichung zu Haversine < 0,5 % |
| T-GEO-06 | Gitterindex: Kandidaten im Radius vs. Brute Force (zufällige Linien, Seed) | identische Mengen |
| T-GPX-01 | GPX 1.1 `trk`, GPX 1.0, nur `rte` | korrekt geparst |
| T-GPX-02 | Mehrere Segmente mit Lücke 800 m | verkettet + Warnung |
| T-GPX-03 | `xxe.gpx`, `billion_laughs.gpx` | abgelehnt (DOCTYPE), keine Datei gelesen, Laufzeit < 1 s |
| T-GPX-04 | Kein `gpx`-Root, leer, ungültige Koordinaten, > max_points, > max_bytes, < 1 km | jeweilige deutsche Fehlermeldung |
| T-GPX-05 | Ausreißer (`spike.gpx`) | Punkt entfernt, Länge plausibel |
| T-GPX-06 | Rundkurserkennung | `loop_10km` → true, `simple_line` → false; Länge ≤ 1 000 m → false (R7) |
| T-GPX-07 | GpxWriter → Parser Roundtrip | identische Koordinaten (6 Dezimalen), valides GPX 1.1 |

### 3.3 Routenverwaltung (Schritt 3)

| ID | Fall | Erwartung |
|---|---|---|
| T-ROUTE-01 | Upload gültig | Route `draft`, Datei unter `data/gpx/<id>/<sha256>.gpx`, Originalbytes identisch |
| T-ROUTE-02 | Originaldateiname `../../evil.php` | Dateiname wird nicht verwendet; Datei liegt korrekt |
| T-ROUTE-03 | Umbenennen, Intervall ändern | `next_check_at` gemäß §4.3 |
| T-ROUTE-04 | Soft-Delete, Wiederherstellen, Endgültig löschen (mit Namensbestätigung) | Zustände korrekt, Kaskade; GPX-Dateien entfernt (ab R2a durch den Wartungsschritt nach 24 h) |
| T-ROUTE-05 | Downloads original/reference/current | Original bytegleich; andere valides GPX; 404 wenn nicht vorhanden oder ohne belegten vollen Umfang (R6) |

### 3.4 Netz und BRouter (Schritt 4)

| ID | Fall | Erwartung |
|---|---|---|
| T-NET-01 | Zwei Requests direkt hintereinander, Pause 5 s, Budget reicht | zweiter startet ≥ 5 s nach dem **Ende** des ersten (FrozenClock/Sleeper-Fake) |
| T-NET-02 | Pause passt nicht ins Budget | kein Request, Slice endet |
| T-NET-03 | Tages- oder Wochenmenge (R5a) erreicht | `LIMIT_REACHED`, kein Request |
| T-NET-04 | 429 mit `Retry-After: 120` / HTTP-Datum / fehlend | `backoff_until` korrekt; fehlend → Backoff-Formel |
| T-NET-05 | 5 aufeinanderfolgende Fehler | Circuit offen 1 h, eine Alert-Mail; nach Ablauf 1 Probe-Request; erneuter Fehler → 2 h |
| T-NET-06 | 403 | bis R5b: Circuit 24 h; ab R5b: gesperrt bis zur Freigabe durch den Nutzer; Alert „blocked_403“, keine Retries |
| T-NET-07 | User-Agent | `OSM-Route-Monitor/<version> (+<contact_url>)` auf allen Requests |
| T-BR-01 | `palma_2pts.geojson` parsen | Geometrie, Länge = `track-length`, Engine = `creator`, Way-Segmente über Header-Namen |
| T-BR-02 | `messages` mit vertauschter Spaltenreihenfolge | identisches Ergebnis |
| T-BR-03 | Request-URL | `lonlats` mit 6 Dezimalen und Punkt, `|` als Trenner (URL-kodiert), `format=geojson`, `alternativeidx=0`, `timode=0`, Profil |
| T-BR-04 | Fehlerbodies (island, not mapped, killed, unbekannt), 500, kaputtes JSON, leeres Feature | Klassen gemäß §10.1 |
| T-BR-05 | `dataVersion` für BBox über zwei 5°-Kacheln (inkl. negative Koordinaten W/S) | beide Kacheln korrekt benannt, Fingerprint sortiert, `snapshotTime` = ältester − 48 h |
| T-BR-06 | `profileHash` bei 404 | `null`, kein Fehler |

### 3.5 Planung (Schritt 5)

| ID | Fall | Erwartung |
|---|---|---|
| T-PLAN-01 | 312 km synthetisch | 64 Punkte, Abstände ∈ [1,5 km; 6 km], Fixpunkte locked |
| T-PLAN-02 | `figure_eight` | kein Punkt innerhalb 100 m der Kreuzung |
| T-PLAN-03 | `out_and_back` | keine Zwischenpunkte auf dem doppelt befahrenen Teil ODER `risky` markiert |
| T-PLAN-04 | Spitzkehren | keine Punkte in Kurven > 35° |
| T-PLAN-05 | Rundkurs | Start- und Endpunkt vorhanden, auch wenn < 300 m auseinander |
| T-PLAN-06 | Kurze Route 3 km | nur Start und Ziel |
| T-PLAN-07 | Chunks bei 64 Punkten, 312 km | 7 Chunks, je ≤ 15 Punkte, ≤ 50 km, Nachbar-Chunks teilen Grenzpunkt |
| T-PLAN-08 | Leg > 50 km | bis R6 eigener Chunk + Warnung; ab R6 geteilt oder abgelehnt |
| T-PLAN-09 | Verfeinerung: Fake-Route weicht 2 km vom GPX ab | neuer Punkt in der Mitte der Divergenz; Neuberechnung beseitigt Divergenz |
| T-PLAN-10 | Verfeinerung: Divergenz enthält bereits Stützpunkt | kein neuer Punkt, Kennzeichnung „falscher Weg?“ |
| T-PLAN-11 | Projektion | projizierte Punkte liegen < 0,5 m auf der Route; `ref_pos_m` monoton steigend |
| T-PLAN-12 | Zusammensetzen von Chunks | keine doppelten Grenzpunkte, Länge = Summe, Way-Segment-Offsets korrekt |

### 3.6 Jobs und Setup (Schritt 6)

| ID | Fall | Erwartung |
|---|---|---|
| T-JOB-01 | Zwei gleichzeitige Slices (zwei PDO-Verbindungen auf Temp-Datei) | nur einer erhält Lease; anderer 204 ohne Arbeit |
| T-JOB-02 | Abgelaufene Lease (Prozess „gestorben“) | neuer Slice übernimmt mit höherer Epoche; der alte kann nichts mehr schreiben (R3) |
| T-JOB-03 | Budget 20 s, Fake-Requests à 4 s + 5 s Pause | max. 2 Requests im Slice; Fortsetzung im nächsten |
| T-JOB-04 | Abbruch mitten im Request (Exception simuliert) | Chunk bleibt `pending`, `attempts` erhöht, nächster Slice setzt fort |
| T-JOB-05 | Idempotenz: Slice zweimal mit identischem Zustand | keine doppelten Chunks/Abweichungen/Events |
| T-SETUP-01 | Setup komplett mit FakeProvider | Kandidat mit allen Feldern, Route `awaiting_confirmation`, ≤ 3 Pässe |
| T-SETUP-02 | Bestätigen ohne Checkbox | abgelehnt |
| T-SETUP-03 | Bestätigen | Transaktion: alte Referenz `superseded`, alte Meldungen `superseded`, Status `active`, `next_check_at` = now + 7 d + Jitter ≤ 120 min |
| T-SETUP-04 | Stützpunkte manuell verschoben | neuer Satz `manual`, **alle** Chunks neu geroutet (R6) |
| T-SETUP-05 | Setup mit dauerhaft transienten Fehlern | `setup_failed` ohne Referenz, sonst Status davor (R4b); Button „erneut“ |
| T-SETUP-06 | Rebase während aktive Prüfungen laufen | alte Referenz bleibt aktiv bis Bestätigung |

### 3.7 Vergleich (Schritt 7) – kritischste Gruppe

Alle Fälle mit synthetischen Geometrien in Metern (lokale Projektion), danach mit FakeProvider Ende-zu-Ende.

| ID | Fall | Erwartung |
|---|---|---|
| T-CMP-01 | Identische Linien, unterschiedliche Punktdichte (1 m vs. 200 m) | 0 Abweichungen |
| T-CMP-02 | Parallelverschiebung 10 m über 2 km | 0 Abweichungen |
| T-CMP-03 | Parallelverschiebung 40 m über 500 m, gleiche Länge, gleicher highway | 1 × `geometry_shift`, `minor` |
| T-CMP-04 | Umleitung 300 m Ortsdurchfahrt (max. Abstand 120 m, +150 m) | 1 × `detour`, km-Bereich ± 20 m korrekt |
| T-CMP-05 | Umleitung 3 km (+2 km) | `detour`, `major` |
| T-CMP-06 | Zwei Umleitungen im selben Leg, 60 m auseinander | 2 Abweichungen; bei 40 m Abstand → 1 (Merge) |
| T-CMP-07 | Umleitung über Leg-Grenze (Stützpunkt bleibt gleich) | 1 Abweichung (vereinigt) |
| T-CMP-08 | Rundkurs mit Selbstkreuzung, Umleitung nahe der Kreuzung | genau 1 Abweichung am richtigen Ast |
| T-CMP-09 | Hin-und-zurück: aktuelle Route lässt die Stichstraße aus | Abweichung über gesamte Stichstraße (ref_length ≈ 2 × Stich) |
| T-CMP-10 | Aktuelle Route fügt Stichschleife ein, Referenz unverändert | Art „zusätzlich“; Referenzbereich ≤ 15 m, richtige Mehrlänge, mögliche Lagen angegeben (R7) |
| T-CMP-11 | Serpentinen 30 m Abstand, keine Änderung | 0 Abweichungen (keine Fehlzuordnung auf Nachbarast) |
| T-CMP-12 | Serpentinen, ein Ast gesperrt → Umleitung | Abweichung erkannt (kein False Negative durch Nachbarast) |
| T-CMP-13 | Stützpunkt springt auf Parallelweg 20 m | `waypoint_shift`, `major` |
| T-CMP-14 | Stützpunkt nicht auffindbar | `waypoint_shift` mit unbekanntem Abstand, kein Absturz |
| T-CMP-15 | Rauschen ± 5 m auf aktueller Linie | 0 Abweichungen außer Hinweis „Länge geändert“ (R7) |
| T-CMP-16 | Werte knapp unter und über den Schwellen (seitlich 25 m, Länge 50 m) in 100 Lagen | nie bzw. immer gemeldet, unabhängig von der Lage der Abtastpunkte (R7) |
| T-CMP-17 | Way-Tags: Umleitung über `highway=track` | `major`, Titel enthält Tag-Wechsel |
| T-CMP-18 | Performance: 312 km, beide Routen 10 m resampelt | < 5 s und `memory_limit=128M` im **vollständigen** Slice (R7b); Hosting-Eignung nur über G1 |
| T-CMP-19 | Teilergebnis: Chunk 3 `failed_transient` | nur übrige Chunks verglichen; Meldungen in Chunk 3 unverändert |

### 3.8 Zeitplanung und Meldungen (Schritt 8)

| ID | Fall | Erwartung |
|---|---|---|
| T-SCHED-01 | Route fällig außerhalb `scheduled_window` | nicht eingereiht; im Fenster → eingereiht |
| T-SCHED-02 | Drei Routen gleichzeitig fällig | nie zwei **Anfragen** zugleich; mehrere wartende Läufe erlaubt (R4b) |
| T-SCHED-03 | Nach Abschluss (geplant) | `next_check_at = finished + 7 d` |
| T-SCHED-04 | Nach manueller Prüfung am Tag 3 | `next_check_at = finished + 7 d` (nicht alter Termin) |
| T-SCHED-05 | Datenstand, Engine und Profil unverändert (R6) | volles Routing, nie `skipped_unchanged` |
| T-SCHED-06 | entfällt mit R6 | – |
| T-SCHED-07 | Profil-Hash geändert | volles Routing, Hinweis gegenüber der **Referenz** |
| T-SCHED-08 | technische Lücken 1×, 2×, 3×, teilweise und vollständig gemischt | Folgeprüfung +6 h, +24 h, dann Intervall + Alert (R6) |
| T-SCHED-09 | Manuelle Limits: 3. Prüfung am Tag, < 30 min Abstand, 11. global, Lauf aktiv, Route pausiert | jeweils abgelehnt mit Meldung, kein Lauf; ebenso, wenn die freie Menge nicht für alle Chunks reicht (R4b) |
| T-SCHED-10 | Manueller Lauf vs. geplanter in Queue | manueller zuerst |
| T-FIND-01 | Neue Abweichung | Meldung `open`, Event `detected`, Attribution `pending` |
| T-FIND-02 | Gleiche Abweichung nächster Lauf | kein neuer Datensatz, Event `seen`, keine Mail |
| T-FIND-03 | Δ Länge ändert sich um 300 m | Event `changed`, Mail |
| T-FIND-04 | Abweichung verschwindet | `resolved`, Mail (bei `open`/`osm_error`) |
| T-FIND-05 | Verschwindet, aber Chunk `failed_transient` | unverändert |
| T-FIND-06 | `resolved` und nach 10 Tagen wieder da | `open` + `reopened` (gleiche Meldung); nach 70 Tagen → neue Meldung |
| T-FIND-07 | Alle Übergänge der Tabelle §7.3 (Datenprovider) | erlaubt → neuer Zustand + Event; nicht erlaubt → `InvalidTransition` |
| T-FIND-08 | `accepted` + wesentliche Änderung | `open`, Mail |
| T-FIND-09 | `ignored` mit `ignore_until` gestern, noch vorhanden | `open`, Mail |
| T-FIND-10 | Neue Referenz bestätigt | offene Meldungen `superseded`, `resolved` bleiben |
| T-FIND-11 | Zwei Abweichungen überlappen dieselbe Meldung | eine zugeordnet, zweite neue Meldung |
| T-FIND-12 | Routing-Fehler einmalig (Retry erfolgreich) | keine Meldung; zweimal → `routing_failure`, `major` |
| T-FIND-13 | 500er/Timeout in allen Chunks | `failed_technical`, **keine** Meldung (Anforderung 20) |

### 3.9 Attribution (Schritt 9)

| ID | Fall | Erwartung |
|---|---|---|
| T-ATTR-01 | `adiff_modify_access.xml` | 1 Kandidat, Tag-Diff `access: – → no`, Score ≥ 0,9, Grund-Text |
| T-ATTR-02 | `adiff_delete_way.xml` | Aktion `delete`, alte Geometrie vorhanden, JOSM `load_object`-Link fehlt, Historien-Link vorhanden |
| T-ATTR-03 | Element 300 m entfernt | `proximity = 0` → Score 0, ggf. nicht in Top-Liste |
| T-ATTR-04 | Query-Text | exakt wie §11.3, Zeiten UTC `Z`, BBox-Reihenfolge s,w,n,e |
| T-ATTR-05 | T1/T2-Berechnung | gemäß §11.2 inkl. Margins, T2 ≤ now |
| T-ATTR-06 | BBox zu groß | Reduktion, sonst `skipped_limit` |
| T-ATTR-07 | Gleicher `query_hash` | kein zweiter Request (Cache) |
| T-ATTR-08 | Overpass 429/504 | Backoff, `attempts`; nach `wait_hours` Mail ohne Ursachen |
| T-ATTR-09 | Changeset-Metadaten | max. 5 Requests, Cache-Treffer → 0 Requests; `osm_api.enabled=false` → 0 |
| T-ATTR-10 | `likely_cause` | `osm_change` / `engine_or_profile_change` / `no_osm_change_found` / `unknown` korrekt; „keine Änderung“ nur mit belegtem Fenster (R8) |
| T-ATTR-11 | LinkBuilder | alle URLs aus §11.5 exakt; Parameter URL-kodiert |
| T-ATTR-12 | Großes adiff (10 MB synthetisch) | Speicher < 64 MB (Streaming) |

### 3.10 Benachrichtigung (Schritt 10)

| ID | Fall | Erwartung |
|---|---|---|
| T-NOTIFY-01 | Lauf mit 2 neuen major, 1 minor, 1 resolved | genau 1 Mail; minor nur bei `notify_minor` |
| T-NOTIFY-02 | Lauf ohne mail-würdige Ereignisse | keine Mail |
| T-NOTIFY-03 | `mail()` liefert false | `failed`, Retry im nächsten Slice, max. 3 |
| T-NOTIFY-04 | Mail-Tageslimit | bis R9 `suppressed`, ab R9 weiter wartend; UI-Hinweis |
| T-NOTIFY-05 | Betreff mit Umlauten | korrekt MIME-kodiert |
| T-NOTIFY-06 | RSS | valides RSS 2.0 (XML-Parser), 50 Einträge, `guid` stabil, Sonderzeichen escaped, 304 bei ETag |
| T-NOTIFY-07 | Technical Alert zweimal in 24 h | eine Mail |

### 3.11 Betrieb (Schritt 11)

| ID | Fall | Erwartung |
|---|---|---|
| T-OPS-01 | Tägliches Backup | ab R2a ZIP mit Datenbank, GPX und Manifest, erneut geöffnet und geprüft; Rotation 14/8 |
| T-OPS-02 | Backup zweimal am Tag | nur einmal |
| T-OPS-03 | Export-ZIP | enthält DB-Snapshot + GPX; nur eingeloggt |
| T-OPS-04 | Retention | Lauf-Geometrien > 90 d auf NULL, außer von nicht-`resolved` Meldungen referenziert |
| T-OPS-05 | Restore | bis R10 Backup-Datei als `app.sqlite`; ab R10 über neue Generation mit Abbruch an jedem Schritt (T-GEN) |

---

## 4. Ressourcen-Verbrauchstest (automatisiert)

`tests/Integration/ApiBudgetTest.php` simuliert heute 365 Tage mit `FrozenClock`. Ab R6 gilt der erweiterte Umfang T-LOAD (REAUDIT_TEST_PLAN §4.4):

| Szenario | Erwartung |
|---|---|
| A: 1 Route, 7 Chunks, unveränderte Daten | 52 × 7 = 364 (± 7) Routing-Anfragen im Jahr, nie 0 je Prüfung |
| B: 9 Routen à 8 Chunks | ≤ 50 je Tag, ≤ 150 je sieben Tage, jede Route spätestens nach 8 Tagen geprüft |
| C: wie B mit 5 und 20 % technischen Fehlern, höchster manueller Last, wöchentlichem Setup, 48 h Ausfall | dieselben Grenzen; reguläre Prüfungen kommen weiter voran |
| D: 8 Routen à 15 Chunks | Aufnahme der letzten Route abgelehnt |

In allen Szenarien: nie zwei Anfragen zugleich, Mindestpause ab Ende der letzten Anfrage. Ein Szenario mit zehn Routen ist durch die Vorgabe „weniger als zehn“ entfallen.

---

## 5. Manuelle Prüfungen (Checkliste vor Abnahme)

- [ ] Karte zeigt Attribution sichtbar; keine Kachelanfragen außerhalb des Viewports (DevTools).
- [ ] Stützpunkte ziehen/hinzufügen/löschen funktioniert in Firefox und Chrome (Desktop), Ansicht auf Smartphone lesbar.
- [ ] JOSM-Links laden Objekte in laufendem JOSM; ohne JOSM erscheint der Hinweis.
- [ ] CSP-Verstöße: Konsole leer.
- [ ] Ohne JavaScript: Liste, Aktionen, Formulare nutzbar.
- [ ] KAS-Cronjob mit leerer Ausgabe → keine Mail; bei Fehler → Mail mit `ORM-CRON-FEHLER`.
- [ ] `config/`, `data/`, `src/` per HTTP nicht abrufbar (403/404).

---

## 6. Abnahmeszenarien (End-to-End, Schritt 12)

| ID | Szenario | Akzeptanzkriterium |
|---|---|---|
| E2E-01 | Mallorca-312-GPX hochladen → Setup → Bestätigung | Anfragen = Chunks je Durchgang × Durchgänge + Wiederholungen, wie angezeigt; Dauer wird gemessen, nicht vorgegeben; GPX↔Referenz-Divergenzen sichtbar; Bestätigung setzt Termin in 7 Tagen |
| E2E-02 | Manuelle Prüfung direkt nach Bestätigung | vollständiges Routing, voller Umfang, erwartungsgemäß 0 Abweichungen |
| E2E-03 | Simulierte Abweichung: Provider-URL auf lokalen Mock (Staging-Konfig) mit geänderter Geometrie | Meldung, Mail, RSS-Eintrag, Karte zeigt beide Teile |
| E2E-04 | Akzeptieren, Ignorieren mit Datum, OSM-Fehler, Erneut prüfen auf Meldung | Zustände und Historie korrekt; erneut prüfen respektiert Limits |
| E2E-05 | Abweichung verschwindet im Mock | `resolved` + Mail |
| E2E-06 | Provider nicht erreichbar (falsche URL) | keine Meldung; nach 5 Fehlern Alert-Mail; UI zeigt Circuit offen |
| E2E-07 | 9 Routen angelegt (Kopien mit Versatz, örtlicher Testserver) | über 7 Tage max. 1 Request gleichzeitig, Tages- und Wochenmenge eingehalten |
| E2E-08 | Backup/Restore-Probe | Wiederherstellung nach README in < 15 min |

**Interne Abnahme:** alle P1-Tests und REAUDIT_TEST_PLAN §8 grün, PHPStan Level 6 ohne Fehler, unabhängiges Re-Audit. **Produktionsfreigabe:** zusätzlich E2E-01 bis E2E-08 protokolliert und G1–G5 aus FEASIBILITY §9. Die interne Abnahme hängt nicht von externen Nachweisen ab und ersetzt sie nicht.
