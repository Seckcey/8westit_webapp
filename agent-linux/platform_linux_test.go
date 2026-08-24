//go:build linux

package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestNativeStateOwnershipAndNoFollow(t *testing.T) {
	dir := t.TempDir()
	state := filepath.Join(dir, "state.json")
	if err := os.WriteFile(state, []byte(`{}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := validateProtectedState(state); err != nil {
		t.Fatalf("service-owned 0600 state rejected: %v", err)
	}
	openedState, err := openProtectedFile(state)
	if err != nil {
		t.Fatal(err)
	}
	if err := validateOpenedProtectedState(openedState); err != nil {
		_ = openedState.Close()
		t.Fatalf("opened service-owned state rejected: %v", err)
	}
	if err := openedState.Close(); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(state, 0o640); err != nil {
		t.Fatal(err)
	}
	wrongMode, err := openProtectedFile(state)
	if err != nil {
		t.Fatal(err)
	}
	if err := validateOpenedProtectedState(wrongMode); err == nil {
		_ = wrongMode.Close()
		t.Fatal("opened group-readable state accepted")
	}
	if err := wrongMode.Close(); err != nil {
		t.Fatal(err)
	}
	if err := validateProtectedState(state); err == nil {
		t.Fatal("group-readable state accepted")
	}
	if err := os.Chmod(state, 0o600); err != nil {
		t.Fatal(err)
	}
	hardlink := filepath.Join(dir, "state-hardlink.json")
	if err := os.Link(state, hardlink); err != nil {
		t.Fatal(err)
	}
	if err := validateProtectedState(state); err == nil {
		t.Fatal("multiply linked state accepted")
	}
	if err := os.Remove(hardlink); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(dir, "state-link.json")
	if err := os.Symlink(state, link); err != nil {
		t.Fatal(err)
	}
	if _, err := openProtectedFile(link); err == nil {
		t.Fatal("O_NOFOLLOW open accepted a symlink")
	}
	if err := validateProtectedConfig(state); err == nil && os.Geteuid() != 0 {
		t.Fatal("unprivileged-owned file accepted as root-owned config")
	}
}

func TestNativeLockRejectsHardlinks(t *testing.T) {
	dir := t.TempDir()
	lockPath := filepath.Join(dir, "agent.lock")
	if err := os.WriteFile(lockPath, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Link(lockPath, filepath.Join(dir, "lock-alias")); err != nil {
		t.Fatal(err)
	}
	if _, err := acquireProcessLock(lockPath); err == nil {
		t.Fatal("multiply linked process lock accepted")
	}
}
