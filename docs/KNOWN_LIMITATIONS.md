# Bekannte Grenzen

Stand: 2026-12-24. Teil 1 beschreibt den **heutigen Code** (`fa5e895`), Teil 2 Grenzen, die auch nach dem Umbau bleiben.

## 1. Heutiger Code: nicht für Produktivbetrieb freigegeben

Das Re-Audit vom 2026-12-23 hat offene Fehler gefunden. Behoben werden sie erst mit den genannten Blöcken des [Umsetzungsplans](REAUDIT_IMPLEMENTATION_PLAN.md).

- Prüfungen können übersprungen werden, obwohl sich Daten geändert haben (R6).
- „Unauffällig“ kann erscheinen, obwohl nicht alle Abschnitte geprüft wurden (R2b, R6).
- Zusätzliche oder entfallene Stichfahrten können unbemerkt bleiben (R7b).
- Ein Abbruch zur falschen Zeit kann Ergebnisse unvollständig veröffentlichen oder einen Lauf festhalten (R4a, R4b).
- Zwei Prozesse können sich bei Anfragen oder Mails überlappen (R3, R5a).
- Es gibt kein Wochenlimit für BRouter (R5a).
- Tägliche Sicherungen enthalten nur die Datenbank, **nicht** die GPX-Dateien. Die Wiederherstellung ist nicht absturzfest (R2a, R10).
- `smoke.php` ist dauerhaft erreichbar und nutzt das Cron-Token (R11).
- Die Ursachensuche kann ein altes Changeset nennen oder „keine Änderung gefunden“ behaupten, ohne es belegen zu können (R8).

## 2. Bleibende Grenzen

- **Ein Benutzer**, keine OSM-Schreibzugriffe, weniger als zehn Routen.
- **BRouter** als einziger Produktions-Router; ORS nur vorbereitet.
- **Kartenstand:** BRouter nennt ihn nicht. Ob alle Abschnitte eines Laufs denselben Stand benutzt haben, bleibt meist unbekannt und wird so angezeigt.
- **Menge:** Neun Routen mit je 15 Teilstücken passen nicht in die vorgesehene Wochenmenge.
- **Geometrie:** Zusatzstrecken unter 50 m werden nicht gemeldet. Rundkurse haben festen Start und feste Richtung. Sehr viele gleiche Runden oder Routen über 400 km können wegen Speicher und Rechenzeit abgelehnt werden.
- **Doppelte Anfragen und Mails** sind nach einem Prozessabbruch möglich. Zustellung wird nicht zugesagt.
- **Ursachen** sind Hinweise, keine Beweise, und hängen von Overpass und OSM-API ab.
- **E-Mail** über `mail()` des Hosters; kein eingebauter SMTP-Client.
- **Stromausfall oder Serverabsturz:** keine Zusage; Schutz ist die heruntergeladene Sicherung.
- **Hosting:** Ohne verlässliche Dateisperren zwischen Prozessen ist der Betrieb nicht freigabefähig (G1).
