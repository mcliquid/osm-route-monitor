> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# OSM Route Monitor – Zielarchitektur nach Re-Audit und Architekturreview

Stand: 2026-12-24 · Fassung 2 (Block R0) · Status: **Entwurf zur unabhängigen Prüfung, nichts davon ist umgesetzt**
Ersetzt Fassung 1 (SHA-256 `72b4f6be…5b88572`). Umsetzung: [REAUDIT_IMPLEMENTATION_PLAN.md](REAUDIT_IMPLEMENTATION_PLAN.md) („Plan“) · Tests: [REAUDIT_TEST_PLAN.md](REAUDIT_TEST_PLAN.md) („Tests“) · Einzelnachweis je Reviewbefund: [ARCHITECTURE_REVIEW_REMEDIATION.md](ARCHITECTURE_REVIEW_REMEDIATION.md)

## 0. Geltung und Belegarten

**Vorrang.** Für alles, was dieses Dokument regelt, gilt es vor [SPECIFICATION.md](SPECIFICATION.md), [ARCHITECTURE.md](ARCHITECTURE.md) und [FEASIBILITY.md](FEASIBILITY.md), sobald R0 abgenommen ist. Für alles andere bleibt die Reihenfolge SPECIFICATION > ARCHITECTURE > FEASIBILITY. Für Testfälle und Freigaben gilt „Tests“, für Reihenfolge und Blockumfang „Plan“. Ein trotzdem gefundener Widerspruch wird nicht still aufgelöst, sondern stoppt den betroffenen Block.

**Belegarten** hinter Aussagen:

| Kennzeichen | Bedeutung |
|---|---|
| **[M]** | im isolierten Prototyp gemessen, nicht in der Anwendung |
| **[B]** | mathematisch oder aus der Konstruktion begründet |
| **[A]** | Entwurfsannahme, noch nicht belegt |
| **[E]** | nur extern belegbar (G1–G5, §13) |

Prototypen, Eingaben und Protokolle liegen außerhalb des Repositorys unter `C:\Users\mc\Documents\osm-route-monitor-r0-experiments\`.

**Produktentscheidungen (verbindlich):** weniger als zehn Routen; Standardabstand 7 Tage; manuelle Prüfung bleibt; kein Überspringen; keine Wiederverwendung von Routingantworten, weder zwischen Läufen noch zwischen Setup-Durchgängen; Rundkurse haben festen Startpunkt und feste Richtung; ein unbekannter gemeinsamer Datenstand darf nach Kennzeichnung bestätigt werden, ein nachweislich widersprüchlicher nicht; technisch ungeprüfte Abschnitte gelten nie als unauffällig.

---

## 1. Ergebnis in Kürze

1. **Datengenerationen statt Dateitausch.** Datenbank und GPX bilden eine vollständige Generation. Welche gilt, steht in einer kleinen, nie ausgetauschten Kontrolldatenbank. Der Wechsel ist genau eine Transaktion. Schema-Upgrade und Wiederherstellung benutzen denselben Weg.
2. **Zwei Sperren mit getrennten Aufgaben.** Die Epoche schützt lokale Schreibzugriffe. Eine prozessgebundene Dateisperre je Host schützt das tatsächliche Senden.
3. **Ein Veröffentlichungspunkt.** Ein Lauf wird in einer Transaktion sichtbar oder gar nicht. Scheitert das dauerhaft, endet er nach genau fünf Versuchen gesperrt mit Diagnose.
4. **Kein Überspringen, keine Wiederverwendung.** Dafür eine technisch durchgesetzte Tages- und Wochenmenge mit Vorrang für reguläre Prüfungen.
5. **Ein Geometrieverfahren** mit echten Längen, sichtbarer Unsicherheit und harten Aufwandsgrenzen.

Was ausdrücklich **nicht** zugesagt wird: genau einmalige Anfragen oder Mails, Zustellung, Schutz bei Stromausfall, ein einheitlicher Kartenstand bei BRouter.

---

## 2. Datengenerationen, Sicherung, Wiederherstellung

### 2.1 Aufbau

```
data/
  control.sqlite              Kontrolldatenbank, wird nie ausgetauscht oder wiederhergestellt
  gate.lock                   Zugangssperre (geteilt = normaler Aufruf, exklusiv = Umschalten)
  send-<host>.lock            Sendesperre je Host, auch „mail“ (§3.3)
  generations/<id>/           app.sqlite · gpx/<route>/<sha256>.gpx · manifest.json
  incoming/                   hochgeladene Sicherung, noch ungeprüft
  backups/                    *.zip, gleiches Format wie Export
  app.sqlite, gpx/            nur Altinstallation: Generation „legacy“ mit leerem Pfad
```

`<id>` = UTC-Zeit plus 8 Zufallsbytes. Dieselbe Kennung steht im Verzeichnisnamen, in `control.generations` und in `generation_meta` **in** der Datenbank. Weichen sie voneinander ab, wird die Generation nicht geöffnet.

Eine separate SQLite-Kontrolldatei ist die einfachste ausreichende Lösung: Sie liefert atomare, dauerhafte Auswahl mit vorhandener Technik. Verworfen: Umbenennen mehrerer Verzeichnisse (im Review nach dem zweiten Schritt gemischter Stand), symbolischer Link (auf Shared Hosting und Windows nicht verlässlich), Zeigerdatei (kein gemeinsamer Commit mit Versandjournal und Kontingent).

### 2.2 Kontrolldatenbank

Vollständiges SQL im Plan, Anhang B.

| Tabelle | Inhalt |
|---|---|
| `state` | eine Zeile: aktive und vorige Generation, Folgenummer `seq`, `drain_until` |
| `generations` | Kennung, Pfad, Status, Herkunft, `base_seq`; Teilindex erlaubt nur eine aktive |
| `external_requests` | Journal jeder Anfrage; zugleich Grundlage aller Kontingente (§7) |
| `host_state` | frühester nächster Aufruf, Schutzschalter je Host |
| `mail_journal` | Message-ID, Ausgang je Versuch |
| `login_attempts` | damit auch die Wiederherstellungsseite Fehlversuche begrenzt |
| `incidents` | Störungen, die in der Anwendungsdatenbank nicht gespeichert werden können |

Es gibt **keine** gemeinsame Transaktion über beide Datenbanken und kein `ATTACH`. Für Anfragen und Versand ist die Kontrolldatenbank maßgeblich, für fachliche Ergebnisse die Generation. Ein Abbruch dazwischen hinterlässt höchstens eine Anfrage ohne verwertetes Ergebnis; sie zählt trotzdem.

### 2.3 Zugang aller Einstiege

Gilt für Oberfläche, JSON, Cron, Feed, Export, Hosting-Prüfung und Werkzeuge:

```
gate.lock geteilt, nicht wartend      belegt  -> 503, Retry-After 5
control.sqlite öffnen, nie anlegen    fehlt   -> Wiederherstellungsseite bzw. 503
drain_until > jetzt                           -> 503
aktive Generation lesen, app.sqlite öffnen, nie anlegen
generation_meta.id == aktive Kennung  sonst   -> Wiederherstellungsseite bzw. 503
… Aufruf …                            Sperre bis zum Ende des Aufrufs halten
```

Eine leere Datenbank entsteht nur durch die ausdrückliche Ersteinrichtung, wenn weder `control.sqlite` noch `app.sqlite` noch `generations/` existiert. Fehlt die aktive Generation, wird **nicht** still auf die vorige gewechselt; der Nutzer wählt.

### 2.4 Aufbau einer Generation

1. Quelle prüfen: ZIP-Einträge (nur erwartete Namen, keine Duplikate, keine Pfadangaben, Anzahl, entpackte Größe, freier Platz), Manifest, SHA-256 je Datei, SQLite-Kopf, `integrity_check`, `foreign_key_check`, erwartete Tabellen und Trigger. Fremde Begleitdateien (`-wal`, `-journal`) führen zur Ablehnung.
2. `building` in `control.generations` eintragen, mit `base_seq = state.seq`.
3. Datenbank mit `VACUUM INTO`, GPX als temporäre Datei, `fsync`, Umbenennen.
4. Schema auf der **Kopie** migrieren (§5).
5. Bereinigen in einer Transaktion: neue Kennung; Lease leer und Epoche +1; aktive Läufe `cancelled`; Setup-Routen auf den Status davor; fällige Termine über den Tag verteilt.
6. Manifest schreiben, alles erneut prüfen, Status `ready`.

Die aktive Generation wird dabei nur gelesen.

### 2.5 Umschalten

```
drain_until = jetzt + 60 s          # neue Aufrufe weichen aus, verfällt von selbst
gate.lock exklusiv, höchstens 30 s  # wartet auf laufende Aufrufe, sonst „bitte erneut versuchen“
base_seq == state.seq ?             # sonst abgelehnt: seit dem Aufbau wurde umgeschaltet
Mails gegen mail_journal abgleichen (§2.7); Generation erneut prüfen
EINE Transaktion in control: alte -> retired, neue -> active, previous, seq + 1, drain_until = 0
```

Der `base_seq`-Vergleich war nötig, weil im Versuch zwei gleichzeitig vorbereitete Generationen sonst nacheinander beide aktiv wurden **[M]**. Vor dem Umschalten gilt ausschließlich der alte Stand, danach ausschließlich der neue. Wiederholen ist folgenlos.

### 2.6 Schutz vor alten Prozessen

- Jeder Aufruf hält die geteilte Sperre bis zum Ende. Solange ein alter Worker lebt, kann nicht umgeschaltet werden; stirbt er, gibt das Betriebssystem die Sperre frei.
- Ein alter Prozess hat nur die Verbindung zu seiner Generation und kann die neue nicht beschreiben **[M]**.
- **Altinstallation:** Der Code vor R2 kennt `gate.lock` nicht. Beim ersten Übergang hält eine Verbindung `BEGIN IMMEDIATE` auf der alten Datenbank, während eine zweite mit `VACUUM INTO` liest **[M, auch Linux]**. Danach wird `locks.worker` dort dauerhaft belegt, sodass alter Code nicht mehr arbeitet.

### 2.7 Mail, Kontingent und Retry-After nach einer Wiederherstellung

| Zustand in der Sicherung | Journal | Ergebnis |
|---|---|---|
| `pending`/`claimed` | angenommen | `sent` |
| `pending`/`claimed` | unbekannter Ausgang oder kein Eintrag | `quarantined`; der Nutzer gibt frei oder verwirft |
| `sent` | beliebig | bleibt `sent` |

Kontingente, Sperrzeiten und Schutzschalter liegen in der Kontrolldatenbank und werden von einer Wiederherstellung nicht berührt.

**Kontrolldatenbank verloren oder neuer Server:** alle offenen Mails in Quarantäne. Als Verbrauch wird rückwärts ab heute je Tag das volle Tageslimit gebucht, bis das Wochenlimit erreicht ist. Das ist eine obere Schranke für jede Vorgeschichte, die die Limits eingehalten hat **[B]**. Retry-After ist dann unbekannt; deshalb frühestens nach 24 h senden.

### 2.8 Sicherung

- Täglich und vor jedem Umschalten. Ein Format für Tagessicherung, Export und Wiederherstellung: ZIP mit Datenbank, allen GPX-Dateien und Manifest (Schema-Version, Kennung, Zeilenzahlen und Prüfsummen zum Zeitpunkt der Sicherung).
- GPX-Dateien werden vor dem Datenbankeintrag geschrieben und nur vom Wartungsschritt gelöscht, frühestens 24 h nachdem kein Eintrag mehr auf sie verweist. Eine Sicherung kann daher keine Datei verlieren, auf die ihr Schnappschuss zeigt.
- Fertig ist eine Sicherung erst nach erneutem Öffnen und Prüfen. Vorher heißt sie `.part`.
- Fehlt eine GPX-Datei schon im Bestand, entsteht eine als **unvollständig** gekennzeichnete Sicherung mit Störungsmeldung. Sie verdrängt nie die letzte vollständige. Wiederherstellen verlangt die ausdrückliche Bestätigung der genannten Routen; diese sind danach pausiert.
- Rotation 14 täglich, 8 wöchentlich, nie die letzte vollständige.
- Alte Generationen werden frühestens nach 7 Tagen und nie als aktive, vorige oder `ready` gelöscht. Abgebrochenes Löschen wird fortgesetzt.

### 2.9 Reichweite der Zusagen

| Ereignis | Aussage |
|---|---|
| Prozessabbruch | alter oder neuer Stand vollständig, an 19 Abbruchpunkten mit echtem Beenden des Prozesses geprüft **[M]** |
| `SQLITE_FULL`, beschädigte oder unvollständige Quelle | alter Stand bleibt aktiv **[M]** |
| physisch volle Platte | gleiches Verhalten erwartet, nicht geprüft **[A]** |
| Absturz des Betriebssystems, Stromausfall | **keine Zusage**. PHP kann Verzeichniseinträge nicht sicher auf den Datenträger schreiben. Schutz ist die heruntergeladene Sicherung |
| Sperren und Umbenennen bei ALL-INKL | **[E]** G1 |

---

## 3. Sperren, Fencing, externe Wirkungen

### 3.1 Was welche Sperre leistet

| Vorgang | Belastbare Aussage |
|---|---|
| Lokale Änderung | atomar innerhalb **einer** Datenbank |
| Veröffentlichung | je Lauf höchstens einmal sichtbar |
| Reservierung | jede gesendete Anfrage wurde vorher gezählt |
| Tatsächliches Senden | je Host nie zwei zugleich, solange die Dateisperre funktioniert |
| Erfolg beim Anbieter | unbekannt, wenn der Prozess vor dem Speichern endet |
| Mailauftrag | genau ein Auftrag je Lauf |
| Annahme durch `mail()` | null bis drei Versuche mit derselben Message-ID |
| Zustellung | keine Aussage |

### 3.2 Lease und `WorkerTx`

Eine Zeile `worker` in der Generation, `epoch` steigt bei jeder Übernahme, die Zeile wird nie gelöscht.

```
WorkerTx.run(token, f):
  BEGIN IMMEDIATE                              # erst sperren, dann die Uhr lesen
  now = Clock.now()
  UPDATE locks SET expires_at=now+90s WHERE name='worker' AND owner=? AND epoch=? AND expires_at>now
  0 Zeilen -> ROLLBACK, LeaseLost
  f(context); COMMIT; context ist danach ungültig
```

- `release` und `renew` wirken nur mit eigenem `owner` **und** eigener `epoch`, auch in `finally`.
- Kein Verschachteln: `WorkerTx` in offener `WorkerTx` ist ein Programmierfehler mit eigener Exception.
- Repositories nehmen für Laufdaten nur `WorkerContext` an. Er ist nach dem Commit gesperrt, damit er nicht entkommen kann.
- Wartet ein Prozess auf die Schreibsperre, kann er blockieren; eine sofortige 204-Antwort wird nicht zugesagt.
- Nutzeraktionen laufen ohne Lease in `UserTx` (`BEGIN IMMEDIATE`) und beenden einen aktiven Lauf über dieselbe Klasse `RunTransitions`.

### 3.3 Sendesperre je Host

`flock(LOCK_EX|LOCK_NB)` auf `send-<host>.lock`, gehalten **von der letzten Prüfung bis zum gespeicherten Ausgang**. Cron, Oberfläche und Hosting-Prüfung nutzen denselben Weg `PoliteHttp::send()`; einen anderen gibt es nicht.

```
Sperre nehmen           belegt -> Einheit zurückstellen, kein Warten
control BEGIN IMMEDIATE
  alte Zeilen 'sending' dieses Hosts -> 'unknown', not_before = jetzt + Quarantäne
  Uhr mehr als 5 min zurückgestellt?  -> ablehnen, Störung
  Schutzschalter, not_before, Mindestpause ab ENDE der letzten Anfrage
  Tagesmenge, Wochenmenge, Reserve (§7), höchstens 3 Versuche je Einheit
  INSERT external_requests state='sending'
COMMIT
Lease noch gültig und genug Restzeit?   nein -> 'cancelled_before_send', zählt trotzdem
senden
control: Ausgang ok | functional | technical, Pause, Retry-After, Schutzschalter
Sperre freigeben
```

Weil „sending“ nur bei gehaltener Sperre existiert, beweist eine solche Zeile beim nächsten Halter, dass der vorige Prozess tot ist. Es gibt **keine** Übernahme wegen Zeitablauf. Reihenfolge der Sperren immer: Zugang → Sendesperre → Kontroll-Transaktion. Während des Sendens ist keine Datenbanktransaktion offen.

| Lage | Verhalten | Beleg |
|---|---|---|
| fünf Sender gleichzeitig | 97 Anfragen, keine Überlappung, kleinster Abstand über der Pause | **[M]** |
| Prozess hart beendet (vor, während, nach der Anfrage) | Zeile `unknown`, zählt, Nachfolger wartet die volle Quarantäne | **[M]** |
| Prozess angehalten | andere senden nichts; nach Fortsetzen beendet er zuerst. Das kostet Verfügbarkeit | **[M]** |
| Hoster unterstützt die Sperre nicht | keine Freigabe für dieses Hosting | **[E]** G1 |

Quarantäne: 60 s, bei Overpass 120 s. Ob der Anbieter eine abgebrochene Anfrage noch bearbeitet, ist nicht feststellbar.

### 3.4 Zeitbudget

| Größe | Wert |
|---|---|
| weiches Ende (`cron.time_budget_s`), danach kein Start | 20 s, Oberfläche 15 s |
| hartes Ziel (`cron.hard_limit_s`) | 28 s **[A]**, Wert erst nach G1/G3 |
| Reserve für Auswerten und Speichern | 3 s |
| Mindestrest zum Start | BRouter 8 s, Kachelprobe und OSM-API 5 s, Overpass 22 s |
| `cron.lease_s` | 90 s, Prüfung beim Start: ≥ hartes Ziel + 30 s |

Zeitlimit einer Anfrage = min(Host-Limit, Rest bis zum harten Ziel − Reserve), in Millisekunden, abgerundet. Innerhalb des Prozesses zählt die monotone Uhr, gespeicherte Fristen sind UTC. Overpass passt nur an den Anfang eines Slices; eine zurückgestellte Einheit erhält deshalb im nächsten Slice den ersten Platz. `overpass.timeout_s` sinkt von 60 auf 20, sonst könnte die Abfrage auf dem Zielhosting nie starten. Reicht das nicht, ist die Ursache `unknown`.

Größte Antwort (entpackt): BRouter 8 MiB, Overpass 16 MiB auf Datei gestreamt, OSM-API 1 MiB, sonst 64 KiB. Eine harte Betriebssystempause kann jede dieser Fristen überschreiten; dafür gilt der Abbruchpfad.

### 3.5 Antwort, Schutzschalter, Wiederholung

- `functional` (bestätigter Routingfehler) zählt **nicht** als Ausfall des Hosts.
- 429 und 503 sperren den Host bis `Retry-After`, auch über 24 h hinaus; es wird nie früher gesendet. 403 sperrt bis zur Freigabe durch den Nutzer.
- Halb offen: genau eine Anfrage, in derselben Transaktion markiert. Endet der Prozess, gilt sie als gescheitert.
- Kachelproben und Routing teilen Sperre, Pause und Schutzschalter des Hosts, haben aber getrennte Mengen.

---

## 4. Zustände eines Laufs

### 4.1 Status

`queued → probing → routing → comparing → attributing → publishing → completed`; Enden außerdem `failed_technical`, `cancelled`, `blocked`. `skipped_unchanged` ist nur noch lesbar.

- `publishing`: Auswertung liegt vollständig vor, es fehlt nur die Veröffentlichung.
- `blocked`: automatisch nicht fortsetzbar, Diagnose vorhanden, Route wieder frei.

### 4.2 Fortschritt und Ende

- Fortschritt ist nur eine **neu** abgeschlossene Einheit (Kachel, Profil, Chunk, Attribution, Changeset) oder ein einmaliger Phasen- oder Durchgangswechsel. Er erhöht `progress_seq` und setzt `tries_since_progress` auf 0.
- `tries_since_progress` steigt in eigener Transaktion **vor** jedem Schritt. Fünf Versuche sind erlaubt; der sechste Eintritt arbeitet nicht mehr, sondern sperrt. Geplantes Warten nimmt den Versuch zurück.
- `last_progress_at`, `phase_started_at`, `wait_started_at`, `next_attempt_at` sind getrennte Spalten. Wartefristen zählen ab dem ersten Warten und werden nicht neu begonnen.
- Höchstalter 48 h ab `started_at`, `probing` höchstens 1 h, `attributing` höchstens `wait_hours`.

**Warum das endet [B]:** Einheiten und Phasen sind endlich, höchstens drei Durchgänge, je Fortschritt höchstens fünf Versuche, dazu das Höchstalter. Die Phase `publishing` verhindert, dass eine erfolgreiche Neuauswertung den Zähler zurücksetzt.

### 4.3 Übergänge

Akteur W = Worker mit `WorkerTx`, N = Nutzer mit `UserTx`. Jede Zeile ist eine Transaktion, bedingt auf Status, Durchgang und `progress_seq`. Null Zeilen → `StaleRun`, keine weitere Wirkung. „Vorher/nachher“ beschreibt den Abbruch unmittelbar vor bzw. nach dem Commit.

| # | Von → nach | Akteur | Voraussetzung | Gespeichert | Vorher / nachher | Erneuter Aufruf |
|---|---|---|---|---|---|---|
| Z1 | – → `queued` | W, N | Route aktiv, kein aktiver Lauf, Menge ausreichend (nur manuell/Setup) | Lauf, manueller Zähler, Eingabestand (Satz, Referenz, Profil, Plan-Hash) | nichts / Lauf vorhanden | „läuft bereits“ |
| Z2 | `queued` → `probing` | W | Eingabestand unverändert | `started_at`, Probenzeilen | bleibt / weiter | `StaleRun` |
| Z3 | `probing` → `probing` | W | fällige Probe | Ergebnis **einer** Probe | wiederholt / nächste Probe | keine Wirkung |
| Z4 | `probing` → `routing` | W | alle Proben fertig oder 1 h vorbei | alle Chunks des Plans | wiederholt / Plan vollständig | `StaleRun` |
| Z5 | `routing` → `routing` | W | fälliger Chunk | Ergebnis **eines** Chunks | Anfrage zählt, Wiederholung / keine Wiederholung | keine Wirkung |
| Z6 | `routing` → `comparing` | W | alle Chunks abgeschlossen, mindestens einer fachlich | – | wiederholt / weiter | `StaleRun` |
| Z7 | `routing` → `failed_technical` | W | alle technisch gescheitert, Plan leer oder widersprüchlich, 48 h | Ende, Folgetermin | wiederholt / beendet | gleicher Endstand |
| Z8 | `comparing` → `attributing` \| `publishing` | W | – | Abweichungen, Umfang, Konsistenz, Attributionen | wiederholt / Ergebnis liegt vor | `StaleRun` |
| Z9 | `attributing` → `attributing` | W | fällige Einheit | Ergebnis einer Abfrage oder einer Changeset-ID | wiederholt / nächste | keine Wirkung |
| Z10 | `attributing` → `publishing` | W | alles fertig, Frist vorbei oder 5 Versuche (dann Ursache `unknown`) | – | wiederholt / weiter | `StaleRun` |
| Z11 | `publishing` → `completed` | W | Route aktiv, Referenz unverändert | Meldungen, Ereignisse mit Schnappschuss, Termin, höchstens ein Mailauftrag, Ergebnis | **nichts** sichtbar / alles sichtbar | `AlreadyDone` |
| Z12 | aktiv → `blocked` | W | sechster Eintritt | nur die Laufzeile und ein Eintrag in `control.incidents` | wiederholt / Route frei | keine Wirkung |
| Z13 | aktiv → `cancelled` | N | Pausieren, Löschen, Referenz bestätigen | Laufende und Routenänderung gemeinsam | alles alt / alles neu | keine Wirkung |
| Z14 | Setup `comparing` → `routing` | W | weiterer Durchgang nötig, höchstens 3 | Satz, Durchgang +1, **alle** Chunks neu | alter Durchgang / neuer vollständig | `StaleRun` |
| Z15 | Setup `comparing` → `completed` | W | alle Chunks `done`, Daten nicht widersprüchlich | Kandidat und Routenstatus | kein Kandidat / beides | `AlreadyDone` |
| Z16 | Setup `comparing` → `routing` (Neustart) | W | Daten widersprüchlich, `data_restarts` = 0 | Durchgang 0, alle Chunks neu | wie Z14 | `StaleRun` |

`publishing` plant die Meldungen gegen den **jetzigen** Zustand. Akzeptiert der Nutzer eine Meldung während der Ursachensuche, wird nicht abgebrochen. Entsteht dadurch neuer Analysebedarf, wird mit Ursache `unknown` veröffentlicht, nicht zurückgesprungen.

### 4.4 Dauerhaft scheiternde Veröffentlichung

`blocked` schreibt keine Routenzeile, weil gerade sie defekt sein kann. Der nächste Versuch wird **abgeleitet**: frühestens 24 h nach dem letzten `blocked`; nach drei aufeinanderfolgenden startet nichts mehr automatisch, die Übersicht verlangt eine Entscheidung. Geprüft mit Dauerfehlern in fünf Tabellen: je genau fünf Versuche, keine Teilveröffentlichung, die andere Route unberührt, Folgeläufe nach rund 1 und 2 Tagen **[M]**.

Ist gar keine Datenbank beschreibbar: 503 und Eintrag im Fehlerprotokoll des Servers. Fortschritt wird dann nicht zugesagt.

### 4.5 Setup und Kandidat

- Kandidat und aktive Referenz bestehen nebeneinander. `check_runs.route_status_before` merkt den Status vor dem Setup; Abbruch und Scheitern stellen ihn wieder her (`setup_failed`, wenn es keine Referenz gibt). Das geplante Profil steht im Kandidaten, nicht in der Route, bis bestätigt wird.
- Ein Setup mit einem nicht abgeschlossenen Chunk liefert keinen Kandidaten.
- Bestätigen prüft in **einer** Transaktion: Status `candidate`, GPX-Prüfsumme, Satz, Profil, lückenlose Chunkfolge, Konsistenz nicht `contradictory`, Zustimmung bei `unknown`. Danach Referenz, alte Referenz `superseded`, alte Meldungen, Termin, aktiver Lauf `cancelled`.

### 4.6 Reihenfolge und Fairness

Höchstens eine Anfrage zugleich; mehrere geparkte Läufe sind zulässig. Auswahl je Schritt:

1. Mail, die länger als 10 min wartet, zuerst; danach
2. Läufe, die länger als 24 h warten; danach
3. der begonnene Lauf, solange er in den letzten 30 min Fortschritt hatte; danach
4. manuell und Setup vor geplant, jeweils nach `queued_at`.

Eine zurückgestellte oder gescheiterte Einheit ist für den Rest des Slices ausgeschlossen. Fehlt nur Zeit, endet der Slice. Ist die Sicherung mehr als 2 h überfällig, gehört ihr jeder zweite Slice.

**Eigener neuer Befund (R0-NEU-1).** Eine manuelle Prüfung, die auf Kontingent wartet, blockierte in der ersten Simulation die regulären Prüfungen aller Routen: in 26 Wochen keine einzige. Deshalb gilt: Manuelle Prüfungen und Setups werden nur angenommen, wenn ihre ganze Menge frei ist, sonst sofort abgelehnt. Wird die reguläre Prüfung fällig, während eine manuelle wartet, wird diese zur regulären. Danach betrug der größte Abstand zwischen zwei Prüfungen 7,15 Tage, bei 48 h Ausfall 8,99 Tage **[M, Simulation]**.

### 4.7 Altläufe (AUDIT-028)

Läuft einmalig auf der Kopie beim Upgrade (§5), vor dem ersten neuen Worker. Es wird **nichts gelöscht**.

| Klasse | Erkennung | Ergebnis |
|---|---|---|
| unsichtbar | keine Meldung und kein Ereignis verweist auf den Lauf | `cancelled`, neue Prüfung fällig |
| rekonstruierbar | Referenz aktuell, Umfang bewiesen, jede Abweichung hat genau eine Meldung mit einem Ereignis dieses Laufs | `completed`, Publikation `legacy`; fehlender Termin und fehlender Mailauftrag aus den **vorhandenen** Ereignissen; alle IDs bleiben |
| mehrdeutig | alles andere mit sichtbarer Spur | `blocked` mit Grund, volle neue Prüfung |
| überholt | Referenz gewechselt oder Route nicht aktiv | `cancelled` |
| Setup | `trigger='setup'` | `cancelled`, Setup neu starten |

Jede Entscheidung steht mit dem früheren Zeileninhalt in `repair_log`. Zehn Altfälle einschließlich beider Fremdschlüssel geprüft, Wiederholung folgenlos **[M]**.

---

## 5. Schema und Migration

001–004 bleiben bytegleich. SQL von 005 im Plan, Anhang A; es ist Entwurf und wurde nur auf isolierten Dateien ausgeführt.

### 5.1 Ablauf

Migriert wird nie die aktive Datenbank, sondern eine Kopie (§2.4). Scheitert ein Schritt, bleibt der alte Stand aktiv. Prüfsummen aller Migrationsdateien werden verglichen. Je Version eine Transaktion; Version wird unter Sperre neu gelesen. 005 läuft mit `foreign_keys=OFF` und endet mit `foreign_key_check`, weil Tabellen neu aufgebaut werden.

**Dubletten vor 004** in derselben Transaktion: Es bleibt die Zeile mit der Reihenfolge `sent`, `pending`, `failed`, `suppressed`, dann kleinste ID. Die übrigen wandern vollständig nach `notification_duplicates` und verschwinden mit der Route. Ein gescheiterter Auftrag wird nicht wiederbelebt. Die bessere Einstufung von `pending` vor `suppressed` verhindert, dass ein fälliger Auftrag stillgelegt wird.

Geprüft: leer, 003, 003 mit fünf Dublettenmustern, Abbruch an fünf Punkten, zwei Prozesse gleichzeitig; immer gleiches Endschema **[M]**.

### 5.2 Schutzregeln

| Regel | Umsetzung |
|---|---|
| Bestätigte Referenz vollständig unveränderlich, einzig `confirmed → superseded` | Trigger nennt **jede** Spalte; ein Test vergleicht mit `table_xinfo` und schlägt bei neuen Spalten an |
| Kein Austausch über `REPLACE` | `BEFORE INSERT`-Trigger auf Referenz, Satz, Route und Ereignis, auch für alternative Schlüssel; IDs unveränderlich |
| Satz, GPX-Felder und `is_loop` nach Bestätigung fest | Trigger; gleicher Wert erlaubt |
| Zugehörigkeit | zusammengesetzte Fremdschlüssel (Route, Satz) und (Route, Referenz); Trigger für Erzeugerlauf, Meldungen und aktuelle Referenz |
| Referenz entsteht nur als Kandidat | Trigger |
| Bestätigung | Trigger: nicht widersprüchlich, bei `unknown` mit Zustimmung, gleiche GPX-Prüfsumme |
| Veröffentlichter Lauf, Ereignis mit Schnappschuss, Mailinhalt | Trigger |
| `clean` nur bei vollem Umfang | `CHECK` |
| Unbekannt ist speicherbar | `engine_version`, `distance_m`, `score` dürfen `NULL` sein |

142 Einzelprüfungen, jeweils mit und ohne rekursive Trigger, einschließlich aller erlaubten Vorgänge und des endgültigen Löschens **[M]**. Eine Verbindung mit Schreibrecht kann Trigger löschen; der Schutz richtet sich gegen Programmfehler, nicht gegen Angreifer.

### 5.3 Umfang bei Altdaten

`full` nur, wenn alles gilt: Indizes und Punktgrenzen genau wie im Plan der Referenz; gleicher Satz; alle `done`; jede Geometrie dekodierbar mit ≥ 2 Punkten; Enden ≤ 500 m am Stützpunkt; Nahtstellen ≤ 50 m; Plan reicht bis zum letzten Punkt. Sonst `partial`, `none` oder `unknown`. Eine passende Zeilenzahl beweist nichts. Elf Fälle geprüft, darunter Index 93 und fehlende Geometrie **[M]**.

Altläufe tragen `publication = 'legacy'`. Einen Altstand mit `unknown` zeigt die Oberfläche nur als „früherer Stand, Vollständigkeit nicht belegt“ mit Datum, ohne Download als aktuelles Routing.

### 5.4 Rückweg

Ab R2 sind Datenformate dauerhaft geändert; Code allein zurückzunehmen genügt nicht. Rückweg ist immer: vorige Generation aktivieren **und** den dazu passenden Code einspielen. Gesendete Anfragen und Mails bleiben geschehen.

---

## 6. Geometrievergleich

### 6.1 Zuordnung

Beide Linien werden in ebene Meter projiziert und alle 10 m abgetastet; der Endpunkt bleibt erhalten. Ein Paar (i, j) ist zulässig, wenn der **seitliche** Abstand ≤ `T` = 25 m ist und Ein- oder Ausfahrtsrichtung zusammenpassen (Skalarprodukt > 0, 90° ausgeschlossen). Seitlicher Abstand = kleinster Abstand zu den beiden halben Nachbarschritten, in beide Richtungen gemessen. Damit entscheidet die zufällige Lage der Abtastpunkte nicht mehr.

Gesucht wird die streng steigende Kette mit größtem Gewinn Σ(2 − d²/T²). Zeilenweise Bearbeitung mit Fenwick-Baum liefert das Optimum **[B]**; 600 Zufallspaare gegen eine unabhängige vollständige Rechnung: größte Abweichung 5,7 · 10⁻¹⁴, 108 459 Knoten der Mehrdeutigkeitsmenge ohne Fehler **[M]**.

Gerechnet wird immer in einer festen Reihenfolge der beiden Linien. Vertauschen ergibt deshalb exakt das gespiegelte Ergebnis **[B, M]**.

### 6.2 Von der Kette zur Abweichung

1. Jedem Paar werden echte Bogenlängen zugeordnet (Lotfuß auf der Gegenlinie).
2. Lücke: mehr als 30 m ohne Partner auf einer Seite; Anfang und Ende zählen mit, Grenzen liegen immer in [0, L].
3. Zwei Lücken werden vereinigt, wenn dazwischen auf **einer der beiden** Linien weniger als 50 m zugeordnet sind.
4. Ränder werden erweitert, solange der seitliche Abstand über 12 m liegt.
5. Länge: Differenz der echten Bogenlängen zwischen Ankern bis zu drei Paaren außerhalb. Gemeldet ab 50 m.

| Art | Bedingung (fehlend `m`, zusätzlich `a`) |
|---|---|
| `added` | `m` ≤ 15 m und zusätzliche Länge ≥ 50 m |
| `missing` | `a` ≤ 15 m und fehlende Länge ≥ 50 m |
| `shifted` | sonst, Abstand ≤ 60 m, Längenänderung ≤ max(30 m, 5 %), lückenlos bei 60 m zuordenbar, gleiche **bekannte** Straßenklasse |
| `replaced` | alles andere |
| `elongated` | keine Lücke, aber innerhalb von 500 m mindestens 50 m Längenänderung; nur Hinweis `minor`, nie Mail, nicht beim GPX-Vergleich |

`shifted` → `kind = geometry_shift`, die übrigen → `detour`. Fehlt die Straßenklasse auf einer Seite, gilt sie nicht als gleich.

Der größte Abstand wird stichprobenartig mit Fehlerschranke bestimmt; ist die Schranke > 0, zeigt die Oberfläche „mindestens“, und die 60-m-Grenze gilt erst, wenn sie auch mit Schranke eingehalten ist.

### 6.3 Mehrdeutigkeit

Vorwärts- und Rückwärtsoptimum ergeben alle Paare, die auf einer Kette mit höchstens 1,0 Gewinnverlust liegen. Daraus entstehen Bereiche möglicher Lagen, jeder für sich verwirklichbar. Getrennte Möglichkeiten bleiben getrennt; Bereiche, die nur zu einer anderen Meldung gehören, werden entfernt. Höchstens fünf werden gespeichert, darüber „Lage nicht bestimmbar“.

Anzeige: „zwischen km 49,0 und 50,1“. Die Ursachensuche nutzt den ganzen Bereich. Die Wiedererkennung nutzt ihn nur zum Zulassen eines Paars; zwei Meldungen fallen dadurch nie zusammen, weil jede höchstens einem Befund zugeordnet wird.

### 6.4 Wiedererkennung von Meldungen

Eins-zu-eins-Zuordnung mit größter Anzahl, dann kleinsten Kosten, dann kleinster ID. 3 000 Zufallsfälle gegen vollständige Suche ohne Fehler, 120 × 120 in 0,01 s **[M]**. Beim Wechsel von `compare_version` wird eine nicht wiedergefundene alte Meldung mit Grund „Verfahren geändert“ geschlossen, ohne Mail „behoben“.

### 6.5 Pflichtpunkte

Für jeden Stützpunkt werden alle örtlichen Abstandsminima als Kandidaten gebildet. Eine geschichtete Rechnung wählt in **jeder** Schicht genau einen mit streng steigender Position; erster und letzter Punkt sind fest. Gibt es keinen Weg, wird mit Nennung des Punkts abgelehnt. Bei Gleichstand gilt die gespeicherte Position, sonst wählt der Nutzer. 4 000 Zufallsfälle gegen vollständige Suche ohne Fehler **[M]**.

- Rundkurs wird **nur** am GPX bestimmt: Abstand Start–Ziel ≤ 300 m **und** Länge > 1 000 m. Vorhandene Werte bestätigter Routen bleiben.
- Zusätzlich gilt weiterhin: weicht der Abstand Stützpunkt–Linie um mehr als 15 m von der Referenz ab, entsteht `waypoint_shift`, auch wenn die Linien gleich sind.

### 6.6 Teilprüfung und Nahtstellen

Verglichen wird je zusammenhängendem Bereich erfolgreicher Chunks. Nahtpunkte zählen einmal; liegen zwei Chunk-Enden > 50 m auseinander, ist der Bereich dort getrennt. Über eine Lücke wird nichts verbunden. Positionen auf der aktuellen Linie gelten nur innerhalb des Bereichs und tragen dessen Nummer. Alles innerhalb von 100 m um einen offenen Rand ist `edge_open`: Dort wird weder eine Meldung geschlossen noch „unauffällig“ behauptet.

### 6.7 Grenzen

| Grenze | Wert | Zweck |
|---|---|---|
| besuchte Kandidaten `V` | 8 000 000 je Vergleich | wird vor der Abstandsrechnung gezählt |
| zulässige Paare `K` | 1 000 000 | Speicher |
| Zeilenbreite | 2 000 | entartete Knäuel |
| Speicher vor Beginn | Schätzung gegen `memory_limit` − 24 MB | Abbruch vor dem Absturz |

Überschreitung → `COMPARE_TOO_LARGE`, technischer Abbruch, nie „unauffällig“. Der Eingabe-Hash steht in `compare_refusals`; dieselbe Eingabe wird nicht erneut gerechnet. Vor der Ablehnung wird einmal ohne den punktgleichen Anfang und Schluss gerechnet; das erhält das Optimum **[B]**.

Gemessen mit `memory_limit=128M`, je ein frischer Prozess, einschließlich gehaltener Punktobjekte, JSON und 6 MB Text, **nicht** in der Anwendung **[M]**:

| Fall | Zeit | Spitze | Ergebnis |
|---|---:|---:|---|
| 312 km, 10 Stichfahrten | 0,78 s | 64 MB | 10 × `added` |
| 312 km hin und zurück, 10 Stichfahrten | 0,86 s | 62 MB | 10 × `added` |
| 312 km, um 30 m verschoben | 3,50 s | 42 MB | 122 `shifted`, 5 `replaced` |
| 312 km, 61 Änderungen | 1,43 s | 68 MB | 61 × `added` |
| 600 km | 1,72 s | 118 MB | knapp unter der Grenze |
| 23 Runden à 5 km | 5,03 s | 46 MB | 4 × `added` |
| 31 Runden à 5 km | 3,41 s | 46 MB | kontrolliert abgelehnt (`K`) |
| 60 Runden, 400-m-Bahn, 75-km-Knäuel | 0,03 s | ≤ 78 MB | kontrolliert abgelehnt (`V`) |

Routen über 400 km oder mit mehr als 20 gleichen Runden sind damit bei 128 MB nicht zugesagt. Das Hosting entscheidet G1.

### 6.8 GPX-Vergleich beim Setup

Gleiches Verfahren mit T = 30 m, Mindestlänge 150 m, ohne `elongated`. Das GPX wird vorher mit Toleranz 10 m vereinfacht (Abstand zur Strecke, damit Wendepunkte bleiben). Rauschen bis σ = 4 m je Punkt bei 25 m Punktabstand: 480 Kontrollen ohne Fehlalarm **[M]**. Stärkeres oder länger gleichgerichtetes Rauschen ist nicht abgedeckt.

### 6.9 Bekannte Grenzen

- Zusatzstrecken unter 50 m werden nicht gemeldet, auch nicht eine 28 m hohe Spitze.
- Umfahrungen, die höchstens 15 m Referenz ersetzen, heißen `added` (4 von 100 Lagen einer 51 m breiten Umfahrung).
- Derselbe Rundkurs mit anderem Start gilt als verändert. Das folgt aus der Produktentscheidung.
- Bei Längen zählt die Linie von BRouter; Karten- und Projektionsfehler sind nicht untersucht.

---

## 7. Externe Dienste und Mengen

### 7.1 Mengen

Alle Werte sind Voreinstellungen und **keine Zusage der Betreiber**; G2 kann sie senken.

| Schlüssel | je UTC-Tag | je 7 Tage rollend | Mindestpause ab Ende |
|---|---:|---:|---:|
| Routing (`brouter`) | 50 | 150 | 5 s |
| Kachel- und Profilproben | 20 | 60 | 5 s, gleicher Host |
| Overpass | 20 | 60 | 10 s |
| OSM-API | 20 | 60 | 2 s |
| Mail | 10 | 40 | – |

Gezählt werden die Zeilen in `external_requests`, einschließlich `unknown` und nicht gesendeter Reservierungen. Einen gesonderten Zähler, dessen erste Tageszeile fehlen könnte, gibt es nicht. Jede Zeile trägt Klasse (`scheduled`, `followup`, `manual`, `setup`, `smoke`, `carryover`), Einheit und Versuch.

### 7.2 Aufnahme einer Route

```
Last = Σ über aktive Routen: Chunks × 7 / Prüfabstand × 1,1
zulässig, wenn Last ≤ Wochenmenge − 25
```

Chunks sind die **tatsächlichen** der Referenz. Geprüft beim Start des Setups (geschätzt), beim Bestätigen, Fortsetzen und beim Ändern des Abstands. Ein Teilstück über 50 km wird vor dem Senden geteilt oder abgelehnt. Beispiele: 9 × 8 und 7 × 15 zulässig, 8 × 15 nicht.

### 7.3 Vorrang

Für regulär geplante und Folgeläufe ist die noch ausstehende Wochenlast reserviert. Manuell, Setup und Hosting-Prüfung erhalten nur den Rest und werden sonst sofort mit Begründung und frühestem Termin abgelehnt. Reicht auch die reguläre Menge nicht, bleibt der Lauf wartend; die Übersicht zeigt Rückstand, Verbrauch und Restmenge je Dienst.

Simulation über 6 bis 52 Wochen, 9 × 8 Chunks: ohne Störung höchstens 82 Anfragen in sieben Tagen, mit dauernden manuellen Wünschen und wöchentlichem Setup 138, nie über 150 **[M, Simulation]**.

### 7.4 Drei getrennte Aussagen je Lauf

| Achse | Werte | Bedeutung |
|---|---|---|
| Bearbeitung | Laufstatus | Ist der Vorgang abgeschlossen? |
| Umfang `coverage` | `full`, `partial`, `none`, `unknown` | Welche Strecke wurde wirklich geroutet? |
| Datenstand `data_consistency` | `proven`, `unknown`, `contradictory` | Passen die Antworten zu einem Kartenstand? |

`contradictory`: verschiedene Engine-Versionen in einem Lauf oder unterschiedliche Kachel-/Profilkennung vor und nach dem Routing. `unknown`: der Normalfall. Eine gleiche Kennung beweist keinen gemeinsamen Stand, weil der Server zwischen zwei Anfragen wechseln kann; `proven` ist mit heutigen BRouter-Antworten praktisch nicht erreichbar. Anzeige: „Alle Abschnitte abgerufen, gemeinsamer Kartenstand nicht belegt.“

Kachelzeit und Profil werden je Lauf neu gelesen, nicht aus dem Zwischenspeicher. Die zweite Probe am Ende läuft nur bei Setup und bei neuen oder geänderten Abweichungen, damit die Menge begrenzt bleibt. Bei Widerspruch beginnt ein Setup einmal vollständig neu und scheitert danach technisch. Eine Prüfung veröffentlicht mit Hinweis und dient nicht als Zeitbasis der Ursachensuche.

### 7.5 Ergebnis nach Chunks

| Chunks | Ergebnis | Aktuelle Linie | Nächster Termin |
|---|---|---|---|
| alle `done` | Vergleich; `clean` nur ohne Abweichung | vollständig | normal |
| `done` und bestätigte Routingfehler | `routing_failure` | keine vollständige Linie | normal |
| nur bestätigte Routingfehler | `routing_failure` | keine | normal |
| teils technisch gescheitert | nur gedeckte Meldungen, `partial` | getrennte Teile | +6 h, +24 h, dann normal |
| alle technisch gescheitert, leerer oder widersprüchlicher Plan | keine Aussage | keine | +6 h, +24 h, dann normal |

Die Folgekette (`followup_of`, höchstens 2) zählt Teil- und Komplettausfälle gemeinsam. Sie endet mit einem Lauf ohne technische Lücke, einem Referenzwechsel oder dem Normaltermin. Ein manueller Lauf ohne Lücke beendet sie ebenfalls. Ein bestätigter Routingfehler verlangt zwei fachliche Antworten für dieselbe Anfrage mit mindestens 15 min Abstand; gemischte Folgen sind technisch.

### 7.6 Prüfung einer BRouter-Antwort

Technisch ungültig: kein JSON; keine Linie mit ≥ 2 Punkten; Koordinaten außerhalb; Start oder Ende mehr als `max(2 × Referenzabstand, 500 m)` vom verlangten Punkt, höchstens 2 000 m; Pflichtpunkte nicht in Reihenfolge (§6.5) mit derselben Schranke; Längenangabe weicht > 5 % und > 200 m von der Linie ab. Ohne Referenz gilt 500 m. Zusammenfallende Stützpunkte (< 1 m) werden vor dem Senden abgelehnt. Fährabschnitte sind zulässig; Länge allein macht eine Antwort nie ungültig.

### 7.7 Schutz der letzten guten Stände

Die Bereinigung alter Geometrien behält je aktueller Referenz den letzten vollständigen Lauf und die Prüfbereiche, auf denen die Zeitfenster (§8.4) beruhen.

---

## 8. Ursachensuche

### 8.1 Antwort prüfen

Streamend bis zum Dateiende: Wurzel `osm`, keine libxml-Fehler, kein DOCTYPE, kein `remark` mit Fehler, bekannte Aktionen mit Pflichtfeldern. Ergebnis `complete`, `empty` oder `invalid`. Erst danach entstehen Cache-Eintrag und Ergebnis in **einer** Transaktion. Schlüssel des Zwischenspeichers: Anbieter, Abfrageversion, Fenster, Gebiet. Alte Einträge werden beim Upgrade verworfen.

`empty` heißt nur „diese Abfrage enthielt keine Änderung“. Es wird erst zusammen mit belegtem Zeitfenster und vollständigem Gebiet zu einer Aussage.

### 8.2 Alte und neue Lage

- Vier Abstände je Objekt: alt/neu gegen Referenz/aktuell, Strecke gegen Strecke, einschließlich Kreuzung, Überdeckung und entarteter Strecken. Maßgeblich ist der kleinste, gespeichert werden alt und neu.
- Zwischen alter und neuer Lage wird keine Verbindungslinie erfunden.
- **Verschwunden:** `deleted` nur, wenn der neue Teil es mit `visible=false` belegt; `left_area`, wenn der neue Teil sichtbar ist oder außerhalb liegt; sonst `unknown`. Changeset, Nutzer und Zeit nur aus dem neuen Teil, sonst „nicht belegt“. Das alte Changeset wird nie als Verursacher genannt.

### 8.3 Relationen

Mitglieder mit Typ, ID, Rolle und Koordinaten. Ort eines Abbiegeverbots ist das Via-Mitglied, bei mehreren Via-Wegen deren Linien gemeinsam. Fehlen Via-Koordinaten, gilt der gemeinsame Punkt von `from` und `to` nur, wenn er eindeutig ist. Sonst kein Ort, kein Abstand, kein Punktwert: Anzeige unter „ohne Ortsangabe“ (höchstens 20). Keine zusätzlichen Abfragen.

### 8.4 Zeitfenster

`T1` gehört zum erweiterten Intervall: Beginn des letzten veröffentlichten Laufs **derselben Referenz**, der diesen Bereich ±100 m vollständig geprüft hat, dort keine Abweichung hatte und nicht `contradictory` war. Grundlage `observed` nur mit beobachteter Kachelzeit, sonst `estimated`. Läufe anderer `compare_version`, `legacy` oder mit offenem Rand zählen nicht. `T1 ≥ T2` → `unknown`.

Reihenfolge der Bewertung, erste zutreffende Zeile gilt:

| Lage | Ursache |
|---|---|
| Kandidat ≥ 0,5 | `osm_change` („mögliche Ursache“); bei unvollständiger Abfrage mit dem Zusatz „Suche unvollständig“ |
| Engine oder Profil nachweislich geändert | `engine_or_profile_change` |
| Abfrage vollständig, Fenster `observed`, Daten nicht widersprüchlich, Engine und Profil gleich | `no_osm_change_found` |
| sonst | `unknown` |

### 8.5 Changesets

Zustand je Attribution und ID: `pending`, `done`, `not_found`, `failed`; eigene Versuche und Wiedervorlage. 404 ist `not_found`; 429, 5xx, ungültiges JSON und eine Antwort zu einer anderen ID sind technisch. Offene Changesets werden 24 h zwischengespeichert, geschlossene dauerhaft. Ein alter Fehlschlag einer anderen Attribution gilt nicht. Zulässige Formen `{"changeset":…}` und `{"elements":[…]}` **[E]** G4.

### 8.6 Erneut gesehen (AUDIT-017), Speicher (AUDIT-018)

Beides bleibt: `seen` ändert die letzte wesentliche Analyse nicht; der Parser streamt. Beide Nachweise laufen ab R1 dauerhaft grün mit.

---

## 9. Ereignisse, Mail, RSS

- Jedes Ereignis erhält ab R4 beim Entstehen eine dauerhafte `uid` und einen unveränderlichen Schnappschuss: Titel, Route, Art, Schweregrad, Zustand, Bereich mit Alternativen, Längen, Ursache, Umfang, Konsistenz, Version, Link, Zeit und die Filterfelder für Mail und Feed.
- Ein Mailauftrag speichert Betreff, Text, Empfänger, Message-ID, Formatversion und seine Ereignisse (`notification_events`). Inhalt ist unveränderlich; „Empfänger geändert“ betrifft nur neue Aufträge.
- Versand: `pending` → `claimed` (Token, Epoche) → Sendeplatz „mail“ (§3.3) → `sent`. Bestätigen darf nur derselbe Claim. Je Ursprungsereignis entsteht höchstens ein `notified`; daraus entsteht nie eine Mail.
- Ausgang unbekannt: Wiederholung mit derselben Message-ID, höchstens drei Versuche, danach `unclear` und sichtbar. Doppelte Zustellung ist möglich.
- Technische Hinweise tragen `dedupe_key` (Art und Tag).
- **Feed** liest nur Schnappschüsse. GUID `orm-event-{uid}`, bei Altereignissen unverändert `orm-event-{id}`. Einträge ohne Schnappschuss heißen „älterer Eintrag, rekonstruiert“.
- Altaufträge (`format_version` 0) erhalten beim Upgrade eine Message-ID und werden vor dem Versand einmal in das neue Format übersetzt.

---

## 10. Betrieb und Oberfläche

### 10.1 Hosting-Prüfung

- Voreinstellung aus: 404, bevor Konfiguration, Datenbank oder Sperren angefasst werden. Eigenes Geheimnis (64 Hex-Zeichen), Ablauf höchstens 24 h, nur per POST mit CSRF-Schutz, Fehlversuche begrenzt, `Cache-Control: no-store`. Gleichheit mit Cron- oder Feed-Token ist ein Konfigurationsfehler. Alle drei Token haben 32 zufällige Bytes (64 Hex-Zeichen); kürzere vorhandene Cron- und Feed-Token (32 bis 63 Zeichen) führen zu einer Warnung, nicht zum Ausfall.
- Testdaten liegen in `data/smoke/<id>/`. **Echte** Anfragen und Mails laufen über denselben Sendeplatz und dasselbe Journal, Klasse `smoke`, und zählen gegen die normalen Mengen.
- Webroot-Schutz prüft der Browser des Nutzers: je geschütztem Ort eine zufällige, harmlose Datei der eigenen Herkunft. So entsteht kein Selbstaufruf bei nur einem PHP-Platz. Nicht Geprüftes heißt „nicht geprüft“.
- Laufzeitgrenze in Stufen: Marke vor jeder Stufe speichern, Auswertung im nächsten Aufruf.
- Zwei-Prozess-Prüfung der Sperren über zwei Browseranfragen.
- Nach der Abnahme ausschalten und 404 erneut nachweisen.

### 10.2 Cron-Anzeige

Getrennt gespeichert: letzter Aufruf, Beginn, Ende, Ergebnis, letzter **Fortschritt**. Anzeige: nie gelaufen; aktuell; überfällig (letztes erfolgreiches Ende > 60 min); fehlerhaft; „läuft an, kommt nicht voran“ (Aufrufe ohne Fortschritt seit 2 h trotz fälliger Arbeit). Ein 204 wegen belegtem Worker zählt nie als Erfolg. Zeitstempel in der Zukunft heißen „Uhr geprüft?“ statt „aktuell“.

### 10.3 Oberfläche

- `GET` führt nie Arbeit aus. Ohne Cron bringt der Knopf „Weiterarbeiten“ (POST) den Lauf voran.
- Zeigt: Umfang, Konsistenz, Alter des letzten vollständigen Stands neben einer neueren Teilprüfung, Unsicherheitsbereiche, Rückstand, unklare und in Quarantäne liegende Mails, gesperrte Läufe mit Diagnose.
- Punkte lassen sich mit Maus und Berührung einfügen, ziehen und löschen, ohne Umschalttaste. Kartenbearbeitung braucht JavaScript; alle übrigen Aktionen gehen ohne.

### 10.4 Technische Abschaltung während des Umbaus

Bis zur gemeinsamen Abnahme nach R9 steht `App\Release::EXTERNAL_SENDERS = false`. `CurlHttpClient` und `MailFunctionMailer` werfen dann vor jeder Verbindung `SendingDisabled`, auch in `dev`; Tests nutzen Attrappen. `cron.php` und die Prüfknöpfe antworten bei echtem Anbieter mit „Umbaustand, Prüfungen abgeschaltet“. Wiederherstellen und Umschalten sind bis R10 nur für das Upgrade freigegeben. Ein versehentlich installierter Zwischenstand kann so weder fremde Dienste noch das Postfach belasten.

---

## 11. Zuordnung der 35 Auditbefunde

Eigentliche Ursache und Umgang mit der ersten Korrektur. Der Bearbeitungsstand steht in [ARCHITECTURE_REVIEW_REMEDIATION.md](ARCHITECTURE_REVIEW_REMEDIATION.md) §3.

| ID | Ursache | Lösung | Block |
|---|---|---|---|
| 001 | inkonsistente Altjobs, unbegrenzter Passwechsel | §4.2, §4.3 Z14 | R4b |
| 002, 003, 028 | Ergebnis in mehreren Transaktionen, Zwischenzustand ohne Ausgang | §4.3 Z11, §4.4, §4.7 | R2b, R4a |
| 004, 031 | Umfang nicht bewiesen, Referenz kein Teil der Abfrage | §5.3, §7.4 | R2b, R6 |
| 005, 010, 029 | unbekannt gilt als gleich | kein Überspringen, keine Wiederverwendung, §7.4 | R6 |
| 006, 030 | Rundkurs und Reihenfolge aus Einzelabständen | §6.5 | R7a, R7b |
| 007 | Mengenabstand ohne Reihenfolge | §6.1–6.4 | R7a, R7b |
| 008 | Start ohne Restzeit, kein Fortschritt je Probe | §3.4, §4.2 | R5 |
| 009 | Schreiben und Senden ohne Besitz | §3.2, §3.3 | R3, R5 |
| 011 | zu weite Prüfung, falsches Zurücksetzen | §3.5, §7.6 | R5 |
| 012 | Existenz gilt als Sicherung, Tausch nicht absturzfest | §2 | R2a, R10 |
| 013 | Prüfung dauerhaft offen, falsches Geheimnis | §10.1 | R11 |
| 014 | erfundener Abstand | §8.3 | R8b |
| 015 | Zeitbasis je Lauf statt je Bereich | §8.4 | R8b |
| 016, 033 | nur eine Lage, nur Punktabstände | §8.2 | R8b |
| 017, 018 | bestätigt | §8.6, dauerhaft gesichert | R1 |
| 019 | bestätigt | §3.3, Pause ab Ende | R1, R5 |
| 020 | gespeicherte Zähler | aus Zeilen gezählt, §7.1 | R4a, R5 |
| 021 | Sperrliste einzelner Spalten | §5.2 | R2b |
| 022 | Feed und Mail lesen heutigen Stand | §9 | R4a, R9 |
| 023 | „nie“ nicht unterschieden | §10.2 | R12 |
| 024 | Abläufe nicht als Ganzes geprüft | §10.3 | R12 |
| 025 | kein Zustand je Changeset | §8.5 | R8a |
| 026 | Tests grün trotz Fehler | „Tests“ §2–3 | R1 |
| 027 | Doku beschreibt Nichtvorhandenes | R0, Abgleich R13 | R0, R13 |
| 032 | Index ohne Bereinigung | §5.1 | R2b |
| 034 | Textsuche statt XML-Prüfung | §8.1 | R8a |
| 035 | fachlich gleich technisch | §7.5 | R6 |

---

## 12. Neu gefundene Probleme während R0

| Nr. | Problem | Beleg | Lösung |
|---|---|---|---|
| R0-NEU-1 | wartende manuelle Prüfung blockiert reguläre | Simulation: 26 Wochen ohne reguläre Prüfung | §4.6 |
| R0-NEU-2 | zwei vorbereitete Generationen werden nacheinander aktiv, Zwischenarbeit geht verloren | Versuch mit zwei Prozessen | `base_seq`, §2.5 |
| R0-NEU-3 | `UPDATE OR REPLACE routes SET id=…` wurde nur zufällig durch einen Fremdschlüssel verhindert | Schematest | eigener Trigger, §5.2 |
| R0-NEU-4 | `overpass.timeout_s = 60` kann bei 28 s nie starten | Rechnung | §3.4 |
| R0-NEU-5 | Längen auf 10-m-Raster meldeten 46 m als 50 m, je nach Lage | 60 bzw. 100 von 100 Lagen im Review | echte Längen, §6.2; jetzt 0 von 200 bei ≤ 49,8 m und 200 von 200 bei 50,2 m |
| R0-NEU-6 | Tageslimit 150 und Wochenlast 63 waren unabhängig voneinander; eine Woche mit 1 050 Anfragen wäre zulässig gewesen | Rechnung | §7.1 |
| R0-NEU-7 | 005 lässt alten Code nicht weiterlaufen: Bestätigen, Mailauftrag und „unauffällig“ verletzen neue Regeln | vorhandene Tests auf einer Kopie mit 005: 66 von 451 scheitern; mit drei angepassten Schreibpfaden 19, davon keiner mehr im Anwendungscode | R2b passt die drei Pfade im selben PR an, Plan §3 |

---

## 13. Offene externe Nachweise

| Tor | Nötiger Nachweis | Blockiert |
|---|---|---|
| **G1** | ALL-INKL: PHP und SQLite im Webbetrieb, Speicher und Zeit mit voller Route, Sperren zwischen Prozessen, Umbenennen, Wiederanlauf, Webroot, tatsächlicher Mailempfang | Produktivbetrieb |
| **G2** | Zustimmung des BRouter-Betreibers zu Last, Tages- und Wochenmenge, Pause | jede regelmäßige echte Anfrage |
| **G3** | echter KAS-Cron mit Überlappung, hartem Abbruch, Laufzeitgrenze | Produktivbetrieb |
| **G4** | freigegebene echte Overpass- und OSM-Antworten | Aussage zu AUDIT-025, Ursachensuche |
| **G5** | echte Mallorca-312-GPX, Sichtprüfung | fachliche Abnahme |

**Ohne Zirkel.** Fünf getrennte Entscheidungen: (1) interne Architekturabnahme nach R0, (2) interne Codeabnahme je Block und nach R13, ohne externe Bedingungen, (3) gesondert erlaubte, isolierte Hosting-Abnahme für G1, G3 und den Mailteil mit eigenem Verzeichnis und eigenen Daten, (4) Betreiberzustimmung G2 und Antworten G4, (5) Produktionsentscheidung nach (2)–(4) und G5. Keine folgt automatisch aus einer anderen.

## 14. Annahmen

- Der Hoster bietet verlässliches `flock` und SQLite-Sperren auf demselben Datenträger. Sonst keine Freigabe.
- SQLite ≥ 3.27 (`VACUUM INTO`) und PHP ≥ 8.1 mit `pdo_sqlite`, `curl`, `mbstring`, `xmlreader`, `dom`, `zip`.
- 28 s Laufzeit je Aufruf und 128 MB Speicher.
- Freier Platz für mindestens drei vollständige Generationen.
- BRouter meldet Fachfehler weiterhin mit den bekannten Texten.
