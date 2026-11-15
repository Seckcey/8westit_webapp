<?php
/** Automatic native upgrades use the existing signed job protocol, with a system receipt. */
declare(strict_types=1);
require_once __DIR__ . '/script_runs.php';
require_once __DIR__ . '/update_policy.php';
require_once __DIR__ . '/native_update.php';

function native_auto_update_storage_ready(PDO $pdo): bool
{
    try {
        $q = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='agent_auto_updates'");
        return $q->fetchColumn() !== false;
    } catch (Throwable $e) { return false; }
}

function native_auto_update_enabled(): bool
{
    $au = cfg('agent_update', []);
    return is_array($au) && ($au['enabled'] ?? false) === true
        && ($au['fleet_wide'] ?? true) === true;
}

/** All published architectures of a platform form one immutable release identity. */
function native_auto_update_release(array $config, string $platform): ?array
{
    $releases = $config['releases'][$platform] ?? null;
    if (!is_array($releases) || $releases === []) return null;
    $identities = []; $version = null;
    try {
        foreach ($releases as $arch => $release) {
            if (!is_array($release)) return null;
            $manifest = mp_native_release_manifest($release, $platform, (string)$arch, 0);
            if ($version !== null && $version !== $manifest['version']) return null;
            $version = $manifest['version'];
            $identities[(string)$arch] = $manifest;
        }
        ksort($identities);
        return ['version' => $version, 'sha256' => hash('sha256', json_encode($identities, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
    } catch (Throwable $e) { return null; }
}

function native_auto_update_eligible(array $agent, array $config, ?array $release): bool
{
    $platform = mp_agent_platform($agent);
    return native_auto_update_enabled() && !agent_update_policy_state($agent)['held']
        && $release !== null && mp_native_scope_allowed($agent, $config)
        && mp_agent_supports_capability($agent, 'native_jobs_' . $platform)
        && mp_agent_supports_capability($agent, 'native_update_' . $platform)
        && version_compare($release['version'], (string)($agent['agent_version'] ?? ''), '>');
}

function native_auto_update_receipt(PDO $pdo, int $tenantId, int $agentId, int $jobId): ?array
{
    $q = tenant_prepare($pdo, 'SELECT * FROM agent_auto_updates WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE');
    $q->execute([$tenantId, $agentId, $jobId]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}

/** Only the exact empty-argument update operation can have a system actor. */
function native_auto_update_mint_guard(PDO $pdo, array $agent, ?int $userId, string $type, string $payload, array $execution): void
{
    $id = $execution['automatic_update_id'] ?? null;
    if (!$pdo->inTransaction() || $userId !== null || !is_int($id) || $id < 1) throw new RuntimeException('Automatic update authority missing.');
    $tenantId = tenant_require();
    $q = tenant_prepare($pdo, 'SELECT * FROM agent_auto_updates WHERE tenant_id=? AND agent_id=? AND id=? FOR UPDATE');
    $q->execute([$tenantId, (int)$agent['id'], $id]); $r = $q->fetch(PDO::FETCH_ASSOC);
    $current = $pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 FOR UPDATE');
    $current->execute([$tenantId, (int)$agent['id']]); $a = $current->fetch(PDO::FETCH_ASSOC);
    $config = mp_native_config();
    $release = native_auto_update_release($config, mp_agent_platform($agent));
    if (!is_array($r) || !is_array($a) || $r['job_id'] !== null
        || (int)$r['client_id'] !== (int)$a['client_id'] || $type !== $r['platform'] . '_operation'
        || !native_auto_update_eligible($a, $config, $release)
        || $r['target_version'] !== $release['version'] || !hash_equals($r['release_sha256'], $release['sha256'])
        || !hash_equals($r['payload_sha256'], hash('sha256', $payload))
        || $payload !== native_auto_update_payload($r['platform'])) throw new RuntimeException('Automatic update authority changed.');
}

function native_auto_update_payload(string $platform): string
{
    return json_encode(mp_native_payload_normalize(['schema' => 'milepost.native_job.v1', 'operation' => 'agent_update', 'args' => []], $platform), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function native_auto_update_verify_release(array $config, string $platform): void
{
    foreach ($config['releases'][$platform] as $arch => $artifact) {
        $h = mp_native_release_open($artifact, APP_ROOT . '/installers'); fclose($h);
        mp_native_release_sign(mp_native_release_manifest($artifact, $platform, $arch, time()), $config, APP_ROOT);
    }
}

/** Admission is one tenant/agent-locked transaction, including job, receipt and audit. */
function native_auto_update_admit(PDO $pdo, array $identity): void
{
    if (!native_auto_update_enabled()) return;
    $tenantId = (int)($identity['tenant_id'] ?? 0);
    try {
        mp_active_tenant_write($pdo, $tenantId, static function (PDO $p) use ($identity, $tenantId): void {
            $q = $p->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND auth_token_hash=? AND is_archived=0 FOR UPDATE');
            $q->execute([$tenantId, (int)$identity['id'], (string)$identity['auth_token_hash']]);
            $a = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($a)) return;
            $platform = mp_agent_platform($a); $config = mp_native_config();
            $release = native_auto_update_release($config, $platform);
            if (!native_auto_update_eligible($a, $config, $release)) return;
            $prior = tenant_prepare($p, 'SELECT id FROM agent_auto_updates WHERE tenant_id=? AND agent_id=? AND platform=? AND target_version=? FOR UPDATE');
            $prior->execute([$tenantId, (int)$a['id'], $platform, $release['version']]);
            if ($prior->fetchColumn() !== false) return; // failures/unknown execution are never retried automatically
            // An endpoint may disconnect after admission and return after publication changes.
            // Rebind ONLY its provably unclaimed system job, atomically, to current release bytes.
            // This neither cancels a job nor replays an attempted operation. Original admission
            // and the release transition remain in the transactional audit trail.
            $queued = tenant_prepare($p, "SELECT r.*,j.picked_at,j.payload,j.job_type FROM agent_auto_updates r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND j.status='queued' AND j.picked_at IS NULL AND j.created_by IS NULL ORDER BY r.id LIMIT 1 FOR UPDATE");
            $queued->execute([$tenantId, (int)$a['id']]); $waiting = $queued->fetch(PDO::FETCH_ASSOC);
            if (is_array($waiting)) {
                if ((int)$waiting['client_id'] !== (int)$a['client_id'] || $waiting['platform'] !== $platform
                    || $waiting['job_type'] !== $platform . '_operation'
                    || !hash_equals($waiting['payload_sha256'], hash('sha256', $waiting['payload']))
                    || $waiting['payload'] !== native_auto_update_payload($platform)
                    || !version_compare($release['version'], $waiting['target_version'], '>')) return;
                native_auto_update_verify_release($config, $platform);
                tenant_prepare($p, 'INSERT INTO agent_auto_updates (tenant_id,client_id,agent_id,platform,target_version,release_sha256,payload_sha256) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$tenantId, (int)$a['client_id'], (int)$a['id'], $platform, $release['version'], $release['sha256'], $waiting['payload_sha256']]);
                $successor = (int)$p->lastInsertId();
                tenant_prepare($p, 'UPDATE agent_auto_updates SET superseded_job_id=job_id,job_id=NULL,superseded_by=?,superseded_at=NOW() WHERE tenant_id=? AND id=? AND superseded_by IS NULL')
                    ->execute([$successor, $tenantId, (int)$waiting['id']]);
                tenant_prepare($p, 'UPDATE agent_auto_updates SET job_id=? WHERE tenant_id=? AND id=? AND job_id IS NULL')
                    ->execute([(int)$waiting['job_id'], $tenantId, $successor]);
                mp_audit_write($p, $tenantId, null, (int)$a['id'], 'agent_update_retarget',
                    'job=' . $waiting['job_id'] . ' previous=' . $waiting['target_version'] . ' target=' . $release['version'] . ' release=' . $release['sha256'], null, true);
                return;
            }
            $busy = $p->prepare("SELECT 1 FROM jobs WHERE agent_id=? AND status IN ('queued','running') LIMIT 1 FOR UPDATE");
            $busy->execute([(int)$a['id']]);
            if ($busy->fetchColumn() !== false) return;
            $unknown = tenant_prepare($p, "SELECT 1 FROM agent_auto_updates r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND j.status='expired' AND j.picked_at IS NOT NULL LIMIT 1 FOR UPDATE");
            $unknown->execute([$tenantId, (int)$a['id']]);
            if ($unknown->fetchColumn() !== false) return;
            // Verify release bytes and signing authority before creating any work.
            native_auto_update_verify_release($config, $platform);
            $payload = native_auto_update_payload($platform);
            $insert = tenant_prepare($p, 'INSERT INTO agent_auto_updates (tenant_id,client_id,agent_id,platform,target_version,release_sha256,payload_sha256) VALUES (?,?,?,?,?,?,?)');
            $insert->execute([$tenantId, (int)$a['client_id'], (int)$a['id'], $platform, $release['version'], $release['sha256'], hash('sha256', $payload)]);
            $receiptId = (int)$p->lastInsertId();
            require_once __DIR__ . '/jobs.php';
            $jobId = mp_job_insert($p, (int)$a['id'], null, $platform . '_operation', $payload,
                ['status' => 'queued', 'execution' => ['automatic_update_id' => $receiptId]]);
            $link = tenant_prepare($p, 'UPDATE agent_auto_updates SET job_id=? WHERE tenant_id=? AND id=? AND job_id IS NULL');
            $link->execute([$jobId, $tenantId, $receiptId]);
            if ($link->rowCount() !== 1) throw new RuntimeException('Automatic update binding failed.');
            mp_audit_write($p, $tenantId, null, (int)$a['id'], 'agent_update_automatic', 'job=' . $jobId . ' target=' . $release['version'] . ' release=' . $release['sha256'], null, true);
        });
    } catch (Throwable $e) { /* updates fail closed; unrelated heartbeat work remains available */ }
}

/** Skip paused update jobs without expiring them or starving later diagnostics. */
function native_update_claim_deferred(PDO $pdo, array $agent, array $job): bool
{
    $jobId = (int)($job['id'] ?? 0);
    if (script_runs_job_is_linked($pdo, $jobId, (int)$agent['id'])) return true;
    if (!mp_native_is_job((string)$job['job_type'])) return false;
    try {
        $payload = json_decode((string)$job['payload'], true, 16, JSON_THROW_ON_ERROR);
        if (($payload['operation'] ?? '') !== 'agent_update') return false;
        $au = cfg('agent_update', []);
        if (empty($au['enabled']) || !agent_update_device_allowed($pdo, tenant_require(), (int)$agent['id'])) return true;
        $busy = $pdo->prepare("SELECT 1 FROM jobs WHERE agent_id=? AND status='running' LIMIT 1 FOR UPDATE");
        $busy->execute([(int)$agent['id']]);
        if ($busy->fetchColumn() !== false) return true;
        $auto = $jobId > 0 ? native_auto_update_receipt($pdo, tenant_require(), (int)$agent['id'], $jobId) : null;
        return $auto !== null && !native_auto_update_claim_allowed($pdo, $agent, $job, $auto);
    } catch (Throwable $e) { return true; }
}

/** Download handoff rechecks current ownership, hold, capability and exact running authority. */
function native_update_download_allowed(PDO $pdo, array $identity, array $manifest): bool
{
    try {
        return mp_active_tenant_write($pdo, tenant_require(), static function (PDO $p) use ($identity, $manifest): bool {
            $q = $p->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND auth_token_hash=? AND is_archived=0 FOR UPDATE');
            $q->execute([tenant_require(), (int)$identity['id'], (string)$identity['auth_token_hash']]); $a = $q->fetch(PDO::FETCH_ASSOC);
            $au = cfg('agent_update', []); $config = mp_native_config();
            if (!is_array($a) || empty($au['enabled']) || agent_update_policy_state($a)['held']
                || !mp_native_scope_allowed($a, $config)
                || !mp_agent_supports_capability($a, 'native_update_' . $manifest['platform'])
                || !version_compare($manifest['version'], (string)$a['agent_version'], '>')) return false;
            $jobs = $p->prepare(script_runs_legacy_sql($p, "SELECT id,job_type,payload FROM jobs WHERE agent_id=? AND job_type=? AND status='running'/*script_run_legacy*/ FOR UPDATE"));
            $jobs->execute([(int)$a['id'], $manifest['platform'] . '_operation']);
            foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $job) {
                $payload = json_decode((string)$job['payload'], true);
                if (($payload['operation'] ?? '') !== 'agent_update') continue;
                $r = tenant_prepare($p, 'SELECT client_id,payload_sha256,canceled_at,requested_by FROM native_job_requests WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE');
                $r->execute([tenant_require(), (int)$a['id'], (int)$job['id']]); $receipt = $r->fetch(PDO::FETCH_ASSOC);
                if (is_array($receipt)) {
                    if ($receipt['canceled_at'] === null && (int)$receipt['client_id'] === (int)$a['client_id']
                        && mp_native_requester_role($p, tenant_require(), (int)$receipt['requested_by']) === 'admin'
                        && hash_equals($receipt['payload_sha256'], hash('sha256', (string)$job['payload']))) return true;
                    continue;
                }
                $receipt = native_auto_update_receipt($p, tenant_require(), (int)$a['id'], (int)$job['id']);
                $release = native_auto_update_release($config, $manifest['platform']);
                if ($receipt !== null && $release !== null && native_auto_update_enabled()
                    && (int)$receipt['client_id'] === (int)$a['client_id'] && $receipt['platform'] === $manifest['platform']
                    && $receipt['target_version'] === $manifest['version'] && hash_equals($receipt['release_sha256'], $release['sha256'])
                    && hash_equals($receipt['payload_sha256'], hash('sha256', (string)$job['payload']))) return true;
            }
            return false;
        });
    } catch (Throwable $e) { return false; }
}

function native_auto_update_claim_allowed(PDO $pdo, array $agent, array $job, array $receipt): bool
{
    if (script_runs_job_is_linked($pdo, (int)$job['id'], (int)$agent['id'])) return false;
    $q = $pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 FOR UPDATE');
    $q->execute([tenant_require(), (int)$agent['id']]); $a = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($a)) return false;
    $j = $pdo->prepare('SELECT created_by FROM jobs WHERE agent_id=? AND id=? FOR UPDATE');
    $j->execute([(int)$agent['id'], (int)$job['id']]); $stored = $j->fetch(PDO::FETCH_ASSOC);
    if (!is_array($stored) || $stored['created_by'] !== null) return false;
    $config = mp_native_config(); $release = native_auto_update_release($config, mp_agent_platform($a));
    if (!native_auto_update_eligible($a, $config, $release)
        || (int)$receipt['client_id'] !== (int)$a['client_id']
        || $receipt['platform'] . '_operation' !== $job['job_type']
        || $receipt['target_version'] !== $release['version'] || !hash_equals($receipt['release_sha256'], $release['sha256'])
        || !hash_equals($receipt['payload_sha256'], hash('sha256', (string)$job['payload']))) return false;
    $busy = $pdo->prepare("SELECT 1 FROM jobs WHERE agent_id=? AND status='running' LIMIT 1 FOR UPDATE");
    $busy->execute([(int)$a['id']]);
    return $busy->fetchColumn() === false;
}
