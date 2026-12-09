<?php
declare(strict_types=1);

const WESTY_ALERT_ROUTES = [
    ['key' => 'cpu', 'mode' => 'standard'],
    ['key' => 'mem', 'mode' => 'standard'],
    ['key' => 'custom_restart_overdue_days:Windows', 'mode' => 'standard'],
    ['key' => 'custom_component_cleanup_due:C:', 'mode' => 'standard'],
    ['key' => 'custom_print_jobs_stuck:Spooler', 'mode' => 'standard'],
    ['key' => 'av_signature_age_days:Microsoft Defender Antivirus', 'mode' => 'standard'],
    ['pattern' => '/^(disk_pct|disk_free_gb):[A-Za-z]:$/D', 'mode' => 'standard'],
    ['pattern' => '/^(svc_running|proc_running):[A-Za-z0-9_.-]{1,128}$/D', 'mode' => 'standard'],
    ['key' => 'agent_update_stalled', 'mode' => 'diagnose_only'],
    ['key' => 'win_patch_install_failed', 'mode' => 'diagnose_only'],
    ['pattern' => '/^eventlog_error_count:[A-Za-z0-9 ._-]{1,64}$/D', 'mode' => 'diagnose_only'],
    ['key' => 'baseline:cpu', 'mode' => 'standard'],
    ['key' => 'baseline:mem', 'mode' => 'standard'],
    ['key' => 'script_signal', 'mode' => 'diagnose_only'],
    ['key' => 'native_failed_services', 'mode' => 'diagnose_only'],
];

const WESTY_DIAGNOSE_ONLY_INSTRUCTION = 'This case is for diagnosis only. Run the reviewed checks, report what you find, change nothing, and hand the case to a person.';

function westy_route_mac_services(string $ruleKey,string $platform): bool
{
    return $ruleKey==='native_failed_services' && $platform==='macos';
}

function westy_route_mode(string $ruleKey, string $platform = 'windows'): ?string
{
    if ($ruleKey==='native_failed_services' && !westy_route_mac_services($ruleKey,$platform)) return null;
    foreach (WESTY_ALERT_ROUTES as $route) {
        if (isset($route['key']) ? $ruleKey === $route['key'] : preg_match($route['pattern'], $ruleKey) === 1) {
            return $route['mode'];
        }
    }
    return null;
}

function westy_route_diagnose_only(string $ruleKey, string $platform = 'windows'): bool
{
    return westy_route_mode($ruleKey, $platform) === 'diagnose_only';
}
