# Installation auf ALL-INKL (FTP, ohne SSH)

Kurzanleitung für das ZIP-Paket `release.zip`. Ausführliche Hintergründe stehen in [README.md](README.md).

## 1. Paket hochladen

1. ZIP lokal mit `php tools/build_release.php` erzeugen (oder fertiges `release.zip` aus dem Release verwenden).
2. Per FTP ins **Webroot der Subdomain** entpacken (Inhalt des ZIP, nicht den Ordner „osm-route-monitor“ als einzelne Ebene).
3. **Document Root** der Subdomain auf den Ordner `public/` zeigen lassen (KAS / Domainverwaltung).  
   Falls das nicht geht: alles hochladen und zusätzlich prüfen, dass `data/`, `config/`, `src/` per `.htaccess` nicht öffentlich erreichbar sind.

## 2. Konfiguration

1. `config/config.example.php` nach `config/config.php` kopieren.
2. Datei als **UTF-8 ohne BOM** speichern (unter Windows PowerShell 5 kein `Set-Content -Encoding utf8` für PHP-Dateien).
3. Pflichtwerte eintragen:
   - `app.base_url` – z. B. `https://orm.example.de`
   - `app.contact_url` – Kontakt für den User-Agent (URL oder `mailto:`)
   - `auth.password_hash` – lokal erzeugen: `php tools/hash_password.php` (vor dem Upload ausführen oder Hash manuell setzen)
   - `auth.ip_hash_secret` – mindestens 16 zufällige Zeichen
   - `cron.token` – 64 Hex-Zeichen, z. B. `php -r "echo bin2hex(random_bytes(32));"`
   - `mail.to`, `mail.from` – Postfach der Domain
4. Optional: `routing.base_url` und Profil nur ändern, wenn nicht der öffentliche BRouter genutzt wird.

Beim **ersten Aufruf** legt die Anwendung die SQLite-Datenbank unter `data/` an und führt Migrationen aus.

## 3. KAS-Cron

1. Im KAS einen Cronjob anlegen (z. B. alle **5 Minuten**).
2. URL aufrufen (GET):

   ```
   https://orm.example.de/cron.php?t=IHR_64_ZEICHEN_TOKEN
   ```

3. Token muss exakt mit `cron.token` in `config/config.php` übereinstimmen.

Unter **Routen** in der Oberfläche erscheint der Zeitpunkt des letzten Cron-Laufs; wird er älter als eine Stunde, erscheint ein Hinweis.

## 4. Erste Schritte in der Oberfläche

1. Einloggen mit dem beim Hash-Setup gewählten Passwort.
2. GPX hochladen, Referenz einrichten und bestätigen.
3. Optional sofort **manuelle Prüfung** starten; danach wöchentliche Läufe über den Cron.

## 5. Optional: Hosting-Prüfung

Vor dem Dauerbetrieb kann `hosting_check.php` im Paketroot (nicht über die Web-UI) einmal per CLI oder temporär geschützt aufgerufen werden – siehe README.