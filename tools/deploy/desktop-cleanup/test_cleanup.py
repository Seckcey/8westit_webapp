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


class CleanupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        for job in c.COMMANDS:
            (self.root / job).mkdir(mode=0o700)
        self.t = 1000

    def run_job(self, job='milepost', code=0):
        now = self.t
        self.t += 60
        ticks = iter([now, now+1])
        return c.run(job, root=self.root, execute=lambda command: code, clock=lambda: next(ticks), boot=BOOT)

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
        self.assertEqual(c.run('milepost', self.root, execute, lambda: 1120, BOOT), 124)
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
        self.assertEqual(c.run('safeharbor',self.root,missing,lambda:1000,BOOT),127)
        self.assertEqual(self.status('safeharbor')['exit_code'],127)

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
