#!/usr/bin/python3
"""Fixed local prune runner. No network, credentials, application payloads or notifications."""
import errno
import fcntl
import grp
import json
import os
from pathlib import Path
import pwd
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
    """The stored ACL of an open descriptor (or a fixed path, never followed), or None when base-only.
    A filesystem without POSIX ACL support stores none, so its mode bits are the whole permission."""
    try:
        if isinstance(target, int):
            return os.getxattr(target, name)
        return os.getxattr(target, name, follow_symlinks=False)
    except OSError as error:
        if error.errno in (errno.ENODATA, errno.EOPNOTSUPP):
            return None
        raise


def same(left, right):
    """Physical identity: enough for a directory, whose size and times rotation legitimately changes."""
    return (left.st_dev, left.st_ino, left.st_mode, left.st_uid, left.st_gid, left.st_nlink) == (right.st_dev, right.st_ino, right.st_mode, right.st_uid, right.st_gid, right.st_nlink)


def same_leaf(left, right):
    """A read regular leaf must also keep its size and times, so a read-time mutation is detected."""
    return same(left, right) and (left.st_size, left.st_mtime_ns, left.st_ctime_ns) == (right.st_size, right.st_mtime_ns, right.st_ctime_ns)


def unique_keys(pairs):
    """json.loads object hook: a duplicate key, escaped or not, refuses instead of silently last-winning."""
    keys = [key for key, _ in pairs]
    if len(set(keys)) != len(keys):
        raise ValueError('duplicate key')
    return dict(pairs)


def parse_identities(wire):
    """Validate the record bytes only, with no account or other live lookup: legacy is exactly www-data
    33/33 for both apps; isolated is each fixed account name with a planned non-root, non-33 pair, distinct
    between apps; one mode for both. Isolated pairs stay planned data until accounts_match() proves them."""
    if not 0 < len(wire) <= 4096:
        raise ValueError('malformed identity selector')
    record = json.loads(wire.decode('utf-8'), object_pairs_hook=unique_keys)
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
            valid = entry['user'] == entry['group'] == account and 0 < entry['uid'] != 33 and 0 < entry['gid'] != 33
        else:
            valid = False
        if not valid:
            raise ValueError('malformed identity selector')
        selected[app] = (entry['mode'], entry['uid'], entry['gid'])
    modes = {mode for mode, _, _ in selected.values()}
    if len(modes) != 1 or ('isolated' in modes and (selected['milepost'][1] == selected['safeharbor'][1] or selected['milepost'][2] == selected['safeharbor'][2])):
        raise ValueError('malformed identity selector')
    return {'mode': modes.pop(), **{app: (uid, gid) for app, (_, uid, gid) in selected.items()}}


def accounts_match(identities):
    """Actual account proof for an already-parsed record: each isolated fixed account resolves to exactly
    its recorded primary pair, and its group to that GID. Legacy needs no lookup. NSS never selects a mode
    or an owner and supplies no fallback; an absent account refuses."""
    if identities['mode'] == 'legacy':
        return
    for app, account in ACCOUNTS.items():
        try:
            user, group = pwd.getpwnam(account), grp.getgrnam(account)
        except KeyError:
            raise ValueError('selected account unavailable') from None
        if (user.pw_uid, user.pw_gid, group.gr_gid) != (identities[app][0], identities[app][1], identities[app][1]):
            raise ValueError('selected account mismatch')


def acl_entries(raw):
    """Decode a stored ACL xattr into (tag, perm, id) entries; malformed bytes refuse."""
    if raw is None or len(raw) < 4 or (len(raw) - 4) % 8 or struct.unpack_from('<I', raw)[0] != 2:
        raise ValueError('malformed ACL')
    return [struct.unpack_from('<HHI', raw, offset) for offset in range(4, len(raw), 8)]


def top_acl_allowed(raw, selected):
    """Root's /etc/8west policy: exact base entries, every selected app UID exactly --x, and any further
    root-installed numeric named-user read/traverse grant (r--, --x or r-x). Never write or a named group."""
    entries = acl_entries(raw)
    if len(entries) < 5 or entries[0] != (USER_OBJ, 7, NO_ID) or entries[-3:] != [(GROUP_OBJ, 5, NO_ID), (MASK, 5, NO_ID), (OTHER, 0, NO_ID)]:
        return False
    named, last = {}, 0
    for tag, perm, uid in entries[1:-3]:
        if tag != USER or perm not in (4, 1, 5) or not last < uid < NO_ID:
            return False
        named[uid], last = perm, uid
    return all(named.get(uid) == 1 for uid in selected)


def selected_identities():
    """Read the fixed root-owned record through one verified descriptor. The fixed chain /, /etc,
    /etc/8west, /etc/8west/php is physical, root-owned, not group/other writable and has no default ACL;
    / , /etc and php/ are base-only; /etc/8west is root:root 0750 under root's policy (top_acl_allowed);
    the leaf is root:root 0644 base-only and unchanged across the read on its descriptor and its name.
    A trusted-root-namespace, serialized-transition assumption, not a malicious-root ABA proof."""
    top, php = SELECTOR.parent.parent, SELECTOR.parent
    chain = (Path('/'), Path('/etc'), top, php)
    before = {path: os.lstat(path) for path in (*chain, SELECTOR)}
    for path in chain:
        info = before[path]
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022 or extended_acl(path, DEFAULT_ACL) is not None:
            raise ValueError('unsafe identity selector')
    for path, mode in ((top, 0o750), (php, 0o755)):
        if stat.S_IMODE(before[path].st_mode) != mode or before[path].st_gid != 0:
            raise ValueError('unsafe identity selector')
    fd = os.open(SELECTOR, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or not same_leaf(info, before[SELECTOR]) or stat.S_IMODE(info.st_mode) != 0o644 or info.st_uid != 0 or info.st_gid != 0 or info.st_nlink != 1 or not 0 < info.st_size <= 4096 or extended_acl(fd) is not None:
            raise ValueError('unsafe identity selector')
        wire = stream.read(4097)
        if len(wire) != info.st_size or not same_leaf(os.fstat(fd), info) or not same_leaf(os.lstat(SELECTOR), info):
            raise ValueError('unsafe identity selector')
    identities = parse_identities(wire)
    accounts_match(identities)
    if any(extended_acl(path) is not None for path in (Path('/'), Path('/etc'), php)) or not top_acl_allowed(extended_acl(top), {identities[app][0] for app in ACCOUNTS}):
        raise ValueError('unsafe identity selector')
    if any(not same(os.lstat(path), before[path]) for path in chain) or not same_leaf(os.lstat(SELECTOR), before[SELECTOR]):
        raise ValueError('unsafe identity selector')
    return identities


def exact_root():
    """The fixed shared root is exactly physical root:root 0755 with no access or default ACL. Checked by
    the real CLI entry before and after a run; hermetic fixtures pass their own root to run()."""
    info = os.lstat(ROOT)
    if ROOT.resolve() != ROOT or not stat.S_ISDIR(info.st_mode) or stat.S_IMODE(info.st_mode) != 0o755 or (info.st_uid, info.st_gid) != (0, 0) or extended_acl(ROOT) is not None or extended_acl(ROOT, DEFAULT_ACL) is not None or not same(os.lstat(ROOT), info):
        raise ValueError('unsafe status root')
    return info


def private_directory(path, owner, peer=None):
    """The job's own directory carries exactly its selected pair: legacy 0700 with no access or default ACL;
    isolated 0710 where the peer may traverse to the one known receipt, never list or write. Returns its
    physical identity for the after-run comparison."""
    info = path.lstat()
    mode = 0o700 if peer is None else 0o710
    if path.resolve() != path or not stat.S_ISDIR(info.st_mode) or stat.S_IMODE(info.st_mode) != mode or (info.st_uid, info.st_gid) != owner:
        raise ValueError('unsafe status directory')
    if extended_acl(path) != (None if peer is None else peer_acl(7, peer, 1)) or extended_acl(path, DEFAULT_ACL) is not None or not same(path.lstat(), info):
        raise ValueError('unsafe status directory')
    return info


def read_previous(path, owner, peer=None):
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, 'rb') as stream:
            info = os.fstat(stream.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_size > 1024 or info.st_nlink != 1 or (info.st_uid, info.st_gid) != owner or stat.S_IMODE(info.st_mode) != (0o600 if peer is None else 0o640):
                return None
            if extended_acl(stream.fileno()) != (None if peer is None else peer_acl(6, peer, 4)):
                return None
            wire = stream.read(1025)
            # The same descriptor and the current name must both still be this exact, unchanged leaf.
            if len(wire) != info.st_size or not same_leaf(os.fstat(stream.fileno()), info) or not same_leaf(path.lstat(), info):
                return None
            return json.loads(wire)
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


def publish(directory, value, owner, peer=None):
    """Atomic current/previous rotation; fixed bounded metadata, no append log."""
    previous = read_previous(directory / 'status.json', owner, peer)
    if previous is not None:
        write_receipt(directory, previous, 'previous.json', owner, peer)
    write_receipt(directory, value, 'status.json', owner, peer, None if peer is None else peer_acl(6, peer, 4))


def discard_pending(name, owner, peer):
    """Remove only this job's own interrupted write: a private file, or the exact isolated status shape."""
    if peer is None:
        info = name.lstat()
        if not stat.S_ISREG(info.st_mode) or (info.st_uid, info.st_gid) != owner or info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600:
            raise ValueError('unsafe pending status')
        name.unlink()  # Only the fixed interrupted write, under the held job lock.
        return
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        shape = (stat.S_IMODE(info.st_mode), extended_acl(fd))
        if not stat.S_ISREG(info.st_mode) or not same(name.lstat(), info) or (info.st_uid, info.st_gid) != owner or info.st_nlink != 1 or shape not in ((0o600, None), (0o640, peer_acl(6, peer, 4))):
            raise ValueError('unsafe pending status')
    finally:
        os.close(fd)
    if not same(name.lstat(), info):
        raise ValueError('unsafe pending status')
    name.unlink()  # Only the fixed interrupted write, under the held job lock.


def write_receipt(directory, value, destination, owner, peer=None, acl=None):
    # Copy the previous receipt first; never rename current out of existence.
    # Readers must see either complete current version without a missing-file gap.
    wire = json.dumps(value, separators=(',', ':')) + '\n'
    if len(wire) > 1024:
        raise ValueError('oversized status')
    name = directory / 'next.json'
    if name.exists() or name.is_symlink():
        discard_pending(name, owner, peer)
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
    owner = identities[job]
    if (os.geteuid(), os.getegid()) != owner:
        raise ValueError('selected identity mismatch')
    peer = identities[PEERS[job]][0] if identities['mode'] == 'isolated' else None
    if root.resolve() != root or root.is_symlink():
        raise ValueError('unsafe status root')
    directory = root / job
    before = private_directory(directory, owner, peer)
    fd = os.open(directory / 'run.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    with os.fdopen(fd, 'r+') as lock:
        info = os.fstat(lock.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or (info.st_uid, info.st_gid) != owner or stat.S_IMODE(info.st_mode) != 0o600 or extended_acl(lock.fileno()) is not None:
            raise ValueError('unsafe lock')
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 75  # Do not overwrite another live run's evidence.
        boot = boot if boot is not None else Path('/proc/sys/kernel/random/boot_id').read_text().strip()
        previous = read_previous(directory / 'status.json', owner, peer)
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
        publish(directory, result, owner, peer)
        # Journal only health transitions, not every minute; receipt remains current.
        if not isinstance(previous, dict) or previous.get('healthy') != result['healthy']:
            print(json.dumps({'job': job, 'healthy': result['healthy'], 'exit_code': code}))
    # Rotation changes the directory's size and times, never its physical identity, owner pair or ACL.
    if not same(private_directory(directory, owner, peer), before):
        raise ValueError('unsafe status directory')
    return code if code != 0 else (0 if result['healthy'] else 1)


if __name__ == '__main__':
    try:
        if len(sys.argv) != 2:
            raise ValueError('one fixed job required')
        # Only the real fixed entry establishes the trusted root namespace, before and after the run.
        root = exact_root()
        code = run(sys.argv[1])
        if not same(exact_root(), root):
            raise ValueError('unsafe status root')
        sys.exit(code)
    except (OSError, ValueError):
        print('desktop cleanup runner unavailable', file=sys.stderr)
        sys.exit(1)
