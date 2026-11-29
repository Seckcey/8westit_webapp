<?php
/** The base and overridden roles covered by one human Assistant approval. */
declare(strict_types=1);

const MP_ASSISTANT_ROUTING_FIELDS = ['provider', 'model', 'tenant_ai_effort', 'tenant_ai_auth', 'tenant_ai_role_revision'];
const MP_ASSISTANT_ROUTING_SLOT = ['provider', 'model', 'auth', 'effort'];
const MP_ASSISTANT_ROUTING_MAX_BYTES = 4000;

/** Probe schema metadata only. A probe error must roll back an approval, just like a failed insert. */
function ai_assistant_routing_table(PDO $pdo): bool
{
    $stmt = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?")
        : $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    if (!$stmt->execute(['assistant_approval_routing'])) throw new RuntimeException('Assistant routing schema unavailable.');
    return $stmt->fetchColumn() !== false;
}

/** PURE. Project only the routing fields out of the material and the signed role reads used for that decision. */
function ai_assistant_routing_snapshot(array $material, array $roles): ?array
{
    $snapshot = ['v' => 1, 'material' => array_intersect_key($material, array_flip(MP_ASSISTANT_ROUTING_FIELDS)), 'roles' => []];
    foreach ($roles as $role => $entry) {
        if (!is_array($entry)) return null;
        $snapshot['roles'][$role] = array_intersect_key($entry, array_flip(MP_ASSISTANT_ROUTING_SLOT));
    }
    return ai_assistant_routing_valid($snapshot) ? $snapshot : null;
}

/** Give a stored base the same slot fields as a role. Version 1 omitted auth and always used an API key. */
function ai_assistant_routing_base_slot(array $material): array
{
    return ['provider' => $material['provider'] ?? null, 'model' => $material['model'] ?? null,
        'auth' => array_key_exists('tenant_ai_auth', $material) ? $material['tenant_ai_auth'] : 'api_key',
        'effort' => $material['tenant_ai_effort'] ?? null];
}

function ai_assistant_routing_slot_valid(array $slot): bool
{
    return in_array($slot['provider'] ?? null, WESTY_TENANT_AI_PROVIDERS, true)
        && westy_tenant_ai_model_id($slot['provider'], $slot['model'] ?? null)
        && in_array($slot['auth'] ?? null, WESTY_TENANT_AI_AUTH_MODES, true)
        && is_string($slot['effort'] ?? null) && preg_match('/\A[a-z0-9_-]{0,24}\z/D', $slot['effort']) === 1;
}

/** PURE. All permitted strings are bounded ASCII. The role map is an object in storage, including when empty. */
function ai_assistant_routing_valid(mixed $snapshot): bool
{
    if (!is_array($snapshot) || count($snapshot) !== 3 || ($snapshot['v'] ?? null) !== 1
        || !is_array($snapshot['material'] ?? null) || !is_array($snapshot['roles'] ?? null)) return false;
    $material = $snapshot['material'];
    $roles = $snapshot['roles'];
    if (array_diff_key($material, array_flip(MP_ASSISTANT_ROUTING_FIELDS))
        || !ai_assistant_routing_slot_valid(ai_assistant_routing_base_slot($material))) return false;
    $hasRevision = array_key_exists('tenant_ai_role_revision', $material);
    if ($hasRevision !== ($roles !== [])
        || ($hasRevision && (!is_int($material['tenant_ai_role_revision']) || $material['tenant_ai_role_revision'] < 1))) return false;
    foreach ($roles as $role => $slot) {
        if (!westy_tenant_ai_role($role) || $role === 'l1_tech' || !is_array($slot) || count($slot) !== 4
            || !ai_assistant_routing_slot_valid($slot)) return false;
    }
    return true;
}

/** The decision itself supplies tenant_id and must belong to the bound tenant's Assistant. */
function ai_assistant_routing_write(PDO $pdo, int $decisionId, array $snapshot): void
{
    $tenantId = tenant_require();
    if (!ai_assistant_routing_valid($snapshot)) throw new UnexpectedValueException('Invalid Assistant routing snapshot.');
    $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
    if (strlen($json) > MP_ASSISTANT_ROUTING_MAX_BYTES) throw new LengthException('Assistant routing snapshot too large.');
    $insert = tenant_prepare($pdo, "INSERT INTO assistant_approval_routing (decision_id, tenant_id, routing_json)
        SELECT d.id, d.tenant_id, ? FROM automation_approval_decisions d
        WHERE d.id=? AND d.tenant_id=? AND d.subject_type='assistant' AND d.subject_id=? AND d.decision='approved'");
    if (!$insert->execute([$json, $decisionId, $tenantId, MP_ASSISTANT_SUBJECT_ID]) || $insert->rowCount() !== 1) {
        throw new RuntimeException('Assistant routing snapshot was not recorded.');
    }
}

/** An absent, foreign, malformed or unreadable snapshot supplies no authority. */
function ai_assistant_routing_read(PDO $pdo, int $decisionId): ?array
{
    try {
        $json = tenant_query($pdo, 'SELECT r.routing_json FROM assistant_approval_routing r
            JOIN automation_approval_decisions d ON d.id=r.decision_id AND d.tenant_id=r.tenant_id
            WHERE r.decision_id=? AND r.tenant_id=?', [$decisionId, tenant_require()])->fetchColumn();
        if (!is_string($json) || strlen($json) > MP_ASSISTANT_ROUTING_MAX_BYTES) return null;
        // Associative decoding alone turns [] and {} into the same empty PHP array.
        $wire = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        if (!$wire instanceof stdClass || !($wire->material ?? null) instanceof stdClass
            || !($wire->roles ?? null) instanceof stdClass) return null;
        $snapshot = (array)$wire;
        $snapshot['material'] = (array)$wire->material;
        $snapshot['roles'] = [];
        foreach ($wire->roles as $role => $slot) {
            if (!$slot instanceof stdClass) return null;
            $snapshot['roles'][$role] = (array)$slot;
        }
        if (!ai_assistant_routing_valid($snapshot)) return null;
        // json_decode keeps only the last occurrence of a duplicate member. Count the object separators
        // outside quoted JSON strings against the validated shape (one role name plus four fields per role).
        $structure = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $json);
        $members = count($snapshot) + count($snapshot['material']) + count($snapshot['roles']) * (1 + count(MP_ASSISTANT_ROUTING_SLOT));
        return is_string($structure) && substr_count($structure, ':') === $members ? $snapshot : null;
    } catch (Throwable) { return null; }
}

/** PURE. The newest human decision overall is the only possible source. Ambiguous history grants nothing. */
function ai_assistant_routing_latest_approval(array $decisions): ?array
{
    $latest = null;
    $ids = [];
    foreach ($decisions as $row) {
        $id = $row['id'] ?? null;
        if (!(is_int($id) || is_string($id)) || !ctype_digit((string)$id)
            || (int)$id < 1 || (string)(int)$id !== (string)$id || isset($ids[$id])
            || !is_string($row['fingerprint'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/D', $row['fingerprint'])
            || !in_array($row['decision'] ?? null, ['approved', 'rejected'], true)) return null;
        $ids[$id] = true;
        if ($latest === null || (int)$id > (int)$latest['id']) $latest = $row;
    }
    return ($latest['decision'] ?? null) === 'approved' ? $latest : null;
}

/** PURE. Compare only routing, after the caller has matched the approval's behavior fingerprint. */
function ai_assistant_routing_compare(array $snapshot, array $context, array $roles): array
{
    if (!ai_assistant_routing_valid($snapshot)) return ['behavior'];
    if (array_diff_key($snapshot['roles'], $roles) || array_diff_key($roles, $snapshot['roles'])) return ['roles'];
    $before = ['base' => ai_assistant_routing_base_slot($snapshot['material'])] + $snapshot['roles'];
    $after = ['base' => $context + ['auth' => 'api_key']] + $roles;
    $why = [];
    foreach ($before as $name => $old) {
        $new = $after[$name];
        if (!is_array($new) || !ai_assistant_routing_slot_valid($new)) return ['roles_unavailable'];
        if ($old['provider'] === $new['provider'] && $old['model'] === $new['model']
            && $old['auth'] === $new['auth'] && $old['effort'] === $new['effort']) continue;
        $entry = westy_tenant_ai_catalog()[$new['provider']]['models'][$new['model']] ?? null;
        if ($entry === null || !in_array($new['effort'], $entry['efforts'] ?: [''], true)) $why[] = 'model';
        if ($old['auth'] !== $new['auth']) $why[] = 'route';
        elseif ($new['auth'] === 'subscription' && $old['provider'] !== $new['provider']) $why[] = 'lab';
    }
    return array_values(array_unique($why));
}

/** PURE. Both carry paths compare the same fields of the pinned base reread. */
function ai_assistant_routing_unchanged(array $context, array $fresh): bool
{
    foreach (['status', 'revision', 'provider', 'auth', 'model', 'effort', 'catalog', 'credential_version'] as $key) {
        if (($fresh[$key] ?? null) !== ($context[$key] ?? null)) return false;
    }
    return true;
}

/** Both the Assistant gate and the separate reviewer paths require readable Westy policy for a carry. */
function ai_assistant_routing_policy(?PDO $pdo = null): bool
{
    $file = __DIR__ . '/westy_capability_policy.php';
    if (!function_exists('westy_policy_read') && is_file($file)) require_once $file;
    return function_exists('westy_policy_read') && westy_policy_read($pdo ?? db()) !== null;
}

/** A valid snapshot decides the stale gate. Keep that fact even if a later check fails or throws. */
function ai_assistant_routing_carry(array $decisions, string $fingerprint, array $context, ?PDO $pdo = null,
    ?array &$why = null, ?array &$roles = null, ?bool &$snapshotLoaded = null): ?int
{
    $why = [];
    $roles = null;
    $snapshotLoaded = false;
    try {
        if (($context['status'] ?? null) !== 'active' || !is_int($context['revision'] ?? null) || $context['revision'] < 1
            || !preg_match('/\A[0-9a-f]{64}\z/D', $fingerprint)
            || automation_approval_resolve($decisions, $fingerprint) !== MP_APPROVAL_STALE) return null;
        $approval = ai_assistant_routing_latest_approval($decisions);
        if ($approval === null) return null;
        $id = (int)$approval['id'];
        $pdo ??= db();
        $snapshot = ai_assistant_routing_read($pdo, $id);
        if ($snapshot === null) return null;
        $snapshotLoaded = true;

        $material = ai_assistant_role_material(ai_assistant_material(), $context);
        if (!array_key_exists('tenant_ai_effort', $material) || !hash_equals($fingerprint, ai_assistant_fingerprint($material))) {
            $why = ['routing_changed'];
            return null;
        }
        // Keep the current behavior and substitute only the approved routing, including fields absent on v1.
        $behavior = array_diff_key($material, array_flip(MP_ASSISTANT_ROUTING_FIELDS));
        if (!hash_equals($approval['fingerprint'], ai_assistant_fingerprint($snapshot['material'] + $behavior))) {
            $why = ['behavior'];
            return null;
        }
        // The signed base names the overrides even if an individual role cannot be read.
        $overrides = $context['role_overrides'] ?? [];
        if (is_array($overrides) && (count($overrides) !== count($snapshot['roles'])
            || array_diff(array_keys($snapshot['roles']), $overrides))) {
            $why = ['roles'];
            return null;
        }
        $roles = ai_assistant_role_models($context);
        $why = $roles === null ? ['roles_unavailable'] : ai_assistant_routing_compare($snapshot, $context, $roles);
        if ($why) return null;
        $fresh = ai_tenant_context(null, $context['revision']);
        if (!ai_assistant_routing_unchanged($context, $fresh)) {
            $why = ['routing_changed'];
            return null;
        }
        // The signed role reads can take time. The approval must still be the newest human decision.
        $latest = tenant_query($pdo, "SELECT id, decision, fingerprint FROM automation_approval_decisions
            WHERE tenant_id=? AND subject_type='assistant' AND subject_id=? ORDER BY id DESC LIMIT 1",
            [tenant_require(), MP_ASSISTANT_SUBJECT_ID])->fetch(PDO::FETCH_ASSOC);
        if (($latest['decision'] ?? null) !== 'approved' || (int)$latest['id'] !== $id
            || !hash_equals($approval['fingerprint'], (string)$latest['fingerprint'])) {
            $why = ['decision_changed'];
            return null;
        }
        return $id;
    } catch (Throwable) { return null; }
}

/** Capture a pre-snapshot approval only while its complete fingerprint still matches the live central routing. */
function ai_assistant_routing_backfill(PDO $pdo): bool
{
    try {
        $tenantId = tenant_require();
        if ($pdo->inTransaction() || !ai_assistant_routing_table($pdo)) return false;
        // Most ticks have nothing to fill in. Read the newest decision including rejections before
        // taking a writer's range lock. This hint is never used to select the approval to write.
        $hint = tenant_query($pdo, "SELECT d.decision, d.fingerprint, r.decision_id FROM automation_approval_decisions d
            LEFT JOIN assistant_approval_routing r ON r.decision_id=d.id AND r.tenant_id=d.tenant_id
            WHERE d.tenant_id=? AND d.subject_type='assistant' AND d.subject_id=? ORDER BY d.id DESC LIMIT 1",
            [$tenantId, MP_ASSISTANT_SUBJECT_ID])->fetch(PDO::FETCH_ASSOC);
        if (($hint['decision'] ?? null) !== 'approved' || $hint['decision_id'] !== null) return false;
        $hintBase = ai_assistant_material();
        if (!array_key_exists('tenant_ai_effort', $hintBase)
            || !hash_equals($hint['fingerprint'], ai_assistant_fingerprint($hintBase, true))) return false;
        if (!$pdo->beginTransaction()) return false;
        try {
            // First statement in the transaction. A concurrent human decision uses this same range lock.
            $approval = ai_assistant_routing_latest_approval(mp_lock_decisions($pdo, 'assistant', MP_ASSISTANT_SUBJECT_ID));
            if ($approval === null) return false;
            $id = (int)$approval['id'];
            if (tenant_query($pdo, 'SELECT 1 FROM assistant_approval_routing WHERE decision_id=? AND tenant_id=?',
                [$id, $tenantId])->fetchColumn() !== false) return false;

            $base = ai_assistant_material();
            if (!array_key_exists('tenant_ai_effort', $base)) return false;
            $status = ai_tenant_context();
            if (($status['status'] ?? null) !== 'active') return false;
            $material = ai_assistant_role_material($base, $status);
            $fp = ai_assistant_fingerprint($material);
            if (!hash_equals($approval['fingerprint'], $fp)) return false;
            $roles = ai_assistant_role_models($status);
            if ($roles === null || !hash_equals($fp, ai_assistant_fingerprint(ai_assistant_material(), true))) return false;
            $snapshot = ai_assistant_routing_snapshot($material, $roles);
            if ($snapshot === null) return false;
            ai_assistant_routing_write($pdo, $id, $snapshot);
            return $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable) {
        // A duplicate is already backfilled. Any other failure leaves the cron's normal notice path available.
        return false;
    }
}
