# Linux helper startup and native trends correction

Status: implementation and validation in progress; 0.2.1 is not yet published by this record.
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
