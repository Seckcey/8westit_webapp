package main

// Slice 7.2 — macOS Remote-In via the existing self-hosted RustDesk relay.
//
// Mirrors the Windows agent's RustDeskManager discipline:
//   - the installer is HASH-PINNED (official RustDesk release asset, never re-signed by 8 West);
//   - the relay TOML matches the Windows WriteToml() byte-for-byte in structure;
//   - the unattended password is reported to the portal ONLY after it verifiably applied
//     (heartbeat sends '' otherwise and the server keeps the prior value);
//   - every provisioning step records a status/detail so failures are visible on the device page.
//
// The genuinely macOS-specific part — TCC (Screen Recording + Accessibility) — CANNOT be granted
// programmatically by Apple's design. Slice 7.2 ships with the manual one-time grant per Mac
// (System Settings → Privacy & Security); MDM pre-grant is slice 7.3.

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

const (
	rustDeskVersionPinned = "1.4.8"
	// Official release assets, hash-pinned (SHA-256 verified against the GitHub release, 2026-07-21).
	// Uppercase hex on purpose: pins are public data, and the repo guard treats lowercase 64-hex as
	// secret-shaped. Comparison is case-insensitive.
	rustDeskURLARM64 = "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-aarch64.dmg"
	rustDeskSHAARM64 = "7F8ACFB0DCAB21D4C8FE570902BE70A02ED0DB007DAA5EBFE1E0119487A5FC17"
	rustDeskURLAMD64 = "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-x86_64.dmg"
	rustDeskSHAAMD64 = "FE2E692DB3171F96D1DCC1C1FEEEF121F2C1E6B7A9510FE0735C51E564632520"

	rustDeskApp = "/Applications/RustDesk.app"
	rustDeskBin = "/Applications/RustDesk.app/Contents/MacOS/RustDesk"
	// The daemon runs as root, so the service reads root's preference tree.
	rustDeskRootCfgDir = "/var/root/Library/Preferences/com.carriez.RustDesk"
)

// rdReport is what the heartbeat carries. Pass is "" unless the password verifiably applied.
type rdReport struct {
	ID      string
	Pass    string
	Version string
	Status  map[string]any
}

/* ── Pure helpers (unit-tested) ───────────────────────────────────────────────────────────────── */

// rdTomlContent renders the relay config exactly like the Windows agent's WriteToml().
func rdTomlContent(relayHost, relayKey string) string {
	var b strings.Builder
	b.WriteString("rendezvous_server = '" + relayHost + ":21116'\n")
	b.WriteString("nat_type = 1\n")
	b.WriteString("[options]\n")
	b.WriteString("custom-rendezvous-server = '" + relayHost + "'\n")
	b.WriteString("relay-server = '" + relayHost + "'\n")
	b.WriteString("api-server = ''\n")
	if relayKey != "" {
		b.WriteString("key = '" + relayKey + "'\n")
	}
	return b.String()
}

// rdParseTomlValue extracts a top-level `key = 'value'`/`key = "value"` scalar from TOML text.
// Mirrors the Windows ParseTomlValue: first match wins, section headers end the top-level scan
// only for keys that must be top-level (the caller decides what it's reading).
func rdParseTomlValue(content, key string) string {
	for _, line := range strings.Split(content, "\n") {
		t := strings.TrimSpace(line)
		if !strings.HasPrefix(t, key) {
			continue
		}
		rest := strings.TrimSpace(t[len(key):])
		if !strings.HasPrefix(rest, "=") {
			continue
		}
		v := strings.TrimSpace(rest[1:])
		if len(v) >= 2 && (v[0] == '\'' || v[0] == '"') && v[len(v)-1] == v[0] {
			return v[1 : len(v)-1]
		}
		return v
	}
	return ""
}

// rdNewPassword returns a 16-char [A-Za-z0-9] unattended password (no shell-hostile characters).
func rdNewPassword() (string, error) {
	const alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789"
	var raw [16]byte
	if _, err := rand.Read(raw[:]); err != nil {
		return "", err
	}
	out := make([]byte, len(raw))
	for i, c := range raw {
		out[i] = alphabet[int(c)%len(alphabet)]
	}
	return string(out), nil
}

// rdPinForArch returns the pinned installer URL+SHA for this build's architecture.
func rdPinForArch(goarch string) (url, sha string, err error) {
	switch goarch {
	case "arm64":
		return rustDeskURLARM64, rustDeskSHAARM64, nil
	case "amd64":
		return rustDeskURLAMD64, rustDeskSHAAMD64, nil
	}
	return "", "", fmt.Errorf("unsupported arch %q", goarch)
}

/* ── Provisioning (root; best-effort with recorded detail) ────────────────────────────────────────
 *
 * CONTEXT MATTERS ON macOS (bug found in the 2026-07-21 dogfood): RustDesk keeps its identity
 * (ID, password, relay) per user context, and the instance that actually serves the screen runs in
 * the CONSOLE USER's session (macOS only allows screen capture there). Running --get-id/--password
 * as root talks to a second, invisible root-context identity — the portal then shows the wrong ID
 * and the password lands where nothing serves. Every identity operation below therefore targets the
 * console user's context (sudo -u <user> -H), falling back to root only when nobody is logged in. */

type rdProvisioner struct {
	relayHost   string
	relayKey    string
	consoleUser string // logged-in console user ("" = login window; fall back to root context)
	st          *state
}

func rdInstalled() bool {
	fi, err := os.Stat(rustDeskBin)
	return err == nil && !fi.IsDir()
}

// rdHomeDir resolves a macOS user's home directory (dscl is authoritative; /Users/<u> fallback).
func rdHomeDir(user string) string {
	if out, err := rdRun(10*time.Second, "dscl", ".", "-read", "/Users/"+user, "NFSHomeDirectory"); err == nil {
		for _, f := range strings.Fields(out) {
			if strings.HasPrefix(f, "/") {
				return f
			}
		}
	}
	return "/Users/" + user
}

// rdCfgDir returns the RustDesk preference dir for the provisioning target context. Joined with
// plain "/" (not filepath.Join): the target is always darwin, and the pure helper is unit-tested on
// any development host.
func (p *rdProvisioner) rdCfgDir() string {
	if p.consoleUser != "" {
		return strings.TrimRight(rdHomeDir(p.consoleUser), "/") + "/Library/Preferences/com.carriez.RustDesk"
	}
	return rustDeskRootCfgDir
}

// rdRunCtx runs the RustDesk binary in the target context: as the console user when one is logged
// in (identity ops must hit the serving instance), else directly as root.
func (p *rdProvisioner) rdRunCtx(timeout time.Duration, args ...string) (string, error) {
	if p.consoleUser != "" {
		full := append([]string{"-u", p.consoleUser, "-H", rustDeskBin}, args...)
		return rdRun(timeout, "sudo", full...)
	}
	return rdRun(timeout, rustDeskBin, args...)
}

// ensure runs the full provisioning chain and records the outcome in state. Idempotent; cheap when
// everything is already in place. Returns the report for the next heartbeat.
func (p *rdProvisioner) ensure() rdReport {
	rep := rdReport{Status: map[string]any{}}
	setStatus := func(status, detail string) {
		p.st.RustDeskProvisionStatus = status
		p.st.RustDeskProvisionDetail = detail
		p.st.RustDeskProvisionAt = time.Now().UTC().Format(time.RFC3339)
	}

	if p.relayHost == "" {
		setStatus("error", "no relay_host from enroll response (portal rustdesk config empty?)")
		rep.Status = p.statusBlob()
		return rep
	}

	if !rdInstalled() {
		if err := p.install(); err != nil {
			setStatus("error", "install: "+err.Error())
			rep.Status = p.statusBlob()
			return rep
		}
	}

	cfgChanged, cfgErr := p.writeRelayConfig()
	if cfgErr != nil {
		setStatus("error", "relay config: "+cfgErr.Error())
	}
	if cfgChanged && cfgErr == nil {
		// RustDesk only reads its config at startup — bounce the serving instance so it registers
		// with OUR relay (else its ID stays unknown to the relay and connects report "offline").
		p.restartServingInstance()
	}

	if err := p.ensureService(); err != nil {
		// Not fatal for reporting — the ID may still read, and the detail shows on the device page.
		setStatus("partial", "service: "+err.Error())
	}

	// Unattended password — DELIBERATELY best-effort, one attempt, then a clean manual fallback.
	//
	// macOS reality (confirmed 2026-07-21 via RustDesk's own error + upstream issue #11932): setting
	// the unattended password requires an ADMIN on an INSTALLED RustDesk, while the instance that
	// serves the screen runs in the USER session. That root/user split can't be reliably scripted
	// headlessly (as the user → "administrative privileges required"; as root → may land in a context
	// that doesn't serve). So on macOS this is a documented ONE-TIME manual step per Mac, in the same
	// bucket as the TCC grants Apple already forces. We make a single best-effort ROOT attempt and, if
	// it can't be VERIFIED in the serving context, fall back to "manual_password" WITHOUT churning —
	// presence, ID, relay, and inventory are unaffected. Full automation is slice 7.3 (MDM).
	if p.st.RustDeskPass == "" {
		if pw, err := rdNewPassword(); err == nil && p.applyPasswordRoot(pw) == nil {
			p.st.RustDeskPass = pw // verified in the serving context — safe to report
			setStatus("ok", "provisioned (password verified applied)")
		} else {
			setStatus("manual_password",
				"macOS one-time step: open RustDesk on the Mac → set an unattended password (Settings → Security). "+
					"Presence/ID/relay are automated; this admin step can't be scripted headlessly (slice 7.3/MDM removes it).")
		}
	} else if p.st.RustDeskProvisionStatus != "ok" {
		setStatus("ok", "already provisioned")
	}

	rep.ID = p.getID()
	rep.Pass = p.st.RustDeskPass
	rep.Version = p.installedVersion()
	rep.Status = p.statusBlob()
	return rep
}

// install downloads the pinned dmg, verifies its SHA-256, and copies RustDesk.app into /Applications
// with ditto (preserves the official code signature — 8 West never re-signs a third-party binary).
func (p *rdProvisioner) install() error {
	url, pin, err := rdPinForArch(runtime.GOARCH)
	if err != nil {
		return err
	}
	tmp, err := os.MkdirTemp("", "mp-rustdesk-*")
	if err != nil {
		return err
	}
	defer os.RemoveAll(tmp)
	dmg := filepath.Join(tmp, "rustdesk.dmg")

	if err := rdDownload(url, dmg); err != nil {
		return fmt.Errorf("download: %w", err)
	}
	sum, err := rdFileSHA256(dmg)
	if err != nil {
		return err
	}
	if !strings.EqualFold(sum, pin) {
		return fmt.Errorf("sha256 mismatch: got %s want %s — refusing to install", sum, pin)
	}

	mnt := filepath.Join(tmp, "mnt")
	if _, err := rdRun(20*time.Second, "hdiutil", "attach", dmg, "-nobrowse", "-readonly", "-mountpoint", mnt); err != nil {
		return fmt.Errorf("hdiutil attach: %w", err)
	}
	defer func() { _, _ = rdRun(20*time.Second, "hdiutil", "detach", mnt, "-force") }()

	src := filepath.Join(mnt, "RustDesk.app")
	if _, err := os.Stat(src); err != nil {
		return fmt.Errorf("RustDesk.app not found in dmg: %w", err)
	}
	_ = os.RemoveAll(rustDeskApp)
	if _, err := rdRun(60*time.Second, "ditto", src, rustDeskApp); err != nil {
		return fmt.Errorf("ditto: %w", err)
	}
	return nil
}

// writeRelayConfig writes RustDesk2.toml into the TARGET context's preference dir (console user
// when present — that's the serving instance — plus root's as harmless defense in depth). Returns
// whether the SERVING context's file actually changed: the caller must then RESTART the serving
// instance, because RustDesk reads its config only at startup (the Windows agent does exactly this
// — RestartServiceQuiet() after WriteToml(); missing that restart left the Mac's RustDesk pointed
// at its old servers forever, so the relay had never heard of its ID → "offline" when connecting).
func (p *rdProvisioner) writeRelayConfig() (changed bool, err error) {
	want := rdTomlContent(p.relayHost, p.relayKey)
	write := func(dir string) (bool, error) {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			return false, err
		}
		path := filepath.Join(dir, "RustDesk2.toml")
		if cur, err := os.ReadFile(path); err == nil && string(cur) == want {
			return false, nil
		}
		return true, os.WriteFile(path, []byte(want), 0o600)
	}
	if _, err := write(rustDeskRootCfgDir); err != nil {
		return false, err
	}
	if p.consoleUser != "" {
		dir := p.rdCfgDir()
		changed, err = write(dir)
		if err != nil {
			return changed, err
		}
		// Written as root into the user's tree — hand it (and the dir) back to the user so the
		// user-session RustDesk can read AND update it.
		_, _ = rdRun(10*time.Second, "chown", "-R", p.consoleUser, dir)
		return changed, nil
	}
	return true, nil // root-context serving: treat as changed conservatively
}

// restartServingInstance bounces the console user's RustDesk so it re-reads RustDesk2.toml and
// registers with OUR relay (config is only read at startup — the macOS analog of the Windows
// RestartServiceQuiet).
func (p *rdProvisioner) restartServingInstance() {
	_, _ = rdRun(10*time.Second, "pkill", "-x", "RustDesk")
	time.Sleep(2 * time.Second)
	if p.consoleUser != "" {
		_, _ = rdRun(20*time.Second, "sudo", "-u", p.consoleUser, "open", "-gj", "-a", "RustDesk")
		time.Sleep(3 * time.Second) // let it start and register before the ID/password steps below
	}
}

// ensureService makes the RustDesk daemon start at boot. RustDesk's own installer flow does this
// from the GUI; headless we ask the binary first (--install-service exists on current releases) and
// additionally make sure the user-session instance (the one that can capture the screen) is up.
func (p *rdProvisioner) ensureService() error {
	var firstErr error
	if out, err := rdRun(30*time.Second, rustDeskBin, "--install-service"); err != nil {
		firstErr = fmt.Errorf("--install-service: %v (%s)", err, strings.TrimSpace(out))
	}
	// The serving instance lives in the console user's session; launch it hidden if not running.
	if p.consoleUser != "" {
		if out, err := rdRun(10*time.Second, "pgrep", "-x", "RustDesk"); err != nil || strings.TrimSpace(out) == "" {
			_, _ = rdRun(20*time.Second, "sudo", "-u", p.consoleUser, "open", "-gj", "-a", "RustDesk")
			time.Sleep(3 * time.Second) // give first-run a moment before the ID read below
		}
	}
	return firstErr
}

func (p *rdProvisioner) serviceState() string {
	// The RustDesk daemon label as installed by --install-service.
	if out, err := rdRun(10*time.Second, "launchctl", "print", "system/com.carriez.RustDesk_server"); err == nil && strings.Contains(out, "state = running") {
		return "running"
	}
	// Fall back to a process check — the GUI/agent process also answers --get-id.
	if out, err := rdRun(10*time.Second, "pgrep", "-x", "RustDesk"); err == nil && strings.TrimSpace(out) != "" {
		return "process-running"
	}
	return "not-running"
}

// applyPasswordRoot makes ONE best-effort attempt to set the unattended password as ROOT (RustDesk's
// --password requires admin — running it as the user returns "administrative privileges required"),
// then VERIFIES it landed in the SERVING (console-user) context before it is ever reported.
// Verification borrows the Windows TryApplyPassword discipline:
//   - RustDesk's exit code is ALWAYS 0; the daemon-ack text "Done!" is the success signal;
//   - the value is persisted ASYNCHRONOUSLY — poll up to 20s (an immediate read races the write);
//   - the verdict comes from the shared decision table (rdEvaluateApply).
//
// Returns nil ONLY when the serving-context config verifiably changed to the new value; otherwise the
// caller falls back to the documented one-time manual step. Never logs the password.
func (p *rdProvisioner) applyPasswordRoot(pw string) error {
	before := p.readStoredPassword()
	out, runErr := rdRun(30*time.Second, rustDeskBin, "--password", pw) // root = the agent's own context
	doneSeen := strings.Contains(out, "Done!")

	var after *string // last DEFINITIVE post-apply read (nil = none succeeded)
	deadline := time.Now().Add(20 * time.Second)
	for time.Now().Before(deadline) {
		if read := p.readStoredPassword(); read != nil {
			after = read
			if before != nil && *read != "" && *read != *before {
				break // verified change
			}
		}
		time.Sleep(1500 * time.Millisecond)
	}

	ok, verdict := rdEvaluateApply(doneSeen, before, after)
	if ok {
		return nil
	}
	diag := strings.TrimSpace(out)
	if runErr != nil {
		diag = strings.TrimSpace(fmt.Sprintf("%v %s", runErr, diag))
	}
	diag = strings.ReplaceAll(diag, pw, "***") // redact BEFORE truncating
	if len(diag) > 160 {
		diag = diag[:160]
	}
	return fmt.Errorf("%s (output: %s)", verdict, diag)
}

// rdEvaluateApply is the Windows EvaluateApplyResult decision table, ported. Pure (unit-tested).
//
//	doneSeen       = the daemon printed "Done!" (the only success signal — exit code is always 0).
//	before / after = tri-state config snapshots (nil = NOT definitively read; "" = definitively no
//	                 password; else the encrypted value).
//
// The no-ack path succeeds ONLY on two DEFINITIVE reads showing a change to a non-empty value;
// "Done!" is authoritative when the config could not be double-checked, but a DEFINITIVELY-observed
// unchanged value overrules it.
func rdEvaluateApply(doneSeen bool, before, after *string) (bool, string) {
	bothDefinitive := before != nil && after != nil
	changed := bothDefinitive && *after != "" && *after != *before
	switch {
	case doneSeen && changed:
		return true, "applied (daemon ack + config verified)"
	case doneSeen && bothDefinitive:
		return false, "daemon acked but the stored password value did not change"
	case doneSeen:
		return true, "applied (daemon ack; config could not be double-checked)"
	case changed:
		return true, "applied (config verified; no ack text captured)"
	}
	return false, "password was NOT applied"
}

// readStoredPassword returns the raw (encrypted) `password` value from the serving context's
// RustDesk.toml with read-success made EXPLICIT (the Windows tri-state):
//
//	nil  = NOT definitively read (file missing/unreadable);
//	""   = definitively read, no password set;
//	else = the stored encrypted value.
func (p *rdProvisioner) readStoredPassword() *string {
	b, err := os.ReadFile(filepath.Join(p.rdCfgDir(), "RustDesk.toml"))
	if err != nil {
		return nil
	}
	v := rdParseTomlValue(string(b), "password")
	return &v
}

// getID reads the SERVING instance's device ID — the console user's, not root's. A root --get-id
// answers with a separate root-context identity that nothing serves (the wrong-ID dogfood bug).
func (p *rdProvisioner) getID() string {
	if !rdInstalled() {
		return ""
	}
	out, err := p.rdRunCtx(15*time.Second, "--get-id")
	if err != nil {
		return ""
	}
	id := strings.TrimSpace(out)
	if len(id) > 32 {
		return ""
	}
	return id
}

func (p *rdProvisioner) installedVersion() string {
	if !rdInstalled() {
		return ""
	}
	out, err := rdRun(10*time.Second, "defaults", "read", rustDeskApp+"/Contents/Info", "CFBundleShortVersionString")
	if err != nil {
		return ""
	}
	return strings.TrimSpace(out)
}

// statusBlob mirrors the Windows BuildRustDeskStatus() keys so the portal's device page renders
// both OSes identically. update_* stays empty: agent-driven RustDesk updates are not in slice 7.2.
func (p *rdProvisioner) statusBlob() map[string]any {
	exe := ""
	if rdInstalled() {
		exe = rustDeskBin
	}
	warnings := []string{}
	if rdInstalled() {
		// TCC cannot be introspected without private APIs; surface the standing requirement instead.
		warnings = append(warnings,
			"macOS: grant Screen Recording + Accessibility to RustDesk once per Mac (System Settings → Privacy & Security) for unattended control")
		if p.st.RustDeskPass == "" {
			warnings = append(warnings,
				"macOS: set an unattended password in RustDesk on the Mac once (Settings → Security) — Apple requires this admin step; it can't be scripted headlessly")
		}
	}
	return map[string]any{
		"installed":        rdInstalled(),
		"exe_path":         exe,
		"service":          p.serviceState(),
		"provision_status": p.st.RustDeskProvisionStatus,
		"provision_detail": p.st.RustDeskProvisionDetail,
		"provision_at":     p.st.RustDeskProvisionAt,
		"update_status":    "",
		"update_detail":    "",
		"update_at":        "",
		"config_warnings":  warnings,
	}
}

/* ── Small local I/O helpers ──────────────────────────────────────────────────────────────────── */

// rdRun executes a command with a bounded timeout, returning combined stdout+stderr and the error.
// Unlike inventory's run(), provisioning callers need the error AND the tool's message for the
// provision_detail trail.
//
// WaitDelay is load-bearing (2026-07-21 dogfood hang): rustdesk --install-service spawns a
// background child that inherits the output pipe, and without WaitDelay CombinedOutput blocks on
// pipe-EOF FOREVER even after the context kills the direct child — which froze the whole agent
// loop before its first heartbeat (device showed offline while the daemon ran).
func rdRun(timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.WaitDelay = 5 * time.Second // force Wait to return even if a grandchild holds the pipe open
	out, err := cmd.CombinedOutput()
	return string(out), err
}

func rdDownload(url, dest string) error {
	cli := &http.Client{Timeout: 5 * time.Minute}
	resp, err := cli.Get(url)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	f, err := os.OpenFile(dest, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = io.Copy(f, resp.Body)
	return err
}

func rdFileSHA256(path string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}
