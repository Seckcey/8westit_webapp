# Westy desktop cleanup and local readiness

This is the installation runbook. The next section records what is live; the
rest is not by itself evidence of an installation. The integration/release owner
installs and verifies changes in a separately authorized backend window. This
runbook does not enable desktop capability, provision credentials, apply schema,
sign an installer or authorize endpoint use.

## Live since October 20, 2026: isolated layout

Westy desktop pairing was refused for every client with `cleanup_unavailable`
until this was installed on the Milepost EC2 host:

- `/etc/8west/php/runtime-identities.json` in isolated mode: `milepost` 1601:1601,
  `safeharbor` 1602:1602. `/etc/8west` is `0750` with named `--x` entries for
  UIDs 33 and 1601-1605 and `other::---`.
- `/usr/local/lib/8west-desktop-cleanup/cleanup.py` from commit `8374880`
  (SHA-256 `415ee9f6…`) and `/etc/tmpfiles.d/8west-desktop-cleanup.conf`
  (SHA-256 `89f9f400…`). Job status folders are `0710` with the exact peer ACLs
  in the table below.
- Both readiness gates returned true at 04:36:07 UTC.

Undo material is in
`/srv/8west/apps/milepost/deploy-state/backups/desktop-cleanup-isolation-2026-10-20`:
`cleanup.py.old`, `8west-desktop-cleanup.conf.old`, `etc-8west.acl` (the previous
`/etc/8west` ACL) and `status-dirs.acl` (the previous status-folder ACLs).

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

## Runtime identity selection

Owners come only from the fixed, non-secret record
`/etc/8west/php/runtime-identities.json` (schema
`8west-selected-runtime-identities-v1`, exactly `milepost` and `safeharbor`, each
exactly `mode`/`user`/`group`/`uid`/`gid`, one mode for both). Legacy is
`www-data`/`www-data`/33/33 for both apps, even when the dedicated accounts exist.
Isolated is `eightwest-milepost` and `eightwest-safeharbor` with their actual
resolved non-root, non-33 primary pairs, distinct from each other. Nothing is
inferred from account, pool, key or file existence; an absent, malformed or mixed
record refuses (readiness unavailable, runner exit 1). The reader and the runner
each require their own effective UID and GID to equal their app's selected pair.

`portal/lib/private_runtime_identity.php` reads the record through one open
descriptor, with lstat/fstat identity checks before and after. The leaf is
`root:root 0644`, base ACL only, one link, 1 to 4096 bytes; `/etc/8west/php` is
`root:root 0755`, base ACL only. `/etc/8west` stays `root:root 0750` with one added
named `--x` traversal entry per selected UID (one `user:33:--x` entry in legacy),
no default ACL and no non-root write. Additional root-installed numeric named-user
read/traverse entries (`r--`, `--x` or `r-x`) are permitted; named groups and write
entries are refused. ID's carrier records the exact full ACL and its inverse,
including the inquiry-mail worker's separately required `--x` entry. `/` and
`/etc` must be physical, root-owned, non-writable by other users and base-ACL-only.
The record parser validates bytes without consulting accounts. The selection
entry then verifies both already-selected isolated account primary UID/GID pairs
against NSS; this validation never chooses a mode or supplies a fallback.

| | Legacy | Isolated |
|---|---|---|
| Job directory | owner 33:33, `0700`, no extended ACL | own app UID/GID, exactly `user::rwx,user:<peer UID>:--x,group::---,mask::--x,other::---` (`0710`) |
| `status.json` | owner 33:33, `0600` | own app UID/GID, exactly `user::rw-,user:<peer UID>:r--,group::---,mask::r--,other::---` (`0640`) |
| `previous.json`, `run.lock` | `0600` | `0600`, no ACL |

The isolated mode alone is never enough; the exact ACL is checked too. The peer
gets no shared writable group, no payload access and no directory listing. The
runner validates its selected identity first. It writes and fsyncs the complete
`status.json` content, then sets the exact peer ACL, then renames atomically.
Interrupted `next.json` handling removes only this job's own private file or the
exact isolated status shape. PHP reads ACLs only by the fixed argument array
`/usr/bin/getfacl -ncp -- /proc/self/fd/3`, with the open receipt bound as
descriptor 3, bounded output and time, and exit 0 required. The directory ACL is
a fixed-literal-path read between two lstat checks. It relies on the physical,
root-owned, non-writable `/run/8west-desktop-cleanup` parent. This is a
trusted-root-namespace, serialized-carrier-transition assumption, not a
directory-descriptor or malicious-root ABA proof. Real Linux proof of the
getfacl binding is still required separately.

The shared receipt root is exactly physical `root:root 0755` with a base ACL.
Read leaves retain full descriptor/name checks, including size and times.
Directory checks retain device/inode, owner pair, type, mode, link count and
exact ACL; they ignore directory size and times changed by normal receipt
rotation. Temporary legacy PHP test fixtures are a separate hermetic seam;
production always uses the fixed root and its full ACL checks.

## Installation prerequisites and files

Only the agreed release owner performs these steps on the verified Milepost EC2
host. Review the exact source gap, established backup/restore evidence, locks,
schemas and restricted application-user cleanup grants first. Install matching
Milepost and Safeharbor reader changes together. Keep feature gates closed until
the complete backend and endpoint acceptance checks pass. Existing freeze profiles
must include these timers and service instances before future protected windows;
do not run cleanup concurrently with a database freeze/backup/migration.

`tools/deploy/desktop-cleanup/` contains the deployment-owned files. Verify Python 3,
PHP, systemd, and kernel `tmpfs noswap` support. The approved mount is exactly
`/run/8west-westy-milepost`, size 16 MiB, mode 0700, with
`rw,nosuid,nodev,noexec,noswap`. Do not change global tmpfs/swap or silently drop
unsupported flags. Inspect existing mount/unit ownership before installation;
never replace a conflicting mount or unmount live payloads.

The base `8west-desktop-cleanup@.service` keeps the legacy `www-data` identity.
`8west-desktop-cleanup.conf`, `westy-transient.mount.in` (owner
`eightwest-milepost`, a name that `mount` must resolve; unproven on the target) and
the two per-instance `8west-desktop-cleanup@{milepost,safeharbor}.service.d/identity.conf`
drop-ins are **isolated cutover candidates**. They are installed only at the actual
cutover, together with the isolated selector record, never early and never as part
of an ordinary whole-portal release. A legacy installation uses the legacy
`www-data` 33/33 tmpfiles and mount bytes from the prior source revision. ID owns
the active tmpfs root's metadata transition and its inverse; this runbook never
stops, unmounts, recreates or copies that payload storage.

From the reviewed repository root, during the authorized window. The tmpfiles and
mount lines below take the candidate bytes that match the installed selector
record's mode. Only an isolated cutover also installs each instance's
`identity.conf` drop-in under `/etc/systemd/system/8west-desktop-cleanup@<job>.service.d/`.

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
PHP command under `/srv/8west/apps/<app>/current/cron/`. The service runs as the
selected app identity (`www-data` in legacy, each instance's own account through its
cutover drop-in in isolated mode), never root. Both timers run every minute; Safeharbor has no dependency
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

In isolated mode, run each reader as its own selected account (`eightwest-milepost`,
`eightwest-safeharbor`) instead of `www-data`.

Require two real successful timer completions per job and both readers ready.
Capture only the unit/mount properties and metadata receipts as release evidence.
Exercise missing/stale/failed/full-batch refusal and Stop using synthetic staging
fixtures; never manufacture production failure or health by editing receipts.

Each job owns a directory beneath `/run/8west-desktop-cleanup` (legacy 0700, isolated
0710 with the exact peer ACL above); its `status.json` (legacy 0600, isolated 0640
with the exact peer ACL) contains only schema version, fixed job name, boot ID, start/end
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
The runner tests also cover isolated receipts, using the kernel ACL xattr on the
test user's own files. They skip on a filesystem without POSIX ACLs. The PHP tests
cover the selector record validator and isolated refusals. A positive isolated PHP
read needs root-owned fixtures and real `getfacl`, so it is not covered.
These checks do not claim live installation, real UID/ACL proof or Windows acceptance.
