#!/usr/bin/env python3
"""Synthetic local files only; no production paths, Docker, database, or network calls."""
import contextlib
import datetime as dt
import fcntl
import gzip
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import tempfile
import types
import unittest
from unittest import mock

spec = importlib.util.spec_from_file_location('backup_compress', Path(__file__).parents[1] / 'milepost_backup_compress.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
NOW = dt.datetime(2026, 10, 3, tzinfo=dt.timezone.utc).timestamp()
CURRENT_SHA = 'a' * 40


class BackupCompressionTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='mp-backup-compression-test-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.backups = self.root / 'backups'
        self.backups.mkdir()
        self.current = self.root / 'current.sha'
        self.current.write_text(CURRENT_SHA + '\n')
        self.release_lock = self.root / 'release.lock'
        self.release_lock.touch(mode=0o600)
        self.patches = contextlib.ExitStack()
        self.addCleanup(self.patches.close)
        self.patches.enter_context(mock.patch.multiple(module, DATA=self.root, STATE=self.root, BACKUPS=self.backups,
            CURRENT=self.current, DEPLOY_LOCK=self.backups / '.mp-deploy.lock', RELEASE_LOCK=self.release_lock,
            AUDIT=self.root / 'audit', MIN_SIZE=1024, RESERVE=1024))
        self.payload = b'-- synthetic SQL fixture only\n' * 4096
        self.latest = [self.backup('202609' + str(day) + 'T000000Z', str(day % 10) * 40) for day in [20, 21, 22]]
        self.old = self.backup('20260810T000000Z', 'b' * 40)

    def backup(self, stamp, sha, payload=None):
        path = self.backups / ('milepost-dbbackup-' + stamp + '-' + sha + '.sql')
        path.write_bytes(self.payload if payload is None else payload)
        os.chmod(path, 0o640)
        when = dt.datetime.strptime(stamp, '%Y%m%dT%H%M%SZ').replace(tzinfo=dt.timezone.utc).timestamp()
        os.utime(path, (when, when))
        return path

    def candidate(self):
        rows = module.plan(NOW, CURRENT_SHA)
        self.assertEqual([row['name'] for row in rows], [self.old.name])
        return rows[0]

    def test_selection_preserves_latest_current_young_small_and_other_files(self):
        self.backup('20260811T000000Z', CURRENT_SHA)
        self.backup('20260812T000000Z', 'c' * 40, b'small')
        young = self.backup('20260813T000000Z', 'd' * 40)
        os.utime(young, (NOW, NOW))
        (self.backups / 'customer-database.sql').write_bytes(self.payload)
        self.candidate()

    def test_receipt_and_intent_references_stay_plaintext(self):
        for prefix in ['receipt', 'intent']:
            proof = self.backups / ('milepost-migration-' + prefix + '-fixture.json')
            proof.write_text(json.dumps({'backupFile': self.old.name}))
            self.assertEqual(module.plan(NOW, CURRENT_SHA), [])
            proof.unlink()
        self.candidate()

    def test_malformed_recovery_evidence_refuses(self):
        proof = self.backups / 'milepost-migration-receipt-fixture.json'
        for content in ['invalid', '{}', '[]', '{"backupFile":"../db.sql"}']:
            proof.write_text(content)
            with self.assertRaises((RuntimeError, ValueError)):
                module.plan(NOW, CURRENT_SHA)

    def test_dry_run_changes_no_backups_or_audit_and_releases_own_locks(self):
        before = {p.name: p.read_bytes() for p in self.backups.iterdir()}
        lock_inode = self.release_lock.stat().st_ino
        with mock.patch.object(module, 'verify_host'), mock.patch.object(module.time, 'time', return_value=NOW), contextlib.redirect_stdout(io.StringIO()):
            result = module.run()
        self.assertFalse(result['apply'])
        self.assertEqual(before, {p.name: p.read_bytes() for p in self.backups.iterdir()})
        self.assertFalse(module.AUDIT.exists())
        self.assertEqual(lock_inode, self.release_lock.stat().st_ino)

    def test_lossless_apply_preserves_metadata_and_writes_restore_manifest(self):
        before = self.old.stat()
        with mock.patch.object(module, 'verify_host'), mock.patch.object(module.time, 'time', return_value=NOW), contextlib.redirect_stdout(io.StringIO()):
            result = module.run(True)
        zipped = Path(str(self.old) + '.gz')
        self.assertFalse(self.old.exists())
        self.assertEqual(gzip.decompress(zipped.read_bytes()), self.payload)
        self.assertEqual((zipped.stat().st_uid, zipped.stat().st_gid, zipped.stat().st_mode, zipped.stat().st_mtime_ns),
                         (before.st_uid, before.st_gid, before.st_mode, before.st_mtime_ns))
        proof = json.loads(Path(str(zipped) + '.manifest.json').read_text())
        self.assertEqual(proof['original_sha256'], hashlib.sha256(self.payload).hexdigest())
        self.assertEqual(proof['compressed_sha256'], hashlib.sha256(zipped.read_bytes()).hexdigest())
        self.assertEqual(proof['original_bytes'], len(self.payload))
        self.assertEqual(len(result['compressed']), 1)
        self.assertEqual(len(list(module.AUDIT.glob('*.complete.json'))), 1)
        self.assertTrue(all(p.is_file() for p in self.latest))

    def test_host_and_volume_mismatch_refuse(self):
        with mock.patch.object(module.socket, 'gethostname', return_value='another-host'), mock.patch.object(module.subprocess, 'check_output') as command:
            with self.assertRaisesRegex(RuntimeError, 'host'):
                module.verify_host()
            command.assert_not_called()
        with mock.patch.object(module.socket, 'gethostname', return_value=module.HOST), mock.patch.object(module.subprocess, 'check_output', return_value='different-uuid'):
            with self.assertRaisesRegex(RuntimeError, 'filesystem'):
                module.verify_host()

    def test_symlink_hardlink_and_redirected_directory_refuse(self):
        self.old.unlink()
        self.old.symlink_to(self.latest[0])
        with self.assertRaises(RuntimeError): module.plan(NOW, CURRENT_SHA)
        self.old.unlink()
        os.link(self.latest[0], self.old)
        with self.assertRaises(RuntimeError): module.plan(NOW, CURRENT_SHA)
        redirected = self.root / 'redirect'
        redirected.symlink_to(self.backups, target_is_directory=True)
        with self.assertRaises(RuntimeError): module.secure_directory(redirected)

    def test_deployment_and_release_contention_preserve_foreign_locks(self):
        module.DEPLOY_LOCK.mkdir()
        marker = module.DEPLOY_LOCK / 'owner'
        marker.write_text('lock-1234-abcdef')
        with self.assertRaises(module.LockBusy):
            with module.locks(): self.fail('must not acquire busy deployment lock')
        with mock.patch.object(module, 'verify_host'), contextlib.redirect_stdout(io.StringIO()):
            result = module.run(True)
        self.assertIn('deployment lock occupied', result['skipped'])
        self.assertEqual(marker.read_text(), 'lock-1234-abcdef')
        self.assertFalse(module.AUDIT.exists())
        self.assertTrue(self.old.is_file())
        marker.unlink(); module.DEPLOY_LOCK.rmdir()
        with self.release_lock.open('r+') as held:
            fcntl.flock(held, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(module.LockBusy):
                with module.locks(): self.fail('must not acquire busy release lock')
            with mock.patch.object(module, 'verify_host'), contextlib.redirect_stdout(io.StringIO()):
                result = module.run(True)
            self.assertIn('release lock occupied', result['skipped'])
            self.assertTrue(self.old.is_file())
            self.assertFalse(module.DEPLOY_LOCK.exists())
            self.assertFalse(module.AUDIT.exists())

    def test_unrecognized_lock_and_orphan_temp_remain_failures(self):
        module.DEPLOY_LOCK.mkdir()
        marker = module.DEPLOY_LOCK / 'owner'
        marker.write_text('unexpected-owner')
        with mock.patch.object(module, 'verify_host'), self.assertRaisesRegex(RuntimeError, 'unexpected'):
            module.run(True)
        self.assertEqual(marker.read_text(), 'unexpected-owner')
        marker.unlink(); module.DEPLOY_LOCK.rmdir()
        orphan = self.backups / '.compress-interrupted'
        orphan.write_bytes(b'partial output')
        with self.assertRaisesRegex(RuntimeError, 'orphan'):
            module.plan(NOW, CURRENT_SHA)
        self.assertEqual(orphan.read_bytes(), b'partial output')

    def test_changed_owner_is_not_released(self):
        with module.locks():
            (module.DEPLOY_LOCK / 'owner').write_text('new-owner')
        self.assertEqual((module.DEPLOY_LOCK / 'owner').read_text(), 'new-owner')

    def test_insufficient_space_and_collision_keep_original(self):
        candidate = self.candidate()
        with mock.patch.object(module.os, 'statvfs', return_value=types.SimpleNamespace(f_bavail=1, f_frsize=1)):
            with self.assertRaisesRegex(RuntimeError, 'room'): module.compress_one(candidate, CURRENT_SHA)
        Path(str(self.old) + '.gz').write_bytes(b'existing')
        with self.assertRaisesRegex(RuntimeError, 'exists'): module.compress_one(candidate, CURRENT_SHA)
        self.assertEqual(self.old.read_bytes(), self.payload)

    def test_corrupt_gzip_or_source_change_never_removes_original(self):
        candidate = self.candidate()
        with mock.patch.object(module, 'verify_gzip', return_value=('wrong', 1)):
            with self.assertRaisesRegex(RuntimeError, 'verification'): module.compress_one(candidate, CURRENT_SHA)
        self.assertEqual(self.old.read_bytes(), self.payload)
        verify = module.verify_gzip
        def change_source(path):
            result = verify(path)
            self.old.write_bytes(b'changed')
            return result
        with mock.patch.object(module, 'verify_gzip', side_effect=change_source):
            with self.assertRaisesRegex(RuntimeError, 'changed'): module.compress_one(candidate, CURRENT_SHA)
        self.assertEqual(self.old.read_bytes(), b'changed')
        self.assertFalse(Path(str(self.old) + '.gz').exists())
        self.assertEqual(list(self.backups.glob('.compress-*')), [])

    def test_release_change_and_failed_manifest_preserve_original(self):
        candidate = self.candidate()
        verify = module.verify_gzip
        def change_release(path):
            result = verify(path)
            self.current.write_text('f' * 40)
            return result
        with mock.patch.object(module, 'verify_gzip', side_effect=change_release):
            with self.assertRaisesRegex(RuntimeError, 'release changed'): module.compress_one(candidate, CURRENT_SHA)
        self.assertTrue(self.old.exists())
        self.current.write_text(CURRENT_SHA)
        with mock.patch.object(module, 'write_exclusive_json', side_effect=OSError('fixture failure')):
            with self.assertRaises(OSError): module.compress_one(candidate, CURRENT_SHA)
        self.assertEqual(self.old.read_bytes(), self.payload)
        self.assertEqual(gzip.decompress(Path(str(self.old) + '.gz').read_bytes()), self.payload)
        with self.assertRaises(RuntimeError): module.plan(NOW, CURRENT_SHA)


if __name__ == '__main__':
    unittest.main(verbosity=2)
