# Native device operations release

This is the implementation and acceptance record for the 2026-09-24 follow-on to PR #529.
The owner authorized implementation, review, integrated release, and the Ventures pilot. It does
not authorize other customers or Central to dispatch native work. PR #532 is merged and deployed at
`951983db7d392d3f54dc587b6553aa9da2adfd56`. Linux 0.2.0-1 and Mac 0.5.0 are published for both
architectures. Software release is verified; the first owner installations, installed operations and
recovery, fresh authenticated portal checks, and Android provider/device acceptance remain pending.

## Scope and ownership

- Native operations are restricted to tenant 1/client 2, 8 West Ventures, LLC. Linux agent 17 and
  Mac agent 9 retain their identity. Archived Mac agent 8 remains archived. Windows agent 4 and
  Central's read-only device/protection contracts are unchanged. Central test client 11 stays empty.
- `linux_operation` and `macos_operation` are appended job types. Commands run under a separate
  unprivileged identity, with durable claims, bounded output, timeouts and retryable result delivery.
  Windows PowerShell/WinGet paths cannot be selected through the native contract.
- Native requests bind tenant, customer, device, requesting user and exact payload. Claim-time
  authorization repeats the role/capability/scope checks. A late result after an ownership change
  is refused. Devices with native management history must be retired and enrolled with a new
  identity to move customers; ordinary metadata edits remain available.
- Native telemetry uses receipt time, explicit unknowns, a customer-bound latest snapshot and a
  history boundary. Linux/Mac management exposes diagnostics, service/process/log inspection,
  package scans, approved operations, trends and sustained-pressure alerts.
- Westy receives the operator's description and optional, explicitly selected numeric/boolean
  health readings with an exact server-held preview. Stored diagnostic/log/process output is
  never forwarded automatically; an operator may paste a reviewed excerpt. It can request a
  check and propose a script. Every dispatch uses the normal human review form. Existing AI
  approval/rate controls remain.
- Android uses Google Android Device Policy and AMAPI. The release adds enterprise signup,
  enrollment QR/token delivery, immutable policy revisions, managed apps, supported device actions,
  reconciliation and security alerts. No custom Android daemon or screen-control claim is made.

## Protected schema and publication order

1. Merge the reviewed integrated PR and require green main CI at the exact release SHA.
2. Sync and hash-verify the protected migration/deploy tooling from that SHA. Run the protected
   workflow in migrate-only mode for `android_device_operations`, preserving the accepted portal SHA.
3. Run the protected workflow for the integrated portal release with
   `migration=native_agent_operations`. Its first-release guard refuses to ship the native job
   readers without this prerequisite. Both migrations retain verified database backup material;
   partial/unreceipted DDL fails closed for manual recovery.
4. Build source-commit-bound Linux 0.2.0-1 and Mac 0.5.0 bundles in isolated Coastline resources.
   Validate both architectures, publish through the platform release tools, and retain prior
   artifact/config copies. Native binaries and production secrets are never committed.
5. Create the Ed25519 authority once in protected storage outside the portal, readable only by
   the signing process; do not print its contents. `tools/native-release/prepare-config.php`
   stages the four verified artifact pins and exact Ventures scope. Check the base configuration
   hash under the existing production-operation lock before the atomic config replacement.
   Preserve the prior config for rollback. An existing different key is refused, not rotated.
6. Configure the exact Android signup binding for Ventures; no enterprise is invented or bound
   before Google's verified callback. Verify origin callback access-log redaction and the
   upstream Cloudflare logging policy before real signup acceptance. Never retain callback
   enterprise tokens, enrollment tokens, QR payloads, service-account keys, or bearer values.

Native migration: `2026-09-24_native_agent_operations.sql`, 2,642 normalized LF bytes,
full SHA-256 `42e3bbce570f5aa33d719f253330b4421f294d83d07bbd65d871c34780f84c96`,
executable SHA-256 `fc493a600bdd0e35fcb993231436af2e2faf716246738c3bc3a553e5ee54323c`.

Android operations migration: `2026-09-24_android_device_operations.sql`, 12,929 LF bytes,
full SHA-256 `8ef56836d07ab888666579677695845d1023ad86a347d395881bd18586080cb4`,
executable SHA-256 `62c70457bedc81cad86a500d5f04efbddcfef66f2d0be1d0f4581c0a37b7eafc`.

## Acceptance boundaries

Coastline's current Linux 0.1.0 service cannot upgrade itself. Its first 0.2.0 installation requires
the owner's legitimate root installation flow. The SSH account has no passwordless sudo; Docker,
host mounts, alternate credentials or another service must not be used to bypass that boundary.
A read-only execution of the built collector on the real host is useful evidence, but does not
prove the installed root helper, systemd lifecycle, job delivery or package rollback.

Mac requires the owner's one local final installation. The consolidated installer preserves the
existing 0.2.4 config/state and active agent 9, installs the isolated runner and independent update
watchdog, and retains recovery material. Cross-builds and synthetic watchdog tests do not prove
launchd, Apple authorization or physical-device behavior. Developer ID signing/notarization needs
the owner's Apple credentials; see `docs/MACOS_AGENT_OPERATIONS.md` for exact prerequisites.

Android provider/device acceptance waits for Google's quota approval and real device enrollment.
The user-reported Samsung/Android version is not verified. Follow `docs/ANDROID_ACCEPTANCE.md`;
fixture and MySQL tests do not prove Google enrollment, policy enforcement, app installation or wipe.

The Coastline backup completed successfully during preparation. Its SharePoint repository migration
finished copying at 10:26 UTC, then stopped when destination verification could not open the repository
configuration. Migration completion is not accepted; preserve the source repository and recovery
material and do not interfere with Uptime Kuma. All task test containers are labeled
`milepost.task=d2b1` and must be stopped/removed after use, preserving unrelated host workloads.

## Closeout

Origin callback logging was narrowed under the authorized release scope at 10:20 UTC. The active
HTTP and HTTPS Milepost Apache vhosts now record only host, time, method, path, protocol, status
and response size; query strings, Referer and User-Agent are excluded. Existing security-gateway
proxy routing was preserved. `apachectl configtest` and the graceful reload succeeded. A synthetic
public callback probe produced a path-only HTTP 404 record and zero marker occurrences in the
last 1 MiB of each current Apache log. No real enterprise token was used. Protected backups are
`/root/milepost-native-ops-logs-20260924T101837Z` and
`/root/milepost-native-ops-active-logs-20260924T102011Z`. The second includes the original active
SSL vhost, which is a regular enabled file rather than a symlink. Upstream Cloudflare logging
still needs provider-side verification before a real callback is accepted.

### Production release evidence

All times below are UTC on September 24, 2026. [PR #532](https://github.com/Seckcey/8westit_webapp/pull/532)
merged at 11:30:02. The reviewed head `b00f3f48882f6c68e983bb20572672c8261d385c` and merged SHA
`951983db7d392d3f54dc587b6553aa9da2adfd56` have identical Git trees. Production is
`ssh milepost-ec2`, host `ip-172-31-31-195`, application `/srv/8west/apps/milepost/current`.
The receiver's canonical `/srv/8west/apps/milepost/deploy-state/current.sha` was read back as the
merged SHA at 11:45 and again during closeout. The preceding revision was
`a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7`.

| Gate | Successful workflow |
| --- | --- |
| Reviewed PR CI | [35992481089](https://github.com/Seckcey/8westit_webapp/actions/runs/35992481089) |
| Exact merged-main CI | [35993371382](https://github.com/Seckcey/8westit_webapp/actions/runs/35993371382) |
| Protected pre-audit | [35994474608](https://github.com/Seckcey/8westit_webapp/actions/runs/35994474608) |
| Android operations migration-only | [35994574643](https://github.com/Seckcey/8westit_webapp/actions/runs/35994574643) |
| Native operations migration and portal deployment | [35994689064](https://github.com/Seckcey/8westit_webapp/actions/runs/35994689064) |
| Protected post-audit | [35994849306](https://github.com/Seckcey/8westit_webapp/actions/runs/35994849306) |

Deployment completed at 11:44:14 with 39 changed portal files and zero deletions. The Android
migration-only run preserved the preceding portal marker. Both migrations subsequently reported exact
S2, `schema_ok=true`, prerequisites present, no drift, and no mismatches. No operation rows were created
for acceptance. Apache configuration validation and graceful reload passed. Unauthenticated
`GET /api/native_update.php` returns HTTP 401 with the expected Unauthorized JSON.

The platform artifacts were published at 11:44:35; the scoped native release configuration was
published at 11:44:36. All binaries were built from the merged source SHA. The following full file
hashes, sizes and Ed25519 signatures were independently verified using the actual `www-data` PHP
identity and protected production configuration at 11:45 and 11:51:55.

| Artifact | Architecture | Bytes | SHA-256 |
| --- | --- | ---: | --- |
| Linux 0.2.0-1 | amd64 | 2841100 | `490d366dcd2a0c14a88969150f9d9fe1b8e7be818bed9438a027061eae7e3b73` |
| Linux 0.2.0-1 | arm64 | 2566902 | `44111b5990612a6f2f7d77ea67a214cac44a723fe7f6459a36bad716964865aa` |
| Mac 0.5.0 | amd64 | 7232688 | `68f525624a92fd3096f028d9e2a725e4ea98bbd40b62b87c4a5b35c69d8bff6e` |
| Mac 0.5.0 | arm64 | 6694386 | `4fe802b77e7200c91b4779531dd47019e7b0ca152dfb85b14e52eaadd94d59c8` |

Linux and Mac delivery are enabled. Native operations scope reads back exactly
`[{"tenant_id":1,"client_id":2}]`. The signing key is outside the web application at
`/srv/8west/secrets/native/native-update-signing.key`, mode 0600, owned by the signing service;
its parent is root-owned mode 0750. The public-key fingerprint is
`4745e077f73e052cb5f471fa20a8bc7b60a751b31b32873b8687e4f915616c59`.
The final protected configuration SHA-256 is
`99417999e127494be5b19e6f6da02e4be7ee9d163ab3960c25b6259a4e7e740a`.
Neither secret material nor enrollment links are included in this record.

Read-back at 11:51:55 confirmed Windows agent 4 remains 1.24.0, active Linux 17 remains 0.1.0,
active Mac 9 remains 0.2.4, archived Mac 8 remains archived, and Central test client 11 has zero
agents. Every named pilot row remains tenant 1/client 2. Linux was heartbeating at 11:51:53;
Mac's most recent heartbeat was 11:43:52. No command, repair, package install, reboot or provider
device action was queued as a production test. Android has zero signup and enterprise bindings.

### Validation and its limits

- Linux agent/helper and Mac agent/watchdog passed Go race tests and vet. Both target architectures
  built successfully; package metadata, contents and versions were verified. All three Linux systemd
  units passed static verification. The native macOS CI lane passed on a macOS 15 runner.
- The complete Coastline repository suite passed as an unprivileged user: 1,565 tests, 1,542 passed,
  23 expected skips and zero failures. Native PHP tests passed 83 assertions, release/config tests 14,
  and Westy draft tests 147. Disposable MySQL checks exercised the actual protected appliers and
  runtime contracts: native 26, Android 10 and tenancy 144. Main CI additionally passed all selected
  Windows, signing/readiness, PHP, contract, migration and repository lanes.
- A redundant ShellCheck run in a 2 GiB task container exhausted that container's memory. The same
  source passed GitHub ShellCheck; the redundant local pass was removed without weakening the check
  or raising host memory pressure. An earlier permission-failure fixture was rerun under an
  unprivileged user so the test could exercise permissions correctly.
- Synthetic desktop and 390-pixel browser fixtures verified native health/history/trends,
  Linux command and Mac update disclosures, Android enrollment/policy/action controls and Westy's
  initially unchecked health sharing. No horizontal DOM overflow occurred. Desktop screenshots
  were inspected; the Android phone screenshot timed out, while its DOM fit and selection checks
  passed. Fixtures do not prove authenticated controllers, POST execution or provider acceptance.
- At 11:28:47, the new Linux collector ran read-only on the real Coastline host and its JSON passed
  the portal normalizer. It reported four CPUs, about 7.75 GiB RAM, load, swap, disk I/O, 31 mounts,
  64 bounded interfaces, 395 processes, zero failed services, reboot-required status and available
  AppArmor observations. First-sample CPU utilization remained unknown; container health explicitly
  remained unavailable. No configuration, service, enrollment or network submission was changed.
- The installed Coastline 0.1.0 service is still active with zero restarts. This collector exercise
  does not accept the 0.2.0 root helper, systemd lifecycle, job dispatch, package installation or
  rollback. Mac runner CI does not accept launchd, TCC, volume-owner consent or the physical Mac.
- Fresh navigation to the deployed management page redirected to Sign in; the previously visible
  Home page had an expired session. Authenticated post-release Linux/Mac/Android and Windows
  regression checks remain owner-login pending. No cached page is counted as release acceptance.

Task cleanup removed the isolated `/home/seckcey/milepost-native-operations-d2b1` test checkout,
build outputs and test image. No task containers remain. The pre-existing build base and unrelated
test/production resources were preserved. After cleanup, the installed agent remained active with
zero restarts, the backup unit remained inactive with `Result=success`, and Uptime Kuma's container
was healthy. The backup repository migration's failed destination verification remains unresolved.

### One local installation per computer

1. Sign in to [Milepost Add computer](https://support.8westit.com/deploy.php). Select **8 West Ventures,
   LLC**, use its existing setup link where available, and choose macOS or Linux. Copy the command
   only from this signed-in page; do not paste the ticket or command into chat or release records.
2. On **SCOTT's Mac mini**, run the macOS command once in Terminal and provide administrator
   authorization locally. The installer selects the architecture and verifies version/hash, retains
   the existing configuration and state, installs the isolated job account and independent update
   watchdog, and preserves recovery material. The expected result is existing **agent 9 at 0.5.0**,
   with continuing heartbeat and native telemetry; agent 8 must remain archived. Do not uninstall
   or erase state first. Apple signing/notarization and device privacy acceptance are separate.
3. On **Coastline**, run its Linux command once through a legitimate owner sudo/root session.
   The expected result is existing **agent 17 at 0.2.0**, package **0.2.0-1**, with the unprivileged
   network agent, isolated jobs identity, root helper and boot-enabled update supervisor. Preserve
   enrollment and local policy. The current SSH user's lack of passwordless sudo is not bypassed.
4. After each upgrade, verify the same device/customer identity, current heartbeat and telemetry,
   capability advertisement and local service status. Approve one bounded diagnostic and isolated
   command, confirm result delivery/retry, and exercise the documented recovery checklist during a
   controlled session. Do not infer service, package, reboot or rollback acceptance from a version.

See [Linux operations](../LINUX_AGENT_OPERATIONS.md), [Mac operations](../MACOS_AGENT_OPERATIONS.md)
and [Android acceptance](../ANDROID_ACCEPTANCE.md). The default local service-control allowlist is
empty. Linux's package allowlist is limited to `ca-certificates`, `curl`, `openssl` and `tzdata`;
reboots require explicit reviewed requests and a 60–300 second delay. Mac `softwareupdate` preserves
Apple's authentication/consent/restart requirements. Portal approval cannot expand root-owned policy.

### Remaining external acceptance

- Owner: fresh Milepost sign-in for read-only release UI checks; the first local Linux and Mac
  installations; physical operation, retry and recovery checks. No SSH access to the Mac exists.
- Apple distribution: Apple Developer Program team, a Developer ID Application certificate and
  its private key in the signing keychain, Xcode command-line tools, and a configured `notarytool`
  profile. Published 0.5.0 is not claimed to be Developer ID signed or notarized.
- Android: Google quota approval; the owner's exact Google administrator email and allowed domains
  for the Ventures signup binding; upstream Cloudflare callback-log verification; then real enterprise
  creation, device enrollment, policy/app enforcement and carefully approved device-action checks.
  The credential remains `/srv/8west/secrets/android/pilot-service-account.json`. No enterprise or
  admin identity was guessed, and no real enrollment token or QR code was generated for this release.

### Recovery material

All paths below are private on the production host. Retain them. Under
`/srv/8west/apps/milepost/deploy-state/backups/`:

- Portal receipt:
  `milepost-backup-20260924T114413Z-951983db7d392d3f54dc587b6553aa9da2adfd56.SxbrcB/deploy-receipt.json`.
- Android migration receipt:
  `milepost-migration-receipt-20260924T114251Z-951983db7d392d3f54dc587b6553aa9da2adfd56.json`.
  Its logical database backup is
  `milepost-dbbackup-20260924T114251Z-951983db7d392d3f54dc587b6553aa9da2adfd56.sql`, SHA-256
  `3127a6008c5cbfd7cdd27a473c4c6de746cdb5bc23da795038080801e19ed111`.
- Native migration receipt:
  `milepost-migration-receipt-20260924T114404Z-951983db7d392d3f54dc587b6553aa9da2adfd56.json`.
  Its logical database backup is
  `milepost-dbbackup-20260924T114404Z-951983db7d392d3f54dc587b6553aa9da2adfd56.sql`, SHA-256
  `f979e726f343c9d4b71649cf12a492642d7783600242a661a397a65a6d218f44`.
- Artifact/configuration backups:
  `linux-agent-20260924T114435Z-951983db7d392d3f54dc587b6553aa9da2adfd56` and
  `mac-agent-20260924T114435Z-951983db7d392d3f54dc587b6553aa9da2adfd56`.
- Final native configuration backup and receipt:
  `native-operations-config-20260924T114436Z-951983db7d392d3f54dc587b6553aa9da2adfd56`.

Protected tool copies are retained under
`/srv/8west/apps/milepost/deploy-state/tool-sync-backups/native-operations-20260924T114101Z-951983db7d392d3f54dc587b6553aa9da2adfd56`.
The verified source/publication packet is protected under
`/srv/8west/apps/milepost/deploy-state/native-operations-source-951983d`.
The shared production-operation lock and its owner-token protocol apply to any recovery. A portal-only
rollback does not reverse the additive schemas, artifact publication or scoped configuration; use the
matching receipts and backups. Do not blindly restore a whole database over later customer work or
rotate the update signing key. There was no rollback during this release.
