# Linux helper startup and native trends correction

Historical release record. Subsequent owner repairs, successful commands and signed Linux 0.2.2 upgrade are recorded in [the capability correction](LINUX_COMMAND_CAPABILITY_FIX_2026_09_24.md). Pending acceptance statements below describe the earlier 0.2.1 release checkpoint.

Status: Linux 0.2.1 is published; the portal trend correction is deployed. Installed-helper repair,
command execution and the 0.2.0-to-0.2.1 canary upgrade remain owner-dependent and unaccepted.
Scope remains tenant 1/client 2, Linux agent 17 on Coastline. Preserve Windows, Mac, Android,
the installed identity, and local root policy. No privilege boundary may be bypassed for acceptance.

## Observed failures

The owner installed package 0.2.0-1 on September 24. Its unprivileged daemon ran and sent native
telemetry, but the root helper restarted every 15 seconds with `systemd helper runtime directory
ownership or mode is unsafe`. The unit used root:root and changed its runtime directory to
root:milepost-agent in `ExecStartPre`. Systemd reapplied the service identity before the next command,
so the helper's expected directory ownership was lost. Static unit validation did not exercise this
systemd command lifecycle. The portal correctly withheld the helper-dependent command capability.

An initial operator repair changed the helper's primary group. That made the socket available but
also caused its operation lock to have a non-root group. A harmless portal command acceptance job
6629 failed before execution and reported the misleading `another privileged operation is active`.
That initial repair is superseded by the checked owner-run repair below. Do not retain a helper
primary group other than root or relax root-owned journal validation.

The authenticated management page independently showed `Some management records are unavailable`.
Its trend query failed with MySQL error 1055 under `ONLY_FULL_GROUP_BY`. History and alert queries
succeeded. The corrected query groups by the exact selected ten-minute bucket expression; a live
read-only query returned four pilot samples and zero samples for the other tenant.

## Correction

- Keep the root helper's UID and primary GID at 0. Systemd creates root:root 0750; the helper opens
  the runtime directory with `O_DIRECTORY|O_NOFOLLOW`, checks ownership/mode, uses `fchown` for
  root:milepost-agent, and verifies the result before creating its 0660 socket. Peer UID checks stay.
- Remove per-command pre-start ownership edits. Use `Type=notify`, `NotifyAccess=main` and a
  15-second startup timeout. A readiness failure cannot clear the correlated update reload marker.
- Refresh optional helper capabilities on each heartbeat within two seconds, using independent
  snapshots. Read-only capabilities remain available during helper failure. Report an unsafe local
  operation lock separately from an active competing operation.
- Publish agent/helper 0.2.1 and package 0.2.1-1 with new source-bound artifact pins. Never replace
  an existing 0.2.0 artifact under the old signed identity.
- Correct the trend query and exercise its exact SQL under `ONLY_FULL_GROUP_BY` with a tenant-bound
  sample and a cross-tenant refusal. No database migration is required.

## Existing 0.2.0 recovery

The owner runs `tools/linux-release/repair-helper-0.2.0.sh` through a normal root/sudo session.
It accepts only installed package 0.2.0-1, validates the known override and protected recovery directory,
stops the two Milepost services, installs a fixed-literal wrapper that changes only the runtime
directory group before executing the helper as root:root, and corrects only the known operation-lock
group while preserving its inode and respecting the lock. It waits for the socket before starting
the network daemon. Enrollment, update trust and local operation policy are untouched.

The temporary override is `/etc/systemd/system/milepost-agent-helper.service.d/90-milepost-runtime-group.conf`.
After the corrected package is accepted, remove this exact recovery override in a normal root session,
reload systemd and restart the helper/agent to accept the packaged service definition without the wrapper.
Do not remove unrelated overrides or change policy allowlists. The script does not grant noninteractive sudo.

## Validation and remaining acceptance

The corrected trend query passed live read-only verification; its isolated MySQL harness passed all
29 checks, including ownership and `ONLY_FULL_GROUP_BY`. Helper tests cover safe runtime ownership,
rejection of unsafe directories/symlinks, filesystem and abstract readiness sockets, fail-closed
notification delivery, lock errors, and capability recovery/failure/concurrency. Root ownership tests
run in a disposable container and are required in the ephemeral Linux CI runner. Local isolated
validation passed Go vet and all Go race tests, both architecture builds and Debian packages,
36 workflow/release checks, and 20 native configuration checks. The latter prove that a Linux-only
publication preserves both Mac release pins and artifact bytes and refuses corrupt preserved files.
CI receipts, artifact signatures, actual command output and recovery acceptance will be recorded
after they finish. A queued or failed command does not count as successful execution.

## September 24 corrective release evidence

PR #535 merged as `b5f429e5ca7b9b7f88401f21283801c001d49520`; its tree matches reviewed
head `c4b1a33ac7b263c2f29356c09a43e754b51a4457`. PR CI `36002798639` and exact-main CI
`36003837093` passed. The production baseline was the customer-operations correction
`0b73c9e33008b7a5f1bb3b84c404ed9ff7efcc1d`, after that task handed back the release slot.
Protected pre-audit `36004850277` and one-file portal deployment `36004975502` passed.
No database migration was selected. Portal deployment completed at 13:21:00 UTC; protected
post-audit `36005121775` passed after native publication.

Both Linux packages were built from the exact merged commit in a bounded, isolated Coastline
container. Publication at 13:21:31 UTC verified the source packet and packages before activation.
The service identity read-back at 13:21:42 verified artifact hashes and detached signatures:

| Architecture | Package | Bytes | SHA-256 |
| --- | --- | ---: | --- |
| amd64 | 0.2.1-1 | 2843120 | `34b3f4b6beadd8ca0098be341b86334b790fc3bf40c6c31a3b321c882871e3e2` |
| arm64 | 0.2.1-1 | 2569270 | `b6dbf3e507d0669417ea767f5617bc3e96c854615f3d95a5328c7ab0f5d0e043` |

The native pilot remains exactly tenant 1/client 2. Mac 0.5.0 pins, source commit and artifact
bytes were preserved and both signatures reverified. The signing public-key fingerprint remains
`4745e077f73e052cb5f471fa20a8bc7b60a751b31b32873b8687e4f915616c59`.
Only Linux installer/release fields changed in private configuration; its final SHA-256 is
`a72290ce47d6e53da8b8b584ab0a5ee16c1356f2b3576e7a88f3590198ac1ad3`.
Windows agent 4 remained 1.24.0, Mac 9 remained 0.2.4, agent 8 stayed archived and client 11 stayed empty.
Android enterprise and signup bindings remain absent. No provider or destructive device action ran.

The signed-in native page was reloaded after deployment: CPU and memory graphs render, current
telemetry and operation history are visible, and the unavailable-records warning is absent.
The now-visible alerts also expose a separate threshold limitation: the generic 5 GB disk rule
flags Coastline's mostly empty small `/boot` and `/boot/efi` partitions. Capacity-aware tuning
remains follow-up work; these alerts do not establish actual disk pressure.

The checked owner repair additionally passed ShellCheck 0.11.0 and an isolated contention test:
an already-held operation lock is refused before any service call or override change. Its current
staged copy is `/home/seckcey/milepost-helper-repair-0.2.0.sh`, SHA-256
`504513d7648f6c45e95ea814c2f86597e582ce2524e7be76db5121a7b204b806`.
Coastline still had the initial `Group=milepost-agent` override and agent 0.2.0 at the last check.
The owner must run that repair in a legitimate root session; then verify a new harmless command,
the signed 0.2.1 update, identity preservation and removal of only the temporary recovery override.
Job 6629 remains a failed acceptance attempt and must not be replayed automatically.

Recovery material is retained under `/srv/8west/apps/milepost/deploy-state/backups/`:

- Portal: `milepost-backup-20260924T132100Z-b5f429e5ca7b9b7f88401f21283801c001d49520.cQHqSv/`.
- Previous Linux packages/config: `linux-agent-20260924T132130Z-b5f429e5ca7b9b7f88401f21283801c001d49520/`.
- Native configuration: `linux-helper-native-config-20260924T132131Z-b5f429e5ca7b9b7f88401f21283801c001d49520/`.

The protected publication packet is
`/srv/8west/apps/milepost/deploy-state/linux-helper-source-b5f429e/`.
Use matching receipts and the shared operation lock for recovery; do not rotate trust or restore
unrelated private configuration. A portal-only rollback does not undo native package publication.

Task cleanup removed `/home/seckcey/milepost-linux-helper-fix-d2b1` and its test image after retaining
build/race logs locally. No task containers remain. The owner repair script outside that directory
is preserved. Both installed Milepost services remained active, the backup service was inactive with
`Result=success`, and Uptime Kuma remained healthy. The earlier backup-migration verification issue
is outside this release and its recovery material was not touched.
