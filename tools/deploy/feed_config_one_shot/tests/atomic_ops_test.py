#!/usr/bin/env python3
"""Linux and closed-CLI tests for the one-shot atomic helper."""

from __future__ import annotations

import contextlib
import ctypes
import errno
import ast
import hashlib
import io
import json
import multiprocessing
import os
from pathlib import Path
import signal
import stat
import sys
import tempfile
import types
import unittest
from unittest import mock


MODULE_DIRECTORY = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(MODULE_DIRECTORY))
import atomic_ops as atomic  # noqa: E402


IS_LINUX = sys.platform.startswith("linux")


def _write_file(path: Path, raw: bytes, mode: int) -> None:
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_CLOEXEC, mode)
    try:
        os.fchmod(fd, mode)
        written = 0
        while written < len(raw):
            written += os.write(fd, raw[written:])
        os.fsync(fd)
    finally:
        os.close(fd)


def _record(path: Path) -> dict[str, object]:
    raw = path.read_bytes()
    value = path.stat(follow_symlinks=False)
    return {
        "sha256": hashlib.sha256(raw).hexdigest(),
        "dev": int(value.st_dev),
        "ino": int(value.st_ino),
        "uid": int(value.st_uid),
        "gid": int(value.st_gid),
        "mode": stat.S_IMODE(value.st_mode),
        "nlink": int(value.st_nlink),
        "size": int(value.st_size),
    }


def _lock_record(value: atomic.LockIdentity) -> dict[str, object]:
    return {
        "token": value.token,
        "directory_dev": value.directory_dev,
        "directory_ino": value.directory_ino,
        "owner_dev": value.owner_dev,
        "owner_ino": value.owner_ino,
        "uid": value.uid,
        "gid": value.gid,
    }


def _rename_worker(parent: str, source: str, destination: str, start: object, results: object) -> None:
    parent_fd = os.open(parent, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
    try:
        start.wait(10)
        try:
            atomic._renameat2(parent_fd, source, parent_fd, destination, atomic.RENAME_NOREPLACE)
            results.put("published")
        except atomic.AtomicRefusal as exc:
            results.put("refused:" + exc.code)
    finally:
        os.close(parent_fd)


class Fixture:
    BEFORE = b"<?php\nreturn ['feed_key' => 'fixture-before'];\n"
    AFTER = b"<?php\nreturn ['feed_key' => 'fixture-after'];\n"

    def __init__(self) -> None:
        self.temporary = tempfile.TemporaryDirectory(prefix="mp-atomic-v2-")
        self.root = Path(self.temporary.name)
        self.operation = self.root / "operation"
        self.config = self.root / "config"
        self.deploy_parent = self.root / "backups"
        self.pilot_parent = self.root / "deploy-state"
        for path, mode in (
            (self.operation, 0o700),
            (self.config, 0o750),
            (self.deploy_parent, 0o750),
            (self.pilot_parent, 0o750),
        ):
            path.mkdir()
            path.chmod(mode)
        self.uid = os.getuid()
        self.gid = os.getgid()
        self.live = self.config / "config.php"
        self.swap = self.operation / "config.swap.php"
        self.controller = self.operation / "controller.lock"
        self.locks_file = self.operation / "locks.json"
        self.prepare_file = self.operation / "prepare.json"
        self.terminal_file = self.operation / "terminal.json"
        _write_file(self.live, self.BEFORE, atomic.CONFIG_MODE)
        _write_file(self.controller, b"", atomic.CONTROLLER_MODE)
        self.layout = atomic.Layout(
            operation_root=atomic.DirectorySpec(str(self.operation), self.uid, self.gid, 0o700),
            config_parent=atomic.DirectorySpec(str(self.config), self.uid, self.gid, 0o750),
            deploy_lock=atomic.LockSpec(
                atomic.DirectorySpec(str(self.deploy_parent), self.uid, self.gid, 0o750),
                ".deploy.stage", ".deploy.lock", ".deploy.closed",
            ),
            pilot_lock=atomic.LockSpec(
                atomic.DirectorySpec(str(self.pilot_parent), self.uid, self.gid, 0o750),
                ".pilot.stage", ".pilot.lock", ".pilot.closed",
            ),
            tool_revision="c" * 40,
            readiness_sha256="d" * 64,
            document_uid=self.uid,
            document_gid=self.gid,
            controller_uid=self.uid,
            controller_gid=self.gid,
            lock_uid=self.uid,
            lock_gid=self.gid,
            config_uid=self.uid,
            config_gid=self.gid,
        )
        self.prepare_payload: dict[str, object] | None = None

    def close(self) -> None:
        self.temporary.cleanup()

    def paths(self, role: str) -> tuple[Path, Path, Path]:
        spec = self.layout.deploy_lock if role == "deploy" else self.layout.pilot_lock
        parent = self.deploy_parent if role == "deploy" else self.pilot_parent
        return parent / spec.stage_name, parent / spec.canonical_name, parent / spec.tombstone_name

    def make_lock(self, path: Path, token: str, directory_mode: int = 0o700,
                  owner_mode: int = 0o600) -> None:
        path.mkdir(mode=directory_mode)
        path.chmod(directory_mode)
        _write_file(path / "owner", (token + "\n").encode("ascii"), owner_mode)
        directory_fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        try:
            os.fsync(directory_fd)
        finally:
            os.close(directory_fd)

    def init(self) -> None:
        with atomic.AtomicOps(self.layout) as ops:
            ops.init_locks()

    def acquire_both(self) -> None:
        self.init()
        with atomic.AtomicOps(self.layout) as ops:
            ops.acquire_lock("deploy")
            ops.acquire_lock("pilot")

    def prepare(self) -> dict[str, object]:
        if not self.swap.exists():
            _write_file(self.swap, self.AFTER, atomic.CONFIG_MODE)
        with atomic.AtomicOps(self.layout) as ops:
            locks = ops._plan()
            deploy = ops._verify_lock("deploy", self.layout.deploy_lock.canonical_name)
            pilot = ops._verify_lock("pilot", self.layout.pilot_lock.canonical_name)
        payload: dict[str, object] = {
            "schema": atomic.PREPARE_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "locks_json_sha256": locks.document_sha256,
            "before": _record(self.live),
            "after": _record(self.swap),
            "locks": {"deploy": _lock_record(deploy), "pilot": _lock_record(pilot)},
        }
        if self.prepare_file.exists():
            self.prepare_file.unlink()
        _write_file(self.prepare_file, atomic._encode_json(payload), atomic.DOCUMENT_MODE)
        self.prepare_payload = payload
        return payload

    def acquire_and_prepare(self) -> dict[str, object]:
        self.acquire_both()
        return self.prepare()


@unittest.skipUnless(IS_LINUX, "renameat2 and pinned-directory tests require Linux")
class AtomicOpsLinuxTest(unittest.TestCase):
    def setUp(self) -> None:
        self.fixture = Fixture()

    def tearDown(self) -> None:
        self.fixture.close()

    def new_fixture(self) -> Fixture:
        value = Fixture()
        self.addCleanup(value.close)
        return value

    def refusal(self, code: str):
        return self.assertRaisesRegex(atomic.AtomicRefusal, "^" + code + "$")

    def test_status_before_init_never_reads_config(self) -> None:
        self.fixture.live.unlink()
        self.fixture.live.symlink_to(self.fixture.root / "missing-sensitive-config")
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.status(), {"deploy_lock": "absent", "pilot_lock": "absent"})

    def test_init_publishes_closed_lock_plan_and_strict_stages_and_replays(self) -> None:
        self.fixture.init()
        raw = self.fixture.locks_file.read_bytes()
        value = json.loads(raw)
        self.assertEqual(list(value), [
            "schema", "operation_id", "tool_revision", "readiness_sha256",
            "uid", "gid", "deploy_token", "pilot_token",
        ])
        self.assertEqual(value["schema"], atomic.LOCKS_SCHEMA)
        self.assertEqual(value["operation_id"], atomic.OPERATION_ID)
        self.assertEqual(value["tool_revision"], self.fixture.layout.tool_revision)
        self.assertEqual(value["readiness_sha256"], self.fixture.layout.readiness_sha256)
        self.assertRegex(value["deploy_token"], atomic.DEPLOY_TOKEN)
        self.assertRegex(value["pilot_token"], atomic.PILOT_TOKEN)
        self.assertEqual(stat.S_IMODE(self.fixture.locks_file.stat().st_mode), 0o600)
        for role in ("deploy", "pilot"):
            stage, canonical, tombstone = self.fixture.paths(role)
            self.assertTrue(stage.is_dir())
            self.assertFalse(canonical.exists())
            self.assertFalse(tombstone.exists())
            self.assertEqual(stat.S_IMODE(stage.stat().st_mode), 0o700)
            self.assertEqual(stat.S_IMODE((stage / "owner").stat().st_mode), 0o600)
        self.fixture.init()

    def test_complete_staged_lock_plan_resumes_and_torn_prefix_is_safely_regenerated(self) -> None:
        with atomic.AtomicOps(self.fixture.layout) as ops:
            raw = ops._lock_plan_bytes()
        _write_file(self.fixture.operation / self.fixture.layout.locks_stage_name,
                    raw, atomic.DOCUMENT_MODE)
        self.fixture.init()
        self.assertEqual(self.fixture.locks_file.read_bytes(), raw)

        torn = self.new_fixture()
        _write_file(torn.operation / torn.layout.locks_stage_name, raw[:25], atomic.DOCUMENT_MODE)
        torn.init()
        self.assertTrue(torn.locks_file.exists())
        self.assertFalse((torn.operation / torn.layout.locks_stage_name).exists())
        self.assertEqual(json.loads(torn.locks_file.read_bytes())["operation_id"], atomic.OPERATION_ID)

        foreign = self.new_fixture()
        _write_file(foreign.operation / foreign.layout.locks_stage_name,
                    b"foreign-lock-plan", atomic.DOCUMENT_MODE)
        with self.refusal("locks_stage_malformed"):
            with atomic.AtomicOps(foreign.layout):
                pass
        self.assertEqual((foreign.operation / foreign.layout.locks_stage_name).read_bytes(),
                         b"foreign-lock-plan")

    def test_partial_stage_owner_is_resumed_from_exact_prefix(self) -> None:
        with atomic.AtomicOps(self.fixture.layout) as ops:
            raw = ops._lock_plan_bytes()
        _write_file(self.fixture.locks_file, raw, atomic.DOCUMENT_MODE)
        plan = atomic._parse_lock_plan(raw, self.fixture.layout)
        stage, _, _ = self.fixture.paths("deploy")
        stage.mkdir(mode=0o700)
        stage.chmod(0o700)
        owner_raw = (plan.deploy_token + "\n").encode("ascii")
        _write_file(stage / "owner", owner_raw[:17], 0o600)
        self.fixture.init()
        self.assertEqual((stage / "owner").read_bytes(), owner_raw)
        self.assertTrue(self.fixture.paths("pilot")[0].is_dir())

    def test_init_replays_after_plan_deploy_and_partial_pilot_sigkill(self) -> None:
        if not hasattr(os, "fork"):
            self.skipTest("fork unavailable")
        for boundary in ("plan", "deploy", "pilot"):
            with self.subTest(boundary=boundary):
                fixture = self.new_fixture()
                pid = os.fork()
                if pid == 0:
                    if boundary == "plan":
                        original_rename = atomic._renameat2

                        def kill_after_plan(*arguments: object) -> None:
                            original_rename(*arguments)
                            if arguments[1] == fixture.layout.locks_stage_name:
                                os.kill(os.getpid(), signal.SIGKILL)

                        atomic._renameat2 = kill_after_plan
                    elif boundary == "deploy":
                        original_populate = atomic.AtomicOps._populate_stage

                        def kill_after_deploy(ops: atomic.AtomicOps, role: str) -> None:
                            original_populate(ops, role)
                            if role == "deploy":
                                os.kill(os.getpid(), signal.SIGKILL)

                        atomic.AtomicOps._populate_stage = kill_after_deploy
                    else:
                        original_write = atomic._write_all

                        def kill_during_pilot(fd: int, raw: bytes, code: str) -> None:
                            if raw.startswith(b"mp-feed-config-20260830-pilot-"):
                                os.write(fd, raw[:17])
                                os.fsync(fd)
                                os.kill(os.getpid(), signal.SIGKILL)
                            original_write(fd, raw, code)

                        atomic._write_all = kill_during_pilot
                    with atomic.AtomicOps(fixture.layout) as ops:
                        ops.init_locks()
                    os._exit(70)
                _, status = os.waitpid(pid, 0)
                self.assertTrue(os.WIFSIGNALED(status))
                self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
                fixture.init()
                for role in ("deploy", "pilot"):
                    stage = fixture.paths(role)[0]
                    self.assertTrue(stage.is_dir())
                    self.assertRegex((stage / "owner").read_text(), r"^mp-feed-config-20260830-")

    def test_swap_stage_metadata_transitions_resume_after_sigkill(self) -> None:
        if not hasattr(os, "fork"):
            self.skipTest("fork unavailable")
        for boundary in ("create", "chown", "chmod"):
            with self.subTest(boundary=boundary):
                fixture = self.new_fixture()
                fixture.acquire_both()
                _write_file(fixture.operation / fixture.layout.preimage_name,
                            fixture.BEFORE, atomic.DOCUMENT_MODE)
                pid = os.fork()
                if pid == 0:
                    if boundary == "create":
                        original_open = atomic.os.open

                        def kill_after_create(path: object, flags: int, *args: object, **kwargs: object) -> int:
                            fd = original_open(path, flags, *args, **kwargs)
                            if path == fixture.layout.swap_stage_name and flags & os.O_CREAT:
                                os.kill(os.getpid(), signal.SIGKILL)
                            return fd

                        atomic.os.open = kill_after_create
                    elif boundary == "chown":
                        original_chown = atomic.os.fchown

                        def kill_after_chown(fd: int, uid: int, gid: int) -> None:
                            original_chown(fd, uid, gid)
                            os.kill(os.getpid(), signal.SIGKILL)

                        atomic.os.fchown = kill_after_chown
                    else:
                        original_chmod = atomic.os.fchmod

                        def kill_after_chmod(fd: int, mode: int) -> None:
                            original_chmod(fd, mode)
                            os.kill(os.getpid(), signal.SIGKILL)

                        atomic.os.fchmod = kill_after_chmod
                    with atomic.AtomicOps(fixture.layout) as ops:
                        ops.init_swap_stage()
                    os._exit(70)
                _, status = os.waitpid(pid, 0)
                self.assertTrue(os.WIFSIGNALED(status))
                self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
                with atomic.AtomicOps(fixture.layout) as ops:
                    self.assertEqual(ops.init_swap_stage(), "initialized")
                stage = fixture.operation / fixture.layout.swap_stage_name
                value = stage.stat(follow_symlinks=False)
                self.assertEqual((value.st_uid, value.st_gid, stat.S_IMODE(value.st_mode), value.st_size),
                                 (fixture.uid, fixture.gid, atomic.CONFIG_MODE, 0))

        foreign = self.new_fixture()
        foreign.acquire_both()
        _write_file(foreign.operation / foreign.layout.preimage_name,
                    foreign.BEFORE, atomic.DOCUMENT_MODE)
        _write_file(foreign.operation / foreign.layout.swap_stage_name, b"foreign", atomic.DOCUMENT_MODE)
        with atomic.AtomicOps(foreign.layout) as ops:
            with self.refusal("config_stage_metadata_refused"):
                ops.init_swap_stage()

    def test_acquisition_order_noreplace_status_and_replay(self) -> None:
        self.fixture.init()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            with self.refusal("deploy_lock_not_owned"):
                ops.acquire_lock("pilot")
            self.assertEqual(ops.acquire_lock("deploy"), "acquired")
            self.assertEqual(ops.acquire_lock("deploy"), "already_acquired")
            self.assertEqual(ops.acquire_lock("pilot"), "acquired")
            self.assertEqual(ops.acquire_lock("pilot"), "already_acquired")
            self.assertEqual(ops.status(), {"deploy_lock": "owned", "pilot_lock": "owned"})

    def test_config_attempt_artifacts_block_init_and_acquire(self) -> None:
        for name in ("prepare.json", "preimage.php", "config.swap.php", "apply-pending.json"):
            with self.subTest(name=name):
                fixture = self.new_fixture()
                _write_file(fixture.operation / name, b"x", 0o600)
                with atomic.AtomicOps(fixture.layout) as ops:
                    with self.refusal("config_attempt_artifact_present"):
                        ops.init_locks()

    def test_fixed_artifact_stages_publish_noreplace_in_dependency_order(self) -> None:
        self.fixture.acquire_both()
        preimage_stage = self.fixture.operation / self.fixture.layout.preimage_stage_name
        swap_stage = self.fixture.operation / self.fixture.layout.swap_stage_name
        prepare_stage = self.fixture.operation / self.fixture.layout.prepare_stage_name
        pending_stage = self.fixture.operation / self.fixture.layout.pending_stage_name
        _write_file(preimage_stage, self.fixture.BEFORE, atomic.DOCUMENT_MODE)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.publish_artifact("preimage"), "published")
        _write_file(swap_stage, self.fixture.AFTER, atomic.CONFIG_MODE)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.publish_artifact("swap"), "published")
            locks = ops._plan()
            deploy = ops._verify_lock("deploy", self.fixture.layout.deploy_lock.canonical_name)
            pilot = ops._verify_lock("pilot", self.fixture.layout.pilot_lock.canonical_name)
        prepare_payload = {
            "schema": atomic.PREPARE_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "locks_json_sha256": locks.document_sha256,
            "before": _record(self.fixture.live),
            "after": _record(self.fixture.swap),
            "locks": {"deploy": _lock_record(deploy), "pilot": _lock_record(pilot)},
        }
        prepare_raw = atomic._encode_json(prepare_payload)
        _write_file(prepare_stage, prepare_raw, atomic.DOCUMENT_MODE)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.publish_artifact("prepare"), "published")
            ops.install_config()
        pending_raw = atomic._encode_json({
            "schema": atomic.PENDING_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "revision": "a" * 40,
            "prepare_sha256": hashlib.sha256(prepare_raw).hexdigest(),
            "before_sha256": prepare_payload["before"]["sha256"],
            "after_sha256": prepare_payload["after"]["sha256"],
            "auth_source": {}, "revocation_source": {}, "pilot_source": {}, "id_config": {},
            "patch_kind": "insert_missing_key", "machine_checks": "passed",
            "feed_shape": "versioned", "human_browser_acceptance": "pending",
        })
        _write_file(pending_stage, pending_raw, atomic.DOCUMENT_MODE)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.publish_artifact("pending"), "published")
        for stage in (preimage_stage, swap_stage, prepare_stage, pending_stage):
            self.assertFalse(stage.exists())
        for final in (
            self.fixture.operation / self.fixture.layout.preimage_name,
            self.fixture.swap,
            self.fixture.prepare_file,
            self.fixture.operation / self.fixture.layout.pending_name,
        ):
            self.assertTrue(final.exists())

    def test_sigkill_after_each_artifact_noreplace_is_recoverable(self) -> None:
        if not hasattr(os, "fork"):
            self.skipTest("fork unavailable")
        self.fixture.acquire_both()

        def kill_after_publish(kind: str) -> None:
            pid = os.fork()
            if pid == 0:
                original = atomic._renameat2

                def kill_after(*arguments: object) -> None:
                    original(*arguments)
                    os.kill(os.getpid(), signal.SIGKILL)

                atomic._renameat2 = kill_after
                with atomic.AtomicOps(self.fixture.layout) as ops:
                    ops.publish_artifact(kind)
                os._exit(70)
            _, status = os.waitpid(pid, 0)
            self.assertTrue(os.WIFSIGNALED(status))
            self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)

        _write_file(self.fixture.operation / self.fixture.layout.preimage_stage_name,
                    self.fixture.BEFORE, atomic.DOCUMENT_MODE)
        kill_after_publish("preimage")
        _write_file(self.fixture.operation / self.fixture.layout.swap_stage_name,
                    self.fixture.AFTER, atomic.CONFIG_MODE)
        kill_after_publish("swap")
        with atomic.AtomicOps(self.fixture.layout) as ops:
            locks = ops._plan()
            deploy = ops._verify_lock("deploy", self.fixture.layout.deploy_lock.canonical_name)
            pilot = ops._verify_lock("pilot", self.fixture.layout.pilot_lock.canonical_name)
        prepare_raw = atomic._encode_json({
            "schema": atomic.PREPARE_SCHEMA, "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40, "readiness_sha256": "d" * 64,
            "locks_json_sha256": locks.document_sha256,
            "before": _record(self.fixture.live), "after": _record(self.fixture.swap),
            "locks": {"deploy": _lock_record(deploy), "pilot": _lock_record(pilot)},
        })
        _write_file(self.fixture.operation / self.fixture.layout.prepare_stage_name,
                    prepare_raw, atomic.DOCUMENT_MODE)
        kill_after_publish("prepare")
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
        pending_raw = atomic._encode_json({
            "schema": atomic.PENDING_SCHEMA, "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40, "readiness_sha256": "d" * 64,
            "revision": "a" * 40, "prepare_sha256": hashlib.sha256(prepare_raw).hexdigest(),
            "before_sha256": _record(self.fixture.swap)["sha256"],
            "after_sha256": _record(self.fixture.live)["sha256"],
            "auth_source": {}, "revocation_source": {}, "pilot_source": {}, "id_config": {},
            "patch_kind": "insert_missing_key", "machine_checks": "passed",
            "feed_shape": "versioned", "human_browser_acceptance": "pending",
        })
        _write_file(self.fixture.operation / self.fixture.layout.pending_stage_name,
                    pending_raw, atomic.DOCUMENT_MODE)
        kill_after_publish("pending")
        for stage_name, final_name in (
            (self.fixture.layout.preimage_stage_name, self.fixture.layout.preimage_name),
            (self.fixture.layout.swap_stage_name, self.fixture.layout.swap_name),
            (self.fixture.layout.prepare_stage_name, self.fixture.layout.prepare_name),
            (self.fixture.layout.pending_stage_name, self.fixture.layout.pending_name),
        ):
            self.assertFalse((self.fixture.operation / stage_name).exists())
            self.assertTrue((self.fixture.operation / final_name).exists())

    def test_sigkill_during_random_lock_plan_and_terminal_publication_is_recoverable(self) -> None:
        if not hasattr(os, "fork"):
            self.skipTest("fork unavailable")
        pid = os.fork()
        if pid == 0:
            original = atomic._write_all

            def tear_then_kill(fd: int, raw: bytes, code: str) -> None:
                if code == "staged_file_write_refused" and raw.startswith(b'{"schema":"' + atomic.LOCKS_SCHEMA.encode()):
                    os.write(fd, raw[:31])
                    os.fsync(fd)
                    os.kill(os.getpid(), signal.SIGKILL)
                original(fd, raw, code)

            atomic._write_all = tear_then_kill
            with atomic.AtomicOps(self.fixture.layout) as ops:
                ops.init_locks()
            os._exit(70)
        _, status = os.waitpid(pid, 0)
        self.assertTrue(os.WIFSIGNALED(status))
        self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
        self.fixture.init()
        self.assertTrue(self.fixture.locks_file.exists())

        pid = os.fork()
        if pid == 0:
            original = atomic._renameat2

            def publish_then_kill(*arguments: object) -> None:
                if arguments[1] == self.fixture.layout.terminal_stage_name:
                    os.kill(os.getpid(), signal.SIGKILL)
                original(*arguments)

            atomic._renameat2 = publish_then_kill
            with atomic.AtomicOps(self.fixture.layout) as ops:
                ops.seal("abort")
            os._exit(70)
        _, status = os.waitpid(pid, 0)
        self.assertTrue(os.WIFSIGNALED(status))
        self.assertEqual(os.WTERMSIG(status), signal.SIGKILL)
        self.assertFalse(self.fixture.terminal_file.exists())
        self.assertTrue((self.fixture.operation / self.fixture.layout.terminal_stage_name).exists())
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.seal("abort"), "sealed")
            ops.close_lock("pilot")
            ops.close_lock("deploy")

    def test_existing_legacy_deploy_is_foreign_and_legacy_pilot_requires_strict_modes(self) -> None:
        legacy = "lock-52001-aaaaaaaaaaaaaaaaaaaaaaaa"
        _, deploy, _ = self.fixture.paths("deploy")
        _, pilot, _ = self.fixture.paths("pilot")
        self.fixture.make_lock(deploy, legacy, 0o755, 0o644)
        self.fixture.make_lock(pilot, legacy, 0o755, 0o644)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.status(), {"deploy_lock": "foreign", "pilot_lock": "malformed"})
            with self.refusal("foreign_lock_present"):
                ops.init_locks()

    def test_foreign_and_malformed_locks_are_never_adopted(self) -> None:
        corruptions = ("foreign", "symlink", "directory-mode", "owner-mode", "hardlink", "extra")
        for corruption in corruptions:
            with self.subTest(corruption=corruption):
                fixture = self.new_fixture()
                _, canonical, _ = fixture.paths("deploy")
                if corruption == "symlink":
                    canonical.symlink_to(fixture.root)
                else:
                    fixture.make_lock(canonical, "lock-53001-bbbbbbbbbbbbbbbbbbbbbbbb")
                    if corruption == "directory-mode":
                        canonical.chmod(0o750)
                    elif corruption == "owner-mode":
                        (canonical / "owner").chmod(0o640)
                    elif corruption == "hardlink":
                        os.link(canonical / "owner", fixture.root / "owner-link")
                    elif corruption == "extra":
                        _write_file(canonical / "unexpected", b"x", 0o600)
                with atomic.AtomicOps(fixture.layout) as ops:
                    expected = "foreign" if corruption == "foreign" else "malformed"
                    self.assertEqual(ops.status()["deploy_lock"], expected)
                    with self.refusal("foreign_lock_present"):
                        ops.init_locks()

    def test_prepare_schema_binds_lock_plan_and_exact_lock_inodes(self) -> None:
        payload = self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            parsed = ops._load_prepare()
            self.assertEqual(parsed.locks_json_sha256, hashlib.sha256(self.fixture.locks_file.read_bytes()).hexdigest())
            self.assertTrue(ops._verify_lock("deploy", self.fixture.layout.deploy_lock.canonical_name).matches(parsed.deploy))
        bad = dict(payload)
        bad["locks_json_sha256"] = "0" * 64
        with self.refusal("prepare_locks_digest_refused"):
            atomic._parse_prepare(atomic._encode_json(bad), self.fixture.layout,
                                  atomic._parse_lock_plan(self.fixture.locks_file.read_bytes(), self.fixture.layout))
        duplicate = atomic._encode_json(payload).replace(
            b'{"schema":', b'{"schema":"duplicate","schema":', 1)
        with self.refusal("document_duplicate_key_refused"):
            atomic._parse_prepare(duplicate, self.fixture.layout,
                                  atomic._parse_lock_plan(self.fixture.locks_file.read_bytes(), self.fixture.layout))

    def test_prepare_lock_inode_substitution_blocks_exchange(self) -> None:
        payload = self.fixture.acquire_and_prepare()
        deploy_lock = payload["locks"]["deploy"]
        deploy_lock["directory_ino"] = max(
            deploy_lock["directory_ino"], deploy_lock["owner_ino"]
        ) + 1
        self.fixture.prepare_file.unlink()
        _write_file(self.fixture.prepare_file, atomic._encode_json(payload), 0o600)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            with self.refusal("deploy_lock_prepare_mismatch"):
                ops.install_config()

    def test_exchange_apply_and_rollback_are_inode_exact_and_replayable(self) -> None:
        payload = self.fixture.acquire_and_prepare()
        before_inode = payload["before"]["ino"]
        after_inode = payload["after"]["ino"]
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.classify_config(), "before")
            self.assertEqual(ops.install_config(), "after")
            self.assertEqual(self.fixture.live.stat().st_ino, after_inode)
            self.assertEqual(ops.install_config(), "already_after")
            self.assertEqual(ops.restore_config(), "before")
            self.assertEqual(self.fixture.live.stat().st_ino, before_inode)
            self.assertEqual(ops.restore_config(), "already_before")

    def test_foreign_hash_inode_mode_symlink_and_hardlink_block_exchange(self) -> None:
        for corruption in ("hash", "inode", "mode", "symlink", "hardlink"):
            with self.subTest(corruption=corruption):
                fixture = self.new_fixture()
                fixture.acquire_and_prepare()
                if corruption == "hash":
                    with fixture.live.open("r+b", buffering=0) as handle:
                        handle.write(b"!")
                        os.fsync(handle.fileno())
                elif corruption == "inode":
                    replacement = fixture.config / "replacement"
                    _write_file(replacement, fixture.live.read_bytes(), 0o640)
                    os.replace(replacement, fixture.live)
                elif corruption == "mode":
                    fixture.live.chmod(0o600)
                elif corruption == "symlink":
                    fixture.live.unlink()
                    fixture.live.symlink_to(fixture.swap)
                else:
                    os.link(fixture.live, fixture.root / "hardlink")
                with atomic.AtomicOps(fixture.layout) as ops:
                    expected = "config_file_type_refused" if corruption == "symlink" else (
                        "config_hardlink_refused" if corruption == "hardlink" else "config_state_foreign")
                    with self.refusal(expected):
                        ops.install_config()

    def test_finalize_seal_is_atomic_exact_and_conflict_protected(self) -> None:
        self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
            self.assertEqual(ops.seal("finalize"), "sealed")
            self.assertEqual(ops.seal("finalize"), "already_sealed")
            with self.refusal("terminal_outcome_conflict"):
                ops.seal("rollback")
        raw = self.fixture.terminal_file.read_bytes()
        value = json.loads(raw)
        self.assertEqual(list(value), [
            "schema", "operation_id", "tool_revision", "readiness_sha256", "outcome",
            "locks_json_sha256", "prepare_sha256", "config_sha256", "config_dev", "config_ino",
        ])
        self.assertEqual(value["tool_revision"], self.fixture.layout.tool_revision)
        self.assertEqual(value["readiness_sha256"], self.fixture.layout.readiness_sha256)
        self.assertEqual(value["outcome"], "finalize")
        self.assertEqual(stat.S_IMODE(self.fixture.terminal_file.stat().st_mode), 0o600)

    def test_terminal_with_substituted_tool_revision_cannot_close_locks(self) -> None:
        self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
            ops.seal("finalize")
        value = json.loads(self.fixture.terminal_file.read_bytes())
        value["tool_revision"] = "e" * 40
        self.fixture.terminal_file.unlink()
        _write_file(self.fixture.terminal_file, atomic._encode_json(value), atomic.DOCUMENT_MODE)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            with self.refusal("terminal_readiness_binding_refused"):
                ops.close_lock("pilot")

    def test_rollback_seal_requires_original_and_finalize_requires_repaired(self) -> None:
        self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            with self.refusal("terminal_config_state_refused"):
                ops.seal("finalize")
            self.assertEqual(ops.seal("rollback"), "sealed")

    def test_finalize_close_retains_repaired_config_and_is_reverse_ordered(self) -> None:
        payload = self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
            ops.seal("finalize")
            with self.refusal("pilot_lock_not_closed"):
                ops.close_lock("deploy")
            self.assertEqual(ops.close_lock("pilot"), "closed")
            self.assertEqual(ops.close_lock("deploy"), "closed")
            self.assertEqual(ops.close_lock("pilot"), "already_closed")
            self.assertEqual(ops.close_lock("deploy"), "already_closed")
            self.assertEqual(ops.status(), {"deploy_lock": "absent", "pilot_lock": "absent"})
        self.assertEqual(hashlib.sha256(self.fixture.live.read_bytes()).hexdigest(),
                         payload["after"]["sha256"])

    def test_rollback_close_retains_original_config(self) -> None:
        payload = self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
            ops.restore_config()
            ops.seal("rollback")
            ops.close_lock("pilot")
            ops.close_lock("deploy")
        self.assertEqual(hashlib.sha256(self.fixture.live.read_bytes()).hexdigest(),
                         payload["before"]["sha256"])

    def test_abort_never_inspects_config_and_tombstones_stage_then_canonical(self) -> None:
        self.fixture.init()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.acquire_lock("deploy")
        self.fixture.live.unlink()
        self.fixture.live.symlink_to(self.fixture.root / "must-not-be-read")
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.seal("abort"), "sealed")
            ops.close_lock("pilot")
            ops.close_lock("deploy")
        for role in ("deploy", "pilot"):
            stage, canonical, tombstone = self.fixture.paths(role)
            self.assertFalse(stage.exists())
            self.assertFalse(canonical.exists())
            self.assertTrue(tombstone.is_dir())

    def test_abort_rejects_every_config_attempt_artifact_and_unknown_inventory(self) -> None:
        for name in ("prepare.json", "preimage.php", "config.swap.php", "apply-pending.json", "unknown"):
            with self.subTest(name=name):
                fixture = self.new_fixture()
                fixture.init()
                _write_file(fixture.operation / name, b"x", 0o600)
                with atomic.AtomicOps(fixture.layout) as ops:
                    with self.refusal("abort_artifacts_present"):
                        ops.seal("abort")

    def test_partial_terminal_stage_resumes_without_controller_bytes(self) -> None:
        self.fixture.init()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            raw = ops._terminal_bytes("abort")
        _write_file(self.fixture.operation / self.fixture.layout.terminal_stage_name,
                    raw[: len(raw) // 2], 0o600)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.seal("abort"), "sealed")
        self.assertEqual(self.fixture.terminal_file.read_bytes(), raw)

    def test_config_change_after_terminal_blocks_close(self) -> None:
        self.fixture.acquire_and_prepare()
        with atomic.AtomicOps(self.fixture.layout) as ops:
            ops.install_config()
            ops.seal("finalize")
        with self.fixture.live.open("ab", buffering=0) as handle:
            handle.write(b"!")
            os.fsync(handle.fileno())
        with atomic.AtomicOps(self.fixture.layout) as ops:
            with self.refusal("terminal_config_state_refused"):
                ops.close_lock("pilot")

    def test_crash_after_lock_publication_and_close_syscalls_is_replayable(self) -> None:
        self.fixture.init()
        spec = self.fixture.layout.deploy_lock
        parent_fd = os.open(self.fixture.deploy_parent, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        try:
            atomic._renameat2(parent_fd, spec.stage_name, parent_fd,
                              spec.canonical_name, atomic.RENAME_NOREPLACE)
        finally:
            os.close(parent_fd)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.acquire_lock("deploy"), "already_acquired")
            ops.acquire_lock("pilot")
            ops.seal("abort")
        pilot_spec = self.fixture.layout.pilot_lock
        parent_fd = os.open(self.fixture.pilot_parent, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        try:
            atomic._renameat2(parent_fd, pilot_spec.canonical_name, parent_fd,
                              pilot_spec.tombstone_name, atomic.RENAME_NOREPLACE)
        finally:
            os.close(parent_fd)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.close_lock("pilot"), "already_closed")
            ops.close_lock("deploy")

    def test_crash_after_exchange_syscall_classifies_both_directions(self) -> None:
        self.fixture.acquire_and_prepare()
        config_fd = os.open(self.fixture.config, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        operation_fd = os.open(self.fixture.operation, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        try:
            atomic._renameat2(config_fd, self.fixture.layout.config_name, operation_fd,
                              self.fixture.layout.swap_name, atomic.RENAME_EXCHANGE)
        finally:
            os.close(operation_fd)
            os.close(config_fd)
        with atomic.AtomicOps(self.fixture.layout) as ops:
            self.assertEqual(ops.classify_config(), "after")
            self.assertEqual(ops.install_config(), "already_after")
            ops.restore_config()
            self.assertEqual(ops.classify_config(), "before")

    def test_concurrent_noreplace_publication_has_exactly_one_winner(self) -> None:
        if "fork" not in multiprocessing.get_all_start_methods():
            self.skipTest("fork unavailable")
        parent = self.fixture.root / "concurrent"
        parent.mkdir(mode=0o700)
        (parent / "stage-a").mkdir()
        (parent / "stage-b").mkdir()
        context = multiprocessing.get_context("fork")
        start = context.Event()
        results = context.Queue()
        workers = [context.Process(target=_rename_worker,
                                   args=(str(parent), source, "canonical", start, results))
                   for source in ("stage-a", "stage-b")]
        for worker in workers:
            worker.start()
        start.set()
        outcomes = [results.get(timeout=10) for _ in workers]
        for worker in workers:
            worker.join(timeout=10)
            self.assertEqual(worker.exitcode, 0)
        self.assertEqual(outcomes.count("published"), 1)
        self.assertEqual(outcomes.count("refused:rename_destination_exists"), 1)

    def test_renameat2_unavailable_has_no_fallback(self) -> None:
        original = atomic._renameat2_symbol

        def unavailable(*_arguments: object) -> int:
            ctypes.set_errno(errno.ENOSYS)
            return -1

        atomic._renameat2_symbol = unavailable
        try:
            with self.refusal("renameat2_unavailable"):
                atomic._renameat2(-1, "old", -1, "new", atomic.RENAME_NOREPLACE)
        finally:
            atomic._renameat2_symbol = original

    def test_production_paths_and_verbs_are_fixed(self) -> None:
        fake_user = types.SimpleNamespace(pw_uid=1200)

        def group(name: str):
            return types.SimpleNamespace(gr_gid=1200 if name == "mpdeploy" else 33)

        with mock.patch.object(atomic.os, "geteuid", return_value=0), \
                mock.patch.dict(atomic.os.environ, {
                    "MILEPOST_FEED_TOOL_REVISION": "c" * 40,
                    "MILEPOST_FEED_READINESS_SHA256": "d" * 64,
                }, clear=False), \
                mock.patch("pwd.getpwnam", return_value=fake_user), \
                mock.patch("grp.getgrnam", side_effect=group):
            layout = atomic.production_layout()
        self.assertEqual(layout.operation_root.path,
                         "/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830")
        self.assertEqual(layout.deploy_lock.parent.path,
                         "/srv/8west/apps/milepost/deploy-state/backups")
        self.assertEqual(layout.deploy_lock.canonical_name, ".mp-deploy.lock")
        self.assertEqual(atomic.VERBS, {
            "status", "init-locks", "acquire-deploy", "acquire-pilot",
            "init-swap-stage", "publish-preimage", "publish-swap", "publish-prepare", "publish-pending",
            "exchange-apply", "exchange-rollback", "seal-finalize", "seal-rollback",
            "seal-abort", "close-pilot", "close-deploy",
        })


class FakeOps:
    def __init__(self) -> None:
        self.calls: list[tuple[str, str | None]] = []

    def __enter__(self):
        return self

    def __exit__(self, *_arguments: object) -> None:
        return None

    def status(self) -> dict[str, str]:
        self.calls.append(("status", None))
        return {"deploy_lock": "foreign", "pilot_lock": "malformed"}

    def init_locks(self) -> str:
        self.calls.append(("init", None))
        return "must-not-print-lock-tokens"

    def init_swap_stage(self) -> str:
        self.calls.append(("init-swap-stage", None))
        return "must-not-print-config"

    def acquire_lock(self, role: str) -> str:
        self.calls.append(("acquire", role))
        return "must-not-print-lock-tokens"

    def install_config(self) -> str:
        self.calls.append(("apply", None))
        return "must-not-print-config"

    def publish_artifact(self, kind: str) -> str:
        self.calls.append(("publish", kind))
        return "must-not-print-config"

    def restore_config(self) -> str:
        self.calls.append(("rollback", None))
        return "must-not-print-config"

    def seal(self, outcome: str) -> str:
        self.calls.append(("seal", outcome))
        return "must-not-print-hashes"

    def close_lock(self, role: str) -> str:
        self.calls.append(("close", role))
        return "must-not-print-lock-tokens"


class SchemaContractTest(unittest.TestCase):
    def setUp(self) -> None:
        self.layout = types.SimpleNamespace(
            lock_uid=7, lock_gid=8, config_uid=9, config_gid=10,
            tool_revision="c" * 40, readiness_sha256="d" * 64,
        )
        self.locks_raw = atomic._encode_json({
            "schema": atomic.LOCKS_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "uid": 7,
            "gid": 8,
            "deploy_token": "mp-feed-config-20260830-deploy-" + "1" * 64,
            "pilot_token": "mp-feed-config-20260830-pilot-" + "2" * 64,
        })
        self.locks = atomic._parse_lock_plan(self.locks_raw, self.layout)

    def identity(self, sha: str, inode: int) -> dict[str, object]:
        return {
            "sha256": sha,
            "dev": 101,
            "ino": inode,
            "uid": 9,
            "gid": 10,
            "mode": 0o640,
            "nlink": 1,
            "size": 40,
        }

    def lock_identity(self, token: str, inode: int) -> dict[str, object]:
        return {
            "token": token,
            "directory_dev": 202,
            "directory_ino": inode,
            "owner_dev": 202,
            "owner_ino": inode + 1,
            "uid": 7,
            "gid": 8,
        }

    def test_exact_lock_prepare_and_terminal_schemas_parse_cross_platform(self) -> None:
        prepare_raw = atomic._encode_json({
            "schema": atomic.PREPARE_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "locks_json_sha256": self.locks.document_sha256,
            "before": self.identity("a" * 64, 301),
            "after": self.identity("b" * 64, 302),
            "locks": {
                "deploy": self.lock_identity(self.locks.deploy_token, 401),
                "pilot": self.lock_identity(self.locks.pilot_token, 501),
            },
        })
        prepare = atomic._parse_prepare(prepare_raw, self.layout, self.locks)
        self.assertEqual(prepare.document_sha256, hashlib.sha256(prepare_raw).hexdigest())
        terminal = atomic._parse_terminal(atomic._encode_json({
            "schema": atomic.TERMINAL_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "outcome": "finalize",
            "locks_json_sha256": self.locks.document_sha256,
            "prepare_sha256": prepare.document_sha256,
            "config_sha256": prepare.after.sha256,
            "config_dev": prepare.after.dev,
            "config_ino": prepare.after.ino,
        }))
        self.assertEqual(terminal.outcome, "finalize")

    def test_documents_reject_duplicates_extra_lines_and_bad_abort_fields(self) -> None:
        duplicate = self.locks_raw.replace(b'{"schema":', b'{"schema":"x","schema":', 1)
        with self.assertRaisesRegex(atomic.AtomicRefusal, "^document_duplicate_key_refused$"):
            atomic._parse_lock_plan(duplicate, self.layout)
        with self.assertRaisesRegex(atomic.AtomicRefusal, "^document_encoding_refused$"):
            atomic._parse_lock_plan(self.locks_raw + b"\n", self.layout)
        bad_abort = atomic._encode_json({
            "schema": atomic.TERMINAL_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "c" * 40,
            "readiness_sha256": "d" * 64,
            "outcome": "abort",
            "locks_json_sha256": self.locks.document_sha256,
            "prepare_sha256": "a" * 64,
            "config_sha256": None,
            "config_dev": None,
            "config_ino": None,
        })
        with self.assertRaisesRegex(atomic.AtomicRefusal, "^terminal_abort_fields_refused$"):
            atomic._parse_terminal(bad_abort)

    def test_lock_and_prepare_documents_reject_revision_substitution(self) -> None:
        substituted = json.loads(self.locks_raw)
        substituted["tool_revision"] = "e" * 40
        with self.assertRaisesRegex(atomic.AtomicRefusal, "^locks_tool_revision_refused$"):
            atomic._parse_lock_plan(atomic._encode_json(substituted), self.layout)

        prepare = {
            "schema": atomic.PREPARE_SCHEMA,
            "operation_id": atomic.OPERATION_ID,
            "tool_revision": "e" * 40,
            "readiness_sha256": "d" * 64,
            "locks_json_sha256": self.locks.document_sha256,
            "before": self.identity("a" * 64, 301),
            "after": self.identity("b" * 64, 302),
            "locks": {
                "deploy": self.lock_identity(self.locks.deploy_token, 401),
                "pilot": self.lock_identity(self.locks.pilot_token, 501),
            },
        }
        with self.assertRaisesRegex(atomic.AtomicRefusal, "^prepare_readiness_binding_refused$"):
            atomic._parse_prepare(atomic._encode_json(prepare), self.layout, self.locks)

    def test_only_strict_lock_plan_prefixes_are_discardable_scratch(self) -> None:
        for length in (0, 17, 91, len(self.locks_raw) - 1):
            self.assertTrue(atomic._is_torn_lock_plan_prefix(self.locks_raw[:length], self.layout))
        self.assertFalse(atomic._is_torn_lock_plan_prefix(self.locks_raw, self.layout))
        self.assertFalse(atomic._is_torn_lock_plan_prefix(b"foreign-lock-plan", self.layout))

    def test_source_has_no_flock_or_destructive_namespace_fallback_calls(self) -> None:
        tree = ast.parse((MODULE_DIRECTORY / "atomic_ops.py").read_text(encoding="utf-8"))
        calls: set[str] = set()
        imports: set[str] = set()
        for node in ast.walk(tree):
            if isinstance(node, (ast.Import, ast.ImportFrom)):
                names = node.names if isinstance(node, ast.Import) else [types.SimpleNamespace(name=node.module or "")]
                imports.update(item.name.split(".")[0] for item in names)
            if isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute):
                calls.add(node.func.attr)
        self.assertNotIn("fcntl", imports)
        self.assertTrue({"rename", "replace", "remove", "rmdir", "system"}.isdisjoint(calls))
        self.assertIn("unlink", calls)
        source = (MODULE_DIRECTORY / "atomic_ops.py").read_text(encoding="utf-8")
        self.assertEqual(source.count("os.unlink("), 1)
        self.assertIn("_discard_torn_lock_plan_before_effects", source)


class CliContractTest(unittest.TestCase):
    def invoke(self, arguments: list[str], fake: FakeOps | None = None):
        stdout = io.StringIO()
        stderr = io.StringIO()
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(atomic, "production_layout", return_value=object()))
            if fake is not None:
                stack.enter_context(mock.patch.object(atomic, "AtomicOps", return_value=fake))
            with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
                result = atomic.main(arguments)
        return result, stdout.getvalue(), stderr.getvalue()

    def test_status_output_is_exact_closed_json(self) -> None:
        result, stdout, stderr = self.invoke(["atomic_ops.py", "status"], FakeOps())
        self.assertEqual(result, 0)
        self.assertEqual(stdout, '{"deploy_lock":"foreign","pilot_lock":"malformed"}\n')
        self.assertEqual(stderr, "")

    def test_every_success_uses_exact_generic_result_and_never_prints_returned_data(self) -> None:
        expected = {
            "init-locks": ("init", None),
            "init-swap-stage": ("init-swap-stage", None),
            "acquire-deploy": ("acquire", "deploy"),
            "acquire-pilot": ("acquire", "pilot"),
            "publish-preimage": ("publish", "preimage"),
            "publish-swap": ("publish", "swap"),
            "publish-prepare": ("publish", "prepare"),
            "publish-pending": ("publish", "pending"),
            "exchange-apply": ("apply", None),
            "exchange-rollback": ("rollback", None),
            "seal-finalize": ("seal", "finalize"),
            "seal-rollback": ("seal", "rollback"),
            "seal-abort": ("seal", "abort"),
            "close-pilot": ("close", "pilot"),
            "close-deploy": ("close", "deploy"),
        }
        for verb, call in expected.items():
            with self.subTest(verb=verb):
                fake = FakeOps()
                result, stdout, stderr = self.invoke(["atomic_ops.py", verb], fake)
                self.assertEqual(result, 0)
                self.assertEqual(stdout, '{"result":"' + verb + '-ok"}\n')
                self.assertEqual(stderr, "")
                self.assertEqual(fake.calls, [call])
                self.assertNotIn("must-not-print", stdout)

    def test_paths_hashes_values_old_verbs_and_extra_arguments_are_refused(self) -> None:
        cases = (
            ["atomic_ops.py"],
            ["atomic_ops.py", "publish-deploy-lock"],
            ["atomic_ops.py", "status", "/tmp/path"],
            ["atomic_ops.py", "exchange-apply", "a" * 64],
            ["atomic_ops.py", "init-locks", "token=value"],
        )
        for arguments in cases:
            with self.subTest(arguments=arguments):
                result, stdout, stderr = self.invoke(list(arguments))
                self.assertEqual(result, 64)
                self.assertEqual(stdout, "")
                self.assertEqual(stderr, "refused=usage\n")


if __name__ == "__main__":
    unittest.main(verbosity=2)
