#!/usr/bin/python3
"""Fixed local prune runner. No network, credentials, application payloads or notifications."""
import fcntl
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import time

ROOT = Path('/run/8west-desktop-cleanup')
COMMANDS = {
    'milepost': ('/usr/bin/php', '/srv/8west/apps/milepost/current/cron/desktop_transient_prune.php'),
    'safeharbor': ('/usr/bin/php', '/srv/8west/apps/safeharbor/current/cron/desktop_sessions_prune.php'),
}


def private_directory(path):
    info = path.lstat()
    if path.resolve() != path or not stat.S_ISDIR(info.st_mode) or stat.S_IMODE(info.st_mode) != 0o700 or info.st_uid != os.geteuid():
        raise ValueError('unsafe status directory')


def read_previous(path):
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, 'r') as stream:
            info = os.fstat(stream.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_size > 1024 or info.st_nlink != 1 or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o600:
                return None
            return json.load(stream)
    except (OSError, ValueError):
        return None


def record(job, boot, started, completed, code, previous):
    count = 0
    if code == 0 and 0 <= completed - started <= 45:
        count = 1
        keys = ['schema', 'job', 'boot_id', 'started_at', 'completed_at', 'exit_code', 'successful_runs', 'healthy']
        if isinstance(previous, dict) and list(previous) == keys and type(previous['schema']) is int and previous['schema'] == 1 and previous['job'] == job and previous['boot_id'] == boot:
            old_end = previous.get('completed_at')
            old_start = previous.get('started_at')
            old_count = previous.get('successful_runs')
            if type(old_start) is int and type(old_end) is int and 0 < old_start <= old_end <= started and old_end-old_start <= 45 and completed-old_end <= 90 and type(previous['exit_code']) is int and previous['exit_code'] == 0 and type(old_count) is int and old_count in (1, 2) and type(previous['healthy']) is bool and previous['healthy'] == (old_count == 2):
                count = 2
    return dict(schema=1, job=job, boot_id=boot, started_at=started, completed_at=completed,
                exit_code=code, successful_runs=count, healthy=count == 2)


def publish(directory, value):
    """Atomic current/previous rotation; fixed bounded metadata, no append log."""
    previous = read_previous(directory / 'status.json')
    if previous is not None:
        write_receipt(directory, previous, 'previous.json')
    write_receipt(directory, value, 'status.json')


def write_receipt(directory, value, destination):
    # Copy the previous receipt first; never rename current out of existence.
    # Readers must see either complete current version without a missing-file gap.
    wire = json.dumps(value, separators=(',', ':')) + '\n'
    if len(wire) > 1024:
        raise ValueError('oversized status')
    name = directory / 'next.json'
    if name.exists() or name.is_symlink():
        info = name.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600:
            raise ValueError('unsafe pending status')
        name.unlink()  # Only the fixed interrupted write, under the held job lock.
    fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, 'w') as stream:
            os.fchmod(stream.fileno(), 0o600)
            stream.write(wire)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, directory / destination)
        directory_fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory_fd)
        finally:
            os.close(directory_fd)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def invoke(command):
    # Child output may contain app details: neither capture nor echo it.
    with subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL, start_new_session=True) as child:
        try:
            return child.wait(timeout=40)
        except subprocess.TimeoutExpired:
            import signal
            os.killpg(child.pid, signal.SIGKILL)
            child.wait()
            return 124


def run(job, root=ROOT, execute=invoke, clock=time.time, boot=None):
    if job not in COMMANDS:
        raise ValueError('unknown job')
    if root.resolve() != root or root.is_symlink():
        raise ValueError('unsafe status root')
    directory = root / job
    private_directory(directory)
    fd = os.open(directory / 'run.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        info = os.fstat(lock.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o600:
            raise ValueError('unsafe lock')
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 75  # Do not overwrite another live run's evidence.
        boot = boot if boot is not None else Path('/proc/sys/kernel/random/boot_id').read_text().strip()
        previous = read_previous(directory / 'status.json')
        started = int(clock())
        # Keep the last completed receipt during normal execution. Invalidating
        # every minute would make native polling disconnect healthy sessions.
        # Missing/old evidence remains unavailable; interrupted work ages out.
        try:
            code = execute(COMMANDS[job])
        except (OSError, ValueError):
            code = 127
        if type(code) is not int:
            code = 127
        completed = int(clock())
        result = record(job, boot, started, completed, code, previous)
        publish(directory, result)
        # Journal only health transitions, not every minute; receipt remains current.
        if not isinstance(previous, dict) or previous.get('healthy') != result['healthy']:
            print(json.dumps({'job': job, 'healthy': result['healthy'], 'exit_code': code}))
        return code if code != 0 else (0 if result['healthy'] else 1)


if __name__ == '__main__':
    try:
        if len(sys.argv) != 2:
            raise ValueError('one fixed job required')
        sys.exit(run(sys.argv[1]))
    except (OSError, ValueError):
        print('desktop cleanup runner unavailable', file=sys.stderr)
        sys.exit(1)
