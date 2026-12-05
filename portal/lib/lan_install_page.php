<?php
/** Network page contracts for picking computers, reviewing an install and following its results. */
declare(strict_types=1);
require_once __DIR__ . '/lan_install.php';

const LAN_INSTALL_CHANGED = 'Something changed since your review, so check the install details again.';
const LAN_INSTALL_SESSION_COOKIE = 'EIGHTWEST_RMM'; // session_start_secure() in auth.php

/** Resolve a review POST for this administrator and return either a public view or a typed error flash. */
function lan_install_review(#[\SensitiveParameter] array $post, array $user): array
{
    return lan_install_page_request(null, $post, $user, false);
}

/** Recheck a confirm POST and return a fresh public review or a typed flash for the redirect. */
function lan_install_confirm(#[\SensitiveParameter] array $post, array $user): array
{
    return lan_install_page_request(null, $post, $user, true);
}

/** Handle either POST on the supplied connection and clock using the current portal configuration. */
function lan_install_page_request(?PDO $pdo, #[\SensitiveParameter] array $post, array $user, bool $confirm, ?int $now = null): array
{
    if (($user['role'] ?? '') !== 'admin' || !li_positive_id($user['id'] ?? null)) {
        return ['flash' => ['err', 'Only administrators can install over the network.']];
    }
    if (!lan_deploy_enabled() || li_method() === 'legacy') {
        return ['flash' => ['err', 'This install is unavailable.']];
    }
    $tenantId = tenant_require();
    $pdo ??= db();
    $clock = $now ?? (int)lan_install_db_time($pdo);
    $selection = lan_install_selection($pdo, $post, $user, $clock, $tenantId);
    if (isset($selection['flash'])) return $selection;
    $notice = '';
    if ($confirm) {
        $token = $post['token'] ?? null;
        $key = li_review_subkey(cfg('app_secret'));
        if (!is_string($token) || !li_review_verify($key, $token, $selection['facts'], $clock)) {
            $notice = LAN_INSTALL_CHANGED;
        } else {
            // These two times are taken only from the verified envelope.
            [, $issued, $expires] = explode('.', $token);
            $once = $selection['facts']['account']['mode'] === 'once'
                ? ['username' => $post['once_username'] ?? null, 'password' => $post['once_password'] ?? null] : null;
            if ($once !== null && !li_valid_once_account($once)) {
                $notice = 'Enter a username and password for this install.';
            } else {
                $result = lan_install_queue_reviewed($pdo, $selection, (int)$user['id'], $once, (int)$issued, (int)$expires, $now);
                if (isset($result['flash'])) return $result;
                $notice = $result['notice'];
            }
        }
    }
    // A review signed in the same second as existing work would be spent as soon as it was shown.
    // Wait for the next database second outside all write locks. Tests can supply that clock directly.
    $facts = $selection['facts'];
    $view = $selection['view'];
    $last = lan_install_last_created($pdo, $selection['tenant_id'], $facts['client_id'], array_column($view['nodes'], 'ip'), false);
    $time = $now ?? lan_install_db_time($pdo);
    if ($last !== null && $last >= (int)$time) {
        if ($now === null) {
            // A signal can interrupt sleep. Sign only a second we have actually observed on the writer's clock.
            for ($attempt = 0; $attempt < 2 && $last === (int)$time; $attempt++) {
                usleep((int)ceil(($last + 1 - $time) * 1000000));
                $time = lan_install_db_time($pdo);
            }
            if ($last >= (int)$time) return ['flash' => ['err', 'Try again shortly while the install clock catches up.']];
        } else {
            $time = $last + 1;
        }
    }
    $view['notice'] = $notice;
    $view['token'] = li_review_token(li_review_subkey(cfg('app_secret')), $facts, (int)$time);
    return ['view' => $view];
}

/** Resolve reviewed facts in order from current, tenant-owned records and the verified package. */
function lan_install_selection(PDO $pdo, #[\SensitiveParameter] array $post, array $user, int $now, int $tenantId): array
{
    $clientId = li_positive_id($post['client_id'] ?? null);
    if ($clientId === null || !lan_install_client_exists($pdo, $tenantId, $clientId)) {
        return ['flash' => ['err', 'Choose a client from the list.']];
    }
    $s24 = $post['s24'] ?? null;
    if (!is_string($s24) || !li_ipv4($s24 . '.0')) return ['flash' => ['err', 'Choose a valid network.']];
    $nodeError = ['flash' => ['err', 'Choose between 1 and 32 available computers on this network.']];
    $ids = [];
    if (!is_array($post['node_ids'] ?? null) || !$post['node_ids']) return $nodeError;
    foreach ($post['node_ids'] as $value) {
        $id = li_positive_id($value);
        if ($id === null) return $nodeError;
        $ids[$id] = $id;
        if (count($ids) > LI_MAX_TARGETS) return $nodeError;
    }
    sort($ids, SORT_NUMERIC);
    foreach ($ids as $id) {
        $node = lan_deploy_target_node($pdo, $id, $clientId, $tenantId);
        if (!$node || !lan_node_deployable($node) || lan_subnet24($node['ip']) !== $s24) return $nodeError;
    }
    $nodes = array_values(lan_install_node_details($pdo, $tenantId, $clientId, $ids));
    if (count($nodes) !== count($ids)) return $nodeError;
    foreach ($nodes as $node) {
        if (!lan_node_deployable($node) || lan_subnet24($node['ip']) !== $s24) return $nodeError;
    }
    $depId = li_positive_id($post['deployment_id'] ?? null);
    $dep = $depId === null ? null : lan_deploy_deployment_row($pdo, $depId, $clientId, $tenantId);
    if (!id_row_is_valid($dep, $now)) return ['flash' => ['err', 'Choose an active deployment for this client.']];
    $deployment = ['id' => $depId, 'label' => $dep['label'], 'site' => $dep['site'], 'bundle_rustdesk' => $dep['bundle_rustdesk'] ?? 1];
    $choice = $post['account'] ?? null;
    $account = ['mode' => $choice, 'cred_ref' => null];
    if ($choice === 'machine') {
        $accountLabel = "The sending computer's own account";
        $auditLabel = 'computer account';
    } elseif ($choice === 'once') {
        $accountLabel = 'An account for this install only';
        $auditLabel = 'one-time';
    } else {
        $id = is_string($choice) && str_starts_with($choice, 'stored:') ? li_positive_id(substr($choice, 7)) : null;
        $label = $id === null ? null : lan_install_account_label($pdo, $tenantId, $clientId, $id);
        if ($label === null) return ['flash' => ['err', 'Choose an account for this client.']];
        $account = ['mode' => 'stored', 'cred_ref' => $id];
        $auditLabel = $accountLabel = $label;
    }
    $baseUrl = rtrim((string)cfg('base_url', ''), '/');
    $pin = li_package_pin(APP_ROOT, (array)cfg('installer_delivery', []));
    $notReady = li_not_ready($pin, cfg('app_secret'), $baseUrl);
    if ($notReady !== null) return ['flash' => ['err', $notReady]];
    $route = lan_install_network_route($pdo, $tenantId, $clientId, $nodes[0]['ip'], li_method());
    if ($route['path'] !== 'v2') return ['flash' => ['err', 'No online computer on this network can run this install.']];
    $facts = li_review_facts(['user_id' => $user['id'], 'client_id' => $clientId, 's24' => $s24, 'node_ids' => $ids,
        'deployment_id' => $depId, 'account' => $account, 'package_sha256' => $pin['sha256']]);
    $view = ['client' => li_positive_id($post['client'] ?? null), 'client_id' => $clientId, 's24' => $s24, 'nodes' => $nodes,
        'sender' => $route['sender'], 'deployment' => $deployment, 'account' => $choice, 'account_label' => $accountLabel,
        'version' => $pin['version']];
    return ['tenant_id' => $tenantId, 'facts' => $facts, 'view' => $view, 'pin' => $pin, 'base_url' => $baseUrl, 'audit_account' => $auditLabel];
}

/** In one transaction lock the active tenant then the sender, check live targets with a locking read, queue and audit. */
function lan_install_queue_reviewed(PDO $pdo, array $selection, int $userId, #[\SensitiveParameter] ?array $onceAccount,
    int $issued, int $expires, ?int $now): array
{
    $tenantId = $selection['tenant_id'];
    $write = static function (PDO $pdo) use ($tenantId, $selection, $userId, $onceAccount, $issued, $expires, $now): array {
        $facts = $selection['facts'];
        $view = $selection['view'];
        $senderId = (int)$view['sender']['id'];
        $clientId = $facts['client_id'];
        $ips = array_column($view['nodes'], 'ip');
        if (lan_install_targets_busy($pdo, $tenantId, $clientId, $senderId, $ips)) {
            return ['flash' => ['err', 'An install is already in progress on a selected computer.']];
        }
        $last = lan_install_last_created($pdo, $tenantId, $clientId, $ips, true);
        if (($last !== null && $last >= $issued) || ($now ?? (int)lan_install_db_time($pdo)) >= $expires) {
            return ['notice' => LAN_INSTALL_CHANGED];
        }
        $targets = $refs = [];
        foreach ($view['nodes'] as $node) {
            $targets[] = ['ip' => $node['ip'], 'mac' => $node['mac'], 'name' => $node['hostname']];
            $refs[] = ['ip' => $node['ip'], 'node_id' => (int)$node['id']];
        }
        $payload = li_build_payload($facts['deployment_id'], $targets, $selection['pin'], $selection['base_url'], $facts['account']);
        $id = li_queue($pdo, $senderId, $userId, $clientId, $payload, $refs, $onceAccount);
        $detail = 'targets=' . count($refs) . ' nodes=' . implode(',', $facts['node_ids']) . ' dep=' . $facts['deployment_id']
            . ' account=' . $selection['audit_account'] . ' job#' . $id;
        mp_audit_write($pdo, $tenantId, $userId, $senderId, 'lan_install', $detail, client_ip(), true);
        return ['flash' => ['ok', 'Install queued on ' . lan_install_sender_name($view['sender']) . '.']];
    };
    try {
        return li_transaction($pdo, static fn() => mp_active_tenant_write($pdo, $tenantId, $write));
    } catch (Throwable) {
        return ['flash' => ['err', 'The install could not be queued.']];
    }
}

/** Return the chosen path and its eligible sending computer for this client's network. */
function lan_install_network_route(PDO $pdo, int $tenantId, int $clientId, string $ip, string $method): array
{
    $v2 = lan_wol_sender_for($pdo, $clientId, $ip, $tenantId, 'lan_install');
    $legacy = lan_wol_sender_for($pdo, $clientId, $ip, $tenantId, 'lan_deploy');
    $path = li_choose_path($method, $v2, $legacy);
    $sender = match ($path) { 'v2' => $v2, 'legacy' => $legacy, default => null };
    return ['path' => $path, 'sender' => $sender === null ? null : ['id' => (int)$sender['id'], 'hostname' => $sender['hostname']]];
}

/** Refuse an old-form POST unless its actual targets belong to this client's fallback network. */
function lan_install_legacy_refusal(PDO $pdo, #[\SensitiveParameter] array $post, string $method): ?array
{
    if ($method === 'legacy') return null;
    $refusal = ['err', 'This install is unavailable on the selected network.'];
    $tenantId = tenant_require();
    $clientId = li_positive_id($post['client_id'] ?? null);
    $s24 = $post['s24'] ?? null;
    if (!$clientId || !lan_install_client_exists($pdo, $tenantId, $clientId) || !is_string($s24) || !li_ipv4($s24 . '.0')) return $refusal;
    if (!empty($post['target_node'])) {
        $id = li_positive_id($post['target_node']);
        $node = $id ? lan_deploy_target_node($pdo, $id, $clientId, $tenantId) : null;
        $targets = $node === null ? [] : [$node];
    } else {
        $targets = lan_nodes_for_client($pdo, $clientId, $tenantId);
    }
    foreach ($targets as $node) {
        if (!lan_node_deployable($node) || lan_subnet24($node['ip']) !== $s24) continue;
        $route = lan_install_network_route($pdo, $tenantId, $clientId, $node['ip'], $method);
        return $route['path'] === 'legacy' ? null : $refusal;
    }
    return $refusal;
}

/** Return this client's latest targets keyed by IP and the old jobs whose IP has no newer-format target. */
function lan_install_verdict_sources(PDO $pdo, int $tenantId, int $clientId, array $legacyJobs): array
{
    $targets = lan_install_latest_targets($pdo, $tenantId)[$clientId] ?? [];
    return [$targets, array_diff_key($legacyJobs, $targets)];
}

/** Convert a target and its current matched computer's first check-in to ip, label, cls, text and done. */
function lan_install_target_status(array $row, ?int $enrolledTs, int $now): array
{
    $verdict = li_target_verdict($row, $enrolledTs, $now);
    $active = in_array($verdict['state'], ['queued', 'running'], true);
    $done = !$active;
    if ($active && !in_array($row['job_status'], ['queued', 'running'], true)) {
        [$label, $cls, $text] = ['Install failed', 'tag-error', 'No result was reported.'];
        $done = true;
    } else {
        [$label, $cls, $text] = match ($verdict['state']) {
            'queued' => ['Queued', 'tag-queued', 'Waiting for the sending computer.'],
            'running' => [ucfirst($row['state']), 'tag-running', match ($row['state']) {
                'checking' => 'Checking the computer before the install.',
                'copying' => 'Copying the installer.',
                'starting' => 'Starting the one-time task.',
                default => 'The installer is running.',
            }],
            'enrolled' => ['Checked in', 'tag-done', 'The computer checked in to Milepost.'],
            'installed_waiting' => ['Waiting for check-in', 'tag-running', 'The installer finished. Waiting for the first check-in.'],
            'never_enrolled' => ['Never checked in', 'tag-error', 'The installer finished over an hour ago. Check that the computer can reach Milepost.'],
            default => [$row['state'] === 'skipped' ? 'Skipped' : 'Install failed', 'tag-error',
                li_reason_text((string)($row['reason_code'] ?? ''), isset($row['msi_exit']) ? (int)$row['msi_exit'] : null)],
        };
    }
    if (($row['cleanup'] ?? '') === 'left') $text .= ' Installer folder left on the computer.';
    return ['ip' => $row['ip'], 'label' => $label, 'cls' => 'tag ' . $cls, 'text' => $text, 'done' => $done];
}

/** Use the same current enrollment time for the progress panel and its read-only refresh. */
function lan_install_job_status_rows(array $job, int $now): array
{
    $targets = [];
    foreach ($job['targets'] as $row) {
        $enrolled = !empty($row['enrolled_at']) ? strtotime($row['enrolled_at'] . ' UTC') : false;
        $targets[] = lan_install_target_status($row, $enrolled === false ? null : $enrolled, $now);
    }
    return $targets;
}

/** Read an existing PHP file session without creating one for a missing, expired or invented cookie. */
function lan_install_session_bytes(string $id): string
{
    // PHP's files handler accepts "depth;mode;directory" as well as a simple directory.
    $parts = explode(';', session_save_path());
    $dir = array_pop($parts);
    if ($dir === '') $dir = sys_get_temp_dir();
    $depth = (int)($parts[0] ?? 0);
    if ($depth < 0 || $depth > strlen($id)) return '';
    for ($i = 0; $i < $depth; $i++) $dir .= '/' . $id[$i];
    $path = $dir . '/sess_' . $id;
    $entry = @lstat($path);
    if (!$entry || ($entry['mode'] & 0170000) !== 0100000) return '';
    $file = @fopen($path, 'rb');
    if (!$file) return '';
    try {
        if (!flock($file, LOCK_SH)) return '';
        $stat = fstat($file);
        if (!$stat || !$stat['nlink'] || $stat['ino'] !== $entry['ino'] || $stat['dev'] !== $entry['dev']) return '';
        // Mirror the native files handler's ownership check, including on a shared temporary directory.
        if ($stat['uid'] !== 0) {
            $owners = function_exists('posix_geteuid') ? [posix_getuid(), posix_geteuid()] : [@fileowner('/proc/self')];
            if (!in_array($stat['uid'], $owners, true)) return '';
        }
        return (string)stream_get_contents($file);
    } finally { fclose($file); }
}

/** Authenticate only an existing portal session, without renewing, destroying or writing it. */
function lan_install_status_user(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $id = $_COOKIE[LAN_INSTALL_SESSION_COOKIE] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-zA-Z0-9,-]{1,256}\z/D', $id)) return null;
        if (session_module_name() === 'files') {
            $bytes = lan_install_session_bytes($id);
            if ($bytes === '') return null;
            // Let PHP decode its configured session format. The snapshot has no persistent writer,
            // including when PHP discards malformed serialized data during session_start().
            session_set_save_handler(new class($bytes) extends SessionHandler {
                public function __construct(#[\SensitiveParameter] private string $bytes) {}
                public function read(string $id): string { return $this->bytes; }
                public function write(string $id, string $data): bool { return true; }
                public function destroy(string $id): bool { return true; }
            });
        }
        session_name(LAN_INSTALL_SESSION_COOKIE);
        session_id($id);
        if (!@session_start(['read_and_close' => true, 'use_cookies' => false, 'use_trans_sid' => false,
            'cache_limiter' => '', 'gc_probability' => 0])) return null;
    }
    // current_user() also refreshes or destroys a session and audits refusals. Apply the same
    // identity decisions to this snapshot without invoking those interactive sign-in effects.
    $uid = li_positive_id($_SESSION['uid'] ?? null);
    if ($uid === null) return null;
    try {
        $mode = tenant_mode();
        $user = tenant_resolve_by('user_id', $uid);
        if (($user['role'] ?? '') !== 'admin') return null;
        $tenantId = tenant_resolve($user, $mode);
        if ($tenantId === null) return null;
        $tenant = auth_tenant_row($tenantId);
        $origin = auth_session_origin($_SESSION);
        $actor = ['id' => $uid, 'tenant_id' => $tenantId, 'role' => $user['role']];
        if ($origin === 'local') return local_password_tenant_decision($tenantId, $tenant)['ok'] ? $actor : null;
        if ($origin !== 'sso') return null;
        [$claims] = suite_sso_current_claims_reason();
        if ($claims === null || (array_key_exists('amr', $claims) && !suite_amr_valid($claims['amr']))
            || !suite_sso_session_decision($user, $tenant, $claims, $_SESSION)['ok']) return null;
        $sso = cfg('suite_sso', []);
        $access = suite_revocation_decision(suite_revocation_current($sso),
            (string)$_SESSION['suite_subject'], $_SESSION['suite_session_version'] ?? null);
        if ($access['action'] !== 'allow') return null;
        if (suite_mfa_policy_mode($sso['mfa_policy_mode'] ?? 'report') === 'enforce'
            && !suite_mfa_policy_evaluate($claims, time(), (int)($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE))['compliant']) return null;
        return $actor;
    } catch (Throwable) {
        return null;
    }
}

/** Build the authorized JSON response or an indistinguishable 404 object before the page layout starts. */
function lan_install_status_response(mixed $jobId, ?array $user, bool $deployOn, string $method, ?PDO $pdo = null, ?int $now = null): array
{
    $denied = ['status' => 404, 'body' => (object)[]];
    $id = li_positive_id($jobId);
    if (!$id || ($user['role'] ?? '') !== 'admin' || !li_positive_id($user['id'] ?? null)
        || !$deployOn || !in_array($method, ['v2', 'auto'], true)) return $denied;
    $bound = tenant_bound();
    $tenantId = array_key_exists('tenant_id', $user) ? li_positive_id($user['tenant_id']) : $bound;
    if ($tenantId === null || ($bound !== null && $bound !== $tenantId)) return $denied;
    $job = lan_install_job_targets($pdo ?? db(), $tenantId, $id);
    if ($job === null) return $denied;
    $rows = lan_install_job_status_rows($job, $now ?? time());
    $done = !in_array(false, array_column($rows, 'done'), true);
    foreach ($rows as &$row) unset($row['done']);
    unset($row);
    return ['status' => 200, 'body' => ['done' => $done, 'targets' => $rows]];
}

/** Encode the hidden fields shared by the pick, review and saved-account forms. */
function lan_install_hidden(array $fields): string
{
    $html = '';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . e($name) . '" value="' . e((string)$value) . '">';
    }
    return $html;
}

/** Name the sending computer even when the last report had no hostname. */
function lan_install_sender_name(array $sender): string
{
    return ($sender['hostname'] ?? '') !== '' ? $sender['hostname'] : 'sending computer #' . $sender['id'];
}

/** Render the new deploy account card, including eligible account types and last use. */
function lan_install_accounts_html(array $clients, array $accountsByClient, string $csrf, ?int $selectedClient): string
{
    $options = '<option value="">Choose a client</option>';
    $rows = '';
    $fields = ['csrf' => $csrf, 'client' => $selectedClient];
    foreach ($clients as $client) {
        $id = (int)$client['id'];
        $options .= '<option value="' . e((string)$id) . '"' . ($id === $selectedClient ? ' selected' : '') . '>' . e($client['name']) . '</option>';
        foreach ($accountsByClient[$id] ?? [] as $account) {
            $used = $account['last_used_at'] ?? null;
            $rows .= '<tr><td>' . e($client['name']) . '</td><td>' . e($account['label']) . '</td><td>' . e($account['username'])
                . '</td><td>' . e($used === null ? 'Never' : $used . ' UTC') . '</td><td>'
                . '<form method="post" data-confirm="Delete this account?" data-confirm-ok="Delete account" data-confirm-danger>'
                . lan_install_hidden($fields + ['action' => 'cred_delete', 'cred_id' => $account['id']])
                . '<button class="btn-sm btn-ghost">Delete</button></form></td></tr>';
        }
    }
    return '<section class="card li-accounts"><h3>Accounts for network installs</h3>'
        . '<p>Use a domain or local account that is an administrator on the computers you want to install on. '
        . 'Windows can block remote access for local accounts.</p><form method="post" class="inline-form" autocomplete="off">'
        . lan_install_hidden($fields + ['action' => 'cred_add'])
        . '<label>Client<select name="client_id" required>' . $options . '</select></label>'
        . '<label>Label<input name="label" maxlength="64" required></label>'
        . '<label>Username<input name="username" maxlength="128" required></label>'
        . '<label>Password<input name="password" type="password" autocomplete="new-password" required></label>'
        . '<button class="btn-sm btn-primary">Save account</button></form>'
        . ($rows === '' ? '' : '<div class="li-table"><table class="grid"><thead><tr><th>Client</th><th>Label</th><th>Username</th>'
            . '<th>Last used</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>') . '</section>';
}

/** Render this network's pick form or its explanation for an older or unavailable install. */
function lan_install_pick_html(array $route, string $formId, int $clientId, string $s24, array $deployments,
    array $accounts, string $csrf, ?int $selectedClient): string
{
    if ($route['path'] === 'legacy') return '<p>This network uses the older install because no computer on it has the newer agent yet.</p>';
    if ($route['path'] !== 'v2') return '<p>No online computer on this network can run the install.</p>';
    $options = '';
    foreach ($deployments as $dep) {
        $label = $dep['label'] . (($dep['site'] ?? '') !== '' ? ' · ' . $dep['site'] : '')
            . ((int)($dep['bundle_rustdesk'] ?? 1) === 1 ? ' (with remote control)' : ' (without remote control)');
        $options .= '<option value="' . e((string)$dep['id']) . '">' . e($label) . '</option>';
    }
    $choices = '<option value="machine">The sending computer&#39;s own account</option>'
        . '<option value="once" selected>An account typed in for this install only</option>';
    foreach ($accounts as $account) {
        $choices .= '<option value="' . e('stored:' . $account['id']) . '">' . e($account['label'] . ' (' . $account['username'] . ')') . '</option>';
    }
    return '<form method="post" id="' . e($formId) . '" class="li-pick" data-li-pick>'
        . '<h4>Install over the network</h4><p>Select up to 32 computers below. Sending computer &middot; ' . e(lan_install_sender_name($route['sender'])) . '</p>'
        . lan_install_hidden(['csrf' => $csrf, 'client' => $selectedClient, 'action' => 'lan_install_review', 'client_id' => $clientId, 's24' => $s24])
        . '<div class="inline-form"><label>Add to<select name="deployment_id" required>' . $options . '</select></label>'
        . '<label>Sign in with<select name="account">' . $choices . '</select></label>'
        . '<label class="check"><input type="checkbox" data-li-all> Select all computers</label>'
        . '<button class="btn-sm btn-primary"' . ($deployments ? '' : ' disabled') . '>Review install</button></div>'
        . ($deployments ? '' : '<p>Choose an active deployment for this client before installing.</p>') . '</form>';
}

/** Render one form-associated, labeled node-ID checkbox when the discovered computer is eligible. */
function lan_install_checkbox_html(string $formId, array $node): string
{
    if (!lan_node_deployable($node)) return '';
    $name = ($node['hostname'] ?? '') !== '' ? $node['hostname'] : $node['ip'];
    return '<label class="check li-select"><input type="checkbox" form="' . e($formId) . '" name="node_ids[]" value="'
        . e((string)$node['id']) . '" aria-label="' . e('Select ' . $name . ' (' . $node['ip'] . ')') . '"> Select</label>';
}

/** Render the reviewed identities, choices, notice, Back link and explicit confirm form. */
function lan_install_review_html(array $view, string $csrf): string
{
    $dep = $view['deployment'];
    $rows = $nodeFields = '';
    foreach ($view['nodes'] as $node) {
        $rows .= '<tr><td>' . e(($node['hostname'] ?? '') !== '' ? $node['hostname'] : 'Unknown name') . '</td><td>'
            . e($node['ip']) . '</td><td>' . e(($node['mac'] ?? '') !== '' ? $node['mac'] : 'Unknown') . '</td></tr>';
        $nodeFields .= lan_install_hidden(['node_ids[]' => $node['id']]);
    }
    $back = $view['client'] === null ? 'network.php' : 'network.php?client=' . (int)$view['client'];
    $count = count($view['nodes']);
    return '<section class="card li-review"><a href="' . e($back) . '">Back to Network</a><h1>Review install over the network</h1>'
        . (empty($view['notice']) ? '' : '<p class="alert" role="status">' . e($view['notice']) . '</p>')
        . '<h2>Selected computers</h2><div class="li-table"><table class="grid"><thead><tr><th>Name</th><th>IP address</th><th>MAC address</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table></div><dl class="li-details">'
        . '<dt>Sending computer</dt><dd>' . e(lan_install_sender_name($view['sender'])) . '</dd><dt>Add to</dt><dd>'
        . e($dep['label'] . (($dep['site'] ?? '') !== '' ? ' · ' . $dep['site'] : '')) . '</dd><dt>Sign in with</dt><dd>'
        . e($view['account_label']) . '</dd><dt>Installer version</dt><dd>' . e($view['version']) . '</dd></dl>'
        . '<p>The sending computer copies the installer to each selected computer, creates a one-time task to run it, then removes both.</p>'
        . '<form method="post" autocomplete="off" class="li-confirm">'
        . lan_install_hidden(['csrf' => $csrf, 'client' => $view['client'], 'action' => 'lan_install_confirm',
            'client_id' => $view['client_id'], 's24' => $view['s24'], 'deployment_id' => $dep['id'], 'account' => $view['account'], 'token' => $view['token']])
        . $nodeFields . ($view['account'] === 'once' ? '<div class="inline-form"><label>Username<input name="once_username" maxlength="128" required></label>'
            . '<label>Password<input name="once_password" type="password" autocomplete="new-password" required></label></div>' : '')
        . '<button class="btn-primary">Install on ' . e((string)$count) . ($count === 1 ? ' computer' : ' computers') . '</button></form></section>';
}

/** Render the per-computer chip from the same label, class and sentence used in status JSON. */
function lan_install_chip_html(array $display, ?int $jobId = null): string
{
    $identity = $jobId === null ? '' : ' data-li-chip="' . e((string)$jobId) . '" data-li-ip="' . e($display['ip']) . '"';
    return '<span class="li-result"' . $identity . '><span data-li-label class="' . e($display['cls']) . '">' . e($display['label'])
        . '</span> <span data-li-text class="small muted">' . e($display['text']) . '</span></span>';
}

/** Render the job's targets and mark the panel for polling while any target is unfinished. */
function lan_install_progress_html(array $job, int $now): string
{
    $rows = '';
    $done = true;
    foreach (lan_install_job_status_rows($job, $now) as $i => $display) {
        $name = $job['targets'][$i]['host_name'] ?? '';
        $rows .= '<li data-li-ip="' . e($display['ip']) . '"><strong>' . e($name !== '' ? $name : $display['ip']) . '</strong> '
            . lan_install_chip_html($display) . '</li>';
        if (!$display['done']) $done = false;
    }
    return '<section class="li-progress" data-li-status="' . e((string)$job['id']) . '" data-li-done="' . ($done ? '1' : '0')
        . '"><h4>Install progress</h4><ul aria-live="polite">' . $rows . '</ul></section>';
}

/** Load the versioned Network selection and progress script on the new page only. */
function lan_install_script_html(): string
{
    return '<script defer src="assets/js/lan-install.js?v=' . e(MP_ASSET_VER . '-lan2') . '"></script>';
}
