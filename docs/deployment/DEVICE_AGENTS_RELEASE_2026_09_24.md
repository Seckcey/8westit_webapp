# Combined device-agent release — 2026-09-24 UTC

PR [#529](https://github.com/Seckcey/8westit_webapp/pull/529) is merged and deployed at
`a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`. Linux was enabled in this combined release, not in a separate
flag-only deployment. The release includes Central PR #528 and preserves its service contracts.

## Live identity and validation

- Host: `ssh milepost-ec2`, hostname `ip-172-31-31-195`; Apache active.
- Application: `/srv/8west/apps/milepost/current`.
- Canonical marker: `/srv/8west/apps/milepost/deploy-state/current.sha`, freshly read as the SHA above.
- Previous production: `a06988d38871442f3633d0d7cd90ff9d6c72f7d3`.
- PR CI [35963465568](https://github.com/Seckcey/8westit_webapp/actions/runs/35963465568) passed.
- Exact-main CI [35964248344](https://github.com/Seckcey/8westit_webapp/actions/runs/35964248344) passed.
- Protected pre-audit [35964917206](https://github.com/Seckcey/8westit_webapp/actions/runs/35964917206) passed.
- Protected migration/deploy [35965099075](https://github.com/Seckcey/8westit_webapp/actions/runs/35965099075) passed.
- Protected post-audit [35965694105](https://github.com/Seckcey/8westit_webapp/actions/runs/35965694105) passed.

The initial PR guard run reached its 10-minute timeout with no reported assertion failure. Its measured
migration and deployment scenarios consumed most of that budget. The guard timeout was raised to 15 minutes;
all checks remained enabled, and the corrected PR and exact-main runs passed. Native Go tests/builds,
Windows/signing readiness, PHP/MySQL ownership tests, migration negative cases and publication refusal
tests passed. Synthetic browser cases covered setup/configured/verified/failed states and Mac health at
desktop and phone widths. These checks are not physical-device acceptance.

## Published artifacts and effective configuration

Linux delivery was read back as `enabled=true`, package version `0.1.0-1`; Mac delivery remains
`enabled=true`, with agent 0.4.0 binaries. Every file below matches its configured SHA-256 pin.

| Platform | Architecture | Bytes | SHA-256 |
| --- | --- | ---: | --- |
| Linux Debian 0.1.0-1 | amd64 | 2419390 | `9e509fb46dbf411bd2a7c85a4b329781f6429dffc4a0c302ae3a3dbf3a46363c` |
| Linux Debian 0.1.0-1 | arm64 | 2154338 | `0dce05e275c450dbaa5cd9320ef6fa76405111ed73c3aaccbe039655d4e5f7b7` |
| Mac 0.4.0 | amd64 | 7032016 | `668aed7bda5977ff60737a287183cced85c0061ae2adf2cede7d878ae48669db` |
| Mac 0.4.0 | arm64 | 6508674 | `d5af241ef81ef4295f8c84a536ac2775dc6f48ca0928c1394f82634abe704ba2` |

The binaries were built from the final main SHA on Coastline, with source-bound manifests. Publication
validated the source, architecture, version, private staging and current configuration. Linux packages
were published before enabling delivery. Mac preparation then reread the resulting configuration to
preserve Linux's change. Windows artifacts and unrelated configuration were preserved.

## Android pilot

- Project: `west-milepost-android-pilot`, number `346884228174`.
- Service account: `milepost-android-pilot@west-milepost-android-pilot.iam.gserviceaccount.com`.
- Protected file: `/srv/8west/secrets/android/pilot-service-account.json`, owner `www-data:www-data`, mode `0600`.
- Connection name: `pilot`. Google OAuth accepted these credentials; no token was logged or committed.
- Intended customer: tenant 1, client 2, **8 West Ventures, LLC**, suite customer
  `d2cd5603-512e-46ab-b4c4-469563695b2e`.
- Enterprise not created; no trusted enterprise binding or mapping exists. Quota application is pending
  according to the owner. The reported pilot phone is Samsung Fold 8 Ultra / Android 17; this has not been
  physically verified.
- The migration verifier reports exact state `S2`, prerequisites true, no drift, zero mappings and zero devices.
- Signed-in Android navigation/page is visible and correctly reports **Setup required**. Provider inventory
  verification remains false. No enterprise creation, device enrollment, policy, wipe or remote session ran.

Next provider input is the nonsecret `enterprises/...` resource name from Google's enterprise-creation
flow, followed by quota/device acceptance. See [Google setup steps](../ANDROID_GOOGLE_SETUP.md). Only the
exact approved Ventures customer should receive this pilot binding; do not broaden customer access.

## Signed-in and device acceptance

- The existing Ventures setup link was resumed through the normal signed-in Add Computers page.
  Linux is selectable, its install command is offered, and the page explains Debian/Ubuntu systemd support
  and presence/inventory/health scope. The Mac option is also present.
- **Coastline native installation accepted on 2026-09-24 UTC.** The owner completed installation on
  the approved Ubuntu 24.04.4 amd64 host using local sudo authentication. Package `0.1.0-1` and agent
  `0.1.0` are installed. The `milepost-agent` service runs as the dedicated unprivileged user/group,
  is enabled at boot, and remained active with zero restarts during verification.
- Production contains exactly one matching Coastline endpoint, agent 17, in tenant 1 / client 2
  (8 West Ventures, LLC). Enrollment occurred at `07:46:52Z`. Heartbeat advanced from `07:47:53Z` to
  `07:48:53Z`; the later read at `07:48:57Z` was four seconds fresh. Stored capabilities are exactly
  `heartbeat_presence`, `inventory`, and `linux_host_health`.
- The authenticated inventory received at `07:46:53Z` contains system, CPU, disks, network, software
  and versioned Linux health sections: 12 mounts, 64 interfaces and 529 packages. The signed-in client
  dashboard shows **8WV-coastline**, Online, Linux, under the intended customer. Its device page renders
  the hardware, software count and Linux health observations correctly.
- The first health snapshot reports one failed unit, `8west-backup.service`, available updates and
  a pending reboot. Independent host reads confirm the backup failure predates installation
  (`03:20:24Z`) and the reboot-required flag exists. These are host findings, not an agent crash.
  The initial inventory reported 36 updates; counts describe that snapshot, not a continuously refreshed
  patch scan. Hardware/mount/network collection is explicitly partial, including the 64-interface cap;
  the UI does not present missing observations as healthy. No host repair, update or reboot was performed.
- Automatic approval review rejected an attempted server-to-Coastline signed enrollment-link transfer
  with only `blocked by policy`. No link was transferred by that action. The unused task launcher was
  removed; no alternate credential-transfer route was used. The owner's subsequent normal installation
  and the live enrollment/heartbeat/inventory evidence above close the native Linux installation gate.
- The installed Linux agent remains active, as requested. This acceptance covers observation-only L1;
  remote control, commands, patch installation and real-time performance are not implemented. The generic
  overview still contains Windows-oriented live-performance placeholders; Linux's populated inventory and
  host-health section is the accepted view. Platform-specific overview wording remains a later UI follow-up.
- Mac health includes uptime, load, estimated available memory and observed FileVault/SIP/firewall posture.
  Jamf is not required for this health slice. Native Mac installation/reporting and remote control are not
  established by cross-builds or synthetic inventory tests.
- The coordinated **Continue Central implementation** task independently verified the production SHA,
  signed protection responses for all three scoped devices, replay rejection (401), and wrong owner/account/
  binding-version rejection (403). With zero confirmed exact endpoint links, all three correctly stayed
  unavailable. Its desktop/mobile checks passed and its protected configuration hash was unchanged.
- No task-owned build or QA container remained running on Coastline after verification. Other workloads
  were preserved. Docker Desktop was not started.

## Backup and recovery evidence

All paths below are on `milepost-ec2` and remain private. The deploy receipt records 18 changed files,
zero deletions and application at `2026-09-24T06:34:38Z`.

- Application backup/receipt:
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260924T063438Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7.pC8bzJ/deploy-receipt.json`.
- Migration receipt:
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-migration-receipt-20260924T063430Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7.json`.
  Database backup basename: `milepost-dbbackup-20260924T063430Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7.sql`;
  SHA-256 `86670c8137842df1d1688b1674c3611a62b082841916133510af843c3da958ae`.
- Android profile backup/receipt:
  `/srv/8west/apps/milepost/deploy-state/backups/android-pilot-config-20260924T055757Z`.
- Linux publication backup/receipt:
  `/srv/8west/apps/milepost/deploy-state/backups/linux-agent-20260924T063542Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`.
- Mac publication backup/receipt:
  `/srv/8west/apps/milepost/deploy-state/backups/mac-agent-20260924T063543Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`.
- External migration-tool backup:
  `/srv/8west/apps/milepost/deploy-state/tool-sync-backups/device-agents-20260924T062630Z-a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`.

The additive Android tables/index were verified after deployment. A portal-only rollback does not undo
this migration or the separate artifact/config publications. Any recovery must review the receipts and
current writes under the shared operation lock before restoring the appropriate files; do not blindly
restore the database or an older whole configuration over newer changes. No rollback was performed.

This closeout is documentation only. The production source remains `a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`.
