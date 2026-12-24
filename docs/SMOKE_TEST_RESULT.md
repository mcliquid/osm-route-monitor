# Hosting-Smoke-Test (Schritt 0)

Stand: 2026-12-16

## Status

| Umgebung | Status | Hinweis |
|---|---|---|
| Lokal (Entwickler-PC) | siehe unten | Kein Ersatz für G1 (ALL-INKL) |
| ALL-INKL Zielhosting | **ausstehend** | Go-Bedingung G1 |

## Ausführung

**Block 0 (verbindlich):** [HOSTING_CHECK_ALLINKL.md](HOSTING_CHECK_ALLINKL.md) — `hosting_check.php` auf ALL-INKL, danach löschen.

Lokal nur orientierend (ersetzt G1 nicht):

```bash
php tools/smoke_test.php
```

## Protokoll (lokal)

Datum: 2026-12-16 · PHP 8.4.28 (Windows)

| Prüfung | Ergebnis |
|---|---|
| PHP ≥ 8.1, Extensions (pdo_sqlite, curl, openssl, json, mbstring, xml) | OK |
| `data/` beschreibbar, `flock()` | OK |
| BRouter GET/HEAD/Profil | **FAIL** (cURL SSL: fehlende lokale CA — typisch unter Windows; auf Hosting erneut prüfen) |
| Fixture `tests/fixtures/brouter/palma_2pts.geojson` | OK (via `curl.exe`, HTTP 200) |
| `mail()` | übersprungen (kein `ORM_SMOKE_MAIL_TO`) |
| `public/` | ab Schritt 1 vorhanden |

**Fazit lokal:** Kein Ersatz für G1. Netzwerk-Checks auf ALL-INKL wiederholen.

## Protokoll (ALL-INKL)

_Noch nicht ausgeführt. Erfolg hier erst nach dokumentiertem Lauf auf dem Zieltarif eintragen._