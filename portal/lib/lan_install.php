<?php
/** Portal contracts for installing the signed core package over the network. */
declare(strict_types=1);
require_once __DIR__ . '/windows_package.php';
require_once __DIR__ . '/endpoint_shell_policy.php';

/** Maximum number of distinct IPv4 targets in one job. */
const LI_MAX_TARGETS = 32;

/** The public review envelope carries issue time, expiry and a hex HMAC. */
const LI_REVIEW_FORM = 'li1\.([0-9]{1,19})\.([0-9]{1,19})\.[0-9a-f]{64}';

/** Per-target progress and final states recorded by the portal. */
const LI_STATES = ['queued', 'checking', 'copying', 'starting', 'installing', 'installed', 'failed', 'skipped'];

/** Reason codes shared by final results and progress reports. */
const LI_REASONS = [
    'smb_unreachable', 'mac_changed', 'outside_subnet', 'auth_failed', 'auth_local_account_filtered',
    'task_service_blocked', 'task_create_failed', 'copy_failed', 'msi_exit', 'msi_busy', 'timeout', 'budget',
    'package_untrusted', 'package_revocation_offline', 'package_changed',
];

/** Return the configured LAN install method, defaulting to legacy. */
function li_method(): string
{
    $config = function_exists('cfg') ? cfg('lan_deploy', []) : [];
    $method = is_array($config) ? ($config['method'] ?? null) : null;
    return in_array($method, ['auto', 'v2'], true) ? $method : 'legacy';
}

/** Verify the published core, close its handle and return its package pin, or null if unavailable. */
function li_package_pin(string $appRoot, array $deliveryCfg): ?array
{
    try {
        $catalog = mp_wp2_load($appRoot, $deliveryCfg);
        if ($catalog === null) return null;
        $core = mp_wp2_open_core($appRoot, $catalog);
    } catch (RuntimeException $e) {
        return null;
    }
    try {
        return ['catalog_sha256' => $catalog['catalog_sha256'], 'sha256' => $core['sha256'],
            'bytes' => $core['bytes'], 'version' => $catalog['versions']['agent']];
    } finally {
        fclose($core['handle']);
    }
}

/** Select the four publishable fields using the same digest and agent version grammar as the core catalog. */
function li_pin_fields(?array $pin): ?array
{
    $version = $pin['version'] ?? null;
    if (!mp_wp_digest($pin['catalog_sha256'] ?? null) || !mp_wp_digest($pin['sha256'] ?? null)
        || !id_is_pos_int($pin['bytes'] ?? null) || !is_string($version)
        || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)) return null;
    foreach (explode('.', $version) as $part) {
        if ((float)$part > 2147483647) return null;
    }
    return ['catalog_sha256' => $pin['catalog_sha256'], 'sha256' => $pin['sha256'],
        'bytes' => $pin['bytes'], 'version' => $version];
}

/** Apply the portal's installer URL policy to the complete input, including its last byte. */
function li_valid_base_url(string $baseUrl): bool
{
    return trim($baseUrl) === $baseUrl && id_portal_url_is_cmd_safe($baseUrl);
}

/** Explain a missing prerequisite to the administrator, or return null when ready. */
function li_not_ready(?array $pin, $appSecret, string $baseUrl): ?string
{
    if (li_pin_fields($pin) === null) return 'Publish a verified core installer before queuing an install over the network.';
    if (!id_app_secret_ok($appSecret)) return 'Configure the portal signing key before queuing an install over the network.';
    if (!li_valid_base_url($baseUrl)) return 'Configure a secure portal address before queuing an install over the network.';
    return null;
}

/** Select v2, legacy or none from the method and eligible sending computers. */
function li_choose_path(string $method, ?array $v2Sender, ?array $legacySender): string
{
    if ($method === 'v2') return $v2Sender !== null ? 'v2' : 'none';
    if ($method === 'auto' && $v2Sender !== null) return 'v2';
    return $legacySender !== null ? 'legacy' : 'none';
}

/** Select the account mode and its reference without copying any supplied account material. */
function li_account_choice(array $account): array
{
    $mode = $account['mode'] ?? null;
    $ref = $account['cred_ref'] ?? null;
    if ($mode === 'stored') {
        if (!id_is_pos_int($ref)) throw new InvalidArgumentException('Invalid stored deploy account reference.');
    } elseif (!in_array($mode, ['once', 'machine'], true) || $ref !== null) {
        throw new InvalidArgumentException('Invalid deploy account choice.');
    }
    return ['mode' => $mode, 'cred_ref' => $ref];
}

/** Accept positive integers and their exact decimal spelling, including IDs returned as strings by PDO. */
function li_review_id(mixed $value): int
{
    if (id_is_pos_int($value)) return $value;
    if (is_string($value)) {
        $id = (int)$value;
        if ($id > 0 && (string)$id === $value) return $id;
    }
    throw new InvalidArgumentException('Invalid review ID.');
}

/** Canonicalize every reviewed fact in a fixed order, treating selected node IDs as a set. */
function li_review_facts(array $facts): array
{
    if (!id_keys_exact($facts, ['client_id', 's24', 'node_ids', 'deployment_id', 'account', 'package_sha256', 'user_id'])
        || !is_string($facts['s24']) || filter_var($facts['s24'] . '.0', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        || !mp_wp_digest($facts['package_sha256']) || !is_array($facts['node_ids'])
        || !array_is_list($facts['node_ids']) || $facts['node_ids'] === [] || !is_array($facts['account'])) {
        throw new InvalidArgumentException('Invalid install review.');
    }
    $account = $facts['account'];
    if (array_diff_key($account, ['mode' => true, 'cred_ref' => true])) throw new InvalidArgumentException('Invalid reviewed account.');
    if (isset($account['cred_ref'])) $account['cred_ref'] = li_review_id($account['cred_ref']);
    $nodes = [];
    foreach ($facts['node_ids'] as $node) $nodes[li_review_id($node)] = true;
    $ids = array_keys($nodes);
    sort($ids, SORT_REGULAR);
    return ['client_id' => li_review_id($facts['client_id']), 's24' => $facts['s24'], 'node_ids' => $ids,
        'deployment_id' => li_review_id($facts['deployment_id']), 'account' => li_account_choice($account),
        'package_sha256' => $facts['package_sha256'], 'user_id' => li_review_id($facts['user_id'])];
}

/** Bind the reviewed install facts to the reviewer and a limited lifetime. */
function li_review_token(string $subkey, array $facts, int $now, int $ttl = 600): string
{
    $ttl = max(1, min(600, $ttl));
    if (strlen($subkey) < 32 || $now < 0 || $now > PHP_INT_MAX - $ttl) {
        throw new InvalidArgumentException('Invalid review signing key or time.');
    }
    $expires = $now + $ttl;
    $message = json_encode(['lan-install-review-v1', $now, $expires, li_review_facts($facts)], JSON_THROW_ON_ERROR);
    return 'li1.' . $now . '.' . $expires . '.' . hash_hmac('sha256', $message, $subkey);
}

/** Verify the review against the submitted facts and the current time. */
function li_review_verify(string $subkey, string $token, array $facts, int $now): bool
{
    if (strlen($subkey) < 32 || strlen($token) > 108
        || !preg_match('/^' . LI_REVIEW_FORM . '$/D', $token, $parts)) return false;
    $issued = (int)$parts[1];
    $expires = (int)$parts[2];
    $ttl = $expires - $issued;
    if ((string)$issued !== $parts[1] || (string)$expires !== $parts[2]
        || $ttl < 1 || $ttl > 600 || $now < $issued || $now >= $expires) return false;
    try {
        return hash_equals(li_review_token($subkey, $facts, $issued, $ttl), $token);
    } catch (InvalidArgumentException $e) {
        return false;
    }
}

/** Only canonical IPv4 strings can identify a target in either a job or its results. */
function li_ipv4(mixed $ip): bool
{
    return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
}

/** Normalize six hex octets, either compact or separated consistently by colons or hyphens. */
function li_mac(mixed $mac): ?string
{
    if (!is_string($mac) || !preg_match('/^(?:[a-f0-9]{12}|[a-f0-9]{2}([:-])[a-f0-9]{2}(?:\1[a-f0-9]{2}){4})$/iD', $mac)) return null;
    $hex = str_replace([':', '-'], '', strtoupper($mac));
    return implode(':', str_split($hex, 2));
}

/** Strip controls and bound the discovery name to its 255-character column. */
function li_host_name(mixed $name): ?string
{
    if (!is_string($name)) return null;
    $plain = preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name);
    if ($plain === null || trim($plain) === '') return null;
    // Removing a line break can hide the start of a credential label or join two pieces of a token.
    if ($plain !== $name && str_contains(li_redact_text($name), '[redacted')) return null;
    $safe = li_redact_text(trim($plain));
    return str_contains($safe, '[redacted') ? null : mb_substr($safe, 0, 255, 'UTF-8');
}

/** Encode the deployment, bounded targets, pinned package, portal address and account reference. */
function li_build_payload(int $deploymentId, array $targets, array $pin, string $baseUrl, array $account): string
{
    if ($deploymentId < 1) throw new InvalidArgumentException('Invalid deployment ID.');
    $package = li_pin_fields($pin);
    if ($package === null) throw new InvalidArgumentException('Invalid core installer pin.');
    if (!li_valid_base_url($baseUrl)) throw new InvalidArgumentException('Invalid portal address.');
    $choice = li_account_choice($account);
    $selected = [];
    foreach ($targets as $target) {
        if (!is_array($target)) continue;
        $ip = $target['ip'] ?? null;
        if (!li_ipv4($ip) || isset($selected[$ip])) continue;
        $selected[$ip] = ['ip' => $ip, 'mac' => li_mac($target['mac'] ?? null), 'name' => li_host_name($target['name'] ?? null)];
        if (count($selected) === LI_MAX_TARGETS) break;
    }
    if (!$selected) throw new InvalidArgumentException('Select at least one valid target.');
    return json_encode(['deployment_id' => $deploymentId, 'targets' => array_values($selected),
        'package' => $package, 'base_url' => $baseUrl, 'account' => $choice], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Check whether a target may advance from its recorded state to the reported state. */
function li_state_can_move(string $from, string $to): bool
{
    if (in_array($from, ['installed', 'failed', 'skipped'], true)) return false;
    $current = array_search($from, LI_STATES, true);
    $next = array_search($to, LI_STATES, true);
    return $current !== false && $next !== false && $next > $current;
}

/** Describe a target reason for the administrator, including the installer exit code when applicable. */
function li_reason_text(string $code, ?int $msiExit): string
{
    return match ($code) {
        'smb_unreachable' => 'The sending computer could not reach file sharing on the selected computer.',
        'mac_changed' => 'This network address now belongs to a different device.',
        'outside_subnet' => 'The selected computer is outside the sending computer’s local network.',
        'auth_failed' => 'The selected computer did not accept the deploy account.',
        'auth_local_account_filtered' => 'Windows restricted remote administrator access for this local deploy account.',
        'task_service_blocked' => 'The sending computer could not reach Task Scheduler on the selected computer.',
        'task_create_failed' => 'Windows could not create the scheduled task for the install.',
        'copy_failed' => 'The sending computer could not copy the installer to the selected computer.',
        'msi_exit' => $msiExit === null ? 'Windows Installer reported a failure.' : "Windows Installer returned exit code $msiExit.",
        'msi_busy' => 'Windows Installer is busy with another installation.',
        'timeout' => 'The install took longer than the time allowed for this computer.',
        'budget' => 'The job ran out of time before this computer could finish.',
        'package_untrusted' => 'The sending computer could not verify the core installer.',
        'package_revocation_offline' => 'The sending computer needs internet access to the certificate authority to check the installer’s revocation status.',
        'package_changed' => 'Queue the install again because the published installer changed after review.',
        default => 'The sending computer could not confirm the install outcome.',
    };
}

/** Remove enrollment values, signed tickets and credential-bearing text before any display-length cut. */
function li_redact_text(string $text): string
{
    $text = mp_et_redact($text);
    $text = preg_replace('/' . LI_REVIEW_FORM . '/', '[redacted]', $text) ?? '';
    // Installer tickets are two base64url segments. The shared free-text scrubber handles other credential forms.
    $text = preg_replace('/\beyJ[A-Za-z0-9_-]++\.[A-Za-z0-9_-]++(?:\.[A-Za-z0-9_-]++)?/', '[redacted]', $text) ?? '';
    $text = preg_replace('~https?://[^\s/@]+@[^\s/]+~i', '[redacted address]', $text) ?? '';
    // A labeled or quoted value can span words or lines. Retain only the diagnostic before the assignment.
    $label = 'password|passwd|(?:client[_ -]?|app[_ -]?)?secret|(?:api|enroll(?:ment)?)[_ -]?key'
        . '|(?:(?:install|enroll(?:ment)?|access|auth)[_ -]?)?(?:ticket|token)|authorization';
    $text = preg_replace('/\b(?:' . $label . ')\b["\']?\s*[:=].*|\bBearer\s+\S.*/is', '[redacted]', $text) ?? '';
    return endpoint_shell_scrub($text);
}

/** Fit a redacted diagnostic into 200 bytes without cutting through a UTF-8 character. */
function li_detail(mixed $detail): string
{
    return is_string($detail) ? mb_strcut(li_redact_text($detail), 0, 200, 'UTF-8') : '';
}

/** Extract bounded, redacted per-target results from the sending computer's final JSON. */
function li_parse_final(string $output): array
{
    // 64 KiB covers a full batch with escaped details. Reject oversized input before decoding it.
    if (strlen($output) > 65536) return [];
    $report = json_decode($output, false, 16);
    if (!$report instanceof stdClass || !is_array($report->targets ?? null)) return [];
    $results = [];
    $seen = [];
    foreach ($report->targets as $row) {
        if (!$row instanceof stdClass) continue;
        $ip = $row->ip ?? null;
        if (!li_ipv4($ip) || isset($seen[$ip])) continue;
        $seen[$ip] = true;
        if (!in_array($row->state ?? null, LI_STATES, true)) continue;
        $reason = $row->reason_code ?? null;
        $exit = $row->msi_exit ?? null;
        $cleanup = $row->cleanup ?? null;
        $results[$ip] = [
            'ip' => $ip, 'state' => $row->state,
            'reason_code' => in_array($reason, LI_REASONS, true) ? $reason : null,
            'msi_exit' => is_int($exit) && $exit >= 0 && $exit <= 65535 ? $exit : null,
            'cleanup' => in_array($cleanup, ['done', 'left'], true) ? $cleanup : 'none',
            'detail' => li_detail($row->detail ?? null),
        ];
        if (count($results) === LI_MAX_TARGETS) break;
    }
    return $results;
}

/** Relate the target's progress and finish time to its matching agent's first enrollment. */
function li_target_verdict(array $targetRow, ?int $enrolledTs, int $now, int $grace = 3600): array
{
    if ($targetRow === []) return ['state' => 'none'];
    $state = $targetRow['state'] ?? null;
    if ($state === 'queued') return ['state' => 'queued'];
    if (in_array($state, ['checking', 'copying', 'starting', 'installing'], true)) return ['state' => 'running'];
    if (!in_array($state, ['installed', 'failed', 'skipped'], true)) {
        return ['state' => 'not_installed', 'detail' => 'no per-target result in job output'];
    }
    $detail = li_detail($targetRow['detail'] ?? null);
    if ($state !== 'installed') {
        $kind = $state === 'skipped' ? 'skipped' : match ($targetRow['reason_code'] ?? null) {
            'auth_failed', 'auth_local_account_filtered' => 'auth-failed',
            'smb_unreachable' => 'smb-unreachable',
            default => 'failed',
        };
        return ['state' => 'not_installed', 'kind' => $kind, 'detail' => $detail];
    }
    $at = $targetRow['finished_at'] ?? null;
    $finished = is_string($at) && $at !== '' ? strtotime($at . ' UTC') : false;
    if ($finished === false) return ['state' => 'not_installed', 'kind' => 'installed', 'detail' => 'job has no recorded finish time'];
    if ($enrolledTs !== null && $enrolledTs >= $finished) return ['state' => 'enrolled', 'seconds' => $enrolledTs - $finished];
    $seconds = $now - $finished;
    return ['state' => $seconds <= $grace ? 'installed_waiting' : 'never_enrolled', 'seconds' => $seconds, 'detail' => $detail];
}

/** Derive the hex HKDF subkey reserved for signing install reviews. */
function li_review_subkey($appSecret): string
{
    throw new LogicException('not implemented');
}

/** Queue the sender's job, reviewed targets and optional sealed one-time account atomically. */
function li_queue(PDO $pdo, int $senderId, int $userId, int $clientId, string $payload, array $targets, ?array $onceAccount): int
{
    throw new LogicException('not implemented');
}

/** Resolve the owning agent's delivery-only fields and consume any one-time account. */
function li_claim_secrets(PDO $pdo, array $job, array $agent, string $appSecret): ?array
{
    throw new LogicException('not implemented');
}

/** Apply a progress report to the owning agent's running job and return its HTTP outcome. */
function li_progress_apply(PDO $pdo, int $agentId, array $in): array
{
    throw new LogicException('not implemented');
}

/** Close each remaining nonterminal target with the missing-result detail. */
function li_close_unfinished(PDO $pdo, int $jobId): void
{
    throw new LogicException('not implemented');
}

/** Reconcile the recorded result, close unfinished targets and discard any remaining account. */
function li_finish(PDO $pdo, int $jobId, string $output): void
{
    throw new LogicException('not implemented');
}

/** Check job ownership, running state and the four fields of the current package pin. */
function li_package_authorize(PDO $pdo, int $agentId, int $jobId, ?array $currentPin): array
{
    throw new LogicException('not implemented');
}

/** Remove expired or finished jobs' one-time accounts and return the number removed. */
function li_sweep(PDO $pdo, int $now): int
{
    throw new LogicException('not implemented');
}
