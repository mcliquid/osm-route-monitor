> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# Audit-Remediation (Codex 2026-12-23)

> **Historisches Dokument, nicht normativ.** Es hält fest, was der erste Korrekturbranch bis `fa5e895` über sich selbst aussagte. Das anschließende unabhängige Re-Audit hat die meisten Punkte **nicht** bestätigt und acht weitere gefunden (AUDIT-028 bis 035). Der aktuelle Stand steht in [ARCHITECTURE_REVIEW_REMEDIATION.md](ARCHITECTURE_REVIEW_REMEDIATION.md); der weitere Weg im [Umsetzungsplan](REAUDIT_IMPLEMENTATION_PLAN.md). Der Text unten ist unverändert.

Basis-Commit des Audits: `bb9db95fc39abe3357c9a4d5fd5ed14b43473e1f`.  
Ziel-Base für den Remediation-PR: **`origin/main`** (nach Merge PR #2).  
Branch: `feature/audit-remediation` — **nicht** nach `main` mergen vor Codex-Re-Audit.

Status: `OPEN` | `READY_FOR_REVIEW` | `VERIFIED` | `BLOCKED` — `VERIFIED` nur durch unabhängiges Codex-Re-Audit.

## Statusmatrix (27 Befunde)

| ID | Prio | Kurz | Status | Regression / Nachweis |
|---|---|---|---|---|
| AUDIT-001 | P1 | Setup-Passwechsel | READY_FOR_REVIEW | `AuditRegressionTest::testSetupPassSwitchSurvivesChunkWriteFailure`, T-JOB-05 |
| AUDIT-002 | P1 | Laufabschluss / Schedule / Outbox | READY_FOR_REVIEW | `AuditRegressionTest::testSkippedRunUpdatesSchedule` |
| AUDIT-003 | P1 | Abbruch / Worker / Findings | READY_FOR_REVIEW | `AuditRegressionTest::testRoutingFailureDoesNotPublishCurrentRoutingGeometry`, `RouteManagementTest` (cancel) |
| AUDIT-004 | P1 | Teilprüfung vs. „aktuell“ | READY_FOR_REVIEW | `AuditRegressionTest::testPartialCheckDoesNotExposeCurrentRoutingGeometry` |
| AUDIT-005 | P1 | Stale Chunk-Reuse | READY_FOR_REVIEW | T-SETUP-04, `SetupFlow` Fingerprint/Profil |
| AUDIT-006 | P1 | Rundkurs / Editor | READY_FOR_REVIEW | `AuditRegressionTest::testClosedLoopManualWaypoints`, `route-editor.js` |
| AUDIT-007 | P1 | Zusatzfahrt | READY_FOR_REVIEW | `RouteComparatorTest`, geo-Probe |
| AUDIT-008 | P1 | Zeitbudget / Kacheln | READY_FOR_REVIEW | T-JOB-03, `NetTest` Timeout-Cap |
| AUDIT-009 | P1 | Lease-Verlust | READY_FOR_REVIEW | T-JOB-02, Lease vor Mail-Flush |
| AUDIT-010 | P1 | Skip bei unknown Daten | READY_FOR_REVIEW | T-SCHED-05+, `SkipDecider` |
| AUDIT-011 | P1 | HTTP-200 technische Antworten | READY_FOR_REVIEW | `BRouterTest`, `NetTest::testHttp200WithoutConfirmDoesNotClearBrouterBackoff` |
| AUDIT-012 | P1 | Backup-/ZIP-Integrität | READY_FOR_REVIEW | T-OPS-01/03/05, fault-Probe Backup |
| AUDIT-013 | P1 | Hosting-Smoke | READY_FOR_REVIEW | `HostingSmokeTest`, `public/smoke.php`, [HOSTING_SMOKE.md](HOSTING_SMOKE.md) — **G1-Lauf extern BLOCKED** |
| AUDIT-014 | P1 | Restriction-Geometrie | READY_FOR_REVIEW | `AdiffParserTest` restriction, `CandidateRanker` |
| AUDIT-015 | P1 | Attribution T1 / no_osm_change | READY_FOR_REVIEW | `AttributionTest` T-ATTR-05/08/10, `AttributionService` |
| AUDIT-016 | P2 | Nähe / Löschung | READY_FOR_REVIEW | `CandidateRankerTest` T-ATTR-01–03 |
| AUDIT-017 | P2 | Seen vs. Ursache | READY_FOR_REVIEW | `FindingTest::testSameDeviationNextRunOnlySees`, `AuditRegressionTest::testTouchSeenPreservesLatestDeviation` |
| AUDIT-018 | P2 | adiff Speicher | READY_FOR_REVIEW | `AdiffParserTest::testLargeAdiffStreamsWithBoundedMemory`, `CandidateRanker::rank(iterable)` |
| AUDIT-019 | P1 | Mindestpause | READY_FOR_REVIEW | T-NET-01, Migration `004` |
| AUDIT-020 | P2 | Zähler / Summary | READY_FOR_REVIEW | `AuditRegressionTest::testChunkDoneCountMatchesDatabase` |
| AUDIT-021 | P2 | Referenz unveränderlich | READY_FOR_REVIEW | `ReferenceImmutableTest`, Migration `004` |
| AUDIT-022 | P2 | Notify / RSS | READY_FOR_REVIEW | `NotifyTest` T-NOTIFY-01–07 |
| AUDIT-023 | P2 | Cron-Anzeige | READY_FOR_REVIEW | `Maintenance::recordCronSlice`, Kernel `handleCron` |
| AUDIT-024 | P2 | Karten / UI | READY_FOR_REVIEW | `TestApp` ui-Probe manuell, API-Map-Endpoints, Staging Schritt 12 **extern** |
| AUDIT-025 | P2 | OSM-API Robustheit | READY_FOR_REVIEW | `DataVersionProbe`, `AttributionTest` T-ATTR-08/09 |
| AUDIT-026 | P2 | Testplan-Abdeckung | READY_FOR_REVIEW | erweiterte Assertions, `AuditRegressionTest` |
| AUDIT-027 | P2 | Doku / README | READY_FOR_REVIEW | README, [KNOWN_LIMITATIONS.md](KNOWN_LIMITATIONS.md) |

## Externe Abnahmekriterien (bewusst BLOCKED)

| Kriterium | Grund |
|---|---|
| ALL-INKL `smoke.php` / `tools/smoke_test.php` protokolliert | Kein Produktivzugang — siehe [HOSTING_SMOKE.md](HOSTING_SMOKE.md) |
| BRouter Fair-Use / Nutzungsrecht | Organisatorisch |
| SPEC Schritt 12 Staging-UI | Manuelle Browser-Abnahme |
| Codex-Re-Audit `VERIFIED` | Ausstehend |

## Offline-Proben (11) — Ergebnis nach Remediation (lokal)

| Probe | Kurz | Erwartung erfüllt |
|---|---|---|
| geo.php | Vergleich / Rundkurs / Speicher | Ja — Loop `[0, ~5000, ~10000]` |
| fault.php | Teilprüfung / Outbox / Backup | Ja — `current=0` bei partial; Outbox nach Cut |
| cancel.php | Pause / Rebase / routing_failure | Ja — routing_failure `current` 0 Bytes |
| setupfail.php | Passwechsel / unknown engine | Ja — completed, nicht queue-locked |
| crash.php | Schedule nach Skip | Ja (siehe `testSkippedRunUpdatesSchedule`) |
| stale.php | Restriction / Skip / Invalid 200 | Ja |
| budget.php | Pause / Zeitbudget | Ja |
| memory.php | Attribution-Speicher | Ja — unter Schwellen |
| probe.php | Transaktionsgrenzen | Ja — Completed trotz Trigger |
| timeprobe.php | Subsekunden-Pause | Ja — T-NET-01 |
| ui.php | UI-Flow | Manuell / `TestApp` Integration |

Detailskripte: `tools/audit-offline-probes/`; Zuordnung PHPUnit: `tests/tools/codex-audit-probes/README.md`.

## Wichtige Codeänderungen (Kurz)

- **Job / Netz / Backup:** `RunCompletion`, `PoliteHttp` + `confirmSuccess`, `Maintenance`, Migration `004`.
- **Attribution:** `CandidateRanker`, `AdiffParser` (Relation, streaming), `AttributionService` (T1, Cache).
- **Setup / UI:** `SetupFlow::saveWaypoints` (Rundkurs), `route-editor.js` (Teilstrecke).
- **Hosting:** `public/smoke.php`, `App\Ops\HostingSmoke`.