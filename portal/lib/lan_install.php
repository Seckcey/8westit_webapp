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
        if (!isset($catalog['catalog_sha256'], $catalog['versions']['agent'])) return null;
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

/** Parse a positive integer or its exact decimal spelling without coercion or overflow. */
function li_positive_id(mixed $value): ?int
{
    if (id_is_pos_int($value)) return $value;
    if (is_string($value)) {
        $id = (int)$value;
        if ($id > 0 && (string)$id === $value) return $id;
    }
    return null;
}

/** Require a canonical ID for a reviewed fact, including IDs returned as strings by PDO. */
function li_review_id(mixed $value): int
{
    return li_positive_id($value) ?? throw new InvalidArgumentException('Invalid review ID.');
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
    $text = preg_replace('/\b(?:cred_user|cred_pass|enroll_token)\b.*|\b(?:' . $label . ')\b["\']?\s*[:=].*|\bBearer\s+\S.*/is',
        '[redacted]', $text) ?? '';
    return endpoint_shell_scrub($text);
}

/** Fit a redacted diagnostic into 200 bytes without cutting through a UTF-8 character. */
function li_detail(mixed $detail): string
{
    return is_string($detail) ? mb_strcut(li_redact_text($detail), 0, 200, 'UTF-8') : '';
}

/** Extract bounded, redacted per-target results from the sending computer's final JSON. */
function li_parse_final(string $output, bool $requireKnownReason = false): array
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
        if ($requireKnownReason && $reason !== null && !in_array($reason, LI_REASONS, true)) continue;
        $results[$ip] = li_result_fields((array)$row);
        if (count($results) === LI_MAX_TARGETS) break;
    }
    return $results;
}

/** Normalize a target's validated IP/state and its optional diagnostic fields for either result path. */
function li_result_fields(array $row): array
{
    $reason = $row['reason_code'] ?? null;
    $exit = $row['msi_exit'] ?? null;
    $cleanup = $row['cleanup'] ?? null;
    return ['ip'=>$row['ip'], 'state'=>$row['state'], 'reason_code'=>in_array($reason, LI_REASONS, true) ? $reason : null,
        'msi_exit'=>is_int($exit) && $exit >= 0 && $exit <= 65535 ? $exit : null,
        'cleanup'=>in_array($cleanup, ['done','left'], true) ? $cleanup : 'none', 'detail'=>li_detail($row['detail'] ?? null)];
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
function li_review_subkey(#[\SensitiveParameter] $appSecret): string
{
    if (!is_string($appSecret) || strlen($appSecret) < 32) throw new InvalidArgumentException('Invalid review key.');
    return bin2hex(hash_hkdf('sha256', $appSecret, 32, 'milepost:lan-install-review:v1'));
}

/** Compare the exact typed fields of a wire object without prescribing the order of its keys. */
function li_matches_object(mixed $wire, array $expected): bool
{
    return $wire instanceof stdClass && count((array)$wire) === count($expected)
        && array_replace($expected, (array)$wire) === $expected;
}

/** Accept only the complete wire shape and values that the P1 payload builder can produce. */
function li_decode_payload(string $payload): ?array
{
    $wire = json_decode($payload, false, 16);
    if (!$wire instanceof stdClass || !id_keys_exact((array)$wire, ['deployment_id','targets','package','base_url','account'])
        || !id_is_pos_int($wire->deployment_id) || !is_string($wire->base_url) || !is_array($wire->targets)
        || count($wire->targets) > LI_MAX_TARGETS || !$wire->account instanceof stdClass || !$wire->package instanceof stdClass) return null;
    try {
        $targets = array_map(static fn($t) => (array)$t, $wire->targets);
        $built = json_decode(li_build_payload($wire->deployment_id, $targets, (array)$wire->package,
            $wire->base_url, (array)$wire->account), true, 16, JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException | JsonException) { return null; }
    if (!li_matches_object($wire->account, $built['account']) || !li_matches_object($wire->package, $built['package'])
        || count($wire->targets) !== count($built['targets'])) return null;
    foreach ($built['targets'] as $i => $target) {
        if (!li_matches_object($wire->targets[$i], $target)) return null;
    }
    return $built;
}

/** Commit one library operation atomically, or undo just its writes inside a caller's transaction. */
function li_transaction(PDO $pdo, callable $work): mixed
{
    static $sequence = 0;
    $savepoint = null;
    if ($pdo->inTransaction()) {
        $savepoint = 'li_operation_' . ++$sequence;
        if ($pdo->exec("SAVEPOINT $savepoint") === false) throw new RuntimeException('Install transaction unavailable.');
    } elseif (!$pdo->beginTransaction()) throw new RuntimeException('Install transaction unavailable.');
    try {
        $result = $work();
        $committed = $savepoint === null ? $pdo->commit() : $pdo->exec("RELEASE SAVEPOINT $savepoint") !== false;
        if (!$committed) throw new RuntimeException('Install transaction unavailable.');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            if ($savepoint === null) $pdo->rollBack();
            else {
                try {
                    if ($pdo->exec("ROLLBACK TO SAVEPOINT $savepoint") === false
                        || $pdo->exec("RELEASE SAVEPOINT $savepoint") === false) throw new RuntimeException('Install rollback unavailable.');
                } catch (Throwable) {
                    // A parent may record a refusal only after its partial writes are gone.
                    if ($pdo->inTransaction()) $pdo->rollBack();
                }
            }
        }
        throw $e;
    }
}

/** Validate the exact strings that must round-trip through the agent's JSON claim. */
function li_valid_once_account(#[\SensitiveParameter] array $account): bool
{
    $user = $account['username'] ?? null;
    $pass = $account['password'] ?? null;
    return is_string($user) && strlen($user) <= 512 && is_string($pass) && $pass !== '' && strlen($pass) <= 256
        && mb_check_encoding($user, 'UTF-8') && mb_check_encoding($pass, 'UTF-8') && mb_strlen($user, 'UTF-8') <= 128
        && preg_match('/\S/u', $user) === 1
        && !preg_match('/[\x00-\x1f\x7f]/', $user) && !preg_match('/[\x00-\x1f\x7f]/', $pass);
}

/** Queue the sender's job, reviewed targets and optional sealed one-time account atomically. */
function li_queue(PDO $pdo, int $senderId, int $userId, int $clientId, #[\SensitiveParameter] string $payload, array $targets,
    #[\SensitiveParameter] ?array $onceAccount): int
{
    $data = li_decode_payload($payload);
    if ($data === null || $senderId < 1 || $userId < 1 || $clientId < 1 || count($targets) !== count($data['targets'])
        || (($data['account']['mode'] === 'once') !== ($onceAccount !== null))
        || ($onceAccount !== null && !li_valid_once_account($onceAccount))) throw new InvalidArgumentException('Invalid install request.');
    $nodes = [];
    foreach ($targets as $target) {
        if (!is_array($target)) throw new InvalidArgumentException('Invalid install targets.');
        $ip = $target['ip'] ?? null;
        $node = $target['node_id'] ?? null;
        if (!li_ipv4($ip) || array_key_exists($ip, $nodes) || ($node !== null && li_positive_id($node) === null)) {
            throw new InvalidArgumentException('Invalid install targets.');
        }
        $nodes[$ip] = $node === null ? null : (int)$node;
    }
    if (array_diff(array_column($data['targets'], 'ip'), array_keys($nodes))) throw new InvalidArgumentException('Invalid install targets.');
    require_once __DIR__ . '/jobs.php';
    require_once __DIR__ . '/lan.php';
    require_once __DIR__ . '/lan_deploy.php';
    $tenantId = tenant_require();
    $enqueue = static function (PDO $pdo) use ($tenantId,$senderId,$userId,$clientId,$payload,$data,$nodes,$onceAccount): int {
        $sender = tenant_query($pdo, 'SELECT a.id FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
            WHERE a.id=? AND a.tenant_id=? AND a.client_id=? AND a.is_archived=0 FOR UPDATE', [$tenantId,$senderId,$tenantId,$clientId]);
        if ($sender->fetchColumn() === false) throw new InvalidArgumentException('Invalid sending computer.');
        foreach ($nodes as $ip => $node) {
            if ($node !== null && (lan_deploy_target_node($pdo, $node, $clientId, $tenantId)['ip'] ?? null) !== $ip) {
                throw new InvalidArgumentException('Invalid install targets.');
            }
        }
        $id = mp_job_insert($pdo, $senderId, $userId, 'lan_install', $payload);
        $insert = $pdo->prepare('INSERT INTO lan_install_targets (job_id,client_id,node_id,ip,mac,host_name) VALUES (?,?,?,?,?,?)');
        foreach ($data['targets'] as $target) {
            $insert->execute([$id,$clientId,$nodes[$target['ip']],$target['ip'],$target['mac'],$target['name']]);
        }
        if ($onceAccount !== null) {
            try {
                $sealed = ld_encrypt(json_encode(['job_id'=>$id, 'password_b64'=>base64_encode($onceAccount['password'])],
                    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } catch (Throwable) { throw new RuntimeException('Install account unavailable.'); }
            $pdo->prepare('INSERT INTO lan_install_job_secrets (job_id,username,secret_enc,created_at) VALUES (?,?,?,UTC_TIMESTAMP())')
                ->execute([$id,$onceAccount['username'],$sealed]);
        }
        return $id;
    };
    try {
        return li_transaction($pdo, static fn() => mp_active_tenant_write($pdo, $tenantId, $enqueue));
    } catch (PDOException) {
        throw new RuntimeException('Install queue unavailable.');
    }
}

/** Resolve the owning agent's delivery-only fields and consume any one-time account. */
function li_claim_secrets(PDO $pdo, array $job, array $agent, #[\SensitiveParameter] string $appSecret): ?array
{
    $jobId = li_positive_id($job['id'] ?? null);
    $agentId = li_positive_id($agent['id'] ?? null);
    $clientId = li_positive_id($agent['client_id'] ?? null);
    if ($jobId === null || $agentId === null || $clientId === null || ($job['job_type'] ?? null) !== 'lan_install'
        || !is_string($job['payload'] ?? null) || ($data = li_decode_payload($job['payload'])) === null) return null;
    require_once __DIR__ . '/lan_deploy.php';
    $insidePickup = $pdo->inTransaction();
    try {
        return li_transaction($pdo, static function () use ($pdo,$job,$jobId,$agentId,$clientId,$data,$appSecret): ?array {
            $owned = li_owned_job($pdo, $agentId, $jobId, true);
            if ($owned === null || $owned['status'] !== 'running' || (int)$owned['client_id'] !== $clientId
                || $owned['payload'] !== $job['payload']) return null;
            $deploymentId = $data['deployment_id'];
            $key = tenant_query($pdo, 'SELECT k.* FROM enrollment_keys k JOIN clients c ON c.id=k.client_id AND c.tenant_id=?
                WHERE k.id=? AND k.client_id=? FOR SHARE', [tenant_require(),$deploymentId,$clientId])->fetch(PDO::FETCH_ASSOC);
            if (!id_row_is_valid($key ?: null, time()) || ($token = mp_et_make($appSecret, $deploymentId)) === null) return null;
            $fields = ['enroll_token'=>$token];
            $mode = $data['account']['mode'];
            if ($mode === 'machine') {
                li_discard_secret($pdo, $jobId);
                return $fields;
            }
            if ($mode === 'stored') {
                $ref = $data['account']['cred_ref'];
                // A locking read sees rotations committed since the polling transaction's first snapshot.
                $account = ld_cred_decrypt_for($pdo, $ref, $clientId, lock: true);
                if (!is_string($account['username'] ?? null) || !mb_check_encoding($account['username'], 'UTF-8')
                    || !is_string($account['password'] ?? null) || !mb_check_encoding($account['password'], 'UTF-8')) return null;
                $pdo->prepare('UPDATE lan_deploy_creds SET last_used_at=UTC_TIMESTAMP(), last_used_job_id=? WHERE id=? AND client_id=?')
                    ->execute([$jobId,$ref,$clientId]);
                mp_audit_write($pdo, tenant_require(), null, $agentId, 'lan_install_cred_use', 'job#'.$jobId, client_ip(), true);
            } else {
                $lock = $pdo->prepare('SELECT username,secret_enc FROM lan_install_job_secrets WHERE job_id=? FOR UPDATE');
                $lock->execute([$jobId]);
                $row = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$row || ($plain = ld_decrypt($row['secret_enc'])) === null) return null;
                $sealed = json_decode($plain, true, 4);
                if (!is_array($sealed) || !id_keys_exact($sealed, ['job_id','password_b64'])
                    || $sealed['job_id'] !== $jobId || !is_string($sealed['password_b64'])) return null;
                $account = ['username'=>$row['username'], 'password'=>base64_decode($sealed['password_b64'], true)];
                if (!li_valid_once_account($account)) return null;
                if (li_discard_secret($pdo, $jobId) !== 1) throw new RuntimeException('Install account unavailable.');
            }
            return $fields + ['cred_user'=>$account['username'], 'cred_pass'=>$account['password']];
        });
    } catch (Throwable) {
        // A deadlock can undo the caller's pickup as well as the secret read. Its owner must recover the transaction.
        if ($insidePickup && !$pdo->inTransaction()) throw new RuntimeException('Install pickup rolled back.');
        return null;
    }
}

/** Erase only this job's one-time account on delivery, refusal or final receipt. */
function li_discard_secret(PDO $pdo, int $jobId): int
{
    $delete = $pdo->prepare('DELETE FROM lan_install_job_secrets WHERE job_id=?');
    if (!$delete->execute([$jobId])) throw new RuntimeException('Install account unavailable.');
    return $delete->rowCount();
}

/** Read the install only through its current agent, client and tenant, optionally locking the relationship. */
function li_owned_job(PDO $pdo, int $agentId, int $jobId, bool $lock = false): ?array
{
    $s = tenant_prepare($pdo, 'SELECT j.status,j.payload,a.client_id FROM jobs j
        JOIN agents a ON a.id=j.agent_id JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE j.id=? AND j.agent_id=? AND j.job_type="lan_install" AND a.tenant_id=? AND a.is_archived=0
          AND NOT EXISTS (SELECT 1 FROM lan_install_targets t WHERE t.job_id=j.id AND t.client_id<>a.client_id)'
        . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$jobId,$agentId,tenant_require()]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Under the job lock, apply one normalized report and distinguish an absent, repeated or illegal target. */
function li_move_target(PDO $pdo, int $jobId, int $clientId, array $row, bool $canUpdate = true): int
{
    $read = $pdo->prepare('SELECT state FROM lan_install_targets WHERE job_id=? AND client_id=? AND ip=? FOR UPDATE');
    $read->execute([$jobId,$clientId,$row['ip']]);
    $from = $read->fetchColumn();
    if ($from === false) return 404;
    if (!$canUpdate) return 409;
    $to = $row['state'];
    if ($from === $to) return 200;
    if (!li_state_can_move($from, $to)) return 409;
    $terminal = in_array($to, ['installed','failed','skipped'], true);
    $pdo->prepare('UPDATE lan_install_targets SET state=?, reason_code=?, msi_exit=?, cleanup=?, detail=?,
        started_at=COALESCE(started_at, UTC_TIMESTAMP()), finished_at=IF(?, UTC_TIMESTAMP(), NULL)
        WHERE job_id=? AND client_id=? AND ip=?')
        ->execute([$to,$row['reason_code'],$row['msi_exit'],$row['cleanup'],$row['detail'],(int)$terminal,$jobId,$clientId,$row['ip']]);
    return 200;
}

/** Apply a progress report to the owning agent's running job and return its HTTP outcome. */
function li_progress_apply(PDO $pdo, int $agentId, array $in): array
{
    $id = $in['job_id'] ?? null;
    $reason = $in['reason_code'] ?? null;
    if (!id_is_pos_int($id) || !li_ipv4($in['ip'] ?? null) || !in_array($in['state'] ?? null, LI_STATES, true)
        || ($reason !== null && !in_array($reason, LI_REASONS, true))) return ['ok'=>false,'http'=>400];
    $row = li_result_fields($in);
    $http = li_transaction($pdo, static function () use ($pdo,$agentId,$id,$row): int {
        $job = li_owned_job($pdo, $agentId, $id, true);
        if ($job === null) return 404;
        return li_move_target($pdo, $id, (int)$job['client_id'], $row, $job['status'] === 'running');
    });
    return ['ok'=>$http === 200, 'http'=>$http];
}

/** Close each remaining nonterminal target with the missing-result detail. */
function li_close_unfinished(PDO $pdo, int $jobId): void
{
    $pdo->prepare('UPDATE lan_install_targets SET state="failed", reason_code=NULL, detail="No result was reported.",
        started_at=COALESCE(started_at, UTC_TIMESTAMP()), finished_at=UTC_TIMESTAMP()
        WHERE job_id=? AND state NOT IN ("installed","failed","skipped")')->execute([$jobId]);
}

/** Reconcile a locked terminal install. The minute sweep passes null to replay its durable receipt. */
function li_reconcile_targets(PDO $pdo, int $jobId, int $tenantId, ?string $output): void
{
    // The result handler needs the original client. Cron replays only to matching target clients and closes missing ones.
    $job = tenant_query($pdo, 'SELECT c.id AS client_id, LEFT(j.output,65537) AS output FROM jobs j JOIN agents a ON a.id=j.agent_id
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id
        WHERE j.id=? AND j.job_type="lan_install" AND j.status IN ("done","error") AND a.tenant_id=?
          AND (?=1 OR (c.id IS NOT NULL AND NOT EXISTS
              (SELECT 1 FROM lan_install_targets t WHERE t.job_id=j.id AND t.client_id<>a.client_id))) FOR UPDATE',
        [$jobId,$tenantId,(int)($output === null)], $tenantId);
    $receipt = $job->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) return;
    if ($receipt['client_id'] !== null) {
        foreach (li_parse_final($output ?? (string)$receipt['output'], true) as $row) {
            li_move_target($pdo, $jobId, (int)$receipt['client_id'], $row);
        }
    }
    li_close_unfinished($pdo, $jobId);
    li_discard_secret($pdo, $jobId);
}

/** Reconcile the recorded result, close unfinished targets and discard any remaining account. */
function li_finish(PDO $pdo, int $jobId, string $output): void
{
    try {
        $reconcile = static fn() => li_reconcile_targets($pdo, $jobId, tenant_require(), $output);
        $standalone = !$pdo->inTransaction();
        try { li_transaction($pdo, $reconcile); }
        catch (PDOException $e) {
            // If both attempts fail, the next successful minute sweep replays the receipt and closes unfinished targets.
            if ($standalone && in_array((int)($e->errorInfo[1] ?? 0), [1205,1213], true)) li_transaction($pdo, $reconcile);
        }
    } catch (Throwable) { /* Target reconciliation cannot invalidate a committed job result. */ }
}

/** Check job ownership, running state and the four fields of the current package pin. */
function li_package_authorize(PDO $pdo, int $agentId, int $jobId, ?array $currentPin): array
{
    $job = li_owned_job($pdo, $agentId, $jobId);
    if ($job === null) return ['http'=>404];
    if ($job['status'] !== 'running') return ['http'=>403];
    $payload = json_decode($job['payload'], true, 16);
    $pinned = $payload['package'] ?? null;
    $pin = li_pin_fields($currentPin);
    if ($pin === null || !is_array($pinned) || li_pin_fields($pinned) !== $pin) return ['http'=>410];
    return ['http'=>200, 'pin'=>$pin];
}

/** Remove expired accounts, repair unfinished targets of terminal installs, and return the number of accounts removed. */
function li_sweep(PDO $pdo, int $now): int
{
    $s = $pdo->prepare('DELETE s FROM lan_install_job_secrets s LEFT JOIN jobs j ON j.id=s.job_id
        WHERE j.id IS NULL OR j.status NOT IN ("queued","running") OR s.created_at < ?');
    $s->execute([gmdate('Y-m-d H:i:s', $now - 7200)]);
    $removed = $s->rowCount();
    $pending = $pdo->prepare('SELECT DISTINCT t.job_id,a.tenant_id FROM lan_install_targets t
        JOIN jobs j ON j.id=t.job_id JOIN agents a ON a.id=j.agent_id AND a.tenant_id>0
        WHERE t.job_id>? AND j.job_type="lan_install" AND j.status IN ("done","error")
          AND t.state NOT IN ("installed","failed","skipped") ORDER BY t.job_id LIMIT 32');
    $after = 0;
    do {
        $pending->execute([$after]);
        $jobs = $pending->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jobs as $job) {
            $after = (int)$job['job_id'];
            try { li_transaction($pdo, static fn() => li_reconcile_targets($pdo, $after, (int)$job['tenant_id'], null)); }
            catch (PDOException) { /* Keep processing other jobs. This receipt remains eligible on the next tick. */ }
        }
    } while (count($jobs) === 32);
    return $removed;
}
