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
        # Valid JSON key escaping keeps its meaning; an escaped key cannot hide a duplicate.
        self.assertEqual(c.parse_identities(wire(SELECTOR).replace(b'"schema"', b'"s\\u0063hema"')), c.parse_identities(wire(SELECTOR)))
        attack = wire(SELECTOR).replace(b'"schema"', b'"s\\u0063hema"').replace(b'"uid": 33', b'"uid": 0, "uid": 33', 1)
        changes = [('safeharbor', 'mode', 'isolated'), ('milepost', 'user', 'eightwest-milepost'), ('milepost', 'uid', 1601), ('safeharbor', 'gid', '33'), ('milepost', 'mode', 'shared')]
        for app, key, value in changes:
            changed = json.loads(json.dumps(SELECTOR))
            changed['apps'][app][key] = value
            with self.assertRaises(ValueError):
                c.parse_identities(wire(changed))
        for raw in [attack, wire(SELECTOR).replace(b'"gid": 33', b'"g\\u0069d": 33, "gid": 33', 1), wire(dict(SELECTOR, default='legacy')), b'{"schema":"x",' + wire(SELECTOR)[1:], b'[]', b'', wire(SELECTOR) + b' ' * 4096]:
            with self.assertRaises(ValueError):
                c.parse_identities(raw)
        planned = {'schema': c.SCHEMA, 'apps': {app: {'mode': 'isolated', 'user': account, 'group': account, 'uid': uid, 'gid': uid} for (app, account), uid in zip(c.ACCOUNTS.items(), (1601, 1602))}}
        refuse = Mock(side_effect=AssertionError('the pure parser consults no account'))
        with patch.object(c.pwd, 'getpwnam', refuse), patch.object(c.grp, 'getgrnam', refuse):
            parsed = c.parse_identities(wire(planned))
            self.assertIsNone(c.accounts_match(c.parse_identities(wire(SELECTOR))))  # legacy needs no account
        self.assertEqual(parsed, {'mode': 'isolated', 'milepost': (1601, 1601), 'safeharbor': (1602, 1602)})
        for app, key, value in [('milepost', 'uid', 0), ('safeharbor', 'gid', 33), ('safeharbor', 'user', 'eightwest-milepost'), ('safeharbor', 'gid', 1601)]:
            changed = json.loads(json.dumps(planned))
            changed['apps'][app][key] = value
            with self.assertRaises(ValueError):
                c.parse_identities(wire(changed))
        try:
            c.pwd.getpwnam('eightwest-milepost')
        except KeyError:
            with self.assertRaises(ValueError):  # a planned UID is never an observed account
                c.accounts_match(parsed)

    def test_actual_accounts_must_equal_planned_pairs(self):
        parsed = {'mode': 'isolated', 'milepost': (1601, 1601), 'safeharbor': (1602, 1602)}
        users = {'eightwest-milepost': Mock(pw_uid=1601, pw_gid=1601), 'eightwest-safeharbor': Mock(pw_uid=1602, pw_gid=1602)}
        groups = {'eightwest-milepost': Mock(gr_gid=1601), 'eightwest-safeharbor': Mock(gr_gid=1602)}
        with patch.object(c.pwd, 'getpwnam', users.__getitem__), patch.object(c.grp, 'getgrnam', groups.__getitem__):
            self.assertIsNone(c.accounts_match(parsed))
            for wrong in [dict(parsed, safeharbor=(1602, 1603)), dict(parsed, milepost=(1600, 1601))]:
                with self.assertRaises(ValueError):
                    c.accounts_match(wrong)
        groups['eightwest-safeharbor'] = Mock(gr_gid=1699)
        with patch.object(c.pwd, 'getpwnam', users.__getitem__), patch.object(c.grp, 'getgrnam', groups.__getitem__):
            with self.assertRaises(ValueError):
                c.accounts_match(parsed)

    def test_top_ancestor_follows_root_policy(self):
        top = lambda named: c.acl_bytes(7, named, 5, 5, 0)
        self.assertTrue(c.top_acl_allowed(top([(33, 1)]), {33}))
        self.assertTrue(c.top_acl_allowed(top([(1601, 1), (1602, 1)]), {1601, 1602}))
        self.assertTrue(c.top_acl_allowed(top([(33, 1), (44, 1), (45, 4), (46, 5)]), {33}))  # root-installed read/traverse
        for perm in (2, 3, 6, 7, 0):
            self.assertFalse(c.top_acl_allowed(top([(33, 1), (44, perm)]), {33}))
        for perm in (4, 5):
            self.assertFalse(c.top_acl_allowed(top([(33, perm)]), {33}))  # selected apps stay traversal only
        self.assertFalse(c.top_acl_allowed(top([(1601, 1), (44, 1)]), {1601, 1602}))  # never replaces a selected app
        self.assertFalse(c.top_acl_allowed(c.acl_bytes(7, [(33, 1)], 7, 5, 0), {33}))
        self.assertFalse(c.top_acl_allowed(c.acl_bytes(7, [(33, 1)], 5, 7, 0), {33}))
        self.assertFalse(c.top_acl_allowed(c.acl_bytes(7, [(33, 1)], 5, 5, 1), {33}))
        group = top([(33, 1)])[:-16] + c.struct.pack('<HHI', 0x08, 1, 44) + top([(33, 1)])[-16:]
        self.assertFalse(c.top_acl_allowed(group, {33}))  # no named group entry
        for raw in [None, b'', top([(33, 1)])[:-1], c.struct.pack('<I', 1) + top([(33, 1)])[4:]]:
            with self.assertRaises(ValueError):
                c.top_acl_allowed(raw, {33})

    def test_selected_owner_pair_gid_is_checked(self):
        d = self.root/'milepost'
        with self.assertRaises(ValueError):
            c.private_directory(d, (OWN[0], OWN[1] + 1))
        self.assertEqual(c.private_directory(d, OWN).st_ino, d.lstat().st_ino)
        self.run_job()
        self.assertIsNotNone(c.read_previous(d/'status.json', OWN))
        self.assertIsNone(c.read_previous(d/'status.json', (OWN[0], OWN[1] + 1)))
        with self.assertRaises(ValueError):
            c.discard_pending(d/'status.json', (OWN[0], OWN[1] + 1), None)
        self.assertTrue((d/'status.json').exists())

    def test_read_leaf_compares_size_and_times_directories_identity_only(self):
        p = self.root/'milepost'/'leaf'
        p.write_text('one')
        first = os.lstat(p)
        os.utime(p, ns=(first.st_atime_ns, first.st_mtime_ns + 1000000000))
        second = os.lstat(p)
        self.assertTrue(c.same(first, second))
        self.assertFalse(c.same_leaf(first, second))
        self.assertTrue(c.same_leaf(second, os.lstat(p)))

    def test_legacy_refuses_extended_or_default_acl(self):
        d = self.root/'milepost'
        try:
            os.setxattr(d, c.DEFAULT_ACL, c.acl_bytes(7, [], 0, 0, 0))
        except OSError:
            self.skipTest('filesystem without POSIX ACLs; legacy ACL refusal unproven here')
        with self.assertRaises(ValueError):
            self.run_job()
        os.removexattr(d, c.DEFAULT_ACL)
        os.setxattr(d, c.ACCESS_ACL, c.acl_bytes(7, [(PEER, 7)], 0, 0, 0))
        self.assertEqual(d.stat().st_mode & 0o777, 0o700)  # mode bits alone cannot show the entry
        with self.assertRaises(ValueError):
            self.run_job()
        os.removexattr(d, c.ACCESS_ACL)
        self.assertEqual(self.run_job(), 1)
        p = d/'status.json'
        os.setxattr(p, c.ACCESS_ACL, c.acl_bytes(6, [(PEER, 4)], 0, 0, 0))
        self.assertIsNone(c.read_previous(p, OWN))

    def test_fixed_root_is_exact_and_only_the_cli_entry_binds_it(self):
        with patch.object(c, 'ROOT', self.root):
            with self.assertRaises(ValueError):
                c.exact_root()  # a user-owned fixture parent is never the trusted namespace
        info = os.lstat('/')
        if (info.st_uid, info.st_gid, info.st_mode & 0o7777) == (0, 0, 0o755) and c.extended_acl(Path('/')) is None and c.extended_acl(Path('/'), c.DEFAULT_ACL) is None:
            with patch.object(c, 'ROOT', Path('/')):
                self.assertTrue(c.same(c.exact_root(), info))
        source = Path(c.__file__).read_text()
        main = source[source.index("if __name__ == '__main__':"):]
        self.assertIn('root = exact_root()', main)
        self.assertIn('if not same(exact_root(), root):', main)
        self.assertIn('run(sys.argv[1])', main)
        self.assertNotIn('exact_root', source[source.index('def run('):source.index("if __name__ == '__main__':")])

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
