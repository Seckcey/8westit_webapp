<?php
declare(strict_types=1);
require_once __DIR__.'/repair_recipes.php';
require_once __DIR__.'/westy_routes.php';
require_once __DIR__.'/westy_workflow_learning.php';

const WESTY_NO_ACTION_REASONS = ['below_threshold','not_main_cause','nonautomatic'];
const WESTY_NO_ACTION_HOLD_DAYS = ['nonautomatic'=>30,'below_threshold'=>7,'not_main_cause'=>7];
const WESTY_NO_ACTION_SENTENCES = [
    'below_threshold'=>'The reviewed fix checked the computer and changed nothing: the helper was below its threshold.',
    'not_main_cause'=>'The reviewed fix checked the computer and changed nothing: the helper was not the main cause.',
    'nonautomatic'=>"Nothing was changed: the service is not set to start automatically on this computer. Remove it from this computer's watched services, or set it to Automatic if it should always run.",
];

function westy_no_action_reason(string $rule, array $attempt): ?string
{
    $recipe = westy_repair_recipe($rule);
    $json = $attempt['prestate_json'] ?? null;
    $digest = $attempt['prestate_sha256'] ?? null;
    if (!$recipe || ($attempt['state'] ?? null) !== 'failed' || ($attempt['prestate_state'] ?? null) !== 'captured'
        || !in_array($attempt['job_status'] ?? null,['done','error'],true)
        || !in_array($attempt['exit_code'] ?? null,[1,'1'],true) || !is_string($json) || !is_string($digest)) return null;
    $parsed = westy_repair_prestate_parse($recipe,$rule,'MP-PRESTATE-V1 '.$json);
    if ($parsed['state'] !== 'captured' || $parsed['json'] !== $json || !hash_equals($parsed['sha256'],$digest)) return null;
    $facts = $parsed['values'];
    if (($facts['action'] ?? null) === 'none' && in_array($facts['reason'] ?? null,['below_threshold','not_main_cause'],true)) {
        return $facts['reason'];
    }
    if (mp_catalog_restart_service_name($recipe['catalog_key']) !== null && $facts['start_type'] !== 'Automatic') return 'nonautomatic';
    if (mp_catalog_data_drive_letter($recipe['catalog_key']) !== null && $facts['workstation']
        && westy_repair_data_drive_failure_note($rule,$attempt,$attempt['job_status'],$attempt['exit_code']) !== '') return 'below_threshold';
    return null;
}

function westy_lesson_source_missing_table(PDO $pdo, PDOException $error): bool
{
    return $error->getCode() === '42S02'
        || ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && str_contains($error->getMessage(),'no such table'));
}

function westy_no_action_recent(PDO $pdo, int $tenantId, int $agentId, string $rule, int $limit = 5): array
{
    if ($tenantId !== tenant_require()) throw new InvalidArgumentException('Repair history belongs to another MSP');
    $limit = max(0,min(5,$limit));
    if (!$limit || !westy_repair_recipe($rule)) return [];
    $now = time();
    try {
        // Keep newer attempts even when they lack job evidence. Older schemas have no prestate fields.
        $rows = tenant_query($pdo, "SELECT r.*,j.status AS job_status,j.exit_code
            FROM westy_repair_attempts r JOIN westy_alert_workflows w ON w.tenant_id=r.tenant_id AND w.id=r.workflow_id
            JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=r.tenant_id
            JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id AND a.rule_key=?
                AND LENGTH(a.rule_key)=LENGTH(?) AND HEX(a.rule_key)=HEX(?)
            LEFT JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=w.agent_id AND ar.alert_id=w.alert_id
            LEFT JOIN jobs j ON j.id=ar.job_id AND j.agent_id=w.agent_id
            WHERE r.tenant_id=? AND w.agent_id=? AND r.created_at BETWEEN ? AND ?
            ORDER BY r.created_at DESC,r.automation_run_id DESC LIMIT $limit",
            [$rule,$rule,$rule,$tenantId,$agentId,gmdate('Y-m-d H:i:s',$now-30*86400),gmdate('Y-m-d H:i:s',$now)],$tenantId);
        $recent = [];
        foreach ($rows as $row) {
            $recent[] = ['rule'=>$rule,'reason'=>westy_no_action_reason($rule,$row),'script_sha256'=>$row['script_sha256'],
                'created_at'=>$row['created_at'],'verified'=>($row['state'] ?? null) === 'verified' || isset($row['verified_at'])];
        }
        return $recent;
    } catch (PDOException $e) {
        if (westy_lesson_source_missing_table($pdo,$e)) return [];
        throw $e;
    }
}

function westy_no_action_timestamp(mixed $date): ?int
{
    if (!is_string($date) || strlen($date) !== 19) return null;
    $at = strtotime($date.' UTC');
    return $at !== false && gmdate('Y-m-d H:i:s',$at) === $date ? $at : null;
}

function westy_no_action_hold(array $recent, string $currentScriptSha256, int $now): ?array
{
    $latest = $recent[0] ?? [];
    $reason = $latest['reason'] ?? '';
    if (!isset(WESTY_NO_ACTION_HOLD_DAYS[$reason]) || !empty($latest['verified'])
        || !preg_match('/\A[a-f0-9]{64}\z/',$currentScriptSha256) || ($latest['script_sha256'] ?? null) !== $currentScriptSha256) return null;
    $at = westy_no_action_timestamp($latest['created_at'] ?? null);
    if ($at === null || $at > $now || $now-$at >= WESTY_NO_ACTION_HOLD_DAYS[$reason]*86400) return null;
    return ['reason'=>$reason,'date'=>gmdate('Y-m-d',$at)];
}

function westy_no_action_hold_enabled(): bool
{
    return (cfg('westy_repairs',[])['no_action_hold'] ?? true) !== false;
}

function westy_no_action_note_meaning(string $rule, string $reason): ?string
{
    if (isset(MP_DEVICE_WIDE_HELPERS[$rule]) && in_array($reason,['below_threshold','not_main_cause'],true)) {
        return WESTY_NO_ACTION_SENTENCES[$reason];
    }
    $key = westy_repair_recipe($rule)['catalog_key'] ?? '';
    if ($reason === 'below_threshold' && mp_catalog_data_drive_letter($key) !== null) {
        return 'The fix changed nothing. Recycle Bin items older than 30 days totaled less than 1 GB.';
    }
    if ($reason === 'nonautomatic' && mp_catalog_restart_service_name($key) !== null) return WESTY_NO_ACTION_SENTENCES[$reason];
    return null;
}

function westy_no_action_note_block(array $recent, int $bytes): string
{
    $entries = [];
    foreach ($recent as $row) {
        $reason = $row['reason'] ?? '';
        $rule = $row['rule'] ?? '';
        if (!isset(WESTY_NO_ACTION_SENTENCES[$reason]) || isset($entries[$reason])) continue;
        $meaning = westy_no_action_note_meaning($rule,$reason);
        $at = westy_no_action_timestamp($row['created_at'] ?? null);
        if ($meaning === null || $at === null) continue;
        $entries[$reason] = westy_case_reference_json(['fix'=>'recipe '.$rule,'result'=>$reason,
            'date'=>gmdate('Y-m-d',$at),'meaning'=>$meaning]);
        if (count($entries) === 2) break;
    }
    $block = WESTY_NO_ACTION_RECALL_SEPARATOR.'['.implode(',',$entries).']';
    return $entries && strlen($block) <= $bytes ? $block : '';
}

const WESTY_DEMAND_KEYED_ROUTES = ['agent_update_stalled','win_patch_install_failed','baseline:cpu','baseline:mem','script_signal'];

function westy_demand_cause(string $ruleKey): ?string
{
    if (!westy_route_diagnose_only($ruleKey)) return null;
    if (in_array($ruleKey,WESTY_DEMAND_KEYED_ROUTES,true)) return $ruleKey;
    if (!str_starts_with($ruleKey,'eventlog_error_count:')) return null;
    return in_array($ruleKey,['eventlog_error_count:Application','eventlog_error_count:System'],true)
        ? $ruleKey : 'eventlog_error_count:other';
}

/** Count, rotating page and transactional recheck share the eligibility predicate. */
function westy_demand_query(PDO $pdo, int $tenantId, int $now, ?int $limit = null, int $offset = 0,
    ?string $caseId = null, bool $lock = false): PDOStatement
{
    if ($tenantId !== tenant_require()) throw new InvalidArgumentException('Recipe demand belongs to another MSP');
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $exact = $sqlite ? 'a.rule_key COLLATE BINARY' : 'CAST(a.rule_key AS BINARY)';
    $log = "SUBSTR(a.rule_key,LENGTH('eventlog_error_count:')+1)";
    $validLog = $sqlite ? "$log NOT GLOB '*[^A-Za-z0-9 ._-]*'" : "NOT REGEXP_LIKE($log,'[^A-Za-z0-9 ._-]','c')";
    $keys = implode(',',array_fill(0,count(WESTY_DEMAND_KEYED_ROUTES),'?'));
    $fields = $limit === null ? 'COUNT(*)' : 'w.id,w.tenant_id,w.tenant_slug,w.customer_id,w.agent_id,w.alert_id,
        w.ticket_id,w.remote_state,w.remote_version,w.log_sealed_at,w.log_sealed_seq,w.log_sha256,w.updated_at,
        w.qa_state,v.verdict AS supervisor_verdict,a.rule_key,c.id AS client_id';
    $params = [$tenantId,gmdate('Y-m-d H:i:s',$now-60*86400),gmdate('Y-m-d H:i:s',$now),...WESTY_DEMAND_KEYED_ROUTES];
    $tail = '';
    if ($caseId !== null) {
        $tail = ' AND w.id=?';
        $params[] = $caseId;
    }
    if ($limit !== null) {
        $tail .= ' ORDER BY w.log_sealed_at,w.id LIMIT '.max(1,min(25,$limit)).' OFFSET '.max(0,$offset);
        if ($lock && !$sqlite) $tail .= ' FOR SHARE';
    }
    return tenant_query($pdo, "SELECT $fields FROM westy_alert_workflows w
        JOIN agents ag ON ag.id=w.agent_id AND ag.tenant_id=w.tenant_id
        JOIN alerts a ON a.id=w.alert_id AND a.agent_id=ag.id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=w.tenant_id AND c.suite_customer_id=w.customer_id
        LEFT JOIN ai_supervisor_reviews v ON v.tenant_id=w.tenant_id AND v.case_id=w.id
        LEFT JOIN westy_lesson_case_marks m ON m.tenant_id=w.tenant_id AND m.case_id=w.id
        LEFT JOIN westy_repair_attempts r ON r.tenant_id=w.tenant_id AND r.workflow_id=w.id
        WHERE w.tenant_id=? AND w.remote_state IN ('needs_human','human_owned') AND w.pending_payload IS NULL
          AND w.ticket_id>0 AND w.log_sealed_at BETWEEN ? AND ? AND m.case_id IS NULL AND r.workflow_id IS NULL
          AND (v.verdict IS NULL OR v.verdict NOT IN ('void','fault_zero'))
          AND (w.qa_state IS NULL OR w.qa_state NOT IN ('void','fault_zero'))
          AND ($exact IN ($keys) OR (INSTR($exact,'eventlog_error_count:')=1
            AND LENGTH($log) BETWEEN 1 AND 64 AND $validLog)) $tail", $params, $tenantId);
}

function westy_demand_candidates(PDO $pdo, int $tenantId, int $limit = 10, ?int $now = null): array
{
    $now ??= time();
    $limit = max(1,min(25,$limit));
    $total = (int)westy_demand_query($pdo,$tenantId,$now)->fetchColumn();
    if (!$total) return [];
    $pages = intdiv($total-1,$limit)+1;
    $offset = (intdiv($now,3600) % $pages)*$limit;
    $rows = westy_demand_query($pdo,$tenantId,$now,$limit,$offset)->fetchAll(PDO::FETCH_ASSOC);
    // Wrap the last short page to the oldest cases while keeping the hourly read limit.
    if ($offset > 0 && $offset+$limit > $total) {
        $wrap = westy_demand_query($pdo,$tenantId,$now,$offset+$limit-$total)->fetchAll(PDO::FETCH_ASSOC);
        $rows = array_slice(array_column([...$rows,...$wrap],null,'id'),0,$limit);
    }
    return array_values(array_filter($rows,static fn(array $row): bool => westy_demand_cause($row['rule_key']) !== null));
}

function westy_demand_closed(array $status): bool
{
    $ticket = $status['ticket'] ?? [];
    return ($ticket['status'] ?? null) === 'resolved' && is_string($ticket['resolved_at'] ?? null)
        && array_key_exists('merged_into_id',$ticket) && $ticket['merged_into_id'] === null
        && in_array($status['state'] ?? null,['needs_human','human_owned','resolved'],true);
}

function westy_demand_step(PDO $pdo, int $tenantId, array $workflow, ?callable $sender = null): string
{
    if ($tenantId !== tenant_require() || (int)($workflow['tenant_id'] ?? 0) !== $tenantId || !isset($workflow['id'])) return 'not_eligible';
    // Only send identities from a currently eligible local row. The status read is outside the write transaction.
    $case = westy_demand_query($pdo,$tenantId,time(),1,0,$workflow['id'])->fetch(PDO::FETCH_ASSOC);
    if (!$case || ($cause = westy_demand_cause($case['rule_key'])) === null) return 'not_eligible';
    require_once __DIR__.'/westy_workflow.php';
    try {
        $status = westy_continuation_status($case,$sender);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException) {
        return 'status_unavailable';
    }
    if (!westy_demand_closed($status)) return 'open';
    return mp_active_tenant_write($pdo,$tenantId,static function () use ($pdo,$tenantId,$case,$cause): string {
        $fresh = westy_demand_query($pdo,$tenantId,time(),1,0,$case['id'],true)->fetch(PDO::FETCH_ASSOC);
        if ($fresh !== $case) return 'not_eligible';
        tenant_query($pdo, "INSERT INTO westy_lesson_case_marks (tenant_id,case_id,client_id,cause_code,result,lesson_id)
            VALUES (?,?,?,?,'no_fix',NULL)", [$tenantId,$case['id'],$fresh['client_id'],$cause],$tenantId);
        return 'counted';
    });
}

function westy_demand_run(PDO $pdo, int $tenantId, int $limit = 10, ?callable $sender = null): array
{
    if ($tenantId !== tenant_require()) throw new InvalidArgumentException('Recipe demand belongs to another MSP');
    $counts = array_fill_keys(['counted','open','status_unavailable','not_eligible'],0);
    require_once __DIR__.'/westy_capability_policy.php';
    try {
        if (westy_policy_read($pdo) === null) return $counts;
        $cases = westy_demand_candidates($pdo,$tenantId,$limit);
    } catch (PDOException $e) {
        if (westy_lesson_source_missing_table($pdo,$e)) return $counts;
        throw $e;
    }
    $failure = null;
    foreach ($cases as $case) {
        try {
            $counts[westy_demand_step($pdo,$tenantId,$case,$sender)]++;
        } catch (PDOException $e) {
            // Finish independent cases and surface the storage failure to the scheduler.
            $failure ??= $e;
        }
    }
    if ($failure !== null) throw $failure;
    return $counts;
}

function westy_demand_preview(PDO $pdo, int $tenantId): array
{
    try {
        $count = (int)westy_demand_query($pdo,$tenantId,time())->fetchColumn();
    } catch (PDOException $e) {
        if (!westy_lesson_source_missing_table($pdo,$e)) throw $e;
        $count = 0;
    }
    return ['diagnose_only_closed_candidates'=>$count];
}
