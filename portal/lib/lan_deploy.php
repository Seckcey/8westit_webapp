<?php
/**
 * Milepost — LAN push-deploy (PR 2): config gate, deploy-credential crypto, and payload build.
 *
 * Independent kill-switch from lan_discovery: config `lan_deploy.enabled` (DEFAULT OFF,
 * malformed = off). While off, the Network page hides every Deploy control and no install job
 * can be queued.
 *
 * INSTALLER (rule 6): the sending agent installs the SIGNED, UNMODIFIED MSI. The job carries
 * only a short-lived install ticket and the manifest URL; the agent reads the enrollment key
 * from installer_manifest.php into memory, fetches installer_artifact.php, checks the SHA-256
 * and the Authenticode signer, and passes the key to Windows Installer on the target as the
 * ENROLLKEY property. Nothing here, and no endpoint, writes the key into an MSI any more.
 *
 * CREDENTIAL MODEL (approved design): an optional per-client deploy account lets pushes run
 * unattended. Raw passwords are NEVER stored: secret_enc is AES-256-GCM under a key derived
 * solely from app_secret (same trust class as the Phase 1D install tickets). Decryption happens
 * in exactly one place — ld_cred_decrypt_for() — called ONLY by the api/jobs.php claim path,
 * which injects the plaintext into the lan_deploy payload at claim time (in-memory; the jobs
 * row persists just the cred_ref id). ld_cred_decrypt_for() also requires the cred's client to
 * match the CLAIMING agent's client, so a cred can never leak across client boundaries through
 * a forged/mis-scoped job.
 *
 * The lib is PDO-injected plumbing (mp_job_insert philosophy) apart from the config-only gate.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';   // Phase 7 / T-SR: credential ownership is a tenant boundary
require_once __DIR__ . '/installer_delivery.php';   // pure: delivery mode, secret and URL checks

/** Master kill-switch (config lan_deploy.enabled), independent of lan_discovery. */
function lan_deploy_enabled(): bool
{
    $l = cfg('lan_deploy', []);
    return is_array($l) && !empty($l['enabled']);
}

/** Domain-separated AES key from app_secret (binary). Never logged, never stored. */
function ld_key(): string
{
    return hash_hkdf('sha256', (string)cfg('app_secret', ''), 32, 'milepost:lan-deploy-creds:v1');
}

/** AES-256-GCM seal: returns iv(12) || tag(16) || ciphertext (binary). */
function ld_encrypt(string $plaintext): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plaintext, 'aes-256-gcm', ld_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false || strlen($tag) !== 16) {
        throw new RuntimeException('ld_encrypt: AES-GCM failed');
    }
    return $iv . $tag . $ct;
}

/** Open a sealed blob; null on any tamper/malformation (fail closed — never a wrong password). */
function ld_decrypt(string $blob): ?string
{
    if (strlen($blob) < 29) return null;               // iv(12) + tag(16) + at least 1 byte ct
    $iv  = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $ct  = substr($blob, 28);
    $pt = openssl_decrypt($ct, 'aes-256-gcm', ld_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($pt) ? $pt : null;
}

/** List a client's deploy credentials WITHOUT secrets (network.php admin card). */
function ld_creds_for_client(PDO $pdo, int $clientId): array
{
    $s = $pdo->prepare(
        'SELECT id, client_id, label, username, created_at FROM lan_deploy_creds
         WHERE client_id = ? ORDER BY label'
    );
    $s->execute([$clientId]);
    return $s->fetchAll();
}

/** All credentials, secrets excluded, grouped by client (network.php). */
function ld_creds_all(PDO $pdo): array
{
    // T-SR: credential metadata is tenant-bounded through clients.
    $byClient = [];
    $s = tenant_prepare($pdo,
        'SELECT cr.id, cr.client_id, cr.label, cr.username, cr.created_at
           FROM lan_deploy_creds cr
           JOIN clients c ON c.id = cr.client_id AND c.tenant_id = ?
          ORDER BY cr.label'
    );
    $s->execute([tenant_require()]);
    foreach ($s->fetchAll() as $r) {
        $byClient[(int)$r['client_id']][] = $r;
    }
    return $byClient;
}

/** Store a new deploy credential (admin action). Returns the new id; throws on duplicate label. */
function ld_cred_add(PDO $pdo, int $clientId, string $label, string $username, string $password, int $userId): int
{
    $label = mb_substr(trim($label), 0, 64);
    $username = mb_substr(trim($username), 0, 128);
    if ($clientId <= 0 || $label === '' || $username === '' || $password === '') {
        throw new InvalidArgumentException('client, label, username, and password are all required');
    }
    // T-SR remediation round 2 (2026-08-10): the client id arrives straight from the POST body and
    // was never proven to belong to the acting tenant — so a tenant-2 admin could plant a deploy
    // credential under a tenant-1 client, where the owner would see it as their own. Proven HERE
    // rather than at the call site so every future caller inherits it, exactly like ld_cred_delete().
    $own = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
    $own->execute([$clientId, tenant_require()]);
    if (!$own->fetch()) {
        throw new InvalidArgumentException('client, label, username, and password are all required');
    }
    $pdo->prepare(
        'INSERT INTO lan_deploy_creds (client_id, label, username, secret_enc, created_by)
         VALUES (?,?,?,?,?)'
    )->execute([$clientId, $label, $username, ld_encrypt($password), $userId]);
    return (int)$pdo->lastInsertId();
}

function ld_cred_delete(PDO $pdo, int $credId): void
{
    // T-SR: refuse to delete a credential that belongs to another tenant. The caller's render only
    // shows credentials for this tenant, but the POST could be forged, so verify before DELETE.
    $s = tenant_prepare($pdo,
        'DELETE cr FROM lan_deploy_creds cr
         JOIN clients c ON c.id = cr.client_id AND c.tenant_id = ?
         WHERE cr.id = ?'
    );
    $s->execute([tenant_require(), $credId]);
}

/**
 * THE ONLY decryption path (see header): returns ['username'=>…,'password'=>…] or null.
 * $claimingClientId must be the CLAIMING agent's client — a cred never crosses clients.
 */
function ld_cred_decrypt_for(PDO $pdo, int $credId, ?int $claimingClientId, bool $lock = false): ?array
{
    $s = $pdo->prepare('SELECT client_id, username, secret_enc FROM lan_deploy_creds WHERE id = ?'
        . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$credId]);
    $row = $s->fetch();
    if (!$row) return null;
    // NULL-safe: a NULL-client agent may not use any credential.
    if ($claimingClientId === null || (int)$row['client_id'] !== $claimingClientId) return null;
    $pw = ld_decrypt((string)$row['secret_enc']);
    if ($pw === null) return null;
    return ['username' => (string)$row['username'], 'password' => $pw];
}

/** The manifest endpoint the sending agent reads. The agent accepts exactly this path on the portal host. */
function ld_manifest_url(string $baseUrl): string
{
    return rtrim($baseUrl, '/') . '/installer_manifest.php';
}

/**
 * Why an install over the network cannot be queued right now, in words for the admin, or null
 * when it can. PURE (takes the config values). The sending agent installs only through the
 * immutable manifest and artifact endpoints, which stay dormant unless delivery mode is
 * 'immutable' and the app secret is real; and the portal address is handed to Windows Installer
 * as a property, so it must be a plain https address.
 */
function ld_delivery_not_ready($deliveryCfgRaw, $appSecret, string $baseUrl): ?string
{
    if (!id_mode_is_immutable($deliveryCfgRaw)) {
        return 'Installs over the network need signed installer delivery, which is not turned on for this portal (installer_delivery.mode).';
    }
    if (!id_app_secret_ok($appSecret)) {
        return 'Installs over the network are unavailable: the portal secret is not set up.';
    }
    if (!id_portal_url_is_cmd_safe($baseUrl)) {
        return 'Installs over the network are unavailable: the portal address (base_url) must be a plain https address.';
    }
    return null;
}

/** Most targets one lan_deploy job may carry (the agent enforces the same cap). */
const LD_MAX_TARGETS = 32;

/**
 * Build the lan_deploy job payload (JSON). Carries NO plaintext credentials, NO raw enrollment
 * key and NO installer hash: creds ride by cred_ref (decrypted at claim), and the key, the
 * artifact URL and its SHA-256 come from the ticket-authenticated manifest the agent fetches.
 */
function ld_build_payload(array $targets, string $manifestUrl, string $installTicket,
                          ?int $credRef, bool $allowInteractive): string
{
    $clean = [];
    foreach ($targets as $t) {
        $t = trim((string)$t);
        if (filter_var($t, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !in_array($t, $clean, true)) {
            $clean[] = $t;
        }
    }
    $p = [
        'targets'           => array_slice($clean, 0, LD_MAX_TARGETS),
        'manifest_url'      => $manifestUrl,
        'install_ticket'    => $installTicket,
        'allow_interactive' => $allowInteractive,
    ];
    if ($credRef !== null && $credRef > 0) $p['cred_ref'] = $credRef;
    return json_encode($p, JSON_UNESCAPED_SLASHES);
}

/** Longest per-target detail kept from a job output. The agent's own lines are far shorter. */
const LD_DETAIL_MAX = 200;

/**
 * Parse the per-target lines of a lan_deploy job output (agent LanDeployer.BuildOutput):
 * one "lan_deploy: …" summary line, then "ip: detail" per target. PURE.
 *
 * The output is written by the sending computer, so it is UNTRUSTED INPUT: a line counts only
 * when it is exactly "<IPv4>: <detail>", at most LD_MAX_TARGETS targets are read, the first
 * line for an IP wins (a later line can never overwrite an earlier result), and the detail is
 * reduced to printable ASCII and capped at LD_DETAIL_MAX. Callers still escape it on output.
 *
 * Returns [ip => ['kind' => …, 'detail' => …]]. Kind is derived from the exact detail
 * prefixes the agent emits (LanDeployer.cs): 'installed', 'auth-failed', 'smb-unreachable',
 * 'failed', 'skipped', 'invalid'; anything unparseable is 'unknown' — never guessed.
 */
function ld_parse_target_outcomes(string $output): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', trim($output)) as $line) {
        $line = trim($line);
        if ($line === '' || stripos($line, 'lan_deploy:') === 0) continue;
        if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\s*(.*)$/', $line, $m)) continue;
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) continue;
        if (isset($out[$m[1]])) continue;
        if (count($out) >= LD_MAX_TARGETS) break;
        $d = substr(trim((string)preg_replace('/[^\x20-\x7E]+/', ' ', $m[2])), 0, LD_DETAIL_MAX);
        if (preg_match('/^installed \(exit (?:0|3010, reboot required)\)(?:; staged folder left)?$/', $d)) $kind = 'installed';
        elseif (stripos($d, 'auth failed') === 0)         $kind = 'auth-failed';
        elseif (stripos($d, 'smb unreachable') === 0)     $kind = 'smb-unreachable';
        elseif (stripos($d, 'skipped') === 0)             $kind = 'skipped';
        elseif (stripos($d, 'invalid target') === 0)      $kind = 'invalid';
        elseif (preg_match('/^(msiexec exit|wmi install failed|wmi exec failed|windows installer service|copy\/exec failed|smb connect failed|completion marker unreadable|timeout after)/i', $d)) $kind = 'failed';
        else                                              $kind = 'unknown';
        $out[$m[1]] = ['kind' => $kind, 'detail' => $d];
    }
    return $out;
}

/**
 * Did a pushed install actually produce a managed agent? PURE — same philosophy as
 * lan_wake_verdict() (lib/lan.php): the agent's "installed (exit 0)" proves only that
 * msiexec succeeded; enrollment is the outcome the operator actually wanted, and a machine
 * that installed but never enrolled must NOT look like a success.
 *
 * States: 'none' (no deploy job ever targeted this IP), 'queued'/'running' (job unfinished),
 * 'not_installed' (job finished, this target's outcome was not installed — detail carried),
 * 'installed_waiting' (installed, inside the grace window, no enrollment yet),
 * 'enrolled' (an agent enrolled at/after the install and now matches the node),
 * 'never_enrolled' (installed, grace expired, still no enrollment).
 *
 * A match from BEFORE the install proves nothing (it is the stale link that was already
 * there), so only an enrollment timestamp at or after the job's finished_at counts.
 *
 * @param ?array $job  latest lan_deploy job touching this IP:
 *                     ['status' => …, 'finished_at' => ?string(UTC), 'output' => ?string]
 * @param ?int   $enrolledTs unix ts of the matching agent's enrollment (agents.created_at), if matched
 */
function ld_deploy_verdict(?array $job, string $targetIp, ?int $enrolledTs, int $nowTs,
                           int $graceSec = 3600): array
{
    if ($job === null) return ['state' => 'none'];

    $status = (string)($job['status'] ?? '');
    if ($status === 'queued' || $status === 'running') return ['state' => $status];

    $outcomes = ld_parse_target_outcomes((string)($job['output'] ?? ''));
    $outcome = $outcomes[$targetIp] ?? null;
    if ($outcome === null) {
        return ['state' => 'not_installed', 'detail' => 'no per-target result in job output'];
    }
    if ($outcome['kind'] !== 'installed') {
        return ['state' => 'not_installed', 'kind' => $outcome['kind'], 'detail' => $outcome['detail']];
    }

    $finishedTs = null;
    if (!empty($job['finished_at'])) {
        $parsed = strtotime((string)$job['finished_at'] . ' UTC');
        if ($parsed !== false) $finishedTs = $parsed;
    }
    if ($finishedTs === null) {
        // An install claim without a finish time cannot be assessed — say so honestly.
        return ['state' => 'not_installed', 'kind' => $outcome['kind'], 'detail' => 'job has no recorded finish time'];
    }

    if ($enrolledTs !== null && $enrolledTs >= $finishedTs) {
        return ['state' => 'enrolled', 'seconds' => $enrolledTs - $finishedTs];
    }
    if (($nowTs - $finishedTs) <= $graceSec) {
        return ['state' => 'installed_waiting', 'seconds' => $nowTs - $finishedTs, 'detail' => $outcome['detail']];
    }
    return ['state' => 'never_enrolled', 'seconds' => $nowTs - $finishedTs, 'detail' => $outcome['detail']];
}

/** Operator-facing sentence for a deploy verdict — names the real suspects instead of shrugging. */
function ld_deploy_verdict_text(array $verdict): string
{
    switch ($verdict['state'] ?? '') {
        case 'queued':
            return 'Deploy queued — waiting for an online agent on this network to pick it up.';
        case 'running':
            return 'Deploy is running on the sending agent.';
        case 'not_installed':
            return 'The agent was NOT installed on this machine'
                 . (!empty($verdict['detail']) ? ' — ' . $verdict['detail'] : '') . '.';
        case 'installed_waiting':
            return 'Installed ' . (int)round(((int)($verdict['seconds'] ?? 0)) / 60)
                 . ' min ago — waiting for the machine to enroll (it checks in within a few minutes of install).';
        case 'enrolled':
            return 'Enrolled — this machine checked in ' . (int)($verdict['seconds'] ?? 0)
                 . 's after the install finished.';
        case 'never_enrolled':
            return 'Installer reported success ' . (int)round(((int)($verdict['seconds'] ?? 0)) / 60)
                 . ' min ago, but the machine never enrolled. The usual suspects: the 8WestIT Agent '
                 . 'service failed to start on the target, the enrollment key expired or hit its use '
                 . 'limit between queue and install, the machine went offline right after install, or '
                 . 'its firewall blocks HTTPS to the portal. Check the service and the Dashboard.';
    }
    return '';
}

/** Display-safe view of a lan_deploy payload for job lists (drops ticket + cred_ref values). */
function ld_redact_payload(string $payload): string
{
    $p = json_decode($payload, true);
    if (!is_array($p)) return 'lan_deploy';
    $n = isset($p['targets']) && is_array($p['targets']) ? count($p['targets']) : 0;
    return 'lan_deploy: ' . $n . ' target(s)'
        . (!empty($p['cred_ref']) ? ' +stored creds' : '')
        . (!empty($p['allow_interactive']) ? ' +console-prompt' : '');
}
