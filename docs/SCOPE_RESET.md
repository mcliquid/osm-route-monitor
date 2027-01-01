# Scope-Reset: einfacher OSM Route Monitor

Stand: 2026-12-24 · Vorschlag zur Entscheidung · Codebasis `fa5e895` · ersetzt nach Freigabe den Plan R1–R13
## 1. Executive Summary
**Empfehlung: den vorhandenen Code gezielt vereinfachen, nicht neu schreiben und R1–R13 nicht umsetzen.** Vier Blöcke statt 19, dazu vorab eine kleine Hosting-Prüfung.

- **Der größte Teil der Komplexität dient nicht dem Ziel.** Sie sichert Wiederherstellung, Ursachensuche, Übersprungenes, Teilprüfungen und Altdaten ab. Fällt die Funktion weg, fällt auch ihr Fehler weg.
- **Alle Daten passen in eine SQLite-Datei**, auch die Original-GPX: weniger als zehn Dateien zu höchstens 15 MB.
- **`flock` plus SQLite-Transaktionen genügen.** Die Sperre endet mit dem Prozess, deshalb braucht es weder Ablaufzeit noch Übernahme. Voraussetzung ist, dass `flock` auf ALL-INKL funktioniert.
- **Es gibt nur noch vollständige Prüfungen.** Fehlt ein Abschnitt aus technischen Gründen, ist die Prüfung fehlgeschlagen und meldet kein Ergebnis zur Strecke.
- **Verglichen wird je Routing-Abschnitt statt über die ganze Route.** Das erspart Teilprüfungen, Pflichtpunktzuordnung und große Speicherreserven. Diese Aufteilung ist neu und noch nicht erprobt; das Verfahren darunter ist es.
- **Von 59 Befunden** bleiben 26 zu beheben, 25 entfallen, 3 sind als Restrisiko vorgeschlagen, 3 sind bestätigt, 2 brauchen die externe Abnahme.
- **Vor Beginn zu entscheiden** sind die vier Punkte in §11.1.
## 2. Ursprünglicher und reduzierter Umfang

| Thema | Bisher (Code oder Plan) | Reduziert |
|---|---|---|
| GPX, Routenverwaltung | Upload, Papierkorb, Export, Dateien neben der DB | Upload, umbenennen, pausieren, endgültig löschen; GPX in der DB |
| Referenz | Kandidat, bestätigt, abgelöst, Statuswechsel | Zeile entsteht erst bei der Bestätigung und ist danach unveränderlich |
| Prüfung | Proben, Überspringen, Teilprüfung | alle Abschnitte neu routen, vollständig oder fehlgeschlagen |
| Laufzustände | 9 im Code, 16 Übergänge im Plan | 5: wartet, läuft, fertig, fehlgeschlagen, abgebrochen |
| Vergleich | ganze Route auf einmal | je Abschnitt, Ergebnisse an den Nahtstellen verbunden |
| Meldungen | 6 Zustände, Ereignisverlauf | 3: offen, ignoriert, behoben; dazu eine Notiz |
| Ursache | Overpass, OSM-API, Bewertung | **manuell auf Knopfdruck** (Overpass adiff + sparsame OSM-API); sonst Links |
| Nachricht | Mail, RSS, Versandjournal | eine Mail je Prüfung mit Neuigkeiten |
| Sicherung | Generationen, Kontrolldatenbank, Restore | geprüfte Kopie der DB, Wiederherstellung von Hand |
| Fremde Dienste | BRouter-Routing, BRouter-Dateien, Overpass, OSM-API | nur BRouter-Routing; Kartenkacheln lädt der Browser |
| Tabellen | 20, geplant zusätzlich eine zweite Datenbank | 8 |
| Konfiguration | rund 100 Werte | rund 12, übrige als Konstanten im Code |
## 3. Zu entfernende Funktionen
Jede Zeile beantwortet die Leitfrage mit Nein: Sie hilft nicht unmittelbar festzustellen, ob sich das Routing geändert hat.

| Entfällt | Ersatz |
|---|---|
| Datengenerationen, Kontrolldatenbank, eingebaute Wiederherstellung | Sicherungskopie, Anleitung in der README |
| Lease, Epochen, Fencing, Sendequarantäne | eine `flock`-Sperre für den ganzen Cron-Aufruf |
| Versandjournal, Claims, Ereignisschnappschüsse | Merker `mail_pending`; seltene Doppelmail möglich |
| Papierkorb, Export-ZIP, RSS | Löschen mit Rückfrage, Download der Sicherung |
| Kachel- und Profilproben, Überspringen, Wiederverwendung von Abschnitten (auch im Setup) | immer neu routen; BRouter-Version kommt mit jeder Antwort |
| Automatische Ursachensuche, Bewertungs-Pipeline, HTTP-Cache | manuelle Ursachenanalyse per POST (ein Block, siehe PR); vorbereitete Links bleiben |
| Teilprüfungen mit Ersatzgeometrie | Prüfung schlägt fehl, wird am nächsten Tag wiederholt |
| Eigenes Routing beim „Neu aufsetzen“ derselben Punkte | Ergebnis einer vollständigen Prüfung nach Ansicht als neue Referenz bestätigen |
| Migration von Altdaten (Entwürfe 005 und 006) | neues Anfangsschema, siehe Entscheidung 1 in §11.1 |
| Testinventar, Verwaltung erwarteter Fehler, volle Versionsmatrix | PHPUnit und PHPStan auf der PHP-Version des Hostings |

**Bewusst behalten**, obwohl es nicht unmittelbar zum Ziel gehört:

- **Sicherungskopie:** Eine verlorene Referenz lässt sich mit neuen OSM-Daten nicht wiederherstellen.
- **Mengengrenzen und Sperrpause:** Ohne sie droht der Ausschluss durch brouter.de.
- **Cron-Anzeige und Warnmail bei ausbleibender Prüfung:** Stille darf nicht wie „unverändert“ wirken.
## 4. Minimale Zielarchitektur
```
KAS-Cron (alle 10 min) ─► cron.php ─┐
„Jetzt weiterarbeiten“ (Login) ─────┴► flock ─► Worker ─► BRouter (nacheinander)
                                                  │
Browser ─► index.php (Login, CSRF) ─────────► monitor.sqlite ─► mail()
```
### 4.1 Sperre
- `flock(LOCK_EX | LOCK_NB)` auf `data/worker.lock`, gehalten vom Beginn bis zum Ende des Aufrufs, also auch während HTTP und Mail. Belegt → Aufruf endet sofort mit eigenem Hinweis.
- Der Kernel gibt die Sperre beim Prozessende frei, auch nach hartem Abbruch. Ein angehaltener Prozess behält sie; deshalb kann kein zweiter überlappend senden.
- Die Oberfläche braucht die Sperre nicht. Sie schreibt kurze Transaktionen (`BEGIN IMMEDIATE`, 5 s Wartezeit) und sendet nie selbst Anfragen an BRouter.
- Eigene Versuche dazu liegen vor (Windows 12 von 12, Linux mit angehaltenem und beendetem Prozess). Für ALL-INKL fehlt der Nachweis (§11.3, G1).
### 4.2 Fortschritt über mehrere Aufrufe
- Jeder Abschnitt ist eine Zeile in `run_chunks`. Nach jeder Antwort wird gespeichert; der nächste Aufruf nimmt den nächsten offenen Abschnitt. Mehr Fortschrittsverwaltung gibt es nicht.
- Eine Anfrage beginnt nur, wenn ihre Höchstdauer plus 5 s in die Restzeit passt. Startwerte: 25 s je Aufruf, 18 s je Anfrage. Ein frischer Aufruf schafft damit mindestens eine Anfrage; 15 Abschnitte dauern ohne Fehler höchstens 15 Aufrufe.
### 4.3 Reihenfolge und Endlichkeit
- **Automatische Prüfungen:** höchstens **einmal pro Woche je Route** (Intervall in der DB). **Manuelle Prüfungen** jederzeit per Knopf.
- Es läuft immer nur ein Lauf. Danach folgt: erst Routen, die mehr als zwei Tage überfällig sind, dann manuelle Prüfungen und Setups, dann reguläre. Innerhalb der Gruppe das älteste zuerst.
- Eine manuelle Prüfung ersetzt die nächste reguläre: Der Termin rückt um das volle Intervall weiter.
- **Jeder Lauf endet spätestens 72 Stunden nach seinem Start.** Lokale Schritte (Vergleich, Setup-Planung) zählen ihren Versuch **vor** der Arbeit; nach drei Versuchen endet der Lauf mit Fehlertext. So blockiert auch ein Abbruch wegen Speichermangels nichts dauerhaft.
- Nach einem fehlgeschlagenen Lauf ist die Route am nächsten Tag wieder fällig. Nach 14 Tagen ohne vollständige Prüfung geht eine Warnmail heraus.
### 4.4 Umgang mit BRouter
- Orientierung an den **veröffentlichten Fair-Use-Vorgaben** von brouter.de; **keine gesonderte Anfrage** an den Betreiber.
- Nur über `PoliteHttp`: eigene Kennung, **keine parallelen** Anfragen, mindestens **5 s Pause** ab dem **Ende** der letzten Anfrage, **`Retry-After`** bei 429.
- **Wenige Anfragen:** wöchentliche Automatik, sequentielle Abschnitte, **höchstens eine automatische Wiederholung je fehlgeschlagenem Abschnitt** (insgesamt zwei Versuche je Abschnitt und Anlass).
- Einfache **Schutzgrenze** in `api_usage` gegen unbeabsichtigte Massenanfragen (Zähler vor dem Senden); **keine verbindlichen** Tages-/Wochenziele wie 50/150.

| Antwort | Reaktion |
|---|---|
| gültige Route | speichern; Wartezeit zurücksetzen |
| Netzfehler, 5xx | alle warten 15 min, dann 1 h, 6 h, 24 h |
| 429 | wie oben, mindestens aber `Retry-After` |
| 403 | automatische Anfragen stoppen bis manuelle Freigabe; Warnmail |
| fachlich „keine Route“ | eine Wiederholung nach mindestens 1 h; bestätigt → Abweichung „nicht mehr befahrbar“ |
| 200, aber ungültig | nach der einen Wiederholung → Lauf fehlgeschlagen |

Gültig heißt: lesbares GeoJSON, mindestens zwei Punkte, endliche Koordinaten und **jeder** angefragte Stützpunkt höchstens 1 km von der Linie entfernt.
### 4.5 Vergleich
- Referenz und neues Ergebnis haben dieselben Abschnitte mit denselben Grenzpunkten. Verglichen wird Abschnitt für Abschnitt. **Abschnittslänge beim Planen/Routen:** bisher oft ~50 km — bei Block B/C prüfen, ob das noch nötig ist (weniger Anfragen); **keine separate Forschungsphase**.
- Verfahren: das in R0 geprüfte Verfahren mit fortschreitender Zuordnung, echten Bogenlängen und Toleranz 25 m. Es findet auch zusätzliche Stichfahrten, Abkürzungen und Schleifen.
- **Nahtstellen:** Der Vergleich liefert je Abschnitt zunächst alle Rohabweichungen. Erst nach dem Verbinden über die Grenze gilt die Mindestlänge von 50 m. Sonst ginge eine Abweichung verloren, die je zur Hälfte auf beiden Seiten liegt.
- Arten: hinzugefügt, entfallen, verändert, nicht mehr befahrbar. Dazu der Hinweis „andere Straßenklasse“ bei gleichem Verlauf ab 200 m, etwa beim Wechsel auf den Radweg daneben. Die Daten dafür liefert BRouter bereits.
- **Grenzen des Aufwands** (Besuche, Paare) bleiben als feste Konstanten. Vor dem Bestätigen wird geprüft, ob die Referenz darunter liegt. Sonst wäre die Route später nie prüfbar.
### 4.6 Links zur Ursache
Je Meldung: OSM-Karte, OSM-Verlauf des Ausschnitts, OSMCha mit Ausschnitt und Zeitraum seit der letzten unauffälligen Prüfung, BRouter-Web, Bearbeiten in iD oder JOSM. Die Anwendung ruft davon nichts selbst ab. Sie behauptet auch nicht, welches Changeset die Ursache ist.
### 4.7 Sicherheit
Unverändert behalten: Passwort-Hash, Anmeldesperre, Sitzungsregeln, CSRF, Escaping, CSP, XML-Schutz und Grenzen beim GPX-Import. Webroot ist nur `public/`; Datenbank, Sperrdatei, Log und Sicherungen liegen außerhalb. Cron nutzt ein eigenes Token mit 32 zufälligen Byte.
### 4.8 Konfiguration
`base_url`, `contact_url`, `password_hash`, `ip_hash_secret`, `cron_token`, `data_dir`, `mail_to`, `mail_from`, `brouter_url`, `profile_default`, `time_budget_s`, `env`. Schwellen, Pausen und Mengen sind Konstanten an einer Stelle.
## 5. Minimales Datenmodell
Eine Datei `monitor.sqlite`, `journal_mode=DELETE`, Fremdschlüssel an.

| Tabelle | Wesentliche Felder |
|---|---|
| `routes` | Name, GPX-Original (BLOB), GPX-Linie, Profil, Intervall, pausiert, `reference_id`, `next_check_at`, `last_ok_at` |
| `reference_routes` | Route, Stützpunkte, Abschnitte mit Geometrie und Straßenklassen, BRouter-Version, bestätigt am |
| `runs` | Route, Art (Setup, Prüfung), Auslöser, Referenz, Stützpunkte, Durchgang, Status, Ergebnis, lokale Versuche, Fehlertext, Zeiten |
| `run_chunks` | Lauf, Nummer, Status (offen, fertig, keine Route), Versuche, frühestens wieder, Geometrie, Straßenklassen |
| `findings` | Route, Referenz, Art, Zustand, Bereich, alte und neue Linie, Längenänderung, zuletzt gemeldeter Stand, Notiz, `mail_pending` |
| `api_usage` | Tag, Anfragen, Fehler |
| `login_attempts` | wie bisher |
| `meta` | Schemaversion, Cron-Beginn und -Ende, letzte Anfrage, Sperrpause, letzte Sicherung, Mailversuche |

**Regeln in der Datenbank**
- Höchstens ein aktiver Lauf je Route (eindeutiger Teilindex).
- `reference_routes`: Trigger verbieten jedes `UPDATE`, das Einfügen über eine vorhandene ID und das Löschen, solange die Route existiert. Abgelöst wird nur durch den Zeiger `routes.reference_id`. In SQLite kurz geprüft: `UPDATE`, `INSERT OR REPLACE` und `DELETE` werden abgewiesen, Löschen der Route nimmt die Referenz mit.
- **Restlücke:** `REPLACE INTO routes` würde die Referenz ebenfalls löschen. Der Code verwendet heute kein `REPLACE`; eine Zeile im vorhandenen Regeltest verbietet es künftig.

**Aufbewahrung:** Geometrien fertiger Läufe werden nach 90 Tagen geleert, außer beim letzten vollständigen Lauf je Route und bei Läufen offener Meldungen.
## 6. Ablauf einer Prüfung
1. **Einreihen:** Route fällig oder Knopf gedrückt. Lauf und offene Abschnitte entstehen in einer Transaktion.
2. **Routen:** je Abschnitt Menge buchen, senden, prüfen, speichern. Reicht die Zeit nicht, macht der nächste Aufruf weiter.
3. **Vergleichen:** erst wenn **jeder** Abschnitt „fertig“ oder bestätigt „keine Route“ ist.
4. **Veröffentlichen, in einer Transaktion:** Lauf noch aktiv, Route nicht pausiert, Referenz unverändert? Dann Meldungen, Ergebnis, nächster Termin und `mail_pending` zusammen speichern. Sonst Lauf abbrechen und nichts ändern.
5. **Mail:** eine Nachricht mit neuen, wesentlich veränderten und nicht mehr befahrbaren Abschnitten. Bei Fehlern bis zu fünf Versuche im Stundenabstand, danach Warnung in der Oberfläche.

**Meldungen zuordnen**
- Gleiche Stelle und ähnliche Linie → bestehende Meldung, keine neue Mail.
- Wesentlich verändert gegenüber dem **zuletzt gemeldeten** Stand → Mail, auch bei ignorierten Meldungen; sie werden wieder offen.
- Nicht mehr vorhanden → behoben. In einem Abschnitt ohne Route bleiben Meldungen unverändert.

**Angezeigt wird genau eines:** „unverändert (vollständig geprüft am …)“, „Abweichungen“, „Prüfung fehlgeschlagen: Grund“ oder „überfällig seit …“. „Unverändert“ setzt voraus, dass alle Abschnitte geroutet und verglichen wurden. **Setup** nutzt denselben Ablauf: Stützpunkte planen, routen, mit dem GPX vergleichen, bei Bedarf Punkte ergänzen (höchstens drei Durchgänge), auf der Karte ansehen, bestätigen. Erst die Bestätigung legt die Referenz an.
## 7. Vorhandener Code
Heute rund 17 300 Zeilen PHP in `src/`, dazu 930 Zeilen Templates, 540 JavaScript und 8 200 Tests.

| Teil | Zeilen heute | Umgang |
|---|---:|---|
| `Geo`, `Gpx`, `Support`, `Http` | 2 500 | **weitgehend unverändert** |
| `Planning` | 1 100 | behalten; Pflichtpunktzuordnung nur noch im Setup |
| `Routing` (Provider, Parser, Testprovider) | 1 180 | behalten, Proben entfernen (−220), Gültigkeit ergänzen |
| `Net` | 780 | vereinfachen auf rund 400 |
| `Db`, `Routes` | 710 | vereinfachen, GPX in die DB |
| `Repository` | 2 820 | stark kürzen auf rund 900, da zwölf Tabellen entfallen |
| `Controller`, `App`, Templates, JavaScript | 3 970 | vereinfachen; `Kernel` und Konfigurationsprüfung schrumpfen |
| `Finding`, `Notify`, `Ops` | 1 400 | vereinfachen auf rund 600 |
| `Attribution` | 1 240 | **entfernen** bis auf die Links (95) |
| `Job` | 1 900 | **neu**, rund 700: Worker, Setup, Prüfung |
| `Compare` | 1 130 | **Kern neu** nach geprüftem Prototyp, rund 600; `WayTags` bleibt |

| | Gezielt vereinfachen | Schlank neu schreiben |
|---|---|---|
| Neu oder geändert, Anwendung | rund 3 600 Zeilen | rund 9 000 Zeilen |
| Ergebnis | rund 9 800 Zeilen in `src/` | ähnlich |
| Bewährtes | GPX, Planung, BRouter-Parser, Anmeldung, CSRF samt Tests bleiben | müsste erneut geprüft werden |
| Hauptrisiko | Reste alter Struktur | neue Fehler in bereits geprüften Teilen |

**Empfehlung: gezielt vereinfachen**, mit bewusstem Neubau von Ablauf und Vergleichskern. Genau dort liegen die meisten verbliebenen Fehler.
## 8. Neubewertung aller 59 Befunde
`ELIMINATED_BY_SIMPLIFICATION` gilt erst, wenn die Funktion wirklich ausgebaut ist. Buchstaben: Blöcke aus §9.
### 8.1 Auditbefunde
| AUDIT | Kategorie | Begründung |
|---|---|---|
| 001 Setup sperrt Warteschlange | FIX_REQUIRED, B | begrenzte Versuche, 72-Stunden-Ende |
| 002 Termin oder Mail geht verloren | FIX_REQUIRED, B | alles in einer Transaktion |
| 003 Abbruch ändert Meldungen | FIX_REQUIRED, B | Prüfung von Lauf und Referenz beim Veröffentlichen |
| 004 Ungeprüftes wirkt aktuell | FIX_REQUIRED, B | nur vollständige Läufe haben ein Ergebnis |
| 005 alte Daten unter neuem Stand | ELIMINATED_BY_SIMPLIFICATION | keine Wiederverwendung |
| 006 Editor bei Rundkursen | FIX_REQUIRED, D | Punkt im angeklickten Abschnitt einfügen, Reihenfolge bleibt |
| 007 Zusatzstrecke unsichtbar | FIX_REQUIRED, C | neues Vergleichsverfahren |
| 008 Zeitbudget überschritten | FIX_REQUIRED, B | Start nur mit genug Restzeit |
| 009 Arbeit nach Verlust der Lease | ELIMINATED_BY_SIMPLIFICATION | keine Übernahme mehr; setzt G1 voraus |
| 010 Überspringen ohne Beleg | ELIMINATED_BY_SIMPLIFICATION | kein Überspringen |
| 011 ungültige Antwort gilt als Erfolg | FIX_REQUIRED, B | Gültigkeitsregel in §4.4 |
| 012 beschädigte Sicherung | FIX_REQUIRED, D | Restore und Export entfallen; Kopie wird geöffnet und geprüft |
| 013 Smoke-Test ohne Aussage | EXTERNAL_VALIDATION_REQUIRED | kleiner Test in §9, Block 0 |
| 014 Abbiegebeschränkungen | ELIMINATED_BY_SIMPLIFICATION | keine Ursachensuche |
| 015 unbekannt gilt als negativ | ELIMINATED_BY_SIMPLIFICATION | wie 014 |
| 016 falsche Nähe, Löschungen | ELIMINATED_BY_SIMPLIFICATION | wie 014 |
| 017 Ursachen verschwinden | ALREADY_VERIFIED | Code und Test entfallen mit der Ursachensuche |
| 018 adiff ganz im Speicher | ALREADY_VERIFIED | wie 017 |
| 019 Mindestpause | ALREADY_VERIFIED | Test bleibt; Pause künftig ab Ende der Anfrage |
| 020 Zähler weichen ab | ELIMINATED_BY_SIMPLIFICATION | Fortschritt wird aus den Abschnitten gezählt |
| 021 Schutz der Referenz | FIX_REQUIRED, B | Trigger in §5 |
| 022 Mail, Verlauf, RSS driften | ELIMINATED_BY_SIMPLIFICATION | kein RSS, kein Ereignisverlauf, eine Mail je Lauf |
| 023 Cron-Ausfall verdeckt | FIX_REQUIRED, D | nie, aktuell und veraltet getrennt |
| 024 Karte und Bedienung | FIX_REQUIRED, D | auf Ansehen, Bestätigen, Ignorieren begrenzt |
| 025 Annahmen zu Overpass und OSM | ELIMINATED_BY_SIMPLIFICATION | Dienste werden nicht mehr abgefragt |
| 026 Tests belegen zu wenig | FIX_REQUIRED, B–D | Regressionstests in §10 |
| 027 Doku widerspricht Code | FIX_REQUIRED, A | kurze README und eine Spezifikation |
| 028 Vergleich hängt nach Absturz | FIX_REQUIRED, B | kein Zwischenzustand „verglichen“ |
| 029 Engine-Widerspruch | ELIMINATED_BY_SIMPLIFICATION | kein Überspringen; Versionswechsel steht in der Mail |
| 030 offene Strecke als Rundkurs | ELIMINATED_BY_SIMPLIFICATION | keine Rundkurserkennung im Editor nötig |
| 031 Altgeometrie verschwindet | ELIMINATED_BY_SIMPLIFICATION | keine Altdaten |
| 032 Altdubletten | ELIMINATED_BY_SIMPLIFICATION | keine Altdaten |
| 033 verschobenes Objekt | ELIMINATED_BY_SIMPLIFICATION | keine Ursachensuche |
| 034 unvollständiges adiff | ELIMINATED_BY_SIMPLIFICATION | keine Ursachensuche |
| 035 fachlicher Fehler gilt als technisch | FIX_REQUIRED, B | eigener Weg „keine Route“ |
### 8.2 Architekturreview
| ARCH-REVIEW | Kategorie | Begründung |
|---|---|---|
| 001 Altläufe | ELIMINATED_BY_SIMPLIFICATION | keine Altdaten |
| 002 Wiederholung ohne Ende | FIX_REQUIRED, B | drei lokale Versuche, vor der Arbeit gezählt |
| 003 Zustände unvollständig | FIX_REQUIRED, B | fünf Zustände, ein Veröffentlichungsschritt |
| 004 Fairness | FIX_REQUIRED, B | Reihenfolge in §4.3 |
| 005 Lease schützt Aufruf nicht | ELIMINATED_BY_SIMPLIFICATION | Prozesssperre statt Lease; setzt G1 voraus |
| 006 Abbruchmatrix | ACCEPTED_RISK_PROPOSED | fünf Abbruchtests statt 13 Punkten auf mehreren Systemen |
| 007 Schema 005 | ELIMINATED_BY_SIMPLIFICATION | Entwurf wird nicht gebaut; Schutz siehe AUDIT-021 |
| 008 falsches „vollständig“ | ELIMINATED_BY_SIMPLIFICATION | keine Altdaten, keine Teilprüfung |
| 009 Sicherung und Migration | ELIMINATED_BY_SIMPLIFICATION | neues Anfangsschema |
| 010 Wiederherstellung (P0) | ELIMINATED_BY_SIMPLIFICATION | eine Datei, Austausch von Hand bei ausgeschaltetem Cron |
| 011 Ziel des Vergleichs | FIX_REQUIRED, C | geprüftes Verfahren, Lage und Art |
| 012 Schwellen und Richtung | FIX_REQUIRED, C | wie 011 |
| 013 Aufwandsgrenze | FIX_REQUIRED, C | feste Grenzen, Prüfung vor Bestätigung |
| 014 Pflichtpunkte, Teilstrecken | ELIMINATED_BY_SIMPLIFICATION | feste Abschnittsgrenzen; Nahtregel wird getestet |
| 015 gemeinsamer Kartenstand | ACCEPTED_RISK_PROPOSED | nicht feststellbar; Folgeprüfung nach einer Woche |
| 016 Buchung und Fristen | FIX_REQUIRED, B | Buchung vor dem Senden, Restzeitregel |
| 017 Wochenmenge | ELIMINATED_BY_SIMPLIFICATION | Fair-Use + einfache Schutzgrenze statt 50/150 |
| 018 Ursachensuche | ELIMINATED_BY_SIMPLIFICATION | nur Links |
| 019 Mail und Feed | ACCEPTED_RISK_PROPOSED | seltene Doppelmail; kein Feed |
| 020 Hosting-Prüfung | EXTERNAL_VALIDATION_REQUIRED | G1, vorgezogen |
| 021 Beobachtbarkeit | FIX_REQUIRED, D | Cron-Anzeige und Warnmail |
| 022 Teststrategie | ELIMINATED_BY_SIMPLIFICATION | keine Verwaltung erwarteter Fehler; Tests stehen im selben PR |
| 023 Zwischenstände | ELIMINATED_BY_SIMPLIFICATION | kein Betrieb vor Block D |
| 024 Dokumente | FIX_REQUIRED, A | wie AUDIT-027 |

**Summe (AUDIT + ARCH-REVIEW):** 26 `FIX_REQUIRED` (16 + 10), 25 `ELIMINATED_BY_SIMPLIFICATION` (15 + 10), 3 `ACCEPTED_RISK_PROPOSED` (0 + 3), 3 `ALREADY_VERIFIED` (3 + 0), 2 `EXTERNAL_VALIDATION_REQUIRED` (1 + 1).
## 9. Implementierungsplan

| Block | Inhalt | Fertig, wenn | Zeilen Anwendung / Tests |
|---|---|---|---|
| **0 Hosting-Prüfung** | eine eigenständige PHP-Datei mit eigenem Token, ohne Anwendung; nach dem Lauf löschen | die sechs Fragen unten sind beantwortet | 150 / – |
| **A Ausbau** | Funktionen aus §3 entfernen, Konfiguration kürzen, AGENTS, README und Spezifikation an diesen Stand anpassen, alte Planungsdokumente als historisch kennzeichnen | übrige Tests grün, keine verwaisten Teile | 400 / Anpassungen |
| **B Ablauf** | neues Schema, `flock`, Worker, Setup, BRouter-Regeln, Veröffentlichen, Mail | Ablauf mit Testprovider vollständig, Abbruchtests grün | 1 800 / 900 |
| **C Vergleich** | Verfahren je Abschnitt, Nahtstellen, Straßenklasse, Zuordnung der Meldungen | Geometrietests grün | 800 / 700 |
| **D Oberfläche und Abnahme** | Karte, Editor, Links, Cron-Anzeige, Sicherung, **installationsfertiges ZIP für ALL-INKL** (siehe unten), Probebetrieb | Abnahme in §10 | 600 / 400 |

**Block D – installationsfertiges ZIP für ALL-INKL (verbindlich)**

- Ein **einfaches ZIP-Paket** genügt: keine Installer-Oberfläche, kein Deployment-Dienst, keine zusätzliche Infrastruktur.
- Enthält **alle für den Betrieb benötigten Dateien**, einschließlich der **Composer-Abhängigkeiten** (Laufzeit-`vendor/`, vor dem Packen ohne Dev-Abhängigkeiten erzeugt).
- **Nicht enthalten:** Entwicklungsabhängigkeiten, PHPUnit/PHPStan, Tests, Audit- und Experiment-Skripte, lokale Datenbanken oder andere `data/`-Inhalte aus der Entwicklung.
- Die **SQLite-Datenbank wird bei der Einrichtung automatisch** durch die Anwendung (Migrationen beim ersten Lauf) **initialisiert**; im Paket liegt nur die vorbereitete leere `data/`-Struktur mit Schutz vor Webzugriff.
- **Kurze Installationsanleitung** (z. B. `INSTALL.md` oder Abschnitt in der README): FTP-Upload ins Webroot oder Subdomain, `config/config.php` aus dem Beispiel anlegen, KAS-Cronjob mit Token-URL — **ohne SSH und ohne Composer** auf dem Hosting.
- ZIP-Erstellung erfolgt **lokal oder in CI** aus dem Repository; auf ALL-INKL ist nur Entpacken und Konfigurieren nötig.

Reihenfolge: **0 und A parallel** → B → C → D, je ein PR und ein Review. Block 0 unabhängig von der App. **G1 (Hosting-Prüfung) ist für Block B bestanden** (ALL-INKL, 2026-12); `flock`, SQLite und Schreibrechte außerhalb des Webroots sind verifiziert. Cron-Laufzeit, `flock` nach Prozessabbruch und Mailzustellung werden bis zur praktischen Inbetriebnahme nachgezogen.

**Block 0 beantwortet:**
1. Läuft PHP 8.2 oder neuer mit `pdo_sqlite`, `curl`, `mbstring`, `xmlreader`, und stehen 128 MB bereit?
2. Schließt `flock` einen zweiten, gleichzeitigen Aufruf aus, und ist die Sperre nach einem abgebrochenen Prozess frei?
3. Überlebt SQLite außerhalb des Webroots Schreiben aus zwei Aufrufen, und ist `data/` von außen nicht abrufbar?
4. Wie lange darf ein Aufruf laufen (Stufen 10, 25, 40 s), direkt und über den KAS-Cron? In welchem kleinsten Abstand ruft er auf?
5. Funktioniert eine einzelne HTTPS-Anfrage an BRouter mit gültigem Zertifikat?
6. Kommt eine Testmail an?
## 10. Regressionstests und Abnahme
Vorhandene Tests zu GPX, Geo, Planung, BRouter-Parser, Anmeldung, CSRF und Mindestpause bleiben. Dazu kommen:

| Bereich | Muss belegt sein |
|---|---|
| Vollständigkeit | fehlt ein Abschnitt technisch, gibt es weder „unverändert“ noch Meldungen noch „behoben“ |
| Zusatzstrecke | Stichfahrt, Schleife, doppelte Runde, Hin- und Rückweg, Abkürzung; Referenz und neu vertauscht ergibt das Gegenstück |
| Schwellen | parallele Verschiebung 24 m still, 26 m gemeldet; Länge 45 m still, 55 m gemeldet, bei verschobener Abtastung |
| Nahtstelle | dieselbe Abweichung vor, auf und hinter einer Abschnittsgrenze wird jedes Mal genau einmal gemeldet |
| Zufallsvergleich | kleine Zufallslinien gegen vollständige Rechnung, fester Startwert, wenige Sekunden |
| Aufwand | 312 km in voller Anwendung unter 128 MB und innerhalb eines Aufrufs; zu dichte Route wird beim Setup abgelehnt |
| Abbruch | Prozessende während der Anfrage, nach dem Speichern eines Abschnitts, im Vergleich, vor dem Veröffentlichen, zwischen Mail und Vermerk |
| Dauerfehler | Vergleich stürzt immer ab → Lauf endet, andere Routen laufen weiter |
| Gleichzeitigkeit | zweiter Worker tut nichts; Pause, Löschen oder Referenzwechsel während eines Laufs verhindert dessen Ergebnis |
| BRouter | Mengen, Pause, 403, 429 mit `Retry-After`, ungültige 200, versetzte Linie, „keine Route“ zweimal |
| Referenz | jede Änderung per SQL abgewiesen; kein `REPLACE` im Code |
| Meldungen | unverändert ohne Mail; schleichende Änderung meldet irgendwann; ignoriert und stark verändert meldet wieder |
| Sicherung | beschädigte Kopie wird erkannt; Rückspielen nach Anleitung einmal durchgeführt |

**Abnahme vor Dauerbetrieb**
1. Alle Tests und PHPStan grün auf der PHP-Version des Hostings.
2. Hosting-Prüfung bestanden (G1).
3. Mallorca 312 mit echtem GPX eingerichtet und auf der Karte geprüft.
4. Eine Prüfung ohne Änderung bleibt still. Eine absichtlich falsche Referenz erzeugt genau die erwartete Meldung samt Mail.
5. Zwei Wochen Probebetrieb ohne hängenden Lauf und ohne Auffälligkeiten bei BRouter (Fair-Use eingehalten).
## 11. Risiken und externe Blocker
### 11.1 Entscheidungen des Nutzers
1. **Altdaten:** Nach den Projektunterlagen gab es nie einen Produktivbetrieb. Darf das Schema deshalb neu beginnen? Das ändert die bisherige Regel, bestehende Migrationen nie anzufassen.
2. **Restrisiken:** Sind die drei Punkte aus §8 (weniger Abbruchtests, unbekannter Kartenstand, seltene Doppelmail) in Ordnung?
3. **Straßenklasse:** Soll der Hinweis bei gleichem Verlauf nur angezeigt werden oder auch eine Mail auslösen? Vorschlag: nur anzeigen, da auch reine Umbenennungen in OSM ihn auslösen.
4. **Ursachen:** Genügen Links ohne automatisch genanntes Changeset?
### 11.2 Verbleibende Risiken
- **Verschiebungen unter 25 m** meldet der Verlauf nicht. Der Hinweis zur Straßenklasse fängt nur einen Teil davon ab. Kleiner lässt sich die Toleranz kaum wählen, ohne ständig Zeichenkorrekturen zu melden.
- **Vergleich je Abschnitt** ist nicht erprobt. Scheitert der Nahttest, bleibt der Vergleich der ganzen Route; er wurde im Prototyp bis 312 km mit höchstens 68 MB gemessen, bei 600 km mit 118 MB.
- **BRouter-Änderungen** an Version oder Profil sehen wie OSM-Änderungen aus. Nur die Version ist erkennbar.
- **Ausgefallener Cron** kann sich nicht selbst per Mail melden. Sichtbar wird er erst in der Oberfläche. Ein hängender Prozess hält die Sperre, bis das Hosting ihn beendet.
- **Rückgespielte Sicherung** vergisst jüngere Meldungen und Zähler; doppelte Mails sind möglich.
### 11.3 Externe Blocker
| Tor | Inhalt | Blockiert |
|---|---|---|
| G1 | Hosting-Prüfung einschließlich KAS-Cron (enthält das frühere G3) | Dauerbetrieb (bestanden für Block B); KAS-Cron-Laufzeit offen bis Inbetriebnahme |
| G5 | echte Mallorca-312-GPX mit Sichtprüfung | Abnahme |

G2 (gesonderte BRouter-Zustimmung) und G4 (Overpass/OSM) **entfallen**. BRouter: Fair-Use der veröffentlichten Vorgaben. **Offene Punkte für die Umsetzung, nicht vorab zu erforschen:** genaue Form der OSMCha-Links; ob die Abschnittsplanung ohne Position der Punkte auf dem GPX auskommt (Grundlage für AUDIT-030); Häufigkeit des Straßenklassen-Hinweises bei echten Routen.
## 12. Aufwand im Vergleich
Schätzung aus dem heutigen Codeumfang und dem Prototyp, kein Messwert. Gelöschte Zeilen sind nicht mitgezählt.

| | R1–R13 | Scope-Reset | Ersparnis |
|---|---:|---:|---:|
| PRs | 19 | 4 und die Hosting-Prüfung | rund 80 % |
| Neu oder geändert, Anwendung (ohne Block 0) | 10 400 Zeilen | rund 3 600 | rund 65 % |
| Neu oder geändert, Tests | 13 000 Zeilen | rund 2 000 | rund 85 % |
| Umfang von `src/` danach | weiter wachsend, heute 17 300 Zeilen | rund 9 800 | |

**Reihenfolge:** Block 0 (Hosting) und **Block A** parallel; **Block B** nach bestandenem Block 0 (erledigt).
