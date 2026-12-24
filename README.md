# OSM Route Monitor

Kleines, persönliches PHP-Werkzeug: Es prüft wöchentlich, ob sich das BRouter-Routing entlang hinterlegter Rennradrouten (erster Fall: Mallorca 312, April 2027) durch OpenStreetMap-Änderungen verändert hat, und meldet relevante Abweichungen per E-Mail.

Das Tool hat **keinen Schreibzugriff auf OpenStreetMap** und führt **keine automatische Ursachensuche** (Overpass/OSM-API) mehr durch – nur vorbereitete Links in der Oberfläche.

**Maßgeblich für Umfang und Roadmap:** [docs/SCOPE_RESET.md](docs/SCOPE_RESET.md). Weitere Dokumente: [AGENTS.md](AGENTS.md), [Spezifikation](docs/SPECIFICATION.md).

> Vor regelmäßigen Anfragen an den öffentlichen BRouter Fair Use und eine moderate Cron-Frequenz einhalten (z. B. alle 5 Minuten, ein Lauf pro Aufruf).

**Stand:** Blöcke B–D umgesetzt (Worker, Vergleich, Oberfläche, Release-ZIP). Kurz-Installation für ALL-INKL: **[INSTALL.md](INSTALL.md)**. Paket lokal erzeugen: `php tools/build_release.php` → `release.zip`.

## Installation

### ALL-INKL (Produktion)

Siehe **[INSTALL.md](INSTALL.md)** (FTP, `config/config.php`, KAS-Cron). Kein Composer auf dem Server nötig.

### Entwicklung / Voraussetzungen

- PHP 8.2 oder neuer (mindestens 8.1) mit den Erweiterungen `pdo_sqlite`, `curl`, `mbstring`, `xmlreader` und `zip`
- Webserver mit HTTPS (Apache mit `mod_rewrite` empfohlen; auf ALL-INKL vorhanden)
- Für die lokale Entwicklung zusätzlich [Composer](https://getcomposer.org/) (nur für PHPUnit und PHPStan; zur Laufzeit werden keine Pakete benötigt)

### Verzeichnisse

| Verzeichnis | Inhalt | Webzugriff |
|---|---|---|
| `public/` | **einziger Webroot**: `index.php`, `cron.php`, `smoke.php`, `assets/` | ja |
| `config/` | `config.example.php` (im Repo), `config.php` (nur auf dem Server) | nein |
| `data/` | SQLite-Datenbank, GPX-Dateien, Sicherungen, Logs, Sitzungen | nein |
| `src/`, `templates/`, `migrations/`, `tools/` | Programmcode | nein |

Die Domain bzw. Subdomain muss auf `public/` zeigen. Falls das nicht möglich ist, schützt eine `.htaccess` mit `Require all denied` in allen anderen Verzeichnissen als Notlösung vor direktem Zugriff; sie ersetzt den richtigen Webroot aber nicht.

### Konfiguration anlegen

1. `config/config.example.php` nach `config/config.php` kopieren. Die Datei muss mit `<?php` beginnen und **ohne BOM** als UTF-8 gespeichert werden (Editor-Einstellung „UTF-8 ohne BOM“; `Set-Content -Encoding utf8` unter Windows PowerShell 5 schreibt ein BOM und führt zu einem PHP-Fehler).
2. Es genügt, die Schlüssel einzutragen, die sich vom Standard unterscheiden. Pflichtschlüssel sind:

   | Schlüssel | Bedeutung |
   |---|---|
   | `app.base_url` | öffentliche Adresse ohne Schrägstrich am Ende, z. B. `https://orm.example.de` |
   | `app.contact_url` | Kontakt für den User-Agent externer Anfragen (URL oder `mailto:`) |
   | `auth.password_hash` | Passwort-Hash, siehe unten |
   | `auth.ip_hash_secret` | zufälliger Text, mindestens 16 Zeichen |
   | `cron.token` | 64 Hex-Zeichen, siehe unten |
   | `mail.to`, `mail.from` | Empfänger und Absender (Postfach der eigenen Domain), solange `mail.enabled` gilt |

3. Passwort-Hash lokal erzeugen (nicht auf dem Server) und in `auth.password_hash` eintragen:

   ```
   php tools/hash_password.php
   ```

4. Zufälliges Cron-Token und `auth.ip_hash_secret` erzeugen:

   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```

Minimalbeispiel für `config/config.php`:

```php
<?php

declare(strict_types=1);

return [
    'app' => [
        'base_url' => 'https://orm.example.de',
        'contact_url' => 'mailto:ich@example.de',
    ],
    'auth' => [
        'password_hash' => '$2y$12$…',
        'ip_hash_secret' => '…zufälliger Text…',
    ],
    'cron' => ['token' => '…64 Hex-Zeichen…'],
    'mail' => ['to' => 'ich@example.de', 'from' => 'orm@example.de'],
];
```

Fehlende oder ungültige Werte erkennt die Anwendung beim Start; die Fehlermeldung nennt alle betroffenen Schlüssel (nicht die Werte). Die Meldung steht im Fehlerlog des Servers, im Browser erscheint nur eine allgemeine Fehlerseite. Die Datei `config/config.php` gehört **nie** ins Repository und sollte (wenn möglich) die Rechte `0600` haben.

### Installation auf ALL-INKL

1. Alle Dateien (ohne `tests/`, `docs/`, `vendor/`, `.git/`) per SFTP in ein Verzeichnis außerhalb des bisherigen Webroots hochladen, z. B. `/osm-route-monitor/`.
2. Im KAS eine Subdomain anlegen, Zielverzeichnis `/osm-route-monitor/public/`, PHP-Version 8.2 oder neuer, Let's Encrypt aktivieren.
3. `config/config.php` wie oben anlegen. Das Verzeichnis `data/` muss für PHP beschreibbar sein; die Datenbank und die Unterverzeichnisse legt die Anwendung selbst an.
4. Die Subdomain im Browser öffnen. Der erste Aufruf legt die Datenbank an und führt alle Migrationen aus. Danach mit dem Passwort anmelden.
5. KAS-Cronjob einrichten (**erst nach der Produktionsfreigabe**): URL `https://<subdomain>/cron.php?t=<cron.token>`, alle 10 Minuten, E-Mail-Ausgabe aktivieren (leere Ausgabe erzeugt keine Mail). Ein falscher Token liefert `403` ohne Inhalt.
6. Optional: KAS-Verzeichnisschutz für die gesamte Anwendung. `cron.php` und `feed.php` müssen davon ausgenommen bleiben oder die Zugangsdaten in der Cron-URL enthalten.

Updates: neue Dateien hochladen, dabei `data/` und `config/config.php` **nie** überschreiben. Neue Migrationen laufen beim nächsten Aufruf automatisch; vorher `data/` vollständig kopieren, weil es keinen eingebauten Rückweg gibt.

### Lokale Entwicklung

```
composer install
copy config\config.example.php config\config.php     # Linux/macOS: cp
# config.php ausfüllen; für lokale Tests: 'app' => ['env' => 'dev', 'base_url' => 'http://localhost:8080']
php -S localhost:8080 -t public
```

In der Umgebung `app.env = 'dev'` sind `http://`-Adressen und der Routing-Provider `fake` erlaubt; in `prod` nicht. Das Sitzungs-Cookie ist nur bei einer `https://`-Basisadresse als `Secure` markiert.

Tests und statische Analyse (beides muss grün sein):

```
composer test        # vendor/bin/phpunit
composer stan        # vendor/bin/phpstan analyse (Level 6)
```

Die Tests verwenden kein Netzwerk; ein Test-Bootstrap blockiert HTTP(S)-Streams, cURL wird dadurch nicht gesperrt. Echte Anfragen stellt `tools/smoke_test.php` (CLI). `smoke.php` prüft das Hosting ohne Anfragen nach außen, siehe [docs/HOSTING_SMOKE.md](docs/HOSTING_SMOKE.md).

## Sicherung und Wiederherstellung

Nach dem Scope-Reset liegt **alles** in `data/app.sqlite` (inklusive Original-GPX als BLOB).

- Die tägliche Sicherung in `data/backups/` rotiert Kopien von `app.sqlite`.
- Zusätzlich nach jeder Referenzbestätigung die Datei per SFTP herunterladen.

Wiederherstellung (von Hand):

1. KAS-Cronjob deaktivieren.
2. Aktuelles `data/` als Rückweg kopieren.
3. Gewünschte `app.sqlite` nach `data/app.sqlite` legen; `-journal`/`-wal` der alten Datei entfernen.
4. Anwendung prüfen (Routen, GPX-Download).
5. Cronjob wieder aktivieren.

Hinweis: Zurückgespielte Stände können `mail_pending`-Merkern und API-Zähler aus der Vergangenheit mitbringen.

## Sicherheitshinweise

- Anmeldung: ein Benutzer, Passwort-Hash in der Konfiguration, nach 5 Fehlversuchen pro 15 Minuten und IP wird die Anmeldung gesperrt (IP-Adressen werden nur gehasht gespeichert). Sitzungen laufen nach 8 Stunden Inaktivität ab.
- Alle `POST`-Anfragen erfordern ein CSRF-Token; zustandsändernde `GET`-Anfragen gibt es nicht.
- Die Content-Security-Policy erlaubt nur eigene Skripte und Stile sowie Kacheln von `tile.openstreetmap.org`; es gibt keine CDNs und kein Inline-JavaScript.
- Tokens für `cron.php` und `feed.php` stehen in der URL. Sie tauchen nie im Log auf (`t=***`), sollten aber trotzdem geheim bleiben und bei Verdacht in `config.php` ersetzt werden.
