# Westy desktop cleanup and local readiness

This is a source candidate and installation runbook, not evidence of a live
installation. The integration/release owner must install and verify it in the
separately authorized backend window. It does not enable desktop capability,
provision credentials, apply schema, sign an installer or authorize endpoint use.

## Required behavior

Both applications require fresh local completion receipts for both cleanup jobs
before admitting new desktop activity. Missing, unreadable, malformed, incomplete,
failed, full-batch/backlogged, future-dated, previous-boot or over-90-second-old
receipts produce `cleanup_unavailable` (503). Pairing, task admission, consent,
poll/lease, observations and actions remain closed. Ordinary chat is unaffected.
Two consecutive actual successful completions, within 90 seconds of one another,
restore readiness. The last completed receipt remains valid during the next
normal sweep, up to its 90-second freshness limit, avoiding a disconnect every
minute. Starting a service is never evidence of success. No status file may be
hand-edited to bypass recovery.

Stop, state and completed action-result paths retain their existing identity,
tenant and task checks but bypass this operational gate. The service endpoint
does not prune volatile storage ahead of these paths, so a missing mount cannot
prevent Stop. An in-flight native result can settle its execution receipt during
an outage; any attached observation is discarded before dispatch. This does not
retry an action or turn an unknown outcome into success. Local consent, human
takeover/write holds, capability policy and execution fences are unchanged.

The app-user receipt is operational evidence, not a separate security principal
or permission. A healthy receipt cannot grant identity, consent or task authority.
The two readers intentionally share one fixed host path; a future split-host
deployment needs a separately reviewed readiness design.

## Installation prerequisites and files

Only the agreed release owner performs these steps on the verified Milepost EC2
host. Review the exact source gap, established backup/restore evidence, locks,
schemas and restricted application-user cleanup grants first. Install matching
Milepost and Safeharbor reader changes together. Keep feature gates closed until
the complete backend and endpoint acceptance checks pass. Existing freeze profiles
must include these timers and service instances before future protected windows;
do not run cleanup concurrently with a database freeze/backup/migration.

`tools/deploy/desktop-cleanup/` contains the deployment-owned files. Verify local
`www-data` is UID/GID 33, Python 3, PHP, systemd, and kernel `tmpfs noswap` support.
The approved mount is exactly `/run/8west-westy-milepost`, size 16 MiB, mode 0700,
UID/GID 33, with `rw,nosuid,nodev,noexec,noswap`. Do not change global tmpfs/swap or
silently drop unsupported flags. Inspect existing mount/unit ownership before
installation; never replace a conflicting mount or unmount live payloads.

From the reviewed repository root, during the authorized window:

```bash
sudo install -d -o root -g root -m 0755 /usr/local/lib/8west-desktop-cleanup
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/cleanup.py /usr/local/lib/8west-desktop-cleanup/cleanup.py
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/8west-desktop-cleanup.conf /etc/tmpfiles.d/8west-desktop-cleanup.conf
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/8west-desktop-cleanup@.service /etc/systemd/system/
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/8west-desktop-cleanup-milepost.timer /etc/systemd/system/
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/8west-desktop-cleanup-safeharbor.timer /etc/systemd/system/
mount_unit=$(systemd-escape --path --suffix=mount /run/8west-westy-milepost)
sudo install -o root -g root -m 0644 tools/deploy/desktop-cleanup/westy-transient.mount.in "/etc/systemd/system/$mount_unit"
sudo systemd-analyze verify "/etc/systemd/system/$mount_unit" /etc/systemd/system/8west-desktop-cleanup@.service /etc/systemd/system/8west-desktop-cleanup-milepost.timer /etc/systemd/system/8west-desktop-cleanup-safeharbor.timer
sudo systemd-tmpfiles --create /etc/tmpfiles.d/8west-desktop-cleanup.conf
sudo systemctl daemon-reload
sudo systemctl enable --now "$mount_unit"
sudo systemctl enable --now 8west-desktop-cleanup-milepost.timer 8west-desktop-cleanup-safeharbor.timer
```

The template's installed unit name is `run-8west\x2dwesty\x2dmilepost.mount`.
Systemd creates the underlying mount point; do not add a tmpfiles rule that
chowns the mounted app-user directory back to root. The mount unit persists
across boots, while payload bytes and receipts under `/run` do not. Reboot testing
is a separate acceptance step, not permission to reboot production now.

The root-owned wrapper accepts only `milepost` or `safeharbor` and invokes a fixed
PHP command under `/srv/8west/apps/<app>/current/cron/`. The service runs as
`www-data`, never root. Both timers run every minute; Safeharbor has no dependency
on the Milepost mount and continues erasing expired handoffs/bindings when that
mount fails. Do not install duplicate direct cron entries. A full bounded batch
is a failure signal from the existing prune command, even if some rows were erased.

## Verification, monitoring and recovery

Check both timers and their service instances, the exact mount and reader result:

```bash
systemctl list-timers 8west-desktop-cleanup-milepost.timer 8west-desktop-cleanup-safeharbor.timer
systemctl show 8west-desktop-cleanup@milepost.service 8west-desktop-cleanup@safeharbor.service -p User -p Result -p ExecMainStatus
findmnt --mountpoint /run/8west-westy-milepost -o TARGET,FSTYPE,OPTIONS
sudo -u www-data php -r 'require "/srv/8west/apps/milepost/current/lib/desktop_cleanup_readiness.php"; echo desktop_cleanup_available() ? "ready\n" : "unavailable\n";'
sudo -u www-data php -r 'require "/srv/8west/apps/safeharbor/current/lib/desktop_cleanup_readiness.php"; echo desktop_cleanup_available() ? "ready\n" : "unavailable\n";'
sudo journalctl -u 8west-desktop-cleanup@milepost.service -u 8west-desktop-cleanup@safeharbor.service -n 30 --no-pager
```

Require two real successful timer completions per job and both readers ready.
Capture only the unit/mount properties and metadata receipts as release evidence.
Exercise missing/stale/failed/full-batch refusal and Stop using synthetic staging
fixtures; never manufacture production failure or health by editing receipts.

Each job owns a 0700 directory beneath `/run/8west-desktop-cleanup`; its 0600
`status.json` contains only schema version, fixed job name, boot ID, start/end
epoch seconds, actual child exit code, capped success count and health boolean.
`previous.json` retains one preceding receipt; atomic `next.json` is bounded to
1 KiB and replaced under a nonblocking per-job lock. There is no growing receipt
log. Child stdout/stderr go to `/dev/null`, so app errors cannot leak payloads.
The journal gets bounded transition records; systemd also logs service lifecycle
events under the host's existing journal retention policy. No CloudWatch, IAM,
SNS, ticket, email, webhook or other notification dependency is added.

The first successful run intentionally reports service exit 1 until the second
success; its receipt still records the actual prune exit 0. Timeout kills the
child process group after 40 seconds and records 124. Systemd's 45-second outer
limit kills any remaining descendants; if interrupted before publication, the
last completion ages out rather than being refreshed. Exit 75 means another runner holds the job
lock and must not overwrite its evidence. Missing executables yield 127.

For failure, inspect service result and metadata locally, then repair the actual
mount, grants, executable/schema or backlog under the established release rules.
Timers keep retrying without a notification storm. Allow two real successes to
recover; `reset-failed` alone cannot restore readiness. A stopped timer becomes
unavailable within 90 seconds of its last completion. Clock rollback and reboot
invalidate prior evidence. Existing 30-second payload TTL, 15-minute task TTL,
30-minute pairing lifetime, five-minute Safeharbor handoff TTL and 90-day terminal
metadata retention stay unchanged; stale receipts never prove physical erasure.

## Rollback and tests

Close admission and end active sessions through normal Stop first. Keep cleanup
running until transient bytes, expired authority and pending cleanup are verified
clear. Source rollback to a reader without this gate requires the feature gates
to remain closed. Do not remove cleanup, unmount live payloads, drop schema or
re-enable the disabled private signing lane as part of a source rollback.

Focused checks: `python3 -B tools/deploy/desktop-cleanup/test_cleanup.py`,
`php portal/tests/desktop_cleanup_readiness_test.php`,
`node --test tests/repo/desktop_cleanup_readiness.test.js`, and Safeharbor's
`php app/tests/desktop_cleanup_readiness_test.php`. Linux tests cover real locks,
private file modes, symlink/hardlink rejection, stale/failure recovery and bounded
rotation; admission tests preserve Stop/state/result without connecting a DB.
These checks do not claim live installation or Windows acceptance.
