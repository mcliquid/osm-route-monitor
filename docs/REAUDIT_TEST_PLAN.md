> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# OSM Route Monitor – Testplan nach Re-Audit und Architekturreview

Stand: 2026-12-24 · Fassung 2 (Block R0) · Status: **Entwurf; alle Tests sind geplant, keiner ist im Repository vorhanden**
Ersetzt Fassung 1 (SHA-256 `d4d798e3…f022670d5d`). Ergänzt [TEST_PLAN.md](TEST_PLAN.md) und geht ihm für die hier geregelten Fälle vor. Grundlage: [REAUDIT_ARCHITECTURE.md](REAUDIT_ARCHITECTURE.md) („Arch“), [REAUDIT_IMPLEMENTATION_PLAN.md](REAUDIT_IMPLEMENTATION_PLAN.md) („Plan“).

## 1. Nachweisregeln

1. **Rot aus dem fachlichen Grund** auf dem festgelegten fehlerhaften Commit, **grün** nach dem Block, mit unverändertem Test. Eine fehlende Klasse ist kein roter Nachweis; neue Regeln werden zusätzlich über eine alte öffentliche Schnittstelle oder eine absichtlich fehlerhafte Variante geprüft.
2. **Eine fachliche Behauptung je bekanntem Fehler.** Weitere Prüfungen stehen in eigenen Tests, damit eine erste Abweichung keine zweite verdeckt.
3. **Sollwert unabhängig:** von Hand, aus der Konstruktion der Daten oder aus einem zweiten, einfachen Verfahren.
4. **Mindestens ein Grenzfall und eine Negativkontrolle.**
5. Schon behobene Fälle werden nicht künstlich wieder rot gemacht. 017, 018, 019 und grüne Teilfälle laufen ab R1b regulär mit.

## 2. Testinventar und Ausnahmen

### 2.1 Kennungen

`<Gruppe>-<Nummer><Teil>[@Datensatz]`, zum Beispiel `T-RE-011c@501`. Jede PHPUnit- und Browserprüfung trägt genau eine Kennung als Attribut. `tests/inventory.json` nennt alle Kennungen mit Datei, Block, Art und den Umgebungen, in denen sie laufen muss.

### 2.2 Ausnahmeliste `tests/reaudit-exceptions.json`

```json
{ "id": "T-RE-004a", "audit": "AUDIT-004", "block": "R6",
  "baseline": "fa5e8958459df9d09801ecb8fb11f03748113984",
  "error_code": "COVERAGE_CLAIMED", "expected": {"coverage": "partial"}, "actual": {"outcome": "clean"},
  "environments": ["linux-8.1", "linux-8.2", "linux-8.3", "linux-8.4"] }
```

Tests melden Fehler über `KnownDefect::assert(code, expected, actual)`; das Ergebnis steht strukturiert im Protokoll. Freitext wird nicht verglichen.

### 2.3 Prüfprogramm

Gestartet heißt: Startzeile geschrieben. Beendet heißt: Endzeile mit Ergebnis geschrieben. Verglichen werden Inventar, Start, Ende und JUnit-Datei, je Umgebung und nach dem Zusammenführen paralleler Teile. CI ist nur grün, wenn Hauptlauf **und** Ausnahmelauf vollständig sind.

Das Prüfprogramm hat eigene Negativtests:

| Test | Verfälschung | Erwartung |
|---|---|---|
| T-CI-01 | Test gelöscht | rot |
| T-CI-02 | Datensatz fehlt | rot |
| T-CI-03 | Kennung doppelt | rot |
| T-CI-04 | bekannter Fehler unerwartet behoben | rot, Eintrag entfernen |
| T-CI-05 | anderer Fehlercode | rot |
| T-CI-06 | gleicher Code, anderer Istwert | rot |
| T-CI-07 | zusätzlicher Fehler im selben Test | rot |
| T-CI-08 | Fehler im Testaufbau | rot |
| T-CI-09 | Prozess endet nach der erwarteten Ausgabe | rot |
| T-CI-10 | abgeschnittene Ergebnisdatei | rot |
| T-CI-11 | übersprungen, Zeitüberschreitung, null Tests | rot |
| T-CI-12 | Ausnahme ohne Test oder nach Ende ihres Blocks | rot |
| T-CI-13 | Teilergebnis fehlt oder doppelt | rot |
| T-CI-14 | Verbindungsversuch über Stream, cURL, Socket, `mail()` | rot und protokolliert |

Ausnahmen verschwinden im PR ihres Blocks zusammen mit der Gruppenkennzeichnung. In R13 sind Liste und Mechanismus leer und gelöscht.

### 2.4 Umgebungen

- Linux mit PHP 8.1, 8.2, 8.3, 8.4: alles. Windows mit 8.4: Dateien, Sperren, Abbrüche, Generationen.
- `composer install` aus der Sperrdatei, `check-platform-reqs`, Erweiterungen, PHPStan Stufe 6.
- Werkzeuge werden vorab geladen. Danach läuft die Testphase ohne Fremdnetz auf Betriebssystemebene; nur Loopback ist offen. `NetworkGuard` sperrt nur Streams und genügt allein nicht.
- Jeder parallele Teil hat eigene Datenbank, Ports und Verzeichnisse.

### 2.5 Abbruch und Anhalten

`CrashRunner` startet ein Kind gegen echte Dateien. Das Kind meldet die erreichte Schranke über einen eigenen Kanal und wartet dort. Der Elternprozess beendet (`SIGKILL`/`TerminateProcess`) oder hält es an (`SIGSTOP`/`NtSuspendProcess`), prüft Ursache und Ende, öffnet die Datenbank mit neuer Verbindung und lässt danach fällige Arbeit laufen. Ein bestimmter Exitcode oder ein `sleep` ist kein Nachweis.

Fristen werden in **fälligen Arbeitseinheiten** plus gestellter Uhr angegeben, nicht pauschal in „zwei Slices“.

### 2.6 Leistung

Eigene Gruppe T-PERF: frischer Prozess, festes `memory_limit=128M`, je fünf Läufe, Mittelwert und langsamster. CI-Zeiten sind nur Warnung bei Verdopplung; Speicher ist Fehler. Die Eignung des Hostings entscheidet G1.

---

## 3. Regressionstests je Auditbefund

„Rot“: [G] auf `fa5e895` selbst nachgestellt, [A] aus Audit übernommen und in R1b zu belegen, [–] bereits grün.

| Test | Befund | Fälle | Sollwert | Rot | Block |
|---|---|---|---|---|---|
| T-RE-001 | 001 | (a) Fehler beim Anlegen der Chunks, Auslösung wird nachgewiesen; (b) Altlauf `routing` ohne Chunks; (c) Fehler ohne Ende; (d) Abbruch lässt `setup_running` nicht zurück | a gleicher Kandidat wie ungestört; b Setup neu angeboten; c `blocked` nach genau 5, andere Route läuft; d Status davor | b, c [A] | R4b |
| T-RE-002 | 002 | Fehler je in Meldungen, Ereignissen, Route, Auftrag, Lauf | nichts sichtbar, danach genau 1 Termin und 1 Auftrag | [G] | R4a |
| T-RE-003 | 003 | (a) Pausieren, (b) Löschen, (c) neue Referenz vor, (d) nach der Veröffentlichung; (e) Akzeptieren während der Ursachensuche | a–c nichts sichtbar; d bleibt; e Lauf läuft weiter, Zustand bleibt `accepted` | [G] | R4a |
| T-RE-004 | 004 | (a) 1 von 2 Chunks fehlt; (b) neue Referenz ohne Prüfung; (c) `unknown` beim Download | a nie `clean`; b, c keine aktuelle Linie | [G] | R6 |
| T-RE-005 | 005 | Speichern bei neuem, unbekanntem, anderem und gleichem Datenstand; zweiter Durchgang | Anfragen = Chunks des Plans je Durchgang | [G] | R6 |
| T-RE-006 | 006 | Rundkurs; offener Track mit Kreuzung; Acht mit Punkt auf der Kreuzung; zwei Durchfahrten | Positionen aus der Konstruktion ± 10 m | b [A] | R7b |
| T-RE-007 | 007 | sieben Stichfahrten in beide Richtungen über `RouteComparator` | genau 1 Bereich, Länge ± 10 m, Lage im Unsicherheitsbereich | [G] | R7b |
| T-RE-008 | 008 | (a) Frist vorbei; (b) Rest knapp unter/über Mindestrest; (c) vier Kacheln, je Slice eine; (d) Profilprobe nach letzter Kachel unterbrochen | a, b₁ 0 Anfragen; c jede genau einmal; d endet nach 1 h mit `unknown` | [G] | R5a, R4a |
| T-RE-009 | 009 | Übernahme (a) beim Routing, (b) vor Auswertung, (c) vor Veröffentlichung, (d) vor Mail, (e) im Setup; (f) Limitrest 1, zwei Sender | a–e 0 geänderte Zeilen; f genau 1 Anfrage | a [G] | R3, f R5a |
| T-RE-010 | 010 | Engine, Profil, Daten je gleich/verschieden/fehlt | immer volle Prüfung | [G] | R6 |
| T-RE-011 | 011 | (a) Linie 22 km entfernt; (b) Pflichtpunkte vertauscht; (c) Ende 499/501 m ohne Referenz, 599/601 m bei Referenzabstand 300 m; (d) Umfahrung +180 %; (e) Probe nach technischem Routingfehler; (f) fünf Arten ungültiger Antworten | a, b, c₂ technisch; c₁, d gültig; e Zähler bleibt | a, e [G] | R5b |
| T-RE-012 | 012 | (a) 0 Byte; (b) Datenmüll; (c) fremde SQLite-Datei; (d) GPX fehlt; (e) GPX verändert; (f) ZIP scheitert; (g) Hin- und Rückweg; (h) hartes Ende je Schritt der Wiederherstellung | a–c nicht als Sicherung gewertet; d unvollständig gekennzeichnet; e abgelehnt; g Zeilen und Prüfsummen gleich bis auf Lease, Läufe, Termine, Mailstatus; h alt **oder** neu vollständig | a, d [G] | R2a, R10 |
| T-RE-013 | 013 | (a) aus; (b) Cron-Token; (c) abgelaufen; (d) > 24 h; (e) anderes `data_dir`; (f) je Gruppe ein Fehler; (g) Abbruch einer Laufzeitstufe; (h) echte Anfrage zählt im Journal | a–c 404 ohne Dateizugriff; d Konfigurationsfehler; h +1 | a, b, e [A] | R11 |
| T-RE-014 | 014 | Via-Knoten, ein und mehrere Via-Wege, mehrdeutiger gemeinsamer Punkt, ohne Koordinaten | Abstand aus der Konstruktion; sonst kein Abstand und Punktwert | [G] | R8b |
| T-RE-015 | 015 | sauber → auffällig → verändert mit dauerhafter Nachbarabweichung; unbekanntes Fenster; anderes Verfahren; `T1 ≥ T2`; Kandidat bei unvollständiger Abfrage | T1 aus letztem sauberen Lauf **dieses** Bereichs; sonst `unknown`; letzter Fall `osm_change` mit Zusatz | [A] | R8b |
| T-RE-016 | 016 | querender Weg, Enden 222 m entfernt; Löschung mit und ohne neuen Teil; Objekt nur aus dem Gebiet verschoben | 0 m; `deleted`/`unknown`/`left_area`; altes Changeset nie genannt | [G] | R8b |
| T-RE-017 | 017 | zwei unveränderte Folgeläufe, dazu Detailseite, Karte, Datum, Abfragezahl | Analyse unverändert, 0 weitere Abfragen | [–] | R1b |
| T-RE-018 | 018 | 10 MB durch Prüfung, Auslesen, Rangfolge, erneut aus dem Zwischenspeicher; Vergleichslauf ohne Streaming | ≤ 48 MB zusätzlich; Vergleichslauf deutlich darüber | [–] | R1b |
| T-RE-019 | 019 | Pausen über Sekundengrenze; neue Instanz; Probe und Routing auf gleichem Host | Abstand ab **Ende** ≥ Pause, auf 1 ms | [–], Host [A] | R1b, R5a |
| T-RE-020 | 020 | (a) Ende nach Chunk-Commit; (b) Durchgangswechsel; (c) `unknown` | (a) 1/1; (b) alle Anfragen; (c) zählt mit | a [G] | R4a, R5a |
| T-RE-021 | 021 | T-GUARD | alles gesperrt außer erlaubten Vorgängen | [G] | R2b |
| T-RE-022 | 022 | neu und behoben in einem Lauf; danach Titel und Zustand ändern | zwei passende `notified`; alte Feed-Einträge bytegleich | [A] | R9 |
| T-RE-023 | 023 | nie, 59, 60, 61 min, Fehler, Beginn ohne Ende, nur 204, Zeit in der Zukunft | Anzeigen nach Arch §10.2 | „nie“ [A] | R12 |
| T-RE-024 | 024 | T-UI | – | [A] | R12 |
| T-RE-025 | 025 | fünf IDs, erste scheitert; Neustart; 404; falsche ID; offene; beide Formen | vier Ergebnisse sofort, danach nur die erste | [A] | R8a |
| T-RE-026 | 026 | T-CI | – | keine CI [G] | R1a |
| T-RE-027 | 027 | Dokumente gegen Schlüssel, Endpunkte, Tokenlängen, Mengen | jeder Name existiert; 32 Byte = 64 Zeichen | [A] | R13 |
| T-RE-028 | 028 | (a) Ende zwischen Auswertung und Veröffentlichung; (b) T-LEG | a genau eine Veröffentlichung | [G] | R4a, R2b |
| T-RE-029 | 029 | letzter Lauf B, Referenz und Antwort A; umgekehrt | „gleich“ bzw. „geändert“, Vergleich nur gegen Referenz | [G] | R6 |
| T-RE-030 | 030 | offener Track Start/km 1/Start; Lücke 299/300/301 m; Länge 999/1 001 m | Ablehnung mit Punkt; Rundkurs nur ≤ 300 m und > 1 000 m | [G] | R7b |
| T-RE-031 | 031 | (a) elf Fälle des Umfangsnachweises; (b) Anzeige als früherer Stand | Arch §5.3 | [G] | R2b, R6 |
| T-RE-032 | 032 | a leer; b 003; c `pending, sent, sent, failed, suppressed`; d je `failed+failed`, `pending+failed`, `suppressed+pending`, `suppressed+failed`; e 004; f Abbruch je Stufe; g Sicherung nicht möglich | d `failed`, `pending`, `pending`, `failed`; g keine Migration; übrige Arch §5.1 | [G] | R2b |
| T-RE-033 | 033 | Knoten 445 m weg von und hin zur Route; Verbindungslinie würde die Route kreuzen | 0 m bzw. kein Treffer im dritten Fall | [G] | R8b |
| T-RE-034 | 034 | leer, an 10 Stellen abgeschnitten, `remark`, DOCTYPE, falsche Wurzel, gültige Aktion vor Abbruch, alter Eintrag im Zwischenspeicher | bei ungültig kein Eintrag; alter Eintrag nicht benutzt | [G] | R8a |
| T-RE-035 | 035 | nur fachlich; fachlich und `done`; gemischt technisch; zweimal teilweise; manueller Lauf dazwischen | Arch §7.5 | [G] | R6 |

---

## 4. Neue Testgruppen

### 4.1 Generationen (T-GEN)

| Test | Inhalt |
|---|---|
| 01–19 | hartes Ende an jedem der 19 Punkte von Aufbau, Umschalten, Aufräumen; danach Wiederholung und zweimal Aufräumen |
| 20 | fehlende aktive Generation, fehlende Kontrolldatenbank: nichts wird angelegt |
| 21 | Kennung in Verzeichnis, Kontrolle und Datenbank uneinig |
| 22 | fünf Umschaltungen unter vier Lesern: nie gemischt |
| 23 | zwei gleichzeitig vorbereitete Generationen: genau eine wird aktiv |
| 24 | alter Worker hält die Zugangssperre; alter Code der Fassung vor R2 |
| 25–32 | beschädigte Quelle: GPX fehlt, geändert; Manifest halb, fehlt; Datenbank leer, Müll mit passend gefälschter Prüfsumme; Begleitdatei; alte Datenbank mit neuem GPX |
| 33 | neue Datenbank mit altem GPX |
| 34 | Speicher voll während Bereinigung |
| 35 | ältere Lease, laufende Jobs, Setup, Termine |
| 36 | Mail offen und angenommen, offen und unbekannt, versendet |
| 37 | Kontrolldatenbank verloren: Mengen und Quarantäne |
| 38 | unvollständige Sicherung: Kennzeichnung, Rotation, Bestätigung |
| 39 | ZIP: Pfadangabe, Duplikat, zu groß entpackt, fremde Datei |
| 40 | GPX wird während der Sicherung gelöscht |

### 4.2 Migration und Schutz

- **T-MIG:** Ausgangslagen und Abbruchpunkte aus T-RE-032; zwei Prozesse; gleiches normalisiertes Schema; 001–004 gegen feste Prüfsummen; Zeilen und Inhalte erhalten; Zwischenspeicher geleert.
- **T-GUARD:** jede Spalte aus `table_xinfo` von Referenz und Satz mit echter Wertänderung, mit und ohne rekursive Trigger; `REPLACE` über ID und Ersatzschlüssel auf Referenz, Satz, Route, Ereignis; `UPDATE OR REPLACE`; fremde Route bei Satz, Erzeugerlauf, Referenz, Meldung; alle erlaubten Vorgänge; endgültiges Löschen. Ein eigener Test schlägt an, wenn eine Spalte nicht im Trigger steht.
- **T-LEG-01…11:** Altfälle aus Arch §4.7: beide Fremdschlüssel, Mail vorhanden, `attributing`, Ereignis fehlt, Verknüpfung fehlt, Geometrie fehlt, nur Abweichungen, `routing` ohne Chunks, Referenz gewechselt, behoben trotz Teilprüfung, Setup. Jeweils zweimal ausgeführt.

### 4.3 Laufsteuerung

- **T-STATE-Z1…Z16:** je Übergang Erfolg, falscher Ausgangsstatus, falscher Durchgang, wiederholter Aufruf, falscher Akteur.
- **T-CRASH-C1…C13:** jeweils vor und nach dem Commit:

| Punkt | Commit | Danach zusätzlich geprüft |
|---|---|---|
| C1/C2 | Einreihen, Lease | ein Lauf, höhere Epoche, Oberfläche gegen Cron |
| C3 | Versuch zählen | Abbruch zählt einmal, Warten nicht |
| C4/C5 | Reservierung, Ergebnis | nichts vor C4 gesendet; nach C5 keine zweite Anfrage |
| C6/C7 | Durchgang, Kandidat | alter oder neuer Plan vollständig |
| C8/C9 | Auswertung, Attributionseinheit | eindeutige nächste Phase; Zwischenspeicher passt |
| C10 | Veröffentlichung | mit je einem Fehler in fünf Tabellen |
| C11/C12 | Claim, Versand bestätigt | `unknown`, gleiche Message-ID, keine doppelten `notified` |
| C13 | Referenz bestätigt | alte oder neue Bindung vollständig |

- **T-PUB-01…09:** Dauerfehler je Tabelle (5); Fehler verschwindet nach drei Versuchen; fünf Abstürze ohne Fortschritt; kein Schreibzugriff; dritte Sperre in Folge.
- **T-QUEUE-01…10:** Dauernachschub manueller Prüfungen; wartende manuelle wird zur regulären; defekte Route; 429 eines anderen Hosts; 48 h mit und ohne Fortschritt; 3 s Rest; überfällige Mail; überfällige Sicherung; älter als 24 h; zwei geparkte Läufe, höchstens eine Anfrage; Ausfall 48 h.
- **T-LEASE-01…08:** Uhr erst nach der Sperre; Übernahme in offener Transaktion; Freigabe mit alter Epoche; Verlängern nach Ablauf; Verschachteln; entkommener Kontext; fehlende Zeile; Nutzeraktion ohne Lease.
- **T-RAND:** 200 Folgen aus Slice, Abbruch, Anhalten, Pausieren, manueller Prüfung, Uhrsprung und Umschalten mit festem Startwert. Immer gültig: höchstens ein aktiver Lauf je Route; Veröffentlichung ganz oder gar nicht; Anfragen ≤ Mengen; keine überlappenden Anfragen je Host.
- **T-ROLL:** je Block ab R2a vorige Generation plus voriger Code.

### 4.4 Netz (T-SEND)

| Test | Inhalt |
|---|---|
| 01–03 | fünf Sender gleichzeitig: keine Überlappung, Pause, Tagesmenge |
| 04–06 | hart beendet vor dem ersten Byte, während, nach der Antwort |
| 07–09 | angehalten an denselben Stellen, danach fortgesetzt |
| 10 | erste Anfrage eines Tages, Limit 0, leeres Journal |
| 11 | Reservierung vor, Senden nach Mitternacht |
| 12 | rollende Woche über Tagesgrenzen |
| 13 | Reserve für reguläre Prüfungen |
| 14 | Uhr zurück und weit vor |
| 15 | Namensauflösung, Verbindungsaufbau, tropfende Antwort, großes entpacktes Ergebnis |
| 16 | Restzeit in Millisekunden, nie aufgerundet |
| 17 | Overpass erhält im nächsten Slice den ersten Platz |
| 18 | Sperrdatei nicht verfügbar: kein Senden |
| 19–22 | `Retry-After` als Sekunden und Datum, länger als 24 h; 403 bis zur Freigabe; halb offen; halb offen mit hartem Ende |
| 23–24 | fachlicher Fehler öffnet den Schutzschalter nicht; gemischte Antworten gelten als technisch |
| 25–26 | Fähre; zusammenfallende Punkte |

**T-LOAD-01…09:** Chunkzahl für 64 bis 211 Punkte (7, 7, 8, 9, 11, 13, 15); Aufnahme 9 × 8, 7 × 15, 8 × 15; 52 Wochen **mit dem echten Zeitplaner**; dasselbe mit 5 und 20 % Fehlern, höchster manueller Last, Setup, Ausfall; Prüfabstand 2 Tage; Proben je Route; Attribution mit vier Abweichungen. Feste Rechenbeispiele stehen getrennt davon und beweisen den Zeitplaner nicht.

### 4.5 Geometrie

Sollwerte aus der Konstruktion in Metern. Jeder Fall in **beide** Richtungen; das Ergebnis muss exakt gespiegelt sein.

| Test | Fälle | Sollwert |
|---|---|---|
| T-GEOM-01…14 | sieben Stichfahrten, hinzugefügt und entfallen | 1 Bereich, Länge ± 10 m, wahre Lage im Unsicherheitsbereich |
| 20…27 | Rückweg 20, 23, 24, 24,9 m und 25,1, 26, 30, 40 m in je 100 Lagen | nie / immer, Länge ± 0,1 m |
| 30…35 | seitlich 24; 24,8; 25,0; 25,1; 59; 61 m, je mit 0 und 5 m Längsversatz | 0, 0, 0, `shifted`, `shifted`, `replaced`; Längsversatz ohne Einfluss |
| 36 | 33 m mit anderer, fehlender Straßenklasse | `replaced` |
| 40…46 | zwei Rückwege im Abstand 37 bis 140 m | 2 × 64 m, gleiche Anzahl in beide Richtungen |
| 47, 48 | gegenseitige Stiche bei 700/742 und 700/780 m | 1 / 2, in beide Richtungen gleich |
| 50, 51 | Stich 28 m direkt am Start, am Ende | 56 m, Grenzen in [0, L] |
| 52…57 | rechteckige Umfahrung 31 bis 91 m breit | +62 m; ab 38 m Breite `replaced` |
| 58 | Dreieck 28 m hoch auf 62 m | 0, dokumentierte Grenze |
| 60 | 36 km hin und zurück, Stich nur auf dem Rückweg | 1 bei km 53,0 |
| 61 | Bogen über km 50 | 1 |
| 62, 63 | nur linkes, nur rechtes Randstück | `edge_open`, nichts geschlossen |
| 70…73 | Rundkurs mit 5 m Versatz; Acht mit 3/37 m Punktabstand; rückwärts; anderer Start | 0 / 0 / `replaced` / fehlend und zusätzlich |
| 74 | Plateau 25,1 m mit Rampen | nur das Plateau |
| 75 | dieselbe 800-m-Straße drei- und fünfmal befahren | +1 600 m; ganze Strecke mehrdeutig |
| 76 | verlegte Stichfahrt; früherer Wendepunkt; fehlendes Ende | 2 / 1 / 1 |
| 77 | Versatz mit Stichfahrt darauf | 1 × `replaced` |
| 80…82 | Zickzack ±20, ±10, ±4 m alle 30 m | Hinweis `elongated` / Hinweis / 0 |
| 83 | Zickzack ±5 m alle 3 m | in beide Richtungen gleiche Anzahl, höchstens Hinweis und ein kurzer Bereich |
| 84 | seitliches Rauschen ±0,5 bis ±5 m alle 4 m, je 30 | keine Meldung außer Hinweis |
| 85 | GPX-Rauschen σ 2 und 4 m, je 240 Routen | 0 |
| 86 | gleiche Linie, Punkt um 0 bis 40 m verlegt | `waypoint_shift` ab > 15 m |
| 87 | 0,10,0,10 … gegen sich selbst | 0 |
| 90 | 600 Zufallspaare gegen `AlignmentOracle` (quadratisch, eigene Abstandsrechnung) | gleicher Gewinn auf 10⁻⁹, gleiche Mehrdeutigkeitsmenge |
| 91 | 240 Zufallsrouten mit fünf Änderungsarten | Anzahl, Art, Lage, Länge ± 15 m |
| 92 | größter Abstand mit Fehlerschranke, kurze Spitze zwischen zwei Proben | wahrer Wert innerhalb der Schranke |

- **T-WP-01…08:** 0, 800, 200, 1 000 m ohne Lösung; Acht; Gleichstand mit und ohne gespeicherte Lage; Anfang und Ende fest; 4 000 Zufallsfälle gegen vollständige Suche; Rundkursgrenzen.
- **T-MATCH-01…05:** 3 000 Zufallsfälle; Gleichstand nach ID; zwei Meldungen mit überlappender Unsicherheit bleiben getrennt; Wechsel des Verfahrens.
- **T-SEAM-01…08:** Naht mit Erfolg auf beiden Seiten; fehlendes Mittelstück; Meldung über den Rand; Chunk-Enden 49/51 m auseinander; erster und letzter Abschnitt ausgefallen; doppelte Nahtpunkte.
- **T-PERF-01…10:** Tabelle Arch §6.7, dazu der **vollständige** Slice mit echten Wertobjekten, GPX, JSON, Datenbank und Maildaten; wiederholte Übergröße wird nicht erneut gerechnet.

### 4.6 Ursachensuche

Kleine, kommentierte Testdaten in ebenen Metern. Strecke gegen Strecke: getrennt, kreuzend, berührend, auf einer Geraden mit und ohne Überlappung, entartet. Sollwerte von Hand. Echte Antworten (G4) kommen hinzu, ersetzen nichts.

### 4.7 Mail und Feed (T-MAIL)

01 zwei Auswahlvorgänge am letzten freien Platz · 02 Route wird nach dem Claim gelöscht · 03 Claim übernommen, alter bestätigt nicht · 04 hartes Ende nach Annahme, dreimal · 05 `unclear` sichtbar · 06 Altauftrag ohne Message-ID · 07 technischer Hinweis ohne Lauf, einmal je Tag · 08 Empfänger geändert · 09 `notified` erzeugt keine Mail · 10 Feed-GUID alter und neuer Ereignisse nach Umbenennen, Zustandswechsel, Wiederherstellung.

### 4.8 Browser (T-UI)

Playwright nur in CI, 1 280 und 375 px, Telefon mit **echter Berührung**. Kacheln, JOSM und Mail werden örtlich ersetzt. Der Worker wird im Test Schritt für Schritt ausgelöst.

| Test | Ablauf |
|---|---|
| 01 | Anmelden → Hochladen → Setup über mehrere Slices → Karte ohne Neuladen |
| 02 | Punkt im ersten, mittleren, letzten Teilstück einfügen, ziehen, löschen; Kreuzung |
| 03 | Divergenzen; Bestätigung mit „unbekannter Kartenstand“; widersprüchlich gesperrt |
| 04 | Jetzt prüfen: vollständig, teilweise, technisch gescheitert, gesperrt, abgelehnt wegen Menge |
| 05 | Ebenen und Legende, früherer Stand |
| 06 | Meldung: Zustand, erneut prüfen, gesehen, behoben, Unsicherheitsbereich |
| 07 | JOSM nicht erreichbar |
| 08 | neue Referenz mit Profilwechsel; alte gilt bis zur Bestätigung |
| 09 | ohne Cron: „Weiterarbeiten“; `GET` führt nie Arbeit aus |
| 10 | Tab verborgen und zurück, Verbindung weg, Sitzung abgelaufen |
| 11 | zwei Fenster bestätigen gleichzeitig |
| 12 | Pausieren, Löschen, Papierkorb, Wiederherstellen |
| 13 | Export → Wiederherstellung → Anmelden |
| 14 | unklare und in Quarantäne liegende Mail freigeben oder verwerfen |
| 15 | Cron-Anzeigen |
| 16 | alle Formulare außer Karte ohne JavaScript |

Immer: keine Konsolenfehler, keine Anfrage an fremde Hosts.

---

## 5. Zuordnung der Architekturbefunde

| Befund | Tests |
|---|---|
| ARCH-REVIEW-001 | T-LEG |
| 002 | T-PUB, T-STATE, T-CRASH-C3/C8/C10 |
| 003 | T-STATE, T-RE-003, T-UI-11 |
| 004 | T-QUEUE |
| 005 | T-LEASE, T-SEND-01…09, T-CRASH-C4/C5/C11/C12 |
| 006 | T-CRASH, T-RAND |
| 007 | T-GUARD, T-MIG |
| 008 | T-RE-031, T-RE-004 |
| 009 | T-RE-032, T-MIG, T-GEN-24 |
| 010 | T-GEN, T-RE-012 |
| 011 | T-GEOM-01…14, 90, 91, T-MATCH |
| 012 | T-GEOM-20…87, 92 |
| 013 | T-PERF, T-GEOM-87 |
| 014 | T-WP, T-SEAM |
| 015 | T-RE-005, 010, 029, 035 |
| 016 | T-SEND-10…26, T-RE-008, 011 |
| 017 | T-LOAD |
| 018 | T-RE-014, 015, 016, 025, 033, 034 |
| 019 | T-MAIL, T-RE-022, T-GEN-36 |
| 020 | T-RE-013 |
| 021 | T-RE-023, T-UI |
| 022 | T-CI |
| 023 | T-ROLL, T-LEASE-07 |
| 024 | T-RE-027 |

---

## 6. Überführung aller Proben

| Probe | Ziel und zusätzliche Behauptung |
|---|---|
| `budget`, `cancel`, `probe` | T-RE-008, 003, 004, 035, T-CRASH-C5/C8/C10; normaler Abschluss statt Überspringen |
| `crash`, `finish` | T-CRASH, T-RE-020, 028 mit echtem Prozesswechsel |
| `fault`, `migration`, `legacy` | T-RE-002, 004, 012, 021, 031, 032, T-SEAM (erster und letzter Abschnitt) |
| `geo`, `variants` | T-GEOM, T-RE-006, 010, 029, 030; ungültiges Datum, fehlender Hash |
| `memory`, `stream` | T-RE-018, T-PERF; mit Vergleichslauf |
| `setupfail`, `timeprobe`, `pauses` | T-RE-001 (Auslösung nachgewiesen), 010, 019, 023; jeder Fall einzeln |
| `stale`, `extra`, `old`, `race` | T-RE-005, 008, 009, 011, 014, 016, 033–035, T-SEND-11; `old` auf `bb9db95` |
| `ui`, `page`, `browser.cjs`, `verify.js` | T-UI |

| Versuch aus R0 und Review | Ziel |
|---|---|
| `generations/test.php` | T-GEN |
| `locks/test.py`, `linux.py` | T-SEND-01…09, T-GEN-24, T-LEASE |
| `schema/test.php`, `control-test.py`, Review `db.py` | T-MIG, T-GUARD, T-LEG, T-RE-031 |
| `jobs/progress.py`, Review `model.py` | T-PUB, T-CRASH |
| `quota/fairness.py`, Review `volume.php` | T-QUEUE, T-LOAD |
| `geometry/show.php`, `sweep.php`, `oracle.php`, `fuzz2.php`, `waypoints.php`, Review `geo.php` | T-GEOM, T-WP, T-MATCH |
| `geometry/resources.php` | T-PERF |

---

## 7. Anpassungen an vorhandenen Tests

| Test | Grund | Änderung |
|---|---|---|
| `DbMigratorTest` (2 Tests) | Versionen und Trigger | auf 005 erweitern |
| `ReferenceImmutableTest::testStatusAndNoteOfConfirmedReferenceMayChange` | Notiz ist fest | nur Status darf sich ändern |
| `ReferenceImmutableTest::testConfirmedReferenceCannotBeChanged` (`waypoint_set_id`) | gleicher Wert ist erlaubt | anderen Wert verwenden und den gleichen als erlaubten Fall ergänzen |
| `SchedulerTest::testForceFullCheckAfter28Days`, T-SCHED-05 ff. | Überspringen entfällt | durch „jede Prüfung routet“ ersetzen |
| T-SCHED-02 | verlangte höchstens einen Lauf in `routing` | höchstens eine **Anfrage**; mehrere geparkte Läufe erlaubt |
| Verbrauchstest Fall C | rechnete mit 0 Anfragen | T-LOAD |
| `testChunkDoneCountMatchesDatabase`, `testSetupPassSwitchSurvivesChunkWriteFailure`, `testClosedLoopManualWaypoints` | schwache Behauptung | durch T-RE-020, 001, 006 ersetzen |
| 16 Fälle in `ReferenceImmutableTest` (14) und `RouteManagementTest` (2) | Testdaten legen eine Referenz ohne Setup-Lauf derselben Route an | Testdaten mit Setup-Lauf |

Gemessen auf einer Kopie von `fa5e895` mit dem neuen Entwurf 005 (451 Tests, ohne Generationen): ohne Codeanpassung 64 Fehler und 2 Fehlschläge, mit den drei Anpassungen aus Plan §3 noch 17 und 2. Diese 19 stehen in der Tabelle; sie betreffen `DbMigratorTest` (2), `ReferenceImmutableTest` (14), `RouteManagementTest` (2) und `SchedulerTest` (1). Protokolle: `compat/` im Versuchsordner.

## 8. Freigabekriterien

**Block:** Tests nach §1 rot und grün belegt, Inventar vollständig, frühere Blöcke grün, Rückweg geprüft, PHPStan ohne neue Ausnahmen, eigene Varianten des Prüfers. **Intern gesamt (R13):** keine Ausnahme mehr, alle 35 Kennungen auf einem Commit in allen Umgebungen. **Extern (G1–G5)** getrennt davon, siehe Arch §13; örtliche Tests ersetzen sie nicht und sind auch keine Bedingung für die interne Abnahme.
