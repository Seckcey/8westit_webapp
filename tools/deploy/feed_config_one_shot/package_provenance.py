#!/usr/bin/python3
"""Build the closed, Git-bound provenance record for the #430 install artifact."""

from __future__ import annotations

import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
from typing import Final, Mapping, Sequence


HERE: Final = Path(__file__).resolve().parent
INSTALLER_PATH: Final = HERE / "install_tool_package.py"
INSTALLER_SPEC = importlib.util.spec_from_file_location(
    "feed_config_install_tool_package", INSTALLER_PATH
)
if INSTALLER_SPEC is None or INSTALLER_SPEC.loader is None:
    raise RuntimeError("installer_module_unavailable")
INSTALLER = importlib.util.module_from_spec(INSTALLER_SPEC)
sys.modules[INSTALLER_SPEC.name] = INSTALLER
INSTALLER_SPEC.loader.exec_module(INSTALLER)

PROVENANCE_SCHEMA: Final = "8west.milepost.feed-config-repair.package-provenance.v1"
TREE_SCHEMA: Final = "8west.milepost.feed-config-repair.package-tree.v1"
PACKAGE_MODE: Final = 0o700
TRANSPORT_FILE_MODE: Final = 0o600
REVISION_RE: Final = re.compile(r"[0-9a-f]{40}\Z")
SHA256_RE: Final = re.compile(r"[0-9a-f]{64}\Z")
SOURCE_MAPPING: Final = (
    ("Controller.php", "tools/deploy/feed_config_one_shot/Controller.php"),
    ("StaticConfig.php", "tools/deploy/feed_config_one_shot/StaticConfig.php"),
    ("atomic_ops.py", "tools/deploy/feed_config_one_shot/atomic_ops.py"),
    ("config_source_exec.py", "tools/deploy/feed_config_one_shot/config_source_exec.py"),
    ("install_tool_package.py", "tools/deploy/feed_config_one_shot/install_tool_package.py"),
    ("launcher.sh", "tools/deploy/feed_config_one_shot/launcher.sh"),
    ("receiver.sh", "tools/deploy/receiver.sh"),
)
PACKAGE_ORDER: Final = tuple(name for name, _ in SOURCE_MAPPING) + ("install-manifest.json",)
MAX_TRANSPORT_BYTES: Final = 2_097_152


class ProvenanceRefusal(RuntimeError):
    """Closed refusal containing a bounded, non-secret reason code."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


def _need(condition: bool, code: str) -> None:
    if not condition:
        raise ProvenanceRefusal(code)


def _canonical_json(value: Mapping[str, object]) -> bytes:
    raw = (
        json.dumps(value, ensure_ascii=True, separators=(",", ":")) + "\n"
    ).encode("ascii")
    _need(b"\r" not in raw and b"\0" not in raw, "canonical_json_refused")
    return raw


def _git(repository: Path, arguments: Sequence[str]) -> bytes:
    environment = {
        "PATH": "/usr/bin:/bin",
        "LANG": "C",
        "LC_ALL": "C",
        "GIT_CONFIG_NOSYSTEM": "1",
        "GIT_NO_REPLACE_OBJECTS": "1",
        "GIT_TERMINAL_PROMPT": "0",
        "GIT_CONFIG_COUNT": "1",
        "GIT_CONFIG_KEY_0": "safe.directory",
        "GIT_CONFIG_VALUE_0": str(repository),
        "HOME": "/nonexistent",
    }
    try:
        completed = subprocess.run(
            ["/usr/bin/git", "-C", str(repository), *arguments],
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            env=environment,
            check=True,
            timeout=60,
        )
    except (OSError, subprocess.CalledProcessError, subprocess.TimeoutExpired) as exc:
        raise ProvenanceRefusal("source_git_identity_refused") from exc
    return completed.stdout


def _inventory(directory: Path, code: str) -> list[str]:
    try:
        value = os.lstat(directory)
        names = sorted(entry.name for entry in os.scandir(directory))
    except OSError as exc:
        raise ProvenanceRefusal(code) from exc
    _need(stat.S_ISDIR(value.st_mode), code)
    return names


def _physical_directory(path: Path, mode: int, code: str) -> os.stat_result:
    try:
        value = os.lstat(path)
        resolved = path.resolve(strict=True)
    except OSError as exc:
        raise ProvenanceRefusal(code) from exc
    _need(
        stat.S_ISDIR(value.st_mode)
        and not path.is_symlink()
        and resolved == path.absolute()
        and stat.S_IMODE(value.st_mode) == mode,
        code,
    )
    return value


def _transport_snapshot(path: Path, code: str):
    snapshot = INSTALLER._snapshot(path, code, MAX_TRANSPORT_BYTES)
    try:
        value = os.lstat(path)
    except OSError as exc:
        raise ProvenanceRefusal(code) from exc
    _need(
        stat.S_ISREG(value.st_mode)
        and int(value.st_nlink) == 1
        and stat.S_IMODE(value.st_mode) == TRANSPORT_FILE_MODE,
        code,
    )
    return snapshot


def _prove_repository(repository: Path, revision: str) -> None:
    _need(REVISION_RE.fullmatch(revision) is not None, "tool_revision_refused")
    _need(
        _git(repository, ["rev-parse", "--verify", "HEAD"]) == (revision + "\n").encode("ascii"),
        "source_checkout_revision_mismatch",
    )
    _need(
        _git(repository, ["status", "--porcelain=v1", "-z", "--untracked-files=all"]) == b"",
        "source_checkout_not_clean",
    )
    _need(
        _git(repository, ["for-each-ref", "--format=%(refname)", "refs/replace"]) == b"",
        "source_replace_refs_refused",
    )


def _expected_provenance(
    repository: Path,
    artifact_root: Path,
    revision: str,
    expected_root_inventory: list[str],
) -> bytes:
    repository = repository.resolve(strict=True)
    requested_artifact_root = artifact_root.absolute()
    artifact_root = artifact_root.resolve(strict=True)
    _need(artifact_root == requested_artifact_root, "artifact_root_refused")
    _prove_repository(repository, revision)
    _physical_directory(artifact_root, PACKAGE_MODE, "artifact_root_refused")
    _need(_inventory(artifact_root, "artifact_inventory_refused") == expected_root_inventory,
          "artifact_inventory_refused")

    package = artifact_root / "package"
    _physical_directory(package, PACKAGE_MODE, "package_directory_refused")
    _need(_inventory(package, "package_inventory_refused") == sorted(PACKAGE_ORDER),
          "package_inventory_refused")

    snapshots = {
        name: _transport_snapshot(package / name, "package_file_refused")
        for name in PACKAGE_ORDER
    }
    _need(
        tuple((spec.name, spec.repository_path) for spec in INSTALLER.SOURCES)
        == SOURCE_MAPPING,
        "source_mapping_refused",
    )
    for spec in INSTALLER.SOURCES:
        source = INSTALLER._snapshot(repository / spec.repository_path, "source_file_refused")
        INSTALLER._verify_git_source(repository, revision, spec, source)
        _need(
            snapshots[spec.name].data == source.data,
            "package_source_content_mismatch",
        )

    INSTALLER.verify_package(
        package,
        revision,
        INSTALLER.Layout.production(resolve_identities=False),
    )
    manifest_sha256 = snapshots["install-manifest.json"].sha256

    file_tree: dict[str, object] = {}
    for name in PACKAGE_ORDER:
        snapshot = snapshots[name]
        file_tree[name] = {
            "mode": TRANSPORT_FILE_MODE,
            "size": snapshot.size,
            "sha256": snapshot.sha256,
        }
    tree_preimage = _canonical_json(
        {
            "schema": TREE_SCHEMA,
            "package_mode": PACKAGE_MODE,
            "files": file_tree,
        }
    )
    package_tree_sha256 = hashlib.sha256(tree_preimage).hexdigest()
    _need(SHA256_RE.fullmatch(package_tree_sha256) is not None, "package_tree_refused")
    provenance = _canonical_json(
        {
            "schema": PROVENANCE_SCHEMA,
            "tool_revision": revision,
            "manifest_sha256": manifest_sha256,
            "package_tree_sha256": package_tree_sha256,
        }
    )
    return provenance


def create_provenance(repository: Path, artifact_root: Path, revision: str) -> bytes:
    provenance = _expected_provenance(
        repository,
        artifact_root,
        revision,
        ["package"],
    )
    artifact_root = artifact_root.resolve(strict=True)

    destination = artifact_root / "package-provenance.json"
    try:
        descriptor = os.open(
            destination,
            os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_CLOEXEC | os.O_NOFOLLOW,
            TRANSPORT_FILE_MODE,
        )
        try:
            os.fchmod(descriptor, TRANSPORT_FILE_MODE)
            offset = 0
            while offset < len(provenance):
                written = os.write(descriptor, provenance[offset:])
                _need(written > 0, "provenance_write_refused")
                offset += written
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
        directory_descriptor = os.open(
            artifact_root, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC | os.O_NOFOLLOW
        )
        try:
            os.fsync(directory_descriptor)
        finally:
            os.close(directory_descriptor)
    except OSError as exc:
        raise ProvenanceRefusal("provenance_write_refused") from exc

    _need(
        _inventory(artifact_root, "artifact_inventory_refused")
        == ["package", "package-provenance.json"],
        "artifact_inventory_refused",
    )
    _need(
        _transport_snapshot(destination, "provenance_file_refused").data == provenance,
        "provenance_file_refused",
    )
    return provenance


def verify_provenance(repository: Path, artifact_root: Path, revision: str) -> bytes:
    provenance = _expected_provenance(
        repository,
        artifact_root,
        revision,
        ["package", "package-provenance.json"],
    )
    destination = artifact_root.resolve(strict=True) / "package-provenance.json"
    _need(
        _transport_snapshot(destination, "provenance_file_refused").data == provenance,
        "provenance_file_refused",
    )
    return provenance


def main(argv: Sequence[str] | None = None) -> int:
    arguments = list(sys.argv[1:] if argv is None else argv)
    try:
        _need(
            len(arguments) == 3 and arguments[0] in ("create", "verify"),
            "arguments_refused",
        )
        revision = os.environ.get("GITHUB_SHA", "")
        operation = create_provenance if arguments[0] == "create" else verify_provenance
        provenance = operation(Path(arguments[1]), Path(arguments[2]), revision)
        sys.stdout.buffer.write(provenance)
        sys.stdout.buffer.flush()
        return 0
    except (OSError, ProvenanceRefusal, INSTALLER.InstallRefusal) as exc:
        reason = getattr(exc, "code", "provenance_refused")
        print(json.dumps({"ok": False, "reason": reason}, separators=(",", ":")), file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
