#!/usr/bin/python3
"""Open the canonical post-bootstrap 8 West ID config and exec the controller.

Production accepts no path from the caller.  Every component is opened from an
already-open parent with O_NOFOLLOW, pinned by device/inode, and inherited by
the PHP controller so it can independently re-prove the same namespace.
"""

from __future__ import annotations

from dataclasses import dataclass
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import sys
from typing import Final, Mapping

try:
    import fcntl
    import grp
    import pwd
except ImportError:  # pragma: no cover - native Linux CI is the release gate
    fcntl = None  # type: ignore[assignment]
    grp = None  # type: ignore[assignment]
    pwd = None  # type: ignore[assignment]


class ConfigSourceRefusal(RuntimeError):
    """A bounded, non-sensitive refusal reason."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


@dataclass(frozen=True)
class DirectoryRule:
    path: str
    uid: int
    gid: int
    allowed_modes: tuple[int, ...] = ()
    forbid_write_mask: int = 0


@dataclass(frozen=True)
class SupervisorPaths:
    app_root: str
    outer_parent: str
    outer_lock: str
    id_lock: str
    milepost_parent: str
    milepost_marker: str
    pilot_parent: str
    pilot_marker: str


@dataclass(frozen=True)
class SupervisorMarker:
    label: str
    fd: int
    parent_path: str
    path: str
    token: str
    parent_identity: tuple[int, int]
    marker_identity: tuple[int, int]
    owner_identity: tuple[int, int]


@dataclass
class OpenedConfigSource:
    target_path: str
    release_path: str
    canonical_path: str
    current_path: str
    link_uid: int
    link_gid: int
    directories: list[tuple[int, DirectoryRule]]
    config_fd: int

    def close(self) -> None:
        for fd, _ in reversed(self.directories):
            try:
                os.close(fd)
            except OSError:
                pass
        self.directories.clear()
        if self.config_fd >= 0:
            try:
                os.close(self.config_fd)
            except OSError:
                pass
            self.config_fd = -1

    def chain_document(self) -> dict[str, object]:
        parents: list[dict[str, object]] = []
        for fd, rule in self.directories:
            opened = os.fstat(fd)
            parents.append({
                "path": rule.path,
                "dev": int(opened.st_dev),
                "ino": int(opened.st_ino),
                "uid": int(opened.st_uid),
                "gid": int(opened.st_gid),
                "mode": _mode(opened),
            })
        value = os.fstat(self.config_fd)
        return {
            "canonical_path": self.canonical_path,
            "canonical_target": self.target_path,
            "release_target": self.release_path,
            "parents": parents,
            "file": {
                "dev": int(value.st_dev),
                "ino": int(value.st_ino),
                "uid": int(value.st_uid),
                "gid": int(value.st_gid),
                "mode": _mode(value),
                "nlink": int(value.st_nlink),
                "size": int(value.st_size),
            },
        }

    def chain_sha256(self) -> str:
        return hashlib.sha256(_canonical_json(self.chain_document(), newline=False)).hexdigest()


CANONICAL_CONFIG: Final = "/srv/8west/apps/ewid/shared/config.php"
TOOL_ROOT: Final = "/srv/8west/apps/milepost/deploy/feed-config-repair-20260830"
CONTROLLER: Final = "/srv/8west/apps/milepost/deploy/feed-config-repair-20260830/Controller.php"
MANIFEST: Final = TOOL_ROOT + "/install-manifest.json"
READINESS: Final = TOOL_ROOT + "/readiness.json"
RECEIVER: Final = "/srv/8west/apps/milepost/deploy/receiver.sh"
RECEIVER_CONFIG: Final = "/srv/8west/apps/milepost/deploy/receiver.conf"
PORTAL_STATE: Final = "/srv/8west/apps/milepost/deploy-state/current.sha"
SUDOERS_PARENT: Final = "/etc/sudoers.d"
SUDO_RULE: Final = SUDOERS_PARENT + "/8west-milepost-feed-config-repair-20260830"
PHP: Final = "/usr/bin/php8.3"
OPERATION_MODES: Final = ("plan", "apply", "finalize", "recover", "rollback")
ALLOWED_MODES: Final = frozenset(OPERATION_MODES)
READINESS_MODE: Final = "install-readiness"
SUPERVISOR_PREFLIGHT_MODE: Final = "supervisor-preflight"
PORTAL_REVISION: Final = "dafa08808d17b84a366f9e18e940f790bcb35bb4"
REVISION_RE: Final = re.compile(r"[0-9a-f]{40}\Z")
STAMP_RE: Final = re.compile(r"legacy-state-([0-9]{8}T[0-9]{6}Z)\Z")
SUPERVISOR_TOKEN_RE: Final = re.compile(r"lock-[1-9][0-9]{0,19}-[0-9a-f]{24}\Z")
SUPERVISOR_ID_RE: Final = re.compile(r"([1-9][0-9]*):([1-9][0-9]*)\Z")
CANONICAL_ID_RE: Final = re.compile(
    r"(0|[1-9][0-9]*):(0|[1-9][0-9]*)\Z"
)
MAX_CONFIG_BYTES: Final = 8_388_608

SUPERVISOR_PATHS: Final = SupervisorPaths(
    app_root="/srv/8west/apps/ewid",
    outer_parent="/srv/8west/apps",
    outer_lock="/srv/8west/apps/.ewid-shared-host-operation.lock",
    id_lock="/srv/8west/apps/ewid/.deploy.lock",
    milepost_parent="/srv/8west/apps/milepost/deploy-state/backups",
    milepost_marker="/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock",
    pilot_parent="/srv/8west/apps/milepost/deploy-state",
    pilot_marker="/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock",
)
SUPERVISOR_ENV_KEYS: Final = frozenset({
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
})
SUPERVISOR_COMMON_ENV_KEYS: Final = frozenset({
    "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED",
    "EWID_SHARED_LOCK_INHERITED",
    "EWID_SHARED_LOCK_RUN_ID",
    "EWID_SHARED_LOCK_FDS_READY",
    "EWID_SHARED_OPERATION_SUPERVISED",
    "EWID_SHARED_APP_ROOT_ID",
    "EWID_SHARED_OUTER_PARENT_ID",
    "EWID_SHARED_OUTER_LOCK_ID",
    "EWID_SHARED_ID_LOCK_ID",
})
SUPERVISOR_BASE_ENV: Final = {
    "PATH": "/usr/sbin:/usr/bin:/sbin:/bin",
    "LANG": "C",
    "LC_ALL": "C",
}
SUPERVISOR_FDS: Final = frozenset({7, 8, 30, 31})

# fd 8 and fd 9 are the already-locked ID deploy and shared-host operation
# descriptors.  These fixed descriptors deliberately avoid them.
INHERITED_DIRECTORY_FDS: Final = (10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20)
INHERITED_CONFIG_FD: Final = 7

INSTALL_SPECS: Final = {
    "Controller.php": (TOOL_ROOT + "/Controller.php", "root", "root", 0o600),
    "StaticConfig.php": (TOOL_ROOT + "/StaticConfig.php", "root", "root", 0o600),
    "atomic_ops.py": (TOOL_ROOT + "/atomic_ops.py", "root", "root", 0o600),
    "config_source_exec.py": (TOOL_ROOT + "/config_source_exec.py", "root", "root", 0o600),
    "install_tool_package.py": (TOOL_ROOT + "/install_tool_package.py", "root", "root", 0o600),
    "launcher.sh": (TOOL_ROOT + "/launcher.sh", "root", "root", 0o700),
    "receiver.sh": (RECEIVER, "mpdeploy", "mpdeploy", 0o755),
}


def _need(value: bool, reason: str) -> None:
    if not value:
        raise ConfigSourceRefusal(reason)


def _canonical_json(value: object, *, newline: bool = True) -> bytes:
    suffix = "\n" if newline else ""
    return (json.dumps(value, separators=(",", ":"), ensure_ascii=True) + suffix).encode("ascii")


def _mode(value: os.stat_result) -> int:
    return stat.S_IMODE(value.st_mode)


def _identity(value: os.stat_result) -> tuple[int, ...]:
    return (
        int(value.st_dev),
        int(value.st_ino),
        int(value.st_uid),
        int(value.st_gid),
        int(value.st_mode),
        int(value.st_nlink),
    )


def _dev_ino(value: os.stat_result) -> tuple[int, int]:
    return (int(value.st_dev), int(value.st_ino))


def _parse_supervisor_identity(value: str, reason: str) -> tuple[int, int]:
    match = SUPERVISOR_ID_RE.fullmatch(value)
    _need(match is not None, reason)
    return (int(match.group(1)), int(match.group(2)))


def _parse_canonical_identity(value: str, reason: str) -> tuple[int, int]:
    match = CANONICAL_ID_RE.fullmatch(value)
    _need(match is not None, reason)
    return (int(match.group(1)), int(match.group(2)))


def _supervisor_common_identities(
    environment: Mapping[str, str],
) -> dict[str, tuple[int, int]]:
    for name in (
        "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED",
        "EWID_SHARED_LOCK_INHERITED",
        "EWID_SHARED_LOCK_FDS_READY",
        "EWID_SHARED_OPERATION_SUPERVISED",
    ):
        _need(environment.get(name) == "1", "supervisor_common_flag_refused")
    _need(re.fullmatch(
        r"[0-9a-f]{32}", environment.get("EWID_SHARED_LOCK_RUN_ID", "")
    ) is not None, "supervisor_run_id_refused")
    return {
        "app_root": _parse_canonical_identity(
            environment.get("EWID_SHARED_APP_ROOT_ID", ""),
            "supervisor_app_root_identity_refused",
        ),
        "outer_parent": _parse_canonical_identity(
            environment.get("EWID_SHARED_OUTER_PARENT_ID", ""),
            "supervisor_outer_parent_identity_refused",
        ),
        "outer_lock": _parse_canonical_identity(
            environment.get("EWID_SHARED_OUTER_LOCK_ID", ""),
            "supervisor_outer_lock_identity_refused",
        ),
        "id_lock": _parse_canonical_identity(
            environment.get("EWID_SHARED_ID_LOCK_ID", ""),
            "supervisor_id_lock_identity_refused",
        ),
    }


def _supervisor_contract_from_environment(
    environment: Mapping[str, str],
    paths: SupervisorPaths = SUPERVISOR_PATHS,
) -> tuple[SupervisorMarker, SupervisorMarker]:
    expected_keys = (
        SUPERVISOR_ENV_KEYS
        | SUPERVISOR_COMMON_ENV_KEYS
        | frozenset(SUPERVISOR_BASE_ENV)
    )
    _need(set(environment) == expected_keys, "supervisor_environment_refused")
    for name, expected in SUPERVISOR_BASE_ENV.items():
        _need(environment.get(name) == expected, "supervisor_environment_refused")
    _need(environment.get("EWID_SHARED_OUTER_LOCK_FD") == "7"
          and environment.get("EWID_SHARED_ID_LOCK_FD") == "8"
          and environment.get("EWID_SHARED_MILEPOST_LOCK_FD") == "30"
          and environment.get("EWID_SHARED_PILOT_LOCK_FD") == "31",
          "supervisor_fd_environment_refused")

    markers: list[SupervisorMarker] = []
    for label, fd, parent_path, path, prefix in (
        ("milepost", 30, paths.milepost_parent, paths.milepost_marker,
         "EWID_SHARED_MILEPOST"),
        ("pilot", 31, paths.pilot_parent, paths.pilot_marker,
         "EWID_SHARED_PILOT"),
    ):
        token = environment.get(prefix + "_TOKEN", "")
        _need(SUPERVISOR_TOKEN_RE.fullmatch(token) is not None,
              f"supervisor_{label}_token_refused")
        markers.append(SupervisorMarker(
            label=label,
            fd=fd,
            parent_path=parent_path,
            path=path,
            token=token,
            parent_identity=_parse_supervisor_identity(
                environment.get(prefix + "_PARENT_ID", ""),
                f"supervisor_{label}_parent_identity_refused",
            ),
            marker_identity=_parse_supervisor_identity(
                environment.get(prefix + "_LOCK_ID", ""),
                f"supervisor_{label}_lock_identity_refused",
            ),
            owner_identity=_parse_supervisor_identity(
                environment.get(prefix + "_OWNER_ID", ""),
                f"supervisor_{label}_owner_identity_refused",
            ),
        ))
    return (markers[0], markers[1])


def _open_nonstandard_fds() -> set[int]:
    try:
        names = os.listdir("/proc/self/fd")
    except OSError as exc:
        raise ConfigSourceRefusal("supervisor_fd_inventory_refused") from exc
    result: set[int] = set()
    for name in names:
        if not name.isdecimal():
            continue
        fd = int(name)
        if fd < 3:
            continue
        try:
            os.fstat(fd)
        except OSError:
            # /proc/self/fd briefly includes the descriptor used to enumerate
            # itself; it is already closed when this check runs.
            continue
        result.add(fd)
    return result


def _prove_supervisor_directory(
    path: str,
    expected_identity: tuple[int, int],
    expected_uid: int,
    reason: str,
) -> os.stat_result:
    _need(os.path.isabs(path) and os.path.normpath(path) == path, reason)
    try:
        named = os.lstat(path)
        fd = os.open(
            path,
            os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
        )
    except OSError as exc:
        raise ConfigSourceRefusal(reason) from exc
    try:
        opened = os.fstat(fd)
        target = os.readlink(f"/proc/self/fd/{fd}")
        _need(stat.S_ISDIR(named.st_mode) and stat.S_ISDIR(opened.st_mode)
              and int(named.st_uid) == expected_uid
              and int(opened.st_uid) == expected_uid
              and (_mode(named) & 0o022) == 0
              and _identity(named) == _identity(opened)
              and _dev_ino(opened) == expected_identity
              and target == path and os.path.realpath(path) == path,
              reason)
        return opened
    finally:
        os.close(fd)


def _prove_inherited_flock(
    path: str,
    fd: int,
    expected_uid: int = 0,
    expected_gid: int = 0,
) -> os.stat_result:
    _need(fcntl is not None, "linux_required")
    try:
        named = os.lstat(path)
        opened = os.fstat(fd)
        target = os.readlink(f"/proc/self/fd/{fd}")
        descriptor_flags = int(fcntl.fcntl(fd, fcntl.F_GETFL))
    except (OSError, UnicodeError) as exc:
        raise ConfigSourceRefusal("supervisor_flock_descriptor_refused") from exc
    for value in (named, opened):
        _need(stat.S_ISREG(value.st_mode)
              and (int(value.st_uid), int(value.st_gid))
              == (expected_uid, expected_gid)
              and _mode(value) == 0o600 and int(value.st_nlink) == 1
              and int(value.st_size) == 0,
              "supervisor_flock_metadata_refused")
    _need(_identity(named) == _identity(opened) and target == path
          and descriptor_flags & os.O_ACCMODE == os.O_RDONLY
          and os.get_inheritable(fd),
          "supervisor_flock_descriptor_refused")
    _prove_descriptor_flock(fd, opened, "supervisor_flock_not_held")
    return opened


def _prove_descriptor_flock(fd: int, opened: os.stat_result, reason: str) -> None:
    try:
        fdinfo = (Path(f"/proc/self/fdinfo/{fd}").read_text(encoding="ascii")
                  .splitlines())
    except (OSError, UnicodeError) as exc:
        raise ConfigSourceRefusal(reason) from exc
    lock_lines = [line for line in fdinfo if line.startswith("lock:")]
    _need(len(lock_lines) == 1, reason)
    match = re.fullmatch(
        r"lock:\s+[0-9]+:\s+FLOCK\s+ADVISORY\s+WRITE\s+([0-9]+)\s+"
        r"([0-9a-fA-F]+):([0-9a-fA-F]+):([0-9]+)\s+0\s+EOF",
        lock_lines[0],
    )
    _need(match is not None
          and int(match.group(2), 16) == os.major(int(opened.st_dev))
          and int(match.group(3), 16) == os.minor(int(opened.st_dev))
          and int(match.group(4)) == int(opened.st_ino), reason)


def _prove_supervisor_marker(
    marker: SupervisorMarker,
    parent_uid: int,
    parent_gid: int,
) -> None:
    _need(fcntl is not None, "linux_required")
    expected_owner_raw = (marker.token + "\n").encode("ascii")
    try:
        parent_named = os.lstat(marker.parent_path)
        marker_named = os.lstat(marker.path)
        marker_opened = os.fstat(marker.fd)
        marker_target = os.readlink(f"/proc/self/fd/{marker.fd}")
        descriptor_flags = int(fcntl.fcntl(marker.fd, fcntl.F_GETFL))
    except OSError as exc:
        raise ConfigSourceRefusal(
            f"supervisor_{marker.label}_descriptor_refused"
        ) from exc
    _need(stat.S_ISDIR(parent_named.st_mode)
          and (int(parent_named.st_uid), int(parent_named.st_gid))
          == (parent_uid, parent_gid)
          and _mode(parent_named) == 0o750
          and _dev_ino(parent_named) == marker.parent_identity
          and os.path.realpath(marker.parent_path) == marker.parent_path,
          f"supervisor_{marker.label}_parent_refused")
    for value in (marker_named, marker_opened):
        _need(stat.S_ISDIR(value.st_mode)
              and (int(value.st_uid), int(value.st_gid)) == (parent_uid, parent_gid)
              and _mode(value) == 0o755,
              f"supervisor_{marker.label}_marker_metadata_refused")
    _need(_identity(marker_named) == _identity(marker_opened)
          and _dev_ino(marker_opened) == marker.marker_identity
          and marker_target == marker.path
          and descriptor_flags & os.O_ACCMODE == os.O_RDONLY
          and descriptor_flags & os.O_DIRECTORY == os.O_DIRECTORY
          and os.get_inheritable(marker.fd),
          f"supervisor_{marker.label}_descriptor_refused")
    _prove_descriptor_flock(
        marker.fd,
        marker_opened,
        f"supervisor_{marker.label}_flock_not_held",
    )
    try:
        inventory = os.listdir(marker.fd)
        owner_named = os.stat("owner", dir_fd=marker.fd, follow_symlinks=False)
    except OSError as exc:
        raise ConfigSourceRefusal(
            f"supervisor_{marker.label}_inventory_refused"
        ) from exc
    _need(inventory == ["owner"], f"supervisor_{marker.label}_inventory_refused")
    _need(stat.S_ISREG(owner_named.st_mode)
          and (int(owner_named.st_uid), int(owner_named.st_gid))
          == (parent_uid, parent_gid)
          and _mode(owner_named) == 0o644 and int(owner_named.st_nlink) == 1
          and int(owner_named.st_size) == len(expected_owner_raw)
          and int(owner_named.st_dev) == int(marker_opened.st_dev)
          and _dev_ino(owner_named) == marker.owner_identity,
          f"supervisor_{marker.label}_owner_metadata_refused")
    try:
        owner_fd = os.open(
            "owner",
            os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK,
            dir_fd=marker.fd,
        )
    except OSError as exc:
        raise ConfigSourceRefusal(
            f"supervisor_{marker.label}_owner_open_refused"
        ) from exc
    try:
        owner_opened = os.fstat(owner_fd)
        _need(_identity(owner_named) == _identity(owner_opened),
              f"supervisor_{marker.label}_owner_changed")
        owner_raw = _read_all(
            owner_fd,
            len(expected_owner_raw),
            len(expected_owner_raw),
            f"supervisor_{marker.label}_owner_read_refused",
        )
        _need(owner_raw == expected_owner_raw
              and _identity(owner_opened) == _identity(os.fstat(owner_fd)),
              f"supervisor_{marker.label}_owner_changed")
    finally:
        os.close(owner_fd)

    try:
        parent_after = os.lstat(marker.parent_path)
        marker_after = os.lstat(marker.path)
        opened_after = os.fstat(marker.fd)
        owner_after = os.stat("owner", dir_fd=marker.fd, follow_symlinks=False)
        target_after = os.readlink(f"/proc/self/fd/{marker.fd}")
    except OSError as exc:
        raise ConfigSourceRefusal(
            f"supervisor_{marker.label}_reproof_refused"
        ) from exc
    _need(_identity(parent_named) == _identity(parent_after)
          and _identity(marker_named) == _identity(marker_after)
          and _identity(marker_opened) == _identity(opened_after)
          and _identity(owner_named) == _identity(owner_after)
          and target_after == marker.path,
          f"supervisor_{marker.label}_reproof_refused")


def _prove_supervisor_descriptors(
    environment: Mapping[str, str],
    paths: SupervisorPaths = SUPERVISOR_PATHS,
    parent_uid: int | None = None,
    parent_gid: int | None = None,
    root_uid: int = 0,
    root_gid: int = 0,
    internal_fds: frozenset[int] = frozenset(),
) -> tuple[SupervisorMarker, SupervisorMarker]:
    _need(os.name == "posix" and sys.platform.startswith("linux")
          and fcntl is not None, "linux_required")
    common = _supervisor_common_identities(environment)
    markers = _supervisor_contract_from_environment(environment, paths)
    _need(not (internal_fds & SUPERVISOR_FDS)
          and _open_nonstandard_fds() == SUPERVISOR_FDS | internal_fds,
          "supervisor_fd_inventory_refused")
    app_root = _prove_supervisor_directory(
        paths.app_root,
        common["app_root"],
        root_uid,
        "supervisor_app_root_refused",
    )
    outer_parent = _prove_supervisor_directory(
        paths.outer_parent,
        common["outer_parent"],
        root_uid,
        "supervisor_outer_parent_refused",
    )
    _need(os.path.dirname(paths.outer_lock) == paths.outer_parent
          and os.path.dirname(paths.id_lock) == paths.app_root
          and paths.app_root != paths.outer_parent
          and _dev_ino(app_root) != _dev_ino(outer_parent),
          "supervisor_common_parent_separation_refused")
    outer_opened = _prove_inherited_flock(
        paths.outer_lock, 7, root_uid, root_gid
    )
    id_opened = _prove_inherited_flock(paths.id_lock, 8, root_uid, root_gid)
    _need(common["outer_lock"] == _dev_ino(outer_opened)
          and common["id_lock"] == _dev_ino(id_opened),
          "supervisor_common_lock_identity_refused")
    if parent_uid is None or parent_gid is None:
        _need(grp is not None and pwd is not None, "linux_required")
        try:
            parent_uid = int(pwd.getpwnam("mpdeploy").pw_uid)
            parent_gid = int(grp.getgrnam("mpdeploy").gr_gid)
        except KeyError as exc:
            raise ConfigSourceRefusal("supervisor_identity_unavailable") from exc
    for marker in markers:
        _prove_supervisor_marker(marker, parent_uid, parent_gid)
    return markers


def _require_directory(value: os.stat_result, rule: DirectoryRule) -> None:
    _need(stat.S_ISDIR(value.st_mode), "id_config_parent_type_refused")
    _need(int(value.st_uid) == rule.uid and int(value.st_gid) == rule.gid,
          "id_config_parent_owner_refused")
    if rule.allowed_modes:
        _need(_mode(value) in rule.allowed_modes, "id_config_parent_mode_refused")
    if rule.forbid_write_mask:
        _need((_mode(value) & rule.forbid_write_mask) == 0,
              "id_config_parent_mode_refused")


def _open_directory(parent_fd: int | None, name: str, rule: DirectoryRule) -> int:
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC
    try:
        if parent_fd is None:
            named = os.lstat(rule.path)
            fd = os.open(rule.path, flags)
        else:
            _need("/" not in name and name not in ("", ".", ".."),
                  "id_config_parent_name_refused")
            named = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
            fd = os.open(name, flags, dir_fd=parent_fd)
    except OSError as exc:
        raise ConfigSourceRefusal("id_config_parent_open_refused") from exc
    try:
        opened = os.fstat(fd)
        _require_directory(named, rule)
        _require_directory(opened, rule)
        _need(_identity(named) == _identity(opened), "id_config_parent_identity_changed")
        return fd
    except BaseException:
        os.close(fd)
        raise


def _require_symlink(
    value: os.stat_result,
    uid: int,
    gid: int,
    *,
    type_reason: str,
    owner_reason: str,
    hardlink_reason: str,
) -> None:
    _need(stat.S_ISLNK(value.st_mode), type_reason)
    _need((int(value.st_uid), int(value.st_gid)) == (uid, gid), owner_reason)
    _need(int(value.st_nlink) == 1, hardlink_reason)


def open_config_source(
    root_path: str,
    canonical_path: str,
    root_uid: int,
    root_gid: int,
    app_gid: int,
    runtime_uid: int,
    runtime_gid: int,
) -> OpenedConfigSource:
    """Open a production-shaped tree without following a parent symlink.

    The injectable root and identities exist only for native tests.  main()
    always supplies the fixed production root and operating-system identities.
    """

    root_path = os.path.abspath(root_path)
    canonical_path = os.path.abspath(canonical_path)
    shared_path = os.path.join(root_path, "srv", "8west", "apps", "ewid", "shared")
    _need(canonical_path == os.path.join(shared_path, "config.php"),
          "id_config_canonical_path_refused")

    rules = [
        DirectoryRule(root_path, root_uid, root_gid, forbid_write_mask=0o022),
        DirectoryRule(os.path.join(root_path, "srv"), root_uid, root_gid,
                      forbid_write_mask=0o022),
        DirectoryRule(os.path.join(root_path, "srv", "8west"), root_uid, root_gid,
                      forbid_write_mask=0o022),
        DirectoryRule(os.path.join(root_path, "srv", "8west", "apps"), root_uid, root_gid,
                      forbid_write_mask=0o022),
        DirectoryRule(os.path.join(root_path, "srv", "8west", "apps", "ewid"),
                      root_uid, app_gid, allowed_modes=(0o755,)),
        DirectoryRule(shared_path, root_uid, app_gid, allowed_modes=(0o750,)),
    ]
    opened: list[tuple[int, DirectoryRule]] = []
    config_fd = -1
    try:
        parent: int | None = None
        names = ["", "srv", "8west", "apps", "ewid", "shared"]
        for name, rule in zip(names, rules, strict=True):
            fd = _open_directory(parent, name, rule)
            opened.append((fd, rule))
            parent = fd

        shared_fd = opened[-1][0]
        try:
            link_stat = os.stat("config.php", dir_fd=shared_fd, follow_symlinks=False)
            link_target = os.readlink("config.php", dir_fd=shared_fd)
        except OSError as exc:
            raise ConfigSourceRefusal("id_config_canonical_link_refused") from exc
        _require_symlink(
            link_stat,
            root_uid,
            app_gid,
            type_reason="id_config_canonical_link_refused",
            owner_reason="id_config_canonical_link_owner_refused",
            hardlink_reason="id_config_canonical_link_hardlink_refused",
        )

        expected_prefix = shared_path + os.sep
        _need(link_target.startswith(expected_prefix), "id_config_target_refused")
        relative = link_target[len(expected_prefix):]
        parts = relative.split("/")
        _need(len(parts) == 3 and STAMP_RE.fullmatch(parts[0]) is not None
              and parts[1:] == ["config", "config.php"], "id_config_target_refused")
        target_path = os.path.join(shared_path, *parts)
        _need(link_target == target_path, "id_config_target_refused")

        legacy_rule = DirectoryRule(os.path.join(shared_path, parts[0]), runtime_uid,
                                    runtime_gid, allowed_modes=(0o755, 0o2750))
        legacy_fd = _open_directory(shared_fd, parts[0], legacy_rule)
        opened.append((legacy_fd, legacy_rule))
        config_rule = DirectoryRule(os.path.join(legacy_rule.path, "config"), runtime_uid,
                                    runtime_gid, allowed_modes=(0o755, 0o2750))
        config_parent_fd = _open_directory(legacy_fd, "config", config_rule)
        opened.append((config_parent_fd, config_rule))

        try:
            named = os.stat("config.php", dir_fd=config_parent_fd, follow_symlinks=False)
            config_fd = os.open(
                "config.php",
                os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK,
                dir_fd=config_parent_fd,
            )
        except OSError as exc:
            raise ConfigSourceRefusal("id_config_file_open_refused") from exc
        opened_file = os.fstat(config_fd)
        for value in (named, opened_file):
            _need(stat.S_ISREG(value.st_mode), "id_config_file_type_refused")
            _need(int(value.st_uid) == runtime_uid and int(value.st_gid) == runtime_gid,
                  "id_config_file_owner_refused")
            _need(_mode(value) == 0o640, "id_config_file_mode_refused")
            _need(int(value.st_nlink) == 1, "id_config_file_hardlink_refused")
            _need(0 < int(value.st_size) <= MAX_CONFIG_BYTES,
                  "id_config_file_size_refused")
        _need(_identity(named) == _identity(opened_file), "id_config_file_identity_changed")

        link_after = os.stat("config.php", dir_fd=shared_fd, follow_symlinks=False)
        target_after = os.readlink("config.php", dir_fd=shared_fd)
        _require_symlink(
            link_after,
            root_uid,
            app_gid,
            type_reason="id_config_canonical_link_changed",
            owner_reason="id_config_canonical_link_changed",
            hardlink_reason="id_config_canonical_link_changed",
        )
        _need(_identity(link_after) == _identity(link_stat) and target_after == link_target,
              "id_config_canonical_link_changed")
        for fd, rule in opened:
            _require_directory(os.fstat(fd), rule)
        ewid_fd = opened[4][0]
        ewid_path = os.path.join(root_path, "srv", "8west", "apps", "ewid")
        releases_path = os.path.join(ewid_path, "releases")
        try:
            current_stat = os.stat("current", dir_fd=ewid_fd, follow_symlinks=False)
            current_target = os.readlink("current", dir_fd=ewid_fd)
        except OSError as exc:
            raise ConfigSourceRefusal("id_current_link_refused") from exc
        _require_symlink(
            current_stat,
            root_uid,
            app_gid,
            type_reason="id_current_link_refused",
            owner_reason="id_current_link_owner_refused",
            hardlink_reason="id_current_link_hardlink_refused",
        )
        release_prefix = releases_path + os.sep
        _need(current_target.startswith(release_prefix), "id_current_target_refused")
        release_name = current_target[len(release_prefix):]
        expected_release_name = "legacy-" + parts[0].removeprefix("legacy-state-")
        _need(release_name == expected_release_name,
              "id_current_target_refused")
        _need(current_target == os.path.join(releases_path, release_name),
              "id_current_target_refused")
        releases_rule = DirectoryRule(releases_path, root_uid, app_gid,
                                      allowed_modes=(0o750,))
        releases_fd = _open_directory(ewid_fd, "releases", releases_rule)
        opened.append((releases_fd, releases_rule))
        release_rule = DirectoryRule(current_target, root_uid, app_gid,
                                     allowed_modes=(0o2750,))
        release_fd = _open_directory(releases_fd, release_name, release_rule)
        opened.append((release_fd, release_rule))
        release_config_rule = DirectoryRule(os.path.join(current_target, "config"),
                                            root_uid, app_gid, allowed_modes=(0o2750,))
        release_config_fd = _open_directory(release_fd, "config", release_config_rule)
        opened.append((release_config_fd, release_config_rule))
        try:
            release_link_stat = os.stat(
                "config.php", dir_fd=release_config_fd, follow_symlinks=False
            )
            release_link_target = os.readlink("config.php", dir_fd=release_config_fd)
        except OSError as exc:
            raise ConfigSourceRefusal("id_release_config_link_refused") from exc
        _require_symlink(
            release_link_stat,
            root_uid,
            app_gid,
            type_reason="id_release_config_link_refused",
            owner_reason="id_release_config_link_owner_refused",
            hardlink_reason="id_release_config_link_hardlink_refused",
        )
        _need(release_link_target == canonical_path, "id_release_config_link_refused")
        current_after = os.stat("current", dir_fd=ewid_fd, follow_symlinks=False)
        release_link_after = os.stat(
            "config.php", dir_fd=release_config_fd, follow_symlinks=False
        )
        _require_symlink(
            current_after,
            root_uid,
            app_gid,
            type_reason="id_current_link_changed",
            owner_reason="id_current_link_changed",
            hardlink_reason="id_current_link_changed",
        )
        _require_symlink(
            release_link_after,
            root_uid,
            app_gid,
            type_reason="id_release_config_link_changed",
            owner_reason="id_release_config_link_changed",
            hardlink_reason="id_release_config_link_changed",
        )
        _need(_identity(current_after) == _identity(current_stat)
              and os.readlink("current", dir_fd=ewid_fd) == current_target,
              "id_current_link_changed")
        _need(_identity(release_link_after) == _identity(release_link_stat)
              and os.readlink("config.php", dir_fd=release_config_fd) == canonical_path,
              "id_release_config_link_changed")
        return OpenedConfigSource(
            target_path,
            current_target,
            canonical_path,
            os.path.join(ewid_path, "current"),
            root_uid,
            app_gid,
            opened,
            config_fd,
        )
    except BaseException:
        result = OpenedConfigSource(
            "", "", "", "", root_uid, app_gid, opened, config_fd
        )
        result.close()
        raise


def _install_inherited(source: OpenedConfigSource) -> None:
    _need(fcntl is not None, "linux_required")
    _need(len(source.directories) == len(INHERITED_DIRECTORY_FDS),
          "id_config_parent_count_refused")
    # Ordinary opens commonly occupy fds 3..11, which overlaps both fd 7 and
    # the fixed 10..17 targets.  Stage *every* source above the target range
    # before the first dup2 so no target installation can clobber a source that
    # has not yet been copied.
    staged: list[int] = []
    try:
        sources = [fd for fd, _ in source.directories] + [source.config_fd]
        for source_fd in sources:
            staged.append(fcntl.fcntl(source_fd, fcntl.F_DUPFD_CLOEXEC, 64))
        for staged_fd, target_fd in zip(
            staged[:-1], INHERITED_DIRECTORY_FDS, strict=True
        ):
            os.dup2(staged_fd, target_fd, inheritable=True)
        os.dup2(staged[-1], INHERITED_CONFIG_FD, inheritable=True)
    except OSError as exc:
        raise ConfigSourceRefusal("id_config_fd_install_refused") from exc
    finally:
        for staged_fd in staged:
            try:
                os.close(staged_fd)
            except OSError:
                pass


def _read_all(fd: int, size: int, maximum: int, reason: str) -> bytes:
    _need(0 <= size <= maximum, reason)
    chunks: list[bytes] = []
    offset = 0
    while offset < size:
        try:
            chunk = os.pread(fd, min(65_536, size - offset), offset)
        except OSError as exc:
            raise ConfigSourceRefusal(reason) from exc
        _need(bool(chunk), reason)
        chunks.append(chunk)
        offset += len(chunk)
    raw = b"".join(chunks)
    _need(len(raw) == size, reason)
    return raw


def _read_file_evidence(
    path: str,
    uid: int,
    gid: int,
    mode: int,
    maximum: int,
) -> tuple[dict[str, int | str], bytes]:
    try:
        named = os.lstat(path)
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK)
    except OSError as exc:
        raise ConfigSourceRefusal("readiness_file_open_refused") from exc
    try:
        opened = os.fstat(fd)
        for value in (named, opened):
            _need(stat.S_ISREG(value.st_mode), "readiness_file_type_refused")
            _need((int(value.st_uid), int(value.st_gid)) == (uid, gid),
                  "readiness_file_owner_refused")
            _need(_mode(value) == mode, "readiness_file_mode_refused")
            _need(int(value.st_nlink) == 1, "readiness_file_hardlink_refused")
            _need(0 < int(value.st_size) <= maximum, "readiness_file_size_refused")
        _need(_identity(named) == _identity(opened), "readiness_file_identity_changed")
        raw = _read_all(fd, int(opened.st_size), maximum, "readiness_file_read_refused")
        after = os.fstat(fd)
        _need(_identity(opened) == _identity(after)
              and int(opened.st_size) == int(after.st_size),
              "readiness_file_changed")
        return ({
            "sha256": hashlib.sha256(raw).hexdigest(),
            "dev": int(after.st_dev),
            "ino": int(after.st_ino),
            "uid": int(after.st_uid),
            "gid": int(after.st_gid),
            "mode": _mode(after),
            "nlink": int(after.st_nlink),
            "size": int(after.st_size),
        }, raw)
    finally:
        os.close(fd)


def _parse_exact_json(raw: bytes, reason: str) -> dict[str, object]:
    _need(0 < len(raw) <= 65_536 and raw.endswith(b"\n") and raw.count(b"\n") == 1
          and b"\r" not in raw and b"\x00" not in raw, reason)
    try:
        value = json.loads(raw[:-1].decode("ascii"))
    except (UnicodeDecodeError, json.JSONDecodeError, TypeError, ValueError) as exc:
        raise ConfigSourceRefusal(reason) from exc
    _need(isinstance(value, dict) and _canonical_json(value) == raw, reason)
    return value


def _expected_sudo_rule(
    launcher_sha256: str,
    launcher_path: str | None = None,
) -> bytes:
    if launcher_path is None:
        launcher_path = TOOL_ROOT + "/launcher.sh"
    _need(re.fullmatch(r"[0-9a-f]{64}", launcher_sha256) is not None,
          "sudo_rule_launcher_digest_refused")
    return "".join(
        "mpdeploy ALL=(root) NOPASSWD:NOSETENV: sha256:"
        + launcher_sha256
        + " "
        + launcher_path
        + " "
        + mode
        + "\n"
        for mode in OPERATION_MODES
    ).encode("ascii")


def _read_exact_sudo_rule(
    parent_path: str,
    rule_path: str,
    root_uid: int,
    root_gid: int,
    maximum: int,
) -> bytes:
    _need(os.path.dirname(rule_path) == parent_path
          and os.path.basename(rule_path)
          == "8west-milepost-feed-config-repair-20260830",
          "sudo_rule_path_refused")
    try:
        parent_named = os.lstat(parent_path)
        parent_fd = os.open(
            parent_path,
            os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC,
        )
    except OSError as exc:
        raise ConfigSourceRefusal("sudo_rule_parent_refused") from exc
    try:
        parent_opened = os.fstat(parent_fd)
        parent_target = os.readlink(f"/proc/self/fd/{parent_fd}")
        _need(stat.S_ISDIR(parent_named.st_mode)
              and stat.S_ISDIR(parent_opened.st_mode)
              and (int(parent_opened.st_uid), int(parent_opened.st_gid),
                   _mode(parent_opened)) == (root_uid, root_gid, 0o750)
              and _identity(parent_named) == _identity(parent_opened)
              and parent_target == parent_path
              and os.path.realpath(parent_path) == parent_path,
              "sudo_rule_parent_refused")
        name = os.path.basename(rule_path)
        try:
            rule_named = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
            rule_fd = os.open(
                name,
                os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK,
                dir_fd=parent_fd,
            )
        except OSError as exc:
            raise ConfigSourceRefusal("sudo_rule_file_refused") from exc
        try:
            rule_opened = os.fstat(rule_fd)
            for value in (rule_named, rule_opened):
                _need(stat.S_ISREG(value.st_mode)
                      and (int(value.st_uid), int(value.st_gid), _mode(value))
                      == (root_uid, root_gid, 0o440)
                      and int(value.st_nlink) == 1
                      and 0 < int(value.st_size) <= maximum,
                      "sudo_rule_file_refused")
            _need(_identity(rule_named) == _identity(rule_opened)
                  and int(rule_named.st_size) == int(rule_opened.st_size),
                  "sudo_rule_file_changed")
            raw = _read_all(
                rule_fd,
                int(rule_opened.st_size),
                maximum,
                "sudo_rule_read_refused",
            )
            rule_after = os.fstat(rule_fd)
            _need(_identity(rule_opened) == _identity(rule_after)
                  and int(rule_opened.st_size) == int(rule_after.st_size),
                  "sudo_rule_file_changed")
        finally:
            os.close(rule_fd)
        parent_after = os.lstat(parent_path)
        rule_after_named = os.stat(name, dir_fd=parent_fd, follow_symlinks=False)
        _need(_identity(parent_named) == _identity(parent_after)
              and _identity(parent_opened) == _identity(os.fstat(parent_fd))
              and _identity(rule_named) == _identity(rule_after_named)
              and os.readlink(f"/proc/self/fd/{parent_fd}") == parent_path,
              "sudo_rule_reproof_refused")
        return raw
    finally:
        os.close(parent_fd)


def _prove_operational_sudo_rule(
    tool_revision: str,
    expected_readiness_sha256: str,
    readiness_path: str = READINESS,
    launcher_path: str = TOOL_ROOT + "/launcher.sh",
    sudoers_parent: str = SUDOERS_PARENT,
    sudo_rule_path: str = SUDO_RULE,
    root_uid: int = 0,
    root_gid: int = 0,
) -> None:
    _need(REVISION_RE.fullmatch(tool_revision) is not None
          and re.fullmatch(r"[0-9a-f]{64}", expected_readiness_sha256) is not None,
          "sudo_rule_revision_refused")
    readiness_evidence, readiness_raw = _read_file_evidence(
        readiness_path, root_uid, root_gid, 0o600, 65_536
    )
    _need(readiness_evidence["sha256"] == expected_readiness_sha256,
          "sudo_rule_readiness_digest_refused")
    readiness = _parse_exact_json(readiness_raw, "sudo_rule_readiness_refused")
    _need(readiness.get("schema")
          == "8west.milepost.feed-config-repair.readiness.v1"
          and readiness.get("tool_revision") == tool_revision,
          "sudo_rule_readiness_refused")
    files = readiness.get("files")
    _need(isinstance(files, dict), "sudo_rule_readiness_refused")
    launcher_entry = files.get("launcher.sh")
    _need(isinstance(launcher_entry, dict), "sudo_rule_readiness_refused")
    launcher_evidence, _ = _read_file_evidence(
        launcher_path, root_uid, root_gid, 0o700, 1_048_576
    )
    _need(launcher_entry == launcher_evidence,
          "sudo_rule_launcher_evidence_refused")
    launcher_sha256 = launcher_evidence["sha256"]
    _need(isinstance(launcher_sha256, str), "sudo_rule_launcher_evidence_refused")
    expected_rule = _expected_sudo_rule(launcher_sha256, launcher_path)
    actual_rule = _read_exact_sudo_rule(
        sudoers_parent,
        sudo_rule_path,
        root_uid,
        root_gid,
        len(expected_rule),
    )
    _need(actual_rule == expected_rule, "sudo_rule_content_refused")


def _receiver_bindings(raw: bytes) -> dict[str, str]:
    wanted = {
        "MP_PORTAL_ROOT", "MP_DOCROOT", "MP_BACKUP_ROOT", "MP_STATE_FILE",
        "MP_BASE_URL", "MP_LOCK_FILE",
    }
    result: dict[str, str] = {}
    try:
        text = raw.decode("utf-8", "strict")
    except UnicodeDecodeError as exc:
        raise ConfigSourceRefusal("receiver_contract_invalid") from exc
    for line in text.splitlines():
        stripped = line.strip()
        if stripped == "" or stripped.startswith("#"):
            continue
        match = re.fullmatch(r'([A-Z][A-Z0-9_]*)=(?:"([^"\\$`]*)"|\'([^\'\\$`]*)\'|([^\s#"\'\\$`]+))', stripped)
        if match is None or match.group(1) not in wanted:
            continue
        name = match.group(1)
        _need(name not in result, "receiver_contract_invalid")
        result[name] = next(value for value in match.groups()[1:] if value is not None)
    required = {
        "MP_PORTAL_ROOT": "/srv/8west/apps/milepost/current",
        "MP_DOCROOT": "/srv/8west/apps/milepost/current/public",
        "MP_BACKUP_ROOT": "/srv/8west/apps/milepost/deploy-state/backups",
        "MP_STATE_FILE": PORTAL_STATE,
        "MP_BASE_URL": "https://support.8westit.com",
        "MP_LOCK_FILE": "/srv/8west/apps/milepost/deploy-state/backups/.mp-deploy.lock",
    }
    _need(result == required, "receiver_contract_invalid")
    return required


def _prove_portal_revision(mp_uid: int, mp_gid: int) -> None:
    evidence, raw = _read_file_evidence(PORTAL_STATE, mp_uid, mp_gid, 0o644, 4096)
    _need(evidence["size"] == 41 and raw == (PORTAL_REVISION + "\n").encode("ascii"),
          "portal_revision_mismatch")


def _source_evidence(source: OpenedConfigSource) -> dict[str, int | str]:
    _reprove_source(source)
    value = os.fstat(source.config_fd)
    raw = _read_all(source.config_fd, int(value.st_size), MAX_CONFIG_BYTES,
                    "id_config_read_refused")
    after = os.fstat(source.config_fd)
    _need(_identity(value) == _identity(after) and int(value.st_size) == int(after.st_size),
          "id_config_changed_while_hashing")
    _reprove_source(source)
    return {
        "sha256": hashlib.sha256(raw).hexdigest(),
        "dev": int(after.st_dev),
        "ino": int(after.st_ino),
        "uid": int(after.st_uid),
        "gid": int(after.st_gid),
        "mode": _mode(after),
        "nlink": int(after.st_nlink),
        "size": int(after.st_size),
    }


def _reprove_source(source: OpenedConfigSource) -> None:
    for fd, rule in source.directories:
        try:
            named = os.lstat(rule.path)
            opened = os.fstat(fd)
            fd_target = os.readlink(f"/proc/self/fd/{fd}")
        except OSError as exc:
            raise ConfigSourceRefusal("id_config_parent_reproof_failed") from exc
        _require_directory(named, rule)
        _require_directory(opened, rule)
        _need(fd_target == rule.path and _identity(named) == _identity(opened),
              "id_config_parent_reproof_failed")
    try:
        canonical = os.lstat(source.canonical_path)
        canonical_target = os.readlink(source.canonical_path)
        current = os.lstat(source.current_path)
        current_target = os.readlink(source.current_path)
        release_link_path = source.release_path + "/config/config.php"
        release_link = os.lstat(release_link_path)
        release_link_target = os.readlink(release_link_path)
        named_file = os.lstat(source.target_path)
        opened_file = os.fstat(source.config_fd)
        opened_target = os.readlink(f"/proc/self/fd/{source.config_fd}")
    except OSError as exc:
        raise ConfigSourceRefusal("id_config_chain_reproof_failed") from exc
    _require_symlink(
        canonical,
        source.link_uid,
        source.link_gid,
        type_reason="id_config_canonical_link_reproof_failed",
        owner_reason="id_config_canonical_link_reproof_failed",
        hardlink_reason="id_config_canonical_link_reproof_failed",
    )
    _need(canonical_target == source.target_path,
          "id_config_canonical_link_reproof_failed")
    _require_symlink(
        current,
        source.link_uid,
        source.link_gid,
        type_reason="id_current_link_reproof_failed",
        owner_reason="id_current_link_reproof_failed",
        hardlink_reason="id_current_link_reproof_failed",
    )
    _need(current_target == source.release_path,
          "id_current_link_reproof_failed")
    _require_symlink(
        release_link,
        source.link_uid,
        source.link_gid,
        type_reason="id_release_config_link_reproof_failed",
        owner_reason="id_release_config_link_reproof_failed",
        hardlink_reason="id_release_config_link_reproof_failed",
    )
    _need(release_link_target == source.canonical_path,
          "id_release_config_link_reproof_failed")
    _need(stat.S_ISREG(named_file.st_mode) and opened_target == source.target_path
          and _identity(named_file) == _identity(opened_file)
          and int(named_file.st_size) == int(opened_file.st_size),
          "id_config_file_reproof_failed")


def _build_readiness(source: OpenedConfigSource, tool_revision: str) -> bytes:
    _need(grp is not None and pwd is not None, "linux_required")
    try:
        mp_uid = int(pwd.getpwnam("mpdeploy").pw_uid)
        mp_gid = int(grp.getgrnam("mpdeploy").gr_gid)
    except KeyError as exc:
        raise ConfigSourceRefusal("readiness_identity_unavailable") from exc
    _prove_portal_revision(mp_uid, mp_gid)

    installed: dict[str, dict[str, int | str]] = {}
    raw_by_name: dict[str, bytes] = {}
    for name, (path, owner, group, mode) in INSTALL_SPECS.items():
        uid = 0 if owner == "root" else mp_uid
        gid = 0 if group == "root" else mp_gid
        evidence, raw = _read_file_evidence(path, uid, gid, mode, 1_048_576)
        installed[name] = evidence
        raw_by_name[name] = raw

    manifest_evidence, manifest_raw = _read_file_evidence(MANIFEST, 0, 0, 0o600, 65_536)
    manifest = _parse_exact_json(manifest_raw, "install_manifest_invalid")
    _need(list(manifest.keys()) == [
        "schema", "tool_revision", "portal_revision", "files", "receiver_contract"
    ], "install_manifest_invalid")
    _need(manifest["schema"] == "8west.milepost.feed-config-repair.install-manifest.v1"
          and manifest["tool_revision"] == tool_revision
          and manifest["portal_revision"] == PORTAL_REVISION,
          "install_manifest_revision_mismatch")
    files = manifest.get("files")
    _need(isinstance(files, dict) and list(files.keys()) == list(INSTALL_SPECS.keys()),
          "install_manifest_files_invalid")
    for name, (path, owner, group, mode) in INSTALL_SPECS.items():
        entry = files.get(name)
        _need(isinstance(entry, dict) and list(entry.keys()) == [
            "destination", "owner", "group", "mode", "sha256", "size"
        ], "install_manifest_file_invalid")
        _need(entry == {
            "destination": path,
            "owner": owner,
            "group": group,
            "mode": mode,
            "sha256": installed[name]["sha256"],
            "size": installed[name]["size"],
        }, "install_manifest_file_mismatch")
    _need(manifest.get("receiver_contract") == {
        "command_prefix": "milepost-feed-config-",
        "launcher": TOOL_ROOT + "/launcher.sh",
        "modes": ["plan", "apply", "finalize", "recover", "rollback"],
        "identity_frame": "lowercase-hex40-newline-lowercase-hex64-newline",
    }, "install_manifest_receiver_contract_mismatch")

    receiver_config, receiver_raw = _read_file_evidence(
        RECEIVER_CONFIG, mp_uid, mp_gid, 0o600, 262_144
    )
    bindings = _receiver_bindings(receiver_raw)
    contract_sha = hashlib.sha256(_canonical_json(bindings)).hexdigest()
    receipt = {
        "schema": "8west.milepost.feed-config-repair.readiness.v1",
        "tool_revision": tool_revision,
        "portal_revision": PORTAL_REVISION,
        "manifest": manifest_evidence,
        "files": installed,
        "receiver_config": receiver_config,
        "receiver_contract_sha256": contract_sha,
        "id_config": _source_evidence(source),
        "id_config_chain_sha256": source.chain_sha256(),
    }
    return _canonical_json(receipt)


def _publish_readiness(raw: bytes) -> str:
    try:
        tool_stat = os.lstat(TOOL_ROOT)
        tool_fd = os.open(TOOL_ROOT, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC)
    except OSError as exc:
        raise ConfigSourceRefusal("tool_root_open_refused") from exc
    stage = ".readiness.json.stage"
    final = "readiness.json"
    try:
        opened = os.fstat(tool_fd)
        _need(stat.S_ISDIR(tool_stat.st_mode) and _identity(tool_stat) == _identity(opened)
              and (int(opened.st_uid), int(opened.st_gid), _mode(opened)) == (0, 0, 0o700),
              "tool_root_metadata_refused")
        names = sorted(os.listdir(tool_fd))
        base = sorted(["Controller.php", "StaticConfig.php", "atomic_ops.py",
                       "config_source_exec.py", "install-manifest.json",
                       "install_tool_package.py", "launcher.sh"])
        _need(names in (base, sorted(base + [stage]), sorted(base + [final]),
                        sorted(base + [stage, final])), "tool_root_inventory_refused")

        def read_named(name: str) -> bytes | None:
            try:
                named = os.stat(name, dir_fd=tool_fd, follow_symlinks=False)
            except FileNotFoundError:
                return None
            _need(stat.S_ISREG(named.st_mode) and (int(named.st_uid), int(named.st_gid)) == (0, 0)
                  and _mode(named) == 0o600 and int(named.st_nlink) in (1, 2)
                  and int(named.st_size) == len(raw), "readiness_existing_metadata_refused")
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=tool_fd)
            try:
                return _read_all(fd, int(named.st_size), 65_536, "readiness_existing_read_refused")
            finally:
                os.close(fd)

        existing = read_named(final)
        staged = read_named(stage)
        if existing is not None:
            _need(existing == raw and (staged is None or staged == raw),
                  "readiness_existing_mismatch")
            if staged is not None:
                os.unlink(stage, dir_fd=tool_fd)
                os.fsync(tool_fd)
            final_stat = os.stat(final, dir_fd=tool_fd, follow_symlinks=False)
            _need(int(final_stat.st_nlink) == 1, "readiness_existing_hardlink_refused")
            return hashlib.sha256(raw).hexdigest()
        if staged is None:
            stage_fd = os.open(stage, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                               0o600, dir_fd=tool_fd)
            try:
                os.fchown(stage_fd, 0, 0)
                offset = 0
                while offset < len(raw):
                    offset += os.write(stage_fd, raw[offset:])
                os.fsync(stage_fd)
            finally:
                os.close(stage_fd)
        else:
            _need(staged == raw, "readiness_stage_mismatch")
        os.link(stage, final, src_dir_fd=tool_fd, dst_dir_fd=tool_fd, follow_symlinks=False)
        os.fsync(tool_fd)
        os.unlink(stage, dir_fd=tool_fd)
        os.fsync(tool_fd)
        final_raw = read_named(final)
        final_stat = os.stat(final, dir_fd=tool_fd, follow_symlinks=False)
        _need(final_raw == raw and int(final_stat.st_nlink) == 1,
              "readiness_publish_verification_failed")
        return hashlib.sha256(raw).hexdigest()
    except OSError as exc:
        raise ConfigSourceRefusal("readiness_publish_failed") from exc
    finally:
        os.close(tool_fd)


def production_source() -> OpenedConfigSource:
    _need(os.name == "posix" and sys.platform.startswith("linux")
          and grp is not None and pwd is not None, "linux_required")
    _need(os.geteuid() == 0, "root_required")
    try:
        www_data_gid = int(grp.getgrnam("www-data").gr_gid)
        ubuntu_uid = int(pwd.getpwnam("ubuntu").pw_uid)
    except KeyError as exc:
        raise ConfigSourceRefusal("id_config_identity_unavailable") from exc
    return open_config_source(
        "/",
        CANONICAL_CONFIG,
        0,
        0,
        www_data_gid,
        ubuntu_uid,
        www_data_gid,
    )


def main(argv: list[str] | None = None) -> int:
    arguments = list(sys.argv if argv is None else argv)
    preflight_request = (
        len(arguments) == 2 and arguments[1] == SUPERVISOR_PREFLIGHT_MODE
    )
    readiness_request = (
        len(arguments) == 3
        and arguments[1] == READINESS_MODE
        and REVISION_RE.fullmatch(arguments[2]) is not None
    )
    controller_request = (
        len(arguments) == 4
        and arguments[1] in ALLOWED_MODES
        and REVISION_RE.fullmatch(arguments[2]) is not None
        and re.fullmatch(r"[0-9a-f]{64}", arguments[3]) is not None
    )
    if not preflight_request and not readiness_request and not controller_request:
        print("refused=usage", file=sys.stderr)
        return 64
    source: OpenedConfigSource | None = None
    try:
        if preflight_request:
            _prove_supervisor_descriptors(os.environ)
            return 0
        if readiness_request:
            # This first proof also establishes that the supervisor passed no
            # non-standard descriptor other than the exact four reviewed ones.
            _prove_supervisor_descriptors(os.environ)
        if controller_request:
            _prove_operational_sudo_rule(arguments[2], arguments[3])
        source = production_source()
        if arguments[1] == READINESS_MODE:
            raw = _build_readiness(source, arguments[2])
            internal_fds = frozenset(
                [fd for fd, _ in source.directories] + [source.config_fd]
            )
            # Bind marker namespace and held open descriptions immediately on
            # both sides of the only persistent readiness write.
            _prove_supervisor_descriptors(os.environ, internal_fds=internal_fds)
            readiness_sha = _publish_readiness(raw)
            _prove_supervisor_descriptors(os.environ, internal_fds=internal_fds)
            print(json.dumps({
                "result": "readiness-installed",
                "tool_revision": arguments[2],
                "readiness_sha256": readiness_sha,
            }, separators=(",", ":")))
            return 0
        _install_inherited(source)
        env = {
            "PATH": "/usr/sbin:/usr/bin:/sbin:/bin",
            "LANG": "C",
            "LC_ALL": "C",
            "MILEPOST_FEED_ID_CONFIG_TARGET": source.target_path,
            "MILEPOST_FEED_ID_RELEASE_TARGET": source.release_path,
        }
        os.execve(PHP, [
            PHP,
            "-n",
            "-d", "extension=posix",
            "-d", "extension=curl",
            "-d", "auto_prepend_file=",
            "-d", "auto_append_file=",
            CONTROLLER,
            arguments[1],
            arguments[2],
            arguments[3],
        ], env)
        raise ConfigSourceRefusal("controller_exec_failed")
    except ConfigSourceRefusal as exc:
        print("refused=" + exc.code, file=sys.stderr)
        return 1
    except BaseException:
        print("refused=unexpected_failure", file=sys.stderr)
        return 1
    finally:
        if source is not None:
            source.close()


if __name__ == "__main__":
    raise SystemExit(main())
