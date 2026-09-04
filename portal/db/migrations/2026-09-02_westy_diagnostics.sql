/*
  Milepost — Phase 6.3: Westy Remote Diagnostics + Permission Levels — the storage.

  Design: docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §3 (permission levels) and §5 (this schema, verbatim).
  The reference session for this phase (2026-09-01, PTSERVER) was run BY HAND through the jobs
  channel; this schema lets Westy run that loop itself, under a per-user permission level, with
  every probe preserved as evidence.

  WHAT THIS IS. Three additive changes and nothing else — no trigger, no event, no seed row, no
  UPDATE against any existing table:

    1. users.westy_permission ENUM('ask','auto','yolo') NOT NULL DEFAULT 'ask'.
       Every existing and future account starts at 'ask' — the most restrictive level, under which
       Westy asks before EVERY probe, read-only ones included (§3). The DEFAULT is the fail-closed
       direction: an account the migration has never seen asks permission for everything.

    2. westy_diag_sessions — one row per diagnostic session (user × device × problem statement).
       permission_snapshot CHAR(4) records the user's level AT SESSION START ('ask'/'auto'/'yolo'
       all fit in 4 chars); it is evidence, not policy — the live level is re-read from users at
       every probe execution (§3), so a mid-session flip takes effect on the very next probe while
       the snapshot preserves what the operator saw when the session began.
       report MEDIUMTEXT NULL holds the final plain-English report (§4 step 3 "store report, close
       session" — the §5 column list omitted its home; the session-UI snapshot contract carries a
       session-level report field, and the probes ledger is append-only probe evidence, not a
       place for it). NULL until the session closes 'done'.

    3. westy_diag_probes — the APPEND-ONLY probe ledger: Westy's stated hypothesis, the exact
       script body, its SHA-256 (the approval fingerprint — approving a mutated script is
       impossible, §4 step 4), the classifier's verdict, the approval decision, the dispatched
       job, and the bounded result excerpt. Application contract (enforced in the loop driver, not
       by a trigger): after INSERT a row is UPDATEd only to resolve decision/decided_at/job_id —
       hypothesis, script, script_sha256 and class never change, so the ledger cannot be rewritten
       to make an executed probe look like something it was not.
       explanation VARCHAR(2000) is the provider turn's one-sentence rationale (§4 step 2's schema
       field; the session-UI contract renders it per probe and on the approval card). The §5 column
       list omitted it; the transcript feed cannot be rebuilt without it.

  HARD DEPENDENCY: phase7_t2_tenancy (2026-08-10) must already be applied — the tenant foreign key
  below references tenants(id), and the T-2 header's one-rule-one-exception applies here: every
  tenant_id gets ON DELETE RESTRICT. Tenant deletion stays "reassign or purge first", enforced by
  the database rather than remembered.

  FOREIGN KEY / ON DELETE CHOICES (each deliberate, none a default):
    - sessions.user_id  → users(id)  ON DELETE SET NULL. users.php has a real account-deletion flow
      (public/users.php:88) and a diagnostic session is EVIDENCE that must survive the account that
      ran it — the same reason jobs.created_by and automation_approval_decisions.decided_by are
      nullable SET NULL. Blocking user deletion on diagnostic history would be an unapproved
      behaviour change to an existing flow.
    - sessions.agent_id → agents(id) ON DELETE CASCADE. Mirrors fk_jobs_agent: removing a device
      removes its job history, and a diagnostic session IS job history (every probe is a normal
      audited powershell job, §7). Device removal in product UI is archival (is_archived), so this
      cascade fires only on a deliberate row delete.
    - probes.session_id → westy_diag_sessions(id) ON DELETE CASCADE. Child rows die with their
      session; there is no orphan-probe state to preserve.
    - probes.job_id     → jobs(id)   ON DELETE SET NULL. The ledger must not vanish if the jobs
      row is ever pruned; the probe keeps its script, hash, classification and decision and simply
      loses the dispatch link.

  MySQL 8.0.46 notes (the standing migration rules):
    - CREATE TABLE IF NOT EXISTS: a re-run is a no-op on the two new tables.
    - The users ADD COLUMN is plain ADD COLUMN (no IF NOT EXISTS — MariaDB-only), exactly like the
      2026-07-22 users.email and 2026-08-02 users.suite_subject precedents: applied ONCE under the
      protected mechanism, which verifies pre/post state.
    - Every FK name below is unique database-wide (MySQL 8 enforces it).
    - Every FK column gets an explicit index FIRST, so InnoDB reuses it instead of silently
      creating one named after the constraint.
    - Block comments only, so a pasted copy cannot break on lost newlines.

  AUTHORIZATION: this artifact existing in the repo is NOT authorization to apply it. With the
  founder's 2026-09-04 registration approval it is now the twenty-sixth entry (id
  westy_diagnostics) in the tools/deploy/migration_lib.sh protected catalog (the twenty-six-id
  selection is pinned by tests/repo/deploy_migration.test.js) — registration only makes it
  SELECTABLE. Applying it in production still requires the separately approved, founder-executed
  protected migrate run under its exact per-id confirmation phrase — precedent: the 2026-07-22
  users.email migration. Until that run completes and these tables exist, the Phase 6.3
  diagnostics surface fails closed (no session storage, no permission column read).
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* ═══ 1. users.westy_permission — the per-user level (§3) ══════════════════════════════════════ */

ALTER TABLE users
  ADD COLUMN westy_permission ENUM('ask','auto','yolo') NOT NULL DEFAULT 'ask' AFTER suite_subject;

/* ═══ 2. westy_diag_sessions ═══════════════════════════════════════════════════════════════════ */

CREATE TABLE IF NOT EXISTS westy_diag_sessions (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id           INT UNSIGNED NOT NULL,          /* no DEFAULT: INSERTs must name the tenant (T-2 write guard) */
  user_id             INT UNSIGNED NULL,              /* session owner; NULL only after account deletion (SET NULL) */
  agent_id            INT UNSIGNED NOT NULL,          /* the device under diagnosis */
  problem             TEXT         NOT NULL,          /* the operator's problem statement, verbatim */
  status              ENUM('active','awaiting_approval','done','aborted','error') NOT NULL DEFAULT 'active',
  permission_snapshot CHAR(4)      NOT NULL DEFAULT 'ask',  /* level at session start; evidence, not policy */
  report              MEDIUMTEXT   NULL,          /* §4 step 3: the final plain-English report; set only on close 'done' */
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  /* UTC (db() pins +00:00) */
  closed_at           DATETIME     NULL,
  PRIMARY KEY (id),
  /* session reads are by id (PK) under a tenant predicate, and per-tenant/per-device history lists */
  KEY idx_westy_sessions_tenant (tenant_id),
  KEY idx_westy_sessions_user (user_id),
  KEY idx_westy_sessions_agent (agent_id),
  CONSTRAINT fk_westy_sessions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_westy_sessions_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE SET NULL,
  CONSTRAINT fk_westy_sessions_agent  FOREIGN KEY (agent_id)  REFERENCES agents(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* ═══ 3. westy_diag_probes — the append-only ledger ════════════════════════════════════════════ */

CREATE TABLE IF NOT EXISTS westy_diag_probes (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id     INT UNSIGNED NOT NULL,
  seq            INT UNSIGNED NOT NULL,               /* 1..8 within the session (§4 hard cap) */
  hypothesis     VARCHAR(500)  NOT NULL DEFAULT '',   /* Westy's stated hypothesis for THIS probe */
  explanation    VARCHAR(2000) NOT NULL DEFAULT '',   /* §4 step 2: the one-sentence rationale shown per probe and on the approval card */
  script         MEDIUMTEXT    NOT NULL,              /* exact probe body, as hashed and as run */
  script_sha256  CHAR(64)      NOT NULL,              /* lowercase SHA-256 of script — the approval fingerprint */
  class          ENUM('read_only','mutating','unknown') NOT NULL DEFAULT 'unknown',   /* omitted classification fails CLOSED */
  decision       ENUM('auto','approved','denied','pending') NOT NULL DEFAULT 'pending',
  job_id         INT UNSIGNED NULL,                   /* the normal audited powershell job, once dispatched */
  result_excerpt TEXT          NULL,                  /* bounded excerpt (portal caps at 8 KB); NULL until ingested */
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at     DATETIME      NULL,
  PRIMARY KEY (id),
  /* one row per (session, seq): probe order is identity, and this index's leftmost column serves the FK */
  UNIQUE KEY uq_westy_probes_session_seq (session_id, seq),
  KEY idx_westy_probes_job (job_id),
  CONSTRAINT fk_westy_probes_session FOREIGN KEY (session_id) REFERENCES westy_diag_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_westy_probes_job     FOREIGN KEY (job_id)     REFERENCES jobs(id)               ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
