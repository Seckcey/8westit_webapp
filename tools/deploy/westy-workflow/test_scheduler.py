#!/usr/bin/env python3
"""Real stock-tool fixture, restricted to a fresh temporary root; no live worker."""
import fcntl
import grp
import os
from pathlib import Path
import pwd
import shlex
import shutil
import stat
import subprocess
import tempfile

SOURCE = Path(__file__).resolve().parent
RUN_ACCOUNT = pwd.getpwnam('nobody')
RUN_UID = RUN_ACCOUNT.pw_uid
RUN_GID = RUN_ACCOUNT.pw_gid
OLD_UID = 33
LOG = '/var/log/milepost-westy-workflow.log'
LOCK = '/run/lock/milepost-westy-workflow.lock'


def run(argv, *, uid=None, expected=0):
    def identity():
        os.setgroups([])
        os.setgid(RUN_GID if uid == RUN_UID else uid)
        os.setuid(uid)
    result = subprocess.run(argv, text=True, capture_output=True, timeout=15,
                            preexec_fn=identity if uid is not None else None)
    assert result.returncode == expected, (argv, result.returncode, result.stdout, result.stderr)
    return result


def metadata(path):
    s = path.stat()
    return (s.st_dev, s.st_ino, s.st_uid, s.st_gid, stat.S_IMODE(s.st_mode), s.st_nlink)


def main():
    assert os.geteuid() == 0, 'Run as root in the isolated Linux fixture (or sudo on CI).'
    for tool in ('systemd-tmpfiles', 'logrotate', 'flock'):
        assert shutil.which(tool), f'{tool} is required; missing tools are not a pass'
    with tempfile.TemporaryDirectory(prefix='westy-scheduler-') as directory:
        root = Path(directory)
        root.chmod(0o755)  # Only this synthetic root must be traversable by test UIDs.
        for child in ('etc/tmpfiles.d', 'var/log', 'run/lock'):
            (root / child).mkdir(parents=True)
        (root / 'etc/passwd').write_text(
            f'root:x:0:0::/:/bin/false\neightwest-milepost:x:{RUN_UID}:{RUN_GID}::/:/bin/false\n')
        (root / 'etc/group').write_text(f'root:x:0:\neightwest-milepost:x:{RUN_GID}:\n')
        config = root / 'etc/tmpfiles.d/milepost-westy-workflow.conf'
        config.write_bytes((SOURCE / 'milepost-westy-workflow.tmpfiles.conf').read_bytes())
        log, lock = (root / name.lstrip('/') for name in (LOG, LOCK))
        for path in (log, lock):
            path.write_bytes(b'prior evidence\n')
            os.chown(path, OLD_UID, OLD_UID)
            path.chmod(0o640)
        # Reproduce both production denials before the repair.
        for path in (log, lock):
            run(['test', '-w', str(path)], uid=RUN_UID, expected=1)
        original = {p: metadata(p) for p in (log, lock)}
        unrelated = root / 'run/lock/unrelated.lock'
        unrelated.write_bytes(b'foreign evidence\n')
        unrelated_before = (metadata(unrelated), unrelated.read_bytes())
        command = ['systemd-tmpfiles', f'--root={root}', '--create', str(config)]
        tick = ['sh', '-c', f'flock -n {shlex.quote(str(lock))} '
                f'sh -c "echo workflow-ran" >> {shlex.quote(str(log))} 2>&1']
        with log.open('ab') as log_fd, lock.open('rb') as lock_fd:
            fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            run(command)
            run(command)  # A repeat install/deploy check must be harmless.
            for path in (log, lock):
                assert metadata(path) == (*original[path][:2], RUN_UID, RUN_GID, 0o640, 1)
                assert path.read_bytes() == b'prior evidence\n'
                run(['test', '-w', str(path)], uid=RUN_UID)
                run(['test', '-w', str(path)], uid=OLD_UID, expected=1)
            assert os.fstat(lock_fd.fileno()).st_ino == lock.stat().st_ino
            run(tick, uid=RUN_UID, expected=1)
            assert log.read_bytes() == b'prior evidence\n', 'a contender must not execute while held'
            # The documented inverse is metadata-only, including a live held FD.
            for path, descriptor in ((log, log_fd), (lock, lock_fd)):
                os.fchown(descriptor.fileno(), OLD_UID, OLD_UID)
                os.fchmod(descriptor.fileno(), 0o640)
                assert metadata(path) == original[path]
                run(['test', '-w', str(path)], uid=RUN_UID, expected=1)
            run(command)
            run(tick, uid=RUN_UID, expected=1)
            fcntl.flock(lock_fd, fcntl.LOCK_UN)
            run(tick, uid=RUN_UID)
            assert b'workflow-ran' in log.read_bytes()

            # logrotate has no --root: rebase only the log path and resolve the
            # named owner to the existing unprivileged test identity. No host
            # account is added. The tmpfiles test above
            # uses the exact unmodified installed config and its own passwd DB.
            rotation = (SOURCE / 'milepost-westy-workflow.logrotate').read_text()
            rotation = rotation.replace(LOG, str(log)).replace(
                'create 0640 eightwest-milepost eightwest-milepost',
                f'create 0640 {RUN_ACCOUNT.pw_name} {grp.getgrgid(RUN_GID).gr_name}')
            rotation_file = root / 'rotation.conf'
            rotation_file.write_text(rotation)
            rotation_file.chmod(0o644)
            run(['logrotate', '--force', '--state', str(root / 'rotation.state'), str(rotation_file)])
            assert metadata(lock) == (*original[lock][:2], RUN_UID, RUN_GID, 0o640, 1)
            assert log.stat().st_ino != original[log][1]
            assert metadata(log)[2:] == (RUN_UID, RUN_GID, 0o640, 1)
            rotated = Path(str(log) + '.1')
            assert rotated.stat().st_ino == original[log][1]
            log_fd.write(b'held writer finished\n')
            log_fd.flush()
            assert rotated.read_bytes().endswith(b'held writer finished\n')
            run(tick, uid=RUN_UID)
            assert b'workflow-ran' in log.read_bytes()
            run(command)
            assert metadata(log)[2:] == (RUN_UID, RUN_GID, 0o640, 1)

        # Simulate loss of volatile /run on reboot, only after all test FDs close.
        # Production installation/rollback never unlinks an existing lock.
        lock.unlink()
        run(command)
        assert metadata(lock)[2:] == (RUN_UID, RUN_GID, 0o640, 1)
        assert lock.read_bytes() == b''
        run(tick, uid=RUN_UID)
        assert (metadata(unrelated), unrelated.read_bytes()) == unrelated_before

        # Wrong-type paths must not turn the exact-file rule into a replacement
        # or follow a symlink into another resource. All targets are synthetic.
        lock.unlink()
        lock.symlink_to(unrelated)
        refused = subprocess.run(command, capture_output=True, timeout=15)
        assert refused.returncode != 0 and lock.is_symlink()
        assert (metadata(unrelated), unrelated.read_bytes()) == unrelated_before
        lock.unlink()
        lock.mkdir()
        refused = subprocess.run(command, capture_output=True, timeout=15)
        assert refused.returncode != 0 and lock.is_dir()
    print('PASS Westy scheduler lifecycle: denial, same inode/content, held flock, inverse, repeat apply, rotation, reboot, wrong types, isolation')


if __name__ == '__main__':
    main()
