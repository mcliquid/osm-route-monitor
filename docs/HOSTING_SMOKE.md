# Hosting-Smoke-Test (AUDIT-013 / FEASIBILITY Abschnitt 8)

Dieses Dokument beschreibt die **Vorbereitung** der Hosting-Abnahme auf ALL-INKL ohne SSH/CLI. Die tatsächliche Ausführung auf dem Produktionsserver und die Eintragung in `docs/SMOKE_TEST_RESULT.md` bleiben ein **externes Abnahmekriterium (G1)**.

## Ohne SSH (nur Browser oder KAS-URL-Aufruf)

1. Anwendung deployen (`public/` als Webroot, `config/config.php`, beschreibbares `data/`).
2. Öffentliche Offline-Prüfung aufrufen (gleicher Token wie Cron):

   ```
   https://<subdomain>/smoke.php?t=<cron.token>
   ```

   Antwort: `text/plain` mit `[OK]`/`[FAIL]` pro Zeile. HTTP **200** = alle Offline-Checks grün, **500** = mindestens ein Fehler.

3. Cron-URL wie in der README prüfen (`cron.php?t=…` → **204** ohne Inhalt bei gültigem Token).

4. BRouter/HTTPS nur per CLI auf dem Hoster (KAS-Cron einmalig oder temporärer PHP-CLI-Job), falls verfügbar:

   ```bash
   php tools/smoke_test.php
   ```

   Ohne SSH bleibt dieser Schritt **extern** dokumentiert (siehe unten).

## Mit SSH (Entwickler)

```bash
php tools/smoke_test.php
```

Darf echte Netzwerk-Anfragen ausführen; nicht aus PHPUnit aufrufen.

## Was intern bereits abgedeckt ist

- `tests/Integration/HostingSmokeTest.php` — gleiche Offline-Checks wie `smoke.php` (ohne Token).
- Negativfälle für Konfiguration/Fehlerklassen: PHPUnit (`BRouterTest`, `NetTest`, `OpsTest`).

## Extern offen

| Kriterium | Status |
|---|---|
| ALL-INKL-Lauf von `smoke.php` + optional `network=1` | Externe Abnahme |
| BRouter-Nutzungsrecht / Fair-Use-Klärung | Extern |
| Schritt 12 (Staging-UI-Abnahme) | Extern |