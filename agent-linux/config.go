package main

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

const maxProtectedJSONBytes = 32 * 1024

var keyRE = regexp.MustCompile(`^[a-fA-F0-9]{64}$`)

type config struct {
	PortalURL     string `json:"portal_url"`
	EnrollmentKey string `json:"enrollment_key"`
}

type agentState struct {
	AgentUID          string `json:"agent_uid"`
	Token             string `json:"token,omitempty"`
	EnrollmentBlocked bool   `json:"enrollment_blocked,omitempty"`
}

type fileStore struct {
	configPath         string
	statePath          string
	validateConfig     func(string) error
	validateState      func(string) error
	validateOpenConfig func(*os.File) error
	validateOpenState  func(*os.File) error
}

func newFileStore(configPath, statePath string) *fileStore {
	return &fileStore{
		configPath: configPath, statePath: statePath,
		validateConfig:     validateProtectedConfig,
		validateState:      validateProtectedState,
		validateOpenConfig: validateOpenedProtectedConfig,
		validateOpenState:  validateOpenedProtectedState,
	}
}

func (s *fileStore) loadConfig() (config, error) {
	var cfg config
	if err := readProtectedJSON(s.configPath, &cfg, s.validateConfig, s.validateOpenConfig); err != nil {
		return cfg, err
	}
	normalized, err := normalizePortalURL(cfg.PortalURL)
	if err != nil {
		return cfg, err
	}
	cfg.PortalURL = normalized
	cfg.EnrollmentKey = strings.TrimSpace(cfg.EnrollmentKey)
	if !keyRE.MatchString(cfg.EnrollmentKey) {
		return cfg, errors.New("config enrollment_key must be exactly 64 hexadecimal characters")
	}
	return cfg, nil
}

func (s *fileStore) loadState() (agentState, error) {
	var st agentState
	if err := s.removeStaleStateTemps(); err != nil {
		return st, err
	}
	err := readProtectedJSON(s.statePath, &st, s.validateState, s.validateOpenState)
	if os.IsNotExist(err) {
		return st, nil
	}
	if err != nil {
		return st, err
	}
	return st, nil
}

// removeStaleStateTemps clears only the exact private temporary-file namespace used by atomic state
// writes. A wrong type/owner/mode or an unreasonable directory size fails closed instead of turning
// cleanup into a broad deletion primitive.
func (s *fileStore) removeStaleStateTemps() error {
	dir := filepath.Dir(s.statePath)
	if err := ensurePrivateDirectory(dir); err != nil {
		return err
	}
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer d.Close()
	inspected := 0
	for {
		names, readErr := d.Readdirnames(128)
		for _, name := range names {
			inspected++
			if inspected > 4096 {
				return errors.New("state directory exceeds bounded cleanup limit")
			}
			if !strings.HasPrefix(name, ".milepost-state-") {
				continue
			}
			path := filepath.Join(dir, name)
			if err := s.validateState(path); err != nil {
				return fmt.Errorf("stale state temporary file refused: %w", err)
			}
			if err := os.Remove(path); err != nil {
				return fmt.Errorf("remove stale state temporary file: %w", err)
			}
		}
		if errors.Is(readErr, io.EOF) {
			return nil
		}
		if readErr != nil {
			return readErr
		}
	}
}

// validateOwnershipMode is the pure ownership/mode policy used by the Linux syscall-backed validators.
// Keeping it free of filesystem calls lets native CI exercise every accepted/refused tuple without root.
func validateOwnershipMode(actualUID, actualGID, expectedUID, expectedGID uint32, actualMode, expectedMode os.FileMode) error {
	const specialModeBits = os.ModeSetuid | os.ModeSetgid | os.ModeSticky
	if actualUID != expectedUID || actualGID != expectedGID || actualMode.Perm() != expectedMode.Perm() || actualMode&specialModeBits != 0 {
		return errors.New("protected file ownership or mode mismatch")
	}
	return nil
}

func (s *fileStore) saveState(st agentState) error {
	return writeProtectedJSONAtomic(s.statePath, st)
}

func normalizePortalURL(raw string) (string, error) {
	trimmed := strings.TrimSpace(raw)
	if raw != trimmed {
		return "", errors.New("portal_url may not have surrounding whitespace")
	}
	raw = trimmed
	if raw == "" || len(raw) > 2048 {
		return "", errors.New("portal_url is missing or too long")
	}
	for _, r := range raw {
		if r < 0x21 || r == 0x7f {
			return "", errors.New("portal_url contains whitespace or control characters")
		}
	}
	u, err := url.Parse(raw)
	if err != nil || !u.IsAbs() || !strings.EqualFold(u.Scheme, "https") || u.Host == "" {
		return "", errors.New("portal_url must be an absolute https URL")
	}
	if u.User != nil || u.RawQuery != "" || u.Fragment != "" || u.Opaque != "" {
		return "", errors.New("portal_url may not contain credentials, a query, or a fragment")
	}
	if strings.Contains(u.Path, "..") || strings.Contains(u.EscapedPath(), "%2e") || strings.Contains(u.EscapedPath(), "%2E") {
		return "", errors.New("portal_url path may not contain traversal segments")
	}
	u.Scheme = "https"
	u.Path = strings.TrimRight(u.Path, "/")
	u.RawPath = ""
	return u.String(), nil
}

func readProtectedJSON(path string, dst any, validatePath func(string) error, validateOpen func(*os.File) error) error {
	if err := validatePath(path); err != nil {
		return err
	}
	f, err := openProtectedFile(path)
	if err != nil {
		return err
	}
	defer f.Close()
	// The path may have changed after Lstat. Treat metadata from the exact O_NOFOLLOW descriptor
	// as authoritative before consuming any protected JSON.
	if err := validateOpen(f); err != nil {
		return err
	}
	r := io.LimitReader(f, maxProtectedJSONBytes+1)
	b, err := io.ReadAll(r)
	if err != nil {
		return err
	}
	if len(b) > maxProtectedJSONBytes {
		return fmt.Errorf("%s exceeds %d bytes", filepath.Base(path), maxProtectedJSONBytes)
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(dst); err != nil {
		return fmt.Errorf("decode %s: %w", filepath.Base(path), err)
	}
	if dec.Decode(&struct{}{}) != io.EOF {
		return fmt.Errorf("decode %s: trailing data", filepath.Base(path))
	}
	return nil
}

func writeProtectedJSONAtomic(path string, value any) error {
	dir := filepath.Dir(path)
	if err := ensurePrivateDirectory(dir); err != nil {
		return err
	}
	b, err := json.MarshalIndent(value, "", "  ")
	if err != nil {
		return err
	}
	b = append(b, '\n')
	if len(b) > maxProtectedJSONBytes {
		return errors.New("protected state exceeds size limit")
	}
	tmp, err := os.CreateTemp(dir, ".milepost-state-")
	if err != nil {
		return err
	}
	tmpPath := tmp.Name()
	ok := false
	defer func() {
		_ = tmp.Close()
		if !ok {
			_ = os.Remove(tmpPath)
		}
	}()
	if err := tmp.Chmod(0o600); err != nil {
		return err
	}
	if _, err := tmp.Write(b); err != nil {
		return err
	}
	if err := tmp.Sync(); err != nil {
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmpPath, path); err != nil {
		return err
	}
	ok = true
	return syncDirectory(dir)
}
