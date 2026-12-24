# AGENTS.md – Leitfaden für KI-Agenten (Cursor, Codex) und Menschen

Dieses Repository enthält den **OSM Route Monitor**: ein kleines, persönliches PHP-Werkzeug, das wöchentlich prüft, ob sich das BRouter-Routing entlang hinterlegter Rennradrouten (erster Fall: Mallorca 312, April 2027) durch OpenStreetMap-Änderungen verändert hat.

## Verbindliche Dokumente

**Maßgeblich für Umfang und Zielbild:** [docs/SCOPE_RESET.md](docs/SCOPE_RESET.md) (Blöcke 0, A–D). Ältere Planungsdokumente (R0–R13, Re-Audit, Audit-Sanierung) sind historisch und nicht normativ – siehe Banner dort.

Für den **aktuellen Code** (Zwischenstand nach Block A):

1. [docs/SPECIFICATION.md](docs/SPECIFICATION.md) – Verhalten, Konfiguration, Ablauf (wird schrittweise an SCOPE_RESET angeglichen).
2. [README.md](README.md) – Installation, Cron, Sicherung.
3. [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) und [docs/FEASIBILITY.md](docs/FEASIBILITY.md) – Hintergrund, teils veraltet bis Block B–D.

Widersprüche: **SCOPE_RESET** > SPECIFICATION > ARCHITECTURE > FEASIBILITY. Im PR dokumentieren und die normative Doku im selben PR nachziehen.

## Rollen

- **Cursor** implementiert schrittweise nach [docs/SCOPE_RESET.md](docs/SCOPE_RESET.md) (Block 0 Hosting-Prüfung parallel zu Block A; Block B erst nach bestandenem Block 0). Ein Block = ein PR.
- **Codex** reviewt jeden PR unabhängig gegen diese Dokumente und die Checkliste unten.
- Architekturentscheidungen (ADR-Tabelle) werden **nicht** im Implementierungs-PR geändert. Änderungswunsch → eigener PR, der nur Doku ändert und die Begründung enthält.

## Harte Regeln

1. **Kein Schreibzugriff auf OpenStreetMap.** Keine OSM-OAuth, keine Upload-Endpunkte, keine Changeset-Erstellung.
2. **Bestätigte Referenzen sind unveränderlich.** Kein Code-Pfad darf Geometrie/Chunks/Way-Segmente einer Referenz mit `confirmed_at` ändern. Die DB-Trigger bleiben bestehen.
3. **Höflichkeit gegenüber fremden Diensten ist eine Funktion, kein Detail.** Jeder externe Request läuft über `PoliteHttp` (Limits, Pause, Circuit Breaker, User-Agent; ab R5a Buchung vor dem Senden und Sendesperre je Host). Kein `curl_*`, `file_get_contents('http…')` oder `fopen('http…')` außerhalb von `src/Net/HttpClient.php`. Keine Parallelisierung (`curl_multi_*` ist verboten).
4. **Tests machen keine echten Netzwerk-Requests.** Nur die Hosting-Prüfung (`tools/smoke_test.php`, ab R11 `smoke.php`) darf das, und nur nach eigener Freigabe.
5. **Keine Laufzeitabhängigkeiten.** Composer nur `require-dev`. Leaflet 1.9.4 liegt vendored in `public/assets/vendor/leaflet/`. Keine CDNs.
6. **Kein Framework, kein Build-Schritt.** PHP 8.1+ (Ziel 8.2+), Vanilla JS (ES2020, keine Module-Bundler), CSS ohne Präprozessor.
7. **Technische Fehler erzeugen nie Meldungen** (SPECIFICATION §10). Im Zweifel „technisch“.
8. **Keine Secrets im Repo.** `config/config.php`, `data/` sind in `.gitignore`. Beispielwerte nur in `config/config.example.php`.
9. **Keine erfundene Sicherheit.** Unbekannt ist weder gleich noch unauffällig. Prüfungen werden nicht übersprungen, Routingantworten nicht wiederverwendet (ab R6).
10. **Keine Freigabe durch den Ersteller.** Status `VERIFIED` oder `CLOSED` vergibt nur die unabhängige Prüfung. Kein Deployment, kein echter Cron vor der Produktionsentscheidung.
11. **Sprache:** UI-Texte, Mails, Doku auf Deutsch. Code, Bezeichner, Commit-Messages, Code-Kommentare auf Englisch.

## Code-Konventionen

- `declare(strict_types=1);` in jeder PHP-Datei; PSR-12-Stil; Namespace `App\` → `src/`.
- `final` Klassen und `readonly` Properties als Standard; Werte-Objekte statt assoziativer Arrays an Schnittstellen.
- SQL ausschließlich in `src/Repository/*`, immer mit Prepared Statements. Mehrschrittige Änderungen in Transaktionen (`Db::transaction(callable)`).
- Zeit nur über `Clock`, Zufall nur über `Random`, HTTP nur über `HttpClient` – alles per Konstruktor injiziert.
- Geometrien intern als `list<LatLon>`; Speicherung/Transport als Encoded Polyline (Präzision 6).
- Ausgabe in Templates ausschließlich über `e()`. In JS keine `innerHTML`-Zuweisung mit Daten; Leaflet-Popups per DOM-Knoten.
- Zahlen in URLs/Queries locale-unabhängig formatieren (`sprintf('%.6F', …)`).
- Keine stillen `@`-Unterdrückungen außer bei `set_time_limit`.
- Fehler: domänenspezifische Exceptions (`RoutingException`, `InvalidTransition`, `ValidationException`, `LimitReached`).

## Arbeitsablauf je Implementierungsschritt

1. Freigegebenen Block aus dem Umsetzungsplan (sonst Schritt aus SPECIFICATION §15) wählen; nur dessen Umfang umsetzen.
2. Tests dieses Blocks zuerst: rot aus dem fachlichen Grund, danach grün mit unverändertem Test.
3. `vendor/bin/phpunit` und `vendor/bin/phpstan analyse` müssen grün sein.
4. PR-Beschreibung: umgesetzte Spezifikationsabschnitte, Test-IDs, Abweichungen von der Doku (mit Begründung), offene Punkte.

## Review-Checkliste (Codex)

- [ ] Umfang entspricht genau einem freigegebenen Block bzw. einem Schritt aus SPECIFICATION §15.
- [ ] Zwischenstand voll verträglich oder unsichere Funktion technisch abgeschaltet; Rückweg geprüft.
- [ ] Ausnahmen des Blocks entfernt; Testinventar vollständig.
- [ ] Abbruch vor und nach jedem neuen Commit-Punkt geprüft.
- [ ] Schema-Änderungen nur als neue Migration; bestehende Migrationen unverändert.
- [ ] Alle externen Requests über `PoliteHttp`; Limits/Pausen/Backoff greifen; User-Agent gesetzt; kein `curl_multi`.
- [ ] Kein Pfad ändert bestätigte Referenzen; Trigger vorhanden.
- [ ] CSRF auf jedem POST; keine zustandsändernden GET; Auth auf allen Seiten außer Login/Cron/Feed.
- [ ] Ausgabe-Escaping überall; keine Fremddaten in `innerHTML`.
- [ ] GPX-Parser: DOCTYPE-Ablehnung, `LIBXML_NONET`, Limits.
- [ ] Keine Secrets in Logs; Tokens per `hash_equals` geprüft.
- [ ] Technische Fehler ≠ Meldungen (Tests T-FIND-13, T-BR-04).
- [ ] Jeder Job-Schritt idempotent und fortsetzbar (T-JOB-04/05).
- [ ] Testfälle des Schritts vorhanden und aussagekräftig; keine echten Netzwerkzugriffe in Tests.
- [ ] Deutsche UI-Texte, englischer Code.

## Lokale Entwicklung

- PHP 8.2+ mit `pdo_sqlite`, `curl`, `mbstring`, `xmlreader`, `zip`.
- `composer install` (nur Dev-Tools), `php -S localhost:8080 -t public` für die UI.
- Während der Sanierung nur mit Testdaten arbeiten; Zwischenstände sind nicht für echte Daten gedacht.
- `config/config.php` aus dem Beispiel anlegen; für lokale Tests `routing.provider = 'fake'` (FakeRoutingProvider mit Szenario-Datei) verwenden.
- Cron lokal: `curl "http://localhost:8080/cron.php?t=<token>"`.

## Was nicht gebaut wird (MVP)

Mehrbenutzer, OSM-Login, eigene Routing-Engine, ORS-Provider (nur Interface vorbereitet), MariaDB-Unterstützung, SMTP-Client, Push-Benachrichtigungen, Grid-/Flächenüberwachung wie RouteQA2.
