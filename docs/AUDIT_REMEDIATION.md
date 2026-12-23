# Audit-Remediation (Codex 2026-12-23)

Basis-Commit des Audits: `bb9db95fc39abe3357c9a4d5fd5ed14b43473e1f` (`feature/mvp-steps-1-11`).  
Remediation-Branch: `feature/audit-remediation` (noch **nicht** nach `main` mergen).

Statuswerte: `OPEN` | `REPRODUCED` | `FIXED` | `READY_FOR_REVIEW` | `VERIFIED` | `BLOCKED` — `VERIFIED` nur durch unabhängiges Codex-Re-Audit.

| ID | Prio | Kurz | Status | Regressionstests |
|---|---|---|---|---|
| AUDIT-001 | P1 | Setup-Passwechsel / Queue-Blockade | READY_FOR_REVIEW | `AuditRegressionTest::testSetupPassSwitchSurvivesChunkWriteFailure`, T-JOB-05 |
| AUDIT-002 | P1 | Abschluss / Termin / Outbox | READY_FOR_REVIEW | `AuditRegressionTest::testSkippedRunUpdatesSchedule` |
| AUDIT-003 | P1 | Abbruch / veralteter Worker / Findings | READY_FOR_REVIEW | (Cancel-Probe nachziehen) |
| AUDIT-004 | P1 | Ungeprüfte Strecke als „aktuell“ | READY_FOR_REVIEW | `AuditRegressionTest::testPartialCheckDoesNotExposeCurrentRoutingGeometry` |
| AUDIT-005 | P1 | Stale Chunk-Reuse | READY_FOR_REVIEW | T-SETUP-04 (erweitern) |
| AUDIT-006 | P1 | Rundkurs / Editor-Einfügen | OPEN | T-PLAN / UI |
| AUDIT-007 | P1 | Zusatzfahrt unsichtbar | READY_FOR_REVIEW | geo-Probe, T-CMP-08+ |
| AUDIT-008 | P1 | Zeitbudget / Kachelserie | READY_FOR_REVIEW | T-JOB-03, `NetTest` Timeout-Cap |
| AUDIT-009 | P1 | Lease-Verlust | READY_FOR_REVIEW | T-JOB-02, Lease vor Mail-Flush |
| AUDIT-010 | P1 | Skip bei unbekannten Daten | READY_FOR_REVIEW | T-SCHED-05+ (erweitern) |
| AUDIT-011 | P1 | HTTP-200 technische Antworten | OPEN | T-BR-04, T-FIND-13 |
| AUDIT-012 | P1 | Backup-/ZIP-Integrität | READY_FOR_REVIEW | T-OPS-01/03/05 (erweitern) |
| AUDIT-013 | P1 | Smoke-Test Hosting-Nachweis | OPEN | Offline-Negativtests, G1 getrennt |
| AUDIT-014 | P1 | Restriction-Geometrie | OPEN | T-ATTR Restriction-Fixtures |
| AUDIT-015 | P1 | Attribution T1 / no_osm_change | OPEN | T-ATTR-05/08/10 |
| AUDIT-016 | P2 | Räumliche Nähe / Löschung | OPEN | T-ATTR-01–03 |
| AUDIT-017 | P2 | Seen verwirft Ursache | OPEN | T-FIND-02 |
| AUDIT-018 | P2 | adiff Speicher / Ranking | OPEN | T-ATTR-12 |
| AUDIT-019 | P1 | Mindestpause < 5 s | READY_FOR_REVIEW | T-NET-01, `last_request_subsec` |
| AUDIT-020 | P2 | Zähler / Summary | READY_FOR_REVIEW | `AuditRegressionTest::testChunkDoneCountMatchesDatabase` |
| AUDIT-021 | P2 | DB-Bestätigungsschutz | READY_FOR_REVIEW | `migrations/004`, `ReferenceImmutableTest` (erweitern) |
| AUDIT-022 | P2 | Notify / RSS / Historie | OPEN | T-NOTIFY-01/03/06 |
| AUDIT-023 | P2 | Cron-Anzeige vs. Setup | READY_FOR_REVIEW | `Maintenance::recordCronSlice`, Kernel `handleCron` |
| AUDIT-024 | P2 | Karten / UI-Lücken | OPEN | Staging / Schritt 12 |
| AUDIT-025 | P2 | OSM-API Robustheit | OPEN | T-ATTR-08/09 |
| AUDIT-026 | P2 | Testplan-Abdeckung | OPEN | härtere Assertions (laufend) |
| AUDIT-027 | P2 | Doku / README / Token | OPEN | README, ConfigValidator, KNOWN_LIMITATIONS |

## Implementierte Korrekturen (Auszug)

- **`RunCompletion`**: transaktionaler Laufabschluss inkl. `Scheduler::afterRun` und Outbox (`AUDIT-002`).
- **`SetupFlow`**: transaktionaler Passwechsel, Recovery bei fehlenden Chunks, Reuse nur bei passendem Fingerprint/Profil (`AUDIT-001`, `005`).
- **`CheckFlow`**: keine persistierte Geometrie bei Teilprüfung; `latestGeometry` filtert `coverage_complete` (`AUDIT-004`).
- **`PoliteHttp` / `provider_state.last_request_subsec`**: echte Mindestpause, Timeout an Restbudget (`AUDIT-008`, `019`).
- **`Maintenance`**: Backup über Temp-Datei + Integrität; beschädigte bestehende Backups nicht als Erfolg (`AUDIT-012`).
- **`SkipDecider`**: `unknown` Engine / fehlende Daten → kein Skip (`AUDIT-010`).
- **`RouteComparator`**: Längenanomalie + Fortschrittsmatching (`AUDIT-007`).
- **Migration `004_audit_remediation.sql`**: Outbox-Unique-Index, Referenz-Trigger, Subsekunden (`002`, `021`).

## Offline-Proben (Ausgang vs. aktueller Branch)

| Probe | Vorher (audit) | Nachher (lokal) |
|---|---|---|
| fault.php partial GPX | current=345399 Bytes | current=0, partial flags, Outbox nach Cut |
| crash schedule | last_run_id null | last_run_id gesetzt bei Skip |
| geo.php Stichfahrt | `[]` | detour ~994 m |
| cancel.php routing_failure GPX | 14153 Bytes | 0 |
| setupfail pass switch | routing 0 chunks | completed / technisch fail statt Queue-Lock |

Details pro Befund werden bei jedem PR-Block ergänzt.