<?php
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_provisioning.php';

function mp_bd_auto_config(array $raw): ?array
{
    if (($raw['customer_auto_provision_enabled'] ?? false) !== true) return null;
    $model = array_key_exists('customer_auto_provision_protection_model', $raw)
        ? $raw['customer_auto_provision_protection_model'] : 'mspSecurePlus';
    if (!in_array($model, ['mspSecureEssentials','mspSecure','mspSecurePlus','mspSecureExtra'], true)) return null;
    $config = mp_bd_provision_config($raw);
    return $config === null ? null : $config + ['protection_model' => $model];
}

function mp_bd_auto_company_payload(array $client, array $admin, string $model): ?array
{
    if (!mp_bd_customer_uuid_valid($client['suite_customer_id'] ?? null)) return null;
    return mp_bd_provision_payload(['kind' => 'company', 'name' => $client['name'] ?? null,
        'protection_model' => $model, 'confirmation' => 'CREATE BITDEFENDER CLIENT'], $admin);
}

function mp_bd_auto_package_payload(array $client, array $admin): ?array
{
    if (!mp_bd_customer_uuid_valid($client['suite_customer_id'] ?? null) || !is_string($client['name'] ?? null)) return null;
    return mp_bd_provision_payload(['kind' => 'package', 'name' => $client['name'] . ' - Windows',
        'confirmation' => 'CREATE BITDEFENDER PACKAGE', 'description' => '',
        'modules' => ['antimalware','advancedThreatControl','advancedAntiExploit','networkAttackDefense','edrSensor']], $admin);
}

function mp_bd_auto_reason_text(string $code): string
{
    return match ($code) {
        'admin_required' => 'An active administrator on your team must take over this request.',
        'missing_customer_id' => 'Finish suite onboarding to establish this client’s identity.',
        'company_name_too_long' => 'Choose a GravityZone company name of 64 characters or fewer.',
        'name_invalid' => 'Review the client name before continuing setup.',
        'client_changed' => 'The client details changed during setup. Review the client before retrying.',
        'company_name_exists' => 'A GravityZone company with this name exists. Connect it in Protection.',
        'package_name_exists' => 'A package with this name exists. Review the packages for this client.',
        'outcome_unknown' => 'Bitdefender could not confirm the result. Review the existing company or package.',
        'checking_receipt' => 'Checking the existing creation request.',
        'provider_rejected' => 'Bitdefender rejected creation. Another attempt is scheduled.',
        'attempts_exhausted' => 'Bitdefender rejected three attempts. Review the connection and product before retrying.',
        'gateway_unavailable' => 'The gateway is unavailable. Milepost will check again.',
        'catalogue_unavailable' => 'The client catalogue could not be verified.',
        'not_bound' => 'Connect this client to its GravityZone company in Protection.',
        'gateway_refused' => 'The gateway refused the request. Review your team’s provisioning access.',
        'receipt_unavailable' => 'The creation receipt could not be verified. Check Creation results in Protection.',
        'package_available' => 'This client already has an installation package.',
        'verified' => 'Bitdefender confirmed setup.',
        '' => 'Waiting for the next provisioning check.',
        default => 'An administrator should review this request in Protection.',
    };
}

/** Interpret only validated, customer-owned receipts. Store a UTC due time independently of the creation-attempt count. */
function mp_bd_auto_next(array $row, array $gatewayResult, ?array $catalogue, int $now): array
{
    $decision = static fn(string $state, string $reason, ?int $delay = null): array => [
        'state' => $state, 'reason_code' => $reason,
        'next_attempt_at' => $delay === null ? null : gmdate('Y-m-d H:i:s', $now + $delay),
    ];
    if (($gatewayResult['ok'] ?? false) !== true) {
        $error = $gatewayResult['error'] ?? '';
        if ($error === 'conflict') {
            if ($row['kind'] === 'package') return $decision('needs_admin', 'package_name_exists');
            if ($catalogue !== null) {
                return isset($catalogue['bindings'][$row['suite_customer_id']])
                    ? $decision('done', 'verified') : $decision('needs_admin', 'company_name_exists');
            }
            $error = 'catalogue_unavailable';
        }
        if (in_array($error, ['transport_error','transport_unavailable','gateway_unavailable','rate_limited','catalogue_unavailable'], true)) {
            $reason = $error === 'catalogue_unavailable' ? $error : 'gateway_unavailable';
            $delay = 300;
            if (($row['reason_code'] ?? '') === $reason && !empty($row['next_attempt_at']) && !empty($row['updated_at'])) {
                $previous = strtotime($row['next_attempt_at'] . ' UTC') - strtotime($row['updated_at'] . ' UTC');
                $delay = min(3600, max(300, 2 * $previous));
            }
            return $decision($row['state'] === 'submitted' ? 'submitted' : 'queued', $reason, $delay);
        }
        $reason = match ($error) {
            'admin_required', 'missing_customer_id', 'company_name_too_long', 'name_invalid', 'client_changed',
            'outcome_unknown', 'receipt_unavailable', 'not_bound' => $error,
            'invalid_response', 'response_too_large' => 'receipt_unavailable',
            default => 'gateway_refused',
        };
        return $decision('needs_admin', $reason);
    }
    $operation = mp_bd_provision_operation($gatewayResult['data']['operation'] ?? null, (string)$row['suite_customer_id']);
    if ($operation === null || $operation['kind'] !== $row['kind']
        || ($row['operation_ref'] !== null && $operation['operation_ref'] !== $row['operation_ref'])) {
        return $decision('needs_admin', 'receipt_unavailable');
    }
    $next = match ($operation['state']) {
        'succeeded' => $decision('done', 'verified'),
        'created', 'creating' => $decision('submitted', 'checking_receipt', 300),
        'failed' => (int)$row['attempts'] >= 3 ? $decision('needs_admin', 'attempts_exhausted') : $decision('queued', 'provider_rejected', 300),
        'unknown' => $decision('needs_admin', 'outcome_unknown'),
    };
    return $next + ['operation_ref' => $operation['operation_ref']];
}

/** All callers run inside a web or CLI tenant scope. Cross-check its active registry slug against the writer allowlist. */
function mp_bd_auto_scope(PDO $pdo, ?array $config, ?string $slug = null): bool
{
    if ($config === null || ($slug !== null && !mp_security_gateway_tenant_allowed($slug, $config))) return false;
    require_once __DIR__ . '/managed_customer.php';
    $active = mp_managed_customer_active_tenant_slug($pdo, tenant_require());
    return ($slug === null || $active === $slug) && mp_security_gateway_tenant_allowed($active, $config);
}

function mp_bd_auto_admin(PDO $pdo, ?int $id): ?array
{
    if ($id === null || $id <= 0) return null;
    $user = tenant_query($pdo, "SELECT u.id, u.role FROM users u JOIN tenants t ON t.id = u.tenant_id
        WHERE u.tenant_id = ? AND u.id = ? AND u.is_active = 1 AND u.role = 'admin' AND t.status = 'active'",
        [tenant_require(), $id])->fetch(PDO::FETCH_ASSOC);
    return $user ?: null;
}

/** Use the owned client on every queue read/write. On signup this INSERT needs no read privilege on users. */
function mp_bd_auto_insert(PDO $pdo, int $clientId, string $kind, ?int $adminId, string $state, string $reason): bool
{
    // The restricted signup writer has no INSERT privilege on requested_by. Its default is NULL.
    $actorColumn = $adminId === null ? '' : ', requested_by';
    $actorValue = $adminId === null ? '' : ', ?';
    $params = [$kind, $state, $reason, $state === 'queued' ? gmdate('Y-m-d H:i:s') : null];
    if ($adminId !== null) $params[] = $adminId;
    $q = tenant_query($pdo, "INSERT IGNORE INTO bitdefender_provision_requests
        (tenant_id, client_id, kind, state, reason_code, next_attempt_at" . $actorColumn . ")
        SELECT c.tenant_id, c.id, ?, ?, ?, ?" . $actorValue . " FROM clients c WHERE c.tenant_id = ? AND c.id = ?",
        [...$params, tenant_require(), $clientId]);
    return $q->rowCount() === 1;
}

/** Best effort after the client transaction commits. A duplicate, disabled switch or unavailable queue leaves the add intact. */
function mp_bd_auto_enqueue(PDO $pdo, int $tenantId, int $clientId, string $kind, ?int $adminUserId): bool
{
    try {
        $raw = cfg('security_gateway', []);
        if (!is_array($raw) || $tenantId !== tenant_require() || !in_array($kind, ['company', 'package'], true)
            || !mp_bd_auto_scope($pdo, mp_bd_auto_config($raw))) return false;
        if ($adminUserId !== null && mp_bd_auto_admin($pdo, $adminUserId) === null) return false;
        return mp_bd_auto_insert($pdo, $clientId, $kind, $adminUserId,
            $adminUserId === null ? 'needs_admin' : 'queued', $adminUserId === null ? 'admin_required' : '');
    } catch (Throwable) {
        return false;
    }
}

/** Only these fields go to Protection. */
function mp_bd_auto_client_requests(PDO $pdo, int $clientId): array
{
    return tenant_query($pdo, 'SELECT r.kind, r.state, r.reason_code FROM bitdefender_provision_requests r
        JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
        WHERE r.tenant_id = ? AND c.id = ? ORDER BY r.kind', [tenant_require(), $clientId])->fetchAll(PDO::FETCH_ASSOC);
}

function mp_bd_auto_retry_form_valid(array $post, array $session): bool
{
    return mp_security_gateway_keys_exact($post, ['action', 'csrf', 'kind'])
        && $post['action'] === 'retry_provision' && in_array($post['kind'], ['company', 'package'], true)
        && is_string($post['csrf']) && is_string($session['csrf'] ?? null)
        && preg_match('/^[a-f0-9]{64}$/D', $session['csrf']) === 1 && hash_equals($session['csrf'], $post['csrf']);
}

function mp_bd_auto_retry(PDO $pdo, string $slug, array $raw, int $clientId, string $kind, int $adminId): bool
{
    if (!in_array($kind, ['company','package'], true) || !mp_bd_auto_scope($pdo, mp_bd_auto_config($raw), $slug)) return false;
    // Preserve the operation reference, including unknown receipts. A human can authorize a new round after definitive rejections.
    return tenant_query($pdo, "UPDATE bitdefender_provision_requests r
        JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
        JOIN users u ON u.tenant_id = c.tenant_id AND u.id = ? AND u.role = 'admin' AND u.is_active = 1
        SET r.requested_by = u.id, r.attempts = IF(r.reason_code = 'attempts_exhausted', 0, r.attempts),
            r.state = 'queued', r.next_attempt_at = UTC_TIMESTAMP(), r.updated_at = UTC_TIMESTAMP()
        WHERE r.tenant_id = ? AND r.client_id = ? AND r.kind = ? AND r.state = 'needs_admin'",
        [$adminId, tenant_require(), $clientId, $kind])->rowCount() === 1;
}

/** The signed Gateway client calls this immediately before each network request, including each follow-up GET. */
function mp_bd_auto_admin_transport(PDO $pdo, int $id, ?callable $transport, ?float $deadline = null, ?array $row = null): Closure
{
    $send = $transport ?? 'mp_security_gateway_transport';
    return static function ($url, $headers, $timeout, $maxBytes, $method, $body) use ($pdo, $id, $send, $deadline, $row): array {
        if (mp_bd_auto_admin($pdo, $id) === null) return ['status' => 0, 'body' => '', 'error' => 'admin_required'];
        if ($row !== null) {
            $owned = tenant_query($pdo, "SELECT 1 FROM bitdefender_provision_requests r
                JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
                WHERE r.tenant_id = ? AND r.id = ? AND r.requested_by = ? AND r.state IN ('queued','submitted')
                  AND c.suite_customer_id = ? AND BINARY c.name = ?", [tenant_require(), $row['id'], $id, $row['suite_customer_id'], $row['name']]);
            if (!$owned->fetchColumn()) return ['status' => 0, 'body' => '', 'error' => 'client_changed'];
        }
        if ($deadline !== null) {
            $timeout = min($timeout, (int)ceil($deadline - microtime(true)));
            if ($timeout <= 0) return ['status' => 0, 'body' => '', 'error' => 'transport_unavailable'];
        }
        return $send($url, $headers, $timeout, $maxBytes, $method, $body);
    };
}

/** Read the Gateway's durable subject before any submission, including recovery after a lost HTTP response. */
function mp_bd_auto_receipt(string $slug, array $row, array $config, ?callable $transport): array
{
    $customer = $row['suite_customer_id'];
    $result = mp_security_gateway_request($slug, 'customer_provisions', $config, $transport, null, null, $customer);
    if (!$result['ok']) return $result;
    $operations = $result['data']['operations'] ?? null;
    if (!is_array($operations) || !array_is_list($operations) || count($operations) > 100) return ['ok' => false, 'error' => 'receipt_unavailable'];
    $name = mb_convert_case(trim($row['name'] . ' - Windows'), MB_CASE_LOWER_SIMPLE, 'UTF-8');
    $found = null;
    $otherPackage = false;
    foreach ($operations as $raw) {
        $op = mp_bd_provision_operation($raw, $customer);
        if ($op === null) return ['ok' => false, 'error' => 'receipt_unavailable'];
        if ($op['kind'] !== $row['kind']) continue;
        $sameSubject = $op['kind'] === 'company' || mb_convert_case($op['name'], MB_CASE_LOWER_SIMPLE, 'UTF-8') === $name;
        if ($row['operation_ref'] !== null) {
            if ($op['operation_ref'] !== $row['operation_ref']) continue;
        } elseif (!$sameSubject) {
            $otherPackage = true;
            continue;
        }
        // A rejection for a former package name cannot authorize a different subject.
        if (!$sameSubject && $op['state'] === 'failed') return ['ok' => false, 'error' => 'receipt_unavailable'];
        if ($found !== null) return ['ok' => false, 'error' => 'receipt_unavailable'];
        $found = $op;
    }
    if ($found === null && ($row['operation_ref'] !== null || count($operations) === 100
        || in_array($row['reason_code'] ?? '', ['outcome_unknown','receipt_unavailable'], true)
        || ($otherPackage && (int)($row['attempts'] ?? 0) > 0))) return ['ok' => false, 'error' => 'receipt_unavailable'];
    return ['ok' => true, 'data' => ['operation' => $found]];
}

function mp_bd_auto_client_issue(array $client, string $kind): ?string
{
    if (!mp_bd_customer_uuid_valid($client['suite_customer_id'] ?? null)) return 'missing_customer_id';
    $name = trim($client['name']);
    if ($kind === 'company' && mb_strlen($name, 'UTF-8') > 64) return 'company_name_too_long';
    $payloadName = $kind === 'package' ? trim($client['name'] . ' - Windows') : $name;
    if ($name === '' || preg_match('/\p{Cc}/u', $payloadName) !== 0 || strlen($payloadName) > 255) return 'name_invalid';
    return null;
}

function mp_bd_auto_name_exists(array $catalogue, string $name): bool
{
    $wanted = mb_convert_case(trim($name), MB_CASE_FOLD_SIMPLE, 'UTF-8');
    foreach ($catalogue['companies'] as $company) {
        if (mb_convert_case($company['display_name'], MB_CASE_FOLD_SIMPLE, 'UTF-8') === $wanted) return true;
    }
    return false;
}

/** After a refused create, retry the catalogue read itself until there is evidence for this client. */
function mp_bd_auto_conflict(string $slug, array $row, array $raw, callable $transport): array
{
    $read = $row['kind'] === 'company' ? mp_bd_customer_read($slug, $raw, $transport)
        : bd_customer_read($slug, $row['suite_customer_id'], 'packages', $raw, $transport);
    if (!$read['ok']) {
        if (in_array($read['error'], ['transport_error','transport_unavailable','gateway_unavailable','rate_limited'], true)) {
            $read['error'] = 'catalogue_unavailable';
        }
        return mp_bd_auto_next($row, $read, null, time());
    }
    if ($row['kind'] === 'package' && $read['data'] !== []) {
        return ['state' => 'done', 'reason_code' => 'package_available', 'next_attempt_at' => null];
    }
    return mp_bd_auto_next($row, ['ok' => false, 'error' => 'conflict'], $read['data'], time());
}

/** One due subject, with the tenant lock held. Persist intent before sending so a crash resumes from the Gateway ledger. */
function mp_bd_auto_process(PDO $pdo, string $slug, array $row, array $raw, array $config, callable $transport): array
{
    $next = static fn(array $result): array => mp_bd_auto_next($row, $result, null, time());
    $admin = mp_bd_auto_admin($pdo, (int)$row['requested_by']);
    if ($admin === null) return $next(['ok' => false, 'error' => 'admin_required']);
    $issue = mp_bd_auto_client_issue($row, $row['kind']);
    if ($issue !== null) return $next(['ok' => false, 'error' => $issue]);
    if ($row['state'] === 'submitted' && $row['reason_code'] === 'catalogue_unavailable') {
        return mp_bd_auto_conflict($slug, $row, $raw, $transport);
    }

    $history = mp_bd_auto_receipt($slug, $row, $config, $transport);
    if (!$history['ok']) return $next($history);
    $op = $history['data']['operation'];
    $customer = $row['suite_customer_id'];
    if ($op !== null) {
        if (in_array($op['state'], ['creating','created'], true)) {
            $row['operation_ref'] = $op['operation_ref'];
            $result = mp_security_gateway_request($slug, 'customer_provision_reconcile', $config, $transport, null, null,
                $customer . '/' . $op['operation_ref'], ['actor' => ['type' => 'milepost_user', 'id' => (string)$admin['id'], 'role' => 'admin'],
                    'correlation_id' => 'mp-provision-' . bin2hex(random_bytes(12))]);
            // A conflict during read-back is not a creation-name conflict.
            if (($result['error'] ?? '') === 'conflict') $result = ['ok' => false, 'error' => 'receipt_unavailable'];
            return mp_bd_auto_next(['state' => 'submitted'] + $row, $result, null, time()) + ['operation_ref' => $op['operation_ref']];
        }
        if ($op['state'] !== 'failed' || (int)$row['attempts'] >= 3) return $next($history);
    }

    if ($row['kind'] === 'package') {
        $packages = bd_customer_read($slug, $customer, 'packages', $raw, $transport);
        if (!$packages['ok']) {
            return $next(($packages['error'] ?? '') === 'not_found' ? ['ok' => false, 'error' => 'not_bound'] : $packages);
        }
        if ($packages['data'] !== []) return ['state' => 'done', 'reason_code' => 'package_available', 'next_attempt_at' => null];
        $payload = mp_bd_auto_package_payload($row, $admin);
        $route = 'customer_package_create';
    } else {
        $catalogue = mp_bd_customer_read($slug, $raw, $transport);
        if (!$catalogue['ok']) return $next($catalogue);
        $data = $catalogue['data'];
        if (isset($data['bindings'][$customer]) || mp_bd_auto_name_exists($data, $row['name'])) {
            return mp_bd_auto_next($row, ['ok' => false, 'error' => 'conflict'], $data, time());
        }
        $payload = mp_bd_auto_company_payload($row, $admin, $config['protection_model']);
        $route = 'customer_create';
    }
    if ($payload === null) return $next(['ok' => false, 'error' => 'name_invalid']);
    // An interrupted send with no Gateway receipt retries the same subject and attempt.
    $sameAttempt = $op === null && $row['state'] === 'submitted' && $row['operation_ref'] === null;
    if (!$sameAttempt) ++$row['attempts'];
    $row['state'] = 'submitted';
    $row['operation_ref'] = null;
    $intent = tenant_query($pdo, "UPDATE bitdefender_provision_requests r
        JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
        SET r.state = 'submitted', r.attempts = ?, r.operation_ref = NULL,
            r.next_attempt_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE, r.updated_at = UTC_TIMESTAMP()
        WHERE r.tenant_id = ? AND r.id = ? AND r.requested_by = ? AND c.suite_customer_id = ?",
        [$row['attempts'], tenant_require(), $row['id'], $admin['id'], $customer]);
    if ($intent->rowCount() !== 1) return $next(['ok' => false, 'error' => 'client_changed']);
    $result = mp_security_gateway_request($slug, $route, $config, $transport, null, null, $customer, $payload);
    if (($result['error'] ?? '') === 'conflict') return mp_bd_auto_conflict($slug, $row, $raw, $transport);
    if (($result['ok'] ?? false) && ($result['data']['operation']['name'] ?? null) !== $payload['name']) {
        $result = ['ok' => false, 'error' => 'receipt_unavailable'];
    }
    return mp_bd_auto_next($row, $result, null, time());
}

function mp_bd_auto_run_tenant(PDO $pdo, string $slug, array $raw, int $budgetSeconds = 40, ?callable $transport = null): array
{
    $counts = ['processed' => 0, 'done' => 0, 'needs_admin' => 0, 'submitted' => 0, 'queued' => 0];
    $config = mp_bd_auto_config($raw);
    if ($budgetSeconds <= 0 || !mp_bd_auto_scope($pdo, $config, $slug)) return $counts;
    if ($pdo->inTransaction()) throw new LogicException('The provisioning worker requires a separate committed queue.');
    $tenantId = tenant_require();
    $name = 'milepost:bd-provision:' . $tenantId;
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$name]);
    if ((int)$lock->fetchColumn() !== 1) return $counts;
    try {
        $deadline = microtime(true) + $budgetSeconds;
        while (microtime(true) < $deadline) {
            $row = tenant_query($pdo, "SELECT r.*, c.name, c.suite_customer_id FROM bitdefender_provision_requests r
                JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
                WHERE r.tenant_id = ? AND r.state IN ('queued','submitted') AND r.next_attempt_at <= UTC_TIMESTAMP()
                ORDER BY r.next_attempt_at, r.id LIMIT 1", [$tenantId])->fetch(PDO::FETCH_ASSOC);
            if (!$row) break;
            $checked = mp_bd_auto_admin_transport($pdo, (int)$row['requested_by'], $transport, $deadline, $row);
            $decision = mp_bd_auto_process($pdo, $slug, $row, $raw, $config, $checked);
            // Commit the company result and its package enqueue together. A stopped worker cannot lose the second step.
            $pdo->beginTransaction();
            try {
                $current = tenant_query($pdo, 'SELECT c.suite_customer_id FROM clients c WHERE c.tenant_id = ? AND c.id = ? FOR UPDATE',
                    [$tenantId, $row['client_id']])->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    $pdo->commit();
                    continue;
                }
                if ($current['suite_customer_id'] !== $row['suite_customer_id']) {
                    $decision = ['state' => 'needs_admin', 'reason_code' => 'client_changed', 'next_attempt_at' => null] + $decision;
                }
                $saved = tenant_query($pdo, 'UPDATE bitdefender_provision_requests r
                    JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
                    SET r.state = ?, r.reason_code = ?, r.next_attempt_at = ?,
                        r.operation_ref = COALESCE(?, r.operation_ref), r.updated_at = UTC_TIMESTAMP()
                    WHERE r.tenant_id = ? AND r.id = ?',
                    [$decision['state'], $decision['reason_code'], $decision['next_attempt_at'], $decision['operation_ref'] ?? null,
                     $tenantId, $row['id']]);
                if ($saved->rowCount() === 1 && $decision['state'] === 'done' && $row['kind'] === 'company') {
                    $admin = mp_bd_auto_admin($pdo, (int)$row['requested_by']);
                    mp_bd_auto_insert($pdo, (int)$row['client_id'], 'package', $admin === null ? null : (int)$admin['id'],
                        $admin === null ? 'needs_admin' : 'queued', $admin === null ? 'admin_required' : '');
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            ++$counts['processed'];
            ++$counts[$decision['state']];
        }
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$name]);
    }
    return $counts;
}

/** The CLI needs the local display name only. Legacy names can contain control characters, URLs or pasted credentials. */
function mp_bd_auto_output_name(string $name, array $raw): string
{
    if (preg_match('~\p{C}|[a-z][a-z0-9+.-]*://|\b(?:www\.|mailto:|data:)|\b(?:op|cmp|pkg|ep|act|sync)_[a-f0-9]{32}\b'
        . '|\b[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\b~iu', $name) !== 0) return '[name withheld]';
    foreach ($raw as $key => $value) {
        if (is_string($key) && (str_ends_with($key, 'key_id') || str_ends_with($key, 'hmac_secret'))
            && is_string($value) && $value !== '' && str_contains($name, $value)) return '[name withheld]';
    }
    return $name;
}

/** Return the desired per-client action. Catalogue failure is never evidence for creating a package. */
function mp_bd_auto_plan_client(string $slug, array $client, array $companies, array $raw, array $config, ?callable $transport): array
{
    $customer = $client['suite_customer_id'];
    if (!mp_bd_customer_uuid_valid($customer)) return ['company', 'blocked:missing_customer_id'];
    if (!$companies['ok']) return ['company', 'blocked:catalogue_unavailable'];
    $binding = $companies['data']['bindings'][$customer] ?? null;
    $kind = $binding === null ? 'company' : 'package';
    $issue = mp_bd_auto_client_issue($client, $kind);
    if ($issue !== null) return [$kind, 'blocked:' . $issue];
    if ($binding !== null) {
        $packages = bd_customer_read($slug, $customer, 'packages', $raw, $transport);
        if (!$packages['ok'] || $packages['binding']['company_ref'] !== $binding['company_ref']) return [$kind, 'blocked:catalogue_unavailable'];
        if ($packages['data'] !== []) return [$kind, 'none'];
    }
    $history = mp_bd_auto_receipt($slug, $client + ['kind' => $kind, 'state' => 'queued', 'operation_ref' => null], $config, $transport);
    if (!$history['ok']) return [$kind, 'blocked:receipt_unavailable'];
    $state = $history['data']['operation']['state'] ?? null;
    if ($state === 'unknown') return [$kind, 'blocked:outcome_unknown'];
    if ($state === 'succeeded') return [$kind, 'blocked:receipt_unavailable']; // Verified earlier, absent in today's catalogue.
    if ($kind === 'company' && !in_array($state, ['creating','created'], true)
        && mp_bd_auto_name_exists($companies['data'], $client['name'])) return [$kind, 'blocked:company_name_exists'];
    return [$kind, 'create_' . $kind];
}

function mp_bd_auto_plan(PDO $pdo, string $slug, array $raw, ?callable $transport = null): array
{
    $config = mp_bd_provision_config($raw); // Planning uses existing identities even when automatic writes are switched off.
    if (!mp_bd_auto_scope($pdo, $config, $slug)) return [];
    $clients = tenant_query($pdo, 'SELECT c.id, c.name, c.suite_customer_id FROM clients c WHERE c.tenant_id = ? ORDER BY c.id',
        [tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    if (!$clients) return [];
    $companies = mp_bd_customer_read($slug, $raw, $transport);
    $rows = [];
    foreach ($clients as $client) {
        [$kind, $action] = mp_bd_auto_plan_client($slug, $client, $companies, $raw, $config, $transport);
        $rows[] = ['id' => (int)$client['id'], 'name' => mp_bd_auto_output_name($client['name'], $raw), 'kind' => $kind, 'action' => $action];
    }
    return $rows;
}

/** Bring a local, unsubmitted hold up to date with the catalogue already read by this apply. Keep all gateway receipts. */
function mp_bd_auto_refresh_hold(PDO $pdo, int $clientId, string $kind, int $adminId, string $state, string $reason): void
{
    tenant_query($pdo, "UPDATE bitdefender_provision_requests r
        JOIN clients c ON c.id = r.client_id AND c.tenant_id = r.tenant_id
        JOIN users u ON u.tenant_id = c.tenant_id AND u.id = ? AND u.role = 'admin' AND u.is_active = 1
        SET r.state = ?, r.reason_code = ?, r.requested_by = u.id, r.next_attempt_at = NULL
        WHERE r.tenant_id = ? AND r.client_id = ? AND r.kind = ? AND r.state = 'needs_admin'
          AND r.operation_ref IS NULL AND r.attempts = 0
          AND r.reason_code IN ('admin_required','missing_customer_id','name_invalid','company_name_too_long','company_name_exists','not_bound')",
        [$adminId, $state, $reason, tenant_require(), $clientId, $kind]);
}

function mp_bd_auto_apply(PDO $pdo, string $slug, array $raw, int $adminId, ?callable $transport = null): array
{
    if (!mp_bd_auto_scope($pdo, mp_bd_auto_config($raw), $slug) || mp_bd_auto_admin($pdo, $adminId) === null) {
        throw new RuntimeException('Automatic provisioning requires enabled settings and an active administrator on this team.');
    }
    $plan = mp_bd_auto_plan($pdo, $slug, $raw, mp_bd_auto_admin_transport($pdo, $adminId, $transport));
    foreach ($plan as $item) {
        if (mp_bd_auto_admin($pdo, $adminId) === null) throw new RuntimeException('The administrator is no longer active on this team.');
        $action = $item['action'];
        if ($item['kind'] === 'package') {
            mp_bd_auto_refresh_hold($pdo, $item['id'], 'company', $adminId, 'done', 'verified');
        }
        if (str_starts_with($action, 'create_')) {
            if (!mp_bd_auto_insert($pdo, $item['id'], $item['kind'], $adminId, 'queued', '')) {
                mp_bd_auto_retry($pdo, $slug, $raw, $item['id'], $item['kind'], $adminId);
            }
        } elseif ($action === 'none') {
            mp_bd_auto_refresh_hold($pdo, $item['id'], 'package', $adminId, 'done', 'package_available');
        } elseif (in_array($action, ['blocked:missing_customer_id','blocked:company_name_too_long','blocked:name_invalid',
            'blocked:company_name_exists','blocked:outcome_unknown'], true)) {
            $reason = substr($action, 8);
            if (!mp_bd_auto_insert($pdo, $item['id'], $item['kind'], $adminId, 'needs_admin', $reason)) {
                mp_bd_auto_refresh_hold($pdo, $item['id'], $item['kind'], $adminId, 'needs_admin', $reason);
            }
        }
    }
    return ['plan' => $plan, 'counts' => mp_bd_auto_run_tenant($pdo, $slug, $raw, 40, $transport)];
}

function mp_bd_auto_backfill_options(array $args): ?array
{
    $slug = null; $mode = null; $admin = null;
    foreach ($args as $arg) {
        if ($mode === null && in_array($arg, ['--plan','--apply'], true)) {
            $mode = $arg;
        } elseif ($slug === null && str_starts_with($arg, '--tenant=') && mp_security_gateway_tenant_valid(substr($arg, 9))) {
            $slug = substr($arg, 9);
        } elseif ($admin === null && preg_match('/^--admin-user-id=([1-9][0-9]{0,9})$/D', $arg, $m) === 1
            && (int)$m[1] <= 4294967295) {
            $admin = (int)$m[1];
        } else {
            return null;
        }
    }
    if ($slug === null || (($mode === '--apply') !== ($admin !== null))) return null;
    return ['slug' => $slug, 'apply' => $mode === '--apply', 'admin' => $admin];
}
