# Phase 7.3 — SNMP network discovery and monitoring foundation

**Status: implementation foundation only. No collector, endpoint, migration application, feature
activation, credential, SNMP packet, topology, metric, alert, deployment, or agent rollout is authorized
or performed by this slice.**

## Outcome

This slice establishes the security and ownership contracts needed before Milepost can safely poll a
customer network. It does not extend the current ICMP/ARP `/24` scanner yet.

The foundation provides:

- separate default-off gates for discovery, polling, and legacy SNMPv2c;
- direct tenant ownership on every new table;
- per-client encrypted credential records, inactive by default;
- bounded private-IPv4 scan profiles, disabled by default;
- explicit primary/standby collector assignments, disabled by default;
- durable scan-run evidence and network-device identity independent of an enrolled endpoint;
- a zero-support `snmp_collector` capability row that no agent advertises yet;
- pure tests for gates, CIDR budgets, credential envelopes, and device identity;
- a throwaway MySQL 8 execution proof for the empty/default-off schema, internal owner agreement,
  constraint enforcement, and single-active-primary rule.

## Hard decisions

1. **Network appliances are not agents.** `network_devices` is a separate resource family. Inventing an
   agent row for a switch would corrupt endpoint presence, jobs, alerts, reports, and lifecycle behavior.
2. **Existing Windows agents are the planned first collectors.** A profile will elect one primary and one
   or more standbys. Every capable endpoint will not independently poll the same switch.
3. **SNMPv3 is the default.** `authPriv` with SHA-256/AES-128 is the preferred profile. `authNoPriv` and
   SHA-1 are explicit compatibility choices. SNMPv2c requires its own deployment-level exception plus a
   profile choice. SNMPv1 is outside the closed vocabulary.
4. **Read-only means no SNMP SET.** The product will use GET/GETNEXT/GETBULK only. Device configuration,
   firmware changes, and write communities are outside Phase 7.3.
5. **Polling comes before traps.** Traps require customer-side inbound UDP, source-authentication and NAT
   decisions. The first implementation remains outbound-only through an enrolled collector.
6. **Credentials never cross clients.** Ciphertext is AES-256-GCM with associated data binding tenant,
   client, protocol, and key version. A copied blob fails authentication in another context.
7. **Discovery is bounded.** Initial profiles accept only RFC1918 IPv4 CIDRs, at most 16 entries and at
   most 4,096 total addresses. No public, loopback, link-local, multicast, IPv6, or unbounded range.
8. **Identity is strongest-first.** Engine ID → LLDP chassis ID → serial plus sysObjectID → base MAC →
   profile-bound provisional IP. The durable hash includes the client boundary.

## Schema boundary

The additive migration creates six empty table families:

| Table | Purpose |
|---|---|
| `network_credentials` | Non-secret metadata plus an encrypted secret envelope; inactive by default. |
| `network_scan_profiles` | Client/site CIDR scope, protocol policy and intervals; disabled by default. |
| `network_collectors` | Explicit profile-to-agent primary/standby candidates; disabled by default. |
| `network_scan_runs` | Honest queued/running/completed/partial/failed/cancelled evidence. |
| `network_devices` | Durable device identity and latest bounded system inventory. |
| `network_device_addresses` | Address history without making IP the permanent resource identity. |

Interfaces, LLDP neighbors, inventory snapshots, metric latest/history/rollups, network alert targets,
credential rotation receipts, and collector leases belong to later reviewed migrations.

## Next slice: collector contract

The next slice may add a signed Windows collector only after it defines and tests:

- server-issued assignments derived from the authenticated agent, never a request tenant/client ID;
- capability, tenant, client, site and profile agreement before any credential is released;
- a short-lived, one-profile credential envelope and no credential persistence in agent state/logs;
- one active lease per profile, standby takeover and overlap protection;
- bounded concurrency, timeout, retry/backoff, cancellation and report-size ceilings;
- GET/GETNEXT/GETBULK only and a closed initial OID allowlist;
- accept-but-ignore behavior while the discovery gate is off;
- a sanitized report endpoint registered in the control-plane contract;
- two-tenant tests with overlapping CIDRs and forged foreign identifiers.

## Release gates

The migration artifact is not permission to apply it. Before any production application or activation:

1. retain the passing throwaway MySQL 8 proof, then build the protected checksum-pinned migration
   applier/verifier;
2. run the full tenancy guards and executed two-tenant database suite;
3. audit and apply through the protected workflow with a verified backup and exact target SHA;
4. verify all six tables are empty and every enable flag is zero;
5. ship and sign the collector agent separately;
6. pilot with an approved client/site and representative SNMPv3 equipment;
7. keep discovery, polling, and v2c off until their separate owner approvals.
