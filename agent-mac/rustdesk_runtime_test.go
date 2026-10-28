package main

import (
	"context"
	"encoding/json"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestEmbeddedRustDeskLaunchdDefinitionsMatchReviewedV148(t *testing.T) {
	for name, definition := range map[string]string{
		"daemon": rustDeskDaemonPlistV148,
		"agent":  rustDeskAgentPlistV148,
	} {
		decoder := xml.NewDecoder(strings.NewReader(definition))
		for {
			if _, err := decoder.Token(); err != nil {
				if errors.Is(err, io.EOF) {
					break
				}
				t.Fatalf("%s plist is not XML: %v", name, err)
			}
		}
		if strings.Contains(definition, "/tmp/") {
			t.Fatalf("%s plist reintroduced an unsafe /tmp log path", name)
		}
	}
	for _, want := range []string{
		"<string>com.carriez.RustDesk_service</string>",
		"<string>com.carriez.rustdesk</string>",
		"<string>/Applications/RustDesk.app/Contents/MacOS/service</string>",
		"<key>KeepAlive</key><true/>",
	} {
		if !strings.Contains(rustDeskDaemonPlistV148, want) {
			t.Fatalf("daemon plist missing %q", want)
		}
	}
	for _, forbidden := range []string{"<string>/bin/sh</string>", "<string>-c</string>"} {
		if strings.Contains(rustDeskDaemonPlistV148, forbidden) {
			t.Fatalf("daemon plist must execute the reviewed service directly: %q", forbidden)
		}
	}
	for _, want := range []string{
		"<string>com.carriez.RustDesk_server</string>",
		"<string>Aqua</string>",
		"<key>SuccessfulExit</key><false/>",
		"<key>AfterInitialDemand</key><false/>",
		"<string>--server</string>",
		"<key>ProcessType</key><string>Interactive</string>",
	} {
		if !strings.Contains(rustDeskAgentPlistV148, want) {
			t.Fatalf("agent plist missing %q", want)
		}
	}
	if strings.Contains(rustDeskAgentPlistV148, "LoginWindow") {
		t.Fatal("M1 must not auto-start a RustDesk serving endpoint at LoginWindow")
	}
	if strings.Contains(rustDeskAgentPlistV148, "<key>RunAtLoad</key>") {
		t.Fatal("global LaunchAgent must not auto-start every Aqua user's RustDesk server")
	}
}

func TestLaunchdPlansUseExactDomainsAndFallback(t *testing.T) {
	plan := rdLaunchdJobPlan("gui/501", rustDeskAgentLabel, rustDeskAgentPath, false, false, false)
	want := []string{
		"launchctl bootstrap gui/501 " + rustDeskAgentPath,
		"launchctl enable gui/501/" + rustDeskAgentLabel,
		"launchctl kickstart -k gui/501/" + rustDeskAgentLabel,
	}
	if got := commandPlanStrings(plan); strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Fatalf("new GUI plan wrong:\n%s", strings.Join(got, "\n"))
	}
	changed := rdLaunchdJobPlan("system", rustDeskDaemonLabel, rustDeskDaemonPath, true, true, false)
	if got := commandPlanStrings(changed); len(got) != 4 ||
		!strings.Contains(got[0], "bootout system/"+rustDeskDaemonLabel) ||
		!strings.Contains(got[1], "bootstrap system "+rustDeskDaemonPath) {
		t.Fatalf("changed daemon plan wrong: %v", got)
	}
	steady := rdLaunchdJobPlan("system", rustDeskDaemonLabel, rustDeskDaemonPath, true, false, false)
	if got := commandPlanStrings(steady); len(got) != 1 || got[0] != "launchctl enable system/"+rustDeskDaemonLabel {
		t.Fatalf("steady daemon plan wrong: %v", got)
	}

	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if len(args) >= 3 && args[0] == "kickstart" && args[2] == "gui/501/"+rustDeskAgentLabel {
			return "", errors.New("GUI kickstart unavailable after partial setup")
		}
		if len(args) >= 1 && args[0] == "print" {
			return "", errors.New("not loaded")
		}
		return "", nil
	}
	install := func(_ context.Context, _ string, _ string) (bool, error) { return false, nil }
	console := rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}
	if err := rdEnsureLaunchdWith(context.Background(), run, install, console, true, false); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(calls, "\n")
	for _, exact := range []string{
		"launchctl bootstrap system " + rustDeskDaemonPath,
		"launchctl bootstrap gui/501 " + rustDeskAgentPath,
		"launchctl bootstrap user/501 " + rustDeskAgentPath,
	} {
		if !strings.Contains(joined, exact) {
			t.Fatalf("launchd fallback did not issue %q:\n%s", exact, joined)
		}
	}
	guiKickstart := strings.Index(joined, "launchctl kickstart -k gui/501/"+rustDeskAgentLabel)
	guiCleanup := strings.Index(joined, "launchctl bootout gui/501/"+rustDeskAgentLabel)
	userBootstrap := strings.Index(joined, "launchctl bootstrap user/501 "+rustDeskAgentPath)
	if guiKickstart < 0 || guiCleanup < guiKickstart || userBootstrap < guiCleanup {
		t.Fatalf("partial GUI setup was not retired before user-domain fallback:\n%s", joined)
	}

	calls = nil
	runStopped := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if len(args) > 0 && args[0] == "print" {
			return "state = exited", nil
		}
		return "", nil
	}
	if err := rdEnsureLaunchdJob(context.Background(), runStopped, "system", rustDeskDaemonLabel,
		rustDeskDaemonPath, false, false); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(calls, "\n"); !strings.Contains(got,
		"launchctl kickstart -k system/"+rustDeskDaemonLabel) {
		t.Fatalf("loaded but stopped job was not recovered:\n%s", got)
	}
}

func TestLaunchdEnsureReplacesSameLabelWrongIdentityBeforeKickstart(t *testing.T) {
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if len(args) > 0 && args[0] == "print" {
			return testLaunchdServerOutput("running", "/tmp/not-rustdesk"), nil
		}
		return "", nil
	}
	if err := rdEnsureLaunchdJob(context.Background(), run, "gui/501", rustDeskAgentLabel,
		rustDeskAgentPath, false, true); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(calls, "\n")
	bootout := strings.Index(joined, "launchctl bootout gui/501/"+rustDeskAgentLabel)
	bootstrap := strings.Index(joined, "launchctl bootstrap gui/501 "+rustDeskAgentPath)
	kickstart := strings.Index(joined, "launchctl kickstart -k gui/501/"+rustDeskAgentLabel)
	if bootout < 0 || bootstrap < bootout || kickstart < bootstrap {
		t.Fatalf("wrong-identity job was not replaced before execution:\n%s", joined)
	}
	if !strings.HasPrefix(rustDeskAgentPath, "/Library/Application Support/8WestIT/AgentRuntime/") {
		t.Fatalf("explicit/private LaunchAgent path drifted: current=%q", rustDeskAgentPath)
	}
}

func TestGlobalVendorLaunchAgentIsConflictAndNeverOwnedMigration(t *testing.T) {
	missing := filepath.Join(t.TempDir(), "missing.plist")
	if err := rdGlobalAgentConflictAt(context.Background(), missing); err != nil {
		t.Fatalf("clean install was blocked by absent vendor-global path: %v", err)
	}
	conflict := filepath.Join(t.TempDir(), "com.carriez.RustDesk_server.plist")
	if err := os.WriteFile(conflict, []byte(rustDeskAgentPlistV148), 0o600); err != nil {
		t.Fatal(err)
	}
	if !errors.Is(rdGlobalAgentConflictAt(context.Background(), conflict), errRDGlobalAgentConflict) {
		t.Fatal("pre-existing vendor-global definition was treated as Milepost-owned")
	}
	rustDeskSource, err := os.ReadFile("rustdesk.go")
	if err != nil {
		t.Fatal(err)
	}
	unsupportedTarget := "login" + "window/"
	if strings.Contains(string(rustDeskSource), unsupportedTarget) || strings.Contains(string(rustDeskSource), "os.Remove(vendorGlobalAgent") {
		t.Fatal("runtime retained unsupported LoginWindow targeting or vendor-path deletion")
	}
}

func TestSessionServerProbeUsesGUIThenUserFallback(t *testing.T) {
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if strings.Contains(call, "gui/501/"+rustDeskSessionServerBase) {
			return "", errors.New("GUI domain unavailable")
		}
		if strings.Contains(call, "user/501/"+rustDeskSessionServerBase) {
			return testLaunchdServerOutput("running", rustDeskBin), nil
		}
		return "", errors.New("unexpected command")
	}
	known, running := probeSessionServer(context.Background(), 501, run)
	if !known || !running {
		t.Fatalf("user-domain fallback was not recognized: known=%t running=%t calls=%v", known, running, calls)
	}
	want := []string{
		"launchctl print gui/501/" + rustDeskSessionServerBase,
		"launchctl print user/501/" + rustDeskSessionServerBase,
	}
	if strings.Join(calls, "\n") != strings.Join(want, "\n") {
		t.Fatalf("session probe order wrong:\n%s", strings.Join(calls, "\n"))
	}

	calls = nil
	known, running = probeSessionServer(context.Background(), 501,
		func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
			call := strings.Join(append([]string{name}, args...), " ")
			calls = append(calls, call)
			if strings.Contains(call, "gui/501/"+rustDeskSessionServerBase) {
				return "state = exited", nil
			}
			return testLaunchdServerOutput("running", rustDeskBin), nil
		})
	if !known || !running || len(calls) != 2 {
		t.Fatalf("partial GUI job hid running user fallback: known=%t running=%t calls=%v", known, running, calls)
	}
	known, running = probeSessionServer(context.Background(), 501,
		func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
			if strings.Contains(args[len(args)-1], "gui/501/") {
				return testLaunchdServerOutput("running", "/tmp/attacker"), nil
			}
			return "not loaded", errors.New("not loaded")
		})
	if !known || running {
		t.Fatalf("same-label wrong-program job was accepted: known=%t running=%t", known, running)
	}

	calls = nil
	known, running = probeSessionServer(context.Background(), 0, run)
	if known || running || len(calls) != 0 {
		t.Fatalf("invalid/root UID must not be probed: known=%t running=%t calls=%v", known, running, calls)
	}
	indexed := "state = running\nprogram = " + rustDeskBin + "\narguments = {\n[0] = " +
		rustDeskBin + "\n[1] = --server\n}\n"
	if !launchdJobIdentityMatches(indexed, rustDeskBin, []string{rustDeskBin, "--server"}) {
		t.Fatal("reviewed indexed launchctl fixture was rejected")
	}
	extra := testLaunchdServerOutput("running", rustDeskBin)
	extra = strings.Replace(extra, "--server\n}", "--server\n--unexpected\n}", 1)
	if launchdJobIdentityMatches(extra, rustDeskBin, []string{rustDeskBin, "--server"}) {
		t.Fatal("same-label job with an extra argument was accepted")
	}
}

func commandPlanStrings(plan []rdCommandSpec) []string {
	out := make([]string, 0, len(plan))
	for _, command := range plan {
		out = append(out, strings.Join(append([]string{command.Name}, command.Args...), " "))
	}
	return out
}

func testLaunchdServerOutput(state, program string) string {
	return "state = " + state + "\nprogram = " + program + "\narguments = {\n" +
		program + "\n--server\n}\n"
}

func TestArtifactValidationPlanAndActualArchitecture(t *testing.T) {
	plan := rdArtifactValidationPlan("/Applications/RustDesk.app")
	got := commandPlanStrings(plan)
	wantFragments := []string{
		"/usr/libexec/PlistBuddy -c Print :CFBundleShortVersionString",
		"/usr/libexec/PlistBuddy -c Print :CFBundleIdentifier",
		"codesign -dv --verbose=4 /Applications/RustDesk.app",
		"codesign --verify --deep --strict /Applications/RustDesk.app",
		"spctl --assess --type execute /Applications/RustDesk.app",
		"lipo -archs /Applications/RustDesk.app/Contents/MacOS/RustDesk",
	}
	if len(got) != len(wantFragments) {
		t.Fatalf("validation plan length=%d: %v", len(got), got)
	}
	for index, fragment := range wantFragments {
		if !strings.Contains(got[index], fragment) {
			t.Fatalf("validation step %d wrong: %q", index, got[index])
		}
		if strings.Contains(got[index], " --get-id") || strings.Contains(got[index], " --server") {
			t.Fatalf("validation plan executes RustDesk: %q", got[index])
		}
	}
	cases := map[string]string{
		"Non-fat file: RustDesk is architecture: arm64":              "arm64",
		"Non-fat file: RustDesk is architecture: x86_64":             "x86_64",
		"Architectures in the fat file: RustDesk are: x86_64 arm64":  "unknown",
		"Architectures in the fat file: RustDesk are: arm64e x86_64": "unknown",
		"not a Mach-O architecture report":                           "unknown",
	}
	for input, want := range cases {
		if got := rdParseLipoArchitecture(input); got != want {
			t.Fatalf("rdParseLipoArchitecture(%q)=%q want %q", input, got, want)
		}
	}
}

func TestArtifactTrustRejectsMissingMalformedCDHashAndUnknownArchitecture(t *testing.T) {
	trusted := rdArtifactEvidence{
		PresentKnown: true, Present: true, Version: rustDeskVersionPinned,
		BundleID: rustDeskBundleIDPinned, TeamID: rustDeskTeamIDPinned, Architecture: "arm64",
		CDHash: strings.Repeat("a", 40), SignatureKnown: true, SignatureValid: true,
		GatekeeperKnown: true, GatekeeperValid: true,
	}
	if !trusted.trustedFor("arm64") {
		t.Fatal("reviewed lower-hex CDHash evidence was rejected")
	}
	for name, mutate := range map[string]func(*rdArtifactEvidence){
		"missing_cdhash":   func(e *rdArtifactEvidence) { e.CDHash = "" },
		"short_cdhash":     func(e *rdArtifactEvidence) { e.CDHash = strings.Repeat("a", 38) },
		"uppercase_cdhash": func(e *rdArtifactEvidence) { e.CDHash = strings.Repeat("A", 40) },
		"nonhex_cdhash":    func(e *rdArtifactEvidence) { e.CDHash = strings.Repeat("z", 40) },
		"unknown_observed": func(e *rdArtifactEvidence) { e.Architecture = "unknown" },
	} {
		t.Run(name, func(t *testing.T) {
			evidence := trusted
			mutate(&evidence)
			if evidence.trustedFor("arm64") {
				t.Fatalf("malformed artifact identity accepted: %+v", evidence)
			}
		})
	}
	if trusted.trustedFor("unknown") {
		t.Fatal("unknown expected architecture was accepted")
	}
}

func TestArtifactInspectionRequiresCompleteSafeLayoutAndEveryTrustFact(t *testing.T) {
	app := createTestRustDeskBundle(t)
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		switch {
		case name == "/usr/libexec/PlistBuddy" && strings.Contains(args[1], "Version"):
			return rustDeskVersionPinned + "\n", nil
		case name == "/usr/libexec/PlistBuddy":
			return rustDeskBundleIDPinned + "\n", nil
		case name == "codesign" && len(args) > 0 && args[0] == "-dv":
			return "TeamIdentifier=" + rustDeskTeamIDPinned + "\nCDHash=" + strings.Repeat("a", 40) + "\n", nil
		case name == "lipo":
			return "Non-fat file is architecture: arm64", nil
		default:
			return "", nil
		}
	}
	evidence := rdInspectArtifact(context.Background(), app, run)
	if !evidence.trustedFor("arm64") || len(calls) != 6 {
		t.Fatalf("complete reviewed artifact rejected: %+v calls=%v", evidence, calls)
	}
	if evidence.trustedFor("x86_64") {
		t.Fatal("actual arm64 Mach-O was accepted for x86_64")
	}

	bin := filepath.Join(app, "Contents", "MacOS", "RustDesk")
	if runtime.GOOS == "darwin" {
		if err := os.Chmod(bin, 0o777); err != nil {
			t.Fatal(err)
		}
		calls = nil
		unsafePermissions := rdInspectArtifact(context.Background(), app, run)
		if unsafePermissions.Present || len(calls) != 0 {
			t.Fatalf("writable artifact reached validation commands: %+v calls=%v", unsafePermissions, calls)
		}
		if err := os.Chmod(bin, 0o600); err != nil {
			t.Fatal(err)
		}
	}

	service := filepath.Join(app, "Contents", "MacOS", "service")
	if err := os.Remove(service); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(app, "Contents", "MacOS", "RustDesk"), service); err != nil {
		t.Skipf("symlink unavailable: %v", err)
	}
	calls = nil
	unsafe := rdInspectArtifact(context.Background(), app, run)
	if unsafe.Present || len(calls) != 0 {
		t.Fatalf("unsafe artifact layout reached validation commands: %+v calls=%v", unsafe, calls)
	}
}

func createTestRustDeskBundle(t *testing.T) string {
	t.Helper()
	app := filepath.Join(t.TempDir(), "RustDesk.app")
	macOS := filepath.Join(app, "Contents", "MacOS")
	if err := os.MkdirAll(macOS, 0o700); err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{
		filepath.Join(app, "Contents", "Info.plist"),
		filepath.Join(macOS, "RustDesk"),
		filepath.Join(macOS, "service"),
	} {
		if err := os.WriteFile(path, []byte("test"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return app
}

func testAbsentLaunchdRunner(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
	if len(args) > 0 && args[0] == "print" {
		return "Could not find service", errors.New("Could not find service")
	}
	return "", nil
}

func TestProvisioningRejectsUntrustedArtifactBeforeMutation(t *testing.T) {
	var events []string
	var cleanup []string
	st := state{RustDeskManagedUIDs: []int{501}}
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		cleanup = append(cleanup, strings.Join(append([]string{name}, args...), " "))
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: run,
		installed: func() bool { return true },
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			events = append(events, "inspect")
			return rdArtifactEvidence{PresentKnown: true, Present: true, Version: "wrong"}
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			events = append(events, "resolve")
			return rdConsoleContext{}, false
		},
		config: rdConfigAccess{
			read: func(context.Context, string, int64) ([]byte, bool, error) {
				events = append(events, "config-read")
				return nil, false, nil
			},
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			events = append(events, "launchd")
			return nil
		},
	}
	report := p.ensure(context.Background())
	if strings.Join(events, ",") != "inspect" || report.Status["provision_detail"] != "artifact_untrusted" {
		t.Fatalf("untrusted artifact reached mutation: events=%v report=%+v", events, report)
	}
	joined := strings.Join(cleanup, "\n")
	if !strings.Contains(joined, "bootout gui/501/"+rustDeskAgentLabel) ||
		!strings.Contains(joined, "bootout "+rustDeskMachineService) {
		t.Fatalf("trust loss did not disable the previously serving endpoint:\n%s", joined)
	}
}

func TestProvisioningConfigFailureLeavesExactJobsDisabled(t *testing.T) {
	st := state{RustDeskManagedUIDs: []int{501}}
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	launched := false
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: run,
		installed: func() bool { return true },
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			return testTrustedArtifactEvidence()
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			return rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}, true
		},
		config: rdConfigAccess{
			readUser: func(context.Context, rdConsoleContext, string) ([]byte, bool, error) {
				return nil, false, os.ErrPermission
			},
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			launched = true
			return nil
		},
	}
	report := p.ensure(context.Background())
	joined := strings.Join(calls, "\n")
	if launched || report.Status["provision_detail"] != "relay_config_failed" ||
		!strings.Contains(joined, "bootout gui/501/"+rustDeskAgentLabel) ||
		!strings.Contains(joined, "bootout "+rustDeskMachineService) {
		t.Fatalf("config failure did not fail closed: launched=%t report=%+v\n%s", launched, report, joined)
	}
}

func TestProvisioningTrustCheckPrecedesConfigAndLaunchd(t *testing.T) {
	var events []string
	st := state{RustDeskManagedUIDs: []int{501}}
	trusted := rdArtifactEvidence{
		PresentKnown: true, Present: true, Version: rustDeskVersionPinned,
		BundleID: rustDeskBundleIDPinned, TeamID: rustDeskTeamIDPinned, Architecture: rdExpectedArchitecture(runtime.GOARCH),
		CDHash:         strings.Repeat("a", 40),
		SignatureKnown: true, SignatureValid: true, GatekeeperKnown: true, GatekeeperValid: true,
	}
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: testAbsentLaunchdRunner,
		installed: func() bool { return true },
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			events = append(events, "inspect")
			return trusted
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			events = append(events, "resolve")
			return rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}, true
		},
		config: rdConfigAccess{
			read: func(context.Context, string, int64) ([]byte, bool, error) {
				events = append(events, "config-read")
				return nil, false, nil
			},
			readUser: func(context.Context, rdConsoleContext, string) ([]byte, bool, error) {
				events = append(events, "user-read")
				return nil, false, nil
			},
			writeRoot: func(string, []byte) error {
				events = append(events, "config-write")
				return nil
			},
			writeUser: func(context.Context, rdConsoleContext, string, []byte) error {
				events = append(events, "user-write")
				return nil
			},
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			events = append(events, "launchd")
			return nil
		},
	}
	report := p.ensure(context.Background())
	joined := strings.Join(events, ",")
	if joined != "inspect,resolve,user-read,config-read,user-write,config-write,resolve,launchd" ||
		report.Status["provision_status"] != "ok" {
		t.Fatalf("trusted provisioning order wrong: events=%s report=%+v", joined, report)
	}
}

func TestNoEligibleConsoleRetiresEveryManagedUIDAndDeniesStart(t *testing.T) {
	st := state{RustDeskManagedUIDs: []int{501, 502, 503}}
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	trusted := testTrustedArtifactEvidence()
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 0, st: &st, run: run,
		installed: func() bool { return true },
		inspect:   func(context.Context, string, rdCommandRunner) rdArtifactEvidence { return trusted },
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			return rdConsoleContext{}, false
		},
		config: rdConfigAccess{
			read: func(context.Context, string, int64) ([]byte, bool, error) {
				t.Fatal("LoginWindow denial reached configuration mutation")
				return nil, false, nil
			},
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			t.Fatal("LoginWindow denial started launchd jobs")
			return nil
		},
	}
	report := p.ensure(context.Background())
	joined := strings.Join(calls, "\n")
	for _, uid := range []int{501, 502, 503} {
		for _, domain := range []string{"gui", "user"} {
			exact := fmt.Sprintf("launchctl bootout %s/%d/%s", domain, uid, rustDeskAgentLabel)
			if !strings.Contains(joined, exact) {
				t.Fatalf("no-console transition omitted %q:\n%s", exact, joined)
			}
		}
	}
	if !strings.Contains(joined, "launchctl bootout "+rustDeskMachineService) ||
		report.Status["provision_detail"] != "no_eligible_console" || len(st.RustDeskActiveUIDs) != 0 ||
		fmt.Sprint(st.RustDeskManagedUIDs) != "[501 502 503]" {
		t.Fatalf("no-console transition did not close every endpoint: state=%+v report=%+v\n%s", st, report, joined)
	}
}

func TestDisableUsesBoundedActiveEvidenceEvenWhenOwnershipRelationIsCorrupt(t *testing.T) {
	st := state{
		RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{502}, RustDeskUIDLedger: rustDeskUIDLedgerV2,
	}
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	report := rdDisableOwnedEndpoint(context.Background(), &st, run, "revoked")
	if report.Status["provision_detail"] != "managed_session_ledger_invalid" ||
		!strings.Contains(strings.Join(calls, "\n"), "launchctl bootout gui/502/"+rustDeskAgentLabel) {
		t.Fatalf("corrupt ownership relation left bounded active job reachable: state=%+v report=%+v calls=%v",
			st, report, calls)
	}
}

func TestProvisioningSwitchStopsPreviousManagedUIDBeforeNewSession(t *testing.T) {
	trusted := rdArtifactEvidence{
		PresentKnown: true, Present: true, Version: rustDeskVersionPinned,
		BundleID: rustDeskBundleIDPinned, TeamID: rustDeskTeamIDPinned, Architecture: rdExpectedArchitecture(runtime.GOARCH),
		CDHash:         strings.Repeat("a", 40),
		SignatureKnown: true, SignatureValid: true, GatekeeperKnown: true, GatekeeperValid: true,
	}
	var events []string
	st := state{RustDeskManagedUIDs: []int{501, 502}}
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		events = append(events, call)
		if len(args) > 0 && args[0] == "print" {
			return "", errors.New("not loaded")
		}
		return "", nil
	}
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 502, st: &st, run: run,
		installed: func() bool { return true },
		inspect:   func(context.Context, string, rdCommandRunner) rdArtifactEvidence { return trusted },
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			return rdConsoleContext{User: "bob", UID: 502, GID: 20, Home: "/Users/bob"}, true
		},
		config: rdConfigAccess{
			read: func(context.Context, string, int64) ([]byte, bool, error) { return nil, false, nil },
			readUser: func(context.Context, rdConsoleContext, string) ([]byte, bool, error) {
				return nil, false, nil
			},
			writeRoot: func(string, []byte) error {
				events = append(events, "root-config")
				return nil
			},
			writeUser: func(context.Context, rdConsoleContext, string, []byte) error {
				events = append(events, "user-config")
				return nil
			},
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			events = append(events, "new-session-launchd")
			return nil
		},
	}
	report := p.ensure(context.Background())
	joined := strings.Join(events, "\n")
	for _, exact := range []string{
		"launchctl bootout gui/501/" + rustDeskAgentLabel,
		"launchctl bootout user/501/" + rustDeskAgentLabel,
	} {
		if !strings.Contains(joined, exact) {
			t.Fatalf("previous managed session was not retired with exact target %q:\n%s", exact, joined)
		}
	}
	if stopAt, launchAt := strings.Index(joined, "bootout gui/501"), strings.Index(joined, "new-session-launchd"); stopAt < 0 || launchAt < 0 || stopAt > launchAt {
		t.Fatalf("new session launched before old session retirement:\n%s", joined)
	}
	if fmt.Sprint(st.RustDeskManagedUIDs) != "[501 502]" || fmt.Sprint(st.RustDeskActiveUIDs) != "[502]" ||
		report.Status["provision_status"] != "ok" {
		t.Fatalf("new managed UID was not persisted after success: state=%+v report=%+v", st, report)
	}
}

func TestProvisioningABCStopsAllNoncurrentUIDsAndRetainsEvidenceOnFailure(t *testing.T) {
	for _, failUID := range []int{0, 502} {
		t.Run(fmt.Sprintf("fail_uid_%d", failUID), func(t *testing.T) {
			st := state{RustDeskManagedUIDs: []int{501, 502, 503}}
			var calls []string
			run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
				call := strings.Join(append([]string{name}, args...), " ")
				calls = append(calls, call)
				if len(args) > 0 && args[0] == "print" {
					if failUID > 0 && strings.Contains(call, fmt.Sprintf("gui/%d/", failUID)) {
						return testLaunchdServerOutput("running", rustDeskBin), nil
					}
					return "not loaded", errors.New("not loaded")
				}
				return "", nil
			}
			launched := false
			p := &rdProvisioner{
				relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 503, st: &st, run: run,
				installed: func() bool { return true },
				inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
					return testTrustedArtifactEvidence()
				},
				resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
					return rdConsoleContext{User: "carol", UID: 503, GID: 20, Home: "/Users/carol"}, true
				},
				config: rdConfigAccess{
					read:      func(context.Context, string, int64) ([]byte, bool, error) { return nil, false, nil },
					readUser:  func(context.Context, rdConsoleContext, string) ([]byte, bool, error) { return nil, false, nil },
					writeRoot: func(string, []byte) error { return nil },
					writeUser: func(context.Context, rdConsoleContext, string, []byte) error { return nil },
				},
				launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
					launched = true
					return nil
				},
			}
			report := p.ensure(context.Background())
			joined := strings.Join(calls, "\n")
			if !strings.Contains(joined, "bootout gui/501/") || !strings.Contains(joined, "bootout gui/502/") {
				t.Fatalf("A to B to C did not attempt every noncurrent UID:\n%s", joined)
			}
			if failUID == 0 {
				if !launched || fmt.Sprint(st.RustDeskManagedUIDs) != "[501 502 503]" ||
					fmt.Sprint(st.RustDeskActiveUIDs) != "[503]" || report.Status["provision_status"] != "ok" {
					t.Fatalf("successful A to B to C reconciliation wrong: state=%+v report=%+v", st, report)
				}
			} else if launched || fmt.Sprint(st.RustDeskManagedUIDs) != "[501 502 503]" ||
				fmt.Sprint(st.RustDeskActiveUIDs) != "[501 502 503]" ||
				report.Status["provision_detail"] != "disable_transition_failed" {
				t.Fatalf("failed retirement deleted ownership evidence or launched: state=%+v report=%+v", st, report)
			} else if !strings.Contains(joined, "bootout gui/503/") ||
				!strings.Contains(joined, "bootout "+rustDeskMachineService) {
				t.Fatalf("partial cleanup failure did not disable remaining/current jobs:\n%s", joined)
			}
		})
	}
}

func TestProvisioningStopsRustDeskBeforeConfigTransactionAndRestartsAfter(t *testing.T) {
	st := state{RustDeskManagedUIDs: []int{501}}
	sessionRunning, machineRunning := true, true
	reads := 0
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		call := strings.Join(args, " ")
		if len(args) > 0 && args[0] == "bootout" {
			if strings.Contains(call, rustDeskAgentLabel) {
				sessionRunning = false
			}
			if strings.Contains(call, rustDeskMachineService) {
				machineRunning = false
			}
			return "", nil
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	checkStopped := func() {
		reads++
		if sessionRunning || machineRunning {
			t.Fatalf("config transaction raced a running RustDesk job: session=%t machine=%t", sessionRunning, machineRunning)
		}
	}
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: run,
		installed: func() bool { return true },
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			return testTrustedArtifactEvidence()
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			return rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}, true
		},
		config: rdConfigAccess{
			read: func(context.Context, string, int64) ([]byte, bool, error) {
				checkStopped()
				return nil, false, nil
			},
			readUser: func(context.Context, rdConsoleContext, string) ([]byte, bool, error) {
				checkStopped()
				return nil, false, nil
			},
			writeRoot: func(string, []byte) error { return nil },
			writeUser: func(context.Context, rdConsoleContext, string, []byte) error { return nil },
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			if reads != 2 || sessionRunning || machineRunning {
				t.Fatal("launch occurred before the stopped config transaction completed")
			}
			sessionRunning, machineRunning = true, true
			return nil
		},
	}
	if report := p.ensure(context.Background()); report.Status["provision_status"] != "ok" || !sessionRunning || !machineRunning {
		t.Fatalf("stopped transaction did not restart exact jobs: %+v", report)
	}
}

func TestCanceledLaunchSetupRollsBackWithFreshCleanupContext(t *testing.T) {
	st := state{RustDeskManagedUIDs: []int{501}}
	outer, cancel := context.WithCancel(context.Background())
	defer cancel()
	launchFailed := false
	cleanupUsedCanceledContext := false
	var calls []string
	run := func(ctx context.Context, _ time.Duration, name string, args ...string) (string, error) {
		call := strings.Join(append([]string{name}, args...), " ")
		calls = append(calls, call)
		if launchFailed && ctx.Err() != nil {
			cleanupUsedCanceledContext = true
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	p := &rdProvisioner{
		relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: run,
		installed: func() bool { return true },
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			return testTrustedArtifactEvidence()
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			return rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}, true
		},
		config: rdConfigAccess{
			read:      func(context.Context, string, int64) ([]byte, bool, error) { return nil, false, nil },
			readUser:  func(context.Context, rdConsoleContext, string) ([]byte, bool, error) { return nil, false, nil },
			writeRoot: func(string, []byte) error { return nil },
			writeUser: func(context.Context, rdConsoleContext, string, []byte) error { return nil },
		},
		launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
			launchFailed = true
			cancel()
			return context.Canceled
		},
	}
	report := p.ensure(outer)
	joined := strings.Join(calls, "\n")
	if cleanupUsedCanceledContext || report.Status["provision_detail"] != "service_setup_failed" ||
		!strings.Contains(joined, "launchctl bootout gui/501/"+rustDeskAgentLabel) ||
		len(st.RustDeskActiveUIDs) != 0 {
		t.Fatalf("canceled setup did not use a fresh verified rollback: canceled=%t state=%+v report=%+v\n%s",
			cleanupUsedCanceledContext, st, report, joined)
	}
}

func TestCanceledSessionAndMachineStopsUseFreshDisableRollback(t *testing.T) {
	for _, cancelTarget := range []string{"session", "machine"} {
		t.Run(cancelTarget, func(t *testing.T) {
			st := state{RustDeskManagedUIDs: []int{501}}
			outer, cancel := context.WithCancel(context.Background())
			defer cancel()
			canceled := false
			freshRollback := false
			run := func(ctx context.Context, _ time.Duration, _ string, args ...string) (string, error) {
				call := strings.Join(args, " ")
				if len(args) > 0 && args[0] == "bootout" && !canceled &&
					(cancelTarget == "session" && strings.Contains(call, "gui/501/") ||
						cancelTarget == "machine" && strings.Contains(call, rustDeskMachineService)) {
					canceled = true
					cancel()
				}
				if canceled && ctx.Err() == nil && len(args) > 0 && args[0] == "bootout" {
					freshRollback = true
				}
				if len(args) > 0 && args[0] == "print" {
					if ctx.Err() != nil {
						return testLaunchdServerOutput("running", rustDeskBin), nil
					}
					return "not loaded", errors.New("not loaded")
				}
				return "", nil
			}
			p := &rdProvisioner{
				relayHost: "relay.example", relayKey: "key", expectedConsoleUID: 501, st: &st, run: run,
				installed: func() bool { return true },
				inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
					return testTrustedArtifactEvidence()
				},
				resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
					return rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}, true
				},
				config: rdConfigAccess{
					read:      func(context.Context, string, int64) ([]byte, bool, error) { return nil, false, nil },
					readUser:  func(context.Context, rdConsoleContext, string) ([]byte, bool, error) { return nil, false, nil },
					writeRoot: func(string, []byte) error { return nil },
					writeUser: func(context.Context, rdConsoleContext, string, []byte) error { return nil },
				},
				launchd: func(context.Context, rdCommandRunner, rdConsoleContext, bool, bool) error {
					t.Fatal("canceled stop reached launch setup")
					return nil
				},
			}
			report := p.ensure(outer)
			if !freshRollback || report.Status["provision_detail"] != "disable_transition_failed" ||
				len(st.RustDeskActiveUIDs) != 0 {
				t.Fatalf("%s cancellation did not receive fresh rollback: fresh=%t state=%+v report=%+v",
					cancelTarget, freshRollback, st, report)
			}
		})
	}
}

func TestManualInstallerRuntimePathAndUninstallSafetyContracts(t *testing.T) {
	read := func(name string) string {
		t.Helper()
		data, err := os.ReadFile(name)
		if err != nil {
			t.Fatal(err)
		}
		return string(data)
	}
	install := read("install.sh")
	readme := read("README.md")
	build := read("build.sh")
	plist := read("com.8westit.agent.plist")
	uninstall := read("uninstall.sh")
	protectedBinary := "/Library/Application Support/8WestIT/AgentRuntime/milepost-agent"

	for name, source := range map[string]string{"install": install, "readme": readme, "build": build} {
		if strings.Contains(source, "--key <") || strings.Contains(source, "--key ") {
			t.Fatalf("%s still places the enrollment secret in argv", name)
		}
	}
	for _, required := range []string{
		"--key-file", "--key-stdin", "/dev/fd/3", "'%d:%i:%u:%Lp:%z'", "64|65",
		"read -r -s -n 65 KEY", "unset KEY",
	} {
		if !strings.Contains(install, required) {
			t.Fatalf("manual installer lacks protected key-input control %q", required)
		}
	}
	if !strings.Contains(readme, "--proto '=https' --proto-redir '=https'") {
		t.Fatal("README hosted command does not pin HTTPS redirects")
	}
	for name, source := range map[string]string{"install": install, "plist": plist, "uninstall": uninstall, "readme": readme} {
		if !strings.Contains(source, protectedBinary) {
			t.Fatalf("%s drifted from protected daemon path", name)
		}
	}
	if strings.Contains(plist, "/usr/local/bin/milepost-agent") {
		t.Fatal("LaunchDaemon still executes the admin-writable legacy path")
	}
	bootstrapAt := strings.Index(install, `launchctl bootstrap system "$PLIST_DEST"`)
	legacyRemoveAt := strings.LastIndex(install, `rm -f "$LEGACY_BIN_DEST"`)
	if bootstrapAt < 0 || legacyRemoveAt < bootstrapAt {
		t.Fatal("legacy binary is not removed only after protected daemon bootstrap")
	}
	for _, exact := range []string{
		`"$BIN_DEST" --internal-rustdesk-managed-uids`,
		`if [ "$STATE_META" != "0:600" ]`,
		`verify_target_absent "gui/$MANAGED_UID/$RD_AGENT_LABEL"`,
		`verify_target_absent "user/$MANAGED_UID/$RD_AGENT_LABEL"`,
		`verify_target_absent "system/$RD_DAEMON_LABEL"`,
		`verify_target_absent "system/$LABEL"`,
		`if [ "$CLEANUP_OK" -ne 1 ]`,
		`"$BIN_DEST" --internal-rustdesk-scrub-access "${SCRUB_UIDS[@]}"`,
		`rm -f "$RD_AGENT_PLIST"`,
		`rm -f "$RD_DAEMON_PLIST"`,
	} {
		if !strings.Contains(uninstall, exact) {
			t.Fatalf("uninstall lacks exact Milepost-owned cleanup %q", exact)
		}
	}
	if strings.Index(uninstall, `if [ "$CLEANUP_OK" -ne 1 ]`) > strings.Index(uninstall, `rm -f "$RD_AGENT_PLIST"`) {
		t.Fatal("uninstall deletes ownership evidence before verified job absence")
	}
	scrubAt := strings.Index(uninstall, `"$BIN_DEST" --internal-rustdesk-scrub-access "${SCRUB_UIDS[@]}"`)
	deleteAt := strings.Index(uninstall, `rm -f "$RD_AGENT_PLIST"`)
	if scrubAt < 0 || deleteAt < scrubAt || !strings.Contains(readme, "cleanup-owned") {
		t.Fatal("uninstall lacks an explicit fail-closed access-field ownership/scrub boundary")
	}
	agentStopAt := strings.Index(uninstall, `verify_target_absent "system/$LABEL"`)
	ledgerReadAt := strings.Index(uninstall, `MANAGED_UIDS="$("$BIN_DEST" --internal-rustdesk-managed-uids)"`)
	userStopAt := strings.Index(uninstall, `verify_target_absent "gui/$MANAGED_UID/$RD_AGENT_LABEL"`)
	if agentStopAt < 0 || ledgerReadAt < agentStopAt || userStopAt < ledgerReadAt {
		t.Fatal("uninstall can snapshot ownership or retire RustDesk while the resident reconciler runs")
	}
	for _, forbidden := range []string{"rm -rf /Applications/RustDesk.app", "rm -rf /var/root/Library/Preferences/com.carriez.RustDesk"} {
		if strings.Contains(uninstall, forbidden) {
			t.Fatalf("uninstall removes ownership-ambiguous RustDesk asset: %q", forbidden)
		}
	}
	if strings.Contains(uninstall, "CURRENT_UID") || strings.Contains(uninstall, "$CURRENT_UID $MANAGED_UIDS") {
		t.Fatal("uninstall infers cleanup ownership from an unrelated current console user")
	}
	if !strings.Contains(uninstall, "RD_VENDOR_GLOBAL_AGENT") ||
		!strings.Contains(uninstall, "Validate/remove it manually, reboot") ||
		strings.Contains(uninstall, `verify_target_absent "login`+`window/`) ||
		strings.Contains(uninstall, `rm -f "$RD_VENDOR_GLOBAL_AGENT"`) {
		t.Fatal("uninstall does not preserve the unowned vendor-global conflict boundary")
	}
}

func TestRelayTomlMergePreservesUnknownsAndOwnsOnlyManagedKeys(t *testing.T) {
	original := "# keep this comment\nunknown = 'keep-me'\n" +
		"rendezvous_server = 'old:21116'\nrendezvous_server = 'duplicate:21116'\nnat_type = 0\n" +
		"[options]\nfuture-option = 'keep-too'\nstop-service = 'Y'\nkey = 'old-key'\nrelay-server = 'old'\n" +
		"[future]\nkey = 'future-key'\n"
	merged, err := rdMergeRelayConfig(original, "relay.example", "new-key")
	if err != nil {
		t.Fatal(err)
	}
	for _, preserved := range []string{"# keep this comment", "unknown = 'keep-me'", "future-option = 'keep-too'", "[future]", "key = 'future-key'"} {
		if !strings.Contains(merged, preserved) {
			t.Fatalf("merge dropped unknown content %q:\n%s", preserved, merged)
		}
	}
	for key, count := range map[string]int{
		"rendezvous_server = 'relay.example:21116'": 1,
		"nat_type = 0": 1,
		"custom-rendezvous-server = 'relay.example'": 1,
		"relay-server = 'relay.example'":             1,
		"api-server = ''":                            1,
		"key = 'new-key'":                            1,
	} {
		if got := strings.Count(merged, key); got != count {
			t.Fatalf("managed key %q count=%d:\n%s", key, got, merged)
		}
	}
	if strings.Contains(merged, "stop-service") {
		t.Fatalf("managed stop-service was not cleared:\n%s", merged)
	}
	natTwo, err := rdMergeRelayConfig("nat_type = 2\n", "relay.example", "new-key")
	if err != nil || !strings.Contains(natTwo, "nat_type = 2") || strings.Contains(natTwo, "nat_type = 1") {
		t.Fatalf("RustDesk-detected symmetric NAT state was rewritten: err=%v\n%s", err, natTwo)
	}
	facts := completeRemoteFacts()
	facts.ActualNatType = "2"
	if got := foldRemoteFacts(facts, time.Now()).Configuration.Relay; got != "match" {
		t.Fatalf("detected nat_type=2 incorrectly broke relay policy: %q", got)
	}
	again, err := rdMergeRelayConfig(merged, "relay.example", "new-key")
	if err != nil || again != merged {
		t.Fatalf("merge is not idempotent: err=%v\nfirst:\n%s\nsecond:\n%s", err, merged, again)
	}
}

func TestRelayTomlMergeRejectsInjectionAndPersistsClear(t *testing.T) {
	for _, input := range []struct{ host, key string }{
		{"relay.example\n[options]", "key"},
		{"relay.example", "bad'key"},
		{"relay.example", "bad\nkey"},
		{"2001:db8::1", "key"},
	} {
		if _, err := rdMergeRelayConfig("unknown='keep'\n", input.host, input.key); err == nil {
			t.Fatalf("relay injection accepted: host=%q key=%q", input.host, input.key)
		}
	}
	merged, err := rdMergeRelayConfig("[options]\nkey='old'\n", "relay.example", "")
	if err != nil || !strings.Contains(merged, "key = ''") {
		t.Fatalf("relay-key clear was not explicit: err=%v\n%s", err, merged)
	}
}

func TestRelayTomlInlineHeaderCommentsAndMultilineFailClosed(t *testing.T) {
	inline := "unknown='keep'\n[options] # preserve this valid header comment\nkey='old'\nfuture='keep-too'\n"
	merged, err := rdMergeRelayConfig(inline, "relay.example", "new-key")
	if err != nil || !strings.Contains(merged, "[options] # preserve this valid header comment") ||
		!strings.Contains(merged, "future='keep-too'") || !strings.Contains(merged, "key = 'new-key'") ||
		strings.Count(merged, "[options]") != 1 {
		t.Fatalf("inline-comment options table was not edited losslessly: err=%v\n%s", err, merged)
	}

	multiline := "description = \"\"\"\n[options]\nkey='looks-managed-but-is-text'\n\"\"\"\nunknown='preserve'\n"
	if merged, err := rdMergeRelayConfig(multiline, "relay.example", "new-key"); err == nil || merged != "" {
		t.Fatalf("multiline TOML was rewritten instead of failing closed: err=%v merged=%q", err, merged)
	}
	var writes int
	p := &rdProvisioner{relayHost: "relay.example", relayKey: "new-key", config: rdConfigAccess{
		read: func(context.Context, string, int64) ([]byte, bool, error) {
			return []byte(multiline), true, nil
		},
		writeRoot: func(string, []byte) error { writes++; return nil },
		writeUser: func(context.Context, rdConsoleContext, string, []byte) error {
			writes++
			return nil
		},
	}}
	if _, err := p.writeRelayConfig(context.Background(), rdConsoleContext{}, false); err == nil || writes != 0 {
		t.Fatalf("unsupported TOML did not preserve original: err=%v writes=%d", err, writes)
	}
}

func TestUninstallScrubRemovesOnlyRemoteAccessFieldsAndFailsClosed(t *testing.T) {
	relay := "# preserve\nunknown='keep'\nrendezvous_server='relay.example:21116'\nnat_type=2\n" +
		"[options] # preserve header\ncustom-rendezvous-server='relay.example'\nrelay-server='relay.example'\n" +
		"api-server=''\nkey='relay-key'\nstop-service='N'\nfuture='keep-too'\n" +
		"[future]\nkey='not-managed-here'\n"
	cleaned, changed, err := rdScrubRemoteAccessConfig(relay, false)
	if err != nil || !changed {
		t.Fatalf("relay access scrub failed: changed=%t err=%v", changed, err)
	}
	for _, preserved := range []string{"# preserve", "unknown='keep'", "nat_type=2", "future='keep-too'", "key='not-managed-here'"} {
		if !strings.Contains(cleaned, preserved) {
			t.Fatalf("relay scrub removed unrelated field %q:\n%s", preserved, cleaned)
		}
	}
	for _, key := range []string{"rendezvous_server", "custom-rendezvous-server", "relay-server", "api-server", "stop-service"} {
		if _, ok := rdTomlValueInSection(cleaned, map[string]string{
			"rendezvous_server": "", "custom-rendezvous-server": "options", "relay-server": "options",
			"api-server": "options", "stop-service": "options",
		}[key], key); ok {
			t.Fatalf("relay scrub left managed key %q:\n%s", key, cleaned)
		}
	}
	if _, ok := rdTomlValueInSection(cleaned, "options", "key"); ok {
		t.Fatalf("relay scrub left the managed options key:\n%s", cleaned)
	}

	credential := "# keep\npassword='encrypted'\nsalt='salt'\nid='123456789'\n[options]\npassword='unrelated-section'\n"
	credentialCleaned, changed, err := rdScrubRemoteAccessConfig(credential, true)
	if err != nil || !changed || strings.Contains(credentialCleaned, "password='encrypted'") ||
		strings.Contains(credentialCleaned, "salt='salt'") || !strings.Contains(credentialCleaned, "id='123456789'") ||
		!strings.Contains(credentialCleaned, "password='unrelated-section'") {
		t.Fatalf("credential scrub crossed its ownership boundary: changed=%t err=%v\n%s", changed, err, credentialCleaned)
	}
	multiline := "description='''\npassword='not-a-field'\n'''\n"
	if out, changed, err := rdScrubRemoteAccessConfig(multiline, true); err == nil || changed || out != "" {
		t.Fatalf("unsupported credential TOML did not fail closed: out=%q changed=%t err=%v", out, changed, err)
	}
}

func TestUninstallScrubCoversRootAndEveryRecordedUserWithVerification(t *testing.T) {
	aliceDir := filepath.Join("/Users/alice", "Library", "Preferences", "com.carriez.RustDesk")
	files := map[string][]byte{
		filepath.Join(rustDeskRootCfgDir, "RustDesk2.toml"): []byte("rendezvous_server='relay'\nunknown='root'\n"),
		filepath.Join(rustDeskRootCfgDir, "RustDesk.toml"):  []byte("password='root-pass'\nsalt='root-salt'\nid='root-id'\n"),
		filepath.Join(aliceDir, "RustDesk2.toml"):           []byte("[options]\nkey='key'\nunknown='alice'\n"),
		filepath.Join(aliceDir, "RustDesk.toml"):            []byte("password='pass'\nsalt='salt'\nid='alice-id'\n"),
	}
	var mu sync.Mutex
	read := func(path string) ([]byte, bool, error) {
		mu.Lock()
		defer mu.Unlock()
		value, ok := files[path]
		return append([]byte(nil), value...), ok, nil
	}
	write := func(path string, data []byte) error {
		mu.Lock()
		defer mu.Unlock()
		files[path] = append([]byte(nil), data...)
		return nil
	}
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		switch {
		case name == "id" && len(args) == 2 && args[0] == "-nu" && args[1] == "501":
			return "alice\n", nil
		case name == "id" && len(args) == 2 && args[0] == "-u" && args[1] == "alice":
			return "501\n", nil
		case name == "id" && len(args) == 2 && args[0] == "-g" && args[1] == "alice":
			return "20\n", nil
		case name == "dscl":
			return "NFSHomeDirectory: /Users/alice\n", nil
		default:
			return "", errors.New("unexpected identity command")
		}
	}
	access := rdConfigAccess{
		read: func(_ context.Context, path string, _ int64) ([]byte, bool, error) { return read(path) },
		readUser: func(_ context.Context, _ rdConsoleContext, path string) ([]byte, bool, error) {
			return read(path)
		},
		writeRoot: write,
		writeUser: func(_ context.Context, _ rdConsoleContext, path string, data []byte) error {
			return write(path, data)
		},
	}
	if err := rdScrubRemoteAccess(context.Background(), []int{501}, run, access); err != nil {
		t.Fatal(err)
	}
	for path, content := range files {
		if strings.Contains(path, "RustDesk2.toml") {
			_, latent, err := rdScrubRemoteAccessConfig(string(content), false)
			if err != nil || latent {
				t.Fatalf("relay access remained in %s: err=%v\n%s", path, err, content)
			}
		} else {
			_, latent, err := rdScrubRemoteAccessConfig(string(content), true)
			if err != nil || latent {
				t.Fatalf("credential access remained in %s: err=%v\n%s", path, err, content)
			}
		}
		if !strings.Contains(string(content), "unknown") && !strings.Contains(string(content), "id=") {
			t.Fatalf("scrub did not preserve unrelated content in %s: %s", path, content)
		}
	}

	// A writer that reports success without changing the file must fail the post-write proof.
	stubborn := rdConfigAccess{
		read: func(_ context.Context, path string, _ int64) ([]byte, bool, error) {
			if strings.HasSuffix(path, "RustDesk2.toml") {
				return []byte("rendezvous_server='still-live'\n"), true, nil
			}
			return nil, false, nil
		},
		writeRoot: func(string, []byte) error { return nil },
	}
	if err := rdScrubRemoteAccess(context.Background(), nil, run, stubborn); err == nil {
		t.Fatal("unverified access-field cleanup was accepted")
	}
}

func TestServingConfigurationProbeReadsExactSectionsAndPasswordSalt(t *testing.T) {
	home := t.TempDir()
	dir := filepath.Join(home, "Library", "Preferences", "com.carriez.RustDesk")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	relay := "rendezvous_server='relay.example:21116'\nnat_type=1\n" +
		"[options]\ncustom-rendezvous-server='relay.example'\nrelay-server='relay.example'\n" +
		"api-server=''\nkey='relay-key'\nstop-service='N'\n" +
		"[future]\nkey='must-not-win'\n"
	credential := "password='encrypted-password'\nsalt='credential-salt'\n[options]\npassword='must-not-win'\n"
	if err := os.WriteFile(filepath.Join(dir, "RustDesk2.toml"), []byte(relay), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "RustDesk.toml"), []byte(credential), 0o600); err != nil {
		t.Fatal(err)
	}
	facts := remoteProbeFacts{ConsoleUser: "alice", ConsoleUID: 501}
	console := rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: home}
	probeServingConfigurationWithRead(context.Background(), &facts, console, true,
		func(ctx context.Context, _ rdConsoleContext, path string) ([]byte, bool, error) {
			return rdReadBoundedRegular(ctx, path, rdMaxConfigBytes)
		})
	if !facts.RelayConfigKnown || !facts.RelayConfigExists || facts.ActualRelayKey != "relay-key" ||
		facts.StopService != "N" || !facts.CredentialKnown || facts.EncryptedCredential != "encrypted-password" ||
		facts.CredentialSalt != "credential-salt" {
		t.Fatalf("serving config probe parsed the wrong context/section: %+v", facts)
	}
}

func TestRelayConfigWritesUseConsoleAuthorityAndPreserveUnknowns(t *testing.T) {
	console := rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}
	var userPath, rootPath, userData, rootData string
	p := &rdProvisioner{
		relayHost: "relay.example",
		relayKey:  "relay-key",
		config: rdConfigAccess{
			read: func(_ context.Context, path string, _ int64) ([]byte, bool, error) {
				return []byte("unknown='preserve'\n[options]\nfuture='also-preserve'\n"), true, nil
			},
			readUser: func(_ context.Context, _ rdConsoleContext, _ string) ([]byte, bool, error) {
				return []byte("unknown='preserve'\n[options]\nfuture='also-preserve'\n"), true, nil
			},
			writeUser: func(_ context.Context, gotConsole rdConsoleContext, path string, data []byte) error {
				if gotConsole.User != console.User || gotConsole.UID != console.UID || gotConsole.GID != console.GID ||
					gotConsole.Home != console.Home {
					t.Fatalf("user write lost console identity: %+v", gotConsole)
				}
				userPath, userData = path, string(data)
				return nil
			},
			writeRoot: func(path string, data []byte) error {
				rootPath, rootData = path, string(data)
				return nil
			},
		},
	}
	changed, err := p.writeRelayConfig(context.Background(), console, true)
	if err != nil || !changed {
		t.Fatalf("relay config write failed: changed=%v err=%v", changed, err)
	}
	if userPath != filepath.Join(console.Home, "Library", "Preferences", "com.carriez.RustDesk", "RustDesk2.toml") ||
		rootPath != filepath.Join(rustDeskRootCfgDir, "RustDesk2.toml") {
		t.Fatalf("relay config targets wrong: user=%q root=%q", userPath, rootPath)
	}
	for name, content := range map[string]string{"user": userData, "root": rootData} {
		for _, preserved := range []string{"unknown='preserve'", "future='also-preserve'"} {
			if !strings.Contains(content, preserved) {
				t.Fatalf("%s config dropped %q:\n%s", name, preserved, content)
			}
		}
	}
}

func TestBoundedSafeReadsAndAtomicWritesRejectSpecialFiles(t *testing.T) {
	regular := filepath.Join(t.TempDir(), "config.toml")
	if err := os.WriteFile(regular, []byte("key='value'\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if data, exists, err := rdReadBoundedRegular(context.Background(), regular, 1024); err != nil || !exists || string(data) != "key='value'\n" {
		t.Fatalf("bounded regular read failed: exists=%v err=%v data=%q", exists, err, data)
	}
	cancelled, cancel := context.WithCancel(context.Background())
	cancel()
	if _, _, err := rdReadBoundedRegular(cancelled, regular, 1024); !errors.Is(err, context.Canceled) {
		t.Fatalf("cancelled read returned %v", err)
	}
	if _, _, err := rdReadBoundedRegular(context.Background(), regular, 2); !errors.Is(err, errRDFileTooLarge) {
		t.Fatalf("oversized read returned %v", err)
	}
	directory := t.TempDir()
	openDirectory := func(string) (*os.File, error) { return os.Open(directory) }
	if _, _, err := rdReadBoundedRegularWith(context.Background(), "ignored", 1024, openDirectory); !errors.Is(err, errRDUnsafeFile) {
		t.Fatalf("special-file seam returned %v", err)
	}
	symlink := filepath.Join(filepath.Dir(regular), "linked.toml")
	if err := os.Symlink(regular, symlink); err == nil {
		if _, _, err := rdReadBoundedRegular(context.Background(), symlink, 1024); err == nil {
			t.Fatal("symlink read was accepted")
		}
		if err := rdAtomicWriteRegular(symlink, []byte("replace"), 0o600, -1, -1); !errors.Is(err, errRDUnsafeFile) {
			t.Fatalf("symlink write returned %v", err)
		}
	}
}

func TestUserCredentialProbeRejectsWrongOwnerWritableAndUnreadableFiles(t *testing.T) {
	if !rdUserMetadataAllowed(501, 501, 0o600) {
		t.Fatal("exact-owner private regular config was rejected")
	}
	for _, candidate := range []struct {
		owner int
		mode  os.FileMode
	}{{0, 0o600}, {502, 0o600}, {501, 0o622}, {501, os.ModeDir | 0o700}, {501, os.ModeSymlink | 0o600}} {
		if rdUserMetadataAllowed(candidate.owner, 501, candidate.mode) {
			t.Fatalf("unsafe user credential metadata accepted: owner=%d mode=%v", candidate.owner, candidate.mode)
		}
	}
	facts := remoteProbeFacts{}
	console := rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}
	probeServingConfigurationWithRead(context.Background(), &facts, console, true,
		func(_ context.Context, _ rdConsoleContext, path string) ([]byte, bool, error) {
			if strings.HasSuffix(path, "RustDesk.toml") {
				return nil, false, os.ErrPermission
			}
			return nil, false, nil
		})
	if facts.CredentialKnown || facts.EncryptedCredential != "" || facts.CredentialSalt != "" {
		t.Fatalf("unreadable credential file was treated as local proof: %+v", facts)
	}
}

func TestCommandOutputBufferIsBoundedWithoutBlockingWriter(t *testing.T) {
	buffer := &rdBoundedCommandBuffer{limit: 4}
	if n, err := buffer.Write([]byte("abc")); err != nil || n != 3 {
		t.Fatalf("first write n=%d err=%v", n, err)
	}
	if n, err := buffer.Write([]byte("defgh")); err != nil || n != 5 {
		t.Fatalf("truncating write must still consume producer bytes: n=%d err=%v", n, err)
	}
	if got := buffer.String(); got != "abcd" || !buffer.truncated {
		t.Fatalf("bounded command buffer got=%q truncated=%v", got, buffer.truncated)
	}
}

func TestInternalUserWriteIsRestrictedToExactHomeConfig(t *testing.T) {
	home := t.TempDir()
	t.Setenv("HOME", home)
	allowed := filepath.Join(home, "Library", "Preferences", "com.carriez.RustDesk", "RustDesk2.toml")
	if !rdAllowedUserConfigPath(allowed) || rdAllowedUserConfigPath(filepath.Join(t.TempDir(), "Library", "Preferences", "com.carriez.RustDesk", "RustDesk2.toml")) {
		t.Fatal("user config path allowlist is not bound to HOME")
	}
	if err := rdInternalUserWrite(allowed, strings.NewReader("managed='yes'\n")); err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(allowed)
	if err != nil || string(data) != "managed='yes'\n" {
		t.Fatalf("internal user write failed: err=%v data=%q", err, data)
	}
}

func TestDarwinAuthorityDropClearsRootSupplementaryGroups(t *testing.T) {
	source, err := os.ReadFile("safeio_darwin.go")
	if err != nil {
		t.Fatal(err)
	}
	text := string(source)
	if strings.Contains(text, "NoSetGroups: true") || strings.Count(text, "Groups: make([]uint32, 0)") != 2 {
		t.Fatalf("console-user child must explicitly clear root supplementary groups")
	}
}

func TestCredentialReadinessAndGenerationRequirePasswordAndSalt(t *testing.T) {
	facts := completeRemoteFacts()
	want := remoteGeneration(facts)
	facts.CredentialSalt = ""
	report := foldRemoteFacts(facts, time.Now())
	if report.Configuration.Credential != "missing" || report.Generation == want {
		t.Fatalf("missing salt did not close/change credential generation: %+v", report.Configuration)
	}
	facts = completeRemoteFacts()
	facts.EncryptedCredential = ""
	if got := foldRemoteFacts(facts, time.Now()).Configuration.Credential; got != "missing" {
		t.Fatalf("missing encrypted password reported %q", got)
	}
}

func TestHeartbeatRelayRotationPreservesPresenceAndClear(t *testing.T) {
	response := parseHeartbeatResponse([]byte(`{"ok":true,"pending_jobs":2,"rustdesk":{"relay_host":"","relay_key":"new-key"}}`))
	if response.PendingJobs != 2 || !response.RustDesk.HostPresent || response.RustDesk.Host != "" ||
		!response.RustDesk.KeyPresent || response.RustDesk.Key != "new-key" {
		t.Fatalf("heartbeat relay block parsed incorrectly: %+v", response)
	}
	st := state{RelayHost: "old-host", RelayKey: "old-key"}
	if !applyRelayRotation(&st, response.RustDesk) || st.RelayHost != "" || st.RelayKey != "new-key" {
		t.Fatalf("present rotation including clear was not applied: %+v", st)
	}
	absent := parseHeartbeatResponse([]byte(`{"ok":true,"rustdesk":{"relay_key":null}}`))
	if absent.RustDesk.HostPresent || absent.RustDesk.KeyPresent || applyRelayRotation(&st, absent.RustDesk) {
		t.Fatalf("absent/non-string fields unexpectedly mutated state: %+v", absent)
	}
	invalidExact := relayRotation{HostPresent: true, Host: " relay.example ", KeyPresent: true, Key: " key "}
	if !applyRelayRotation(&st, invalidExact) || st.RelayHost != invalidExact.Host || st.RelayKey != invalidExact.Key ||
		rdValidateRelay(st.RelayHost, st.RelayKey) == nil {
		t.Fatalf("present invalid policy was normalized instead of persisted/failing closed: %+v", st)
	}
}

func TestInputEpochAndResultGuardRejectABAAndLateWork(t *testing.T) {
	tracker := &remoteInputTracker{}
	a1 := tracker.update(state{Token: "token", RelayHost: "a", RelayKey: "key"})
	b := tracker.update(state{Token: "token", RelayHost: "b", RelayKey: "key"})
	a2 := tracker.update(state{Token: "token", RelayHost: "a", RelayKey: "key"})
	if !(a1.Epoch < b.Epoch && b.Epoch < a2.Epoch) || a1 == a2 {
		t.Fatalf("input epoch did not distinguish ABA: a1=%+v b=%+v a2=%+v", a1, b, a2)
	}
	st := state{RustDeskProvisionStatus: "keep"}
	rd := rdReport{Version: "keep"}
	late := rdProvisionResult{Binding: a1, State: state{RustDeskProvisionStatus: "stale"}, Report: rdReport{Version: "stale"}}
	if applyProvisionResult(a2, &st, &rd, late) || st.RustDeskProvisionStatus != "keep" || rd.Version != "keep" {
		t.Fatalf("late result crossed ABA guard: state=%+v report=%+v", st, rd)
	}

	cache := &remoteProbeCache{}
	cache.updateInput(a1)
	cache.updateInput(b)
	cache.updateInput(a2)
	cache.publishForInput(a1, foldRemoteFacts(completeRemoteFacts(), time.Now()))
	if cache.snapshot() != nil {
		t.Fatal("late readiness probe crossed ABA guard")
	}
}

func TestStatefulExecutionLockRejectsConcurrentEnrollmentPath(t *testing.T) {
	lockPath := filepath.Join(t.TempDir(), "agent.lock")
	first, err := acquireAgentInstanceLockAt(lockPath)
	if err != nil {
		t.Fatal(err)
	}
	defer first.Close()

	enrollmentCalls := 0
	second, err := acquireAgentInstanceLockAt(lockPath)
	if err == nil {
		enrollmentCalls++
		_ = second.Close()
	}
	if !errors.Is(err, errAgentAlreadyRunning) || enrollmentCalls != 0 {
		t.Fatalf("contending process reached enrollment: err=%v calls=%d", err, enrollmentCalls)
	}
	if err := first.Close(); err != nil {
		t.Fatal(err)
	}
	third, err := acquireAgentInstanceLockAt(lockPath)
	if err != nil {
		t.Fatalf("lock was not released: %v", err)
	}
	_ = third.Close()

	mainSource, err := os.ReadFile("main.go")
	if err != nil {
		t.Fatal(err)
	}
	text := string(mainSource)
	if strings.Index(text, "acquireAgentInstanceLock()") > strings.Index(text, "if st, err = ensureEnrolled") {
		t.Fatal("stateful execution can enroll before acquiring the process-wide lock")
	}
}

func TestProvisionCoordinatorIsSerializedAndHeartbeatIndependent(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan uint64, 2)
	release := make(chan struct{}, 2)
	var running atomic.Int32
	var maximum atomic.Int32
	provision := func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
		current := running.Add(1)
		for {
			old := maximum.Load()
			if current <= old || maximum.CompareAndSwap(old, current) {
				break
			}
		}
		defer running.Add(-1)
		started <- in.Binding.Epoch
		select {
		case <-ctx.Done():
		case <-release:
		}
		return rdProvisionResult{State: in.State, Report: rdReport{Version: fmt.Sprint(in.Binding.Epoch)}}
	}
	coordinator := newRDProvisionCoordinator(ctx, time.Second, provision)
	first := remoteProbeInput{Token: "token", RelayHost: "a", Epoch: 1}
	second := remoteProbeInput{Token: "token", RelayHost: "b", Epoch: 2}
	if !coordinator.request(first, state{Token: "token"}) {
		t.Fatal("authorized first coordinator request was rejected")
	}
	select {
	case got := <-started:
		if got != 1 {
			t.Fatalf("first worker epoch=%d", got)
		}
	case <-time.After(time.Second):
		t.Fatal("authorized first coordinator worker did not start")
	}

	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
	}))
	defer server.Close()
	cli := newClient(server.URL)
	cli.token = "token"
	start := time.Now()
	if status, _, err := cli.heartbeat("", "", agentVersion, rdReport{}); err != nil || status != http.StatusOK {
		t.Fatalf("heartbeat while provisioner blocked: status=%d err=%v", status, err)
	}
	if !coordinator.request(second, state{Token: "token"}) {
		t.Fatal("authorized replacement coordinator request was rejected")
	}
	if elapsed := time.Since(start); elapsed > 500*time.Millisecond {
		t.Fatalf("blocked provisioning delayed heartbeat/scheduling by %s", elapsed)
	}
	release <- struct{}{}
	select {
	case got := <-started:
		if got != 2 {
			t.Fatalf("pending worker epoch=%d", got)
		}
	case <-time.After(time.Second):
		t.Fatal("latest pending generation did not start")
	}
	if maximum.Load() != 1 {
		t.Fatalf("provisioning ran concurrently: max=%d", maximum.Load())
	}
	release <- struct{}{}
	deadline := time.Now().Add(time.Second)
	for time.Now().Before(deadline) {
		if result, ok := coordinator.takeResult(); ok && result.Binding == second {
			return
		}
		time.Sleep(time.Millisecond)
	}
	t.Fatal("latest serialized provisioning result was not published")
}

func TestProvisionCoordinatorPreservesDisableBarrierBeforeFreshNormal(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan string, 3)
	releaseDisable := make(chan struct{})
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
			switch {
			case in.Disable:
				started <- "disable"
				select {
				case <-releaseDisable:
				case <-ctx.Done():
				}
			case in.Binding.Epoch == 1:
				started <- "old-normal"
				<-ctx.Done()
			default:
				started <- "fresh-normal"
			}
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	old := remoteProbeInput{Token: "old", ConsoleUID: 501, Epoch: 1}
	revoked := remoteProbeInput{ConsoleUID: 501, Epoch: 2}
	fresh := remoteProbeInput{Token: "fresh", ConsoleUID: 501, Epoch: 3}
	coordinator.request(old, state{Token: "old"})
	if got := <-started; got != "old-normal" {
		t.Fatalf("first pass=%q", got)
	}
	coordinator.requestDisable(revoked, state{})
	coordinator.request(fresh, state{Token: "fresh"})
	select {
	case got := <-started:
		if got != "disable" {
			t.Fatalf("fresh work crossed disable barrier: %q", got)
		}
	case <-time.After(time.Second):
		t.Fatal("disable barrier did not start after canceled old normal")
	}
	select {
	case got := <-started:
		t.Fatalf("work %q started before verified disable completed", got)
	case <-time.After(25 * time.Millisecond):
	}
	close(releaseDisable)
	select {
	case got := <-started:
		if got != "fresh-normal" {
			t.Fatalf("post-disable pass=%q", got)
		}
	case <-time.After(time.Second):
		t.Fatal("fresh normal did not start after disable barrier")
	}
}

func TestConsoleTransitionBarrierRejectsStaleRequestsAndABARelease(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan rdProvisionInput, 1)
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	a1 := remoteProbeInput{Token: "token", ConsoleUID: 501, Epoch: 1}
	b := remoteProbeInput{Token: "token", ConsoleUID: 502, Epoch: 2}
	a2 := remoteProbeInput{Token: "token", ConsoleUID: 501, Epoch: 3}
	authorized := state{Token: "token"}
	firstEpoch, firstDone := coordinator.raiseConsoleTransition()
	<-firstDone
	if coordinator.request(a1, authorized) {
		t.Fatal("post-edge stale A request crossed the persistent barrier")
	}
	secondEpoch, secondDone := coordinator.raiseConsoleTransition()
	<-secondDone
	if secondEpoch <= firstEpoch {
		t.Fatalf("A-B-A barrier epoch did not advance: first=%d second=%d", firstEpoch, secondEpoch)
	}
	if coordinator.releaseConsoleTransition(firstEpoch) {
		t.Fatal("older A-B completion released the newer B-A barrier")
	}
	if coordinator.request(b, authorized) || coordinator.request(a2, authorized) {
		t.Fatal("normal work started before the latest A-B-A proof was acknowledged")
	}
	if !coordinator.releaseConsoleTransition(secondEpoch) {
		t.Fatal("latest barrier epoch could not be released")
	}
	if !coordinator.request(a2, authorized) {
		t.Fatal("fresh same-UID generation was not accepted after latest proof")
	}
	select {
	case in := <-started:
		if in.Binding != a2 {
			t.Fatalf("post-release worker used stale binding: %+v", in.Binding)
		}
	case <-time.After(time.Second):
		t.Fatal("fresh worker did not start after exact barrier release")
	}
}

func TestConsoleTransitionSaveFailureKeepsBarrierAndActiveEvidence(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	st := state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}
	epoch, activeDone := coordinator.raiseConsoleTransition()
	<-activeDone
	wantSave := errors.New("disk full")
	_, ready, err := finalizeConsoleTransition(&st, coordinator, testAbsentLaunchdRunner,
		epoch, true, func(state) error { return wantSave })
	if !errors.Is(err, wantSave) || ready {
		t.Fatalf("save failure did not fail closed: ready=%v err=%v", ready, err)
	}
	if fmt.Sprint(st.RustDeskActiveUIDs) != "[501]" {
		t.Fatalf("save failure discarded durable active evidence: %+v", st)
	}
	if coordinator.request(remoteProbeInput{Token: "token", ConsoleUID: 502, Epoch: 2}, st) {
		t.Fatal("save failure released the console barrier")
	}
}

func TestConsoleTransitionWaitsForCanceledWorkerThenProvesAbsenceAgain(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	activeStarted := make(chan struct{})
	releaseActive := make(chan struct{})
	freshStarted := make(chan struct{}, 1)
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			if in.Binding.Epoch == 1 {
				close(activeStarted)
				// Model a command already crossing its launch boundary: cancellation is observed by
				// the coordinator, but the worker cannot return until the command releases.
				<-releaseActive
			} else {
				freshStarted <- struct{}{}
			}
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	var guiStops atomic.Int32
	firstStop := make(chan struct{})
	var firstStopOnce sync.Once
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		if len(args) > 1 && args[0] == "bootout" && strings.Contains(args[1], "gui/501/") {
			if guiStops.Add(1) == 1 {
				firstStopOnce.Do(func() { close(firstStop) })
			}
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	st := state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}
	old := remoteProbeInput{Token: "token", ConsoleUID: 501, Epoch: 1}
	coordinator.request(old, st)
	<-activeStarted
	transition := startConsoleTransition(&st, coordinator, run)
	select {
	case <-firstStop:
	case <-time.After(time.Second):
		t.Fatal("transition did not perform its initial stop")
	}
	if coordinator.request(old, st) {
		t.Fatal("canceled worker generation was accepted again behind the first stop")
	}
	select {
	case <-transition.Done:
		t.Fatal("transition certified absence before the canceled worker exited")
	case <-time.After(25 * time.Millisecond):
	}
	close(releaseActive)
	var result consoleTransitionResult
	select {
	case result = <-transition.Done:
	case <-time.After(time.Second):
		t.Fatal("transition did not finish after the active worker exited")
	}
	if !result.Ready || guiStops.Load() < 2 {
		t.Fatalf("transition skipped post-worker absence proof: ready=%v guiStops=%d report=%+v",
			result.Ready, guiStops.Load(), result.Report)
	}
	fresh := remoteProbeInput{Token: "token", ConsoleUID: 502, Epoch: 2}
	if coordinator.request(fresh, st) {
		t.Fatal("fresh normal started before the main loop acknowledged final proof")
	}
	if !coordinator.releaseConsoleTransition(transition.BarrierEpoch) || !coordinator.request(fresh, st) {
		t.Fatal("fresh normal was not accepted after exact final-proof acknowledgement")
	}
	select {
	case <-freshStarted:
	case <-time.After(time.Second):
		t.Fatal("fresh normal did not start")
	}
}

func TestConsoleBarrierOutlivesStaleCycleAndSlowInventory(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	heartbeatStarted := make(chan struct{})
	releaseHeartbeat := make(chan struct{})
	inventoryStarted := make(chan struct{})
	releaseInventory := make(chan struct{})
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		switch request.URL.Path {
		case "/api/heartbeat.php":
			close(heartbeatStarted)
			<-releaseHeartbeat
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
		case "/api/inventory.php":
			close(inventoryStarted)
			<-releaseInventory
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte(`{"ok":true}`))
		default:
			http.NotFound(w, request)
		}
	}))
	defer server.Close()
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan rdProvisionInput, 2)
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	coordinator.cleanup = testAbsentLaunchdRunner
	st := state{Token: "token", RelayHost: "relay.example", RelayKey: "key",
		RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501}, RustDeskUIDLedger: rustDeskUIDLedgerV2}
	tracker := &remoteInputTracker{}
	input, _, _ := tracker.updateForSession(st, consoleSession{User: "alice", UID: 501})
	probe := &remoteProbeCache{}
	probe.updateInput(input)
	cli := newClient(server.URL)
	cli.token = st.Token
	cycleDone := make(chan struct{})
	go func() {
		runCycleForSupervisorTransition(cli, config{}, &st, consoleSession{User: "alice", UID: 501}, true,
			&rdReport{Status: map[string]any{}}, true, tracker, probe, coordinator, 0, true, nil,
			func() map[string]any { return map[string]any{} })
		close(cycleDone)
	}()
	<-heartbeatStarted
	transition := startConsoleTransition(&st, coordinator, testAbsentLaunchdRunner)
	close(releaseHeartbeat)
	select {
	case <-inventoryStarted:
	case <-time.After(time.Second):
		t.Fatal("stale cycle did not reach held inventory request")
	}
	select {
	case in := <-started:
		t.Fatalf("stale normal restarted after edge and before slow inventory: %+v", in)
	case <-time.After(25 * time.Millisecond):
	}
	result := <-transition.Done
	if !result.Ready {
		t.Fatalf("independent transition proof failed while inventory was held: %+v", result.Report)
	}
	close(releaseInventory)
	<-cycleDone
	if !coordinator.releaseConsoleTransition(transition.BarrierEpoch) {
		t.Fatal("matching transition could not release barrier after stale cycle exited")
	}
	fresh := remoteProbeInput{Token: "token", ConsoleUID: 502, Epoch: input.Epoch + 1}
	if !coordinator.request(fresh, st) {
		t.Fatal("fresh request rejected after transition release")
	}
	select {
	case in := <-started:
		if in.Binding != fresh {
			t.Fatalf("wrong post-inventory binding started: %+v", in.Binding)
		}
	case <-time.After(time.Second):
		t.Fatal("fresh request did not start after held inventory completed")
	}
}

func TestManagedUIDLedgerIsDurableBeforeProvisionWorkerStarts(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	started := make(chan state, 1)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			onDisk, err := loadState()
			if err != nil {
				t.Errorf("worker could not read pre-start state: %v", err)
			}
			started <- onDisk
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	st := state{Token: "token", RustDeskManagedUIDs: []int{501}}
	binding := remoteProbeInput{Token: "token", ConsoleUID: 502, Epoch: 1}
	if !requestProvisionWithRecordedUID(&st, binding, coordinator) {
		t.Fatal("provision request was not accepted")
	}
	select {
	case onDisk := <-started:
		if fmt.Sprint(onDisk.RustDeskManagedUIDs) != "[501 502]" ||
			fmt.Sprint(onDisk.RustDeskActiveUIDs) != "[501 502]" || onDisk.RustDeskManagedUID != 0 ||
			onDisk.RustDeskUIDLedger != rustDeskUIDLedgerV2 {
			t.Fatalf("worker started before durable UID evidence: %+v", onDisk)
		}
	case <-time.After(time.Second):
		t.Fatal("provision worker did not start")
	}
}

func TestCorruptLedgerSchedulingAlwaysQueuesPriorityDisable(t *testing.T) {
	for _, tc := range []struct {
		name    string
		request func(*state, remoteProbeInput, *rdProvisionCoordinator) bool
	}{
		{name: "startup_normal", request: requestProvisionWithRecordedUID},
		{name: "revoked_401", request: requestDisableWithRecordedUID},
	} {
		t.Run(tc.name, func(t *testing.T) {
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			started := make(chan rdProvisionInput, 1)
			coordinator := newRDProvisionCoordinator(ctx, time.Second,
				func(_ context.Context, in rdProvisionInput) rdProvisionResult {
					started <- in
					return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
				})
			st := state{RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{502},
				RustDeskUIDLedger: rustDeskUIDLedgerV2}
			binding := remoteProbeInput{Token: "token", ConsoleUID: 501, Epoch: 1}
			if tc.request(&st, binding, coordinator) {
				t.Fatal("corrupt ledger request reported normal acceptance")
			}
			select {
			case in := <-started:
				if !in.Disable || fmt.Sprint(in.State.RustDeskActiveUIDs) != "[502]" {
					t.Fatalf("corrupt raw evidence bypassed priority disable: %+v", in)
				}
			case <-time.After(time.Second):
				t.Fatal("corrupt ledger did not queue disable")
			}
		})
	}
}

func TestStartupPersistedActiveMismatchClosesBeforeNetworkPath(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	st := state{RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}
	if err := saveState(st); err != nil {
		t.Fatal(err)
	}
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	if !closeStartupActiveMismatch(&st, consoleSession{User: "bob", UID: 502}, run) {
		t.Fatal("startup mismatch was not closed")
	}
	onDisk, err := loadState()
	if err != nil {
		t.Fatal(err)
	}
	if len(st.RustDeskActiveUIDs) != 0 || len(onDisk.RustDeskActiveUIDs) != 0 ||
		!strings.Contains(strings.Join(calls, "\n"), "launchctl bootout gui/501/"+rustDeskAgentLabel) {
		t.Fatalf("startup mismatch evidence was not retired durably: state=%+v disk=%+v calls=%v", st, onDisk, calls)
	}
	mainSource, err := os.ReadFile("main.go")
	if err != nil {
		t.Fatal(err)
	}
	text := string(mainSource)
	closeAt := strings.Index(text, "startupReady := closeStartupActiveMismatch")
	networkAt := strings.Index(text, "runCycleForSupervisorEpoch(cli, cfg, &st, initialConsole")
	if closeAt < 0 || networkAt < closeAt {
		t.Fatal("resident startup can reach heartbeat before persisted mismatch closure")
	}
	preNetworkAt := strings.Index(text, "preNetworkEndpointClosure(&st, currentConsoleSession(), rdRunContext)")
	enrollAt := strings.Index(text, "st, err = ensureEnrolled(cli, cfg, st)")
	if preNetworkAt < 0 || enrollAt < preNetworkAt {
		t.Fatal("top-level startup can enroll before token/session endpoint closure")
	}
}

func TestPreNetworkClosureStopsTokenlessMismatchAndCorruptEvidence(t *testing.T) {
	for _, tc := range []struct {
		name      string
		st        state
		console   consoleSession
		wantError bool
		stopUID   int
	}{
		{
			name: "token_empty_current_session",
			st: state{RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
				RustDeskUIDLedger: rustDeskUIDLedgerV2},
			console: consoleSession{User: "alice", UID: 501}, stopUID: 501,
		},
		{
			name: "persisted_session_mismatch",
			st: state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
				RustDeskUIDLedger: rustDeskUIDLedgerV2},
			console: consoleSession{User: "bob", UID: 502}, stopUID: 501,
		},
		{
			name: "corrupt_relation_uses_bounded_active_evidence",
			st: state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{502},
				RustDeskUIDLedger: rustDeskUIDLedgerV2},
			console: consoleSession{User: "alice", UID: 501}, stopUID: 502, wantError: true,
		},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Setenv("MP_AGENT_DIR", t.TempDir())
			var calls []string
			run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
				calls = append(calls, strings.Join(append([]string{name}, args...), " "))
				if len(args) > 0 && args[0] == "print" {
					return "not loaded", errors.New("not loaded")
				}
				return "", nil
			}
			err := preNetworkEndpointClosure(&tc.st, tc.console, run)
			if (err != nil) != tc.wantError {
				t.Fatalf("pre-network result err=%v wantError=%v", err, tc.wantError)
			}
			if !strings.Contains(strings.Join(calls, "\n"),
				fmt.Sprintf("launchctl bootout gui/%d/%s", tc.stopUID, rustDeskAgentLabel)) {
				t.Fatalf("pre-network closure did not retire bounded UID %d: %v", tc.stopUID, calls)
			}
			onDisk, loadErr := loadState()
			if loadErr != nil {
				t.Fatal(loadErr)
			}
			if !tc.wantError && len(onDisk.RustDeskActiveUIDs) != 0 {
				t.Fatalf("successful closure did not persist absence evidence: %+v", onDisk)
			}
		})
	}
}

// launchctl's exact answers on macOS 15 (2026-10-20) after user 501 signed out while user 502 kept
// the Mac: the GUI domain is gone, so the service cannot even be looked up there.
const testGUIDomainGone125 = "Could not print domain: 125: Domain does not support specified action\n"

func TestStopSessionJobsAcceptsSignedOutGUIDomainOnlyWithUserAbsence(t *testing.T) {
	userAbsent := "Bad request.\nCould not find service \"" + rustDeskAgentLabel + "\" in domain for uid: 501\n"
	noGUIDomain := "Bad request.\nCould not find domain for user gui: 501\n"
	present := "gui/501/" + rustDeskAgentLabel + " = {\n\tstate = running\n}\n"
	exit := func(code int) error { return fmt.Errorf("exit status %d", code) }
	type reply struct {
		output string
		err    error
	}
	for _, tc := range []struct {
		name   string
		gui    reply
		user   reply
		proven bool
	}{
		{"gui_125_user_absent", reply{testGUIDomainGone125, exit(125)}, reply{userAbsent, exit(113)}, true},
		{"gui_domain_not_found_user_absent", reply{noGUIDomain, exit(112)}, reply{userAbsent, exit(113)}, true},
		{"gui_125_user_also_125", reply{testGUIDomainGone125, exit(125)}, reply{testGUIDomainGone125, exit(125)}, false},
		{"gui_125_user_present", reply{testGUIDomainGone125, exit(125)}, reply{present, nil}, false},
		{"gui_125_user_unreadable", reply{testGUIDomainGone125, exit(125)}, reply{"Could not print domain: 1: Operation not permitted\n", exit(1)}, false},
		{"gui_125_text_without_failure", reply{testGUIDomainGone125, nil}, reply{userAbsent, exit(113)}, false},
		{"gui_present_user_absent", reply{present, nil}, reply{userAbsent, exit(113)}, false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
				if len(args) == 2 && args[0] == "print" {
					if strings.HasPrefix(args[1], "gui/") {
						return tc.gui.output, tc.gui.err
					}
					return tc.user.output, tc.user.err
				}
				return "", nil
			}
			err := rdStopSessionJobs(context.Background(), run, 501)
			if (err == nil) != tc.proven {
				t.Fatalf("absence proven=%v, want %v (err=%v)", err == nil, tc.proven, err)
			}
		})
	}
}

func TestPreNetworkClosureAfterPreviousUserSignedOut(t *testing.T) {
	userAbsent := "Bad request.\nCould not find service \"" + rustDeskAgentLabel + "\" in domain for uid: 501\n"
	for _, tc := range []struct {
		name      string
		userReply string
		proven    bool
	}{
		{"user_domain_proves_absence", userAbsent, true},
		{"user_domain_unproven", testGUIDomainGone125, false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Setenv("MP_AGENT_DIR", t.TempDir())
			var calls []string
			run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
				calls = append(calls, strings.Join(append([]string{name}, args...), " "))
				if len(args) == 2 && args[0] == "print" {
					switch {
					case strings.HasPrefix(args[1], "gui/501/"):
						return testGUIDomainGone125, errors.New("exit status 125")
					case strings.HasPrefix(args[1], "user/501/"):
						return tc.userReply, errors.New("exit status 125")
					}
					return "Could not find service", errors.New("exit status 113")
				}
				return "", nil
			}
			st := state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
				RustDeskUIDLedger: rustDeskUIDLedgerV2}
			err := preNetworkEndpointClosure(&st, consoleSession{User: "bob", UID: 502}, run)
			onDisk, loadErr := loadState()
			if loadErr != nil {
				t.Fatal(loadErr)
			}
			if tc.proven {
				if err != nil || len(onDisk.RustDeskActiveUIDs) != 0 {
					t.Fatalf("signed-out user's closure was not accepted: err=%v disk=%+v", err, onDisk)
				}
				return
			}
			if !errors.Is(err, errRustDeskClosureUnproven) {
				t.Fatalf("an unproven closure must be the non-fatal kind, got %v", err)
			}
			if len(onDisk.RustDeskActiveUIDs) != 1 || onDisk.RustDeskActiveUIDs[0] != 501 ||
				onDisk.RustDeskProvisionDetail != "disable_transition_failed" {
				t.Fatalf("an unproven closure must keep its evidence and reason: %+v", onDisk)
			}
			report := rdStateReport(&onDisk)
			if report.Status["provision_status"] != "error" || report.Status["provision_detail"] != "disable_transition_failed" {
				t.Fatalf("the heartbeat must say why RustDesk is off: %+v", report.Status)
			}
			for _, call := range calls {
				if !strings.HasPrefix(call, "launchctl bootout ") && !strings.HasPrefix(call, "launchctl print ") {
					t.Fatalf("an unproven closure may only stop and verify, never start: %q", call)
				}
			}
		})
	}
}

func TestStartupKeepsRunningWhenClosureIsUnproven(t *testing.T) {
	source, err := os.ReadFile("main.go")
	if err != nil {
		t.Fatal(err)
	}
	text := string(source)
	call := strings.Index(text, "preNetworkEndpointClosure(&st, currentConsoleSession(), rdRunContext)")
	guard := strings.Index(text, "if !errors.Is(err, errRustDeskClosureUnproven) {")
	fatal := strings.Index(text, `log.Fatalf("pre-network RustDesk closure: %v", err)`)
	if call < 0 || guard < call || fatal < guard {
		t.Fatal("an unproven pre-network closure must keep the agent running with RustDesk off")
	}
	seed := strings.Index(text, "rd = rdStateReport(&st)")
	first := strings.Index(text, "runCycleForSupervisorEpoch(cli, cfg, &st, initialConsole")
	if seed < 0 || first < seed {
		t.Fatal("the first heartbeat after an unproven startup closure must carry its reason")
	}
}

func TestRunOnceClosesMismatchBeforeHeartbeat(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	var stopped atomic.Bool
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		if len(args) > 1 && args[0] == "bootout" && strings.Contains(args[1], "gui/501/") {
			stopped.Store(true)
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	heartbeatSawStop := make(chan bool, 1)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		heartbeatSawStop <- stopped.Load()
		w.WriteHeader(http.StatusServiceUnavailable)
		_, _ = w.Write([]byte(`{"ok":false}`))
	}))
	defer server.Close()
	cli := newClient(server.URL)
	cli.token = "token"
	st := state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}
	if err := runOnceWith(cli, config{}, &st, run,
		func() consoleSession { return consoleSession{User: "bob", UID: 502} }); err == nil {
		t.Fatal("non-OK one-shot heartbeat unexpectedly succeeded")
	}
	if !<-heartbeatSawStop {
		t.Fatal("one-shot heartbeat ran before persisted-session closure")
	}
}

func TestRunOnceCorrupt401AndNormalPathsAlwaysDisableRawActiveEvidence(t *testing.T) {
	for _, status := range []int{http.StatusUnauthorized, http.StatusOK} {
		t.Run(fmt.Sprintf("status_%d", status), func(t *testing.T) {
			t.Setenv("MP_AGENT_DIR", t.TempDir())
			st := state{Token: "token", RustDeskManagedUIDs: []int{501}, RustDeskUIDLedger: rustDeskUIDLedgerV2}
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
				// Model corruption discovered after the pre-network pass but before response handling.
				st.RustDeskActiveUIDs = []int{502}
				w.Header().Set("Content-Type", "application/json")
				w.WriteHeader(status)
				_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
			}))
			defer server.Close()
			var calls []string
			run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
				calls = append(calls, strings.Join(append([]string{name}, args...), " "))
				if len(args) > 0 && args[0] == "print" {
					return "not loaded", errors.New("not loaded")
				}
				return "", nil
			}
			cli := newClient(server.URL)
			cli.token = st.Token
			err := runOnceWith(cli, config{EnrollmentKey: strings.Repeat("a", 64)}, &st, run,
				func() consoleSession { return consoleSession{User: "alice", UID: 501} })
			if err == nil {
				t.Fatal("corrupt one-shot path unexpectedly continued")
			}
			if !strings.Contains(strings.Join(calls, "\n"), "launchctl bootout gui/502/"+rustDeskAgentLabel) {
				t.Fatalf("corrupt response path did not disable bounded raw active UID: err=%v calls=%v", err, calls)
			}
			if _, loadErr := loadState(); loadErr != nil {
				t.Fatalf("corrupt cleanup result was not persisted: %v", loadErr)
			}
		})
	}
}

func TestRunOnceMonotonicWatcherRejectsHeldProvisionABA(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	requestBodies := make(chan map[string]any, 4)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		if request.URL.Path != "/api/heartbeat.php" {
			http.NotFound(w, request)
			return
		}
		var body map[string]any
		if err := json.NewDecoder(request.Body).Decode(&body); err != nil {
			t.Errorf("heartbeat JSON: %v", err)
		}
		requestBodies <- body
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
	}))
	defer server.Close()
	cli := newClient(server.URL)
	cli.token = "token"
	st := state{Token: "token", RelayHost: "relay.example", RelayKey: "key"}
	var provisionActive atomic.Bool
	var observations atomic.Int32
	abaObserved := make(chan struct{})
	var abaOnce sync.Once
	observe := func() consoleSession {
		if !provisionActive.Load() {
			return consoleSession{User: "alice", UID: 501}
		}
		switch observations.Add(1) {
		case 1:
			return consoleSession{User: "bob", UID: 502}
		default:
			abaOnce.Do(func() { close(abaObserved) })
			return consoleSession{User: "alice", UID: 501}
		}
	}
	var stops atomic.Int32
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		if len(args) > 0 && args[0] == "bootout" {
			stops.Add(1)
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	provision := func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
		provisionActive.Store(true)
		<-ctx.Done()
		select {
		case <-abaObserved:
		case <-time.After(time.Second):
			t.Error("temporary watcher did not observe the B-A return edge")
		}
		return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
	}
	err := runOnceWithOptions(cli, config{}, &st, run, observe, time.Millisecond, provision)
	if err == nil || !strings.Contains(err.Error(), "console changed during one-shot") {
		t.Fatalf("A-B-A one-shot did not fail for stable retry: %v", err)
	}
	if observations.Load() < 2 || stops.Load() == 0 || len(st.RustDeskActiveUIDs) != 0 {
		t.Fatalf("A-B-A watcher did not cancel and retire endpoint: observations=%d stops=%d state=%+v",
			observations.Load(), stops.Load(), st)
	}
	first := <-requestBodies
	blocked := <-requestBodies
	firstStatus, _ := first["rustdesk_status"].(map[string]any)
	firstRemote, _ := firstStatus["remote"].(map[string]any)
	blockedStatus, _ := blocked["rustdesk_status"].(map[string]any)
	blockedRemote, _ := blockedStatus["remote"].(map[string]any)
	blockedIdentity, _ := blockedRemote["identity"].(map[string]any)
	blockedRuntime, _ := blockedRemote["runtime"].(map[string]any)
	if firstRemote["schema"] != remoteSchema || blockedRemote["schema"] != remoteSchema ||
		blocked["rustdesk_id"] != "" || blockedIdentity["device_id"] != "unknown" ||
		blockedRuntime["session_server"] != "unknown" {
		t.Fatalf("A-B-A failure did not republish canonical blocked readiness: first=%+v blocked=%+v",
			first, blocked)
	}
}

func TestUninstallLedgerParserIsBoundedAndMigratesLegacyScalar(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	if err := saveState(state{RustDeskManagedUID: 502, RustDeskManagedUIDs: []int{503, 501, 503}}); err != nil {
		t.Fatal(err)
	}
	ids, err := loadRustDeskCleanupUIDs(context.Background())
	if err != nil || fmt.Sprint(ids) != "[501 502 503]" {
		t.Fatalf("bounded cleanup ledger parse wrong: ids=%v err=%v", ids, err)
	}
	if err := os.WriteFile(statePath(), []byte(`{"rustdesk_managed_uids":[501,`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := loadRustDeskCleanupUIDs(context.Background()); err == nil {
		t.Fatal("malformed uninstall ownership state was accepted")
	}
	tooMany := make([]int, maxRustDeskManagedUIDs+1)
	for index := range tooMany {
		tooMany[index] = 500 + index
	}
	if err := saveState(state{RustDeskManagedUIDs: tooMany}); err != nil {
		t.Fatal(err)
	}
	if _, err := loadRustDeskCleanupUIDs(context.Background()); err == nil {
		t.Fatal("oversized uninstall ownership ledger was accepted")
	}
}

func TestRunCycleReenrollQueuesFreshProvisionGeneration(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	var heartbeats atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch request.URL.Path {
		case "/api/heartbeat.php":
			if heartbeats.Add(1) == 1 {
				w.WriteHeader(http.StatusUnauthorized)
				_, _ = w.Write([]byte(`{"ok":false}`))
			} else {
				_, _ = w.Write([]byte(`{"ok":true}`))
			}
		case "/api/enroll.php":
			_, _ = w.Write([]byte(`{"ok":true,"token":"fresh-token","rustdesk":{"relay_host":"fresh-relay.example","relay_key":"fresh-key"}}`))
		default:
			http.NotFound(w, request)
		}
	}))
	defer server.Close()

	cli := newClient(server.URL)
	cli.token = "expired-token"
	st := state{
		AgentUID:  "4f0848df-3fbd-4fe6-a696-c2d8be9b54eb",
		Token:     "expired-token",
		RelayHost: "old-relay.example",
		RelayKey:  "old-key",
	}
	tracker := &remoteInputTracker{}
	probe := &remoteProbeCache{}
	started := make(chan rdProvisionInput, 3)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(workCtx context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			if !in.Disable && in.Binding.Token == "expired-token" {
				<-workCtx.Done()
			}
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	coordinator.cleanup = testAbsentLaunchdRunner
	rd := rdReport{Status: map[string]any{}}
	oldBinding, _, _ := tracker.updateForConsole(st, 501)
	coordinator.request(oldBinding, st)
	if old := <-started; old.Disable || old.Binding != oldBinding {
		t.Fatalf("old normal worker did not start: %+v", old)
	}

	runCycle(cli, config{PortalURL: server.URL, EnrollmentKey: strings.Repeat("a", 64)}, &st,
		consoleSession{User: "alice", UID: 501}, false, &rd, true, tracker, probe, coordinator)

	select {
	case revoked := <-started:
		if !revoked.Disable || revoked.Binding.Token != "" || revoked.State.Token != "" {
			t.Fatalf("401 did not queue the revoked generation for retirement: %+v", revoked)
		}
	case <-time.After(time.Second):
		t.Fatal("401 did not queue endpoint retirement")
	}
	select {
	case in := <-started:
		if in.Disable {
			t.Fatalf("fresh generation was queued as disable work: %+v", in)
		}
		if heartbeats.Load() != 2 || st.Token != "fresh-token" || cli.token != "fresh-token" ||
			st.RelayHost != "fresh-relay.example" || st.RelayKey != "fresh-key" {
			t.Fatalf("re-enrollment state was not applied before provisioning: state=%+v clientToken=%q", st, cli.token)
		}
		if in.Binding != tracker.update(st) || in.State.Token != st.Token ||
			in.State.RelayHost != st.RelayHost || in.State.RelayKey != st.RelayKey {
			t.Fatalf("provisioning queued stale generation: input=%+v current=%+v", in, tracker.update(st))
		}
		if probe.inputSnapshot() != in.Binding {
			t.Fatalf("readiness cache and provisioning generation diverged: cache=%+v input=%+v",
				probe.inputSnapshot(), in.Binding)
		}
	case <-time.After(time.Second):
		t.Fatal("startup re-enrollment did not queue RustDesk provisioning")
	}
}

func TestProcessRestartAndOnceSendExplicitBlockedReadinessFirst(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	// runOnce may publish a second fail-closed status while its console-transition guard is
	// unwinding. Buffer those requests so the test server never deadlocks the client before
	// the assertion can inspect the first heartbeat (Linux CI exposed this scheduling path).
	requestBody := make(chan map[string]any, 4)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		var body map[string]any
		if err := json.NewDecoder(request.Body).Decode(&body); err != nil {
			t.Errorf("heartbeat JSON: %v", err)
		}
		requestBody <- body
		w.WriteHeader(http.StatusServiceUnavailable)
		_, _ = w.Write([]byte(`{"ok":false}`))
	}))
	defer server.Close()
	cli := newClient(server.URL)
	cli.token = "token"
	st := state{Token: "token", RelayHost: "relay.example", RelayKey: "key"}
	if err := runOnce(cli, config{}, &st); err == nil {
		t.Fatal("non-OK first heartbeat unexpectedly continued one-shot provisioning")
	}
	var body map[string]any
	select {
	case body = <-requestBody:
	case <-time.After(time.Second):
		t.Fatal("one-shot startup did not publish blocked readiness")
	}
	status, ok := body["rustdesk_status"].(map[string]any)
	if !ok {
		t.Fatalf("one-shot startup omitted explicit readiness: %+v", body)
	}
	remote, ok := status["remote"].(map[string]any)
	artifact, _ := remote["artifact"].(map[string]any)
	identity, _ := remote["identity"].(map[string]any)
	if !ok || body["rustdesk_id"] != "" || artifact["installed"] != "unknown" || identity["device_id"] != "unknown" {
		t.Fatalf("one-shot startup did not close prior readiness: %+v", body)
	}
	mainSource, err := os.ReadFile("main.go")
	if err != nil {
		t.Fatal(err)
	}
	text := string(mainSource)
	publishAt := strings.Index(text, "probe.publishForInput(initialInput, transitioningRemoteEndpoint")
	cycleAt := strings.Index(text, "runCycleForSupervisorEpoch(cli, cfg, &st, initialConsole")
	if publishAt < 0 || cycleAt < publishAt {
		t.Fatal("resident startup can heartbeat before publishing its blocked restart generation")
	}
}

func TestConsoleLoginAndUserSwitchQueueFreshReconciliation(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	requests := make(chan map[string]any, 8)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		var body map[string]any
		if err := json.NewDecoder(request.Body).Decode(&body); err != nil {
			t.Errorf("heartbeat JSON: %v", err)
		}
		requests <- body
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
	}))
	defer server.Close()
	cli := newClient(server.URL)
	cli.token = "token"
	st := state{Token: "token", RelayHost: "relay.example", RelayKey: "key"}
	tracker := &remoteInputTracker{}
	loginWindow, _, _ := tracker.updateForConsole(st, 0)
	probe := &remoteProbeCache{}
	probe.updateInput(loginWindow)
	started := make(chan rdProvisionInput, 3)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	var cleanupCalls []string
	coordinator.cleanup = func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		cleanupCalls = append(cleanupCalls, strings.Join(append([]string{name}, args...), " "))
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	rd := rdReport{Status: map[string]any{}}

	runCycle(cli, config{}, &st, consoleSession{User: "alice", UID: 501}, false, &rd, false, tracker, probe, coordinator)
	aliceBody := <-requests
	if aliceBody["rustdesk_id"] != "" {
		t.Fatalf("login transition leaked a stale ID: %+v", aliceBody)
	}
	alice := <-started
	if alice.Binding.Epoch <= loginWindow.Epoch || probe.inputSnapshot() != alice.Binding {
		t.Fatalf("loginwindow to user did not advance one shared generation: login=%+v alice=%+v cache=%+v",
			loginWindow, alice.Binding, probe.inputSnapshot())
	}
	readyFacts := completeRemoteFacts()
	readyFacts.ConsoleUser, readyFacts.ConsoleUID, readyFacts.DeviceID = "alice", 501, "111111111"
	readyFacts.ExpectedRelayHost, readyFacts.ExpectedRelayKey = st.RelayHost, st.RelayKey
	readyAlice := foldRemoteFacts(readyFacts, time.Now())
	probe.publishForInput(alice.Binding, readyAlice)

	runCycle(cli, config{}, &st, consoleSession{User: "bob", UID: 502}, false, &rd, false, tracker, probe, coordinator)
	bobBody := <-requests
	status, ok := bobBody["rustdesk_status"].(map[string]any)
	if !ok {
		t.Fatalf("user switch omitted explicit readiness: %+v", bobBody)
	}
	remote, ok := status["remote"].(map[string]any)
	if !ok || remote["generation"] == readyAlice.Generation {
		t.Fatalf("user switch reused prior readiness generation: %+v", remote)
	}
	identity, _ := remote["identity"].(map[string]any)
	artifact, _ := remote["artifact"].(map[string]any)
	if bobBody["rustdesk_id"] != "" || identity["device_id"] != "unknown" || artifact["installed"] != "unknown" {
		t.Fatalf("user switch did not send canonical blocked facts: body=%+v", bobBody)
	}
	select {
	case bob := <-started:
		if bob.Binding.Epoch <= alice.Binding.Epoch || probe.inputSnapshot() != bob.Binding {
			t.Fatalf("user switch did not advance one shared generation: alice=%+v bob=%+v cache=%+v",
				alice.Binding, bob.Binding, probe.inputSnapshot())
		}
	case <-time.After(time.Second):
		t.Fatal("user switch did not queue current-user reconciliation")
	}
	joinedCleanup := strings.Join(cleanupCalls, "\n")
	if !strings.Contains(joinedCleanup, "launchctl bootout gui/501/"+rustDeskAgentLabel) ||
		fmt.Sprint(st.RustDeskManagedUIDs) != "[501 502]" || fmt.Sprint(st.RustDeskActiveUIDs) != "[502]" {
		t.Fatalf("user switch did not retire old active UID while retaining cleanup ownership: state=%+v\n%s",
			st, joinedCleanup)
	}
}

func TestConsoleSupervisorSignalsAndStopsBeforeHeartbeatCadence(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	if err := saveState(state{RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}); err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	var calls atomic.Int32
	cleanup := make(chan struct{})
	var once sync.Once
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		if len(args) > 1 && args[0] == "bootout" && strings.Contains(args[1], "gui/501/") {
			once.Do(func() { close(cleanup) })
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	coordinator := newRDProvisionCoordinator(ctx, time.Second, nil)
	supervisor := newConsoleSupervisor(ctx, consoleSession{User: "alice", UID: 501}, 2*time.Millisecond,
		func() consoleSession {
			calls.Add(1)
			return consoleSession{User: "bob", UID: 502}
		}, coordinator, run, state{})
	go supervisor.run()
	select {
	case <-supervisor.notify:
		got := supervisor.latestEvent()
		if got.Session.UID != 502 || got.Epoch != 1 || calls.Load() == 0 {
			t.Fatalf("watcher event=%+v calls=%d", got, calls.Load())
		}
	case <-time.After(100 * time.Millisecond):
		t.Fatal("console supervisor waited for the 60-second heartbeat path")
	}
	select {
	case <-cleanup:
	case <-time.After(100 * time.Millisecond):
		t.Fatal("console supervisor notified without beginning local cleanup")
	}
	tracker := &remoteInputTracker{}
	first, _, _ := tracker.updateForSupervisedSession(state{Token: "token"}, consoleSession{User: "alice", UID: 501}, 0)
	second, changed, sessionChanged := tracker.updateForSupervisedSession(
		state{Token: "token"}, consoleSession{User: "alice", UID: 501}, 2)
	if !changed || !sessionChanged || second.Epoch <= first.Epoch || second.ConsoleUID != first.ConsoleUID {
		t.Fatalf("coalesced A-B-A supervisor epochs reused serving generation: first=%+v second=%+v", first, second)
	}
}

func TestConsoleSupervisorPreservesABAEpochWhenNotificationCoalesces(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	if err := saveState(state{RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501},
		RustDeskUIDLedger: rustDeskUIDLedgerV2}); err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	var observation atomic.Int32
	observe := func() consoleSession {
		switch observation.Add(1) {
		case 1:
			return consoleSession{User: "bob", UID: 502}
		default:
			return consoleSession{User: "alice", UID: 501}
		}
	}
	cleanupStarted := make(chan struct{})
	var cleanupOnce sync.Once
	run := func(_ context.Context, _ time.Duration, _ string, args ...string) (string, error) {
		if len(args) > 0 && args[0] == "bootout" {
			cleanupOnce.Do(func() { close(cleanupStarted) })
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	coordinator := newRDProvisionCoordinator(ctx, time.Second, nil)
	supervisor := newConsoleSupervisor(ctx, consoleSession{User: "alice", UID: 501}, time.Millisecond,
		observe, coordinator, run, state{})
	go supervisor.run()
	deadline := time.Now().Add(250 * time.Millisecond)
	for time.Now().Before(deadline) {
		event := supervisor.latestEvent()
		if event.Epoch >= 2 {
			if event.Epoch != 2 || event.Session.UID != 501 || event.Transition == nil {
				t.Fatalf("coalesced A-B-A state wrong: event=%+v", event)
			}
			select {
			case <-cleanupStarted:
			case <-time.After(time.Second):
				t.Fatal("coalesced A-B-A transition did not begin local cleanup")
			}
			return
		}
		time.Sleep(time.Millisecond)
	}
	t.Fatal("supervisor collapsed A-B-A back to the original unversioned session")
}

func TestConsoleTransitionCleanupDoesNotWaitForPortalResponse(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	heartbeatArrived := make(chan struct{})
	releaseHeartbeat := make(chan struct{})
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		close(heartbeatArrived)
		<-releaseHeartbeat
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"pending_jobs":0}`))
	}))
	defer server.Close()
	cleanupStarted := make(chan struct{})
	var once sync.Once
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		if len(args) > 1 && args[0] == "bootout" && strings.Contains(args[1], "gui/501/"+rustDeskAgentLabel) {
			once.Do(func() { close(cleanupStarted) })
		}
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	coordinator.cleanup = run
	st := state{Token: "token", RelayHost: "relay.example", RelayKey: "key",
		RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501}, RustDeskUIDLedger: rustDeskUIDLedgerV2}
	tracker := &remoteInputTracker{}
	input, _, _ := tracker.updateForSession(st, consoleSession{User: "alice", UID: 501})
	probe := &remoteProbeCache{}
	probe.updateInput(input)
	cli := newClient(server.URL)
	cli.token = st.Token
	done := make(chan struct{})
	go func() {
		runCycle(cli, config{}, &st, consoleSession{User: "bob", UID: 502}, false,
			&rdReport{Status: map[string]any{}}, false, tracker, probe, coordinator)
		close(done)
	}()
	select {
	case <-heartbeatArrived:
	case <-time.After(time.Second):
		t.Fatal("transition heartbeat did not reach portal")
	}
	select {
	case <-cleanupStarted:
		// Local closure is already in progress while the portal response is held.
	case <-time.After(time.Second):
		t.Fatal("console cleanup waited for portal response")
	}
	close(releaseHeartbeat)
	select {
	case <-done:
	case <-time.After(time.Second):
		t.Fatal("transition cycle did not finish after portal response")
	}
}

func TestRelayRotationImmediatelyPublishesBlockedStatusIncludingABA(t *testing.T) {
	for _, tc := range []struct {
		name       string
		responses  []string
		finalRelay string
	}{
		{
			name: "A_to_B",
			responses: []string{
				`{"ok":true,"rustdesk":{"relay_host":"relay-b.example","relay_key":"key-b"}}`,
				`{"ok":true}`,
			},
			finalRelay: "relay-b.example",
		},
		{
			name: "A_to_B_to_A",
			responses: []string{
				`{"ok":true,"rustdesk":{"relay_host":"relay-b.example","relay_key":"key-b"}}`,
				`{"ok":true,"rustdesk":{"relay_host":"relay-a.example","relay_key":"key-a"}}`,
				`{"ok":true}`,
			},
			finalRelay: "relay-a.example",
		},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Setenv("MP_AGENT_DIR", t.TempDir())
			requests := make(chan map[string]any, len(tc.responses))
			var call atomic.Int32
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
				var body map[string]any
				if err := json.NewDecoder(request.Body).Decode(&body); err != nil {
					t.Errorf("heartbeat JSON: %v", err)
				}
				requests <- body
				index := int(call.Add(1)) - 1
				w.Header().Set("Content-Type", "application/json")
				_, _ = w.Write([]byte(tc.responses[index]))
			}))
			defer server.Close()

			cli := newClient(server.URL)
			cli.token = "token"
			st := state{Token: "token", RelayHost: "relay-a.example", RelayKey: "key-a"}
			tracker := &remoteInputTracker{}
			input, _, _ := tracker.updateForConsole(st, 501)
			probe := &remoteProbeCache{}
			probe.updateInput(input)
			readyFacts := completeRemoteFacts()
			readyFacts.ExpectedRelayHost, readyFacts.ExpectedRelayKey = st.RelayHost, st.RelayKey
			readyFacts.ActualRendezvous = st.RelayHost + ":21116"
			readyFacts.ActualCustomRendezvous, readyFacts.ActualRelay = st.RelayHost, st.RelayHost
			readyFacts.ActualRelayKey = st.RelayKey
			ready := foldRemoteFacts(readyFacts, time.Now())
			probe.publishForInput(input, ready)
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			coordinator := newRDProvisionCoordinator(ctx, time.Second,
				func(_ context.Context, in rdProvisionInput) rdProvisionResult {
					return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
				})
			rd := rdReport{Status: map[string]any{}}
			runCycle(cli, config{}, &st, consoleSession{User: "alice", UID: 501}, false, &rd, false,
				tracker, probe, coordinator)

			if got := int(call.Load()); got != len(tc.responses) || st.RelayHost != tc.finalRelay {
				t.Fatalf("rotation sequence incomplete: calls=%d state=%+v", got, st)
			}
			for index := 0; index < len(tc.responses); index++ {
				body := <-requests
				if index == 0 {
					continue
				}
				status := body["rustdesk_status"].(map[string]any)
				remote := status["remote"].(map[string]any)
				artifact := remote["artifact"].(map[string]any)
				identity := remote["identity"].(map[string]any)
				if body["rustdesk_id"] != "" || artifact["installed"] != "unknown" || identity["device_id"] != "unknown" {
					t.Fatalf("rotation heartbeat %d was not explicitly blocked: %+v", index, body)
				}
			}
			blocked := probe.snapshot()
			if blocked == nil || blocked.Artifact.Installed != "unknown" || blocked.Generation == ready.Generation {
				t.Fatalf("cache retained prior ready generation after rotation: ready=%s blocked=%+v", ready.Generation, blocked)
			}
		})
	}
}

func TestRevoked401ReenrollFailureVerifiedBootsOutOldEndpoint(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch request.URL.Path {
		case "/api/heartbeat.php":
			w.WriteHeader(http.StatusUnauthorized)
			_, _ = w.Write([]byte(`{"ok":false}`))
		case "/api/enroll.php":
			w.WriteHeader(http.StatusServiceUnavailable)
			_, _ = w.Write([]byte(`{"ok":false,"error":"unavailable"}`))
		default:
			http.NotFound(w, request)
		}
	}))

	var mu sync.Mutex
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		mu.Lock()
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		mu.Unlock()
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	done := make(chan rdProvisionResult, 4)
	started := make(chan rdProvisionInput, 4)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			stCopy := in.State
			detail := "unexpected_normal"
			if in.Disable {
				detail = "portal_token_revoked"
			}
			report := rdDisableOwnedEndpoint(ctx, &stCopy, run, detail)
			result := rdProvisionResult{State: stCopy, Report: report}
			done <- result
			return result
		})
	cli := newClient(server.URL)
	cli.token = "revoked-token"
	st := state{AgentUID: "4f0848df-3fbd-4fe6-a696-c2d8be9b54eb", Token: "revoked-token",
		RelayHost: "relay.example", RelayKey: "key", RustDeskManagedUIDs: []int{501}}
	tracker, probe := &remoteInputTracker{}, &remoteProbeCache{}
	runCycle(cli, config{PortalURL: server.URL, EnrollmentKey: strings.Repeat("a", 64)}, &st,
		consoleSession{User: "alice", UID: 501}, false, &rdReport{Status: map[string]any{}}, false,
		tracker, probe, coordinator)

	select {
	case result := <-done:
		if result.Report.Status["provision_detail"] != "portal_token_revoked" || st.Token != "" || cli.token != "" {
			t.Fatalf("revocation failure did not close local authorization: state=%+v report=%+v", st, result.Report)
		}
	case <-time.After(time.Second):
		t.Fatal("re-enroll failure did not run endpoint retirement")
	}
	if first := <-started; !first.Disable || first.Binding.Token != "" {
		t.Fatalf("re-enroll failure did not start tokenless disable work: %+v", first)
	}
	mu.Lock()
	joined := strings.Join(calls, "\n")
	mu.Unlock()
	for _, exact := range []string{
		"launchctl bootout gui/501/" + rustDeskAgentLabel,
		"launchctl bootout user/501/" + rustDeskAgentLabel,
		"launchctl bootout " + rustDeskMachineService,
	} {
		if !strings.Contains(joined, exact) {
			t.Fatalf("revocation cleanup omitted %q:\n%s", exact, joined)
		}
	}
	// Let the serialized disable worker fully retire, then make the next heartbeat a true network
	// error. A normal startup/reconcile request must remain impossible even though the old relay is
	// still persisted and doProvision is true.
	deadline := time.Now().Add(time.Second)
	for {
		coordinator.mu.Lock()
		running := coordinator.running
		coordinator.mu.Unlock()
		if !running {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("revocation disable worker did not retire")
		}
		time.Sleep(time.Millisecond)
	}
	server.Close()
	runCycle(cli, config{PortalURL: server.URL, EnrollmentKey: strings.Repeat("a", 64)}, &st,
		consoleSession{User: "alice", UID: 501}, false, &rdReport{Status: map[string]any{}}, true,
		tracker, probe, coordinator)
	select {
	case next := <-started:
		if !next.Disable || next.Binding.Token != "" || next.State.Token != "" {
			t.Fatalf("later network error reopened tokenless normal provisioning: %+v", next)
		}
	case <-time.After(time.Second):
		t.Fatal("tokenless reconciliation did not remain on the disable-only path")
	}
}

func TestTokenlessNormalProvisioningDeniedAtSchedulerCoordinatorAndWorker(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan rdProvisionInput, 2)
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	st := state{RelayHost: "old-relay.example", RelayKey: "old-key",
		RustDeskManagedUIDs: []int{501}, RustDeskActiveUIDs: []int{501}, RustDeskUIDLedger: rustDeskUIDLedgerV2}
	binding := remoteProbeInput{RelayHost: st.RelayHost, RelayKey: st.RelayKey, ConsoleUID: 501, Epoch: 1}
	if coordinator.request(binding, st) {
		t.Fatal("coordinator accepted tokenless normal work")
	}
	select {
	case in := <-started:
		t.Fatalf("coordinator executed rejected tokenless normal work: %+v", in)
	case <-time.After(25 * time.Millisecond):
	}
	if requestProvisionWithRecordedUID(&st, binding, coordinator) {
		t.Fatal("scheduler reported tokenless normal work accepted")
	}
	select {
	case in := <-started:
		if !in.Disable {
			t.Fatalf("scheduler crossed tokenless disable boundary: %+v", in)
		}
	case <-time.After(time.Second):
		t.Fatal("scheduler did not reduce tokenless endpoint execution")
	}
	workerResult := runRDProvision(context.Background(), rdProvisionInput{Binding: binding, State: st})
	if workerResult.State.RustDeskProvisionStatus != "error" ||
		workerResult.State.RustDeskProvisionDetail == "local_prerequisites_applied" {
		t.Fatalf("worker defense accepted tokenless authorization: %+v", workerResult.State)
	}
}

func TestAuthorizationDisableDropsPreexistingPendingNormal(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan string, 3)
	releaseActive := make(chan struct{})
	releaseDisable := make(chan struct{})
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(_ context.Context, in rdProvisionInput) rdProvisionResult {
			switch {
			case in.Disable:
				started <- "disable"
				<-releaseDisable
			case in.Binding.Epoch == 1:
				started <- "active-old"
				<-releaseActive
			default:
				started <- "pending-old"
			}
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	oldActive := remoteProbeInput{Token: "old", ConsoleUID: 501, Epoch: 1}
	oldPending := remoteProbeInput{Token: "old", ConsoleUID: 501, Epoch: 2}
	revoked := remoteProbeInput{ConsoleUID: 501, Epoch: 3}
	coordinator.request(oldActive, state{Token: "old"})
	if got := <-started; got != "active-old" {
		t.Fatalf("first work=%q", got)
	}
	coordinator.request(oldPending, state{Token: "old"})
	coordinator.requestDisable(revoked, state{})
	close(releaseActive)
	select {
	case got := <-started:
		if got != "disable" {
			t.Fatalf("pre-revocation pending normal crossed disable: %q", got)
		}
	case <-time.After(time.Second):
		t.Fatal("authorization disable did not start")
	}
	close(releaseDisable)
	select {
	case got := <-started:
		t.Fatalf("old pending normal survived authorization disable: %q", got)
	case <-time.After(50 * time.Millisecond):
	}
}

func TestRevoked401FreshProvisionFailureVerifiedBootsOutOldEndpoint(t *testing.T) {
	t.Setenv("MP_AGENT_DIR", t.TempDir())
	var heartbeatCount atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch request.URL.Path {
		case "/api/heartbeat.php":
			if heartbeatCount.Add(1) == 1 {
				w.WriteHeader(http.StatusUnauthorized)
				_, _ = w.Write([]byte(`{"ok":false}`))
				return
			}
			_, _ = w.Write([]byte(`{"ok":true}`))
		case "/api/enroll.php":
			_, _ = w.Write([]byte(`{"ok":true,"token":"fresh-token","rustdesk":{"relay_host":"","relay_key":""}}`))
		default:
			http.NotFound(w, request)
		}
	}))
	defer server.Close()

	var mu sync.Mutex
	var calls []string
	run := func(_ context.Context, _ time.Duration, name string, args ...string) (string, error) {
		mu.Lock()
		calls = append(calls, strings.Join(append([]string{name}, args...), " "))
		mu.Unlock()
		if len(args) > 0 && args[0] == "print" {
			return "not loaded", errors.New("not loaded")
		}
		return "", nil
	}
	freshDone := make(chan rdProvisionResult, 1)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
			if in.Disable {
				stCopy := in.State
				report := rdDisableOwnedEndpoint(ctx, &stCopy, run, "portal_token_revoked")
				return rdProvisionResult{State: stCopy, Report: report}
			}
			stCopy := in.State
			p := &rdProvisioner{relayHost: stCopy.RelayHost, relayKey: stCopy.RelayKey,
				expectedConsoleUID: in.Binding.ConsoleUID, st: &stCopy, run: run}
			result := rdProvisionResult{State: stCopy, Report: p.ensure(ctx)}
			result.State = stCopy
			freshDone <- result
			return result
		})
	cli := newClient(server.URL)
	cli.token = "revoked-token"
	st := state{AgentUID: "4f0848df-3fbd-4fe6-a696-c2d8be9b54eb", Token: "revoked-token",
		RelayHost: "old-relay.example", RelayKey: "old-key", RustDeskManagedUIDs: []int{501}}
	tracker, probe := &remoteInputTracker{}, &remoteProbeCache{}
	runCycle(cli, config{PortalURL: server.URL, EnrollmentKey: strings.Repeat("a", 64)}, &st,
		consoleSession{User: "alice", UID: 501}, false, &rdReport{Status: map[string]any{}}, false,
		tracker, probe, coordinator)

	select {
	case result := <-freshDone:
		if result.Report.Status["provision_detail"] != "relay_configuration_invalid" || st.Token != "fresh-token" {
			t.Fatalf("fresh failed policy was not denied after re-enrollment: state=%+v report=%+v", st, result.Report)
		}
	case <-time.After(time.Second):
		t.Fatal("fresh failed provisioning generation did not run")
	}
	mu.Lock()
	joined := strings.Join(calls, "\n")
	mu.Unlock()
	for _, exact := range []string{
		"launchctl bootout gui/501/" + rustDeskAgentLabel,
		"launchctl bootout user/501/" + rustDeskAgentLabel,
		"launchctl bootout " + rustDeskMachineService,
	} {
		if !strings.Contains(joined, exact) {
			t.Fatalf("fresh provision failure omitted verified disable %q:\n%s", exact, joined)
		}
	}
}

func testTrustedArtifactEvidence() rdArtifactEvidence {
	return rdArtifactEvidence{
		PresentKnown: true, Present: true, Version: rustDeskVersionPinned,
		BundleID: rustDeskBundleIDPinned, TeamID: rustDeskTeamIDPinned,
		Architecture: rdExpectedArchitecture(runtime.GOARCH), CDHash: strings.Repeat("a", 40),
		SignatureKnown: true, SignatureValid: true, GatekeeperKnown: true, GatekeeperValid: true,
	}
}
