<?php
declare(strict_types=1);
/**
 * The Mac and Linux computer page (P16 slice 5): who may open it, what it reads, and where an old address goes.
 *
 * Every computer opens at agent.php. For staff on a Mac or a Linux computer, agent.php prints this page in
 * place of the Windows one, with the strict headers of a page that holds secrets. native_device.php keeps
 * taking this page's POSTs, and prints the page after one that failed or with Westy's answer; a GET there is
 * sent on to agent.php. Both files call the one gate below before anything is printed, so both refuse the same
 * people in the same way. The platform is always the stored one, never a value from the request.
 */
require_once __DIR__ . '/native_workspace.php';
require_once __DIR__ . '/native_westy.php';

/** The page's five sections. */
const MP_NATIVE_PAGE_TABS = ['overview', 'software', 'run', 'activity', 'details'];

/**
 * The gate. Staff only (403). Then this MSP's computer, not removed, at a client of this MSP, and a Mac or a
 * Linux computer by its stored platform (404). The page is never stored by the browser.
 */
function mp_native_page_agent(array $user, int $id): array
{
    if (!in_array($user['role'] ?? '', ['admin', 'tech'], true)) { http_response_code(403); exit('Staff access required.'); }
    header('Cache-Control: no-store');
    $q = tenant_prepare(db(), 'SELECT a.*,c.name AS client_name FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=? WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0');
    $q->execute([tenant_require(), tenant_require(), $id]);
    $agent = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($agent) || !in_array(mp_agent_platform($agent), ['linux', 'macos'], true)) { http_response_code(404); exit('Computer not found.'); }
    return $agent;
}

/**
 * Where a GET of native_device.php goes now: agent.php for this computer, with the section, the job whose
 * result to show and the part of a section an old link named, each only when it is valid. Nothing else from
 * the request is carried, so the address cannot lead anywhere else. The browser keeps a #result-N itself.
 */
function mp_native_page_moved(int $id, array $query): string
{
    $tab = is_string($query['tab'] ?? null) ? $query['tab'] : '';
    // An old section's link: Services is part of Run, and Performance part of Details.
    $part = ['services' => ['run', 'services'], 'performance' => ['details', 'performance']][$tab] ?? null;
    if ($part !== null) $tab = $part[0];
    $url = 'agent.php?id=' . $id;
    if (in_array($tab, MP_NATIVE_PAGE_TABS, true)) $url .= '&tab=' . $tab;
    $job = mp_native_page_job($query);
    if ($job > 0) $url .= '&job=' . $job;
    return $url . ($part !== null ? '#' . $part[1] : '');
}

/** The job whose result to show, from ?job=: a positive whole number, or none. */
function mp_native_page_job(array $query): int
{
    $job = $query['job'] ?? null;
    return is_string($job) && ctype_digit($job) ? (int)filter_var($job, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]) : 0;
}

/** What the page shows, every read scoped to this MSP and this computer's client. A read that fails says so. */
function mp_native_page_data(array $agent, array $user): array
{
    $id = (int)$agent['id'];
    $platform = mp_agent_platform($agent);
    $snapshot = null; $history = []; $trends = []; $openAlerts = []; $unavailable = false;
    try {
        $snapshot = mp_native_snapshot(db(), $id);
        $h = tenant_prepare(db(), 'SELECT j.id,j.status,j.exit_code,j.output,j.created_at,j.finished_at,r.operation FROM native_job_requests r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND r.client_id=? ORDER BY j.id DESC LIMIT 30');
        $h->execute([tenant_require(), $id, (int)$agent['client_id']]); $history = $h->fetchAll(PDO::FETCH_ASSOC);
        if (native_auto_update_storage_ready(db())) {
          try {
            $h = tenant_prepare(db(), "SELECT j.id,j.status,j.exit_code,j.output,j.created_at,j.finished_at,'agent_update' AS operation FROM agent_auto_updates r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=? AND r.client_id=? ORDER BY j.id DESC LIMIT 30");
            $h->execute([tenant_require(), $id, (int)$agent['client_id']]);
            $history = array_merge($history, $h->fetchAll(PDO::FETCH_ASSOC));
            usort($history, static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
            $history = array_slice($history, 0, 30);
          } catch (Throwable $e) { /* Update tracking must not hide unrelated telemetry or diagnostics. */ }
        }
        $t = tenant_prepare(db(), "SELECT s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) AS sampled_at,AVG(s.value) AS v FROM agent_metric_samples s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE s.agent_id=? AND s.metric_key IN ('cpu','mem') AND s.instance='' AND s.sampled_at>=n.binding_since AND s.sampled_at > DATE_SUB(NOW(),INTERVAL 24 HOUR) GROUP BY s.metric_key,FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(s.sampled_at)/600)*600) ORDER BY sampled_at LIMIT 288");
        $t->execute([tenant_require(), $id]); $trends = $t->fetchAll(PDO::FETCH_ASSOC);
        $alerts = tenant_prepare(db(), 'SELECT l.severity,l.message,l.opened_at,l.metric_key,l.instance FROM alerts l JOIN agents a ON a.id=l.agent_id AND a.tenant_id=? JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id AND n.client_id=a.client_id WHERE l.agent_id=? AND l.opened_at>=n.binding_since AND l.status IN ("open","acked") ORDER BY l.opened_at DESC LIMIT 20');
        $alerts->execute([tenant_require(), $id]); $openAlerts = $alerts->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $unavailable = true; }
    $csrf = csrf_token();
    $healthPreview = mp_native_westy_health_evidence($snapshot);
    $previewKey = bin2hex(random_bytes(16));
    $_SESSION['native_westy_previews'] = array_slice(array_filter($_SESSION['native_westy_previews'] ?? [], static fn($p) => is_array($p) && ($p['expires_at'] ?? 0) >= time()), -9, null, true);
    $_SESSION['native_westy_previews'][$previewKey] = ['tenant_id'=>tenant_require(),'client_id'=>(int)$agent['client_id'],'agent_id'=>$id,'user_id'=>(int)$user['id'],'expires_at'=>time()+900,'evidence'=>$healthPreview];
    $inventory = []; $inventoryAt = null;
    try {
        $inv = tenant_prepare(db(), 'SELECT i.data_json,i.updated_at FROM inventory i JOIN agents a ON a.id=i.agent_id AND a.tenant_id=? LEFT JOIN native_telemetry_latest n ON n.agent_id=a.id AND n.tenant_id=a.tenant_id WHERE a.id=? AND a.client_id=? AND (n.agent_id IS NULL OR (n.client_id=a.client_id AND i.updated_at>=n.binding_since))');
        $inv->execute([tenant_require(),$id,(int)$agent['client_id']]);
        $row=$inv->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) { $inventory=json_decode($row['data_json'],true)?:[]; $inventoryAt=$row['updated_at']; }
    } catch (Throwable $e) { $unavailable=true; }
    // The head's Connect on a Mac: the central decision over the latest receipt, the same tenant-scoped read the
    // Windows page and remote.php make. Linux has no remote access. A read that fails offers no Connect.
    $remoteDecision = ['launch_allowed' => false];
    if ($platform === 'macos') {
        try { $remoteDecision = mp_remote_access_decision($agent, mp_remote_latest_receipt(db(), tenant_require(), $id), agent_is_online($agent)); }
        catch (Throwable $e) { $remoteDecision = ['launch_allowed' => false]; }
    }
    return compact('snapshot','history','trends','openAlerts','unavailable','csrf','healthPreview','previewKey','inventory','inventoryAt','remoteDecision');
}
