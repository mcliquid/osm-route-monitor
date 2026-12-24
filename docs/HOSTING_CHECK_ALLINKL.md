# Block 0: Hosting-Prüfung auf ALL-INKL

Eigenständige Prüfung gemäß [SCOPE_RESET.md](SCOPE_RESET.md) §9. **Kein Ersatz durch lokale Läufe.** Nach Protokollierung Dateien löschen.

## Vorbereitung (5 Minuten)

1. **Token erzeugen** (lokal):

   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```

2. In `hosting_check.php` die Zeile `HOSTING_CHECK_TOKEN` durch dieses Token ersetzen.

3. **Skript ins Webroot (HTTPS)** — z. B. `htdocs/hosting_check_tmp.php` (nur diese eine Datei, kein App-`data/`).

4. **Testdaten außerhalb des Webroots:** Standard ist `../hosting_check_data` relativ zum Webroot (also z. B. `/kunden/homepages/XX/dXXXXXXXX/hosting_check_data`). Beim ersten Aufruf wird der Ordner angelegt (PHP braucht Schreibrecht auf die Ebene **über** `htdocs`). Abweichender Pfad: `HOSTING_CHECK_DATA_DIR` in der Datei setzen.

5. **PHP-Version** im KAS für die (Sub-)Domain auf **8.2 oder höher** stellen.

## Ausführung — die sechs Fragen

**Basis-URL (Pflicht für Webbetrieb und parallele `flock`-Tabs):**

`https://<ihre-domain>/hosting_check_tmp.php?t=<TOKEN>&action=`

**KAS-Cron (Pflicht für Frage 4):** ruft dieselbe URL per `wget`/`curl` auf, z. B.

```bash
curl -fsS "https://<ihre-domain>/hosting_check_tmp.php?t=<TOKEN>&action=q4_sleep&sec=25"
```

```bash
curl -fsS "https://<ihre-domain>/hosting_check_tmp.php?t=<TOKEN>&action=q4_ping"
```

Optional **CLI** mit derselben Datei auf dem Server (gleicher PHP-Kontext wie Cron):  
`php /pfad/zu/htdocs/hosting_check_tmp.php <TOKEN> <action>`

Ergebnisse: `action=log` oder per FTP `hosting_check_data/results.jsonl` lesen (liegt **nicht** unter der Domain). Eintrag in [SMOKE_TEST_RESULT.md](SMOKE_TEST_RESULT.md).

---

### Frage 1 — PHP, Erweiterungen, 128 MB

| Aufruf | Erwartung |
|--------|-----------|
| `action=q1_env` | OK für PHP ≥ 8.2, `pdo_sqlite`, `curl`, `openssl`, `json`, `mbstring`, `xmlreader` oder `libxml`, `memory_limit` ≥ 128M |

---

### Frage 2 — `flock`: Ausschluss und Freigabe nach Abbruch

**Gleichzeitiger Aufruf**

1. Tab 1: `action=q2_flock_hold` — ~90 s mit Sperre.
2. Tab 2 (währenddessen): `action=q2_flock_probe` — **OK**, zweiter Aufruf blockiert.

**Nach Prozessende**

1. `action=q2_flock_abort`
2. `action=q2_flock_acquire` — **OK**, Sperre wieder frei.

---

### Frage 3 — SQLite, zwei Aufrufe, Webroot

| Schritt | Aufruf |
|--------|--------|
| Schreiben 1 | `action=q3_sqlite&pass=1` |
| Schreiben 2 | `action=q3_sqlite&pass=2` — Log: `second call appended row` = OK |
| Webroot | `action=q3_webroot` — nur URL unter **Domain** testen; Datei liegt außerhalb → **403/404** |

---

### Frage 4 — Laufzeit 10 / 25 / 40 s (Web + KAS-Cron)

Für `10`, `25`, `40`: `action=q4_sleep&sec=25` (HTTPS und/oder Cron). `elapsed` ≈ Sollwert.

Cron: zwei× `q4_ping` im kleinsten KAS-Abstand → Mindestabstand notieren. Optional `q4_sleep&sec=40` nur per Cron.

---

### Frage 5 — BRouter HTTPS mit Zertifikatsprüfung

`action=q5_brouter` — **Q5 OK HTTP 200**

---

### Frage 6 — Testmail

`action=q6_mail&extra=<Ihre E-Mail>` — Empfang bestätigen.

---

## Aufräumen (Pflicht)

`action=destroy&extra=CONFIRM` — löscht nur **hosting_check_data**. Anschließend `hosting_check_tmp.php` per FTP entfernen.

## Freigabe

**Block B** erst nach dokumentiertem Block 0 ([SMOKE_TEST_RESULT.md](SMOKE_TEST_RESULT.md)). **Block A** läuft unabhängig parallel.

Bei Fail von Frage 2 (`flock`) vor Block B neu entscheiden (SCOPE_RESET §9).