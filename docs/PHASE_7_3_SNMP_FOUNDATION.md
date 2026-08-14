# Phase 7.3 — SNMP network discovery and monitoring foundation

**Production status:** the protected discovery foundation, safe 1.17.1 diagnostic collector, per-client
Network Integrations & Secrets page, and plain-language saved-device presentation are deployed. RPM has
two saved and responding access points. The earlier UDM Pro compatibility test remains a bounded
`failed/timeout` result. Discovery, recurring polling, and SNMPv1/v2c are all off.

**Current release slice:** this change set adds default-off recurring device-health monitoring: an
independent polling lease/report operation, a protected five-table health/history migration, bounded
retention and hour/day rollups, monitoring status on the client page, and agent 1.18.0 source. It does
not apply the migration, schedule maintenance, sign or publish 1.18.0, assign it to a client, or enable
any runtime gate.

## Outcome

This slice implements the first default-off, outbound-only SNMP discovery path. It is limited to
system identity and does not replace or extend the current ICMP/ARP `/24` scanner.

The foundation provides:

- separate default-off gates for discovery, polling, and legacy SNMPv2c;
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

`discovery_enabled` governs only subnet identity discovery. `polling_enabled` governs only exact saved-
device health checks. Neither implies the other, and `allow_v2c` remains a separate legacy exception.

## Hard decisions

1. **Network appliances are not agents.** `network_devices` is a separate resource family. Inventing an
   agent row for a switch would corrupt endpoint presence, jobs, alerts, reports, and lifecycle behavior.
2. **Existing Windows agents are the planned first collectors.** A profile will elect one primary and one
   or more standbys. Every capable endpoint will not independently poll the same switch.
3. **SNMPv3 is the default.** `authPriv` with SHA-256/AES-128 is the preferred profile. `authNoPriv` and
   SHA-1 are explicit compatibility choices. SNMPv2c requires its own deployment-level exception plus a
   profile choice. SNMPv1 is outside the closed vocabulary.
4. **Read-only means no SNMP SET.** This first slice uses GET only against seven fixed scalar OIDs.
   Device configuration, firmware changes, write communities, walks, and caller-selected OIDs are outside it.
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

The migration creates no rows and changes no enable flag. Interfaces, LLDP neighbors/topology, richer
inventory snapshots, network alert rules/targets, and trap ingestion remain later reviewed work.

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

`portal/cron/snmp_health_rollup.php` is an operator-run maintenance command, not an installed schedule.
Each invocation advances at most one complete UTC hour and one complete UTC day, never aggregates the
current partial bucket, closes only provably stale generations, and prunes in fixed batches after the
required rollup exists. It requires an explicit `--dry-run` or `--apply` argument and changes no SNMP gate.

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

## Still required before any monitoring rollout

- merge review and green CI for this default-off recurring-health slice;
- protected health-migration audit and application after a verified backup, followed by a default-off
  portal deploy and signed-in browser acceptance against the migrated schema;
- sign and publish agent 1.18.0, then approve and assign it client-by-client;
- approve one named client/site/profile/collector and exact saved-device canary, schedule the retention
  command, and observe real recurring cycles before any broader rollout;
- extend hardware acceptance across representative SNMPv3 vendors and failure modes; and
- separately review interfaces, LLDP/topology, network alerts, and traps. Discovery expansion, recurring
  polling, any v2c exception, and every broader rollout remain separate owner decisions.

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
