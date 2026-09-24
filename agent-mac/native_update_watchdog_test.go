package main

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

func watchdogFixture(t *testing.T) (updatePaths, updateTransaction, updateWatchdogHooks, *[]string) {
	t.Helper()
	root := t.TempDir()
	paths := updatePaths{Root: root, Transaction: filepath.Join(root, "transaction.json"), Candidate: filepath.Join(root, "candidate"),
		Receipt: filepath.Join(root, "receipt.json"), Outcome: filepath.Join(root, "outcome.json"), Live: filepath.Join(root, "live"),
		Backup: filepath.Join(root, "backups", "prior"), AgentPlist: filepath.Join(root, "agent.plist")}
	if err := os.MkdirAll(filepath.Dir(paths.Backup), 0700); err != nil {
		t.Fatal(err)
	}
	arch := runtime.GOARCH
	candidate := []byte{0xcf, 0xfa, 0xed, 0xfe, 0x07, 0, 0, 1}
	if arch == "arm64" {
		candidate[4] = 0x0c
	}
	candidate = append(candidate, []byte("candidate-0.5.1")...)
	if err := os.WriteFile(paths.Candidate, candidate, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(paths.Live, []byte("prior-agent"), 0755); err != nil {
		t.Fatal(err)
	}
	sum := sha256.Sum256(candidate)
	now := time.Unix(2_000_000_000, 0)
	tx := updateTransaction{Schema: updateTransactionSchema, Nonce: strings.Repeat("a", 32), JobID: 17, ExpectedVersion: "0.5.1",
		ExpectedSHA256: hex.EncodeToString(sum[:]), ManifestB64: "manifest", SignatureB64: "signature", Phase: "staged", Armed: true, NotBefore: now.Unix() - 1}
	if err := writeJSONAtomic(paths.Transaction, tx, 0600); err != nil {
		t.Fatal(err)
	}
	restarts := []string{}
	h := updateWatchdogHooks{Now: func() time.Time { return now }, Restart: func() error { restarts = append(restarts, "restart"); return nil },
		ValidateRootFile: func(string, os.FileMode) error { return nil }, Copy: copyFileAtomic,
		LiveVersion: func(string) (string, error) { return "0.5.0", nil },
		Verify: func(string, string, time.Time) (nativeReleaseManifest, error) {
			return nativeReleaseManifest{Version: tx.ExpectedVersion, SHA256: tx.ExpectedSHA256, SizeBytes: int64(len(candidate)), Architecture: arch}, nil
		}}
	return paths, tx, h, &restarts
}

func TestWatchdogRejectsCandidateBeforeReplacement(t *testing.T) {
	paths, _, h, _ := watchdogFixture(t)
	prior, _ := os.ReadFile(paths.Live)
	h.Verify = func(string, string, time.Time) (nativeReleaseManifest, error) {
		return nativeReleaseManifest{}, errors.New("bad signature")
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	after, _ := os.ReadFile(paths.Live)
	if string(after) != string(prior) {
		t.Fatal("invalid candidate replaced live agent")
	}
	out, err := loadTestOutcome(paths.Outcome)
	if err != nil || out.Status != "error" || !strings.Contains(out.Output, "verification failed") {
		t.Fatalf("outcome=%+v err=%v", out, err)
	}
}

func TestWatchdogReplacementFailureRollsBack(t *testing.T) {
	paths, _, h, restarts := watchdogFixture(t)
	baseCopy := h.Copy
	h.Copy = func(src, dst string, mode os.FileMode) error {
		if src == paths.Candidate && dst == paths.Live {
			return errors.New("rename denied")
		}
		return baseCopy(src, dst, mode)
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(paths.Live)
	if string(b) != "prior-agent" {
		t.Fatalf("prior binary not restored: %q", b)
	}
	if len(*restarts) != 1 {
		t.Fatalf("rollback restart count %d", len(*restarts))
	}
	out, _ := loadTestOutcome(paths.Outcome)
	if out.Status != "error" || !strings.Contains(out.Output, "rolled back") {
		t.Fatalf("unexpected outcome: %+v", out)
	}
}

func TestWatchdogHeartbeatTimeoutRollsBack(t *testing.T) {
	paths, _, h, restarts := watchdogFixture(t)
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err != nil || tx.Phase != "awaiting_heartbeat" || !tx.RestartIssued {
		t.Fatalf("transaction=%+v err=%v", tx, err)
	}
	h.Now = func() time.Time { return time.Unix(tx.Deadline+1, 0) }
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(paths.Live)
	if string(b) != "prior-agent" {
		t.Fatal("heartbeat timeout did not restore prior agent")
	}
	if len(*restarts) != 2 {
		t.Fatalf("candidate plus rollback restart count %d", len(*restarts))
	}
}

func TestWatchdogLateHeartbeatCannotCommitAfterDeadline(t *testing.T) {
	paths, _, h, _ := watchdogFixture(t)
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	tx, err := loadUpdateTransaction(paths.Transaction)
	if err != nil {
		t.Fatal(err)
	}
	receipt := updateHeartbeatReceipt{Schema: updateReceiptSchema, Nonce: tx.Nonce, Version: tx.ExpectedVersion, RecordedAt: tx.Deadline + 1}
	if err := writeJSONAtomic(paths.Receipt, receipt, 0600); err != nil {
		t.Fatal(err)
	}
	h.Now = func() time.Time { return time.Unix(tx.Deadline+2, 0) }
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	current, _ := loadUpdateTransaction(paths.Transaction)
	if current.Phase != "rolled_back" {
		t.Fatalf("late receipt committed update; phase=%s", current.Phase)
	}
	out, _ := loadTestOutcome(paths.Outcome)
	if out.Status != "error" {
		t.Fatalf("late receipt outcome=%+v", out)
	}
}

func TestWatchdogRecoversCandidateInstalledPhaseAndCommitsBoundReceipt(t *testing.T) {
	paths, tx, h, restarts := watchdogFixture(t)
	priorSum := sha256.Sum256([]byte("prior-agent"))
	tx.PriorSHA256 = hex.EncodeToString(priorSum[:])
	tx.Phase = "candidate_installed"
	if err := copyFileAtomic(paths.Live, paths.Backup, 0755); err != nil {
		t.Fatal(err)
	}
	if err := copyFileAtomic(paths.Candidate, paths.Live, 0755); err != nil {
		t.Fatal(err)
	}
	if err := writeJSONAtomic(paths.Transaction, tx, 0600); err != nil {
		t.Fatal(err)
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	current, _ := loadUpdateTransaction(paths.Transaction)
	receipt := updateHeartbeatReceipt{Schema: updateReceiptSchema, Nonce: tx.Nonce, Version: tx.ExpectedVersion, RecordedAt: h.Now().Unix()}
	if err := writeJSONAtomic(paths.Receipt, receipt, 0600); err != nil {
		t.Fatal(err)
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	out, _ := loadTestOutcome(paths.Outcome)
	if out.Status != "done" {
		t.Fatalf("recovered update outcome: %+v", out)
	}
	if len(*restarts) != 1 || current.Phase != "awaiting_heartbeat" {
		t.Fatalf("restart=%d transaction=%+v", len(*restarts), current)
	}
}

func TestWatchdogReportsRollbackFailureAndKeepsRetryPhase(t *testing.T) {
	paths, tx, h, _ := watchdogFixture(t)
	priorSum := sha256.Sum256([]byte("prior-agent"))
	tx.PriorSHA256 = hex.EncodeToString(priorSum[:])
	tx.Phase = "rollback_pending"
	tx.LastError = "candidate failed"
	if err := copyFileAtomic(paths.Live, paths.Backup, 0755); err != nil {
		t.Fatal(err)
	}
	if err := writeJSONAtomic(paths.Transaction, tx, 0600); err != nil {
		t.Fatal(err)
	}
	h.Copy = func(string, string, os.FileMode) error { return errors.New("disk read-only") }
	if err := runUpdateWatchdogOnce(paths, h); err == nil {
		t.Fatal("rollback failure was hidden")
	}
	current, _ := loadUpdateTransaction(paths.Transaction)
	if current.Phase != "rollback_failed" {
		t.Fatalf("phase=%s", current.Phase)
	}
	out, _ := loadTestOutcome(paths.Outcome)
	if out.Status != "error" || out.ExitCode != 74 || !strings.Contains(out.Output, "will retry") {
		t.Fatalf("outcome=%+v", out)
	}
}

func TestWatchdogRecoversTerminalPhaseWithMissingOutcome(t *testing.T) {
	paths, tx, h, _ := watchdogFixture(t)
	tx.Phase = "complete"
	if err := writeJSONAtomic(paths.Transaction, tx, 0600); err != nil {
		t.Fatal(err)
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	out, err := loadTestOutcome(paths.Outcome)
	if err != nil || out.Status != "done" || out.Nonce != tx.Nonce {
		t.Fatalf("terminal recovery outcome=%+v err=%v", out, err)
	}

	if err := os.Remove(paths.Outcome); err != nil {
		t.Fatal(err)
	}
	tx.Phase = "rolled_back"
	tx.LastError = "heartbeat timeout"
	if err := writeJSONAtomic(paths.Transaction, tx, 0600); err != nil {
		t.Fatal(err)
	}
	if err := runUpdateWatchdogOnce(paths, h); err != nil {
		t.Fatal(err)
	}
	out, err = loadTestOutcome(paths.Outcome)
	if err != nil || out.Status != "error" || !strings.Contains(out.Output, "heartbeat timeout") {
		t.Fatalf("rollback terminal recovery=%+v err=%v", out, err)
	}
}

func loadTestOutcome(path string) (updateOutcome, error) {
	var out updateOutcome
	b, err := os.ReadFile(path)
	if err != nil {
		return out, err
	}
	err = decodeClosedJSON(b, &out)
	return out, err
}

func TestUpgradeReceiptRequiresParsedOKTrue(t *testing.T) {
	if shouldCommitUpgradeHeartbeat(200, parseHeartbeatResponse([]byte(`<html>ok</html>`))) {
		t.Fatal("malformed HTTP 200 accepted")
	}
	if shouldCommitUpgradeHeartbeat(200, parseHeartbeatResponse([]byte(`{"ok":false}`))) {
		t.Fatal("ok:false accepted")
	}
	if !shouldCommitUpgradeHeartbeat(200, parseHeartbeatResponse([]byte(`{"ok":true}`))) {
		t.Fatal("ok:true refused")
	}
}
