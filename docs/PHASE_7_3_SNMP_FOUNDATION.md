# Phase 7.3 — SNMP network discovery and monitoring foundation

**Status: protected migration verifier, collector lease contract, and bounded agent polling slice implemented;
the protected migration and default-off portal runtime are deployed. The production credential master key
is configured. Signed agent 1.17.0 is published through the immutable installer path and the exact-version
canary interlock is deployed at `b4b0b33efd739edcc604ee792e7eb7e044172312`. RPM-DC1 (agent 10) is the
only 1.17.0 canary: it upgraded, reconnected, consumed its one-shot target, and advertises
`snmp_collector`. The protected RPM credential/profile/collector were provisioned and one approved
`192.168.0.1/32` discovery cycle attempted exactly one UDM Pro: zero hosts answered and zero devices were
identified. The pilot was immediately disabled; discovery, polling, v2c, the credential, profile, and
collector are all off with no lease. Agent 1.17.1 source is an unsigned diagnostic release candidate until
the separate signing and one-device rollout gates succeed.**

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
- a checksum-pinned protected migration catalog entry/applier that verifies the exact six-table schema,
  refuses drift, and resumes only an exact empty contiguous prefix with verified pre-DDL evidence;
- pure tests for gates, CIDR budgets, credential envelopes, device identity, lease tokens, election,
  OID scope, HKDF compatibility, tamper/expiry refusal, and agent limits;
- a throwaway MySQL 8 execution proof for the empty/default-off schema, internal owner agreement,
  constraint enforcement, single-active-primary rule, two-tenant overlapping-CIDR isolation, lease
  fencing, expiry takeover, release, and concurrent primary/standby claims.

`discovery_enabled` alone governs this system-identity cycle. `polling_enabled` remains reserved and
default-off for later metric polling after its own schema, retention, alerting, and approval review.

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

Interfaces, LLDP neighbors, inventory snapshots, metric latest/history/rollups, network alert targets,
credential rotation receipts, and trap ingestion belong to later reviewed migrations.

## Implemented collector and polling boundary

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

The 1.17.1 diagnostic candidate corrects the 1.17.0 zero-response ambiguity. A cycle that attempts at
least one host and identifies none is `failed`, not `completed`. Poll exceptions collapse locally into
exactly four fixed categories; exception messages are discarded. The portal accepts those categories
only with attempted > 0, reachable = 0, identified = 0, an empty device list, and no extra report fields.
This is diagnostic discovery evidence only; it does not enable recurring metric polling.

## Still required before any approved pilot or monitoring rollout

- sign and roll the 1.17.1 diagnostic candidate only to RPM-DC1, then repeat one approved `/32` cycle while
  polling and v2c remain off;
- pilot hardware acceptance across representative SNMPv3 vendors and failure modes;
- reviewed schemas and contracts for interfaces, topology, metric history/rollups, and network alerts;
- separate owner approvals for discovery, ongoing polling, any v2c exception, and broader rollout.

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

## Release gates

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
Gates 1–5 are now complete. Gate 6 produced a bounded zero-response result and remains open for diagnostic
hardware compatibility acceptance; Gate 7 remains open, with discovery, polling, and v2c disabled.
