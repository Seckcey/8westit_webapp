//go:build linux

package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
	"testing"
)

func TestOperationLockFailureDistinguishesContention(t *testing.T) {
	busy := operationLockFailure(syscall.EWOULDBLOCK)
	if busy.ExitCode != 75 || busy.Output != "another privileged operation is active" {
		t.Fatalf("unexpected contention response: %+v", busy)
	}
	for _, err := range []error{errors.New("unsafe operation lock"), syscall.EACCES} {
		failure := operationLockFailure(err)
		if failure.ExitCode != 70 || failure.Output == busy.Output {
			t.Fatalf("unsafe lock reported as contention: %+v", failure)
		}
	}
}

func TestPrepareRuntimeDirectory(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("requires root in an isolated test environment")
	}
	const agentGID = 12345
	for _, initialGID := range []int{0, agentGID} {
		dir := t.TempDir()
		if err := os.Chmod(dir, 0o750); err != nil {
			t.Fatal(err)
		}
		if err := os.Chown(dir, 0, initialGID); err != nil {
			t.Fatal(err)
		}
		if err := prepareRuntimeDirectory(dir, agentGID); err != nil {
			t.Fatal(err)
		}
		info, err := os.Stat(dir)
		if err != nil {
			t.Fatal(err)
		}
		st := info.Sys().(*syscall.Stat_t)
		if st.Uid != 0 || st.Gid != agentGID || info.Mode().Perm() != 0o750 {
			t.Fatalf("unsafe resulting ownership: uid=%d gid=%d mode=%o", st.Uid, st.Gid, info.Mode().Perm())
		}
		if os.Getegid() != 0 {
			t.Fatal("helper lost root primary group")
		}
		journalDir := t.TempDir()
		if err := os.Chmod(journalDir, 0o700); err != nil {
			t.Fatal(err)
		}
		journal := filepath.Join(journalDir, "journal.json")
		if err := writeRootJSONAtomic(journal, map[string]string{"phase": "fixture"}); err != nil {
			t.Fatal(err)
		}
		var recovered map[string]string
		if err := readRootJSON(journal, &recovered); err != nil || recovered["phase"] != "fixture" {
			t.Fatalf("root-owned journal did not round-trip: %v", err)
		}
		group, err := exec.Command("/usr/bin/id", "-g").Output()
		if err != nil || string(group) != "0\n" {
			t.Fatalf("privileged child group = %q, error = %v", group, err)
		}
	}
}

func TestPrepareRuntimeDirectoryRejectsUnsafe(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("requires root in an isolated test environment")
	}
	for _, tc := range []struct {
		name     string
		uid, gid int
		mode     os.FileMode
	}{
		{"non-root owner", 12346, 0, 0o750},
		{"unrelated group", 0, 12346, 0o750},
		{"group writable", 0, 0, 0o770},
		{"world accessible", 0, 0, 0o755},
		{"special bits", 0, 0, os.ModeSetgid | 0o750},
	} {
		t.Run(tc.name, func(t *testing.T) {
			dir := t.TempDir()
			if err := os.Chown(dir, tc.uid, tc.gid); err != nil {
				t.Fatal(err)
			}
			if err := os.Chmod(dir, tc.mode); err != nil {
				t.Fatal(err)
			}
			if err := prepareRuntimeDirectory(dir, 12345); err == nil {
				t.Fatal("accepted unsafe directory")
			}
			info, err := os.Stat(dir)
			if err != nil {
				t.Fatal(err)
			}
			st := info.Sys().(*syscall.Stat_t)
			if int(st.Uid) != tc.uid || int(st.Gid) != tc.gid {
				t.Fatal("changed rejected directory ownership")
			}
		})
	}
	root := t.TempDir()
	link := filepath.Join(root, "link")
	if err := os.Symlink(root, link); err != nil {
		t.Fatal(err)
	}
	if err := prepareRuntimeDirectory(link, 12345); err == nil {
		t.Fatal("accepted symlink")
	}
	if err := prepareRuntimeDirectory(filepath.Join(root, "missing"), 12345); err == nil {
		t.Fatal("accepted missing directory")
	}
}
