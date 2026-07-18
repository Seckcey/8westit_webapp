<?php
/**
 * Policy inheritance resolution (spec §4.2) — pure PHP, HostGator-safe (no recursive SQL).
 *
 * Inheritance order: global → client → site → group → device (device wins).
 * For one device we gather all ENABLED policy_assignments whose (scope_type, scope_id)
 * match its chain, deep-merge each policy's doc_json in that order (later overrides earlier;
 * within one scope level, higher `priority` wins; explicit `deny` arrays always accumulate
 * and win). The merged result's short hash becomes agents.policy_etag.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * Built-in defaults — the floor every device inherits before any assignment applies.
 * Mirrors the shape returned by /api/svc/agent_policy.php (`effective`).
 */
function policy_defaults(): array
{
    return [
        'metrics_interval_s' => 60,
        'allow_remote'       => true,
        'allowed_tools'      => [],
        'deny'               => [],
        'auto_approve_tiers' => ['read'],
        'max_blast_radius'   => 1,
    ];
}

/**
 * Recursive deep-merge of policy docs.
 *  - associative arrays merge key-by-key (later wins)
 *  - the special key `deny` is treated as a set and UNIONed (never overwritten)
 *  - lists (non-`deny`) and scalars are replaced wholesale by the later doc
 */
function policy_merge(array $base, array $over): array
{
    foreach ($over as $k => $v) {
        if ($k === 'deny') {
            $existing = isset($base['deny']) && is_array($base['deny']) ? $base['deny'] : [];
            $incoming = is_array($v) ? $v : [];
            $base['deny'] = array_values(array_unique(array_merge($existing, $incoming)));
            continue;
        }
        if (is_array($v) && isset($base[$k]) && is_array($base[$k])
            && policy_is_assoc($v) && policy_is_assoc($base[$k])) {
            $base[$k] = policy_merge($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

function policy_is_assoc(array $a): bool
{
    if ($a === []) return false;
    return array_keys($a) !== range(0, count($a) - 1);
}

/* ═══════════════════════════════════════════════════════════════════════════════════════════
 * Phase 1F.1 — pure, reusable inheritance core (no DB access; deterministic; testable hermetically).
 *
 * These functions are THE shared policy-inheritance mechanism (original capability 1.2) intended
 * for reuse by monitoring, patching, automation, security, and broader-device coverage. The
 * DB-coupled helpers below (policy_agent_chain / effective_policy_for_agent) are thin wrappers.
 *
 * DOCUMENTED SEMANTICS (reconciled with production behavior — none of this changed in 1F.1):
 *   precedence   device > group > site > client > platform defaults
 *                (applied as: defaults floor, then global → client → site → group → device,
 *                 later scopes overriding earlier — identical outcomes, single definition).
 *   missing key  = INHERIT: a scope that does not mention a key leaves the inherited value.
 *   explicit null= OVERRIDE-TO-NULL: `"key": null` in a later scope replaces the value with
 *                null (policy_merge replaces scalars wholesale). null is NOT "inherit".
 *   objects      = assoc arrays deep-merge key-by-key (partial nested overrides work).
 *   lists/scalars= replaced wholesale by the later scope.
 *   `deny`       = set-UNION across every contributing scope; an inherited deny can never be
 *                removed by a descendant (fail-closed containment).
 *   same scope   = multiple enabled assignments on one scope apply in ascending `priority`
 *                (higher priority number wins).
 *   missing/invalid ancestor = a chain slot that is NULL (device without a group; unlinked
 *                site) simply contributes nothing; resolution continues through the remaining
 *                scopes. An assignment pointing at a scope outside the device's own chain is
 *                never consulted — cross-client inheritance is structurally impossible because
 *                the scope list is built only from the device's own FK columns.
 *   fingerprint  policy_etag() = 'p-' + first 10 hex of sha256 over json_encode of the
 *                effective doc MINUS the server-only keys (`thresholds`, `patch_settings`).
 *                Deterministic for identical assignment inputs (merge order fixes key order).
 *                The canonicalization is deliberately UNCHANGED in 1F.1: altering it would
 *                rotate every stored agents.policy_etag and force a fleet-wide refetch.
 *   server-only  `thresholds` (alerting) and `patch_settings` (patch rings) never reach the
 *                agent payload (stripped in api/svc/agent_policy.php) and never affect the etag.
 * ═══════════════════════════════════════════════════════════════════════════════════════════ */

/**
 * Build the ordered scope list for one device from its own hierarchy row.
 * $chain: ['id'=>int, 'client_id'=>?int, 'site_id'=>?int, 'group_id'=>?int].
 * Returns a list of [scope_type, scope_id|null] from weakest to strongest:
 * global → client → site → group → device. NULL slots are skipped (missing-ancestor rule).
 */
function policy_scope_chain(array $chain): array
{
    $scopes = [['global', null]];
    if (!empty($chain['client_id'])) $scopes[] = ['client', (int)$chain['client_id']];
    if (!empty($chain['site_id']))   $scopes[] = ['site',   (int)$chain['site_id']];
    if (!empty($chain['group_id']))  $scopes[] = ['group',  (int)$chain['group_id']];
    $scopes[] = ['device', (int)($chain['id'] ?? 0)];
    return $scopes;
}

/** Canonical bucket key for an assignment scope ("client:7", "global:"). */
function policy_scope_key(string $type, ?int $id): string
{
    return $type . ':' . ($id === null ? '' : (string)$id);
}

/**
 * PURE resolver: fold the per-scope assignment docs over the defaults floor.
 *
 * $orderedScopes      list of [scope_type, scope_id|null] (from policy_scope_chain()).
 * $assignmentsByScope map of policy_scope_key() => list of ['priority'=>int, 'doc'=>array].
 *                     Entries for scopes NOT in $orderedScopes are ignored (isolation).
 * $defaults           the floor (null = policy_defaults()).
 *
 * Returns the effective policy array. Identical semantics to the historical inline walk.
 */
function policy_resolve(array $orderedScopes, array $assignmentsByScope, ?array $defaults = null): array
{
    $eff = $defaults ?? policy_defaults();
    foreach ($orderedScopes as [$type, $sid]) {
        $key = policy_scope_key((string)$type, $sid === null ? null : (int)$sid);
        if (empty($assignmentsByScope[$key])) continue;
        $entries = $assignmentsByScope[$key];
        usort($entries, static fn($a, $b) => ($a['priority'] ?? 100) <=> ($b['priority'] ?? 100));
        foreach ($entries as $entry) {
            $doc = isset($entry['doc']) && is_array($entry['doc']) ? $entry['doc'] : [];
            $eff = policy_merge($eff, $doc);
        }
    }
    return $eff;
}

/**
 * PURE resolver WITH PROVENANCE — same walk, same result, plus "which scope supplied each value".
 *
 * Provenance is computed by diffing the effective doc before/after each scope's merge, so it can
 * never disagree with policy_resolve(). Returns:
 *   ['effective' => array,
 *    'sources'   => map of dotted leaf path => [
 *        'scope'      => 'default' | 'global' | 'client' | 'site' | 'group' | 'device',
 *        'scope_id'   => int|null,
 *        'overridden' => bool   // true when an earlier scope (or the defaults) supplied a
 *                               // value for this path that the winning scope replaced/changed
 *    ]]
 * `deny` is reported as the single path 'deny' whose scope is the LAST contributor; its
 * 'contributors' key lists every scope that added members (union semantics).
 */
function policy_resolve_with_provenance(array $orderedScopes, array $assignmentsByScope, ?array $defaults = null): array
{
    $eff = $defaults ?? policy_defaults();
    $sources = [];
    foreach (policy_flatten_leaves($eff) as $path => $v) {
        $sources[$path] = ['scope' => 'default', 'scope_id' => null, 'overridden' => false];
    }
    if (isset($eff['deny'])) {
        $sources['deny']['contributors'] = ['default'];
    }

    foreach ($orderedScopes as [$type, $sid]) {
        $key = policy_scope_key((string)$type, $sid === null ? null : (int)$sid);
        if (empty($assignmentsByScope[$key])) continue;
        $entries = $assignmentsByScope[$key];
        usort($entries, static fn($a, $b) => ($a['priority'] ?? 100) <=> ($b['priority'] ?? 100));
        foreach ($entries as $entry) {
            $doc = isset($entry['doc']) && is_array($entry['doc']) ? $entry['doc'] : [];
            $before = $eff;
            $eff = policy_merge($eff, $doc);
            $beforeLeaves = policy_flatten_leaves($before);
            $afterLeaves  = policy_flatten_leaves($eff);
            foreach ($afterLeaves as $path => $val) {
                $had = array_key_exists($path, $beforeLeaves);
                if (!$had || $beforeLeaves[$path] !== $val) {
                    $prev = $sources[$path] ?? null;
                    $sources[$path] = [
                        'scope'      => (string)$type,
                        'scope_id'   => $sid === null ? null : (int)$sid,
                        'overridden' => $had,   // an earlier value existed and was changed
                    ];
                    if ($path === 'deny') {
                        $contrib = $prev['contributors'] ?? (isset($beforeLeaves['deny']) ? ['default'] : []);
                        $contrib[] = (string)$type;
                        $sources['deny']['contributors'] = array_values(array_unique($contrib));
                    }
                }
            }
        }
    }
    return ['effective' => $eff, 'sources' => $sources];
}

/**
 * Flatten a policy doc to dotted leaf paths. Assoc arrays recurse; lists and scalars are
 * leaves (matching merge semantics: lists/scalars replace wholesale, so they ARE the unit
 * of override). Values returned for comparison, JSON-encoded for list identity.
 */
function policy_flatten_leaves(array $doc, string $prefix = ''): array
{
    $out = [];
    foreach ($doc as $k => $v) {
        $path = $prefix === '' ? (string)$k : $prefix . '.' . $k;
        if (is_array($v) && policy_is_assoc($v)) {
            foreach (policy_flatten_leaves($v, $path) as $p => $vv) $out[$p] = $vv;
        } else {
            $out[$path] = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : $v;
        }
    }
    return $out;
}

/**
 * Load the agent's hierarchy chain (client_id, site_id, group_id, id) — tolerant of the
 * new columns being absent on a not-yet-migrated DB.
 */
function policy_agent_chain(int $agentId): ?array
{
    try {
        $stmt = db()->prepare('SELECT id, client_id, site_id, group_id FROM agents WHERE id = ?');
        $stmt->execute([$agentId]);
    } catch (Throwable $e) {
        // Pre-migration DB without site_id/group_id columns.
        $stmt = db()->prepare('SELECT id, client_id FROM agents WHERE id = ?');
        $stmt->execute([$agentId]);
        $r = $stmt->fetch();
        if (!$r) return null;
        $r['site_id'] = null;
        $r['group_id'] = null;
        return $r;
    }
    return $stmt->fetch() ?: null;
}

/**
 * Compute the effective policy for an agent by merging all matching enabled assignments.
 * Returns ['effective'=>array, 'etag'=>string].
 */
function effective_policy_for_agent(int $agentId): array
{
    $chain = policy_agent_chain($agentId);
    if (!$chain) {
        $eff = policy_defaults();
        return ['effective' => $eff, 'etag' => policy_etag($eff)];
    }

    // Ordered scope list from the device's OWN hierarchy row (missing slots skipped).
    $scopes = policy_scope_chain($chain);

    $byScope = policy_load_assignments();
    if ($byScope === null) {
        // Policy tables not migrated yet — return defaults.
        $eff = policy_defaults();
        return ['effective' => $eff, 'etag' => policy_etag($eff)];
    }

    // One shared, pure resolver — the same core the preview and tests use.
    $eff = policy_resolve($scopes, $byScope);

    // The etag drives the agent/backend policy refetch. `thresholds` (alerting) and `patch_settings`
    // (patch rings) are SERVER-SIDE concerns the agent never acts on, so exclude them from the etag —
    // editing an alert threshold or patch ring must not force every agent to re-pull its policy.
    $forEtag = $eff;
    unset($forEtag['thresholds'], $forEtag['patch_settings']);
    return ['effective' => $eff, 'etag' => policy_etag($forEtag)];
}

/**
 * Load every enabled assignment + its policy doc, bucketed by policy_scope_key().
 * Returns null when the policy tables are not migrated yet (callers fall back to defaults).
 * Shared by effective_policy_for_agent() and the admin effective-policy preview.
 */
function policy_load_assignments(): ?array
{
    try {
        $stmt = db()->query(
            'SELECT pa.scope_type, pa.scope_id, pa.priority, p.doc_json
               FROM policy_assignments pa
               JOIN policies p ON p.id = pa.policy_id
              WHERE pa.is_enabled = 1'
        );
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
    $byScope = [];
    foreach ($rows as $r) {
        $key = policy_scope_key((string)$r['scope_type'], $r['scope_id'] === null ? null : (int)$r['scope_id']);
        $doc = json_decode((string)$r['doc_json'], true);
        if (!is_array($doc)) $doc = [];
        $byScope[$key][] = ['priority' => (int)$r['priority'], 'doc' => $doc];
    }
    return $byScope;
}

/** Short, stable 12-char tag for an effective-policy array (fits agents.policy_etag CHAR(12)). */
function policy_etag(array $effective): string
{
    $canon = json_encode($effective, JSON_UNESCAPED_SLASHES);
    return 'p-' . substr(hash('sha256', (string)$canon), 0, 10);
}

/**
 * Recompute and persist agents.policy_etag for a single agent. Call this whenever any
 * assignment in the agent's chain changes so the backend knows to refetch. Returns the etag.
 * Tolerant of a pre-migration DB (no-op persist).
 */
function refresh_agent_policy_etag(int $agentId): string
{
    $res  = effective_policy_for_agent($agentId);
    $etag = $res['etag'];
    try {
        db()->prepare('UPDATE agents SET policy_etag = ? WHERE id = ?')->execute([$etag, $agentId]);
    } catch (Throwable $e) { /* column not present yet */ }
    return $etag;
}
