# Hosting-Smoke-Test (Schritt 0)

Stand: 2026-12-16

## Status

| Umgebung | Status | Hinweis |
|---|---|---|
| Lokal (Entwickler-PC) | siehe unten | Kein Ersatz für G1 (ALL-INKL) |
| ALL-INKL Zielhosting | **ausstehend** | Go-Bedingung G1 |

## Ausführung

```bash
php tools/smoke_test.php
```

Auf dem Hosting: temporäre Kopie nur mit Freigabe nach `public/` (siehe ARCHITECTURE §11), danach löschen.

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