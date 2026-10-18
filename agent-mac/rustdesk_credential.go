package main

// Managed unattended credential (Mac 0.6.0). Founder decision 2026-10-18: the agent sets RustDesk's
// permanent password itself, the way the Windows agent does, instead of an administrator typing the
// same value on the Mac and again into Milepost.
//
// RustDesk 1.4.8 accepts `RustDesk --password <value>` only from the exact /Applications binary run as
// root; that root CLI forwards the value over RustDesk's own IPC to the serving user's running
// `--server` and prints "Done!" after the server acknowledges it. The value is therefore visible for
// about a second in the argument list of a root-owned process. macOS denies other users that process's
// arguments, but endpoint-security products may record command lines; this is the same exposure the
// Windows agent already has and was accepted with the decision above.
//
// The plaintext exists only in process memory: it is handed to the heartbeat until the portal returns
// the matching one-way digest, then dropped. State persists only a storage fingerprint, the serving UID,
// and the digest the portal must acknowledge. A lost copy is never recovered; the agent rotates.

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"math/big"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

const (
	// 56 unambiguous characters; 32 of them carry about 186 bits. The portal accepts only [A-Za-z0-9]{24,64}.
	rdCredentialAlphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789"
	rdCredentialLength   = 32
	// The same context string the portal hashes with (MP_REMOTE_MAC_CREDENTIAL_DIGEST_CONTEXT).
	rdCredentialDigestContext  = "milepost.macos.rustdesk.credential.v1\x00"
	rdCredentialStorageContext = "milepost.macos.rustdesk.credential-storage.v1\x00"
	// A failed application is retried no more often than this. Waiting for prerequisites is not an attempt.
	rdCredentialRetryInterval = 10 * time.Minute
	rdCredentialServerWait    = 45 * time.Second
	rdCredentialCommandWait   = 30 * time.Second
	rdCredentialStorageWait   = 10 * time.Second
)

// rdGenerateCredential draws each character uniformly from the alphabet with crypto/rand.
func rdGenerateCredential() (string, error) {
	limit := big.NewInt(int64(len(rdCredentialAlphabet)))
	out := make([]byte, rdCredentialLength)
	for index := range out {
		n, err := rand.Int(rand.Reader, limit)
		if err != nil {
			return "", err
		}
		out[index] = rdCredentialAlphabet[n.Int64()]
	}
	return string(out), nil
}

// rdCredentialDigest is the value the portal echoes back to prove it stored exactly this credential.
func rdCredentialDigest(password string) string {
	if password == "" {
		return ""
	}
	sum := sha256.Sum256([]byte(rdCredentialDigestContext + password))
	return hex.EncodeToString(sum[:])
}

// rdCredentialStorageFingerprint binds RustDesk's stored (already hashed/encrypted) password and salt
// without retaining either. Empty input means no complete credential is stored.
func rdCredentialStorageFingerprint(storedPassword, salt string) string {
	if storedPassword == "" || salt == "" {
		return ""
	}
	sum := sha256.Sum256([]byte(rdCredentialStorageContext + storedPassword + "\x00" + salt))
	return hex.EncodeToString(sum[:])
}

// rdPasswordCommandOutcome classifies RustDesk's CLI output. The process exits 0 on macOS even when
// it refuses, so only the exact acknowledgement line proves the serving instance accepted the value.
func rdPasswordCommandOutcome(output string, err error) string {
	lower := strings.ToLower(output)
	switch {
	case strings.Contains(lower, "disabled") || strings.Contains(lower, "privileges required") ||
		strings.Contains(lower, "rejected"):
		return "rustdesk_refused"
	case err != nil:
		return "rustdesk_unavailable"
	}
	for _, line := range strings.Split(output, "\n") {
		if strings.TrimSpace(line) == "Done!" {
			return "password_set"
		}
	}
	return "rustdesk_unavailable"
}

type rdCredentialDeps struct {
	run            rdCommandRunner
	inspect        func(context.Context, string, rdCommandRunner) rdArtifactEvidence
	resolveConsole func(context.Context, rdCommandRunner) (rdConsoleContext, bool)
	readStorage    func(context.Context, rdConsoleContext) (string, string, bool)
	sessionServer  func(context.Context, int, rdCommandRunner) (bool, bool)
	setPassword    func(context.Context, string) (string, error)
	generate       func() (string, error)
	now            func() time.Time
	sleep          func(context.Context, time.Duration) error
}

func (d *rdCredentialDeps) defaults() {
	if d.run == nil {
		d.run = rdRunContext
	}
	if d.inspect == nil {
		d.inspect = rdInspectArtifact
	}
	if d.resolveConsole == nil {
		d.resolveConsole = rdResolveConsoleContext
	}
	if d.readStorage == nil {
		d.readStorage = rdReadCredentialStorage
	}
	if d.sessionServer == nil {
		d.sessionServer = probeSessionServer
	}
	if d.setPassword == nil {
		d.setPassword = rdSetPermanentPassword
	}
	if d.generate == nil {
		d.generate = rdGenerateCredential
	}
	if d.now == nil {
		d.now = time.Now
	}
	if d.sleep == nil {
		d.sleep = rdSleepContext
	}
}

func rdSleepContext(ctx context.Context, delay time.Duration) error {
	timer := time.NewTimer(delay)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-timer.C:
		return nil
	}
}

// rdReadCredentialStorage reads the serving user's RustDesk.toml with that user's own authority.
func rdReadCredentialStorage(ctx context.Context, console rdConsoleContext) (string, string, bool) {
	path := filepath.Join(console.Home, "Library", "Preferences", "com.carriez.RustDesk", "RustDesk.toml")
	content, exists, err := rdReadAsUser(ctx, console, path)
	if err != nil {
		return "", "", false
	}
	if !exists {
		return "", "", true
	}
	text := string(content)
	if !rdTomlFormatSupported(text) {
		return "", "", false
	}
	stored, _ := rdTomlValueInSection(text, "", "password")
	salt, _ := rdTomlValueInSection(text, "", "salt")
	return stored, salt, true
}

// rdSetPermanentPassword is the only place the value meets a process argument. It executes the exact
// trusted binary directly (never a shell) with a fixed root environment, and its arguments and output
// are never logged or returned to the portal.
func rdSetPermanentPassword(ctx context.Context, password string) (string, error) {
	commandCtx, cancel := context.WithTimeout(ctx, rdCredentialCommandWait)
	defer cancel()
	cmd := exec.CommandContext(commandCtx, rustDeskBin, "--password", password)
	cmd.Dir = rustDeskWorkDir
	cmd.Env = []string{
		"HOME=/var/root", "USER=root", "LOGNAME=root", "PATH=/usr/bin:/bin:/usr/sbin:/sbin", "TMPDIR=/tmp",
	}
	cmd.WaitDelay = 5 * time.Second
	return rdRunCommandBounded(cmd)
}

// rdCredentialNeedsApply is pure: a fresh password is needed when asked to rotate, when nothing is
// stored, or when RustDesk no longer holds the storage this agent recorded for this exact serving UID.
func rdCredentialNeedsApply(st state, consoleUID int, storageFingerprint string) bool {
	return st.RustDeskCredentialRotate || storageFingerprint == "" || consoleUID <= 0 ||
		st.RustDeskCredentialUID != consoleUID || st.RustDeskCredentialFingerprint != storageFingerprint
}

// rdCredentialRetryAllowed rate-limits failed applications; waiting for prerequisites does not count.
func rdCredentialRetryAllowed(st state, now time.Time) bool {
	if st.RustDeskCredentialStatus != "failed" || st.RustDeskCredentialAttemptAt == "" {
		return true
	}
	attempted, err := time.Parse(time.RFC3339, st.RustDeskCredentialAttemptAt)
	return err != nil || now.Sub(attempted) >= rdCredentialRetryInterval || attempted.After(now)
}

func rdSetCredentialStatus(st *state, status, detail string, now time.Time) {
	st.RustDeskCredentialStatus = status
	st.RustDeskCredentialDetail = detail
	st.RustDeskCredentialAt = now.UTC().Format(time.RFC3339)
}

// rdReconcileManagedCredential applies a fresh managed password to the serving user's running RustDesk
// when needed and returns it. It never stops, rewrites, or restarts RustDesk, so an active session is
// not interrupted. Every exit records a fixed outcome token; the returned value is "" unless RustDesk
// acknowledged it and its stored credential changed.
func rdReconcileManagedCredential(ctx context.Context, st *state, binding remoteProbeInput, deps rdCredentialDeps) string {
	deps.defaults()
	now := deps.now()
	if binding.Token == "" || st.Token == "" || binding.ConsoleUID <= 0 {
		rdSetCredentialStatus(st, "pending", "console_changed", now)
		return ""
	}
	evidence := deps.inspect(ctx, rustDeskApp, deps.run)
	if !evidence.trustedFor(rdExpectedArchitecture(runtime.GOARCH)) {
		rdSetCredentialStatus(st, "failed", "artifact_untrusted", now)
		return ""
	}
	console, ok := deps.resolveConsole(ctx, deps.run)
	if !ok || console.UID != binding.ConsoleUID {
		rdSetCredentialStatus(st, "pending", "console_changed", now)
		return ""
	}
	stored, salt, known := deps.readStorage(ctx, console)
	if !known {
		rdSetCredentialStatus(st, "pending", "rustdesk_unavailable", now)
		return ""
	}
	before := rdCredentialStorageFingerprint(stored, salt)
	if !rdCredentialNeedsApply(*st, console.UID, before) {
		if st.RustDeskCredentialStatus != "applied" {
			rdSetCredentialStatus(st, "applied", "password_set", now)
		}
		return ""
	}
	if !rdCredentialRetryAllowed(*st, now) {
		return ""
	}

	// RustDesk's root CLI needs the serving user's --server listening. Wait for the exact launchd job;
	// a later cycle retries without counting this as an attempt.
	deadline := now.Add(rdCredentialServerWait)
	for {
		if _, running := deps.sessionServer(ctx, console.UID, deps.run); running {
			break
		}
		if ctx.Err() != nil || !deps.now().Before(deadline) {
			rdSetCredentialStatus(st, "pending", "awaiting_session_server", deps.now())
			return ""
		}
		if deps.sleep(ctx, 2*time.Second) != nil {
			rdSetCredentialStatus(st, "pending", "awaiting_session_server", deps.now())
			return ""
		}
	}
	if latest, stillOK := deps.resolveConsole(ctx, deps.run); !stillOK || latest.UID != console.UID {
		rdSetCredentialStatus(st, "pending", "console_changed", deps.now())
		return ""
	}

	password, err := deps.generate()
	if err != nil || len(password) != rdCredentialLength {
		rdSetCredentialStatus(st, "failed", "rustdesk_unavailable", deps.now())
		return ""
	}
	st.RustDeskCredentialAttemptAt = deps.now().UTC().Format(time.RFC3339)
	output, runErr := deps.setPassword(ctx, password)
	if outcome := rdPasswordCommandOutcome(output, runErr); outcome != "password_set" {
		rdSetCredentialStatus(st, "failed", outcome, deps.now())
		return ""
	}

	// The acknowledgement says the serving instance accepted it; also require its stored credential to
	// actually change before the agent records ownership or reports anything.
	storageDeadline := deps.now().Add(rdCredentialStorageWait)
	for {
		stored, salt, known = deps.readStorage(ctx, console)
		after := rdCredentialStorageFingerprint(stored, salt)
		if known && after != "" && after != before {
			st.RustDeskCredentialUID = console.UID
			st.RustDeskCredentialFingerprint = after
			st.RustDeskCredentialDigest = rdCredentialDigest(password)
			st.RustDeskCredentialAppliedAt = deps.now().UTC().Format(time.RFC3339)
			st.RustDeskCredentialRotate = false
			rdSetCredentialStatus(st, "applied", "password_set", deps.now())
			return password
		}
		if ctx.Err() != nil || !deps.now().Before(storageDeadline) || deps.sleep(ctx, time.Second) != nil {
			rdSetCredentialStatus(st, "failed", "storage_unchanged", deps.now())
			return ""
		}
	}
}

// validCredentialDigest accepts only "" (nothing stored) or one lowercase SHA-256 hex digest.
func validCredentialDigest(value string) bool {
	if value == "" {
		return true
	}
	if len(value) != 64 {
		return false
	}
	for _, c := range value {
		if (c < '0' || c > '9') && (c < 'a' || c > 'f') {
			return false
		}
	}
	return true
}

// rdCredentialAck is the heartbeat's one-way acknowledgement. Present is false for portals and paths
// that do not take part in the managed-credential contract; only a present value can request rotation.
type rdCredentialAck struct {
	Present bool
	Digest  string
}

// rdCredentialHandoff holds the only in-memory copy of a freshly applied password until the portal
// returns its digest. It is never persisted, logged, or included in status.
type rdCredentialHandoff struct {
	pending string
}

// observe applies one heartbeat acknowledgement. It returns true when the portal does not hold this
// agent's current credential and a rotation should be queued.
func (h *rdCredentialHandoff) observe(st *state, ack rdCredentialAck) bool {
	if !ack.Present {
		return false
	}
	if h.pending != "" {
		if ack.Digest == rdCredentialDigest(h.pending) {
			h.pending = ""
		}
		// A different digest means the portal has not accepted the pending value yet (for example the
		// readiness probe has not observed the new storage). Keep offering it; never rotate here.
		return false
	}
	if st.RustDeskCredentialDigest == "" || ack.Digest != st.RustDeskCredentialDigest {
		st.RustDeskCredentialRotate = true
		return true
	}
	return false
}

// offer returns the pending value only beside a same-heartbeat agent_managed readiness fact, the
// exact condition under which the portal accepts it.
func (h *rdCredentialHandoff) offer(remote *remoteEndpointReport) string {
	if h.pending == "" || remote == nil || remote.Configuration.Credential != "agent_managed" {
		return ""
	}
	return h.pending
}
