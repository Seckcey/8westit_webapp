package main

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"log"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

const (
	updateTransactionSchema = "milepost.native_update_transaction.v1"
	updateReceiptSchema     = "milepost.native_update_heartbeat.v1"
	updateOutcomeSchema     = "milepost.native_update_outcome.v1"
	updateRoot              = "/Library/Application Support/Milepost/updates"
	updateWatchdogBinary    = "/Library/Application Support/8WestIT/AgentRuntime/milepost-agent-watchdog"
	updateWatchdogPlist     = "/Library/LaunchDaemons/com.8westit.agent-update-watchdog.plist"
	updateAgentPlist        = "/Library/LaunchDaemons/com.8westit.agent.plist"
	updateLiveBinary        = "/Library/Application Support/8WestIT/AgentRuntime/milepost-agent"
)

type updateTransaction struct {
	Schema          string `json:"schema"`
	Nonce           string `json:"nonce"`
	JobID           int64  `json:"job_id"`
	ExpectedVersion string `json:"expected_version"`
	ExpectedSHA256  string `json:"expected_sha256"`
	PriorSHA256     string `json:"prior_sha256,omitempty"`
	ManifestB64     string `json:"manifest_b64"`
	SignatureB64    string `json:"signature_b64"`
	Phase           string `json:"phase"`
	Armed           bool   `json:"armed"`
	RestartIssued   bool   `json:"restart_issued"`
	NotBefore       int64  `json:"not_before"`
	Deadline        int64  `json:"deadline,omitempty"`
	LastError       string `json:"last_error,omitempty"`
}

type updateHeartbeatReceipt struct {
	Schema     string `json:"schema"`
	Nonce      string `json:"nonce"`
	Version    string `json:"version"`
	RecordedAt int64  `json:"recorded_at"`
}
type updateOutcome struct {
	Schema     string `json:"schema"`
	Nonce      string `json:"nonce"`
	JobID      int64  `json:"job_id"`
	Status     string `json:"status"`
	ExitCode   int    `json:"exit_code"`
	Output     string `json:"output"`
	Version    string `json:"version"`
	FinishedAt int64  `json:"finished_at"`
}

type updatePaths struct{ Root, Transaction, Candidate, Receipt, Outcome, Live, Backup, AgentPlist string }

func productionUpdatePaths(nonce string) updatePaths {
	return updatePaths{Root: updateRoot, Transaction: filepath.Join(updateRoot, "transaction.json"), Candidate: filepath.Join(updateRoot, "milepost-agent.update"), Receipt: filepath.Join(updateRoot, "heartbeat-receipt.json"), Outcome: filepath.Join(updateRoot, "outcome.json"), Live: updateLiveBinary, Backup: filepath.Join(updateRoot, "backups", "milepost-agent-"+nonce), AgentPlist: updateAgentPlist}
}

type updateWatchdogHooks struct {
	Now              func() time.Time
	Restart          func() error
	ValidateRootFile func(string, os.FileMode) error
	Verify           func(string, string, time.Time) (nativeReleaseManifest, error)
	Copy             func(string, string, os.FileMode) error
	LiveVersion      func(string) (string, error)
}

func productionWatchdogHooks() updateWatchdogHooks {
	return updateWatchdogHooks{Now: time.Now, Restart: restartMacAgent, ValidateRootFile: platformValidateRootManagedFile,
		Verify: nativeUpdateKeyReader(loadNativeUpdateKey).verifyNativeManifestEnvelope, Copy: copyFileAtomic, LiveVersion: readMacAgentVersion}
}

func newUpdateNonce() (string, error) {
	b := make([]byte, 16)
	if _, e := rand.Read(b); e != nil {
		return "", e
	}
	return hex.EncodeToString(b), nil
}

func createUpdateTransaction(tx updateTransaction) error {
	if !validUpdateNonce(tx.Nonce) || tx.JobID <= 0 {
		return fmt.Errorf("invalid update transaction")
	}
	paths := productionUpdatePaths(tx.Nonce)
	if err := os.MkdirAll(filepath.Join(paths.Root, "backups"), 0700); err != nil {
		return err
	}
	if _, err := os.Stat(paths.Transaction); err == nil {
		return fmt.Errorf("another update transaction is active")
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return writeJSONAtomic(paths.Transaction, tx, 0600)
}

func armUpdateTransaction(nonce string, jobID int64) error {
	if !validUpdateNonce(nonce) || jobID <= 0 {
		return fmt.Errorf("invalid update handoff")
	}
	paths := productionUpdatePaths(nonce)
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err != nil {
		return err
	}
	if tx.Nonce != nonce || tx.JobID != jobID {
		return fmt.Errorf("update transaction mismatch")
	}
	if tx.Phase != "staged" {
		return nil
	}
	tx.Armed = true
	return writeJSONAtomic(paths.Transaction, *tx, 0600)
}

func cancelUnarmedUpdateTransaction(nonce string, jobID int64) error {
	paths := productionUpdatePaths(nonce)
	tx, err := loadUpdateTransaction(paths.Transaction)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if tx.Nonce != nonce || tx.JobID != jobID || tx.Armed {
		return fmt.Errorf("update transaction cannot be canceled")
	}
	if err := os.Remove(paths.Candidate); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return os.Remove(paths.Transaction)
}

func cancelUnarmedUpdateForJob(jobID int64) {
	paths := productionUpdatePaths("")
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err == nil && tx.JobID == jobID && !tx.Armed {
		_ = cancelUnarmedUpdateTransaction(tx.Nonce, jobID)
	}
}

func loadUpdateOutcome(nonce string, jobID int64) (*updateOutcome, error) {
	if !validUpdateNonce(nonce) {
		return nil, fmt.Errorf("invalid update nonce")
	}
	b, err := os.ReadFile(productionUpdatePaths(nonce).Outcome)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out updateOutcome
	if err := decodeClosedJSON(b, &out); err != nil {
		return nil, err
	}
	if out.Schema != updateOutcomeSchema || out.Nonce != nonce || out.JobID != jobID || (out.Status != "done" && out.Status != "error") {
		return nil, fmt.Errorf("invalid update outcome")
	}
	return &out, nil
}

func recordUpgradeHeartbeatSuccess() {
	paths := productionUpdatePaths("")
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err != nil || !tx.Armed || tx.Phase != "awaiting_heartbeat" || tx.ExpectedVersion != agentVersion {
		return
	}
	receipt := updateHeartbeatReceipt{Schema: updateReceiptSchema, Nonce: tx.Nonce, Version: agentVersion, RecordedAt: time.Now().Unix()}
	if err := writeJSONAtomic(paths.Receipt, receipt, 0600); err != nil {
		log.Printf("update heartbeat receipt: %v", err)
	}
}

func runUpdateWatchdog() error {
	lock, err := acquireUpdateLock()
	if err != nil {
		return err
	}
	defer lock.Close()
	paths := productionUpdatePaths("")
	return runUpdateWatchdogOnce(paths, productionWatchdogHooks())
}

func runUpdateWatchdogOnce(paths updatePaths, h updateWatchdogHooks) error {
	tx, err := loadUpdateTransaction(paths.Transaction)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	if !tx.Armed || h.Now().Unix() < tx.NotBefore {
		return nil
	}
	paths.Backup = filepath.Join(paths.Root, "backups", "milepost-agent-"+tx.Nonce)
	for steps := 0; steps < 6; steps++ {
		switch tx.Phase {
		case "staged":
			manifest, err := validateTransactionCandidate(paths, *tx, h)
			if err != nil {
				return finishUpdateFailure(paths, tx, h, "Candidate verification failed: "+err.Error(), false)
			}
			liveVersion, err := h.LiveVersion(paths.Live)
			if err != nil || compareVersions(manifest.Version, liveVersion) <= 0 {
				return finishUpdateFailure(paths, tx, h, "Candidate is not newer than the installed agent.", false)
			}
			tx.ExpectedVersion = manifest.Version
			tx.ExpectedSHA256 = manifest.SHA256
			prior, err := fileSHA256(paths.Live)
			if err != nil {
				return finishUpdateFailure(paths, tx, h, "Current agent backup failed: "+err.Error(), false)
			}
			tx.PriorSHA256 = prior
			if err := h.Copy(paths.Live, paths.Backup, 0755); err != nil {
				return finishUpdateFailure(paths, tx, h, "Current agent backup failed: "+err.Error(), false)
			}
			tx.Phase = "backup_ready"
			if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
				return err
			}
		case "backup_ready", "replacing":
			tx.Phase = "replacing"
			if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
				return err
			}
			if _, err := validateTransactionCandidate(paths, *tx, h); err != nil {
				return startRollback(paths, tx, h, "Candidate changed before replacement: "+err.Error())
			}
			if err := h.Copy(paths.Candidate, paths.Live, 0755); err != nil {
				return startRollback(paths, tx, h, "Atomic replacement failed: "+err.Error())
			}
			tx.Phase = "candidate_installed"
			if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
				return err
			}
		case "candidate_installed":
			tx.Phase = "awaiting_heartbeat"
			tx.Deadline = h.Now().Add(3 * time.Minute).Unix()
			tx.RestartIssued = false
			if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
				return err
			}
		case "awaiting_heartbeat":
			if !tx.RestartIssued {
				if err := h.Restart(); err != nil {
					return startRollback(paths, tx, h, "Candidate restart failed: "+err.Error())
				}
				tx.RestartIssued = true
				if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
					return err
				}
				return nil
			}
			ready, err := validUpdateHeartbeat(paths, *tx, h)
			if err == nil && ready {
				return finishUpdateSuccess(paths, tx, h)
			}
			if h.Now().Unix() < tx.Deadline {
				return nil
			}
			return startRollback(paths, tx, h, "Candidate did not produce a bound authenticated heartbeat before timeout.")
		case "rollback_pending", "rollback_failed":
			return performRollback(paths, tx, h)
		case "complete":
			if updateOutcomePresent(paths, *tx) {
				return nil
			}
			return writeUpdateOutcome(paths, *tx, h, "done", 0, "Updated to macOS agent "+tx.ExpectedVersion+" after a bound authenticated heartbeat.")
		case "rolled_back":
			if updateOutcomePresent(paths, *tx) {
				return nil
			}
			return writeUpdateOutcome(paths, *tx, h, "error", 70, "Update rolled back: "+tx.LastError)
		case "failed":
			if updateOutcomePresent(paths, *tx) {
				return nil
			}
			return writeUpdateOutcome(paths, *tx, h, "error", 69, tx.LastError)
		default:
			return fmt.Errorf("unknown update transaction phase")
		}
	}
	return fmt.Errorf("update watchdog transition limit reached")
}

func validateTransactionCandidate(paths updatePaths, tx updateTransaction, h updateWatchdogHooks) (nativeReleaseManifest, error) {
	if !validUpdateNonce(tx.Nonce) || tx.JobID <= 0 {
		return nativeReleaseManifest{}, fmt.Errorf("transaction identity invalid")
	}
	m, err := h.Verify(tx.ManifestB64, tx.SignatureB64, h.Now())
	if err != nil {
		return m, err
	}
	if m.Version != tx.ExpectedVersion || m.SHA256 != tx.ExpectedSHA256 {
		return m, fmt.Errorf("transaction release mismatch")
	}
	if h.ValidateRootFile != nil {
		if err := h.ValidateRootFile(paths.Candidate, 0755); err != nil {
			return m, err
		}
	}
	b, err := os.ReadFile(paths.Candidate)
	if err != nil {
		return m, err
	}
	sum := sha256.Sum256(b)
	if int64(len(b)) != m.SizeBytes || hex.EncodeToString(sum[:]) != m.SHA256 || !machOMatchesArchitecture(b, m.Architecture) {
		return m, fmt.Errorf("candidate bytes invalid")
	}
	return m, nil
}

func validUpdateHeartbeat(paths updatePaths, tx updateTransaction, h updateWatchdogHooks) (bool, error) {
	b, err := os.ReadFile(paths.Receipt)
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	var r updateHeartbeatReceipt
	if err := decodeClosedJSON(b, &r); err != nil {
		return false, err
	}
	if r.Schema != updateReceiptSchema || r.Nonce != tx.Nonce || r.Version != tx.ExpectedVersion || r.RecordedAt < tx.NotBefore || r.RecordedAt > tx.Deadline || r.RecordedAt > h.Now().Unix()+300 {
		return false, fmt.Errorf("heartbeat receipt mismatch")
	}
	sum, err := fileSHA256(paths.Live)
	return err == nil && sum == tx.ExpectedSHA256, err
}

func startRollback(paths updatePaths, tx *updateTransaction, h updateWatchdogHooks, reason string) error {
	tx.Phase = "rollback_pending"
	tx.LastError = reason
	if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
		return err
	}
	return performRollback(paths, tx, h)
}
func performRollback(paths updatePaths, tx *updateTransaction, h updateWatchdogHooks) error {
	if h.ValidateRootFile != nil {
		if err := h.ValidateRootFile(paths.Backup, 0755); err != nil {
			return recordRollbackFailure(paths, tx, h, "Rollback backup invalid: "+err.Error())
		}
	}
	sum, err := fileSHA256(paths.Backup)
	if err != nil || sum != tx.PriorSHA256 {
		return recordRollbackFailure(paths, tx, h, "Rollback backup hash mismatch.")
	}
	if err := h.Copy(paths.Backup, paths.Live, 0755); err != nil {
		return recordRollbackFailure(paths, tx, h, "Rollback replacement failed: "+err.Error())
	}
	if err := h.Restart(); err != nil {
		return recordRollbackFailure(paths, tx, h, "Prior agent restart failed: "+err.Error())
	}
	tx.Phase = "rolled_back"
	if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
		return err
	}
	return writeUpdateOutcome(paths, *tx, h, "error", 70, "Update rolled back: "+tx.LastError)
}
func recordRollbackFailure(paths updatePaths, tx *updateTransaction, h updateWatchdogHooks, reason string) error {
	tx.Phase = "rollback_failed"
	tx.LastError = reason
	if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
		return err
	}
	_ = writeUpdateOutcome(paths, *tx, h, "error", 74, "Update rollback failed and the watchdog will retry: "+reason)
	return fmt.Errorf("%s", reason)
}
func finishUpdateFailure(paths updatePaths, tx *updateTransaction, h updateWatchdogHooks, reason string, rollback bool) error {
	if rollback {
		return startRollback(paths, tx, h, reason)
	}
	tx.Phase = "failed"
	tx.LastError = reason
	if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
		return err
	}
	return writeUpdateOutcome(paths, *tx, h, "error", 69, reason)
}

func updateOutcomePresent(paths updatePaths, tx updateTransaction) bool {
	b, err := os.ReadFile(paths.Outcome)
	if err != nil {
		return false
	}
	var out updateOutcome
	return decodeClosedJSON(b, &out) == nil && out.Schema == updateOutcomeSchema && out.Nonce == tx.Nonce && out.JobID == tx.JobID
}
func finishUpdateSuccess(paths updatePaths, tx *updateTransaction, h updateWatchdogHooks) error {
	tx.Phase = "complete"
	tx.LastError = ""
	if err := writeJSONAtomic(paths.Transaction, *tx, 0600); err != nil {
		return err
	}
	return writeUpdateOutcome(paths, *tx, h, "done", 0, "Updated to macOS agent "+tx.ExpectedVersion+" after a bound authenticated heartbeat.")
}
func writeUpdateOutcome(paths updatePaths, tx updateTransaction, h updateWatchdogHooks, status string, exit int, output string) error {
	return writeJSONAtomic(paths.Outcome, updateOutcome{Schema: updateOutcomeSchema, Nonce: tx.Nonce, JobID: tx.JobID, Status: status, ExitCode: exit, Output: boundedOutput(output), Version: tx.ExpectedVersion, FinishedAt: h.Now().Unix()}, 0600)
}

func loadUpdateTransaction(path string) (*updateTransaction, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	var tx updateTransaction
	if err := decodeClosedJSON(b, &tx); err != nil {
		return nil, err
	}
	if tx.Schema != updateTransactionSchema || !validUpdateNonce(tx.Nonce) || tx.JobID <= 0 {
		return nil, fmt.Errorf("invalid update transaction")
	}
	return &tx, nil
}
func validUpdateNonce(s string) bool {
	if len(s) != 32 {
		return false
	}
	_, err := hex.DecodeString(s)
	return err == nil
}
func fileSHA256(path string) (string, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:]), nil
}
func copyFileAtomic(src, dst string, mode os.FileMode) error {
	b, err := os.ReadFile(src)
	if err != nil {
		return err
	}
	return writeFileAtomic(dst, b, mode)
}
func restartMacAgent() error {
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	_ = exec.CommandContext(ctx, "/bin/launchctl", "bootout", "system", updateAgentPlist).Run()
	cmd := exec.CommandContext(ctx, "/bin/launchctl", "bootstrap", "system", updateAgentPlist)
	out, err := cmd.CombinedOutput()
	if err != nil {
		return fmt.Errorf("launchctl bootstrap failed: %s", strings.TrimSpace(string(out)))
	}
	return nil
}

func readMacAgentVersion(path string) (string, error) {
	if err := platformValidateRootManagedFile(path, 0755); err != nil {
		return "", err
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, path, "-version").Output()
	if err != nil || len(out) > 128 {
		return "", fmt.Errorf("installed agent version unavailable")
	}
	prefix := "milepost-agent (macOS) "
	version := strings.TrimSpace(string(out))
	if !strings.HasPrefix(version, prefix) {
		return "", fmt.Errorf("installed agent version invalid")
	}
	version = strings.TrimPrefix(version, prefix)
	if _, err := parseVersion(version); err != nil {
		return "", fmt.Errorf("installed agent version invalid")
	}
	return version, nil
}

func updateWatchdogReady() bool {
	if os.Geteuid() != 0 {
		return false
	}
	for path, mode := range map[string]os.FileMode{updateWatchdogBinary: 0755, updateWatchdogPlist: 0644, nativeUpdateKeyPath: 0600} {
		if platformValidateRootManagedFile(path, mode) != nil {
			return false
		}
	}
	b, err := os.ReadFile(updateWatchdogPlist)
	return err == nil && strings.Contains(string(b), updateWatchdogBinary) && strings.Contains(string(b), "--internal-update-watchdog") && platformWatchdogLoaded()
}

type updateLock interface{ Close() error }

func finalizeUpdateArtifacts(nonce string, jobID int64) error {
	paths := productionUpdatePaths(nonce)
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err != nil {
		return err
	}
	if tx.Nonce != nonce || tx.JobID != jobID || (tx.Phase != "complete" && tx.Phase != "rolled_back" && tx.Phase != "failed") {
		return fmt.Errorf("update transaction is not terminal")
	}
	for _, path := range []string{paths.Candidate, paths.Receipt, paths.Outcome, paths.Transaction} {
		if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}
