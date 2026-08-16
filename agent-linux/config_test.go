package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestUUIDAndTokenContracts(t *testing.T) {
	seen := map[string]bool{}
	for i := 0; i < 100; i++ {
		uuid, err := newUUIDv4()
		if err != nil || !validUUID(uuid) || seen[uuid] {
			t.Fatalf("UUID failure: %q %v", uuid, err)
		}
		seen[uuid] = true
	}
	for _, value := range []string{"", strings.Repeat("a", 63), strings.Repeat("g", 64), strings.Repeat("A", 64)} {
		if validBearerToken(value) {
			t.Fatalf("invalid token accepted: %q", value)
		}
	}
	if !validBearerToken(strings.Repeat("0", 64)) {
		t.Fatal("valid portal token rejected")
	}
}

func TestFileStoreAtomicStateAndStrictJSON(t *testing.T) {
	dir := t.TempDir()
	configPath := filepath.Join(dir, "config.json")
	statePath := filepath.Join(dir, "state.json")
	key := strings.Repeat("1", 64)
	if err := os.WriteFile(configPath, []byte(`{"portal_url":"https://example.test/","enrollment_key":"`+key+`"}`), 0o640); err != nil {
		t.Fatal(err)
	}
	store := newFileStore(configPath, statePath)
	// Native CI is intentionally unprivileged and cannot manufacture a root-owned config. Override only
	// the two config validators; production construction remains pinned to the Linux ownership policy.
	store.validateConfig = validateTestRegularFile
	store.validateOpenConfig = validateTestOpenedRegularFile
	cfg, err := store.loadConfig()
	if err != nil || cfg.PortalURL != "https://example.test" || cfg.EnrollmentKey != key {
		t.Fatalf("config load: %#v %v", cfg, err)
	}
	state := agentState{AgentUID: "12345678-1234-4234-9234-123456789abc", Token: testToken}
	if err := store.saveState(state); err != nil {
		t.Fatal(err)
	}
	loaded, err := store.loadState()
	if err != nil || loaded != state {
		t.Fatalf("state round trip: %#v %v", loaded, err)
	}
	blocked := agentState{AgentUID: state.AgentUID, EnrollmentBlocked: true}
	if err := store.saveState(blocked); err != nil {
		t.Fatal(err)
	}
	loaded, err = store.loadState()
	if err != nil || loaded != blocked {
		t.Fatalf("blocked state round trip: %#v %v", loaded, err)
	}

	if err := os.WriteFile(statePath, []byte(`{"agent_uid":"x","unknown":true}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := store.loadState(); err == nil {
		t.Fatal("unknown state field accepted")
	}
	if err := os.WriteFile(statePath, []byte(`{} {}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := store.loadState(); err == nil {
		t.Fatal("trailing JSON accepted")
	}
}

func validateTestRegularFile(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode()&os.ModeSymlink != 0 {
		return os.ErrPermission
	}
	return nil
}

func validateTestOpenedRegularFile(f *os.File) error {
	info, err := f.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return os.ErrPermission
	}
	return nil
}

func TestProtectedJSONSizeAndSymlinkRefusal(t *testing.T) {
	dir := t.TempDir()
	statePath := filepath.Join(dir, "state.json")
	if err := os.WriteFile(statePath, []byte(strings.Repeat("x", maxProtectedJSONBytes+1)), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := newFileStore("unused", statePath).loadState(); err == nil || !strings.Contains(err.Error(), "exceeds") {
		t.Fatalf("oversize state accepted: %v", err)
	}
	target := filepath.Join(dir, "target.json")
	link := filepath.Join(dir, "link.json")
	_ = os.WriteFile(target, []byte(`{}`), 0o600)
	if err := os.Symlink(target, link); err != nil {
		t.Skipf("symlinks unavailable: %v", err)
	}
	if _, err := newFileStore("unused", link).loadState(); err == nil {
		t.Fatal("symlinked protected state accepted")
	}
}

func TestConfigRejectsInvalidEnrollmentKey(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "config.json")
	_ = os.WriteFile(path, []byte(`{"portal_url":"https://example.test","enrollment_key":"short"}`), 0o640)
	store := newFileStore(path, filepath.Join(dir, "state.json"))
	store.validateConfig = validateTestRegularFile
	store.validateOpenConfig = validateTestOpenedRegularFile
	if _, err := store.loadConfig(); err == nil {
		t.Fatal("invalid enrollment key accepted")
	}
}

func TestProtectedJSONRequiresOpenedDescriptorValidation(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "state.json")
	if err := os.WriteFile(path, []byte(`{}`), 0o600); err != nil {
		t.Fatal(err)
	}
	openedValidatorCalled := false
	err := readProtectedJSON(path, &agentState{}, validateTestRegularFile, func(*os.File) error {
		openedValidatorCalled = true
		return os.ErrPermission
	})
	if !openedValidatorCalled || err == nil {
		t.Fatalf("opened descriptor was not authoritative: called=%v err=%v", openedValidatorCalled, err)
	}
}

func TestLoadStateRemovesOnlyValidatedCrashTemps(t *testing.T) {
	dir := t.TempDir()
	statePath := filepath.Join(dir, "state.json")
	stale := filepath.Join(dir, ".milepost-state-crash")
	unrelated := filepath.Join(dir, "keep.me")
	if err := os.WriteFile(stale, []byte(`{"token":"discard"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(unrelated, []byte("keep"), 0o600); err != nil {
		t.Fatal(err)
	}
	store := newFileStore("unused", statePath)
	if _, err := store.loadState(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Lstat(stale); !os.IsNotExist(err) {
		t.Fatalf("validated crash temp was not removed: %v", err)
	}
	if _, err := os.Lstat(unrelated); err != nil {
		t.Fatalf("unrelated state-directory entry was removed: %v", err)
	}
}

func TestPureOwnershipModePolicy(t *testing.T) {
	if err := validateOwnershipMode(0, 500, 0, 500, 0o640, 0o640); err != nil {
		t.Fatalf("valid config metadata rejected: %v", err)
	}
	for _, tc := range []struct {
		uid, gid uint32
		mode     os.FileMode
	}{{1, 500, 0o640}, {0, 501, 0o640}, {0, 500, 0o600}, {0, 500, 0o644}, {0, 500, os.ModeSetgid | 0o640}} {
		if err := validateOwnershipMode(tc.uid, tc.gid, 0, 500, tc.mode, 0o640); err == nil {
			t.Fatalf("unsafe metadata accepted: %#v", tc)
		}
	}
}
