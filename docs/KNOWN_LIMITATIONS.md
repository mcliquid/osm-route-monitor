# Bekannte Grenzen (MVP)

- **Ein Benutzer**, keine OSM-Schreibzugriffe, kein Multi-Tenant.
- **BRouter** als einziger Produktions-Router; ORS nur vorbereitet.
- **Attribution** hängt von Overpass/OSM-API-Verfügbarkeit und Tageslimits ab; T1-Fenster ohne vollständige Datenversion kann `no_osm_change` oder `unknown` liefern.
- **Teilprüfungen** veröffentlichen keine vollständige „aktuelle“ Geometrie; die Karte zeigt die letzte vollständige Prüfung.
- **E-Mail** über `mail()` des Hosters; kein eingebauter SMTP-Client.
- **Hosting-Sign-off (G1)** erfordert einen manuellen Lauf von `smoke.php` bzw. `tools/smoke_test.php` auf ALL-INKL — siehe [HOSTING_SMOKE.md](HOSTING_SMOKE.md).