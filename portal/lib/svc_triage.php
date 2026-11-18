<?php
declare(strict_types=1);

/** Only measured integers, enumerated job kinds and positive findings cross the signed boundary. */
function svc_triage_findings(array $facts): array
{
    $findings = [];
    $offline = $facts['offline'] ?? null;
    $total = $facts['total'] ?? null;
    if (is_int($offline) && is_int($total) && $offline >= 2 && $offline <= $total && $total <= 9999) {
        $findings[] = ['code'=>'client_devices_offline','offline'=>$offline,'total'=>$total];
    }
    $kind = $facts['job_kind'] ?? null;
    if (in_array($kind, ['reboot','patch_install','agent_update'], true)) $findings[] = ['code'=>'after_job','kind'=>$kind];
    if (($facts['reboot_pending'] ?? false) === true) $findings[] = ['code'=>'reboot_was_pending'];
    if (($facts['never_checked_in'] ?? false) === true) $findings[] = ['code'=>'never_checked_in'];
    return $findings;
}

/** Called inside the enqueue transaction. The alert, computer and client are rejoined under the
 * device's tenant. Use last contact and pickup, never the wording or creation time of a job. */
function svc_triage_read(PDO $pdo, array $row): array
{
    $tenant = tenant_require();
    if ((int)$row['tenant_id'] !== $tenant) throw new TenantLifecycleInvalid('Offline triage ownership changed');
    $device = tenant_prepare($pdo,"SELECT ag.id,ag.client_id,ag.last_seen_at,al.opened_at,s.reboot_pending,s.last_scan_at
        FROM alerts al JOIN agents ag ON ag.id=al.agent_id
        JOIN clients c ON c.id=ag.client_id AND c.tenant_id=ag.tenant_id
        LEFT JOIN agent_patch_status s ON s.agent_id=ag.id
        WHERE ag.tenant_id=? AND c.tenant_id=? AND al.id=? AND ag.id=? AND al.rule_key='offline' AND ag.is_archived=0");
    $device->execute([$tenant,$tenant,$row['id'],$row['agent_id']]);
    $target = $device->fetch(PDO::FETCH_ASSOC);
    if (!$target) return [];
    $seen = $target['last_seen_at'];
    $opened = $target['opened_at'];
    $facts = ['never_checked_in'=>$seen === null, 'reboot_pending'=>(int)$target['reboot_pending'] === 1
        && $target['last_scan_at'] !== null && $target['last_scan_at'] <= $opened];
    if ($seen === null || $seen > $opened) return svc_triage_findings($facts);

    $at = strtotime($seen.' UTC');
    if ($at === false) return svc_triage_findings($facts);
    // The alert itself establishes silence for the target. For peers use the queue readiness
    // heartbeat grace, including peers whose offline alert has not yet been swept. A fleet over
    // the wire limit contributes no count, even if a partial count would fit.
    $peers = $pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN id=? OR
        (last_seen_at BETWEEN ? AND ? AND TIMESTAMPDIFF(SECOND,last_seen_at,?) > GREATEST(30,COALESCE(heartbeat_secs,60))*2.5)
        THEN 1 ELSE 0 END) AS offline FROM
        (SELECT id,last_seen_at,heartbeat_secs FROM agents WHERE tenant_id=? AND client_id=? AND is_archived=0 LIMIT 10000) fleet');
    $peers->execute([$target['id'],gmdate('Y-m-d H:i:s',$at-1800),gmdate('Y-m-d H:i:s',$at+1800),
        $opened,$tenant,$target['client_id']]);
    $counts = $peers->fetch(PDO::FETCH_ASSOC);
    $facts['total'] = (int)$counts['total'];
    $facts['offline'] = (int)$counts['offline'];

    // Realtime rows are minted as running before the send. Require a returned result on that
    // transport. Poll claims stamp picked_at as the authenticated device collects the job.
    // Linux and macOS use server-normalized, typed operations. Only the fixed operation field
    // of that protocol is evidence. Windows updater offers and arbitrary scripts are not jobs of these kinds.
    $job = $pdo->prepare("SELECT kind FROM (SELECT j.picked_at,j.id,CASE
            WHEN j.job_type='restart' THEN 'reboot' WHEN j.job_type='patch_install' THEN 'patch_install'
            WHEN JSON_VALID(j.payload) THEN CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.schema'))='milepost.native_job.v1'
                THEN CASE BINARY JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.operation'))
                    WHEN 'reboot' THEN 'reboot' WHEN 'package_install' THEN 'patch_install' WHEN 'agent_update' THEN 'agent_update' END
                END END AS kind
        FROM jobs j JOIN agents ag ON ag.id=j.agent_id
        WHERE ag.tenant_id=? AND ag.client_id=? AND j.agent_id=? AND j.job_type IN ('restart','patch_install','linux_operation','macos_operation')
        AND j.picked_at BETWEEN ? AND ? AND j.status<>'queued'
        AND (j.delivered_via='poll' OR (j.delivered_via='realtime' AND j.status IN ('done','error')
            AND j.exit_code IS NOT NULL AND j.finished_at BETWEEN j.picked_at AND ?))
        ) delivered WHERE kind IS NOT NULL ORDER BY picked_at DESC,id DESC LIMIT 1");
    $job->execute([$tenant,$target['client_id'],$target['id'],gmdate('Y-m-d H:i:s',$at-3600),$seen,$seen]);
    $facts['job_kind'] = $job->fetchColumn();
    return svc_triage_findings($facts);
}
