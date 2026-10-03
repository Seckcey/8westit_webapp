#!/usr/bin/env python3
"""Lossless retention for historical Milepost SQL backups. Dry-run unless --apply."""
import argparse
import contextlib
import datetime as dt
import fcntl
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import stat
import subprocess
import tempfile
import time
import uuid

HOST = 'ip-172-31-31-195'
DATA = Path('/srv/8west')
DATA_UUID = 'a40f622c-e1cc-4fa7-aa69-7540f492340b'
STATE = DATA / 'apps/milepost/deploy-state'
BACKUPS = STATE / 'backups'
CURRENT = STATE / 'current.sha'
DEPLOY_LOCK = BACKUPS / '.mp-deploy.lock'
RELEASE_LOCK = Path('/run/lock/8west-customer-orders-release.lock')
AUDIT = DATA / 'ops/milepost-backup-compression'
WEEK = 7 * 86400
MIN_SIZE = 50 * 1024 * 1024
MAX_SIZE = 2 * 1024 * 1024 * 1024
RESERVE = 1024 * 1024 * 1024
MAX_FILES = 10
NAME = re.compile(r'milepost-dbbackup-(\d{8}T\d{6}Z)-([0-9a-f]{40})\.sql(\.gz)?\Z')


class LockBusy(RuntimeError):
    """Expected cooperative contention, not permission to remove the other owner's lock."""


def secure_directory(path):
    """Approved roots must be real directories all the way to /, never redirected links."""
    for item in [path, *path.parents]:
        info = item.lstat()
        if not stat.S_ISDIR(info.st_mode) or stat.S_ISLNK(info.st_mode):
            raise RuntimeError('directory identity refused: ' + str(item))
    return path.stat()


def regular(path):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise RuntimeError('non-regular or linked backup refused: ' + path.name)
    return info


def identity(info):
    return (info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns,
            info.st_uid, info.st_gid, stat.S_IMODE(info.st_mode), info.st_nlink)


def current_sha():
    regular(CURRENT)
    with os.fdopen(os.open(CURRENT, os.O_RDONLY | os.O_NOFOLLOW), 'r') as source:
        value = source.read(100).strip()
    if not re.fullmatch('[0-9a-f]{40}', value):
        raise RuntimeError('invalid current release marker')
    return value


def verify_host():
    if socket.gethostname() != HOST:
        raise RuntimeError('unexpected host')
    volume = subprocess.check_output(['findmnt', '-n', '-o', 'UUID', '--target', str(DATA)], text=True).strip()
    if volume != DATA_UUID:
        raise RuntimeError('unexpected data filesystem')
    for path in [DATA, STATE, BACKUPS]:
        secure_directory(path)
    if BACKUPS.stat().st_dev != DATA.stat().st_dev:
        raise RuntimeError('backup directory is on another filesystem')


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


@contextlib.contextmanager
def locks():
    """Use the release flock and the receiver's mkdir+owner protocol; never clear stale locks."""
    expected = regular(RELEASE_LOCK)
    fd = os.open(RELEASE_LOCK, os.O_RDWR | os.O_NOFOLLOW)
    try:
        if (os.fstat(fd).st_dev, os.fstat(fd).st_ino) != (expected.st_dev, expected.st_ino):
            raise RuntimeError('release lock changed')
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as error:
            present = regular(RELEASE_LOCK)
            if (present.st_dev, present.st_ino) != (expected.st_dev, expected.st_ino):
                raise RuntimeError('release lock changed') from error
            raise LockBusy('release lock occupied; no compression') from error
        if RELEASE_LOCK.is_symlink() or RELEASE_LOCK.stat().st_ino != expected.st_ino:
            raise RuntimeError('release lock changed')
        try:
            DEPLOY_LOCK.mkdir(mode=0o700)
        except FileExistsError as error:
            occupied = secure_directory(DEPLOY_LOCK)
            marker = DEPLOY_LOCK / 'owner'
            info = regular(marker)
            if info.st_size > 256:
                raise RuntimeError('unexpected deployment lock owner')
            with os.fdopen(os.open(marker, os.O_RDONLY | os.O_NOFOLLOW), 'r') as source:
                token = source.read(257).strip()
            if not re.fullmatch(r'(lock-\d+-[0-9a-f]+|backup-compress-[0-9a-f]{32})', token):
                raise RuntimeError('unexpected deployment lock owner')
            present = secure_directory(DEPLOY_LOCK)
            if (present.st_dev, present.st_ino) != (occupied.st_dev, occupied.st_ino):
                raise RuntimeError('deployment lock changed')
            raise LockBusy('deployment lock occupied; no compression') from error
        lock_identity = DEPLOY_LOCK.stat()
        token = 'backup-compress-' + uuid.uuid4().hex
        owner = DEPLOY_LOCK / 'owner'
        try:
            with owner.open('x') as marker:
                os.fchmod(marker.fileno(), 0o600)
                marker.write(token + '\n')
                marker.flush()
                os.fsync(marker.fileno())
            yield
        finally:
            # Only our unchanged directory/token may be released. Unexpected state is retained.
            if (DEPLOY_LOCK.is_dir() and not DEPLOY_LOCK.is_symlink()
                    and DEPLOY_LOCK.stat().st_ino == lock_identity.st_ino
                    and owner.is_file() and not owner.is_symlink()
                    and owner.read_text().strip() == token):
                owner.unlink()
                DEPLOY_LOCK.rmdir()
    finally:
        os.close(fd)


def recovery_references():
    """Protected migration verifiers still require their exact uncompressed SQL path."""
    protected = set()
    for pattern in ['milepost-migration-receipt-*.json', 'milepost-migration-intent-*.json']:
        for path in BACKUPS.glob(pattern):
            info = regular(path)
            if info.st_size > 65536:
                raise RuntimeError('oversized recovery evidence; manual review required')
            with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'r') as source:
                evidence = json.load(source)
            if not isinstance(evidence, dict):
                raise RuntimeError('unrecognized recovery evidence')
            backup = evidence.get('backupFile')
            if not isinstance(backup, str) or not NAME.fullmatch(backup) or backup.endswith('.gz'):
                raise RuntimeError('unrecognized recovery backup reference')
            protected.add(backup)
    return protected


def plan(now, release):
    if next(BACKUPS.glob('.compress-*'), None) is not None:
        raise RuntimeError('orphan compression temporary file requires manual review')
    referenced = recovery_references()
    rows = []
    for path in BACKUPS.iterdir():
        match = NAME.fullmatch(path.name)
        if not match:
            continue
        info = regular(path)  # an unexpected symlink/hardlink in the allowlist fails closed
        created = dt.datetime.strptime(match[1], '%Y%m%dT%H%M%SZ').replace(tzinfo=dt.timezone.utc).timestamp()
        rows.append((path, info, match, created))
    newest = sorted({(created, match[1], match[2]) for _, _, match, created in rows}, reverse=True)[:3]
    protected = {(stamp, sha) for _, stamp, sha in newest}
    candidates = []
    for path, info, match, created in sorted(rows, key=lambda row: (row[3], row[0].name)):
        if match[3] or match[2] == release or (match[1], match[2]) in protected or path.name in referenced:
            continue
        if now - max(created, info.st_mtime) < WEEK or not MIN_SIZE <= info.st_size <= MAX_SIZE:
            continue
        if path.with_suffix('.sql.gz').exists() or Path(str(path) + '.gz.manifest.json').exists():
            raise RuntimeError('existing compression output requires review: ' + path.name)
        candidates.append({'name': path.name, 'bytes': info.st_size, 'identity': identity(info)})
    return candidates[:MAX_FILES]


def hash_stream(source):
    digest = hashlib.sha256()
    size = 0
    for chunk in iter(lambda: source.read(1024 * 1024), b''):
        digest.update(chunk)
        size += len(chunk)
    return digest.hexdigest(), size


def verify_gzip(path):
    # Reading to EOF also validates gzip CRC and the trailer.
    with gzip.open(path, 'rb') as source:
        return hash_stream(source)


def write_exclusive_json(path, value):
    with path.open('x') as output:
        os.fchmod(output.fileno(), 0o600)
        json.dump(value, output, sort_keys=True, indent=2)
        output.write('\n')
        output.flush()
        os.fsync(output.fileno())
    sync_directory(path.parent)


def compress_one(candidate, release):
    match = NAME.fullmatch(candidate['name'])
    if not match or match[3] or candidate['name'] in recovery_references():
        raise RuntimeError('candidate is not an unreferenced SQL backup')
    path = BACKUPS / candidate['name']
    before = regular(path)
    if identity(before) != tuple(candidate['identity']) or current_sha() != release:
        raise RuntimeError('source or release changed before compression')
    space = os.statvfs(BACKUPS)
    if space.f_bavail * space.f_frsize < before.st_size + RESERVE:
        raise RuntimeError('insufficient room to verify compression while preserving original')
    dest = Path(str(path) + '.gz')
    manifest_path = Path(str(dest) + '.manifest.json')
    if dest.exists() or manifest_path.exists():
        raise RuntimeError('compression output already exists')
    temp_fd, temp_name = tempfile.mkstemp(prefix='.compress-', dir=BACKUPS)
    temp = Path(temp_name)
    try:
        with os.fdopen(temp_fd, 'wb') as output, os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'rb') as source:
            if identity(os.fstat(source.fileno())) != identity(before):
                raise RuntimeError('source changed while opening')
            digest = hashlib.sha256()
            with gzip.GzipFile(filename='', mode='wb', fileobj=output, mtime=0, compresslevel=6) as zipped:
                for chunk in iter(lambda: source.read(1024 * 1024), b''):
                    digest.update(chunk)
                    zipped.write(chunk)
            output.flush()
            os.fsync(output.fileno())
            original_hash = digest.hexdigest()
            if verify_gzip(temp) != (original_hash, before.st_size):
                raise RuntimeError('decompressed verification failed')
            source.seek(0)
            if hash_stream(source) != (original_hash, before.st_size) or identity(os.fstat(source.fileno())) != identity(before):
                raise RuntimeError('source changed while compressing')
            if temp.stat().st_size >= before.st_size:
                raise RuntimeError('compression saves no space; original preserved')
            os.fchown(output.fileno(), before.st_uid, before.st_gid)
            os.fchmod(output.fileno(), stat.S_IMODE(before.st_mode))
            os.utime(temp, ns=(before.st_atime_ns, before.st_mtime_ns))
            os.fsync(output.fileno())
        if identity(regular(path)) != identity(before) or current_sha() != release:
            raise RuntimeError('source or release changed before publication')
        with temp.open('rb') as compressed:
            compressed_hash, compressed_size = hash_stream(compressed)
        manifest = {'version': 1, 'host': HOST, 'verified_at': dt.datetime.now(dt.timezone.utc).isoformat(),
            'current_sha': release, 'original_name': path.name, 'original_sha256': original_hash,
            'original_bytes': before.st_size, 'uid': before.st_uid, 'gid': before.st_gid,
            'mode': oct(stat.S_IMODE(before.st_mode)), 'mtime_ns': before.st_mtime_ns,
            'compressed_name': dest.name, 'compressed_sha256': compressed_hash, 'compressed_bytes': compressed_size}
        # link() refuses collisions. Both original and verified gzip survive any interrupted
        # publication; a later run refuses that ambiguity instead of deleting either copy.
        os.link(temp, dest, follow_symlinks=False)
        temp.unlink()
        sync_directory(BACKUPS)
        write_exclusive_json(manifest_path, manifest)
        if identity(regular(path)) != identity(before) or current_sha() != release:
            raise RuntimeError('source or release changed; verified gzip and original both retained')
        path.unlink()
        sync_directory(BACKUPS)
        return manifest
    finally:
        if temp.exists():
            temp.unlink()


def run(apply=False):
    verify_host()
    try:
        with locks():
            return run_locked(apply)
    except LockBusy as error:
        result = {'apply': apply, 'skipped': str(error), 'compressed': []}
        print(json.dumps(result), flush=True)
        return result


def run_locked(apply):
    release = current_sha()
    candidates = plan(time.time(), release)
    result = {'apply': apply, 'current_sha': release, 'candidates': candidates, 'compressed': []}
    print(json.dumps({'apply': apply, 'current_sha': release,
                      'candidates': [{'name': c['name'], 'bytes': c['bytes']} for c in candidates]}), flush=True)
    if not apply:
        return result
    AUDIT.mkdir(mode=0o700, exist_ok=True)
    secure_directory(AUDIT)
    receipt = AUDIT / (dt.datetime.now(dt.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + uuid.uuid4().hex)
    write_exclusive_json(Path(str(receipt) + '.plan.json'), result)
    for candidate in candidates:
        manifest = compress_one(candidate, release)
        result['compressed'].append(manifest)
        print(json.dumps({'compressed': manifest['original_name'], 'saved_bytes': manifest['original_bytes'] - manifest['compressed_bytes']}), flush=True)
    write_exclusive_json(Path(str(receipt) + '.complete.json'), result)
    return result


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    run(args.apply)
