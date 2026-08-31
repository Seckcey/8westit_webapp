#!/usr/bin/python3
"""Native tests for the exact #430/#90 install-artifact provenance contract."""

from __future__ import annotations

import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import unittest


MODULE_PATH = Path(__file__).resolve().parents[1] / "package_provenance.py"
SPEC = importlib.util.spec_from_file_location("package_provenance", MODULE_PATH)
assert SPEC is not None and SPEC.loader is not None
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)
INSTALLER = MODULE.INSTALLER


class PackageProvenanceTest(unittest.TestCase):
    def setUp(self) -> None:
        if os.name != "posix":
            self.skipTest("native POSIX modes and no-follow semantics required")
        if shutil.which("git") is None:
            self.skipTest("git required")
        self.temporary = Path(tempfile.mkdtemp(prefix="mp-package-provenance-"))
        self.repository = self.temporary / "repository"
        self.repository.mkdir()
        self.git("init")
        self.git("config", "user.name", "Package Provenance Test")
        self.git("config", "user.email", "package-provenance@example.invalid")
        for index, spec in enumerate(INSTALLER.SOURCES, start=1):
            source = self.repository / spec.repository_path
            source.parent.mkdir(parents=True, exist_ok=True)
            source.write_bytes(f"trusted source {index}\n".encode("ascii"))
        self.git("add", ".")
        self.git("commit", "-m", "trusted source")
        self.revision = self.git("rev-parse", "HEAD").strip()
        self.artifact = self.temporary / "artifact"
        self.artifact.mkdir(mode=0o700)
        os.chmod(self.artifact, 0o700)
        INSTALLER.build_package(
            self.repository,
            self.artifact / "package",
            self.revision,
            INSTALLER.Layout.production(resolve_identities=False),
        )

    def tearDown(self) -> None:
        shutil.rmtree(self.temporary, ignore_errors=True)

    def git(self, *arguments: str) -> str:
        return subprocess.check_output(
            ["git", "-C", str(self.repository), *arguments],
            text=True,
            stderr=subprocess.DEVNULL,
        )

    def cli(self, operation: str) -> subprocess.CompletedProcess[bytes]:
        environment = {
            "PATH": os.environ.get("PATH", "/usr/bin:/bin"),
            "LANG": "C",
            "LC_ALL": "C",
            "GITHUB_SHA": self.revision,
            "PYTHONDONTWRITEBYTECODE": "1",
        }
        return subprocess.run(
            [
                sys.executable,
                "-B",
                str(MODULE_PATH),
                operation,
                str(self.repository),
                str(self.artifact),
            ],
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=environment,
            check=False,
            timeout=60,
        )

    def refusal(self, code: str, artifact: Path | None = None, revision: str | None = None) -> None:
        with self.assertRaises((MODULE.ProvenanceRefusal, INSTALLER.InstallRefusal)) as caught:
            MODULE.create_provenance(
                self.repository,
                artifact or self.artifact,
                revision or self.revision,
            )
        self.assertEqual(getattr(caught.exception, "code", str(caught.exception)), code)

    def test_exact_artifact_contract_and_tree_preimage(self) -> None:
        self.assertEqual(
            MODULE.SOURCE_MAPPING,
            (
                ("Controller.php", "tools/deploy/feed_config_one_shot/Controller.php"),
                ("StaticConfig.php", "tools/deploy/feed_config_one_shot/StaticConfig.php"),
                ("atomic_ops.py", "tools/deploy/feed_config_one_shot/atomic_ops.py"),
                ("config_source_exec.py", "tools/deploy/feed_config_one_shot/config_source_exec.py"),
                ("install_tool_package.py", "tools/deploy/feed_config_one_shot/install_tool_package.py"),
                ("launcher.sh", "tools/deploy/feed_config_one_shot/launcher.sh"),
                ("receiver.sh", "tools/deploy/receiver.sh"),
            ),
        )
        created = self.cli("create")
        self.assertEqual(created.returncode, 0, created.stderr)
        self.assertEqual(created.stderr, b"")
        raw = created.stdout
        self.assertEqual(raw, (self.artifact / "package-provenance.json").read_bytes())
        self.assertEqual(
            MODULE.verify_provenance(self.repository, self.artifact, self.revision),
            raw,
        )
        verified = self.cli("verify")
        self.assertEqual(verified.returncode, 0, verified.stderr)
        self.assertEqual(verified.stderr, b"")
        self.assertEqual(verified.stdout, raw)
        self.assertNotIn(b"\r", raw)
        self.assertNotIn(b"\0", raw)
        value = json.loads(raw)
        self.assertEqual(
            list(value),
            ["schema", "tool_revision", "manifest_sha256", "package_tree_sha256"],
        )
        self.assertEqual(value["schema"], MODULE.PROVENANCE_SCHEMA)
        self.assertEqual(value["tool_revision"], self.revision)
        files = {}
        for name in MODULE.PACKAGE_ORDER:
            data = (self.artifact / "package" / name).read_bytes()
            files[name] = {
                "mode": 384,
                "size": len(data),
                "sha256": hashlib.sha256(data).hexdigest(),
            }
        tree = (
            json.dumps(
                {"schema": MODULE.TREE_SCHEMA, "package_mode": 448, "files": files},
                separators=(",", ":"),
            )
            + "\n"
        ).encode("ascii")
        self.assertEqual(value["package_tree_sha256"], hashlib.sha256(tree).hexdigest())
        self.assertEqual(list(files), list(MODULE.PACKAGE_ORDER))
        self.assertEqual(stat.S_IMODE((self.artifact / "package").stat().st_mode), 0o700)
        for name in MODULE.PACKAGE_ORDER:
            path = self.artifact / "package" / name
            self.assertTrue(path.is_file() and not path.is_symlink())
            self.assertEqual(path.stat().st_nlink, 1)
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o600)
        self.assertEqual(
            sorted(path.name for path in self.artifact.iterdir()),
            ["package", "package-provenance.json"],
        )
        provenance = self.artifact / "package-provenance.json"
        self.assertTrue(provenance.is_file() and not provenance.is_symlink())
        self.assertEqual(provenance.stat().st_nlink, 1)
        self.assertEqual(stat.S_IMODE(provenance.stat().st_mode), 0o600)

    def test_coherent_package_rewrite_is_rejected_against_exact_git(self) -> None:
        controller = self.artifact / "package" / "Controller.php"
        controller.write_bytes(b"coherently rewritten bytes\n")
        os.chmod(controller, 0o600)
        manifest_path = self.artifact / "package" / "install-manifest.json"
        manifest = json.loads(manifest_path.read_bytes())
        manifest["files"]["Controller.php"]["sha256"] = hashlib.sha256(
            controller.read_bytes()
        ).hexdigest()
        manifest["files"]["Controller.php"]["size"] = controller.stat().st_size
        manifest_path.write_bytes(
            (json.dumps(manifest, separators=(",", ":")) + "\n").encode("ascii")
        )
        os.chmod(manifest_path, 0o600)
        self.refusal("package_source_content_mismatch")
        self.assertFalse((self.artifact / "package-provenance.json").exists())

    def test_wrong_artifact_revision_identity_is_rejected(self) -> None:
        self.git("commit", "--allow-empty", "-m", "different main identity")
        newer = self.git("rev-parse", "HEAD").strip()
        self.assertNotEqual(newer, self.revision)
        self.refusal("package_tool_revision_mismatch", revision=newer)
        self.assertFalse((self.artifact / "package-provenance.json").exists())

    def test_modes_links_extras_and_dirty_source_are_rejected(self) -> None:
        controller = self.artifact / "package" / "Controller.php"
        os.chmod(controller, 0o640)
        self.refusal("package_file_refused")
        os.chmod(controller, 0o600)

        hardlink = self.temporary / "controller-hardlink"
        os.link(controller, hardlink)
        self.refusal("package_file_refused")
        hardlink.unlink()

        trusted_controller = controller.read_bytes()
        controller.unlink()
        controller.symlink_to(self.repository / INSTALLER.SOURCES[0].repository_path)
        self.refusal("package_file_refused")
        controller.unlink()
        controller.write_bytes(trusted_controller)
        os.chmod(controller, 0o600)

        artifact_alias = self.temporary / "artifact-alias"
        artifact_alias.symlink_to(self.artifact, target_is_directory=True)
        self.refusal("artifact_root_refused", artifact=artifact_alias)
        artifact_alias.unlink()

        extra = self.artifact / "extra"
        extra.write_bytes(b"extra")
        self.refusal("artifact_inventory_refused")
        extra.unlink()
        source = self.repository / INSTALLER.SOURCES[0].repository_path
        source.write_bytes(source.read_bytes() + b"dirty")
        self.refusal("source_checkout_not_clean")
        self.git("checkout", "--", INSTALLER.SOURCES[0].repository_path)

        self.git("commit", "--allow-empty", "-m", "replace-ref target")
        newer = self.git("rev-parse", "HEAD").strip()
        self.git("replace", newer, self.revision)
        with self.assertRaises(MODULE.ProvenanceRefusal) as caught:
            MODULE.create_provenance(self.repository, self.artifact, newer)
        self.assertEqual(caught.exception.code, "source_replace_refs_refused")


if __name__ == "__main__":
    unittest.main(verbosity=2)
