# Bekannte Einschränkungen (MVP-Stand)

Stand: 2026-12-16

## Hosting und Betrieb

| Thema | Status |
|---|---|
| ALL-INKL Smoke-Test (G1) | **ausstehend** — siehe `docs/SMOKE_TEST_RESULT.md` |
| Cron-Timeout / `max_execution_time` auf Hoster | ungemessen |
| Produktiver Cronjob | **nicht** automatisch aktiviert (manuell im KAS) |
| BRouter-Automatisierung brouter.de (G2) | Betreiber-Rückfrage vor Aktivierung **ausstehend** |

## Abweichungen von der Architekturdoku

- **Migration 002:** Trigger für endgültiges Löschen (`trg_route_no_purge`) — `001_init.sql` unverändert; Details in `migrations/002_fix_purge_triggers.sql` und ARCHITECTURE §5.
- **GPX-Divergenz im Setup:** vereinfachter Abstandsvergleich in Planning; voller Algorithmus in `RouteComparator` (Schritt 7).
- **Way-Segmente:** Längen aus Haversine der Geometrie statt roher BRouter-`Distance`-Werte (Kommentar im Code).

## Schritt 12 (E2E)

- Mallorca-312-GPX nicht im Repo (Lizenz/Nutzung).
- E2E gegen echten BRouter erst nach G2, mit Nutzer-GPX auf Staging/Produktion.

## Review

- Unabhängiges Codex-Review ist **Freigabe vor Deployment** (Auftraggeber).