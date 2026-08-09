/*
  Milepost — Phase 7 / T-2: the tenancy schema (founder rulings R1-R6, Frankie, 2026-08-09).

  Design: docs/PHASE_7_T0_TENANCY_DECISIONS.md §10. Rollout: docs/PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md.
  Seam (already deployed, T-1): portal/lib/tenancy.php. Claims contract: docs/contracts/CLAIMS_CONTRACT_V1.md.

  Applied ONLY through the protected migration mechanism (tools/deploy/remote_migrate.sh + a bespoke
  applier) as the FIFTH pinned entry in the tools/deploy/migration_lib.sh catalog — founder ruling R1,
  "take the time to do it right", explicitly NOT an ad-hoc SSH session. That mechanism verifies this
  file's pinned checksums, takes a verified logical backup first, and writes a bounded receipt. The
  basename is load-bearing: the runner maps an extracted basename back to a catalog id
  (mpm_id_for_basename). Never import by hand.

  WHAT THIS IS. T-1 built the scoping seam while there was still no tenant_id column to filter on.
  This file adds the columns, the tenant registry, and the uniqueness changes that make a second MSP
  possible. It changes NO behaviour on its own: nothing reads tenant_id yet except the one path
  described immediately below, and that path is engineered to read exactly what it reads today.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  THE ONE STATEMENT HERE THAT COULD TAKE THE OPERATOR UI DOWN, AND WHY IT DOES NOT
  ────────────────────────────────────────────────────────────────────────────────────────────────
  tenancy.php's tenant_resolve() branches on array_key_exists('tenant_id', $user), and current_user()
  does SELECT * FROM users. So the INSTANT users.tenant_id exists, every logged-in session reads it —
  no code deploy required, no cache to expire.

    - NOT NULL DEFAULT 1 (what this file does): every existing row reads 1, which is identical to
      today's single-mode fallback (MP_SINGLE_TENANT_ID). Zero behaviour change.
    - NULLABLE, or nullable-then-backfill: between the ALTER and the UPDATE, tenant_resolve() sees the
      key present with a NULL value, returns null, and every already-migrated page throws
      TenantScopeMissing. That is the whole operator UI down, for the length of the window.

  This is why R2 rules NOT NULL DEFAULT 1 across the board. PDO returns the value as a numeric string
  under emulated prepares; tenant_resolve() already accepts /^\d+$/ (tenancy.php:151), so both driver
  modes resolve to 1. Verified in code, not assumed.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  ORDER MATTERS — the reasoning, in the order the statements run
  ────────────────────────────────────────────────────────────────────────────────────────────────
  1. tenants is CREATEd first. Fifteen foreign keys name it; it cannot be referenced before it exists.
  2. Tenant row 1 is INSERTed before any tenant_id column is constrained. ADD COLUMN does not validate
     a DEFAULT, but ADD CONSTRAINT validates every existing row — and after the ALTERs every existing
     row holds 1. With no row 1 in tenants, every single ADD CONSTRAINT in this file would fail.
     The id must be exactly 1 because tenancy.php hardcodes MP_SINGLE_TENANT_ID = 1.
  3. users is the first table altered, deliberately. It is the statement described above: doing it
     immediately after the tenant row exists means the highest-risk change happens with the least
     other change in flight, and can be verified (log in, load a page) before anything else moves.
  4. Within each table: ADD COLUMN first (instant, see the MySQL notes), then index/unique changes,
     then the FOREIGN KEY. The FK last matters — InnoDB REQUIRES an index whose leftmost column is
     the FK's column and will silently create one named after the constraint if none exists. Creating
     the intended index first means the FK reuses it, and the schema does not end up carrying a second
     index nobody chose.
  5. On the three tables whose single-column UNIQUE becomes composite (clients, users, scripts), the
     NEW composite index is added BEFORE the OLD one is dropped. At every instant at least one
     uniqueness constraint holds, and adding the weaker constraint while the stronger one is still in
     force cannot fail on live data. Doing it the other way round opens a window with no constraint at
     all, for no benefit.
  6. audit_log is last: it is the largest table here, the only one that gets no foreign key, and the
     only one whose second statement must be FINISHED rather than retried if a run aborts (see R6).


  ────────────────────────────────────────────────────────────────────────────────────────────────
  THE THREE SHAPES OF tenant_id, AND WHY THERE ARE THREE
  ────────────────────────────────────────────────────────────────────────────────────────────────
    NOT NULL DEFAULT 1   13 tables: users, clients, agents, policies, policy_assignments,
                         script_schedules, automations, automation_approval_decisions,
                         maintenance_windows, patch_rollouts, software_licenses, alert_deliveries,
                         svc_outbox. Every row belongs to exactly one MSP; there is no "no tenant"
                         state for any of them.

    NULL DEFAULT 1       scripts only. NULL means "ships with the product" (T-0 §3.4, restated in
                         tenancy.php:66-69), so the column must ADMIT null — but the DEFAULT is 1, so
                         (a) the 24 existing rows become tenant 1's private library rather than being
                         published to every future MSP, and (b) an INSERT that forgets tenant_id fails
                         CLOSED into one tenant instead of fail-OPEN into the shared catalogue. A
                         future product-shipped script must write NULL explicitly. Publishing a script
                         is then a deliberate one-row UPDATE; un-publishing one that has already been
                         shown to another MSP is not possible, which is why the default points the
                         safe way.

    NULL DEFAULT NULL    tool_actions (R4) and audit_log (R6), for opposite reasons:
                         - tool_actions: host isolation "stays a product-wide shared catalogue — every
                           tenant gets it". Its two live rows (the isolate and lift-isolation actions;
                           their ids are deliberately not written here — the isolation namespace guard
                           confines those literals to its whitelisted files) ARE product-shipped, so
                           NULL is their correct value and no backfill is wanted.
                           There is no PHP INSERT against this table anywhere in portal/ — it is
                           seeded by migration only — so the fail-open default has no runtime path.
                         - audit_log: NULL means platform-level, attributable to no tenant (cron
                           sweeps, failed logins with no user). Stamping those "8 West" would be a
                           lie. Existing rows are handled below, and they are NOT left NULL.

  R2's compensating control (a repository guard that fails the build when an INSERT against a scoped
  table omits tenant_id) ships alongside this file as tests/repo/tenancy_write_scoping.test.js. Note
  its design premise: ELEVEN of the insert sites bypass the seam entirely and use db()->prepare or
  $pdo->prepare directly (lib/auth.php:421 and :424, public/setup.php:26, lib/alerts.php:349, :662 and
  :666, lib/scripts.php:231 and :396, lib/automation.php:247, lib/automation_approval.php:715,
  lib/svc_notify.php:45; public/api/enroll.php:101 targets `agents`, outside the seam's scoped world).
  A guard that only inspected tenant_prepare/tenant_query call sites would pass while every one of
  those stayed fail-open — so it scans ALL INSERT text instead, whatever call wraps it.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  FOREIGN KEYS — one rule, one exception, and the ON DELETE choice
  ────────────────────────────────────────────────────────────────────────────────────────────────
  Every tenant_id gets a FOREIGN KEY to tenants(id) with ON DELETE RESTRICT, with exactly ONE
  documented exception (audit_log). One invariant with one exception is checkable; a scattered set of
  exceptions is not.

  WHY RESTRICT, NOT CASCADE OR SET NULL. This is the choice, not a default worth glossing:
    - CASCADE on agents would DELETE THE DEVICE ROWS when a tenant is deleted. That is precisely the
      Atera behaviour R3 exists to reject.
    - SET NULL is impossible on the NOT NULL columns, and actively wrong on the nullable ones: on
      scripts it would promote a deleted tenant's private script into the product-shipped catalogue
      (NULL) — visible to every other MSP. A cross-tenant disclosure produced by a DELETE.
    - RESTRICT makes "you must reassign or purge this tenant's rows before the tenant row can go" a
      database-checked precondition. That is exactly the R3 closure workflow, enforced rather than
      remembered. ON UPDATE is RESTRICT by default and tenants.id is never updated.

  THE EXCEPTION — audit_log carries NO foreign key. It has never carried one (no FK on user_id or
  agent_id either, despite both being id-shaped), it is the highest-write-rate table in the schema
  (every audited action inserts one row through lib/bootstrap.php:94), and the constraint would be
  actively harmful in both directions: RESTRICT would make a tenant row undeletable FOREVER, because
  audit history accumulates and must never be purged — including the audit rows recording the closure
  itself; SET NULL would silently relabel a closed tenant's history as platform-level, rewriting who
  did what. The value is not unvalidated in practice: it is stamped from tenant_effective(), which
  derives from a users row whose own tenant_id IS foreign-keyed.

  svc_outbox — ADDRESSED, NOT OVERLOOKED. That table's header (2026-07-28_svc_outbox.sql:19-22) states
  "NO foreign key to alerts BY DESIGN … alert_id is data, not a constraint", and fk_svc_outbox_tenant
  is the first foreign key ever placed on it. The stated intent survives intact: its two reasons were
  that an outbox row must outlive a DELETED parent (tenants rows are never deleted while rows
  reference them — that is what RESTRICT and the 'closed' lifecycle state are for) and that the
  detection hot path must never block on a parent lock (the parent here is one read-mostly tenants row
  that no hot path writes, not the alerts row the same flow is concurrently writing and deleting). The
  no-FK-to-alerts rule is unchanged by this file.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  INDEXES
  ────────────────────────────────────────────────────────────────────────────────────────────────
  The bare idx_<table>_tenant indexes are not new cost: InnoDB is going to create an index for each of
  those foreign keys whether or not it is declared here. Declaring it means it carries a house-style
  name rather than being auto-named after the constraint. The pattern is uniform on purpose — one grep
  finds all of them, which the per-file abbreviations (idx_mw_, idx_prollout_, ix_svc_outbox_,
  idx_adeliv_, idx_aad_) do not allow.

  Three tables need no such index: clients, users and scripts each gain a composite UNIQUE whose
  leftmost column is tenant_id, which satisfies the FK's index requirement already.

  Two indexes here are real read-path choices, not FK plumbing: idx_agents_origin_tenant (the T-6
  reclaim listing — "every device we took from that MSP, so its customers can be told") and
  idx_audit_tenant_created (a tenant-filtered audit feed; audit_log is the one table in this set that
  actually grows, and an unindexed tenant filter there gets slower forever). idx_audit_tenant_created
  keeps that table's local naming because it is a two-column read index, not a bare FK index.

  tenants gets NO index on status. At any plausible number of MSPs the optimizer will scan; an index
  on a three-value column over a handful of rows is decoration.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  UNIQUENESS — the real hazard in this file
  ────────────────────────────────────────────────────────────────────────────────────────────────
  The uniques split three ways. They must not be treated uniformly.

  (a) BECOMES COMPOSITE — the constraint was a single-tenant assumption:
        uq_clients_name (name)     -> uq_clients_tenant_name  (tenant_id, name)
        uq_users_username (username) -> uq_users_tenant_username (tenant_id, username)
        uq_scripts_name (name)     -> uq_scripts_tenant_name  (tenant_id, name)
      Two MSPs will both have an "Acme" and both have an "admin". Measured on production 2026-08-09:
      zero duplicate clients.name, users.username and scripts.name, so all three conversions are pure
      relaxations with no data to reconcile — they cannot fail on live data.

  (b) STAYS GLOBAL — DO NOT SCOPE THESE. A future migration must not "helpfully" add tenant_id:
        uniq_users_email (email)          The login lookup runs BEFORE any tenant is known
                                          (lib/auth.php:488). It is a resolver: it finds out WHO you
                                          are, and therefore which tenant you are in. Scoping it to a
                                          tenant is circular, and it destroys the entire premise of
                                          the 2026-08-08 ruling that made email the login identity —
                                          "a login identity that is unique across every MSP".
        uq_users_suite_subject (suite_subject)  The SSO lookup (lib/auth.php:350) runs before any
                                          tenant is known too, and one 8 West ID subject is one
                                          person. Per-tenant would mean one human, two subjects.
        uq_agents_uid (agent_uid)         A CHAR(36) GUID minted by the endpoint at install. It must
                                          not be able to collide across tenants, and enrollment
                                          (api/enroll.php) has no session and so no tenant when it
                                          checks.

  (c) LEFT ALONE:
        uq_assign (policy_id, scope_type, scope_id) on policy_assignments. policy_id already
        determines the tenant (policies.tenant_id), so prefixing this key with tenant_id would add a
        derived copy to the very key whose job is preventing duplicates, and it would prevent no
        cross-tenant assignment (that is the seam's job, not an index's). Unchanged also means
        unchanged in its known weakness: scope_id is NULL for scope_type='global' and MySQL UNIQUE
        permits many NULLs, so uq_assign already fails to prevent duplicate global assignments. That
        hole predates this file and this file neither fixes nor worsens it.

  THE users.username DECISION, made explicitly. T-1 §6.5 ruled that usernames "stop being an identity
  and must stop being treated as unique". The two candidate readings are drop the index outright, or
  rescope it to (tenant_id, username). RESCOPED, for four reasons:
    1. Rescoping is a strict relaxation and is reversible in both directions. Dropping is reversible
       only until the first duplicate appears, after which re-adding any uniqueness needs rows renamed
       — this file prefers the choice that stays cheap to change.
    2. The ruling was about LOGIN identity, and that part is already satisfied and unaffected: login is
       by email (auth.php:488, guarded by mp_resolve_login_row against a multi-row match), SSO is by
       suite_subject (:350), session rehydrate is by id (:174). Nothing authenticates by username.
       This index is a per-MSP duplicate guard on a display handle — the same courtesy clients.name
       gets — and it is NOT a re-assertion that a username identifies anybody.
    3. Dropping it would invent a product permission nobody asked for ("two technicians in one MSP may
       share a display handle") inside a migration, and would silently break the only duplicate
       feedback the admin UI has: public/users.php:44 reports "That username already exists" purely by
       catching the 1062 from this index; there is no code-level check behind it.
    4. It carries tenant_id as its leftmost column, so it also serves as fk_users_tenant's index.
  Cost, stated honestly: two MSPs may now each have an "admin", which is the point, but the two
  remaining username READS are unscoped and become multi-row the moment tenant 2 exists —
  auth.php:369 (the legacy email-local-part claim, restricted to suite_subject IS NULL, which does
  fetch() and takes the first row) and auth.php:410 (the SSO auto-provision collision probe). Both are
  T-3 obligations recorded below, and neither would have been fixed by dropping the index either.

  THE NULL HOLE IN uq_scripts_tenant_name — said plainly. MySQL UNIQUE ignores rows where an indexed
  column is NULL, so product-shipped scripts (tenant_id IS NULL) are NOT constrained by this index:
  two rows named 'Restart Print Spooler' with NULL tenant can both exist, where uq_scripts_name
  previously made that impossible. What that actually means, concretely: a future seed migration using
  INSERT … ON DUPLICATE KEY UPDATE against a NULL-tenant script will never match, and will INSERT a
  duplicate instead of updating. Product-shipped rows must therefore be seeded by id or guarded
  explicitly, and reviewed as such. This is not a reason to abandon NULL — the semantics are ruled
  (T-0 §3.4, R4) — and the DEFAULT 1 on the column keeps every runtime insert out of the NULL space.
  If it ever bites, the standard fix is a stored generated column (IFNULL(tenant_id,0)) carrying the
  unique; that is a separate migration and is deliberately not built here on speculation.
  tool_actions has no equivalent hole: its natural key IS its PRIMARY KEY (the VARCHAR(64) slug), and
  the primary key stays globally unique and untouched.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  agents — R3, AND THE MINIMUM NEEDED TO KEEP THE PROMISE
  ────────────────────────────────────────────────────────────────────────────────────────────────
  R3: when a tenant is suspended or closes, its endpoints are REASSIGNED to a reserved 8 West house
  client, so those end customers can be told the agent is still installed and helped to remove it or
  become an 8 West client. The rejected outcome is the Atera one — agents left installed, reporting to
  nothing, invisible to everyone.

  That promise cannot be kept by tenancy inherited through clients, for a reason the schema already
  demonstrates: fk_agents_client is ON DELETE SET NULL, so deleting a client TODAY orphans its devices
  to client_id NULL with no record of who owned them. So agents gets its own tenant_id (the live owner,
  re-assignable, foreign-keyed) plus four memory columns:

    origin_tenant_id    which MSP it came from
    origin_client_id    which of that MSP's customers it came from
    origin_client_name  a COPY of clients.name taken at reclaim time
    reclaimed_at        that the reassignment happened, and when — the flag that distinguishes a
                        device sitting in the house client from one that was always ours

  Why both an id and a name copy, which looks redundant: the rule is that an id is a link for as long
  as the row is expected to live, and a text copy exists only where the row is expected to die. The
  tenants row survives a closure by design (that is what status='closed' is for), so the tenant side
  needs no copy. The CLIENT row is the one that goes away — the reclaim moves the device off it
  precisely so it can — and clients.name is not even unique across tenants after this migration, so
  the name alone would not identify which "Acme". Losing the name is losing the ability to say to a
  human "this machine belonged to Acme Dental"; the notification is the deliverable, and a
  reassignment that forgets is a reassignment that cannot be acted on (T-0 §10.3 consequence 2).

  The three origin/reclaim columns carry NO foreign key, deliberately. They are MEMORY, not live
  references, and memory must never be edited or erased by a constraint — the same reasoning
  svc_outbox already applies to alert_id ("data, not a constraint"). An FK here would offer exactly
  two behaviours, both wrong: SET NULL erases the memory on the very deletion it exists to survive,
  RESTRICT makes the remembered rows undeletable forever.

  NOT CREATED HERE: the reserved 8 West house client row itself. It is product data whose name is a
  founder/UX decision, and the reclaim path that would populate these columns is T-6. This file
  provides the memory the reclaim needs and nothing more; inventing a client row inside a schema
  migration is how a placeholder becomes permanent.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  BACKFILL — what happens, and why there are almost no UPDATEs
  ────────────────────────────────────────────────────────────────────────────────────────────────
  Adding a column WITH a DEFAULT gives every pre-existing row that default. So the thirteen NOT NULL
  DEFAULT 1 columns and scripts' NULL DEFAULT 1 column are backfilled by their own ALTER, at the
  moment it runs. Writing "UPDATE … SET tenant_id = 1 WHERE tenant_id IS NULL" afterwards would be
  writing a statement that can only ever match zero rows — and worse, an unbounded statement like that
  is NOT idempotent: re-run after a legitimately NULL-tenant (product-shipped) script exists, it would
  quietly seize that row for tenant 1. There are none in this file for that reason.

  With ALGORITHM=INSTANT the default is recorded in the data dictionary and materialized on read
  rather than written into every row. The observable result is identical — SELECT returns 1 — which is
  the only thing that matters here, and it is why the ALTER is instant.

  The three nullable columns, explicitly:
    scripts      -> all 24 existing rows become tenant 1 (private to 8 West), NOT NULL-as-in-shared.
                    Fail-closed: making a script product-wide later is a deliberate UPDATE; showing
                    another MSP a script by accident cannot be undone.
    tool_actions -> both existing rows stay NULL, which is their correct value. R4: host isolation is
                    a product-wide catalogue, every tenant gets it. No backfill statement exists.
    audit_log    -> all 9,904 existing rows become 1, then the column's DEFAULT becomes NULL for
                    everything written afterwards. This is done as ADD COLUMN … NULL DEFAULT 1
                    followed by MODIFY … DEFAULT NULL, and it is deliberate: every existing audit row
                    was produced by 8 West in a single-tenant system, so "tenant 1" is measured fact,
                    not a guess — but going forward a platform-level action genuinely has no tenant
                    and must record NULL (R6). Leaving history NULL instead would erase the only live
                    tenant's entire audit trail from its own tenant-filtered view. Changing a default
                    never rewrites existing rows, so the two statements cannot fight each other.
                    R6 also notes why derivation was never an option: 8,048 of the 9,904 rows carry
                    NEITHER user_id NOR agent_id, so 81% of the table has no parent to inherit from.

  APPLIER NOTE (partial state). Those two audit_log statements are the one place where an aborted run
  leaves a state that must be FINISHED rather than refused: a column present as NULL DEFAULT 1 is this
  migration half-applied, not drift. Everything else in this file is naturally re-runnable in the
  protected sense (a repeated ADD COLUMN / ADD INDEX / ADD CONSTRAINT errors out rather than doing
  damage, and the tenants seed is INSERT IGNORE), so the applier should treat "audit_log.tenant_id
  exists with DEFAULT 1" as resume-here, and any OTHER unexpected shape as drift for manual review —
  the same partial-state discipline 2026-07-31_phase6_1c_isolation.sql already established.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  MySQL 8.0.46 NOTES (this server is 8.0.46-0ubuntu0.24.04.3 — measured, not assumed)
  ────────────────────────────────────────────────────────────────────────────────────────────────
  - There is NO "ADD COLUMN IF NOT EXISTS" here. That is MariaDB-only and fails live. Idempotency
    comes from the protected applier's state check, not from the SQL.
  - Instant ADD COLUMN at a chosen position (the AFTER clauses) requires MySQL 8.0.29+. This server is
    8.0.46, so the AFTER clauses do not force a table rebuild.
  - ADD FOREIGN KEY is NOT instant: with foreign_key_checks enabled (it stays enabled — the validation
    is the point) MySQL copies the table. That is why each column add is its own statement and is not
    folded in with its constraint. It is also a non-issue at these sizes: measured 2026-08-09, the
    largest table touched is audit_log at 9,904 rows and it takes no FK at all; the next largest are
    alert_deliveries 466 and svc_outbox 109. Everything else is under 30 rows. Locking is not a risk
    here; the reason for the care is correctness, not duration.
  - FK constraint names are UNIQUE PER DATABASE in MySQL 8 (MariaDB does not enforce this, so a local
    test would not catch a collision). All sixteen fk_* names introduced here were checked against the
    44 names in use across schema.sql + portal/db/migrations/: none collides, and the longest,
    fk_automation_approval_decisions_tenant, is 39 characters against the 64-character limit. The four
    names in realtime/PHASE1-SPEC.md were never applied and are not reused (one of them already caused
    exactly this collision once — see 2026-06-30_phase1_realtime.sql:129-131).
  - Reserved words: tenant, tenants, tenant_id, slug, origin, reclaimed_at are not MySQL 8.0 keywords
    at all. status and state ARE keywords but NON-RESERVED, so they are legal unquoted — as
    patch_rollouts.status, alerts.status and jobs.status already prove on this database. Nothing here
    needs backticks. (The house rule exists because last_value bit us; it is reserved as a WINDOW
    FUNCTION name — 2026-07-01_phase2_alerting.sql:56. None of these are on that list.)
  - Block comments throughout, per house rule, so a phpMyAdmin SQL-tab paste with lost line breaks
    cannot swallow a following statement.
  - tool_actions is touched only by an ADD COLUMN. This file does NOT reference tool_actions.description
    — that column does not exist on this database, because 2026-07-05_phase5_quickactions_seed.sql was
    never applied to EC2. Assuming the repo's paper shape there is what failed protected run
    30668426490; this file matches the LIVE shape.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  VERIFY BEFORE THIS FILE IS CHECKSUM-PINNED: THE SLUG
  ────────────────────────────────────────────────────────────────────────────────────────────────
  tenants.slug is the join key to 8 West ID. Every token it issues carries 8west:tenant = the tenant
  SLUG (docs/contracts/CLAIMS_CONTRACT_V1.md:47), and that contract reserves '8west' and 'internal' as
  staff slugs that may never name a customer org. The seed below uses '8west' — VERIFIED 2026-08-10
  against the 8 West ID source itself: ewid app/db/seed.php:18 seeds
  `INSERT INTO tenants (id, name, slug) VALUES (1, '8 West IT, LLC', '8west')`, app/lib/auth.php:119
  pins STAFF_TENANT_SLUGS = ['8west', 'internal'], and app/db/create_tenant.php:34 refuses both for
  customer orgs. The operator applying this migration should still eyeball the live ewid row.
  A mismatch fails CLOSED, not open: T-3 resolves the claim to no tenant and refuses, rather than
  admitting anyone to tenant 1. It is repaired by a one-row UPDATE.
  DO NOT match on ids. Milepost tenants.id and ewid tenants.id are independent sequences; ewid's sub is
  t{tenant_id}u{user_id} in ITS numbering. The slug is the contract. Milepost's id 1 is fixed by
  tenancy.php's MP_SINGLE_TENANT_ID, nothing else.
  No ewid_tenant_id column is added here: it would be a second source of truth for a mapping the
  ratified contract already defines as the slug.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  WHAT THIS FILE DELIBERATELY DOES NOT DO
  ────────────────────────────────────────────────────────────────────────────────────────────────
  - It does not flip tenancy.mode to 'pool'. Doing so before T-3 would let the single-mode fallback in
    tenant_resolve() answer "tenant 1" for a user who has no tenant. tenancy.php:119-126 already
    records that obligation, and it belongs with the code that satisfies it.
  - It does not drop the DEFAULT 1 from any column. That is the follow-up migration described in T-0
    §10.2, and it may only run once every INSERT site names tenant_id and the R2 guard proves it.
  - It does not create the 8 West house client row (see the agents section), and it does not add the
    per-tenant tool_actions ENABLE switch — R4 puts that in a separate per-tenant table, explicitly
    out of scope here.
  - It does not update portal/db/schema.sql. schema.sql is a from-scratch base, not a mirror of
    production, and it is already stale in several directions: it still shows users.email as NOT NULL
    DEFAULT '' and lists no uniq_users_email (2026-08-09), it carries none of the agents columns added
    from 2026-06-30 onward (site_id, group_id, presence, rt_supported, rt_last_connect_at, policy_etag,
    target_version, rustdesk_version, rustdesk_status_json, capabilities_json, isolated) nor their
    indexes and FKs, and it lacks audit_log's idx_audit_agent_created. Folding tenancy into it while
    leaving those gaps would make it look reconciled when it is not. Reconciling schema.sql is a
    separate tracked change; column existence must be read from the migrations, never from schema.sql.

  CODE CHANGES — what ships WITH this file in the same PR, and what is deliberately deferred:
  - SHIPS NOW: audit() (lib/bootstrap.php:91-97) stamps tenant_id at write time from
    tenant_effective(), NULL when there is none, behind a column-existence probe (the
    suite_sso_has_subject_column() precedent) so the code is correct whether it is deployed before or
    after this migration is applied. One edit covers every audited action in the product — it is the
    single exclusive write path for that table.
  - SHIPS NOW: the doc comment at tenancy.php:59-65 is amended. It argued AGAINST giving agents or
    audit_log a tenant_id ("a copy of the parent's value that can disagree with it"); R3 and R6
    overturn that for exactly these two tables, and left as written the codebase would carry a
    reasoned argument against its own schema.
  - DEFERRED, DELIBERATELY: tenant_scoped_tables() stays FOURTEEN. tests/repo/tenancy_seam.test.js
    (:216-218) deliberately forbids agents and audit_log in that list, because listing a table there
    extends the closed world to every raw read of it in the tree — dozens of files, cron and the
    agent APIs included. Growing the list is the re-baselining work of the slice that migrates those
    READ paths, not a side effect of a schema file. Until then the columns exist and are stamped on
    write, and reads of those two tables are exactly as unscoped as they were yesterday.
  - DEFERRED, CARRIED BY THE R2 WRITE GUARD'S LEDGER: the two INSERT paths with no logged-in user —
    public/setup.php:26 (first-admin bootstrap, no session exists yet) and public/api/enroll.php:101
    (agent enrollment — its tenant must derive from the enrollment key's client). With DEFAULT 1 both
    write the correct value while exactly one tenant exists; their explicit tenant sources are T-3/T-4
    work and tests/repo/tenancy_write_scoping.test.js holds the debt visible until then.
  - DEFERRED TO T-3: auth.php:369 and :410, the two remaining username reads, must become
    tenant-scoped or resolver-guarded before a second tenant is created (see the username decision
    above). public/users.php:44's catch-all 1062 message (it blames the username even when the
    duplicate is the EMAIL) is carried with them.


  ────────────────────────────────────────────────────────────────────────────────────────────────
  REVERSE (comment only — migrations in this repo are forward-only; this is here to be read, not run)
  ────────────────────────────────────────────────────────────────────────────────────────────────
  Safe ONLY while exactly one tenant exists. Once a second tenant has rows, restoring the single-column
  uniques FAILS on duplicate names, and dropping tenant_id destroys the only record of who owns what.

    ALTER TABLE audit_log DROP INDEX idx_audit_tenant_created;
    ALTER TABLE audit_log DROP COLUMN tenant_id;
    ALTER TABLE tool_actions DROP FOREIGN KEY fk_tool_actions_tenant;
    ALTER TABLE tool_actions DROP INDEX idx_tool_actions_tenant;
    ALTER TABLE tool_actions DROP COLUMN tenant_id;
    ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_tenant;
    ALTER TABLE scripts ADD UNIQUE KEY uq_scripts_name (name);
    ALTER TABLE scripts DROP INDEX uq_scripts_tenant_name;
    ALTER TABLE scripts DROP COLUMN tenant_id;
    ALTER TABLE agents DROP FOREIGN KEY fk_agents_tenant;
    ALTER TABLE agents DROP INDEX idx_agents_origin_tenant;
    ALTER TABLE agents DROP INDEX idx_agents_tenant;
    ALTER TABLE agents DROP COLUMN reclaimed_at, DROP COLUMN origin_client_name,
      DROP COLUMN origin_client_id, DROP COLUMN origin_tenant_id, DROP COLUMN tenant_id;
    ALTER TABLE clients DROP FOREIGN KEY fk_clients_tenant;
    ALTER TABLE clients ADD UNIQUE KEY uq_clients_name (name);
    ALTER TABLE clients DROP INDEX uq_clients_tenant_name;
    ALTER TABLE clients DROP COLUMN tenant_id;
    ALTER TABLE users DROP FOREIGN KEY fk_users_tenant;
    ALTER TABLE users ADD UNIQUE KEY uq_users_username (username);
    ALTER TABLE users DROP INDEX uq_users_tenant_username;
    ALTER TABLE users DROP COLUMN tenant_id;
    (and, for each of alert_deliveries, automation_approval_decisions, automations,
     maintenance_windows, patch_rollouts, policies, policy_assignments, script_schedules,
     software_licenses, svc_outbox:
       ALTER TABLE <t> DROP FOREIGN KEY fk_<t>_tenant;
       ALTER TABLE <t> DROP INDEX idx_<t>_tenant;
       ALTER TABLE <t> DROP COLUMN tenant_id;)
    DROP TABLE tenants;

  Drop users.tenant_id LAST among the user-visible steps and DROP TABLE tenants only after every
  reference is gone. Note that dropping users.tenant_id restores the single-mode fallback in
  tenant_resolve() — which is safe only while tenancy.mode is still 'single'.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* ═══ 1. THE TENANT REGISTRY ═══════════════════════════════════════════════════════════════════ */

CREATE TABLE IF NOT EXISTS tenants (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug       VARCHAR(64)  NOT NULL,                 /* = the 8west:tenant claim, verbatim (see header) */
  name       VARCHAR(128) NOT NULL,                 /* display name; same width as clients.name */
  status     ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',  /* R3 lifecycle */
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenants_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* The one tenant that exists today. id 1 is fixed by tenancy.php's MP_SINGLE_TENANT_ID, so every
   existing row's DEFAULT 1 resolves to this row and today's sessions resolve exactly as they do now.
   INSERT IGNORE makes a re-run a no-op on both the primary key and the slug unique — and deliberately
   does NOT update name or status, so re-applying can never overwrite a later rename or a lifecycle
   decision (the same discipline as the 6.1c seed's ON DUPLICATE KEY UPDATE omitting is_enabled). */
INSERT IGNORE INTO tenants (id, slug, name, status) VALUES (1, '8west', '8 West IT', 'active');

/* ═══ 2. users — the session-critical one; see the header's runtime note ════════════════════════ */

ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

/* Composite FIRST, single-column unique dropped SECOND: uniqueness never lapses, and adding the
   weaker constraint while the stronger one holds cannot fail. uniq_users_email and
   uq_users_suite_subject are NOT touched and must stay global — both are resolvers that run before
   any tenant is known. */
ALTER TABLE users ADD UNIQUE KEY uq_users_tenant_username (tenant_id, username);

ALTER TABLE users DROP INDEX uq_users_username;

ALTER TABLE users
  ADD CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* ═══ 3. clients — two MSPs will both have an "Acme" ═══════════════════════════════════════════ */

ALTER TABLE clients ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_name (tenant_id, name);

ALTER TABLE clients DROP INDEX uq_clients_name;

ALTER TABLE clients
  ADD CONSTRAINT fk_clients_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* ═══ 4. agents — R3: a re-assignable owner, plus the memory a reclaim must not lose ═══════════ */

ALTER TABLE agents
  ADD COLUMN tenant_id          INT UNSIGNED NOT NULL DEFAULT 1 AFTER id,
  ADD COLUMN origin_tenant_id   INT UNSIGNED NULL             AFTER tenant_id,
  ADD COLUMN origin_client_id   INT UNSIGNED NULL             AFTER origin_tenant_id,
  ADD COLUMN origin_client_name VARCHAR(128) NOT NULL DEFAULT '' AFTER origin_client_id,
  ADD COLUMN reclaimed_at       DATETIME     NULL             AFTER origin_client_name;

/* idx_agents_origin_tenant serves the T-6 reclaim listing: every device taken from one MSP, so its
   customers can be told. The origin_* columns carry no FK on purpose — they are memory, not live
   references (see header). */
ALTER TABLE agents
  ADD KEY idx_agents_tenant (tenant_id),
  ADD KEY idx_agents_origin_tenant (origin_tenant_id);

ALTER TABLE agents
  ADD CONSTRAINT fk_agents_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* ═══ 5. THE SHARED CATALOGUES — nullable tenant_id, opposite defaults (R4) ════════════════════ */

/* scripts: NULL is admitted (NULL = ships with the product) but the DEFAULT is 1, so the 24 existing
   rows become tenant 1's private library and a forgotten tenant_id fails closed into one tenant
   rather than open into every tenant's catalogue. */
ALTER TABLE scripts ADD COLUMN tenant_id INT UNSIGNED NULL DEFAULT 1 AFTER id;

ALTER TABLE scripts ADD UNIQUE KEY uq_scripts_tenant_name (tenant_id, name);

ALTER TABLE scripts DROP INDEX uq_scripts_name;

ALTER TABLE scripts
  ADD CONSTRAINT fk_scripts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* tool_actions: R4 — host isolation stays a product-wide catalogue, so DEFAULT NULL and both existing
   rows (the isolate and lift-isolation actions) correctly stay NULL. The VARCHAR(64) slug PRIMARY KEY is NOT
   touched: it is the parent of fk_toolinv_action, so a composite primary key would force
   tool_invocations to be altered too. The per-tenant ENABLE switch R4 wants needs its own table and
   is not in this migration. */
ALTER TABLE tool_actions ADD COLUMN tenant_id INT UNSIGNED NULL DEFAULT NULL AFTER id;

ALTER TABLE tool_actions ADD KEY idx_tool_actions_tenant (tenant_id);

ALTER TABLE tool_actions
  ADD CONSTRAINT fk_tool_actions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* ═══ 6. THE REMAINING RULED TABLES — uniform NOT NULL DEFAULT 1 ═══════════════════════════════ */

ALTER TABLE policies ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE policies ADD KEY idx_policies_tenant (tenant_id);

ALTER TABLE policies
  ADD CONSTRAINT fk_policies_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* policy_assignments.tenant_id is a copy of its policy's tenant — the one denormalisation the seam's
   comment warns about — so T-3's write path must set it FROM the parent policy, never from the
   session, or the two can disagree. uq_assign is deliberately left alone (see header). */
ALTER TABLE policy_assignments ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE policy_assignments ADD KEY idx_policy_assignments_tenant (tenant_id);

ALTER TABLE policy_assignments
  ADD CONSTRAINT fk_policy_assignments_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

ALTER TABLE script_schedules ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE script_schedules ADD KEY idx_script_schedules_tenant (tenant_id);

ALTER TABLE script_schedules
  ADD CONSTRAINT fk_script_schedules_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

ALTER TABLE automations ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE automations ADD KEY idx_automations_tenant (tenant_id);

ALTER TABLE automations
  ADD CONSTRAINT fk_automations_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* Append-only governance ledger: no UPDATE or DELETE path exists, so this column is written once, at
   the moment a decision is recorded, and is never corrected afterwards. */
ALTER TABLE automation_approval_decisions ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE automation_approval_decisions ADD KEY idx_automation_approval_decisions_tenant (tenant_id);

ALTER TABLE automation_approval_decisions
  ADD CONSTRAINT fk_automation_approval_decisions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

ALTER TABLE maintenance_windows ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE maintenance_windows ADD KEY idx_maintenance_windows_tenant (tenant_id);

ALTER TABLE maintenance_windows
  ADD CONSTRAINT fk_maintenance_windows_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

ALTER TABLE patch_rollouts ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE patch_rollouts ADD KEY idx_patch_rollouts_tenant (tenant_id);

ALTER TABLE patch_rollouts
  ADD CONSTRAINT fk_patch_rollouts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

ALTER TABLE software_licenses ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE software_licenses ADD KEY idx_software_licenses_tenant (tenant_id);

ALTER TABLE software_licenses
  ADD CONSTRAINT fk_software_licenses_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* alert_deliveries and svc_outbox reach a tenant only through alerts.agent_id, and alerts is NOT
   getting a tenant_id in T-2 — so without their own column both would need a two-hop join on the
   alerting hot path. Denormalised on purpose; T-3 must set it from the alert's device. */
ALTER TABLE alert_deliveries ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE alert_deliveries ADD KEY idx_alert_deliveries_tenant (tenant_id);

ALTER TABLE alert_deliveries
  ADD CONSTRAINT fk_alert_deliveries_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* First foreign key ever placed on svc_outbox. Its "no FK by design" rule is about alerts, and it is
   unchanged — see the header for why a tenants FK does not violate that intent. */
ALTER TABLE svc_outbox ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;

ALTER TABLE svc_outbox ADD KEY idx_svc_outbox_tenant (tenant_id);

ALTER TABLE svc_outbox
  ADD CONSTRAINT fk_svc_outbox_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT;

/* ═══ 7. audit_log — R6: stamped, nullable, and NOT foreign-keyed ══════════════════════════════ */

/* Two statements, in this order, and BOTH are required (see the applier note in the header):
   the DEFAULT 1 backfills all 9,904 existing rows — every one of them 8 West's own activity in a
   single-tenant system, which is measured fact rather than a guess — and the DEFAULT then becomes
   NULL so that everything written afterwards records "platform-level, no tenant" unless audit()
   stamps one. Changing a default never rewrites existing rows. */
ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL DEFAULT 1 AFTER id;

ALTER TABLE audit_log MODIFY COLUMN tenant_id INT UNSIGNED NULL DEFAULT NULL;

ALTER TABLE audit_log ADD KEY idx_audit_tenant_created (tenant_id, created_at);
