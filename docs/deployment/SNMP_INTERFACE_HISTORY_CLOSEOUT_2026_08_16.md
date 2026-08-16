# SNMP interface-history release closeout — 2026-08-16

The capability release is commit `c6716ea5c4b8907b105325adb30681dfcaa0a7f1`; its accepted closeout
record and maintenance-command comment are deployed at current production commit
`04f5633af560602e91e826cbf2cf29fb13a2e301`.

## Accepted release

- Repository commit: `c6716ea5c4b8907b105325adb30681dfcaa0a7f1` (PR #350).
- Main CI: run `31949164424`, including MySQL 8.0.46 migration/runtime suites and the Windows agent harness.
- Protected migration audit: run `31949435071`.
- Protected migration plus default-off portal deploy: run `31949478810`.
- Protected post-deploy audit: run `31949528760` (`changed=0`, `deleted=0`).
- Migration: `2026-08-16_phase7_3_snmp_interface_history.sql`, 7,695 bytes, raw SHA-256
  `d05c35c4a7d474b832b81affad1a16f581f3a5ac15f491cebe7c6077d6c7a1da`, executable SHA-256
  `8dff1f3c230dd2b0ff338407242f788bb242b2d40629e68dab0654b5131fa359`.
- Verified logical backup: `milepost-dbbackup-20260816T131938Z-c6716ea5c4b8907b105325adb30681dfcaa0a7f1.sql`,
  50,304,000 bytes, SHA-256 `e519dbd0217789767bfb8fa6e094ea8e50da8e38a303837a95da14ba6215b516`.
- Both additive history tables were exact and empty after migration. No profile, collector, target, policy,
  schedule, or runtime gate was created or enabled by the migration/deploy.

## Signed Agent 1.21.0

Signing run `31949610304` built and independently verified the exact merged commit with Azure Trusted
Signing, production timestamps, receipts, and `CN=8 West Ventures, LLC`:

| Artifact | SHA-256 |
|---|---|
| `EightWestAgent.exe` | `cae5fb5b4fa28ac571ab9b1927bb86f29948d01bdae9cb73c556a4bcc5c4adb7` |
| Lite MSI | `94b9dff04464430a31b02990297a6ea4fcdf06a0ee8cef27a217243ff8504cca` |
| Full MSI | `6b66df4e1e6f7acce2b3a5a6a8b67ce5ad752169a3286491bbc20e1ffcc66851` |
| Evidence JSON | `e43d059a07c9e7fd4e9ff5c0dcc208cc1b067fca60e1707effe953a938a80ae1` |

The release is immutable at
`/srv/8west/apps/milepost/deploy-state/agent-releases/1.21.0-c6716ea5c4b8907b105325adb30681dfcaa0a7f1`.
Production remained `fleet_wide=false`; only agent 10 (`RPM-DC1`) was explicitly targeted. It upgraded,
reconnected as exact `1.21.0`, advertised the reviewed SNMP capabilities, and consumed its target. The
published installer pins, Authenticode publisher, and leaf thumbprint were verified before targeting.

## Bounded two-device canary

The owner controller audited and started exactly tenant 1, client 1, agent 10, with these saved SNMPv3
authPriv targets only:

- profile 2 / collector 3 / device 1 / `192.168.0.145`;
- profile 3 / collector 4 / device 2 / `192.168.0.51`.

The window started at `2026-08-16T13:33:23Z`. Interface collection was enabled separately under the same
fixed operation lock; discovery, v2c, LLDP, and network-alert gates stayed off. The 1.21.0 agent produced
four completed interface runs (IDs 5–8), each containing exactly 18 interfaces with a distinct server-side
report hash:

| Device | First complete sample | Second complete sample | Accepted transition |
|---|---|---|---|
| 1 (`ServerClosetAP`) | `13:35:45Z`, run 5 | `13:50:47Z`, run 7 | 18/18 traffic current; 18/18 reliability current |
| 2 (`ShopAP`) | `13:36:45Z`, run 6 | `13:51:48Z`, run 8 | 18/18 traffic current; 18/18 reliability current |

The first report per device appended 18 honest baseline rows: traffic was unavailable because the prior
latest-state observation was outside the bounded delta interval, while all four reliability counters were
present and marked learning. The second report appended another 18 rows and produced current rates for all
six fixed per-interface series. Total immutable sample rows: 72 across exactly four runs. Representative
live evidence included nonzero traffic on `eth0` and `wifi0`, zero-rate healthy counters where appropriate,
and positive error rates on the AP radio interface without any guessed Counter32 wrap.

The exact-series helper returned one current raw point for every one of the six metrics on the reviewed
interfaces and refused a cross-client read. During the window both devices remained reachable, and the
canary created zero discovery runs, zero LLDP runs, and zero availability incidents.

## Delivery evidence carried forward and closed

The Exchange admin message trace now shows the earlier real network-alert subjects from
`milepost@8westit.com`: one CRITICAL message at 04:30 and one RESOLVED message at 04:52, both delivered to
the direct operator recipient. The `alerts@8westit.com` copies show normal distribution expansion. This
closes the former “Graph accepted but provider trace pending” evidence gap without sending another alert.

## Rollup, presentation, and shutdown

The first complete UTC hour closed at 14:00Z. An explicit `--apply` at `14:00:06Z` materialized bucket
`2026-08-16 13:00:00` without closing stale work or pruning any row. The result was exactly 216 hourly
series rows: two devices × 18 interfaces × six fixed metrics, each representing the one honest numeric
sample from the second complete report. For device 1 / interface 2 and device 2 / interface 4, the public
seven-day series helper selected `source=rollup`, `bucket_kind=hour`, and returned one point for every one
of the six metrics. An attempted cross-client series read was refused. The following dry run reported zero
aged raw, hourly, daily, run, interface, or LLDP candidates for both tenants.

Durable rollup/retention maintenance is installed separately from deploy in the root-owned canonical cron
file. It runs the exact `--apply` command as `www-data` at minutes 7, 22, 37, and 52, uses a nonblocking
dedicated lock in the external application-log directory, and appends only to
`/srv/8west/logs/applications/snmp-health-rollup.log`. This schedule does not enable polling, change a
profile/collector, or create a pilot window; it advances only already-accepted retained evidence. The
pre-change cron file is preserved as root-owned
`/etc/cron.d/milepost.bak-20260816T140231Z-snmp-interface-history`. The accepted pre-change SHA-256 was
`d5ab93c7de503cb634fec9f16200e0447d7e5442c2a8aaf6d66d4617c36cccde`; the installed root-owned mode-0644
file is exactly 2,367 bytes with SHA-256
`03b2f77ef62e6a6f23569b557e704d4dc7a49d5133c18f07123559533ecc1f85`. The installed line plus first
scheduled execution are verified in the production evidence below. Cron executed it as `www-data` at
`14:07:01Z`; the log was created outside the application tree, the already-materialized interface hour was
not duplicated, no stale run was closed, and no row was pruned. It advanced one older retained health hour
(`2026-08-14 20:00:00`) as intended by the bounded catch-up contract.

The backend series and presentation contracts are therefore accepted. Final browser rendering remains a
separate signed-in visual acceptance and must use an authenticated 8 West ID session; no credential or
login step is automated or recorded here.

The interface gate was disabled before the owner controller stopped the window. Stop cancelled no work,
disabled both exact profiles and collectors, cleared both leases, removed the window and marker, and
disarmed the timer. A final owner audit returned `ok:true`; all SNMP gates were false, all three unfinished
run-family counts were zero, and the production config returned byte-for-byte to SHA-256
`5865c2550f839d0b761842045d5b5d50b340eb33b1289440253d14525a77ed15`. The 72 accepted history rows remain
read-only evidence. This is one named-client hardware result and does not authorize fleet-wide rollout.

A post-schedule audit again found every `network_snmp` gate false, zero enabled or leased SNMP profiles,
zero enabled collectors, and zero unfinished health, interface, or LLDP runs. The product-wide alert engine
remained in its ordinary state, but the independent SNMP alert gate stayed false.

## Closeout record release

PR #351 merged the evidence record and schedule-honesty comment as
`04f5633af560602e91e826cbf2cf29fb13a2e301`; main CI `31952006859` passed every required Linux, MySQL 8,
Windows-agent, browser, and Authenticode-readiness job. Read-only protected audit `31952176291` proved the
live `c6716ea5…` baseline before release. The first deploy attempt, `31952221040`, refused before mutation:
the cron-install procedure had mistakenly opened the directory/token pilot-operation lock path as a file,
leaving a root-owned mode-0644 zero-byte regular file. It was verified at the exact external deploy-state
path with the standard empty-file SHA-256, no pilot window/marker, and no active work, then moved intact to
`/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock.erroneous-file-20260816T141807Z`.
The real lock path was proved absent before retry.

Protected deploy `31952321123` then advanced production to `04f5633…`, changed one deployable comment,
deleted nothing, and preserved rollback material at
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260816T141851Z-04f5633af560602e91e826cbf2cf29fb13a2e301.AiZbNV`.
Post-deploy audit `31952366312` reported `changed=0`, `deleted=0` and an exact live baseline. The external
cron definition and its SHA-256 were unchanged across the portal deploy; the deployed maintenance command
linted clean and the public HTTPS route returned the expected login redirect. A second automatic execution
at `14:22:01Z`, after the deploy and post-audit, advanced the next older health hour, again found no
interface bucket to duplicate, closed no stale work, and pruned nothing.
