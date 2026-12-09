<?php
/** Native operation authorization and durable request receipts. */
declare(strict_types=1);
require_once __DIR__ . '/script_runs.php';
require_once __DIR__ . '/native_contract.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/native_auto_update.php';

function mp_native_config(): array
{
    $value = cfg('native_agent_management', []);
    return is_array($value) ? $value : [];
}

/** Legacy telemetry tables cannot transfer customer ownership. Native history keeps its original binding. */
function mp_native_save_metadata(PDO $pdo, int $agentId, string $name, ?int $clientId): void
{
    $tenantId = tenant_require();
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) throw new RuntimeException('Device transaction unavailable.');
    try {
        $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $tenant->execute([$tenantId]);
        if ($tenant->fetchColumn() !== 'active') throw new RuntimeException('Tenant unavailable.');
        $q = $pdo->prepare('SELECT id,client_id,os_name FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 FOR UPDATE');
        $q->execute([$tenantId, $agentId]); $agent = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($agent)) throw new RuntimeException('Device unavailable.');
        if ($clientId !== null) {
            $owner = tenant_prepare($pdo, 'SELECT id FROM clients WHERE tenant_id=? AND id=? FOR UPDATE');
            $owner->execute([$tenantId, $clientId]);
            if (!$owner->fetchColumn()) throw new RuntimeException('Client unavailable.');
        }
        $priorClientId = $agent['client_id'] === null ? null : (int)$agent['client_id'];
        // Enrollment can refresh the platform label; stored native history remains customer-bound.
        if ($priorClientId !== $clientId) {
            if (native_auto_update_storage_ready($pdo)) {
                $automatic = tenant_prepare($pdo, 'SELECT 1 FROM agent_auto_updates WHERE tenant_id=? AND agent_id=? LIMIT 1');
                $automatic->execute([$tenantId, $agentId]);
                if ($automatic->fetchColumn()) throw new RuntimeException('This device has customer-bound update history. Retire it and enroll a new identity for the destination customer.');
            }
            $history = tenant_prepare($pdo, 'SELECT 1 FROM native_job_requests WHERE tenant_id=? AND agent_id=? LIMIT 1');
            $history->execute([$tenantId, $agentId]);
            $telemetry = tenant_prepare($pdo, 'SELECT 1 FROM native_telemetry_latest WHERE tenant_id=? AND agent_id=? LIMIT 1');
            $telemetry->execute([$tenantId, $agentId]);
            if ($history->fetchColumn() || $telemetry->fetchColumn()) throw new RuntimeException('This native device has customer-bound management history. Retire it and enroll a new device identity for the destination customer.');
        }
        $pdo->prepare('UPDATE agents SET display_name=?, client_id=? WHERE id=? AND tenant_id=?')->execute([$name, $clientId, $agentId, $tenantId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** SQL fragment for legacy job readers; Windows history retains its existing behavior. */
function mp_native_job_visibility_sql(string $alias = 'j'): string
{
    if (!in_array($alias, ['j','jobs'], true)) throw new InvalidArgumentException('Invalid job alias.');
    $automatic = native_auto_update_storage_ready(db())
        ? " OR EXISTS (SELECT 1 FROM agent_auto_updates ar JOIN agents aa ON aa.id=ar.agent_id AND aa.tenant_id=ar.tenant_id AND aa.client_id=ar.client_id WHERE ar.job_id=$alias.id AND ar.agent_id=$alias.agent_id)" : '';
    return "($alias.job_type NOT IN ('linux_operation','macos_operation') OR EXISTS (SELECT 1 FROM native_job_requests nr JOIN agents na ON na.id=nr.agent_id AND na.tenant_id=nr.tenant_id AND na.client_id=nr.client_id WHERE nr.job_id=$alias.id AND nr.agent_id=$alias.agent_id)$automatic)";
}

function mp_native_requester_role(PDO $pdo, int $tenantId, int $userId): string
{
    $q = tenant_prepare($pdo, 'SELECT role FROM users WHERE tenant_id=? AND id=? AND is_active=1 FOR UPDATE');
    $q->execute([$tenantId, $userId]);
    return (string)($q->fetchColumn() ?: '');
}

function mp_native_mint_guard(PDO $pdo, array $agent, ?int $userId, string $type, string $payload, array $execution): void
{
    if (array_key_exists('automatic_update_id', $execution)) {
        native_auto_update_mint_guard($pdo, $agent, $userId, $type, $payload, $execution);
        return;
    }
    $requestId = $execution['native_request_id'] ?? null;
    if (!$pdo->inTransaction() || !is_int($requestId) || $requestId < 1 || !$userId) throw new RuntimeException('Native operation authorization is missing.');
    $tenantId = tenant_require();
    $q = tenant_prepare($pdo, 'SELECT * FROM native_job_requests WHERE tenant_id=? AND id=? FOR UPDATE');
    $q->execute([$tenantId, $requestId]);
    $receipt = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($receipt) || $receipt['job_id'] !== null || $receipt['canceled_at'] !== null
        || (int)$receipt['requested_by'] !== $userId || (int)$receipt['agent_id'] !== (int)$agent['id']
        || (int)$receipt['client_id'] !== (int)($agent['client_id'] ?? 0)
        || !hash_equals((string)$receipt['payload_sha256'], hash('sha256', $payload))) {
        throw new RuntimeException('Native operation authorization changed.');
    }
    $platform = mp_agent_platform($agent);
    if ($type !== $platform . '_operation') throw new RuntimeException('Native operation platform changed.');
    $input = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
    $normalized = mp_native_payload_normalize($input, $platform);
    if ($normalized['operation'] === 'agent_update' && !agent_update_device_allowed($pdo, $tenantId, (int)$agent['id'])) {
        throw new RuntimeException('Agent updates are held or policy storage is unavailable.');
    }
    if ($normalized['operation'] !== $receipt['operation']) throw new RuntimeException('Native operation changed.');
    $agent['tenant_id'] = $tenantId;
    $decision = mp_native_operation_decision($agent, $normalized['operation'], mp_native_requester_role($pdo, $tenantId, $userId), mp_native_config());
    if (!$decision['ok']) throw new RuntimeException($decision['reason']);
}

/** Explicit operator request, idempotent per actor/key and bound to exact customer/payload. */
function mp_native_request(PDO $pdo, int $agentId, int $userId, string $requestKey, array $input, string $confirmation, ?int $westySessionId=null): int
{
    require_once __DIR__ . '/jobs.php';
    if (preg_match('/^[a-f0-9]{32}$/D', $requestKey) !== 1) throw new InvalidArgumentException('Invalid request identity.');
    $tenantId = tenant_require();
    // A case owns its tenant transaction so its audit link and receipt commit together.
    // The ordinary operator entry still owns its transaction. Only the fixed Mac check can join one.
    $case=$westySessionId!==null;
    if (!$case && function_exists('ai_staff_current') && ai_staff_current()!==null) throw new AiStaffRefused('ai_job_type');
    if ($case ? ($westySessionId<1 || !$pdo->inTransaction()) : ($pdo->inTransaction() || !$pdo->beginTransaction()))
        throw new RuntimeException('Operation transaction unavailable.');
    try {
        $t = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $t->execute([$tenantId]);
        if ($t->fetchColumn() !== 'active') throw new RuntimeException('Tenant is unavailable.');
        $q = $pdo->prepare('SELECT id, tenant_id, client_id, os_name, agent_version, capabilities_json FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 FOR UPDATE');
        $q->execute([$tenantId, $agentId]);
        $agent = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($agent)) throw new RuntimeException('Device is unavailable.');
        $platform = mp_agent_platform($agent);
        // Even a named null argument that the operator normalizer would omit is outside this check.
        if ($platform==='macos' && ($input['operation']??null)==='services' && array_key_exists('args',$input) && $input['args']!==[]) {
            require_once __DIR__.'/ai_staff.php';
            if ($case || ai_staff_current()!==null) throw new AiStaffRefused('ai_job_type');
        }
        $payload = mp_native_payload_normalize($input, $platform);
        if ($payload['operation'] === 'agent_update' && !agent_update_device_allowed($pdo, $tenantId, $agentId)) {
            throw new RuntimeException('Agent updates are held or policy storage is unavailable.');
        }
        $role = mp_native_requester_role($pdo, $tenantId, $userId);
        $decision = mp_native_operation_decision($agent, $payload['operation'], $role, mp_native_config());
        if (!$decision['ok']) throw new RuntimeException($decision['reason']);
        if (mp_native_operations()[$payload['operation']]['permission'] !== 'read' && !hash_equals('RUN ' . $agentId, $confirmation)) {
            throw new InvalidArgumentException('Type RUN ' . $agentId . ' to approve this operation on this device.');
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($case) {
            if ($platform!=='macos' || $encoded!==MP_NATIVE_MAC_SERVICES_PAYLOAD) throw new RuntimeException('Unsupported native case operation.');
            require_once __DIR__.'/westy_diag_driver.php';
            require_once __DIR__.'/westy_mac_services.php';
            $binding=westy_mac_services_case($pdo,$westySessionId);
            if (!$binding || (int)$binding['session']['agent_id']!==$agentId || (int)$binding['session']['user_id']!==$userId
                || str_replace('-','',$binding['workflow']['id'])!==$requestKey || !westy_mac_services_may_send($pdo,$binding))
                throw new RuntimeException('Native case authorization changed.');
        }
        $hash = hash('sha256', $encoded);
        $prior = tenant_prepare($pdo, 'SELECT agent_id, client_id, canceled_at, payload_sha256, job_id FROM native_job_requests WHERE tenant_id=? AND requested_by=? AND request_key=? FOR UPDATE');
        $prior->execute([$tenantId, $userId, $requestKey]);
        $old = $prior->fetch(PDO::FETCH_ASSOC);
        if (is_array($old)) {
            if ($case) throw new RuntimeException('This case has already requested its check.');
            if ((int)$old['agent_id'] !== $agentId || (int)$old['client_id'] !== (int)$agent['client_id'] || $old['canceled_at'] !== null || !hash_equals((string)$old['payload_sha256'], $hash) || !$old['job_id']) throw new RuntimeException('Request identity already used for another operation.');
            $pdo->commit();
            return (int)$old['job_id'];
        }
        $insert = tenant_prepare($pdo, 'INSERT INTO native_job_requests (tenant_id,client_id,agent_id,requested_by,request_key,operation,payload_sha256,expires_at) VALUES (?,?,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))');
        $insert->execute([$tenantId, (int)$agent['client_id'], $agentId, $userId, $requestKey, $payload['operation'], $hash]);
        $requestId = (int)$pdo->lastInsertId();
        $execution=['native_request_id'=>$requestId];
        if ($case) $execution['session_id']=$westySessionId;
        $jobId = mp_job_insert($pdo, $agentId, $userId, $platform . '_operation', $encoded, ['status' => 'queued', 'execution' => $execution]);
        $link = tenant_prepare($pdo, 'UPDATE native_job_requests SET job_id=? WHERE tenant_id=? AND id=? AND job_id IS NULL');
        $link->execute([$jobId, $tenantId, $requestId]);
        if ($link->rowCount() !== 1) throw new RuntimeException('Operation receipt could not be linked.');
        if ($case) mp_audit_write($pdo,$tenantId,$userId,$agentId,'westy_mac_services_check','session='.$westySessionId.' job='.$jobId,'',true);
        if (!$case) $pdo->commit();
        audit($userId, $agentId, 'native_operation_requested', 'job=' . $jobId . ' operation=' . $payload['operation'] . ' payload_sha256=' . $hash);
        return $jobId;
    } catch (Throwable $e) {
        if (!$case && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Called while the existing tenant/agent/job claim locks are held. */
function mp_native_claim_allowed(PDO $pdo, array $agent, array $job, ?string &$refusal=null): bool
{
    $refusal=null;
    if (script_runs_job_is_linked($pdo, (int)$job['id'], (int)$agent['id'])) return false;
    $macServices=($job['job_type']??null)==='macos_operation' && ($job['payload']??null)===MP_NATIVE_MAC_SERVICES_PAYLOAD;
    $tenantId = tenant_require();
    $q = tenant_prepare($pdo, 'SELECT *, expires_at > NOW() AS is_current, TIMESTAMPDIFF(SECOND,created_at,NOW()) AS age_seconds
        FROM native_job_requests WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE');
    $q->execute([$tenantId, (int)$agent['id'], (int)$job['id']]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) {
        if ($macServices) return false;
        try {
            $automatic = native_auto_update_receipt($pdo, $tenantId, (int)$agent['id'], (int)$job['id']);
            return $automatic !== null && native_auto_update_claim_allowed($pdo, $agent, $job, $automatic);
        } catch (Throwable $e) { return false; }
    }
    if (!(int)$r['is_current'] || $r['canceled_at'] !== null
        || (int)$r['client_id'] !== (int)($agent['client_id'] ?? 0)
        || !hash_equals((string)$r['payload_sha256'], hash('sha256', (string)$job['payload']))) return false;
    try {
        $p = mp_native_payload_normalize(json_decode((string)$job['payload'], true, 16, JSON_THROW_ON_ERROR), mp_agent_platform($agent));
        if ($p['operation'] === 'agent_update' && !agent_update_device_allowed($pdo, $tenantId, (int)$agent['id'])) return false;
        if ($p['operation'] !== $r['operation']) return false;
        $agent['tenant_id'] = $tenantId;
        $decision = mp_native_operation_decision($agent, $p['operation'], mp_native_requester_role($pdo, $tenantId, (int)$r['requested_by']), mp_native_config());
        if (!$decision['ok']) return false;
        if ($macServices) {
            require_once __DIR__.'/westy_mac_services.php';
            return mp_agent_platform($agent)==='macos' && westy_mac_services_claim($pdo,$r,(int)$job['id'],$refusal);
        }
        return true;
    } catch (Throwable $e) {
        if ($macServices && ($e instanceof Error || ($e instanceof PDOException && (int)($e->errorInfo[1]??0)===3572))) throw $e;
        return false;
    }
}

/** Called with a locked legacy job. Limit the write to the status observed by its caller. */
function mp_native_expire_job(PDO $pdo,int $agent,int $job,string $status,string $reason): void
{
    if (!$pdo->inTransaction() || !in_array($status,['queued','running'],true)) throw new LogicException('Invalid native expiration');
    $refuse=$pdo->prepare(script_runs_legacy_sql($pdo,'UPDATE jobs SET status="expired", finished_at=NOW(), output=?
        WHERE id=? AND agent_id=? AND status=? AND EXISTS (SELECT 1 FROM agents a WHERE a.id=jobs.agent_id AND a.tenant_id=?)/*script_run_legacy*/'));
    $refuse->execute([$reason,$job,$agent,$status,tenant_require()]);
}

/** The polling endpoint already holds the tenant, device and job locks. A refused receipt expires once. */
function mp_native_claim_or_expire(PDO $pdo,array $agent,array $job): bool
{
    try {
        if (mp_native_claim_allowed($pdo,$agent,$job,$refusal)) return true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1]??0)===3572) return false;
        throw $e;
    } catch (Error $e) {
        if ($job['job_type']!=='macos_operation' || $job['payload']!==MP_NATIVE_MAC_SERVICES_PAYLOAD) throw $e;
        error_log('[milepost] westy_mac_services_claim_error');
        $refusal='westy_mac_services_claim_error';
    }
    mp_native_expire_job($pdo,(int)$agent['id'],(int)$job['id'],'queued',$refusal??'Native operation authorization expired or changed.');
    return false;
}

/** Native outbox retries receive the same receipt; contradictory results are never accepted. */
function mp_native_result(PDO $pdo, array $agent, int $jobId, string $status, ?int $exit, string $output): ?bool
{
    script_runs_assert_legacy_job($pdo, $jobId, (int)$agent['id']);
    $tenantId = tenant_require();
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) throw new RuntimeException('Result transaction unavailable.');
    try {
        $t = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $t->execute([$tenantId]);
        if ($t->fetchColumn() !== 'active') throw new RuntimeException('Result owner unavailable.');
        $a = $pdo->prepare('SELECT id,client_id,os_name FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 AND auth_token_hash=? FOR UPDATE');
        $a->execute([$tenantId, (int)$agent['id'], (string)$agent['auth_token_hash']]);
        $current = $a->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current)) throw new RuntimeException('Result identity changed.');
        $q = $pdo->prepare('SELECT j.job_type,j.payload,j.status,j.exit_code,j.output,TIMESTAMPDIFF(SECOND,j.picked_at,NOW()) AS result_age
            FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND j.agent_id=? AND j.id=? FOR UPDATE');
        $q->execute([$tenantId, (int)$agent['id'], $jobId]);
        $job = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($job) || !mp_native_is_job((string)$job['job_type'])) { $pdo->rollBack(); return null; }
        $receipt = tenant_prepare($pdo, 'SELECT client_id,payload_sha256,canceled_at,request_key,requested_by FROM native_job_requests WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE');
        $receipt->execute([$tenantId, (int)$agent['id'], $jobId]);
        $r = $receipt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            $r = native_auto_update_receipt($pdo, $tenantId, (int)$agent['id'], $jobId);
            if (is_array($r)) $r['canceled_at'] = null;
        }
        if (!is_array($r) || $r['canceled_at'] !== null || (int)$r['client_id'] !== (int)$current['client_id']
            || $job['job_type'] !== mp_agent_platform($current) . '_operation'
            || !hash_equals((string)$r['payload_sha256'], hash('sha256', (string)$job['payload']))) { $pdo->rollBack(); return false; }
        if (!in_array($status, ['done', 'error'], true) || $exit === null) throw new InvalidArgumentException('Invalid native result.');
        if (strlen($output) > 65536) throw new InvalidArgumentException('Native output exceeds limit.');
        if (in_array($job['status'], ['done', 'error'], true)) {
            $same = $job['status'] === $status && ($job['exit_code'] === null ? null : (int)$job['exit_code']) === $exit
                && hash_equals(hash('sha256', (string)$job['output']), hash('sha256', $output));
            $pdo->commit();
            return $same;
        }
        if (!in_array($job['status'], ['running', 'expired'], true)) { $pdo->rollBack(); return false; }
        if ($job['job_type']==='macos_operation' && $job['payload']===MP_NATIVE_MAC_SERVICES_PAYLOAD
            && ($job['status']==='expired' || (int)$job['result_age']>=MP_NATIVE_MAC_SERVICES_RESULT_SECONDS)) {
            require_once __DIR__.'/westy_mac_services.php';
            $item=westy_mac_services_receipt_item($pdo,$tenantId,(int)$agent['id'],(int)$r['requested_by'],$r['request_key']);
            if ($item) {
                westy_mac_services_cancel($pdo,$item,'westy_mac_no_answer');
                $pdo->commit();
                return false;
            }
        }
        $u = $pdo->prepare(script_runs_legacy_sql($pdo, 'UPDATE jobs SET status=?,exit_code=?,output=?,finished_at=NOW() WHERE id=? AND agent_id=?/*script_run_legacy*/'));
        $u->execute([$status, $exit, $output, $jobId, (int)$agent['id']]);
        $pdo->commit();
        audit(null, (int)$agent['id'], 'native_operation_result', 'job=' . $jobId . ' status=' . $status . ' exit=' . $exit);
        return true;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
