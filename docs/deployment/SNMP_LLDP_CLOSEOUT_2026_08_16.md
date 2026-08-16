# SNMP LLDP default-off release and RPM canary closeout — 2026-08-16

## Outcome

The default-off LLDP snapshot/topology slice is released and its bounded RPM canary is closed.
Production runs portal commit `75861577fd0713cf229b166b07140ec06fbee67a`; the protected LLDP
migration is applied; agent 1.20.0 is signed, published, and installed only on RPM-DC1; and both
approved RPM access points produced the reviewed safe terminal result `unsupported`. No neighbor row
or inferred topology edge was written. The authenticated client page showed the same failed-attempt/no-
retained-neighbor state while the canary was active.

The closeout returned discovery, recurring polling, interface polling, LLDP topology, and SNMPv2c to
off. Both exact profiles and collectors are disabled, all leases are clear, and no health, interface,
LLDP, or credential-test run is active. Availability-alert policy activation was not part of this
canary and remains a separate acceptance gate.

## Protected release evidence

- PR #344 merged as `75861577fd0713cf229b166b07140ec06fbee67a`; main CI run `31933528559`
  passed.
- Portal-only protected audit `31933759031` passed against the prior accepted production commit.
- LLDP protected migration audit `31934124783` passed.
- Protected migration/deploy run `31934183533` applied the LLDP migration and deployed the portal.
- Verified logical backup:
  `milepost-dbbackup-20260816T073405Z-75861577fd0713cf229b166b07140ec06fbee67a.sql`,
  49,658,182 bytes, SHA-256
  `53687b4a451090eccefa0852aafc33d16990e0d8dc5246a137ae29563081cb48`.
- Migration receipt:
  `milepost-migration-receipt-20260816T073405Z-75861577fd0713cf229b166b07140ec06fbee67a.json`,
  SHA-256 `b8a074154074324ec7c8e441e7489ab98cd12f6a32415e2796f7e6aacd80ad9a`.
- The exact-schema applier reported `table_exists=true`, `schema_ok=true`, no partial create, no
  drift, and no mismatches. Both LLDP tables were empty immediately after migration and no profile,
  collector, target, schedule, or enabled row was created.
- Signed-in acceptance on the production Network Monitoring page showed both existing RPM devices,
  the new LLDP panels, and every ongoing network collection gate off before activation.

## Agent 1.20.0 evidence

Signing run `31934294140` built and independently verified version 1.20.0 from the exact released
commit. The signer was `8 West Ventures, LLC`, leaf thumbprint
`3432767DB2192379A3E0526500505C66F95ADD87`, with RFC 3161 timestamps.

| Artifact | SHA-256 |
|---|---|
| `EightWestAgent.exe` | `96f01b0d7d0b004e32ad1bf3b55ac623448bbcf5a0ab88d74eee91108c80c74b` |
| lite MSI | `dd6051992c52496f58f7f28a8e25ee558ed636391c86cf33b38683a474186c11` |
| full MSI | `79278d1652e06d085228bc19c8778ea3bd7acb75aaba520c500ce37405e6c27b` |
| immutable evidence | `3224283e7b72fe71b92525691e5df92ebf87cc2560231963005fd4ec8ca62d32` |

The immutable production copy is
`/srv/8west/apps/milepost/deploy-state/agent-releases/1.20.0-75861577fd0713cf229b166b07140ec06fbee67a`.
The served installer manifest remains `fleet_wide=false`; the prior 1.19.0 installer/config rollback
set remains preserved. Only agent 10, RPM-DC1, received the 1.20.0 target. It upgraded, reconnected,
cleared `target_version`, and advertised `snmp_collector`, `snmp_interface_polling`, and
`snmp_lldp_topology`. The exact temporary publication staging directory was verified and removed after
publication and canary closeout; the immutable release and rollback copies were not touched.

## Bounded production canary

The owner controller audited and started the existing exact two-device scope for tenant 1, client 1,
agent 10:

- profile 2 / collector 3 / device 1 / `192.168.0.145`;
- profile 3 / collector 4 / device 2 / `192.168.0.51`.

LLDP remained off during pilot preflight and start. It was then enabled separately under the shared
directory-based pilot operation lock with an exact config hash compare-and-swap, PHP lint, atomic
publish, and post-write gate verification. Discovery, interface polling, and v2c stayed off.

Health runs 603–606 completed reachable for the two targets during the bounded observation. LLDP
runs 1 and 2 each targeted one exact saved device, completed in at most one second, and persisted only
`failed/unsupported`, zero neighbors, null walk metrics/local identity, and no neighbor rows. This is
the intended safe outcome when the required IEEE LLDP-MIB scalar contract is unavailable; it neither
creates partial topology nor changes device availability.

The authenticated page showed both devices as responding. Each LLDP panel disclosed that the latest
check did not complete and that no retained LLDP neighbors were available. No guessed link, ifIndex
mapping, job, automation, service ticket, or network alert was produced.

## Shutdown evidence

LLDP was disabled first using the same exact lock/hash/atomic-publish procedure. The owner controller
then stopped the pilot successfully:

- `profiles_disabled=2`, `leases_cleared=2`, no run needed cancellation;
- polling off, active window removed, stop marker cleared, operation lock released;
- database stopped, schema exact, and auto-stop timer disarmed.

The final direct verification found:

- discovery, polling, interfaces, LLDP, and v2c all false;
- both exact profiles and collectors disabled, with null owner/token/timestamps;
- zero queued/running health runs, running interface runs, running LLDP runs, or queued/running
  credential tests;
- zero enabled network-alert policies;
- no active-window file, stop marker, or operation-lock object;
- two retained terminal `unsupported` LLDP run rows and zero neighbor rows;
- RPM-DC1 healthy on 1.20.0 with an empty target version; and
- the refreshed signed-in page back at `Off` ongoing monitoring with `Collection off` for LLDP.

## Remaining SNMP acceptance boundary

> Historical boundary note: this section records the state at the LLDP closeout. Later releases superseded
> the email-delivery, interface-history/error/discard, and typed network-rule gaps described below. Current
> status lives in [`../MILEPOST_PRODUCT_ROADMAP.md`](../MILEPOST_PRODUCT_ROADMAP.md), with rule evidence in
> [`SNMP_NETWORK_RULES_CLOSEOUT_2026_08_16.md`](SNMP_NETWORK_RULES_CLOSEOUT_2026_08_16.md).

This closes the 1.20.0 LLDP release/canary, not the whole future SNMP roadmap. The subsequent exact-device
availability-alert state-machine canary passed through open, signed-in acknowledgement, and recovery; see
[`SNMP_ALERT_CANARY_2026_08_16.md`](SNMP_ALERT_CANARY_2026_08_16.md). Actual outbound email acceptance is
still blocked on the configured Graph sender mailbox. Representative SNMPv3 vendor/failure-mode acceptance,
interface history/charts and error/discard rates, richer network rules and inventory, and authenticated trap
ingestion remain separate future slices. Any new activation remains client-by-client and default-off.
