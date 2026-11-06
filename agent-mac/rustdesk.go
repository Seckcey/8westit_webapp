package main

// macOS Remote In uses a reviewed RustDesk artifact, embedded launchd definitions, narrowly managed
// relay settings, and no plaintext credential transport. Apple privacy consent remains outside the
// daemon's local-evidence boundary.

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	rustDeskVersionPinned = "1.4.8"
	// Official release assets, byte-verified on 2026-08-14. Uppercase hex keeps public pins from
	// looking like repository secrets to generic scanners. Downloads are per-architecture byte pins.
	// A pre-existing install follows the explicit vendor-trust policy instead: exact version/bundle/
	// team/architecture, strict signature, Gatekeeper, and a well-formed CDHash that binds its receipt
	// generation; the CDHash itself is not a second hard-coded artifact pin.
	rustDeskURLARM64 = "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-aarch64.dmg"
	rustDeskSHAARM64 = "7F8ACFB0DCAB21D4C8FE570902BE70A02ED0DB007DAA5EBFE1E0119487A5FC17"
	rustDeskURLAMD64 = "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-x86_64.dmg"
	rustDeskSHAAMD64 = "FE2E692DB3171F96D1DCC1C1FEEEF121F2C1E6B7A9510FE0735C51E564632520"

	rustDeskApp        = "/Applications/RustDesk.app"
	rustDeskBin        = "/Applications/RustDesk.app/Contents/MacOS/RustDesk"
	rustDeskServiceBin = "/Applications/RustDesk.app/Contents/MacOS/service"
	rustDeskWorkDir    = "/Applications/RustDesk.app/Contents/MacOS/"

	rustDeskRootCfgDir     = "/var/root/Library/Preferences/com.carriez.RustDesk"
	rustDeskDaemonPath     = "/Library/LaunchDaemons/com.carriez.RustDesk_service.plist"
	rustDeskAgentPath      = "/Library/Application Support/8WestIT/AgentRuntime/com.carriez.RustDesk_server.plist"
	rustDeskDaemonLabel    = "com.carriez.RustDesk_service"
	rustDeskAgentLabel     = "com.carriez.RustDesk_server"
	rdSafetyCleanupTimeout = 60 * time.Second
)

var errRDGlobalAgentConflict = errors.New("global RustDesk LaunchAgent conflict requires manual cleanup and reboot")

// Provenance: rustdesk/rustdesk tag 1.4.8,
// https://github.com/rustdesk/rustdesk/blob/1.4.8/src/platform/privileges_scripts/daemon.plist and
// https://github.com/rustdesk/rustdesk/blob/1.4.8/src/platform/privileges_scripts/agent.plist,
// cross-checked against the pinned DMGs above.
// These embedded derivatives execute the bundled service directly instead of through /bin/sh and
// intentionally omit upstream's unsafe root-owned /tmp log paths. Labels, bundle association,
// arguments preserve upstream 1.4.8's exact casing. M1 intentionally narrows the session type to
// Aqua: LoginWindow is not a portal-modeled serving context and must not create an unattended endpoint.
// https://github.com/rustdesk/rustdesk/blob/1.4.8/LICENCE identifies the upstream project as AGPLv3;
// distribution still requires
// the separate third-party notice/license review gate and this comment makes no broader legal claim.
const rustDeskDaemonPlistV148 = `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>com.carriez.RustDesk_service</string>
  <key>AssociatedBundleIdentifiers</key><string>com.carriez.rustdesk</string>
  <key>KeepAlive</key><true/>
  <key>ThrottleInterval</key><integer>1</integer>
  <key>ProgramArguments</key><array>
    <string>/Applications/RustDesk.app/Contents/MacOS/service</string>
  </array>
  <key>RunAtLoad</key><true/>
  <key>WorkingDirectory</key><string>/Applications/RustDesk.app/Contents/MacOS/</string>
</dict>
</plist>
`

const rustDeskAgentPlistV148 = `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>com.carriez.RustDesk_server</string>
  <key>AssociatedBundleIdentifiers</key><string>com.carriez.rustdesk</string>
  <key>LimitLoadToSessionType</key><array><string>Aqua</string></array>
  <key>KeepAlive</key><dict>
    <key>SuccessfulExit</key><false/>
    <key>AfterInitialDemand</key><false/>
  </dict>
  <key>ThrottleInterval</key><integer>1</integer>
  <key>ProgramArguments</key><array>
    <string>/Applications/RustDesk.app/Contents/MacOS/RustDesk</string><string>--server</string>
  </array>
  <key>WorkingDirectory</key><string>/Applications/RustDesk.app/Contents/MacOS/</string>
  <key>ProcessType</key><string>Interactive</string>
</dict>
</plist>
`

type rdReport struct {
	ID      string
	Version string
	Status  map[string]any
	// ManagedCredential is set only for one outgoing heartbeat from rdCredentialHandoff.offer.
	ManagedCredential string
}

type rdCommandRunner func(context.Context, time.Duration, string, ...string) (string, error)

type rdCommandSpec struct {
	Name string
	Args []string
}

type rdArtifactEvidence struct {
	PresentKnown    bool
	Present         bool
	Version         string
	BundleID        string
	TeamID          string
	CDHash          string
	Architecture    string
	SignatureKnown  bool
	SignatureValid  bool
	GatekeeperKnown bool
	GatekeeperValid bool
}

func (e rdArtifactEvidence) trustedFor(expectedArchitecture string) bool {
	return (expectedArchitecture == "arm64" || expectedArchitecture == "x86_64") &&
		e.PresentKnown && e.Present && e.Version == rustDeskVersionPinned &&
		e.BundleID == rustDeskBundleIDPinned && e.TeamID == rustDeskTeamIDPinned &&
		validCDHash(e.CDHash) &&
		e.SignatureKnown && e.SignatureValid && e.GatekeeperKnown && e.GatekeeperValid &&
		e.Architecture == expectedArchitecture
}

func validCDHash(value string) bool {
	if len(value) < 40 || len(value) > 64 || len(value)%2 != 0 {
		return false
	}
	for _, char := range value {
		if !((char >= '0' && char <= '9') || (char >= 'a' && char <= 'f')) {
			return false
		}
	}
	return true
}

func rdExpectedArchitecture(goarch string) string {
	switch goarch {
	case "arm64":
		return "arm64"
	case "amd64", "x86_64":
		return "x86_64"
	default:
		return "unknown"
	}
}

func rdArtifactValidationPlan(appPath string) []rdCommandSpec {
	bin := path.Join(appPath, "Contents", "MacOS", "RustDesk")
	info := path.Join(appPath, "Contents", "Info.plist")
	return []rdCommandSpec{
		{Name: "/usr/libexec/PlistBuddy", Args: []string{"-c", "Print :CFBundleShortVersionString", info}},
		{Name: "/usr/libexec/PlistBuddy", Args: []string{"-c", "Print :CFBundleIdentifier", info}},
		{Name: "codesign", Args: []string{"-dv", "--verbose=4", appPath}},
		{Name: "codesign", Args: []string{"--verify", "--deep", "--strict", appPath}},
		{Name: "spctl", Args: []string{"--assess", "--type", "execute", appPath}},
		{Name: "lipo", Args: []string{"-archs", bin}},
	}
}

func rdInspectArtifact(ctx context.Context, appPath string, run rdCommandRunner) rdArtifactEvidence {
	var evidence rdArtifactEvidence
	if exists, safe := rdArtifactLayoutSafe(appPath); exists {
		evidence.PresentKnown = true
		evidence.Present = safe
	} else {
		evidence.PresentKnown = true
	}
	if !evidence.Present {
		return evidence
	}
	plan := rdArtifactValidationPlan(appPath)
	if out, err := run(ctx, 5*time.Second, plan[0].Name, plan[0].Args...); err == nil {
		evidence.Version = strings.TrimSpace(out)
	}
	if out, err := run(ctx, 5*time.Second, plan[1].Name, plan[1].Args...); err == nil {
		evidence.BundleID = strings.TrimSpace(out)
	}
	if details, err := run(ctx, 8*time.Second, plan[2].Name, plan[2].Args...); err == nil {
		evidence.TeamID = parseCodeSignValue(details, "TeamIdentifier")
		evidence.CDHash = parseCodeSignValue(details, "CDHash")
	}
	_, signatureErr := run(ctx, 15*time.Second, plan[3].Name, plan[3].Args...)
	evidence.SignatureKnown = ctx.Err() == nil
	evidence.SignatureValid = signatureErr == nil
	_, gatekeeperErr := run(ctx, 15*time.Second, plan[4].Name, plan[4].Args...)
	evidence.GatekeeperKnown = ctx.Err() == nil
	evidence.GatekeeperValid = gatekeeperErr == nil
	if out, err := run(ctx, 8*time.Second, plan[5].Name, plan[5].Args...); err == nil {
		evidence.Architecture = rdParseLipoArchitecture(out)
	}
	return evidence
}

func rdArtifactLayoutSafe(appPath string) (exists, safe bool) {
	appInfo, err := os.Lstat(appPath)
	if err != nil {
		return !os.IsNotExist(err), false
	}
	if !appInfo.IsDir() || appInfo.Mode()&os.ModeSymlink != 0 || !rdArtifactMetadataSafe(appInfo) {
		return true, false
	}
	paths := []struct {
		path string
		dir  bool
	}{
		{filepath.Join(appPath, "Contents"), true},
		{filepath.Join(appPath, "Contents", "MacOS"), true},
		{filepath.Join(appPath, "Contents", "Info.plist"), false},
		{filepath.Join(appPath, "Contents", "MacOS", "RustDesk"), false},
		{filepath.Join(appPath, "Contents", "MacOS", "service"), false},
	}
	for _, item := range paths {
		info, statErr := os.Lstat(item.path)
		if statErr != nil || info.Mode()&os.ModeSymlink != 0 || item.dir != info.IsDir() ||
			(!item.dir && !info.Mode().IsRegular()) || !rdArtifactMetadataSafe(info) {
			return true, false
		}
	}
	return true, true
}

func rdParseLipoArchitecture(output string) string {
	value := strings.TrimSpace(output)
	// `lipo -archs` normally emits only architecture tokens. Accept the verbose single-arch form
	// used by older lipo implementations as well, but reject extra, mixed, or unknown slices rather
	// than silently selecting one architecture from a fat/unreviewed binary.
	if colon := strings.LastIndex(value, ":"); colon >= 0 {
		value = strings.TrimSpace(value[colon+1:])
	}
	fields := strings.Fields(value)
	if len(fields) != 1 || fields[0] != "arm64" && fields[0] != "x86_64" {
		return "unknown"
	}
	return fields[0]
}

func rdInstalled() bool {
	info, err := os.Lstat(rustDeskBin)
	return err == nil && info.Mode().IsRegular() && info.Mode()&os.ModeSymlink == 0
}

func rdPinForArch(goarch string) (url, sha string, err error) {
	switch goarch {
	case "arm64":
		return rustDeskURLARM64, rustDeskSHAARM64, nil
	case "amd64":
		return rustDeskURLAMD64, rustDeskSHAAMD64, nil
	default:
		return "", "", fmt.Errorf("unsupported architecture")
	}
}

/* Narrow TOML ownership ----------------------------------------------------------------------- */

func rdTomlContent(relayHost, relayKey string) string {
	merged, _ := rdMergeRelayConfig("", relayHost, relayKey)
	return merged
}

func rdParseTomlValue(content, key string) string {
	for _, section := range []string{"", "options"} {
		if value, ok := rdTomlValueInSection(content, section, key); ok {
			return value
		}
	}
	return ""
}

func rdTomlValueInSection(content, wantedSection, wantedKey string) (string, bool) {
	if !rdTomlFormatSupported(content) {
		return "", false
	}
	section := ""
	for _, line := range strings.Split(strings.ReplaceAll(content, "\r\n", "\n"), "\n") {
		if parsed, ok := rdTomlSection(line); ok {
			section = parsed
			continue
		}
		if section != wantedSection {
			continue
		}
		key, value, ok := rdTomlAssignment(line)
		if ok && key == wantedKey {
			return value, true
		}
	}
	return "", false
}

func rdTomlSection(line string) (string, bool) {
	trimmed := strings.TrimSpace(line)
	if closeAt := strings.Index(trimmed, "]"); closeAt >= 0 {
		rest := strings.TrimSpace(trimmed[closeAt+1:])
		if rest == "" || strings.HasPrefix(rest, "#") {
			trimmed = strings.TrimSpace(trimmed[:closeAt+1])
		}
	}
	if len(trimmed) >= 2 && strings.HasPrefix(trimmed, "[") && strings.HasSuffix(trimmed, "]") &&
		!strings.HasPrefix(trimmed, "[[") {
		return strings.TrimSpace(trimmed[1 : len(trimmed)-1]), true
	}
	return "", false
}

func rdTomlFormatSupported(content string) bool {
	for _, line := range strings.Split(strings.ReplaceAll(content, "\r\n", "\n"), "\n") {
		trimmed := strings.TrimSpace(line)
		if trimmed == "" || strings.HasPrefix(trimmed, "#") {
			continue
		}
		// The narrow lossless editor intentionally declines multiline strings and array tables. A
		// managed-looking line inside either construct must never be mistaken for a real assignment.
		if strings.Contains(trimmed, `"""`) || strings.Contains(trimmed, `'''`) ||
			strings.HasPrefix(trimmed, "[[") {
			return false
		}
		if strings.HasPrefix(trimmed, "[") {
			if _, ok := rdTomlSection(trimmed); !ok {
				return false
			}
		}
	}
	return true
}

func rdTomlAssignment(line string) (string, string, bool) {
	trimmed := strings.TrimSpace(line)
	if trimmed == "" || strings.HasPrefix(trimmed, "#") {
		return "", "", false
	}
	parts := strings.SplitN(trimmed, "=", 2)
	if len(parts) != 2 {
		return "", "", false
	}
	key := strings.TrimSpace(parts[0])
	if len(key) >= 2 && ((key[0] == '\'' && key[len(key)-1] == '\'') ||
		(key[0] == '"' && key[len(key)-1] == '"')) {
		key = key[1 : len(key)-1]
	}
	value := strings.TrimSpace(parts[1])
	if comment := strings.Index(value, " #"); comment >= 0 {
		value = strings.TrimSpace(value[:comment])
	}
	if len(value) >= 2 && ((value[0] == '\'' && value[len(value)-1] == '\'') ||
		(value[0] == '"' && value[len(value)-1] == '"')) {
		value = value[1 : len(value)-1]
	}
	return key, value, true
}

func rdValidateRelay(host, key string) error {
	if host == "" {
		return errors.New("relay host missing")
	}
	if len(host) > 253 || strings.TrimSpace(host) != host || net.ParseIP(host) != nil && net.ParseIP(host).To4() == nil {
		return errors.New("relay host rejected")
	}
	if net.ParseIP(host) == nil {
		for _, label := range strings.Split(host, ".") {
			if len(label) == 0 || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
				return errors.New("relay host rejected")
			}
			for _, r := range label {
				if !((r >= 'a' && r <= 'z') || (r >= 'A' && r <= 'Z') || (r >= '0' && r <= '9') || r == '-') {
					return errors.New("relay host rejected")
				}
			}
		}
	}
	if len(key) > 2048 {
		return errors.New("relay key rejected")
	}
	for _, r := range key {
		if r < 0x20 || r > 0x7e || r == '\'' {
			return errors.New("relay key rejected")
		}
	}
	return nil
}

func rdMergeRelayConfig(content, relayHost, relayKey string) (string, error) {
	if err := rdValidateRelay(relayHost, relayKey); err != nil {
		return "", err
	}
	if !rdTomlFormatSupported(content) {
		return "", errors.New("unsupported TOML construct; preserving original")
	}
	content = strings.ReplaceAll(content, "\r\n", "\n")
	lines := strings.Split(content, "\n")
	if len(lines) > 0 && lines[len(lines)-1] == "" {
		lines = lines[:len(lines)-1]
	}
	topDesired := []struct{ key, line string }{
		{"rendezvous_server", "rendezvous_server = '" + relayHost + ":21116'"},
	}
	optionDesired := []struct{ key, line string }{
		{"custom-rendezvous-server", "custom-rendezvous-server = '" + relayHost + "'"},
		{"relay-server", "relay-server = '" + relayHost + "'"},
		{"api-server", "api-server = ''"},
		{"key", "key = '" + relayKey + "'"},
	}
	topKeys := map[string]bool{"rendezvous_server": true}
	optionKeys := map[string]bool{
		"custom-rendezvous-server": true, "relay-server": true, "api-server": true,
		"key": true, "stop-service": true,
	}
	seenTop, seenOptions := map[string]bool{}, map[string]bool{}
	out := make([]string, 0, len(lines)+8)
	section := ""
	topFlushed, optionsFound, optionsFlushed := false, false, false
	flushTop := func() {
		if topFlushed {
			return
		}
		for _, item := range topDesired {
			if !seenTop[item.key] {
				out = append(out, item.line)
			}
		}
		topFlushed = true
	}
	flushOptions := func() {
		if optionsFlushed {
			return
		}
		for _, item := range optionDesired {
			if !seenOptions[item.key] {
				out = append(out, item.line)
			}
		}
		optionsFlushed = true
	}
	for _, line := range lines {
		if next, ok := rdTomlSection(line); ok {
			if section == "" {
				flushTop()
			}
			if section == "options" {
				flushOptions()
			}
			section = next
			if section == "options" {
				optionsFound = true
			}
			out = append(out, line)
			continue
		}
		key, _, assignment := rdTomlAssignment(line)
		switch {
		case assignment && section == "" && topKeys[key]:
			if !seenTop[key] {
				for _, item := range topDesired {
					if item.key == key {
						out = append(out, item.line)
						break
					}
				}
				seenTop[key] = true
			}
		case assignment && section == "options" && optionKeys[key]:
			if key != "stop-service" && !seenOptions[key] {
				for _, item := range optionDesired {
					if item.key == key {
						out = append(out, item.line)
						break
					}
				}
				seenOptions[key] = true
			}
		default:
			out = append(out, line)
		}
	}
	if section == "" {
		flushTop()
	}
	if section == "options" {
		flushOptions()
	}
	if !optionsFound {
		if len(out) > 0 && strings.TrimSpace(out[len(out)-1]) != "" {
			out = append(out, "")
		}
		out = append(out, "[options]")
		optionsFlushed = false
		flushOptions()
	}
	return strings.Join(out, "\n") + "\n", nil
}

// rdScrubRemoteAccessConfig is the uninstall-side inverse of the narrow relay merge. It removes
// only fields that can recreate Milepost's unattended RustDesk path, preserving every unrelated
// line and failing closed on TOML constructs the lossless editor cannot safely interpret.
func rdScrubRemoteAccessConfig(content string, credentialFile bool) (string, bool, error) {
	if !rdTomlFormatSupported(content) {
		return "", false, errors.New("unsupported TOML construct; preserving original")
	}
	content = strings.ReplaceAll(content, "\r\n", "\n")
	lines := strings.Split(content, "\n")
	if len(lines) > 0 && lines[len(lines)-1] == "" {
		lines = lines[:len(lines)-1]
	}
	section := ""
	changed := false
	out := make([]string, 0, len(lines))
	for _, line := range lines {
		if next, ok := rdTomlSection(line); ok {
			section = next
			out = append(out, line)
			continue
		}
		key, _, assignment := rdTomlAssignment(line)
		remove := false
		if assignment {
			if credentialFile {
				remove = section == "" && (key == "password" || key == "salt")
			} else {
				remove = section == "" && key == "rendezvous_server" ||
					section == "options" && (key == "custom-rendezvous-server" || key == "relay-server" ||
						key == "api-server" || key == "key" || key == "stop-service")
			}
		}
		if remove {
			changed = true
			continue
		}
		out = append(out, line)
	}
	if len(out) == 0 {
		return "", changed, nil
	}
	return strings.Join(out, "\n") + "\n", changed, nil
}

type rdConsoleContext struct {
	User string
	UID  int
	GID  int
	Home string
}

const maxRustDeskCleanupUIDs = maxRustDeskManagedUIDs + 1

func normalizeRustDeskCleanupUIDs(ids []int) ([]int, error) {
	seen := map[int]bool{}
	out := make([]int, 0, len(ids))
	for _, uid := range ids {
		if uid <= 0 {
			return nil, errors.New("invalid RustDesk cleanup UID")
		}
		if !seen[uid] {
			seen[uid] = true
			out = append(out, uid)
		}
	}
	if len(out) > maxRustDeskCleanupUIDs {
		return nil, errors.New("RustDesk cleanup UID set exceeds bound")
	}
	sort.Ints(out)
	return out, nil
}

func rdResolveUIDContext(ctx context.Context, run rdCommandRunner, uid int) (rdConsoleContext, error) {
	if uid <= 0 {
		return rdConsoleContext{}, errors.New("invalid RustDesk cleanup UID")
	}
	userOut, err := run(ctx, 5*time.Second, "id", "-nu", strconv.Itoa(uid))
	if err != nil {
		return rdConsoleContext{}, err
	}
	console, ok := rdResolveUserContext(ctx, run, strings.TrimSpace(userOut))
	if !ok || console.UID != uid {
		return rdConsoleContext{}, errors.New("RustDesk cleanup user binding could not be verified")
	}
	return console, nil
}

func rdScrubRemoteAccess(ctx context.Context, ids []int, run rdCommandRunner, access rdConfigAccess) error {
	ids, err := normalizeRustDeskCleanupUIDs(ids)
	if err != nil {
		return err
	}
	defaults := rdDefaultConfigAccess()
	if run == nil {
		run = rdRunContext
	}
	if access.read == nil {
		access.read = defaults.read
	}
	if access.readUser == nil {
		access.readUser = defaults.readUser
	}
	if access.writeRoot == nil {
		access.writeRoot = defaults.writeRoot
	}
	if access.writeUser == nil {
		access.writeUser = defaults.writeUser
	}

	type scrubTarget struct {
		path       string
		credential bool
		user       bool
		console    rdConsoleContext
	}
	targets := []scrubTarget{
		{path: filepath.Join(rustDeskRootCfgDir, "RustDesk2.toml")},
		{path: filepath.Join(rustDeskRootCfgDir, "RustDesk.toml"), credential: true},
	}
	for _, uid := range ids {
		console, resolveErr := rdResolveUIDContext(ctx, run, uid)
		if resolveErr != nil {
			return resolveErr
		}
		dir := filepath.Join(console.Home, "Library", "Preferences", "com.carriez.RustDesk")
		targets = append(targets,
			scrubTarget{path: filepath.Join(dir, "RustDesk2.toml"), user: true, console: console},
			scrubTarget{path: filepath.Join(dir, "RustDesk.toml"), credential: true, user: true, console: console})
	}

	for _, target := range targets {
		read := func() ([]byte, bool, error) {
			if target.user {
				return access.readUser(ctx, target.console, target.path)
			}
			return access.read(ctx, target.path, rdMaxConfigBytes)
		}
		current, exists, readErr := read()
		if readErr != nil {
			return readErr
		}
		if !exists {
			continue
		}
		cleaned, changed, scrubErr := rdScrubRemoteAccessConfig(string(current), target.credential)
		if scrubErr != nil {
			return scrubErr
		}
		if changed {
			select {
			case <-ctx.Done():
				return ctx.Err()
			default:
			}
			if target.user {
				scrubErr = access.writeUser(ctx, target.console, target.path, []byte(cleaned))
			} else {
				scrubErr = access.writeRoot(target.path, []byte(cleaned))
			}
			if scrubErr != nil {
				return scrubErr
			}
		}
		// Re-open through the same bounded/no-follow authority seam. Definitions and ownership
		// evidence are deletable only when latent access fields are provably absent.
		verified, stillExists, verifyErr := read()
		if verifyErr != nil {
			return verifyErr
		}
		if stillExists {
			_, latent, verifyErr := rdScrubRemoteAccessConfig(string(verified), target.credential)
			if verifyErr != nil || latent {
				if verifyErr != nil {
					return verifyErr
				}
				return errors.New("RustDesk remote-access field cleanup was not verified")
			}
		}
	}
	return nil
}

func rdInternalAccessScrub(args []string) error {
	if rdEffectiveUID() != 0 {
		return errors.New("RustDesk access cleanup requires root")
	}
	if len(args) > maxRustDeskCleanupUIDs {
		return errors.New("RustDesk cleanup UID set exceeds bound")
	}
	ids := make([]int, 0, len(args))
	for _, value := range args {
		uid, err := strconv.Atoi(value)
		if err != nil || uid <= 0 {
			return errors.New("invalid RustDesk cleanup UID")
		}
		ids = append(ids, uid)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
	defer cancel()
	return rdScrubRemoteAccess(ctx, ids, rdRunContext, rdDefaultConfigAccess())
}

func rdInternalManagedUIDs(destination io.Writer) error {
	if rdEffectiveUID() != 0 {
		return errors.New("RustDesk managed-session read requires root")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	ids, err := loadRustDeskCleanupUIDs(ctx)
	if err != nil {
		return err
	}
	for _, uid := range ids {
		if _, err := fmt.Fprintln(destination, uid); err != nil {
			return err
		}
	}
	return nil
}

func rdResolveConsoleContext(ctx context.Context, run rdCommandRunner) (rdConsoleContext, bool) {
	userOut, err := run(ctx, 5*time.Second, "stat", "-f%Su", "/dev/console")
	if err != nil {
		return rdConsoleContext{}, false
	}
	user := strings.TrimSpace(userOut)
	return rdResolveUserContext(ctx, run, user)
}

func rdResolveUserContext(ctx context.Context, run rdCommandRunner, user string) (rdConsoleContext, bool) {
	console := rdConsoleContext{User: strings.TrimSpace(user)}
	if console.User == "" || console.User == "root" || console.User == "loginwindow" ||
		strings.ContainsAny(console.User, "/\\\r\n\x00") {
		return rdConsoleContext{}, false
	}
	uidOut, err := run(ctx, 5*time.Second, "id", "-u", console.User)
	if err != nil {
		return rdConsoleContext{}, false
	}
	gidOut, err := run(ctx, 5*time.Second, "id", "-g", console.User)
	if err != nil {
		return rdConsoleContext{}, false
	}
	console.UID, err = strconv.Atoi(strings.TrimSpace(uidOut))
	if err != nil || console.UID <= 0 {
		return rdConsoleContext{}, false
	}
	console.GID, err = strconv.Atoi(strings.TrimSpace(gidOut))
	if err != nil || console.GID < 0 {
		return rdConsoleContext{}, false
	}
	homeOut, err := run(ctx, 5*time.Second, "dscl", ".", "-read", "/Users/"+console.User, "NFSHomeDirectory")
	if err != nil {
		return rdConsoleContext{}, false
	}
	for _, field := range strings.Fields(homeOut) {
		if strings.HasPrefix(field, "/") {
			console.Home = filepath.Clean(field)
			break
		}
	}
	if console.Home == "" || console.Home == "/" {
		return rdConsoleContext{}, false
	}
	return console, true
}

type rdConfigAccess struct {
	read      func(context.Context, string, int64) ([]byte, bool, error)
	readUser  func(context.Context, rdConsoleContext, string) ([]byte, bool, error)
	writeRoot func(string, []byte) error
	writeUser func(context.Context, rdConsoleContext, string, []byte) error
}

func rdDefaultConfigAccess() rdConfigAccess {
	return rdConfigAccess{
		read:     rdReadBoundedRegular,
		readUser: rdReadAsUser,
		writeRoot: func(path string, data []byte) error {
			if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
				return err
			}
			if err := os.Chmod(filepath.Dir(path), 0o700); err != nil {
				return err
			}
			if err := os.Chown(filepath.Dir(path), 0, 0); err != nil {
				return err
			}
			return rdAtomicWriteRegular(path, data, 0o600, 0, 0)
		},
		writeUser: func(ctx context.Context, console rdConsoleContext, path string, data []byte) error {
			return rdWriteAsUser(ctx, console.UID, console.GID, console.Home, console.User, path, data)
		},
	}
}

/* Embedded launchd management ---------------------------------------------------------------- */

func rdInstallRootDefinition(ctx context.Context, path, content string) (bool, error) {
	current, exists, err := rdReadBoundedRegular(ctx, path, 64*1024)
	if err != nil {
		return false, err
	}
	changed := !exists || string(current) != content
	// Rewrite atomically even when the bytes are current. That enforces root:wheel 0644 without a
	// second path-following chmod/chown race, while `changed` still controls launchd restarts.
	if err := rdAtomicWriteRegular(path, []byte(content), 0o644, 0, 0); err != nil {
		return false, err
	}
	return changed, nil
}

func rdLaunchdJobPlan(domain, label, plistPath string, loaded, definitionChanged, restart bool) []rdCommandSpec {
	target := domain + "/" + label
	plan := []rdCommandSpec{}
	if loaded && definitionChanged {
		plan = append(plan, rdCommandSpec{Name: "launchctl", Args: []string{"bootout", target}})
		loaded = false
	}
	if !loaded {
		plan = append(plan, rdCommandSpec{Name: "launchctl", Args: []string{"bootstrap", domain, plistPath}})
	}
	plan = append(plan, rdCommandSpec{Name: "launchctl", Args: []string{"enable", target}})
	if restart || definitionChanged || !loaded {
		plan = append(plan, rdCommandSpec{Name: "launchctl", Args: []string{"kickstart", "-k", target}})
	}
	return plan
}

func rdEnsureLaunchdJob(ctx context.Context, run rdCommandRunner, domain, label, plistPath string, definitionChanged, restart bool) error {
	target := domain + "/" + label
	printOutput, printErr := run(ctx, 5*time.Second, "launchctl", "print", target)
	loaded := printErr == nil
	if loaded {
		program, arguments, identityKnown := rdLaunchdExpectedIdentity(label)
		// A same-label job with different program/arguments is not the package-owned definition.
		// Force an exact bootout/bootstrap before any kickstart can execute it.
		definitionChanged = definitionChanged || !identityKnown ||
			!launchdJobIdentityMatches(printOutput, program, arguments)
	}
	// A loaded-but-stopped RustDesk job is not useful. Recover it without restarting a healthy
	// session on every provisioning pass.
	restart = restart || (loaded && !launchdRunning(printOutput))
	for _, command := range rdLaunchdJobPlan(domain, label, plistPath, loaded, definitionChanged, restart) {
		_, err := run(ctx, 15*time.Second, command.Name, command.Args...)
		if err != nil && !(len(command.Args) > 0 && command.Args[0] == "bootout") {
			return err
		}
	}
	return nil
}

func rdLaunchdExpectedIdentity(label string) (string, []string, bool) {
	switch label {
	case rustDeskDaemonLabel:
		return rustDeskServiceBin, []string{rustDeskServiceBin}, true
	case rustDeskAgentLabel:
		return rustDeskBin, []string{rustDeskBin, "--server"}, true
	default:
		return "", nil, false
	}
}

type rdDefinitionInstaller func(context.Context, string, string) (bool, error)

func rdEnsureLaunchd(ctx context.Context, run rdCommandRunner, console rdConsoleContext, haveConsole, restart bool) error {
	return rdEnsureLaunchdWith(ctx, run, rdInstallRootDefinition, console, haveConsole, restart)
}

// A generic vendor LaunchAgent path was never shipped or owned by Milepost 0.2.x. Its presence can
// auto-load unmodeled Aqua/LoginWindow jobs, but identity is not ownership: fail closed and require
// a technician to validate/remove development residue and reboot. M1 never deletes this path.
func rdGlobalAgentConflict(ctx context.Context) error {
	const vendorGlobalAgent = "/Library/LaunchAgents/com.carriez.RustDesk_server.plist"
	return rdGlobalAgentConflictAt(ctx, vendorGlobalAgent)
}

func rdGlobalAgentConflictAt(ctx context.Context, path string) error {
	_, exists, err := rdReadBoundedRegular(ctx, path, 64*1024)
	if err != nil || exists {
		return errRDGlobalAgentConflict
	}
	return nil
}

func rdEnsureLaunchdWith(ctx context.Context, run rdCommandRunner, install rdDefinitionInstaller,
	console rdConsoleContext, haveConsole, restart bool) error {
	daemonChanged, err := install(ctx, rustDeskDaemonPath, rustDeskDaemonPlistV148)
	if err != nil {
		return err
	}
	agentChanged, err := install(ctx, rustDeskAgentPath, rustDeskAgentPlistV148)
	if err != nil {
		return err
	}
	if err := rdEnsureLaunchdJob(ctx, run, "system", rustDeskDaemonLabel, rustDeskDaemonPath, daemonChanged, restart); err != nil {
		return err
	}
	if !haveConsole {
		return nil
	}
	guiDomain := fmt.Sprintf("gui/%d", console.UID)
	if err := rdEnsureLaunchdJob(ctx, run, guiDomain, rustDeskAgentLabel, rustDeskAgentPath, agentChanged, restart); err == nil {
		return nil
	}
	// A bootstrap/enable may have succeeded before a later GUI kickstart failed. Prove both exact
	// domains absent with a fresh safety context before attempting the user-domain fallback; the
	// canceled/failed setup context cannot be trusted to perform rollback.
	cleanupCtx, cancelCleanup := context.WithTimeout(context.Background(), rdSafetyCleanupTimeout)
	cleanupErr := rdStopSessionJobs(cleanupCtx, run, console.UID)
	cancelCleanup()
	if cleanupErr != nil {
		return cleanupErr
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	userDomain := fmt.Sprintf("user/%d", console.UID)
	return rdEnsureLaunchdJob(ctx, run, userDomain, rustDeskAgentLabel, rustDeskAgentPath, agentChanged, restart)
}

/* Provisioning -------------------------------------------------------------------------------- */

type rdProvisioner struct {
	relayHost          string
	relayKey           string
	expectedConsoleUID int
	st                 *state
	run                rdCommandRunner
	inspect            func(context.Context, string, rdCommandRunner) rdArtifactEvidence
	installed          func() bool
	install            func(context.Context) error
	resolveConsole     func(context.Context, rdCommandRunner) (rdConsoleContext, bool)
	config             rdConfigAccess
	launchd            func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error
}

func (p *rdProvisioner) defaults() {
	if p.run == nil {
		p.run = rdRunContext
	}
	if p.inspect == nil {
		p.inspect = rdInspectArtifact
	}
	if p.installed == nil {
		p.installed = rdInstalled
	}
	if p.install == nil {
		p.install = p.installArtifact
	}
	if p.resolveConsole == nil {
		p.resolveConsole = rdResolveConsoleContext
	}
	if p.config.read == nil {
		defaults := rdDefaultConfigAccess()
		p.config.read = defaults.read
		p.config.writeRoot = defaults.writeRoot
		p.config.writeUser = defaults.writeUser
	}
	if p.config.readUser == nil {
		p.config.readUser = rdReadAsUser
	}
	if p.launchd == nil {
		p.launchd = rdEnsureLaunchd
	}
}

func (p *rdProvisioner) ensure(ctx context.Context) rdReport {
	p.defaults()
	rep := rdReport{Status: map[string]any{}}
	setStatus := func(status, detail string) {
		p.st.RustDeskProvisionStatus = status
		p.st.RustDeskProvisionDetail = detail
		p.st.RustDeskProvisionAt = time.Now().UTC().Format(time.RFC3339)
	}
	fail := func(detail string) rdReport {
		setStatus("error", detail)
		rep.Status = p.statusBlob()
		return rep
	}
	// Narrow pre-trust cleanup exception: exact Milepost-owned bootout plus absence verification
	// only reduces execution. Every config write, bootstrap, kickstart, and RustDesk execution remains
	// behind relay and artifact validation below.
	if _, err := migrateRustDeskUIDLedger(p.st); err != nil {
		return rdDisableOwnedEndpoint(ctx, p.st, p.run, "managed_session_ledger_invalid")
	}
	active := append([]int(nil), p.st.RustDeskActiveUIDs...)
	currentRecorded := p.expectedConsoleUID <= 0
	remaining := make([]int, 0, 1)
	previousStopFailed := false
	cleanupCtx, cancelCleanup := context.WithTimeout(context.Background(), rdSafetyCleanupTimeout)
	if err := rdGlobalAgentConflict(cleanupCtx); err != nil {
		previousStopFailed = true
	}
	for _, uid := range active {
		if uid == p.expectedConsoleUID {
			currentRecorded = true
			remaining = append(remaining, uid)
			continue
		}
		if err := rdStopSessionJobs(cleanupCtx, p.run, uid); err != nil {
			previousStopFailed = true
		}
	}
	cancelCleanup()
	if previousStopFailed {
		// Continue across the bounded ledger even after one unverifiable target. Then also retire the
		// intended current/system jobs so a partial A -> B -> C failure cannot launch or orphan a
		// different serving context. Preserve the complete ledger as retry/uninstall evidence.
		return rdDisableOwnedEndpoint(ctx, p.st, p.run, "previous_session_stop_failed")
	}
	p.st.RustDeskManagedUID = 0
	p.st.RustDeskActiveUIDs = remaining
	if !currentRecorded {
		return fail("managed_session_not_recorded")
	}
	disable := func(detail string) rdReport {
		return rdDisableOwnedEndpoint(ctx, p.st, p.run, detail)
	}

	if err := rdValidateRelay(p.relayHost, p.relayKey); err != nil {
		return disable("relay_configuration_invalid")
	}
	if !p.installed() {
		if err := p.install(ctx); err != nil {
			return disable("install_failed")
		}
	}
	evidence := p.inspect(ctx, rustDeskApp, p.run)
	if !evidence.trustedFor(rdExpectedArchitecture(runtime.GOARCH)) {
		return disable("artifact_untrusted")
	}
	console, haveConsole := p.resolveConsole(ctx, p.run)
	if p.expectedConsoleUID > 0 && (!haveConsole || console.UID != p.expectedConsoleUID) ||
		p.expectedConsoleUID <= 0 && haveConsole {
		return disable("serving_context_changed")
	}
	if p.expectedConsoleUID <= 0 {
		// LoginWindow/no-console is not an M1 serving context. Keep the system helper and every
		// previously managed user job off; a later eligible Aqua login queues fresh reconciliation.
		return disable("no_eligible_console")
	}
	// RustDesk may rewrite its TOML while running. Stop the exact current session and system helper
	// before the lossless read/merge/write transaction; successful provisioning restarts both.
	if p.expectedConsoleUID > 0 {
		if err := rdStopSessionJobs(ctx, p.run, p.expectedConsoleUID); err != nil {
			return disable("disable_transition_failed")
		}
	}
	if err := rdStopMachineService(ctx, p.run); err != nil {
		return disable("disable_transition_failed")
	}
	if _, err := p.writeRelayConfig(ctx, console, haveConsole); err != nil {
		return disable("relay_config_failed")
	}
	// Re-check a user-serving console binding after filesystem work and immediately before start.
	latestConsole, latestHaveConsole := console, haveConsole
	if p.expectedConsoleUID > 0 {
		latestConsole, latestHaveConsole = p.resolveConsole(ctx, p.run)
		if !latestHaveConsole || latestConsole.UID != p.expectedConsoleUID {
			return disable("serving_context_changed")
		}
	}
	if err := p.launchd(ctx, p.run, latestConsole, latestHaveConsole, true); err != nil {
		return disable("service_setup_failed")
	}
	setStatus("ok", "local_prerequisites_applied")
	rep.Version = evidence.Version
	rep.Status = p.statusBlob()
	return rep
}

// rdDisableOwnedEndpoint is the revocation path. It never installs, configures, bootstraps, or
// executes RustDesk; it only retires every exact UID in the durable ownership ledger plus the
// package-owned system helper and verifies each target is absent. The ledger remains intact as
// uninstall/restart evidence even after successful retirement.
func rdDisableOwnedEndpoint(_ context.Context, st *state, run rdCommandRunner, detail string) rdReport {
	if run == nil {
		run = rdRunContext
	}
	// Cancellation/timeouts are exactly when rollback matters most. Always use a new bounded
	// context for the execution-reducing bootout/absence proof; no config write or start is allowed.
	ctx, cancel := context.WithTimeout(context.Background(), rdSafetyCleanupTimeout)
	defer cancel()
	setStatus := func(nextDetail string) {
		st.RustDeskProvisionStatus = "error"
		st.RustDeskProvisionDetail = nextDetail
		st.RustDeskProvisionAt = time.Now().UTC().Format(time.RFC3339)
	}
	if _, err := migrateRustDeskUIDLedger(st); err != nil {
		// Corrupt ownership evidence cannot be enumerated safely, but the exact system helper is
		// still package-owned and must be retired rather than left reachable. A separately valid,
		// bounded active list remains safe stop evidence even when its cleanup-ownership relation is
		// corrupt; never start or scrub from that inconsistent state.
		failed := false
		conflict := false
		active, activeErr := normalizeRustDeskManagedUIDs(st.RustDeskActiveUIDs)
		if activeErr != nil {
			failed = true
		} else {
			for _, uid := range active {
				if stopErr := rdStopSessionJobs(ctx, run, uid); stopErr != nil {
					failed = true
				}
			}
		}
		if conflictErr := rdGlobalAgentConflict(ctx); conflictErr != nil {
			conflict = true
		}
		if machineErr := rdStopMachineService(ctx, run); machineErr != nil {
			failed = true
		}
		if failed {
			setStatus("disable_transition_failed")
		} else if conflict {
			setStatus("global_agent_conflict")
		} else {
			setStatus("managed_session_ledger_invalid")
		}
	} else {
		failed := false
		conflict := false
		for _, uid := range st.RustDeskActiveUIDs {
			if err := rdStopSessionJobs(ctx, run, uid); err != nil {
				failed = true
			}
		}
		if err := rdGlobalAgentConflict(ctx); err != nil {
			conflict = true
		}
		if err := rdStopMachineService(ctx, run); err != nil {
			failed = true
		}
		if failed {
			setStatus("disable_transition_failed")
		} else {
			st.RustDeskActiveUIDs = nil
			if conflict {
				setStatus("global_agent_conflict")
			} else {
				setStatus(detail)
			}
		}
	}
	p := &rdProvisioner{st: st, run: run}
	p.defaults()
	return rdReport{Status: p.statusBlob()}
}

// rdStopSessionJobs retires only the exact GUI/user domains previously managed by Milepost. It
// never searches or kills processes globally. A failed bootout is accepted only when launchctl also
// confirms that the exact service target is no longer loaded.
func rdStopSessionJobs(ctx context.Context, run rdCommandRunner, uid int) error {
	if uid <= 0 {
		return nil
	}
	guiTarget := fmt.Sprintf("gui/%d/%s", uid, rustDeskAgentLabel)
	userTarget := fmt.Sprintf("user/%d/%s", uid, rustDeskAgentLabel)
	_, _ = run(ctx, 15*time.Second, "launchctl", "bootout", guiTarget)
	guiOutput, guiErr := run(ctx, 5*time.Second, "launchctl", "print", guiTarget)
	_, _ = run(ctx, 15*time.Second, "launchctl", "bootout", userTarget)
	userOutput, userErr := run(ctx, 5*time.Second, "launchctl", "print", userTarget)
	userAbsent := rdLaunchdAbsent(userOutput, userErr)
	// A signed-out user has no GUI domain, so launchctl cannot look the service up there at all.
	// That answer counts as absence only when the same user's background domain proves it too.
	guiAbsent := rdLaunchdAbsent(guiOutput, guiErr) || (userAbsent && rdLaunchdGUIDomainGone(guiOutput, guiErr))
	if !guiAbsent || !userAbsent {
		return errors.New("session service absence was not verified")
	}
	return nil
}

func rdStopMachineService(ctx context.Context, run rdCommandRunner) error {
	_, _ = run(ctx, 15*time.Second, "launchctl", "bootout", rustDeskMachineService)
	output, err := run(ctx, 5*time.Second, "launchctl", "print", rustDeskMachineService)
	if !rdLaunchdAbsent(output, err) {
		return errors.New("machine service absence was not verified")
	}
	return nil
}

func rdLaunchdAbsent(output string, err error) bool {
	if err == nil {
		return false
	}
	text := strings.ToLower(output + "\n" + err.Error())
	for _, marker := range []string{"could not find service", "service not found", "no such process", "not loaded"} {
		if strings.Contains(text, marker) {
			return true
		}
	}
	return false
}

// rdLaunchdGUIDomainGone recognises launchctl's exact answers for a gui/<uid> domain that does not
// exist: "Could not print domain: 125: Domain does not support specified action" once that user has
// signed out (seen on macOS 15 on 2026-10-20), and "Could not find domain for user gui: <uid>" for a
// UID with no GUI session. Neither proves absence alone; rdStopSessionJobs also needs user/<uid>.
func rdLaunchdGUIDomainGone(output string, err error) bool {
	if err == nil {
		return false
	}
	text := strings.ToLower(output + "\n" + err.Error())
	return strings.Contains(text, "could not print domain: 125: domain does not support specified action") ||
		strings.Contains(text, "could not find domain for user gui:")
}

func boolError(ok bool, message string) error {
	if ok {
		return nil
	}
	return errors.New(message)
}

// rdStateReport is the RustDesk status already recorded in st, for a heartbeat sent before any
// provisioning result exists.
func rdStateReport(st *state) rdReport {
	p := &rdProvisioner{st: st}
	p.defaults()
	return rdReport{Status: p.statusBlob()}
}

func (p *rdProvisioner) statusBlob() map[string]any {
	return map[string]any{
		"installed":         p.installed(),
		"provision_status":  p.st.RustDeskProvisionStatus,
		"provision_detail":  p.st.RustDeskProvisionDetail,
		"provision_at":      p.st.RustDeskProvisionAt,
		"update_status":     "",
		"update_detail":     "",
		"update_at":         "",
		"credential_status": p.st.RustDeskCredentialStatus,
		"credential_detail": p.st.RustDeskCredentialDetail,
		"credential_at":     p.st.RustDeskCredentialAt,
		"config_warnings": []string{
			"macOS privacy consent for RustDesk is not checked locally: Screen Recording and Accessibility must be allowed on the Mac (Westy Companion > Remote support setup); unattended use needs one controlled test",
		},
	}
}

func (p *rdProvisioner) writeRelayConfig(ctx context.Context, console rdConsoleContext, haveConsole bool) (bool, error) {
	type target struct {
		path string
		user bool
	}
	targets := []target{{path: filepath.Join(rustDeskRootCfgDir, "RustDesk2.toml")}}
	if haveConsole {
		targets = append([]target{{
			path: filepath.Join(console.Home, "Library", "Preferences", "com.carriez.RustDesk", "RustDesk2.toml"),
			user: true,
		}}, targets...)
	}
	type pendingWrite struct {
		target
		data []byte
	}
	pending := []pendingWrite{}
	for _, item := range targets {
		var current []byte
		var exists bool
		var err error
		if item.user {
			current, exists, err = p.config.readUser(ctx, console, item.path)
		} else {
			current, exists, err = p.config.read(ctx, item.path, rdMaxConfigBytes)
		}
		if err != nil {
			return false, err
		}
		if !exists {
			current = nil
		}
		merged, err := rdMergeRelayConfig(string(current), p.relayHost, p.relayKey)
		if err != nil {
			return false, err
		}
		if merged != string(current) {
			pending = append(pending, pendingWrite{target: item, data: []byte(merged)})
		}
	}
	for _, write := range pending {
		var err error
		if write.user {
			err = p.config.writeUser(ctx, console, write.path, write.data)
		} else {
			err = p.config.writeRoot(write.path, write.data)
		}
		if err != nil {
			return false, err
		}
	}
	return len(pending) > 0, nil
}

func (p *rdProvisioner) installArtifact(ctx context.Context) error {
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
	if err := rdDownloadContext(ctx, url, dmg); err != nil {
		return err
	}
	sum, err := rdFileSHA256(dmg)
	if err != nil || !strings.EqualFold(sum, pin) {
		return errors.New("sha256 mismatch; refusing to install")
	}
	mount := filepath.Join(tmp, "mount")
	if err := os.MkdirAll(mount, 0o700); err != nil {
		return err
	}
	if _, err := p.run(ctx, 30*time.Second, "hdiutil", "attach", dmg, "-nobrowse", "-readonly", "-mountpoint", mount); err != nil {
		return err
	}
	defer func() { _, _ = rdRun(20*time.Second, "hdiutil", "detach", mount, "-force") }()
	source := filepath.Join(mount, "RustDesk.app")
	expectedArch := rdExpectedArchitecture(runtime.GOARCH)
	if !p.inspect(ctx, source, p.run).trustedFor(expectedArch) {
		return errors.New("mounted artifact rejected")
	}
	stageDir, err := os.MkdirTemp("/Applications", ".milepost-rustdesk-stage-*")
	if err != nil {
		return err
	}
	defer os.RemoveAll(stageDir)
	staged := filepath.Join(stageDir, "RustDesk.app")
	if _, err := p.run(ctx, 90*time.Second, "ditto", source, staged); err != nil {
		return err
	}
	if !p.inspect(ctx, staged, p.run).trustedFor(expectedArch) {
		return errors.New("staged artifact rejected")
	}
	backup := filepath.Join("/Applications", fmt.Sprintf(".milepost-rustdesk-backup-%d.app", time.Now().UnixNano()))
	hadExisting := false
	if _, err := os.Lstat(rustDeskApp); err == nil {
		if err := os.Rename(rustDeskApp, backup); err != nil {
			return err
		}
		hadExisting = true
	} else if !os.IsNotExist(err) {
		return err
	}
	if err := os.Rename(staged, rustDeskApp); err != nil {
		if hadExisting {
			_ = os.Rename(backup, rustDeskApp)
		}
		return err
	}
	if hadExisting {
		_ = os.RemoveAll(backup)
	}
	return nil
}

/* Bounded local helpers ----------------------------------------------------------------------- */

func rdRun(timeout time.Duration, name string, args ...string) (string, error) {
	return rdRunContext(context.Background(), timeout, name, args...)
}

func rdRunContext(parent context.Context, timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(parent, timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.WaitDelay = 5 * time.Second
	return rdRunCommandBounded(cmd)
}

const rdMaxCommandOutput = 1024 * 1024

type rdBoundedCommandBuffer struct {
	mu        sync.Mutex
	buffer    bytes.Buffer
	limit     int
	truncated bool
}

func (b *rdBoundedCommandBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	remaining := b.limit - b.buffer.Len()
	if remaining > 0 {
		toWrite := len(p)
		if toWrite > remaining {
			toWrite = remaining
		}
		_, _ = b.buffer.Write(p[:toWrite])
	}
	if len(p) > remaining {
		b.truncated = true
	}
	return len(p), nil
}

func (b *rdBoundedCommandBuffer) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buffer.String()
}

func rdRunCommandBounded(cmd *exec.Cmd) (string, error) {
	output := &rdBoundedCommandBuffer{limit: rdMaxCommandOutput}
	cmd.Stdout = output
	cmd.Stderr = output
	err := cmd.Run()
	if output.truncated {
		return output.String(), errRDCommandOutputLarge
	}
	return output.String(), err
}

func rdDownloadContext(ctx context.Context, url, dest string) error {
	const maxInstallerBytes int64 = 512 * 1024 * 1024
	client := &http.Client{Timeout: rdProvisionTimeout}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return err
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("download HTTP %d", resp.StatusCode)
	}
	if resp.ContentLength > maxInstallerBytes {
		return errors.New("installer exceeds size limit")
	}
	f, err := os.OpenFile(dest, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	written, err := io.Copy(f, io.LimitReader(resp.Body, maxInstallerBytes+1))
	if err != nil {
		return err
	}
	if written > maxInstallerBytes {
		return errors.New("installer exceeds size limit")
	}
	return nil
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

func parseCodeSignValue(output, key string) string {
	for _, line := range strings.Split(output, "\n") {
		parts := strings.SplitN(strings.TrimSpace(line), "=", 2)
		if len(parts) == 2 && parts[0] == key {
			return strings.TrimSpace(parts[1])
		}
	}
	return ""
}
