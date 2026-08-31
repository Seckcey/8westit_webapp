#!/usr/bin/env python3
"""Fail-closed Linux atomic operations for the fixed 2026-08-30 repair.

The production CLI accepts only a closed verb vocabulary. It accepts no
caller-selected paths, hashes, tokens, values, or configuration bytes and it
never prints any of those values. The PHP controller is the sole owner of the
fixed ``controller.lock`` flock; this child validates that file but deliberately
does not take a conflicting second flock.

All public namespace transitions use Linux ``renameat2`` with either
``RENAME_NOREPLACE`` or ``RENAME_EXCHANGE``. There is no rename/copy fallback
or shell command. The sole unlink is limited to a proved torn
``locks.json.stage`` before any lock or configuration effect exists.
"""

from __future__ import annotations

import ctypes
import errno
import hashlib
import json
import os
import re
import secrets
import stat
import sys
from dataclasses import dataclass
from typing import Any, Final, Mapping, Sequence


OPERATION_ID: Final = "milepost-id-feed-config-repair-20260830"
LOCKS_SCHEMA: Final = "8west.milepost.feed-config-repair.locks.v2"
PREPARE_SCHEMA: Final = "8west.milepost.feed-config-repair.prepare.v2"
TERMINAL_SCHEMA: Final = "8west.milepost.feed-config-repair.terminal.v2"
PENDING_SCHEMA: Final = "8west.milepost.feed-config-repair.apply-pending.v2"
MAX_DOCUMENT_BYTES: Final = 64 * 1024
MAX_CONFIG_BYTES: Final = 8 * 1024 * 1024
RENAME_NOREPLACE: Final = 1
RENAME_EXCHANGE: Final = 2
LOCK_DIR_MODE: Final = 0o700
LOCK_OWNER_MODE: Final = 0o600
CONFIG_MODE: Final = 0o640
DOCUMENT_MODE: Final = 0o600
CONTROLLER_MODE: Final = 0o600
HEX64 = re.compile(r"^[0-9a-f]{64}$")
LEGACY_LOCK_TOKEN = re.compile(r"^lock-[1-9][0-9]{0,19}-[0-9a-f]{24}$")
DEPLOY_TOKEN = re.compile(r"^mp-feed-config-20260830-deploy-[0-9a-f]{64}$")
PILOT_TOKEN = re.compile(r"^mp-feed-config-20260830-pilot-[0-9a-f]{64}$")
SAFE_CODE = re.compile(r"^[a-z][a-z0-9_]{0,95}$")


class AtomicRefusal(RuntimeError):
    """A secret-free, machine-stable refusal."""

    def __init__(self, code: str):
        if SAFE_CODE.fullmatch(code) is None:
            code = "atomic_operation_refused"
        super().__init__(code)
        self.code = code


def _need(condition: bool, code: str) -> None:
    if not condition:
        raise AtomicRefusal(code)


def _linux_required() -> None:
    _need(sys.platform.startswith("linux"), "linux_required")


def _simple_name(value: str, code: str = "relative_name_refused") -> str:
    _need(
        isinstance(value, str)
        and value not in ("", ".", "..")
        and "/" not in value
        and "\x00" not in value,
        code,
    )
    return value


def _canonical_absolute(path: str) -> str:
    _need(
        isinstance(path, str)
        and path.startswith("/")
        and "\x00" not in path
        and os.path.normpath(path) == path
        and path != "/",
        "absolute_path_refused",
    )
    return path


def _mode(value: os.stat_result) -> int:
    return stat.S_IMODE(value.st_mode)


def _stable_stat(value: os.stat_result) -> tuple[int, ...]:
    return (
        int(value.st_dev), int(value.st_ino), int(value.st_uid), int(value.st_gid),
        int(value.st_mode), int(value.st_nlink), int(value.st_size),
        int(value.st_mtime_ns), int(value.st_ctime_ns),
    )


def _directory_identity(value: os.stat_result) -> tuple[int, int, int, int, int]:
    return (int(value.st_dev), int(value.st_ino), int(value.st_uid), int(value.st_gid), _mode(value))


def _read_all(fd: int, expected_size: int, maximum: int, code: str) -> bytes:
    _need(0 <= expected_size <= maximum, code)
    chunks: list[bytes] = []
    remaining = expected_size + 1
    while remaining > 0:
        part = os.read(fd, min(remaining, 128 * 1024))
        if not part:
            break
        chunks.append(part)
        remaining -= len(part)
    raw = b"".join(chunks)
    _need(len(raw) == expected_size, code)
    return raw


def _write_all(fd: int, raw: bytes, code: str) -> None:
    written = 0
    while written < len(raw):
        try:
            count = os.write(fd, raw[written:])
        except OSError as exc:
            raise AtomicRefusal(code) from exc
        _need(count > 0, code)
        written += count


def _fsync(fd: int, code: str) -> None:
    try:
        os.fsync(fd)
    except OSError as exc:
        raise AtomicRefusal(code) from exc


_renameat2_symbol: Any | None = None


def _renameat2(old_dir_fd: int, old_name: str, new_dir_fd: int, new_name: str, flags: int) -> None:
    """Invoke libc renameat2 directly; a missing syscall is fatal."""
    _linux_required()
    _simple_name(old_name)
    _simple_name(new_name)
    _need(flags in (RENAME_NOREPLACE, RENAME_EXCHANGE), "rename_flags_refused")
    global _renameat2_symbol
    if _renameat2_symbol is None:
        try:
            libc = ctypes.CDLL(None, use_errno=True)
            symbol = libc.renameat2
            symbol.argtypes = (ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint)
            symbol.restype = ctypes.c_int
            _renameat2_symbol = symbol
        except (AttributeError, OSError) as exc:
            raise AtomicRefusal("renameat2_unavailable") from exc
    result = _renameat2_symbol(old_dir_fd, os.fsencode(old_name), new_dir_fd, os.fsencode(new_name), flags)
    if result == 0:
        return
    error = ctypes.get_errno()
    if error == errno.ENOSYS:
        raise AtomicRefusal("renameat2_unavailable")
    if error in (errno.EEXIST, errno.ENOTEMPTY):
        raise AtomicRefusal("rename_destination_exists")
    if error == errno.EXDEV:
        raise AtomicRefusal("rename_cross_filesystem_refused")
    if error in (errno.ENOENT, errno.ESTALE):
        raise AtomicRefusal("rename_source_or_parent_changed")
    if error in (errno.ELOOP, errno.ENOTDIR):
        raise AtomicRefusal("rename_path_identity_refused")
    raise AtomicRefusal("renameat2_failed")


@dataclass(frozen=True)
class DirectorySpec:
    path: str
    uid: int
    gid: int
    mode: int

    def __post_init__(self) -> None:
        _canonical_absolute(self.path)
        _need(type(self.uid) is int and self.uid >= 0, "directory_uid_refused")
        _need(type(self.gid) is int and self.gid >= 0, "directory_gid_refused")
        _need(type(self.mode) is int and 0 <= self.mode <= 0o777, "directory_mode_refused")


@dataclass(frozen=True)
class LockSpec:
    parent: DirectorySpec
    stage_name: str
    canonical_name: str
    tombstone_name: str

    def __post_init__(self) -> None:
        names = (_simple_name(self.stage_name), _simple_name(self.canonical_name), _simple_name(self.tombstone_name))
        _need(len(set(names)) == 3, "lock_names_overlap")


@dataclass(frozen=True)
class Layout:
    operation_root: DirectorySpec
    config_parent: DirectorySpec
    deploy_lock: LockSpec
    pilot_lock: LockSpec
    tool_revision: str
    readiness_sha256: str
    controller_name: str = "controller.lock"
    locks_name: str = "locks.json"
    locks_stage_name: str = "locks.json.stage"
    prepare_name: str = "prepare.json"
    prepare_stage_name: str = "prepare.json.stage"
    terminal_name: str = "terminal.json"
    terminal_stage_name: str = "terminal.json.stage"
    preimage_name: str = "preimage.php"
    preimage_stage_name: str = "preimage.php.stage"
    pending_name: str = "apply-pending.json"
    pending_stage_name: str = "apply-pending.json.stage"
    config_name: str = "config.php"
    swap_name: str = "config.swap.php"
    swap_stage_name: str = "config.swap.php.stage"
    document_uid: int = 0
    document_gid: int = 0
    controller_uid: int = 0
    controller_gid: int = 0
    lock_uid: int = 0
    lock_gid: int = 0
    config_uid: int = 0
    config_gid: int = 0

    def __post_init__(self) -> None:
        names = (
            self.controller_name, self.locks_name, self.locks_stage_name, self.prepare_name,
            self.prepare_stage_name, self.terminal_name, self.terminal_stage_name,
            self.preimage_name, self.preimage_stage_name, self.pending_name,
            self.pending_stage_name, self.config_name, self.swap_name, self.swap_stage_name,
        )
        for name in names:
            _simple_name(name)
        _need(len(set(names)) == len(names), "operation_names_overlap")
        for value in (
            self.document_uid, self.document_gid, self.controller_uid, self.controller_gid,
            self.lock_uid, self.lock_gid, self.config_uid, self.config_gid,
        ):
            _need(type(value) is int and value >= 0, "layout_identity_refused")
        _need(re.fullmatch(r"[0-9a-f]{40}", self.tool_revision) is not None,
              "layout_tool_revision_refused")
        _need(HEX64.fullmatch(self.readiness_sha256) is not None,
              "layout_readiness_digest_refused")


@dataclass(frozen=True)
class FileIdentity:
    sha256: str
    dev: int
    ino: int
    uid: int
    gid: int
    mode: int
    nlink: int
    size: int

    @classmethod
    def from_mapping(cls, value: Mapping[str, Any], label: str) -> "FileIdentity":
        keys = ["sha256", "dev", "ino", "uid", "gid", "mode", "nlink", "size"]
        _need(isinstance(value, dict) and list(value.keys()) == keys, f"{label}_fields_refused")
        _need(isinstance(value["sha256"], str) and HEX64.fullmatch(value["sha256"]) is not None,
              f"{label}_sha256_refused")
        for key in keys[1:]:
            _need(type(value[key]) is int and value[key] >= 0, f"{label}_{key}_refused")
        _need(value["dev"] > 0 and value["ino"] > 0, f"{label}_inode_refused")
        _need(value["mode"] == CONFIG_MODE, f"{label}_mode_refused")
        _need(value["nlink"] == 1, f"{label}_nlink_refused")
        _need(value["size"] <= MAX_CONFIG_BYTES, f"{label}_size_refused")
        return cls(**{key: value[key] for key in keys})


@dataclass(frozen=True)
class ObservedFile:
    sha256: str
    dev: int
    ino: int
    uid: int
    gid: int
    mode: int
    nlink: int
    size: int

    def matches(self, expected: FileIdentity) -> bool:
        return all(getattr(self, key) == getattr(expected, key)
                   for key in ("sha256", "dev", "ino", "uid", "gid", "mode", "nlink", "size"))


@dataclass(frozen=True)
class LockIdentity:
    token: str
    directory_dev: int
    directory_ino: int
    owner_dev: int
    owner_ino: int
    uid: int
    gid: int

    def matches(self, expected: "PreparedLockIdentity") -> bool:
        return all(getattr(self, key) == getattr(expected, key) for key in (
            "token", "directory_dev", "directory_ino", "owner_dev", "owner_ino", "uid", "gid",
        ))


@dataclass(frozen=True)
class PreparedLockIdentity:
    token: str
    directory_dev: int
    directory_ino: int
    owner_dev: int
    owner_ino: int
    uid: int
    gid: int

    @classmethod
    def from_mapping(cls, value: Mapping[str, Any], label: str, expected_token: str,
                     layout: Layout) -> "PreparedLockIdentity":
        keys = ["token", "directory_dev", "directory_ino", "owner_dev", "owner_ino", "uid", "gid"]
        _need(isinstance(value, dict) and list(value.keys()) == keys, f"{label}_lock_fields_refused")
        _need(value["token"] == expected_token, f"{label}_lock_token_refused")
        for key in keys[1:]:
            _need(type(value[key]) is int and value[key] >= 0, f"{label}_lock_{key}_refused")
        _need(value["directory_dev"] > 0 and value["directory_ino"] > 0
              and value["owner_dev"] == value["directory_dev"] and value["owner_ino"] > 0
              and value["owner_ino"] != value["directory_ino"],
              f"{label}_lock_inode_refused")
        _need((value["uid"], value["gid"]) == (layout.lock_uid, layout.lock_gid),
              f"{label}_lock_identity_refused")
        return cls(**{key: value[key] for key in keys})


@dataclass(frozen=True)
class LockPlan:
    document_sha256: str
    tool_revision: str
    readiness_sha256: str
    deploy_token: str
    pilot_token: str
    uid: int
    gid: int

    def token(self, role: str) -> str:
        _need(role in ("deploy", "pilot"), "lock_role_refused")
        return self.deploy_token if role == "deploy" else self.pilot_token


@dataclass(frozen=True)
class Prepare:
    document_sha256: str
    tool_revision: str
    readiness_sha256: str
    locks_json_sha256: str
    before: FileIdentity
    after: FileIdentity
    deploy: PreparedLockIdentity
    pilot: PreparedLockIdentity


@dataclass(frozen=True)
class Terminal:
    outcome: str
    tool_revision: str
    readiness_sha256: str
    locks_json_sha256: str
    prepare_sha256: str | None
    config_sha256: str | None
    config_dev: int | None
    config_ino: int | None


def _pairs_without_duplicates(pairs: Sequence[tuple[str, Any]]) -> dict[str, Any]:
    result: dict[str, Any] = {}
    for key, value in pairs:
        if key in result:
            raise AtomicRefusal("document_duplicate_key_refused")
        result[key] = value
    return result


def _decode_json(raw: bytes, size_code: str) -> Mapping[str, Any]:
    _need(0 < len(raw) <= MAX_DOCUMENT_BYTES, size_code)
    _need(raw.endswith(b"\n") and raw.count(b"\n") == 1 and b"\r" not in raw and b"\x00" not in raw,
          "document_encoding_refused")
    try:
        text = raw[:-1].decode("utf-8", "strict")
        value = json.loads(text, object_pairs_hook=_pairs_without_duplicates,
                           parse_constant=lambda _value: (_ for _ in ()).throw(
                               AtomicRefusal("document_number_refused")))
    except AtomicRefusal:
        raise
    except (UnicodeDecodeError, json.JSONDecodeError, TypeError, ValueError) as exc:
        raise AtomicRefusal("document_json_refused") from exc
    _need(isinstance(value, dict), "document_shape_refused")
    return value


def _encode_json(value: Mapping[str, Any]) -> bytes:
    return (json.dumps(value, separators=(",", ":"), ensure_ascii=True) + "\n").encode("ascii")


def _is_torn_lock_plan_prefix(raw: bytes, layout: Layout) -> bool:
    """Accept only a strict byte prefix of the one possible lock-plan shape."""
    template = _encode_json({
        "schema": LOCKS_SCHEMA,
        "operation_id": OPERATION_ID,
        "tool_revision": layout.tool_revision,
        "readiness_sha256": layout.readiness_sha256,
        "uid": layout.lock_uid,
        "gid": layout.lock_gid,
        "deploy_token": "mp-feed-config-20260830-deploy-" + "0" * 64,
        "pilot_token": "mp-feed-config-20260830-pilot-" + "1" * 64,
    })
    deploy_run = b"0" * 64
    pilot_run = b"1" * 64
    prefix, remainder = template.split(deploy_run, 1)
    middle, suffix = remainder.split(pilot_run, 1)
    if len(raw) <= len(prefix):
        return len(raw) < len(template) and prefix.startswith(raw)
    if not raw.startswith(prefix):
        return False
    remaining = raw[len(prefix):]
    deploy = remaining[:64]
    if any(value not in b"0123456789abcdef" for value in deploy):
        return False
    if len(remaining) < 64:
        return True
    remaining = remaining[64:]
    if len(remaining) <= len(middle):
        return len(raw) < len(template) and middle.startswith(remaining)
    if not remaining.startswith(middle):
        return False
    remaining = remaining[len(middle):]
    pilot = remaining[:64]
    if any(value not in b"0123456789abcdef" for value in pilot):
        return False
    if len(remaining) < 64:
        return True
    remaining = remaining[64:]
    return len(raw) < len(template) and suffix.startswith(remaining)


def _parse_lock_plan(raw: bytes, layout: Layout) -> LockPlan:
    value = _decode_json(raw, "locks_size_refused")
    keys = [
        "schema", "operation_id", "tool_revision", "readiness_sha256",
        "uid", "gid", "deploy_token", "pilot_token",
    ]
    _need(list(value.keys()) == keys, "locks_fields_refused")
    _need(value["schema"] == LOCKS_SCHEMA, "locks_schema_refused")
    _need(value["operation_id"] == OPERATION_ID, "locks_operation_refused")
    _need(value["tool_revision"] == layout.tool_revision, "locks_tool_revision_refused")
    _need(value["readiness_sha256"] == layout.readiness_sha256,
          "locks_readiness_digest_refused")
    _need(type(value["uid"]) is int and type(value["gid"]) is int, "locks_identity_refused")
    _need((value["uid"], value["gid"]) == (layout.lock_uid, layout.lock_gid), "locks_identity_refused")
    _need(isinstance(value["deploy_token"], str) and DEPLOY_TOKEN.fullmatch(value["deploy_token"]),
          "deploy_token_refused")
    _need(isinstance(value["pilot_token"], str) and PILOT_TOKEN.fullmatch(value["pilot_token"]),
          "pilot_token_refused")
    return LockPlan(
        hashlib.sha256(raw).hexdigest(), value["tool_revision"], value["readiness_sha256"],
        value["deploy_token"], value["pilot_token"], value["uid"], value["gid"],
    )


def _parse_prepare(raw: bytes, layout: Layout, locks: LockPlan) -> Prepare:
    value = _decode_json(raw, "prepare_size_refused")
    _need(list(value.keys()) == [
        "schema", "operation_id", "tool_revision", "readiness_sha256",
        "locks_json_sha256", "before", "after", "locks",
    ],
          "prepare_fields_refused")
    _need(value["schema"] == PREPARE_SCHEMA, "prepare_schema_refused")
    _need(value["operation_id"] == OPERATION_ID, "prepare_operation_refused")
    _need(isinstance(value["tool_revision"], str)
          and re.fullmatch(r"[0-9a-f]{40}", value["tool_revision"]) is not None,
          "prepare_tool_revision_refused")
    _need(isinstance(value["readiness_sha256"], str)
          and HEX64.fullmatch(value["readiness_sha256"]) is not None,
          "prepare_readiness_digest_refused")
    _need(value["tool_revision"] == locks.tool_revision
          and value["readiness_sha256"] == locks.readiness_sha256,
          "prepare_readiness_binding_refused")
    _need(value["locks_json_sha256"] == locks.document_sha256, "prepare_locks_digest_refused")
    _need(isinstance(value["locks"], dict) and list(value["locks"].keys()) == ["deploy", "pilot"],
          "prepare_locks_refused")
    before = FileIdentity.from_mapping(value["before"], "before")
    after = FileIdentity.from_mapping(value["after"], "after")
    deploy = PreparedLockIdentity.from_mapping(value["locks"]["deploy"], "deploy", locks.deploy_token, layout)
    pilot = PreparedLockIdentity.from_mapping(value["locks"]["pilot"], "pilot", locks.pilot_token, layout)
    _need(before.sha256 != after.sha256, "prepare_hashes_equal_refused")
    _need(before.dev == after.dev and before.ino != after.ino, "prepare_exchange_inode_refused")
    _need((before.uid, before.gid, before.mode, before.nlink)
          == (layout.config_uid, layout.config_gid, CONFIG_MODE, 1)
          == (after.uid, after.gid, after.mode, after.nlink), "prepare_config_metadata_refused")
    return Prepare(
        hashlib.sha256(raw).hexdigest(), value["tool_revision"], value["readiness_sha256"],
        value["locks_json_sha256"], before, after, deploy, pilot,
    )


def _parse_terminal(raw: bytes) -> Terminal:
    value = _decode_json(raw, "terminal_size_refused")
    _need(list(value.keys()) == [
        "schema", "operation_id", "tool_revision", "readiness_sha256", "outcome",
        "locks_json_sha256", "prepare_sha256", "config_sha256", "config_dev", "config_ino",
    ],
          "terminal_fields_refused")
    _need(value["schema"] == TERMINAL_SCHEMA, "terminal_schema_refused")
    _need(value["operation_id"] == OPERATION_ID, "terminal_operation_refused")
    _need(isinstance(value["tool_revision"], str)
          and re.fullmatch(r"[0-9a-f]{40}", value["tool_revision"]) is not None,
          "terminal_tool_revision_refused")
    _need(isinstance(value["readiness_sha256"], str)
          and HEX64.fullmatch(value["readiness_sha256"]) is not None,
          "terminal_readiness_digest_refused")
    _need(value["outcome"] in ("finalize", "rollback", "abort"), "terminal_outcome_refused")
    _need(isinstance(value["locks_json_sha256"], str) and HEX64.fullmatch(value["locks_json_sha256"]),
          "terminal_locks_digest_refused")
    if value["outcome"] == "abort":
        _need(value["prepare_sha256"] is None and value["config_sha256"] is None
              and value["config_dev"] is None and value["config_ino"] is None,
              "terminal_abort_fields_refused")
    else:
        _need(isinstance(value["prepare_sha256"], str) and HEX64.fullmatch(value["prepare_sha256"])
              and isinstance(value["config_sha256"], str) and HEX64.fullmatch(value["config_sha256"])
              and type(value["config_dev"]) is int and value["config_dev"] > 0
              and type(value["config_ino"]) is int and value["config_ino"] > 0,
              "terminal_config_fields_refused")
    return Terminal(
        value["outcome"], value["tool_revision"], value["readiness_sha256"],
        value["locks_json_sha256"], value["prepare_sha256"], value["config_sha256"],
        value["config_dev"], value["config_ino"],
    )


class PinnedDirectory:
    """A component-opened directory reproved by name at every boundary."""

    def __init__(self, spec: DirectorySpec):
        _linux_required()
        self.spec = spec
        self.fd = -1
        try:
            current_fd = os.open("/", os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        except OSError as exc:
            raise AtomicRefusal("root_directory_open_refused") from exc
        try:
            for component in spec.path.split("/")[1:]:
                _simple_name(component, "directory_component_refused")
                try:
                    named = os.stat(component, dir_fd=current_fd, follow_symlinks=False)
                    opened_fd = os.open(component, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                                        dir_fd=current_fd)
                except OSError as exc:
                    raise AtomicRefusal("directory_component_open_refused") from exc
                _need(stat.S_ISDIR(named.st_mode), "directory_component_type_refused")
                opened = os.fstat(opened_fd)
                if _directory_identity(named)[:2] != _directory_identity(opened)[:2]:
                    os.close(opened_fd)
                    raise AtomicRefusal("directory_component_changed")
                os.close(current_fd)
                current_fd = opened_fd
            final = os.fstat(current_fd)
            _need(stat.S_ISDIR(final.st_mode) and int(final.st_uid) == spec.uid
                  and int(final.st_gid) == spec.gid and _mode(final) == spec.mode,
                  "directory_metadata_refused")
            self.fd = current_fd
            current_fd = -1
            self.identity = _directory_identity(final)
            self.reprove()
        finally:
            if current_fd >= 0:
                os.close(current_fd)

    def close(self) -> None:
        if self.fd >= 0:
            os.close(self.fd)
            self.fd = -1

    def reprove(self) -> None:
        _need(self.fd >= 0, "directory_closed")
        try:
            opened = os.fstat(self.fd)
            named = os.stat(self.spec.path, follow_symlinks=False)
        except OSError as exc:
            raise AtomicRefusal("directory_reproof_refused") from exc
        _need(stat.S_ISDIR(named.st_mode) and _directory_identity(opened) == self.identity
              and _directory_identity(named) == self.identity, "directory_identity_changed")

    def sync(self) -> None:
        _fsync(self.fd, "directory_sync_failed")
        self.reprove()

    def lstat(self, name: str) -> os.stat_result | None:
        _simple_name(name)
        self.reprove()
        try:
            return os.stat(name, dir_fd=self.fd, follow_symlinks=False)
        except FileNotFoundError:
            self.reprove()
            return None
        except OSError as exc:
            raise AtomicRefusal("named_entry_stat_refused") from exc

    def names(self) -> list[str]:
        self.reprove()
        try:
            names = os.listdir(self.fd)
        except OSError as exc:
            raise AtomicRefusal("directory_inventory_refused") from exc
        for name in names:
            _simple_name(name, "directory_inventory_refused")
        return sorted(names)


def _open_exact_regular(parent: PinnedDirectory, name: str, uid: int, gid: int, mode: int,
                        maximum: int, size: int | None = None,
                        writable: bool = False) -> tuple[int, os.stat_result]:
    named = parent.lstat(name)
    _need(named is not None and stat.S_ISREG(named.st_mode), "file_type_refused")
    _need(int(named.st_uid) == uid and int(named.st_gid) == gid and _mode(named) == mode
          and int(named.st_nlink) == 1 and 0 <= int(named.st_size) <= maximum
          and (size is None or int(named.st_size) == size), "file_metadata_refused")
    flags = (os.O_RDWR if writable else os.O_RDONLY) | os.O_NOFOLLOW | os.O_CLOEXEC
    try:
        fd = os.open(name, flags, dir_fd=parent.fd)
    except OSError as exc:
        raise AtomicRefusal("file_open_refused") from exc
    opened = os.fstat(fd)
    if _stable_stat(opened) != _stable_stat(named):
        os.close(fd)
        raise AtomicRefusal("file_identity_changed")
    return fd, opened


def _read_document(parent: PinnedDirectory, name: str, uid: int, gid: int) -> bytes:
    fd, opened = _open_exact_regular(parent, name, uid, gid, DOCUMENT_MODE, MAX_DOCUMENT_BYTES)
    try:
        raw = _read_all(fd, int(opened.st_size), MAX_DOCUMENT_BYTES, "document_read_refused")
        _need(_stable_stat(opened) == _stable_stat(os.fstat(fd)), "document_changed_while_reading")
        _fsync(fd, "document_sync_failed")
    finally:
        os.close(fd)
    parent.reprove()
    return raw


def _resume_exact_file(parent: PinnedDirectory, name: str, raw: bytes,
                       uid: int, gid: int, mode: int) -> None:
    named = parent.lstat(name)
    if named is None:
        try:
            fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC,
                         mode, dir_fd=parent.fd)
        except OSError as exc:
            raise AtomicRefusal("staged_file_create_refused") from exc
        try:
            os.fchown(fd, uid, gid)
            os.fchmod(fd, mode)
            _write_all(fd, raw, "staged_file_write_refused")
            _fsync(fd, "staged_file_sync_failed")
        except OSError as exc:
            raise AtomicRefusal("staged_file_metadata_refused") from exc
        finally:
            os.close(fd)
        return
    fd, opened = _open_exact_regular(parent, name, uid, gid, mode, len(raw), writable=True)
    try:
        existing = _read_all(fd, int(opened.st_size), len(raw), "staged_file_read_refused")
        _need(raw.startswith(existing), "staged_file_prefix_refused")
        _need(_stable_stat(opened) == _stable_stat(os.fstat(fd)), "staged_file_changed")
        os.lseek(fd, len(existing), os.SEEK_SET)
        _write_all(fd, raw[len(existing):], "staged_file_write_refused")
        _fsync(fd, "staged_file_sync_failed")
        _need(int(os.fstat(fd).st_size) == len(raw), "staged_file_size_refused")
    finally:
        os.close(fd)


def _resume_config_stage_metadata(parent: PinnedDirectory, name: str,
                                  initial_uid: int, initial_gid: int,
                                  final_uid: int, final_gid: int, final_mode: int) -> None:
    """Create/reprove the one non-root artifact stage without pathname metadata changes."""
    named = parent.lstat(name)
    if named is None:
        try:
            fd = os.open(
                name,
                os.O_RDWR | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC,
                DOCUMENT_MODE,
                dir_fd=parent.fd,
            )
        except OSError as exc:
            raise AtomicRefusal("config_stage_create_refused") from exc
        named = os.fstat(fd)
    else:
        try:
            fd = os.open(name, os.O_RDWR | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=parent.fd)
        except OSError as exc:
            raise AtomicRefusal("config_stage_open_refused") from exc
        opened = os.fstat(fd)
        if _stable_stat(named) != _stable_stat(opened):
            os.close(fd)
            raise AtomicRefusal("config_stage_changed")
        named = opened
    try:
        _need(stat.S_ISREG(named.st_mode) and int(named.st_nlink) == 1
              and 0 <= int(named.st_size) <= MAX_CONFIG_BYTES,
              "config_stage_metadata_refused")
        metadata = (int(named.st_uid), int(named.st_gid), _mode(named))
        initial = (initial_uid, initial_gid, DOCUMENT_MODE)
        owned = (final_uid, final_gid, DOCUMENT_MODE)
        final = (final_uid, final_gid, final_mode)
        _need(metadata == final or (int(named.st_size) == 0 and metadata in (initial, owned)),
              "config_stage_metadata_refused")
        if metadata in (initial, owned) and metadata != final:
            try:
                os.fchown(fd, final_uid, final_gid)
            except OSError as exc:
                raise AtomicRefusal("config_stage_metadata_refused") from exc
            named = os.fstat(fd)
            _need((int(named.st_uid), int(named.st_gid), _mode(named), int(named.st_size))
                  == (final_uid, final_gid, DOCUMENT_MODE, 0),
                  "config_stage_metadata_refused")
            _fsync(fd, "config_stage_sync_failed")
            metadata = owned
        if metadata == owned and DOCUMENT_MODE != final_mode:
            try:
                os.fchmod(fd, final_mode)
            except OSError as exc:
                raise AtomicRefusal("config_stage_metadata_refused") from exc
            named = os.fstat(fd)
            _need((int(named.st_uid), int(named.st_gid), _mode(named), int(named.st_size))
                  == (final_uid, final_gid, final_mode, 0),
                  "config_stage_metadata_refused")
        _fsync(fd, "config_stage_sync_failed")
        final_stat = os.fstat(fd)
        _need(stat.S_ISREG(final_stat.st_mode) and int(final_stat.st_uid) == final_uid
              and int(final_stat.st_gid) == final_gid and _mode(final_stat) == final_mode
              and int(final_stat.st_nlink) == 1
              and 0 <= int(final_stat.st_size) <= MAX_CONFIG_BYTES,
              "config_stage_metadata_refused")
        named_final = parent.lstat(name)
        _need(named_final is not None and _stable_stat(named_final) == _stable_stat(final_stat),
              "config_stage_changed")
    finally:
        os.close(fd)
    parent.sync()


def _publish_document(parent: PinnedDirectory, stage_name: str, final_name: str, raw: bytes,
                      uid: int, gid: int) -> str:
    _need(0 < len(raw) <= MAX_DOCUMENT_BYTES, "document_size_refused")
    if parent.lstat(final_name) is not None:
        _need(parent.lstat(stage_name) is None, "document_namespace_ambiguous")
        _need(_read_document(parent, final_name, uid, gid) == raw, "document_conflict")
        parent.sync()
        return "already_published"
    _resume_exact_file(parent, stage_name, raw, uid, gid, DOCUMENT_MODE)
    _need(_read_document(parent, stage_name, uid, gid) == raw, "staged_document_mismatch")
    parent.sync()
    try:
        _renameat2(parent.fd, stage_name, parent.fd, final_name, RENAME_NOREPLACE)
    except AtomicRefusal:
        if parent.lstat(stage_name) is None and parent.lstat(final_name) is not None:
            _need(_read_document(parent, final_name, uid, gid) == raw, "document_conflict")
            parent.sync()
            return "already_published"
        raise
    parent.sync()
    _need(parent.lstat(stage_name) is None, "document_stage_survived")
    _need(_read_document(parent, final_name, uid, gid) == raw, "published_document_mismatch")
    return "published"


class AtomicOps:
    def __init__(self, layout: Layout):
        self.layout = layout
        self.operation: PinnedDirectory | None = None
        self.config: PinnedDirectory | None = None
        self.deploy_parent: PinnedDirectory | None = None
        self.pilot_parent: PinnedDirectory | None = None
        self.locks: LockPlan | None = None
        self.locks_raw: bytes | None = None
        self.prepare: Prepare | None = None
        self.locks_stage_torn = False

    def __enter__(self) -> "AtomicOps":
        _linux_required()
        try:
            self.operation = PinnedDirectory(self.layout.operation_root)
            controller_fd, opened = _open_exact_regular(
                self.operation, self.layout.controller_name, self.layout.controller_uid,
                self.layout.controller_gid, CONTROLLER_MODE, 0, size=0)
            try:
                _fsync(controller_fd, "controller_sync_failed")
                _need(_stable_stat(opened) == _stable_stat(os.fstat(controller_fd)),
                      "controller_identity_changed")
            finally:
                os.close(controller_fd)
            self.operation.sync()
            self.deploy_parent = PinnedDirectory(self.layout.deploy_lock.parent)
            self.pilot_parent = PinnedDirectory(self.layout.pilot_lock.parent)
            if self.operation.lstat(self.layout.locks_name) is not None:
                _need(self.operation.lstat(self.layout.locks_stage_name) is None,
                      "locks_namespace_ambiguous")
                self.locks_raw = _read_document(
                    self.operation, self.layout.locks_name,
                    self.layout.document_uid, self.layout.document_gid)
                self.locks = _parse_lock_plan(self.locks_raw, self.layout)
            elif self.operation.lstat(self.layout.locks_stage_name) is not None:
                self.locks_raw = _read_document(
                    self.operation, self.layout.locks_stage_name,
                    self.layout.document_uid, self.layout.document_gid)
                try:
                    self.locks = _parse_lock_plan(self.locks_raw, self.layout)
                except AtomicRefusal:
                    _need(_is_torn_lock_plan_prefix(self.locks_raw, self.layout),
                          "locks_stage_malformed")
                    self.locks_stage_torn = True
            return self
        except BaseException:
            self.close()
            raise

    def __exit__(self, _type: Any, _value: Any, _traceback: Any) -> None:
        self.close()

    def close(self) -> None:
        for item in (self.config, self.deploy_parent, self.pilot_parent, self.operation):
            if item is not None:
                item.close()
        self.config = self.deploy_parent = self.pilot_parent = self.operation = None

    def _operation(self) -> PinnedDirectory:
        _need(self.operation is not None, "atomic_ops_not_open")
        return self.operation

    def _plan(self) -> LockPlan:
        _need(self.locks is not None, "locks_not_initialized")
        return self.locks

    def _lock_spec_parent(self, role: str) -> tuple[LockSpec, PinnedDirectory]:
        _need(role in ("deploy", "pilot"), "lock_role_refused")
        if role == "deploy":
            _need(self.deploy_parent is not None, "atomic_ops_not_open")
            return self.layout.deploy_lock, self.deploy_parent
        _need(self.pilot_parent is not None, "atomic_ops_not_open")
        return self.layout.pilot_lock, self.pilot_parent

    def _expected_token(self, role: str) -> str:
        return self._plan().token(role)

    def _verify_lock(self, role: str, name: str) -> LockIdentity:
        _, parent = self._lock_spec_parent(role)
        expected_token = self._expected_token(role)
        named = parent.lstat(name)
        _need(named is not None and stat.S_ISDIR(named.st_mode), "lock_directory_type_refused")
        _need(int(named.st_uid) == self.layout.lock_uid and int(named.st_gid) == self.layout.lock_gid
              and _mode(named) == LOCK_DIR_MODE, "lock_directory_metadata_refused")
        try:
            lock_fd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                              dir_fd=parent.fd)
        except OSError as exc:
            raise AtomicRefusal("lock_directory_open_refused") from exc
        try:
            opened = os.fstat(lock_fd)
            _need(_directory_identity(named) == _directory_identity(opened), "lock_directory_changed")
            try:
                entries = os.listdir(lock_fd)
            except OSError as exc:
                raise AtomicRefusal("lock_inventory_refused") from exc
            _need(entries == ["owner"], "lock_inventory_refused")
            try:
                owner_named = os.stat("owner", dir_fd=lock_fd, follow_symlinks=False)
            except OSError as exc:
                raise AtomicRefusal("lock_owner_unavailable") from exc
            raw_expected = (expected_token + "\n").encode("ascii")
            _need(stat.S_ISREG(owner_named.st_mode) and int(owner_named.st_uid) == self.layout.lock_uid
                  and int(owner_named.st_gid) == self.layout.lock_gid and _mode(owner_named) == LOCK_OWNER_MODE
                  and int(owner_named.st_nlink) == 1 and int(owner_named.st_size) == len(raw_expected),
                  "lock_owner_metadata_refused")
            try:
                owner_fd = os.open("owner", os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=lock_fd)
            except OSError as exc:
                raise AtomicRefusal("lock_owner_open_refused") from exc
            try:
                owner_opened = os.fstat(owner_fd)
                _need(_stable_stat(owner_named) == _stable_stat(owner_opened), "lock_owner_changed")
                raw = _read_all(owner_fd, len(raw_expected), len(raw_expected), "lock_owner_read_refused")
                _need(raw == raw_expected, "lock_owner_token_refused")
                _need(_stable_stat(owner_opened) == _stable_stat(os.fstat(owner_fd)), "lock_owner_changed")
                _fsync(owner_fd, "lock_owner_sync_failed")
            finally:
                os.close(owner_fd)
            _fsync(lock_fd, "lock_directory_sync_failed")
            parent.reprove()
            return LockIdentity(expected_token, int(opened.st_dev), int(opened.st_ino),
                                int(owner_opened.st_dev), int(owner_opened.st_ino),
                                self.layout.lock_uid, self.layout.lock_gid)
        finally:
            os.close(lock_fd)

    def _optional_owned_lock(self, role: str, name: str) -> LockIdentity | None:
        _, parent = self._lock_spec_parent(role)
        if parent.lstat(name) is None:
            return None
        return self._verify_lock(role, name)

    def _classify_canonical_lock(self, role: str) -> str:
        spec, parent = self._lock_spec_parent(role)
        named = parent.lstat(spec.canonical_name)
        if named is None:
            return "absent"
        if not stat.S_ISDIR(named.st_mode):
            return "malformed"
        strict = _mode(named) == 0o700
        legacy_deploy = role == "deploy" and _mode(named) == 0o755
        if not strict and not legacy_deploy:
            return "malformed"
        directory_owner = (int(named.st_uid), int(named.st_gid))
        allowed_strict = {(self.layout.lock_uid, self.layout.lock_gid),
                          (parent.spec.uid, parent.spec.gid)}
        if strict and directory_owner not in allowed_strict:
            return "malformed"
        if legacy_deploy and directory_owner != (parent.spec.uid, parent.spec.gid):
            return "malformed"
        try:
            lock_fd = os.open(spec.canonical_name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                              dir_fd=parent.fd)
        except OSError:
            return "malformed"
        try:
            opened = os.fstat(lock_fd)
            if _directory_identity(named) != _directory_identity(opened):
                return "malformed"
            try:
                if os.listdir(lock_fd) != ["owner"]:
                    return "malformed"
                owner_named = os.stat("owner", dir_fd=lock_fd, follow_symlinks=False)
            except OSError:
                return "malformed"
            owner_mode = 0o600 if strict else 0o644
            if (not stat.S_ISREG(owner_named.st_mode)
                    or (int(owner_named.st_uid), int(owner_named.st_gid)) != directory_owner
                    or _mode(owner_named) != owner_mode or int(owner_named.st_nlink) != 1
                    or not 32 <= int(owner_named.st_size) <= 160):
                return "malformed"
            try:
                owner_fd = os.open("owner", os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=lock_fd)
            except OSError:
                return "malformed"
            try:
                owner_opened = os.fstat(owner_fd)
                if _stable_stat(owner_named) != _stable_stat(owner_opened):
                    return "malformed"
                raw = _read_all(owner_fd, int(owner_opened.st_size), 160, "lock_status_read_refused")
                if _stable_stat(owner_opened) != _stable_stat(os.fstat(owner_fd)):
                    return "malformed"
                _fsync(owner_fd, "lock_owner_sync_failed")
            except AtomicRefusal:
                return "malformed"
            finally:
                os.close(owner_fd)
            try:
                token_text = raw.decode("ascii", "strict")
            except UnicodeDecodeError:
                return "malformed"
            token = token_text[:-1] if token_text.endswith("\n") else ""
            role_pattern = DEPLOY_TOKEN if role == "deploy" else PILOT_TOKEN
            repair_token = role_pattern.fullmatch(token) is not None
            legacy_token = LEGACY_LOCK_TOKEN.fullmatch(token) is not None
            if not repair_token and not legacy_token:
                return "malformed"
            if legacy_deploy and not legacy_token:
                return "malformed"
            if repair_token and directory_owner != (self.layout.lock_uid, self.layout.lock_gid):
                return "malformed"
            _fsync(lock_fd, "lock_directory_sync_failed")
            parent.reprove()
            if (strict and self.locks is not None and token == self.locks.token(role)
                    and directory_owner == (self.layout.lock_uid, self.layout.lock_gid)):
                return "owned"
            return "foreign"
        except AtomicRefusal:
            return "malformed"
        finally:
            os.close(lock_fd)

    def status(self) -> dict[str, str]:
        return {"deploy_lock": self._classify_canonical_lock("deploy"),
                "pilot_lock": self._classify_canonical_lock("pilot")}

    def _lock_plan_bytes(self) -> bytes:
        return _encode_json({
            "schema": LOCKS_SCHEMA,
            "operation_id": OPERATION_ID,
            "tool_revision": self.layout.tool_revision,
            "readiness_sha256": self.layout.readiness_sha256,
            "uid": self.layout.lock_uid,
            "gid": self.layout.lock_gid,
            "deploy_token": "mp-feed-config-20260830-deploy-" + secrets.token_hex(32),
            "pilot_token": "mp-feed-config-20260830-pilot-" + secrets.token_hex(32),
        })

    def _discard_torn_lock_plan_before_effects(self) -> None:
        _need(self.locks_stage_torn and self.locks is None and self.locks_raw is not None,
              "locks_stage_not_discardable")
        operation = self._operation()
        _need(operation.names() == [self.layout.controller_name, self.layout.locks_stage_name],
              "locks_stage_not_discardable")
        _need(self.status() == {"deploy_lock": "absent", "pilot_lock": "absent"},
              "locks_stage_not_discardable")
        for role in ("deploy", "pilot"):
            spec, parent = self._lock_spec_parent(role)
            _need(all(parent.lstat(name) is None for name in (
                spec.stage_name, spec.canonical_name, spec.tombstone_name,
            )), "locks_stage_not_discardable")
        _need(_is_torn_lock_plan_prefix(self.locks_raw, self.layout),
              "locks_stage_not_discardable")
        fd, opened = _open_exact_regular(
            operation, self.layout.locks_stage_name, self.layout.document_uid,
            self.layout.document_gid, DOCUMENT_MODE, MAX_DOCUMENT_BYTES)
        try:
            current = _read_all(fd, int(opened.st_size), MAX_DOCUMENT_BYTES,
                                "locks_stage_read_refused")
            _need(current == self.locks_raw
                  and _stable_stat(opened) == _stable_stat(os.fstat(fd)),
                  "locks_stage_changed")
        finally:
            os.close(fd)
        try:
            os.unlink(self.layout.locks_stage_name, dir_fd=operation.fd)
        except OSError as exc:
            raise AtomicRefusal("locks_stage_discard_failed") from exc
        operation.sync()
        _need(operation.lstat(self.layout.locks_stage_name) is None,
              "locks_stage_discard_failed")
        self.locks_raw = None
        self.locks_stage_torn = False

    def _populate_stage(self, role: str) -> None:
        spec, parent = self._lock_spec_parent(role)
        token = self._expected_token(role)
        stage = parent.lstat(spec.stage_name)
        canonical = self._optional_owned_lock(role, spec.canonical_name)
        tombstone = self._optional_owned_lock(role, spec.tombstone_name)
        if canonical is not None or tombstone is not None:
            _need(stage is None and not (canonical is not None and tombstone is not None),
                  "lock_namespace_ambiguous")
            parent.sync()
            return
        if stage is None:
            try:
                os.mkdir(spec.stage_name, LOCK_DIR_MODE, dir_fd=parent.fd)
            except OSError as exc:
                raise AtomicRefusal("lock_stage_create_refused") from exc
            try:
                stage_fd = os.open(spec.stage_name,
                                   os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                                   dir_fd=parent.fd)
                try:
                    os.fchown(stage_fd, self.layout.lock_uid, self.layout.lock_gid)
                    os.fchmod(stage_fd, LOCK_DIR_MODE)
                    _fsync(stage_fd, "lock_directory_sync_failed")
                finally:
                    os.close(stage_fd)
            except OSError as exc:
                raise AtomicRefusal("lock_stage_metadata_refused") from exc
            parent.sync()
        named = parent.lstat(spec.stage_name)
        _need(named is not None and stat.S_ISDIR(named.st_mode)
              and int(named.st_uid) == self.layout.lock_uid and int(named.st_gid) == self.layout.lock_gid
              and _mode(named) == LOCK_DIR_MODE, "lock_stage_metadata_refused")
        try:
            stage_fd = os.open(spec.stage_name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
                               dir_fd=parent.fd)
        except OSError as exc:
            raise AtomicRefusal("lock_stage_open_refused") from exc
        try:
            opened = os.fstat(stage_fd)
            _need(_directory_identity(named) == _directory_identity(opened), "lock_stage_changed")
            entries = os.listdir(stage_fd)
            _need(entries in ([], ["owner"]), "lock_inventory_refused")
            stage_directory = PinnedDirectory.__new__(PinnedDirectory)
            stage_directory.spec = DirectorySpec(parent.spec.path + "/" + spec.stage_name,
                                                   self.layout.lock_uid, self.layout.lock_gid, LOCK_DIR_MODE)
            stage_directory.fd = os.dup(stage_fd)
            stage_directory.identity = _directory_identity(opened)
            try:
                _resume_exact_file(stage_directory, "owner", (token + "\n").encode("ascii"),
                                   self.layout.lock_uid, self.layout.lock_gid, LOCK_OWNER_MODE)
                stage_directory.sync()
            finally:
                stage_directory.close()
        finally:
            os.close(stage_fd)
        parent.sync()
        self._verify_lock(role, spec.stage_name)

    def init_locks(self) -> str:
        operation = self._operation()
        self._need_no_config_artifacts()
        if self.locks_stage_torn:
            self._discard_torn_lock_plan_before_effects()
        if operation.lstat(self.layout.locks_name) is None:
            _need(self.status() == {"deploy_lock": "absent", "pilot_lock": "absent"},
                  "foreign_lock_present")
            raw = self.locks_raw if self.locks_raw is not None else self._lock_plan_bytes()
            _publish_document(operation, self.layout.locks_stage_name, self.layout.locks_name, raw,
                              self.layout.document_uid, self.layout.document_gid)
            self.locks = _parse_lock_plan(raw, self.layout)
            self.locks_raw = raw
        else:
            self._plan()
        self._populate_stage("deploy")
        self._populate_stage("pilot")
        return "initialized"

    def init_swap_stage(self) -> str:
        self._plan()
        self._active_owned_lock("deploy")
        self._active_owned_lock("pilot")
        operation = self._operation()
        _need(operation.lstat(self.layout.preimage_name) is not None, "preimage_missing")
        _need(operation.lstat(self.layout.swap_name) is None, "swap_already_published")
        for name in (
            self.layout.prepare_name, self.layout.prepare_stage_name,
            self.layout.pending_name, self.layout.pending_stage_name,
            self.layout.terminal_name, self.layout.terminal_stage_name,
        ):
            _need(operation.lstat(name) is None, "config_attempt_artifact_present")
        _resume_config_stage_metadata(
            operation,
            self.layout.swap_stage_name,
            self.layout.document_uid,
            self.layout.document_gid,
            self.layout.config_uid,
            self.layout.config_gid,
            CONFIG_MODE,
        )
        return "initialized"

    def _need_no_config_artifacts(self) -> None:
        operation = self._operation()
        for name in (
            self.layout.prepare_name,
            self.layout.prepare_stage_name,
            self.layout.preimage_name,
            self.layout.preimage_stage_name,
            self.layout.swap_name,
            self.layout.swap_stage_name,
            self.layout.pending_name,
            self.layout.pending_stage_name,
            self.layout.terminal_name,
            self.layout.terminal_stage_name,
        ):
            _need(operation.lstat(name) is None, "config_attempt_artifact_present")

    def _active_owned_lock(self, role: str,
                           prepared: PreparedLockIdentity | None = None) -> LockIdentity:
        spec, parent = self._lock_spec_parent(role)
        identity = self._optional_owned_lock(role, spec.canonical_name)
        _need(identity is not None and parent.lstat(spec.stage_name) is None
              and parent.lstat(spec.tombstone_name) is None, f"{role}_lock_not_owned")
        if prepared is not None:
            _need(identity.matches(prepared), f"{role}_lock_prepare_mismatch")
        return identity

    def acquire_lock(self, role: str) -> str:
        self._plan()
        self._need_no_config_artifacts()
        if role == "pilot":
            self._active_owned_lock("deploy")
        self._populate_stage(role)
        spec, parent = self._lock_spec_parent(role)
        stage = self._optional_owned_lock(role, spec.stage_name)
        canonical = self._optional_owned_lock(role, spec.canonical_name)
        tombstone = self._optional_owned_lock(role, spec.tombstone_name)
        if tombstone is not None:
            _need(stage is None and canonical is None, "lock_namespace_ambiguous")
            raise AtomicRefusal("lock_already_closed")
        if canonical is not None:
            _need(stage is None, "lock_namespace_ambiguous")
            parent.sync()
            return "already_acquired"
        _need(stage is not None, "lock_stage_missing")
        parent.sync()
        try:
            _renameat2(parent.fd, spec.stage_name, parent.fd, spec.canonical_name, RENAME_NOREPLACE)
        except AtomicRefusal:
            if (self._optional_owned_lock(role, spec.stage_name) is None
                    and self._optional_owned_lock(role, spec.canonical_name) is not None
                    and self._optional_owned_lock(role, spec.tombstone_name) is None):
                return "already_acquired"
            raise
        parent.sync()
        final = self._verify_lock(role, spec.canonical_name)
        _need(final == stage, "lock_publication_identity_changed")
        _need(parent.lstat(spec.stage_name) is None, "lock_stage_survived_publication")
        return "acquired"

    def _read_observed(self, parent: PinnedDirectory, name: str, uid: int, gid: int,
                       mode: int, maximum: int) -> tuple[ObservedFile, bytes]:
        fd, opened = _open_exact_regular(parent, name, uid, gid, mode, maximum)
        try:
            raw = _read_all(fd, int(opened.st_size), maximum, "artifact_read_refused")
            after = os.fstat(fd)
            _need(_stable_stat(opened) == _stable_stat(after), "artifact_changed")
            _fsync(fd, "artifact_sync_failed")
        finally:
            os.close(fd)
        parent.reprove()
        return (ObservedFile(
            hashlib.sha256(raw).hexdigest(), int(after.st_dev), int(after.st_ino),
            int(after.st_uid), int(after.st_gid), _mode(after), int(after.st_nlink),
            int(after.st_size),
        ), raw)

    def _publish_existing_stage(self, stage_name: str, final_name: str, uid: int,
                                gid: int, mode: int, maximum: int) -> ObservedFile:
        operation = self._operation()
        if operation.lstat(final_name) is not None:
            _need(operation.lstat(stage_name) is None, "artifact_namespace_ambiguous")
            return self._read_observed(operation, final_name, uid, gid, mode, maximum)[0]
        staged, _ = self._read_observed(operation, stage_name, uid, gid, mode, maximum)
        operation.sync()
        try:
            _renameat2(operation.fd, stage_name, operation.fd, final_name, RENAME_NOREPLACE)
        except AtomicRefusal:
            if operation.lstat(stage_name) is None and operation.lstat(final_name) is not None:
                published = self._read_observed(operation, final_name, uid, gid, mode, maximum)[0]
                _need(published == staged, "artifact_publication_identity_changed")
                return published
            raise
        operation.sync()
        _need(operation.lstat(stage_name) is None, "artifact_stage_survived")
        published = self._read_observed(operation, final_name, uid, gid, mode, maximum)[0]
        _need(published == staged, "artifact_publication_identity_changed")
        return published

    def _validate_pending_document(self, raw: bytes) -> None:
        value = _decode_json(raw, "pending_size_refused")
        keys = [
            "schema", "operation_id", "tool_revision", "readiness_sha256",
            "revision", "prepare_sha256", "before_sha256",
            "after_sha256", "auth_source", "revocation_source", "pilot_source",
            "id_config", "patch_kind", "machine_checks", "feed_shape",
            "human_browser_acceptance",
        ]
        _need(list(value.keys()) == keys, "pending_fields_refused")
        _need(value["schema"] == PENDING_SCHEMA and value["operation_id"] == OPERATION_ID,
              "pending_contract_refused")
        prepare = self._load_prepare()
        _need(value["tool_revision"] == prepare.tool_revision
              and value["readiness_sha256"] == prepare.readiness_sha256,
              "pending_readiness_binding_refused")
        _need(value["machine_checks"] == "passed"
              and value["human_browser_acceptance"] == "pending",
              "pending_contract_refused")
        for key in ("prepare_sha256", "before_sha256", "after_sha256"):
            _need(isinstance(value[key], str) and HEX64.fullmatch(value[key]) is not None,
                  "pending_digest_refused")

    def publish_artifact(self, kind: str) -> str:
        _need(kind in ("preimage", "swap", "prepare", "pending"),
              "artifact_kind_refused")
        self._plan()
        self._active_owned_lock("deploy")
        self._active_owned_lock("pilot")
        operation = self._operation()
        config = self._config_parent()

        if kind == "preimage":
            staged, _ = self._read_observed(
                operation, self.layout.preimage_stage_name, self.layout.document_uid,
                self.layout.document_gid, DOCUMENT_MODE, MAX_CONFIG_BYTES)
            live, _ = self._read_observed(
                config, self.layout.config_name, self.layout.config_uid,
                self.layout.config_gid, CONFIG_MODE, MAX_CONFIG_BYTES)
            _need(staged.sha256 == live.sha256 and staged.size == live.size,
                  "preimage_live_mismatch")
            self._publish_existing_stage(
                self.layout.preimage_stage_name, self.layout.preimage_name,
                self.layout.document_uid, self.layout.document_gid, DOCUMENT_MODE,
                MAX_CONFIG_BYTES)
            return "published"

        _need(operation.lstat(self.layout.preimage_name) is not None,
              "preimage_missing")
        if kind == "swap":
            self._publish_existing_stage(
                self.layout.swap_stage_name, self.layout.swap_name,
                self.layout.config_uid, self.layout.config_gid, CONFIG_MODE,
                MAX_CONFIG_BYTES)
            return "published"

        _need(operation.lstat(self.layout.swap_name) is not None, "swap_missing")
        if kind == "prepare":
            _, raw = self._read_observed(
                operation, self.layout.prepare_stage_name, self.layout.document_uid,
                self.layout.document_gid, DOCUMENT_MODE, MAX_DOCUMENT_BYTES)
            prepare = _parse_prepare(raw, self.layout, self._plan())
            self._require_prepared_locks(prepare)
            live, _ = self._read_observed(
                config, self.layout.config_name, self.layout.config_uid,
                self.layout.config_gid, CONFIG_MODE, MAX_CONFIG_BYTES)
            preimage, _ = self._read_observed(
                operation, self.layout.preimage_name, self.layout.document_uid,
                self.layout.document_gid, DOCUMENT_MODE, MAX_CONFIG_BYTES)
            swap, _ = self._read_observed(
                operation, self.layout.swap_name, self.layout.config_uid,
                self.layout.config_gid, CONFIG_MODE, MAX_CONFIG_BYTES)
            _need(live.matches(prepare.before), "prepare_before_mismatch")
            _need(preimage.sha256 == prepare.before.sha256
                  and preimage.size == prepare.before.size, "prepare_preimage_mismatch")
            _need(swap.matches(prepare.after), "prepare_after_mismatch")
            self._publish_existing_stage(
                self.layout.prepare_stage_name, self.layout.prepare_name,
                self.layout.document_uid, self.layout.document_gid, DOCUMENT_MODE,
                MAX_DOCUMENT_BYTES)
            self.prepare = prepare
            return "published"

        _need(operation.lstat(self.layout.prepare_name) is not None, "prepare_missing")
        _, raw = self._read_observed(
            operation, self.layout.pending_stage_name, self.layout.document_uid,
            self.layout.document_gid, DOCUMENT_MODE, MAX_DOCUMENT_BYTES)
        self._validate_pending_document(raw)
        prepare = self._load_prepare()
        self._require_prepared_locks(prepare)
        _need(self.classify_config(prepare) == "after", "pending_config_state_refused")
        self._publish_existing_stage(
            self.layout.pending_stage_name, self.layout.pending_name,
            self.layout.document_uid, self.layout.document_gid, DOCUMENT_MODE,
            MAX_DOCUMENT_BYTES)
        return "published"

    def _load_prepare(self) -> Prepare:
        if self.prepare is None:
            locks = self._plan()
            operation = self._operation()
            _need(operation.lstat(self.layout.prepare_name) is not None, "prepare_missing")
            self.prepare = _parse_prepare(
                _read_document(operation, self.layout.prepare_name,
                               self.layout.document_uid, self.layout.document_gid),
                self.layout, locks)
        return self.prepare

    def _config_parent(self) -> PinnedDirectory:
        if self.config is None:
            self.config = PinnedDirectory(self.layout.config_parent)
        return self.config

    def _observe_file(self, parent: PinnedDirectory, name: str) -> ObservedFile:
        named = parent.lstat(name)
        _need(named is not None and stat.S_ISREG(named.st_mode), "config_file_type_refused")
        _need(int(named.st_nlink) == 1, "config_hardlink_refused")
        _need(0 <= int(named.st_size) <= MAX_CONFIG_BYTES, "config_size_refused")
        try:
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=parent.fd)
        except OSError as exc:
            raise AtomicRefusal("config_open_refused") from exc
        try:
            opened = os.fstat(fd)
            _need(_stable_stat(named) == _stable_stat(opened), "config_identity_changed")
            raw = _read_all(fd, int(opened.st_size), MAX_CONFIG_BYTES, "config_read_refused")
            after = os.fstat(fd)
            _need(_stable_stat(opened) == _stable_stat(after), "config_changed_while_reading")
            _fsync(fd, "config_file_sync_failed")
            return ObservedFile(hashlib.sha256(raw).hexdigest(), int(after.st_dev), int(after.st_ino),
                                int(after.st_uid), int(after.st_gid), _mode(after),
                                int(after.st_nlink), int(after.st_size))
        finally:
            os.close(fd)

    def classify_config(self, prepare: Prepare | None = None) -> str:
        value = prepare if prepare is not None else self._load_prepare()
        operation = self._operation()
        config = self._config_parent()
        live = self._observe_file(config, self.layout.config_name)
        swap = self._observe_file(operation, self.layout.swap_name)
        operation.reprove()
        config.reprove()
        if live.matches(value.before) and swap.matches(value.after):
            return "before"
        if live.matches(value.after) and swap.matches(value.before):
            return "after"
        return "foreign"

    def _require_prepared_locks(self, prepare: Prepare) -> None:
        self._active_owned_lock("deploy", prepare.deploy)
        self._active_owned_lock("pilot", prepare.pilot)

    def _exchange(self, required: str, result_state: str) -> str:
        prepare = self._load_prepare()
        self._require_prepared_locks(prepare)
        current = self.classify_config(prepare)
        if current == result_state:
            self._config_parent().sync()
            self._operation().sync()
            self._require_prepared_locks(prepare)
            return "already_" + result_state
        _need(current == required, "config_state_foreign")
        operation = self._operation()
        config = self._config_parent()
        operation.sync()
        config.sync()
        try:
            _renameat2(config.fd, self.layout.config_name, operation.fd,
                       self.layout.swap_name, RENAME_EXCHANGE)
        except AtomicRefusal:
            if self.classify_config(prepare) == result_state:
                return "already_" + result_state
            raise
        config.sync()
        operation.sync()
        self._require_prepared_locks(prepare)
        _need(self.classify_config(prepare) == result_state, "config_exchange_verification_failed")
        return result_state

    def install_config(self) -> str:
        return self._exchange("before", "after")

    def restore_config(self) -> str:
        return self._exchange("after", "before")

    def _abort_inventory_ok(self, terminal_present: bool, terminal_stage: bool = False) -> bool:
        allowed = {self.layout.controller_name, self.layout.locks_name}
        if terminal_present:
            allowed.add(self.layout.terminal_name)
        if terminal_stage:
            allowed.add(self.layout.terminal_stage_name)
        return set(self._operation().names()) == allowed

    def _require_abort_lock_sources(self) -> None:
        for role in ("deploy", "pilot"):
            spec, _ = self._lock_spec_parent(role)
            stage = self._optional_owned_lock(role, spec.stage_name)
            canonical = self._optional_owned_lock(role, spec.canonical_name)
            tombstone = self._optional_owned_lock(role, spec.tombstone_name)
            _need(tombstone is None and ((stage is None) != (canonical is None)),
                  "abort_lock_source_refused")

    def _terminal_bytes(self, outcome: str) -> bytes:
        locks = self._plan()
        if outcome == "abort":
            _need(
                self._abort_inventory_ok(False)
                or self._abort_inventory_ok(False, terminal_stage=True),
                "abort_artifacts_present",
            )
            self._require_abort_lock_sources()
            return _encode_json({
                "schema": TERMINAL_SCHEMA, "operation_id": OPERATION_ID,
                "tool_revision": locks.tool_revision,
                "readiness_sha256": locks.readiness_sha256,
                "outcome": "abort",
                "locks_json_sha256": locks.document_sha256, "prepare_sha256": None,
                "config_sha256": None, "config_dev": None, "config_ino": None,
            })
        prepare = self._load_prepare()
        self._require_prepared_locks(prepare)
        expected_state = "after" if outcome == "finalize" else "before"
        _need(self.classify_config(prepare) == expected_state, "terminal_config_state_refused")
        expected = prepare.after if outcome == "finalize" else prepare.before
        return _encode_json({
            "schema": TERMINAL_SCHEMA, "operation_id": OPERATION_ID,
            "tool_revision": locks.tool_revision,
            "readiness_sha256": locks.readiness_sha256,
            "outcome": outcome,
            "locks_json_sha256": locks.document_sha256, "prepare_sha256": prepare.document_sha256,
            "config_sha256": expected.sha256, "config_dev": expected.dev, "config_ino": expected.ino,
        })

    def _load_terminal(self) -> Terminal:
        operation = self._operation()
        _need(operation.lstat(self.layout.terminal_name) is not None, "terminal_missing")
        _need(operation.lstat(self.layout.terminal_stage_name) is None,
              "terminal_namespace_ambiguous")
        return _parse_terminal(_read_document(operation, self.layout.terminal_name,
                                              self.layout.document_uid, self.layout.document_gid))

    def _validate_terminal(self, expected_outcome: str | None = None) -> Terminal:
        terminal = self._load_terminal()
        locks = self._plan()
        _need(terminal.tool_revision == locks.tool_revision
              and terminal.readiness_sha256 == locks.readiness_sha256,
              "terminal_readiness_binding_refused")
        _need(terminal.locks_json_sha256 == locks.document_sha256, "terminal_locks_mismatch")
        if expected_outcome is not None:
            _need(terminal.outcome == expected_outcome, "terminal_outcome_conflict")
        if terminal.outcome == "abort":
            _need(self._abort_inventory_ok(True), "abort_artifacts_present")
            return terminal
        prepare = self._load_prepare()
        _need(terminal.prepare_sha256 == prepare.document_sha256, "terminal_prepare_mismatch")
        expected = prepare.after if terminal.outcome == "finalize" else prepare.before
        expected_state = "after" if terminal.outcome == "finalize" else "before"
        _need(terminal.config_sha256 == expected.sha256 and terminal.config_dev == expected.dev
              and terminal.config_ino == expected.ino, "terminal_config_identity_mismatch")
        _need(self.classify_config(prepare) == expected_state, "terminal_config_state_refused")
        return terminal

    def seal(self, outcome: str) -> str:
        _need(outcome in ("finalize", "rollback", "abort"), "terminal_outcome_refused")
        operation = self._operation()
        if operation.lstat(self.layout.terminal_name) is not None:
            self._validate_terminal(outcome)
            _need(operation.lstat(self.layout.terminal_stage_name) is None,
                  "terminal_namespace_ambiguous")
            return "already_sealed"
        raw = self._terminal_bytes(outcome)
        _publish_document(operation, self.layout.terminal_stage_name, self.layout.terminal_name, raw,
                          self.layout.document_uid, self.layout.document_gid)
        self._validate_terminal(outcome)
        return "sealed"

    def _terminal_expected_lock(self, role: str, terminal: Terminal) -> PreparedLockIdentity | None:
        if terminal.outcome == "abort":
            return None
        prepare = self._load_prepare()
        return prepare.deploy if role == "deploy" else prepare.pilot

    def close_lock(self, role: str) -> str:
        terminal = self._validate_terminal()
        spec, parent = self._lock_spec_parent(role)
        expected_prepared = self._terminal_expected_lock(role, terminal)
        stage = self._optional_owned_lock(role, spec.stage_name)
        canonical = self._optional_owned_lock(role, spec.canonical_name)
        tombstone = self._optional_owned_lock(role, spec.tombstone_name)
        if role == "deploy":
            pilot_spec, pilot_parent = self._lock_spec_parent("pilot")
            pilot_tomb = self._optional_owned_lock("pilot", pilot_spec.tombstone_name)
            _need(pilot_tomb is not None and pilot_parent.lstat(pilot_spec.stage_name) is None
                  and pilot_parent.lstat(pilot_spec.canonical_name) is None, "pilot_lock_not_closed")
            if expected_prepared is not None:
                _need(pilot_tomb.matches(self._load_prepare().pilot),
                      "pilot_lock_prepare_mismatch")
        if tombstone is not None:
            _need(stage is None and canonical is None, "lock_namespace_ambiguous")
            if expected_prepared is not None:
                _need(tombstone.matches(expected_prepared), f"{role}_lock_prepare_mismatch")
            parent.sync()
            return "already_closed"
        if terminal.outcome == "abort":
            _need((stage is None) != (canonical is None), "abort_lock_source_refused")
            source_name = spec.stage_name if stage is not None else spec.canonical_name
            source = stage if stage is not None else canonical
        else:
            _need(stage is None and canonical is not None, "canonical_lock_required")
            source_name = spec.canonical_name
            source = canonical
            _need(source.matches(expected_prepared), f"{role}_lock_prepare_mismatch")
        if role == "pilot":
            deploy_spec, deploy_parent = self._lock_spec_parent("deploy")
            deploy_stage = self._optional_owned_lock("deploy", deploy_spec.stage_name)
            deploy_canonical = self._optional_owned_lock("deploy", deploy_spec.canonical_name)
            _need(deploy_parent.lstat(deploy_spec.tombstone_name) is None,
                  "deploy_lock_closed_too_early")
            if terminal.outcome == "abort":
                _need((deploy_stage is None) != (deploy_canonical is None),
                      "abort_deploy_source_refused")
            else:
                _need(deploy_stage is None and deploy_canonical is not None
                      and deploy_canonical.matches(self._load_prepare().deploy),
                      "deploy_lock_not_owned")
        _need(source is not None, "lock_source_missing")
        parent.sync()
        try:
            _renameat2(parent.fd, source_name, parent.fd, spec.tombstone_name, RENAME_NOREPLACE)
        except AtomicRefusal:
            moved = self._optional_owned_lock(role, spec.tombstone_name)
            if parent.lstat(source_name) is None and moved is not None:
                _need(moved == source, "lock_close_identity_changed")
                return "already_closed"
            raise
        parent.sync()
        moved = self._verify_lock(role, spec.tombstone_name)
        _need(moved == source, "lock_close_identity_changed")
        _need(parent.lstat(source_name) is None, "lock_source_survived_close")
        self._validate_terminal()
        return "closed"


def production_layout() -> Layout:
    """Return the only production layout accepted by the command line."""
    _linux_required()
    _need(os.geteuid() == 0, "root_required")
    tool_revision = os.environ.get("MILEPOST_FEED_TOOL_REVISION", "")
    readiness_sha256 = os.environ.get("MILEPOST_FEED_READINESS_SHA256", "")
    _need(re.fullmatch(r"[0-9a-f]{40}", tool_revision) is not None,
          "tool_revision_environment_refused")
    _need(HEX64.fullmatch(readiness_sha256) is not None,
          "readiness_digest_environment_refused")
    try:
        import grp
        import pwd
        mpdeploy_uid = int(pwd.getpwnam("mpdeploy").pw_uid)
        mpdeploy_gid = int(grp.getgrnam("mpdeploy").gr_gid)
        www_data_gid = int(grp.getgrnam("www-data").gr_gid)
    except (ImportError, KeyError, ValueError) as exc:
        raise AtomicRefusal("production_identity_unavailable") from exc
    deploy_state = DirectorySpec("/srv/8west/apps/milepost/deploy-state",
                                 mpdeploy_uid, mpdeploy_gid, 0o750)
    backups = DirectorySpec("/srv/8west/apps/milepost/deploy-state/backups",
                            mpdeploy_uid, mpdeploy_gid, 0o750)
    operation = DirectorySpec("/srv/8west/apps/milepost/deploy-state/feed-config-repair-20260830",
                              0, 0, 0o700)
    config = DirectorySpec("/srv/8west/apps/milepost/current/config",
                           mpdeploy_uid, www_data_gid, 0o750)
    return Layout(
        operation_root=operation,
        config_parent=config,
        deploy_lock=LockSpec(backups, ".mp-deploy.lock.feed-config-20260830.stage",
                             ".mp-deploy.lock", ".mp-deploy.lock.feed-config-20260830.closed"),
        pilot_lock=LockSpec(deploy_state,
                            ".snmp-health-pilot-operation.lock.feed-config-20260830.stage",
                            ".snmp-health-pilot-operation.lock",
                            ".snmp-health-pilot-operation.lock.feed-config-20260830.closed"),
        tool_revision=tool_revision, readiness_sha256=readiness_sha256,
        document_uid=0, document_gid=0, controller_uid=0, controller_gid=0,
        lock_uid=0, lock_gid=0, config_uid=mpdeploy_uid, config_gid=www_data_gid,
    )


VERBS: Final = {
    "status", "init-locks", "acquire-deploy", "acquire-pilot",
    "init-swap-stage", "publish-preimage", "publish-swap", "publish-prepare", "publish-pending",
    "exchange-apply", "exchange-rollback", "seal-finalize", "seal-rollback",
    "seal-abort", "close-pilot", "close-deploy",
}


def main(argv: Sequence[str] | None = None) -> int:
    arguments = list(sys.argv if argv is None else argv)
    if len(arguments) != 2 or arguments[1] not in VERBS:
        print("refused=usage", file=sys.stderr)
        return 64
    verb = arguments[1]
    try:
        with AtomicOps(production_layout()) as ops:
            if verb == "status":
                print(json.dumps(ops.status(), separators=(",", ":")))
                return 0
            if verb == "init-locks":
                ops.init_locks()
            elif verb == "init-swap-stage":
                ops.init_swap_stage()
            elif verb == "acquire-deploy":
                ops.acquire_lock("deploy")
            elif verb == "acquire-pilot":
                ops.acquire_lock("pilot")
            elif verb.startswith("publish-"):
                ops.publish_artifact(verb.removeprefix("publish-"))
            elif verb == "exchange-apply":
                ops.install_config()
            elif verb == "exchange-rollback":
                ops.restore_config()
            elif verb == "seal-finalize":
                ops.seal("finalize")
            elif verb == "seal-rollback":
                ops.seal("rollback")
            elif verb == "seal-abort":
                ops.seal("abort")
            elif verb == "close-pilot":
                ops.close_lock("pilot")
            else:
                ops.close_lock("deploy")
            print(json.dumps({"result": verb + "-ok"}, separators=(",", ":")))
        return 0
    except AtomicRefusal as exc:
        print("refused=" + exc.code, file=sys.stderr)
        return 1
    except BaseException:
        print("refused=unexpected_failure", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
