# Phase 7.3 — SNMP network discovery and monitoring foundation

**Production status:** the protected discovery, recurring-health, availability-alert, current-interface,
LLDP, and interface-history foundations are deployed at `c6716ea5c4b8907b105325adb30681dfcaa0a7f1`.
Agent 1.21.0 is signed, published with `fleet_wide=false`, and assigned only to RPM-DC1. The bounded
two-device history canary appended 72 immutable rows across four complete reports and proved honest
baseline-to-current traffic plus reliability rates for all 18 interfaces on each AP. Discovery, LLDP, and
availability alerts stayed quiet; every runtime gate and exact profile/collector/lease returned off. The
discovery, health, availability-alert, interface, LLDP, and v2c gates all returned off. The
earlier alert CRITICAL and RESOLVED subjects are now provider-traced as delivered from the dedicated
exact-mailbox Exchange Application RBAC app. Full evidence is in
[`deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md`](deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md),
[`deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md`](deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md) and
[`deployment/SNMP_ALERT_CANARY_2026_08_16.md`](deployment/SNMP_ALERT_CANARY_2026_08_16.md).

The exact-device availability-alert state-machine canary stayed quiet through two misses, opened on the
third miss, accepted a signed-in acknowledgement, and auto-resolved on the first-fresh-success recovery.
Its real CRITICAL and RESOLVED messages were then provider-traced as delivered without generating another
incident or notification.

**Current release boundary (deployed, default-off):** LLDP remains a separate exact-device `lldp_poll`
operation backed by a protected two-table schema, bounded IEEE LLDP-MIB collection, latest-neighbor
presentation, lifecycle/retention cleanup, and the exact agent 1.20.0 capability. The migration created no
activation row, `lldp_topology_enabled` defaults false and is false after canary closeout, and there is no
activation UI.

**Source-ready next slice (not deployed, migrated, or production-accepted):** typed exact-interface
network rules consume only the already persisted complete interface snapshot and immutable reliability
sample. The slice adds no collector operation, OID, agent build, polling cadence, job, automation, ticket,
or trap path. Its protected schema and the independent `network_snmp.rules_enabled` gate are both inert by
default; no policy exists until an administrator deliberately saves one for a current exact interface.

## Outcome

This slice implements the first default-off, outbound-only SNMP discovery path. It is limited to
system identity and does not replace or extend the current ICMP/ARP `/24` scanner.

The foundation provides:

- separate default-off gates for discovery, health polling, interface polling, LLDP topology,
  availability alerts, and legacy SNMPv2c;
- direct tenant ownership on every new table;
- per-client encrypted credential records, inactive by default;
- bounded private-IPv4 scan profiles, disabled by default;
- explicit primary/standby collector assignments, disabled by default;
- one server-issued, token-hashed, generation-fenced lease per profile, with deterministic primary/
  standby election and stale-agent exclusion;
- durable scan-run evidence and network-device identity independent of an enrolled endpoint;
- an agent 1.17.0 `snmp_collector` capability and heartbeat directive that remains off by omission;
- authenticated claim/renew/release and report endpoints with tenant ownership derived from the bearer;
- a short-lived bearer-bound credential envelope decrypted only into agent memory for one lease;
- a pinned SharpSnmpLib 12.5.7 collector using a seven-scalar GET allowlist, bounded concurrency,
  timeouts, one retry, cancellation, a 90-second cycle deadline, and a 512-device report ceiling;
- idempotent, generation-fenced ingestion of system identity into `network_devices` and addresses;
- fixed, non-sensitive failure categories (`timeout`, `auth_report_rejected`, `transport_error`, and
  `protocol_error`) for a zero-response diagnostic cycle, with no exception text or packet content;
- an admin-only, exact-client **Network Integrations & Secrets** page that can create, rotate, and disable
  SNMPv3 credentials; create and bind disabled profiles/collectors; and queue or cancel one exact private
  `/32` compatibility test without enabling discovery or recurring polling;
- non-secret per-credential connection state (`Never tested`, `Connected`, or one reviewed safe failure
  category) plus fixed-shape, append-only lifecycle/test receipts;
- a checksum-pinned protected migration catalog entry/applier that verifies the exact six-table schema,
  refuses drift, and resumes only an exact empty contiguous prefix with verified pre-DDL evidence;
- pure tests for gates, CIDR budgets, credential envelopes, device identity, lease tokens, election,
  OID scope, HKDF compatibility, tamper/expiry refusal, and agent limits;
- a throwaway MySQL 8 execution proof for the empty/default-off schema, internal owner agreement,
  constraint enforcement, single-active-primary rule, two-tenant overlapping-CIDR isolation, lease
  fencing, expiry takeover, release, and concurrent primary/standby claims.

The current recurring-health release slice additionally provides:

- a `health_poll` operation controlled only by the independent `polling_enabled` gate;
- assignments containing at most 128 exact saved device IDs and private primary addresses, never a
  CIDR to expand and never caller-selected OIDs;
- agent 1.18.0 source that reads only `sysUpTime.0`, with eight workers, a 1.5-second request timeout,
  one retry, and a 60-second all-or-nothing cycle deadline;
- one latest health row per device, generation-fenced poll-run and target evidence, raw reachability/
  uptime/response samples, and hourly/daily rollups;
- a three-miss threshold before a device is shown as not responding, with one or two missed checks
  shown as degraded rather than as an outage;
- bounded failure backoff, stale-run cleanup, incremental rollups, and batched retention; and
- executed two-tenant MySQL tests for assignment, ingest, replay, retirement races, gate isolation,
  rollups, retention, and migration drift refusal.

The current availability-alert release slice additionally provides:

- a separate exact-boolean `network_snmp.alerts_enabled` gate; the existing `alerts.enabled` gate and an
  exact-device policy must also be on before a new incident can open;
- a critical availability incident only when the persisted health state reaches the existing three-miss
  `unreachable` threshold, followed by automatic recovery only from a fresh successful health report;
- directly tenant-owned policy, incident, and notification-outbox rows that follow `network_devices`
  rather than inventing an endpoint `agents` owner;
- a separate per-device notification switch captured on incident open, defaulting off independently of
  the incident policy;
- acknowledgement on the existing Alerts and NOC pages, with no manual network-device resolve action;
- optional open/recovery email and webhook notifications drained by the existing `alerts_dispatch.php`
  cron under the same tenant lifecycle lock; and
- no new endpoint directive, agent operation, job, automation, service ticket, SNMP socket, or cron.

The current interface-snapshot release slice additionally provides:

- a separate exact-boolean `network_snmp.interfaces_enabled` gate with no activation control in the portal;
- a distinct `interface_poll` operation for one exact saved non-retired device, never a CIDR, scheduled no
  more frequently than every 15 minutes and claimed only after credential tests and health work;
- a full completed snapshot limited to 1–256 interfaces for that one assigned device;
- agent 1.19.0 source using the already pinned SharpSnmpLib 12.5.7 dependency to read exactly twelve fixed
  IF-MIB/IF-X-MIB column roots and `sysUpTime.0`, with no caller-selected OIDs and no 32-bit counter fallback;
- complete latest snapshots with one row per interface, retained missing-interface state, canonical decimal
  Counter64 evidence, IF-MIB `ifCounterDiscontinuityTime` evidence, and explicit `learning`, `current`,
  `reset`, or `unavailable` rate state;
- current inbound and outbound rates only when two valid monotonic samples, unchanged per-interface counter-
  discontinuity evidence, and device uptime make that calculation honest; a restart, reset, missing counter,
  missing discontinuity evidence, or invalid interval never becomes a fabricated rate;
- read-only per-device disclosure on the Network Integrations page, with no charts and no sum across
  interfaces; and
- isolation from device availability: an interface collection failure never increments a health miss,
  opens or resolves an incident, or emits a job, automation, service ticket, or new schedule.

The current LLDP release slice additionally provides:

- a separate exact-boolean `network_snmp.lldp_topology_enabled` gate with no activation control in the
  portal and an exact agent 1.20.0 `snmp_lldp_topology` capability floor;
- a distinct `lldp_poll` operation for one exact saved non-retired SNMPv3 device, scheduled no more
  frequently than hourly and claimed after interface work but before discovery;
- fixed, collector-owned IEEE LLDP-MIB scalar and table roots only, with GETBULK max-repetitions 16,
  64 pages per root, 256 neighbors, and a 60-second end-to-end poll/serialize/report fence;
- all-or-nothing completed snapshots, including a truthful zero-neighbor result when the required local
  identity and table-change scalars are present; a reboot, changed table, unsupported MIB, cancellation,
  deadline, malformed identifier, or incomplete walk persists only safe run evidence;
- directly tenant-owned latest-neighbor rows keyed from subtype-aware local/remote identity, with missing
  state and no guessed link history; and
- conservative presentation that resolves a saved-device edge only for an exact unique same-client local
  chassis match and resolves a local interface only by exact unique subtype-aware ID evidence. LLDP local
  port numbers are never treated as IF-MIB `ifIndex` values.

`discovery_enabled` governs only subnet identity discovery. `polling_enabled` governs only exact saved-
device health checks. `interfaces_enabled` governs only exact saved-device interface snapshots.
`lldp_topology_enabled` governs only exact saved-device LLDP snapshots. `alerts_enabled` governs only the
server-side availability incident path. None implies another, and `allow_v2c` remains a separate legacy
exception.

## Hard decisions

1. **Network appliances are not agents.** `network_devices` is a separate resource family. Inventing an
   agent row for a switch would corrupt endpoint presence, jobs, alerts, reports, and lifecycle behavior.
2. **Existing Windows agents are the planned first collectors.** A profile will elect one primary and one
   or more standbys. Every capable endpoint will not independently poll the same switch.
3. **SNMPv3 is the default.** `authPriv` with SHA-256/AES-128 is the preferred profile. `authNoPriv` and
   SHA-1 are explicit compatibility choices. SNMPv2c requires its own deployment-level exception plus a
   profile choice. SNMPv1 is outside the closed vocabulary.
4. **Read-only means no SNMP SET.** Discovery uses GET against seven fixed scalar OIDs; health uses one
   fixed scalar; interface snapshots use collector-owned, bounded GETBULK paging over fixed IF-MIB/IF-X-MIB
   columns; LLDP uses fixed IEEE LLDP-MIB scalars and bounded table roots only.
   Device configuration, firmware changes, write communities, and caller-selected OIDs remain outside it.
5. **Polling comes before traps.** Traps require customer-side inbound UDP, source-authentication and NAT
   decisions. The first implementation remains outbound-only through an enrolled collector.
6. **Credentials never cross clients.** Ciphertext is AES-256-GCM with associated data binding tenant,
   client, protocol, and key version. A copied blob fails authentication in another context.
7. **Discovery is bounded.** Initial profiles accept only RFC1918 IPv4 CIDRs, at most 16 entries and at
   most 4,096 total addresses. No public, loopback, link-local, multicast, IPv6, or unbounded range.
8. **Identity is strongest-first.** Engine ID → LLDP chassis ID → serial plus sysObjectID → base MAC →
   profile-bound provisional IP. The durable hash includes the client boundary.
9. **Assignment is derived, never requested.** The endpoint accepts only the authenticated agent id,
   derives tenant/client/site from locked rows, and wraps one credential to the agent bearer plus lease
   profile/generation/expiry. It never accepts ownership scope or a credential id from the request.
10. **Lease ownership is fenced.** Only one profile row can hold a lease; tokens are returned once and
    stored only as SHA-256, generation increases on every claim/takeover, a fresh primary outranks every
    standby, and an unexpired lease prevents overlap even if its owner becomes stale.

## Schema boundary

The additive migration creates six empty table families:

| Table | Purpose |
|---|---|
| `network_credentials` | Non-secret metadata plus an encrypted secret envelope; inactive by default. |
| `network_scan_profiles` | Client/site CIDR scope, protocol policy, intervals and the single fenced collector lease; disabled by default. |
| `network_collectors` | Explicit profile-to-agent primary/standby candidates; disabled by default. |
| `network_scan_runs` | Honest queued/running/completed/partial/failed/cancelled evidence. |
| `network_devices` | Durable device identity and latest bounded system inventory. |
| `network_device_addresses` | Address history without making IP the permanent resource identity. |

The recurring-health migration adds five empty, directly tenant-owned tables:

| Table | Purpose |
|---|---|
| `network_poll_runs` | Generation-fenced exact-device poll-run evidence. |
| `network_poll_run_targets` | The saved device and address assigned to each run, plus its safe result. |
| `network_device_poll_state` | Latest reachable/degraded/unreachable state and next due time. |
| `network_device_metric_samples` | Bounded raw reachability, uptime, and response-time samples. |
| `network_device_metric_rollups` | Hourly and daily aggregates used before raw history is pruned. |

The availability-alert migration adds three empty, directly tenant-owned tables:

| Table | Purpose |
|---|---|
| `network_alert_policies` | Exact-device availability and notification switches; both default off. |
| `network_alerts` | One active critical availability incident per saved device, with poll-run lineage and acknowledgement/recovery evidence. |
| `network_alert_deliveries` | Idempotent open/recovery email and webhook outbox rows for the existing dispatcher. |

The interface-snapshot migration adds two empty, directly tenant-owned tables:

| Table | Purpose |
|---|---|
| `network_interface_runs` | One generation-fenced full-snapshot result per exact saved device assignment. |
| `network_interfaces` | Latest identity, link state, Counter64 and counter-discontinuity evidence, per-direction rate, and missing-state for each interface index. |

The LLDP-topology migration adds two empty, directly tenant-owned tables:

| Table | Purpose |
|---|---|
| `network_lldp_runs` | One generation-fenced exact-device LLDP attempt with local identity, stable-walk evidence, safe terminal state, and server report hash. |
| `network_lldp_neighbors` | Latest subtype-aware local/remote identity, resolved saved-device/interface references, and missing-state per device. |

The deployed interface-history migration added two more directly tenant-owned tables. They were empty at
protected apply and received rows only during the separately started bounded canary:

| Table | Purpose |
|---|---|
| `network_interface_metric_samples` | One immutable complete-report sample per exact device/run/interface, including traffic and reliability counter evidence plus honest transition state. |
| `network_interface_metric_rollups` | Exact per-interface hour/day aggregates for six fixed metrics; no cross-interface totals. |

The source-ready typed-rule migration adds four empty, directly tenant-owned tables. It has not yet been
applied in production:

| Table | Purpose |
|---|---|
| `network_rule_policies` | One exact device/interface/kind/direction policy with warning/critical severity, hysteresis, sustain/clear counts, and both policy switches default off. |
| `network_rule_states` | Latest consecutive-evidence state for one policy, reset to unknown whenever the immediately preceding interface attempt was not complete. |
| `network_rule_alerts` | At most one active open/acknowledged episode per policy, with frozen thresholds, values, exact run attribution, acknowledgement, and automatic terminal reason. |
| `network_rule_deliveries` | Idempotent open/recovery email or webhook rows drained by the existing alert dispatcher; no new cron or transport. |

Every migration creates no rows and changes no enable flag. The history and rule families remain unavailable
before their respective complete exact schemas are present. Richer inventory snapshots and trap ingestion
remain later reviewed work.

## Deployed discovery collector boundary

`portal/lib/snmp_collector_contract.php` defines claim, renew and release operations used by the
authenticated collector route. `portal/lib/snmp_polling.php` materializes one lease and ingests one
bounded report. Together they enforce:

- server-issued assignments derived from the authenticated agent, never a request tenant/client ID;
- capability, active-tenant, client, site, profile, enabled-assignment and active-credential agreement;
- a dedicated at-rest credential key and a short-lived bearer/lease-bound delivery envelope;
- one active lease per profile, standby takeover and overlap protection;
- deterministic election, bounded lease/freshness windows, token hashing and generation fencing;
- a default-off discovery refusal and release even after the gate is switched off;
- two-tenant tests with overlapping CIDRs, forged tokens, expiry takeover and concurrent claims;
- exact run/profile/generation/token agreement, private-CIDR report scope, and idempotent terminal retries.

The Windows collector advertises only in 1.17.0+, is started only by the heartbeat directive, and
releases its lease when the directive is omitted or the service stops. It sends GET requests only for
system identity and persists neither the credential envelope nor its decrypted material.

The 1.17.1 diagnostic release corrects the 1.17.0 zero-response ambiguity. A cycle that attempts at
least one host and identifies none is `failed`, not `completed`. Poll exceptions collapse locally into
exactly four fixed categories; exception messages are discarded. The portal accepts those categories
only with attempted > 0, reachable = 0, identified = 0, an empty device list, and no extra report fields.
This is diagnostic discovery evidence only; it does not enable recurring metric polling.

## Recurring device-health boundary in this release slice

`portal/lib/snmp_health_assignment.php` claims a separate `health_poll` operation only when recurring
polling is explicitly enabled. The server chooses exact saved devices that belong to the authenticated
collector's tenant, client, site, and profile. It sends device IDs and private primary addresses only;
the agent cannot expand a subnet or request another OID. Discovery and health renewals each obey their
own gate, while release remains possible after an emergency stop.

Agent 1.18.0 source performs one read-only SNMPv3 GET for `sysUpTime.0` per exact target and reports only
reachable/failed state, uptime ticks, response milliseconds, or one safe failure category. The server
rejects forged, changed, duplicate, public, cross-tenant, cross-profile, stale-generation, or oversized
targets. A late result cannot revive a retired device, and an identical terminal replay is idempotent.

The latest-state rule is intentionally conservative: one or two consecutive failures show **Missed 1
check** or **Missed 2 checks**; the third consecutive failure shows **Not responding**. A later successful
check immediately restores **Responding**. The page separately labels the latest monitoring check and the
last discovery scan so users do not mistake saved inventory for active monitoring.

`portal/cron/snmp_health_rollup.php` is the bounded maintenance command for health, interface, and LLDP
retention. Each invocation advances at most one complete UTC hour and one complete UTC day, never
aggregates the current partial bucket, closes only provably stale generations, and prunes in fixed batches
after the required rollup exists. It requires an explicit `--dry-run` or `--apply` argument and changes no
SNMP gate. The accepted production schedule and its external log are recorded in the interface-history
closeout; scheduling remains an explicit runtime operation rather than a migration side effect.

## Interface-snapshot boundary in this release slice

`portal/lib/snmp_interfaces.php` owns a separate `interface_poll` claim/report lifecycle. It reuses the
authenticated collector, encrypted credential envelope, exact profile/device ownership, lease generation,
and private-address boundary; it does not extend discovery scope. A claim is eligible only when interface
polling and the underlying health posture are explicitly enabled, discovery and v2c remain off, the tenant,
profile, collector, credential, capability, and device all agree, and the device is not retired. Credential
tests win first, then health checks, then interface work, then LLDP work, then discovery, so interface
snapshots cannot starve a higher-priority safety or availability check.

The deployed Agent 1.21.0 walks the fixed IF-MIB/IF-X-MIB columns needed for identity,
administrative/operational state, reported link speed, physical address, 64-bit inbound/outbound octets,
and the per-interface `ifCounterDiscontinuityTime`, plus `sysUpTime.0`. It extends that fixed
vocabulary—not caller-selected OIDs—with the Counter32 `ifInDiscards`, `ifInErrors`,
`ifOutDiscards`, and `ifOutErrors` columns and emits `milepost-snmp-interface-report-v2`. Counter64 values
cross the wire as canonical decimal strings; discontinuity and reliability counters cross as unsigned
JSON integers or null when the exact MIB column is unsupported. Each assignment names exactly one saved
non-retired device; its complete snapshot may contain 1–256 interfaces. Devices without high-capacity
counters are `unavailable`; there is no silent fallback to rollover-prone 32-bit counters.

The report is a full snapshot, not an append stream or a caller-selected metric query. A successful report
upserts one latest row per interface index and marks an interface missing only when it is absent from that
complete device snapshot. Failed, stale, changed, duplicate, cross-tenant, or incomplete evidence cannot
replace the last complete snapshot. A first valid sample with discontinuity evidence is `learning`; a later
monotonic sample with unchanged discontinuity evidence and a valid elapsed interval is `current`; a device
restart, counter regression, or changed per-interface discontinuity value is `reset`; and missing or invalid
counter, discontinuity, or time evidence is `unavailable`. Rates are stored and shown per direction and per interface only.
They are never summed because physical ports, VLANs, bonds, tunnels, and parent/child interfaces can carry
the same traffic.

This follows RFC 2863's counter-delta rule: a manager discards a delta when the interface's
`ifCounterDiscontinuityTime` changed between samples. `sysUpTime.0` still fences whole-device reboot, but it
is not a substitute for this per-interface reset evidence. Reliability rates additionally require all
four Counter32 values, unchanged discontinuity evidence, increasing uptime, and non-regressing counters.
Because a Counter32 regression is ambiguous, Milepost marks the rate unavailable and never guesses a wrap.

On the deployed history schema, only a complete fenced report appends samples in the same transaction
as the latest snapshot. Replays, failures, stale generations, partial reports, and rolled-back writes append
nothing. The existing CLI-only maintenance command advances bounded complete UTC hour/day rollups and
retains raw/hour/day evidence for 2/90/730 days. The UI lazily reads one exact tenant/client/device/interface
series and renders per-interface traffic plus error/discard charts for 6 hours, 24 hours, 7 days, 30 days,
or 90 days. It never aggregates physical ports, VLANs, bonds, tunnels, or parent/child interfaces.

The Network Integrations page makes one tenant/client-scoped snapshot read and nests the latest state below
the exact saved device. It calls collection on only for a device still named by the live, validated pilot
contract. It distinguishes an unapplied schema from no saved snapshot, a failed latest attempt
from the observation time of a completed snapshot, current from missing interfaces, and all four rate states. It provides no
polling or policy toggle, agent action, job, automation, or ticket action. Its optional history disclosure
is read-only and lazy; retired devices may show retained evidence only and never look actively collected.

The protected interface migrations and initial 1.19.0 runtime shipped with `interfaces_enabled=false`.
The bounded interface canary completed on that release and returned the interface gate off. Agent 1.20.0
has since superseded it only on the exact RPM collector while retaining the reviewed interface contract.
Agent 1.21.0 has since superseded 1.20.0 on that same exact collector. Its bounded canary proved the
immutable history, six lazy chart series, and learning-to-current reliability contract; the interface gate
was then returned false. This is one named-client acceptance result, not broader rollout authorization.

## LLDP neighbor/topology boundary in this release slice

`portal/lib/snmp_lldp_topology.php` owns a separate `lldp_poll` claim/report lifecycle. It reuses the
authenticated collector, encrypted SNMPv3 envelope, exact profile/device ownership, lease generation, and
private-address boundary without widening discovery. Eligibility additionally requires the exact
`network_snmp.lldp_topology_enabled=true` gate, complete two-table schema, a live signed pilot contract,
and an exact 1.20.0 agent advertising `snmp_lldp_topology`. The cadence is one hour after every terminal
attempt. Credential tests, health, and interface work remain higher priority; discovery remains lower.

Agent 1.20.0 reads `sysUpTime.0`, `lldpStatsRemTablesLastChangeTime.0`, required local chassis identity,
local-port identity/description, and the fixed standard remote chassis/port/system/capability columns.
GETBULK paging is lexicographically advancing and root-bounded, with max-repetitions 16, at most 64 pages
per root, at most 256 neighbors, and a shared 60-second cancellation/deadline fence through the final HTTP
response. Uptime and remote-table change evidence are read before and after the walk; a reboot or table
change rejects the entire snapshot. Unsupported LLDP-MIB support is a safe terminal result, never partial
topology. A completed zero-neighbor snapshot is valid only when required scalars and local identity exist.

The server computes the stable neighbor key and report hash; it atomically replaces the latest evidence,
marks prior unreported neighbors missing, and leaves the retained snapshot unchanged after failed,
cancelled, stale, replay-conflicting, cross-tenant, or incomplete reports. It never assumes
`lldpRemLocalPortNum == ifIndex`. A remote saved-device link exists only when the reported remote chassis
subtype/ID has one exact same-client match among latest completed local LLDP identities. A local interface
link exists only for one exact subtype-aware ID match using MAC, `ifName`, or `ifAlias` evidence. Ambiguous
or absent evidence stays **Unresolved**; no name/IP/MAC heuristic or cross-client edge is persisted.

The Network Integrations page shows read-only neighbors under the exact saved device, including local
port, remote system/port, resolved saved-device/interface links when proven, missing-state, latest completed
observation, and failed-attempt honesty. It adds no force-directed graph, activation control, job,
automation, ticket, SNMP SET, trap listener, new cron, or inferred topology.

## Availability-alert boundary in this release slice

`portal/lib/snmp_network_alerts.php` observes the already-persisted health transition inside the same
tenant-locked transaction. It does not poll a device or issue an agent instruction. A new incident opens
only at the third consecutive failed check when the global network-alert gate, the existing alert system
gate, and the exact-device policy are all enabled. A later successful check resolves an open or
acknowledged incident automatically. Turning either global gate off prevents new incidents and sends. If
the network-specific gate is off while the existing dispatcher remains on, its next pass terminalizes
pending network deliveries rather than sending them; the existing alert-system gate still stops the whole
endpoint-alert work. It still enters the active-tenant fanout long enough to terminalize pending network
deliveries, then returns from that tenant without a send.

Network incidents are presented alongside endpoint alerts without pretending that a network appliance is
an agent. Acknowledgement uses the existing CSRF-protected `alerts_action.php` endpoint and tenant-locked
writer. Network incidents have no manual resolve action: only fresh reachable evidence or device retirement
can resolve them. Optional open/recovery delivery reuses the existing `alerts_dispatch.php` schedule and
email/webhook senders. The alert path inserts no endpoint job, automation run, service ticket, or service
outbox row; adds no endpoint directive or agent operation; opens no SNMP socket; and installs no new cron.

## Typed exact-interface rule boundary (source-ready, not yet released)

`portal/lib/snmp_network_rules.php` evaluates four fixed rule kinds: administratively-up link down,
per-direction utilization, Counter32 error rate, and Counter32 discard rate. Numeric policies may choose
inbound, outbound, or the larger of the two directions; link-down policies are directionless. Each policy
stores a warning or critical severity, a trigger, a strictly lower clear threshold, and bounded 1–12 sample
sustain and clear counts. Link-down has no numeric threshold and requires `ifAdminStatus=up` plus a definite
`down` or `lowerLayerDown` operational result.

Evaluation runs after the complete interface rows, missing markers, and reliability samples are persisted,
but before the interface run is terminalized and before the transaction commits. The already authenticated,
tenant-locked, generation/token/profile/device report fence remains the only producer authorization seam.
An exact terminal replay exits before rule evaluation, and an outbox failure rolls the complete snapshot,
sample, policy state, incident edge, delivery, and run completion back together.

Only `current` Counter64 traffic evidence with a valid speed may drive utilization. Only `current` immutable
Counter32 reliability evidence may drive error or discard rates. Learning, reset, unavailable, missing,
unsupported, invalid, failed, cancelled, or non-consecutive attempts reset both streaks to unknown and
never open or clear an incident. Values inside the hysteresis band hold an already-active incident but break
both consecutive streaks. A new episode opens only when the exact policy is enabled, its sustain count is
met, `network_snmp.rules_enabled` is exactly true, and the existing `alerts.enabled` engine is exactly true.
Valid consecutive clear evidence auto-resolves an open or acknowledged episode even after either global
gate is turned off; in that case its recovery delivery is durably recorded as skipped.

The administrator-only Network Integrations page can save or update a policy only for an exact non-retired
device/interface belonging to the bound tenant and client, present in the latest completed interface
attempt. A newer failed attempt makes the older retained row ineligible until a fresh complete snapshot
arrives. There is no global activation control, bulk authoring, delete, device resurrection, manual incident
resolve, agent directive, or direct SNMP action. Alerts and NOC use the distinct `network_interface` resource
and `network_rule_ack` action, so overlapping numeric IDs cannot mutate endpoint or device incidents.

Open and recovery notifications reuse `alerts_dispatch.php`, existing tenant recipients, and the existing
email/webhook transports. The independent rule-off sweep runs before endpoint alert work and terminalizes
pending rule deliveries, so a later re-enable cannot release stale messages. Tenant suspension/closure and
one-way device retirement atomically skip pending deliveries, resolve active episodes, reset state, and
disable exact policies before shared lease or device authority is removed. Partial lifecycle schema or
metadata failure aborts those transitions rather than silently leaving live work behind.

The administrator-only Network Integrations page also exposes a one-way **Retire saved device** action for
a non-retired device. The CSRF-protected writer locks the exact tenant/client/device under the active-tenant
lifecycle lock, skips unsent deliveries, disables its availability and notification policy, resolves an
active incident with reason `retired`, cancels any running interface and LLDP work before marking the device
retired, clears only the matching profile lease authority, and retains inventory, poll, interface, and LLDP
history in one transaction. Retained interface rates become `unavailable` rather than looking current,
while the latest LLDP neighbor snapshot remains historical evidence. There is no unretire
or activation action, and retirement issues no SNMP request, agent directive, endpoint job, automation, or
service ticket.

## Client-owned secret management boundary

The additive client-secrets extension adds one fixed diagnostic-status column and two directly
tenant/client-owned tables: `network_credential_tests` for explicit one-target work and
`network_credential_receipts` for immutable, secret-free lifecycle evidence. The page never reads a
stored password back. Create and rotation require matching password entry, encrypt before persistence,
and record only metadata. A test can run while the global discovery gate is off, but it is constrained to
one exact private `/32`, one selected eligible collector, and the closed result vocabulary. Successful
tests update credential connection status but deliberately write no network inventory or scan-run rows.

Creating a credential makes only that encrypted credential available for an explicit test. Profiles and
collector assignments created or bound by this page remain disabled. The extension contains no action to
enable a profile, collector, discovery, recurring polling, SNMPv1, or SNMPv2c.

## Still required before any broader monitoring rollout

- merge the typed-rule source through green Linux, Windows, and MySQL CI; protected-audit and apply its exact
  four-table migration with a verified backup; deploy the portal with every gate off; and complete signed-in
  empty/default-off acceptance before any rule policy is enabled;
- run a separate named-client, exact-interface rule canary with notifications initially off, prove valid
  state/streak/incident/ack/automatic-clear behavior without changing device configuration or generating
  SNMP work, then separately approve any real delivery and return every rule switch and policy off;
- extend hardware acceptance across representative SNMPv3 vendors and failure modes; and
- separately review richer inventory and authenticated traps. Discovery expansion, health, interface or
  LLDP polling, any v2c exception, and every broader rollout remain separate owner decisions.

The LLDP merge/CI, protected audit and migration, default-off portal deploy, signed-in empty-schema
acceptance, agent 1.20.0 signing/publication/exact-agent assignment, bounded RPM LLDP canary, and exact-device
availability-alert state-machine canary are complete.
Both approved access points returned the safe `unsupported` result, no neighbor row was written, and the
owner controller returned the whole pilot to a verified off/quiet state. See the 2026-08-16 closeout linked
at the top of this document.

## Production prerequisite progress — 2026-08-13

- A dedicated 32-byte production credential master key is configured as protected base64 runtime state.
  It was never printed or committed; discovery, polling, and v2c remain false.
- Protected signing run `31676012468` signed and independently verified the 1.17.0 agent EXE plus both
  installer templates under `CN=8 West Ventures, LLC`. The signed workflow artifact is tied to source
  commit `4e1067680e6b205f8e89ea4d57a19c3cccb553b3`.
- The release is preserved outside the application and served-installer trees at
  `/srv/8west/apps/milepost/deploy-state/agent-releases/1.17.0-4e1067680e6b205f8e89ea4d57a19c3cccb553b3`.
  Post-upload SHA-256 verification recorded `0a84be8421f144a4d68ffaf5eff2d09483bbd8cf1bbcccb75af0f86a89e15d4d`
  for lite and `033530ad20761212a093228ce8fb88fa06445edc7c0d08a9937f3d2e5789eb4a` for full.
- PR #328 deployed the exact-version canary interlock, then the verified 1.17.0 templates/evidence replaced
  the served 1.16.1 release with `.bak-1.16.1` rollback copies. `fleet_wide=false`; the three offline RPM
  endpoints' older 1.16.0 targets cannot authorize 1.17.0. Only RPM-DC1 was set to 1.17.0, and it reconnected
  on that version with the target cleared and `snmp_collector` advertised. This is agent compatibility
  evidence, not SNMP activation or live-hardware acceptance.
- PR #330 merged at `1e29f460a1a186eb2b5ce3ff2ccdd2eb228b240b` after push CI `31735891008`.
  Protected audit `31736157163`, deploy `31736218924`, and post-audit `31736306375` installed the portal
  diagnostic contract without a migration. Signing run `31736381658` then produced and independently
  verified the 1.17.1 EXE and both MSIs. The release is preserved at
  `/srv/8west/apps/milepost/deploy-state/agent-releases/1.17.1-1e29f460a1a186eb2b5ce3ff2ccdd2eb228b240b`;
  lite SHA-256 is `f42c7cc35ca04abedb039d47121fe708c404906cfb9f447d09a22178fe56676a`, full is
  `39378936da382b612f8c3f29ea9c273a84ddcf07f701a042e7a5a7227d4c44b1`, and the timestamped signer leaf is
  `F711EA7BEC692CFDEC7700CA62F875455FC9AE15`. The immutable updater was re-pinned with
  `fleet_wide=false`; only RPM-DC1 received 1.17.1, reconnected on it, and cleared its target.
- The approved diagnostic window temporarily enabled only credential/profile/collector id 1 and discovery,
  with the profile still v3-only and scoped to `192.168.0.1/32`; polling and v2c stayed false. Run 2
  (`19:43:36Z`–`19:43:39Z`) stored `failed/timeout`, attempted 1, reachable 0, identified 0, untruncated.
  Discovery was disabled first, all three rows were disabled, cadence restored to 10,080 minutes, and the
  lease cleared. A later 1.17.1 heartbeat left the run count at exactly two and all device/address counts at
  zero. This proves safe failure reporting, not SNMPv3 hardware compatibility; the timeout could still be
  reachability, firewall, service, or credential-related without exposing which raw failure occurred.

## Historical discovery-foundation release gates

The migration artifact is not permission to apply it. Before any production application or activation:

1. retain the passing protected-applier and throwaway MySQL 8 proofs;
2. run the full tenancy guards and executed two-tenant database suite;
3. audit and apply through the protected workflow with a verified backup and exact target SHA;
4. verify all six tables are empty and every enable flag is zero;
5. ship and sign the collector agent separately;
6. pilot with an approved client/site and representative SNMPv3 equipment;
7. keep discovery, polling, and v2c off until their separate owner approvals.

Gates 1–4 completed on 2026-08-13. Push CI `31673601525` passed; protected plan-only audit
`31674531262` verified the pinned package and exact live baseline without a database connection; protected
deploy `31674682480` created and verified logical backup
`milepost-dbbackup-20260813T064036Z-6b239f440a9f81ad795c23b0cdec1a017e8e40bd.sql`
(41,619,297 bytes; SHA-256 `f3aa22eda722619d3dca761a38f0dc7cf83e64fc7be3271a572080db064d462f`),
applied the six-table migration, verified every table exact and empty, and deployed eight portal files with
zero deletions. Independent post-deploy checks confirmed `schema_ok=true`, zero rows in all six tables,
no `network_snmp` production config block or credential key at that historical migration point, all three
gates false, login HTTP 200, and unauthenticated POSTs to heartbeat/collector/report refused with HTTP 401.
Gates 1–5 and the bounded diagnostic-classification canary were complete at that point. Subsequent
signed-in acceptance proved two RPM access points respond to bounded SNMPv3 discovery; broader vendor and
device-family acceptance remains open. Discovery, recurring polling, and v2c remain disabled.
