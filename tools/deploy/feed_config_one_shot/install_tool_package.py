#!/usr/bin/python3
"""Build and install the fixed Milepost feed-repair tool package.

The build half binds every source byte to the exact GitHub workflow commit.
The install half accepts that commit plus the build-manifest digest only as a
strict two-line identity frame, verifies an exact package inventory, creates the controller's canonical
manifest/readiness documents, and publishes only the fixed production paths.

No portal file, ``current.sha``, application config, or credential is changed.
After base publication, the fixed launcher takes the existing ID locks and its
readiness-only mode hashes the canonical config by fd without emitting bytes.
The resulting no-secret receipt is independently re-proved by Controller.
"""

from __future__ import annotations

from dataclasses import dataclass
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from typing import Any, Callable, Final, Iterable, Mapping, Sequence

try:
    import fcntl
    import grp
    import pwd
except ImportError:  # pragma: no cover - install is a native Linux operation
    fcntl = None  # type: ignore[assignment]
    grp = None  # type: ignore[assignment]
    pwd = None  # type: ignore[assignment]


PORTAL_REVISION: Final = "dafa08808d17b84a366f9e18e940f790bcb35bb4"
MANIFEST_SCHEMA: Final = "8west.milepost.feed-config-repair.install-manifest.v1"
READINESS_SCHEMA: Final = "8west.milepost.feed-config-repair.readiness.v1"
TOOL_ROOT: Final = "/srv/8west/apps/milepost/deploy/feed-config-repair-20260830"
RECEIVER_DESTINATION: Final = "/srv/8west/apps/milepost/deploy/receiver.sh"
# Exact Git blob at PORTAL_REVISION.  The receiver lives outside the portal
# release tree, so current.sha cannot prove it.  A first install may replace
# only this reviewed live baseline (or resume from the exact new package byte
# identity after a crash between the receiver and tool-root publications).
RECEIVER_BASELINE_SHA256: Final = (
    "3231526ca3c404b7fe2b2e39e744d11a91e936085172e3345fe56608789da3df"
)
RECEIVER_BASELINE_SIZE: Final = 6712
ID_RELEASE_LOCK: Final = "/srv/8west/apps/.ewid-shared-host-operation.lock"
ID_DEPLOY_LOCK: Final = "/srv/8west/apps/ewid/.deploy.lock"
MILEPOST_DEPLOY_MARKER: Final = (
    "/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock"
)
MILEPOST_PILOT_MARKER: Final = (
    "/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock"
)
SUDO_RULE_DESTINATION: Final = (
    "/etc/sudoers.d/8west-milepost-feed-config-repair-20260830"
)
VISUDO: Final = "/usr/sbin/visudo"
REVISION_RE: Final = re.compile(r"[0-9a-f]{40}\Z")
SHA256_RE: Final = re.compile(r"[0-9a-f]{64}\Z")
LOCK_TOKEN_RE: Final = re.compile(r"lock-[1-9][0-9]{0,19}-[0-9a-f]{24}\Z")
FILE_ID_RE: Final = re.compile(r"(0|[1-9][0-9]*):(0|[1-9][0-9]*)\Z")
RUN_ID_RE: Final = re.compile(r"[0-9a-f]{32}\Z")
MAX_SOURCE_BYTES: Final = 2_097_152
MAX_JSON_BYTES: Final = 65_536
MAX_VISUDO_OUTPUT_BYTES: Final = 4096
SUDO_RULE_MODES: Final = ("plan", "apply", "finalize", "recover", "rollback")

SUPERVISOR_ENV_NAMES: Final = (
    "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED",
    "EWID_SHARED_LOCK_INHERITED",
    "EWID_SHARED_LOCK_RUN_ID",
    "EWID_SHARED_LOCK_FDS_READY",
    "EWID_SHARED_OPERATION_SUPERVISED",
    "EWID_SHARED_APP_ROOT_ID",
    "EWID_SHARED_OUTER_PARENT_ID",
    "EWID_SHARED_OUTER_LOCK_ID",
    "EWID_SHARED_ID_LOCK_ID",
    "EWID_SHARED_OUTER_LOCK_FD",
    "EWID_SHARED_ID_LOCK_FD",
    "EWID_SHARED_MILEPOST_LOCK_FD",
    "EWID_SHARED_PILOT_LOCK_FD",
    "EWID_SHARED_MILEPOST_TOKEN",
    "EWID_SHARED_MILEPOST_PARENT_ID",
    "EWID_SHARED_MILEPOST_LOCK_ID",
    "EWID_SHARED_MILEPOST_OWNER_ID",
    "EWID_SHARED_PILOT_TOKEN",
    "EWID_SHARED_PILOT_PARENT_ID",
    "EWID_SHARED_PILOT_LOCK_ID",
    "EWID_SHARED_PILOT_OWNER_ID",
)
RECEIPT_ENV_NAMES: Final = (
    "EWID_SHARED_OPERATION_RECEIPT_FD",
    "EWID_SHARED_OPERATION_RECEIPT_ID",
)


class InstallRefusal(RuntimeError):
    """A bounded refusal code that contains no source or secret bytes."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


@dataclass(frozen=True)
class SourceSpec:
    name: str
    repository_path: str
    owner: str
    group: str
    mode: int


SOURCES: Final = (
    SourceSpec(
        "Controller.php",
        "tools/deploy/feed_config_one_shot/Controller.php",
        "root",
        "root",
        0o600,
    ),
    SourceSpec(
        "StaticConfig.php",
        "tools/deploy/feed_config_one_shot/StaticConfig.php",
        "root",
        "root",
        0o600,
    ),
    SourceSpec(
        "atomic_ops.py",
        "tools/deploy/feed_config_one_shot/atomic_ops.py",
        "root",
        "root",
        0o600,
    ),
    SourceSpec(
        "config_source_exec.py",
        "tools/deploy/feed_config_one_shot/config_source_exec.py",
        "root",
        "root",
        0o600,
    ),
    SourceSpec(
        "install_tool_package.py",
        "tools/deploy/feed_config_one_shot/install_tool_package.py",
        "root",
        "root",
        0o600,
    ),
    SourceSpec(
        "launcher.sh",
        "tools/deploy/feed_config_one_shot/launcher.sh",
        "root",
        "root",
        0o700,
    ),
    SourceSpec(
        "receiver.sh",
        "tools/deploy/receiver.sh",
        "mpdeploy",
        "mpdeploy",
        0o755,
    ),
)


@dataclass(frozen=True)
class Layout:
    tool_root: Path
    receiver: Path
    current_sha: Path
    operation_root: Path
    controller_lock: Path
    id_release_lock: Path
    id_deploy_lock: Path
    deploy_marker: Path
    pilot_marker: Path
    sudo_rule: Path
    visudo: Path
    root_uid: int
    root_gid: int
    receiver_uid: int
    receiver_gid: int
    receiver_baseline_sha256: str
    receiver_baseline_size: int
    protected_milepost_ancestry: tuple[Path, ...]

    @classmethod
    def production(cls, resolve_identities: bool = True) -> "Layout":
        # A GitHub build runner does not have the production-only mpdeploy
        # account.  Numeric identities are used only by install(), so the
        # build path deliberately avoids resolving them.
        if resolve_identities:
            _need(pwd is not None and grp is not None, "installer_requires_posix")
            root_uid = pwd.getpwnam("root").pw_uid
            root_gid = grp.getgrnam("root").gr_gid
            receiver_uid = pwd.getpwnam("mpdeploy").pw_uid
            receiver_gid = grp.getgrnam("mpdeploy").gr_gid
        else:
            root_uid = root_gid = receiver_uid = receiver_gid = 0
        return cls(
            Path(TOOL_ROOT),
            Path(RECEIVER_DESTINATION),
            Path("/srv/8west/apps/milepost/deploy-state/current.sha"),
            Path("/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830"),
            Path(
                "/srv/8west/apps/milepost/deploy-state/"
                "feed-config-repair-20260830/controller.lock"
            ),
            Path(ID_RELEASE_LOCK),
            Path(ID_DEPLOY_LOCK),
            Path(MILEPOST_DEPLOY_MARKER),
            Path(MILEPOST_PILOT_MARKER),
            Path(SUDO_RULE_DESTINATION),
            Path(VISUDO),
            root_uid,
            root_gid,
            receiver_uid,
            receiver_gid,
            RECEIVER_BASELINE_SHA256,
            RECEIVER_BASELINE_SIZE,
            (
                Path("/"),
                Path("/srv"),
                Path("/srv/8west"),
                Path("/srv/8west/apps"),
                Path("/srv/8west/apps/milepost"),
            ),
        )

    def destination(self, spec: SourceSpec) -> str:
        if spec.name == "receiver.sh":
            return str(self.receiver)
        return str(self.tool_root / spec.name)

    def ids(self, spec: SourceSpec) -> tuple[int, int]:
        if spec.name == "receiver.sh":
            return self.receiver_uid, self.receiver_gid
        return self.root_uid, self.root_gid


@dataclass(frozen=True)
class MarkerExpectation:
    token: str
    parent_id: str
    lock_id: str
    owner_id: str


@dataclass(frozen=True)
class SupervisorContract:
    environment: tuple[tuple[str, str], ...]
    deploy: MarkerExpectation
    pilot: MarkerExpectation
    run_id: str
    app_root_id: str
    outer_parent_id: str
    outer_lock_id: str
    id_lock_id: str
    receipt_id: str

    def launcher_environment(self) -> dict[str, str]:
        return dict(self.environment)


@dataclass(frozen=True)
class Snapshot:
    sha256: str
    dev: int
    ino: int
    uid: int
    gid: int
    mode: int
    nlink: int
    size: int
    data: bytes

    def readiness_identity(self) -> dict[str, int | str]:
        return {
            "sha256": self.sha256,
            "dev": self.dev,
            "ino": self.ino,
            "uid": self.uid,
            "gid": self.gid,
            "mode": self.mode,
            "nlink": self.nlink,
            "size": self.size,
        }


def _need(value: bool, code: str) -> None:
    if not value:
        raise InstallRefusal(code)


def _lexists(path: Path) -> bool:
    return os.path.lexists(os.fspath(path))


def _canonical_json(value: Mapping[str, Any]) -> bytes:
    return (
        json.dumps(value, ensure_ascii=False, separators=(",", ":")) + "\n"
    ).encode("utf-8")


def _decode_canonical_json(data: bytes, code: str) -> dict[str, Any]:
    _need(0 < len(data) <= MAX_JSON_BYTES, code)
    _need(b"\r" not in data and b"\0" not in data, code)
    _need(data.endswith(b"\n") and data.count(b"\n") == 1, code)
    try:
        value = json.loads(data)
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise InstallRefusal(code) from exc
    _need(isinstance(value, dict), code)
    _need(_canonical_json(value) == data, code)
    return value


def _stat_identity(value: os.stat_result) -> tuple[int, ...]:
    return (
        int(value.st_dev),
        int(value.st_ino),
        int(value.st_uid),
        int(value.st_gid),
        int(value.st_mode),
        int(value.st_nlink),
        int(value.st_size),
    )


def _snapshot(
    path: Path,
    code: str,
    maximum: int = MAX_SOURCE_BYTES,
    allowed_nlinks: tuple[int, ...] = (1,),
) -> Snapshot:
    flags = os.O_RDONLY | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NOFOLLOW", 0)
    try:
        named = os.lstat(path)
        fd = os.open(path, flags)
    except OSError as exc:
        raise InstallRefusal(code) from exc
    try:
        opened = os.fstat(fd)
        _need(stat.S_ISREG(named.st_mode) and stat.S_ISREG(opened.st_mode), code)
        _need(_stat_identity(named) == _stat_identity(opened), code)
        _need(opened.st_nlink in allowed_nlinks and 0 <= opened.st_size <= maximum, code)
        chunks: list[bytes] = []
        remaining = int(opened.st_size)
        while remaining:
            chunk = os.read(fd, min(remaining, 131_072))
            _need(chunk != b"", code)
            chunks.append(chunk)
            remaining -= len(chunk)
        _need(os.read(fd, 1) == b"", code)
        after = os.fstat(fd)
        _need(_stat_identity(opened) == _stat_identity(after), code)
        data = b"".join(chunks)
        return Snapshot(
            hashlib.sha256(data).hexdigest(),
            int(opened.st_dev),
            int(opened.st_ino),
            int(opened.st_uid),
            int(opened.st_gid),
            stat.S_IMODE(opened.st_mode),
            int(opened.st_nlink),
            int(opened.st_size),
            data,
        )
    finally:
        os.close(fd)


def _assert_physical_ancestry(path: Path, code: str) -> None:
    """Open every directory component without following a symlink."""

    absolute = path.absolute()
    _need(absolute.is_absolute(), code)
    flags = os.O_RDONLY | getattr(os, "O_DIRECTORY", 0) | getattr(os, "O_CLOEXEC", 0)
    flags |= getattr(os, "O_NOFOLLOW", 0)
    try:
        current_fd = os.open(absolute.anchor, flags)
    except OSError as exc:
        raise InstallRefusal(code) from exc
    try:
        for name in absolute.parts[1:]:
            _need(name not in ("", ".", "..") and "/" not in name, code)
            try:
                named = os.stat(name, dir_fd=current_fd, follow_symlinks=False)
                next_fd = os.open(name, flags, dir_fd=current_fd)
            except OSError as exc:
                raise InstallRefusal(code) from exc
            try:
                opened = os.fstat(next_fd)
                _need(
                    stat.S_ISDIR(named.st_mode)
                    and stat.S_ISDIR(opened.st_mode)
                    and _stat_identity(named) == _stat_identity(opened),
                    code,
                )
            except BaseException:
                os.close(next_fd)
                raise
            os.close(current_fd)
            current_fd = next_fd
    finally:
        os.close(current_fd)


def _prove_locked_regular_descriptor(
    path: Path,
    descriptor: int,
    uid: int,
    gid: int,
    code: str,
) -> None:
    try:
        named = os.lstat(path)
        opened = os.fstat(descriptor)
        target = os.readlink(f"/proc/self/fd/{descriptor}")
    except (OSError, UnicodeError) as exc:
        raise InstallRefusal(code) from exc
    for value in (named, opened):
        _need(
            stat.S_ISREG(value.st_mode)
            and int(value.st_uid) == uid
            and int(value.st_gid) == gid
            and stat.S_IMODE(value.st_mode) == 0o600
            and int(value.st_nlink) == 1
            and int(value.st_size) == 0,
            code,
    )
    _need(_stat_identity(named) == _stat_identity(opened), code)
    _need(target == str(path), code)
    _prove_flock_record(descriptor, opened, code)


def _prove_flock_record(
    descriptor: int,
    opened: os.stat_result,
    code: str,
) -> None:
    try:
        fdinfo = Path(f"/proc/self/fdinfo/{descriptor}").read_text(
            encoding="ascii",
            errors="strict",
        )
    except (OSError, UnicodeError) as exc:
        raise InstallRefusal(code) from exc
    lock_lines = [line for line in fdinfo.splitlines() if line.startswith("lock:")]
    _need(len(lock_lines) == 1, code)
    match = re.fullmatch(
        r"lock:\s+\d+:\s+FLOCK\s+ADVISORY\s+WRITE\s+\d+\s+"
        r"([0-9a-fA-F]+):([0-9a-fA-F]+):(\d+)\s+0\s+EOF",
        lock_lines[0],
    )
    _need(match is not None, code)
    assert match is not None
    _need(
        int(match.group(1), 16) == os.major(opened.st_dev)
        and int(match.group(2), 16) == os.minor(opened.st_dev)
        and int(match.group(3), 10) == int(opened.st_ino),
        code,
    )


def _prove_inherited_id_locks(layout: Layout) -> None:
    _assert_physical_ancestry(layout.id_release_lock.parent, "id_lock_parent_refused")
    _assert_physical_ancestry(layout.id_deploy_lock.parent, "id_lock_parent_refused")
    _prove_locked_regular_descriptor(
        layout.id_release_lock,
        7,
        layout.root_uid,
        layout.root_gid,
        "id_lock_fd_refused",
    )
    _prove_locked_regular_descriptor(
        layout.id_deploy_lock,
        8,
        layout.root_uid,
        layout.root_gid,
        "id_lock_fd_refused",
    )


def _read_supervisor_contract(environment: Mapping[str, str]) -> SupervisorContract:
    allowed_ewid = set(SUPERVISOR_ENV_NAMES) | set(RECEIPT_ENV_NAMES)
    _need(
        all(not name.startswith("EWID_") or name in allowed_ewid for name in environment),
        "supervisor_environment_alias_refused",
    )
    expected_descriptors = {
        "EWID_SHARED_OUTER_LOCK_FD": "7",
        "EWID_SHARED_ID_LOCK_FD": "8",
        "EWID_SHARED_MILEPOST_LOCK_FD": "30",
        "EWID_SHARED_PILOT_LOCK_FD": "31",
    }
    captured: list[tuple[str, str]] = []
    for name in SUPERVISOR_ENV_NAMES:
        value = environment.get(name)
        _need(isinstance(value, str), "supervisor_environment_refused")
        assert isinstance(value, str)
        captured.append((name, value))
    values = dict(captured)
    receipt_values: dict[str, str] = {}
    for name in RECEIPT_ENV_NAMES:
        value = environment.get(name)
        _need(isinstance(value, str), "supervisor_environment_refused")
        assert isinstance(value, str)
        receipt_values[name] = value
    for name in (
        "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED",
        "EWID_SHARED_LOCK_INHERITED",
        "EWID_SHARED_LOCK_FDS_READY",
        "EWID_SHARED_OPERATION_SUPERVISED",
    ):
        _need(values[name] == "1", "supervisor_common_environment_refused")
    _need(
        RUN_ID_RE.fullmatch(values["EWID_SHARED_LOCK_RUN_ID"]) is not None,
        "supervisor_run_id_refused",
    )
    for name in (
        "EWID_SHARED_APP_ROOT_ID",
        "EWID_SHARED_OUTER_PARENT_ID",
        "EWID_SHARED_OUTER_LOCK_ID",
        "EWID_SHARED_ID_LOCK_ID",
    ):
        _need(FILE_ID_RE.fullmatch(values[name]) is not None,
              "supervisor_common_identity_refused")
    _need(
        receipt_values["EWID_SHARED_OPERATION_RECEIPT_FD"] == "10",
        "success_receipt_environment_refused",
    )
    _need(
        FILE_ID_RE.fullmatch(receipt_values["EWID_SHARED_OPERATION_RECEIPT_ID"])
        is not None,
        "success_receipt_environment_refused",
    )
    for name, expected in expected_descriptors.items():
        _need(values[name] == expected, "supervisor_descriptor_environment_refused")
    for prefix in ("MILEPOST", "PILOT"):
        _need(
            LOCK_TOKEN_RE.fullmatch(values[f"EWID_SHARED_{prefix}_TOKEN"]) is not None,
            "supervisor_token_environment_refused",
        )
        for suffix in ("PARENT_ID", "LOCK_ID", "OWNER_ID"):
            _need(
                FILE_ID_RE.fullmatch(values[f"EWID_SHARED_{prefix}_{suffix}"]) is not None,
                "supervisor_identity_environment_refused",
            )
    return SupervisorContract(
        tuple(captured),
        MarkerExpectation(
            values["EWID_SHARED_MILEPOST_TOKEN"],
            values["EWID_SHARED_MILEPOST_PARENT_ID"],
            values["EWID_SHARED_MILEPOST_LOCK_ID"],
            values["EWID_SHARED_MILEPOST_OWNER_ID"],
        ),
        MarkerExpectation(
            values["EWID_SHARED_PILOT_TOKEN"],
            values["EWID_SHARED_PILOT_PARENT_ID"],
            values["EWID_SHARED_PILOT_LOCK_ID"],
            values["EWID_SHARED_PILOT_OWNER_ID"],
        ),
        values["EWID_SHARED_LOCK_RUN_ID"],
        values["EWID_SHARED_APP_ROOT_ID"],
        values["EWID_SHARED_OUTER_PARENT_ID"],
        values["EWID_SHARED_OUTER_LOCK_ID"],
        values["EWID_SHARED_ID_LOCK_ID"],
        receipt_values["EWID_SHARED_OPERATION_RECEIPT_ID"],
    )


def _file_id(value: os.stat_result) -> str:
    return f"{int(value.st_dev)}:{int(value.st_ino)}"


def _prove_marker_descriptor(
    path: Path,
    descriptor: int,
    expectation: MarkerExpectation,
    layout: Layout,
) -> None:
    code = "supervisor_marker_fd_refused"
    _assert_physical_ancestry(path.parent, "supervisor_marker_parent_refused")
    try:
        parent = os.lstat(path.parent)
        named = os.lstat(path)
        opened = os.fstat(descriptor)
        target = os.readlink(f"/proc/self/fd/{descriptor}")
        flags = fcntl.fcntl(descriptor, fcntl.F_GETFL) if fcntl is not None else -1
    except OSError as exc:
        raise InstallRefusal(code) from exc
    _need(
        stat.S_ISDIR(parent.st_mode)
        and int(parent.st_uid) == layout.receiver_uid
        and int(parent.st_gid) == layout.receiver_gid
        and stat.S_IMODE(parent.st_mode) == 0o750
        and _file_id(parent) == expectation.parent_id,
        "supervisor_marker_parent_refused",
    )
    for value in (named, opened):
        _need(
            stat.S_ISDIR(value.st_mode)
            and int(value.st_uid) == layout.receiver_uid
            and int(value.st_gid) == layout.receiver_gid
            and stat.S_IMODE(value.st_mode) == 0o755,
            code,
        )
    _need(_stat_identity(named) == _stat_identity(opened), code)
    _need(target == str(path) and _file_id(opened) == expectation.lock_id, code)
    _need(
        fcntl is not None
        and flags & os.O_ACCMODE == os.O_RDONLY
        and flags & getattr(os, "O_DIRECTORY", 0) != 0
        and flags & getattr(os, "O_NOFOLLOW", 0) != 0,
        code,
    )
    _prove_flock_record(descriptor, opened, code)
    try:
        names = sorted(os.listdir(descriptor))
        owner_named = os.stat("owner", dir_fd=descriptor, follow_symlinks=False)
        owner_fd = os.open(
            "owner",
            os.O_RDONLY | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NOFOLLOW", 0),
            dir_fd=descriptor,
        )
    except OSError as exc:
        raise InstallRefusal(code) from exc
    try:
        owner_opened = os.fstat(owner_fd)
        raw_expected = (expectation.token + "\n").encode("ascii")
        _need(names == ["owner"], code)
        for value in (owner_named, owner_opened):
            _need(
                stat.S_ISREG(value.st_mode)
                and int(value.st_uid) == layout.receiver_uid
                and int(value.st_gid) == layout.receiver_gid
                and stat.S_IMODE(value.st_mode) == 0o644
                and int(value.st_nlink) == 1
                and int(value.st_size) == len(raw_expected),
                code,
            )
        _need(_stat_identity(owner_named) == _stat_identity(owner_opened), code)
        chunks: list[bytes] = []
        remaining = len(raw_expected)
        while remaining:
            chunk = os.read(owner_fd, remaining)
            _need(chunk != b"", code)
            chunks.append(chunk)
            remaining -= len(chunk)
        _need(os.read(owner_fd, 1) == b"", code)
        _need(b"".join(chunks) == raw_expected, code)
        _need(_stat_identity(owner_opened) == _stat_identity(os.fstat(owner_fd)), code)
        _need(_file_id(owner_opened) == expectation.owner_id, code)
    finally:
        os.close(owner_fd)
    _need(_stat_identity(named) == _stat_identity(os.fstat(descriptor)), code)


def _prove_supervisor_contract(layout: Layout, contract: SupervisorContract) -> None:
    _prove_inherited_id_locks(layout)
    app_root_path = layout.id_deploy_lock.parent
    outer_parent_path = layout.id_release_lock.parent
    _need(
        app_root_path.parent == outer_parent_path
        and app_root_path != outer_parent_path,
        "supervisor_common_identity_refused",
    )
    _assert_physical_ancestry(
        app_root_path,
        "supervisor_common_identity_refused",
    )
    _assert_physical_ancestry(
        outer_parent_path,
        "supervisor_common_identity_refused",
    )
    _assert_root_nonwritable_directory(
        app_root_path,
        layout.root_uid,
        "supervisor_common_identity_refused",
    )
    _assert_root_nonwritable_directory(
        outer_parent_path,
        layout.root_uid,
        "supervisor_common_identity_refused",
    )
    try:
        app_root = os.lstat(app_root_path)
        outer_parent = os.lstat(outer_parent_path)
        outer_lock = os.fstat(7)
        id_lock = os.fstat(8)
    except OSError as exc:
        raise InstallRefusal("supervisor_common_identity_refused") from exc
    _need(
        stat.S_ISDIR(app_root.st_mode)
        and stat.S_ISDIR(outer_parent.st_mode)
        and _file_id(app_root) != _file_id(outer_parent)
        and _file_id(app_root) == contract.app_root_id
        and _file_id(outer_parent) == contract.outer_parent_id
        and _file_id(outer_lock) == contract.outer_lock_id
        and _file_id(id_lock) == contract.id_lock_id,
        "supervisor_common_identity_refused",
    )
    _prove_marker_descriptor(layout.deploy_marker, 30, contract.deploy, layout)
    _prove_marker_descriptor(layout.pilot_marker, 31, contract.pilot, layout)


def _acquire_controller_install_lock(layout: Layout) -> int:
    _need(fcntl is not None, "installer_requires_linux")
    _assert_physical_ancestry(layout.controller_lock.parent, "controller_lock_parent_refused")
    flags = os.O_RDONLY | getattr(os, "O_CLOEXEC", 0) | getattr(os, "O_NOFOLLOW", 0)
    try:
        descriptor = os.open(layout.controller_lock, flags)
    except OSError as exc:
        raise InstallRefusal("controller_lock_open_refused") from exc
    try:
        named = os.lstat(layout.controller_lock)
        opened = os.fstat(descriptor)
        _need(
            stat.S_ISREG(named.st_mode)
            and _stat_identity(named) == _stat_identity(opened)
            and int(opened.st_uid) == layout.root_uid
            and int(opened.st_gid) == layout.root_gid
            and stat.S_IMODE(opened.st_mode) == 0o600
            and int(opened.st_nlink) == 1
            and int(opened.st_size) == 0,
            "controller_lock_metadata_mismatch",
        )
        try:
            fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as exc:
            raise InstallRefusal("installer_busy") from exc
        _prove_locked_regular_descriptor(
            layout.controller_lock,
            descriptor,
            layout.root_uid,
            layout.root_gid,
            "controller_lock_proof_refused",
        )
        return descriptor
    except BaseException:
        os.close(descriptor)
        raise


def _prove_controller_install_lock(layout: Layout, descriptor: int) -> None:
    _prove_locked_regular_descriptor(
        layout.controller_lock,
        descriptor,
        layout.root_uid,
        layout.root_gid,
        "controller_lock_proof_refused",
    )


def _release_controller_install_lock(descriptor: int) -> None:
    try:
        os.close(descriptor)
    except OSError as exc:
        raise InstallRefusal("controller_lock_close_refused") from exc


def _write_file(path: Path, data: bytes, mode: int, uid: int, gid: int) -> Snapshot:
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_CLOEXEC", 0)
    flags |= getattr(os, "O_NOFOLLOW", 0)
    try:
        fd = os.open(path, flags, 0o600)
    except OSError as exc:
        raise InstallRefusal("install_stage_create_refused") from exc
    try:
        offset = 0
        while offset < len(data):
            written = os.write(fd, data[offset:])
            _need(written > 0, "install_stage_write_refused")
            offset += written
        os.fchmod(fd, mode)
        os.fchown(fd, uid, gid)
        os.fsync(fd)
    except BaseException:
        os.close(fd)
        try:
            path.unlink()
        except OSError:
            pass
        raise
    os.close(fd)
    return _snapshot(path, "install_stage_snapshot_refused")


def _directory_names(path: Path, code: str) -> list[str]:
    try:
        named = os.lstat(path)
        _need(stat.S_ISDIR(named.st_mode), code)
        return sorted(entry.name for entry in os.scandir(path))
    except OSError as exc:
        raise InstallRefusal(code) from exc


def _fsync_directory(path: Path) -> None:
    flags = os.O_RDONLY | getattr(os, "O_DIRECTORY", 0) | getattr(os, "O_CLOEXEC", 0)
    flags |= getattr(os, "O_NOFOLLOW", 0)
    try:
        fd = os.open(path, flags)
        os.fsync(fd)
        os.close(fd)
    except OSError as exc:
        raise InstallRefusal("install_directory_sync_refused") from exc


def _sudo_rule_bytes(layout: Layout, launcher_sha256: str) -> bytes:
    _need(
        SHA256_RE.fullmatch(launcher_sha256) is not None,
        "sudo_rule_launcher_identity_refused",
    )
    launcher = str(layout.tool_root / "launcher.sh")
    _need(
        Path(launcher).is_absolute()
        and all(character not in launcher for character in "\r\n\t *?[]{}"),
        "sudo_rule_launcher_path_refused",
    )
    raw = "".join(
        "mpdeploy ALL=(root) NOPASSWD:NOSETENV: "
        f"sha256:{launcher_sha256} {launcher} {mode}\n"
        for mode in SUDO_RULE_MODES
    ).encode("ascii")
    _need(
        raw.endswith(b"\n")
        and raw.count(b"\n") == 5
        and b"install-readiness" not in raw
        and b"NOPASSWD:SETENV:" not in raw
        and b"Alias" not in raw
        and b"*" not in raw,
        "sudo_rule_generation_refused",
    )
    return raw


def _installed_launcher_snapshot(
    layout: Layout,
    expected_sha256: str,
) -> Snapshot:
    launcher = _snapshot(
        layout.tool_root / "launcher.sh",
        "sudo_rule_launcher_refused",
    )
    _need(
        launcher.uid == layout.root_uid
        and launcher.gid == layout.root_gid
        and launcher.mode == 0o700
        and launcher.sha256 == expected_sha256,
        "sudo_rule_launcher_identity_refused",
    )
    return launcher


def _prove_sudo_rule_parent(layout: Layout) -> None:
    parent = layout.sudo_rule.parent
    _assert_physical_ancestry(parent, "sudo_rule_parent_refused")
    _assert_directory(
        parent,
        layout.root_uid,
        layout.root_gid,
        0o750,
        "sudo_rule_parent_refused",
    )
    try:
        value = os.lstat(parent)
    except OSError as exc:
        raise InstallRefusal("sudo_rule_parent_refused") from exc
    _need(int(value.st_nlink) == 2, "sudo_rule_parent_refused")


def _run_visudo(layout: Layout, rule: Path) -> None:
    _assert_physical_ancestry(layout.visudo.parent, "sudo_rule_visudo_refused")
    visudo_before = _snapshot(layout.visudo, "sudo_rule_visudo_refused")
    _need(
        visudo_before.uid == layout.root_uid
        and visudo_before.gid == layout.root_gid
        and visudo_before.mode == 0o755,
        "sudo_rule_visudo_refused",
    )
    try:
        completed = subprocess.run(
            [str(layout.visudo), "-cf", str(rule)],
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env={
                "PATH": "/usr/sbin:/usr/bin:/sbin:/bin",
                "LANG": "C",
                "LC_ALL": "C",
            },
            pass_fds=(),
            timeout=30,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise InstallRefusal("sudo_rule_visudo_refused") from exc
    expected_stdout = (str(rule) + ": parsed OK\n").encode("utf-8")
    _need(
        completed.returncode == 0
        and completed.stderr == b""
        and completed.stdout == expected_stdout
        and len(completed.stdout) <= MAX_VISUDO_OUTPUT_BYTES,
        "sudo_rule_visudo_refused",
    )
    visudo_after = _snapshot(layout.visudo, "sudo_rule_visudo_refused")
    _need(
        visudo_before.readiness_identity() == visudo_after.readiness_identity()
        and visudo_before.data == visudo_after.data,
        "sudo_rule_visudo_refused",
    )


def _sudo_rule_file_snapshot(
    path: Path,
    expected: bytes,
    layout: Layout,
    nlink: int,
    code: str,
) -> Snapshot:
    value = _snapshot(
        path,
        code,
        MAX_VISUDO_OUTPUT_BYTES,
        (nlink,),
    )
    _need(
        value.uid == layout.root_uid
        and value.gid == layout.root_gid
        and value.mode == 0o440
        and value.data == expected,
        code,
    )
    return value


def _prove_sudo_rule(layout: Layout, launcher_sha256: str) -> Snapshot:
    _prove_sudo_rule_parent(layout)
    launcher_before = _installed_launcher_snapshot(layout, launcher_sha256)
    expected = _sudo_rule_bytes(layout, launcher_before.sha256)
    rule_before = _sudo_rule_file_snapshot(
        layout.sudo_rule,
        expected,
        layout,
        1,
        "sudo_rule_refused",
    )
    _run_visudo(layout, layout.sudo_rule)
    launcher_after = _installed_launcher_snapshot(layout, launcher_sha256)
    rule_after = _sudo_rule_file_snapshot(
        layout.sudo_rule,
        expected,
        layout,
        1,
        "sudo_rule_refused",
    )
    _need(
        launcher_before.readiness_identity() == launcher_after.readiness_identity()
        and launcher_before.data == launcher_after.data
        and rule_before.readiness_identity() == rule_after.readiness_identity()
        and rule_before.data == rule_after.data,
        "sudo_rule_reproof_refused",
    )
    return rule_after


def _ensure_sudo_rule(layout: Layout, launcher_sha256: str) -> Snapshot:
    parent = layout.sudo_rule.parent
    _prove_sudo_rule_parent(layout)
    launcher = _installed_launcher_snapshot(layout, launcher_sha256)
    expected = _sudo_rule_bytes(layout, launcher.sha256)
    stage = parent / ("." + layout.sudo_rule.name + ".stage")
    final_exists = _lexists(layout.sudo_rule)
    stage_exists = _lexists(stage)

    if final_exists and stage_exists:
        final_link = _sudo_rule_file_snapshot(
            layout.sudo_rule,
            expected,
            layout,
            2,
            "sudo_rule_recovery_refused",
        )
        stage_link = _sudo_rule_file_snapshot(
            stage,
            expected,
            layout,
            2,
            "sudo_rule_recovery_refused",
        )
        _need(
            final_link.readiness_identity() == stage_link.readiness_identity()
            and final_link.data == stage_link.data,
            "sudo_rule_recovery_refused",
        )
        try:
            os.unlink(stage)
            _fsync_directory(parent)
        except OSError as exc:
            raise InstallRefusal("sudo_rule_recovery_refused") from exc
        return _prove_sudo_rule(layout, launcher_sha256)

    if final_exists:
        _sudo_rule_file_snapshot(
            layout.sudo_rule,
            expected,
            layout,
            1,
            "sudo_rule_refused",
        )
        # This also makes a crash after stage unlink but before its directory
        # fsync durable before the rule is accepted as installed.
        _fsync_directory(parent)
        return _prove_sudo_rule(layout, launcher_sha256)

    # A stage without the final hardlink has no unforgeable ownership proof.
    # Preserve it for operator evidence rather than deleting or adopting it.
    _need(not stage_exists, "sudo_rule_stage_refused")
    try:
        _write_file(
            stage,
            expected,
            0o440,
            layout.root_uid,
            layout.root_gid,
        )
        _fsync_directory(parent)
    except InstallRefusal as exc:
        raise InstallRefusal("sudo_rule_publish_refused") from exc
    staged = _sudo_rule_file_snapshot(
        stage,
        expected,
        layout,
        1,
        "sudo_rule_stage_refused",
    )
    _run_visudo(layout, stage)
    staged_after = _sudo_rule_file_snapshot(
        stage,
        expected,
        layout,
        1,
        "sudo_rule_stage_refused",
    )
    _need(
        staged.readiness_identity() == staged_after.readiness_identity()
        and staged.data == staged_after.data,
        "sudo_rule_stage_refused",
    )
    try:
        os.link(stage, layout.sudo_rule, follow_symlinks=False)
    except OSError as exc:
        raise InstallRefusal("sudo_rule_publish_refused") from exc
    linked_stage = _sudo_rule_file_snapshot(
        stage,
        expected,
        layout,
        2,
        "sudo_rule_publish_refused",
    )
    linked_final = _sudo_rule_file_snapshot(
        layout.sudo_rule,
        expected,
        layout,
        2,
        "sudo_rule_publish_refused",
    )
    _need(
        linked_stage.readiness_identity() == linked_final.readiness_identity()
        and linked_stage.data == linked_final.data,
        "sudo_rule_publish_refused",
    )
    _fsync_directory(parent)
    try:
        os.unlink(stage)
    except OSError as exc:
        raise InstallRefusal("sudo_rule_publish_refused") from exc
    _sudo_rule_file_snapshot(
        layout.sudo_rule,
        expected,
        layout,
        1,
        "sudo_rule_publish_refused",
    )
    _fsync_directory(parent)
    return _prove_sudo_rule(layout, launcher_sha256)


def _git(repository: Path, arguments: Sequence[str]) -> bytes:
    resolved_repository = str(repository.resolve(strict=True))
    environment = {
        "PATH": os.environ.get("PATH", ""),
        "SYSTEMROOT": os.environ.get("SYSTEMROOT", ""),
        "GIT_CONFIG_NOSYSTEM": "1",
        "GIT_CONFIG_GLOBAL": os.devnull,
        "GIT_CONFIG_COUNT": "1",
        "GIT_CONFIG_KEY_0": "safe.directory",
        "GIT_CONFIG_VALUE_0": resolved_repository,
        "GIT_NO_REPLACE_OBJECTS": "1",
        "GIT_TERMINAL_PROMPT": "0",
    }
    try:
        completed = subprocess.run(
            ["git", "-C", resolved_repository, *arguments],
            check=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            env=environment,
        )
    except (OSError, subprocess.CalledProcessError) as exc:
        raise InstallRefusal("source_git_identity_refused") from exc
    return completed.stdout


def _git_blob_sha1(data: bytes) -> str:
    framed = b"blob " + str(len(data)).encode("ascii") + b"\0" + data
    return hashlib.sha1(framed).hexdigest()  # noqa: S324 - verifies Git's SHA-1 object ID


def _verify_git_source(
    repository: Path,
    revision: str,
    spec: SourceSpec,
    snapshot: Snapshot,
) -> None:
    output = _git(repository, ["ls-tree", "-z", "--full-tree", revision, "--", spec.repository_path])
    _need(output.count(b"\0") == 1 and output.endswith(b"\0"), "source_git_inventory_refused")
    header, separator, path = output[:-1].partition(b"\t")
    parts = header.split(b" ")
    _need(separator == b"\t" and len(parts) == 3, "source_git_inventory_refused")
    _need(parts[1] == b"blob" and path.decode("utf-8") == spec.repository_path,
          "source_git_inventory_refused")
    _need(parts[2].decode("ascii") == _git_blob_sha1(snapshot.data),
          "source_git_content_mismatch")


def _manifest(
    snapshots: Mapping[str, Snapshot],
    revision: str,
    layout: Layout,
) -> dict[str, Any]:
    files: dict[str, Any] = {}
    for spec in SOURCES:
        snapshot = snapshots[spec.name]
        files[spec.name] = {
            "destination": layout.destination(spec),
            "owner": spec.owner,
            "group": spec.group,
            "mode": spec.mode,
            "sha256": snapshot.sha256,
            "size": snapshot.size,
        }
    return {
        "schema": MANIFEST_SCHEMA,
        "tool_revision": revision,
        "portal_revision": PORTAL_REVISION,
        "files": files,
        "receiver_contract": {
            "command_prefix": "milepost-feed-config-",
            "launcher": str(layout.tool_root / "launcher.sh"),
            "modes": ["plan", "apply", "finalize", "recover", "rollback"],
            "identity_frame": "lowercase-hex40-newline-lowercase-hex64-newline",
        },
    }


def build_package(repository: Path, output: Path, revision: str, layout: Layout) -> None:
    """Build a transport directory from the exact checked-out Git revision."""

    _need(REVISION_RE.fullmatch(revision) is not None, "tool_revision_frame_refused")
    repository = repository.resolve(strict=True)
    head = _git(repository, ["rev-parse", "--verify", "HEAD"]).decode("ascii").strip()
    _need(head == revision, "source_checkout_revision_mismatch")
    _need(not _lexists(output), "package_destination_exists")
    output.parent.mkdir(parents=True, exist_ok=True)
    temporary = Path(tempfile.mkdtemp(prefix=".feed-config-package-", dir=output.parent))
    os.chmod(temporary, 0o700)
    published = False
    try:
        source_snapshots: dict[str, Snapshot] = {}
        for spec in SOURCES:
            source = repository / spec.repository_path
            snapshot = _snapshot(source, "source_file_refused")
            _verify_git_source(repository, revision, spec, snapshot)
            source_snapshots[spec.name] = snapshot
            _write_file(temporary / spec.name, snapshot.data, 0o600, os.getuid(), os.getgid())
        manifest = _canonical_json(_manifest(source_snapshots, revision, layout))
        _write_file(
            temporary / "install-manifest.json",
            manifest,
            0o600,
            os.getuid(),
            os.getgid(),
        )
        _need(
            _directory_names(temporary, "package_inventory_refused")
            == sorted([spec.name for spec in SOURCES] + ["install-manifest.json"]),
            "package_inventory_refused",
        )
        _fsync_directory(temporary)
        os.rename(temporary, output)
        _fsync_directory(output.parent)
        published = True
    finally:
        if not published:
            shutil.rmtree(temporary, ignore_errors=True)


def _exact_keys(value: Mapping[str, Any], expected: Iterable[str], code: str) -> None:
    _need(list(value.keys()) == list(expected), code)


def _valid_identity(value: Any) -> bool:
    if not isinstance(value, dict):
        return False
    if list(value.keys()) != ["sha256", "dev", "ino", "uid", "gid", "mode", "nlink", "size"]:
        return False
    if not isinstance(value["sha256"], str) or SHA256_RE.fullmatch(value["sha256"]) is None:
        return False
    for key in ("dev", "ino", "uid", "gid", "mode", "nlink", "size"):
        if not isinstance(value[key], int) or isinstance(value[key], bool) or value[key] < 0:
            return False
    return value["dev"] > 0 and value["ino"] > 0 and value["nlink"] == 1


def _verify_manifest(
    manifest: Mapping[str, Any],
    payload: Mapping[str, Snapshot],
    revision: str,
    layout: Layout,
) -> None:
    _exact_keys(
        manifest,
        ["schema", "tool_revision", "portal_revision", "files", "receiver_contract"],
        "package_manifest_refused",
    )
    _need(manifest["schema"] == MANIFEST_SCHEMA, "package_manifest_refused")
    _need(manifest["tool_revision"] == revision, "package_tool_revision_mismatch")
    _need(manifest["portal_revision"] == PORTAL_REVISION, "package_portal_revision_mismatch")
    files = manifest["files"]
    _need(isinstance(files, dict), "package_manifest_refused")
    _exact_keys(files, [spec.name for spec in SOURCES], "package_manifest_refused")
    for spec in SOURCES:
        entry = files[spec.name]
        _need(isinstance(entry, dict), "package_manifest_refused")
        _exact_keys(
            entry,
            ["destination", "owner", "group", "mode", "sha256", "size"],
            "package_manifest_refused",
        )
        expected = {
            "destination": layout.destination(spec),
            "owner": spec.owner,
            "group": spec.group,
            "mode": spec.mode,
            "sha256": payload[spec.name].sha256,
            "size": payload[spec.name].size,
        }
        _need(entry == expected, "package_file_identity_mismatch")
    contract = manifest["receiver_contract"]
    _need(isinstance(contract, dict), "package_manifest_refused")
    _exact_keys(
        contract,
        ["command_prefix", "launcher", "modes", "identity_frame"],
        "package_manifest_refused",
    )
    _need(
        contract
        == {
            "command_prefix": "milepost-feed-config-",
            "launcher": str(layout.tool_root / "launcher.sh"),
            "modes": ["plan", "apply", "finalize", "recover", "rollback"],
            "identity_frame": "lowercase-hex40-newline-lowercase-hex64-newline",
        },
        "package_receiver_contract_mismatch",
    )


def verify_package(
    package: Path,
    revision: str,
    layout: Layout,
) -> tuple[dict[str, Any], bytes, dict[str, Snapshot]]:
    expected_names = sorted([spec.name for spec in SOURCES] + ["install-manifest.json"])
    _need(_directory_names(package, "package_inventory_refused") == expected_names,
          "package_inventory_refused")
    payload = {
        spec.name: _snapshot(package / spec.name, "package_file_refused")
        for spec in SOURCES
    }
    manifest_snapshot = _snapshot(
        package / "install-manifest.json",
        "package_manifest_refused",
        MAX_JSON_BYTES,
    )
    manifest = _decode_canonical_json(manifest_snapshot.data, "package_manifest_refused")
    _verify_manifest(manifest, payload, revision, layout)
    return manifest, manifest_snapshot.data, payload


def _verify_production_package_path(
    package: Path,
    contract: SupervisorContract,
) -> None:
    root = Path("/root")
    expected = root / f"ewid-milepost-feed-config-install-{contract.run_id}"
    _need(str(package) == str(expected), "production_package_path_refused")
    _assert_physical_ancestry(root, "production_package_root_refused")
    try:
        root_stat = os.lstat(root)
    except OSError as exc:
        raise InstallRefusal("production_package_root_refused") from exc
    _need(
        stat.S_ISDIR(root_stat.st_mode)
        and int(root_stat.st_uid) == 0
        and int(root_stat.st_gid) == 0
        and stat.S_IMODE(root_stat.st_mode) == 0o700,
        "production_package_root_refused",
    )
    _assert_physical_ancestry(package, "production_package_path_refused")
    _assert_directory(package, 0, 0, 0o700, "production_package_metadata_refused")
    expected_names = sorted([spec.name for spec in SOURCES] + ["install-manifest.json"])
    _need(
        _directory_names(package, "production_package_inventory_refused")
        == expected_names,
        "production_package_inventory_refused",
    )
    for name in expected_names:
        try:
            value = os.lstat(package / name)
        except OSError as exc:
            raise InstallRefusal("production_package_file_refused") from exc
        _need(
            stat.S_ISREG(value.st_mode)
            and int(value.st_uid) == 0
            and int(value.st_gid) == 0
            and stat.S_IMODE(value.st_mode) == 0o600
            and int(value.st_nlink) == 1,
            "production_package_file_refused",
        )


def _read_revision_frame(stream: Any) -> str:
    frame = stream.read(42)
    _need(isinstance(frame, bytes), "tool_revision_frame_refused")
    _need(len(frame) == 41 and frame.endswith(b"\n"), "tool_revision_frame_refused")
    try:
        revision = frame[:-1].decode("ascii")
    except UnicodeDecodeError as exc:
        raise InstallRefusal("tool_revision_frame_refused") from exc
    _need(REVISION_RE.fullmatch(revision) is not None, "tool_revision_frame_refused")
    return revision


def _read_install_frame(stream: Any) -> tuple[str, str]:
    frame = stream.read(107)
    _need(isinstance(frame, bytes), "install_identity_frame_refused")
    match = re.fullmatch(b"([0-9a-f]{40})\n([0-9a-f]{64})\n", frame)
    _need(match is not None, "install_identity_frame_refused")
    assert match is not None
    return match.group(1).decode("ascii"), match.group(2).decode("ascii")


def _assert_directory(path: Path, uid: int, gid: int, mode: int, code: str) -> None:
    try:
        value = os.lstat(path)
    except OSError as exc:
        raise InstallRefusal(code) from exc
    _need(
        stat.S_ISDIR(value.st_mode)
        and value.st_uid == uid
        and value.st_gid == gid
        and stat.S_IMODE(value.st_mode) == mode,
        code,
    )


def _assert_root_nonwritable_directory(path: Path, root_uid: int, code: str) -> None:
    try:
        value = os.lstat(path)
    except OSError as exc:
        raise InstallRefusal(code) from exc
    _need(
        stat.S_ISDIR(value.st_mode)
        and int(value.st_uid) == root_uid
        and (stat.S_IMODE(value.st_mode) & 0o022) == 0,
        code,
    )


def _prove_install_ancestry(layout: Layout, deploy_parent: Path) -> None:
    ancestry = layout.protected_milepost_ancestry
    _need(
        len(ancestry) >= 2
        and ancestry[-1] == deploy_parent.parent
        and all(child.parent == parent for parent, child in zip(ancestry, ancestry[1:])),
        "install_ancestor_layout_refused",
    )
    for path in ancestry:
        _assert_root_nonwritable_directory(
            path,
            layout.root_uid,
            "install_ancestor_refused",
        )


def _snapshot_portal_marker(layout: Layout) -> Snapshot:
    marker = _snapshot(layout.current_sha, "portal_revision_marker_refused", 4096)
    _need(
        marker.uid == layout.receiver_uid
        and marker.gid == layout.receiver_gid
        and marker.mode == 0o644
        and marker.data == (PORTAL_REVISION + "\n").encode("ascii"),
        "portal_revision_marker_mismatch",
    )
    return marker


def _provision_operation_vault(
    layout: Layout,
    contract: SupervisorContract,
) -> None:
    _prove_supervisor_contract(layout, contract)
    _need(
        layout.controller_lock == layout.operation_root / "controller.lock",
        "operation_vault_layout_refused",
    )
    _assert_directory(
        layout.operation_root.parent,
        layout.receiver_uid,
        layout.receiver_gid,
        0o750,
        "operation_vault_parent_refused",
    )
    if not _lexists(layout.operation_root):
        _prove_supervisor_contract(layout, contract)
        try:
            os.mkdir(layout.operation_root, 0o700)
            os.chown(layout.operation_root, layout.root_uid, layout.root_gid)
            os.chmod(layout.operation_root, 0o700)
            _fsync_directory(layout.operation_root.parent)
        except OSError as exc:
            raise InstallRefusal("operation_vault_create_refused") from exc
        _prove_supervisor_contract(layout, contract)
    _assert_directory(
        layout.operation_root,
        layout.root_uid,
        layout.root_gid,
        0o700,
        "operation_vault_metadata_refused",
    )
    names = _directory_names(layout.operation_root, "operation_vault_inventory_refused")
    if not _lexists(layout.controller_lock):
        _need(names == [], "operation_vault_inventory_refused")
        _prove_supervisor_contract(layout, contract)
        _write_file(
            layout.controller_lock,
            b"",
            0o600,
            layout.root_uid,
            layout.root_gid,
        )
        _fsync_directory(layout.operation_root)
        _prove_supervisor_contract(layout, contract)
    lock = _snapshot(layout.controller_lock, "controller_lock_refused", 0)
    _need(
        lock.uid == layout.root_uid
        and lock.gid == layout.root_gid
        and lock.mode == 0o600
        and lock.size == 0,
        "controller_lock_metadata_mismatch",
    )


def _verify_install_state(
    layout: Layout,
    revision: str,
    expected_manifest_sha256: str,
) -> str:
    base = sorted(
        [spec.name for spec in SOURCES if spec.name != "receiver.sh"]
        + ["install-manifest.json"]
    )
    ready = sorted(base + ["readiness.json"])
    names = _directory_names(layout.tool_root, "installed_inventory_refused")
    _need(names in (base, ready), "installed_inventory_refused")
    _assert_directory(
        layout.tool_root,
        layout.root_uid,
        layout.root_gid,
        0o700,
        "installed_tool_root_refused",
    )
    installed: dict[str, Snapshot] = {}
    for spec in SOURCES:
        path = layout.receiver if spec.name == "receiver.sh" else layout.tool_root / spec.name
        snapshot = _snapshot(path, "installed_file_refused")
        uid, gid = layout.ids(spec)
        _need(
            snapshot.uid == uid
            and snapshot.gid == gid
            and snapshot.mode == spec.mode,
            "installed_file_metadata_mismatch",
        )
        installed[spec.name] = snapshot
    manifest_snapshot = _snapshot(
        layout.tool_root / "install-manifest.json",
        "installed_manifest_refused",
        MAX_JSON_BYTES,
    )
    _need(
        manifest_snapshot.uid == layout.root_uid
        and manifest_snapshot.gid == layout.root_gid
        and manifest_snapshot.mode == 0o600,
        "installed_manifest_metadata_mismatch",
    )
    _need(
        manifest_snapshot.sha256 == expected_manifest_sha256,
        "installed_manifest_trust_mismatch",
    )
    manifest = _decode_canonical_json(manifest_snapshot.data, "installed_manifest_refused")
    _verify_manifest(manifest, installed, revision, layout)
    if names == base:
        return "base"
    readiness_snapshot = _snapshot(
        layout.tool_root / "readiness.json",
        "installed_readiness_refused",
        MAX_JSON_BYTES,
    )
    _need(
        readiness_snapshot.uid == layout.root_uid
        and readiness_snapshot.gid == layout.root_gid
        and readiness_snapshot.mode == 0o600,
        "installed_readiness_metadata_mismatch",
    )
    readiness = _decode_canonical_json(readiness_snapshot.data, "installed_readiness_refused")
    _exact_keys(
        readiness,
        [
            "schema",
            "tool_revision",
            "portal_revision",
            "manifest",
            "files",
            "receiver_config",
            "receiver_contract_sha256",
            "id_config",
            "id_config_chain_sha256",
        ],
        "installed_readiness_refused",
    )
    _need(readiness["schema"] == READINESS_SCHEMA, "installed_readiness_refused")
    _need(readiness["tool_revision"] == revision, "installed_revision_mismatch")
    _need(readiness["portal_revision"] == PORTAL_REVISION, "installed_portal_revision_mismatch")
    _need(readiness["manifest"] == manifest_snapshot.readiness_identity(),
          "installed_readiness_mismatch")
    _need(
        readiness["files"]
        == {spec.name: installed[spec.name].readiness_identity() for spec in SOURCES},
        "installed_readiness_mismatch",
    )
    _need(_valid_identity(readiness.get("receiver_config")), "installed_readiness_refused")
    _need(_valid_identity(readiness.get("id_config")), "installed_readiness_refused")
    _need(
        isinstance(readiness.get("receiver_contract_sha256"), str)
        and SHA256_RE.fullmatch(readiness["receiver_contract_sha256"]) is not None,
        "installed_readiness_refused",
    )
    _need(
        isinstance(readiness.get("id_config_chain_sha256"), str)
        and SHA256_RE.fullmatch(readiness["id_config_chain_sha256"]) is not None,
        "installed_readiness_refused",
    )
    return "ready"


def _classify_receiver_state(layout: Layout, package_receiver: Snapshot) -> str:
    """Prove the out-of-tree receiver is reviewed-old or exact-new.

    The inherited supervisor locks and controller lock serialize every caller
    of this helper.  An exact-new result is the explicit recoverable state
    left by a crash after receiver publication but before tool-root rename.
    """

    receiver = _snapshot(
        layout.receiver,
        "receiver_live_baseline_refused",
        max(layout.receiver_baseline_size, package_receiver.size),
    )
    if (
        receiver.size == layout.receiver_baseline_size
        and receiver.sha256 == layout.receiver_baseline_sha256
    ):
        _need(
            receiver.uid == layout.root_uid
            and receiver.gid == layout.receiver_gid
            and receiver.mode == 0o750
            and receiver.nlink == 1,
            "receiver_live_metadata_refused",
        )
        return "baseline"
    if (
        receiver.size == package_receiver.size
        and receiver.sha256 == package_receiver.sha256
        and receiver.data == package_receiver.data
    ):
        _need(
            receiver.uid == layout.receiver_uid
            and receiver.gid == layout.receiver_gid
            and receiver.mode == 0o755
            and receiver.nlink == 1,
            "receiver_live_metadata_refused",
        )
        return "installed"
    raise InstallRefusal("receiver_live_baseline_refused")


def _publish_readiness_with_launcher(
    layout: Layout,
    revision: str,
    contract: SupervisorContract | None = None,
) -> str:
    contract = contract or _read_supervisor_contract(os.environ)
    _prove_supervisor_contract(layout, contract)
    launcher = layout.tool_root / "launcher.sh"
    environment = {
        "PATH": "/usr/sbin:/usr/bin:/sbin:/bin",
        "LANG": "C",
        "LC_ALL": "C",
        **contract.launcher_environment(),
    }
    try:
        completed = subprocess.run(
            [str(launcher), "install-readiness"],
            input=(revision + "\n").encode("ascii"),
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=environment,
            pass_fds=(7, 8, 30, 31),
            timeout=120,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise InstallRefusal("readiness_publisher_failed") from exc
    _need(
        completed.returncode == 0
        and completed.stderr == b""
        and len(completed.stdout) <= 4096,
           "readiness_publisher_failed")
    value = _decode_canonical_json(completed.stdout, "readiness_publisher_output_refused")
    _exact_keys(
        value,
        ["result", "tool_revision", "readiness_sha256"],
        "readiness_publisher_output_refused",
    )
    _need(value["result"] == "readiness-installed", "readiness_publisher_output_refused")
    _need(value["tool_revision"] == revision, "readiness_publisher_output_refused")
    _need(
        isinstance(value["readiness_sha256"], str)
        and SHA256_RE.fullmatch(value["readiness_sha256"]) is not None,
        "readiness_publisher_output_refused",
    )
    _prove_supervisor_contract(layout, contract)
    return value["readiness_sha256"]


def _success_descriptor_identity(
    descriptor: int,
    expected_id: str,
) -> tuple[int, int, int]:
    try:
        value = os.fstat(descriptor)
        flags = fcntl.fcntl(descriptor, fcntl.F_GETFL) if fcntl is not None else -1
    except OSError as exc:
        raise InstallRefusal("success_receipt_fd_refused") from exc
    _need(
        fcntl is not None
        and stat.S_ISFIFO(value.st_mode)
        and int(value.st_nlink) == 1
        and _file_id(value) == expected_id
        and flags & os.O_ACCMODE == os.O_WRONLY,
        "success_receipt_fd_refused",
    )
    try:
        for name in os.listdir("/proc/self/fd"):
            if not name.isdigit() or int(name) == descriptor:
                continue
            candidate = int(name)
            try:
                candidate_stat = os.fstat(candidate)
                candidate_flags = fcntl.fcntl(candidate, fcntl.F_GETFL)
            except OSError:
                continue
            if (
                _file_id(candidate_stat) == expected_id
                and candidate_flags & os.O_ACCMODE != os.O_RDONLY
            ):
                raise InstallRefusal("success_receipt_fd_refused")
    except OSError as exc:
        raise InstallRefusal("success_receipt_fd_refused") from exc
    return int(value.st_dev), int(value.st_ino), int(value.st_mode)


def _output_descriptor_identity(descriptor: int) -> tuple[int, int, int]:
    try:
        value = os.fstat(descriptor)
        flags = fcntl.fcntl(descriptor, fcntl.F_GETFL) if fcntl is not None else -1
    except OSError as exc:
        raise InstallRefusal("success_output_fd_refused") from exc
    _need(
        fcntl is not None and flags & os.O_ACCMODE != os.O_RDONLY,
        "success_output_fd_refused",
    )
    return int(value.st_dev), int(value.st_ino), int(value.st_mode)


def _write_all_to_descriptor(
    descriptor: int,
    raw: bytes,
    expected: tuple[int, int, int],
) -> None:
    _need(
        _output_descriptor_identity(descriptor) == expected,
        "success_output_fd_refused",
    )
    offset = 0
    try:
        while offset < len(raw):
            written = os.write(descriptor, raw[offset:])
            _need(written > 0, "success_output_write_refused")
            offset += written
    except OSError as exc:
        raise InstallRefusal("success_output_write_refused") from exc


def _emit_success_receipt(
    descriptor: int,
    expected: tuple[int, int, int],
    expected_id: str,
) -> None:
    _need(
        _success_descriptor_identity(descriptor, expected_id) == expected,
        "success_receipt_fd_refused",
    )
    try:
        written = os.write(descriptor, b"C")
    except OSError as exc:
        raise InstallRefusal("success_receipt_write_refused") from exc
    _need(written == 1, "success_receipt_write_refused")
    try:
        os.close(descriptor)
    except OSError as exc:
        raise InstallRefusal("success_receipt_close_refused") from exc


def install_package(
    package: Path,
    revision: str,
    expected_manifest_sha256: str,
    layout: Layout,
    readiness_publisher: Callable[[Layout, str], str] | None = None,
    success_fd: int | None = None,
    success_output_fd: int | None = None,
) -> str:
    """Publish an exact base package, then bootstrap its readiness receipt.

    The newly installed fixed launcher has a dedicated ``install-readiness``
    path which needs no existing receipt or controller run.  It holds both ID
    locks, snapshots the physical config by fd, and atomically adds readiness.
    This explicit base -> readiness order avoids a bootstrap circle.
    """

    _need(os.name == "posix" and sys.platform.startswith("linux"), "installer_requires_linux")
    _need(REVISION_RE.fullmatch(revision) is not None, "tool_revision_frame_refused")
    _need(SHA256_RE.fullmatch(expected_manifest_sha256) is not None,
          "manifest_sha256_frame_refused")
    contract = _read_supervisor_contract(os.environ)
    _need(
        (success_fd is None and success_output_fd is None)
        or (success_fd is not None and success_output_fd is not None),
        "success_protocol_fd_refused",
    )
    receipt_identity = _success_descriptor_identity(10, contract.receipt_id)
    if success_fd is not None:
        _need(success_fd == 10, "success_receipt_fd_refused")
    success_identity = receipt_identity if success_fd is not None else None
    output_identity = (
        _output_descriptor_identity(success_output_fd)
        if success_output_fd is not None
        else None
    )
    _prove_supervisor_contract(layout, contract)
    _need(layout.tool_root.parent == layout.receiver.parent, "install_parent_layout_refused")
    parent = layout.tool_root.parent
    _assert_physical_ancestry(parent, "install_parent_ancestry_refused")
    _prove_install_ancestry(layout, parent)
    _assert_directory(
        parent,
        layout.root_uid,
        layout.receiver_gid,
        0o750,
        "install_parent_refused",
    )
    _assert_physical_ancestry(
        layout.operation_root.parent,
        "operation_vault_parent_ancestry_refused",
    )
    _, manifest_bytes, verified_payload = verify_package(package, revision, layout)
    _need(
        hashlib.sha256(manifest_bytes).hexdigest() == expected_manifest_sha256,
        "package_manifest_trust_mismatch",
    )
    trusted_launcher_sha256 = verified_payload["launcher.sh"].sha256
    package_receiver = verified_payload["receiver.sh"]
    _prove_supervisor_contract(layout, contract)
    _provision_operation_vault(layout, contract)
    _prove_supervisor_contract(layout, contract)
    controller_descriptor: int | None = _acquire_controller_install_lock(layout)
    try:
        assert controller_descriptor is not None
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        marker_before = _snapshot_portal_marker(layout)
        _classify_receiver_state(layout, package_receiver)

        def publish() -> str:
            if readiness_publisher is not None:
                return readiness_publisher(layout, revision)
            return _publish_readiness_with_launcher(layout, revision, contract)

        if _lexists(layout.tool_root):
            state = _verify_install_state(layout, revision, expected_manifest_sha256)
            _prove_controller_install_lock(layout, controller_descriptor)
            _prove_supervisor_contract(layout, contract)
            readiness_sha256 = publish()
            _prove_controller_install_lock(layout, controller_descriptor)
            _prove_supervisor_contract(layout, contract)
            _need(
                _verify_install_state(layout, revision, expected_manifest_sha256) == "ready",
                "installed_state_refused",
            )
            _need(
                _snapshot(
                    layout.tool_root / "readiness.json",
                    "installed_readiness_refused",
                    MAX_JSON_BYTES,
                ).sha256 == readiness_sha256,
                "readiness_publisher_digest_mismatch",
            )
            _ensure_sudo_rule(layout, trusted_launcher_sha256)
            marker_after = _snapshot_portal_marker(layout)
            _provision_operation_vault(layout, contract)
            _prove_controller_install_lock(layout, controller_descriptor)
            _prove_supervisor_contract(layout, contract)
            _need(
                marker_before.readiness_identity() == marker_after.readiness_identity()
                and marker_before.data == marker_after.data,
                "portal_revision_marker_changed",
            )
            _prove_controller_install_lock(layout, controller_descriptor)
            _prove_supervisor_contract(layout, contract)
            _prove_sudo_rule(layout, trusted_launcher_sha256)
            _release_controller_install_lock(controller_descriptor)
            controller_descriptor = None
            if success_fd is not None:
                assert success_identity is not None and success_output_fd is not None
                assert output_identity is not None
                _write_all_to_descriptor(
                    success_output_fd,
                    _canonical_json(
                        {
                            "ok": True,
                            "operation": "install",
                            "outcome": (
                                "readiness_installed" if state == "base" else "already_installed"
                            ),
                            "tool_revision": revision,
                            "readiness_sha256": readiness_sha256,
                        }
                    ),
                    output_identity,
                )
                _emit_success_receipt(success_fd, success_identity, contract.receipt_id)
            return "readiness_installed" if state == "base" else "already_installed"

        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        stage_root = Path(tempfile.mkdtemp(prefix=".feed-config-tool-stage-", dir=parent))
        os.chmod(stage_root, 0o700)
        os.chown(stage_root, layout.root_uid, layout.root_gid)
        receiver_fd, receiver_stage_name = tempfile.mkstemp(
            prefix=".receiver-stage-",
            dir=parent,
        )
        os.close(receiver_fd)
        receiver_stage = Path(receiver_stage_name)
        receiver_stage.unlink()

        # A failed run deliberately preserves any unpublished root-only stage
        # for the ID supervisor's evidence/cleanup protocol.  This installer
        # never removes either inherited marker directory or the package.
        for spec in SOURCES:
            package_snapshot = verified_payload[spec.name]
            uid, gid = layout.ids(spec)
            destination = receiver_stage if spec.name == "receiver.sh" else stage_root / spec.name
            _write_file(
                destination,
                package_snapshot.data,
                spec.mode,
                uid,
                gid,
            )
        _write_file(
            stage_root / "install-manifest.json",
            manifest_bytes,
            0o600,
            layout.root_uid,
            layout.root_gid,
        )
        expected = sorted(
            [spec.name for spec in SOURCES if spec.name != "receiver.sh"]
            + ["install-manifest.json"]
        )
        _need(_directory_names(stage_root, "install_stage_inventory_refused") == expected,
              "install_stage_inventory_refused")
        _fsync_directory(stage_root)
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)

        # Publish the receiver first.  Until the root tree rename, its fixed
        # command points to a missing root-only launcher and therefore fails
        # closed.  The preserved stage is evidence if either rename fails.
        # A retry after that exact crash proves the already-published new bytes
        # and keeps their inode instead of blindly replacing them again.
        receiver_state = _classify_receiver_state(layout, package_receiver)
        if receiver_state == "baseline":
            os.replace(receiver_stage, layout.receiver)
        else:
            _need(receiver_state == "installed", "receiver_live_baseline_refused")
            receiver_stage.unlink()
        _fsync_directory(parent)
        _need(
            _classify_receiver_state(layout, package_receiver) == "installed",
            "receiver_publish_refused",
        )
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        os.rename(stage_root, layout.tool_root)
        _fsync_directory(parent)
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)

        _need(
            _verify_install_state(layout, revision, expected_manifest_sha256) == "base",
            "installed_base_state_refused",
        )
        readiness_sha256 = publish()
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        _need(
            _verify_install_state(layout, revision, expected_manifest_sha256) == "ready",
            "installed_state_refused",
        )
        _need(
            _snapshot(
                layout.tool_root / "readiness.json",
                "installed_readiness_refused",
                MAX_JSON_BYTES,
            ).sha256 == readiness_sha256,
            "readiness_publisher_digest_mismatch",
        )
        _ensure_sudo_rule(layout, trusted_launcher_sha256)
        marker_after = _snapshot_portal_marker(layout)
        _provision_operation_vault(layout, contract)
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        _need(
            marker_before.readiness_identity() == marker_after.readiness_identity()
            and marker_before.data == marker_after.data,
            "portal_revision_marker_changed",
        )
        _prove_controller_install_lock(layout, controller_descriptor)
        _prove_supervisor_contract(layout, contract)
        _prove_sudo_rule(layout, trusted_launcher_sha256)
        _release_controller_install_lock(controller_descriptor)
        controller_descriptor = None
        if success_fd is not None:
            assert success_identity is not None and success_output_fd is not None
            assert output_identity is not None
            _write_all_to_descriptor(
                success_output_fd,
                _canonical_json(
                    {
                        "ok": True,
                        "operation": "install",
                        "outcome": "installed",
                        "tool_revision": revision,
                        "readiness_sha256": readiness_sha256,
                    }
                ),
                output_identity,
            )
            _emit_success_receipt(success_fd, success_identity, contract.receipt_id)
        return "installed"
    except BaseException:
        if controller_descriptor is not None:
            try:
                os.close(controller_descriptor)
            except OSError:
                pass
        raise


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(add_help=False)
    subparsers = parser.add_subparsers(dest="operation", required=True)
    build = subparsers.add_parser("build", add_help=False)
    build.add_argument("repository")
    build.add_argument("package")
    install = subparsers.add_parser("install", add_help=False)
    install.add_argument("package")
    return parser


def main(argv: Sequence[str] | None = None) -> int:
    try:
        arguments = _parser().parse_args(argv)
        if arguments.operation == "build":
            revision = os.environ.get("GITHUB_SHA", "")
            _need(REVISION_RE.fullmatch(revision) is not None, "github_sha_refused")
            build_package(
                Path(arguments.repository),
                Path(arguments.package),
                revision,
                Layout.production(resolve_identities=False),
            )
            manifest_sha256 = _snapshot(
                Path(arguments.package) / "install-manifest.json",
                "package_manifest_refused",
                MAX_JSON_BYTES,
            ).sha256
            sys.stdout.buffer.write(
                _canonical_json(
                    {
                        "ok": True,
                        "operation": "build",
                        "tool_revision": revision,
                        "manifest_sha256": manifest_sha256,
                    }
                )
            )
            sys.stdout.buffer.flush()
            return 0
        _need(hasattr(os, "geteuid") and os.geteuid() == 0, "installer_requires_root")
        revision, expected_manifest_sha256 = _read_install_frame(sys.stdin.buffer)
        package = Path(arguments.package)
        contract = _read_supervisor_contract(os.environ)
        _verify_production_package_path(package, contract)
        install_package(
            package,
            revision,
            expected_manifest_sha256,
            Layout.production(),
            success_fd=10,
            success_output_fd=1,
        )
        return 0
    except (InstallRefusal, argparse.ArgumentError) as exc:
        reason = exc.code if isinstance(exc, InstallRefusal) else "arguments_refused"
        print(json.dumps({"ok": False, "reason": reason}), file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
