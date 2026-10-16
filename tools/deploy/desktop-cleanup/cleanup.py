#!/usr/bin/python3
"""Fixed local prune runner. No network, credentials, application payloads or notifications."""
import errno
import fcntl
import grp
import json
import os
from pathlib import Path
import pwd
import re
import stat
import struct
import subprocess
import sys
import time

ROOT = Path('/run/8west-desktop-cleanup')
COMMANDS = {
    'milepost': ('/usr/bin/php', '/srv/8west/apps/milepost/current/cron/desktop_transient_prune.php'),
    'safeharbor': ('/usr/bin/php', '/srv/8west/apps/safeharbor/current/cron/desktop_sessions_prune.php'),
}
PEERS = {'milepost': 'safeharbor', 'safeharbor': 'milepost'}
# Fixed non-secret selector; ID's carrier installs and reverts it. Never inferred from accounts or files.
SELECTOR = Path('/etc/8west/php/runtime-identities.json')
SCHEMA = '8west-selected-runtime-identities-v1'
ACCOUNTS = {'milepost': 'eightwest-milepost', 'safeharbor': 'eightwest-safeharbor'}
ACCESS_ACL = 'system.posix_acl_access'
DEFAULT_ACL = 'system.posix_acl_default'
# Linux POSIX ACL xattr version 2: (tag, perm, id) entries in canonical order; base entries carry no id.
USER_OBJ, USER, GROUP_OBJ, MASK, OTHER, NO_ID = 0x01, 0x02, 0x04, 0x10, 0x20, 0xFFFFFFFF


def acl_bytes(owner, named, group, mask, other):
    entries = [(USER_OBJ, owner, NO_ID)] + [(USER, perm, uid) for uid, perm in sorted(named)]
    entries += [(GROUP_OBJ, group, NO_ID)] + ([(MASK, mask, NO_ID)] if named else []) + [(OTHER, other, NO_ID)]
    return struct.pack('<I', 2) + b''.join(struct.pack('<HHI', *entry) for entry in entries)


def peer_acl(owner, peer, grant):
    """Exactly the owner and one named peer grant; no group or other access, mask equal to the grant."""
    return acl_bytes(owner, [(peer, grant)], 0, grant, 0)


def extended_acl(target, name=ACCESS_ACL):
    """The stored ACL of an open descriptor (or a fixed path, never followed), or None when base-only."""
    try:
        if isinstance(target, int):
            return os.getxattr(target, name)
        return os.getxattr(target, name, follow_symlinks=False)
    except OSError as error:
        if error.errno == errno.ENODATA:
            return None
        raise


def same(left, right):
    return (left.st_dev, left.st_ino, left.st_mode, left.st_uid, left.st_gid, left.st_nlink) == (right.st_dev, right.st_ino, right.st_mode, right.st_uid, right.st_gid, right.st_nlink)


def parse_identities(wire):
    """Validate the record bytes: legacy is exactly www-data 33/33 for both apps; isolated is each fixed
    account's actual resolved non-root, non-33 primary pair, distinct between apps; one mode for both."""
    if not 0 < len(wire) <= 4096 or len(re.findall(rb'"[a-z_]+"\s*:', wire)) != 14:
        raise ValueError('malformed identity selector')
    record = json.loads(wire.decode('utf-8'))
    if not isinstance(record, dict) or sorted(record) != ['apps', 'schema'] or record['schema'] != SCHEMA or not isinstance(record['apps'], dict) or sorted(record['apps']) != sorted(ACCOUNTS):
        raise ValueError('malformed identity selector')
    selected = {}
    for app, account in ACCOUNTS.items():
        entry = record['apps'][app]
        if not isinstance(entry, dict) or sorted(entry) != ['gid', 'group', 'mode', 'uid', 'user'] or type(entry['uid']) is not int or type(entry['gid']) is not int:
            raise ValueError('malformed identity selector')
        if entry['mode'] == 'legacy':
            valid = (entry['user'], entry['group'], entry['uid'], entry['gid']) == ('www-data', 'www-data', 33, 33)
        elif entry['mode'] == 'isolated':
            try:
                user, group = pwd.getpwnam(account), grp.getgrnam(account)
            except KeyError:
                raise ValueError('selected account unavailable') from None
            valid = entry['user'] == entry['group'] == account and 0 < entry['uid'] != 33 and 0 < entry['gid'] != 33 and (user.pw_uid, user.pw_gid, group.gr_gid) == (entry['uid'], entry['gid'], entry['gid'])
        else:
            valid = False
        if not valid:
            raise ValueError('malformed identity selector')
        selected[app] = (entry['mode'], entry['uid'], entry['gid'])
    modes = {mode for mode, _, _ in selected.values()}
    if len(modes) != 1 or ('isolated' in modes and (selected['milepost'][1] == selected['safeharbor'][1] or selected['milepost'][2] == selected['safeharbor'][2])):
        raise ValueError('malformed identity selector')
    return {'mode': modes.pop(), **{app: (uid, gid) for app, (_, uid, gid) in selected.items()}}


def selected_identities():
    """Read the fixed root-owned record through one verified descriptor. /etc/8west is root:root 0750
    with exactly one named --x traversal entry per selected UID; php/ and the leaf are base-only."""
    top, php = SELECTOR.parent.parent, SELECTOR.parent
    before = {path: os.lstat(path) for path in (top, php, SELECTOR)}
    for path, mode in ((top, 0o750), (php, 0o755)):
        info = before[path]
        if not stat.S_ISDIR(info.st_mode) or stat.S_IMODE(info.st_mode) != mode or info.st_uid != 0 or info.st_gid != 0 or extended_acl(path, DEFAULT_ACL) is not None:
            raise ValueError('unsafe identity selector')
    fd = os.open(SELECTOR, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or not same(info, before[SELECTOR]) or stat.S_IMODE(info.st_mode) != 0o644 or info.st_uid != 0 or info.st_gid != 0 or info.st_nlink != 1 or not 0 < info.st_size <= 4096 or extended_acl(fd) is not None:
            raise ValueError('unsafe identity selector')
        wire = stream.read(4097)
        if len(wire) != info.st_size or not same(os.fstat(fd), info):
            raise ValueError('unsafe identity selector')
    identities = parse_identities(wire)
    named = {(identities[app][0], 1) for app in ACCOUNTS}
    if extended_acl(top) != acl_bytes(7, named, 5, 5, 0) or extended_acl(php) is not None:
        raise ValueError('unsafe identity selector')
    if any(not same(os.lstat(path), info) for path, info in before.items()):
        raise ValueError('unsafe identity selector')
    return identities


def private_directory(path, peer=None):
    info = path.lstat()
    mode = 0o700 if peer is None else 0o710
    if path.resolve() != path or not stat.S_ISDIR(info.st_mode) or stat.S_IMODE(info.st_mode) != mode or info.st_uid != os.geteuid():
        raise ValueError('unsafe status directory')
    # Isolated: the peer may traverse to the one known receipt, never list or write.
    if peer is not None and (extended_acl(path) != peer_acl(7, peer, 1) or extended_acl(path, DEFAULT_ACL) is not None or not same(path.lstat(), info)):
        raise ValueError('unsafe status directory')


def read_previous(path, peer=None):
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, 'r') as stream:
            info = os.fstat(stream.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_size > 1024 or info.st_nlink != 1 or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != (0o600 if peer is None else 0o640):
                return None
            if peer is not None and extended_acl(stream.fileno()) != peer_acl(6, peer, 4):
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


def publish(directory, value, peer=None):
    """Atomic current/previous rotation; fixed bounded metadata, no append log."""
    previous = read_previous(directory / 'status.json', peer)
    if previous is not None:
        write_receipt(directory, previous, 'previous.json', peer)
    write_receipt(directory, value, 'status.json', peer, None if peer is None else peer_acl(6, peer, 4))


def discard_pending(name, peer):
    """Remove only this job's own interrupted write: a private file, or the exact isolated status shape."""
    if peer is None:
        info = name.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600:
            raise ValueError('unsafe pending status')
        name.unlink()  # Only the fixed interrupted write, under the held job lock.
        return
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        shape = (stat.S_IMODE(info.st_mode), extended_acl(fd))
        if not stat.S_ISREG(info.st_mode) or not same(name.lstat(), info) or info.st_uid != os.geteuid() or info.st_nlink != 1 or shape not in ((0o600, None), (0o640, peer_acl(6, peer, 4))):
            raise ValueError('unsafe pending status')
    finally:
        os.close(fd)
    if not same(name.lstat(), info):
        raise ValueError('unsafe pending status')
    name.unlink()  # Only the fixed interrupted write, under the held job lock.


def write_receipt(directory, value, destination, peer=None, acl=None):
    # Copy the previous receipt first; never rename current out of existence.
    # Readers must see either complete current version without a missing-file gap.
    wire = json.dumps(value, separators=(',', ':')) + '\n'
    if len(wire) > 1024:
        raise ValueError('oversized status')
    name = directory / 'next.json'
    if name.exists() or name.is_symlink():
        discard_pending(name, peer)
    fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, 'w') as stream:
            os.fchmod(stream.fileno(), 0o600)
            stream.write(wire)
            stream.flush()
            os.fsync(stream.fileno())
            if acl is not None:
                # Only complete, durable content becomes peer-readable, and only before the rename.
                os.setxattr(stream.fileno(), ACCESS_ACL, acl)
                if extended_acl(stream.fileno()) != acl or stat.S_IMODE(os.fstat(stream.fileno()).st_mode) != 0o640:
                    raise ValueError('peer status ACL refused')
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


def run(job, root=ROOT, execute=invoke, clock=time.time, boot=None, identities=None):
    if job not in COMMANDS:
        raise ValueError('unknown job')
    # Validate this job's own selected identity before touching its status directory.
    identities = identities if identities is not None else selected_identities()
    if (os.geteuid(), os.getegid()) != identities[job]:
        raise ValueError('selected identity mismatch')
    peer = identities[PEERS[job]][0] if identities['mode'] == 'isolated' else None
    if root.resolve() != root or root.is_symlink():
        raise ValueError('unsafe status root')
    directory = root / job
    private_directory(directory, peer)
    fd = os.open(directory / 'run.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        info = os.fstat(lock.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o600 or (peer is not None and extended_acl(lock.fileno()) is not None):
            raise ValueError('unsafe lock')
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 75  # Do not overwrite another live run's evidence.
        boot = boot if boot is not None else Path('/proc/sys/kernel/random/boot_id').read_text().strip()
        previous = read_previous(directory / 'status.json', peer)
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
        publish(directory, result, peer)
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
