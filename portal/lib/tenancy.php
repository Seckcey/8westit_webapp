<?php
/**
 * Milepost — Phase 7 / T-1: the tenancy scoping seam.
 *
 * Design: docs/PHASE_7_T0_TENANCY_DECISIONS.md §5. Rollout: docs/PHASE_7_MULTITENANCY_ROLLOUT_PLAN.md.
 *
 * WHY THIS EXISTS. Milepost is single-tenant today and multi-MSP tomorrow. There are ~177 SQL
 * references to tenant-scoped tables across the portal. A single missing tenant predicate is a
 * cross-tenant disclosure that FAILS SILENTLY — the page renders, the query succeeds, the numbers
 * simply include rows they should not — and it is not recoverable by a rollback, because once data
 * has been shown to the wrong tenant it has been shown. Correctness therefore must NOT depend on 79
 * files each being right forever, including every file written after this project ends.
 *
 * So: one seam, a closed-world guard that fails the build outside it, and fail-closed on absence.
 *
 * BUILT WHILE EXACTLY ONE TENANT EXISTS, deliberately. A mistake today has zero blast radius —
 * there is no second tenant's data to leak — and that condition will never be true again.
 *
 * T-1 adds NO schema. There is no `tenant_id` column yet, so the seam cannot inject a predicate; what
 * it enforces today is that a scoped statement cannot run at all without a resolved tenant. T-2 adds
 * the columns and teaches this one function to filter, WITHOUT touching the call sites again — that
 * is the whole point of routing them through here first.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** The one tenant that exists today (8 West). T-2 replaces this with real rows in `tenants`. */
const MP_SINGLE_TENANT_ID = 1;

/** Raised when a scoped statement is attempted with no tenant in scope. Fail closed, loudly. */
class TenantScopeMissing extends RuntimeException {}

/** Raised when a statement touching NO scoped table is routed through the seam (see tenant_query). */
class TenantNotScoped extends LogicException {}

/**
 * The closed world: tables whose rows belong to exactly one tenant. Code-defined on purpose — the
 * repository guard reads this list, so adding a table here immediately extends the guard's reach.
 *
 * Deliberately ABSENT:
 *   - `service_nonces` — random anti-replay tokens. They describe nobody, so partitioning them per
 *     tenant would add a failure mode (a replay slipping a boundary) for no confidentiality benefit.
 *   - every table carrying `agent_id` or `client_id` (agents, jobs, alerts, inventory, audit_log,
 *     the metric tables, …). They reach a tenant through their parent, so the seam scopes them via
 *     the join. A second `tenant_id` on those would be a copy of the parent's value that can
 *     disagree with it — two sources of truth, which is the bug, not the fix.
 *
 * `scripts` and `tool_actions` are shared catalogues with tenant-owned rows (T-0 §3.4): a NULL
 * tenant means "ships with the product", a value means "owned by that tenant". They are listed here
 * because reading them still requires knowing who is asking.
 */
function tenant_scoped_tables(): array
{
    return [
        'alert_deliveries',
        'automation_approval_decisions',
        'automations',
        'clients',
        'maintenance_windows',
        'patch_rollouts',
        'policies',
        'policy_assignments',
        'script_schedules',
        'scripts',
        'software_licenses',
        'svc_outbox',
        'tool_actions',
        'users',
    ];
}

/**
 * Which tenant-scoped tables a SQL statement touches (PURE; sorted, unique, possibly empty).
 *
 * Used by the seam to refuse an unscoped statement, and by the repository guard to find raw SQL that
 * never reached the seam. Matching is on the table position of FROM / JOIN / INTO / UPDATE, so a
 * scoped NAME used as a column or inside a string is not a match — `SELECT users FROM agents` reads
 * the agents table, and mistaking it for the users table would make the guard cry wolf until someone
 * switched it off.
 */
function tenant_sql_scoped_tables(string $sql): array
{
    if ($sql === '') return [];
    // Strip single-quoted literals first: a table name mentioned inside a string is prose, not SQL.
    $stripped = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql);
    if ($stripped === null) $stripped = $sql;   // pathological pattern — fall back to the raw text

    $scoped = tenant_scoped_tables();
    $hits = [];
    if (preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([A-Za-z_][A-Za-z0-9_]*)`?/i', $stripped, $m)) {
        foreach ($m[1] as $name) {
            $name = strtolower($name);
            if (in_array($name, $scoped, true) && !in_array($name, $hits, true)) $hits[] = $name;
        }
    }
    sort($hits);
    return $hits;
}

/**
 * Which tenancy model is in force: 'single' (today) or 'pool' (after T-2). Malformed, absent or
 * unknown config means 'single', matching the fail-closed idiom used by every other gate here.
 *
 * T-2 OBLIGATION: once the `tenants` table exists, deploying pool schema while this still reads
 * 'single' would let the single-tenant fallback in tenant_resolve() answer "tenant 1" for a user who
 * has no tenant — handing 8 West's data to whoever asked. T-2 must add a startup assertion that the
 * mode matches the schema, and that assertion must fail closed.
 */
function tenant_mode(): string
{
    $t = cfg('tenancy', []);
    $mode = is_array($t) ? (string)($t['mode'] ?? 'single') : 'single';
    return $mode === 'pool' ? 'pool' : 'single';
}

/**
 * Resolve the acting tenant from a user row (PURE). Null means "no tenant", which the seam turns
 * into a refusal.
 *
 * In 'single' mode a logged-in user with no `tenant_id` resolves to the one tenant that exists —
 * today's users table has no such column, and this is what keeps behaviour byte-identical during
 * T-1. That fallback MUST NOT survive into 'pool' mode: there, a user without a tenant is a bug,
 * and answering "tenant 1" would silently disclose 8 West's data to them.
 */
function tenant_resolve(?array $user, string $mode): ?int
{
    if ($user === null) return null;
    if ($mode !== 'single' && $mode !== 'pool') return null;   // unknown mode: refuse everything

    if (array_key_exists('tenant_id', $user)) {
        $raw = $user['tenant_id'];
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', $raw))) return null;
        $id = (int)$raw;
        return $id > 0 ? $id : null;
    }
    return $mode === 'single' ? MP_SINGLE_TENANT_ID : null;
}

/**
 * The acting tenant for this request, or null. Reads the session user via auth.php's current_user()
 * when that is loaded; the function-exists check keeps this lib hermetically testable and mirrors
 * how the rest of portal/lib avoids hard-wiring the auth layer.
 */
function tenant_current(): ?int
{
    $user = function_exists('current_user') ? current_user() : null;
    return tenant_resolve(is_array($user) ? $user : null, tenant_mode());
}

/** The acting tenant, or refuse. Use where a caller genuinely cannot proceed without one. */
function tenant_require(): int
{
    $id = tenant_current();
    if ($id === null) throw new TenantScopeMissing('no tenant in scope');
    return $id;
}

/**
 * THE SEAM. Every read and write against a tenant-scoped table goes through here.
 *
 * Refuses — before touching the database — when no tenant is in scope. That refusal is the whole
 * point: a forgotten scope must yield an empty screen (loud, obvious, reported in minutes) rather
 * than everyone's data (silent, invisible, indefinite).
 *
 * It also refuses a statement that touches NO scoped table. That is not pedantry: the guard treats
 * "went through the seam" as evidence a statement is scoped, so letting unscoped SQL through here
 * would launder it and make the evidence worthless.
 *
 * @param ?int $tenantId Explicit tenant, or null to resolve from the session. Passing an explicit id
 *                       is for callers that already resolved one (and for tests); it never widens
 *                       scope, because T-2's predicate is built from whatever value lands here.
 */
function tenant_query(PDO $pdo, string $sql, array $params = [], ?int $tenantId = null): PDOStatement
{
    $st = tenant_prepare($pdo, $sql, $tenantId);
    $st->execute($params);
    return $st;
}

/**
 * The same gate, returning the statement UNEXECUTED.
 *
 * Exists because most call sites are `$st = db()->prepare($sql); … $st->execute($p);` — two
 * statements, often far apart, sometimes with the execute inside a loop or a conditional. Folding
 * those into tenant_query() by hand across 146 sites is exactly where a migration introduces its
 * bugs. With this, each one is a single-token change that cannot alter control flow, and the
 * refusal still happens before the driver is touched.
 */
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
{
    $touches = tenant_sql_scoped_tables($sql);
    if ($touches === []) {
        throw new TenantNotScoped('the tenancy seam received a statement touching no tenant-scoped table');
    }
    $tenantId = $tenantId ?? tenant_current();
    if ($tenantId === null || $tenantId <= 0) {
        throw new TenantScopeMissing('refusing to run a scoped statement with no tenant: ' . implode(',', $touches));
    }

    // T-2 INSERTS THE PREDICATE HERE. Today there is no `tenant_id` column to filter on, and the
    // single tenant owns every row, so preparing the statement unmodified is correct AND identical
    // to current behaviour. What is already enforced is the part that cannot be retrofitted cheaply:
    // nothing reaches these tables without a resolved tenant, and every call site is routed here.
    return $pdo->prepare($sql);
}
