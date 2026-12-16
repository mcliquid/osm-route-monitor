# OSM Route Monitor – Machbarkeitsaudit

Stand: 2026-12-16 · Status: verbindlich für die Implementierung (MVP)
Verwandte Dokumente: [SPECIFICATION.md](SPECIFICATION.md) · [ARCHITECTURE.md](ARCHITECTURE.md) · [TEST_PLAN.md](TEST_PLAN.md) · [../AGENTS.md](../AGENTS.md)

---

## 0. Kurzfassung

| Frage | Ergebnis |
|---|---|
| Technisch machbar auf ALL-INKL Shared Hosting mit PHP 8 + SQLite + HTTP-Cron? | **Ja**, mit zeitlich gestückelter, fortsetzbarer Abarbeitung („Work Slices“) je Cron-Aufruf. |
| BRouter als Routing-Engine sinnvoll? | **Ja.** Ein Request kann beliebig viele Stützpunkte enthalten, das Profil `fastbike` ist ein Rennradprofil, die GeoJSON-Antwort enthält Way-Tags pro Abschnitt. |
| Ist automatisierte Nutzung des öffentlichen brouter.de **erlaubt**? | **Nicht ausdrücklich geregelt.** Es gibt weder eine Nutzungsrichtlinie noch ein Verbot. Der Server ist community-finanziert (FOSSGIS). → Nutzung nur in sehr geringem Umfang, identifizierbar, sequentiell, **nach vorheriger Rückfrage beim Betreiber** (siehe §2.3). |
| API-Verbrauch | Mallorca 312: ca. **7 BRouter-Requests pro Woche** (0, wenn sich die Routingdaten nicht geändert haben). 10 lange Routen: **≤ 70 Requests pro Woche**. Overpass/OSM-API nur bei Abweichungen. |
| Größte Risiken | (1) fehlende ausdrückliche Erlaubnis für brouter.de, (2) unbekanntes HTTP-Timeout der ALL-INKL-Cronjobs und `max_execution_time`, (3) False Positives durch Snapping und Profiländerungen, (4) Unschärfe der Changeset-Zuordnung. |
| Empfehlung | **GO mit Bedingungen** (siehe §9). |

---

## 1. Ausgangslage und Vorbild RouteQA2

RouteQA2 (https://osm.zz.de/routeqa2/) überwacht flächendeckend das Straßennetz: Es lädt regelmäßig einen frischen OSM-Extrakt in eine **eigene OSRM-Instanz**, berechnet Routen zwischen allen Knotenpaaren eines „Clusters“ und vergleicht sie mit dem vorherigen Lauf – alle 30 Minuten. Meldungen enthalten die Changesets, die „in der Zeit nahe dem geänderten Teil der Route“ gemacht wurden, mit Links zu OSMCha; dazu gibt es RSS/Atom-Feeds (https://osm.zz.de/routeqa2/n.rss) und eine Grid-Ansicht (https://osm.zz.de/routeqa2/grid). Neuere Versionen erzeugen eigene Augmented Diffs beim Aktualisieren der PBF-Datei.

**Abgrenzung dieses Projekts:**

| RouteQA2 | OSM Route Monitor |
|---|---|
| Eigene Routing-Engine (OSRM) + eigener Datenimport | **Keine** eigene Engine; externer BRouter-Dienst |
| Flächige Cluster, Paare aller Knoten | < 10 individuelle GPX-Routen |
| Prüfung alle 30 min | Prüfung alle 7 Tage pro Route |
| Vergleich mit dem Vorlauf | Vergleich mit einer **bestätigten Referenzroute** |
| Eigene Augmented Diffs | Overpass-`adiff` nur bei festgestellter Abweichung |

Konsequenz: Das Projekt ist um Größenordnungen kleiner und muss vor allem **höflich gegenüber fremder Infrastruktur** sein.

---

## 2. Routing-Engine

### 2.1 BRouter – technische Fakten (verifiziert)

Quelle für die API: Javadoc in `ServerHandler.java` (https://github.com/abrensch/brouter/blob/master/brouter-server/src/main/java/btools/server/request/ServerHandler.java), Server: `RouteServer.java` (https://github.com/abrensch/brouter/blob/master/brouter-server/src/main/java/btools/server/RouteServer.java), Formatter: `FormatJson.java`/`Formatter.java` (https://github.com/abrensch/brouter/blob/master/brouter-core/src/main/java/btools/router/FormatJson.java).

- Endpoint `GET /brouter?lonlats=lon,lat|lon,lat|…&profile=…&alternativeidx=0&format=geojson`. `lonlats` ist eine **unbegrenzte Liste** von Stützpunkten.
- Weitere relevante Parameter: `nogos`, `exportWaypoints=1`, `timode=0`, `profile:<name>=<wert>` (Profilparameter pro Request überschreiben), `straight`.
- GeoJSON-Properties: `creator` (= `"BRouter-" + Version`), `track-length`, `filtered ascend`, `plain-ascend`, `total-time`, `total-energy`, `cost`, `messages`. Kopfzeile von `messages`: `Longitude Latitude Elevation Distance CostPerKm ElevCost TurnCost NodeCost InitialCost WayTags NodeTags Time Energy`.
  → **Way-Tags pro Routenabschnitt sind enthalten, OSM-Way-IDs nicht.** Die Objektzuordnung muss daher über Overpass erfolgen (§5).
- HTTP-Status: 200, 400 (Engine-Fehler, Fehlermeldung als Body), 403 (gesperrter User-Agent), 404, 405, 500. **Kein 429, kein 503, kein `Retry-After`** im Server-Code. Bei voller Thread-Auslastung wird der **älteste laufende Request abgebrochen** – Überlast zeigt sich also als Fehler/Abbruch, nicht als 429.
- Default `maxRunningTime` 60 s pro Request (Doku http_server.md: https://github.com/abrensch/brouter/blob/master/docs/developers/http_server.md).
- Profile im Repo (`misc/profiles2`, https://github.com/abrensch/brouter/tree/master/misc/profiles2): u. a. `fastbike.brf` und `fastbike-verylowtraffic.brf` (Rennrad). `fastbike` hat konfigurierbare Parameter (`allow_ferries`, `consider_traffic=0.1`, `consider_elevation`, `considerTurnRestrictions=true`, `correctMisplacedViaPoints=false`, …).
- Datenaktualität: README „Segments files from the whole planet are generated weekly“; brouter.de-Startseite „automatic weekly updates“; brouter.damsy.net „usually updated daily“; bikerouter.de nennt „vier- bis fünfmal täglich“ für seine eigene Instanz. Am 2026-12-16 trugen alle Dateien in https://brouter.de/brouter/segments4/ das Datum 16-Dec-2026 01:03. Laut https://brouter.de/brouter/online.html liegt der Kartenstand ca. 2 Tage vor dem Dateizeitstempel; Zeitstempel sind in CET (Markerdatei `0_timestamps_are_map_snapshot_time_in_CET_timezone`).
  → **Die Aktualisierungsfrequenz ist widersprüchlich dokumentiert. Das Tool liest den Datenstand daher selbst aus** (HEAD auf die relevante `.rd5`-Kachel, §4.4) und plant nichts fest ein. Fehlende oder unklare Zeitstempel → kein Skip (SPECIFICATION §8.3).

### 2.2 Bewertung „Keine eigene Routing-Engine“

Die Annahme ist **richtig und notwendig**: BRouter ist Java und braucht einen dauerhaft laufenden Prozess sowie ~100 MB-Datenkacheln; das ist auf Shared Hosting nicht betreibbar. Alternativen:

| Option | Rennradprofil | Erlaubte Automatisierung | Datenaktualität | Bewertung |
|---|---|---|---|---|
| **brouter.de (öffentlich)** | `fastbike` | ungeregelt | wöchentlich bis täglich | **Primär**, nach Rückfrage |
| bikerouter.de (BRouter, M. Jaschen) | ja | ungeregelt; Impressum: https://bikerouter.de/impressum.html | 4–5× täglich | Alternative nach Rückfrage; API-URL nicht dokumentiert |
| brouter.damsy.net | ja | ungeregelt | täglich | Alternative |
| openrouteservice (`cycling-road`) | ja | **ausdrücklich erlaubt** mit kostenlosem API-Key: 2 000 Directions/Tag, 40/min (https://openrouteservice.org/restrictions/, FAQ https://giscience.github.io/openrouteservice/frequently-asked-questions); max. 50 Wegpunkte/Request | langsamer, nicht garantiert | **Fallback-Provider** (rechtlich klar), Datenstand weniger transparent, keine Way-Tags im selben Format |
| Eigener BRouter auf kleinem VPS | beliebig, Profil fixierbar | volle Kontrolle | selbst gesteuert | Beste Lösung falls brouter.de ablehnt; verletzt aber „nur ALL-INKL“ |

**Entscheidung:** Provider-Abstraktion mit `BRouterProvider` (konfigurierbare Basis-URL, damit jede BRouter-Instanz inkl. Selbsthosting nutzbar ist). Ein `OrsProvider` wird **nicht** im MVP implementiert, das Interface ist aber so geschnitten, dass er nachrüstbar ist (Spezifikation §7).

### 2.3 Darf brouter.de automatisiert genutzt werden?

| Aspekt | Befund |
|---|---|
| Technisch möglich | Ja (öffentlicher HTTP-Endpoint, kein Key) |
| Ausdrückliche Nutzungsbedingungen | **Keine gefunden** – weder auf https://brouter.de/, https://brouter.de/brouter/, im README noch in der brouter-web-Doku |
| Kapazitätshinweis | online.html: Nebenläufigkeit „very restrictive, one session kills the other“, Priorität für kurze Strecken < 100 km |
| Betreiber | Arndt Brenschede (BRouter-Autor), Infrastruktur von FOSSGIS e.V. finanziert |
| Kontakt | Google Group `osm-android-bikerouting`, Matrix `#brouter` (OFTC) |

**Bewertung:** Fehlen einer Regel ist keine Erlaubnis. Der Verbrauch dieses Tools (≤ 70 Requests/Woche, ≤ 50 km je Request) liegt jedoch deutlich unter dem, was ein einziger interaktiver brouter-web-Nutzer beim Planen einer Tour erzeugt (jede Wegpunktverschiebung = 1 Request). Deshalb:

1. **Vor Produktivbetrieb** eine kurze Anfrage an den Betreiber (Google Group oder Matrix) mit User-Agent, erwartetem Volumen und Zweck. **Das ist eine Go-Bedingung**, kein Blocker für die Implementierung.
2. Technische Pflichtmaßnahmen: identifizierender User-Agent mit Kontakt-URL, strikt sequentiell, ≥ 5 s Pause, ≤ 50 km pro Request, Skip bei unverändertem Datenstand, harte Tages-/Wochen-Limits, Circuit Breaker (Spezifikation §9).
3. Bei Ablehnung: Basis-URL auf eigene oder andere Instanz umstellen – keine Codeänderung nötig.

---

## 3. API-Verbrauch

### 3.1 Annahmen (Standardwerte aus [SPECIFICATION.md §12](SPECIFICATION.md))

- Stützpunktabstand Ziel 5 km (`waypoint_spacing_m = 5000`).
- Pro BRouter-Request max. 50 km Referenzlänge (`chunk_max_length_m = 50000`) und max. 15 Stützpunkte.
- Pause zwischen externen Requests 5 s.
- Pro Prüflauf 1 HEAD-Request auf die `.rd5`-Kachel(n) (Mallorca liegt vollständig in `E0_N35.rd5`) und max. 1 Profil-Download pro 24 h (gecacht).

### 3.2 Mallorca 312 (≈ 312 km Rundkurs)

| Vorgang | BRouter | Sonstige | Häufigkeit |
|---|---|---|---|
| Ersteinrichtung (pass 0 + Projektion/Verfeinerung pass 1 + optional pass 2, siehe SPECIFICATION §5.3) | 7 + 7 + ≤ 7 = **≤ 21** | 1 HEAD, 1 Profil | einmalig |
| Wöchentliche Prüfung, Daten geändert | **`ChunkPlanner` → 7** (nicht nur ⌈312/50⌉; bei 64 Stützpunkten limitiert 15 Punkte/Request) | 1 HEAD | 1×/Woche |
| Wöchentliche Prüfung, Datenstand unverändert | **0** | 1 HEAD | – |
| Abweichung erkannt | 0 | **1 Overpass** je neuer Abweichung, ≤ 5 OSM-API-Changeset-Abfragen (dauerhaft gecacht) | selten |
| Manuelle Prüfung | 7 | 1 HEAD | max. 2/Tag/Route |

Jahresbedarf regulär: 52 × 7 = **364 BRouter-Requests** (~ 1 pro Tag). Datenvolumen pro Request (50 km GeoJSON inkl. `messages`) geschätzt 100–200 KB, gzip ~ 30–50 KB → **< 20 MB/Jahr**.

### 3.3 Zehn lange Rennradrouten (Worst Case: alle 312 km)

| Größe | Wert |
|---|---|
| BRouter pro Woche (regulär) | 10 × 7 = **70** (verteilt über individuelle Prüftermine → ~10/Tag) |
| BRouter pro Jahr | ~ 3 640 |
| Manuelle Prüfungen (hartes Limit global 10/Tag) | ≤ 70 zusätzliche Requests/Tag im Extremfall, realistisch ≈ 0–14 |
| Overpass | ≈ Anzahl neuer Abweichungen; erwartet < 5/Woche; Limit 20/Tag. Overpass-Richtwert: < 10 000 Requests und < 1 GB pro Tag (https://dev.overpass-api.de/overpass-doc/en/preface/commons.html) |
| OSM-API | ≤ 5 Changeset-Metadaten je neuer Abweichung, Limit 20/Tag |

Vergleich: Overpass-Server leisten ~1 Mio. Requests/Tag (Commons-Seite). Der Verbrauch ist in allen Fällen vernachlässigbar, **sofern die harten Limits technisch erzwungen werden.**

---

## 4. Fachliche und algorithmische Machbarkeit

Die verbindlichen Algorithmen stehen in [SPECIFICATION.md](SPECIFICATION.md) §5–§8. Hier die Begründungen.

### 4.1 Grundprinzip: Vergleich gegen bestätigte Referenz, nicht gegen GPX

Ein GPX-Track ist nie exakt reproduzierbar (GPS-Rauschen, Abkürzungen über Plätze, andere Routing-Vorlieben). Würde jede Prüfung gegen das GPX vergleichen, gäbe es Dauer-Abweichungen. Daher:

1. GPX → Stützpunkte → **Referenzrouting** (BRouter).
2. Nutzer sieht GPX und Referenz übereinander, Abweichungen GPX↔Referenz sind markiert, **Nutzer bestätigt**.
3. Wöchentliche Prüfung vergleicht **aktuelles Routing gegen die bestätigte Referenz**. Gleiche Stützpunkte, gleiches Profil → ohne OSM-Änderung identisches Ergebnis.

Damit sind Abweichungen in der Regel echte Ursachenänderungen (OSM-Daten, Profil, Engine).

### 4.2 Stützpunktwahl – Zielkonflikt

- **Zu dicht** (z. B. alle 200 m): Die Route ist erzwungen; ein gesperrter Weg führt dann zu Snapping auf eine Parallelstraße statt zu einer sichtbaren Umleitung → schwer erkennbar, viele Requests-Daten. *Erzwungene Route*.
- **Zu dünn** (z. B. alle 50 km): BRouter wählt eigene, schnellere Wege; die Referenz weicht stark vom GPX ab, und eine einzige OSM-Änderung kann lange Umleitungen erzeugen, die mehrere Ursachen vermischen.
- **Kompromiss:** Ziel 5 km, mindestens 1,5 km, Stützpunkte **nicht** in Kreuzungs-, Kurven- oder Kreuzungspunktnähe des eigenen Tracks; danach **iterative Verfeinerung** an Stellen, an denen die Referenz vom GPX abweicht (max. 2 Iterationen). Nutzer kann Stützpunkte im Bestätigungsschritt verschieben, hinzufügen und löschen.

Kleine lokale Umleitungen (z. B. Ortsdurchfahrt 300 m) bleiben bei 5 km Abstand erkennbar, weil sie als zusammenhängende Strecke mit Distanz > 25 m zur Referenz auftreten.

### 4.3 Snapping

BRouter bindet jeden Stützpunkt an das nächstgelegene routbare Wegstück an (`correctMisplacedViaPoints` im Profil `fastbike` standardmäßig `false`). Risiken: Parallelstraßen, Radwege neben der Fahrbahn, Brücken/Unterführungen. Gegenmaßnahmen:

- Stützpunkte immer **auf der Referenzroute** speichern (nach der ersten Routingberechnung werden die Stützpunkte auf den Referenzverlauf projiziert und so persistiert), nicht auf den GPS-Rohpunkten.
- Mindestabstand 100 m zu Selbstkreuzungen und Stellen, an denen der eigene Track in < 40 m Abstand verläuft (Parallelführung, Hin-und-zurück).
- Pro Prüfung wird für jeden Stützpunkt der Abstand zur aktuellen Route gemessen; Sprung > 15 m ist ein eigenes Signal („Stützpunkt springt auf anderen Weg“).

### 4.4 Ressourcen: „nichts tun, wenn sich nichts ändern kann“

Bei identischem Datenstand (`Last-Modified` der `.rd5`-Kacheln, vollständig und eindeutig), gleichem Profil-Hash und unveränderter Engine-Version **gegenüber der Referenz** (aus dem letzten gespeicherten Lauf, nicht per Extra-Request) ist das Ergebnis deterministisch identisch → Prüfung wird **ohne Routing-Requests** als „unverändert (Datenstand gleich)“ abgeschlossen (SPECIFICATION §8.3). Die Engine-Version (`creator`) kommt aus Routing-Antworten und liegt in Referenz und `check_runs` vor; unklarer Datenstand → kein Skip.

### 4.5 Geometrievergleich

Verschiedene Punktdichten werden durch **Resampling auf 10 m** neutralisiert. Metrik: **ordnungstreue (fortschrittsbeschränkte) Punkt-zu-Polylinie-Distanz** in einer lokalen äquidistanten Projektion, beidseitig (Referenz→Aktuell und Aktuell→Referenz). Reine Hausdorff-Distanz ist ungeeignet, weil sie bei Rundkursen, Kreuzungen und Hin-und-zurück-Abschnitten falsch zuordnet; Fréchet/DTW sind für 30 000 Punkte in PHP zu teuer. Die fortschrittsbeschränkte Suche ist O(n) mit kleinem Fenster und für Rundkurse und Selbstkreuzungen robust. Details: Spezifikation §6.

Harmlose Geometriekorrekturen (Straße um 5–20 m verschoben, Kreisverkehr neu gezeichnet) bleiben unter der Schwelle 25 m bzw. werden über Hysterese (25 m/12 m), Mindestlänge 50 m und die Klasse „geometry_shift“ getrennt (keine E-Mail).

### 4.6 Ursachenermittlung

- BRouter liefert keine Way-IDs. Overpass `[adiff:"T1","T2"]` liefert für einen Bounding-Box-Ausschnitt alle geänderten, neu angelegten und **gelöschten** Wege/Knoten inkl. alter und neuer Version, Metadaten (Changeset-ID, Nutzer, Zeit) und mit `out geom meta` die Geometrie (https://dev.overpass-api.de/overpass-doc/en/analysis/museum.html, https://wiki.openstreetmap.org/wiki/Overpass_API/Overpass_QL). Gelöschte Elemente erscheinen mit `visible="false"`.
- Zeitfenster: T1 = Datenstand des letzten unauffälligen Laufs minus 3 Tage Sicherheitsmarge, T2 = Datenstand des aktuellen Laufs. Die Unschärfe ergibt sich aus „Kartenstand ca. 2 Tage vor Dateizeitstempel“ (online.html).
- Changeset-Kommentare: OSM-API `GET /api/0.6/changeset/#id` (https://wiki.openstreetmap.org/wiki/API_v0.6), dauerhaft gecacht (geschlossene Changesets sind unveränderlich).
- **Grenzen:** (a) Mehrere Änderungen im Zeitfenster → nur Rangliste von Kandidaten, keine eindeutige Ursache; (b) Ursache kann außerhalb der Bounding Box liegen (z. B. Abbiegeverbot-Relation, Fähre, Brücke weit entfernt, die eine *Alternative* attraktiv machte); (c) Profiländerungen haben keine OSM-Ursache; (d) Overpass-Attic-Daten können Lücken haben. Das Tool formuliert deshalb stets „mögliche Ursache“, nie „Ursache“.

### 4.7 OSM-API-Nutzungsrichtlinie

Die OSMF-Richtlinie (https://operations.osmfoundation.org/policies/api/) sagt: „The editing API is provided in order to edit the map data, **not** for read-only purposes or projects.“ Ein QA-Tool, das Mapper zur Korrektur anleitet, liegt im Graubereich. **Entscheidung:** Automatisch nur `changeset/#id`-Metadaten für max. 5 Top-Kandidaten pro Abweichung, max. 20/Tag, dauerhaft gecacht, mit gültigem User-Agent; abschaltbar (`osm_api.enabled`). Alle anderen OSM-Informationen kommen aus Overpass oder werden als **Links** im Browser des Nutzers geöffnet.

### 4.8 Overpass-Nutzungsrichtlinie

overpass-api.de: „This server is for use by the OSM community only“ (https://wiki.openstreetmap.org/wiki/Overpass_API). Ein Mapping-QA-Tool gehört zum Community-Zweck. Volumenrichtwert < 10 000 Requests/Tag, Ablehnung per **HTTP 429** (Rate Limit) und **504** (Ressourcenmangel); Requests warten bis 15 s auf einen Slot (Commons-Seite). Das Tool stellt **maximal einen** Overpass-Request gleichzeitig und reagiert auf 429/504 mit Backoff.

---

## 5. ALL-INKL Shared Hosting

Quellen: https://all-inkl.com/wichtig/faq/, https://all-inkl.com/webhosting/paketvergleich, https://all-inkl.com/wichtig/anleitungen/kas/tools/cronjobs/einrichtung_479.html, https://all-inkl.com/webhosting/datensicherung, https://all-inkl.com/wichtig/anleitungen/kas/tools/administrative-werkzeuge/verzeichnisschutz_110.html, https://all-inkl.com/wichtig/anleitungen/skripte/sonstiges/migration-der-php-version/welche-php-version-verwende-ich_448.html.

| Thema | Befund | Konsequenz |
|---|---|---|
| PHP-Version | Mehrere Versionen installiert, Auswahl je (Sub-)Domain im KAS oder per `.htaccess` (hat Vorrang). Exakte Liste nicht öffentlich dokumentiert. | Ziel **PHP 8.2+**, Code kompatibel 8.1–8.4. Vor Implementierung per `phpinfo()` prüfen. |
| php.ini-Werte | Nicht offiziell dokumentiert. Erfahrungsberichte: `.user.ini` statt `.htaccess` unter PHP 8 (https://forum.shopware.com/t/php-8-bei-all-inkl/90992, https://computing.phasenumkehr.de/computing/on-learning-typo3/dealing-with-all-inkl) | Keine Abhängigkeit von erhöhten Limits; Zeitbudget pro Cron-Aufruf **20 s**. |
| **Cronjobs** | **HTTP(S)-URL-Aufruf, kein CLI.** Optional HTTP-Benutzer/-Passwort (Verzeichnisschutz), Ausgabe per E-Mail mit E-Mail-Filterwort. Privat+ 25, Premium 50 Cronjobs; im Tarif „Privat“ nur gegen Aufpreis. Minimalintervall und Timeout: **nicht dokumentiert.** | Cron-Endpoint als Web-Request, kurze Laufzeit, fortsetzbar; keine Ausgabe im Normalfall (verhindert Mail-Flut). |
| `max_execution_time` | Nicht dokumentiert | Eigenes Zeitbudget, `set_time_limit()` nur als Versuch. |
| SQLite | FAQ: „Ja, wir bieten auch SQLite an.“ PDO_SQLITE nicht ausdrücklich bestätigt | Vor Implementierung prüfen (Smoke-Test-Skript, §8). |
| MariaDB | Privat+ 25, Premium 50 Datenbanken | Nicht verwendet (Begründung ARCHITECTURE ADR-03). |
| Ausgehende HTTP | Nicht dokumentiert; `exec()` laut FAQ möglich | Smoke-Test prüft cURL + TLS zu brouter.de und overpass-api.de. |
| SMTP / mail() | SMTP-Host `<login>.kasserver.com`, Port 587/465; mail()-Limits nicht dokumentiert | `mail()` als Standard; SMTP optional später. |
| SSH | nur Premium/Business | Installation ausschließlich per SFTP/FTP-Upload möglich (bei Privat+ ist SFTP verfügbar). |
| Backups | Dateien ca. alle 14 Tage (zwei Sicherungen bis 4 Wochen); Datenbanken täglich; „kein Anspruch“ | SQLite-Datei fällt unter die 14-Tage-Dateisicherung → **eigene tägliche Sicherung** per `VACUUM INTO` + Export-Download. |
| Verzeichnisschutz | KAS-Tool, aktiv nach 5–15 min; volle `.htaccess`-Kontrolle | Zusätzliche Schutzschicht für `/cron` und optional die ganze App. |

### 5.1 Annahmen, die kritisch geprüft wurden

| Annahme | Bewertung |
|---|---|
| SQLite statt MariaDB | **Beibehalten.** Ein Nutzer, ein Schreibprozess, < 50 MB Daten. Kein DB-Setup im KAS. Nachteil (nur 14-tägige Hoster-Sicherung) durch eigene Sicherung kompensiert. Risiko: Netzwerkdateisystem → `journal_mode=DELETE` statt WAL. |
| Leaflet + Vanilla JS | **Beibehalten.** Leaflet lokal einbinden (kein CDN) wegen CSP und Datenschutz. |
| Kein Framework | **Beibehalten.** Ein kleiner eigener Router (~100 Zeilen), PDO, eigene Templates mit Escaping. Composer nur lokal für PHPUnit (Dev). |
| Keine Hintergrundprozesse | Erfüllt durch HTTP-Cron + fortsetzbare Job-Schritte. |
| BRouter bevorzugt | **Beibehalten**, aber Provider austauschbar und Go an Betreiberkontakt gebunden. |

---

## 6. Sicherheit (Zusammenfassung)

Detailliert in [ARCHITECTURE.md §9](ARCHITECTURE.md). Kernpunkte:

- Nur ein Admin-Konto; Passwort-Hash (`password_hash`, Argon2id/bcrypt) in `config/config.php` außerhalb des Webroots.
- CSRF-Token auf allen POST, `SameSite=Strict`-Session-Cookie, strikte CSP, kein `innerHTML` mit Fremddaten (OSM-Tags, Changeset-Kommentare und Nutzernamen sind **nicht vertrauenswürdig**).
- GPX: Größenlimit, `DOCTYPE` wird abgelehnt (XXE), Punktlimit, gespeichert unter generiertem Namen außerhalb des Webroots.
- SSRF ausgeschlossen: Ziel-URLs ausschließlich aus Konfigurationsdatei, keine nutzergesteuerten URLs.
- Cron-Endpoint: Secret-Token (konstantzeitiger Vergleich) + optional KAS-Verzeichnisschutz; manuelle Prüfungen nur eingeloggt + CSRF + Rate-Limit.
- Prozesssperre über SQLite-Lease (Tabelle `locks`).

---

## 7. Datenaktualität und Zeitversatz

Kette: OSM-Edit → (Stunden bis Tage) → BRouter-Segmentdatei (Kartenstand ≈ Zeitstempel − 2 Tage) → wöchentliche Prüfung. Eine Abweichung erscheint also **2–14 Tage** nach dem verursachenden Edit, eine Korrektur ebenso spät. Für die Mallorca 312 (April 2027) bedeutet das: Letzte sinnvolle Korrekturen sollten **≥ 3 Wochen vor dem Event** in OSM stehen, damit Prüfung und Bestätigung noch greifen. Es wird empfohlen, die Prüffrequenz in den letzten 6 Wochen vor dem Event manuell zu erhöhen (Konfiguration `check_interval_days` pro Route, Untergrenze 2 Tage).

Hinweis: Routing-Apps der Teilnehmer (Garmin, Komoot, …) nutzen andere Engines und Datenstände. Das Tool prüft **OSM-Datenqualität über BRouter als Sonde**, nicht das Verhalten jedes Navigationsgeräts.

---

## 8. Vorab-Verifikation (Implementierungsschritt 0, „Spike“)

Diese Punkte sind keine Blocker für die Spezifikation, müssen aber **vor** Schritt 1 der Implementierung auf dem echten Hosting geprüft werden. Ein einmaliges Skript `tools/smoke_test.php` (siehe ARCHITECTURE §11) prüft:

1. PHP-Version ≥ 8.1, Erweiterungen `pdo_sqlite`, `curl`, `openssl`, `json`, `libxml`/`xmlreader`, `mbstring`.
2. Schreibrechte im `data/`-Verzeichnis außerhalb des Webroots; `flock()` funktioniert.
3. HTTPS-GET auf `https://brouter.de/brouter?lonlats=2.6502,39.5696|2.7,39.6&profile=fastbike&alternativeidx=0&format=geojson` (2 Punkte in Palma) → 200 + GeoJSON.
4. HEAD auf `https://brouter.de/brouter/segments4/E0_N35.rd5` → `Last-Modified` vorhanden, kein Body.
5. GET auf `https://brouter.de/brouter/profiles2/fastbike.brf` → 200 (Profil-URL ist **nicht primärdokumentiert**; falls 404, Profil-Hash-Überwachung deaktivieren).
6. Tatsächliches `max_execution_time` und Verhalten bei 25 s Laufzeit über einen KAS-Cronjob (Cron-Timeout ermitteln).
7. `mail()` an die Admin-Adresse.
8. Dass die (Sub-)Domain im KAS auf `public/` als Zielverzeichnis zeigen kann.

---

## 8a. Offene Risiken

| # | Risiko | Wahrscheinlichkeit | Auswirkung | Gegenmaßnahme |
|---|---|---|---|---|
| R1 | brouter.de-Betreiber lehnt automatisierte Nutzung ab oder sperrt den User-Agent (403) | mittel | hoch | Vorab-Anfrage (G2); Circuit Breaker + Alert bei 403; Provider-URL austauschbar; Plan B eigener BRouter auf VPS oder ORS-Provider |
| R2 | ALL-INKL-Cron bricht HTTP-Aufrufe früh ab / `max_execution_time` sehr klein | niedrig–mittel | mittel | Zeitbudget 20 s konfigurierbar, alle Schritte fortsetzbar; Smoke-Test misst Limit |
| R3 | False Positives durch Snapping auf neue Parallelwege | mittel | mittel | Projektion der Stützpunkte, Abstand zu Selbstnähe, `waypoint_shift` als eigene, erklärte Klasse |
| R4 | False Negatives bei zu dichten Stützpunkten oder Fehlern direkt am Stützpunkt | niedrig | mittel | 5-km-Abstand, Waypoint-Shift-Erkennung, Routingfehler-Klasse |
| R5 | Profil- oder Engine-Update erzeugt viele Abweichungen gleichzeitig | mittel | niedrig–mittel | Engine-Version und Profil-Hash überwachen, Hinweis in Meldung, „Neue Referenz erstellen“ |
| R6 | Changeset-Zuordnung falsch oder leer (Ursache außerhalb BBox, Overpass-Attic-Lücken, Zeitunschärfe ±2 Tage) | hoch | niedrig | Nur „mögliche Ursache“, Rangliste mit Begründungen, Links für manuelle Analyse |
| R7 | Datenverzug: Korrektur erscheint erst 2–14 Tage später | sicher | mittel (Event-Termin) | Referenz bis Ende Januar 2027, Intervall vor Event verkürzbar (min. 2 Tage) |
| R8 | SQLite auf Netzwerkspeicher (Locking) | niedrig | mittel | `journal_mode=DELETE`, ein Schreiber durch Lease, tägliche Sicherung + Integritätsprüfung |
| R9 | Unklare GeoJSON-Details (`Distance`-Semantik), Overpass-adiff-Struktur, Profil-URL | mittel | niedrig | Smoke-Test, echte Fixtures, Tests für beide Varianten |
| R10 | OSM-API-Policy („nicht für Read-only-Projekte“) | niedrig | niedrig | ≤ 20 Abrufe/Tag, dauerhaft gecacht, abschaltbar |

**Blocker:** Derzeit **keine** harten Blocker für die Implementierung. Bedingte Blocker für den Produktivbetrieb sind G1 (Hosting-Smoke-Test) und G2 (brouter.de-Anfrage), siehe §9.

---

## 9. Go-/No-Go-Empfehlung

**GO für die Implementierung**, unter folgenden Bedingungen:

| # | Bedingung | Art |
|---|---|---|
| G1 | Smoke-Test (§8) auf dem Zieltarif bestanden; insbesondere PDO_SQLITE, cURL/TLS, Cron per HTTP. | Vor Implementierungsschritt 1 |
| G2 | Anfrage an brouter.de-Betreiber (Google Group/Matrix) gestellt; **vor Aktivierung des Cronjobs** keine ablehnende Antwort. Bei Ablehnung: andere BRouter-Instanz mit Zustimmung oder eigener BRouter auf VPS. | Vor Produktivbetrieb |
| G3 | Harte Limits und Circuit Breaker (SPECIFICATION §9) sind implementiert und getestet. | Abnahmekriterium |
| G4 | Referenzroute der Mallorca 312 spätestens **Ende Januar 2027** bestätigt, damit ≥ 10 Prüfzyklen bis zum Event laufen. | Zeitplan |

**No-Go-Kriterien** (Implementierung anhalten): PDO_SQLITE nicht verfügbar **und** MariaDB-Umstieg nicht gewünscht; ausgehende HTTPS-Verbindungen blockiert; Cron-Aufrufe brechen bereits nach < 10 s ab.

---

## 10. Quellen

- RouteQA2: https://osm.zz.de/routeqa2/, https://osm.zz.de/routeqa2/grid, https://osm.zz.de/routeqa2/n
- BRouter: https://brouter.de/, https://brouter.de/brouter/, https://brouter.de/brouter/online.html, https://brouter.de/brouter/segments4/, https://github.com/abrensch/brouter, https://github.com/abrensch/brouter/blob/master/docs/developers/http_server.md, https://github.com/abrensch/brouter/tree/master/misc/profiles2, https://github.com/abrensch/brouter/blob/master/misc/profiles2/fastbike.brf
- brouter-web: https://github.com/nrenner/brouter-web · bikerouter.de: https://bikerouter.de/, https://bikerouter.de/impressum.html · https://brouter.damsy.net/
- openrouteservice: https://openrouteservice.org/restrictions/, https://giscience.github.io/openrouteservice/frequently-asked-questions, https://ask.openrouteservice.org/t/code-2004-the-specified-number-of-waypoints-must-not-be-greater-than-50/1728
- OSMF API-Richtlinie: https://operations.osmfoundation.org/policies/api/ · Tile-Richtlinie: https://operations.osmfoundation.org/policies/tiles/
- OSM API v0.6: https://wiki.openstreetmap.org/wiki/API_v0.6
- Overpass: https://wiki.openstreetmap.org/wiki/Overpass_API, https://wiki.openstreetmap.org/wiki/Overpass_API/Overpass_QL, https://dev.overpass-api.de/overpass-doc/en/preface/commons.html, https://dev.overpass-api.de/overpass-doc/en/analysis/museum.html
- OSMCha Augmented Diffs: https://adiffs.osmcha.org/ · OSMCha Frontend: https://github.com/OSMCha/osmcha-frontend
- JOSM Remote Control: https://josm.openstreetmap.de/wiki/Help/RemoteControlCommands
- ALL-INKL: siehe Tabelle §5

### Nicht verifizierte Annahmen (bewusst markiert)

| Annahme | Wie abgesichert |
|---|---|
| OSMCha-URL `https://osmcha.org/changesets/<id>` | Von RouteQA2 so verlinkt (https://osm.zz.de/routeqa2/n); OSMCha-Doku war nicht erreichbar |
| Profil-URL `…/brouter/profiles2/<name>.brf` | Smoke-Test §8 Punkt 5 |
| OSM-API-History enthält gelöschte Versionen mit `visible="false"` | Wird nicht benötigt; Löschungen kommen aus Overpass-`adiff` |
| JOSM HTTPS-Port 8112 | Nicht verwendet; nur `http://127.0.0.1:8111` |
| ALL-INKL Cron-Timeout, `max_execution_time` | Smoke-Test §8 Punkt 6 |
