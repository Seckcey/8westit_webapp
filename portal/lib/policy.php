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
 * This is the canonical shape of an `effective` policy doc.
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
 *                (higher priority number wins); EQUAL priorities resolve by assignment id
 *                (creation order — policy_load_assignments ORDER BY pins it; the pure resolver
 *                preserves its caller-supplied input order for ties via stable usort).
 *   missing/invalid ancestor = a chain slot that is NULL (device without a group; unlinked
 *                site) simply contributes nothing; resolution continues through the remaining
 *                scopes. An assignment pointing at a scope outside the device's own chain is
 *                never consulted — cross-client inheritance is structurally impossible because
 *                the scope list is built only from the device's own FK columns.
 *   fingerprint  policy_etag() = 'p-' + first 10 hex of sha256 over json_encode of the
 *                effective doc MINUS the server-only keys (`thresholds`, `patch_settings`,
 *                `alert_dependency`).
 *                Deterministic for identical assignment inputs (merge order fixes key order).
 *                The canonicalization is deliberately UNCHANGED in 1F.1: altering it would
 *                rotate every stored agents.policy_etag and force a fleet-wide refetch.
 *   server-only  `thresholds` (alerting), `patch_settings` (patch rings), and `alert_dependency`
 *                (notification suppression) never reach an agent (heartbeat.php hands out only
 *                specific sanitized directive keys; the full-doc endpoint api/svc/agent_policy.php
 *                was retired 2026-08-09) and never affect the etag (policy_agent_etag() is the
 *                single seam for that exclusion).
 *   provenance   is VALUE provenance (diff-based, so it can never disagree with the resolved
 *                result): a scope that explicitly sets a key to the value it already inherits
 *                is NOT credited — the earlier source keeps the attribution.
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
    // The device rung requires a real id — a malformed chain must not emit ['device', 0], which a
    // (never-creatable, but defense-in-depth) device:0 assignment row could otherwise match.
    if ((int)($chain['id'] ?? 0) > 0) $scopes[] = ['device', (int)$chain['id']];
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
    // deny contributors list only ever names scopes that actually ADDED members (the defaults
    // count only when they ship a non-empty deny).
    $denyContrib = (isset($eff['deny']) && is_array($eff['deny']) && $eff['deny'] !== []) ? ['default'] : [];
    if (isset($eff['deny'])) $sources['deny']['contributors'] = $denyContrib;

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
                    $sources[$path] = [
                        'scope'      => (string)$type,
                        'scope_id'   => $sid === null ? null : (int)$sid,
                        'overridden' => $had,   // an earlier value existed and was changed
                    ];
                    if ($path === 'deny') {
                        $denyContrib[] = (string)$type;
                        $denyContrib = array_values(array_unique($denyContrib));
                    }
                }
            }
            // Prune leaf paths that no longer exist (an assoc subtree replaced by a list/scalar
            // deletes its nested leaves) — a stale sources entry would be a phantom for consumers.
            $sources = array_intersect_key($sources, $afterLeaves);
        }
    }
    if (isset($sources['deny'])) $sources['deny']['contributors'] = $denyContrib;
    return ['effective' => $eff, 'sources' => $sources];
}

/**
 * Flatten a policy doc to dotted leaf paths. Assoc arrays recurse; lists and scalars are
 * leaves (matching merge semantics: lists/scalars replace wholesale, so they ARE the unit
 * of override). List leaves are TYPE-TAGGED with a sentinel so a scalar STRING that happens
 * to equal a JSON-encoded list (e.g. the string '[]' vs the list []) can never compare equal
 * to it — without the tag, such a type-changing override would be invisible to provenance.
 * Display callers strip the sentinel via policy_leaf_display().
 */
const MP_POLICY_LIST_TAG = "\x00mpL\x00";

function policy_flatten_leaves(array $doc, string $prefix = ''): array
{
    $out = [];
    foreach ($doc as $k => $v) {
        $path = $prefix === '' ? (string)$k : $prefix . '.' . $k;
        if (is_array($v) && policy_is_assoc($v)) {
            foreach (policy_flatten_leaves($v, $path) as $p => $vv) $out[$p] = $vv;
        } else {
            $out[$path] = is_array($v)
                ? MP_POLICY_LIST_TAG . json_encode($v, JSON_UNESCAPED_SLASHES)
                : $v;
        }
    }
    return $out;
}

/** Human-displayable form of a flattened leaf value (strips the list sentinel). */
function policy_leaf_display(string|int|float|bool|null $leaf): string
{
    if (is_string($leaf) && strncmp($leaf, MP_POLICY_LIST_TAG, strlen(MP_POLICY_LIST_TAG)) === 0) {
        return substr($leaf, strlen(MP_POLICY_LIST_TAG));
    }
    if ($leaf === null)  return 'null (explicitly cleared)';
    if ($leaf === true)  return 'true';
    if ($leaf === false) return 'false';
    return (string)$leaf;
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
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal is not a missing column
    catch (Throwable $e) {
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
        return ['effective' => $eff, 'etag' => policy_agent_etag($eff)];
    }

    // Ordered scope list from the device's OWN hierarchy row (missing slots skipped).
    $scopes = policy_scope_chain($chain);

    $byScope = policy_load_assignments();
    if ($byScope === null) {
        // Policy tables not migrated yet — return defaults.
        $eff = policy_defaults();
        return ['effective' => $eff, 'etag' => policy_agent_etag($eff)];
    }

    // One shared, pure resolver — the same core the preview and tests use.
    $eff = policy_resolve($scopes, $byScope);

    return ['effective' => $eff, 'etag' => policy_agent_etag($eff)];
}

/**
 * Phase 2.1 — sanitize a policy doc's `monitor_services` value into the clean Windows-service
 * watch list the heartbeat advertises to the agent. TOLERANT (this is the read/serve side): a
 * non-list or absent value is [], invalid entries are dropped, each name is trimmed, stripped to
 * the metrics-instance charset [A-Za-z0-9 :._-] and capped at 64 chars, duplicates collapse
 * case-insensitively, and the list is capped at 32 — mirroring the agent's own ServiceWatch
 * parsing and the metrics-ingest charset, so name → instance survives the round trip
 * byte-for-byte. (The AUTHORING side is strict instead: policy_validate_doc() rejects invalid
 * entries outright so an admin sees the mistake.)
 */
function mp_monitor_services_sanitize($value): array
{
    if (!is_array($value)) return [];
    $out = [];
    $seen = [];
    foreach ($value as $item) {
        if (count($out) >= 32) break;
        if (!is_string($item)) continue;
        $name = trim(mb_substr(preg_replace('/[^A-Za-z0-9 :._\-]/', '', $item), 0, 64));
        if ($name === '') continue;
        $lk = strtolower($name);
        if (isset($seen[$lk])) continue;
        $seen[$lk] = true;
        $out[] = $name;
    }
    return $out;
}

/** Smarter Alerts v1 — tolerant process watch-list serving, canonicalized without .exe. */
function mp_monitor_processes_sanitize($value): array
{
    if (!is_array($value)) return [];
    $out = [];
    $seen = [];
    foreach ($value as $item) {
        if (count($out) >= 32) break;
        if (!is_string($item)) continue;
        $name = preg_replace('/\.exe$/i', '', trim($item));
        $name = trim(mb_substr(preg_replace('/[^A-Za-z0-9 ._\-]/', '', $name), 0, 64));
        if ($name === '') continue;
        $lk = strtolower($name);
        if (isset($seen[$lk])) continue;
        $seen[$lk] = true;
        $out[] = $name;
    }
    return $out;
}

/**
 * Smarter Alerts v1 — Event Log burst sensing is ON unless an effective policy explicitly turns
 * it off. The logs and event payload stay fixed/device-local; policy may only set cadence or off.
 */
function mp_monitor_event_logs_sanitize($value): array
{
    $enabled = true;
    $interval = 5;
    if (is_array($value)) {
        if (array_key_exists('enabled', $value) && is_bool($value['enabled'])) $enabled = $value['enabled'];
        $raw = $value['interval_minutes'] ?? 5;
        if (is_int($raw) || is_numeric($raw)) $interval = (int)$raw;
    }
    return [
        'enabled' => $enabled,
        'interval_minutes' => max(1, min(60, $interval)),
        'logs' => ['System', 'Application'],
    ];
}

/**
 * Phase 6.1a — sanitize a policy doc's `sensor_av_posture` value into the directive the heartbeat
 * advertises to the agent: ['enabled' => true, 'interval_minutes' => N]. TOLERANT (this is the
 * read/serve side): a non-array, malformed, disabled, or absent value is [] — and [] means the
 * directive is OMITTED from the heartbeat entirely (DEFAULT-OFF by omission: byte-identical agent
 * behavior, exactly like 2.1). interval_minutes defaults to 15 and clamps to 5–1440, mirroring the
 * agent's own AvPosture.ParseDirective. (The AUTHORING side is strict instead:
 * policy_validate_doc() refuses unknown sub-keys outright so an admin sees the mistake.)
 */
function mp_sensor_av_posture_sanitize($value): array
{
    if (!is_array($value) || empty($value['enabled'])) return [];
    $iv = $value['interval_minutes'] ?? 15;
    $iv = is_int($iv) ? $iv : (is_numeric($iv) ? (int)$iv : 15);
    return ['enabled' => true, 'interval_minutes' => max(5, min(1440, $iv))];
}

/**
 * Phase 6.1b — sanitize a policy doc's `sensor_rw_canary` value into the ransomware-canary
 * directive the heartbeat advertises to the agent: ['enabled' => true, 'interval_minutes' => N].
 * TOLERANT (read/serve side), the exact mp_sensor_av_posture_sanitize shape: a non-array,
 * malformed, disabled, or absent value is [] — and [] means the directive is OMITTED from the
 * heartbeat entirely (DEFAULT-OFF by omission: byte-identical agent behavior; the agent plants
 * nothing and samples nothing). interval_minutes defaults to 5 and clamps to 1–60 — the canary
 * check is cheap (hash a handful of small files) and the design promises a trip lands inside one
 * sensor interval, so the cadence band sits far below the AV sensor's. (The AUTHORING side is
 * strict instead: policy_validate_doc() refuses unknown sub-keys outright.) SENSING ONLY — this
 * directive can never carry a response action (design §8; pinned by the 6.1b repo guard).
 */
function mp_sensor_rw_canary_sanitize($value): array
{
    if (!is_array($value) || empty($value['enabled'])) return [];
    $iv = $value['interval_minutes'] ?? 5;
    $iv = is_int($iv) ? $iv : (is_numeric($iv) ? (int)$iv : 5);
    return ['enabled' => true, 'interval_minutes' => max(1, min(60, $iv))];
}

/**
 * Phase 6.2b — sanitize a policy doc's `sensor_usb_storage` value into the USB-storage-presence
 * directive the heartbeat advertises to the agent: ['enabled' => true, 'interval_minutes' => N].
 * TOLERANT (read/serve side), the exact mp_sensor_av_posture_sanitize shape: a non-array,
 * malformed, disabled, or absent value is [] — and [] means the directive is OMITTED from the
 * heartbeat entirely (DEFAULT-OFF by omission: byte-identical agent behavior; the agent samples
 * nothing). interval_minutes defaults to 15 and clamps to 5–1440, mirroring the agent's own
 * UsbStorage defaults. (The AUTHORING side is strict instead: policy_validate_doc() refuses
 * unknown sub-keys outright.) SENSING ONLY — this directive can never carry a response action.
 */
function mp_sensor_usb_storage_sanitize($value): array
{
    if (!is_array($value) || empty($value['enabled'])) return [];
    $iv = $value['interval_minutes'] ?? 15;
    $iv = is_int($iv) ? $iv : (is_numeric($iv) ? (int)$iv : 15);
    return ['enabled' => true, 'interval_minutes' => max(5, min(1440, $iv))];
}

/**
 * The agent-facing fingerprint: policy_etag() over the effective doc MINUS the server-only keys.
 * `thresholds` (alerting), `patch_settings` (patch rings), and `alert_dependency` (notification
 * suppression, Phase 2.3 slice 3) are SERVER-SIDE concerns the agent never acts on — excluding
 * them means editing an alert threshold, patch ring, or gateway mapping never forces the fleet to
 * re-pull policy. This is the SINGLE seam for that exclusion (wrapper + preview + tests all route
 * through it). Since api/svc/agent_policy.php's retirement (2026-08-09) no channel serves the full
 * effective doc to a machine, so this etag strip is the whole server-only contract.
 */
function policy_agent_etag(array $effective): string
{
    unset($effective['thresholds'], $effective['patch_settings'], $effective['alert_dependency']);
    return policy_etag($effective);
}

/**
 * Load every enabled assignment + its policy doc, bucketed by policy_scope_key().
 * Returns null when the policy tables are not migrated yet (callers fall back to defaults).
 * Shared by effective_policy_for_agent() and the admin effective-policy preview.
 */
function policy_load_assignments(bool $forUpdate = false): ?array
{
    try {
        // ORDER BY pa.id pins equal-priority ties to creation order — without it, a tie's winner
        // would depend on the query plan's row order (stable usort preserves input order for ties).
        $tid = tenant_require();
        $stmt = tenant_query(db(),
            'SELECT pa.id AS assignment_id, pa.scope_type, pa.scope_id, pa.priority, p.doc_json
               FROM policy_assignments pa
               JOIN policies p ON p.id = pa.policy_id AND p.tenant_id = ?
              WHERE pa.is_enabled = 1 AND pa.tenant_id = ?
              ORDER BY pa.id' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$tid, $tid]
        );
        $rows = $stmt->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        // A refusal must never read as "no assignments": callers fall back to policy_defaults(),
        // which would hand back DEFAULT POLICY FOR EVERY DEVICE with no error and no empty screen —
        // the exact swallow tenancy.php's refusal log warns about.
        throw $e;
    } catch (Throwable $e) {
        return null;
    }
    return policy_bucket_rows($rows);
}

/**
 * PURE row→bucket step (extracted so it is hermetically testable): NULL scope_id buckets under
 * "type:" (global form), integers under "type:<id>"; invalid/non-object doc_json becomes {}.
 */
function policy_bucket_rows(array $rows): array
{
    $byScope = [];
    foreach ($rows as $r) {
        $key = policy_scope_key((string)$r['scope_type'], $r['scope_id'] === null ? null : (int)$r['scope_id']);
        $doc = json_decode((string)$r['doc_json'], true);
        if (!is_array($doc)) $doc = [];
        $entry = ['priority' => (int)($r['priority'] ?? 100), 'doc' => $doc];
        // Read-only identity lets a preview omit its own assignment without matching document values.
        if (isset($r['assignment_id'])) $entry['assignment_id'] = (int)$r['assignment_id'];
        $byScope[$key][] = $entry;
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
        // T-SR remediation round 2: belt to policy_agents_for_scope()'s braces. Even with a scoped
        // fan-out, this write must not be able to touch a device outside the acting tenant.
        // `agents` is an inheriting table, so the predicate is explicit. Safe on the service path:
        // verify_agent.php tenant_bind()s the DEVICE's own tenant before it calls this.
        db()->prepare('UPDATE agents SET policy_etag = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$etag, $agentId, tenant_require()]);
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal is not a missing column
    catch (Throwable $e) { /* column not present yet */ }
    return $etag;
}
