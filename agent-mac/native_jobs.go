package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

const (
	nativeJobSchema   = "milepost.native_job.v1"
	jobJournalVersion = 1
	maxJobOutputBytes = 64 * 1024
)

type nativeJobPayload struct {
	Schema         string          `json:"schema"`
	Operation      string          `json:"operation"`
	Args           json.RawMessage `json:"args"`
	TimeoutSeconds int             `json:"timeout_seconds"`
}

type nativeJobResult struct {
	JobID    int64  `json:"job_id"`
	Status   string `json:"status"`
	ExitCode int    `json:"exit_code"`
	Output   string `json:"output"`
}

type jobJournal struct {
	Version       int              `json:"version"`
	JobID         int64            `json:"job_id"`
	JobType       string           `json:"job_type"`
	Payload       string           `json:"payload"`
	PayloadSHA256 string           `json:"payload_sha256"`
	Phase         string           `json:"phase"`
	UpdateNonce   string           `json:"update_nonce,omitempty"`
	Result        *nativeJobResult `json:"result,omitempty"`
}

type nativeOperationExecutor interface {
	Execute(context.Context, int64, nativeJobPayload) (int, string, error)
}

type nativeJobManager struct {
	client   *client
	executor nativeOperationExecutor
	path     string
	mu       sync.Mutex
}

func newNativeJobManager(cli *client) *nativeJobManager {
	return &nativeJobManager{client: cli, executor: platformOperationExecutor{}, path: filepath.Join(baseDir(), "native-job-journal.json")}
}

func (m *nativeJobManager) run(ctx context.Context) {
	ticker := time.NewTicker(10 * time.Second)
	defer ticker.Stop()
	m.tick(ctx)
	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			m.tick(ctx)
		}
	}
}

func (m *nativeJobManager) tick(ctx context.Context) {
	m.mu.Lock()
	defer m.mu.Unlock()
	j, err := loadJobJournal(m.path)
	if err != nil {
		logJobError("journal read", err)
		return
	}
	if j != nil {
		if j.Phase == "claimed" || j.Phase == "running" {
			if err := recoverInterruptedJob(m.path, j); err != nil {
				logJobError("journal recovery", err)
				return
			}
		}
		if j.Phase == "completed" && j.Result != nil {
			ack, err := m.client.postNativeJobResult(*j.Result)
			if err != nil {
				logJobError("result retry", err)
				return
			}
			if ack {
				if j.UpdateNonce != "" {
					if err := finalizeUpdateArtifacts(j.UpdateNonce, j.JobID); err != nil {
						logJobError("update finalization", err)
						return
					}
				}
				if err := removeJobJournal(m.path); err != nil {
					logJobError("journal remove", err)
				}
			}
		}
		if j.Phase == "update_wait" {
			_ = armUpdateTransaction(j.UpdateNonce, j.JobID)
			if outcome, err := loadUpdateOutcome(j.UpdateNonce, j.JobID); err != nil {
				logJobError("update outcome", err)
			} else if outcome != nil {
				j.Phase = "completed"
				j.Result = &nativeJobResult{JobID: j.JobID, Status: outcome.Status, ExitCode: outcome.ExitCode, Output: outcome.Output}
				if err := saveJobJournal(m.path, *j); err != nil {
					logJobError("update result durability", err)
				}
			}
		}
		return
	}

	claimed, err := m.client.claimNativeJob()
	if err != nil {
		logJobError("claim", err)
		return
	}
	if claimed == nil {
		return
	}
	digest := sha256.Sum256([]byte(claimed.Payload))
	j = &jobJournal{Version: jobJournalVersion, JobID: claimed.ID, JobType: claimed.JobType,
		Payload: claimed.Payload, PayloadSHA256: hex.EncodeToString(digest[:]), Phase: "claimed"}
	if err := saveJobJournal(m.path, *j); err != nil {
		// The server already marked this job running. Refuse execution unless the at-most-once marker is durable.
		logJobError("claim durability", err)
		return
	}
	m.executeClaimed(ctx, j)
}

func recoverInterruptedJob(path string, j *jobJournal) error {
	if j == nil || (j.Phase != "claimed" && j.Phase != "running") {
		return fmt.Errorf("journal is not interrupted")
	}
	j.Phase = "completed"
	cancelUnarmedUpdateForJob(j.JobID)
	j.Result = &nativeJobResult{JobID: j.JobID, Status: "error", ExitCode: 75, Output: "Execution outcome is unknown after an agent restart; the job was not re-executed."}
	return saveJobJournal(path, *j)
}

func (m *nativeJobManager) executeClaimed(parent context.Context, j *jobJournal) {
	result := nativeJobResult{JobID: j.JobID, Status: "error", ExitCode: 64}
	if j.JobType != "macos_operation" {
		result.Output = "Refused: unexpected macOS job type."
		m.complete(j, result)
		return
	}
	payload, err := parseNativeJobPayload(j.Payload)
	if err != nil {
		result.Output = "Refused invalid native job: " + err.Error()
		m.complete(j, result)
		return
	}
	j.Phase = "running"
	if err := saveJobJournal(m.path, *j); err != nil {
		logJobError("running durability", err)
		return
	}
	ctx, cancel := context.WithTimeout(parent, time.Duration(payload.TimeoutSeconds)*time.Second)
	defer cancel()
	if payload.Operation == "agent_update" {
		nonce, output, err := prepareNativeUpdate(ctx, m.client, j.JobID)
		if err != nil {
			m.complete(j, nativeJobResult{JobID: j.JobID, Status: "error", ExitCode: 69, Output: boundedOutput(output)})
			return
		}
		j.Phase = "update_wait"
		j.UpdateNonce = nonce
		if err := saveJobJournal(m.path, *j); err != nil {
			logJobError("update handoff durability", err)
			return
		}
		if err := armUpdateTransaction(nonce, j.JobID); err != nil {
			logJobError("update arm", err)
		}
		return
	}
	exit, output, runErr := 0, "", error(nil)
	exit, output, runErr = m.executor.Execute(ctx, j.JobID, payload)
	result.ExitCode = exit
	result.Output = boundedOutput(output)
	if runErr == nil && exit == 0 {
		result.Status = "done"
	} else {
		result.Status = "error"
		if result.Output == "" {
			result.Output = safeOperationError(runErr)
		}
	}
	m.complete(j, result)
}

func (m *nativeJobManager) complete(j *jobJournal, result nativeJobResult) {
	j.Phase = "completed"
	j.Result = &result
	if err := saveJobJournal(m.path, *j); err != nil {
		logJobError("result durability", err)
	}
}

func parseNativeJobPayload(raw string) (nativeJobPayload, error) {
	var p nativeJobPayload
	dec := json.NewDecoder(strings.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&p); err != nil {
		return p, fmt.Errorf("invalid JSON contract")
	}
	if dec.Decode(&struct{}{}) != io.EOF {
		return p, fmt.Errorf("trailing JSON data")
	}
	if p.Schema != nativeJobSchema {
		return p, fmt.Errorf("unsupported schema")
	}
	if p.TimeoutSeconds < 1 || p.TimeoutSeconds > 900 {
		return p, fmt.Errorf("timeout_seconds must be 1..900")
	}
	allowed := map[string]bool{"diagnostics": true, "command": true, "services": true, "service_control": true, "logs": true,
		"processes": true, "package_scan": true, "package_install": true, "reboot": true, "agent_update": true}
	if !allowed[p.Operation] {
		return p, fmt.Errorf("unsupported operation")
	}
	maximums := map[string]int{"diagnostics": 60, "services": 30, "logs": 60, "processes": 30,
		"package_scan": 120, "command": 300, "service_control": 60, "package_install": 900,
		"reboot": 60, "agent_update": 900}
	if p.TimeoutSeconds > maximums[p.Operation] {
		return p, fmt.Errorf("operation timeout exceeds maximum")
	}
	if len(bytes.TrimSpace(p.Args)) == 0 {
		p.Args = json.RawMessage(`{}`)
	}
	if bytes.Equal(bytes.TrimSpace(p.Args), []byte("null")) || p.Args[0] != '{' {
		return p, fmt.Errorf("args must be an object")
	}
	if err := validateNativeOperationArgs(p); err != nil {
		return p, err
	}
	return p, nil
}

func validateNativeOperationArgs(p nativeJobPayload) error {
	switch p.Operation {
	case "command":
		var a struct {
			Script string `json:"script"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if a.Script == "" || len(a.Script) > 32768 {
			return fmt.Errorf("script must be 1..32768 bytes")
		}
	case "diagnostics":
		var a struct {
			Sections []string `json:"sections,omitempty"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if len(a.Sections) > 4 {
			return fmt.Errorf("too many diagnostics sections")
		}
		allowed := map[string]bool{"system": true, "network": true, "storage": true, "security": true}
		for _, s := range a.Sections {
			if !allowed[s] {
				return fmt.Errorf("unsupported diagnostics section")
			}
		}
	case "services":
		var a struct {
			Names []string `json:"names,omitempty"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if len(a.Names) > 32 {
			return fmt.Errorf("too many service names")
		}
		for _, n := range a.Names {
			if !validServiceLabel(n) {
				return fmt.Errorf("invalid service name")
			}
		}
	case "service_control":
		var a struct {
			Name   string `json:"name"`
			Action string `json:"action"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if !validServiceLabel(a.Name) || !map[string]bool{"start": true, "stop": true, "restart": true}[a.Action] {
			return fmt.Errorf("invalid service control")
		}
	case "logs":
		var a struct {
			Source          string `json:"source"`
			LookbackMinutes int    `json:"lookback_minutes"`
			Lines           int    `json:"lines"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if !map[string]bool{"system": true, "install": true, "application": true}[a.Source] || a.LookbackMinutes < 1 || a.LookbackMinutes > 1440 || a.Lines < 1 || a.Lines > 500 {
			return fmt.Errorf("log bounds invalid")
		}
	case "processes":
		var a struct {
			Limit int    `json:"limit"`
			Sort  string `json:"sort"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if a.Sort == "" {
			a.Sort = "cpu"
		}
		if a.Limit < 1 || a.Limit > 200 || (a.Sort != "cpu" && a.Sort != "memory") {
			return fmt.Errorf("process bounds invalid")
		}
	case "package_scan", "agent_update":
		var a struct{}
		return decodeArgs(p.Args, &a)
	case "package_install":
		var a struct {
			Kind    string `json:"kind"`
			Label   string `json:"label"`
			Restart string `json:"restart"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if a.Kind != "softwareupdate" || a.Restart != "never" || !validSoftwareUpdateLabel(a.Label) {
			return fmt.Errorf("invalid package install")
		}
	case "reboot":
		var a struct {
			DelaySeconds int `json:"delay_seconds"`
		}
		if err := decodeArgs(p.Args, &a); err != nil {
			return err
		}
		if a.DelaySeconds < 60 || a.DelaySeconds > 300 {
			return fmt.Errorf("reboot delay invalid")
		}
	}
	return nil
}

func validServiceLabel(s string) bool {
	if len(s) < 1 || len(s) > 128 {
		return false
	}
	for i, r := range s {
		alphaNum := r >= '0' && r <= '9' || r >= 'A' && r <= 'Z' || r >= 'a' && r <= 'z'
		if i == 0 && !alphaNum {
			return false
		}
		if !(r == '.' || r == '-' || r == '_' || r == '@' || r >= '0' && r <= '9' || r >= 'A' && r <= 'Z' || r >= 'a' && r <= 'z') {
			return false
		}
	}
	return true
}

func validSoftwareUpdateLabel(s string) bool {
	if len(s) < 1 || len(s) > 256 {
		return false
	}
	for i, r := range s {
		alphaNum := r >= '0' && r <= '9' || r >= 'A' && r <= 'Z' || r >= 'a' && r <= 'z'
		if i == 0 && !alphaNum {
			return false
		}
		if !alphaNum && !strings.ContainsRune(" ._()+,-", r) {
			return false
		}
	}
	return true
}

func decodeArgs(raw json.RawMessage, target any) error {
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(target); err != nil {
		return fmt.Errorf("invalid operation args")
	}
	if dec.Decode(&struct{}{}) != io.EOF {
		return fmt.Errorf("invalid operation args")
	}
	return nil
}

func saveJobJournal(path string, journal jobJournal) error {
	if journal.Version != jobJournalVersion || journal.JobID <= 0 {
		return fmt.Errorf("invalid journal")
	}
	return writeJSONAtomic(path, journal, 0o600)
}

func loadJobJournal(path string) (*jobJournal, error) {
	b, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var j jobJournal
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&j); err != nil || j.Version != jobJournalVersion || j.JobID <= 0 {
		return nil, fmt.Errorf("invalid native job journal")
	}
	digest := sha256.Sum256([]byte(j.Payload))
	if !strings.EqualFold(j.PayloadSHA256, hex.EncodeToString(digest[:])) {
		return nil, fmt.Errorf("native job journal integrity mismatch")
	}
	if j.Phase != "claimed" && j.Phase != "running" && j.Phase != "completed" && j.Phase != "update_wait" {
		return nil, fmt.Errorf("invalid journal phase")
	}
	return &j, nil
}

func removeJobJournal(path string) error {
	err := os.Remove(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	return err
}

func boundedOutput(s string) string {
	s = strings.ToValidUTF8(s, "?")
	if len(s) <= maxJobOutputBytes {
		return s
	}
	const marker = "\n...[truncated]"
	cut := maxJobOutputBytes - len(marker)
	for cut > 0 && (s[cut]&0xc0) == 0x80 {
		cut--
	}
	return s[:cut] + marker
}

func safeOperationError(err error) string {
	if err == nil {
		return "Operation failed."
	}
	if errors.Is(err, context.DeadlineExceeded) {
		return "Operation timed out."
	}
	return "Operation failed."
}

func logJobError(stage string, err error) { log.Printf("native jobs %s: %v", stage, err) }
