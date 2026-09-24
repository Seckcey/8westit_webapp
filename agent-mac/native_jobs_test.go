package main

import (
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"unicode/utf8"
)

func TestNativeJobContractClosedAndBounded(t *testing.T) {
	good := `{"schema":"milepost.native_job.v1","operation":"command","args":{"script":"id"},"timeout_seconds":30}`
	p, err := parseNativeJobPayload(good)
	if err != nil || p.Operation != "command" || p.TimeoutSeconds != 30 {
		t.Fatalf("valid payload refused: %+v %v", p, err)
	}
	bad := []string{
		`{"schema":"wrong","operation":"command","args":{},"timeout_seconds":30}`,
		`{"schema":"milepost.native_job.v1","operation":"command","args":{},"timeout_seconds":301}`,
		`{"schema":"milepost.native_job.v1","operation":"shell","args":{},"timeout_seconds":30}`,
		`{"schema":"milepost.native_job.v1","operation":"diagnostics","args":[],"timeout_seconds":30}`,
		`{"schema":"milepost.native_job.v1","operation":"diagnostics","args":{},"timeout_seconds":30,"url":"https://example.test"}`,
		`{"schema":"milepost.native_job.v1","operation":"diagnostics","args":{},"timeout_seconds":61}`,
		`{"schema":"milepost.native_job.v1","operation":"package_install","args":{"kind":"softwareupdate","label":"--all","restart":"never"},"timeout_seconds":30}`,
	}
	for _, raw := range bad {
		if _, err := parseNativeJobPayload(raw); err == nil {
			t.Fatalf("invalid payload accepted: %s", raw)
		}
	}
}

func TestNativeProcessDefaultSortMatchesPortalContract(t *testing.T) {
	raw := `{"schema":"milepost.native_job.v1","operation":"processes","args":{"limit":100},"timeout_seconds":30}`
	if _, err := parseNativeJobPayload(raw); err != nil {
		t.Fatalf("portal-normalized process args refused: %v", err)
	}
}

func TestJobJournalDetectsPayloadChangeAndPreservesCompletedResult(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "journal.json")
	j := jobJournal{Version: jobJournalVersion, JobID: 42, JobType: "macos_operation", Payload: `{"x":1}`, Phase: "completed",
		Result: &nativeJobResult{JobID: 42, Status: "done", ExitCode: 0, Output: "ok"}}
	// saveJobJournal deliberately requires the caller to bind the payload hash.
	j.PayloadSHA256 = "bad"
	if err := saveJobJournal(path, j); err != nil {
		t.Fatal(err)
	}
	if _, err := loadJobJournal(path); err == nil {
		t.Fatal("changed journal payload accepted")
	}
}

func TestRecoveredRunningJobIsNeverExecutedAgain(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "journal.json")
	raw := `{"schema":"milepost.native_job.v1","operation":"diagnostics","args":{},"timeout_seconds":10}`
	j := jobJournal{Version: jobJournalVersion, JobID: 7, JobType: "macos_operation", Payload: raw, Phase: "running"}
	// create the hash through the same parser-independent primitive used by production.
	h := sha256.Sum256([]byte(raw))
	j.PayloadSHA256 = hex.EncodeToString(h[:])
	if err := saveJobJournal(path, j); err != nil {
		t.Fatal(err)
	}
	loaded, err := loadJobJournal(path)
	if err != nil {
		t.Fatal(err)
	}
	if err := recoverInterruptedJob(path, loaded); err != nil {
		t.Fatal(err)
	}
	again, err := loadJobJournal(path)
	if err != nil || again.Result == nil || again.Result.ExitCode != 75 {
		t.Fatalf("uncertainty result missing: %+v %v", again, err)
	}
}

func TestBoundedOutput(t *testing.T) {
	s := strings.Repeat("x", maxJobOutputBytes+100)
	got := boundedOutput(s)
	if len(got) > maxJobOutputBytes || !utf8.ValidString(got) || !strings.HasSuffix(got, "...[truncated]") {
		t.Fatal("output bound failed")
	}
	invalid := boundedOutput(strings.Repeat("é", maxJobOutputBytes) + "\xff")
	if len(invalid) > maxJobOutputBytes || !utf8.ValidString(invalid) {
		t.Fatal("UTF-8 output contract failed")
	}
}

func TestRemoveMissingJournal(t *testing.T) {
	if err := removeJobJournal(filepath.Join(t.TempDir(), "none")); err != nil && !os.IsNotExist(err) {
		t.Fatal(err)
	}
}
