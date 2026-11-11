<?php
declare(strict_types=1);
/**
 * PHASE 6.3 slice 2 (6.3b) — COMPLIANCE EVIDENCE PACKS — pure core (DB-free, no I/O).
 *
 * This file is intentionally PURE: no `require`, no `db()`, no `cfg()`, no `e()`, no network, no
 * superglobals — nothing that touches bootstrap.php. It must stay safe to `require` in a hermetic
 * test with zero side effects. The page (portal/public/compliance_pack.php) and export
 * (portal/public/compliance_export.php) are separate, impure files that gather real data and call
 * into this one; they are out of scope here.
 *
 * House rule (honest blanks, mirrors lib/vuln.php): every string this file returns describes what
 * Milepost can or cannot READ. Nothing here is a verdict. This is evidence for a human reviewer to
 * read, never a pass/fail compliance determination, and never a certification.
 */

/**
 * The fixed label every pack in this slice carries.
 */
function compliance_evidence_label(): string
{
    return 'Evidence for review — not a compliance assessment';
}

/**
 * Framework registry. `sourced` is the fail-closed gate (mirrors vuln_curated_catalog's
 * `verified`): only a framework with `sourced === true` may ever show a control mapping. HIPAA and
 * SOC 2 identifiers are stable, publicly published, and citable. PCI DSS and CMMC control
 * identifiers have not been checked against the published standard from inside this repository, so
 * they ship unsourced — an unverified citation is exactly the failure mode this gate exists to
 * prevent.
 */
function compliance_frameworks(): array
{
    return [
        'hipaa' => [
            'name' => 'HIPAA Security Rule',
            'sourced' => true,
            'source_note' => '45 CFR Part 164 Subpart C, as published by HHS.',
        ],
        'soc2' => [
            'name' => 'SOC 2 (Trust Services Criteria)',
            'sourced' => true,
            'source_note' => 'AICPA Trust Services Criteria, 2017 (rev. 2022) common criteria.',
        ],
        'pci' => [
            'name' => 'PCI DSS',
            'sourced' => false,
            'source_note' => 'Control identifiers have not been checked against the published standard; no mapping is shown.',
        ],
        'cmmc' => [
            'name' => 'CMMC',
            'sourced' => false,
            'source_note' => 'Control identifiers have not been checked against the published model; no mapping is shown.',
        ],
    ];
}

/**
 * Signal registry: one entry per signal Milepost can actually read, and what each read is worth.
 * Every caveat states the real fleet/platform/switch/retention limits honestly — never a rosier
 * summary than the underlying collection mechanism supports.
 */
function compliance_signal_registry(): array
{
    return [
        'agents_enrolled' => [
            'label' => 'Enrolled device records',
            'source' => 'agents',
            'caveat' => 'Non-archived devices assigned to this client. Enrollment is a record of registration, not of ongoing posture.',
            'platform' => 'all',
        ],
        'agent_version_currency' => [
            'label' => 'Agent version vs. target version',
            'source' => 'agents.agent_version, agents.target_version',
            'caveat' => 'Reported by every agent that has ever checked in; a stale value simply means the device has not reported since.',
            'platform' => 'all',
        ],
        'presence' => [
            'label' => 'Online / offline presence',
            'source' => 'agents.last_seen_at, agents.presence, realtime presence',
            'caveat' => 'Realtime presence degrades to the heartbeat rule when the realtime backend is down; presence is not uptime.',
            'platform' => 'all',
        ],
        'capability_reported' => [
            'label' => 'Sensor capability advertisement',
            'source' => 'agents.capabilities_json',
            'caveat' => 'Only agents that have advertised are counted as reporting; a device that has never reported is a third state, never counted as lacking the capability.',
            'platform' => 'all',
        ],
        'patch_status' => [
            'label' => 'Windows Update pending list and counts',
            'source' => 'agent_patch_status',
            'caveat' => 'Windows-only, and only collected when patch.enabled is on (default off). Latest scan only, no history.',
            'platform' => 'windows',
        ],
        'os_security_updates' => [
            'label' => 'OS security-update evidence (derived)',
            'source' => 'derived from agent_patch_status at render time',
            'caveat' => 'Windows-only, requires patch.enabled. Derived, not a scan result; excludes definition-update churn by design.',
            'platform' => 'windows',
        ],
        'av_rtp' => [
            'label' => 'Anti-malware real-time protection state',
            'source' => 'agent_metric_samples:av_rtp_enabled',
            'caveat' => 'Windows only, realtime-connected agents 1.10.0+ with the sensor enabled by policy (policy-gated). Omitted entirely when the active AV product is not Defender or the status was unreadable.',
            'platform' => 'windows',
        ],
        'av_sig_age' => [
            'label' => 'Anti-malware signature age',
            'source' => 'agent_metric_samples:av_signature_age_days',
            'caveat' => 'Windows only, realtime-only, policy-gated. Detailed samples retained 14 days; beyond that only rollup min/avg/max survive.',
            'platform' => 'windows',
        ],
        'av_tamper' => [
            'label' => 'Anti-malware tamper protection state',
            'source' => 'agent_metric_samples:av_tamper_protected',
            'caveat' => 'Windows only, realtime-only, policy-gated. A boolean rollup minimum of 0 means it was off at some point in the bucket, not when or for how long.',
            'platform' => 'windows',
        ],
        'rw_canary' => [
            'label' => 'Ransomware canary trip state',
            'source' => 'agent_metric_samples:rw_canary_tripped, rw_canary_count',
            'caveat' => 'Windows only, realtime-only, agent 1.12.0+, policy-gated. Coverage depends entirely on the canary policy being applied to a volume.',
            'platform' => 'windows',
        ],
        'rw_velocity' => [
            'label' => 'File write velocity (ransomware indicator)',
            'source' => 'agent_metric_samples:rw_write_velocity',
            'caveat' => 'Windows only, realtime-only, agent 1.12.0+, policy-gated. Detailed samples retained 14 days only.',
            'platform' => 'windows',
        ],
        'usb_storage' => [
            'label' => 'Removable storage presence',
            'source' => 'agent_metric_samples:usb_storage_present',
            'caveat' => 'Windows only, realtime-only, agent 1.15.0+. Not signed or rolled out and no policy enables it as of this writing, so coverage may be zero.',
            'platform' => 'windows',
        ],
        'svc_running' => [
            'label' => 'Monitored Windows service running state',
            'source' => 'agent_metric_samples:svc_running',
            'caveat' => 'Windows only, realtime-only. Only services a policy explicitly names are sampled (policy-gated); an unnamed service produces no samples at all.',
            'platform' => 'windows',
        ],
        'update_stalled' => [
            'label' => 'Agent self-update stall state',
            'source' => 'agent_metric_samples:agent_update_stalled',
            'caveat' => 'Realtime-only, and only for agents with auto-update enabled.',
            'platform' => 'all',
        ],
        'alert_lifecycle' => [
            'label' => 'Alert lifecycle (open, ack, resolve, timing, severity, trigger)',
            'source' => 'alerts',
            'caveat' => 'Only where alerts.enabled is on and a rule fires. Maintenance windows fully suppress evaluation, so a quiet period may be a suppressed one. Never pruned.',
            'platform' => 'all',
        ],
        'alert_delivery' => [
            'label' => 'Notification delivery record, including withheld pages',
            'source' => 'alert_deliveries',
            'caveat' => 'Recorded wherever alerting ran; retention-wise never pruned. Reflects delivery attempts, not whether a human read the page.',
            'platform' => 'all',
        ],
        'audit_actions' => [
            'label' => 'Operator action audit',
            'source' => 'audit_log',
            'caveat' => 'Records actions only, never views. Never pruned; the detail field is truncated at 512 characters.',
            'platform' => 'all',
        ],
        'auth_events' => [
            'label' => 'Authentication events',
            'source' => 'audit_log (login, password_*, user_*, sso_*), users.last_login_at',
            'caveat' => 'Portal-wide, not client-scoped: these rows carry a null agent_id and can never be attributed to a single client. Never pruned.',
            'platform' => 'all',
        ],
        'remote_access' => [
            'label' => 'Remote access initiation record',
            'source' => "audit_log action 'remote_open'",
            'caveat' => 'Records initiation only: no duration, no session recording, and no termination event. Never pruned.',
            'platform' => 'all',
        ],
        'job_history' => [
            'label' => 'Job and script execution history',
            'source' => 'jobs, script_dispatch_links, automation_runs',
            'caveat' => 'Fleet-wide, never pruned. Reflects what was dispatched and its outcome record, not an independent verification of what ran on the endpoint.',
            'platform' => 'all',
        ],
        'isolation_state' => [
            'label' => 'Network isolation / containment state',
            'source' => 'agents.isolated, latched isolation alerts',
            'caveat' => 'Requires agent 1.11.0+ with the capability. Agent-measured, not derived from other signals.',
            'platform' => 'windows',
        ],
        'inventory_software' => [
            'label' => 'Installed software and hardware inventory',
            'source' => 'inventory.data_json',
            'caveat' => 'Latest snapshot only, no history and no version-over-time. Windows and Mac agents that report.',
            'platform' => 'all',
        ],
    ];
}

/**
 * Control areas. THE CATALOG. Every entry ALWAYS renders, regardless of evidence. Structural
 * invariant (enforced here in prose and by the hermetic suite): an area with an empty `signals`
 * list MUST carry a non-empty `not_evidenced_reason`; an area with a non-empty `signals` list MUST
 * carry an empty `not_evidenced_reason`. Never both empty, never both filled — a silent drop either
 * way is the one failure mode this catalog exists to prevent.
 *
 * `refs` carries HIPAA and SOC 2 identifiers only. PCI and CMMC are unsourced (see
 * compliance_frameworks()) and deliberately carry NO refs anywhere in this catalog — that absence
 * is the fail-closed gate working, enforced again at read time by compliance_framework_refs().
 */
function compliance_control_areas(): array
{
    return [
        // ── Evidenced or partially-evidenced areas (signals non-empty) ──────────────────────
        [
            'key' => 'malware_protection',
            'title' => 'Anti-malware protection and signature currency',
            'signals' => ['av_rtp', 'av_sig_age', 'av_tamper'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(B)', 'source' => '45 CFR 164.308(a)(5)(ii)(B)']],
                'soc2' => [['id' => 'CC6.8', 'source' => 'TSC 2017 CC6.8']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Presence of a reported value is evidence the sensor ran; it is not an assessment of the endpoint.',
        ],
        [
            'key' => 'patch_currency',
            'title' => 'Operating system patch currency',
            'signals' => ['patch_status', 'os_security_updates', 'agent_version_currency'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(B)', 'source' => '45 CFR 164.308(a)(5)(ii)(B)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Windows only, and only collected while patch.enabled is on.',
        ],
        [
            'key' => 'vulnerability_evidence',
            'title' => 'Third-party software vulnerability evidence',
            'signals' => ['os_security_updates', 'inventory_software'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(1)(ii)(A)', 'source' => '45 CFR 164.308(a)(1)(ii)(A)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Derived evidence from a curated catalog, not a scan result; unmatched or unverified software produces an honest blank, never a fabricated finding.',
        ],
        [
            'key' => 'ransomware_detection',
            'title' => 'Ransomware canary and write-velocity detection',
            'signals' => ['rw_canary', 'rw_velocity'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(6)(ii)', 'source' => '45 CFR 164.308(a)(6)(ii)']],
                'soc2' => [['id' => 'CC7.2', 'source' => 'TSC 2017 CC7.2']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Coverage depends entirely on the canary policy being applied to a given volume.',
        ],
        [
            'key' => 'removable_media',
            'title' => 'Removable storage device presence',
            'signals' => ['usb_storage'],
            'refs' => [
                'hipaa' => [['id' => '164.310(d)(1)', 'source' => '45 CFR 164.310(d)(1)']],
                'soc2' => [['id' => 'CC6.7', 'source' => 'TSC 2017 CC6.7']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Sensor is not yet signed or rolled out fleet-wide; coverage may be zero for a given period.',
        ],
        [
            'key' => 'asset_inventory',
            'title' => 'Endpoint asset and software inventory',
            'signals' => ['agents_enrolled', 'capability_reported', 'inventory_software'],
            'refs' => [
                'hipaa' => [['id' => '164.310(d)(1)', 'source' => '45 CFR 164.310(d)(1)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Latest snapshot only; no version-over-time history.',
        ],
        [
            'key' => 'endpoint_agent_currency',
            'title' => 'Endpoint agent version currency and presence',
            'signals' => ['agent_version_currency', 'presence'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(B)', 'source' => '45 CFR 164.308(a)(5)(ii)(B)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Presence reflects heartbeat/realtime reachability, not device uptime.',
        ],
        [
            'key' => 'service_monitoring',
            'title' => 'Monitored service availability',
            'signals' => ['svc_running', 'update_stalled'],
            'refs' => [
                'hipaa' => [['id' => '164.312(b)', 'source' => '45 CFR 164.312(b)']],
                'soc2' => [['id' => 'CC7.2', 'source' => 'TSC 2017 CC7.2']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Only services a policy explicitly names are monitored; an unnamed service produces no evidence either way.',
        ],
        [
            'key' => 'operator_action_audit',
            'title' => 'Operator action audit trail',
            'signals' => ['audit_actions'],
            'refs' => [
                'hipaa' => [['id' => '164.312(b)', 'source' => '45 CFR 164.312(b)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Records actions only; there is no read/view audit and no logout event.',
        ],
        [
            'key' => 'authentication_events',
            'title' => 'Portal authentication event record',
            'signals' => ['auth_events'],
            'refs' => [
                'hipaa' => [['id' => '164.312(d)', 'source' => '45 CFR 164.312(d)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Portal-level evidence: these rows are never attributable to a single client.',
        ],
        [
            'key' => 'remote_access_record',
            'title' => 'Remote access session initiation record',
            'signals' => ['remote_access'],
            'refs' => [
                'hipaa' => [['id' => '164.312(e)(1)', 'source' => '45 CFR 164.312(e)(1)']],
                'soc2' => [['id' => 'CC6.6', 'source' => 'TSC 2017 CC6.6']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Initiation only; no session duration, no recording, no termination event.',
        ],
        [
            'key' => 'incident_alerting',
            'title' => 'Incident alerting and delivery record',
            'signals' => ['alert_lifecycle', 'alert_delivery'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(6)(ii)', 'source' => '45 CFR 164.308(a)(6)(ii)']],
                'soc2' => [['id' => 'CC7.3', 'source' => 'TSC 2017 CC7.3']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Maintenance windows suppress evaluation; a quiet period may be a suppressed one, not an all-clear.',
        ],
        [
            'key' => 'containment_capability',
            'title' => 'Endpoint network isolation / containment record',
            'signals' => ['isolation_state'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(6)(ii)', 'source' => '45 CFR 164.308(a)(6)(ii)']],
                'soc2' => [['id' => 'CC7.4', 'source' => 'TSC 2017 CC7.4']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Requires agent 1.11.0+ with the isolation capability; is agent-measured, not inferred.',
        ],
        [
            'key' => 'privileged_action_governance',
            'title' => 'Privileged and automated action execution record',
            'signals' => ['job_history'],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(4)(ii)(A)', 'source' => '45 CFR 164.308(a)(4)(ii)(A)']],
                'soc2' => [['id' => 'CC6.3', 'source' => 'TSC 2017 CC6.3']],
            ],
            'not_evidenced_reason' => '',
            'note' => 'Reflects what was dispatched and its recorded outcome, not an independent, out-of-band verification.',
        ],

        // ── Not-evidenced areas (signals deliberately empty; see §1b of the design brief) ───
        [
            'key' => 'disk_encryption',
            'title' => 'Encryption of data at rest on endpoints',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(a)(2)(iv)', 'source' => '45 CFR 164.312(a)(2)(iv)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no disk-encryption signal. BitLocker and FileVault state appear in no '
                . 'inventory field and in no metric key. This says nothing about whether the endpoints are actually encrypted.',
            'note' => '',
        ],
        [
            'key' => 'mfa',
            'title' => 'Multi-factor authentication',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(d)', 'source' => '45 CFR 164.312(d)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no MFA signal for the portal, for endpoints, or for any customer identity '
                . 'system. This says nothing about whether MFA is actually enforced anywhere.',
            'note' => '',
        ],
        [
            'key' => 'log_retention',
            'title' => 'Endpoint log retention and centralized logging',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(b)', 'source' => '45 CFR 164.312(b)']],
                'soc2' => [['id' => 'CC7.2', 'source' => 'TSC 2017 CC7.2']],
            ],
            'not_evidenced_reason' => 'Milepost collects no endpoint logs at all. Its own audit_log retention is a property of the '
                . 'Milepost portal itself, not of the client environment, and this says nothing about the client\'s own logging.',
            'note' => '',
        ],
        [
            'key' => 'host_firewall',
            'title' => 'Host firewall state',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(e)(1)', 'source' => '45 CFR 164.312(e)(1)']],
                'soc2' => [['id' => 'CC6.6', 'source' => 'TSC 2017 CC6.6']],
            ],
            'not_evidenced_reason' => 'Milepost collects no structured host firewall signal. Any script output for this area is '
                . 'free text, unparsed. This says nothing about whether a host firewall is actually in place or enabled.',
            'note' => '',
        ],
        [
            'key' => 'local_admin',
            'title' => 'Local administrator accounts and least privilege',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(4)(ii)(A)', 'source' => '45 CFR 164.308(a)(4)(ii)(A)']],
                'soc2' => [['id' => 'CC6.3', 'source' => 'TSC 2017 CC6.3']],
            ],
            'not_evidenced_reason' => 'Milepost collects no structured local-administrator or least-privilege signal. Any script '
                . 'output for this area is free text, unparsed. This says nothing about who actually holds local admin rights.',
            'note' => '',
        ],
        [
            'key' => 'password_policy',
            'title' => 'Password, screen-lock, and account-lockout policy',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(D)', 'source' => '45 CFR 164.308(a)(5)(ii)(D)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no password, screen-lock, or account-lockout policy signal at all. This says '
                . 'nothing about whether such a policy is actually configured or enforced.',
            'note' => '',
        ],
        [
            'key' => 'backup_recovery',
            'title' => 'Backup and recovery status',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(7)(ii)(A)', 'source' => '45 CFR 164.308(a)(7)(ii)(A)']],
                'soc2' => [['id' => 'A1.2', 'source' => 'TSC 2017 A1.2']],
            ],
            'not_evidenced_reason' => 'Milepost collects no backup or recovery status signal at all. This says nothing about whether '
                . 'backups actually exist, run, or would restore successfully.',
            'note' => '',
        ],
        [
            'key' => 'boot_integrity',
            'title' => 'Secure Boot, TPM, and boot integrity',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(c)(1)', 'source' => '45 CFR 164.312(c)(1)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no Secure Boot, TPM, or boot-integrity signal at all. This says nothing '
                . 'about whether boot integrity protections are actually present or enabled.',
            'note' => '',
        ],
        [
            'key' => 'media_sanitization',
            'title' => 'Media sanitization and asset disposal',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.310(d)(2)(i)', 'source' => '45 CFR 164.310(d)(2)(i)']],
                'soc2' => [['id' => 'CC6.5', 'source' => 'TSC 2017 CC6.5']],
            ],
            'not_evidenced_reason' => 'Milepost collects no media-sanitization or disposal signal. Archiving a device record in '
                . 'Milepost is not disposal evidence, and this says nothing about how media is actually sanitized or disposed of.',
            'note' => '',
        ],
        [
            'key' => 'network_segmentation',
            'title' => 'Network segmentation',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(e)(1)', 'source' => '45 CFR 164.312(e)(1)']],
                'soc2' => [['id' => 'CC6.6', 'source' => 'TSC 2017 CC6.6']],
            ],
            'not_evidenced_reason' => 'Milepost collects no network-segmentation signal. LAN discovery lists nodes it can see; it '
                . 'evidences no segmentation, and this says nothing about how the client\'s network is actually segmented.',
            'note' => '',
        ],
        [
            'key' => 'time_sync',
            'title' => 'Time synchronization',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(b)', 'source' => '45 CFR 164.312(b)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no time-synchronization signal at all. This says nothing about whether '
                . 'endpoint clocks are actually kept in sync with a trusted time source.',
            'note' => '',
        ],
        [
            'key' => 'authenticated_scanning',
            'title' => 'Authenticated vulnerability scanning',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(1)(ii)(A)', 'source' => '45 CFR 164.308(a)(1)(ii)(A)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no signal from an authenticated vulnerability scan. The vulnerability '
                . 'evidence area is derived from patch state, not a scan result, and this says nothing about the outcome of an actual scan.',
            'note' => '',
        ],
        [
            'key' => 'administrative_controls',
            'title' => 'Physical safeguards, workforce training, risk analysis, BAAs, and vendor management',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(1)(i)', 'source' => '45 CFR 164.308(a)(1)(i)']],
                'soc2' => [['id' => 'CC1.1', 'source' => 'TSC 2017 CC1.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no signal for any of these administrative controls, and never will: physical '
                . 'safeguards, workforce training, risk analysis, business associate agreements, written policies and procedures, and '
                . 'vendor management are all outside anything a monitoring agent can read. This says nothing about whether they exist.',
            'note' => '',
        ],
        [
            'key' => 'read_access_auditing',
            'title' => 'Read / view access auditing',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(b)', 'source' => '45 CFR 164.312(b)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no signal for read or view access. It records actions only, never views: '
                . 'viewing a device, viewing inventory, or viewing a report is never recorded, and this says nothing about whether '
                . 'such viewing actually happened.',
            'note' => '',
        ],
        [
            'key' => 'session_termination',
            'title' => 'Logout / session termination record',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.312(a)(2)(iii)', 'source' => '45 CFR 164.312(a)(2)(iii)']],
                'soc2' => [['id' => 'CC6.1', 'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' => 'Milepost collects no signal for session termination. It records session start but not session '
                . 'end: logout writes nothing to the audit trail, and this says nothing about whether sessions are actually terminated promptly.',
            'note' => '',
        ],
        [
            'key' => 'mac_endpoint_posture',
            'title' => 'Mac endpoint security posture',
            'signals' => [],
            'refs' => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(B)', 'source' => '45 CFR 164.308(a)(5)(ii)(B)']],
                'soc2' => [['id' => 'CC7.1', 'source' => 'TSC 2017 CC7.1']],
            ],
            'not_evidenced_reason' => 'Mac endpoints contribute only heartbeat presence and inventory. Every patch, AV, canary, USB, '
                . 'service, and isolation signal is Windows-only, so this says nothing about the actual security posture of a Mac.',
            'note' => '',
        ],
    ];
}

/**
 * Map an internal evidence state to human-facing display text. Deliberately verdict-free: no
 * "pass"/"fail"/"compliant" anywhere. Unknown states fail closed to the not-evidenced label —
 * never to "evidenced".
 */
function compliance_state_label(string $state): string
{
    switch ($state) {
        case 'evidenced':
            return 'Evidence present';
        case 'not_evidenced':
            return 'Not evidenced by Milepost';
        case 'unavailable':
            return 'Signal unavailable';
        default:
            return 'Not evidenced by Milepost';
    }
}

/**
 * The fail-closed framework gate. Returns the refs for $frameworkKey only when that framework is
 * sourced === true in $frameworks; otherwise returns [] regardless of what $area['refs'] contains.
 * An unsourced framework (pci, cmmc) can therefore NEVER display a control mapping, even if the
 * catalog entry happens to carry refs for it.
 */
function compliance_framework_refs(array $area, string $frameworkKey, array $frameworks): array
{
    $fw = $frameworks[$frameworkKey] ?? null;
    if (!is_array($fw) || ($fw['sourced'] ?? false) !== true) {
        return [];
    }
    $refs = $area['refs'][$frameworkKey] ?? [];
    return is_array($refs) ? $refs : [];
}

/**
 * Resolve a control area's evidence state against a set of available signal keys.
 *
 *  - 'not_evidenced' — the area has no mapped signals at all (a permanent gap).
 *  - 'unavailable'   — the area has mapped signals, but none of them are present in
 *                       $availableSignalKeys (sensor off, agent incapable, realtime down, nothing
 *                       reported, or the reader itself failed — all indistinguishable from here).
 *  - 'evidenced'     — otherwise: at least one mapped signal is present.
 *
 * A signal bag can never satisfy an area that has no mapped signals — there is no path from
 * 'not_evidenced' to 'evidenced' regardless of what is in $availableSignalKeys.
 */
function compliance_area_state(array $area, array $availableSignalKeys): string
{
    $signals = $area['signals'] ?? [];
    if (!is_array($signals) || count($signals) === 0) {
        return 'not_evidenced';
    }

    foreach ($signals as $signalKey) {
        if (in_array($signalKey, $availableSignalKeys, true)) {
            return 'evidenced';
        }
    }

    return 'unavailable';
}

// =================================================================================================
// IMPURE BOUNDARY — everything ABOVE this line is pure (no filesystem pull-in, no global DB
// connection helper, no global config lookup, no I/O) and safe to load hermetically. Everything
// BELOW touches the database via an INJECTED PDO argument — never the global connection helper —
// so this file's literal source stays free of a direct call to that helper, a direct call to the
// global config-lookup helper, or a file pull-in statement, and the hermetic suite's purity scan
// keeps passing. Nothing below this marker executes merely by loading the file; it only runs when
// a caller (compliance_pack.php or compliance_export.php) explicitly invokes it. Those callers are
// responsible for having already pulled in lib/patch.php, lib/vuln.php and lib/capabilities.php
// before calling compliance_gather_signals() below — this file pulls in nothing itself, on purpose.
// =================================================================================================

/**
 * Sign-in and account events of ONE workspace since $fromUtc, counted by action.
 *
 * These audit rows belong to no client (agent_id IS NULL), so they cannot be limited through a
 * client. They were counted with no workspace at all, which put every workspace's sign-ins, failed
 * sign-ins and account changes into one workspace's compliance pack (Frankie's ruling on the audit
 * pages, 2026-11-11, applies here too). The workspace is now part of the read, and bound. With no
 * workspace the answer is "nothing", never "everything".
 *
 * The page and the shared signal gatherer both use this one read, so they cannot disagree.
 *
 * @return list<array{action: string, c: int|string}>
 */
function compliance_auth_action_counts(PDO $pdo, int $tenantId, string $fromUtc): array
{
    if ($tenantId <= 0) return [];
    $actions = ['login', 'password_change', 'password_reset', 'pw_reset_request', 'pw_reset_complete',
        'user_add', 'user_delete', 'user_restore', 'user_set_email', 'sso_deny', 'sso_degraded', 'sso_claim_ambiguous'];
    $marks = implode(',', array_fill(0, count($actions), '?'));
    $st = $pdo->prepare(
        "SELECT action, COUNT(*) c FROM audit_log
          WHERE tenant_id = ? AND agent_id IS NULL AND created_at >= ? AND action IN ($marks) GROUP BY action"
    );
    $st->execute([$tenantId, $fromUtc, ...$actions]);
    return $st->fetchAll();
}

/**
 * THE single shared signal gatherer. Both compliance_pack.php (HTML) and compliance_export.php
 * (CSV) MUST call ONLY this function to build their signal bag — never build a second, independent
 * copy of this logic. That is what keeps the two documents from disagreeing about the same client
 * at the same moment. Every individual read is independently try/catch'd to an honest empty
 * result: one failing reader (e.g. the alert_deliveries JOIN) can never blank signals a different,
 * successful reader already established.
 *
 * @param PDO $pdo Injected connection — never the global db() helper, so this file's literal
 *   source stays free of `db()`/`cfg()`/`require` and the hermetic purity scan keeps passing.
 * @param int $clientId
 * @param array<int,array<string,mixed>> $agents Non-archived agent rows for this client. Each row
 *   MUST carry at least `id`; signal computation additionally reads `agent_version` and
 *   `capabilities_json` when present.
 * @param int $sinceUtc Unix timestamp — the start of the evidence window.
 * @param int $tenantId The viewer's workspace. The sign-in and account events are counted for this
 *   workspace only; with no workspace (0) they are not counted at all, so the signal stays absent.
 * @return array<string,bool> signal-key => true (only present entries are ever included; absence
 *   of a key means "no evidence found", never "false").
 */
function compliance_gather_signals(PDO $pdo, int $clientId, array $agents, int $sinceUtc, int $tenantId = 0): array
{
    $signals = [];
    $ids = [];
    foreach ($agents as $a) {
        $id = (int)($a['id'] ?? 0);
        if ($id > 0) $ids[] = $id;
    }
    $fromUtc = gmdate('Y-m-d H:i:s', $sinceUtc);

    // --- Enrollment / presence / version / capability / isolation (from the agent rows only). ---
    if ($agents !== []) {
        $signals['agents_enrolled'] = true;
        $signals['presence'] = true;
    }
    foreach ($agents as $a) {
        if (trim((string)($a['agent_version'] ?? '')) !== '') {
            $signals['agent_version_currency'] = true;
        }
        $caps = function_exists('mp_capabilities_from_stored')
            ? mp_capabilities_from_stored($a['capabilities_json'] ?? '')
            : [];
        if ($caps !== []) { $signals['capability_reported'] = true; }
        if (in_array('action_host_isolate', $caps, true)) { $signals['isolation_state'] = true; }
    }

    // --- Patch status + derived OS security-update evidence. -----------------------------------
    // Deliberately queries agent_patch_status DIRECTLY for pending_json — patch_fleet() (lib/
    // patch.php) omits pending_json by design for its other callers, and vuln_security_update_
    // findings() can never produce a finding without it. Do not route this through patch_fleet().
    if (function_exists('patch_enabled') && patch_enabled() && $ids !== []) {
        $patchRows = [];
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare(
                "SELECT agent_id, last_scan_at, pending_json FROM agent_patch_status WHERE agent_id IN ($ph)"
            );
            $st->execute($ids);
            $patchRows = $st->fetchAll();
        } catch (Throwable $e) { $patchRows = []; }

        if ($patchRows !== []) {
            $signals['patch_status'] = true;
            if (function_exists('vuln_security_update_findings')) {
                $now = new DateTimeImmutable('now');
                foreach ($patchRows as $row) {
                    try {
                        $decoded = json_decode((string)($row['pending_json'] ?? ''), true);
                        $shaped = [
                            'last_scan_at' => $row['last_scan_at'] ?? null,
                            'pending_json' => is_array($decoded) ? $decoded : null,
                        ];
                        $findings = vuln_security_update_findings($shaped, $now);
                        if ($findings !== []) { $signals['os_security_updates'] = true; break; }
                    } catch (Throwable $e) { /* honest blank for this agent; keep scanning others */ }
                }
            }
        }
    }

    // --- Posture sensors — latest sample per (agent, metric, instance). ------------------------
    $sensorMetricToSignal = [
        'av_rtp_enabled' => 'av_rtp',
        'av_signature_age_days' => 'av_sig_age',
        'av_tamper_protected' => 'av_tamper',
        'rw_canary_tripped' => 'rw_canary',
        'rw_canary_count' => 'rw_canary',
        'rw_write_velocity' => 'rw_velocity',
        'usb_storage_present' => 'usb_storage',
        'agent_update_stalled' => 'update_stalled',
        'svc_running' => 'svc_running',
    ];
    if ($ids !== []) {
        try {
            $sensorKeys = array_keys($sensorMetricToSignal);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $phk = implode(',', array_fill(0, count($sensorKeys), '?'));
            $st = $pdo->prepare(
                "SELECT s.agent_id, s.metric_key FROM agent_metric_samples s
                   JOIN (SELECT agent_id, metric_key, instance, MAX(sampled_at) m FROM agent_metric_samples
                          WHERE agent_id IN ($ph) AND metric_key IN ($phk)
                          GROUP BY agent_id, metric_key, instance) t
                     ON t.agent_id = s.agent_id AND t.metric_key = s.metric_key
                    AND t.instance = s.instance AND t.m = s.sampled_at"
            );
            $st->execute([...$ids, ...$sensorKeys]);
            foreach ($st->fetchAll() as $r) {
                $mk = (string)($r['metric_key'] ?? '');
                if (isset($sensorMetricToSignal[$mk])) $signals[$sensorMetricToSignal[$mk]] = true;
            }
        } catch (Throwable $e) { /* honest blank */ }
    }

    // --- Alerts + delivery record. ---------------------------------------------------------------
    if ($ids !== []) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT agent_id FROM alerts WHERE agent_id IN ($ph) AND opened_at >= ?");
            $st->execute([...$ids, $fromUtc]);
            if ($st->fetchAll() !== []) $signals['alert_lifecycle'] = true;
        } catch (Throwable $e) { /* honest blank */ }

        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = tenant_prepare(
                $pdo,
                "SELECT ad.status FROM alert_deliveries ad JOIN alerts a ON a.id = ad.alert_id
                  WHERE ad.tenant_id = ? AND a.agent_id IN ($ph) AND ad.created_at >= ?"
            );
            $st->execute([tenant_require(), ...$ids, $fromUtc]);
            if ($st->fetchAll() !== []) $signals['alert_delivery'] = true;
        } catch (TenantScopeMissing|TenantNotScoped $e) {
            /* A tenancy refusal is NOT an honest blank. Blanked here it would print the
               notification-delivery record as "not evidenced" inside a document a human reads AS
               evidence — wrong, plausible and silent. Surface it instead. */
            throw $e;
        } catch (Throwable $e) { /* honest blank */ }
    }

    // --- Client-scoped audit (includes remote_access derived from action = remote_open). ---------
    if ($ids !== []) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare(
                "SELECT action, COUNT(*) c FROM audit_log WHERE agent_id IN ($ph) AND created_at >= ? GROUP BY action"
            );
            $st->execute([...$ids, $fromUtc]);
            $auditCounts = $st->fetchAll();
            if ($auditCounts !== []) $signals['audit_actions'] = true;
            foreach ($auditCounts as $r) {
                if ((string)($r['action'] ?? '') === 'remote_open') $signals['remote_access'] = true;
            }
        } catch (Throwable $e) { /* honest blank */ }
    }

    // --- Workspace-level sign-in and account events: not tied to a client (agent_id IS NULL rows),
    //     and counted for the viewer's own workspace only. ------------------------------------------
    try {
        if (compliance_auth_action_counts($pdo, $tenantId, $fromUtc) !== []) $signals['auth_events'] = true;
    } catch (Throwable $e) { /* honest blank */ }

    // --- Jobs. --------------------------------------------------------------------------------------
    if ($ids !== []) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT COUNT(*) c FROM jobs WHERE agent_id IN ($ph) AND created_at >= ?");
            $st->execute([...$ids, $fromUtc]);
            $row = $st->fetch();
            if ($row !== false && (int)$row['c'] > 0) $signals['job_history'] = true;
        } catch (Throwable $e) { /* honest blank */ }
    }

    // --- Inventory. ---------------------------------------------------------------------------------
    if ($ids !== []) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT agent_id FROM inventory WHERE agent_id IN ($ph)");
            $st->execute($ids);
            if ($st->fetchAll() !== []) $signals['inventory_software'] = true;
        } catch (Throwable $e) { /* honest blank */ }
    }

    return $signals;
}
