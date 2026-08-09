<?php
/**
 * Milepost deploy — Phase 7 / T-2 tenancy SCHEMA protected migration APPLIER + VERIFIER
 * (server-side, CLI-only).
 *
 * Invoked ONLY by tools/deploy/remote_migrate.sh on the production host. It performs the DB-touching
 * parts of applying the single pinned T-2 migration (the `tenants` table and its one seeded row, the
 * sixteen additive `tenant_id` columns, the three single-column uniques converted to composite, and
 * the tenant foreign keys) and reports a strict, bounded JSON result. It NEVER prints credentials, a
 * connection string, the DB password, raw SQL, or any row data. Database credentials are read
 * in-process from the server's config.php (the same source the portal uses) and never reach a command
 * line, environment variable visible to other users, log, or receipt.
 *
 * There is NO arbitrary-SQL path: `apply` re-verifies the migration payload's executable-section
 * SHA-256 against the compiled-in pin before running anything, and every executed statement is a
 * verbatim member of that verified, pinned artifact. Nothing is invented, rewritten, or synthesised —
 * the applier's only freedom is to SKIP a pinned statement whose effect is already in place.
 *
 * WHY THE SKIP LOGIC MATTERS HERE MORE THAN ANYWHERE ELSE. MySQL 8 has no `ADD COLUMN IF NOT EXISTS`
 * (that is MariaDB, and it fails live), and DDL auto-commits, so a failure part-way through a
 * seventeen-plus-statement migration leaves a REAL, half-tenanted database that a naive retry cannot
 * re-enter: the first already-applied `ADD COLUMN` aborts with a duplicate-column error and the
 * remaining tables never get their column. The 6.1c applier solved exactly this for one column
 * (agents.isolated, the state protected run 30668426490 left behind) by introspecting first and
 * skipping that one ALTER. T-2 has sixteen of them plus index swaps, so the same idea is generalised:
 * each pinned statement is decomposed into the operations it declares (add column / add index / drop
 * index / add constraint), and a statement is skipped only when everything it CREATES is already
 * there, in the pinned shape. Three refusals bound that freedom — a column or a unique present in any
 * shape OTHER than the pinned one, and an ALTER only PARTIALLY in place, are all drift and stop the
 * run for manual review. Nothing is guessed at, and nothing is "fixed".
 *
 * WHY tenant_id IS `NOT NULL DEFAULT 1` ON THE SCOPED TABLES (founder ruling R2). The ALTER is
 * instant and cannot take the portal down, and the default means no in-flight INSERT can fail during
 * the window between the DDL landing and the deployed code learning to stamp the column. That default
 * is fail-OPEN on writes by design — an INSERT that forgets tenant_id silently lands in tenant 1 — so
 * the repository guard, not the database, is what forces every INSERT against a scoped table to name
 * the column. This applier verifies the schema; it does not and cannot verify the call sites.
 *
 * WHY users.tenant_id MUST BE NOT NULL, specifically. portal/lib/tenancy.php tenant_resolve()
 * branches on array_key_exists('tenant_id', $user) and current_user() does `SELECT * FROM users`, so
 * the instant this column exists EVERY session reads it. NOT NULL DEFAULT 1 keeps every existing user
 * resolving to tenant 1 — byte-identical to today's single-mode fallback. A nullable column, or a
 * nullable-then-backfill sequence, would make every already-migrated page throw TenantScopeMissing;
 * that is the whole operator UI down, mid-migration. This is the single highest-risk detail here, and
 * it is why `users` is verified NOT NULL rather than merely present.
 *
 * WHY scripts AND tool_actions ARE NULLABLE. They are shared catalogues (tenancy.php:67-69, T-0
 * §3.4): a NULL tenant means "ships with the product", a value means "owned by that tenant". Host
 * isolation stays product-wide for every tenant (ruling R4), so tool_actions' two live rows stay NULL
 * and its VARCHAR(64) slug PRIMARY KEY is untouched — making that PK composite would break
 * fk_toolinv_action and drag tool_invocations into this migration for no product benefit. `scripts`
 * is nullable for the same catalogue reason but its EXISTING rows are 8 West's own work, not
 * product-shipped, so they are backfilled to tenant 1; leaving them NULL would hand 8 West's script
 * library to every future MSP.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * RECONCILE BEFORE PINNING — the four things that must match the committed migration byte for byte:
 *   1. MP_MIG_EXEC_SHA256 / MP_MIG_FULL_SHA256 below are PLACEHOLDERS. `apply` and `validate-manifest`
 *      refuse outright until they are replaced with the real digests of the committed file. That
 *      refusal is deliberate: an unpinned applier is a general-purpose SQL runner, which is the one
 *      thing this mechanism exists to prevent.
 *   2. mp_expected_tenant_columns() — the sixteen tables, their nullability, defaults, and which
 *      carry a foreign key. Fifteen carry fk_<table>_tenant, including svc_outbox: its "no FK BY
 *      DESIGN" rule (2026-07-28_svc_outbox.sql:19-22) is about ALERTS — an outbox row must survive a
 *      deleted alert and must never block the detection hot path on a parent lock — and a tenants FK
 *      violates neither (RESTRICT means the parent row is never deleted while referenced, and the
 *      parent is one read-mostly row no hot path writes). audit_log alone is pinned WITHOUT one, and
 *      its absence is ASSERTED, not merely tolerated: RESTRICT would make a tenant undeletable
 *      forever (audit history accumulates and must never be purged), SET NULL would rewrite who did
 *      what, and R6 stamps the value at write time from a users row whose own tenant_id IS
 *      foreign-keyed. audit_log also has a pinned INTERMEDIATE shape: the migration lands it as
 *      NULL DEFAULT 1 (the backfill) then MODIFYs the default to NULL, so "nullable with DEFAULT 1"
 *      is this migration HALF-APPLIED — resume-here, never drift (the header of the migration file
 *      says exactly this).
 *   3. mp_expected_indexes() — every index the migration declares: the three single-column uniques
 *      that become composite; the three that must stay GLOBAL (uniq_users_email is the cross-MSP
 *      login identity; uq_users_suite_subject is one 8 West ID subject per person; uq_agents_uid is
 *      an endpoint-minted GUID); the tenants slug unique; and every declared idx_* including
 *      idx_agents_origin_tenant (the T-6 reclaim listing) and idx_audit_tenant_created (the one
 *      table here that actually grows). policy_assignments.uq_assign is deliberately REPORTED but
 *      not asserted: no ruling decides whether it gains tenant_id, and it already fails to constrain
 *      global assignments because scope_id is NULL there and MySQL UNIQUE ignores NULLs.
 *   4. mp_expected_tenants() and mp_expected_extra_columns() — the tenants table's own shape with its
 *      seeded row 1, and ruling R3's remembered-original-owner columns on agents (origin_tenant_id,
 *      origin_client_id, origin_client_name, reclaimed_at). All verified: an unverified column is an
 *      unverified migration.
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * RUNNER NOTE. remote_migrate.sh needs a branch for this id. Do NOT reuse the 6.1c drift idiom
 * `column_exists && !column_ok` as the refusal test in isolation — here `column_exists` means ALL
 * sixteen columns are present, so a partial apply reports false and must be allowed to proceed. The
 * refusal test is `column_drift` (a tenant_id present in a non-pinned shape) or `index_drift` (a
 * pinned unique present with unexpected columns). The idempotent-retry test is `schema_ok` plus a
 * matching receipt, exactly as for 6.1c. `row_count` is the tenants table's row count (1 after a
 * correct apply), so the 4A.4 "must be empty" rule must not be applied to this id.
 *
 * Subcommands (all read-only except `apply`):
 *   introspect        --portal-root P                    -> JSON schema/row snapshot (no mutation)
 *   validate-manifest --manifest F                       -> strict manifest check; prints targetSha
 *   backup-defaults   --portal-root P --out F            -> mode-0600 mysqldump options file
 *   apply             --portal-root P --migration-file F -> verify pin, run the DDL, re-introspect
 *
 * Exit 0 on success (JSON on stdout). Non-zero + a safe one-line reason on stderr otherwise.
 */

// Compiled-in pins — MUST match tools/deploy/migration_lib.sh and the migration file. The alignment
// is load-bearing: tests/repo/deploy_migration.test.js matches these lines as literal substrings.
const MP_MIG_ID               = 'phase7_t2_tenancy';
const MP_MIG_TABLE            = 'tenants';                   // the ANCHOR table the migration creates
const MP_MIG_FULL_SHA256      = '22e3f457dc0e1218b4e126acb680efc681b3e688f2f1e439875013594d805a72';
const MP_MIG_EXEC_SHA256      = '341f797715105a39f7b6d107314a1ad1443a7760f97b01006fe3ef42445b8c80';
const MP_MIG_MODE             = '100644';
const MP_MIG_START_MARKER     = 'SET NAMES utf8mb4;';

/**
 * The full scope, as a compiled-in pin (the anchor TABLE above is the runner's keying object, never a
 * claim about extent). mp_expected_tenant_columns() is the shape authority; this list is asserted to
 * match its keys by the hermetic fixture tests, so the two cannot drift apart silently.
 */
const MP_MIG_SCOPED_TABLES = [
    'agents', 'alert_deliveries', 'audit_log', 'automation_approval_decisions', 'automations',
    'clients', 'maintenance_windows', 'patch_rollouts', 'policies', 'policy_assignments',
    'script_schedules', 'scripts', 'software_licenses', 'svc_outbox', 'tool_actions', 'users',
];

/** The one tenant that exists on the day this migration runs (8 West). Mirrors MP_SINGLE_TENANT_ID. */
const MP_HOUSE_TENANT_ID  = 1;

/** Hard cap on emitted mismatch strings — the receipt and deploy log must stay bounded. */
const MP_MISMATCH_CAP     = 40;

/* ─────────────────────────── safe output helpers ─────────────────────────── */

function mp_fail(string $reason): void {
    // One safe line to stderr; never include SQL, creds, or driver text.
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}
function mp_emit(array $obj): void {
    echo json_encode($obj, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

/* ─────────────────────────── pure, hermetically-testable logic ─────────────────────────── */

/**
 * Are the compiled-in payload pins real? A 64-hex digest is the only acceptable shape. Until the
 * migration is committed and its digests pasted in above, every path that would EXECUTE something
 * refuses. Fail-closed by construction: the placeholder can never accidentally match a file.
 */
function mp_pins_ready(): bool {
    return preg_match('/^[0-9a-f]{64}$/', MP_MIG_EXEC_SHA256) === 1
        && preg_match('/^[0-9a-f]{64}$/', MP_MIG_FULL_SHA256) === 1;
}

/**
 * The tenants table's own pinned shape, and the seeded house row.
 *
 * Column widths for name/slug are deliberately NOT pinned (a width is a product decision that can be
 * widened later without changing what this migration means); nullability, the lifecycle ENUM and the
 * defaults ARE, because those are what the product rules ride on. `status` is non-reserved in MySQL
 * 8.0 (it is the SHOW STATUS keyword) and needs no backticks; so do `tenant`, `tenants`, `tenant_id`,
 * `slug` and `origin`.
 */
function mp_expected_tenants(): array {
    return [
        'columns' => [
            'id'         => ['column_type' => 'int unsigned', 'nullable' => false, 'extra' => 'auto_increment'],
            'name'       => ['nullable' => false],
            'slug'       => ['nullable' => false],
            'status'     => ['column_type' => "enum('active','suspended','closed')", 'nullable' => false,
                             'default' => 'active'],
            'created_at' => ['nullable' => false],
        ],
        // Ruling R3 gives tenants a lifecycle (active/suspended/closed) because a suspended or closed
        // tenant's endpoints get reassigned to the reserved 8 West house client rather than orphaned.
        // The house tenant itself must exist and be ACTIVE the moment the migration finishes — every
        // existing row in the database resolves to it.
        'seed' => ['id' => MP_HOUSE_TENANT_ID, 'status' => 'active'],
    ];
}

/**
 * THE SIXTEEN. Every table that gains a tenant_id, with the pinned nullability, whether the migration
 * declares a foreign key to tenants(id), and whether existing rows are backfilled to the house tenant.
 *
 *   nullable=false  -> `tenant_id INT UNSIGNED NOT NULL DEFAULT 1` (ruling R2). Instant ALTER, no
 *                      write can fail mid-window, every existing row already resolves to tenant 1.
 *   nullable=true   -> `tenant_id INT UNSIGNED NULL DEFAULT NULL`. Shared catalogue: NULL means
 *                      "ships with the product" (tenancy.php:67-69, T-0 §3.4).
 *   backfill=true   -> existing rows must end up owned by the house tenant, not left NULL.
 *
 * `agents` and `audit_log` are here even though tenant_scoped_tables() lists only fourteen. That list
 * argues (tenancy.php:59-65) that a table carrying agent_id or client_id should reach its tenant
 * through the parent, since a second copy can disagree with the first. Two founder rulings overturn
 * that for exactly these two tables and no others: R3 makes a device's owning client REASSIGNABLE (so
 * a device cannot depend solely on a client row that is going away), and R6 records that audit_log
 * demonstrably cannot inherit — 8,048 of 9,904 production rows carry neither user_id nor agent_id, so
 * there is no parent to inherit from. tenant_scoped_tables() itself deliberately stays at fourteen
 * until the slice that migrates those tables' READ paths (its guard forbids widening it early); its
 * doc comment was amended in the same PR as this applier so the code no longer argues against the
 * schema.
 *
 * The three DEFAULTS are three different rulings, not one setting:
 *   default '1'   thirteen NOT NULL tables (R2), plus `scripts` — nullable, but a forgotten stamp
 *                 fails CLOSED into tenant 1 rather than OPEN into the shared catalogue, and the 24
 *                 existing rows become 8 West's private library rather than everyone's.
 *   default null  tool_actions (R4 — its two live rows ARE product-shipped and stay NULL) and
 *                 audit_log's FINAL shape (R6 — new rows are platform-level unless audit() stamps).
 */
function mp_expected_tenant_columns(): array {
    return [
        'agents'                         => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'alert_deliveries'               => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'audit_log'                      => ['nullable' => true,  'fk' => false, 'backfill' => false, 'default' => null],
        'automation_approval_decisions'  => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'automations'                    => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'clients'                        => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'maintenance_windows'            => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'patch_rollouts'                 => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'policies'                       => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'policy_assignments'             => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'script_schedules'               => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'scripts'                        => ['nullable' => true,  'fk' => true,  'backfill' => true,  'default' => '1'],
        'software_licenses'              => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'svc_outbox'                     => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
        'tool_actions'                   => ['nullable' => true,  'fk' => true,  'backfill' => false, 'default' => null],
        'users'                          => ['nullable' => false, 'fk' => true,  'backfill' => false, 'default' => '1'],
    ];
}

/** The pinned foreign-key name for a table's tenant column. All fifteen are collision-free. */
function mp_fk_name(string $table): string { return 'fk_' . $table . '_tenant'; }

/** The pinned tenant_id column shape for one table, derived from its rule above. */
function mp_tenant_id_shape(array $rule): array {
    return [
        'column_type' => 'int unsigned',
        'nullable'    => (bool)$rule['nullable'],
        'default'     => $rule['default'],
    ];
}

/**
 * audit_log's pinned INTERMEDIATE shape — this migration HALF-APPLIED, never drift.
 *
 * The migration backfills audit_log by landing the column as NULL DEFAULT 1 (every one of the 9,904
 * existing rows was 8 West's own activity, so the DEFAULT is measured fact) and then MODIFYing the
 * default to NULL for everything written afterwards. A run that aborts between those two statements
 * leaves exactly this shape, and the migration's own header directs the applier to treat it as
 * resume-here: the ADD COLUMN is skipped, the MODIFY (always re-run — idempotent) finishes the job.
 * Any OTHER unexpected shape on this column is still drift and still refuses.
 */
function mp_audit_intermediate_shape(): array {
    return ['column_type' => 'int unsigned', 'nullable' => true, 'default' => (string)MP_HOUSE_TENANT_ID];
}

/** Is a live audit_log.tenant_id column in the recognised half-applied shape? */
function mp_is_audit_intermediate(?array $live): bool {
    return $live !== null && mp_compare_column_shape('x', mp_audit_intermediate_shape(), $live) === [];
}

/**
 * Ruling R3's remembered-original-owner columns on agents. MEMORY, not live references (no FK on any
 * of them, on purpose): the id is the durable link while the row lives, the name copy is what
 * survives the client row's deletion — losing it is losing the ability to tell a human "this machine
 * belonged to Acme Dental", and the notification is R3's whole deliverable.
 */
function mp_expected_extra_columns(): array {
    return [
        'agents' => [
            'origin_tenant_id'   => ['column_type' => 'int unsigned', 'nullable' => true,  'default' => null],
            'origin_client_id'   => ['column_type' => 'int unsigned', 'nullable' => true,  'default' => null],
            'origin_client_name' => ['nullable' => false, 'default' => ''],
            'reclaimed_at'       => ['column_type' => 'datetime', 'nullable' => true, 'default' => null],
        ],
    ];
}

/**
 * The unique-index changes. These split three ways and must NOT be treated uniformly.
 *
 *   present=false : the single-column unique that must be GONE. Leaving uq_clients_name in place
 *                   would stop a second MSP from ever having a client named "Acme" — the constraint
 *                   would be enforcing 8 West's namespace on everybody.
 *   present=true  : the composite that replaces it, or a global unique that must SURVIVE untouched.
 *
 * Production has zero duplicate clients.name, users.username or scripts.name, so all three
 * conversions need no data reconciliation.
 *
 * The three that stay GLOBAL are load-bearing in the other direction: uniq_users_email is the whole
 * premise of the 2026-08-09 login-identity ruling (an identity unique across every MSP);
 * uq_users_suite_subject keeps one 8 West ID subject equal to one person; uq_agents_uid is minted by
 * the endpoint and must not collide across tenants. A migration that "helpfully" made any of them
 * composite would be a silent authentication defect, so their single-column shape is asserted here.
 *
 * NOTE the pre-existing naming inconsistency, preserved rather than tidied: uniq_users_email uses the
 * `uniq_` prefix where every other unique uses `uq_`. Renaming it is not this migration's business.
 */
function mp_expected_indexes(): array {
    $specs = [
        ['table' => 'tenants', 'index' => 'uq_tenants_slug',          'present' => true, 'unique' => true,
         'columns' => ['slug']],
        ['table' => 'clients', 'index' => 'uq_clients_name',          'present' => false],
        ['table' => 'clients', 'index' => 'uq_clients_tenant_name',   'present' => true, 'unique' => true,
         'columns' => ['tenant_id', 'name']],
        ['table' => 'users',   'index' => 'uq_users_username',        'present' => false],
        ['table' => 'users',   'index' => 'uq_users_tenant_username', 'present' => true, 'unique' => true,
         'columns' => ['tenant_id', 'username']],
        ['table' => 'scripts', 'index' => 'uq_scripts_name',          'present' => false],
        ['table' => 'scripts', 'index' => 'uq_scripts_tenant_name',   'present' => true, 'unique' => true,
         'columns' => ['tenant_id', 'name']],
        ['table' => 'users',   'index' => 'uniq_users_email',         'present' => true, 'unique' => true,
         'columns' => ['email']],
        ['table' => 'users',   'index' => 'uq_users_suite_subject',   'present' => true, 'unique' => true,
         'columns' => ['suite_subject']],
        ['table' => 'agents',  'index' => 'uq_agents_uid',            'present' => true, 'unique' => true,
         'columns' => ['agent_uid']],
        // The two real read-path indexes (see the migration header): the T-6 reclaim listing, and the
        // tenant-filtered audit feed on the one table in this set that actually grows.
        ['table' => 'agents',    'index' => 'idx_agents_origin_tenant', 'present' => true, 'unique' => false,
         'columns' => ['origin_tenant_id']],
        ['table' => 'audit_log', 'index' => 'idx_audit_tenant_created', 'present' => true, 'unique' => false,
         'columns' => ['tenant_id', 'created_at']],
        // agents' bare FK-support index (clients/users/scripts need none: their composite unique
        // carries tenant_id leftmost and satisfies the FK's index requirement).
        ['table' => 'agents', 'index' => 'idx_agents_tenant', 'present' => true, 'unique' => false,
         'columns' => ['tenant_id']],
    ];
    // The uniform idx_<table>_tenant FK-support indexes the migration declares by name, so the schema
    // never carries an auto-named index nobody chose.
    foreach (['alert_deliveries', 'automation_approval_decisions', 'automations', 'maintenance_windows',
              'patch_rollouts', 'policies', 'policy_assignments', 'script_schedules',
              'software_licenses', 'svc_outbox', 'tool_actions'] as $t) {
        $specs[] = ['table' => $t, 'index' => 'idx_' . $t . '_tenant', 'present' => true,
                    'unique' => false, 'columns' => ['tenant_id']];
    }
    return $specs;
}

/** Indexes reported in the snapshot for visibility but NOT asserted (see the header, item 3). */
function mp_reported_indexes(): array {
    return [['table' => 'policy_assignments', 'index' => 'uq_assign']];
}

/** The pinned spec for one table/index pair, or null when it carries no expectation. */
function mp_expected_index_spec(string $table, string $index): ?array {
    foreach (mp_expected_indexes() as $spec) {
        if ($spec['table'] === $table && $spec['index'] === $index) return $spec;
    }
    return null;
}

/** Every table this applier introspects, sorted and unique. */
function mp_tables_of_interest(): array {
    $t = array_keys(mp_expected_tenant_columns());
    $t[] = MP_MIG_TABLE;
    foreach (mp_expected_indexes() as $spec)  { $t[] = $spec['table']; }
    foreach (mp_reported_indexes() as $spec)  { $t[] = $spec['table']; }
    $t = array_values(array_unique($t));
    sort($t);
    return $t;
}

/**
 * Normalise a column type for comparison. MySQL 8.0.19+ dropped the display width from integer types
 * (INT UNSIGNED reports as `int unsigned`, not `int(10) unsigned`), but an older dump or a hand-built
 * test fixture can still carry one, and TINYINT(1) keeps its width — so strip the width only for the
 * integer families this applier actually compares.
 */
function mp_norm_type(string $t): string {
    $t = strtolower(trim($t));
    $t = (string)preg_replace('/\s+/', ' ', $t);
    return (string)preg_replace('/^(int|integer|bigint|mediumint|smallint)\(\d+\)/', '$1', $t);
}

/**
 * Compare one pinned column shape against a live introspection row; return human-safe mismatch
 * strings (never a value, never row data). Only the keys PRESENT in $exp are checked, so a shape can
 * pin exactly as much as the rulings decide and no more. Deterministic and side-effect free.
 */
function mp_compare_column_shape(string $label, array $exp, ?array $act): array {
    if ($act === null) return [$label . ' absent'];
    $m = [];
    if (array_key_exists('column_type', $exp) && $exp['column_type'] !== null) {
        if (mp_norm_type((string)($act['column_type'] ?? '')) !== mp_norm_type((string)$exp['column_type'])) {
            $m[] = $label . ' type mismatch';
        }
    }
    if (array_key_exists('nullable', $exp)) {
        if ((bool)($act['nullable'] ?? true) !== (bool)$exp['nullable']) $m[] = $label . ' nullability mismatch';
    }
    if (array_key_exists('default', $exp)) {
        $a = $act['default'] ?? null;
        $e = $exp['default'];
        $same = ($a === null && $e === null)
             || ($a !== null && $e !== null && strcasecmp((string)$a, (string)$e) === 0);
        if (!$same) $m[] = $label . ' default mismatch';
    }
    if (array_key_exists('extra', $exp)) {
        if (stripos((string)($act['extra'] ?? ''), (string)$exp['extra']) === false) $m[] = $label . ' extra mismatch';
    }
    return $m;
}

/**
 * Compare a pinned index spec against the live index (null when absent). Returns human-safe mismatch
 * strings. A present=false spec asserts ABSENCE — that is the half of the unique conversion which is
 * easy to forget and impossible to see from the new index alone.
 */
function mp_compare_index(array $spec, ?array $act): array {
    $label = 'index ' . $spec['index'] . ' on ' . $spec['table'];
    if (empty($spec['present'])) {
        return $act === null ? [] : [$label . ' still present'];
    }
    if ($act === null) return [$label . ' absent'];
    $m = [];
    if (array_key_exists('unique', $spec) && (bool)($act['unique'] ?? false) !== (bool)$spec['unique']) {
        $m[] = $label . ' uniqueness mismatch';
    }
    if (array_key_exists('columns', $spec)) {
        $want = array_map('strtolower', $spec['columns']);
        $got  = array_map('strtolower', (array)($act['columns'] ?? []));
        if ($want !== $got) $m[] = $label . ' column list mismatch';
    }
    return $m;
}

/** Trim an unbounded mismatch list to a fixed cap so the JSON, log and receipt stay bounded. */
function mp_bound_mismatches(array $m): array {
    $m = array_values($m);
    if (count($m) <= MP_MISMATCH_CAP) return $m;
    $out = array_slice($m, 0, MP_MISMATCH_CAP);
    $out[] = (count($m) - MP_MISMATCH_CAP) . ' further mismatches suppressed';
    return $out;
}

/* ─────────────────────────── pinned-payload handling ─────────────────────────── */

/** Extract the executable section (first "SET NAMES utf8mb4;" .. EOF) of a migration file's text. */
function mp_exec_section(string $sql): string {
    $pos = strpos($sql, MP_MIG_START_MARKER);
    if ($pos === false) return '';
    return substr($sql, $pos);
}

/** SHA-256 of the executable section (LF-normalized), for the compiled-in pin comparison. */
function mp_exec_section_sha(string $sql): string {
    $exec = mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    if ($exec === '') return '';
    return hash('sha256', $exec);
}

/**
 * Split the verified executable section into individual statements on the ";" terminator.
 *
 * COMMENT- AND STRING-AWARE, deliberately, where the 4A.4/6.1c appliers split on a regex. Those
 * migrations are short; this one is long and the house rule requires it to be written with block
 * comments throughout (so a phpMyAdmin paste cannot break on lost newlines). A single prose semicolon
 * at the end of a line INSIDE one of those comments — "the ALTER is instant; the default is the
 * point;" — would cut a regex split straight through a statement and hand PDO a fragment. That is a
 * fail-LOUD outcome rather than a silent one, but it is an entirely avoidable production abort on a
 * file that has already been reviewed and checksum-pinned. Output is identical to the regex for any
 * input the regex handled correctly. Pure.
 */
function mp_split_statements(string $execSection): array {
    $out = [];
    $buf = '';
    $quote = null;   // inside ' " or `
    $line  = false;  // inside a -- or # comment
    $block = false;  // inside a /* */ comment
    $n = strlen($execSection);
    for ($i = 0; $i < $n; $i++) {
        $ch   = $execSection[$i];
        $next = $i + 1 < $n ? $execSection[$i + 1] : '';
        if ($line) {
            $buf .= $ch;
            if ($ch === "\n") $line = false;
            continue;
        }
        if ($block) {
            $buf .= $ch;
            if ($ch === '*' && $next === '/') { $buf .= $next; $i++; $block = false; }
            continue;
        }
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\' && $next !== '') { $buf .= $next; $i++; continue; }
            if ($ch === $quote) $quote = null;
            continue;
        }
        if ($ch === '/' && $next === '*') { $buf .= '/*'; $i++; $block = true; continue; }
        if (($ch === '-' && $next === '-') || $ch === '#') { $buf .= $ch; $line = true; continue; }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $buf .= $ch; continue; }
        if ($ch === ';') {
            $t = trim($buf);
            if ($t !== '') $out[] = $t;
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $t = trim($buf);
    if ($t !== '') $out[] = $t;
    return $out;
}

/**
 * A comment-free, whitespace-collapsed copy of a statement, FOR CLASSIFICATION ONLY. The house rule
 * requires migrations to be written with block comments so a phpMyAdmin paste cannot break on lost
 * newlines, which means a pinned statement routinely OPENS with a block comment — and an anchored
 * `^ALTER` would then never match, silently demoting every statement to "unrecognised, always run"
 * and re-breaking the retry path this applier exists to fix. The ORIGINAL text is what gets executed;
 * this copy is only ever read.
 */
function mp_sql_for_analysis(string $stmt): string {
    $s = (string)preg_replace('#/\*.*?\*/#s', ' ', $stmt);
    $s = (string)preg_replace('/--[^\n]*/', ' ', $s);
    $s = (string)preg_replace('/\s+/', ' ', $s);
    return trim($s);
}

/**
 * Split an ALTER TABLE clause list on TOP-LEVEL commas only — the commas inside `(tenant_id, name)`
 * or `ENUM('a','b')` are part of a clause, not separators between clauses. Quote- and paren-aware.
 * Pure.
 */
function mp_split_top_level(string $s): array {
    $out = [];
    $buf = '';
    $depth = 0;
    $quote = null;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $ch = $s[$i];
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\' && $i + 1 < $n) { $buf .= $s[++$i]; continue; }
            if ($ch === $quote) $quote = null;
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $buf .= $ch; continue; }
        if ($ch === '(') { $depth++; $buf .= $ch; continue; }
        if ($ch === ')') { $depth--; $buf .= $ch; continue; }
        if ($ch === ',' && $depth === 0) { $out[] = trim($buf); $buf = ''; continue; }
        $buf .= $ch;
    }
    $out[] = trim($buf);
    return array_values(array_filter($out, static function ($x) { return $x !== ''; }));
}

/**
 * Classify ONE ALTER clause into the operation it declares. Order matters: `ADD CONSTRAINT … FOREIGN
 * KEY`, `ADD UNIQUE KEY` and `ADD PRIMARY KEY` all begin with ADD and would be misread as a column
 * named "constraint"/"unique"/"primary" if the plain ADD COLUMN pattern were tried first. Anything
 * unrecognised returns 'unknown', which makes its statement NEVER count as satisfied — so an
 * unfamiliar clause causes the statement to run (and fail loudly if it truly is a repeat) rather than
 * be silently skipped. Pure.
 */
function mp_classify_clause(string $c): array {
    if (preg_match('/^ADD\s+CONSTRAINT\s+`?([A-Za-z0-9_]+)`?\s+FOREIGN\s+KEY/i', $c, $m)) {
        return ['kind' => 'add_fk', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^DROP\s+FOREIGN\s+KEY\s+`?([A-Za-z0-9_]+)`?/i', $c, $m)) {
        return ['kind' => 'drop_fk', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^ADD\s+PRIMARY\s+KEY/i', $c) || preg_match('/^DROP\s+PRIMARY\s+KEY/i', $c)) {
        return ['kind' => 'unknown', 'name' => null];
    }
    if (preg_match('/^ADD\s+(?:CONSTRAINT\s+`?[A-Za-z0-9_]+`?\s+)?(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+`?([A-Za-z0-9_]+)`?/i', $c, $m)) {
        return ['kind' => 'add_index', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^ADD\s+UNIQUE\s+`?([A-Za-z0-9_]+)`?\s*\(/i', $c, $m)) {
        return ['kind' => 'add_index', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+`?([A-Za-z0-9_]+)`?/i', $c, $m)) {
        return ['kind' => 'drop_index', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^ADD\s+(?:COLUMN\s+)?`?([A-Za-z0-9_]+)`?\s+\S/i', $c, $m)) {
        return ['kind' => 'add_column', 'name' => strtolower($m[1])];
    }
    if (preg_match('/^MODIFY\s+(?:COLUMN\s+)?`?([A-Za-z0-9_]+)`?/i', $c, $m)) {
        return ['kind' => 'modify_column', 'name' => strtolower($m[1])];
    }
    return ['kind' => 'unknown', 'name' => null];
}

/**
 * Decompose one pinned statement into {kind, table, ops}. This is the whole basis of the skip
 * decision, so it reads structure only — it never rewrites, reorders or synthesises SQL. Pure.
 */
function mp_statement_ops(string $stmt): array {
    $s = mp_sql_for_analysis($stmt);
    if ($s === '') return ['kind' => 'empty', 'table' => null, 'ops' => []];
    if (preg_match('/^SET\s+/i', $s)) return ['kind' => 'session', 'table' => null, 'ops' => []];
    if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $s, $m)) {
        return ['kind' => 'create_table', 'table' => strtolower($m[1]), 'ops' => []];
    }
    if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?([A-Za-z0-9_]+)`?/i', $s, $m)) {
        return ['kind' => 'insert', 'table' => strtolower($m[1]), 'ops' => []];
    }
    if (preg_match('/^UPDATE\s+`?([A-Za-z0-9_]+)`?/i', $s, $m)) {
        return ['kind' => 'update', 'table' => strtolower($m[1]), 'ops' => []];
    }
    if (preg_match('/^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+(.+)$/is', $s, $m)) {
        $ops = [];
        foreach (mp_split_top_level($m[2]) as $clause) { $ops[] = mp_classify_clause($clause); }
        return ['kind' => 'alter', 'table' => strtolower($m[1]), 'ops' => $ops];
    }
    return ['kind' => 'other', 'table' => null, 'ops' => []];
}

/**
 * Is ONE declared operation already in place? $live is the introspection bundle (columns, indexes,
 * foreign keys). A tenant_id column counts as in place only when it matches its PINNED shape — a
 * column present in some other shape is drift, refused earlier, and must never be quietly skipped
 * over. Pure.
 */
function mp_op_satisfied(?string $table, array $op, array $live): bool {
    if ($table === null) return false;
    $rules = mp_expected_tenant_columns();
    switch ($op['kind']) {
        case 'add_column':
            $col = $live['columns'][$table][$op['name']] ?? null;
            if ($col === null) return false;
            if ($op['name'] === 'tenant_id' && isset($rules[$table])) {
                if (mp_compare_column_shape('c', mp_tenant_id_shape($rules[$table]), $col) === []) return true;
                // audit_log's half-applied backfill shape proves its ADD COLUMN ran; the MODIFY that
                // finishes the job always re-runs (never satisfied), so resume completes it.
                return $table === 'audit_log' && mp_is_audit_intermediate($col);
            }
            return true;
        case 'add_index':
            $idx = $live['indexes'][$table][$op['name']] ?? null;
            if ($idx === null) return false;
            $spec = mp_expected_index_spec($table, (string)$op['name']);
            if ($spec !== null && !empty($spec['present'])) return mp_compare_index($spec, $idx) === [];
            return true;
        case 'drop_index':
            return !isset($live['indexes'][$table][$op['name']]);
        case 'add_fk':
            return isset($live['fks_all'][$table][$op['name']]);
        case 'drop_fk':
            return !isset($live['fks_all'][$table][$op['name']]);
        default:
            // 'modify_column' and 'unknown' are never treated as satisfied. A MODIFY is idempotent in
            // MySQL (re-stating the same shape is a no-op rebuild), so running it again is safe and
            // cheap on these tiny tables; an unknown clause must not be skipped on a guess.
            return false;
    }
}

/**
 * What should be done with one pinned statement: 'run', 'skip', or 'mixed'.
 *
 *   empty          always skipped — a trailing block comment after the file's last semicolon is text,
 *                  not SQL, and handing it to the driver earns error 1065 "query was empty" on a
 *                  migration that was otherwise perfect.
 *   session/other  always run — `SET NAMES utf8mb4` and friends are free to repeat.
 *   create_table   skipped once the table exists (its shape is verified separately), which also
 *                  covers a migration that omitted IF NOT EXISTS.
 *   insert         skipped once the seeded house tenant row exists, so a plain INSERT (no ON
 *                  DUPLICATE KEY UPDATE) cannot fail a retry on the primary key.
 *   update         skipped once that table's rows all resolve — i.e. the backfill already happened.
 *                  This is also what stops a much later re-apply from re-stamping product-shipped
 *                  catalogue rows into the house tenant.
 *   alter          decided on the clauses that CREATE something (see below).
 *
 * AN ALTER IS JUDGED ON ITS ADDITIVE CLAUSES — add column, add index, add constraint. Those exist
 * only because the statement ran, so they are direct evidence of it. A `DROP INDEX` is not: an index
 * can be absent because the statement already ran, or because it was never there, and treating
 * absence as proof would misread a perfectly fresh table as half-migrated. So drops corroborate, they
 * do not decide; a statement with no additive clause at all falls back to judging its drops.
 *
 * 'mixed' — some ADDITIVE clauses of one ALTER in place and others not — is the case that must never
 * be papered over. Running the statement aborts on the duplicate column; skipping it silently
 * abandons the clauses that never landed. It is also not a state THIS migration can produce: MySQL 8
 * DDL is atomic, so a single ALTER TABLE on InnoDB either completes or rolls back entirely. A mixed
 * table therefore means something outside this migration touched it, which is the definition of
 * drift — so the applier stops and a human looks, exactly as it does for a column in an unpinned
 * shape. The recoverable partial state (whole statements applied, later ones not) is handled by
 * skipping, which is what the retry path actually needs.
 *
 * An unrecognised clause makes the statement ALWAYS run. Better a loud duplicate-object error on a
 * repeat than a clause nobody understood being silently skipped.
 * Pure.
 */
function mp_statement_status(array $info, array $live): string {
    $t = $info['table'];
    switch ($info['kind']) {
        case 'empty':
            return 'skip';
        case 'create_table':
            return ($t !== null && !empty($live['tables'][$t])) ? 'skip' : 'run';
        case 'insert':
            return ($t === MP_MIG_TABLE && !empty($live['seed_row_present'])) ? 'skip' : 'run';
        case 'update':
            if ($t === null) return 'run';
            $unresolved = $live['unresolved'][$t] ?? null;
            return ($unresolved !== null && $unresolved === 0) ? 'skip' : 'run';
        case 'alter':
            if ($info['ops'] === []) return 'run';
            $additive = [];
            foreach ($info['ops'] as $op) {
                if ($op['kind'] === 'unknown') return 'run';
                if (in_array($op['kind'], ['add_column', 'add_index', 'add_fk'], true)) $additive[] = $op;
            }
            $pool = $additive !== [] ? $additive : $info['ops'];
            $done = 0;
            foreach ($pool as $op) { if (mp_op_satisfied($t, $op, $live)) $done++; }
            if ($done === count($pool)) return 'skip';
            if ($done === 0) return 'run';
            // A part-applied set of additive clauses is drift; a part-applied set of drops is not
            // evidence of anything, so it simply runs and fails loudly if it truly is a repeat.
            return $additive !== [] ? 'mixed' : 'run';
        default:
            return 'run';
    }
}

/* ─────────────────────────── DB access ─────────────────────────── */

function mp_load_db_config(string $portalRoot): array {
    $cfgPath = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($cfgPath)) mp_fail('config.php not found under the portal root');
    /** @var array $cfg */
    $cfg = require $cfgPath;
    if (!is_array($cfg) || !isset($cfg['db']) || !is_array($cfg['db'])) mp_fail('config.php has no db section');
    foreach (['host', 'name', 'user', 'pass'] as $k) {
        if (!array_key_exists($k, $cfg['db'])) mp_fail('config.php db section is incomplete');
    }
    return $cfg['db'];
}

function mp_connect(array $d): PDO {
    $port = !empty($d['port']) ? ";port={$d['port']}" : '';
    $charset = $d['charset'] ?? 'utf8mb4';
    $dsn = "mysql:host={$d['host']}{$port};dbname={$d['name']};charset={$charset}";
    try {
        $pdo = new PDO($dsn, $d['user'], $d['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    } catch (Throwable $e) {
        mp_fail('database connection failed');
    }
    return $pdo;
}

function mp_db_name(array $d): string { return (string)($d['name'] ?? ''); }

function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}

/** Which of the tables of interest exist (name => true). */
function mp_actual_tables(PDO $pdo, string $schema): array {
    $tables = mp_tables_of_interest();
    $in = implode(',', array_fill(0, count($tables), '?'));
    $st = $pdo->prepare(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . $in . ')'
    );
    $st->execute(array_merge([$schema], $tables));
    $out = [];
    foreach ($st->fetchAll() as $r) { $out[strtolower((string)$r['TABLE_NAME'])] = true; }
    return $out;
}

/** Live columns for the tables of interest: table => column => shape. */
function mp_actual_columns(PDO $pdo, string $schema): array {
    $tables = mp_tables_of_interest();
    $in = implode(',', array_fill(0, count($tables), '?'));
    $st = $pdo->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . $in . ')'
    );
    $st->execute(array_merge([$schema], $tables));
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $t = strtolower((string)$r['TABLE_NAME']);
        $c = strtolower((string)$r['COLUMN_NAME']);
        $out[$t][$c] = [
            'data_type'   => strtolower((string)$r['DATA_TYPE']),
            'column_type' => strtolower((string)$r['COLUMN_TYPE']),
            'nullable'    => strcasecmp((string)$r['IS_NULLABLE'], 'YES') === 0,
            'default'     => $r['COLUMN_DEFAULT'] === null ? null : (string)$r['COLUMN_DEFAULT'],
            'extra'       => strtolower((string)($r['EXTRA'] ?? '')),
        ];
    }
    return $out;
}

/** Live indexes for the tables of interest: table => index => ['unique' => bool, 'columns' => [...]]. */
function mp_actual_indexes(PDO $pdo, string $schema): array {
    $tables = mp_tables_of_interest();
    $in = implode(',', array_fill(0, count($tables), '?'));
    $st = $pdo->prepare(
        'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . $in . ')
          ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
    );
    $st->execute(array_merge([$schema], $tables));
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $t = strtolower((string)$r['TABLE_NAME']);
        $i = strtolower((string)$r['INDEX_NAME']);
        if (!isset($out[$t][$i])) $out[$t][$i] = ['unique' => (int)$r['NON_UNIQUE'] === 0, 'columns' => []];
        $out[$t][$i]['columns'][] = strtolower((string)$r['COLUMN_NAME']);
    }
    return $out;
}

/**
 * Live foreign keys for the tables of interest, in two views:
 *   fks_all    table => name => true            (every FK, used by the skip decision)
 *   fks_tenant table => name => ['column','ref'] (only those REFERENCING tenants, used for acceptance)
 */
function mp_actual_fks(PDO $pdo, string $schema): array {
    $tables = mp_tables_of_interest();
    $in = implode(',', array_fill(0, count($tables), '?'));

    $all = [];
    $st = $pdo->prepare(
        'SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = ? AND CONSTRAINT_TYPE = \'FOREIGN KEY\' AND TABLE_NAME IN (' . $in . ')'
    );
    $st->execute(array_merge([$schema], $tables));
    foreach ($st->fetchAll() as $r) {
        $all[strtolower((string)$r['TABLE_NAME'])][strtolower((string)$r['CONSTRAINT_NAME'])] = true;
    }

    $tenant = [];
    $st2 = $pdo->prepare(
        'SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME
           FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ?
            AND TABLE_NAME IN (' . $in . ')'
    );
    $st2->execute(array_merge([$schema, $schema, MP_MIG_TABLE], $tables));
    foreach ($st2->fetchAll() as $r) {
        $tenant[strtolower((string)$r['TABLE_NAME'])][strtolower((string)$r['CONSTRAINT_NAME'])] = [
            'column' => strtolower((string)$r['COLUMN_NAME']),
            'ref'    => strtolower((string)$r['REFERENCED_COLUMN_NAME']),
        ];
    }
    return ['fks_all' => $all, 'fks_tenant' => $tenant];
}

function mp_row_count(PDO $pdo, string $table): int {
    // The table name is a compiled-in literal from this file, never caller input.
    $st = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
    return (int)$st->fetchColumn();
}

/** Does the seeded house tenant row exist, and is it active? Returns [present, statusOk]. */
function mp_tenant_seed_state(PDO $pdo, array $columns): array {
    $seed = mp_expected_tenants()['seed'];
    $hasStatus = isset($columns[MP_MIG_TABLE]['status']);
    $sql = $hasStatus
        ? 'SELECT status FROM `' . MP_MIG_TABLE . '` WHERE id = ?'
        : 'SELECT NULL FROM `' . MP_MIG_TABLE . '` WHERE id = ?';
    $st = $pdo->prepare($sql);
    $st->execute([(int)$seed['id']]);
    $row = $st->fetch();
    if ($row === false) return [false, false];
    if (!$hasStatus) return [true, false];
    return [true, strcasecmp((string)$row['status'], (string)$seed['status']) === 0];
}

/**
 * How many rows in each scoped table do NOT resolve to a tenant. Zero everywhere is the acceptance
 * criterion; a null entry means the column is not there yet.
 *
 * The rule differs by table because the rulings differ:
 *   NOT NULL tables       — a row is unresolved if its tenant_id names no row in `tenants`.
 *   backfilled catalogue  — NULL also counts as unresolved: `scripts` rows predate tenancy and belong
 *                           to 8 West, so leaving them NULL would publish them to every future MSP.
 *   product catalogue     — NULL is CORRECT and is not counted: ruling R4 keeps host isolation a
 *                           product-wide shared catalogue that every tenant gets.
 *
 * Note what this expression means on the day of the migration: exactly one tenant exists, so
 * "resolves to a tenant" and "resolves to tenant 1" are the same statement — the acceptance test the
 * task requires — while the same query stays truthful (orphan detection) once more tenants exist,
 * instead of turning into a false alarm the first time a second MSP is created.
 */
function mp_unresolved_counts(PDO $pdo, array $columns, bool $tenantsExist): array {
    $out = [];
    foreach (mp_expected_tenant_columns() as $table => $rule) {
        if (!isset($columns[$table]['tenant_id']) || !$tenantsExist) { $out[$table] = null; continue; }
        $orphan = 'tenant_id NOT IN (SELECT id FROM `' . MP_MIG_TABLE . '`)';
        $where  = (!$rule['nullable'] || !empty($rule['backfill']))
            ? '(tenant_id IS NULL OR ' . $orphan . ')'
            : '(tenant_id IS NOT NULL AND ' . $orphan . ')';
        // Both identifiers are compiled-in literals from this file, never caller input.
        $st = $pdo->query('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $where);
        $out[$table] = (int)$st->fetchColumn();
    }
    return $out;
}

/**
 * THE READ-ONLY SNAPSHOT — and the definition of acceptance.
 *
 * schema_ok is the FULL post-state, not a sample of it:
 *   * the `tenants` table exists with the pinned shape, and the house tenant row 1 is present and
 *     active;
 *   * all sixteen tables carry tenant_id with the exact pinned type, nullability and default — the
 *     NOT NULL ones NOT NULL, the two shared catalogues nullable;
 *   * every pinned foreign key to tenants(id) exists;
 *   * the three single-column uniques are GONE and their composites are present, and the three
 *     global uniques are untouched and still single-column;
 *   * every existing row in every scoped table resolves to a tenant.
 * Anything less is not acceptance and the applier says so, naming what differed and nothing else.
 *
 * The runner-facing fields keep their established meanings: table_exists is MP_MIG_TABLE;
 * column_exists means ALL sixteen tenant_id columns are present; column_ok means all present AND
 * exact; row_count is the tenants row count (1 after a correct apply, never 0 — do not apply the
 * 4A.4 "must be empty" rule to this id). column_drift / index_drift are the refusal signals: a
 * pinned object present in a shape nobody pinned, which a human reviews rather than an applier
 * guesses at.
 */
function mp_snapshot(PDO $pdo, string $schema): array {
    $tables  = mp_actual_tables($pdo, $schema);
    $columns = mp_actual_columns($pdo, $schema);
    $indexes = mp_actual_indexes($pdo, $schema);
    $fks     = mp_actual_fks($pdo, $schema);

    $tenantsExist = !empty($tables[MP_MIG_TABLE]);
    $mismatches = [];

    /* 1. The tenants table itself, its pinned columns, and the seeded house row. */
    $seedPresent = false;
    $tenantCount = null;
    if (!$tenantsExist) {
        $mismatches[] = MP_MIG_TABLE . ' table absent';
    } else {
        foreach (mp_expected_tenants()['columns'] as $col => $exp) {
            $mismatches = array_merge($mismatches, mp_compare_column_shape(
                MP_MIG_TABLE . '.' . $col, $exp, $columns[MP_MIG_TABLE][$col] ?? null
            ));
        }
        [$seedPresent, $seedActive] = mp_tenant_seed_state($pdo, $columns);
        if (!$seedPresent)     $mismatches[] = 'house tenant row ' . MP_HOUSE_TENANT_ID . ' absent';
        elseif (!$seedActive)  $mismatches[] = 'house tenant row ' . MP_HOUSE_TENANT_ID . ' is not active';
        $tenantCount = mp_row_count($pdo, MP_MIG_TABLE);
    }

    /* 2. The sixteen tenant_id columns, and their foreign keys. */
    $rules       = mp_expected_tenant_columns();
    $present     = 0;
    $exact       = 0;
    $columnDrift = false;
    foreach ($rules as $table => $rule) {
        if (empty($tables[$table])) { $mismatches[] = 'table ' . $table . ' absent'; continue; }
        $live = $columns[$table]['tenant_id'] ?? null;
        $m = mp_compare_column_shape($table . '.tenant_id', mp_tenant_id_shape($rule), $live);
        if ($live !== null) {
            $present++;
            if ($m === []) {
                $exact++;
            } elseif ($table === 'audit_log' && mp_is_audit_intermediate($live)) {
                // The recognised half-applied shape (ADD COLUMN … DEFAULT 1 ran, MODIFY … DEFAULT NULL
                // did not). A mismatch — schema_ok stays false — but RESUMABLE, never drift: the
                // migration's own header directs exactly this, and calling it drift would strand the
                // one abort window this file's two-statement backfill creates.
                $m = [$table . '.tenant_id is in the half-applied backfill shape (resumable)'];
            } else {
                $columnDrift = true;
            }
        }
        $mismatches = array_merge($mismatches, $m);

        if (!empty($rule['fk'])) {
            $name = mp_fk_name($table);
            $fk = $fks['fks_tenant'][$table][$name] ?? null;
            if ($fk === null) {
                $mismatches[] = 'foreign key ' . $name . ' absent';
            } elseif ($fk['column'] !== 'tenant_id' || $fk['ref'] !== 'id') {
                $mismatches[] = 'foreign key ' . $name . ' does not join tenant_id to ' . MP_MIG_TABLE . '.id';
            }
        } elseif (!empty($fks['fks_tenant'][$table])) {
            // The deliberate absence is ASSERTED, not merely tolerated (audit_log — see the header).
            // A hand-added FK here would silently become "the pinned state" the next time anyone
            // introspected, so it is named as drift for a human to review instead.
            $mismatches[] = 'table ' . $table . ' must carry no foreign key to ' . MP_MIG_TABLE
                . ' (found: ' . implode(',', array_keys($fks['fks_tenant'][$table])) . ')';
            $columnDrift = true;
        }
    }
    $total        = count($rules);
    $columnExists = $present === $total;
    $columnOk     = $exact === $total;

    /* 2b. Ruling R3's memory columns on agents — verified, because an unverified column is an
       unverified migration. Absent is resumable; present-in-the-wrong-shape is drift. */
    foreach (mp_expected_extra_columns() as $table => $cols) {
        if (empty($tables[$table])) continue;                  // already reported as a missing table
        foreach ($cols as $col => $exp) {
            $liveCol = $columns[$table][$col] ?? null;
            $m = mp_compare_column_shape($table . '.' . $col, $exp, $liveCol);
            if ($m !== [] && $liveCol !== null) $columnDrift = true;
            $mismatches = array_merge($mismatches, $m);
        }
    }

    /* 3. The unique-index conversions, in both directions. */
    $indexDrift = false;
    foreach (mp_expected_indexes() as $spec) {
        if (empty($tables[$spec['table']])) continue;          // already reported as a missing table
        $live = $indexes[$spec['table']][$spec['index']] ?? null;
        $m = mp_compare_index($spec, $live);
        if ($m !== [] && !empty($spec['present']) && $live !== null) $indexDrift = true;
        $mismatches = array_merge($mismatches, $m);
    }
    $indexOk = true;
    foreach (mp_expected_indexes() as $spec) {
        if (empty($tables[$spec['table']])) { $indexOk = false; continue; }
        if (mp_compare_index($spec, $indexes[$spec['table']][$spec['index']] ?? null) !== []) $indexOk = false;
    }

    /* 4. Row resolution. */
    $unresolved = mp_unresolved_counts($pdo, $columns, $tenantsExist);
    $unresolvedTotal = 0;
    $rowsOk = true;
    foreach ($unresolved as $table => $n) {
        if ($n === null) { $rowsOk = false; continue; }         // column absent — already reported
        if ($n > 0) {
            $rowsOk = false;
            $unresolvedTotal += $n;
            $mismatches[] = $table . ': ' . $n . ' rows do not resolve to a tenant';
        }
    }

    /* 5. Reported-only visibility (never an acceptance criterion — see the header, item 3). */
    $reported = [];
    foreach (mp_reported_indexes() as $spec) {
        $live = $indexes[$spec['table']][$spec['index']] ?? null;
        $reported[$spec['table'] . '.' . $spec['index']] = $live === null
            ? null
            : implode(',', $live['columns']);
    }
    $tenantFkNames = [];
    foreach ($fks['fks_tenant'] as $table => $named) {
        foreach (array_keys($named) as $name) { $tenantFkNames[] = $name; }
    }
    sort($tenantFkNames);

    return [
        'table_exists'      => $tenantsExist,
        'column_exists'     => $columnExists,
        'column_ok'         => $columnOk,
        'column_drift'      => $columnDrift,
        'index_ok'          => $indexOk,
        'index_drift'       => $indexDrift,
        // The single refusal signal the runner reads (pre_field drift): present-but-not-the-pin, in
        // either dimension. "Not applied yet" keeps this false, which is what lets a retry resume.
        'drift'             => $columnDrift || $indexDrift,
        'rows_ok'           => $rowsOk,
        'schema_ok'         => count($mismatches) === 0,
        'row_count'         => $tenantCount,
        'tenant_count'      => $tenantCount,
        'seed_row_present'  => $seedPresent,
        'tenant_columns'    => ['expected' => $total, 'present' => $present, 'exact' => $exact],
        'tenant_fks'        => $tenantFkNames,
        'unresolved_rows'   => $unresolvedTotal,
        'reported_indexes'  => $reported,
        'mismatches'        => mp_bound_mismatches($mismatches),
    ];
}

/** The introspection bundle the skip decision reads. Same queries, shaped for the pure functions. */
function mp_live_bundle(PDO $pdo, string $schema): array {
    $tables  = mp_actual_tables($pdo, $schema);
    $columns = mp_actual_columns($pdo, $schema);
    $indexes = mp_actual_indexes($pdo, $schema);
    $fks     = mp_actual_fks($pdo, $schema);
    $tenantsExist = !empty($tables[MP_MIG_TABLE]);
    $seedPresent = false;
    if ($tenantsExist) { [$seedPresent] = mp_tenant_seed_state($pdo, $columns); }
    return [
        'tables'           => $tables,
        'columns'          => $columns,
        'indexes'          => $indexes,
        'fks_all'          => $fks['fks_all'],
        'fks_tenant'       => $fks['fks_tenant'],
        'seed_row_present' => $seedPresent,
        'unresolved'       => mp_unresolved_counts($pdo, $columns, $tenantsExist),
    ];
}

/* ─────────────────────────── CLI ─────────────────────────── */

function mp_arg(array $argv, string $name): ?string {
    $i = array_search($name, $argv, true);
    if ($i === false || !isset($argv[$i + 1])) return null;
    return (string)$argv[$i + 1];
}

// A hermetic unit test may load this file for its PURE functions only by defining this constant first.
// It is deliberately a CONSTANT and not an environment variable: nothing an SSH client, receiver.conf, or
// the account profile can set may ever neuter the CLI.
if (defined('MP_P7T2_APPLIER_PURE_TESTS')) { return; }

$argv = $_SERVER['argv'] ?? [];
$sub  = $argv[1] ?? '';

if ($sub === 'introspect') {
    $portal = mp_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    $d = mp_load_db_config($portal);
    $pdo = mp_connect($d);
    mp_emit(['action' => 'introspect'] + mp_snapshot($pdo, mp_db_name($d)));
}

if ($sub === 'validate-manifest') {
    // DB-free strict validation of the migration package manifest (defense-in-depth; the payload is
    // independently pinned by the shell). Prints the 40-hex targetSha.
    if (!mp_pins_ready()) mp_fail('the compiled-in migration checksums are still placeholders: refused');
    $file = mp_arg($argv, '--manifest');
    if ($file === null || $file === '' || !is_file($file)) mp_fail('--manifest is required');
    $raw = file_get_contents($file);
    if ($raw === false) mp_fail('manifest unreadable');
    try {
        $m = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mp_fail('manifest is not valid JSON');
    }
    if (!is_array($m)) mp_fail('manifest is not an object');
    $req = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName',
            'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    foreach ($req as $k) { if (!array_key_exists($k, $m)) mp_fail("manifest missing key: $k"); }
    if ($m['kind'] !== 'milepost-migration-package') mp_fail('manifest kind mismatch');
    if ($m['schemaVersion'] !== '1.0.0')             mp_fail('manifest schemaVersion mismatch');
    if ($m['migrationId'] !== MP_MIG_ID)             mp_fail('manifest migrationId is not the allow-listed id');
    if (!preg_match('/^[0-9a-f]{40}$/', (string)$m['targetSha'])) mp_fail('manifest targetSha is not a 40-hex commit');
    if ($m['fullSha256'] !== MP_MIG_FULL_SHA256)     mp_fail('manifest fullSha256 does not match the pin');
    if ($m['execSha256'] !== MP_MIG_EXEC_SHA256)     mp_fail('manifest execSha256 does not match the pin');
    if ((string)$m['mode'] !== MP_MIG_MODE)          mp_fail('manifest mode is not the pinned regular-file mode');
    if (!is_int($m['sizeBytes']) || $m['sizeBytes'] <= 0) mp_fail('manifest sizeBytes is invalid');
    echo (string)$m['targetSha'], "\n";
    exit(0);
}

if ($sub === 'backup-defaults') {
    // Write a mode-0600 MySQL options file for mysqldump so the password NEVER reaches argv/ps/logs.
    // Prints ONLY the database name (not a credential) so the caller can pass it to mysqldump.
    $portal = mp_arg($argv, '--portal-root');
    $out    = mp_arg($argv, '--out');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($out === null || $out === '')       mp_fail('--out is required');
    $d = mp_load_db_config($portal);
    $q = static function (string $v): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
    };
    $lines = ["[client]", "host=" . $q((string)$d['host'])];
    if (!empty($d['port'])) $lines[] = "port=" . (int)$d['port'];
    $lines[] = "user=" . $q((string)$d['user']);
    $lines[] = "password=" . $q((string)$d['pass']);
    $lines[] = "[mysqldump]";
    $lines[] = "host=" . $q((string)$d['host']);
    if (!empty($d['port'])) $lines[] = "port=" . (int)$d['port'];
    $lines[] = "user=" . $q((string)$d['user']);
    $lines[] = "password=" . $q((string)$d['pass']);
    $old = umask(0077);
    $ok = @file_put_contents($out, implode("\n", $lines) . "\n");
    umask($old);
    if ($ok === false) mp_fail('could not write the backup options file');
    @chmod($out, 0600);
    echo (string)$d['name'], "\n";
    exit(0);
}

if ($sub === 'apply') {
    // NOTHING happens before the pin is verified — not a connection, not a read, not a lock.
    if (!mp_pins_ready()) mp_fail('the compiled-in migration checksums are still placeholders: refused');

    $portal = mp_arg($argv, '--portal-root');
    $file   = mp_arg($argv, '--migration-file');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($file === null || $file === '' || !is_file($file)) mp_fail('--migration-file is required');

    $sql = file_get_contents($file);
    if ($sql === false) mp_fail('migration payload unreadable');
    if (mp_exec_section_sha($sql) !== MP_MIG_EXEC_SHA256) {
        mp_fail('migration payload executable-section checksum mismatch: refused');
    }
    $statements = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql)));
    if (count($statements) === 0) mp_fail('migration payload contained no statements');

    $d = mp_load_db_config($portal);
    $pdo = mp_connect($d);
    $schema = mp_db_name($d);

    // Every ALTERed table is part of the portal base schema and must already exist. Refuse cleanly —
    // creating one here would be inventing schema this migration was never approved to invent.
    foreach (array_keys(mp_expected_tenant_columns()) as $table) {
        if (!mp_table_exists($pdo, $schema, $table)) {
            mp_fail('a table this migration alters is absent — the portal base schema must exist first');
        }
    }

    // PARTIAL-STATE AWARENESS. Introspect BEFORE executing anything.
    //   * drift (a pinned column or unique present in a shape nobody pinned) is refused for manual
    //     review — the runner refuses this earlier too; this is defense in depth;
    //   * an already-complete post-state executes NOTHING and reports success, so a re-run can never
    //     re-stamp catalogue rows or re-run a backfill;
    //   * otherwise each pinned statement runs unless its full effect is already in place.
    // No statement is ever invented or altered: the executed set is always a subset of the pinned,
    // checksum-verified artifact, in the order the artifact declares.
    $pre = mp_snapshot($pdo, $schema);
    if (!empty($pre['column_drift'])) {
        mp_fail('a tenant_id column exists but is not the pinned shape — manual review required');
    }
    if (!empty($pre['index_drift'])) {
        mp_fail('a pinned unique index exists with unexpected columns — manual review required');
    }
    if (!empty($pre['schema_ok'])) {
        mp_emit(['action' => 'apply', 'ok' => true, 'statements_run' => 0,
                 'statements_skipped' => count($statements)] + $pre);
    }

    $live = mp_live_bundle($pdo, $schema);
    $ran = 0;
    $skipped = 0;
    foreach ($statements as $i => $stmt) {
        $info = mp_statement_ops($stmt);
        $status = mp_statement_status($info, $live);
        if ($status === 'mixed') {
            // Refuse OUTSIDE the try: this is a drift refusal, not an execution failure, and it must
            // not be flattened into the generic message. Naming the statement index and table is
            // schema, not data.
            mp_fail('pinned statement ' . $i . ' for table ' . (string)$info['table']
                . ' is only partially in place — manual review required');
        }
        if ($status === 'skip') { $skipped++; continue; }
        try {
            $pdo->exec($stmt);
        } catch (Throwable $e) {
            mp_fail('migration execution failed at pinned statement ' . $i);
        }
        $ran++;
        // Re-read after each statement: the next one's decision must see what this one did. Sixteen
        // tiny tables make this cheap, and a stale bundle is how a partial apply turns into a
        // duplicate-column abort.
        $live = mp_live_bundle($pdo, $schema);
    }

    $snap = mp_snapshot($pdo, $schema);
    $counts = ['statements_run' => $ran, 'statements_skipped' => $skipped];
    if (!$snap['table_exists'] || !$snap['schema_ok']) {
        mp_emit(['action' => 'apply', 'ok' => false] + $counts + $snap);
    }
    mp_emit(['action' => 'apply', 'ok' => true] + $counts + $snap);
}

mp_fail('unknown subcommand');
