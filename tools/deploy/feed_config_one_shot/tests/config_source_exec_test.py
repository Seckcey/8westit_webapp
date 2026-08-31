#!/usr/bin/python3
"""Native tests for the post-bootstrap canonical ID config descriptor opener."""

from __future__ import annotations

import importlib.util
import io
import os
from pathlib import Path
import shutil
import stat
import sys
import tempfile
import unittest
from unittest import mock


MODULE_PATH = Path(__file__).resolve().parents[1] / "config_source_exec.py"
SPEC = importlib.util.spec_from_file_location("config_source_exec", MODULE_PATH)
assert SPEC is not None and SPEC.loader is not None
MODULE = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = MODULE
SPEC.loader.exec_module(MODULE)


class ConfigSourceExecTest(unittest.TestCase):
    def setUp(self) -> None:
        if os.name != "posix":
            self.skipTest("native POSIX filesystem semantics required")
        self.temporary = Path(tempfile.mkdtemp(prefix="mp-id-config-source-"))
        os.chmod(self.temporary, 0o700)
        self.uid = os.getuid()
        self.gid = os.getgid()
        self.shared = self.temporary / "srv" / "8west" / "apps" / "ewid" / "shared"
        for path, mode in [
            (self.temporary / "srv", 0o755),
            (self.temporary / "srv" / "8west", 0o755),
            (self.temporary / "srv" / "8west" / "apps", 0o755),
            (self.temporary / "srv" / "8west" / "apps" / "ewid", 0o755),
            (self.shared, 0o750),
        ]:
            path.mkdir()
            os.chmod(path, mode)
        self.legacy = self.shared / "legacy-state-20260830T000000Z"
        self.config_parent = self.legacy / "config"
        self.config_parent.mkdir(parents=True)
        os.chmod(self.legacy, 0o755)
        os.chmod(self.config_parent, 0o755)
        self.config = self.config_parent / "config.php"
        self.config.write_bytes(b"<?php return ['fixture' => true];\n")
        os.chmod(self.config, 0o640)
        self.canonical = self.shared / "config.php"
        self.canonical.symlink_to(self.config)
        self.releases = self.shared.parent / "releases"
        self.release = self.releases / "legacy-20260830T000000Z"
        self.release_config = self.release / "config"
        self.release_config.mkdir(parents=True)
        os.chmod(self.releases, 0o750)
        os.chmod(self.release, 0o2750)
        os.chmod(self.release_config, 0o2750)
        (self.release_config / "config.php").symlink_to(self.canonical)
        (self.shared.parent / "current").symlink_to(self.release)

    def tearDown(self) -> None:
        shutil.rmtree(self.temporary, ignore_errors=True)

    def open_source(self):
        return MODULE.open_config_source(
            str(self.temporary),
            str(self.canonical),
            self.uid,
            self.gid,
            self.gid,
            self.uid,
            self.gid,
        )

    def refusal(self, code: str) -> None:
        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
            self.open_source()
        self.assertEqual(caught.exception.code, code)

    @staticmethod
    def changed_stat(value: os.stat_result, field: str) -> os.stat_result:
        fields = list(value)
        index = {"nlink": 3, "uid": 4, "gid": 5}[field]
        fields[index] = 2 if field == "nlink" else int(fields[index]) + 1
        return os.stat_result(fields)

    def assert_chain_link_metadata_refused(self, field: str) -> None:
        owner_failure = field in ("uid", "gid")
        cases = (
            (
                "canonical",
                self.canonical,
                self.shared,
                "config.php",
                "id_config_canonical_link_owner_refused" if owner_failure
                else "id_config_canonical_link_hardlink_refused",
                "id_config_canonical_link_reproof_failed",
            ),
            (
                "current",
                self.shared.parent / "current",
                self.shared.parent,
                "current",
                "id_current_link_owner_refused" if owner_failure
                else "id_current_link_hardlink_refused",
                "id_current_link_reproof_failed",
            ),
            (
                "release-config",
                self.release_config / "config.php",
                self.release_config,
                "config.php",
                "id_release_config_link_owner_refused" if owner_failure
                else "id_release_config_link_hardlink_refused",
                "id_release_config_link_reproof_failed",
            ),
        )
        for label, link, parent, name, opening_reason, reproof_reason in cases:
            with self.subTest(link=label, field=field, phase="open"):
                real_stat = MODULE.os.stat
                parent_stat = real_stat(parent)

                def altered_stat(path, *args, **kwargs):
                    value = real_stat(path, *args, **kwargs)
                    parent_fd = kwargs.get("dir_fd")
                    if (os.fspath(path) == name and parent_fd is not None
                            and (os.fstat(parent_fd).st_dev, os.fstat(parent_fd).st_ino)
                            == (parent_stat.st_dev, parent_stat.st_ino)
                            and kwargs.get("follow_symlinks") is False):
                        return self.changed_stat(value, field)
                    return value

                with mock.patch.object(MODULE.os, "stat", side_effect=altered_stat):
                    self.refusal(opening_reason)

            with self.subTest(link=label, field=field, phase="reproof"):
                source = self.open_source()
                real_lstat = MODULE.os.lstat

                def altered_lstat(path, *args, **kwargs):
                    value = real_lstat(path, *args, **kwargs)
                    if os.fspath(path) == str(link):
                        return self.changed_stat(value, field)
                    return value

                try:
                    with mock.patch.object(MODULE.os, "lstat", side_effect=altered_lstat):
                        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
                            MODULE._reprove_source(source)
                    self.assertEqual(caught.exception.code, reproof_reason)
                finally:
                    source.close()

    def supervisor_paths(self) -> tuple[object, dict[str, str]]:
        supervisor = self.temporary / "supervisor"
        supervisor.mkdir(mode=0o700)
        app_root = supervisor / "ewid"
        app_root.mkdir(mode=0o755)
        os.chmod(app_root, 0o755)
        outer_lock = supervisor / "outer.lock"
        id_lock = app_root / "id.lock"
        for lock_path in (outer_lock, id_lock):
            lock_path.write_bytes(b"")
            os.chmod(lock_path, 0o600)
        deploy_state = supervisor / "deploy-state"
        backups = deploy_state / "backups"
        deploy_state.mkdir(mode=0o750)
        backups.mkdir(mode=0o750)
        os.chmod(deploy_state, 0o750)
        os.chmod(backups, 0o750)
        deploy_marker = backups / ".mp-deploy.lock"
        pilot_marker = deploy_state / ".snmp-health-pilot-operation.lock"
        tokens = {
            "milepost": "lock-53001-aaaaaaaaaaaaaaaaaaaaaaaa",
            "pilot": "lock-53001-bbbbbbbbbbbbbbbbbbbbbbbb",
        }
        for label, marker in (("milepost", deploy_marker), ("pilot", pilot_marker)):
            marker.mkdir(mode=0o755)
            os.chmod(marker, 0o755)
            owner = marker / "owner"
            owner.write_bytes((tokens[label] + "\n").encode("ascii"))
            os.chmod(owner, 0o644)
        paths = MODULE.SupervisorPaths(
            app_root=str(app_root),
            outer_parent=str(supervisor),
            outer_lock=str(outer_lock),
            id_lock=str(id_lock),
            milepost_parent=str(backups),
            milepost_marker=str(deploy_marker),
            pilot_parent=str(deploy_state),
            pilot_marker=str(pilot_marker),
        )

        def identity(path: Path) -> str:
            value = os.lstat(path)
            return f"{value.st_dev}:{value.st_ino}"

        environment = dict(MODULE.SUPERVISOR_BASE_ENV)
        environment.update({
            "EWID_MILEPOST_FEED_CONFIG_INSTALL_SUPERVISED": "1",
            "EWID_SHARED_LOCK_INHERITED": "1",
            "EWID_SHARED_LOCK_RUN_ID": "c" * 32,
            "EWID_SHARED_LOCK_FDS_READY": "1",
            "EWID_SHARED_OPERATION_SUPERVISED": "1",
            "EWID_SHARED_APP_ROOT_ID": identity(app_root),
            "EWID_SHARED_OUTER_PARENT_ID": identity(supervisor),
            "EWID_SHARED_OUTER_LOCK_ID": identity(outer_lock),
            "EWID_SHARED_ID_LOCK_ID": identity(id_lock),
            "EWID_SHARED_OUTER_LOCK_FD": "7",
            "EWID_SHARED_ID_LOCK_FD": "8",
            "EWID_SHARED_MILEPOST_LOCK_FD": "30",
            "EWID_SHARED_PILOT_LOCK_FD": "31",
            "EWID_SHARED_MILEPOST_TOKEN": tokens["milepost"],
            "EWID_SHARED_MILEPOST_PARENT_ID": identity(backups),
            "EWID_SHARED_MILEPOST_LOCK_ID": identity(deploy_marker),
            "EWID_SHARED_MILEPOST_OWNER_ID": identity(deploy_marker / "owner"),
            "EWID_SHARED_PILOT_TOKEN": tokens["pilot"],
            "EWID_SHARED_PILOT_PARENT_ID": identity(deploy_state),
            "EWID_SHARED_PILOT_LOCK_ID": identity(pilot_marker),
            "EWID_SHARED_PILOT_OWNER_ID": identity(pilot_marker / "owner"),
        })
        return paths, environment

    def run_supervisor_case(
        self,
        scenario: str,
        expected_reason: str | None = None,
    ) -> None:
        if MODULE.fcntl is None or not hasattr(os, "fork"):
            self.skipTest("native Linux descriptor semantics required")
        paths, environment = self.supervisor_paths()
        diagnostic = self.temporary / f"supervisor-{scenario}.refusal"
        pid = os.fork()
        if pid == 0:
            try:
                # Production reaches this proof through a sterile exec with only
                # fd 7/8/30/31. A forked test child can inherit arbitrary high
                # runner descriptors, so reproduce the real boundary exactly
                # instead of assuming every ambient fd is below 128.
                for fd in MODULE._open_nonstandard_fds():
                    try:
                        os.close(fd)
                    except OSError:
                        pass
                sources = [
                    os.open(paths.outer_lock, os.O_RDONLY | os.O_NOFOLLOW),
                    os.open(paths.id_lock, os.O_RDONLY | os.O_NOFOLLOW),
                    os.open(paths.milepost_marker,
                            os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW),
                    os.open(paths.pilot_marker,
                            os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW),
                ]
                for source_fd in sources:
                    MODULE.fcntl.flock(
                        source_fd,
                        MODULE.fcntl.LOCK_EX | MODULE.fcntl.LOCK_NB,
                    )
                staged = [
                    MODULE.fcntl.fcntl(source_fd, MODULE.fcntl.F_DUPFD_CLOEXEC, 64)
                    for source_fd in sources
                ]
                for staged_fd, target_fd in zip(staged, (7, 8, 30, 31), strict=True):
                    os.dup2(staged_fd, target_fd, inheritable=True)
                for fd in sources + staged:
                    os.close(fd)

                if scenario == "closed":
                    os.close(30)
                elif scenario == "substituted":
                    substitute = Path(paths.milepost_parent) / ".substitute.lock"
                    substitute.mkdir(mode=0o755)
                    os.chmod(substitute, 0o755)
                    owner = substitute / "owner"
                    owner.write_bytes(
                        (environment["EWID_SHARED_MILEPOST_TOKEN"] + "\n").encode("ascii")
                    )
                    os.chmod(owner, 0o644)
                    substitute_fd = os.open(
                        substitute, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
                    )
                    MODULE.fcntl.flock(
                        substitute_fd,
                        MODULE.fcntl.LOCK_EX | MODULE.fcntl.LOCK_NB,
                    )
                    os.dup2(substitute_fd, 30, inheritable=True)
                    os.close(substitute_fd)
                elif scenario == "same-inode-reopened":
                    os.close(30)
                    reopened = os.open(
                        paths.milepost_marker,
                        os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW,
                    )
                    os.dup2(reopened, 30, inheritable=True)
                    os.close(reopened)
                elif scenario == "fd-environment":
                    environment["EWID_SHARED_MILEPOST_LOCK_FD"] = "29"
                elif scenario == "extra-environment":
                    environment["EWID_SHARED_OPERATION_RECEIPT_FD"] = "10"
                elif scenario == "common-flag":
                    environment["EWID_SHARED_LOCK_FDS_READY"] = "0"
                elif scenario == "missing-common-key":
                    del environment["EWID_SHARED_LOCK_RUN_ID"]
                elif scenario == "run-id":
                    environment["EWID_SHARED_LOCK_RUN_ID"] = "C" * 32
                elif scenario == "common-identity":
                    environment["EWID_SHARED_APP_ROOT_ID"] = "0:0"
                elif scenario == "swapped-parent-identities":
                    app_identity = environment["EWID_SHARED_APP_ROOT_ID"]
                    environment["EWID_SHARED_APP_ROOT_ID"] = environment[
                        "EWID_SHARED_OUTER_PARENT_ID"
                    ]
                    environment["EWID_SHARED_OUTER_PARENT_ID"] = app_identity
                elif scenario == "forced-equal-parent-identities":
                    environment["EWID_SHARED_APP_ROOT_ID"] = environment[
                        "EWID_SHARED_OUTER_PARENT_ID"
                    ]
                elif scenario == "token":
                    environment["EWID_SHARED_MILEPOST_TOKEN"] = (
                        "lock-53001-cccccccccccccccccccccccc"
                    )
                elif scenario == "identity":
                    environment["EWID_SHARED_MILEPOST_OWNER_ID"] = "1:1"

                try:
                    MODULE._prove_supervisor_descriptors(
                        environment,
                        paths=paths,
                        parent_uid=self.uid,
                        parent_gid=self.gid,
                        root_uid=self.uid,
                        root_gid=self.gid,
                    )
                except MODULE.ConfigSourceRefusal as refusal:
                    diagnostic.write_text(
                        f"expected={expected_reason or 'success'} actual={refusal.code}\n",
                        encoding="ascii",
                    )
                    if expected_reason is None:
                        os._exit(81)
                    os._exit(0 if refusal.code == expected_reason else 84)
                os._exit(0 if expected_reason is None else 82)
            except BaseException:
                os._exit(83)
        _, status = os.waitpid(pid, 0)
        self.assertTrue(os.WIFEXITED(status))
        detail = (
            diagnostic.read_text(encoding="ascii").strip()
            if diagnostic.exists()
            else "no refusal code"
        )
        self.assertEqual(os.WEXITSTATUS(status), 0, f"{scenario}: {detail}")

    def sudo_rule_fixture(self) -> dict[str, object]:
        root = Path(tempfile.mkdtemp(prefix="sudo-rule-proof-", dir=self.temporary))
        os.chmod(root, 0o700)
        tool_root = root / "tool"
        sudoers_parent = root / "sudoers.d"
        tool_root.mkdir(parents=True, mode=0o700)
        sudoers_parent.mkdir(mode=0o750)
        os.chmod(tool_root, 0o700)
        os.chmod(sudoers_parent, 0o750)
        launcher = tool_root / "launcher.sh"
        launcher.write_bytes(b"#!/bin/bash -p\nexit 0\n")
        os.chmod(launcher, 0o700)
        evidence, _ = MODULE._read_file_evidence(
            str(launcher), self.uid, self.gid, 0o700, 1_048_576
        )
        tool_revision = "a" * 40
        readiness = tool_root / "readiness.json"
        readiness_raw = MODULE._canonical_json({
            "schema": "8west.milepost.feed-config-repair.readiness.v1",
            "tool_revision": tool_revision,
            "files": {"launcher.sh": evidence},
        })
        readiness.write_bytes(readiness_raw)
        os.chmod(readiness, 0o600)
        sudo_rule = sudoers_parent / "8west-milepost-feed-config-repair-20260830"
        rule_raw = MODULE._expected_sudo_rule(evidence["sha256"], str(launcher))
        sudo_rule.write_bytes(rule_raw)
        os.chmod(sudo_rule, 0o440)
        return {
            "tool_revision": tool_revision,
            "readiness_sha256": MODULE.hashlib.sha256(readiness_raw).hexdigest(),
            "readiness": readiness,
            "launcher": launcher,
            "sudoers_parent": sudoers_parent,
            "sudo_rule": sudo_rule,
            "rule_raw": rule_raw,
        }

    def prove_sudo_rule(self, fixture: dict[str, object]) -> None:
        MODULE._prove_operational_sudo_rule(
            str(fixture["tool_revision"]),
            str(fixture["readiness_sha256"]),
            readiness_path=str(fixture["readiness"]),
            launcher_path=str(fixture["launcher"]),
            sudoers_parent=str(fixture["sudoers_parent"]),
            sudo_rule_path=str(fixture["sudo_rule"]),
            root_uid=self.uid,
            root_gid=self.gid,
        )

    def test_opens_only_the_physical_shared_target(self) -> None:
        source = self.open_source()
        try:
            self.assertEqual(source.target_path, str(self.config))
            self.assertEqual(os.read(source.config_fd, 4096), b"<?php return ['fixture' => true];\n")
        finally:
            source.close()

    def test_accepts_the_observed_setgid_legacy_parent_modes(self) -> None:
        os.chmod(self.legacy, 0o2750)
        os.chmod(self.config_parent, 0o2750)
        source = self.open_source()
        source.close()

    def test_rejects_a_release_config_link_that_skips_shared(self) -> None:
        release_link = self.release_config / "config.php"
        release_link.unlink()
        release_link.symlink_to(self.config)
        self.refusal("id_release_config_link_refused")

    def test_rejects_wrong_uid_on_every_chain_symlink_before_and_after(self) -> None:
        self.assert_chain_link_metadata_refused("uid")

    def test_rejects_wrong_gid_on_every_chain_symlink_before_and_after(self) -> None:
        self.assert_chain_link_metadata_refused("gid")

    def test_rejects_hardlinked_chain_symlinks_before_and_after(self) -> None:
        self.assert_chain_link_metadata_refused("nlink")

    def test_rejects_an_interrupted_or_cyclic_current_chain(self) -> None:
        current = self.shared.parent / "current"
        current.unlink()
        current.symlink_to(current)
        self.refusal("id_current_target_refused")

    def test_rejects_a_normal_application_release_for_this_incident(self) -> None:
        current = self.shared.parent / "current"
        current.unlink()
        current.symlink_to(
            self.releases / ("a" * 40 + "-" + "b" * 12)
        )
        self.refusal("id_current_target_refused")

    def test_rejects_a_different_legacy_timestamp(self) -> None:
        current = self.shared.parent / "current"
        current.unlink()
        current.symlink_to(self.releases / "legacy-20260830T000001Z")
        self.refusal("id_current_target_refused")

    def test_rejects_a_substituted_shared_parent(self) -> None:
        real = self.shared.with_name("shared-real")
        self.shared.rename(real)
        self.shared.symlink_to(real, target_is_directory=True)
        self.refusal("id_config_parent_open_refused")

    def test_rejects_a_canonical_link_outside_shared(self) -> None:
        self.canonical.unlink()
        outside = self.temporary / "outside.php"
        outside.write_bytes(b"outside\n")
        self.canonical.symlink_to(outside)
        self.refusal("id_config_target_refused")

    def test_rejects_a_symlinked_legacy_parent(self) -> None:
        real = self.legacy.with_name("legacy-real")
        self.legacy.rename(real)
        self.legacy.symlink_to(real, target_is_directory=True)
        self.refusal("id_config_parent_open_refused")

    def test_rejects_a_symlinked_config_parent(self) -> None:
        real = self.config_parent.with_name("config-real")
        self.config_parent.rename(real)
        self.config_parent.symlink_to(real, target_is_directory=True)
        self.refusal("id_config_parent_open_refused")

    def test_rejects_a_hardlinked_config(self) -> None:
        os.link(self.config, self.config.with_name("config-copy.php"))
        self.refusal("id_config_file_hardlink_refused")

    def test_rejects_a_fifo_config_without_blocking(self) -> None:
        self.config.unlink()
        os.mkfifo(self.config, 0o640)
        self.refusal("id_config_file_type_refused")

    def test_rejects_an_oversized_config(self) -> None:
        with self.config.open("wb") as handle:
            handle.truncate(MODULE.MAX_CONFIG_BYTES + 1)
        self.refusal("id_config_file_size_refused")

    def test_rejects_a_group_writable_ancestry(self) -> None:
        os.chmod(self.temporary / "srv" / "8west", 0o775)
        self.refusal("id_config_parent_mode_refused")

    def test_descriptor_stays_on_the_opened_inode_after_name_swap(self) -> None:
        source = self.open_source()
        try:
            before = os.fstat(source.config_fd)
            replacement = self.config.with_name("replacement.php")
            replacement.write_bytes(b"replacement\n")
            os.chmod(replacement, 0o640)
            os.replace(replacement, self.config)
            named = os.lstat(self.config)
            self.assertNotEqual((before.st_dev, before.st_ino), (named.st_dev, named.st_ino))
            self.assertTrue(stat.S_ISREG(before.st_mode))
        finally:
            source.close()

    def test_inherited_install_survives_overlapping_low_source_fds(self) -> None:
        pid = os.fork()
        if pid == 0:
            try:
                # Force ordinary opens back into the 3..20 range so the source
                # descriptors collide with both fd 7 and the fixed parent fds.
                for fd in range(3, 64):
                    try:
                        os.close(fd)
                    except OSError:
                        pass
                source = self.open_source()
                targets = set(MODULE.INHERITED_DIRECTORY_FDS) | {MODULE.INHERITED_CONFIG_FD}
                if not set(fd for fd, _ in source.directories).intersection(targets):
                    os._exit(71)
                MODULE._install_inherited(source)
                for (_, rule), inherited in zip(
                    source.directories, MODULE.INHERITED_DIRECTORY_FDS, strict=True
                ):
                    if os.readlink(f"/proc/self/fd/{inherited}") != rule.path:
                        os._exit(72)
                if os.readlink(f"/proc/self/fd/{MODULE.INHERITED_CONFIG_FD}") != str(self.config):
                    os._exit(73)
                os._exit(0)
            except BaseException:
                os._exit(70)
        _, status = os.waitpid(pid, 0)
        self.assertTrue(os.WIFEXITED(status))
        self.assertEqual(os.WEXITSTATUS(status), 0)

    def test_accepts_exact_supervisor_flocks_and_marker_descriptors(self) -> None:
        ambient = os.open("/dev/null", os.O_RDONLY | os.O_CLOEXEC)
        high_ambient = MODULE.fcntl.fcntl(
            ambient,
            MODULE.fcntl.F_DUPFD_CLOEXEC,
            256,
        )
        os.close(ambient)
        try:
            self.run_supervisor_case("success")
        finally:
            os.close(high_ambient)

    def test_rejects_a_closed_supervisor_marker_descriptor(self) -> None:
        self.run_supervisor_case("closed", "supervisor_fd_inventory_refused")

    def test_rejects_a_substituted_supervisor_marker_descriptor(self) -> None:
        self.run_supervisor_case("substituted", "supervisor_milepost_descriptor_refused")

    def test_rejects_a_same_inode_reopened_marker_without_inherited_flock(self) -> None:
        self.run_supervisor_case(
            "same-inode-reopened",
            "supervisor_milepost_flock_not_held",
        )

    def test_rejects_a_supervisor_fd_environment_mismatch(self) -> None:
        self.run_supervisor_case("fd-environment", "supervisor_fd_environment_refused")

    def test_rejects_an_extra_supervisor_environment_descriptor(self) -> None:
        self.run_supervisor_case("extra-environment", "supervisor_environment_refused")

    def test_rejects_a_supervisor_common_flag_mismatch(self) -> None:
        self.run_supervisor_case("common-flag", "supervisor_common_flag_refused")

    def test_rejects_a_missing_supervisor_common_key(self) -> None:
        self.run_supervisor_case("missing-common-key", "supervisor_run_id_refused")

    def test_rejects_a_noncanonical_supervisor_run_id(self) -> None:
        self.run_supervisor_case("run-id", "supervisor_run_id_refused")

    def test_rejects_a_supervisor_common_identity_mismatch(self) -> None:
        self.run_supervisor_case("common-identity", "supervisor_app_root_refused")

    def test_rejects_swapped_supervisor_parent_identities(self) -> None:
        self.run_supervisor_case(
            "swapped-parent-identities",
            "supervisor_app_root_refused",
        )

    def test_rejects_forced_equal_supervisor_parent_identities(self) -> None:
        self.run_supervisor_case(
            "forced-equal-parent-identities",
            "supervisor_app_root_refused",
        )

    def test_rejects_a_supervisor_marker_token_mismatch(self) -> None:
        self.run_supervisor_case("token", "supervisor_milepost_owner_changed")

    def test_rejects_a_supervisor_marker_identity_mismatch(self) -> None:
        self.run_supervisor_case(
            "identity",
            "supervisor_milepost_owner_metadata_refused",
        )

    def test_rejects_forged_fdinfo_for_a_different_inode(self) -> None:
        opened_fd = os.open(self.config, os.O_RDONLY | os.O_NOFOLLOW)
        try:
            opened = os.fstat(opened_fd)
            forged = (
                "lock: 1: FLOCK ADVISORY WRITE "
                + str(os.getpid())
                + " "
                + format(os.major(opened.st_dev), "x")
                + ":"
                + format(os.minor(opened.st_dev), "x")
                + ":"
                + str(opened.st_ino + 1)
                + " 0 EOF\n"
            )
            with mock.patch.object(MODULE.Path, "read_text", return_value=forged):
                with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
                    MODULE._prove_descriptor_flock(
                        opened_fd, opened, "forged_fdinfo_refused"
                    )
            self.assertEqual(caught.exception.code, "forged_fdinfo_refused")
        finally:
            os.close(opened_fd)

    def test_operational_sudo_rule_is_exactly_five_hash_bound_ordered_lines(self) -> None:
        fixture = self.sudo_rule_fixture()
        expected = bytes(fixture["rule_raw"])
        lines = expected.decode("ascii").splitlines()
        self.assertEqual(len(lines), 5)
        self.assertEqual(
            [line.rsplit(" ", 1)[1] for line in lines],
            ["plan", "apply", "finalize", "recover", "rollback"],
        )
        self.assertTrue(expected.endswith(b"\n"))
        self.assertEqual(expected.count(b"\n"), 5)
        self.prove_sudo_rule(fixture)

    def test_operational_sudo_rule_rejects_reordered_modes(self) -> None:
        fixture = self.sudo_rule_fixture()
        lines = bytes(fixture["rule_raw"]).splitlines(keepends=True)
        lines[0], lines[1] = lines[1], lines[0]
        rule = Path(fixture["sudo_rule"])
        os.chmod(rule, 0o600)
        rule.write_bytes(b"".join(lines))
        os.chmod(rule, 0o440)
        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
            self.prove_sudo_rule(fixture)
        self.assertEqual(caught.exception.code, "sudo_rule_content_refused")

    def test_operational_sudo_rule_rejects_unapproved_command_variants(self) -> None:
        for variant in ("install-readiness", "extra", "path", "env", "shell"):
            with self.subTest(variant=variant):
                fixture = self.sudo_rule_fixture()
                raw = bytes(fixture["rule_raw"])
                launcher = str(fixture["launcher"]).encode("ascii")
                if variant == "install-readiness":
                    raw = raw.replace(b" plan\n", b" install-readiness\n", 1)
                elif variant == "extra":
                    raw += b"# extra\n"
                elif variant == "path":
                    raw = raw.replace(launcher, b"/tmp/refused-launcher.sh")
                elif variant == "env":
                    raw = raw.replace(b"NOPASSWD:NOSETENV:", b"NOPASSWD:SETENV:")
                elif variant == "shell":
                    raw = raw.replace(launcher, b"/bin/bash " + launcher)
                rule = Path(fixture["sudo_rule"])
                os.chmod(rule, 0o600)
                rule.write_bytes(raw)
                os.chmod(rule, 0o440)
                with self.assertRaises(MODULE.ConfigSourceRefusal):
                    self.prove_sudo_rule(fixture)

    def test_operational_sudo_rule_rejects_launcher_drift(self) -> None:
        fixture = self.sudo_rule_fixture()
        launcher = Path(fixture["launcher"])
        launcher.write_bytes(b"#!/bin/bash -p\nexit 1\n")
        os.chmod(launcher, 0o700)
        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
            self.prove_sudo_rule(fixture)
        self.assertEqual(caught.exception.code, "sudo_rule_launcher_evidence_refused")

    def test_operational_sudo_rule_rejects_wrong_parent_mode(self) -> None:
        fixture = self.sudo_rule_fixture()
        os.chmod(Path(fixture["sudoers_parent"]), 0o755)
        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
            self.prove_sudo_rule(fixture)
        self.assertEqual(caught.exception.code, "sudo_rule_parent_refused")

    def test_operational_sudo_rule_rejects_a_hardlinked_rule(self) -> None:
        fixture = self.sudo_rule_fixture()
        os.link(
            Path(fixture["sudo_rule"]),
            Path(fixture["sudoers_parent"]) / "rule-copy",
        )
        with self.assertRaises(MODULE.ConfigSourceRefusal) as caught:
            self.prove_sudo_rule(fixture)
        self.assertEqual(caught.exception.code, "sudo_rule_file_refused")

    def test_every_operational_mode_reproves_the_sudo_rule(self) -> None:
        observed: list[str] = []
        for mode in MODULE.OPERATION_MODES:
            def refuse(tool_revision, readiness_sha256, selected_mode=mode):
                self.assertEqual(tool_revision, "a" * 40)
                self.assertEqual(readiness_sha256, "b" * 64)
                observed.append(selected_mode)
                raise MODULE.ConfigSourceRefusal("test_stop_after_sudo_proof")

            errors = io.StringIO()
            with mock.patch.object(
                    MODULE, "_prove_operational_sudo_rule", side_effect=refuse), \
                    mock.patch("sys.stderr", errors):
                result = MODULE.main([
                    str(MODULE_PATH), mode, "a" * 40, "b" * 64,
                ])
            self.assertEqual(result, 1)
            self.assertEqual(errors.getvalue(), "refused=test_stop_after_sudo_proof\n")
        self.assertEqual(observed, list(MODULE.OPERATION_MODES))

    def test_install_readiness_reproves_markers_immediately_around_publish(self) -> None:
        source = self.open_source()
        internal_fds = frozenset(
            [fd for fd, _ in source.directories] + [source.config_fd]
        )
        events: list[tuple[str, frozenset[int]]] = []

        def prove(_environment, **kwargs):
            events.append(("prove", kwargs.get("internal_fds", frozenset())))
            return ()

        def production():
            events.append(("source", frozenset()))
            return source

        def build(_source, _revision):
            events.append(("build", frozenset()))
            return b"{}\n"

        def publish(_raw):
            events.append(("publish", frozenset()))
            return "d" * 64

        output = io.StringIO()
        with mock.patch.object(MODULE, "_prove_supervisor_descriptors", side_effect=prove), \
                mock.patch.object(MODULE, "production_source", side_effect=production), \
                mock.patch.object(MODULE, "_build_readiness", side_effect=build), \
                mock.patch.object(MODULE, "_publish_readiness", side_effect=publish), \
                mock.patch("sys.stdout", output):
            result = MODULE.main([
                str(MODULE_PATH), MODULE.READINESS_MODE, "a" * 40,
            ])
        self.assertEqual(result, 0)
        self.assertEqual(events, [
            ("prove", frozenset()),
            ("source", frozenset()),
            ("build", frozenset()),
            ("prove", internal_fds),
            ("publish", frozenset()),
            ("prove", internal_fds),
        ])
        self.assertEqual(
            output.getvalue(),
            '{"result":"readiness-installed","tool_revision":"'
            + "a" * 40
            + '","readiness_sha256":"'
            + "d" * 64
            + '"}\n',
        )


if __name__ == "__main__":
    unittest.main(verbosity=2)
