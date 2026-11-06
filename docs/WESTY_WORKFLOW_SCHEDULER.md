# Westy workflow scheduler ownership and recovery

The existing EC2 minute worker runs as `eightwest-milepost`. It needs write access
to `/var/log/milepost-westy-workflow.log` and
`/run/lock/milepost-westy-workflow.lock`. The shell opens the log **before**
`flock` or PHP runs. A running cron service alone does not demonstrate progress.

On November 2, 2026 at 22:55 UTC, both files were `www-data:www-data 0640` and
the actual cron account could write neither. The log last advanced October 17
at 01:41:02 UTC. Both resources were created September 14; the current cron
file was created October 17 at 01:42:14 UTC. This is consistent with a run-user
cutover leaving the old file ownership behind. The original creator command
has not been recovered, so that causal attribution remains an inference.
No matching tmpfiles or logrotate entry was installed. No tracked installer
created these resources. `deploy/deploy.sh` preserves existing application
file metadata and pauses/restores matching cron files; it does not initialize
these external files or change their ownership.

## Applied outcome — November 2, 2026

The reviewed scheduler source merged in [PR #766](https://github.com/Seckcey/8westit_webapp/pull/766)
as `c3df4d65074c2f367e164f5f267f89d52769e483`. All five required checks passed on
the exact PR head ([run 41543792575](https://github.com/Seckcey/8westit_webapp/actions/runs/41543792575))
and merge commit ([run 41545309787](https://github.com/Seckcey/8westit_webapp/actions/runs/41545309787));
the Linux repository job passed 907 checks with no skips, including the actual
tmpfiles/logrotate fixture. The separate Coastline Linux qualification passed
both scheduler checks with no skips and removed its temporary container.

At 23:35:54 UTC the coordinator applied the reviewed packet on `milepost-ec2`,
host `ip-172-31-31-195`, under the existing shared release and worker locks.
The two lifecycle configs are installed as root/root `0644` and match the reviewed
source. The original log `66306:33223` and worker lock `30:12` retained their
inodes and contents while ownership changed from `33:33` to `1601:1601`, mode
`0640`. Both actual run-user write checks passed; a second flock contender was
excluded. The global release lock `30:26` was unchanged. No cron command or
account/group changed, no service restarted, and no production rotation or
reboot was forced. The root-only source packet and literal inverse below remain
available for rollback.

The natural 23:36 UTC tick appended `tenants=1 failed=1 start_failed=0 held=0`,
ending the file-access stall since October 17. A read-only admission check at
23:37:20 UTC returned `existing_session`: six retained historical handoffs still
hold new queue intake. All seven frozen pending records, including the one
already locally retired, retained their request bytes, attempt counts and
retirement state; linked workflow repair attempts remained zero. The scheduler
now executes, but new automatic queue processing and a genuine repair are
**not verified**.

Frankie deferred historical reconciliation and ticket cleanup from this release
and requested a separately scoped Safeharbor ticket reset after release. No
ticket reset, replay, retirement, client rebinding or execution-history deletion
was performed. A Safeharbor reset alone does not settle Milepost's retained
handoffs. Full owner acceptance remains pending after that separate work; the
available browser session was signed out, so no signed-in acceptance is claimed.

The portal application marker remains
`3e2152ac696d1e3cbfd2cddc0b58fc79f944eba8`: this release changes only docs,
tests and external scheduler tooling, with no `lib/public/resources/cron` delta
and no application-server deployment. Existing accepted recovery was reused;
no new PRE backup was taken. The scoped POST archive is
`/var/backups/milepost-westy-scheduler-20261102/post-capture.tar.gz`, root/root
`0600`, containing the two lifecycle configs, unchanged cron, metadata receipt
and manifest. Gzip validation and streamed readback of all four data members
passed. Its SHA-256 is:

```text
bbe45cdac604bc225cd37c9085b6fae9d42ab7db072bfa494cb505166e5a8ee1
```

The archive contains no database dump, application configuration, credential or
customer payload. It records the applied state; the retained inverse is the
metadata rollback procedure.

## Durable lifecycle

Install the two reviewed files from `tools/deploy/westy-workflow/`:

| Source | Installed path | Purpose |
| --- | --- | --- |
| `milepost-westy-workflow.tmpfiles.conf` | `/etc/tmpfiles.d/milepost-westy-workflow.conf` | Create missing resources at boot; correct existing ownership/mode without replacing either inode or truncating contents. |
| `milepost-westy-workflow.logrotate` | `/etc/logrotate.d/milepost-westy-workflow` | Rotate only this log weekly; create its successor as `eightwest-milepost:eightwest-milepost 0640`; retain eight rotations and delay compression of the most recent one. |

The tmpfiles rule uses `f` with no cleanup age, never `f+`, `r`, `R` or an inode
replacement. Ubuntu's `systemd-tmpfiles-setup.service` runs before `sysinit.target`,
so the volatile lock exists before cron starts after reboot. The app account is
an existing local system account. Do not create another account or change its
groups. Apply **only this config**, not a global tmpfiles sweep. The standard
[tmpfiles rules](https://www.freedesktop.org/software/systemd/man/latest/tmpfiles.d.html)
apply ownership to existing files; `f` preserves their contents.

Normal log rotation renames the log and creates a new one. An already running
worker can finish on the previous inode; the next cron invocation opens the new
log. `delaycompress` leaves that previous file writable for the remainder of
the rotation cycle, as described in the
[logrotate manual](https://github.com/logrotate/logrotate/blob/main/logrotate.8.in).
There is no `copytruncate`, signal/restart hook, wildcard, lock rotation or
historical-log cleanup in the installation operation. A process still holding
a log across an entire weekly cycle needs investigation before that next rotation.

Ordinary portal deployments do not install `/etc` files. Install these once as
the separately reviewed scheduler repair, retain them through portal releases,
and check run-user access after a runtime-user change. Do not add application
deployment hooks or a second scheduler. The existing cron command stays:

```cron
* * * * * eightwest-milepost /usr/bin/flock -n /run/lock/milepost-westy-workflow.lock /bin/sh -c '/usr/bin/date -u; /usr/bin/php /srv/8west/apps/milepost/current/cron/westy_workflow.php' >> /var/log/milepost-westy-workflow.log 2>&1
```

## Coordinator production packet

The coding worker does not execute this packet. Sergeant Milepost owns the
finite production window, current release/ownership check and actual result.
The source change and passing synthetic tests do not mean production is fixed.

Before applying, refresh the live marker and cron bytes, account UID/GID, exact
file identities, active work and shared release ownership. Inspect `namei -l`
for both paths and confirm no unexpected symlink or parent-directory change.
Require regular single-link files, the same physical lock, and no conflicting
holder. Existing valid recovery material is reused; this repair needs a
metadata receipt, **not a new PRE backup/capture**. The expired October 24 copy
exception is not authority for new copies. No database, endpoint, provider,
ticket, credential, feature switch or financial operation belongs to this packet.

The November 2 baseline was log `66306:33223` and lock `30:12`, both UID/GID
`33:33`, mode `0640`, link count one; run user UID/GID `1601:1601`. These are
observed preconditions, not permanent host constants. A reboot or legitimate
rotation changes them: refresh and review the literal packet rather than
blindly substituting a different resource.

Stage only the two reviewed **source configs** under the new, physical,
root-owned mode `0700` directory `/root/westy-alert-restore-20261102/`, with each
source file root-owned mode `0600`. Verify the path is absent before creating it;
do not adopt an unexpected existing directory. Retain this root-only source
packet for the inverse. Compare its SHA-256 values with the reviewed PR's blobs
and verify both destination configs are absent. If either
already exists, compare and reconcile its ownership with the coordinator;
do not overwrite unknown configuration. Staging source is not a production-data
backup. The following literal operation first acquires the established shared
release mutex `/run/lock/8west-deploy.lock` (observed `30:26`, root/root `0600`,
one link, zero bytes), then the existing app worker lock. It retains read-only,
no-follow descriptors through apply and readback. A conflicting holder stops the
operation; neither lock is created, truncated, replaced or unlinked.

```sh
sudo -n python3 - <<'PY'
import fcntl, hashlib, os, pathlib, stat, subprocess

stage = pathlib.Path('/root/westy-alert-restore-20261102')
paths = ['/var/log/milepost-westy-workflow.log', '/run/lock/milepost-westy-workflow.lock']
expected = [(66306, 33223), (30, 12)]  # Refresh/review before this finite operation.
configs = [
    ('milepost-westy-workflow.tmpfiles.conf', '/etc/tmpfiles.d/milepost-westy-workflow.conf'),
    ('milepost-westy-workflow.logrotate', '/etc/logrotate.d/milepost-westy-workflow'),
]
source_digests = ['2af0f998569158ab6e05136ee75d3f93a7ae1d2ebb9e9ffc29df9201331b5f41',
          'cf70f432c476fdb78c31c7e72d96f2f325eaf541ed9f54ac742d79baedd014ee']
fds = []
try:
    release_path = '/run/lock/8west-deploy.lock'
    release_fd = os.open(release_path, os.O_RDONLY | os.O_NOFOLLOW)
    fds.append(release_fd)
    r = os.fstat(release_fd)
    assert stat.S_ISREG(r.st_mode) and r.st_nlink == 1 and r.st_size == 0
    assert (r.st_dev, r.st_ino, r.st_uid, r.st_gid, stat.S_IMODE(r.st_mode)) == (30, 26, 0, 0, 0o600)
    assert os.stat(release_path, follow_symlinks=False) == r
    fcntl.flock(release_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    d = stage.lstat()
    assert stage.resolve(strict=True) == stage and stat.S_ISDIR(d.st_mode)
    assert (d.st_uid, d.st_gid, stat.S_IMODE(d.st_mode)) == (0, 0, 0o700)
    assert {p.name for p in stage.iterdir()} == {source for source, _ in configs}
    for path, identity in zip(paths, expected):
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
        fds.append(fd)
        s = os.fstat(fd)
        assert stat.S_ISREG(s.st_mode) and s.st_nlink == 1
        assert (s.st_dev, s.st_ino) == identity
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (33, 33, 0o640)
        assert os.stat(path, follow_symlinks=False) == s
    fcntl.flock(fds[2], fcntl.LOCK_EX | fcntl.LOCK_NB)
    assert subprocess.check_output(['id', '-u', 'eightwest-milepost'], text=True).strip() == '1601'
    assert subprocess.check_output(['id', '-g', 'eightwest-milepost'], text=True).strip() == '1601'
    for (source, target), digest in zip(configs, source_digests):
        assert not os.path.lexists(target)
        s = (stage / source).lstat()
        assert stat.S_ISREG(s.st_mode) and s.st_nlink == 1
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (0, 0, 0o600)
        assert hashlib.sha256((stage / source).read_bytes()).hexdigest() == digest
    for source, target in configs:
        subprocess.run(['install', '-o', 'root', '-g', 'root', '-m', '0644', str(stage/source), target], check=True)
    subprocess.run(['systemd-tmpfiles', '--create', configs[0][1]], check=True)
    for path, fd, identity in zip(paths, fds[1:], expected):
        s = os.fstat(fd)
        assert (s.st_dev, s.st_ino) == identity
        p = os.stat(path, follow_symlinks=False)
        assert (p.st_dev, p.st_ino) == identity and stat.S_ISREG(p.st_mode) and p.st_nlink == 1
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (1601, 1601, 0o640)
        subprocess.run(['runuser', '-u', 'eightwest-milepost', '--', 'test', '-w', path], check=True)
    # A second process must conflict on the SAME inode; this never calls PHP.
    contender = subprocess.run(['runuser', '-u', 'eightwest-milepost', '--', 'flock', '-n', paths[1], 'true'])
    assert contender.returncode == 1
    subprocess.run(['logrotate', '--debug', configs[1][1]], check=True)
    for (source, target), digest in zip(configs, source_digests):
        p = pathlib.Path(target)
        s = p.lstat()
        assert stat.S_ISREG(s.st_mode) and s.st_nlink == 1
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (0, 0, 0o644)
        assert hashlib.sha256(p.read_bytes()).hexdigest() == digest
    assert os.stat(release_path, follow_symlinks=False) == os.fstat(release_fd)
    print('Metadata and lifecycle configs verified; releasing scheduler lock.')
finally:
    for fd in reversed(fds):
        os.close(fd)
PY
```

The descriptors close on either success or error. If any step fails, report its
actual outcome and inspect which steps committed before deciding on the inverse;
do not replay an uncertain operation. In particular, owner correction may let
the next natural cron tick run after the lock is released. Use the bounded
rollback below if containment is needed; never infer that a nonzero wrapper
exit means no change happened.

After a successful apply, allow the **existing** natural tick to run. Do not
manually start PHP as a probe. Read the newly dated log, cron journal and
workflow/intake state, and distinguish a successful tick from a real repair.
No force rotation or reboot is needed on production; those paths are covered
by the synthetic fixture. Preserve any existing unknown endpoint result and
the exact seven handoff histories. Capture only the scoped POST evidence after
an actual change, with source/config hashes, old/new metadata, actual exits,
lock identity and observed workflow results. Failed downstream work remains
its own diagnosis; do not reset attempts or replay pending claims.

## Metadata inverse and readback

To undo this finite repair, first reacquire the same established shared release
mutex, then take the same existing worker lock through a read-only
`O_NOFOLLOW` descriptor and `LOCK_EX|LOCK_NB`; a busy lock is a hold, not permission
to unlink it. Recheck path/FD identity and regular/single-link status. Remove
only the two newly installed configuration files **after** confirming their
hashes still equal this release; preserve any later replacement. Then use
`os.fchown(fd, 33, 33)` and `os.fchmod(fd, 0o640)` on each verified descriptor.
The log and lock contents, inode and held descriptors survive. Do not restore
old log contents or remove either resource. Confirm UID/GID/mode and both
run-user `test -w` exits return to the recorded baseline, then release the lock.
This inverse intentionally restores the known scheduler access failure; it is
containment, not a healthy running state. It does not undo work already executed.

For the unchanged November 2 log/lock identities, the literal inverse is:

```sh
sudo -n python3 - <<'PY'
import fcntl, hashlib, os, pathlib, stat, subprocess

stage = pathlib.Path('/root/westy-alert-restore-20261102')
resources = [('/var/log/milepost-westy-workflow.log', (66306, 33223)),
             ('/run/lock/milepost-westy-workflow.lock', (30, 12))]
configs = [('milepost-westy-workflow.tmpfiles.conf', '/etc/tmpfiles.d/milepost-westy-workflow.conf'),
           ('milepost-westy-workflow.logrotate', '/etc/logrotate.d/milepost-westy-workflow')]
source_digests = ['2af0f998569158ab6e05136ee75d3f93a7ae1d2ebb9e9ffc29df9201331b5f41',
          'cf70f432c476fdb78c31c7e72d96f2f325eaf541ed9f54ac742d79baedd014ee']
fds = []
try:
    release_path = '/run/lock/8west-deploy.lock'
    release_fd = os.open(release_path, os.O_RDONLY | os.O_NOFOLLOW)
    fds.append(release_fd)
    r = os.fstat(release_fd)
    assert stat.S_ISREG(r.st_mode) and r.st_nlink == 1 and r.st_size == 0
    assert (r.st_dev, r.st_ino, r.st_uid, r.st_gid, stat.S_IMODE(r.st_mode)) == (30, 26, 0, 0, 0o600)
    assert os.stat(release_path, follow_symlinks=False) == r
    fcntl.flock(release_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    d = stage.lstat()
    assert stage.resolve(strict=True) == stage and stat.S_ISDIR(d.st_mode)
    assert (d.st_uid, d.st_gid, stat.S_IMODE(d.st_mode)) == (0, 0, 0o700)
    assert {p.name for p in stage.iterdir()} == {source for source, _ in configs}
    for path, identity in resources:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
        fds.append(fd)
        s = os.fstat(fd)
        assert stat.S_ISREG(s.st_mode) and s.st_nlink == 1
        assert (s.st_dev, s.st_ino) == identity
        p = os.stat(path, follow_symlinks=False)
        assert (p.st_dev, p.st_ino) == identity
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (1601, 1601, 0o640)
    fcntl.flock(fds[2], fcntl.LOCK_EX | fcntl.LOCK_NB)
    for (source, target), digest in zip(configs, source_digests):
        source_stat = (stage / source).lstat()
        assert stat.S_ISREG(source_stat.st_mode) and source_stat.st_nlink == 1
        assert (source_stat.st_uid, source_stat.st_gid, stat.S_IMODE(source_stat.st_mode)) == (0, 0, 0o600)
        assert hashlib.sha256((stage / source).read_bytes()).hexdigest() == digest
        p = pathlib.Path(target)
        s = p.lstat()
        assert stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and s.st_uid == 0
        assert hashlib.sha256(p.read_bytes()).hexdigest() == digest
    # Only these two release-owned configs are removed, never the log or lock.
    for _, target in configs:
        os.unlink(target)
    for (path, identity), fd in zip(resources, fds[1:]):
        os.fchown(fd, 33, 33)
        os.fchmod(fd, 0o640)
        s = os.fstat(fd)
        p = os.stat(path, follow_symlinks=False)
        assert (p.st_dev, p.st_ino) == identity == (s.st_dev, s.st_ino)
        assert (s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode)) == (33, 33, 0o640)
        denied = subprocess.run(['runuser', '-u', 'eightwest-milepost', '--', 'test', '-w', path])
        assert denied.returncode == 1
    assert os.stat(release_path, follow_symlinks=False) == os.fstat(release_fd)
    print('Original owner/mode restored on the same resources; scheduler contained.')
finally:
    for fd in reversed(fds):
        os.close(fd)
PY
```

If apply committed only part of the change, inspect that exact state and use
only the matching inverse steps. Do not treat the all-success inverse as a
blind recovery script for a partial or uncertain installation.

If normal log rotation happened after installation, the log path may have a new
inode. Record that fact, preserve the rotated logs, and bind the inverse to the
current log rather than the obsolete descriptor. The lock must still be the
same inode unless a separately established reboot occurred. A changed lock
requires fresh review. Do not stop global cron or change any foreign resources.

## Validation

`node --test tests/repo/westy_workflow_scheduler.test.js` runs the real stock
`systemd-tmpfiles`, `logrotate`, `flock`, and actual UID access checks in a private
temporary root on Linux. Its root process changes only synthetic files and
maps the application account to the existing unprivileged `nobody` identity in
that root, with UID/GID 33 as the prior owner. No host account is added. It demonstrates the original denial, same
inode/content correction, repeated apply, a held-lock contender, metadata
inverse, append through a held log descriptor after rotation, the new log's
ownership, recreation after simulated volatile-directory loss, and preservation
of an unrelated file, including rejection of symlink/directory lock paths. It
never invokes the application worker. Windows skips
the Linux fixture explicitly; required Ubuntu repository CI runs it using
passwordless sudo. Missing Linux tools fail the fixture.

Run container qualification on Coastline with the current shared slot and
canonical heavy-lock protocol, an isolated task directory and small bounded
container, then remove that container and release both locks. Do not use
desktop Docker. Live provider readiness, sponsor authority, Windows runtime,
ticket reconciliation and genuine alert recovery remain separate acceptance
evidence owned by the coordinator.
