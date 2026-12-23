# Codex Offline-Proben (versioniert)

Die ursprünglichen Probes aus dem Audit liegen als Referenz unter `tools/audit-offline-probes/` (nicht für CI).

**Dauerhafte Regression:** `tests/Integration/AuditRegressionTest.php`, `tests/Integration/HostingSmokeTest.php` sowie die bestehenden PHPUnit-Suiten laut `docs/AUDIT_REMEDIATION.md`.

Manueller Lauf einer Probe (Entwicklung):

```bash
php tools/audit-offline-probes/geo.php
```

Alle Proben erwarten `tests/bootstrap.php` im Projektroot.