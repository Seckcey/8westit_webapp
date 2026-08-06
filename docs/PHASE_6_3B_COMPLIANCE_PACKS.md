# Phase 6.3 slice 2 (6.3b) — Compliance Evidence Packs — DESIGN BRIEF

**Status: DESIGNED, NOT BUILT (2026-08-06).** Produced by a six-agent parallel mapping pass over the
existing report, audit, telemetry, auth/render and honesty-doctrine surfaces, then synthesised. Every
file reference below was verified by reading the file.

> **Naming note (D1 below):** the string "Phase 6.3" is already taken by the audit-trail slice
> (`docs/PHASE_6_3_AUDIT_TRAIL.md`, whose hermetic suite prints a literal banner a guard matches), so
> this slice is **6.3b** and uses the `compliance` / `6_3b` prefix throughout.

> **FOUNDER DECISION REQUIRED BEFORE BUILDING — see §1b.** The mapping found that Milepost collects
> **no signal at all** for most of what HIPAA/PCI/CMMC/SOC 2 actually ask about: no disk-encryption
> state, no MFA, no backup status, no firewall state, no local-admin inventory, no password/lockout
> policy, no Secure Boot/TPM, no log retention, no read/view auditing, and nothing whatsoever for Mac
> endpoints. An honest pack is therefore mostly the sentence "not evidenced by Milepost". That is a
> real and defensible product — it tells a technician exactly where the gaps are — but it is NOT the
> "compliance reporting" a customer might picture, and the founder should decide which of the two he
> is buying before the code is written.

---

# DESIGN-READY BRIEF — Phase 6 slice 6.3: Compliance Evidence Packs

**Status:** design brief only. Nothing was modified. All references verified by reading the files.

---

## 0. Identity decisions (make these first — they unblock everything else)

**D1 — Naming. The string "Phase 6.3" is already owned in code and must not be reused as a file prefix.** `portal/lib/audit_trail.php:3`, `portal/public/audit_trail.php:3`, `portal/public/audit_export.php:3`, `portal/tests/audit_trail_test.php:2`, `tests/repo/phase6_3_audit_trail.test.js:3` and `docs/PHASE_6_3_AUDIT_TRAIL.md` all say it, and the hermetic suite prints the literal banner `PHASE 6.3 AUDIT TRAIL TESTS PASSED` which the JS guard regex-matches. This slice is **6.3 slice 2**. Use the prefix `6_3b` / `compliance`:

| Artifact | Path |
|---|---|
| Doc | `docs/PHASE_6_3B_COMPLIANCE_PACKS.md` (opens by closing out `docs/PHASE_6_3_AUDIT_TRAIL.md:25-27`, which explicitly scoped compliance packs OUT and left them "open for 6.3 COMPLETE") |
| Pure lib | `portal/lib/compliance.php` |
| Page | `portal/public/compliance_pack.php` |
| Export | `portal/public/compliance_export.php` |
| Hermetic suite | `portal/tests/compliance_pack_test.php`, banner `PHASE 6.3B COMPLIANCE PACK TESTS PASSED` |
| Repo guard | `tests/repo/phase6_3b_compliance_packs.test.js` |

**D2 — No new tables, no migration, no schema change.** Every signal the pack needs already exists. See §5.

**D3 — No new metric keys, no new alert rules.** Therefore **nothing is added to `westy_alert_rule_metric_keys()` (`portal/lib/westy.php:73-76`) and nothing changes in `portal/tests/westy_drafts_test.php`.** The parity guard stays green untouched. CIS baseline *checks* are explicitly deferred (§6) — they would drag in the agent-side pin lattice (`ALL 461 ASSERTIONS PASSED` pinned in four files, `caps.Length == 15`, `<Version>1.15.0</Version>` pinned in five) and turn one sprint into three.

---

## 1. What evidence actually exists

Columns: **Signal** → **Where stored** → **Fleet coverage today** → **Freshness / retention**.

### 1a. Signals that exist and are usable

| Signal | Where stored | Fleet coverage today | Freshness / retention |
|---|---|---|---|
| Enrolled device inventory (hostname, site, client, OS, last user, IPs) | `agents` (`portal/db/schema.sql:76-103`) | All enrolled devices. **2 dogfood Windows endpoints (ids 2, 4)** | Live; `last_seen_at` per heartbeat. Never pruned |
| Online / presence | `agents.last_seen_at` + `agents.presence` + RT presence (`rt_presence()`) | All devices; RT presence degrades to the heartbeat rule when RT is down | Live |
| Agent version currency | `agents.agent_version`, `agents.target_version` | All devices that ever reported | Live |
| Sensor capability per device | `agents.capabilities_json` (`2026-07-30_agent_capabilities.sql`) | Only agents ≥ R3 that have advertised. **NULL/'' = NEVER REPORTED — a third state, not "lacks capability"** | Live |
| Windows Update pending list + counts | `agent_patch_status` (agent-POSTed; survives without realtime) | Windows agents only, **and only when `patch.enabled` is ON — it is DEFAULT OFF** | `last_scan_at`; row is latest-only, no history. Never pruned |
| Third-party app updates | `agent_app_updates` | **`winget.enabled` DEFAULT OFF → effectively zero** | Latest-only |
| OS security-update *evidence* (derived) | computed live by `vuln_security_update_findings()` from `agent_patch_status` | Same as patch status; **`vuln.enabled` is OFF in production** | Derived at render time |
| Curated third-party vuln catalog | `vuln_curated_catalog()` — **all six entries `verified => false`** | **ZERO findings for every input, by design** (`portal/lib/vuln.php:271`) | n/a — unsourced |
| CPU / memory / disk %, disk free, disk health | `agent_metric_samples` / `agent_metric_rollup` | **Realtime-connected agents ONLY** | raw 14d, hourly 90d, daily 730d |
| AV/EDR posture: `av_rtp_enabled`, `av_tamper_protected`, `av_signature_age_days` | `agent_metric_samples` | Realtime + Windows + agent ≥ 1.10.0 + policy `sensor_av_posture` enabled. **Samples are OMITTED entirely when Defender is not the active product or WMI is unreadable** | raw 14d then rollup min/avg/max only |
| Ransomware canary: `rw_canary_count`, `rw_canary_tripped`, `rw_write_velocity` \| `rw_watch_overflow` | `agent_metric_samples` (instance = volume root) | Realtime + ≥ 1.12.0 + policy `sensor_rw_canary`. Verified 5/5 canaries on both volumes of both dogfood devices. **`rw_watch_overflow` has never produced a single sample** | raw 14d |
| Removable storage presence: `usb_storage_present` | `agent_metric_samples` | **≥ 1.15.0 — built and merged but NOT signed or rolled out, and no policy enables it. ZERO coverage today** | raw 14d |
| Agent self-update stall: `agent_update_stalled` | `agent_metric_samples` | Realtime + F6 agents with auto-update on | raw 14d |
| Monitored Windows services: `svc_running` | `agent_metric_samples` (instance = service name) | **Only services a policy explicitly names** (`monitor_services`, max 32). No policy = no samples | raw 14d |
| Alert lifecycle (open → ack → resolve, MTTA/MTTR, severity, rule, threshold, trigger value) | `alerts` | Fleet-wide, but only where rules fire and `alerts.enabled` is on. **Maintenance windows fully SUPPRESS evaluation and the offline sweep** | **Never pruned** — full history |
| Notification record incl. *withheld* pages | `alert_deliveries` (status `pending\|sent\|failed\|skipped`, reason in `last_error`) | Wherever alerting ran | Never pruned |
| Operator action audit (~90 action verbs) | `audit_log` | Fleet-wide | **Never pruned — complete back to first write.** `detail` silently truncated at 512 chars |
| Authentication events | `audit_log` action `login`, detail `success` \| `sso` \| `failed user=<n>`; plus `password_*`, `user_*`, `sso_*`; `users.last_login_at` | Portal-wide. **`agent_id` is NULL → NOT attributable to any client** | Never pruned |
| Remote access initiation | `audit_log` action `remote_open`, detail `rd=<rustdesk_id>` | Wherever RustDesk used | Never pruned. **Initiation only — no duration, no session recording, no termination event** |
| Privileged-action governance (tier, blast radius, approval, approver, decision time) | `tool_invocations` + `tool_actions` | **`tools.enabled` is OFF in production → no new rows** | Never pruned |
| Job / script execution history | `jobs`, `script_dispatch_links`, `automation_runs` | Fleet-wide | Never pruned |
| Containment state | `agents.isolated` (agent-**measured**, not derived), plus latched CRITICAL alerts `host_isolation_self_lift` / `host_isolation_lift_external` | ≥ 1.11.0 with capability. **Production verified 2026-08-02: zero agents isolated** | Live |
| Software + hardware inventory | `inventory.data_json` (system, cpu, disks, network, software) | Windows + Mac agents that report | Latest snapshot only — **no history, no version-over-time** |
| Telemetry coverage of the evidence itself | `agent_metric_rollup` counted as `COUNT(DISTINCT bucket_at) WHERE bucket='hour' AND metric_key='cpu'` | Realtime-connected devices only | rollup retention |
| Capability coverage of the evidence itself | `noc_capability_snapshot()` over `agents.capabilities_json` | All devices, split advertised / not_reported / below_min | Live |

### 1b. Signals that DO NOT EXIST (the honest gaps — these matter more)

| Control area a framework will ask for | Milepost signal | Reality |
|---|---|---|
| **Disk encryption (BitLocker / FileVault)** | **NONE** | `Inventory.cs:14-152` collects system/cpu/disks/network/software and nothing else. There is no BitLocker, no volume-encryption field anywhere in `inventory`, `agents`, or any metric key. The only artefact is free-text stdout from the optional catalog script `sec_bitlocker_status` landing in `jobs.output` — unparsed, unstructured, ad-hoc, and only 18 of the 40 catalog scripts were ever imported into production |
| **MFA (portal, endpoint, or customer identity)** | **NONE** | No MFA signal is collected or stored for anything |
| **Log retention / centralized logging** | **NONE** | Milepost collects no endpoint logs. Its own `audit_log` is never pruned — that is a property of *this system*, not of the client's environment, and must not be presented as the client's log-retention control |
| **Host firewall state** | **NONE** structured | Free-text `sec_firewall_status` script output only |
| **Local administrators / least privilege** | **NONE** structured | Free-text `sec_local_admins`, `sec_stale_accounts` only |
| **Password / screen-lock / account-lockout policy** | **NONE** | No signal at all |
| **Backup and recovery status** | **NONE** | No signal at all |
| **Secure Boot / TPM / boot integrity** | **NONE** | No signal at all |
| **Media sanitization / asset disposal** | **NONE** | Archiving a device in Milepost is not disposal evidence |
| **Network segmentation** | **NONE** | LAN discovery lists discovered nodes; it evidences no segmentation |
| **Time synchronization** | **NONE** | No signal |
| **Authenticated vulnerability scanning** | **NONE** | 6.2a is *evidence derived from patch state*, explicitly "not a scan result" |
| **Physical safeguards, workforce training, risk analysis, BAAs, written policies & procedures, vendor management** | **NONE** | Administrative controls. Milepost observes none of them and never will |
| **Read/view access auditing** | **NONE** | `audit_log` records ACTIONS only. Viewing a device, viewing inventory, running a report — none are recorded |
| **Logout / session termination** | **NONE** | `logout.php` writes nothing. Session start is recorded; session end is not |
| **Source IP of operator access** | **PARTIAL / MISLEADING** | `ip` is `$_SERVER['REMOTE_ADDR']` only, no X-Forwarded-For. Behind a proxy every row records the proxy |
| **Any posture evidence for Mac endpoints** | **NONE** | The capability registry offers Macs only `heartbeat_presence` and `inventory`. Every metric, patch and sensor capability is Windows-only |

### 1c. Three coverage facts that must appear on every pack

1. **No realtime = no posture evidence at all.** The agent constructs `MetricsCollector` *only* inside `Worker.StartRealtime()` (`agent/EightWestAgent/Worker.cs:192-228`), and the sole DB writer is `/api/svc/metrics_snapshot.php`. A polling-only agent emits zero AV, canary, USB, service, update-stall and resource samples. There is no HTTP fallback.
2. **Retention changes the shape of the evidence at 14 days.** Beyond 14 days a boolean posture metric survives only as rollup `min_v/avg_v/max_v`. `min_v = 0` on a boolean means "it was off at some point in that bucket" — not when, not for how long. A 90-day pack must say so.
3. **The fleet is two devices, and most switches are OFF** (`patch`, `winget`, `alerts`, `tools`, `terminal`, `vuln` all off or default-off). Zero findings is a two-device sample with most sensors dark, not fleet health.

---

## 2. The control-mapping model

### 2a. Decision D4 — one shared catalog of control *areas*, cross-referenced to four frameworks

**Do not build four separate framework catalogs.** That is how this slice sprawls. Build **one code-defined list of Milepost-observable control areas**, each carrying a `refs` map of framework → control identifiers. Selecting a framework filters and labels; it never changes the evidence logic. One catalog, one fold, one test surface.

### 2b. The three data structures (all code-defined in `portal/lib/compliance.php`, all PURE)

```php
/** Framework registry. `sourced` is the fail-closed gate (mirrors vuln_curated_catalog's `verified`). */
function compliance_frameworks(): array
{
    return [
        'hipaa' => ['name' => 'HIPAA Security Rule', 'sourced' => true,
                    'source_note' => '45 CFR Part 164 Subpart C, as published by HHS.'],
        'soc2'  => ['name' => 'SOC 2 (Trust Services Criteria)', 'sourced' => true,
                    'source_note' => 'AICPA Trust Services Criteria, 2017 (rev. 2022) common criteria.'],
        'pci'   => ['name' => 'PCI DSS', 'sourced' => false,
                    'source_note' => 'Control identifiers have not been checked against the published standard; no mapping is shown.'],
        'cmmc'  => ['name' => 'CMMC', 'sourced' => false,
                    'source_note' => 'Control identifiers have not been checked against the published model; no mapping is shown.'],
    ];
}

/** Signal registry: what Milepost can read, and what each read is worth. */
function compliance_signal_registry(): array
{
    return [
        'agents_enrolled' => [
            'label'    => 'Enrolled device records',
            'source'   => 'agents',
            'caveat'   => 'Non-archived devices assigned to this client.',
            'platform' => 'all',
        ],
        'av_rtp' => [
            'label'    => 'Anti-malware real-time protection state',
            'source'   => 'agent_metric_samples:av_rtp_enabled',
            'caveat'   => 'Windows only, realtime-connected agents 1.10.0+ with the sensor enabled by policy. '
                        . 'Omitted entirely when Defender is not the active product or the status was unreadable.',
            'platform' => 'windows',
        ],
        /* … one entry per signal in §1a … */
    ];
}

/** Control areas. THE CATALOG. Every entry renders, always. */
function compliance_control_areas(): array
{
    return [
        [
            'key'     => 'malware_protection',
            'title'   => 'Anti-malware protection and signature currency',
            'signals' => ['av_rtp', 'av_sig_age', 'av_tamper'],
            'refs'    => [
                'hipaa' => [['id' => '164.308(a)(5)(ii)(B)', 'source' => '45 CFR 164.308(a)(5)(ii)(B)']],
                'soc2'  => [['id' => 'CC6.8',                'source' => 'TSC 2017 CC6.8']],
            ],
            'not_evidenced_reason' => '',
            'note'  => 'Presence of a reported value is evidence that the sensor ran; it is not an assessment of the endpoint.',
        ],
        [
            'key'     => 'disk_encryption',
            'title'   => 'Encryption of data at rest on endpoints',
            'signals' => [],                       // <- deliberately empty
            'refs'    => [
                'hipaa' => [['id' => '164.312(a)(2)(iv)', 'source' => '45 CFR 164.312(a)(2)(iv)']],
                'soc2'  => [['id' => 'CC6.1',             'source' => 'TSC 2017 CC6.1']],
            ],
            'not_evidenced_reason' =>
                'Milepost collects no disk-encryption signal. BitLocker and FileVault state appear in no inventory '
              . 'field and in no metric key. Free-text output from an optional catalog script is not machine-readable '
              . 'evidence. This says nothing about whether the endpoints are encrypted.',
            'note'  => '',
        ],
        /* … ~28 entries total, see §2e … */
    ];
}
```

**Referential-integrity rule (hermetic test):** every id in `signals[]` must exist in `compliance_signal_registry()`; every area must have **either** `signals !== []` **or** a `not_evidenced_reason` of ≥ 40 characters — never both empty, never both filled. Every `refs` entry must carry a non-empty `source`.

### 2c. The three states — and there are exactly three

```php
const MP_COMPLIANCE_STATE_EVIDENCED     = 'evidenced';
const MP_COMPLIANCE_STATE_NO_DATA       = 'no_data';
const MP_COMPLIANCE_STATE_NOT_EVIDENCED = 'not_evidenced';

function compliance_state_label(string $state): string
{
    switch ($state) {
        case MP_COMPLIANCE_STATE_EVIDENCED:     return 'Evidence collected';
        case MP_COMPLIANCE_STATE_NO_DATA:       return 'No evidence in this period';
        case MP_COMPLIANCE_STATE_NOT_EVIDENCED: return 'Not evidenced by Milepost';
    }
    return 'Not evidenced by Milepost';   // fail closed, never "evidenced"
}
```

Resolution logic in the fold, in this order:

1. `signals === []` → **`not_evidenced`** (a permanent gap; renders `not_evidenced_reason`).
2. `signals !== []` and none of them is present in the signal bag → **`no_data`** (ambiguous: sensor off / agent incapable / realtime down / nothing happened / reader unavailable — the row must name all of those).
3. otherwise → **`evidenced`**, listing which mapped signals were present and which were not.

**No fourth state exists.** No `pass`, no `fail`, no `compliant`, no `partial`. `partial` is deliberately excluded: it invites a score.

### 2d. How a control with no evidence is represented — the no-silent-drop property

Every area in the catalog that references the selected framework **renders a row, always**, in HTML and in CSV, regardless of evidence. This is the single most important structural property of the slice and it is guard-pinned twice (§4):

- **hermetic:** `count($pack['areas']) === count(areas whose refs contain $framework)` for *every* input including an empty signal bag and an empty client.
- **guard:** the export must emit one row per area; the page must iterate the catalog, not the signal bag.

The pack shows **counts** of the three states — never a percentage, never a ratio, never a score.

### 2e. Fail-closed framework sourcing — **Decision D7 (confirm later)**

**HIPAA Security Rule and SOC 2 ship `sourced => true`.** Their control identifiers are stable, publicly published, and citable, and each `refs` entry carries its citation string.

**PCI DSS and CMMC ship `sourced => false` in 6.3.** I cannot verify their control identifiers from inside this repository, and an unverified citation is precisely the failure mode `vuln_curated_catalog()` was built to prevent. When a framework is `sourced => false`, the pack renders **no control rows at all** and instead shows a single panel: *"The control mapping for this framework has not been sourced. Milepost shows no mapping rather than an unverified one."* Flipping either to `true` is a one-line change plus a sourcing pass, exactly like flipping a curated catalog entry — and per the existing precedent it should require a PR citing the published standard.

> **Founder confirmation needed:** the kickoff names four frameworks; this ships two with mappings and two fail-closed-empty. That is honest and bounded. If Frankie wants all four mapped in 6.3, the sourcing pass is a separate, citable piece of work.

### 2f. The ~28 control areas to seed

**Evidenced or no-data (16):** `device_inventory`, `endpoint_agent_coverage`, `telemetry_coverage`, `os_patching`, `third_party_patching`, `malware_protection`, `ransomware_detection`, `removable_media`, `service_availability_monitoring`, `alerting_and_response`, `incident_containment`, `endpoint_action_audit`, `privileged_action_governance`, `remote_access_records`, `authentication_records`*, `account_management`*.

**Not evidenced (12):** `disk_encryption`, `multi_factor_authentication`, `log_retention`, `host_firewall`, `least_privilege_local_admin`, `password_and_lockout_policy`, `backup_and_recovery`, `boot_integrity`, `media_sanitization`, `network_segmentation`, `time_synchronization`, `administrative_and_physical_safeguards`.

\* **Decision D10:** `authentication_records` and `account_management` are **portal-level, not client-scoped** — `audit_log` has no `client_id`, and every auth/account/policy/automation action passes `agent_id = NULL`, so those rows can never be attributed to a client. They render in a visually separate section headed *"Portal-level evidence — covers the whole Milepost portal, not this client"*. Dropping them would hide real evidence; attributing them to the client would be false.

---

## 3. The page

### 3a. Auth, switch, routing

| Aspect | Decision |
|---|---|
| File | `portal/public/compliance_pack.php` |
| Contract class | **`session-page-admin`** — `enforce_https(); $user = require_admin();` |
| Why admin | The pack embeds audit-derived evidence (the same reason `audit_trail.php` is admin-only), and producing a framework-labelled document is an act with external consequences. **Decision D5.** Techs keep `client_report.php` |
| Kill switch | **`compliance.enabled`, DEFAULT OFF** |
| Switch check | Inline on the page, *before any DB access*: `if (!(cfg('compliance', [])['enabled'] ?? false)) { pack_unavailable($user); }` |
| Switch OFF behaviour | **404 + the neutral panel**, identical output to unknown/archived client — the off surface leaks nothing and matches `report_unavailable()` |
| URL | `compliance_pack.php?id=<clientId>` → framework picker; `?id=<clientId>&framework=hipaa\|soc2\|pci\|cmmc&range=30\|90` → the pack |

**Do not call `client_dashboard_requested_id()`.** It hard-requires `count($query) === 1` **and** `$rawQuery === 'id=' . $id` (`portal/lib/client_dashboard.php:25-34`) — any second parameter returns null. Parse instead:

```php
$clientId  = client_dashboard_positive_id($_GET['id'] ?? null);       // lib/client_dashboard.php:11
$framework = null;
if (isset($_GET['framework'])) {
    $fw = (string)$_GET['framework'];
    if (array_key_exists($fw, compliance_frameworks())) $framework = $fw;   // strict whitelist, no cast
}
$days = 30;
if (isset($_GET['range'])) { $rq = (string)$_GET['range']; if ($rq === '30' || $rq === '90') $days = (int)$rq; }
```

**Decision:** ranges are **30 and 90 only**. 7 days is not a compliance review period.

> ### LIVE DEFECT FOUND (not this slice's to fix)
> **`client_report.php`'s 7/30/90 range pills are dead links that render the neutral 404 today.** The page renders `client_report.php?id=5&range=7` links (`portal/public/client_report.php:119`) but parses the id with `client_dashboard_requested_id($_GET, $_SERVER['QUERY_STRING'])` (`:36`), which rejects the extra parameter. Verified by executing the real helper: `client_dashboard_requested_id(['id'=>'5'],'id=5')` → `5`; `client_dashboard_requested_id(['id'=>'5','range'=>'7'],'id=5&range=7')` → `NULL`. Only the default `?id=N` (30 days) URL works; the whitelist at `:44-47` is unreachable dead code. Every existing guard still passes because `tests/repo/phase8_2_client_report.test.js:69` only checks the call is *present*. **Decision D9: file it and fix it in its own small PR** (swap to `client_dashboard_positive_id($_GET['id'] ?? null)`, add a two-parameter test), not inside 6.3.

### 3b. Data gathering (page side — every read individually `try/catch` → `[]`)

```php
// 1. client
$client = client_dashboard_find_client(db(), $clientId);                 // lib/client_dashboard.php:66 → ['id','name']|null

// 2. agents — own query, because the pack needs capabilities_json
//    SELECT id, hostname, display_name, site, os_name, agent_version, last_seen_at,
//           heartbeat_secs, capabilities_json, isolated
//      FROM agents WHERE client_id = ? AND is_archived = 0 ORDER BY hostname

// 3. online status — the exact three-call idiom from client_report.php:62-64
$live = rt_enabled() ? rt_presence($ids) : [];
foreach ($agents as $i => $r) $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);

// 4. alerts opened in window
//    SELECT agent_id, severity, status, rule_key, opened_at, resolved_at
//      FROM alerts WHERE agent_id IN (...) AND opened_at >= ?

// 5. telemetry coverage — CANONICAL LITERALS, guard-pinned bug class
//    SELECT agent_id, COUNT(DISTINCT bucket_at) AS hours FROM agent_metric_rollup
//     WHERE bucket = 'hour' AND metric_key = 'cpu' AND agent_id IN (...) AND bucket_at >= ?
//     GROUP BY agent_id                              -- 'hour', never 'hourly'

// 6. patch
$patchFleet = patch_enabled() ? patch_fleet($clientId) : [];             // lib/patch.php:90

// 7. latest sensor samples (self-join on the PK prefix, one query)
//    SELECT s.agent_id, s.metric_key, s.instance, s.value, s.sampled_at
//      FROM agent_metric_samples s
//      JOIN (SELECT agent_id, metric_key, instance, MAX(sampled_at) m FROM agent_metric_samples
//             WHERE agent_id IN (...) AND metric_key IN ('av_rtp_enabled','av_tamper_protected',
//                   'av_signature_age_days','rw_canary_tripped','rw_canary_count',
//                   'usb_storage_present','agent_update_stalled','svc_running')
//             GROUP BY agent_id, metric_key, instance) t
//        ON t.agent_id=s.agent_id AND t.metric_key=s.metric_key
//       AND t.instance=s.instance AND t.m=s.sampled_at

// 8. per-agent audit action counts (client-attributable subset only)
//    SELECT action, COUNT(*) c FROM audit_log
//     WHERE agent_id IN (...) AND created_at >= ? GROUP BY action
//    NOTE: no index on `action`; this range-scans idx_audit_created + filesorts. Acceptable at
//    current fleet size. Do NOT add an index in this slice.

// 9. portal-level auth/account counts (NOT client-scoped — rendered in its own section)
//    SELECT action, COUNT(*) c FROM audit_log
//     WHERE agent_id IS NULL AND created_at >= ?
//       AND action IN ('login','password_change','password_reset','pw_reset_request',
//                      'pw_reset_complete','user_add','user_delete','user_set_email',
//                      'sso_deny','sso_degraded','sso_claim_ambiguous')
//     GROUP BY action
//    Failed logins are action='login' with detail LIKE 'failed%'. There is NO 'login_failed' action.
//    If failed-login counts are wanted, count detail prefixes in PHP; do not invent an action.

// 10. tool_invocations, only if tools_enabled()
```

Then build the **signal bag** — *entries are only added when real data exists; a missing key means no evidence*:

```php
$signals = [];   // signalId => ['devices' => int, 'summary' => string, 'oldest_ts' => ?int]
```

Then fold:

```php
$pack = mp_compliance_pack($framework, $client, compliance_control_areas(), $signals, [
    'now' => $now, 'days' => $days, 'frameworks' => compliance_frameworks(),
    'fleet_devices' => count($agents),
]);
```

### 3c. The pure fold (`portal/lib/compliance.php`)

```php
function mp_compliance_pack(string $framework, array $client, array $areas,
                            array $signals, array $opts = []): array
```

Returns:

```
[
  'framework'    => ['key','name','sourced'(bool),'source_note'],
  'client'       => ['id','name'],
  'period'       => ['days','from_ts','to_ts'],
  'areas'        => [ ['key','title','state','state_label','refs'=>[['id','source']],
                       'signals'=>[['id','label','caveat','present'(bool),'summary']],
                       'reason','note','portal_level'(bool)] , … ],
  'counts'       => ['evidenced'=>int,'no_data'=>int,'not_evidenced'=>int,'total'=>int],
  'fleet_devices'=> int,
  'label'        => compliance_evidence_label(),
  'generated_ts' => int,
]
```

Rules baked into the fold, each with a hermetic test:
- `sourced === false` → `areas` is `[]` and `counts` are all 0. Never a mapping.
- Every area referencing the framework appears in `areas`. **No filtering by evidence, ever.**
- An unknown/empty `$framework` → treated as unsourced, never as a default framework.
- No percentage, no ratio, no score is computed anywhere in the fold.
- `fleet_devices === 0` is surfaced so the page can print the empty-pack ambiguity sentence.
- **Purity:** no `db()`, no `cfg()`, no `require`. The kill-switch lives on the page precisely so this stays provable.

### 3d. Layout

```
[page-head]  <ClientName> — Compliance evidence pack
             [stat-pills no-print]  HIPAA | SOC 2 | PCI | CMMC · 30 days | 90 days · Print/PDF · Client report · Live board
[page-sub]   HIPAA Security Rule · last 30 days · generated <UTC> · Milepost by 8 West IT
[panel is-info]  <compliance_evidence_label()> + the four fixed honesty sentences (§4b)
[card]  Scope of this pack        — devices, online/offline, sites, agent versions, Mac count,
                                    capability coverage (advertised / not reported / below minimum),
                                    telemetry coverage (presence, NOT uptime), period bounds
[card]  Evidence summary          — three counts, as counts. No %, no bar, no score.
[card]  Control areas             — grid.mini: Control ref(s) | Area | Evidence state | What Milepost saw
[card]  Not evidenced by Milepost — the same table filtered to not_evidenced, each with its full reason
[card]  Portal-level evidence     — auth/account rows, headed "not client-scoped"
[card]  Limits of this evidence   — the fixed caveat list (§3f)
```

`layout_header('Compliance pack · ' . $client['name'], $user, false);` — pass **false** to skip the global open-alert count, as `client_report.php:105` does. Close with `layout_footer();`.

### 3e. Print behaviour — copy verbatim, change no CSS

`portal/public/assets/css/app.css` has **zero** print rules and no `.no-print` class; `.no-print` is defined only by this inline block. Emit it immediately after `layout_header()`:

```html
<style media="print">
  .topbar, .foot, .no-print { display: none !important; }
  body { background: #fff; }
  .card { break-inside: avoid; }
</style>
```

Put every control in `class="stat-pills no-print"`, and:

```html
<button type="button" class="pill" id="mp-print-btn">Print / PDF</button>
```
```html
<script>(function(){var b=document.getElementById('mp-print-btn');if(b)b.addEventListener('click',function(){window.print();});})();</script>
```

**Therefore `app.css` and `app.js` are untouched and `MP_ASSET_VER` (`portal/lib/render.php:8`, currently `'20260731b'`) MUST NOT be bumped.** There is no PDF library anywhere in the repo — a repo-wide grep for `pdf|dompdf|tcpdf|fpdf|mpdf|wkhtml|puppeteer` returns exactly one hit: the button label. "PDF" means the operator presses Ctrl+P. Do not design around a PDF generator.

### 3f. The fixed caveat block (renders on every pack, all frameworks)

- Telemetry coverage is hourly-rollup **presence, not uptime**; a device enrolled mid-period shows low coverage without being down.
- Posture sensors report only over a live realtime connection; a polling-only device produces no posture evidence at all.
- Detailed samples are retained 14 days; beyond that only hourly/daily minimum, average and maximum survive.
- Mac endpoints contribute only heartbeat presence and inventory — no posture evidence of any kind.
- Maintenance windows suppress alert evaluation; a quiet period may be a suppressed one.
- Operator audit records actions, not views: there is no logout event and no read/view record.
- Recorded source IP is the immediate connecting address; behind a proxy it is the proxy's.
- Devices whose capability set has never been reported are counted separately and are never counted as lacking a capability.

### 3g. Export

`portal/public/compliance_export.php`, class **`session-page-admin`**, same `id` / `framework` / `range` parsing, same switch check (404 when off).

```php
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="milepost-compliance-evidence-' . gmdate('Ymd-His') . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
```

`fputcsv` **only** — no `echo`, no `print`, no `implode(',')` (guard-pinned in the two existing exports).

- Row 1 (metadata): `['generated_utc', <ts>, 'client', <name>, 'framework', <name>, 'window_days', <n>, 'evidence_label', compliance_evidence_label()]`
- Row 2 (header): `['framework','control_ref','control_source','area_key','area_title','evidence_state','signals_present','signals_absent','what_milepost_saw','limits']`
- One row per control area — **including every `not_evidenced` area**, whose `what_milepost_saw` is empty and whose `limits` carries the full reason.
- Unsourced framework → **no control rows**, plus `['# the control mapping for this framework has not been sourced — Milepost shows no mapping rather than an unverified one']`.
- Zero devices → `['# this client has no active devices, or the device reader was unavailable — an empty export cannot tell those apart and proves nothing']`.

No row cap constant is needed (the catalog bounds the row count) — state that in a comment so a reviewer does not go looking for one.

### 3h. Exactly which helpers to reuse

| Helper | Signature / file | Use |
|---|---|---|
| `require_once __DIR__ . '/../lib/render.php';` | pulls `auth.php` → `bootstrap.php` → `alerts.php`, `client_dashboard.php` | **The only require you need** for `db() cfg() e() json_out() json_err() require_admin() layout_header() layout_footer() time_ago() agent_is_online()` |
| `enforce_https(): void` | `portal/lib/bootstrap.php:48` | First line of both endpoints — CI fails any public endpoint without it (except `logout.php`) |
| `require_admin(): array` | `portal/lib/auth.php:363` | Returns the user row; bare-text 403 for techs |
| `client_dashboard_positive_id($value): ?int` | `portal/lib/client_dashboard.php:11` | Canonical id parse |
| `client_dashboard_find_client(PDO $pdo, int $clientId): ?array` | `portal/lib/client_dashboard.php:66` | `['id','name']` or null; call as `client_dashboard_find_client(db(), $clientId)` |
| `patch_fleet(?int $clientId = null): array` | `portal/lib/patch.php:90` | `agent_id => ['compliance_pct','pending_count','critical_count','reboot_pending','last_scan_at']`; already `is_archived = 0` filtered; internally fail-soft |
| `patch_enabled(): bool` / `winget_enabled()` / `alerts_enabled()` / `rt_enabled()` / `tools_enabled()` | `patch.php:14`, `winget.php`, `alerts.php:39`, `realtime.php:18`, `tools.php:27` | Render **unavailable**, never zeros |
| `rt_presence(array $agentIds): array` | `portal/lib/realtime.php:157` | `[]` on any failure |
| `agent_is_online_with_presence(array $agent, array $presence): bool` | `portal/lib/render.php:39` | The `_online` flag |
| `mp_client_report(array $client, array $agents, array $alerts, array $patchFleet, array $coverage, array $opts = []): array` | `portal/lib/client_report.php:39` | **Consume it for the "Scope of this pack" card** — inherits null-not-zero, `coverage.available = false`, and fail-closed cross-client drops for free. `$opts`: `now` (int ts), `days` (clamped 1..365), `patch_on` (bool) |
| `noc_capability_snapshot(array $agents): array` | `portal/lib/capabilities.php:139` | PURE. `{rows: key => {label,platforms,min_version,advertised,not_reported,below_min}, agents_total, agents_reporting}` — the ready-made "coverage of the evidence itself" |
| `mp_capabilities_from_stored($json): array` / `mp_agent_platform(array $row): string` | `capabilities.php:103` / `:116` | `[]` = never reported; `'mac'` \| `'windows'` |
| `vuln_security_update_findings(?array $patchStatus, DateTimeImmutable $now): array` | `portal/lib/vuln.php:88` | PURE; 0 or 1 finding for the `os_patching` area |
| `alert_metric_label(string $mk, string $inst): string` / `alert_metric_unit(string $mk): string` | `portal/lib/alerts.php:450` / `:466` | Human labels already exist for `av_*`, `rw_*`, `usb_storage_present`, `agent_update_stalled` — do not invent new ones |
| `mp_isolation_badge($isolatedRaw, ?array $invocation): ?array` | `portal/lib/isolation.php:218` | Returns null unless the stored value is exactly `1` |
| `vuln_usb_presence_text(int $count): string` | `portal/lib/vuln.php:306` | `'None detected'` / `'1 device'` / `'N devices'` |
| The honest-null formatter | `portal/public/client_report.php:103` — `static fn ($v, string $suffix = '') => $v === null ? '—' : number_format((float)$v, 1) . $suffix` | Not in a lib; re-declare it inline |
| `report_unavailable()` shape | `portal/public/client_report.php:26-34` | Copy as page-local `pack_unavailable(array $user): void` — 404 + `mp-panel is-info`, identical for invalid id / unknown client / switch off |

**Do not use:** `client_dashboard_requested_id()` (see §3a), `patch_compliance_report()` (fleet-wide, no client seam — a tenancy-readiness regression here), `agent_metrics_latest` (carries only cpu/mem/disk_c/uptime/logged_user — no sensor values).

### 3i. Registration (all four or the slice degrades quietly)

1. **`docs/contracts/CONTROL_PLANE_API_V1.md`** — CI enumerates `git ls-files portal/public/**/*.php` and fails on any file missing a row, *and* cross-checks the declared class against auth markers. Add to the **Admin-only pages** block, alphabetically after `automation_approvals.php`:
   ```
   | `compliance_export.php` | session-page-admin | Compliance evidence pack CSV export (read-only; per client; every control area emitted, including those Milepost cannot evidence). |
   | `compliance_pack.php` | session-page-admin | Per-client compliance evidence pack (read-only; print-friendly; framework-mapped evidence for human review, never a compliance claim). |
   ```
2. **`portal/public/noc.php`** — add a per-client link beside the existing `report` link (`noc.php:184`), rendered only when the switch is on: `<a class="muted small" href="compliance_pack.php?id=…" title="Compliance evidence pack (read-only)">compliance</a>`. **Decision D6: no top-level nav entry** — the surface is off by default and per-client; adding it to `layout_header()`'s Admin block would also require a new `mp_nav_icon()` path key (an unknown key renders a silently empty SVG).
3. **`portal/public/assets/js/analytics.js`** — add `"compliance_pack.php": ["/compliance-pack", "Milepost Compliance Pack"]` to the `pages` map (unlisted pages silently report as `/other`). This is a JS file but **not** an asset behaviour change — still, to keep `MP_ASSET_VER` untouched, note this is a data-map addition only; if the team's convention is to bump on any `analytics.js` edit, **skip this registration rather than bump the cache-buster across the whole portal**, and say so in the PR.
4. **`portal/config/config.sample.php`** — new block at the end of the array (the array closes at `:439`, immediately after the `vuln` block):
   ```php
   // --- Compliance evidence packs (Phase 6.3 slice 2) ---
   // RELEASE SWITCH — DEFAULT OFF. Read-only evidence surface: while off (or the block/key is
   // missing), compliance_pack.php and compliance_export.php return the neutral 404 and touch no
   // database. When on, they map existing Milepost telemetry and audit records to framework
   // control areas FOR HUMAN REVIEW — never a pass/fail verdict, never a compliance claim, never a
   // certification (see lib/compliance.php's compliance_evidence_label()). Control areas Milepost
   // cannot evidence are always shown as "not evidenced", never omitted and never as passing.
   // Flipping this ON in production is a release: get approval first.
   'compliance' => [
       'enabled' => false,
   ],
   ```

---

## 4. Structural honesty — what the repo guard must pin

`tests/repo/phase6_3b_compliance_packs.test.js`. Copy the harness skeleton from `tests/repo/phase8_2_client_report.test.js:12-40` verbatim (it is the closest template), including the no-skip rule.

### 4a. Harness

```js
const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhpComments = (src) => src.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
// execFileSync('php', ['portal/tests/compliance_pack_test.php'], …)
//   ENOENT + IN_CI  → assert.fail('php is unavailable in CI — the compliance-pack test must not skip')
//   else            → assert.match(stdout, /PHASE 6\.3B COMPLIANCE PACK TESTS PASSED/)
```

**Also add a step to `.github/workflows/ci.yml`** (`php portal/tests/compliance_pack_test.php`), following the block pattern at `ci.yml:275-356`. `av_posture` is wired both ways; do both. **And in the same PR, fix the orphan:** `portal/tests/vuln_test.php` is executed by nothing — it is absent from `ci.yml`'s suite list and `tests/repo/phase6_2_vuln_usb.test.js` contains no `execFileSync`. Add `php portal/tests/vuln_test.php` to `ci.yml` and say so explicitly in the PR body.

### 4b. The verbatim label and the four fixed sentences

```php
function compliance_evidence_label(): string
{
    return 'Evidence for review — not a compliance assessment';
}
```

**The dash is an em dash, U+2014, not a hyphen** — the guard matches the string literally, and an editor or shell heredoc that normalizes it reds the build with a confusing diff. Same trap inside the CSV `#` rows.

Guard pins (against the **raw** source, comments included, so prose can't be stripped):

```js
assert.match(LIB,  /return 'Evidence for review — not a compliance assessment';/);
assert.match(PAGE, /compliance_evidence_label\(\)/);   // single source; never hand-written at a call site
assert.match(EXPORT, /compliance_evidence_label\(\)/);
```

Four sentences, each regex-pinned on the page (`\s+` between words so they may wrap):

| Purpose | Verbatim sentence | Guard regex |
|---|---|---|
| The pack's nature | `This pack is evidence for a human reviewer. It is not a compliance assessment, not an audit, and never a certification.` | `/not a compliance assessment/i` and `/never a certification/i` |
| Empty pack | `An empty pack cannot tell those apart, and is never proof of compliance.` | `/cannot tell/i` and `/never proof of compliance/i` |
| Switch / reader off | `Unavailable is not the same as compliant.` | `/unavailable is not the same as compliant/i` |
| Not-evidenced meaning | `Not evidenced by Milepost means this system collects no signal for it. It does not mean the control is absent, and it does not mean the control is in place.` | `/collects no signal for it/i` and `/does not mean the control is in place/i` |
| Coverage caveat | `Telemetry coverage is rollup presence, not uptime.` | `/not uptime/i` |

### 4c. Forbidden-verdict-word scan — the core anti-regression pin

Run against a **verdict surface** built from: (a) the whole of `compliance_control_areas()` and `compliance_frameworks()` and `compliance_state_label()` as they appear in the comment-stripped lib, and (b) the comment-stripped page and export — **minus an explicit allowlist of the negated sentences above**, removed by exact string before scanning.

```js
const ALLOWED = [
  'not a compliance assessment', 'never a certification', 'never proof of compliance',
  'unavailable is not the same as compliant', 'does not mean the control is in place',
  'compliance_pack', 'compliance_export', 'compliance_evidence_label', 'compliance_control_areas',
  'compliance_frameworks', 'compliance_state_label', 'compliance_signal_registry',
  'Compliance evidence pack', 'HIPAA Security Rule', "'compliance'",
];
// strip each ALLOWED literal from the stripped source, then:
for (const banned of [
  /\bcertif/i,                 // certified, certification, certifies
  /\bcompliant\b/i, /\bnon-?compliant\b/i, /\bcompliance status\b/i,
  /\bpass(ed|ing|es)?\b/i, /\bfail(ed|ing|s|ure)?\b/i,   // note: comments already stripped
  /\battest/i, /\bassur(ed|ance)\b/i, /\bvalidat(ed|ion)\b/i,
  /\bmeets?\s+(the\s+)?requirement/i, /\bsatisf(y|ies|ied)\b/i,
  /\bin\s+scope\s+for\s+certification/i, /\baudit-?ready\b/i,
  /\bscore\b/i, /\bgrade\b/i, /\brating\b/i,
  /\d+\s*%/, /\bpercent/i,     // NO percentages anywhere in the pack
]) assert.doesNotMatch(verdictSurface, banned, `the pack must never render "${banned}"`);
```

The `%` ban is why **`agent_patch_status.compliance_pct` is deliberately not surfaced** — the pack reports pending counts, critical counts and scan age instead. That removes the "% compliant" language class entirely.

### 4d. No-silent-drop

```js
assert.match(LIB, /NO SILENT DROP/);        // the doctrine header token
assert.match(LIB, /NOT EVIDENCED/);
assert.match(PAGE,   /compliance_control_areas\(\)/);  // page iterates the CATALOG…
assert.match(EXPORT, /compliance_control_areas\(\)/);  // …and so does the export
assert.doesNotMatch(PAGE,   /array_filter\s*\([^)]*areas/i);   // never filter areas by evidence
assert.doesNotMatch(EXPORT, /array_filter\s*\([^)]*areas/i);
```

Plus, in the hermetic suite (the real proof): for `$signals = []`, `$signals = <full bag>`, and a bag of unknown ids, assert `count($pack['areas']) === <expected>` and that **every** catalog key mapped to the framework is present in the output, and that no area's `state` is anything other than the three constants.

### 4e. Read-only posture (copy the forbidden list verbatim)

Against **all three** files (`lib/compliance.php`, `compliance_pack.php`, `compliance_export.php`):

```js
[/REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
 /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i, /TRUNCATE/i,
 /mp_job_insert\(/, /mp_job_dispatch_rt\(/, /script_run_on_agent\(/, /rt_dispatch/, /audit\(/]
```
plus `assert.doesNotMatch(PAGE, /\.innerHTML\s*=/)`.

**Decision D8: the pack writes NO audit row.** `audit(` is on the forbidden list, matching both precedents. Generating an evidence pack arguably deserves an audit row — that is a deliberate departure requiring its own guard exemption, not a silent copy. **Flag for founder confirmation.**

### 4f. Purity, switch, closed world, other pins

```js
assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(LIB.replace(/\/\*[\s\S]*?\*\//g, '')),
  'lib/compliance.php must stay pure so the hermetic suite proves it');
// NB: only /* */ comments are stripped — a `// calls cfg()` line comment WILL red the build.

assert.match(PAGE,   /cfg\('compliance', \[\]\)\['enabled'\] \?\? false/);
assert.match(EXPORT, /cfg\('compliance', \[\]\)\['enabled'\] \?\? false/);
assert.match(CONFIG, /'compliance'\s*=>\s*\[\s*\n\s*'enabled'\s*=>\s*false,\s*\n\s*\],/);

// closed world over the lib (comment-stripped): no curl_init, curl_exec,
// file_get_contents('http, fsockopen, exec, shell_exec, proc_open, popen, passthru, system
// fail-closed framework gate
assert.match(LIB, /\(\$fw\['sourced'\] \?\? false\) !== true/);
assert.doesNotMatch(compliance_frameworks_body, /'sourced'\s*=>\s*true.*'pci'/s);   // pci/cmmc stay false

// canonical rollup literals (the 'hourly' bug class)
assert.match(PAGE, /bucket = 'hour' AND metric_key = 'cpu'/);
assert.doesNotMatch(PAGE, /'hourly'/);

// export is fputcsv-only
const afterHeaders = EXPORT.slice(EXPORT.indexOf("text/csv"));
for (const f of [/\becho\b/, /\bprint\b/, /implode\(','/]) assert.doesNotMatch(afterHeaders, f);
assert.match(EXPORT, /Content-Disposition: attachment/);
assert.match(EXPORT, /Cache-Control: no-store/);

// contract rows exist verbatim
assert.match(DOC, /\| `compliance_pack\.php` \| session-page-admin \|/);
assert.match(DOC, /\| `compliance_export\.php` \| session-page-admin \|/);

// no asset churn
assert.doesNotMatch(PAGE, /MP_ASSET_VER/);
```

### 4g. Hermetic suite (`portal/tests/compliance_pack_test.php`) — the assertions that matter

CLI-only guard (`if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }`), requires **only** the real lib, `t(string $name, bool $cond): void` counter, `$NOW = 1750000000` pinned, banner `PHASE 6.3B COMPLIANCE PACK TESTS PASSED: all $PASS checks passed.`

1. `compliance_evidence_label()` `===` the exact string (em dash).
2. Referential integrity: every `signals[]` id exists in the registry; every area has exactly one of `signals[]` non-empty **or** `not_evidenced_reason` ≥ 40 chars; every `refs` entry has a non-empty `source`.
3. Empty signal bag → every mapped area present; states are only `no_data` or `not_evidenced`; **zero** areas are `evidenced`.
4. Full signal bag → the `disk_encryption`, `mfa`, `log_retention` (etc.) areas are **still** `not_evidenced` — a signal bag can never satisfy an area with no mapped signals.
5. Unsourced framework (`pci`, `cmmc`) → `areas === []`, all counts 0, `framework.sourced === false`.
6. Unknown framework string → treated as unsourced; never falls back to a default framework.
7. `compliance_state_label()` returns the not-evidenced label for any unknown state (fail closed).
8. No output field is a percentage or a ratio: assert `!isset($pack['counts']['pct'])` and that `counts` values sum to `total`.
9. Cross-client isolation regression: passing a signal bag whose per-signal device ids include a foreign agent yields no foreign id anywhere in the output.
10. Every state label is scanned in-test for the forbidden verdict words (belt and braces with the JS guard).

---

## 5. Tenancy-readiness and schema

- **No new tables. No new columns. No migration. No index.** Every signal listed in §1a already exists. This is decisive: adding a `compliance_findings` table would create a durable artefact whose staleness is itself a compliance risk, and would need a `tenant_id` seam on day one. The pack recomputes from live rows on every view — the same posture as 6.2's findings, which have no table either.
- **The pack is per-client from day one.** `id` is in the URL; the fold takes `$client`; every keyed input is dropped when its `agent_id` is not in this client's set. A later `tenant_id` is purely additive — a wider `WHERE` in the page's queries, no restructuring of the fold.
- **No fleet-wide / all-clients pack in 6.3.** That would be a new global singleton and a tenancy-readiness violation. Explicitly deferred.
- **The mapping catalog is code, not data.** No `compliance_frameworks` table, no admin editor. This mirrors `vuln_curated_catalog()`: an unsourced entry can never reach a user, and every change goes through PR review with a citation. Making the catalog editable at runtime would let an operator author a compliance claim with no review — do not do it.
- The one query with an index concern (`GROUP BY action` over `audit_log`, which has no index on `action`) is acceptable at the present fleet size and is explicitly **not** given an index in this slice. If it ever needs one, that is an additive migration with a uniquely-prefixed name (`idx_audit_action_created`), sorted after the parent, MySQL 8 compatible (no `CREATE INDEX IF NOT EXISTS`).

---

## 6. Slice boundary

### Ships in 6.3 slice 2

1. `portal/lib/compliance.php` — PURE: label, framework registry, signal registry, ~28-area control catalog, `mp_compliance_pack()`, state constants + `compliance_state_label()`.
2. `portal/public/compliance_pack.php` — admin, switched, read-only, print-friendly, per-client, framework picker + HIPAA/SOC 2 packs + fail-closed PCI/CMMC panels.
3. `portal/public/compliance_export.php` — admin, switched, CSV, every area emitted.
4. `'compliance' => ['enabled' => false]` in `config.sample.php`.
5. `portal/tests/compliance_pack_test.php` + `tests/repo/phase6_3b_compliance_packs.test.js` + a `ci.yml` step.
6. **Orphan fix:** wire `portal/tests/vuln_test.php` into `ci.yml` (one step, stated in the PR body).
7. Registration: contract doc rows, the `noc.php` per-client link, `analytics.js` map entry (subject to §3i note 3).
8. `docs/PHASE_6_3B_COMPLIANCE_PACKS.md`, closing out `docs/PHASE_6_3_AUDIT_TRAIL.md:25-27`.
9. **Ships OFF.** Founder acceptance to enable is a separate release decision.

### Explicitly deferred (name each in the doc's "What this is NOT")

- **CIS baseline checks / any new sensor.** They would touch `alert_default_thresholds()`, `westy_alert_rule_metric_keys()`, the capability registry, the agent, and the dense pin lattice (`ALL 461 ASSERTIONS PASSED` in four files; `caps.Length == 15`; `<Version>1.15.0</Version>` in five). **Keep 6.3 portal-only.** A portal-only slice touches zero agent pins.
- **PCI DSS and CMMC control mappings.** Fail-closed empty until sourced (D7).
- **Fleet-wide / multi-client pack.** Tenancy-readiness.
- **Any stored/point-in-time snapshot of a pack.** No table, no artefact, no "as-filed" copy.
- **Real PDF generation.** No library exists; browser print is the whole export story.
- **Auditing pack generation** (D8).
- **`audit_log` retention or redaction.** Four rate limiters read `audit_log` as a ledger (`lib/ai.php:241`, `api/assistant_chat.php:67`, `api/enroll.php:40`, `password_reset.php:86`); pruning it would silently reset AI budgets, the enrollment throttle and the password-reset cap. Untouchable here.
- **Parsing free-text `jobs.output` from security catalog scripts** into structured BitLocker/firewall/local-admin evidence. That is the natural 6.3 slice 3 and it is where disk encryption finally becomes evidenceable.
- **Customer-facing delivery.** This is an operator surface. Mission Control gains nothing; no customer login, no customer-visible artefact.
- **The `client_report.php` range-pill fix** (D9) — its own small PR.

---

## 7. Decisions made here, for the founder to confirm

| # | Decision | Why |
|---|---|---|
| D1 | Slice is named **6.3 slice 2**, files prefixed `compliance` / `6_3b` | "Phase 6.3" is already owned in code and a pinned test banner |
| D4 | **One shared control-area catalog** cross-referenced to frameworks, not four catalogs | Keeps it one reviewable sprint; frameworks filter, never fork the logic |
| D5 | Pack is **admin-only** (`session-page-admin`) | Embeds audit-derived evidence; producing a framework-labelled document has external consequences |
| D6 | **No top-level nav entry**; discovered from the `noc.php` per-client row | Off by default, per-client, avoids a new nav icon |
| **D7** | **HIPAA + SOC 2 ship mapped; PCI + CMMC ship fail-closed with no mapping** | I cannot verify PCI/CMMC identifiers from inside the repo; an unverified citation is exactly the failure the curated-catalog `verified` gate prevents. One-line flip after a sourcing pass |
| D8 | **No audit row** is written when a pack is generated | Matches both read-only precedents; the opposite is defensible and easy to add later |
| D9 | The **`client_report.php` range-pill 404** is a real live defect, filed but fixed in its own PR | It touches a guard-pinned line and is not this slice's scope |
| D10 | Authentication/account evidence renders in a **separate "portal-level, not client-scoped"** section | `audit_log` has no client seam and those rows carry `agent_id = NULL`; attributing them to a client would be false, dropping them would hide real evidence |
| D11 | **No percentages anywhere**, and `agent_patch_status.compliance_pct` is not surfaced | Kills the "% compliant" language class at the source |
| D12 | Switch-OFF returns **404 + the neutral panel**, identical to unknown-client | The off surface leaks nothing |

---

## 8. Verification before you claim it works

- **Execute both pages; do not lint them.** `php -l` cannot catch the two traps that have already shipped to production here: a zero-argument `cfg()` (`ArgumentCountError`, fatal, `??` cannot rescue it — that is why the check must be written `cfg('compliance', [])['enabled'] ?? false`), and `e()` receiving a NULL column (it is typed `string` — always `e((string)$x)`).
- Use `portal/tests/run_page.php` (CLI-only harness, fabricates `$_SERVER/$_GET/$_SESSION`) to run both endpoints for: switch off, switch on + no id, bad id, unknown client, valid client + `hipaa`/`soc2`/`pci`/`cmmc`, `range=30`/`90`/garbage, and a client with zero devices.
- Confirm `git diff --stat` shows **no** change to `portal/lib/render.php`'s `MP_ASSET_VER`, `app.css`, `app.js`, `portal/db/`, or any agent file.
- Never point the portal test DB at production.