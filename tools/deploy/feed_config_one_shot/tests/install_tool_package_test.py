#!/usr/bin/python3
"""Native tests for the deterministic feed-repair tool package installer."""

from __future__ import annotations

import hashlib
import importlib.util
import json
import os
from pathlib import Path
import select
import shlex
import signal
import shutil
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

try:
    import fcntl
except ImportError:  # pragma: no cover - native Linux gate
    fcntl = None


MODULE_PATH = Path(__file__).resolve().parents[1] / "install_tool_package.py"
SPEC = importlib.util.spec_from_file_location("install_tool_package", MODULE_PATH)
assert SPEC is not None and SPEC.loader is not None
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)


def canonical(value: dict) -> bytes:
    return (json.dumps(value, ensure_ascii=False, separators=(",", ":")) + "\n").encode()


class ToolPackageTest(unittest.TestCase):
    def setUp(self) -> None:
        if os.name != "posix":
            self.skipTest("native POSIX ownership and atomic rename semantics required")
        if not sys.platform.startswith("linux") or fcntl is None:
            self.skipTest("native Linux flock descriptor semantics required")
        if not hasattr(os, "geteuid") or os.geteuid() != 0:
            self.skipTest("native root ownership semantics required")
        if shutil.which("git") is None:
            self.skipTest("git required")
        self.temporary = Path(tempfile.mkdtemp(prefix="mp-tool-package-"))
        os.chmod(self.temporary, 0o755)
        self.repository = self.temporary / "repository"
        self.repository.mkdir()
        self._git("init")
        self._git("config", "user.name", "Tool Package Test")
        self._git("config", "user.email", "tool-package@example.invalid")
        for index, spec in enumerate(MODULE.SOURCES, start=1):
            source = self.repository / spec.repository_path
            source.parent.mkdir(parents=True, exist_ok=True)
            source.write_bytes(f"fixed {spec.name} source {index}\n".encode())
            os.chmod(source, 0o755 if spec.name in ("launcher.sh", "receiver.sh") else 0o644)
        self._git("add", ".")
        self._git("commit", "-m", "fixture")
        self.revision = self._git("rev-parse", "HEAD").strip()

        self.deploy = self.temporary / "production" / "deploy"
        self.deploy.mkdir(parents=True)
        os.chmod(self.temporary / "production", 0o755)
        self.root_uid = 0
        self.root_gid = 0
        self.receiver_uid = 23456
        self.receiver_gid = 23457
        self.receiver_baseline = b"reviewed live receiver baseline\n"
        os.chown(self.deploy, self.root_uid, self.receiver_gid)
        os.chmod(self.deploy, 0o750)
        self.state = self.temporary / "production" / "deploy-state"
        self.state.mkdir()
        os.chown(self.state, self.receiver_uid, self.receiver_gid)
        os.chmod(self.state, 0o750)
        self.current_sha = self.state / "current.sha"
        self.current_sha.write_text(MODULE.PORTAL_REVISION + "\n", encoding="ascii")
        os.chown(self.current_sha, self.receiver_uid, self.receiver_gid)
        os.chmod(self.current_sha, 0o644)
        self.identity_root = self.temporary / "identity"
        self.identity_root.mkdir()
        self.app_root = self.identity_root / "ewid"
        self.app_root.mkdir()
        self.id_release_lock = self.identity_root / ".ewid-shared-host-operation.lock"
        self.id_deploy_lock = self.app_root / ".deploy.lock"
        for path in (self.id_release_lock, self.id_deploy_lock):
            path.write_bytes(b"")
            os.chmod(path, 0o600)
        self.backups = self.state / "backups"
        self.backups.mkdir()
        os.chown(self.backups, self.receiver_uid, self.receiver_gid)
        os.chmod(self.backups, 0o750)
        self.deploy_marker = self.backups / ".mp-deploy.lock"
        self.pilot_marker = self.state / ".snmp-health-pilot-operation.lock"
        self.deploy_token = "lock-1234-" + "a" * 24
        self.pilot_token = "lock-1234-" + "b" * 24
        for path, token in (
            (self.deploy_marker, self.deploy_token),
            (self.pilot_marker, self.pilot_token),
        ):
            path.mkdir(mode=0o755)
            os.chown(path, self.receiver_uid, self.receiver_gid)
            os.chmod(path, 0o755)
            owner = path / "owner"
            owner.write_text(token + "\n", encoding="ascii")
            os.chown(owner, self.receiver_uid, self.receiver_gid)
            os.chmod(owner, 0o644)
        self.sudoers = self.temporary / "etc" / "sudoers.d"
        self.sudoers.mkdir(parents=True)
        os.chmod(self.sudoers, 0o750)
        self.sudo_rule = self.sudoers / "8west-milepost-feed-config-repair-20260830"
        self.visudo = self.temporary / "usr" / "sbin" / "visudo"
        self.visudo.parent.mkdir(parents=True)
        self.visudo.write_text(
            "#!/usr/bin/python3\n"
            "import pathlib\n"
            "import sys\n"
            "if len(sys.argv) != 3 or sys.argv[1] != '-cf':\n"
            "    raise SystemExit(2)\n"
            "path = pathlib.Path(sys.argv[2])\n"
            "path.read_bytes()\n"
            "sys.stdout.write(str(path) + ': parsed OK\\n')\n",
            encoding="ascii",
        )
        os.chmod(self.visudo, 0o755)
        self.layout = MODULE.Layout(
            self.deploy / "feed-config-repair-20260830",
            self.deploy / "receiver.sh",
            self.current_sha,
            self.state / "feed-config-repair-20260830",
            self.state / "feed-config-repair-20260830" / "controller.lock",
            self.id_release_lock,
            self.id_deploy_lock,
            self.deploy_marker,
            self.pilot_marker,
            self.sudo_rule,
            self.visudo,
            self.root_uid,
            self.root_gid,
            self.receiver_uid,
            self.receiver_gid,
            hashlib.sha256(self.receiver_baseline).hexdigest(),
            len(self.receiver_baseline),
            (self.temporary, self.deploy.parent),
        )
        self._restore_receiver_baseline()
        self.saved_descriptors: dict[int, int] = {}
        for descriptor, path, directory in (
            (7, self.id_release_lock, False),
            (8, self.id_deploy_lock, False),
            (30, self.deploy_marker, True),
            (31, self.pilot_marker, True),
        ):
            try:
                self.saved_descriptors[descriptor] = os.dup(descriptor)
            except OSError:
                pass
            flags = os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW
            if directory:
                flags |= os.O_DIRECTORY
            source = os.open(path, flags)
            fcntl.flock(source, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if source != descriptor:
                os.dup2(source, descriptor, inheritable=True)
                os.close(source)
            else:
                os.set_inheritable(descriptor, True)
        try:
            self.saved_descriptors[10] = os.dup(10)
        except OSError:
            pass
        receipt_read, receipt_write = os.pipe2(os.O_CLOEXEC | os.O_NONBLOCK)
        if receipt_read == 10:
            replacement = fcntl.fcntl(receipt_read, fcntl.F_DUPFD_CLOEXEC, 40)
            os.close(receipt_read)
            receipt_read = replacement
        if receipt_write != 10:
            os.dup2(receipt_write, 10, inheritable=True)
            os.close(receipt_write)
        else:
            os.set_inheritable(10, True)
        self.receipt_read = receipt_read
        self.run_id = "c" * 32
        self.saved_environment = {
            name: value for name, value in os.environ.items() if name.startswith("EWID_")
        }
        for name in list(os.environ):
            if name.startswith("EWID_"):
                os.environ.pop(name)
        supervisor_values = {
            "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED": "1",
            "EWID_SHARED_LOCK_INHERITED": "1",
            "EWID_SHARED_LOCK_RUN_ID": self.run_id,
            "EWID_SHARED_LOCK_FDS_READY": "1",
            "EWID_SHARED_OPERATION_SUPERVISED": "1",
            "EWID_SHARED_APP_ROOT_ID": MODULE._file_id(self.app_root.stat()),
            "EWID_SHARED_OUTER_PARENT_ID": MODULE._file_id(self.identity_root.stat()),
            "EWID_SHARED_OUTER_LOCK_ID": MODULE._file_id(self.id_release_lock.stat()),
            "EWID_SHARED_ID_LOCK_ID": MODULE._file_id(self.id_deploy_lock.stat()),
            "EWID_SHARED_OUTER_LOCK_FD": "7",
            "EWID_SHARED_ID_LOCK_FD": "8",
            "EWID_SHARED_MILEPOST_LOCK_FD": "30",
            "EWID_SHARED_PILOT_LOCK_FD": "31",
            "EWID_SHARED_MILEPOST_TOKEN": self.deploy_token,
            "EWID_SHARED_MILEPOST_PARENT_ID": MODULE._file_id(self.backups.stat()),
            "EWID_SHARED_MILEPOST_LOCK_ID": MODULE._file_id(self.deploy_marker.stat()),
            "EWID_SHARED_MILEPOST_OWNER_ID": MODULE._file_id(
                (self.deploy_marker / "owner").stat()
            ),
            "EWID_SHARED_PILOT_TOKEN": self.pilot_token,
            "EWID_SHARED_PILOT_PARENT_ID": MODULE._file_id(self.state.stat()),
            "EWID_SHARED_PILOT_LOCK_ID": MODULE._file_id(self.pilot_marker.stat()),
            "EWID_SHARED_PILOT_OWNER_ID": MODULE._file_id(
                (self.pilot_marker / "owner").stat()
            ),
            "EWID_SHARED_OPERATION_RECEIPT_FD": "10",
            "EWID_SHARED_OPERATION_RECEIPT_ID": MODULE._file_id(os.fstat(10)),
        }
        os.environ.update(supervisor_values)
        self.package = self.temporary / "package"
        MODULE.build_package(self.repository, self.package, self.revision, self.layout)
        self.manifest_sha256 = hashlib.sha256(
            (self.package / "install-manifest.json").read_bytes()
        ).hexdigest()
        self.publisher_calls = 0

    def tearDown(self) -> None:
        for descriptor in (7, 8, 10, 30, 31):
            try:
                os.close(descriptor)
            except OSError:
                pass
            if descriptor in getattr(self, "saved_descriptors", {}):
                os.dup2(self.saved_descriptors[descriptor], descriptor)
                os.close(self.saved_descriptors[descriptor])
        try:
            os.close(self.receipt_read)
        except (AttributeError, OSError):
            pass
        for name in list(os.environ):
            if name.startswith("EWID_"):
                os.environ.pop(name)
        os.environ.update(getattr(self, "saved_environment", {}))
        shutil.rmtree(self.temporary, ignore_errors=True)

    def _git(self, *arguments: str) -> str:
        return subprocess.check_output(
            ["git", "-C", str(self.repository), *arguments],
            text=True,
            stderr=subprocess.DEVNULL,
        )

    def _restore_receiver_baseline(self) -> None:
        if os.path.lexists(self.layout.receiver):
            self.layout.receiver.unlink()
        self.layout.receiver.write_bytes(self.receiver_baseline)
        os.chown(self.layout.receiver, self.root_uid, self.receiver_gid)
        os.chmod(self.layout.receiver, 0o750)

    @staticmethod
    def _identity(seed: int, mode: int = 0o640) -> dict:
        return {
            "sha256": hashlib.sha256(str(seed).encode()).hexdigest(),
            "dev": seed,
            "ino": seed + 100,
            "uid": os.getuid(),
            "gid": os.getgid(),
            "mode": mode,
            "nlink": 1,
            "size": seed + 10,
        }

    def publish_readiness(
        self,
        layout,
        revision: str,
        *,
        receipt_tool_revision: str | None = None,
        receipt_portal_revision: str | None = None,
        extra_file: bool = False,
        noncanonical: bool = False,
    ) -> str:
        """Fixture equivalent of the installed launcher's readiness-only mode."""

        self.publisher_calls += 1
        self.assertTrue((layout.tool_root / "launcher.sh").is_file())
        self.assertTrue((layout.tool_root / "config_source_exec.py").is_file())
        self.assertTrue((layout.tool_root / "install_tool_package.py").is_file())
        installed = {}
        for spec in MODULE.SOURCES:
            target = layout.receiver if spec.name == "receiver.sh" else layout.tool_root / spec.name
            installed[spec.name] = MODULE._snapshot(target, "fixture_snapshot_refused")
        manifest = MODULE._snapshot(
            layout.tool_root / "install-manifest.json",
            "fixture_manifest_refused",
            MODULE.MAX_JSON_BYTES,
        )
        value = {
            "schema": MODULE.READINESS_SCHEMA,
            "tool_revision": receipt_tool_revision or revision,
            "portal_revision": receipt_portal_revision or MODULE.PORTAL_REVISION,
            "manifest": manifest.readiness_identity(),
            "files": {
                spec.name: installed[spec.name].readiness_identity()
                for spec in MODULE.SOURCES
            },
            "receiver_config": self._identity(11, 0o600),
            "receiver_contract_sha256": hashlib.sha256(b"receiver-contract").hexdigest(),
            "id_config": self._identity(22),
            "id_config_chain_sha256": hashlib.sha256(b"id-config-chain").hexdigest(),
        }
        raw = canonical(value)
        if noncanonical:
            raw = json.dumps(value, indent=2).encode() + b"\n"
        readiness_path = layout.tool_root / "readiness.json"
        if readiness_path.exists():
            self.assertEqual(readiness_path.read_bytes(), raw)
        else:
            MODULE._write_file(
                readiness_path,
                raw,
                0o600,
                layout.root_uid,
                layout.root_gid,
            )
        if extra_file:
            (layout.tool_root / "unexpected").write_text("extra", encoding="ascii")
        return hashlib.sha256(raw).hexdigest()

    def refusal(self, code: str, function, *arguments) -> None:
        with self.assertRaises(MODULE.InstallRefusal) as caught:
            function(*arguments)
        self.assertEqual(caught.exception.code, code)

    def test_manifest_is_canonical_and_matches_controller_schema(self) -> None:
        self.assertEqual(
            MODULE.Layout.production(resolve_identities=False).protected_milepost_ancestry,
            tuple(
                Path(value)
                for value in (
                    "/",
                    "/srv",
                    "/srv/8west",
                    "/srv/8west/apps",
                    "/srv/8west/apps/milepost",
                )
            ),
        )
        data = (self.package / "install-manifest.json").read_bytes()
        self.assertEqual(data.count(b"\n"), 1)
        value = json.loads(data)
        self.assertEqual(
            list(value),
            ["schema", "tool_revision", "portal_revision", "files", "receiver_contract"],
        )
        self.assertEqual(value["schema"], MODULE.MANIFEST_SCHEMA)
        self.assertEqual(value["tool_revision"], self.revision)
        self.assertEqual(value["portal_revision"], MODULE.PORTAL_REVISION)
        self.assertEqual(list(value["files"]), [spec.name for spec in MODULE.SOURCES])
        self.assertEqual(
            value["receiver_contract"],
            {
                "command_prefix": "milepost-feed-config-",
                "launcher": str(self.layout.tool_root / "launcher.sh"),
                "modes": ["plan", "apply", "finalize", "recover", "rollback"],
                "identity_frame": "lowercase-hex40-newline-lowercase-hex64-newline",
            },
        )
        self.assertEqual(canonical(value), data)

    def test_build_cli_emits_the_machine_manifest_digest_for_transport(self) -> None:
        output = self.temporary / "cli-package"
        environment = os.environ.copy()
        environment["GITHUB_SHA"] = self.revision
        environment["PYTHONDONTWRITEBYTECODE"] = "1"
        completed = subprocess.run(
            [
                sys.executable,
                "-B",
                str(MODULE_PATH),
                "build",
                str(self.repository),
                str(output),
            ],
            check=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=environment,
            text=True,
        )
        receipt = json.loads(completed.stdout)
        self.assertEqual(receipt["ok"], True)
        self.assertEqual(receipt["operation"], "build")
        self.assertEqual(receipt["tool_revision"], self.revision)
        self.assertEqual(
            receipt["manifest_sha256"],
            hashlib.sha256((output / "install-manifest.json").read_bytes()).hexdigest(),
        )

    def test_real_readiness_subprocess_receives_exact_four_lock_contract(self) -> None:
        self.layout.tool_root.mkdir(mode=0o700)
        launcher = self.layout.tool_root / "launcher.sh"
        launcher.write_text(
            "#!/usr/bin/python3\n"
            "import json,os,re,stat,sys\n"
            "expected={'PATH','LANG','LC_ALL'}|"
            + repr(set(MODULE.SUPERVISOR_ENV_NAMES))
            + "\n"
            "assert set(os.environ)==expected\n"
            "assert 'EWID_SHARED_OPERATION_RECEIPT_FD' not in os.environ\n"
            "for descriptor in (7,8,30,31):\n"
            "    data=open(f'/proc/self/fdinfo/{descriptor}',encoding='ascii').read()\n"
            "    assert re.search(r'^lock:.*FLOCK.*WRITE',data,re.MULTILINE)\n"
            "assert stat.S_ISDIR(os.fstat(30).st_mode)\n"
            "assert stat.S_ISDIR(os.fstat(31).st_mode)\n"
            "try:\n"
            "    os.fstat(10)\n"
            "except OSError:\n"
            "    pass\n"
            "else:\n"
            "    raise AssertionError('fd10 leaked')\n"
            "raw=sys.stdin.buffer.read()\n"
            "assert re.fullmatch(b'[0-9a-f]{40}\\n',raw)\n"
            "revision=raw[:-1].decode('ascii')\n"
            "print(json.dumps({'result':'readiness-installed','tool_revision':revision,"
            "'readiness_sha256':'a'*64},separators=(',',':')))\n",
            encoding="ascii",
        )
        os.chmod(launcher, 0o700)
        self.assertEqual(
            MODULE._publish_readiness_with_launcher(self.layout, self.revision),
            "a" * 64,
        )

    def test_readiness_stderr_is_rejected_without_json_or_c_success(self) -> None:
        launcher_spec = next(spec for spec in MODULE.SOURCES if spec.name == "launcher.sh")
        launcher_source = self.repository / launcher_spec.repository_path
        launcher_source.write_text(
            "#!/usr/bin/python3\n"
            "import json,sys\n"
            "revision=sys.stdin.buffer.read()[:-1].decode('ascii')\n"
            "sys.stderr.write('forbidden-stderr')\n"
            "print(json.dumps({'result':'readiness-installed','tool_revision':revision,"
            "'readiness_sha256':'a'*64},separators=(',',':')))\n",
            encoding="ascii",
        )
        os.chmod(launcher_source, 0o755)
        self._git("add", launcher_spec.repository_path)
        self._git("commit", "-m", "stderr launcher fixture")
        revision = self._git("rev-parse", "HEAD").strip()
        package = self.temporary / "stderr-package"
        MODULE.build_package(self.repository, package, revision, self.layout)
        manifest_sha256 = hashlib.sha256(
            (package / "install-manifest.json").read_bytes()
        ).hexdigest()
        output_read, output_write = os.pipe2(os.O_CLOEXEC | os.O_NONBLOCK)
        try:
            self.refusal(
                "readiness_publisher_failed",
                MODULE.install_package,
                package,
                revision,
                manifest_sha256,
                self.layout,
                None,
                10,
                output_write,
            )
            with self.assertRaises(BlockingIOError):
                os.read(self.receipt_read, 1)
            with self.assertRaises(BlockingIOError):
                os.read(output_read, 1)
            self.assertTrue(self.deploy_marker.is_dir())
            self.assertTrue(self.pilot_marker.is_dir())
            self.assertTrue(package.is_dir())
            self.assertTrue(self.layout.tool_root.is_dir())
            self.assertFalse((self.layout.tool_root / "readiness.json").exists())
        finally:
            os.close(output_read)
            os.close(output_write)

    def test_build_refuses_a_worktree_byte_not_in_exact_git_commit(self) -> None:
        source = self.repository / MODULE.SOURCES[0].repository_path
        source.write_bytes(b"tampered but not committed\n")
        self.refusal(
            "source_git_content_mismatch",
            MODULE.build_package,
            self.repository,
            self.temporary / "bad-package",
            self.revision,
            self.layout,
        )

    def test_build_refuses_a_missing_or_symlinked_source(self) -> None:
        source = self.repository / MODULE.SOURCES[1].repository_path
        source.unlink()
        source.symlink_to(self.repository / MODULE.SOURCES[0].repository_path)
        self.refusal(
            "source_file_refused",
            MODULE.build_package,
            self.repository,
            self.temporary / "bad-package",
            self.revision,
            self.layout,
        )

    def test_build_ignores_git_replace_refs_and_uses_the_literal_commit(self) -> None:
        source = self.repository / MODULE.SOURCES[0].repository_path
        original = source.read_bytes()
        source.write_bytes(b"replacement commit content\n")
        self._git("add", MODULE.SOURCES[0].repository_path)
        self._git("commit", "-m", "replacement target")
        replacement = self._git("rev-parse", "HEAD").strip()
        self._git("checkout", "--detach", self.revision)
        self.assertEqual(source.read_bytes(), original)
        self._git("replace", self.revision, replacement)
        output = self.temporary / "replace-safe-package"
        MODULE.build_package(self.repository, output, self.revision, self.layout)
        manifest = json.loads((output / "install-manifest.json").read_bytes())
        self.assertEqual(manifest["tool_revision"], self.revision)
        self.assertEqual(
            manifest["files"][MODULE.SOURCES[0].name]["sha256"],
            hashlib.sha256(original).hexdigest(),
        )

    def test_git_trust_is_process_local_and_exactly_one_repository(self) -> None:
        captured_environments: list[dict[str, str]] = []
        real_run = subprocess.run

        def capture_run(*arguments, **keywords):
            captured_environments.append(dict(keywords["env"]))
            return real_run(*arguments, **keywords)

        with mock.patch.object(MODULE.subprocess, "run", side_effect=capture_run):
            self.assertEqual(
                MODULE._git(self.repository, ["rev-parse", "--verify", "HEAD"])
                .decode("ascii")
                .strip(),
                self.revision,
            )
        self.assertEqual(len(captured_environments), 1)
        environment = captured_environments[0]
        self.assertEqual(environment["GIT_CONFIG_COUNT"], "1")
        self.assertEqual(environment["GIT_CONFIG_KEY_0"], "safe.directory")
        self.assertEqual(
            environment["GIT_CONFIG_VALUE_0"],
            str(self.repository.resolve(strict=True)),
        )
        self.assertEqual(environment["GIT_CONFIG_GLOBAL"], os.devnull)
        self.assertEqual(environment["GIT_CONFIG_NOSYSTEM"], "1")
        self.assertEqual(environment["GIT_NO_REPLACE_OBJECTS"], "1")
        self.assertFalse(
            any(
                name.startswith("GIT_CONFIG_KEY_") and name != "GIT_CONFIG_KEY_0"
                for name in environment
            )
        )

        untrusted = self.temporary / "untrusted-repository"
        subprocess.run(
            ["git", "init", str(untrusted)],
            check=True,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        os.chown(untrusted, self.receiver_uid, self.receiver_gid)
        self.refusal(
            "source_git_identity_refused",
            MODULE._git,
            self.repository,
            ["-C", str(untrusted), "status", "--short"],
        )

    def test_package_refuses_missing_extra_and_tampered_files(self) -> None:
        missing = self.package / MODULE.SOURCES[0].name
        saved = missing.read_bytes()
        missing.unlink()
        self.refusal(
            "package_inventory_refused",
            MODULE.verify_package,
            self.package,
            self.revision,
            self.layout,
        )
        missing.write_bytes(saved)
        (self.package / "unexpected").write_text("extra", encoding="ascii")
        self.refusal(
            "package_inventory_refused",
            MODULE.verify_package,
            self.package,
            self.revision,
            self.layout,
        )
        (self.package / "unexpected").unlink()
        missing.write_bytes(saved + b"tamper")
        self.refusal(
            "package_file_identity_mismatch",
            MODULE.verify_package,
            self.package,
            self.revision,
            self.layout,
        )

    def test_different_same_content_revision_is_rejected(self) -> None:
        self._git("commit", "--allow-empty", "-m", "same files, new revision")
        new_revision = self._git("rev-parse", "HEAD").strip()
        self.assertNotEqual(new_revision, self.revision)
        self.refusal(
            "package_tool_revision_mismatch",
            MODULE.verify_package,
            self.package,
            new_revision,
            self.layout,
        )
        newer = self.temporary / "newer-package"
        MODULE.build_package(self.repository, newer, new_revision, self.layout)
        old_manifest = json.loads((self.package / "install-manifest.json").read_bytes())
        new_manifest = json.loads((newer / "install-manifest.json").read_bytes())
        for name in old_manifest["files"]:
            self.assertEqual(
                old_manifest["files"][name]["sha256"],
                new_manifest["files"][name]["sha256"],
            )
        self.assertNotEqual(old_manifest["tool_revision"], new_manifest["tool_revision"])

    def test_revision_frame_is_exact_and_has_no_trailing_bytes(self) -> None:
        import io

        self.assertEqual(
            MODULE._read_revision_frame(io.BytesIO((self.revision + "\n").encode())),
            self.revision,
        )
        for frame in (
            self.revision.encode(),
            (self.revision.upper() + "\n").encode(),
            (self.revision + "\nextra").encode(),
        ):
            self.refusal("tool_revision_frame_refused", MODULE._read_revision_frame, io.BytesIO(frame))
        install_frame = (self.revision + "\n" + self.manifest_sha256 + "\n").encode()
        self.assertEqual(
            MODULE._read_install_frame(io.BytesIO(install_frame)),
            (self.revision, self.manifest_sha256),
        )
        for frame in (install_frame[:-1], install_frame + b"extra", install_frame.upper()):
            self.refusal(
                "install_identity_frame_refused",
                MODULE._read_install_frame,
                io.BytesIO(frame),
            )

    def test_install_publishes_exact_tree_and_does_not_touch_portal_marker(self) -> None:
        before = self.current_sha.stat()
        content = self.current_sha.read_bytes()
        result = MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertEqual(result, "installed")
        self.assertTrue(self.layout.operation_root.is_dir())
        self.assertEqual(stat.S_IMODE(self.layout.operation_root.stat().st_mode), 0o700)
        self.assertEqual(self.layout.controller_lock.read_bytes(), b"")
        self.assertEqual(stat.S_IMODE(self.layout.controller_lock.stat().st_mode), 0o600)
        self.assertEqual(
            sorted(path.name for path in self.layout.tool_root.iterdir()),
            sorted(
                [spec.name for spec in MODULE.SOURCES if spec.name != "receiver.sh"]
                + ["install-manifest.json", "readiness.json"]
            ),
        )
        for spec in MODULE.SOURCES:
            target = self.layout.receiver if spec.name == "receiver.sh" else self.layout.tool_root / spec.name
            self.assertEqual(stat.S_IMODE(target.stat().st_mode), spec.mode)
            self.assertEqual(target.read_bytes(), (self.package / spec.name).read_bytes())
        readiness_data = (self.layout.tool_root / "readiness.json").read_bytes()
        readiness = json.loads(readiness_data)
        self.assertEqual(canonical(readiness), readiness_data)
        self.assertEqual(readiness["tool_revision"], self.revision)
        self.assertEqual(readiness["portal_revision"], MODULE.PORTAL_REVISION)
        self.assertEqual(list(readiness["files"]), [spec.name for spec in MODULE.SOURCES])
        after = self.current_sha.stat()
        self.assertEqual((after.st_dev, after.st_ino), (before.st_dev, before.st_ino))
        self.assertEqual(self.current_sha.read_bytes(), content)
        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "already_installed",
        )
        self.assertEqual(self.publisher_calls, 2)

    def test_sudo_rule_is_exact_atomic_and_idempotent(self) -> None:
        self.assertFalse(self.sudo_rule.exists())
        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "installed",
        )
        launcher_sha256 = hashlib.sha256(
            (self.layout.tool_root / "launcher.sh").read_bytes()
        ).hexdigest()
        expected = MODULE._sudo_rule_bytes(self.layout, launcher_sha256)
        rule = self.sudo_rule.stat()
        self.assertEqual(self.sudo_rule.read_bytes(), expected)
        self.assertEqual((rule.st_uid, rule.st_gid), (0, 0))
        self.assertEqual(stat.S_IMODE(rule.st_mode), 0o440)
        self.assertEqual(rule.st_nlink, 1)
        self.assertEqual(stat.S_IMODE(self.sudoers.stat().st_mode), 0o750)
        self.assertEqual(expected.count(b"\n"), 5)
        self.assertTrue(expected.endswith(b"\n"))
        self.assertNotIn(b"NOPASSWD:SETENV:", expected)
        self.assertNotIn(b"install-readiness", expected)
        self.assertNotIn(b"*", expected)
        lines = expected.decode("ascii").splitlines()
        self.assertEqual(len(lines), 5)
        for line, mode in zip(lines, MODULE.SUDO_RULE_MODES, strict=True):
            self.assertEqual(
                line,
                "mpdeploy ALL=(root) NOPASSWD:NOSETENV: "
                f"sha256:{launcher_sha256} {self.layout.tool_root}/launcher.sh {mode}",
            )
        stage = self.sudoers / ("." + self.sudo_rule.name + ".stage")
        self.assertFalse(os.path.lexists(stage))
        identity = (rule.st_dev, rule.st_ino)
        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "already_installed",
        )
        after = self.sudo_rule.stat()
        self.assertEqual((after.st_dev, after.st_ino), identity)
        self.assertEqual(self.sudo_rule.read_bytes(), expected)

    def test_missing_sudo_rule_is_republished_from_the_verified_launcher(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        expected = self.sudo_rule.read_bytes()
        self.sudo_rule.unlink()
        self.assertFalse(os.path.lexists(self.sudo_rule))
        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "already_installed",
        )
        self.assertEqual(self.sudo_rule.read_bytes(), expected)
        self.assertEqual(self.sudo_rule.stat().st_nlink, 1)

    def test_existing_sudo_rule_refuses_added_missing_reordered_or_broadened_commands(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        expected = self.sudo_rule.read_bytes()
        lines = expected.splitlines(keepends=True)
        mutations = {
            "added": expected + lines[0],
            "missing": b"".join(lines[:-1]),
            "reordered": b"".join([lines[1], lines[0], *lines[2:]]),
            "path": expected.replace(
                str(self.layout.tool_root / "launcher.sh").encode("ascii"),
                b"/tmp/launcher.sh",
            ),
            "environment": expected.replace(b"NOSETENV", b"SETENV", 1),
            "shell": expected.replace(b" plan\n", b" plan;id\n", 1),
            "install-readiness": expected.replace(
                b" plan\n",
                b" install-readiness\n",
                1,
            ),
        }
        for name, mutation in mutations.items():
            with self.subTest(name=name):
                self.sudo_rule.unlink()
                MODULE._write_file(self.sudo_rule, mutation, 0o440, 0, 0)
                self.refusal(
                    "sudo_rule_refused",
                    MODULE.install_package,
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                )
                self.assertEqual(self.sudo_rule.read_bytes(), mutation)
        self.sudo_rule.unlink()
        MODULE._write_file(self.sudo_rule, expected, 0o440, 0, 0)

    def test_existing_sudo_rule_refuses_a_symlink_without_replacing_it(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        expected = self.sudo_rule.read_bytes()
        target = self.temporary / "sudo-rule-target"
        target.write_bytes(expected)
        os.chmod(target, 0o440)
        self.sudo_rule.unlink()
        self.sudo_rule.symlink_to(target)
        self.refusal(
            "sudo_rule_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertTrue(self.sudo_rule.is_symlink())
        self.assertEqual(target.read_bytes(), expected)

    def test_sudo_recovery_never_removes_a_foreign_stage(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        stage = self.sudoers / ("." + self.sudo_rule.name + ".stage")
        stage.write_bytes(b"foreign stage\n")
        os.chmod(stage, 0o440)
        self.refusal(
            "sudo_rule_recovery_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertEqual(stage.read_bytes(), b"foreign stage\n")
        self.assertTrue(self.sudo_rule.is_file())

        stage.unlink()
        self.sudo_rule.unlink()
        stage.write_bytes(b"foreign stage without final\n")
        os.chmod(stage, 0o440)
        self.refusal(
            "sudo_rule_stage_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertEqual(stage.read_bytes(), b"foreign stage without final\n")
        self.assertFalse(os.path.lexists(self.sudo_rule))

    def test_sudo_rule_refuses_target_or_parent_metadata_drift(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        os.chmod(self.sudo_rule, 0o640)
        self.refusal(
            "sudo_rule_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        os.chmod(self.sudo_rule, 0o440)
        for mode in (0o755, 0o700):
            with self.subTest(parent_mode=oct(mode)):
                os.chmod(self.sudoers, mode)
                self.refusal(
                    "sudo_rule_parent_refused",
                    MODULE.install_package,
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                )
        os.chmod(self.sudoers, 0o750)
        child = self.sudoers / "unexpected-directory"
        child.mkdir()
        self.assertNotEqual(self.sudoers.stat().st_nlink, 2)
        self.refusal(
            "sudo_rule_parent_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )

    def test_visudo_failure_is_captured_and_emits_neither_json_nor_c(self) -> None:
        self.visudo.write_text(
            "#!/usr/bin/python3\n"
            "import sys\n"
            "sys.stdout.write('unexpected output\\n')\n"
            "sys.stderr.write('captured diagnostic\\n')\n"
            "raise SystemExit(1)\n",
            encoding="ascii",
        )
        os.chmod(self.visudo, 0o755)
        output_read, output_write = os.pipe2(os.O_CLOEXEC | os.O_NONBLOCK)
        try:
            with self.assertRaises(MODULE.InstallRefusal) as caught:
                MODULE.install_package(
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                    success_fd=10,
                    success_output_fd=output_write,
                )
            self.assertEqual(caught.exception.code, "sudo_rule_visudo_refused")
            self.assertEqual(str(caught.exception), "sudo_rule_visudo_refused")
            with self.assertRaises(BlockingIOError):
                os.read(output_read, 1)
            with self.assertRaises(BlockingIOError):
                os.read(self.receipt_read, 1)
            self.assertFalse(os.path.lexists(self.sudo_rule))
            stage = self.sudoers / ("." + self.sudo_rule.name + ".stage")
            self.assertTrue(stage.is_file())
            self.assertEqual(stat.S_IMODE(stage.stat().st_mode), 0o440)
            self.assertTrue(self.deploy_marker.is_dir())
            self.assertTrue(self.pilot_marker.is_dir())
        finally:
            os.close(output_read)
            os.close(output_write)

    def test_sudo_publish_sigkill_windows_fail_closed_or_recover_exact_pair(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        expected = self.sudo_rule.read_bytes()
        stage = self.sudoers / ("." + self.sudo_rule.name + ".stage")

        for point in (
            "stage_fsync",
            "link",
            "final_fsync",
            "unlink",
            "final_parent_fsync",
        ):
            with self.subTest(point=point):
                if os.path.lexists(stage):
                    stage.unlink()
                if os.path.lexists(self.sudo_rule):
                    self.sudo_rule.unlink()
                ready_read, ready_write = os.pipe2(os.O_CLOEXEC)
                pid = os.fork()
                if pid == 0:  # pragma: no cover - parent observes exact crash state
                    os.close(ready_read)
                    real_fsync = MODULE._fsync_directory
                    real_link = os.link
                    real_unlink = os.unlink

                    def stop_here() -> None:
                        os.write(ready_write, b"S")
                        os.kill(os.getpid(), signal.SIGSTOP)

                    def crashable_fsync(path):
                        real_fsync(path)
                        if Path(path) != self.sudoers:
                            return
                        has_stage = os.path.lexists(stage)
                        has_final = os.path.lexists(self.sudo_rule)
                        if point == "stage_fsync" and has_stage and not has_final:
                            stop_here()
                        if point == "final_fsync" and has_stage and has_final:
                            stop_here()
                        if point == "final_parent_fsync" and not has_stage and has_final:
                            stop_here()

                    def crashable_link(source, destination, *arguments, **keywords):
                        result = real_link(source, destination, *arguments, **keywords)
                        if point == "link" and Path(destination) == self.sudo_rule:
                            stop_here()
                        return result

                    def crashable_unlink(path, *arguments, **keywords):
                        result = real_unlink(path, *arguments, **keywords)
                        if point == "unlink" and Path(path) == stage:
                            stop_here()
                        return result

                    try:
                        with mock.patch.object(
                            MODULE,
                            "_fsync_directory",
                            side_effect=crashable_fsync,
                        ), mock.patch.object(
                            MODULE.os,
                            "link",
                            side_effect=crashable_link,
                        ), mock.patch.object(
                            MODULE.os,
                            "unlink",
                            side_effect=crashable_unlink,
                        ):
                            MODULE.install_package(
                                self.package,
                                self.revision,
                                self.manifest_sha256,
                                self.layout,
                                self.publish_readiness,
                            )
                    except BaseException:
                        pass
                    os._exit(99)

                os.close(ready_write)
                try:
                    ready, _, _ = select.select([ready_read], [], [], 10)
                    self.assertEqual(ready, [ready_read])
                    self.assertEqual(os.read(ready_read, 1), b"S")
                    waited, status = os.waitpid(pid, os.WUNTRACED)
                    self.assertEqual(waited, pid)
                    self.assertTrue(os.WIFSTOPPED(status))
                    os.kill(pid, signal.SIGKILL)
                    _, killed_status = os.waitpid(pid, 0)
                    self.assertTrue(os.WIFSIGNALED(killed_status))
                    self.assertEqual(os.WTERMSIG(killed_status), signal.SIGKILL)
                finally:
                    os.close(ready_read)

                if point in ("stage_fsync",):
                    self.assertTrue(stage.is_file())
                    self.assertFalse(os.path.lexists(self.sudo_rule))
                    self.assertEqual(stage.stat().st_nlink, 1)
                elif point in ("link", "final_fsync"):
                    self.assertTrue(stage.is_file())
                    self.assertTrue(self.sudo_rule.is_file())
                    self.assertEqual(stage.stat().st_ino, self.sudo_rule.stat().st_ino)
                    self.assertEqual(self.sudo_rule.stat().st_nlink, 2)
                else:
                    self.assertFalse(os.path.lexists(stage))
                    self.assertTrue(self.sudo_rule.is_file())
                    self.assertEqual(self.sudo_rule.stat().st_nlink, 1)

                if point == "stage_fsync":
                    self.refusal(
                        "sudo_rule_stage_refused",
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertTrue(stage.is_file())
                    self.assertFalse(os.path.lexists(self.sudo_rule))
                    stage.unlink()
                self.assertEqual(
                    MODULE.install_package(
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    ),
                    "already_installed",
                )
                self.assertFalse(os.path.lexists(stage))
                self.assertEqual(self.sudo_rule.read_bytes(), expected)
                self.assertEqual(self.sudo_rule.stat().st_nlink, 1)

    def test_install_refuses_swapped_tool_or_portal_readiness_identity(self) -> None:
        self.refusal(
            "installed_revision_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            lambda layout, revision: self.publish_readiness(
                layout,
                revision,
                receipt_tool_revision="1" * 40,
            ),
        )
        shutil.rmtree(self.layout.tool_root)
        self.refusal(
            "installed_portal_revision_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            lambda layout, revision: self.publish_readiness(
                layout,
                revision,
                receipt_portal_revision="2" * 40,
            ),
        )

    def test_install_requires_the_exact_live_portal_revision_marker(self) -> None:
        self.current_sha.write_text("1" * 40 + "\n", encoding="ascii")
        self.refusal(
            "portal_revision_marker_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.current_sha.unlink()
        self.refusal(
            "portal_revision_marker_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

    def test_installed_missing_extra_tampered_or_mixed_tree_is_rejected(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        controller = self.layout.tool_root / "Controller.php"
        controller.write_bytes(controller.read_bytes() + b"tamper")
        self.refusal(
            "package_file_identity_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )

        # Missing and extra installed files must never be silently repaired or
        # combined with a new package.
        shutil.rmtree(self.layout.tool_root)
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        (self.layout.tool_root / "StaticConfig.php").unlink()
        self.refusal(
            "installed_inventory_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        shutil.rmtree(self.layout.tool_root)
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        (self.layout.tool_root / "foreign").write_text("mixed", encoding="ascii")
        self.refusal(
            "installed_inventory_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )

    def test_noncanonical_or_extra_readiness_receipt_is_rejected(self) -> None:
        self.refusal(
            "installed_readiness_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            lambda layout, revision: self.publish_readiness(
                layout,
                revision,
                noncanonical=True,
            ),
        )
        shutil.rmtree(self.layout.tool_root)
        self.refusal(
            "installed_inventory_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            lambda layout, revision: self.publish_readiness(
                layout,
                revision,
                extra_file=True,
            ),
        )

    def test_clean_host_bootstraps_readiness_only_after_base_install_and_can_resume(self) -> None:
        self.assertFalse(self.layout.tool_root.exists())
        self.assertEqual(self.layout.receiver.read_bytes(), self.receiver_baseline)
        receiver_before = self.layout.receiver.stat()
        self.assertEqual(receiver_before.st_uid, self.root_uid)
        self.assertEqual(receiver_before.st_gid, self.receiver_gid)
        self.assertEqual(stat.S_IMODE(receiver_before.st_mode), 0o750)
        self.assertEqual(receiver_before.st_nlink, 1)
        self.assertFalse(self.layout.operation_root.exists())
        self.assertFalse(any(self.temporary.rglob("readiness.json")))
        self.assertFalse(any(self.temporary.rglob("readiness-evidence.json")))

        def interrupted(layout, revision):
            del revision
            self.assertTrue((layout.tool_root / "config_source_exec.py").is_file())
            self.assertTrue(layout.receiver.is_file())
            self.assertFalse((layout.tool_root / "readiness.json").exists())
            raise MODULE.InstallRefusal("fixture_readiness_interrupted")

        self.refusal(
            "fixture_readiness_interrupted",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            interrupted,
        )
        self.assertTrue(self.layout.tool_root.exists())
        self.assertFalse((self.layout.tool_root / "readiness.json").exists())
        package_receiver = (self.package / "receiver.sh").read_bytes()
        self.assertEqual(self.layout.receiver.read_bytes(), package_receiver)
        receiver_after = self.layout.receiver.stat()
        self.assertEqual(receiver_after.st_uid, self.receiver_uid)
        self.assertEqual(receiver_after.st_gid, self.receiver_gid)
        self.assertEqual(stat.S_IMODE(receiver_after.st_mode), 0o755)
        self.assertEqual(receiver_after.st_nlink, 1)
        self.assertEqual(
            sorted(path.name for path in self.layout.operation_root.iterdir()),
            ["controller.lock"],
        )
        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "readiness_installed",
        )
        self.assertEqual(
            MODULE._verify_install_state(
                self.layout,
                self.revision,
                self.manifest_sha256,
            ),
            "ready",
        )

    def test_install_refuses_foreign_receiver_bytes_and_metadata(self) -> None:
        mutations = {
            "foreign-bytes": lambda: self.layout.receiver.write_bytes(b"foreign receiver\n"),
            "installed-bytes-with-baseline-metadata": lambda: self.layout.receiver.write_bytes(
                (self.package / "receiver.sh").read_bytes()
            ),
            "wrong-baseline-mode": lambda: os.chmod(self.layout.receiver, 0o755),
            "wrong-baseline-owner": lambda: os.chown(
                self.layout.receiver,
                self.root_uid + 1,
                self.receiver_gid,
            ),
            "wrong-baseline-group": lambda: os.chown(
                self.layout.receiver,
                self.root_uid,
                self.receiver_gid + 1,
            ),
            "former-package-metadata": lambda: (
                os.chown(
                    self.layout.receiver,
                    self.receiver_uid,
                    self.receiver_gid,
                ),
                os.chmod(self.layout.receiver, 0o755),
            ),
        }
        for name, mutate in mutations.items():
            with self.subTest(name=name):
                self._restore_receiver_baseline()
                mutate()
                expected = (
                    "receiver_live_baseline_refused"
                    if name == "foreign-bytes"
                    else "receiver_live_metadata_refused"
                )
                self.refusal(
                    expected,
                    MODULE.install_package,
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                )
                self.assertFalse(self.layout.tool_root.exists())

        self._restore_receiver_baseline()
        extra_link = self.deploy / "receiver-hardlink"
        os.link(self.layout.receiver, extra_link)
        self.refusal(
            "receiver_live_baseline_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

        # The no-follow snapshot must reject even an approved, byte-identical
        # inode swapped between its named lstat and descriptor open.
        self._restore_receiver_baseline()
        replacement = self.deploy / ".receiver-race-replacement"
        replacement.write_bytes(self.receiver_baseline)
        os.chown(replacement, self.root_uid, self.receiver_gid)
        os.chmod(replacement, 0o750)
        original = self.deploy / ".receiver-race-original"
        original_open = os.open
        receiver_path = os.fspath(self.layout.receiver)
        swapped = False

        def swap_before_open(path, flags, *arguments, **keywords):
            nonlocal swapped
            if not swapped and os.fspath(path) == receiver_path:
                os.rename(self.layout.receiver, original)
                os.rename(replacement, self.layout.receiver)
                swapped = True
            return original_open(path, flags, *arguments, **keywords)

        with mock.patch.object(MODULE.os, "open", side_effect=swap_before_open):
            self.refusal(
                "receiver_live_baseline_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        self.assertTrue(swapped)
        self.assertFalse(self.layout.tool_root.exists())

        # Publication is followed by a second complete classification.  A
        # content+metadata rollback to the approved old state in that window
        # must therefore refuse before the root tool tree is published.
        self._restore_receiver_baseline()
        post_publish_swap = self.deploy / ".receiver-post-publish-swap"
        post_publish_swap.write_bytes(self.receiver_baseline)
        os.chown(post_publish_swap, self.root_uid, self.receiver_gid)
        os.chmod(post_publish_swap, 0o750)
        original_replace = os.replace
        post_publish_swapped = False

        def swap_after_receiver_publish(source, destination, *arguments, **keywords):
            nonlocal post_publish_swapped
            result = original_replace(source, destination, *arguments, **keywords)
            if (
                not post_publish_swapped
                and Path(destination) == self.layout.receiver
            ):
                original_replace(post_publish_swap, self.layout.receiver)
                post_publish_swapped = True
            return result

        with mock.patch.object(
            MODULE.os,
            "replace",
            side_effect=swap_after_receiver_publish,
        ):
            self.refusal(
                "receiver_publish_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        self.assertTrue(post_publish_swapped)
        self.assertFalse(self.layout.tool_root.exists())
        self.assertEqual(self.layout.receiver.read_bytes(), self.receiver_baseline)
        receiver_after_swap = self.layout.receiver.stat()
        self.assertEqual(receiver_after_swap.st_uid, self.root_uid)
        self.assertEqual(receiver_after_swap.st_gid, self.receiver_gid)
        self.assertEqual(stat.S_IMODE(receiver_after_swap.st_mode), 0o750)
        self.assertEqual(receiver_after_swap.st_nlink, 1)

    def test_crash_after_receiver_publish_is_classified_and_resumes_exactly(self) -> None:
        original_rename = os.rename

        def crash_before_tool_root(source, destination, *arguments, **keywords):
            if Path(destination) == self.layout.tool_root:
                raise OSError("fixture crash after receiver publication")
            return original_rename(source, destination, *arguments, **keywords)

        with mock.patch.object(os, "rename", side_effect=crash_before_tool_root):
            with self.assertRaisesRegex(OSError, "crash after receiver publication"):
                MODULE.install_package(
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                )

        package_receiver = MODULE._snapshot(
            self.package / "receiver.sh",
            "fixture_package_receiver_refused",
        )
        self.assertEqual(
            MODULE._classify_receiver_state(self.layout, package_receiver),
            "installed",
        )
        self.assertFalse(self.layout.tool_root.exists())
        self.assertEqual(self.layout.receiver.read_bytes(), package_receiver.data)
        receiver_after = self.layout.receiver.stat()
        self.assertEqual(receiver_after.st_uid, self.receiver_uid)
        self.assertEqual(receiver_after.st_gid, self.receiver_gid)
        self.assertEqual(stat.S_IMODE(receiver_after.st_mode), 0o755)
        self.assertEqual(receiver_after.st_nlink, 1)
        receiver_identity = (
            self.layout.receiver.stat().st_dev,
            self.layout.receiver.stat().st_ino,
        )
        preserved_stages = sorted(self.deploy.glob(".feed-config-tool-stage-*"))
        self.assertEqual(len(preserved_stages), 1)

        self.assertEqual(
            MODULE.install_package(
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            ),
            "installed",
        )
        self.assertEqual(
            (self.layout.receiver.stat().st_dev, self.layout.receiver.stat().st_ino),
            receiver_identity,
        )
        self.assertTrue(preserved_stages[0].is_dir())
        self.assertEqual(
            MODULE._verify_install_state(
                self.layout,
                self.revision,
                self.manifest_sha256,
            ),
            "ready",
        )

    def test_operation_vault_and_lock_are_created_or_verified_exactly(self) -> None:
        MODULE.install_package(
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        os.chmod(self.layout.controller_lock, 0o644)
        self.refusal(
            "controller_lock_metadata_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )

    def test_install_refuses_each_closed_supervisor_descriptor(self) -> None:
        expected = {
            7: "id_lock_fd_refused",
            8: "id_lock_fd_refused",
            30: "supervisor_marker_fd_refused",
            31: "supervisor_marker_fd_refused",
        }
        for descriptor, code in expected.items():
            with self.subTest(descriptor=descriptor):
                original = os.dup(descriptor)
                os.close(descriptor)
                try:
                    self.refusal(
                        code,
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertFalse(self.layout.operation_root.exists())
                finally:
                    os.dup2(original, descriptor, inheritable=True)
                    os.close(original)

    def test_install_refuses_each_substituted_supervisor_descriptor(self) -> None:
        substitutions = {7: 8, 8: 7, 30: 31, 31: 30}
        expected = {
            7: "id_lock_fd_refused",
            8: "id_lock_fd_refused",
            30: "supervisor_marker_fd_refused",
            31: "supervisor_marker_fd_refused",
        }
        for descriptor, substitute_source in substitutions.items():
            with self.subTest(descriptor=descriptor):
                original = os.dup(descriptor)
                substitute = os.dup(substitute_source)
                try:
                    os.dup2(substitute, descriptor, inheritable=True)
                    self.refusal(
                        expected[descriptor],
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertFalse(self.layout.operation_root.exists())
                finally:
                    os.dup2(original, descriptor, inheritable=True)
                    os.close(original)
                    os.close(substitute)

    def test_install_refuses_each_same_inode_reopened_supervisor_descriptor(self) -> None:
        paths = {
            7: (self.id_release_lock, False),
            8: (self.id_deploy_lock, False),
            30: (self.deploy_marker, True),
            31: (self.pilot_marker, True),
        }
        expected = {
            7: "id_lock_fd_refused",
            8: "id_lock_fd_refused",
            30: "supervisor_marker_fd_refused",
            31: "supervisor_marker_fd_refused",
        }
        for descriptor, (path, directory) in paths.items():
            with self.subTest(descriptor=descriptor):
                original = os.dup(descriptor)
                flags = os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW
                if directory:
                    flags |= os.O_DIRECTORY
                reopened = os.open(path, flags)
                try:
                    self.assertEqual(
                        MODULE._file_id(os.fstat(reopened)),
                        MODULE._file_id(os.fstat(descriptor)),
                    )
                    os.dup2(reopened, descriptor, inheritable=True)
                    self.refusal(
                        expected[descriptor],
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertFalse(self.layout.operation_root.exists())
                finally:
                    os.dup2(original, descriptor, inheritable=True)
                    os.close(original)
                    os.close(reopened)

    def test_install_refuses_missing_or_swapped_supervisor_environment(self) -> None:
        cases = (
            (
                "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED",
                "0",
                "supervisor_common_environment_refused",
            ),
            (
                "EWID_SHARED_LOCK_RUN_ID",
                "C" * 32,
                "supervisor_run_id_refused",
            ),
            (
                "EWID_SHARED_APP_ROOT_ID",
                os.environ["EWID_SHARED_MILEPOST_LOCK_ID"],
                "supervisor_common_identity_refused",
            ),
            (
                "EWID_SHARED_MILEPOST_LOCK_FD",
                "31",
                "supervisor_descriptor_environment_refused",
            ),
            (
                "EWID_SHARED_MILEPOST_TOKEN",
                os.environ["EWID_SHARED_PILOT_TOKEN"],
                "supervisor_marker_fd_refused",
            ),
            (
                "EWID_SHARED_MILEPOST_PARENT_ID",
                os.environ["EWID_SHARED_PILOT_PARENT_ID"],
                "supervisor_marker_parent_refused",
            ),
            (
                "EWID_SHARED_MILEPOST_LOCK_ID",
                os.environ["EWID_SHARED_PILOT_LOCK_ID"],
                "supervisor_marker_fd_refused",
            ),
            (
                "EWID_SHARED_MILEPOST_OWNER_ID",
                os.environ["EWID_SHARED_PILOT_OWNER_ID"],
                "supervisor_marker_fd_refused",
            ),
        )
        missing = "EWID_SHARED_PILOT_OWNER_ID"
        saved_missing = os.environ.pop(missing)
        try:
            self.refusal(
                "supervisor_environment_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.environ[missing] = saved_missing
        os.environ["EWID_SHARED_LOCK_RUN_ID_ALIAS"] = self.run_id
        try:
            self.refusal(
                "supervisor_environment_alias_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.environ.pop("EWID_SHARED_LOCK_RUN_ID_ALIAS", None)
        for name, replacement, code in cases:
            with self.subTest(name=name):
                original = os.environ[name]
                os.environ[name] = replacement
                try:
                    self.refusal(
                        code,
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertFalse(self.layout.operation_root.exists())
                finally:
                    os.environ[name] = original

    def test_common_app_root_and_outer_parent_are_distinct_and_not_swappable(self) -> None:
        app_name = "EWID_SHARED_APP_ROOT_ID"
        outer_name = "EWID_SHARED_OUTER_PARENT_ID"
        expected_app = MODULE._file_id(self.app_root.stat())
        expected_outer = MODULE._file_id(self.identity_root.stat())
        self.assertNotEqual(expected_app, expected_outer)
        self.assertEqual(os.environ[app_name], expected_app)
        self.assertEqual(os.environ[outer_name], expected_outer)
        MODULE._prove_supervisor_contract(
            self.layout,
            MODULE._read_supervisor_contract(os.environ),
        )

        originals = (os.environ[app_name], os.environ[outer_name])
        cases = (
            (originals[1], originals[0]),
            (originals[1], originals[1]),
            (originals[0], originals[0]),
        )
        for app_value, outer_value in cases:
            with self.subTest(app=app_value, outer=outer_value):
                os.environ[app_name] = app_value
                os.environ[outer_name] = outer_value
                try:
                    self.refusal(
                        "supervisor_common_identity_refused",
                        MODULE.install_package,
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    )
                    self.assertFalse(self.layout.operation_root.exists())
                finally:
                    os.environ[app_name], os.environ[outer_name] = originals

    def test_install_refuses_wrong_receipt_identity_direction_or_type(self) -> None:
        original_id = os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"]
        os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = "0:1"
        try:
            self.refusal(
                "success_receipt_fd_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = original_id

        retained_writer = os.dup(10)
        try:
            self.refusal(
                "success_receipt_fd_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.close(retained_writer)

        original = os.dup(10)
        read_end, write_end = os.pipe2(os.O_CLOEXEC)
        try:
            os.dup2(read_end, 10, inheritable=True)
            os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = MODULE._file_id(os.fstat(10))
            self.refusal(
                "success_receipt_fd_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.dup2(original, 10, inheritable=True)
            os.close(read_end)
            os.close(write_end)
            os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = original_id

        regular = self.temporary / "not-an-anonymous-pipe"
        regular_descriptor = os.open(
            regular,
            os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_CLOEXEC,
            0o600,
        )
        try:
            os.dup2(regular_descriptor, 10, inheritable=True)
            os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = MODULE._file_id(os.fstat(10))
            self.refusal(
                "success_receipt_fd_refused",
                MODULE.install_package,
                self.package,
                self.revision,
                self.manifest_sha256,
                self.layout,
                self.publish_readiness,
            )
        finally:
            os.dup2(original, 10, inheritable=True)
            os.close(original)
            os.close(regular_descriptor)
            os.environ["EWID_SHARED_OPERATION_RECEIPT_ID"] = original_id
        self.assertFalse(self.layout.operation_root.exists())

    def test_success_json_precedes_final_c_and_no_filesystem_read_follows_c(self) -> None:
        output_read, output_write = os.pipe2(os.O_CLOEXEC | os.O_NONBLOCK)
        original_emit = MODULE._emit_success_receipt
        original_snapshot = MODULE._snapshot
        original_release = MODULE._release_controller_install_lock
        original_sudo_proof = MODULE._prove_sudo_rule
        original_supervisor_proof = MODULE._prove_supervisor_contract
        after_c = False
        controller_released = False
        captured_output: list[bytes] = []

        def ordered_release(descriptor):
            nonlocal controller_released
            original_release(descriptor)
            controller_released = True

        def ordered_emit(descriptor, identity, expected_id):
            nonlocal after_c
            self.assertTrue(controller_released)
            raw = os.read(output_read, 4096)
            self.assertTrue(raw.endswith(b"\n"))
            self.assertEqual(raw.count(b"\n"), 1)
            self.assertEqual(canonical(json.loads(raw)), raw)
            controller = os.open(
                self.layout.controller_lock,
                os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW,
            )
            try:
                fcntl.flock(controller, fcntl.LOCK_EX | fcntl.LOCK_NB)
                fcntl.flock(controller, fcntl.LOCK_UN)
            finally:
                os.close(controller)
            captured_output.append(raw)
            original_emit(descriptor, identity, expected_id)
            after_c = True

        def guarded_snapshot(*arguments, **keywords):
            if after_c:
                raise AssertionError("filesystem read after final C")
            return original_snapshot(*arguments, **keywords)

        def guarded_sudo_proof(*arguments, **keywords):
            if after_c:
                raise AssertionError("sudo proof after final C")
            return original_sudo_proof(*arguments, **keywords)

        def guarded_supervisor_proof(*arguments, **keywords):
            if after_c:
                raise AssertionError("supervisor proof after final C")
            return original_supervisor_proof(*arguments, **keywords)

        try:
            with mock.patch.object(MODULE, "_emit_success_receipt", side_effect=ordered_emit), \
                    mock.patch.object(
                        MODULE,
                        "_release_controller_install_lock",
                        side_effect=ordered_release,
                    ), \
                    mock.patch.object(MODULE, "_snapshot", side_effect=guarded_snapshot), \
                    mock.patch.object(
                        MODULE,
                        "_prove_sudo_rule",
                        side_effect=guarded_sudo_proof,
                    ), \
                    mock.patch.object(
                        MODULE,
                        "_prove_supervisor_contract",
                        side_effect=guarded_supervisor_proof,
                    ):
                self.assertEqual(
                    MODULE.install_package(
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                        success_fd=10,
                        success_output_fd=output_write,
                    ),
                    "installed",
                )
            self.assertEqual(os.read(self.receipt_read, 2), b"C")
            self.assertEqual(os.read(self.receipt_read, 1), b"")
            self.assertEqual(len(captured_output), 1)
            value = json.loads(captured_output[0])
            self.assertEqual(value["tool_revision"], self.revision)
            self.assertEqual(value["outcome"], "installed")
        finally:
            os.close(output_read)
            os.close(output_write)

    def test_controller_close_failure_precedes_json_and_c(self) -> None:
        output_read, output_write = os.pipe2(os.O_CLOEXEC | os.O_NONBLOCK)
        try:
            with mock.patch.object(
                MODULE,
                "_release_controller_install_lock",
                side_effect=MODULE.InstallRefusal("controller_lock_close_refused"),
            ):
                self.refusal(
                    "controller_lock_close_refused",
                    MODULE.install_package,
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                    10,
                    output_write,
                )
            with self.assertRaises(BlockingIOError):
                os.read(output_read, 1)
            with self.assertRaises(BlockingIOError):
                os.read(self.receipt_read, 1)
            controller = os.open(
                self.layout.controller_lock,
                os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW,
            )
            try:
                fcntl.flock(controller, fcntl.LOCK_EX | fcntl.LOCK_NB)
            finally:
                os.close(controller)
        finally:
            os.close(output_read)
            os.close(output_write)

    def test_install_requires_the_manifest_digest_from_the_build_gate(self) -> None:
        self.refusal(
            "package_manifest_trust_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            "0" * 64,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

    def test_installer_refuses_and_preserves_a_dangling_tool_root_link(self) -> None:
        self.layout.tool_root.symlink_to(self.deploy / "missing-tool-root")
        self.refusal(
            "installed_inventory_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertTrue(self.layout.tool_root.is_symlink())

    def test_installer_refuses_a_symlinked_fixed_path_ancestor(self) -> None:
        production = self.temporary / "production"
        physical = self.temporary / "production-physical"
        production.rename(physical)
        production.symlink_to(physical, target_is_directory=True)
        self.refusal(
            "supervisor_marker_parent_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

    def test_install_requires_root_mpdeploy_0750_deploy_parent(self) -> None:
        os.chmod(self.deploy, 0o755)
        self.refusal(
            "install_parent_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())
        os.chmod(self.deploy, 0o750)
        os.chown(self.deploy, self.root_uid, self.root_gid)
        self.refusal(
            "install_parent_refused",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

    def test_existing_install_parent_drift_cannot_reach_root_publisher(self) -> None:
        def interrupt_after_base(_layout, _revision):
            raise MODULE.InstallRefusal("fixture_base_install_interrupted")

        self.refusal(
            "fixture_base_install_interrupted",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            interrupt_after_base,
        )
        self.assertFalse((self.layout.tool_root / "readiness.json").exists())
        launcher = self.layout.tool_root / "launcher.sh"
        launcher_before = launcher.read_bytes()
        tool_identity = (
            self.layout.tool_root.stat().st_dev,
            self.layout.tool_root.stat().st_ino,
        )
        publisher_calls = 0

        def unsafe_publisher(_layout, _revision):
            nonlocal publisher_calls
            publisher_calls += 1
            raise RuntimeError("unsafe root publisher reached after parent drift")

        mutations = {
            "apps-group-writable": (
                "install_ancestor_refused",
                lambda: os.chmod(self.temporary, 0o770),
            ),
            "apps-mpdeploy-owned": (
                "install_ancestor_refused",
                lambda: os.chown(
                    self.temporary,
                    self.receiver_uid,
                    self.receiver_gid,
                ),
            ),
            "milepost-group-writable": (
                "install_ancestor_refused",
                lambda: os.chmod(self.deploy.parent, 0o770),
            ),
            "milepost-mpdeploy-owned": (
                "install_ancestor_refused",
                lambda: os.chown(
                    self.deploy.parent,
                    self.receiver_uid,
                    self.receiver_gid,
                ),
            ),
            "deploy-group-writable": (
                "install_parent_refused",
                lambda: os.chmod(self.deploy, 0o770),
            ),
            "deploy-mpdeploy-owned": (
                "install_parent_refused",
                lambda: os.chown(
                    self.deploy,
                    self.receiver_uid,
                    self.receiver_gid,
                ),
            ),
        }
        for state in ("base", "ready"):
            for name, (reason, mutate) in mutations.items():
                with self.subTest(state=state, name=name):
                    mutate()
                    try:
                        self.refusal(
                            reason,
                            MODULE.install_package,
                            self.package,
                            self.revision,
                            self.manifest_sha256,
                            self.layout,
                            unsafe_publisher,
                        )
                    finally:
                        os.chown(self.temporary, self.root_uid, self.root_gid)
                        os.chmod(self.temporary, 0o755)
                        os.chown(self.deploy.parent, self.root_uid, self.root_gid)
                        os.chmod(self.deploy.parent, 0o755)
                        os.chown(self.deploy, self.root_uid, self.receiver_gid)
                        os.chmod(self.deploy, 0o750)
                    self.assertEqual(publisher_calls, 0)
                    self.assertEqual(launcher.read_bytes(), launcher_before)
                    self.assertEqual(
                        (self.layout.tool_root.stat().st_dev, self.layout.tool_root.stat().st_ino),
                        tool_identity,
                    )
            if state == "base":
                self.assertEqual(
                    MODULE.install_package(
                        self.package,
                        self.revision,
                        self.manifest_sha256,
                        self.layout,
                        self.publish_readiness,
                    ),
                    "readiness_installed",
                )
                self.assertTrue((self.layout.tool_root / "readiness.json").is_file())

    def test_launcher_boundary_rejects_renamable_or_substitutable_tool_paths(self) -> None:
        launcher_source = (MODULE_PATH.parent / "launcher.sh").read_text(encoding="utf-8")
        lock_start = launcher_source.index("lock_named_metadata() {")
        lock_end = launcher_source.index("\n}\n\nprove_open_lock()", lock_start) + 2
        lock_functions = launcher_source[lock_start:lock_end]
        ancestry_start = launcher_source.index("prove_root_directory() {")
        ancestry_end = launcher_source.index("\n}\n\nprove_tool_boundary()", ancestry_start) + 2
        ancestry_functions = launcher_source[ancestry_start:ancestry_end]
        start = launcher_source.index("prove_tool_boundary() {")
        end = launcher_source.index("\n}\n\nmpdeploy_gid=", start) + 2
        boundary_function = launcher_source[start:end]
        fixture_root = self.temporary / "launcher-boundary"

        def create_boundary():
            shutil.rmtree(fixture_root, ignore_errors=True)
            milepost = fixture_root / "milepost"
            deploy = milepost / "deploy"
            tool_root = deploy / "feed-config-repair-20260830"
            tool_root.mkdir(parents=True)
            os.chown(milepost, self.root_uid, self.root_gid)
            os.chmod(milepost, 0o755)
            os.chown(deploy, self.root_uid, self.receiver_gid)
            os.chmod(deploy, 0o750)
            os.chown(tool_root, self.root_uid, self.root_gid)
            os.chmod(tool_root, 0o700)
            paths = {
                "launcher": tool_root / "launcher.sh",
                "controller": tool_root / "Controller.php",
                "config-source": tool_root / "config_source_exec.py",
            }
            for name, path in paths.items():
                path.write_bytes((name + " fixture\n").encode("ascii"))
                os.chown(path, self.root_uid, self.root_gid)
                os.chmod(path, 0o700 if name == "launcher" else 0o600)
            return milepost, deploy, tool_root, paths

        def prove(boundary) -> subprocess.CompletedProcess:
            milepost, deploy, tool_root, paths = boundary
            arguments = [
                milepost,
                deploy,
                tool_root,
                paths["launcher"],
                paths["controller"],
                paths["config-source"],
                str(self.receiver_gid),
            ]
            script = boundary_function + "\nprove_tool_boundary " + " ".join(
                shlex.quote(os.fspath(value)) for value in arguments
            )
            return subprocess.run(
                ["/bin/bash", "-p", "-c", script],
                check=False,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env={"PATH": "/usr/bin:/bin", "LANG": "C", "LC_ALL": "C"},
            )

        self.assertEqual(prove(create_boundary()).returncode, 0)
        mutations = {
            "milepost-writable": lambda value: os.chmod(value[0], 0o775),
            "milepost-owned": lambda value: os.chown(
                value[0], self.receiver_uid, self.receiver_gid
            ),
            "deploy-writable": lambda value: os.chmod(value[1], 0o770),
            "deploy-owned": lambda value: os.chown(
                value[1], self.receiver_uid, self.receiver_gid
            ),
            "tool-writable": lambda value: os.chmod(value[2], 0o770),
            "tool-owned": lambda value: os.chown(
                value[2], self.receiver_uid, self.receiver_gid
            ),
            "launcher-hardlink": lambda value: os.link(
                value[3]["launcher"], value[2] / "launcher-hardlink"
            ),
            "controller-owned": lambda value: os.chown(
                value[3]["controller"], self.receiver_uid, self.receiver_gid
            ),
            "config-source-writable": lambda value: os.chmod(
                value[3]["config-source"], 0o660
            ),
            "config-source-link": lambda value: (
                value[3]["config-source"].rename(value[2] / "config-source.real"),
                value[3]["config-source"].symlink_to(value[2] / "config-source.real"),
            ),
        }
        for name, mutate in mutations.items():
            with self.subTest(name=name):
                boundary = create_boundary()
                mutate(boundary)
                self.assertNotEqual(prove(boundary).returncode, 0)

        def prove_empty_lock(path: Path) -> subprocess.CompletedProcess:
            script = lock_functions + "\nprove_named_empty_lock " + shlex.quote(os.fspath(path))
            return subprocess.run(
                ["/bin/bash", "-p", "-c", script],
                check=False,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env={"PATH": "/usr/bin:/bin", "LANG": "C", "LC_ALL": "C"},
            )

        empty_result = prove_empty_lock(self.id_release_lock)
        self.assertEqual(empty_result.returncode, 0, empty_result.stderr.decode())
        self.assertRegex(
            empty_result.stdout.decode("ascii"),
            r"^regular empty file\|0\|0\|600\|1\|0\|[0-9]+\|[0-9]+\n$",
        )
        self.id_release_lock.write_bytes(b"not empty\n")
        self.assertNotEqual(prove_empty_lock(self.id_release_lock).returncode, 0)
        self.id_release_lock.write_bytes(b"")

        def prove_root_directory(path: Path) -> subprocess.CompletedProcess:
            script = ancestry_functions + "\nprove_root_directory " + shlex.quote(
                os.fspath(path)
            )
            return subprocess.run(
                ["/bin/bash", "-p", "-c", script],
                check=False,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env={"PATH": "/usr/bin:/bin", "LANG": "C", "LC_ALL": "C"},
            )

        self.assertEqual(prove_root_directory(self.temporary).returncode, 0)
        os.chmod(self.temporary, 0o775)
        try:
            self.assertNotEqual(prove_root_directory(self.temporary).returncode, 0)
        finally:
            os.chmod(self.temporary, 0o755)

    def test_production_package_path_is_exact_physical_and_closed_inventory(self) -> None:
        contract = MODULE._read_supervisor_contract(os.environ)
        expected = Path("/root") / (
            "ewid-milepost-feed-config-install-" + self.run_id
        )
        self.assertFalse(expected.exists())
        shutil.copytree(self.package, expected)
        try:
            os.chown(expected, 0, 0)
            os.chmod(expected, 0o700)
            for child in expected.iterdir():
                os.chown(child, 0, 0)
                os.chmod(child, 0o600)
            real_lstat = os.lstat
            root_stat = real_lstat("/root")
            wrong_root_fields = list(root_stat)
            wrong_root_fields[0] = stat.S_IFDIR | 0o755
            wrong_root_stat = os.stat_result(wrong_root_fields)

            def wrong_root_mode(path):
                if Path(path) == Path("/root"):
                    return wrong_root_stat
                return real_lstat(path)

            with mock.patch.object(MODULE.os, "lstat", side_effect=wrong_root_mode):
                self.refusal(
                    "production_package_root_refused",
                    MODULE._verify_production_package_path,
                    expected,
                    contract,
                )
            MODULE._verify_production_package_path(expected, contract)
            for wrong in (
                Path("/root") / ("wrong-prefix-" + self.run_id),
                Path("/root") / ("ewid-milepost-feed-config-install-" + "d" * 32),
                Path("/root") / "segment" / ".." / expected.name,
            ):
                self.refusal(
                    "production_package_path_refused",
                    MODULE._verify_production_package_path,
                    wrong,
                    contract,
                )
            (expected / "unexpected").write_bytes(b"extra")
            self.refusal(
                "production_package_inventory_refused",
                MODULE._verify_production_package_path,
                expected,
                contract,
            )
            (expected / "unexpected").unlink()
            physical = expected.with_name(expected.name + "-physical")
            expected.rename(physical)
            expected.symlink_to(physical, target_is_directory=True)
            self.refusal(
                "production_package_path_refused",
                MODULE._verify_production_package_path,
                expected,
                contract,
            )
            expected.unlink()
            physical.rename(expected)
        finally:
            if expected.is_symlink():
                expected.unlink()
            elif expected.exists():
                shutil.rmtree(expected)
            physical = expected.with_name(expected.name + "-physical")
            if physical.exists():
                shutil.rmtree(physical)

    def test_coherently_rewritten_package_still_fails_the_build_manifest_anchor(self) -> None:
        payload = self.package / "Controller.php"
        payload.write_bytes(b"coherent attacker replacement\n")
        manifest_path = self.package / "install-manifest.json"
        manifest = json.loads(manifest_path.read_bytes())
        manifest["files"]["Controller.php"]["sha256"] = hashlib.sha256(
            payload.read_bytes()
        ).hexdigest()
        manifest["files"]["Controller.php"]["size"] = payload.stat().st_size
        manifest_path.write_bytes(canonical(manifest))
        MODULE.verify_package(self.package, self.revision, self.layout)
        self.refusal(
            "package_manifest_trust_mismatch",
            MODULE.install_package,
            self.package,
            self.revision,
            self.manifest_sha256,
            self.layout,
            self.publish_readiness,
        )
        self.assertFalse(self.layout.tool_root.exists())

    def test_package_swap_after_verification_cannot_change_staged_bytes(self) -> None:
        original_verify = MODULE.verify_package
        original_controller = (self.package / "Controller.php").read_bytes()

        def verify_then_swap(*arguments):
            verified = original_verify(*arguments)
            (self.package / "Controller.php").write_bytes(b"late package swap\n")
            return verified

        with mock.patch.object(MODULE, "verify_package", side_effect=verify_then_swap):
            self.assertEqual(
                MODULE.install_package(
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    self.publish_readiness,
                ),
                "installed",
            )
        self.assertEqual(
            (self.layout.tool_root / "Controller.php").read_bytes(),
            original_controller,
        )

    def test_concurrent_different_revisions_are_serialized_by_controller_lock(self) -> None:
        self._git("commit", "--allow-empty", "-m", "same files concurrent revision")
        newer_revision = self._git("rev-parse", "HEAD").strip()
        newer_package = self.temporary / "newer-concurrent-package"
        MODULE.build_package(self.repository, newer_package, newer_revision, self.layout)
        newer_manifest_sha256 = hashlib.sha256(
            (newer_package / "install-manifest.json").read_bytes()
        ).hexdigest()
        self.assertNotEqual(newer_revision, self.revision)

        entered_read, entered_write = os.pipe2(os.O_CLOEXEC)
        release_read, release_write = os.pipe2(os.O_CLOEXEC)
        first_read, first_write = os.pipe2(os.O_CLOEXEC)
        first_pid = os.fork()
        if first_pid == 0:  # pragma: no cover - assertions are observed by parent
            os.close(entered_read)
            os.close(release_write)
            os.close(first_read)

            def blocked_publisher(layout, revision):
                os.write(entered_write, b"R")
                os.close(entered_write)
                if os.read(release_read, 1) != b"C":
                    raise RuntimeError("release_barrier_failed")
                return self.publish_readiness(layout, revision)

            try:
                outcome = MODULE.install_package(
                    self.package,
                    self.revision,
                    self.manifest_sha256,
                    self.layout,
                    blocked_publisher,
                )
                result = ("ok:" + outcome).encode("ascii")
            except BaseException as exc:  # noqa: BLE001 - child reports bounded test result
                result = ("error:" + type(exc).__name__ + ":" + str(exc)).encode("ascii")
            os.write(first_write, result)
            os.close(first_write)
            os._exit(0)

        os.close(entered_write)
        os.close(release_read)
        os.close(first_write)
        second_pid: int | None = None
        second_read: int | None = None
        try:
            ready, _, _ = select.select([entered_read], [], [], 10)
            self.assertEqual(ready, [entered_read])
            self.assertEqual(os.read(entered_read, 1), b"R")
            self.assertTrue(self.layout.receiver.is_file())
            self.assertTrue(self.layout.tool_root.is_dir())
            self.assertFalse((self.layout.tool_root / "readiness.json").exists())
            receiver_before = self.layout.receiver.read_bytes()
            manifest_before = (self.layout.tool_root / "install-manifest.json").read_bytes()

            second_read, second_write = os.pipe2(os.O_CLOEXEC)
            second_pid = os.fork()
            if second_pid == 0:  # pragma: no cover - assertions are observed by parent
                os.close(second_read)
                try:
                    MODULE.install_package(
                        newer_package,
                        newer_revision,
                        newer_manifest_sha256,
                        self.layout,
                        lambda _layout, _revision: (_ for _ in ()).throw(
                            RuntimeError("second_publisher_must_not_run")
                        ),
                    )
                    result = b"unexpected-success"
                except MODULE.InstallRefusal as exc:
                    result = ("refusal:" + exc.code).encode("ascii")
                except BaseException as exc:  # noqa: BLE001 - bounded child result
                    result = ("error:" + type(exc).__name__ + ":" + str(exc)).encode("ascii")
                os.write(second_write, result)
                os.close(second_write)
                os._exit(0)
            os.close(second_write)
            ready, _, _ = select.select([second_read], [], [], 10)
            self.assertEqual(ready, [second_read])
            self.assertEqual(os.read(second_read, 512), b"refusal:installer_busy")
            _, second_status = os.waitpid(second_pid, 0)
            second_pid = None
            self.assertEqual(second_status, 0)
            self.assertEqual(self.layout.receiver.read_bytes(), receiver_before)
            self.assertEqual(
                (self.layout.tool_root / "install-manifest.json").read_bytes(),
                manifest_before,
            )
            self.assertFalse((self.layout.tool_root / "readiness.json").exists())
        finally:
            try:
                os.write(release_write, b"C")
            except OSError:
                pass
            os.close(release_write)
            os.close(entered_read)
            if second_read is not None:
                os.close(second_read)
            if second_pid is not None:
                os.waitpid(second_pid, 0)

        ready, _, _ = select.select([first_read], [], [], 10)
        self.assertEqual(ready, [first_read])
        self.assertEqual(os.read(first_read, 512), b"ok:installed")
        os.close(first_read)
        _, first_status = os.waitpid(first_pid, 0)
        self.assertEqual(first_status, 0)
        self.assertEqual(
            MODULE._verify_install_state(
                self.layout,
                self.revision,
                self.manifest_sha256,
            ),
            "ready",
        )
        installed_manifest = json.loads(
            (self.layout.tool_root / "install-manifest.json").read_bytes()
        )
        self.assertEqual(installed_manifest["tool_revision"], self.revision)
        self.assertEqual(self.layout.receiver.read_bytes(), (self.package / "receiver.sh").read_bytes())


if __name__ == "__main__":
    unittest.main(verbosity=2)
