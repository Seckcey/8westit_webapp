import fcntl
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

spec = importlib.util.spec_from_file_location('cleanup', Path(__file__).with_name('cleanup.py'))
c = importlib.util.module_from_spec(spec)
spec.loader.exec_module(c)
BOOT = '12345678-1234-1234-1234-123456789abc'
# Already-validated selections for hermetic runs; production reads only the fixed protected record.
OWN = (os.geteuid(), os.getegid())
LEGACY = {'mode': 'legacy', 'milepost': OWN, 'safeharbor': OWN}
PEER = os.geteuid() + 1
ISOLATED = {'mode': 'isolated', 'milepost': OWN, 'safeharbor': (PEER, os.getegid() + 1)}
SELECTOR = {'schema': c.SCHEMA, 'apps': {app: {'mode': 'legacy', 'user': 'www-data', 'group': 'www-data', 'uid': 33, 'gid': 33} for app in ('milepost', 'safeharbor')}}


class CleanupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        for job in c.COMMANDS:
            (self.root / job).mkdir(mode=0o700)
        self.t = 1000

    def run_job(self, job='milepost', code=0, identities=LEGACY):
        now = self.t
        self.t += 60
        ticks = iter([now, now+1])
        return c.run(job, root=self.root, execute=lambda command: code, clock=lambda: next(ticks), boot=BOOT, identities=identities)

    def isolate(self):
        d = self.root / 'milepost'
        d.chmod(0o710)
        try:
            os.setxattr(d, c.ACCESS_ACL, c.peer_acl(7, PEER, 1))
        except OSError:
            self.skipTest('filesystem without POSIX ACLs; isolated receipts unproven here')
        return d

    def status(self, job='milepost'):
        return json.loads((self.root / job / 'status.json').read_text())

    def test_real_completion_and_two_success_recovery(self):
        self.assertEqual(self.run_job(), 1)
        self.assertEqual(self.status()['exit_code'], 0)
        self.assertFalse(self.status()['healthy'])
        self.assertEqual(self.run_job(), 0)
        self.assertTrue(self.status()['healthy'])
        self.assertEqual(self.run_job(code=1), 1)  # includes full-batch backlog
        self.assertFalse(self.status()['healthy'])
        self.assertEqual(self.run_job(), 1)
        self.assertEqual(self.run_job(), 0)

    def test_stale_reboot_malformed_previous_reset_recovery(self):
        first = c.record('milepost', BOOT, 10, 11, 0, None)
        for previous in [None, {}, dict(first, boot_id='other'), dict(first, healthy=True), dict(first, exit_code=False), dict(first, extra=True)]:
            self.assertFalse(c.record('milepost', BOOT, 60, 61, 0, previous)['healthy'])
        self.assertFalse(c.record('milepost', BOOT, 102, 103, 0, first)['healthy'])
        self.assertFalse(c.record('milepost', BOOT, 60, 105, 0, first)['healthy'])
        self.assertFalse(c.record('milepost', BOOT, 9, 10, 0, first)['healthy'])

    def test_independent_jobs_and_fixed_commands(self):
        self.run_job(code=127)
        self.assertEqual(self.run_job('safeharbor'), 1)
        self.assertEqual(self.run_job('safeharbor'), 0)
        self.assertFalse(self.status()['healthy'])
        self.assertTrue(self.status('safeharbor')['healthy'])
        with self.assertRaises(ValueError):
            c.run('../other', root=self.root)
        self.assertEqual(c.COMMANDS['safeharbor'], ('/usr/bin/php', '/srv/8west/apps/safeharbor/current/cron/desktop_sessions_prune.php'))

    def test_busy_never_overwrites_owner(self):
        self.run_job()
        path = self.root / 'milepost' / 'run.lock'
        before = self.status()
        with path.open('r+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.assertEqual(self.run_job(), 75)
        self.assertEqual(self.status(), before)

    def test_rotation_never_removes_current_from_readers(self):
        self.run_job()
        self.run_job()
        replace = c.os.replace
        def inspect_replace(source,destination):
            self.assertTrue(self.status()['healthy'])
            replace(source,destination)
            self.assertTrue(self.status()['healthy'])
        with patch.object(c.os,'replace',side_effect=inspect_replace):
            self.assertEqual(self.run_job(),0)

    def test_in_progress_preserves_completed_evidence_then_records_failure(self):
        self.run_job()
        self.run_job()
        before = self.status()
        def execute(command):
            self.assertEqual(self.status(),before)
            return 124
        self.assertEqual(c.run('milepost', self.root, execute, lambda: 1120, BOOT, LEGACY), 124)
        self.assertFalse(self.status()['healthy'])
        self.assertEqual(json.loads((self.root/'milepost'/'previous.json').read_text()),before)
        for i in range(10):
            self.run_job()
        self.assertEqual(sorted(p.name for p in (self.root/'milepost').iterdir()), ['previous.json','run.lock','status.json'])
        for name in ['previous.json', 'status.json']:
            p = self.root/'milepost'/name
            self.assertLess(p.stat().st_size, 1024)
            self.assertEqual(p.stat().st_mode & 0o777, 0o600)

    def test_symlinks_and_unsafe_modes_refused(self):
        d = self.root/'milepost'
        d.chmod(0o777)
        with self.assertRaises(ValueError): self.run_job()
        d.chmod(0o700)
        outside = self.root/'outside'
        outside.write_text('preserve')
        (d/'next.json').symlink_to(outside)
        with self.assertRaises(ValueError): self.run_job()
        self.assertEqual(outside.read_text(), 'preserve')

    def test_child_failure_and_backward_clock_do_not_claim_health(self):
        self.assertFalse(c.record('milepost', BOOT, 40, 39, 0, None)['healthy'])
        self.assertFalse(c.record('milepost', BOOT, 40, 90, 0, None)['healthy'])
        def missing(command): raise FileNotFoundError()
        self.assertEqual(c.run('safeharbor',self.root,missing,lambda:1000,BOOT,LEGACY),127)
        self.assertEqual(self.status('safeharbor')['exit_code'],127)

    def test_selected_identity_is_validated_first_and_record_is_exact(self):
        with self.assertRaises(ValueError):
            self.run_job(identities={'mode': 'legacy', 'milepost': (PEER, OWN[1]), 'safeharbor': OWN})
        self.assertEqual(sorted(p.name for p in (self.root/'milepost').iterdir()), [])
        wire = lambda value: json.dumps(value).encode()
        self.assertEqual(c.parse_identities(wire(SELECTOR)), {'mode': 'legacy', 'milepost': (33, 33), 'safeharbor': (33, 33)})
        changes = [('safeharbor', 'mode', 'isolated'), ('milepost', 'user', 'eightwest-milepost'), ('milepost', 'uid', 1601), ('safeharbor', 'gid', '33'), ('milepost', 'mode', 'shared')]
        for app, key, value in changes:
            changed = json.loads(json.dumps(SELECTOR))
            changed['apps'][app][key] = value
            with self.assertRaises(ValueError):
                c.parse_identities(wire(changed))
        for raw in [wire(dict(SELECTOR, default='legacy')), b'{"schema":"x",' + wire(SELECTOR)[1:], b'[]', b'', wire(SELECTOR) + b' ' * 4096]:
            with self.assertRaises(ValueError):
                c.parse_identities(raw)
        planned = {'schema': c.SCHEMA, 'apps': {app: {'mode': 'isolated', 'user': account, 'group': account, 'uid': uid, 'gid': uid} for (app, account), uid in zip(c.ACCOUNTS.items(), (1601, 1602))}}
        try:
            c.pwd.getpwnam('eightwest-milepost')
        except KeyError:
            with self.assertRaises(ValueError):  # a planned UID is never an observed account
                c.parse_identities(wire(planned))

    def test_isolated_receipt_grants_only_peer_read(self):
        d = self.isolate()
        self.assertEqual(self.run_job(identities=ISOLATED), 1)
        self.assertEqual(self.run_job(identities=ISOLATED), 0)
        self.assertTrue(self.status()['healthy'])
        self.assertEqual((d/'status.json').stat().st_mode & 0o777, 0o640)
        self.assertEqual(c.extended_acl(d/'status.json'), c.peer_acl(6, PEER, 4))
        for name in ['previous.json', 'run.lock']:
            self.assertEqual((d/name).stat().st_mode & 0o777, 0o600)
            self.assertIsNone(c.extended_acl(d/name))
        self.assertEqual(sorted(p.name for p in d.iterdir()), ['previous.json', 'run.lock', 'status.json'])

    def test_isolated_refuses_legacy_shape_and_another_peer(self):
        with self.assertRaises(ValueError):
            self.run_job(identities=ISOLATED)
        d = self.isolate()
        with self.assertRaises(ValueError):
            self.run_job(identities=dict(ISOLATED, safeharbor=(PEER + 1, os.getegid() + 1)))
        self.assertFalse((d/'status.json').exists())

    def test_isolated_interrupted_write_removes_only_own_shapes(self):
        d = self.isolate()
        pending = d/'next.json'
        for acl in [None, c.peer_acl(6, PEER, 4)]:
            pending.write_text('partial')
            pending.chmod(0o600)
            if acl is not None:
                os.setxattr(pending, c.ACCESS_ACL, acl)
            self.run_job(identities=ISOLATED)
            self.assertFalse(pending.exists())
        pending.write_text('unrelated')
        pending.chmod(0o600)
        os.setxattr(pending, c.ACCESS_ACL, c.peer_acl(6, PEER + 1, 4))
        with self.assertRaises(ValueError):
            self.run_job(identities=ISOLATED)
        self.assertEqual(pending.read_text(), 'unrelated')

    def test_timeout_kills_child_group_and_discards_child_output(self):
        child = Mock(pid=12345)
        child.wait.side_effect = [c.subprocess.TimeoutExpired('php',40), -9]
        process = Mock()
        process.__enter__ = Mock(return_value=child)
        process.__exit__ = Mock(return_value=False)
        with patch.object(c.subprocess,'Popen',return_value=process) as launch, patch.object(c.os,'killpg') as kill:
            self.assertEqual(c.invoke(c.COMMANDS['milepost']),124)
            kill.assert_called_once_with(12345,9)
            self.assertEqual(child.wait.call_count,2)
            launch.assert_called_once_with(c.COMMANDS['milepost'],stdin=c.subprocess.DEVNULL,
                stdout=c.subprocess.DEVNULL,stderr=c.subprocess.DEVNULL,start_new_session=True)


if __name__ == '__main__':
    unittest.main()
