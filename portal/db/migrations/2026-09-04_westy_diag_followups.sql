/*
  Milepost — Phase 6.3b: Westy Remote Diagnostics FOLLOW-UPS — the storage.

  Founder requirement (2026-09-04, after the first live diagnostic session on PTSERVER): "we need
  to be able to ask follow up questions after the diagnostics is complete." A session that closed
  'done' was terminal — the report rendered and the conversation ended. This table makes the
  follow-up Q&A part of the session's durable evidence: refresh-resumable, tenant-inheriting, and
  preserved exactly like the probe ledger it extends.

  WHAT THIS IS. ONE additive change and nothing else — no trigger, no event, no seed row, no
  UPDATE against any existing table:

    1. westy_diag_followups — the APPEND-ONLY follow-up ledger: the technician's verbatim question
       and Westy's bounded plain-English answer. Application contract (enforced in the loop
       driver, not by a trigger): rows are INSERT-only — question and answer never change after
       the provider turn completes, so the ledger cannot be rewritten to make an answered question
       look like something it was not. UNIQUE(session_id, seq) is load-bearing for the retry path:
       seq is re-derived as count+1, and the key turns a double-submit race into a loud refusal
       instead of a doubled provider charge — the same discipline as
       uq_westy_probes_session_seq.

  Follow-ups are ANSWERS ONLY: the follow-up turn's provider schema has no probe_script field, so
  no follow-up can dispatch work to a device. Running more checks means starting a new session —
  the 8-probe cap and the permission matrix are never re-opened by a closed session.

  HARD DEPENDENCY: phase7_t2_tenancy (2026-08-10) AND westy_diagnostics (2026-09-02, applied in
  production 2026-09-04) must already be applied — the foreign key below references
  westy_diag_sessions(id).

  FOREIGN KEY / ON DELETE CHOICES (each deliberate, none a default):
    - followups.session_id → westy_diag_sessions(id) ON DELETE CASCADE. Child rows die with their
      session, exactly like westy_diag_probes; there is no orphan-follow-up state to preserve.
      Tenancy is INHERITED through the session row (sessions carries tenant_id with ON DELETE
      RESTRICT), so this table carries no tenant column of its own — the same pattern as
      westy_diag_probes.

  MySQL 8.0.46 notes (the standing migration rules):
    - CREATE TABLE IF NOT EXISTS: a re-run is a no-op.
    - The FK name below is unique database-wide (MySQL 8 enforces it).
    - The FK column's index comes FIRST (the UNIQUE key's leftmost column is session_id), so
      InnoDB reuses it instead of silently creating one named after the constraint.
    - No COLLATE clause: the table inherits the utf8mb4 charset default (utf8mb4_0900_ai_ci on
      MySQL 8), matching every sibling created by the standing rules.
    - Block comments only, so a pasted copy cannot break on lost newlines.

  AUTHORIZATION: this artifact existing in the repo is NOT authorization to apply it. With the
  founder's 2026-09-04 registration approval it is now the twenty-seventh entry (id
  westy_diag_followups) in the tools/deploy/migration_lib.sh protected catalog (the id selection
  is pinned by tests/repo/deploy_migration.test.js) — registration only makes it SELECTABLE.
  Applying it in production still requires the separately approved, founder-executed protected
  migrate run under its exact per-id confirmation phrase — precedent: the 2026-07-22 users.email
  migration. Until that run completes and this table exists, the follow-up surface fails closed
  (the composer stays hidden and the endpoint refuses with an honest 503).
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* ═══ 1. westy_diag_followups — the append-only follow-up ledger ═══════════════════════════════ */

CREATE TABLE IF NOT EXISTS westy_diag_followups (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id  INT UNSIGNED NOT NULL,
  seq         INT UNSIGNED NOT NULL,               /* 1..20 within the session (driver-enforced cap) */
  question    TEXT         NOT NULL,               /* the technician's follow-up, verbatim (≤ 2000 chars at the gate) */
  answer      MEDIUMTEXT   NOT NULL,               /* Westy's answer (≤ 8192 chars at normalize); insert-only evidence */
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  /* UTC (db() pins +00:00) */
  PRIMARY KEY (id),
  /* one row per (session, seq): follow-up order is identity, and this key's leftmost column serves the FK */
  UNIQUE KEY uq_westy_followups_session_seq (session_id, seq),
  CONSTRAINT fk_westy_followups_session FOREIGN KEY (session_id) REFERENCES westy_diag_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
