# Architekturprüfung vor Implementierung

Stand: 2026-12-16 · Ergebnis der Cursor-Vorprüfung vor Schritt 0

Die folgenden Punkte wurden gegen FEASIBILITY, ARCHITECTURE, SPECIFICATION und TEST_PLAN geprüft. Korrekturen sind in den verlinkten Abschnitten nachgezogen (gleiches Datum).

---

## 1. HTTP-Cron (20 s) vs. längere Request-Timeouts

**Befund:** SPECIFICATION §9 definiert bereits ein konsistentes Modell: Slice-Budget (`cron.time_budget_s`), Budgetprüfung vor externen Requests (`budget_left ≥ 12 s` für BRouter), HTTP-Timeout `min(brouter.timeout_s, budget_left + 30 s)`, Abbruch ohne Slice-Überschreitung, Fortsetzung über DB-Zustand.

**Korrektur:** ARCHITECTURE §8 ergänzt: `cron.php` nutzt `@set_time_limit(cron.time_budget_s + 10)` nur als Annäherung; maßgeblich ist das injizierte `deadline` in `JobRunner::runSlice`. Wartung (Backup) startet nur bei `budget_left > 10 s`.

**Offen (Hosting):** Tatsächliches KAS-Cron-Timeout und `max_execution_time` → Smoke-Test §8 Punkt 6.

---

## 2. BRouter-Engine-Version ohne Routing-Request

**Befund:** Widerspruch zwischen FEASIBILITY §4.4 / ADR-09 („Engine-Version“ beim Skip) und SPECIFICATION §8.3 (Skip nur Datenstand + Profil-Hash). Die Engine-Version steht nicht in HEAD/Profil-Responses.

**Korrektur (SPECIFICATION §8.3):** Beim Skip wird zusätzlich verlangt: `engine_version` der Vergleichsbasis (letzter `completed`-Lauf oder Referenz) ist gesetzt und **gleich** dem in der Referenz gespeicherten Wert. Weicht der letzte erfolgreiche Lauf in `check_runs.engine_version` von der Referenz ab → kein Skip (volles Routing). Server-seitige Engine-Updates ohne `.rd5`-Änderung werden spätestens durch `schedule.force_full_check_days` erkannt.

Kein Routing-Request nur zum Auslesen von `creator`; nach dem ersten Chunk eines Laufs wird `check_runs.engine_version` aktualisiert (bestehendes §10.3).

---

## 3. Zuverlässigkeit des `.rd5`-Zeitstempels

**Befund:** `Last-Modified` kann fehlen, Kacheln können teilweise ausfallen, Fingerprint ist nur so stark wie die schwächste Kachel.

**Korrektur (SPECIFICATION §8.3 + BRouterProvider):**

- `dataVersion()` liefert `null`, wenn eine benötigte Kachel nicht per HEAD abrufbar ist, kein `Last-Modified` hat oder die Antwort nicht interpretierbar ist.
- `null` → **niemals** `skipped_unchanged` (keine fälschliche Entwarnung).
- Transiente HEAD-Fehler: Retry wie andere Probe-Requests; nach `net.max_attempts` → Lauf bleibt in `probing` oder wechselt zu vollem Routing (Fingerprint als „unbekannt“), nicht zu Skip.

---

## 4. Chunkplanung (50 km und 15 Stützpunkte)

**Befund:** FEASIBILITY nennt vereinfacht `⌈312/50⌉ = 7`; verbindlich ist `ChunkPlanner` (SPECIFICATION §5.4). Bei 64 Stützpunkten und 312 km ergeben sich ebenfalls 7 Chunks (TEST_PLAN T-PLAN-07).

**Korrektur:** FEASIBILITY §3.2/3.3: Hinweis, dass wöchentliche Request-Zahlen aus **`chunks` der Referenz** bzw. `ChunkPlanner` stammen, nicht aus reiner Längendivision. `check_runs.chunks_total` ist die maßgebliche Zahl für Verbrauchsmessung (`ApiBudgetTest`).

---

## 5. Overpass-`adiff` (Löschungen, Geometrien, Restrictions)

**Befund:** SPECIFICATION §11.3/11.4 und TEST_PLAN T-ATTR-* decken Parser-Anforderungen ab.

**Implementierungshinweis:** Fixtures müssen `delete`, `modify` mit `old`/`new`, `visible="false"` und `relation[type=restriction]` abdecken; Streaming-Parser Pflicht (T-ATTR-12).

Keine Spezifikationsänderung nötig.

---

## 6. Abweichungserkennung (Serpentinen, Selbstkreuzung, Rundkurs, Hin-und-zurück)

**Befund:** Legweiser Vergleich (§6.2) + fortschrittstreue Zuordnung (§6.4) adressiert die Risiken; TEST_PLAN T-CMP-08–12 sind Abnahmekriterien.

Keine Spezifikationsänderung nötig.

---

## 7. Konsistenz Schema / Zustände / Tests / API-Budget

**Befund:**

- `routes.current_reference_id` referenziert `reference_routes` vor Tabellenerstellung: in SQLite mit `foreign_keys=ON` zulässig, sobald beide Tabellen existieren.
- `deviations.finding_id` vor `findings`: ebenfalls gültig.
- Skip-Logik und Engine-Version: siehe Punkt 2 (§8.3 angepasst).

**Korrektur TEST_PLAN:** T-SCHED-05 um Engine-Version-Gleichheit erweitert (siehe TEST_PLAN).

---

## 8. Wiederaufnahme nach abgebrochenen PHP-Prozessen

**Befund:** Lease-Ablauf (90 s), `attempts` vor Request committen (§9), Chunk `pending`, idempotente Schritte, `uq_runs_active` — konsistent.

**Klarstellung §9:** Wenn PHP den Request während cURL abbricht und weder Erfolg noch Fehlerhandler lief, bleibt Chunk `pending` mit erhöhtem `attempts` (nur wenn `attempts` vor Request committet wurde).

---

## 9. ALL-INKL-Annahmen vs. Realität

**Befund:** FEASIBILITY §5 listet Unsicherheiten (Cron-Timeout, PDO_SQLITE, `.user.ini`).

**Maßnahme:** Schritt 0 `tools/smoke_test.php`; Ergebnis nur nach Ausführung auf echtem Hosting in `docs/SMOKE_TEST_RESULT.md` als bestanden markieren.

---

## Zusammenfassung der geänderten Dokumente

| Dokument | Änderung |
|---|---|
| SPECIFICATION.md | §8.3 Skip-Bedingungen und Datenstands-`null` |
| FEASIBILITY.md | §3.2 Hinweis ChunkPlanner |
| ARCHITECTURE.md | §8 Cron-Deadline vs. `set_time_limit` |
| TEST_PLAN.md | T-SCHED-05, T-SCHED-07 Präzisierung |