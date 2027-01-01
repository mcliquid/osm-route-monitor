# Ursachenanalyse für Routingabweichungen: Analyse und Plan

Stand: 2027-01-01 · Codebasis `ce3e47a` · Vorschlag zur Entscheidung, noch nichts umgesetzt

Belegarten in diesem Dokument:

- **[Code]** im Repository nachgelesen
- **[Gemessen]** am 2027-01-01 selbst ausgeführt
- **[Doku]** Angabe des Anbieters, nicht selbst geprüft
- **[Annahme]** plausibel, aber unbelegt

Live-Abfragen liefen nur in öffentlichen Testgebieten (Palma und fünf Orte aus RouteQA2-Meldungen). Koordinaten der eigenen Routen wurden nicht an Overpass oder die OSM-API gesendet. Die Beispielmeldung ist deshalb **noch nicht** auf ihre Ursache untersucht.

## 1. Executive Summary

**Empfehlung: ein Knopf „Ursache untersuchen“ auf der Meldungsseite.** Er fragt einmal Overpass ab: Was hat sich zwischen der letzten Prüfung ohne diese Abweichung und ihrer Entdeckung an Wegen, Barrieren und Abbiegeverboten *auf der alten und der neuen Linie* geändert? Dazu kommt **höchstens ein** gebündelter OSM-API-Aufruf für Changeset-Metadaten. **Zwei externe Sendeversuche je Analyse**, keine davon an BRouter. Es gibt **keine** automatischen OSM-Objekthistorienabrufe; bei Versionssprüngen verweist die Oberfläche auf die Objekthistorie.

- **BRouter liefert keine OSM-IDs.** Die Objekte müssen räumlich gefunden werden.
- **Ein schmaler Korridor genügt, ein Rechteck nicht.** Kippt das Routing bei gleichem Profil und gleicher Engine, wurde die alte Linie teurer oder die neue billiger. Die Änderung liegt daher auf einer der beiden Linien. Ausnahmen stehen in §3.4.
- **Warten kostet nichts.** Alte OSM-Stände bleiben bei Overpass abrufbar, und Zeitpunkte und Linien stehen dauerhaft in der Datenbank. Eine automatische Analyse ist deshalb nicht nötig; auch bestehende Meldungen sind auswertbar.
- **Datenbank:** eine neue Spalte `findings.cause`. Referenzen und vorhandene Daten bleiben unberührt.
- **Aufwand:** etwa 500 Zeilen Anwendung und 400 Zeilen Tests (Schätzung). Der frühere adiff-Parser ist wiederverwendbar.
- **Der Meldungstitel ist irreführend und im Beispiel sachlich falsch** (§2.4). Das sollte unabhängig von der Ursachenanalyse behoben werden.

Nötige Entscheidungen: §15.1. Die wichtigste: [SCOPE_RESET](SCOPE_RESET.md) schließt Overpass, OSM-API und Ursachensuche ausdrücklich aus und müsste zuerst geändert werden.

## 2. Ist-Analyse des vorhandenen Codes

### 2.1 Was BRouter liefert

| Information | In der Antwort? | Beleg |
|---|---|---|
| Geometrie mit Höhe | ja | [Gemessen] Fixture `tests/fixtures/brouter/palma_2pts.geojson` |
| Way-Tags je Abschnitt (`WayTags`) | ja, nur vom Profil bzw. der Lookup-Tabelle erfasste | [Gemessen] Fixture |
| Node-Tags (`NodeTags`), z. B. Barrieren | ja | [Gemessen] Fixture |
| Kosten (`CostPerKm`, `TurnCost`, `NodeCost` …) | ja | [Gemessen] Fixture |
| Engine-Version (`creator`) | ja | [Gemessen] `BRouter-1.7.11-beta` |
| **OSM-Way-IDs, OSM-Node-IDs** | **nein** | [Gemessen] Fixture; [Code] `MessageData.toMessage()` im BRouter-Master hat kein ID-Feld |
| **Kartenstand** | **nein** | [Gemessen] kein Feld in der Fixture |
| Profilstand | nein | [Gemessen] kein Feld in der Fixture |

Die `WayTags` enthalten auch berechnete Werte, die es in OSM nicht gibt (`estimated_traffic_class`, `reversedirection`), und Angaben aus Routenrelationen (`route_bicycle_lcn`).

### 2.2 Was gespeichert und was verworfen wird

| Information | Umgang | Stelle |
|---|---|---|
| Geometrie | gespeichert, ohne Höhe | `BRouterParser::geometry()` → `run_chunks.geometry`, `reference_routes.geometry` |
| Way-Tags | gespeichert als `[von_m, bis_m, tags]` | `BRouterParser::waySegments()` → `run_chunks.way_segments`, `reference_routes.way_segments` |
| Node-Tags, Kosten | **verworfen** | `BRouterParser::waySegments()` liest nur `Distance` und `WayTags` |
| Engine-Version | gespeichert | `reference_routes.engine_version`, `runs.engine_version`, `run_chunks.engine_version` |
| Profil-Hash | **immer `NULL`** | `BRouterProvider::profileHash()` gibt `null` zurück |
| Datenstand | **immer `NULL`** | `BRouterProvider::dataVersion()` gibt `null` zurück |
| Way-Tags je Meldung | nur im Titel | `Deviation::$refWaytags` / `$curWaytags` werden in `FindingRepository::insert()` nicht gespeichert |

Folge: Eine geänderte **Engine** ist erkennbar, ein geändertes **Profil** nicht.

### 2.3 Was für bestehende Referenzen und Läufe vorliegt

| Benötigt | Vorhanden? |
|---|---|
| Alte und neue Linie der Abweichung | ja, dauerhaft: `findings.ref_geometry`, `cur_geometry` (mit 100 m Umfeld) |
| Zeitpunkt der Entdeckung | ja: `findings.first_run_id` → `runs.started_at` |
| Letzter Lauf ohne diese Abweichung | ja: `RunRepository::completedChecks()` liefert genau diese Läufe und wird heute nicht mehr aufgerufen |
| Zeitpunkt der Referenz | ja: `reference_routes.created_run_id` → `runs.started_at` |
| Way-Tags beider Linien | Referenz dauerhaft; Lauf 90 Tage, bei nicht behobenen Meldungen länger (`RunRepository::purgeGeometries()`) |

Läufe selbst werden nicht gelöscht, nur ihre Geometrien. **Auch alte Meldungen lassen sich deshalb nachträglich analysieren.**

`routes.last_ok_at` taugt nicht als Startpunkt: Im lokalen Datenbestand trägt es den Zeitpunkt des Laufs, der die Abweichung fand.

### 2.4 Wie der Titel entsteht, und warum er hier falsch ist

Ablauf [Code]: `CheckFlow::compare()` → `RouteComparator::compare()` → `DeviationClassifier::title()` → `tagChange()` → `dominant()`.

`tagChange()` nimmt auf jeder Linie **einen** dominanten `highway`-Wert und verbindet beide mit „statt … jetzt …“. Zwei Probleme:

1. **Die Formulierung** klingt nach einer Tagänderung am selben Weg. Verglichen werden aber zwei verschiedene Wege.
2. **Der Wert ist falsch berechnet.** `WayTags::dominant()` summiert Längen je *kompletter Tag-Zeichenkette*, nicht je `highway`-Wert. Viele kurze Stücke derselben Straßenklasse verlieren so gegen ein langes Einzelstück.

Nachgerechnet für „Bermi → doubleSlash“, km 5,5–8,6 [Gemessen, lokale Datenbank, nur gelesen]:

| Linie | Tatsächliche Anteile | Im Titel |
|---|---|---|
| bisher | **residential 1.947 m**, unclassified 915 m, service 212 m | „statt highway=unclassified“ |
| jetzt (einschließlich 2 × 100 m Umfeld) | path 1.630 m, **secondary 1.597 m**, cycleway 69 m | „jetzt highway=path“ |

`DeviationClassifier::isGeometryShift()` nutzt denselben Wert und kann dadurch auch die *Art* einer Meldung falsch bestimmen.

### 2.5 Entfernte Komponenten (Block A, Commit `33ba773`)

Letzter Stand vor dem Ausbau: `fa5e895`.

| Komponente | Zeilen | Bewertung |
|---|---:|---|
| `AdiffParser` | 184 | **Wiederverwenden.** Liest alle fünf heutigen Overpass-Testantworten in höchstens 12 ms bei unter 3 MB [Gemessen]. Zwei Korrekturen nötig, siehe unten |
| `OsmChange` | 49 | wiederverwenden |
| `CandidateRanker::tagDiff()` | 25 | wiederverwenden |
| `OsmApiClient` | 97 | Idee übernehmen, aber **alle** Changesets in einer Anfrage holen |
| `OverpassQuery` | 39 | ersetzen: Korridor statt Rechteck |
| `CandidateRanker` (Punktwertung) | 320 | nicht übernehmen; einfache Stufen sind leichter nachvollziehbar |
| `AttributionService` mit Tabellen, Cache und Warteschlange | 432 | nicht übernehmen; entfällt durch die Auslösung per Knopf |
| `LinkBuilder` | 95 | noch vorhanden; `changeset()`, `osmcha()`, `history()`, `josmLoadObject()` sind fertig |
| `finding-view.js` | – | noch vorhanden und **zeichnet bereits `data.candidates`** mit alter und neuer Geometrie; die API liefert das Feld nur nicht mehr |

Fehler der alten Lösung, die nicht zurückkehren dürfen:

- **Altes Changeset genannt** (in [KNOWN_LIMITATIONS](KNOWN_LIMITATIONS.md) vermerkt). Verschiebt jemand nur einen Punkt, bleibt die Version des Weges gleich. Overpass zeigt dann beim Weg das *alte* Changeset. Das richtige steht am Punkt.
- **Verschoben als gelöscht gewertet.** Overpass meldet `delete` auch für Objekte, die nur nicht mehr zur Abfrage passen. Sie tragen im `<new>`-Teil `visible="true"`, echte Löschungen `visible="false"` [Gemessen]. Der alte Parser las `visible` aus dem `<old>`-Teil.

## 3. Verfügbarkeit und Qualität der Daten

### 3.1 Zeitfenster

| Grenze | Wert | Begründung |
|---|---|---|
| Ende T2 | `started_at` des Laufs `first_run_id` | Spätere Änderungen können nicht die Ursache sein |
| Anfang T1 | `started_at` des letzten fertigen Laufs davor mit gleicher Referenz, der den Abschnitt vollständig geprüft hat, **minus 9 Tage** | Dort war die Abweichung noch nicht da |
| Ersatz für T1 | `started_at` des Laufs, der die Referenz erzeugte, minus 9 Tage | Abweichung schon bei der ersten Prüfung |

**Warum 9 Tage:** BRouter rechnet mit älteren Daten. Laut README werden die Segmente wöchentlich erzeugt, laut `online.html` liegt der Kartenstand etwa 2 Tage vor dem Dateidatum [Doku]; 7 + 2 = 9. Gemessen trugen am 2027-01-01 alle Dateien den Stempel desselben Tages, 01:03 Uhr. Das deutet auf tägliche Erzeugung hin, belegt sie aber nicht. Ein zu großes Fenster bringt nur etwas Beifang, ein zu kleines übersieht die Ursache.

**Alte Referenz:** Der Abstand zur Referenz spielt im Normalfall keine Rolle, denn T1 folgt der letzten Prüfung. Eine ein Jahr alte Referenz führt bei wöchentlicher Prüfung trotzdem nur zu etwa 16 Tagen Fenster.

**Ältere Ursache:** Findet sich nichts, bietet die Seite „Zeitraum erweitern“ an. Das Fenster reicht dann von der Referenz bis zum Lauf `last_seen_run_id`. Das bleibt **eine** Overpass-Anfrage, weil Overpass den Unterschied zwischen zwei Zeitpunkten liefert und nicht jedes Changeset einzeln. Dieser Weg deckt auch wieder aufgetretene und später stark veränderte Meldungen ab, deren Verlauf die Datenbank nicht festhält.

Für die Beispielmeldung ergibt sich: 2026-12-15 bis 2027-01-01, 01:35 UTC.

### 3.2 Räumliche Eingrenzung

Gesucht wird 25 m um die vereinfachte alte und neue Linie. Testwerte mit 20 m Radius [Gemessen]:

| Test | Fläche | Ergebnis |
|---|---|---|
| Schlieben, Rechteck 3 × 3 km, 9 Tage | – | 191 Aktionen, 10 Changesets, 138 KB |
| Schlieben, Korridor um den betroffenen Weg | 4 Punkte | 28 Aktionen, 6 Changesets, 14 KB, gesuchtes Changeset enthalten |
| Palma, Korridor um 6,6 km Route, 17 Tage | 114 Punkte | 17 Aktionen, 4 Changesets, 30 KB, 0,8 s |
| Palma, derselbe Korridor, 4 Monate | 114 Punkte | 89 Aktionen, 30 Changesets, 97 KB, 0,5 s |

Nicht gemessen: sehr lange Abschnitte. „Keine Route“ kann ein ganzes Teilstück bis 50 km betreffen. Deshalb gilt eine Obergrenze von 25 km Linienlänge; darüber erscheint ein Hinweis mit Links.

### 3.3 Trefferprobe gegen RouteQA2

Fünf echte RouteQA2-Meldungen, Rechteck 3 × 3 km um das dort genannte Changeset, 9 Tage [Gemessen]. Der Mittelpunkt stammt vom gesuchten Changeset. Die Probe zeigt also, ob Overpass die Änderung *liefert*, nicht, wie gut eine Suche ohne Vorwissen trifft.

| Ort | Changeset | Gefunden? | Art der Änderung |
|---|---|---|---|
| Siegburg | 194095682 | ja | neuer Kreisverkehr |
| Schlieben | 194107067 | ja | Baustelle fertig: `surface=dirt → asphalt`, Wege neu und gelöscht |
| Heilbronn | 194104242 | ja | Punktliste eines Weges geändert, `ref` ergänzt |
| Bad Pyrmont | 194086891 | ja | nur Geometrie |
| Bad Königshofen | 194107452 | **nein** | vom selben Mapper in späteren Changesets überschrieben |

Der Fehlschlag ist lehrreich: Der Weg 43128748 ging im Fenster von Version 3 auf 8. Overpass zeigt den richtigen Gesamtunterschied, nennt aber nur das **letzte** Changeset (194107456). Das ergänzte `name` stammt aus 194107452. Ohne Gegenmaßnahme stünde also der falsche Mapper neben dem Tag. Bei Versionssprüngen über 1 wird deshalb die Objekthistorie geladen (§7).

Heilbronn und Bad Pyrmont zeigen: Reine Geometrie- oder Topologieänderungen müssen mit in die Liste, auch ohne geändertes Tag.

### 3.4 Was die Analyse nicht sehen kann

| Lücke | Umgang |
|---|---|
| Profiländerung auf brouter.de | nicht erkennbar; als mögliche Erklärung nennen |
| Engine-Änderung | `engine_version` von Lauf und Referenz vergleichen und anzeigen |
| Berechnete BRouter-Werte aus dem Umfeld (Verkehr, Lärm, Wald, Fluss, Ort) | `fastbike` enthält sie; Ursache kann abseits der Linie liegen |
| Fahrradrouten-Relationen (`route_bicycle_*`) | im Profil enthalten; nicht abgefragt, weil die Relationen sehr groß sein können |
| Kartenstand unbekannt | Eine Änderung kurz vor T2 war BRouter womöglich noch nicht bekannt; Zeitpunkt anzeigen |
| Im Fenster angelegt und wieder gelöscht | im Gesamtunterschied unsichtbar; für das Ergebnis meist ohne Folgen |

## 4. Recherche

### 4.1 RouteQA2

RouteQA2 lädt alle 30 Minuten einen frischen OSM-Stand in eine eigene OSRM-Instanz und wertet eigene Augmented Diffs aus. Die Seiten zeigen zu jeder Meldung die Bewertungsformel im Tooltip [Gemessen]:

> 100 × Straßenobjekte × (0,1 + 0,9 × Fläche) × PBF-Abgleich × Alter

- **Straßenobjekte:** hoch bei Wegen, Barrieren und Abbiegeverboten; sonst 0,05 und „unlikely“.
- **Fläche:** kleine Ausdehnung zählt mehr. Sie wird auf die geänderten Straßenobjekte begrenzt, weil das Changeset-Rechteck oft viel zu groß ist.
- **PBF-Abgleich:** Ist die Änderung im verwendeten Kartenstand enthalten?
- **Alter:** Änderungen vor dem Zeitfenster zählen weniger.

| Prinzip | Übernehmen? |
|---|---|
| Nur Wege, Barrieren, Abbiegeverbote zählen | **ja** |
| Tatsächlich geänderte Objekte statt Changeset-Rechteck | **ja**, durch den Korridor noch enger |
| „Unwahrscheinlich“ kennzeichnen statt verschweigen | **ja** |
| Kleiner räumlicher Puffer (dort 5 m) | **ja**, hier 25 m, passend zur Vergleichstoleranz |
| Abgleich mit dem Kartenstand | nein, BRouter nennt ihn nicht |
| Eigene Engine, eigene Diffs | nein |

Was hier besser geht: RouteQA2 listet in Bad Königshofen 16 Changesets. Für die Fehlersuche hilft „welches Objekt, welches Tag“ mehr als eine Changeset-Liste.

### 4.2 Schnittstellen

| Dienst | Nutzen | Befund |
|---|---|---|
| **Overpass** `[adiff:"T1","T2"]` | geänderte, neue und gelöschte Objekte mit alten und neuen Tags, Geometrie und Changeset-ID | **Kernquelle.** Ohne Anmeldung. Alle zwölf Testabfragen lieferten gültige Antworten in höchstens 1,5 s [Gemessen]. Richtwert höchstens 10.000 Anfragen und 1 GB je Tag [Doku] |
| **OSM-API** `changesets?changesets=a,b,c` | Mapper, Kommentar, Zeit für bis zu 100 Changesets | 1 Anfrage, 0,14 s [Gemessen] |
| **OSM-API** `way/ID/history` | alle Versionen eines Objekts | 0,16 s [Gemessen] |
| **OSM-API** `changesets?bbox&from&to` | Changesets im Gebiet | funktioniert, 1,0 s. Mit dem Parameter `time=` dagegen zweimal HTTP 503 nach 15 s [Gemessen]. Liefert nur Rechtecke ohne Objekte |
| **OSM-API** `changeset/ID/download` | Inhalt eines Changesets | nur neue Version, keine alten Werte |
| **adiffs.osmcha.org** | alte und neue Werte je Changeset | funktioniert, aber für 194104242 rund 5 Stunden nach dem Edit HTTP 404 [Gemessen]. Geringe, nichtkommerzielle Nutzung erlaubt; wer eine Anwendung darauf aufbaut, soll sich melden [Doku] |
| **OSMCha-API** | Filter, Bewertungen | HTTP 401 ohne Token [Gemessen]; nur als Link nutzen |

**Nutzungsregeln:**

- Die OSM-API ist laut OSMF „not for read-only purposes or projects“; eine Sperre ist ohne Vorwarnung möglich [Doku]. Overpass wird dort als Alternative zum Lesen genannt. Der Plan holt deshalb alles Wesentliche über Overpass und nutzt die OSM-API nur für Changeset-Kommentare (ein gebündelter Aufruf).
- Beide verlangen maßvolle Nutzung; die OSM-API zusätzlich eine gültige Kennung. `PoliteHttp` setzt sie bereits.
- Der Overpass-Server meldete sich als `overpass-rust v0.5.0`. Das ist eine andere Software als die klassische; ihr Verhalten kann sich ändern.

Quellen: [RouteQA2](https://osm.zz.de/routeqa2/) · [Overpass: Nutzung](https://dev.overpass-api.de/overpass-doc/en/preface/commons.html) · [Overpass: Vergangene Stände](https://dev.overpass-api.de/overpass-doc/en/analysis/museum.html) · [Augmented Diffs](https://wiki.openstreetmap.org/wiki/Overpass_API/Augmented_Diffs) · [OSM-API](https://wiki.openstreetmap.org/wiki/API_v0.6) · [OSMF-Richtlinie](https://operations.osmfoundation.org/policies/api/) · [adiffs.osmcha.org](https://adiffs.osmcha.org/) · [OSMCha](https://wiki.openstreetmap.org/wiki/OSMCha) · [BRouter](https://github.com/abrensch/brouter) · [BRouter-Kartenstand](https://brouter.de/brouter/online.html)

## 5. Vergleich der Lösungsvarianten

| | 1 Changeset-Liste | 2 Objekte und Tags im Korridor | 3 Historischer Datenvergleich |
|---|---|---|---|
| Prinzip | OSM-API mit Rechteck und Zeit | ein Overpass-Vergleich plus Changeset-Daten | beide Stände laden, Wegenetz aufbauen, Topologie vergleichen |
| Aussagekraft | gering: nur „war in der Nähe“ | **hoch:** Objekt, altes und neues Tag, Linie | am höchsten, auch Verbindungsfehler |
| Zuverlässigkeit | mäßig; große Changesets fehlen nie, verdecken aber alles | gut; Lücken in §3.4 | gut, aber ohne BRouter-Kosten auch kein Beweis |
| Fehlzuordnungen | häufig | selten, als „möglich“ gekennzeichnet | selten |
| Neuer Code | ca. 200 Zeilen | **ca. 500 Zeilen** | über 1.500 Zeilen |
| Anfragen je Analyse | 1 | **2** (1 Overpass + 1 OSM-API) | 2 große, dazu Historien |
| Hosting | unkritisch | unkritisch: unter 1 MB je Antwort | Speicher und Laufzeit kritisch |
| Speicher je Analyse | ca. 5 KB | höchstens etwa 30 KB [Annahme] | mehrere MB |
| Wartung | gering | gering bis mittel | hoch |
| Bestehende Meldungen | ja | **ja** | ja |
| P0 erfüllt | nein, keine Tags und Objekte | **ja** | ja |

**Empfehlung: Variante 2.** Variante 1 beantwortet die eigentliche Frage nicht. Variante 3 bringt für weniger als zehn Routen kaum Mehrwert: Geometrie, Löschungen und neue Wege liefert schon Variante 2.

### Auslösung

| | Knopf | Automatisch | Beides |
|---|---|---|---|
| Anfragen | nur bei Bedarf | bei jeder wesentlichen Meldung | wie automatisch |
| Zusätzlicher Code | Knopf und Auswertung | dazu Warteschlange, Wiederholung, Zeitbudget im Cron | beides |
| Risiko für die Prüfung | keines, getrennter Aufruf | Cron-Zeit wird geteilt | wie automatisch |
| Ursache in der Mail | nein | ja | ja |
| Ergebnis bei späterem Aufruf | gleich | – | – |

**Empfehlung: nur der Knopf.** Die Mail verlinkt die Meldung bereits; von dort ist es ein Klick. Eine spätere Automatik könnte dieselbe Klasse aufrufen, ohne dass heute etwas dafür vorbereitet werden muss.

## 6. Empfohlener Funktionsumfang

**P0**

1. Knopf „Ursache untersuchen“ und, nach einer Analyse, „Zeitraum erweitern“.
2. Liste der geänderten Objekte auf alter und neuer Linie mit Tags vorher und nachher.
3. Je Objekt: Changeset, Mapper, Kommentar, Zeit, Links zu OSM und OSMCha.
4. Drei Stufen statt einer Punktzahl (siehe unten).
5. Klare Trennung: „Nachgewiesene Änderung“ und „Möglicher Zusammenhang“.
6. Ehrliche Auskunft bei leerem Ergebnis.
7. Korrigierter Meldungstitel.

**P1, kostet fast nichts und kommt deshalb mit**

- Betroffene Objekte auf der Karte: `finding-view.js` kann es schon.
- Links zu Objekthistorie und JOSM: `LinkBuilder` kann es schon.

**Zurückgestellt**

- Changeset-Rechtecke auf der Karte. Sie sind oft viel größer als die Änderung; RouteQA2 begrenzt sie deshalb selbst. Die Objekte selbst sind aussagekräftiger.
- Automatische Analyse, Ursache in der Mail, Fahrradrouten-Relationen.

### Stufen

| Stufe | Regel |
|---|---|
| **Naheliegend** | `highway`, `access`, `bicycle`, `vehicle`, `motorroad`, `bicycle_road`, `oneway*`, `junction` oder `construction` geändert · Weg gelöscht oder neu · Barriere ergänzt, geändert oder entfernt · Abbiegeverbot ergänzt, geändert oder entfernt |
| **Möglich** | `surface`, `smoothness`, `tracktype`, `cycleway*`, `foot` oder `route` geändert · Kreuzung oder Ampel geändert · Verlauf oder Punktliste geändert |
| **Unwahrscheinlich** | alles andere (`name`, `lit`, `maxspeed` …); nur als Anzahl, aufklappbar |

Sortierung: Stufe, dann betroffene Linie (nur alte oder nur neue vor gemeinsamem Umfeld), dann neueste zuerst. Jede Zeile nennt ihre Regel in Worten. „Naheliegend“ heißt nicht „verursacht“.

### Abdeckung der geforderten Fälle

| Fall | Ergebnis |
|---|---|
| Für Fahrräder gesperrt | naheliegend, mit Tag vorher und nachher |
| Oberfläche oder Klasse geändert | möglich bzw. naheliegend |
| Barriere oder Abbiegeverbot ergänzt | naheliegend; Abbiegeverbote über die Punkte der Wege |
| Weg gelöscht, geteilt, verschoben | erkannt; verkürzter Weg plus neuer Weg im selben Changeset → „vermutlich geteilt“ |
| Neue Alternative | neuer oder verbesserter Weg auf der neuen Linie |
| Keine OSM-Änderung | eigener Text mit Hinweis auf Engine und Profil |
| Changeset nur räumlich in der Nähe | erscheint nicht, da nur geänderte Objekte auf den Linien zählen |
| Mehrere Changesets | alle, nach Stufe sortiert, ohne „den“ Schuldigen |
| Änderung vor Wochen | „Zeitraum erweitern“ |
| Alte Referenz | Fenster folgt der letzten Prüfung (§3.1) |

## 7. Datenfluss

```
Knopf (POST, CSRF, Login)
  └► WorkerLock holen ── belegt → „Gerade läuft eine Prüfung, bitte gleich erneut“
      1. Fenster T1/T2 aus runs, Korridor aus findings          keine Anfrage
      2. Overpass adiff (Wege, Punkte, Barrieren, Verbote)      1 Anfrage
      3. Parsen, Tags vergleichen, Linie und Stufe bestimmen     keine Anfrage
      4. Changeset-Metadaten gesammelt (optional)                  0–1 Anfrage
      5. Ergebnis als JSON in findings.cause speichern
  └► Umleitung auf die Meldung
```

Erprobte Abfrage, hier mit dem geplanten Radius:

```
[out:xml][timeout:20][maxsize:67108864][adiff:"T1","T2"];
way["highway"](around:25,LINIE)->.w;
node(w.w)->.n;
node(around:25,LINIE)[~"^(barrier|highway|access|bicycle)$"~"."]->.b;
rel(bn.n)["type"="restriction"]->.r;
(.w;.n;.b;.r;);
out meta geom;
```

`LINIE` steht für eine zusammenhängende Linie. Alte und neue Linie werden als zwei `around`-Filter in derselben Abfrage vereint; mit zwei getrennten Linien in Palma erprobt (0,6 s, 32 KB) [Gemessen].

**Regeln für die Zuordnung**

- **Punkt verschoben, Wegversion gleich:** Changeset des Punktes nennen, nie das des Weges.
- **Objekt älter als T1:** Changeset nicht nennen.
- **Versionssprung über 1:** je Tag das Changeset der Version nennen, die den Endwert gesetzt hat. Mehr als drei solche Objekte: „mehrere Bearbeitungen, siehe Objekthistorie“.
- **`delete` mit `visible="true"`:** „passt nicht mehr zur Abfrage“, nicht „gelöscht“.
- **Linie:** Ein Objekt gehört zur alten oder neuen Linie, wenn es abseits der jeweils anderen liegt; sonst „gemeinsamer Abschnitt“.

Schritt 2 genügt für ein brauchbares Ergebnis. Scheitern Schritt 4 oder 5, wird ohne Kommentar gespeichert und darauf hingewiesen.

Die gemeinsame Sperre kostet höchstens einen ausgelassenen Cron-Aufruf; der nächste macht weiter. Ein zweiter Sperrmechanismus wäre mehr Code ohne spürbaren Nutzen.

## 8. Datenbankänderung

`migrations/002_finding_cause.sql`:

```sql
ALTER TABLE findings ADD COLUMN cause TEXT;
```

- `NULL` bedeutet: noch nicht untersucht. Das gilt damit für alle bestehenden Meldungen.
- Inhalt: Version des Formats, T1, T2, Zeitpunkt, Hinweise, höchstens 20 Objekte mit vereinfachter Geometrie, Changeset-Daten, Anzahl der unwahrscheinlichen Änderungen.
- Ohne Speicherung ginge es nicht: Sonst würde jeder Seitenaufruf erneut anfragen.
- **Rückweg:** Der alte Code liest Spalten über ihren Namen und ignoriert die neue. Ein Zurückspielen der Dateien genügt.
- Referenzen, Trigger und übrige Tabellen bleiben unverändert.

**Zählung der Anfragen:** `ApiUsageRepository` verwirft den Anbieter und zählt alles in eine Zeile je Tag. Overpass würde damit das BRouter-Kontingent von 150 verbrauchen. Ohne weitere Tabelle lösbar: Andere Anbieter zählen in `meta`, so wie es `mail.sent.<Tag>` schon tut.

## 9. Betroffene Dateien

| Datei | Änderung |
|---|---|
| `migrations/002_finding_cause.sql` | neu, 1 Anweisung |
| `src/Attribution/AdiffParser.php`, `OsmChange.php` | aus `fa5e895` zurückholen; `visible` aus `<new>`, Punkt-IDs der Wege |
| `src/Attribution/CauseAnalyzer.php` | neu: Fenster, Abfrage, Stufen, Zuordnung |
| `src/Net/NetPolicy.php` | Anbieter `overpass`, `osm_api` |
| `src/Repository/ApiUsageRepository.php` | getrennte Zählung |
| `src/Repository/FindingRepository.php`, `FindingRecord.php` | `cause` lesen und speichern |
| `src/Controller/FindingController.php`, `ApiController.php` | Aktion `POST /findings/{id}/cause`; `candidates` ausgeben |
| `src/Controller/HomeController.php` | Freigabe nach 403 je Anbieter; heute nur BRouter |
| `src/App/Kernel.php` | Verdrahtung, Route |
| `src/Compare/WayTags.php`, `DeviationClassifier.php` | dominanter Wert je Schlüssel, neuer Titel |
| `templates/findings/show.php`, `public/assets/css/app.css` | Abschnitt „Mögliche Ursachen“ |
| `config/config.example.php`, `ConfigValidator.php` | Pausen und Tagesgrenzen; `config.php` bleibt unverändert, Standardwerte gelten automatisch |
| Tests, `SCOPE_RESET`, `SPECIFICATION`, `README`, `KNOWN_LIMITATIONS` | nachziehen |

`finding-view.js` braucht voraussichtlich keine Änderung. `CheckFlow`, `RunCompletion`, `JobRunner`, `Notifier` und der BRouter-Code bleiben unberührt. Genau das stellt sicher, dass die Analyse die Prüfung nicht stören kann.

## 10. Vorschlag für die Meldungsseite

Neuer Abschnitt zwischen Karte und externen Links. Die Werte sind erfunden:

```
Mögliche Ursachen
Untersucht: 15.12.2026 – 01.01.2027 · alte und neue Linie (25 m)

NAHELIEGEND
 Weg 123456 · auf der bisherigen Strecke
   Nachgewiesen:  bicycle: (nicht gesetzt) → no
   Zusammenhang:  Zugangsregel auf der bisherigen Strecke geändert
   Changeset 999 · mapper_x · 28.12.2026, 14:10 · „Beschilderung angepasst“
   [OSM] [OSMCha] [Historie] [JOSM]

MÖGLICH
 Weg 234567 · auf der neuen Strecke
   Nachgewiesen:  surface: gravel → asphalt
   …

▸ 7 weitere Änderungen ohne erkennbaren Routingbezug

BRouter-Version: unverändert. Profiländerungen sind nicht erkennbar.
[Zeitraum bis zur Referenz erweitern]
```

**Texte je Zustand**

| Zustand | Text |
|---|---|
| Nicht untersucht | „Noch nicht untersucht.“ mit Knopf und Hinweis, dass der Abschnitt an overpass-api.de gesendet wird |
| Nichts gefunden | „Im Zeitraum wurde auf beiden Linien keine routingrelevante OSM-Änderung gefunden. Möglich sind eine ältere Änderung, ein geändertes Routingprofil oder eine Änderung abseits der Linien.“ |
| Engine geändert | „BRouter wurde zwischen Referenz und Prüfung aktualisiert (alt → neu). Die Abweichung kann allein daher kommen.“ |
| Fehler | „Die Untersuchung ist fehlgeschlagen: Overpass antwortet nicht. Die Meldung selbst ist davon nicht betroffen.“ |

**Neuer Titel:** „Umleitung km 5,5–8,6 (+67 m), größter Anteil bisher residential, jetzt path“. „Überwiegend“ wäre hier falsch, denn path macht auf der neuen Linie knapp die Hälfte aus. Vorhandene Titel bleiben gespeichert, bis die Meldung sich wesentlich ändert. Die Detailseite erklärt deshalb zusätzlich: „Die Straßentypen beschreiben zwei verschiedene Strecken, keine Tagänderung.“

Der vorhandene Link „BRouter-Web“ übergibt zweimal denselben Punkt und zeigt deshalb keine Route. Anfang und Ende der Abweichung wären richtig.

## 11. Anfragen je Analyse

| Dienst | Typisch | Höchstens |
|---|---:|---:|
| BRouter | 0 | 0 |
| Overpass | 1 | 1 |
| OSM-API, Changeset-Daten | 1 | 1 |
| OSM-API, Objekthistorie | 0–1 | 3 |
| **Summe** | **2–3** | **5** |

- Erneutes Öffnen der Meldung: 0. „Zeitraum erweitern“: noch einmal 2–5.
- Ist ein Zeitraum erfolgreich untersucht, wird er nicht erneut abgefragt.
- Tagesgrenzen: 20 für Overpass, 60 für die OSM-API. Das reicht für 15 Analysen mit Höchstverbrauch.

## 12. Fehlerbehandlung und Grenzen

| Ereignis | Verhalten |
|---|---|
| Netzfehler, 5xx, 429 | Meldungstext; nichts speichern; kein automatischer zweiter Versuch, der Knopf bleibt. `Retry-After` und Sperrpause laufen über `PoliteHttp` |
| 403 | Anbieter gesperrt, Freigabe auf der Startseite; BRouter bleibt unberührt, da der Zustand je Anbieter geführt wird |
| HTTP 200 mit `<remark>` oder ohne gültiges XML | als Fehler werten, **nie** als „nichts gefunden“ |
| Gültige Antwort ohne Aktionen | „nichts gefunden“ speichern |
| Changeset-Daten fehlen | Ergebnis mit Changeset-ID und Mapper aus Overpass speichern, Kommentar fehlt |
| Abschnitt über 25 km | Hinweis und Links, keine Anfrage |
| Zeitbudget | 20 s für Overpass, 5 s je OSM-Anfrage, 45 s insgesamt; weitere OSM-Anfragen entfallen, wenn die Zeit knapp wird |

**Achtung Warnmails:** `CircuitBreaker` meldet Sperren per Mail. Fehler bei Overpass würden so Mails auslösen, die nach einem Ausfall der Prüfung klingen. Für die neuen Anbieter entfällt diese Mail; der Fehler steht ja auf der Seite.

**Sicherheit:** Tags, Mappernamen und Kommentare sind fremde Daten, also nur über `e()` ausgeben und in JavaScript nur als Textknoten. Der Parser lehnt `DOCTYPE` ab. Alle Zugriffe sind lesend.

## 13. Tests und Akzeptanzkriterien

Alle Tests laufen ohne Netz. Die heute abgerufenen Antworten eignen sich als Grundlage für echte Fixtures; bisher sind die Overpass-Fixtures nicht als echte Antworten ausgewiesen.

| ID | Test |
|---|---|
| CA-01 | Fenster: letzter Lauf davor; erste Prüfung → Lauf der Referenz; Läufe mit „keine Route“ im Abschnitt werden übergangen |
| CA-02 | Einjährige Referenz bei wöchentlicher Prüfung → Fenster rund 16 Tage |
| CA-03 | Sperrung für Fahrräder → naheliegend, alter und neuer Wert |
| CA-04 | Nur Punkt verschoben → Changeset des Punktes, nicht des Weges |
| CA-05 | Version 3 → 8 → jedes Tag beim richtigen Changeset |
| CA-06 | `delete` mit `visible="true"` → nicht „gelöscht“ |
| CA-07 | Weg geteilt, gelöscht, neu; Barriere; Abbiegeverbot |
| CA-08 | Nur `name` geändert → unwahrscheinlich, nicht in der Hauptliste |
| CA-09 | `<remark>`, 429, 504, kaputtes XML → Fehler, nichts gespeichert, Meldung unverändert |
| CA-10 | OSM-API fällt aus → Ergebnis ohne Kommentar |
| CA-11 | Zweiter Klick nach Erfolg → keine Anfrage |
| CA-12 | Overpass-Anfragen ändern den BRouter-Zähler nicht; gesperrtes Overpass hält keine Prüfung auf und löst keine Mail aus |
| CA-13 | Migration auf gefüllter Datenbank: Referenzen und Meldungen bytegleich |
| CA-14 | Kommentar mit `<script>` wird als Text ausgegeben |
| CA-15 | Titel: Länge je `highway`-Wert; Beispiel ergibt „residential“ |
| CA-16 | Ohne CSRF-Token oder Anmeldung keine Anfrage |

**Abnahme**

1. Alle Tests und PHPStan grün.
2. Die Beispielmeldung zeigt nach einem Klick entweder konkrete Objekte mit Tags und Changeset oder den Text „nichts gefunden“.
3. Dauer unter 15 s, höchstens 5 Anfragen laut Log, keine an BRouter.
4. Stichprobe: Drei angezeigte Änderungen stimmen mit der Objekthistorie auf openstreetmap.org überein.
5. Die nächste planmäßige Prüfung läuft unverändert durch.

## 14. Implementierungsplan für Cursor

Ein Block = ein PR. Vor jedem Block: Sicherung der Produktivdatenbank.

| Block | Inhalt | Fertig, wenn | Zeilen Anwendung / Tests |
|---|---|---|---:|
| **E0 Dokumente** | `SCOPE_RESET` §3, §4.6 und §11.3, `SPECIFICATION` und `README` öffnen für „Ursachenanalyse auf Knopfdruck“. Nur Doku, wie in `AGENTS.md` verlangt | freigegeben | – |
| **E1 Titel** | `WayTags` je Schlüssel, neuer Titel, Hinweis auf der Detailseite, BRouter-Web-Link | CA-15 grün | 40 / 40 |
| **E2 Auswertung** | Parser zurückholen und korrigieren, `CauseAnalyzer` mit Fenster, Stufen und Zuordnung, echte Fixtures; noch ohne Anbindung | CA-01 bis CA-08 grün | 260 / 200 |
| **E3 Anbindung** | Migration, Anbieter, Zählung, Knopf, Anzeige, Karte | übrige Tests grün, Abnahme | 190 / 150 |

Reihenfolge: E0 → E1 → E2 → E3. E1 ist unabhängig und sofort nützlich.

**Vorgaben für Cursor**

- Klassen aus Git holen: `git show fa5e895:src/Attribution/AdiffParser.php`. Nicht neu schreiben.
- `AttributionService`, `CandidateRanker` und die alten Tabellen **nicht** zurückholen.
- Nichts an `CheckFlow`, `RunCompletion`, `JobRunner` oder `Notifier` ändern.
- `migrations/001_init.sql` nicht anfassen. `DbMigratorTest` erwartet heute genau Version 1 und muss angepasst werden.
- Requests nur über `PoliteHttp`, nacheinander.

## 15. Offene Fragen, Risiken und Entscheidungen

### 15.1 Entscheidungen

1. **Umfang ändern?** Der Scope-Reset hat die Ursachensuche bewusst entfernt. Empfehlung: ja, aber nur auf Knopfdruck und ohne die alte Infrastruktur.
2. **Datenschutz:** Die Linien der Abweichung gehen an overpass-api.de. Das ist nur der abweichende Teil samt 100 m Umfeld, kann aber ein Stück Arbeitsweg sein. BRouter erhält heute schon die ganze Route. Empfehlung: vertretbar, mit Hinweis am Knopf.
3. **OSM-API nutzen?** Die Richtlinie richtet sich gegen reine Leseprojekte. Empfehlung: ja, bei höchstens vier Anfragen je Klick. Die Alternative ohne OSM-API verzichtet auf den Kommentar und auf die sichere Zuordnung bei Mehrfachbearbeitung.

### 15.2 Offene Punkte

| Punkt | Klärung |
|---|---|
| Erreicht ALL-INKL Overpass und die OSM-API? | erster Klick nach E3; die Hosting-Prüfung sah nur eine Anfrage an BRouter vor |
| Linien bis 25 km | bei Bedarf Grenze senken |
| Erzeugt brouter.de Segmente täglich? | Dateidatum an mehreren Tagen ansehen; dann genügen 3 statt 9 Tage |

### 15.3 Risiken

| Risiko | Wirkung | Gegenmaßnahme |
|---|---|---|
| Ursache liegt abseits der Linien | „nichts gefunden“ | Text nennt diese Möglichkeit ausdrücklich |
| Harmlose Änderung sieht verdächtig aus | falsche Spur | Nachweis und Vermutung getrennt, Regel sichtbar |
| Overpass überlastet oder geändert | keine Analyse | Prüfung läuft weiter; später erneut klicken |
| Viele Mikro-Edits auf einem Weg | falscher Mapper | Objekthistorie, sonst kein Name |
| Umfang wächst wieder | Rückkehr der alten Komplexität | keine Warteschlange, keine neue Tabelle, keine Punktwertung |
