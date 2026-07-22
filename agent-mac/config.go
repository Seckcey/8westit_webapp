package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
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
// RustDesk provisioning record (slice 7.2). Stored 0600 — RelayKey is the relay's public key;
// RustDeskPass is the verified unattended password (reported to the portal over HTTPS, like Windows).
type state struct {
	AgentUID string `json:"agent_uid"`
	Token    string `json:"token"`

	RelayHost string `json:"relay_host,omitempty"`
	RelayKey  string `json:"relay_key,omitempty"`

	RustDeskPass            string `json:"rustdesk_pass,omitempty"`
	RustDeskProvisionStatus string `json:"rustdesk_provision_status,omitempty"`
	RustDeskProvisionDetail string `json:"rustdesk_provision_detail,omitempty"`
	RustDeskProvisionAt     string `json:"rustdesk_provision_at,omitempty"`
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

// writeJSONAtomic marshals v and writes it via a temp file + rename so a crash mid-write can't leave a
// truncated config/state. mode sets the final permissions (0600 for both files here).
func writeJSONAtomic(path string, v any, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
