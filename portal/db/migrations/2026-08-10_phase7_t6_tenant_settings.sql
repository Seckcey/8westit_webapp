/*
  Milepost — Phase 7 / T-6 (endgame Slice C): the `tenant_settings` storage.

  Design: docs/PHASE_7_ENDGAME_PLAN.md (Slice C item 3); read path shipped in Slice B
  (portal/lib/tenancy.php mp_alert_recipients() — the house tenant reads cfg('alerts') and never
  touches this table; any OTHER tenant reads its own row here and is in-app-only while the row is
  absent or empty). The write path is the T-6 admin page (tenants.php, admin-only, audited).

  Applied ONLY through the protected migration mechanism (tools/deploy/remote_migrate.sh + the
  apply_phase7_t6_tenant_settings_migration.php applier) as the SIXTH pinned entry in the
  tools/deploy/migration_lib.sh catalog. That mechanism verifies this file's pinned checksums,
  takes a verified logical backup first, and writes a bounded receipt. The basename is
  load-bearing (mpm_id_for_basename maps it back to the catalog id). Never import by hand.

  WHAT THIS IS. One additive table: per-tenant configuration, alert recipients first, with room
  for later keys as additional COLUMNS in later pinned migrations (never a free-form key/value
  store — a typed column per setting keeps the write guard and the reader honest). It changes NO
  behaviour on its own: with only the house tenant active, nothing reads a row here at all.

  MySQL 8.0.46 notes (the standing migration rules):
    - CREATE TABLE IF NOT EXISTS: supported, used, makes a re-run a no-op.
    - No ADD COLUMN IF NOT EXISTS (MariaDB-only) anywhere.
    - The FK name fk_tenant_settings_tenant is UNIQUE database-wide (MySQL 8 enforces it).
    - tenant_id is the PRIMARY KEY: exactly one settings row per tenant, and InnoDB needs no
      second index for the FK (the PK's leftmost column is the FK column).
    - tenants.id is INT UNSIGNED (the T-2 anchor table); the FK column matches exactly.
    - ON DELETE RESTRICT: deleting a tenant row is already forbidden by fifteen T-2 FKs; this one
      keeps the same posture rather than inventing a cascade.
    - Block comments only, so a pasted copy cannot break on lost newlines.

  SEEDING. The house tenant gets one row with alert_email_to NULL — "no stored recipients", which
  the Slice B reader treats as fall-back-to-config for tenant 1 (its branch never reads the table)
  and as in-app-only for anyone else. INSERT IGNORE keeps a re-run from touching a later edit.
  Other tenants get a row only when the T-6 UI first stores something for them — absence and NULL
  mean the same thing to the reader, by design.
*/

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_settings (
  tenant_id      INT UNSIGNED NOT NULL,
  alert_email_to TEXT         NULL,     /* JSON array of email addresses; NULL/absent = none stored */
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id),
  CONSTRAINT fk_tenant_settings_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO tenant_settings (tenant_id, alert_email_to) VALUES (1, NULL);
