> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# OSM Route Monitor – Umsetzungsplan nach Re-Audit und Architekturreview

Stand: 2026-12-24 · Fassung 2 (Block R0) · Status: **Entwurf, kein Block außer R0 ist freigegeben**
Ersetzt Fassung 1 (SHA-256 `549d88f5…53a8fb74`). Vorgaben: [REAUDIT_ARCHITECTURE.md](REAUDIT_ARCHITECTURE.md) („Arch“) · Tests: [REAUDIT_TEST_PLAN.md](REAUDIT_TEST_PLAN.md)

## 1. Regeln für alle Blöcke

1. Ein Block = ein PR gegen den Integrationszweig `integration/reaudit`. `main` erhält erst den nach R13 abgenommenen Stand. Die Zahl der PRs ist keine Obergrenze: Wird ein Teil größer als etwa 1 000 geänderte Zeilen ohne Tests, wird er geteilt.
2. Kein Block beginnt ohne dokumentierte Freigabe seiner Vorgänger durch die unabhängige Prüfung. Eine Sammelfreigabe gibt es nicht.
3. **Zwischenstände sind entweder voll verträglich oder technisch abgeschaltet.** `App\Release::EXTERNAL_SENDERS` ist ab R2a `false` und wird erst in R9 im selben PR `true`, in dem die gemeinsame Prüfung aus §5 besteht (Arch §10.4).
4. 001–004 bleiben bytegleich. Eine eingespielte Migration wird nie geändert.
5. Zu jedem PR: Tests vor und nach der Änderung, Entfernen der zugehörigen Ausnahmen, Rückweg geprüft, PHPStan 6 ohne neue Ausnahmen.
6. Architektur ändert sich nicht im Umsetzungs-PR. Passt eine Vorgabe nicht, stoppt der Block und ein Doku-PR klärt sie.
7. Kein Block enthält Deployment, echten Cron oder Anfragen an fremde Dienste.

Blocknummern des Reviews bleiben erhalten; Buchstaben kennzeichnen Teile.

## 2. Reihenfolge

```
R0 ─ R1a ─ R1b ─┬─ R2a ─ R2b ─ R3 ─┬──────── R5a ─ R5b ─ R4a ─ R4b ─ R6 ─ R7b ─ R8a ─ R8b ─ R9 ─ R10 ─ R11 ─ R12 ─ R13
                └─ R7a ────────────┘ (Pflichtpunkte vor R5b)
```

| Block | Inhalt | Braucht zusätzlich zum Vorgänger | Warum dort |
|---|---|---|---|
| R1a | CI, Testinventar, Netzsperre | R0 | ohne sie ist kein Nachweis belastbar |
| R1b | Abbruchwerkzeug, Überführung aller Proben | R1a | rote Ausgangslage |
| R2a | Generationen, Zugang, Umschalten, Sicherungskern | R1b | muss **vor** 005 bestehen, weil das Upgrade diesen Weg nutzt |
| R2b | 005, Dubletten, Altläufe, Schutzregeln | R2a | |
| R3 | Lease mit Epoche, `WorkerTx` | R2b | `epoch` aus 005 |
| R7a | Geometriekern, Pflichtpunkte, Wiedererkennung | R1b | rein funktional, darf nebenher laufen |
| R5a | Journal, Mengen, Sendesperre, Zeitbudget | R3 | Reservierung vor jeder Laufsteuerung |
| R5b | Antwortprüfung, Schutzschalter, Proben | R5a, **R7a** | Reihenfolge der Pflichtpunkte |
| R4a | Prüflauf, Veröffentlichung, Ereignisse, Auftragsformat | R5b | C4/C5 brauchen das Journal |
| R4b | Setup, Reihenfolge der Läufe, `blocked` | R4a | |
| R6 | kein Überspringen, Umfang, Konsistenz, Folgetermine, Lastaufnahme | R4b | |
| R7b | Einbau der Geometrie | R6, R7a | |
| R8a | Overpass-Prüfung, Zwischenspeicher, Changesets | R7b | |
| R8b | Lage, Relationen, Zeitfenster | R8a, endgültige Bereiche aus R7b | |
| R9 | Versand, Feed, gemeinsame Senderprüfung | R8b | |
| R10 | Wiederherstellung mit Oberfläche, Rotation | R9 | Mail- und Mengenabgleich muss stehen |
| R11 | Hosting-Prüfung | R10, R5b, R7a | |
| R12 | Oberfläche, Browsertests, Cron-Anzeige | R11 | |
| R13 | Abschluss | alle | keine internen Ausnahmen mehr |

**Abweichung vom Review:** Gleiche Grundreihenfolge. R2, R4, R5 und R8 sind geteilt, und R7a darf parallel zu R2/R3 entstehen, weil es keine Datei mit ihnen teilt. Zusammengeführt wird es vor R5b.

## 3. Verträglichkeit der Zwischenstände

| Übergang | Gefahr | Festlegung |
|---|---|---|
| R2a, vor 005 | alter Code öffnet `data/app.sqlite` direkt | Kernel öffnet nur noch über `GenerationStore`; Altinstallation wird als „legacy“ eingetragen, nichts verschoben |
| R2b → R3 | altes `LockRepository::release` löscht die Zeile `worker` | R2b ändert `release` bereits auf Leeren statt Löschen; R3 legt eine fehlende Zeile in derselben Transaktion mit Epoche 1 an. Beides hat einen Test |
| R2b → R4a | 005 lehnt drei bisherige Schreibpfade ab. Gemessen mit der vorhandenen Testsuite auf einer Kopie: 66 von 451 Tests scheitern | R2b passt im selben PR an: (1) Bestätigen setzt GPX-Prüfsumme und verlangt die Zustimmung bei unbekanntem Stand, (2) Mailauftrag erhält Message-ID und Formatversion 0, (3) Laufergebnis setzt den Umfang über `CoverageProof`. Damit bleiben 19 Testanpassungen, alle in Testdaten oder Erwartungen. Läufe zwischen R2b und R4a tragen `publication='none'`; Leser stellen erst R4a um |
| R3 → R5a | Sender ohne Sendesperre | Sender abgeschaltet |
| R5a → R4a | alter Ablauf ruft neues Netz | `PoliteHttp::send()` ist der einzige Weg; alte Methoden werden im selben PR entfernt, nicht überbrückt |
| R4a → R9 | neue Aufträge, alter Versand | alter Versand entfällt in R4a; Aufträge bleiben `pending` |
| R4a → R6 | alter Leser erwartet `coverage_complete` | R4a stellt alle Leser in demselben PR auf `coverage` um; R6 verfeinert nur die Anzeige |
| R7b | alte Meldungen aus `compare_version` 1 | Wiedererkennung mit Bereich, sonst Schließen mit Grund und ohne Mail |

Lokale Installationen eines Zwischenstands sind möglich, prüfen aber nur mit dem Attrappen-Anbieter.

**Rückweg.** R1a, R1b, R7a: Commit zurücknehmen. Ab R2a: vorige Generation aktivieren **und** Code des Vorgängerblocks. Beides zusammen ist je Block ein Test (T-ROLL). Externe Wirkungen lassen sich nicht zurücknehmen.

## 4. Blöcke

Jeder Block nennt Eintritt, Änderung, Dateien, Schema, Tests, Zusage des Zwischenstands und Freigabe. „Rückweg“ steht in §3.

### R0 – Verbindliche Dokumente

- **Änderung:** Arch, dieser Plan, Testplan, Nachverfolgung; Angleichung von ARCHITECTURE, SPECIFICATION, FEASIBILITY, TEST_PLAN, KNOWN_LIMITATIONS, AGENTS, README, HOSTING_SMOKE, AUDIT_REMEDIATION.
- **Freigabe:** unabhängiges Review. Erst danach wird R1a freigegeben.

### R1a – CI, Inventar, Netzsperre

- **Eintritt:** R0 angenommen.
- **Änderung:** Testinventar und Ausnahmeliste nach Testplan §2; Prüfprogramm mit eigenen Negativtests; Fremdnetz für die Testphase gesperrt, auch für cURL; PHP 8.1–8.4 unter Linux, 8.4 zusätzlich unter Windows für Datei-, Sperr- und Abbruchtests.
- **Dateien:** `.github/workflows/ci.yml`, `tests/inventory.json`, `tests/reaudit-exceptions.json`, `tests/tools/verify_results.php`, `tests/Support/NetworkGuard.php`, `composer.json`, `phpunit.xml`
- **Schema:** keines. **Tests:** T-CI-01 bis 14.
- **Zusage:** Anwendung unverändert.
- **Freigabe:** Prüfer verfälscht Ergebnisse auf mindestens acht Arten; jede wird erkannt. Ausgangslage auf `fa5e895` und `bb9db95` festgehalten.

### R1b – Abbruchwerkzeug und Proben

- **Änderung:** `CrashRunner` mit echter Beendigung und Anhalten; alle Proben (Testplan §6) als Tests mit eigenen Sollwerten. 017, 018, 019 und bereits grüne Teilfälle laufen regulär mit.
- **Dateien:** `tests/Support/CrashRunner.php`, `crash_child.php`, `Metres.php`, `tests/Regression/*`
- **Freigabe:** Stichprobe von acht Fällen: rot am richtigen Commit aus dem genannten Grund. `tools/audit-offline-probes/` bleibt unberührt.

### R2a – Generationen und Sicherungskern

- **Eintritt:** R1b.
- **Änderung:** Arch §2.1–2.6, 2.8, 2.9: Kontrolldatenbank, Zugang aller Einstiege, Aufbau, Prüfung, Umschalten, Aufräumen; `Release::EXTERNAL_SENDERS=false`; einfache Wiederherstellungsseite für fehlende Generation. Noch keine Wiederherstellung hochgeladener Sicherungen.
- **Dateien:** neu `src/Ops/GenerationStore.php`, `GenerationBuilder.php`, `GenerationVerifier.php`, `GateLock.php`, `src/Repository/ControlRepository.php`, `migrations/control/001_control.sql`, `src/Release.php`; geändert `Kernel.php`, `Database.php`, `Migrator.php`, `GpxStorage.php`, `Maintenance.php`, `Exporter.php`, `public/*.php`, `tools/*`
- **Schema:** Kontrolldatenbank (Anhang B); Anwendungsdatenbank unverändert.
- **Tests:** T-GEN-01 bis 24, T-RE-012a–f.
- **Zusage:** Bestehende Daten bleiben an ihrem Ort. Kein Einstieg legt still eine leere Datenbank an.
- **Freigabe:** hartes Ende an jeder Stufe unter Windows und Linux; Prüfer sucht nach Zugriffen auf Datenbank oder GPX am `GenerationStore` vorbei.

### R2b – Migration 005, Altläufe, Schutzregeln

- **Änderung:** Arch §4.7, §5. Upgrade nur auf der Kopie.
- **Dateien:** `migrations/005_integrity.sql`, `src/Db/Upgrade/DeduplicateRunSummaries.php`, `LegacyRunClassifier.php`, `CoverageProof.php`, `Migrator.php`, `LockRepository.php` (nur `release`), `ReferenceRepository.php`, `NotificationRepository.php`, `RunRepository.php`, `SetupController.php` und `templates/routes/setup.php` (Zustimmung)
- **Schema:** 005 (Anhang A).
- **Tests:** T-MIG, T-GUARD, T-LEG-01 bis 11, T-RE-021, 031a, 032a–g.
- **Zusage:** Worker und Sender aus; Altstände lesbar und als solche gekennzeichnet.
- **Freigabe:** Gegenbeispiele des Reviews (Index 93, fehlende Geometrie, `REPLACE`, fremde Zugehörigkeit, referenzierte Abweichung) und eigene Varianten; SHA-256 von 001–004; die vorhandene Testsuite läuft bis auf die im Testplan §7 genannten Anpassungen unverändert grün.

### R3 – Lease mit Epoche

- **Änderung:** Arch §3.2. Jeder Schreibpfad von Setup, Prüfung, Attribution, Zwischenspeicher, Wartung und Versand verlangt `WorkerContext`.
- **Dateien:** `src/Job/Lease.php`, `LeaseToken.php`, `WorkerTx.php`, `WorkerContext.php`, `UserTx.php`, `LeaseLost.php`, `StaleRun.php`, `LockRepository.php`, alle Repositories mit Laufdaten, `ConfigValidator.php`
- **Tests:** T-RE-009a–e, T-LEASE-01 bis 08.
- **Zusage:** nur örtlicher Schutz. Über externe Aufrufe sagt R3 nichts.
- **Freigabe:** Übernahme an mindestens fünf Stellen mit zwei Verbindungen; entkommener Kontext; fehlende Zeile.

### R7a – Geometriekern

- **Eintritt:** R1b. **Änderung:** Arch §6.1–6.5, 6.7 als reine Funktionen, nicht eingebunden.
- **Dateien:** `src/Compare/SequenceAligner.php`, `Alignment.php`, `DeviationInterval.php`, `Ambiguity.php`, `AlignConfig.php`, `ComparisonTooLarge.php`, `src/Planning/WaypointAssigner.php`, `src/Finding/AssignmentSolver.php`
- **Tests:** T-GEOM, T-WP, T-MATCH; Leistung T-PERF getrennt.
- **Freigabe:** mindestens zehn eigene Geometrien in beide Richtungen, eigener Startwert, eigenes Vergleichsverfahren; Grenzfälle knapp unter und über `V`, `K`, Zeilenbreite.

### R5a – Journal, Mengen, Sendesperre

- **Eintritt:** R3. **Änderung:** Arch §3.3, 3.4, 7.1, 7.3.
- **Dateien:** `src/Net/SendSlot.php`, `RequestJournal.php`, `Deferred.php`, `Deadline.php`, `PoliteHttp.php`, `CurlHttpClient.php`; entfallen `UsageLimiter.php`, `src/Repository/UsageRepository.php`
- **Schema:** 006 (Anhang C) nach Übernahme der letzten sieben Tage in die Kontrolldatenbank.
- **Tests:** T-SEND-01 bis 18, T-RE-008a–d, 009f, 019, 020b.
- **Zusage:** kein anderer Sendeweg im Code; echte Sender weiter aus.
- **Freigabe:** Prozess vor dem ersten Byte, während und nach der Antwort anhalten, fortsetzen und beenden; erste Anfrage eines Tages; Limit 0; Uhr vor und zurück.

### R5b – Antwortprüfung, Schutzschalter, Proben

- **Eintritt:** R5a, R7a. **Änderung:** Arch §3.5, 7.6.
- **Dateien:** `BRouterResponseValidator.php`, `BRouterProvider.php`, `BRouterParser.php`, `DataVersionProbe.php`, `HostBreaker.php`
- **Tests:** T-RE-011, T-SEND-19 bis 26.
- **Freigabe:** Grenzwerte ±1; erste Anfrage ohne Referenz; Fähre; halb offene Probe mit hartem Ende.

### R4a – Prüflauf und Veröffentlichung

- **Eintritt:** R5b. **Änderung:** Arch §4.1–4.4 für Prüfungen, §9 Schnappschuss und Auftragsformat. Alle Leser (Seiten, JSON, Karte, Feed, Verlauf, Statistik, Export) sehen nur Veröffentlichtes.
- **Dateien:** `RunTransitions.php`, `RunPublisher.php`, `StepLoop.php`, `CheckFlow.php`, `FindingPlanner.php`, `FindingService.php`, `EventSnapshot.php`, `NotificationRepository.php`, `RouteService.php`, Lese-Repositories; entfällt `RunCompletion.php`
- **Tests:** T-STATE-Z1 bis Z13, T-CRASH-C1 bis C10, T-PUB-01 bis 09, T-RE-002, 003, 020a, 028.
- **Zusage:** Aufträge entstehen vollständig, werden aber nicht versendet.
- **Freigabe:** Dauerfehler in jeder Tabelle der Veröffentlichung; Suche nach zweiter Stelle, die einen Endstatus setzt.

### R4b – Setup und Reihenfolge

- **Änderung:** Arch §4.5, 4.6, Z14–Z16.
- **Dateien:** `SetupFlow.php`, `Scheduler.php`, `JobRunner.php`, `ReferenceService.php`, `SetupController.php`
- **Tests:** T-STATE-Z14 bis Z16, T-CRASH-C13, T-QUEUE-01 bis 10, T-RE-001.
- **Freigabe:** Dauernachschub manueller Prüfungen; Abbruch in jedem Durchgang; gleichzeitiges Bestätigen in zwei Fenstern.

### R6 – Umfang, Konsistenz, Last

- **Änderung:** Arch §5.3 (Anzeige), 7.2–7.5, 7.7. Vollständiger Ausbau des Überspringens: `SkipDecider`, `CheckFlow`, `Scheduler`, `RunRepository`, `ConfigValidator`, `config.example.php`, `templates/routes/show.php`, Controller-Parameter, Tests. Alter Schlüssel `schedule.force_full_check_days` erzeugt eine Warnung, keinen Fehler.
- **Tests:** T-RE-004, 005, 010, 029, 031b, 035, T-LOAD-01 bis 09.
- **Freigabe:** Wahrheitstafel mit je gleich, verschieden, fehlt; Wechsel der Kartendaten zwischen zwei Chunks; neun Routen mit tatsächlichen Chunkzahlen.

### R7b – Einbau der Geometrie

- **Änderung:** Arch §6.4–6.8. Entfallen `SampledLine.php`, `Stretches.php`, `Stretch.php`, `forwardGpxPosition`.
- **Dateien:** `RouteComparator.php`, `DeviationClassifier.php`, `FindingMatcher.php`, `GpxDivergenceDetector.php`, `WaypointPlanner.php`, `SetupFlow.php`, `GpxImport.php`, `DeviationRepository.php`, Wartungsschritt für `reference_reviews`
- **Tests:** T-RE-006, 007, 030, T-SEAM-01 bis 08, T-CMP-*.
- **Freigabe:** Speicher und Zeit im **vollständigen** Slice; alte Meldungen wiedererkannt; jeder geänderte Sollwert aus T-CMP einzeln begründet.

### R8a – Abfrageprüfung und Changesets

- **Änderung:** Arch §8.1, 8.5. **Dateien:** `AdiffValidator.php`, `AdiffParser.php`, `OverpassClient.php`, `OsmApiClient.php`, `ChangesetFetchRepository.php`
- **Tests:** T-RE-018, 025, 034. **Freigabe:** Abschneiden an zehn Stellen; keine Zeile im Zwischenspeicher nach ungültiger Antwort.

### R8b – Lage und Zeitfenster

- **Änderung:** Arch §8.2–8.4. **Dateien:** `SegmentDistance.php`, `RelationGeometry.php`, `CandidateRanker.php`, `AttributionWindow.php`, `AttributionService.php`
- **Tests:** T-RE-014, 015, 016, 033. **Freigabe:** eigene Fälle für Verschwinden, mehrere Via-Wege, Nachbarabweichung, offenen Rand.

### R9 – Versand, Feed, Freischalten der Sender

- **Änderung:** Arch §9. Am Ende `EXTERNAL_SENDERS = true` in eigenem Commit.
- **Dateien:** `Notifier.php`, `MailFunctionMailer.php`, `FeedBuilder.php`, `NotificationRepository.php`, `Release.php`
- **Tests:** T-RE-017, 022, T-CRASH-C11/C12, T-MAIL-01 bis 10, gemeinsame Prüfung §5.
- **Freigabe:** hartes Ende vor und nach `mail()`, mehrfach; Altaufträge; Feed vorher und nachher bytegleich. Freischalten heißt nicht, dass jemand produktiv senden darf (G2).

### R10 – Wiederherstellung mit Oberfläche

- **Änderung:** Arch §2.7, 2.8 vollständig. **Dateien:** `Restorer.php`, `ArchiveReader.php`, `OpsController.php`, Vorlagen
- **Tests:** T-RE-012g–h, T-GEN-25 bis 40. **Freigabe:** ältere Sicherung mit offener, versendeter und unklarer Mail; verlorene Kontrolldatenbank; unvollständige Sicherung.

### R11 – Hosting-Prüfung

- **Änderung:** Arch §10.1. **Dateien:** `public/smoke.php`, `HostingSmoke.php`, `ConfigValidator.php`, `HOSTING_SMOKE.md`
- **Tests:** T-RE-013a–h. **Freigabe:** jede Gruppe schlägt in einem Test fehl; Geheimnis in keiner Ausgabe.

### R12 – Oberfläche

- **Änderung:** Arch §10.2, 10.3. **Dateien:** `public/assets/js/*`, `templates/*`, Controller, `tests/Browser/*`
- **Tests:** T-RE-023, 024, T-UI-01 bis 16. **Freigabe:** Abläufe von Hand mit Attrappe, Desktop und Telefon.

### R13 – Abschluss

- **Änderung:** README, Betriebsdokumente und Grenzen beschreiben den gebauten Stand; Ausnahmeliste und Gruppe werden gelöscht.
- **Tests:** T-RE-026, 027, vollständiger Lauf auf einem Commit.
- **Freigabe:** unabhängiges Re-Audit aller 35 Befunde. **Keine** Produktionsfreigabe; G1–G5 getrennt (Arch §13).

## 5. Gemeinsame Senderprüfung in R9

Vor `EXTERNAL_SENDERS = true` müssen auf demselben Commit bestehen: T-SEND vollständig, T-CRASH-C1 bis C13, T-GEN-01 bis 24, T-LOAD, T-MAIL, dazu ein Ende-zu-Ende-Lauf gegen einen örtlichen Testserver mit zufälligem Anhalten und Beenden, 200 Folgen mit festem Startwert.

## 6. Prüfung nach jedem Block

Der unabhängige Prüfer erhält Commit, Block und Testergebnisse und prüft: gleiche Tests rot davor und grün danach; eigene Varianten; frühere Blöcke; Rückweg; Checkliste aus AGENTS.md. Ergebnis: freigegeben, abgelehnt oder freigegeben mit Auflage, die den nächsten Block sperrt. Nach zwei Ablehnungen wird die Vorgabe überprüft, nicht weiter nachgebessert.

## 7. Aufwand

Schätzung für geänderte und neue Zeilen, ohne Dokumentation. Grundlage sind Umfang der Prototypen und der heutigen Klassen, kein Messwert. Größte Unsicherheit: R4, R7b, R12.

| Block | Anwendung | Tests | Umfang |
|---|---:|---:|---|
| R1a / R1b | 0 | 700 / 1 600 | mittel / groß |
| R2a / R2b | 900 / 800 | 900 / 1 000 | groß / groß |
| R3 | 500 | 400 | mittel |
| R7a | 700 | 800 | groß |
| R5a / R5b | 600 / 500 | 700 / 500 | mittel / mittel |
| R4a / R4b | 1 000 / 600 | 1 100 / 600 | sehr groß / mittel |
| R6 | 600 | 500 | mittel |
| R7b | 700 | 600 | groß |
| R8a / R8b | 400 / 600 | 400 / 600 | mittel / mittel |
| R9 | 500 | 600 | mittel |
| R10 | 600 | 700 | mittel |
| R11 | 400 | 300 | klein |
| R12 | 900 | 900 | groß |
| R13 | 100 | 100 | klein |
| **Summe** | **≈ 10 400** | **≈ 13 000** | 20 PRs einschließlich R0 |

## Anhang A – Entwurf der Migration 005

Ausgeführt gegen leere, 003- und 004-Datenbanken (142 + 42 + 51 + 11 Prüfungen). Dubletten, Altläufe und Umfang (Arch §4.7, §5.1, §5.3) laufen als PHP in derselben Transaktion.

```sql
-- DRAFT (R0, not approved). Runs inside one transaction on a COPY of the database (new generation), with
-- foreign_keys=OFF for the table rebuilds and PRAGMA foreign_key_check before commit. 001-004 stay byte-identical.

CREATE TABLE generation_meta (id TEXT NOT NULL CHECK (length(id) > 0), created_at TEXT NOT NULL, origin TEXT NOT NULL);
CREATE TRIGGER trg_generation_single BEFORE INSERT ON generation_meta WHEN EXISTS (SELECT 1 FROM generation_meta)
BEGIN SELECT RAISE(ABORT, 'generation id already set'); END;

DROP TRIGGER trg_reference_no_delete; DROP TRIGGER trg_route_no_purge;
DROP TRIGGER trg_reference_immutable; DROP TRIGGER trg_reference_immutable_meta;
DROP TRIGGER trg_reference_confirmed_at_no_clear; DROP TRIGGER trg_reference_confirmed_status;

ALTER TABLE locks ADD COLUMN epoch INTEGER NOT NULL DEFAULT 0;
INSERT INTO locks(name, owner, acquired_at, expires_at, epoch) VALUES ('worker', '', '1970-01-01T00:00:00Z', '1970-01-01T00:00:00Z', 1)
  ON CONFLICT(name) DO UPDATE SET owner = '', expires_at = '1970-01-01T00:00:00Z', epoch = 1;

CREATE UNIQUE INDEX uq_waypoint_sets_owner ON waypoint_sets(id, route_id);

-- reference_routes: unknown metadata is NULL, ownership by composite keys, observed data consistency
CREATE TABLE reference_routes_new (
  id INTEGER PRIMARY KEY, route_id INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE, waypoint_set_id INTEGER NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('candidate','confirmed','superseded','discarded')),
  geometry TEXT NOT NULL, length_m REAL NOT NULL CHECK (length_m > 0), chunks TEXT NOT NULL, way_segments TEXT NOT NULL, waypoint_snaps TEXT NOT NULL, gpx_divergence TEXT NOT NULL,
  engine_version TEXT, profile TEXT NOT NULL, profile_hash TEXT, data_timestamp TEXT, created_run_id INTEGER, created_at TEXT NOT NULL,
  confirmed_at TEXT, confirm_note TEXT NOT NULL DEFAULT '', data_fingerprint TEXT,
  data_consistency TEXT NOT NULL DEFAULT 'unknown' CHECK (data_consistency IN ('unknown','contradictory','proven')),
  unknown_state_accepted INTEGER NOT NULL DEFAULT 0 CHECK (unknown_state_accepted IN (0,1)),
  gpx_sha256 TEXT, compare_version INTEGER,
  CHECK (confirmed_at IS NULL OR status IN ('confirmed','superseded')), CHECK (status <> 'confirmed' OR confirmed_at IS NOT NULL),
  FOREIGN KEY (waypoint_set_id, route_id) REFERENCES waypoint_sets(id, route_id), UNIQUE (id, route_id));
INSERT INTO reference_routes_new (id,route_id,waypoint_set_id,status,geometry,length_m,chunks,way_segments,waypoint_snaps,gpx_divergence,engine_version,profile,profile_hash,data_timestamp,created_run_id,created_at,confirmed_at,confirm_note,data_fingerprint)
  SELECT id,route_id,waypoint_set_id,status,geometry,length_m,chunks,way_segments,waypoint_snaps,gpx_divergence,engine_version,profile,profile_hash,data_timestamp,created_run_id,created_at,confirmed_at,confirm_note,data_fingerprint FROM reference_routes;
DROP TABLE reference_routes; ALTER TABLE reference_routes_new RENAME TO reference_routes;
CREATE INDEX idx_ref_route ON reference_routes(route_id, status);
CREATE UNIQUE INDEX uq_ref_confirmed ON reference_routes(route_id) WHERE status = 'confirmed';
CREATE UNIQUE INDEX uq_ref_candidate ON reference_routes(route_id) WHERE status = 'candidate';

-- check_runs: phases, progress, three separate result axes, publication
CREATE TABLE check_runs_new (
  id INTEGER PRIMARY KEY, route_id INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE, reference_id INTEGER, waypoint_set_id INTEGER NOT NULL,
  trigger TEXT NOT NULL CHECK (trigger IN ('scheduled','manual','setup','recheck','followup')),
  status TEXT NOT NULL CHECK (status IN ('queued','probing','routing','comparing','attributing','publishing','completed','skipped_unchanged','failed_technical','cancelled','blocked')),
  outcome TEXT CHECK (outcome IN ('clean','deviations','routing_failure')),
  queued_at TEXT NOT NULL, started_at TEXT, finished_at TEXT, data_timestamp TEXT, engine_version TEXT, profile_hash TEXT,
  chunks_total INTEGER NOT NULL DEFAULT 0, chunks_done INTEGER NOT NULL DEFAULT 0, geometry TEXT, length_m REAL, waypoint_snaps TEXT, error_class TEXT, error_message TEXT, summary TEXT, data_fingerprint TEXT,
  input_version TEXT, compare_version INTEGER,
  coverage TEXT NOT NULL DEFAULT 'unknown' CHECK (coverage IN ('unknown','none','partial','full')), checked_ranges TEXT, checked_m REAL,
  data_consistency TEXT NOT NULL DEFAULT 'unknown' CHECK (data_consistency IN ('unknown','contradictory','proven')),
  publication TEXT NOT NULL DEFAULT 'none' CHECK (publication IN ('none','published','legacy')), published_at TEXT,
  setup_pass INTEGER NOT NULL DEFAULT 0, data_restarts INTEGER NOT NULL DEFAULT 0, route_status_before TEXT,
  progress_seq INTEGER NOT NULL DEFAULT 0, tries_since_progress INTEGER NOT NULL DEFAULT 0 CHECK (tries_since_progress BETWEEN 0 AND 5),
  last_progress_at TEXT, phase_started_at TEXT, wait_started_at TEXT, wait_reason TEXT, next_attempt_at TEXT, turn_at TEXT,
  followup_of INTEGER REFERENCES check_runs(id), followup_no INTEGER NOT NULL DEFAULT 0 CHECK (followup_no BETWEEN 0 AND 2),
  CHECK (publication <> 'published' OR (published_at IS NOT NULL AND coverage <> 'unknown')),
  CHECK (outcome IS NOT 'clean' OR coverage = 'full' OR publication = 'legacy'),
  FOREIGN KEY (waypoint_set_id, route_id) REFERENCES waypoint_sets(id, route_id), FOREIGN KEY (reference_id, route_id) REFERENCES reference_routes(id, route_id), UNIQUE (id, route_id));
INSERT INTO check_runs_new (id,route_id,reference_id,waypoint_set_id,trigger,status,outcome,queued_at,started_at,finished_at,data_timestamp,engine_version,profile_hash,chunks_total,chunks_done,geometry,length_m,waypoint_snaps,error_class,error_message,summary,data_fingerprint,publication,published_at)
  SELECT id,route_id,reference_id,waypoint_set_id,trigger,status,outcome,queued_at,started_at,finished_at,data_timestamp,engine_version,profile_hash,chunks_total,chunks_done,geometry,length_m,waypoint_snaps,error_class,error_message,summary,data_fingerprint,
         CASE WHEN status IN ('completed','skipped_unchanged') AND trigger <> 'setup' THEN 'legacy' ELSE 'none' END, CASE WHEN status IN ('completed','skipped_unchanged') AND trigger <> 'setup' THEN finished_at END FROM check_runs;
DROP TABLE check_runs; ALTER TABLE check_runs_new RENAME TO check_runs;
CREATE INDEX idx_runs_route ON check_runs(route_id, queued_at); CREATE INDEX idx_runs_status ON check_runs(status);
CREATE UNIQUE INDEX uq_runs_active ON check_runs(route_id) WHERE status IN ('queued','probing','routing','comparing','attributing','publishing');

ALTER TABLE check_chunks ADD COLUMN pass INTEGER NOT NULL DEFAULT 0;
ALTER TABLE check_chunks ADD COLUMN ref_from_m REAL;
ALTER TABLE check_chunks ADD COLUMN ref_to_m REAL;
ALTER TABLE check_chunks ADD COLUMN input_hash TEXT;
ALTER TABLE check_chunks ADD COLUMN answered_at TEXT;
CREATE TABLE run_probes (run_id INTEGER NOT NULL REFERENCES check_runs(id) ON DELETE CASCADE, stage TEXT NOT NULL CHECK (stage IN ('start','end')), kind TEXT NOT NULL CHECK (kind IN ('tile','profile')), name TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('pending','done','failed')), value TEXT, attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 2), next_attempt_at TEXT, observed_at TEXT, PRIMARY KEY (run_id, stage, kind, name));

ALTER TABLE deviations ADD COLUMN range_no INTEGER NOT NULL DEFAULT 0;
ALTER TABLE deviations ADD COLUMN cur_from_m REAL;
ALTER TABLE deviations ADD COLUMN cur_to_m REAL;
ALTER TABLE deviations ADD COLUMN added_m REAL;
ALTER TABLE deviations ADD COLUMN missing_m REAL;
ALTER TABLE deviations ADD COLUMN change_type TEXT CHECK (change_type IN ('added','missing','replaced','shifted','elongated'));
ALTER TABLE deviations ADD COLUMN alternatives TEXT;            -- JSON [[ref_from,ref_to,cur_from,cur_to],...] in metres, NULL = unique
ALTER TABLE deviations ADD COLUMN edge_open INTEGER NOT NULL DEFAULT 0;
CREATE TABLE compare_refusals (input_hash TEXT PRIMARY KEY, reason TEXT NOT NULL, created_at TEXT NOT NULL);
CREATE TABLE reference_reviews (reference_id INTEGER NOT NULL REFERENCES reference_routes(id) ON DELETE CASCADE, compare_version INTEGER NOT NULL, reviewed_at TEXT NOT NULL, divergence TEXT NOT NULL, PRIMARY KEY (reference_id, compare_version));

ALTER TABLE attributions ADD COLUMN query_version INTEGER;
ALTER TABLE attributions ADD COLUMN window_basis TEXT NOT NULL DEFAULT 'unknown' CHECK (window_basis IN ('observed','estimated','unknown'));
ALTER TABLE attributions ADD COLUMN completeness TEXT NOT NULL DEFAULT 'unknown' CHECK (completeness IN ('complete','partial','unknown'));
ALTER TABLE attributions ADD COLUMN wait_started_at TEXT;
CREATE TABLE candidate_objects_new (
  id INTEGER PRIMARY KEY, attribution_id INTEGER NOT NULL REFERENCES attributions(id) ON DELETE CASCADE, osm_type TEXT NOT NULL CHECK (osm_type IN ('node','way','relation')), osm_id INTEGER NOT NULL,
  action TEXT NOT NULL CHECK (action IN ('create','modify','delete')), old_version INTEGER, new_version INTEGER, changeset_id INTEGER, osm_user TEXT, changed_at TEXT, tag_diff TEXT NOT NULL, geometry_changed INTEGER NOT NULL,
  old_geometry TEXT, new_geometry TEXT, distance_m REAL, score REAL, reasons TEXT NOT NULL,
  distance_old_m REAL, distance_new_m REAL, disappearance TEXT CHECK (disappearance IN ('deleted','left_area','unknown')), members TEXT,
  CHECK ((distance_m IS NULL) = (score IS NULL)));
INSERT INTO candidate_objects_new (id,attribution_id,osm_type,osm_id,action,old_version,new_version,changeset_id,osm_user,changed_at,tag_diff,geometry_changed,old_geometry,new_geometry,distance_m,score,reasons) SELECT * FROM candidate_objects;
DROP TABLE candidate_objects; ALTER TABLE candidate_objects_new RENAME TO candidate_objects;
CREATE INDEX idx_cand_attr ON candidate_objects(attribution_id, score DESC);
CREATE TABLE changeset_fetches (attribution_id INTEGER NOT NULL REFERENCES attributions(id) ON DELETE CASCADE, changeset_id INTEGER NOT NULL, status TEXT NOT NULL CHECK (status IN ('pending','done','not_found','failed')),
  attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 3), next_attempt_at TEXT, error_class TEXT, updated_at TEXT NOT NULL, PRIMARY KEY (attribution_id, changeset_id));
ALTER TABLE changesets ADD COLUMN expires_at TEXT;               -- NULL only for closed changesets
DELETE FROM http_cache;                                          -- entries written before full validation existed
ALTER TABLE http_cache ADD COLUMN query_version INTEGER NOT NULL DEFAULT 0;

-- events: stable public identity and frozen snapshot
ALTER TABLE finding_events ADD COLUMN uid TEXT;
ALTER TABLE finding_events ADD COLUMN snapshot TEXT;             -- JSON, NULL = event from before snapshots existed
CREATE UNIQUE INDEX uq_event_uid ON finding_events(uid) WHERE uid IS NOT NULL;
UPDATE finding_events SET uid = 'legacy-' || id;

-- outbox
CREATE TABLE notifications_new (
  id INTEGER PRIMARY KEY, run_id INTEGER REFERENCES check_runs(id) ON DELETE CASCADE, kind TEXT NOT NULL CHECK (kind IN ('run_summary','technical_alert')), alert_type TEXT,
  status TEXT NOT NULL CHECK (status IN ('pending','claimed','sent','unclear','failed','suppressed','quarantined')), subject TEXT NOT NULL, body TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, sent_at TEXT, error_message TEXT, data TEXT,
  message_id TEXT NOT NULL UNIQUE, format_version INTEGER NOT NULL, recipient TEXT, dedupe_key TEXT, claim_token TEXT, claim_epoch INTEGER, claimed_at TEXT, next_attempt_at TEXT,
  CHECK ((status = 'claimed') = (claim_token IS NOT NULL)));
INSERT INTO notifications_new (id,run_id,kind,alert_type,status,subject,body,attempts,created_at,sent_at,error_message,data,message_id,format_version)
  SELECT id,run_id,kind,alert_type,status,subject,body,attempts,created_at,sent_at,error_message,data,'legacy-' || id,0 FROM notifications;
DROP TABLE notifications; ALTER TABLE notifications_new RENAME TO notifications;
CREATE UNIQUE INDEX idx_notifications_run_summary_unique ON notifications(run_id) WHERE kind = 'run_summary' AND run_id IS NOT NULL;
CREATE UNIQUE INDEX uq_notifications_dedupe ON notifications(dedupe_key) WHERE dedupe_key IS NOT NULL;
CREATE INDEX idx_notifications_status ON notifications(status, created_at);
CREATE TABLE notification_events (notification_id INTEGER NOT NULL REFERENCES notifications(id) ON DELETE CASCADE, event_id INTEGER NOT NULL REFERENCES finding_events(id) ON DELETE CASCADE, PRIMARY KEY (notification_id, event_id));
CREATE TABLE IF NOT EXISTS notification_duplicates (original_id INTEGER PRIMARY KEY, survivor_id INTEGER NOT NULL, run_id INTEGER NOT NULL REFERENCES check_runs(id) ON DELETE CASCADE, status TEXT NOT NULL, created_at TEXT NOT NULL, row_json TEXT NOT NULL, archived_at TEXT NOT NULL);
CREATE TABLE repair_log (id INTEGER PRIMARY KEY, run_id INTEGER NOT NULL, route_id INTEGER NOT NULL REFERENCES routes(id) ON DELETE CASCADE, class TEXT NOT NULL, reason TEXT NOT NULL, before_json TEXT NOT NULL, at TEXT NOT NULL);

-- frozen data. BEFORE INSERT guards stop REPLACE, which would bypass UPDATE triggers.
CREATE TRIGGER trg_reference_frozen BEFORE UPDATE ON reference_routes WHEN OLD.confirmed_at IS NOT NULL AND NOT (
  NEW.id IS OLD.id AND NEW.route_id IS OLD.route_id AND NEW.waypoint_set_id IS OLD.waypoint_set_id AND NEW.geometry IS OLD.geometry AND NEW.length_m IS OLD.length_m AND NEW.chunks IS OLD.chunks AND NEW.way_segments IS OLD.way_segments
  AND NEW.waypoint_snaps IS OLD.waypoint_snaps AND NEW.gpx_divergence IS OLD.gpx_divergence AND NEW.engine_version IS OLD.engine_version AND NEW.profile IS OLD.profile AND NEW.profile_hash IS OLD.profile_hash AND NEW.data_timestamp IS OLD.data_timestamp
  AND NEW.created_run_id IS OLD.created_run_id AND NEW.created_at IS OLD.created_at AND NEW.confirmed_at IS OLD.confirmed_at AND NEW.confirm_note IS OLD.confirm_note AND NEW.data_fingerprint IS OLD.data_fingerprint
  AND NEW.data_consistency IS OLD.data_consistency AND NEW.unknown_state_accepted IS OLD.unknown_state_accepted AND NEW.gpx_sha256 IS OLD.gpx_sha256 AND NEW.compare_version IS OLD.compare_version
  AND (NEW.status IS OLD.status OR (OLD.status = 'confirmed' AND NEW.status = 'superseded')))
BEGIN SELECT RAISE(ABORT, 'confirmed reference is immutable'); END;
CREATE TRIGGER trg_reference_identity BEFORE UPDATE OF id, route_id ON reference_routes WHEN NEW.id IS NOT OLD.id OR NEW.route_id IS NOT OLD.route_id BEGIN SELECT RAISE(ABORT, 'reference identity is immutable'); END;
CREATE TRIGGER trg_reference_no_replace BEFORE INSERT ON reference_routes WHEN EXISTS (SELECT 1 FROM reference_routes r WHERE r.id = NEW.id) OR (NEW.status = 'confirmed' AND EXISTS (SELECT 1 FROM reference_routes r WHERE r.route_id = NEW.route_id AND r.status = 'confirmed'))
BEGIN SELECT RAISE(ABORT, 'reference rows cannot be replaced'); END;
CREATE TRIGGER trg_reference_born_candidate BEFORE INSERT ON reference_routes WHEN NEW.status <> 'candidate' OR NEW.confirmed_at IS NOT NULL BEGIN SELECT RAISE(ABORT, 'a reference starts as candidate'); END;
CREATE TRIGGER trg_reference_creator BEFORE INSERT ON reference_routes WHEN NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.id = NEW.created_run_id AND c.route_id = NEW.route_id AND c.trigger = 'setup')
BEGIN SELECT RAISE(ABORT, 'reference needs a setup run of the same route'); END;
CREATE TRIGGER trg_reference_confirm BEFORE UPDATE OF confirmed_at, status ON reference_routes WHEN OLD.confirmed_at IS NULL AND (NEW.confirmed_at IS NOT NULL OR NEW.status = 'confirmed') AND NOT (
  OLD.status = 'candidate' AND NEW.status = 'confirmed' AND NEW.confirmed_at IS NOT NULL AND (NEW.data_consistency = 'proven' OR (NEW.data_consistency = 'unknown' AND NEW.unknown_state_accepted = 1))
  AND NEW.data_consistency IS OLD.data_consistency AND NEW.geometry IS OLD.geometry AND NEW.gpx_sha256 IS (SELECT gpx_sha256 FROM routes WHERE id = NEW.route_id))
BEGIN SELECT RAISE(ABORT, 'candidate cannot be confirmed'); END;
CREATE TRIGGER trg_reference_no_delete BEFORE DELETE ON reference_routes WHEN OLD.confirmed_at IS NOT NULL AND EXISTS (SELECT 1 FROM routes WHERE id = OLD.route_id AND deleted_at IS NULL) BEGIN SELECT RAISE(ABORT, 'confirmed reference cannot be deleted'); END;
CREATE TRIGGER trg_route_no_purge BEFORE DELETE ON routes WHEN OLD.deleted_at IS NULL AND EXISTS (SELECT 1 FROM reference_routes WHERE route_id = OLD.id AND confirmed_at IS NOT NULL) BEGIN SELECT RAISE(ABORT, 'confirmed reference cannot be deleted'); END;
CREATE TRIGGER trg_route_no_replace BEFORE INSERT ON routes WHEN EXISTS (SELECT 1 FROM routes WHERE id = NEW.id) BEGIN SELECT RAISE(ABORT, 'route rows cannot be replaced'); END;
CREATE TRIGGER trg_route_identity BEFORE UPDATE OF id ON routes WHEN NEW.id IS NOT OLD.id BEGIN SELECT RAISE(ABORT, 'route identity is immutable'); END;
CREATE TRIGGER trg_waypoint_set_frozen BEFORE UPDATE ON waypoint_sets BEGIN SELECT RAISE(ABORT, 'waypoint set is immutable'); END;
CREATE TRIGGER trg_waypoint_set_no_replace BEFORE INSERT ON waypoint_sets WHEN EXISTS (SELECT 1 FROM waypoint_sets w WHERE w.id = NEW.id OR (w.route_id = NEW.route_id AND w.version = NEW.version)) BEGIN SELECT RAISE(ABORT, 'waypoint sets cannot be replaced'); END;
CREATE TRIGGER trg_waypoint_set_no_delete BEFORE DELETE ON waypoint_sets WHEN EXISTS (SELECT 1 FROM routes WHERE id = OLD.route_id AND deleted_at IS NULL) AND EXISTS (SELECT 1 FROM reference_routes WHERE waypoint_set_id = OLD.id AND confirmed_at IS NOT NULL) BEGIN SELECT RAISE(ABORT, 'waypoint set of a confirmed reference'); END;
CREATE TRIGGER trg_route_gpx_frozen BEFORE UPDATE OF id, gpx_path, gpx_sha256, gpx_geometry, gpx_length_m, is_loop, bbox ON routes WHEN EXISTS (SELECT 1 FROM reference_routes r WHERE r.route_id = OLD.id AND r.confirmed_at IS NOT NULL)
  AND NOT (NEW.id IS OLD.id AND NEW.gpx_path IS OLD.gpx_path AND NEW.gpx_sha256 IS OLD.gpx_sha256 AND NEW.gpx_geometry IS OLD.gpx_geometry AND NEW.gpx_length_m IS OLD.gpx_length_m AND NEW.is_loop IS OLD.is_loop AND NEW.bbox IS OLD.bbox)
BEGIN SELECT RAISE(ABORT, 'route gpx is immutable'); END;
-- ownership that existing tables cannot express as a foreign key
CREATE TRIGGER trg_route_reference_owner BEFORE UPDATE OF current_reference_id ON routes WHEN NEW.current_reference_id IS NOT NULL AND NEW.current_reference_id IS NOT OLD.current_reference_id
  AND NOT EXISTS (SELECT 1 FROM reference_routes r WHERE r.id = NEW.current_reference_id AND r.route_id = NEW.id AND r.status = 'confirmed') BEGIN SELECT RAISE(ABORT, 'current reference must be a confirmed reference of this route'); END;
CREATE TRIGGER trg_finding_owner BEFORE INSERT ON findings WHEN NOT EXISTS (SELECT 1 FROM reference_routes r WHERE r.id = NEW.reference_id AND r.route_id = NEW.route_id)
  OR NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.id = NEW.first_run_id AND c.route_id = NEW.route_id) OR NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.id = NEW.last_seen_run_id AND c.route_id = NEW.route_id)
  OR (NEW.latest_deviation_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM deviations d JOIN check_runs c ON c.id = d.run_id WHERE d.id = NEW.latest_deviation_id AND c.route_id = NEW.route_id)) BEGIN SELECT RAISE(ABORT, 'finding refers to another route'); END;
CREATE TRIGGER trg_finding_owner_upd BEFORE UPDATE OF route_id, reference_id, latest_deviation_id, last_seen_run_id, resolved_run_id ON findings WHEN NEW.route_id IS NOT OLD.route_id OR NEW.reference_id IS NOT OLD.reference_id
  OR (NEW.latest_deviation_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM deviations d JOIN check_runs c ON c.id = d.run_id WHERE d.id = NEW.latest_deviation_id AND c.route_id = NEW.route_id))
  OR NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.id = NEW.last_seen_run_id AND c.route_id = NEW.route_id) OR (NEW.resolved_run_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM check_runs c WHERE c.id = NEW.resolved_run_id AND c.route_id = NEW.route_id)) BEGIN SELECT RAISE(ABORT, 'finding refers to another route'); END;
-- published facts do not change
CREATE TRIGGER trg_event_snapshot_frozen BEFORE UPDATE ON finding_events WHEN OLD.uid IS NOT NULL BEGIN SELECT RAISE(ABORT, 'events are immutable'); END;
CREATE TRIGGER trg_event_no_replace BEFORE INSERT ON finding_events WHEN EXISTS (SELECT 1 FROM finding_events e WHERE e.id = NEW.id OR (NEW.uid IS NOT NULL AND e.uid = NEW.uid)) BEGIN SELECT RAISE(ABORT, 'event exists'); END;
CREATE TRIGGER trg_mail_content_frozen BEFORE UPDATE OF id, run_id, kind, alert_type, subject, body, created_at, data, message_id, format_version, recipient, dedupe_key ON notifications WHEN OLD.format_version > 0
  AND NOT (NEW.id IS OLD.id AND NEW.run_id IS OLD.run_id AND NEW.kind IS OLD.kind AND NEW.alert_type IS OLD.alert_type AND NEW.subject IS OLD.subject AND NEW.body IS OLD.body AND NEW.created_at IS OLD.created_at AND NEW.data IS OLD.data AND NEW.message_id IS OLD.message_id AND NEW.format_version IS OLD.format_version AND NEW.recipient IS OLD.recipient AND NEW.dedupe_key IS OLD.dedupe_key)
BEGIN SELECT RAISE(ABORT, 'mail content is immutable'); END;
CREATE TRIGGER trg_run_published_frozen BEFORE UPDATE OF status, outcome, coverage, publication, published_at, reference_id, route_id ON check_runs WHEN OLD.publication = 'published' AND NOT (NEW.status IS OLD.status AND NEW.outcome IS OLD.outcome AND NEW.coverage IS OLD.coverage AND NEW.publication IS OLD.publication AND NEW.published_at IS OLD.published_at AND NEW.reference_id IS OLD.reference_id AND NEW.route_id IS OLD.route_id)
BEGIN SELECT RAISE(ABORT, 'published run is immutable'); END;
```

## Anhang B – Entwurf der Kontrolldatenbank

Vollständige Fassung. Regeln einzeln geprüft (14 von 14). Die Abbruchversuche liefen mit einer kleineren Fassung ohne `activations`, `login_attempts`, `incidents` und `cron_state`; T-GEN wiederholt sie mit dieser.

```sql
-- DRAFT (R0, not approved). Control database: never exchanged, never restored.
CREATE TABLE schema_migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL);
CREATE TABLE generations (
  id TEXT PRIMARY KEY, path TEXT NOT NULL UNIQUE, origin TEXT NOT NULL CHECK (origin IN ('legacy','fresh','upgrade','restore')),
  status TEXT NOT NULL CHECK (status IN ('building','ready','active','retired','invalid','deleting','deleted')),
  created_at TEXT NOT NULL, base_seq INTEGER NOT NULL, note TEXT NOT NULL DEFAULT '');
CREATE UNIQUE INDEX uq_generation_active ON generations(status) WHERE status = 'active';
CREATE TABLE state (id INTEGER PRIMARY KEY CHECK (id = 1), active TEXT NOT NULL REFERENCES generations(id), previous TEXT REFERENCES generations(id), seq INTEGER NOT NULL DEFAULT 0, drain_until TEXT);
CREATE TABLE activations (seq INTEGER PRIMARY KEY, from_id TEXT, to_id TEXT NOT NULL, at TEXT NOT NULL, mails_sent INTEGER NOT NULL, mails_quarantined INTEGER NOT NULL);
CREATE TABLE external_requests (
  id INTEGER PRIMARY KEY, host TEXT NOT NULL, usage_key TEXT NOT NULL CHECK (usage_key IN ('brouter','brouter_probe','overpass','osm_api','mail')),
  class TEXT NOT NULL CHECK (class IN ('scheduled','followup','manual','setup','smoke','carryover')),
  unit TEXT NOT NULL, attempt INTEGER NOT NULL CHECK (attempt BETWEEN 1 AND 3), generation_id TEXT, epoch INTEGER,
  state TEXT NOT NULL CHECK (state IN ('sending','ok','functional','technical','unknown','cancelled_before_send')),
  reserved_at TEXT NOT NULL, finished_at TEXT, http_status INTEGER, error_class TEXT,
  CHECK ((state = 'sending') = (finished_at IS NULL)), UNIQUE (unit, attempt));
CREATE UNIQUE INDEX uq_request_sending ON external_requests(host) WHERE state = 'sending';
CREATE INDEX idx_request_usage ON external_requests(usage_key, reserved_at);
CREATE TABLE host_state (host TEXT PRIMARY KEY, not_before TEXT, failures INTEGER NOT NULL DEFAULT 0, open_count INTEGER NOT NULL DEFAULT 0, half_open INTEGER NOT NULL DEFAULT 0 CHECK (half_open IN (0,1)), blocked_reason TEXT, last_end TEXT);
CREATE TABLE mail_journal (message_id TEXT NOT NULL, attempt INTEGER NOT NULL, request_id INTEGER NOT NULL REFERENCES external_requests(id), result TEXT NOT NULL CHECK (result IN ('sending','accepted','rejected','unknown')), at TEXT NOT NULL, PRIMARY KEY (message_id, attempt));
CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, ip_hash TEXT NOT NULL, at TEXT NOT NULL);
CREATE TABLE incidents (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, generation_id TEXT, run_id INTEGER, detail TEXT NOT NULL, at TEXT NOT NULL, dedupe_key TEXT NOT NULL UNIQUE, acknowledged_at TEXT);
CREATE TABLE cron_state (id INTEGER PRIMARY KEY CHECK (id = 1), last_call_at TEXT, last_start_at TEXT, last_end_at TEXT, last_result TEXT, last_progress_at TEXT);
```

## Anhang C – Entwurf der Migration 006

```sql
-- DRAFT (R0, not approved). R5: usage and host state live in the control database; last seven days are carried over before this runs.
DROP TABLE api_usage;
DROP TABLE provider_state;
```
