package main

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"sort"
	"strings"
)

// Base directory for agent config + state. The installer writes here as root; the daemon runs as root.
// Overridable via MP_AGENT_DIR for testing / non-root dry runs.
const defaultBaseDir = "/Library/Application Support/8WestIT/Agent"

func baseDir() string {
	if d := strings.TrimSpace(os.Getenv("MP_AGENT_DIR")); d != "" {
		return d
	}
	return defaultBaseDir
}

func configPath() string { return filepath.Join(baseDir(), "config.json") }
func statePath() string  { return filepath.Join(baseDir(), "state.json") }

// config is installer-written: the portal base URL and the pre-shared enrollment key. The key is retained
// (root-only, 0600) so the agent can re-enroll and re-attach the same agent row if its bearer token is ever
// lost or invalidated — the same resilience the Windows agent has from its stored key.
type config struct {
	PortalURL     string `json:"portal_url"`
	EnrollmentKey string `json:"enrollment_key,omitempty"`
}

// state is agent-written: the self-generated UUID, the bearer token issued by enroll, and the
// RustDesk provisioning record. Stored 0600 — RelayKey is the relay's public key;
// RustDeskPass exists only so 0.3.0 can decode and remove the retired plaintext field from older state.
// It is never transmitted or treated as readiness proof.
type state struct {
	AgentUID string `json:"agent_uid"`
	Token    string `json:"token"`

	RelayHost string `json:"relay_host,omitempty"`
	RelayKey  string `json:"relay_key,omitempty"`

	RustDeskPass            string `json:"rustdesk_pass,omitempty"`
	RustDeskProvisionStatus string `json:"rustdesk_provision_status,omitempty"`
	RustDeskProvisionDetail string `json:"rustdesk_provision_detail,omitempty"`
	RustDeskProvisionAt     string `json:"rustdesk_provision_at,omitempty"`
	RustDeskManagedUID      int    `json:"rustdesk_managed_uid,omitempty"`  // 0.3.0 prerelease migration only
	RustDeskManagedUIDs     []int  `json:"rustdesk_managed_uids,omitempty"` // durable cleanup ownership; never pruned
	RustDeskActiveUIDs      []int  `json:"rustdesk_active_uids,omitempty"`  // possibly loaded jobs; pruned only after verified absence
	RustDeskUIDLedger       int    `json:"rustdesk_uid_ledger,omitempty"`

	// Mac 0.6.0 managed unattended credential. The password itself is never persisted: only a
	// fingerprint of RustDesk's stored credential, the serving UID it belongs to, and the one-way
	// digest the portal must echo back (see rustdesk_credential.go).
	RustDeskCredentialUID         int    `json:"rustdesk_credential_uid,omitempty"`
	RustDeskCredentialFingerprint string `json:"rustdesk_credential_fingerprint,omitempty"`
	RustDeskCredentialDigest      string `json:"rustdesk_credential_digest,omitempty"`
	RustDeskCredentialAppliedAt   string `json:"rustdesk_credential_applied_at,omitempty"`
	RustDeskCredentialAttemptAt   string `json:"rustdesk_credential_attempt_at,omitempty"`
	RustDeskCredentialStatus      string `json:"rustdesk_credential_status,omitempty"`
	RustDeskCredentialDetail      string `json:"rustdesk_credential_detail,omitempty"`
	RustDeskCredentialAt          string `json:"rustdesk_credential_at,omitempty"`
	// A portal acknowledgement that does not match asks for a fresh password. In memory only.
	RustDeskCredentialRotate bool `json:"-"`
}

const (
	maxRustDeskManagedUIDs = 16
	rustDeskUIDLedgerV2    = 2
)

func normalizeRustDeskManagedUIDs(ids []int) ([]int, error) {
	seen := map[int]bool{}
	out := make([]int, 0, len(ids))
	for _, uid := range ids {
		if uid <= 0 {
			return nil, errors.New("invalid managed RustDesk UID")
		}
		if !seen[uid] {
			seen[uid] = true
			out = append(out, uid)
		}
	}
	if len(out) > maxRustDeskManagedUIDs {
		return nil, errors.New("managed RustDesk UID set exceeds bound")
	}
	sort.Ints(out)
	return out, nil
}

func sameUIDs(left, right []int) bool {
	if len(left) != len(right) {
		return false
	}
	for index := range left {
		if left[index] != right[index] {
			return false
		}
	}
	return true
}

// migrateRustDeskUIDLedger separates durable cleanup ownership from the smaller set of jobs that
// may still be loaded. A prerelease state had only one managed list, so the conservative one-time
// migration treats every old entry as both owned and possibly active. Once v2 is persisted, a
// successfully retired UID leaves the active list but intentionally remains cleanup-owned.
func migrateRustDeskUIDLedger(st *state) (bool, error) {
	managedInput := append([]int(nil), st.RustDeskManagedUIDs...)
	if st.RustDeskManagedUID > 0 {
		managedInput = append(managedInput, st.RustDeskManagedUID)
	}
	managed, err := normalizeRustDeskManagedUIDs(managedInput)
	if err != nil {
		return false, err
	}
	activeInput := append([]int(nil), st.RustDeskActiveUIDs...)
	if st.RustDeskUIDLedger < rustDeskUIDLedgerV2 {
		activeInput = append(activeInput, managed...)
	}
	active, err := normalizeRustDeskManagedUIDs(activeInput)
	if err != nil {
		return false, err
	}
	owned := make(map[int]bool, len(managed))
	for _, uid := range managed {
		owned[uid] = true
	}
	for _, uid := range active {
		if !owned[uid] {
			return false, errors.New("active RustDesk UID lacks cleanup ownership")
		}
	}
	changed := st.RustDeskManagedUID != 0 || st.RustDeskUIDLedger != rustDeskUIDLedgerV2 ||
		!sameUIDs(managed, st.RustDeskManagedUIDs) || !sameUIDs(active, st.RustDeskActiveUIDs)
	st.RustDeskManagedUID = 0
	st.RustDeskManagedUIDs = managed
	st.RustDeskActiveUIDs = active
	st.RustDeskUIDLedger = rustDeskUIDLedgerV2
	return changed, nil
}

func addRustDeskManagedUID(st *state, uid int) (bool, error) {
	changed, err := migrateRustDeskUIDLedger(st)
	if err != nil {
		return false, err
	}
	if uid <= 0 {
		return changed, nil
	}
	next, err := normalizeRustDeskManagedUIDs(append(append([]int(nil), st.RustDeskManagedUIDs...), uid))
	if err != nil {
		return false, err
	}
	if !sameUIDs(next, st.RustDeskManagedUIDs) {
		st.RustDeskManagedUIDs = next
		changed = true
	}
	return changed, nil
}

func addRustDeskActiveUID(st *state, uid int) (bool, error) {
	changed, err := addRustDeskManagedUID(st, uid)
	if err != nil || uid <= 0 {
		return changed, err
	}
	next, err := normalizeRustDeskManagedUIDs(append(append([]int(nil), st.RustDeskActiveUIDs...), uid))
	if err != nil {
		return false, err
	}
	if !sameUIDs(next, st.RustDeskActiveUIDs) {
		st.RustDeskActiveUIDs = next
		changed = true
	}
	return changed, nil
}

func loadConfig() (config, error) {
	var c config
	b, err := os.ReadFile(configPath())
	if err != nil {
		return c, err
	}
	if err := json.Unmarshal(b, &c); err != nil {
		return c, err
	}
	c.PortalURL = strings.TrimRight(strings.TrimSpace(c.PortalURL), "/")
	if c.PortalURL == "" {
		return c, errors.New("config.json has no portal_url")
	}
	if !strings.HasPrefix(strings.ToLower(c.PortalURL), "https://") {
		return c, errors.New("portal_url must be https://")
	}
	c.EnrollmentKey = strings.TrimSpace(c.EnrollmentKey)
	return c, nil
}

// saveConfig writes config.json atomically at 0600 (it may still hold the enrollment key).
func saveConfig(c config) error { return writeJSONAtomic(configPath(), c, 0o600) }

func loadState() (state, error) {
	var s state
	b, err := os.ReadFile(statePath())
	if err != nil {
		if os.IsNotExist(err) {
			return s, nil // not yet enrolled — empty state is fine
		}
		return s, err
	}
	if err := json.Unmarshal(b, &s); err != nil {
		return s, err
	}
	return s, nil
}

// saveState writes state.json atomically at 0600 (it holds the bearer token).
func saveState(s state) error { return writeJSONAtomic(statePath(), s, 0o600) }

// loadRustDeskCleanupUIDs is the uninstaller's bounded parser for the durable ownership ledger.
// It accepts both the prerelease scalar and the current array, but no malformed/oversized state.
func loadRustDeskCleanupUIDs(ctx context.Context) ([]int, error) {
	b, exists, err := rdReadBoundedRegular(ctx, statePath(), 64*1024)
	if err != nil || !exists {
		return nil, err
	}
	var st state
	if err := json.Unmarshal(b, &st); err != nil {
		return nil, err
	}
	if _, err := addRustDeskManagedUID(&st, 0); err != nil {
		return nil, err
	}
	return append([]int(nil), st.RustDeskManagedUIDs...), nil
}

// writeJSONAtomic marshals v and writes it via a temp file + rename so a crash mid-write can't leave a
// truncated config/state. mode sets the final permissions (0600 for both files here).
func writeJSONAtomic(path string, v any, mode os.FileMode) error {
	b, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	uid, gid := rdRootOwnership()
	return rdAtomicWriteRegular(path, b, mode, uid, gid)
}
