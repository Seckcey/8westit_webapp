<?php
/** Customer-scoped form over the existing policy resolver; no independent monitoring engine. */
declare(strict_types=1);
require_once __DIR__ . '/enrollment_evidence.php';

function mp_customer_monitoring_metrics(): array
{
    return ['cpu' => ['CPU usage (%)', 'gt', 100], 'mem' => ['Memory usage (%)', 'gt', 100],
        'disk_pct' => ['Disk usage (%)', 'gt', 100], 'disk_free_gb' => ['Free disk space (GB)', 'lt', 1000000]];
}

function mp_customer_monitoring_validate(array $input): array
{
    $doc = [];
    $mode = $input['services_mode'] ?? 'inherit';
    if (!in_array($mode, ['inherit', 'replace'], true)) throw new DomainException('Choose how to watch services.');
    if ($mode === 'replace') {
        if (!is_string($input['services'] ?? null) || strlen($input['services']) > 2200) throw new DomainException('Enter up to 32 service names.');
        $names = []; $seen = [];
        foreach (preg_split('/\r?\n/', trim($input['services'])) as $name) {
            $name = trim($name);
            if ($name === '') continue;
            if (!preg_match('/^[A-Za-z0-9 :._-]{1,64}$/D', $name)) throw new DomainException('Use service names, one per line, up to 64 letters, numbers, spaces or : . _ - characters.');
            if (!isset($seen[strtolower($name)])) $names[] = $name;
            $seen[strtolower($name)] = true;
        }
        if (count($names) > 32) throw new DomainException('Watch at most 32 services.');
        $doc['monitor_services'] = $names;
    }
    foreach (mp_customer_monitoring_metrics() as $key => [$label, $op, $max]) {
        $values = [];
        foreach (['warning', 'critical'] as $level) {
            $raw = $input[$key . '_' . $level] ?? '';
            if (!is_string($raw)) throw new DomainException('Enter numeric thresholds.');
            $raw = trim($raw);
            if ($raw === '') { $values[$level] = null; continue; }
            if (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $raw) || (float)$raw > $max) throw new DomainException($label . ': enter a value between 0 and ' . $max . '.');
            $values[$level] = (float)$raw;
        }
        if ($values['warning'] === null && $values['critical'] === null) continue;
        if ($values['warning'] === null || $values['critical'] === null
            || ($op === 'gt' ? $values['warning'] >= $values['critical'] : $values['warning'] <= $values['critical'])) {
            throw new DomainException($label . ': provide both thresholds, with critical more severe than warning.');
        }
        $doc['thresholds'][$key] = ['enabled' => true, 'op' => $op] + $values + ['for_min' => in_array($key, ['cpu', 'mem'], true) ? 10 : 0];
    }
    $av = $input['av_mode'] ?? 'inherit';
    if (!in_array($av, ['inherit', 'on', 'off'], true)) throw new DomainException('Choose antivirus monitoring.');
    if ($av !== 'inherit') $doc['sensor_av_posture'] = ['enabled' => $av === 'on', 'interval_minutes' => 15];
    return $doc;
}

function mp_customer_monitoring_name(int $clientId): string { return 'Customer monitoring #' . $clientId; }

function mp_customer_monitoring_find(PDO $pdo, int $tid, int $clientId, bool $lock = false): ?array
{
    $rows = tenant_query($pdo, 'SELECT id, doc_json FROM policies WHERE tenant_id=? AND name=?' . ($lock ? ' FOR UPDATE' : ''),
        [$tid, mp_customer_monitoring_name($clientId)])->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 1) throw new DomainException('Multiple monitoring policies need review in Policies.');
    if (!$rows) return null;
    $row = $rows[0];
    $assignments = tenant_query($pdo, 'SELECT id, scope_type, scope_id, priority, is_enabled FROM policy_assignments WHERE policy_id=? AND tenant_id=?' . ($lock ? ' FOR UPDATE' : ''),
        [$row['id'], $tid])->fetchAll(PDO::FETCH_ASSOC);
    if (count($assignments) !== 1 || $assignments[0]['scope_type'] !== 'client' || (int)$assignments[0]['scope_id'] !== $clientId) {
        throw new DomainException('This policy has changed scope. Review it in Policies before using this form.');
    }
    $row['assignment'] = $assignments[0];
    $row['doc'] = json_decode($row['doc_json'], true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($row['doc'])) throw new DomainException('The monitoring policy needs review in Policies.');
    return $row;
}

function mp_customer_monitoring_revision(?array $row): string
{
    return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
}

/** Replace only the fields this form owns. Preserve patch settings and every other policy key. */
function mp_customer_monitoring_merge(array $existing, array $input): array
{
    foreach (['monitor_services', 'sensor_av_posture'] as $key) unset($existing[$key]);
    foreach (array_keys(mp_customer_monitoring_metrics()) as $key) unset($existing['thresholds'][$key]);
    if (isset($existing['thresholds']) && $existing['thresholds'] === []) unset($existing['thresholds']);
    $thresholds = $input['thresholds'] ?? [];
    unset($input['thresholds']);
    $existing = array_replace($existing, $input);
    if ($thresholds !== []) $existing['thresholds'] = array_replace($existing['thresholds'] ?? [], $thresholds);
    return $existing;
}

function mp_customer_monitoring_save(PDO $pdo, int $tid, int $clientId, int $uid, string $revision, array $input): int
{
    $doc = mp_customer_monitoring_validate($input);
    return mp_active_tenant_write($pdo, $tid, static function (PDO $pdo) use ($tid, $clientId, $uid, $revision, $doc): int {
        $actor = tenant_query($pdo, "SELECT id FROM users WHERE id=? AND tenant_id=? AND role='admin' AND is_active=1 FOR UPDATE", [$uid, $tid])->fetchColumn();
        if (!$actor) throw new DomainException('An active MSP administrator must save monitoring settings.');
        $client = tenant_query($pdo, 'SELECT id, tenant_id, name, notes FROM clients WHERE id=? AND tenant_id=? FOR UPDATE', [$clientId, $tid])->fetch(PDO::FETCH_ASSOC);
        if (!$client || mp_house_reclaim_client_row_reserved($client)) throw new DomainException('Customer unavailable.');
        $row = mp_customer_monitoring_find($pdo, $tid, $clientId, true);
        if (!hash_equals(mp_customer_monitoring_revision($row), $revision)) throw new DomainException('Monitoring changed in another window. Reload this page before saving.');
        // A deliberate disable in Policies is never silently undone by this form.
        if ($row && (int)$row['assignment']['is_enabled'] !== 1) throw new DomainException('This policy is disabled. Review and enable it in Policies first.');
        $merged = mp_customer_monitoring_merge($row['doc'] ?? [], $doc);
        $json = json_encode($merged ?: (object)[], JSON_THROW_ON_ERROR);
        if ($row) {
            $id = (int)$row['id'];
            tenant_query($pdo, 'UPDATE policies SET doc_json=? WHERE id=? AND tenant_id=?', [$json, $id, $tid]);
        } else {
            $id = policy_admin_create(mp_customer_monitoring_name($clientId),
                'Customer monitoring form. Site, group and computer policies can override these settings.', $merged, $uid);
            $assignment = policy_admin_assign_locked($pdo, $tid, $id, 'client', $clientId, 100);
            if (empty($assignment['ok'])) throw new DomainException('Customer policy assignment could not be saved.');
        }
        mp_audit_write($pdo, $tid, $uid, null, 'customer_monitoring_save', 'client#' . $clientId . ' policy#' . $id, null, true);
        policy_refresh_scope_etags('client', $clientId);
        return $id;
    });
}

/** Current ownership is checked in SQL, including for telemetry; limit the operator page to 200. */
function mp_customer_monitoring_devices(PDO $pdo, int $tid, int $clientId): array
{
    return tenant_query($pdo, 'SELECT a.id,a.client_id,a.site_id,a.group_id,a.hostname,a.display_name,a.os_name,
            a.last_seen_at,a.heartbeat_secs,i.updated_at AS inventory_at,
            (SELECT MAX(s.last_eval_at) FROM alert_state s WHERE s.agent_id=a.id) AS monitoring_at
        FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        LEFT JOIN inventory i ON i.agent_id=a.id
        WHERE a.tenant_id=? AND c.id=? AND a.is_archived=0 ORDER BY a.id LIMIT 200', [$tid, $tid, $clientId])->fetchAll(PDO::FETCH_ASSOC);
}
