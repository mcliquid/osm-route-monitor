> **Historisch / nicht normativ.** Dieses Dokument beschreibt den früheren Re-Audit- oder Sanierungsplan vor dem Scope-Reset. Maßgeblich ist [SCOPE_RESET.md](SCOPE_RESET.md).
# Nachverfolgung des Architekturreviews

Stand: 2026-12-24 · Block R0 · Grundlage: unabhängiges Architekturreview von Codex (24 Befunde, R0 freigegeben, R1–R12 nicht)

Zulässige Status: `OPEN`, `DESIGN_IN_PROGRESS`, `DESIGN_READY_FOR_REVIEW`, `EXTERNAL_VALIDATION_REQUIRED`. `DESIGN_READY_FOR_REVIEW` heißt: Entwurf vollständig und, wo möglich, im Prototyp geprüft. Es heißt **nicht** umgesetzt oder bestätigt; das entscheidet nur die unabhängige Prüfung.

Kurzformen: „Arch“ = [REAUDIT_ARCHITECTURE.md](REAUDIT_ARCHITECTURE.md), „Plan“ = [REAUDIT_IMPLEMENTATION_PLAN.md](REAUDIT_IMPLEMENTATION_PLAN.md), „Tests“ = [REAUDIT_TEST_PLAN.md](REAUDIT_TEST_PLAN.md). Versuche: `C:\Users\mc\Documents\osm-route-monitor-r0-experiments\` (außerhalb des Repositorys), Anleitung dort in `README.md`.

## 1. Übersicht

| Befund | Prio | Thema | Block | Status |
|---|---|---|---|---|
| 001 | P1 | Altläufe mit eigenen Meldungen | R2b | DESIGN_READY_FOR_REVIEW |
| 002 | P1 | Wiederholung ohne Fortschritt | R4a | DESIGN_READY_FOR_REVIEW |
| 003 | P1 | Zustands- und Lesematrix | R4a, R4b | DESIGN_READY_FOR_REVIEW |
| 004 | P1 | Fairness | R4b | DESIGN_READY_FOR_REVIEW |
| 005 | P1 | Lease schützt nicht den Aufruf | R3, R5a | DESIGN_READY_FOR_REVIEW |
| 006 | P1 | Abbruchmatrix | R1b, R4a | DESIGN_READY_FOR_REVIEW |
| 007 | P1 | Schema 005 | R2b | DESIGN_READY_FOR_REVIEW |
| 008 | P1 | falsches `full` | R2b, R6 | DESIGN_READY_FOR_REVIEW |
| 009 | P1 | Migration und Sicherungsfenster | R2a, R2b | DESIGN_READY_FOR_REVIEW |
| 010 | **P0** | Wiederherstellung | R2a, R10 | DESIGN_READY_FOR_REVIEW |
| 011 | P1 | fachliches Ziel des Vergleichs | R7a, R7b | DESIGN_READY_FOR_REVIEW |
| 012 | P1 | Schwellen, Lage, Richtung | R7a | DESIGN_READY_FOR_REVIEW |
| 013 | P1 | Aufwandsgrenze | R7a, R7b | DESIGN_READY_FOR_REVIEW |
| 014 | P1 | Pflichtpunkte, Teilstrecken | R7a, R7b | DESIGN_READY_FOR_REVIEW |
| 015 | P1 | gemeinsamer Kartenstand | R6 | DESIGN_READY_FOR_REVIEW |
| 016 | P1 | Reservierung und Fristen | R5a, R5b | DESIGN_READY_FOR_REVIEW |
| 017 | P1 | Wochenmenge | R5a, R6 | DESIGN_READY_FOR_REVIEW |
| 018 | P1 | Ursachensuche | R8a, R8b | DESIGN_READY_FOR_REVIEW |
| 019 | P1 | Mail und Feed | R4a, R9 | DESIGN_READY_FOR_REVIEW |
| 020 | P1 | Hosting-Prüfung | R11 | DESIGN_READY_FOR_REVIEW |
| 021 | P2 | Beobachtbarkeit, Oberfläche | R12 | DESIGN_READY_FOR_REVIEW |
| 022 | P1 | Teststrategie | R1a, R1b | DESIGN_READY_FOR_REVIEW |
| 023 | P2 | Zwischenstände | R2a–R9 | DESIGN_READY_FOR_REVIEW |
| 024 | P3 | Dokumente | R0 | DESIGN_READY_FOR_REVIEW |

## 2. Einzelnachweis

Die Status stehen in §1. „Beleg“ nennt nur eigene Versuche für R0. Steht dort „kein Versuch“, ist der Entwurf nur durchdacht.

### ARCH-REVIEW-001 (P1)
- **Problem / Gegenbeispiel:** Löschen von Abweichungen eines Altlaufs scheitert an `findings.latest_deviation_id`; ein vorhandenes `detected` wird sonst zu `seen` und verliert den Mailauftrag. Nachgestellt mit beiden Fremdschlüsseln.
- **Lösung:** einmalige Einordnung in fünf Klassen auf der Kopie, nichts wird gelöscht; Abschluss aus vorhandenen Ereignissen; Mehrdeutiges wird `blocked` und neu geprüft.
- **Alternative zum Vorschlag:** keine, nur ausgearbeitet.
- **Stellen:** Arch §4.7 · Plan R2b · **Tests:** T-LEG-01…11
- **Beleg:** `schema/`, Gruppe legacy: 51 von 51.
- **Annahme / extern:** Es gibt keine weiteren Altmuster als die geprüften; unbekannte fallen in „mehrdeutig“. / –

### ARCH-REVIEW-002 (P1)
- **Problem / Gegenbeispiel:** Dauerfehler in der Veröffentlichung, erneute Auswertung setzt den Zähler zurück, Schleife ohne Ende.
- **Lösung:** Phase `publishing`; Fortschritt nur durch neue Einheit oder einmaligen Wechsel; genau fünf Versuche; `blocked` schreibt keine Routenzeile, Folgetermin wird abgeleitet.
- **Alternative:** keine zusätzliche Diagnosetabelle für Folgejobs; Ableitung aus gesperrten Läufen genügt und kann nicht selbst fehlschlagen.
- **Stellen:** Arch §4.2, 4.4 · Plan R4a · **Tests:** T-PUB, T-CRASH-C3/C8/C10
- **Beleg:** `jobs/`: 29 von 29, Dauerfehler in fünf Tabellen, 10 Abbruchpunkte dreifach, fünf Abstürze hintereinander.
- **Annahme / extern:** Laufzeile selbst ist beschreibbar; sonst 503. / –

### ARCH-REVIEW-003 (P1)
- **Problem / Gegenbeispiel:** mehrere Übergänge ohne eindeutigen Vertrag; Akzeptieren während der Ursachensuche brach den Lauf ab.
- **Lösung:** 16 Übergänge mit Akteur, Voraussetzung, Commit, Verhalten bei Abbruch und Wiederholung; Setup merkt den Status davor; Akzeptieren bricht nicht ab.
- **Alternative:** bei neuem Analysebedarf kein Rücksprung, sondern Ursache `unknown`. Einfacher und sicher endlich.
- **Stellen:** Arch §4.1–4.5 · Plan R4a, R4b · **Tests:** T-STATE, T-RE-003, T-UI-11
- **Beleg:** Veröffentlichung und Sperre in `jobs/`; für Setup-Übergänge Z14–Z16 kein Versuch.
- **Annahme / extern:** alle Leser werden in R4a gefunden; Prüfer sucht gezielt. / –

### ARCH-REVIEW-004 (P1)
- **Problem / Gegenbeispiel:** derselbe Lauf wird bei 3 s Rest endlos gewählt; manueller Nachschub verdrängt alles.
- **Lösung:** Ausschluss für den Rest des Slices, Vorrang für Wartende über 24 h, feste Plätze für Mail und Sicherung.
- **Alternative / eigener Befund:** Die Regeln des Reviews allein genügten nicht. Eine auf Kontingent wartende manuelle Prüfung hielt in der Simulation alle regulären auf (R0-NEU-1). Deshalb Annahme nur bei freier Gesamtmenge.
- **Stellen:** Arch §4.6 · Plan R4b · **Tests:** T-QUEUE
- **Beleg:** `quota/`: größter Abstand 7,15 Tage, nach 48 h Ausfall 8,99; die fehlerhafte erste Regel samt Ergebnis ist aufbewahrt.
- **Annahme / extern:** Simulation, nicht der echte Zeitplaner; Cron alle 10 min. / G3

### ARCH-REVIEW-005 (P1)
- **Problem / Gegenbeispiel:** zwei Anfragen mit 10 ms Abstand nach Übernahme eines angehaltenen Prozesses.
- **Lösung:** prozessgebundene Dateisperre je Host bis zum gespeicherten Ausgang, keine Übernahme, Quarantäne nach unbekanntem Ausgang; Zusagen je Vorgang getrennt.
- **Alternative:** keine; Vorschlag übernommen und geprüft.
- **Stellen:** Arch §3 · Plan R3, R5a · **Tests:** T-LEASE, T-SEND-01…09
- **Beleg:** `locks/`: Windows 12 von 12 (97 Anfragen, keine Überlappung, Beenden und Anhalten an je mehreren Punkten); Linux: Sperre bleibt bei `SIGSTOP`, löst sich bei `SIGKILL`.
- **Annahme / extern:** Hosting unterstützt `flock` zwischen Prozessen. / **G1**

### ARCH-REVIEW-006 (P1)
- **Problem / Gegenbeispiel:** ein gemeinsamer Sollwert „nach zwei Slices“ passt nicht, schon vier Kacheln widerlegen ihn.
- **Lösung:** eigener Sollwert je Punkt, vor und nach dem Commit; Fristen in fälligen Einheiten; echtes Beenden und Anhalten.
- **Alternative:** keine.
- **Stellen:** Arch §4.3 · Tests §2.5, 4.3 · Plan R1b · **Tests:** T-CRASH-C1…C13, T-RAND
- **Beleg:** gleiches Vorgehen in `generations/`, `locks/`, `schema/`, `jobs/` mit echten Prozessen; die Punkte C6, C7, C9, C13 ohne eigenen Versuch.
- **Annahme / extern:** – / –

### ARCH-REVIEW-007 (P1)
- **Problem / Gegenbeispiel:** `NOT NULL` verhindert „unbekannt“; `INSERT OR REPLACE` tauscht eine bestätigte Referenz aus; `is_loop` und fremde Zugehörigkeit ungeschützt.
- **Lösung:** neuer Entwurf 005: Tabellen neu aufgebaut, zusammengesetzte Schlüssel, Erlaubnis nur für `confirmed → superseded`, Trigger vor dem Einfügen, Schutztest über `table_xinfo`.
- **Alternative:** keine Trennung in Nutzdaten- und Statustabelle. Der vollständige Trigger mit Spaltentest leistet dasselbe mit weniger Umbau aller Leser.
- **Stellen:** Arch §5 · Plan R2b, Anhang A · **Tests:** T-GUARD, T-MIG
- **Beleg:** `schema/`, Gruppe protect: 142 von 142, beide Trigger-Modi; `compat/`: vorhandene Testsuite.
- **Annahme / extern:** Schreibzugriff nur durch die Anwendung. / –

### ARCH-REVIEW-008 (P1)
- **Problem / Gegenbeispiel:** eine Zeile mit Index 93 und ohne Geometrie galt als `full`.
- **Lösung:** Beweis über Plan, Grenzen, Geometrie und Anschlüsse; Altstände `legacy`, nur als früherer Stand; letzter Vollstand vor Bereinigung geschützt.
- **Alternative:** keine.
- **Stellen:** Arch §5.3, 7.7 · Plan R2b, R6 · **Tests:** T-RE-031, T-RE-004
- **Beleg:** `schema/`, Gruppe coverage: 11 von 11 einschließlich des Gegenbeispiels. Anzeige und Bereinigung ohne Versuch.
- **Annahme / extern:** Grenzen 500 m und 50 m sind Setzungen. / –

### ARCH-REVIEW-009 (P1)
- **Problem / Gegenbeispiel:** Zeit zwischen Sicherung und Migration ungeschützt; `suppressed` überlebte vor `pending`; Archiv ohne Löschkaskade.
- **Lösung:** Migration nur auf der Kopie, danach ein Umschaltpunkt; Reihenfolge `sent, pending, failed, suppressed`; Archiv hängt am Lauf.
- **Alternative:** statt Sicherung **vor** der Migration bleibt der alte Stand selbst als Generation bestehen. Damit entfällt das Fenster ganz.
- **Stellen:** Arch §2.4–2.6, 5.1 · Plan R2a, R2b · **Tests:** T-MIG, T-RE-032, T-GEN-24
- **Beleg:** `schema/`, Gruppe migrate: 42 von 42; `locks/linux.py` und Windows: Lesen unter fremder Schreibsperre.
- **Annahme / extern:** Platz für drei Generationen. / G1

### ARCH-REVIEW-010 (P0)
- **Problem / Gegenbeispiel:** Prozessende zwischen Datenbank- und GPX-Tausch lässt gemischten oder fehlenden Bestand zurück.
- **Lösung:** vollständige Generationen, Kontrolldatenbank, Zugangssperre für alle Einstiege, Umschalten in einer Transaktion, Mail- und Mengenabgleich außerhalb des Wiederhergestellten.
- **Alternative:** SQLite-Kontrolldatei aus den beiden genannten Möglichkeiten gewählt. Zusätzlich `base_seq`, weil zwei parallele Vorbereitungen sonst nacheinander aktiv wurden (R0-NEU-2).
- **Stellen:** Arch §2 · Plan R2a, R10, Anhang B · **Tests:** T-GEN, T-RE-012
- **Beleg:** `generations/`: 237 von 237; 19 Punkte mit echtem Beenden, 8 Schadensarten, fünf Wechsel unter vier Lesern ohne gemischten Stand; `control-test.py` 14 von 14.
- **Annahme / extern:** kein Schutz bei Stromausfall oder Absturz des Betriebssystems; physisch volle Platte nicht geprüft; Prototyp nur unter Windows ausgeführt. / **G1**

### ARCH-REVIEW-011 (P1)
- **Problem / Gegenbeispiel:** Kette ist optimal, aber Lage, Mehrdeutigkeit und Zusammenfassung fehlen.
- **Lösung:** Kern bleibt; echte Bogenlängen, Bereiche möglicher Lagen, Zuordnung der Meldungen eins zu eins.
- **Alternative:** Rechnen in fester Reihenfolge der Linien statt zweier getrennter Richtungen; Spiegelung gilt dadurch durch Konstruktion.
- **Stellen:** Arch §6.1–6.4 · Plan R7a, R7b · **Tests:** T-GEOM-01…14, 90, 91, T-MATCH
- **Beleg:** `geometry/`: 600 Zufallspaare gegen vollständige Rechnung, 240 Zufallsrouten vollständig gefunden und gespiegelt, 3 000 Zuordnungen.
- **Annahme / extern:** Prototyp in ebenen Metern; keine echten BRouter-Linien. / G5

### ARCH-REVIEW-012 (P1)
- **Problem / Gegenbeispiel:** 46 m wurden in 60 von 100 Lagen gemeldet; zwei Stiche ergaben vorwärts zwei, rückwärts einen Treffer; Zickzack mit 2 km Mehrlänge blieb unsichtbar.
- **Lösung:** seitlicher statt punktweiser Abstand; genaue Längen; Zusammenfassen auf beiden Achsen; fünf Arten; Hinweis bei verteilter Mehrlänge; Fehlerschranke beim größten Abstand; fehlende Straßenklasse ist nie gleich.
- **Alternative:** Zickzack nur als Hinweis ohne Mail, da er von Zeichenungenauigkeit nicht sicher zu trennen ist.
- **Stellen:** Arch §6.2, 6.3, 6.8, 6.9 · Plan R7a · **Tests:** T-GEOM-20…87, 92
- **Beleg:** `result-sweep.txt`: bis 49,8 m 0 von 200, ab 50,2 m 200 von 200; alle Fälle des Reviews in `show.txt`; Rauschen bis ±5 m ohne Meldung.
- **Annahme / extern:** Eine 51 m breite Umfahrung heißt in 4 von 100 Lagen noch „zusätzlich“ statt „ersetzt“; stark korreliertes GPS-Rauschen nicht abgedeckt. / G5

### ARCH-REVIEW-013 (P1)
- **Problem / Gegenbeispiel:** 49 Millionen Besuche bei `K` = 2; 0,10,0,10 … weicht von sich selbst ab.
- **Lösung:** Grenzen für Besuche, Paare, Zeilenbreite und Speicher; Besuche werden vorab gezählt; identische Linien sofort leer; Übergröße wird gemerkt.
- **Alternative:** keine Zeitgrenze innerhalb der Rechnung; die Besuchsgrenze ist deterministisch, eine Uhr nicht.
- **Stellen:** Arch §6.7 · Plan R7a, R7b · **Tests:** T-PERF, T-GEOM-87
- **Beleg:** `result-resources-sequential.txt`: 312 km höchstens 3,5 s und 68 MB; Übergrößen in 0,02 bis 3,4 s abgelehnt.
- **Annahme / extern:** Messung **nicht** in der Anwendung und nicht auf dem Hosting; 600 km liegen mit 118 MB fast an der Grenze. / **G1**

### ARCH-REVIEW-014 (P1)
- **Problem / Gegenbeispiel:** 0, 800, 200, 1 000 m: Teilkette trifft drei Punkte, eine Lösung gibt es nicht.
- **Lösung:** geschichtete Rechnung mit Pflichtbesuch, festen Enden, gespeicherter Lage bei Gleichstand; getrennte Bereiche, offene Ränder ungeklärt.
- **Alternative:** keine.
- **Stellen:** Arch §6.5, 6.6 · Plan R7a, R7b, R5b · **Tests:** T-WP, T-SEAM, T-RE-006, 030
- **Beleg:** `result-waypoints.txt`: 4 000 Fälle, davon 2 484 unlösbar, ohne Fehler; Naht in 240 von 240 Zufallsrouten unsichtbar. Offene Ränder ohne eigenen Versuch.
- **Annahme / extern:** – / –

### ARCH-REVIEW-015 (P1)
- **Problem / Gegenbeispiel:** Datenwechsel zwischen zwei Chunks bei gleichen Kennungen.
- **Lösung:** drei getrennte Achsen; keine Wiederverwendung; unbekannt ist mit Zustimmung bestätigbar, widersprüchlich nie; ein vollständiger Neustart.
- **Alternative:** zweite Probe nur bei Setup und bei Abweichungen, um Anfragen zu sparen.
- **Stellen:** Arch §7.4, 7.5 · SPECIFICATION §8.3 · Plan R6 · **Tests:** T-RE-005, 010, 029, 035
- **Beleg:** Bestätigungsregeln in `schema/`; das übrige Verhalten ohne Versuch. Dass ein Wechsel unerkannt bleiben kann, ist nicht lösbar und wird angezeigt.
- **Annahme / extern:** BRouter nennt den Kartenstand weiterhin nicht. / –

### ARCH-REVIEW-016 (P1)
- **Problem / Gegenbeispiel:** erste Anfrage des Tages findet keine Zählerzeile und wartet täglich weiter.
- **Lösung:** gezählt werden Journalzeilen; Fristen mit Reserve, abgerundete Millisekunden; vollständiges `Retry-After`; 403 nur durch den Nutzer; atomare halb offene Probe.
- **Alternative:** kein Zähler zum Vorbelegen nötig. `overpass.timeout_s` sinkt auf 20, weil 60 s nie in den Aufruf passen (R0-NEU-4).
- **Stellen:** Arch §3.3–3.5, 7.1, 7.6 · Plan R5a, R5b · **Tests:** T-SEND-10…26, T-RE-008, 011
- **Beleg:** `locks/`: Tagesmenge 20 genau eingehalten. Fristen, halb offene Probe und Namensauflösung ohne Versuch.
- **Annahme / extern:** 28 s Laufzeit; 20 s reichen Overpass meistens. / **G1, G3**

### ARCH-REVIEW-017 (P1)
- **Problem / Gegenbeispiel:** 63 je Woche waren kein Höchstwert; erlaubt waren 1 050 Routing-Anfragen je Woche.
- **Lösung:** 50 je Tag und 150 je sieben Tage für Routing, eigene Mengen je Dienst; Aufnahme nach tatsächlichen Chunks; Rückstand sichtbar; FEASIBILITY neu.
- **Alternative:** 150 statt 63 als Höchstmenge; 63 würde schon neun Routen à 8 Chunks ausschließen.
- **Stellen:** Arch §7.1–7.3 · FEASIBILITY §3 · Plan R5a, R6 · **Tests:** T-LOAD
- **Beleg:** `quota/result.txt`: höchstens 138 bei hoher Last; 9 × 15 wird durch die Aufnahme abgelehnt.
- **Annahme / extern:** Werte sind Vorschläge. / **G2**

### ARCH-REVIEW-018 (P1)
- **Problem / Gegenbeispiel:** leeres, gültiges XML galt als „keine Änderung gefunden“; Verlassen des Gebiets galt als Löschung.
- **Lösung:** Antwort, Fenster und Gebiet getrennt belegen; feste Reihenfolge der Bewertung; `deleted`, `left_area`, `unknown`; Zustand je Attribution und ID.
- **Alternative:** Kandidat bei unvollständiger Suche bleibt als Hinweis mit Zusatz sichtbar.
- **Stellen:** Arch §8 · Plan R8a, R8b · **Tests:** T-RE-014, 015, 016, 025, 033, 034
- **Beleg:** kein Versuch außer den Schemafeldern.
- **Annahme / extern:** Form echter Antworten. / **G4**

### ARCH-REVIEW-019 (P1)
- **Problem / Gegenbeispiel:** mehrere Ereignisse einer Meldung je Lauf; Claim-Übernahme zwischen Versand und Bestätigung.
- **Lösung:** dauerhafte Ereigniskennung, Schnappschuss, feste Verknüpfung Auftrag–Ereignis, Claim mit Token und Epoche, Sendesperre auch für Mail, `unclear`, Journal außerhalb der Generation.
- **Alternative:** keine.
- **Stellen:** Arch §2.7, 9 · Plan R4a, R9 · **Tests:** T-MAIL, T-RE-022, T-GEN-36
- **Beleg:** Abgleich nach Wiederherstellung in `generations/`; Unveränderlichkeit in `schema/`. Versandablauf selbst ohne Versuch.
- **Annahme / extern:** `mail()`-Annahme ist keine Zustellung. / **G1**

### ARCH-REVIEW-020 (P1)
- **Problem / Gegenbeispiel:** getrennte Testdatenbank und gemeinsame Mengen widersprachen sich; 403 auf ein Verzeichnis beweist nichts für dessen Dateien.
- **Lösung:** Testdaten getrennt, echte Anfragen im gemeinsamen Journal; Webroot-Prüfung durch den Browser mit zufälliger Datei; Laufzeit in Stufen; eigenes Geheimnis.
- **Alternative:** Browser statt Selbstaufruf des Servers, der bei nur einem PHP-Platz hängen kann.
- **Stellen:** Arch §10.1 · HOSTING_SMOKE §2 · Plan R11 · **Tests:** T-RE-013
- **Beleg:** kein Versuch.
- **Annahme / extern:** – / **G1, G3**

### ARCH-REVIEW-021 (P2)
- **Problem / Gegenbeispiel:** 204 bei belegtem Worker sah wie ein gesunder Cron aus.
- **Lösung:** fünf getrennte Zeitwerte, fünf Anzeigen; Knopf „Weiterarbeiten“; Bedienung per Berührung.
- **Alternative:** keine.
- **Stellen:** Arch §10.2, 10.3 · Plan R12 · **Tests:** T-RE-023, T-UI
- **Beleg:** kein Versuch.
- **Annahme / extern:** – / G3

### ARCH-REVIEW-022 (P1)
- **Problem / Gegenbeispiel:** passender Fehlertext verdeckt eine zweite Regression; gelöschter Test fällt nicht auf; Netzsperre erfasst cURL nicht.
- **Lösung:** Inventar mit Datensätzen, strukturierte Fehlercodes, Start- und Endzeilen, 14 Negativtests des Prüfprogramms, Netzsperre im Betriebssystem, vier PHP-Versionen.
- **Alternative:** keine.
- **Stellen:** Tests §1, 2, 6 · Plan R1a, R1b · **Tests:** T-CI-01…14
- **Beleg:** kein Versuch; das Prüfprogramm entsteht in R1a.
- **Annahme / extern:** CI-Umgebung erlaubt eine Netzsperre im Betriebssystem. / –

### ARCH-REVIEW-023 (P2)
- **Problem / Gegenbeispiel:** alter Code löscht die Lease-Zeile, die R3 voraussetzt.
- **Lösung:** Übergangstabelle; `release` wird schon in R2b angepasst; echte Sender im Code abgeschaltet; Rückweg = vorige Generation plus voriger Code.
- **Alternative:** zusätzliche Teilung in R1a/b, R2a/b, R4a/b, R5a/b, R8a/b.
- **Stellen:** Plan §2, 3, 5 · Arch §10.4 · **Tests:** T-ROLL, T-LEASE-07
- **Beleg:** `compat/`: Mein erster Text behauptete, 005 vertrage sich mit altem Code. Gemessen: 66 von 451 Tests scheiterten; mit drei angepassten Schreibpfaden 19, alle in Testdaten oder Erwartungen (R0-NEU-7). Die übrigen Übergänge sind nicht gemessen.
- **Annahme / extern:** Schätzung der Blockgrößen. / –

### ARCH-REVIEW-024 (P3)
- **Problem / Gegenbeispiel:** widersprüchliche Regeln zu GPX-Import, Reihenfolge, Tokenlänge und Zuständigkeit.
- **Lösung:** Vorrang in Arch §0 und AGENTS.md; zwölf Dokumente angeglichen; Token einheitlich 32 Byte = 64 Hex-Zeichen; geplante Regeln tragen ihren Block; Historisches gekennzeichnet.
- **Alternative:** Fassung 1 der drei Vorschläge ist mit SHA-256 benannt, aber nicht im Repository aufbewahrt, weil Commits in R0 nicht erlaubt waren.
- **Stellen:** alle · Plan R0, R13 · **Tests:** T-RE-027
- **Beleg:** Suche nach widersprüchlichen Aussagen und Verweisen; siehe §5.
- **Annahme / extern:** – / –

## 3. Die 35 Auditbefunde

„Urteil“ = Bewertung der **ersten** Planfassung durch das Review. Der neue Status betrifft nur den Entwurf; im Code ist kein Befund behoben worden.

| AUDIT | Urteil im Review | Was die neue Fassung ergänzt | Reviewbefund | Block | Status |
|---|---|---|---|---|---|
| 001 | INCOMPLETE | Zähler, Setup-Abbruch, Folgejob | 002, 003 | R4b | DESIGN_READY_FOR_REVIEW |
| 002 | INCOMPLETE | Dauerfehler, alte Ereignisse | 001, 002 | R4a | DESIGN_READY_FOR_REVIEW |
| 003 | INCOMPLETE | Zustandsänderung bricht nicht ab, alle Leser | 003 | R4a | DESIGN_READY_FOR_REVIEW |
| 004 | INCORRECT | `unknown` nie im Download | 008 | R6 | DESIGN_READY_FOR_REVIEW |
| 005 | INCOMPLETE | Wiederverwendung ganz gestrichen | 015 | R6 | DESIGN_READY_FOR_REVIEW |
| 006 | INCOMPLETE | alle Pflichtpunkte, feste Enden | 014 | R7a, R7b | DESIGN_READY_FOR_REVIEW |
| 007 | INCOMPLETE | Lage, Phase, Zusammenfassung, Dichte | 011–013 | R7a, R7b | DESIGN_READY_FOR_REVIEW |
| 008 | INCORRECT | Journal, Reserve, dauerhafte Profilaufgabe | 004, 016 | R5a, R4a | DESIGN_READY_FOR_REVIEW |
| 009 | INCORRECT | Sendesperre, getrennte Zusagen | 005 | R3, R5a | DESIGN_READY_FOR_REVIEW |
| 010 | SUFFICIENT | Ausbau in allen Einstiegen benannt | 015 | R6 | DESIGN_READY_FOR_REVIEW |
| 011 | INCOMPLETE | Referenzabstand, Ersteinrichtung, Fähre, halb offen | 016 | R5b | DESIGN_READY_FOR_REVIEW |
| 012 | INCORRECT | Generationen | 010 | R2a, R10 | DESIGN_READY_FOR_REVIEW |
| 013 | INCOMPLETE | Sperre, Stufen, echte Mengen | 020 | R11 | DESIGN_READY_FOR_REVIEW |
| 014 | INCORRECT | `NULL` erlaubt, mehrere Via-Wege | 007, 018 | R2b, R8b | DESIGN_READY_FOR_REVIEW |
| 015 | INCOMPLETE | Belegstärke, offener Rand, Verfahren | 018 | R8b | DESIGN_READY_FOR_REVIEW |
| 016 | INCOMPLETE | Verlassen des Gebiets | 018 | R8b | DESIGN_READY_FOR_REVIEW |
| 017 | PRESERVE_VERIFIED | ab R1b dauerhaft grün | 022 | R1b | DESIGN_READY_FOR_REVIEW |
| 018 | PRESERVE_VERIFIED | ab R1b dauerhaft grün | 022 | R1b | DESIGN_READY_FOR_REVIEW |
| 019 | PRESERVE_VERIFIED | grün ab R1b, Pause ab Ende in R5a | 005 | R1b, R5a | DESIGN_READY_FOR_REVIEW |
| 020 | INCOMPLETE | Durchgang, Versuch, unbekannt getrennt | 016 | R4a, R5a | DESIGN_READY_FOR_REVIEW |
| 021 | INCORRECT | `REPLACE`, Zugehörigkeit, neue Spalten | 007 | R2b | DESIGN_READY_FOR_REVIEW |
| 022 | INCOMPLETE | Kennungen, Altaufträge, Claims, alle Felder | 019 | R4a, R9 | DESIGN_READY_FOR_REVIEW |
| 023 | INCOMPLETE | Beginn, Ende, 204, Fortschritt getrennt | 021 | R12 | DESIGN_READY_FOR_REVIEW |
| 024 | INCOMPLETE | mehrere Slices, Rückkehr, Berührung, ohne JS | 021 | R12 | DESIGN_READY_FOR_REVIEW |
| 025 | EXTERNAL_VALIDATION_REQUIRED | Zustand je Attribution und ID | 018 | R8a | EXTERNAL_VALIDATION_REQUIRED (G4) |
| 026 | INCORRECT | Inventar und Negativtests | 022 | R1a | DESIGN_READY_FOR_REVIEW |
| 027 | INCOMPLETE | alle Dokumente, Token, Mengen, Vorrang | 024 | R0, R13 | DESIGN_READY_FOR_REVIEW |
| 028 | INCORRECT | Einordnung ohne Löschen, `publishing` | 001, 002 | R2b, R4a | DESIGN_READY_FOR_REVIEW |
| 029 | SUFFICIENT | Vergleich nur gegen Referenz | 015 | R6 | DESIGN_READY_FOR_REVIEW |
| 030 | INCOMPLETE | 299/300/301 m, Mindestlänge, Altwerte | 014 | R7b | DESIGN_READY_FOR_REVIEW |
| 031 | INCORRECT | Beweis statt Zeilenzahl | 008 | R2b, R6 | DESIGN_READY_FOR_REVIEW |
| 032 | INCOMPLETE | Versandfähigkeit, Lebensdauer des Archivs | 009 | R2b | DESIGN_READY_FOR_REVIEW |
| 033 | SUFFICIENT | unverändert übernommen | 018 | R8b | DESIGN_READY_FOR_REVIEW |
| 034 | INCOMPLETE | leer ist kein Nachweis, Alt-Zwischenspeicher | 018 | R8a | DESIGN_READY_FOR_REVIEW |
| 035 | INCOMPLETE | nur fachliche Fehler, gemeinsame Folgekette | 015 | R6 | DESIGN_READY_FOR_REVIEW |

## 4. Während R0 neu gefundene Probleme

R0-NEU-1 bis 7 mit Beleg und Lösung: Arch §12. Status jeweils `DESIGN_READY_FOR_REVIEW`.

## 5. Was für die erneute Prüfung wichtig ist

**Ohne eigenen Versuch entworfen**, deshalb besonders zu prüfen: Setup-Übergänge (Z14–Z16), Ablauf der Ursachensuche, Mailversand mit Claim, Hosting-Prüfung, Oberfläche, CI-Prüfprogramm, offene Ränder, halb offene Probe.

**Nicht geprüft und nicht zugesagt:** Stromausfall, Absturz des Betriebssystems, physisch volle Platte, Verhalten auf ALL-INKL, echte Antworten der Dienste, Generationen unter Linux, das Zusammenspiel der Prototypen in der Anwendung.

**Dokumentprüfung:** Suche nach veralteten Aussagen zu Überspringen, Wiederverwendung, Mengen, Restore und Freigabe in allen geänderten Dateien; Prüfung aller relativen Verweise und Testkennungen.
