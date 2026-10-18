package main

// Remote-In readiness is deliberately provider-neutral at the portal boundary. The worker below
// observes only local RustDesk prerequisites with public macOS interfaces. Most probes are read-only;
// RustDesk's trusted `--get-id` may initialize its own per-user ID/salt on first use, so it is executed
// only for the heartbeat-bound console UID and never under root.
// It does not inspect or claim Screen Recording, Accessibility, or Input Monitoring grants: public
// TCC preflight APIs describe the calling process, not another app.

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	remoteSchema        = "milepost.remote_endpoint.v1"
	remoteProvider      = "rustdesk"
	remoteProbeInterval = 60 * time.Second // never slower than the heartbeat cadence
	remoteProbeTimeout  = 45 * time.Second
	// Identity captured from both official 1.4.8 DMGs after their bytes matched the SHA-256 pins in
	// rustdesk.go: Info.plist uses this exact lowercase bundle ID, and the signed executable names the
	// same 10-character Developer ID team. Keep casing exact; launchd labels below are separately named.
	rustDeskBundleIDPinned    = "com.carriez.rustdesk"
	rustDeskTeamIDPinned      = "HZF9JMC8YN"
	rustDeskMachineService    = "system/com.carriez.RustDesk_service"
	rustDeskSessionServerBase = "com.carriez.RustDesk_server"
)

// remoteEndpointReport is the only probe value serialized into rustdesk_status.remote. With the
// exception of the schema, provider, timestamp and opaque generation, every value is a bounded enum.
// In particular it contains no ID, relay/key, fingerprint, user, path, PID, credential, or command output.
type remoteEndpointReport struct {
	Schema        string                    `json:"schema"`
	Provider      string                    `json:"provider"`
	ObservedAt    string                    `json:"observed_at"`
	Generation    string                    `json:"generation"`
	Artifact      remoteArtifactReport      `json:"artifact"`
	Runtime       remoteRuntimeReport       `json:"runtime"`
	Configuration remoteConfigurationReport `json:"configuration"`
	Identity      remoteIdentityReport      `json:"identity"`
	Network       remoteNetworkReport       `json:"network"`
	// observedDeviceID is carried only inside the process so the legacy top-level rustdesk_id and
	// readiness generation come from the same observation. It is never part of remote JSON.
	observedDeviceID string `json:"-"`
}

type remoteArtifactReport struct {
	Installed    string `json:"installed"`
	Architecture string `json:"architecture"`
	Version      string `json:"version"`
	BundleID     string `json:"bundle_id"`
	TeamID       string `json:"team_id"`
	Signature    string `json:"signature"`
	Gatekeeper   string `json:"gatekeeper"`
}

type remoteRuntimeReport struct {
	MachineService string `json:"machine_service"`
	SessionKind    string `json:"session_kind"`
	SessionServer  string `json:"session_server"`
}

type remoteConfigurationReport struct {
	ServingContext string `json:"serving_context"`
	Relay          string `json:"relay"`
	StopService    string `json:"stop_service"`
	Credential     string `json:"credential"`
	// 0.6.0: the serving user's RustDesk approval and verification options. Attended Remote In needs
	// click approval; unattended Remote In needs the permanent password to be enabled.
	Approval          string `json:"approval"`
	PermanentPassword string `json:"permanent_password"`
}

type remoteIdentityReport struct {
	DeviceID        string `json:"device_id"`
	DeviceIDBinding string `json:"device_id_binding,omitempty"`
}

type remoteNetworkReport struct {
	Rendezvous string `json:"rendezvous"`
	Relay      string `json:"relay"`
}

// remoteProbeFacts is private probe material. Sensitive values are used only as HMAC inputs and are
// discarded after folding; do not add JSON tags or place this type in heartbeat status.
type remoteProbeFacts struct {
	Token string

	InstalledKnown  bool
	Installed       bool
	Architecture    string
	Version         string
	BundleID        string
	TeamID          string
	ArtifactDigest  string
	SignatureKnown  bool
	SignatureValid  bool
	GatekeeperKnown bool
	GatekeeperOK    bool

	MachineServiceKnown bool
	MachineServiceUp    bool
	ConsoleKnown        bool
	ConsoleUser         string
	ConsoleUID          int
	SessionServerKnown  bool
	SessionServerUp     bool

	RelayConfigKnown       bool
	RelayConfigExists      bool
	ActualRendezvous       string
	ActualCustomRendezvous string
	ActualRelay            string
	ActualRelayKey         string
	ActualNatType          string
	ActualAPIServer        string
	ExpectedRelayHost      string
	ExpectedRelayKey       string
	StopService            string
	ApproveMode            string
	VerificationMethod     string
	CredentialKnown        bool
	EncryptedCredential    string
	CredentialSalt         string
	// The storage fingerprint and serving UID recorded right after this agent's own verified
	// password application. A match means RustDesk still holds the managed credential.
	ManagedCredentialFingerprint string
	ManagedCredentialUID         int

	DeviceIDKnown   bool
	DeviceID        string
	RendezvousKnown bool
	RendezvousUp    bool
	RelayKnown      bool
	RelayUp         bool
}

type remoteProbeInput struct {
	Token      string
	RelayHost  string
	RelayKey   string
	ConsoleUID int
	Epoch      uint64
	// One-way evidence of the managed credential this agent applied (never the password itself).
	CredentialFingerprint string
	CredentialUID         int
}

// remoteProbeCache keeps heartbeat work O(1). Probes publish complete immutable snapshots; reading a
// snapshot never waits for a command or network dial and never rewrites observed_at.
type remoteProbeCache struct {
	mu     sync.RWMutex
	input  remoteProbeInput
	report *remoteEndpointReport
}

func (c *remoteProbeCache) updateInput(in remoteProbeInput) {
	c.mu.Lock()
	if c.input != in {
		// A token or relay rotation invalidates the generation immediately. Omit remote readiness until
		// the worker publishes facts bound to the new inputs; never replay an old generation as current.
		c.report = nil
	}
	c.input = in
	c.mu.Unlock()
}

func (c *remoteProbeCache) inputSnapshot() remoteProbeInput {
	c.mu.RLock()
	defer c.mu.RUnlock()
	return c.input
}

func (c *remoteProbeCache) publish(rep remoteEndpointReport) {
	c.mu.Lock()
	c.report = &rep
	c.mu.Unlock()
}

func (c *remoteProbeCache) publishForInput(in remoteProbeInput, rep remoteEndpointReport) {
	c.mu.Lock()
	if c.input == in {
		c.report = &rep
	}
	c.mu.Unlock()
}

func (c *remoteProbeCache) snapshot() *remoteEndpointReport {
	c.mu.RLock()
	defer c.mu.RUnlock()
	if c.report == nil {
		return nil
	}
	copy := *c.report
	return &copy
}

type remoteProbeFunc func(context.Context, remoteProbeInput) remoteEndpointReport

func (c *remoteProbeCache) run(ctx context.Context, cadence time.Duration, probe remoteProbeFunc) {
	if cadence <= 0 || cadence > remoteProbeInterval {
		cadence = remoteProbeInterval
	}
	run := func() {
		in := c.inputSnapshot()
		probeCtx, cancel := context.WithTimeout(ctx, remoteProbeTimeout)
		rep := probe(probeCtx, in)
		cancel()
		if ctx.Err() == nil {
			c.publishForInput(in, rep)
		}
	}
	ticker := time.NewTicker(cadence)
	defer ticker.Stop()
	run()
	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			run()
		}
	}
}

func reportWithRemote(base rdReport, remote *remoteEndpointReport) rdReport {
	if remote == nil {
		return base
	}
	status := make(map[string]any, len(base.Status)+1)
	for key, value := range base.Status {
		status[key] = value
	}
	status["remote"] = *remote
	base.ID = remote.observedDeviceID
	base.Status = status
	return base
}

// foldRemoteFacts is pure. It converts unbounded/private probe material into enum-only public facts.
func foldRemoteFacts(f remoteProbeFacts, observedAt time.Time) remoteEndpointReport {
	rep := remoteEndpointReport{
		Schema:     remoteSchema,
		Provider:   remoteProvider,
		ObservedAt: observedAt.UTC().Format(time.RFC3339),
		Artifact: remoteArtifactReport{
			Installed: "unknown", Architecture: remoteArchitecture(f.Architecture), Version: "unknown",
			BundleID: "unknown", TeamID: "unknown", Signature: "unknown", Gatekeeper: "unknown",
		},
		Runtime: remoteRuntimeReport{MachineService: "unknown", SessionKind: "unknown", SessionServer: "unknown"},
		Configuration: remoteConfigurationReport{
			ServingContext: "unknown", Relay: "unknown", StopService: "unknown", Credential: "unknown",
			Approval: "unknown", PermanentPassword: "unknown",
		},
		Identity: remoteIdentityReport{DeviceID: "unknown"},
		Network:  remoteNetworkReport{Rendezvous: "unknown", Relay: "unknown"},
	}

	if f.InstalledKnown {
		if f.Installed {
			rep.Artifact.Installed = "present"
			rep.Artifact.Version = matchState(f.Version, rustDeskVersionPinned)
			rep.Artifact.BundleID = matchState(f.BundleID, rustDeskBundleIDPinned)
			rep.Artifact.TeamID = matchState(f.TeamID, rustDeskTeamIDPinned)
		} else {
			rep.Artifact.Installed = "missing"
			rep.Artifact.Version = "unknown"
			rep.Artifact.BundleID = "unknown"
			rep.Artifact.TeamID = "unknown"
		}
	}
	if f.SignatureKnown {
		rep.Artifact.Signature = boolState(f.SignatureValid, "valid", "invalid")
	}
	if f.GatekeeperKnown {
		rep.Artifact.Gatekeeper = boolState(f.GatekeeperOK, "accepted", "rejected")
	}
	if f.MachineServiceKnown {
		rep.Runtime.MachineService = boolState(f.MachineServiceUp, "running", "not_running")
	}
	if f.ConsoleKnown {
		if validConsoleIdentity(f.ConsoleUser, f.ConsoleUID) {
			rep.Runtime.SessionKind = "console_user"
			rep.Configuration.ServingContext = "console_user"
			if f.SessionServerKnown {
				rep.Runtime.SessionServer = boolState(f.SessionServerUp, "running", "not_running")
			}
			if f.DeviceIDKnown {
				switch {
				case f.DeviceID == "":
					rep.Identity.DeviceID = "missing"
				case validRustDeskID(f.DeviceID):
					rep.Identity.DeviceID = "present"
					rep.Identity.DeviceIDBinding = deviceIDBinding(f.DeviceID)
					rep.observedDeviceID = f.DeviceID
				default:
					rep.Identity.DeviceID = "invalid"
				}
			}
		} else {
			rep.Runtime.SessionKind = "no_console_user"
			rep.Runtime.SessionServer = "not_applicable"
			rep.Configuration.ServingContext = "none"
			rep.Identity.DeviceID = "not_applicable"
		}
	}
	if f.RelayConfigKnown {
		switch {
		case !f.RelayConfigExists:
			rep.Configuration.Relay = "missing"
		case relayConfigMatches(f):
			rep.Configuration.Relay = "match"
		default:
			rep.Configuration.Relay = "mismatch"
		}
		rep.Configuration.StopService = stopServiceState(f.StopService)
		rep.Configuration.Approval = approvalState(f.ApproveMode)
		rep.Configuration.PermanentPassword = permanentPasswordState(f.VerificationMethod)
	}
	if f.CredentialKnown {
		// A local encrypted value proves only configuration. Receipt verification is portal-owned;
		// the agent must never claim verified_generation. agent_managed says only that RustDesk
		// still holds the exact storage this agent recorded after its own verified application.
		switch {
		case f.EncryptedCredential == "" || f.CredentialSalt == "":
			rep.Configuration.Credential = "missing"
		case f.ManagedCredentialFingerprint != "" && f.ManagedCredentialUID > 0 &&
			f.ManagedCredentialUID == f.ConsoleUID &&
			rdCredentialStorageFingerprint(f.EncryptedCredential, f.CredentialSalt) == f.ManagedCredentialFingerprint:
			rep.Configuration.Credential = "agent_managed"
		default:
			rep.Configuration.Credential = "configured_unbound"
		}
	}
	if f.RendezvousKnown {
		rep.Network.Rendezvous = boolState(f.RendezvousUp, "reachable", "unreachable")
	}
	if f.RelayKnown {
		rep.Network.Relay = boolState(f.RelayUp, "reachable", "unreachable")
	}
	rep.Generation = remoteGeneration(f)
	return rep
}

func deviceIDBinding(id string) string {
	if !validRustDeskID(id) {
		return ""
	}
	sum := sha256.Sum256([]byte(id))
	return hex.EncodeToString(sum[:])
}

func boolState(ok bool, yes, no string) string {
	if ok {
		return yes
	}
	return no
}

func matchState(got, want string) string {
	if got == "" {
		return "unknown"
	}
	if got == want {
		return "match"
	}
	return "mismatch"
}

func remoteArchitecture(arch string) string {
	switch arch {
	case "arm64", "x86_64":
		return arch
	case "amd64":
		return "x86_64"
	default:
		return "unknown"
	}
}

func validConsoleIdentity(user string, uid int) bool {
	user = strings.TrimSpace(user)
	return user != "" && user != "root" && user != "loginwindow" && uid > 0
}

func validRustDeskID(id string) bool {
	if len(id) < 6 || len(id) > 32 {
		return false
	}
	for _, c := range id {
		if c < '0' || c > '9' {
			return false
		}
	}
	return true
}

func relayConfigMatches(f remoteProbeFacts) bool {
	if f.ExpectedRelayHost == "" {
		return false
	}
	return f.ActualRendezvous == f.ExpectedRelayHost+":21116" &&
		f.ActualCustomRendezvous == f.ExpectedRelayHost && f.ActualRelay == f.ExpectedRelayHost &&
		f.ActualRelayKey == f.ExpectedRelayKey && f.ActualAPIServer == ""
}

// approvalState mirrors RustDesk's own parse: only the exact value "password" refuses click approval.
func approvalState(value string) string {
	if value == "password" {
		return "password_only"
	}
	return "click_allowed"
}

// permanentPasswordState mirrors RustDesk: only "use-temporary-password" disables the permanent one.
func permanentPasswordState(value string) string {
	if value == "use-temporary-password" {
		return "disabled"
	}
	return "allowed"
}

func stopServiceState(value string) string {
	switch strings.ToLower(strings.TrimSpace(value)) {
	case "", "n", "no", "false", "0":
		return "clear"
	default:
		return "set"
	}
}

func remoteGeneration(f remoteProbeFacts) string {
	h := hmac.New(sha256.New, []byte(f.Token))
	parts := []string{
		strconv.FormatBool(f.Installed), f.Architecture, f.Version, f.BundleID, f.TeamID,
		f.ArtifactDigest, strconv.FormatBool(f.SignatureKnown), strconv.FormatBool(f.SignatureValid),
		strconv.FormatBool(f.GatekeeperKnown), strconv.FormatBool(f.GatekeeperOK),
		strconv.FormatBool(f.MachineServiceKnown), strconv.FormatBool(f.MachineServiceUp),
		strconv.FormatBool(f.SessionServerKnown), strconv.FormatBool(f.SessionServerUp), f.ExpectedRelayHost,
		f.ExpectedRelayKey, f.ActualRendezvous, f.ActualCustomRendezvous, f.ActualRelay, f.ActualRelayKey,
		f.ActualAPIServer, f.StopService, f.ApproveMode, f.VerificationMethod,
		f.ConsoleUser, strconv.Itoa(f.ConsoleUID), f.DeviceID, f.EncryptedCredential, f.CredentialSalt,
	}
	for _, part := range parts {
		_, _ = fmt.Fprintf(h, "%d:", len(part))
		_, _ = h.Write([]byte(part))
	}
	return hex.EncodeToString(h.Sum(nil)[:16])
}

func collectRemoteEndpoint(ctx context.Context, in remoteProbeInput) remoteEndpointReport {
	facts := probeRemoteFacts(ctx, in)
	return foldRemoteFacts(facts, time.Now())
}

// transitioningRemoteEndpoint is sent synchronously when the console generation changes. The
// portal preserves absent fields, so omitting readiness would leave the previous user's receipt
// usable for another heartbeat. This explicit enum-only report closes readiness until a new probe
// publishes facts bound to the new UID/epoch.
func transitioningRemoteEndpoint(in remoteProbeInput, observedAt time.Time) remoteEndpointReport {
	return foldRemoteFacts(remoteProbeFacts{
		Token: in.Token, ExpectedRelayHost: in.RelayHost, ExpectedRelayKey: in.RelayKey,
		ConsoleUID: in.ConsoleUID,
	}, observedAt)
}

func probeRemoteFacts(ctx context.Context, in remoteProbeInput) remoteProbeFacts {
	f := remoteProbeFacts{
		Token: in.Token, ExpectedRelayHost: in.RelayHost, ExpectedRelayKey: in.RelayKey, ConsoleUID: in.ConsoleUID,
		ManagedCredentialFingerprint: in.CredentialFingerprint, ManagedCredentialUID: in.CredentialUID,
	}
	evidence := rdInspectArtifact(ctx, rustDeskApp, remoteRun)
	f.InstalledKnown = evidence.PresentKnown
	f.Installed = evidence.Present
	f.Architecture = evidence.Architecture
	f.Version = evidence.Version
	f.BundleID = evidence.BundleID
	f.TeamID = evidence.TeamID
	f.ArtifactDigest = evidence.CDHash
	f.SignatureKnown = evidence.SignatureKnown
	f.SignatureValid = evidence.SignatureValid
	f.GatekeeperKnown = evidence.GatekeeperKnown
	f.GatekeeperOK = evidence.GatekeeperValid
	artifactTrusted := evidence.trustedFor(rdExpectedArchitecture(runtime.GOARCH))

	if out, err := remoteRun(ctx, 5*time.Second, "launchctl", "print", rustDeskMachineService); ctx.Err() == nil {
		f.MachineServiceKnown = true
		f.MachineServiceUp = err == nil && launchdRunning(out) &&
			launchdJobIdentityMatches(out, rustDeskServiceBin, []string{rustDeskServiceBin})
	}
	console, haveConsole := probeConsoleContext(ctx, &f, artifactTrusted, in.ConsoleUID)
	if haveConsole && in.ConsoleUID > 0 && console.UID != in.ConsoleUID {
		// The login context changed after the heartbeat-side binding. Do not certify or execute
		// against a different serving user; the new input epoch will schedule another probe.
		f.ConsoleKnown = false
		f.ConsoleUser = ""
		f.ConsoleUID = in.ConsoleUID
		f.SessionServerKnown = false
		f.SessionServerUp = false
		return f
	}
	if !haveConsole && in.ConsoleUID > 0 || haveConsole && in.ConsoleUID <= 0 {
		f.ConsoleKnown = false
		f.ConsoleUser = ""
		f.ConsoleUID = in.ConsoleUID
		f.SessionServerKnown = false
		f.SessionServerUp = false
		return f
	}
	probeServingConfiguration(ctx, &f, console, haveConsole)
	probeNetwork(ctx, &f)
	return f
}

func probeConsoleContext(ctx context.Context, f *remoteProbeFacts, allowArtifactExecution bool, expectedUID int) (rdConsoleContext, bool) {
	userOut, err := remoteRun(ctx, 5*time.Second, "stat", "-f%Su", "/dev/console")
	if err != nil || ctx.Err() != nil {
		return rdConsoleContext{}, false
	}
	f.ConsoleKnown = true
	f.ConsoleUser = strings.TrimSpace(userOut)
	if f.ConsoleUser == "root" || f.ConsoleUser == "loginwindow" || f.ConsoleUser == "" {
		f.ConsoleUser = ""
		return rdConsoleContext{}, false
	}
	console, ok := rdResolveUserContext(ctx, remoteRun, f.ConsoleUser)
	if !ok {
		// A real username was observed but its UID/GID/home could not be bound safely. Report this as
		// unknown instead of misclassifying it as a known no-user login window.
		f.ConsoleKnown = false
		f.ConsoleUser = ""
		return rdConsoleContext{}, false
	}
	f.ConsoleUID = console.UID
	if expectedUID <= 0 || console.UID != expectedUID {
		// The heartbeat-side console binding changed. Return the observation to the caller for a
		// fail-closed fold, but do not inspect or execute anything in the new user's context yet.
		return console, true
	}
	f.SessionServerKnown, f.SessionServerUp = probeSessionServer(ctx, console.UID, remoteRun)
	command, canRun := remoteIDCommand(console, allowArtifactExecution)
	if !canRun {
		return console, true
	}
	idCtx, cancel := context.WithTimeout(ctx, 10*time.Second)
	out, err := rdRunAsUser(idCtx, console.UID, console.GID, console.Home, console.User, command.Name, command.Args...)
	cancel()
	if ctx.Err() == nil {
		f.DeviceIDKnown = true
		if err == nil {
			f.DeviceID = strings.TrimSpace(out)
		}
	}
	return console, true
}

func probeSessionServer(ctx context.Context, uid int, run rdCommandRunner) (known, running bool) {
	if uid <= 0 {
		return false, false
	}
	targets := []string{
		fmt.Sprintf("gui/%d/%s", uid, rustDeskSessionServerBase),
		fmt.Sprintf("user/%d/%s", uid, rustDeskSessionServerBase),
	}
	for _, target := range targets {
		out, err := run(ctx, 5*time.Second, "launchctl", "print", target)
		if ctx.Err() != nil {
			return false, false
		}
		known = true
		if err == nil && launchdRunning(out) &&
			launchdJobIdentityMatches(out, rustDeskBin, []string{rustDeskBin, "--server"}) {
			return true, true
		}
	}
	return known, false
}

// remoteIDCommand is deliberately pure. Execution is additionally performed with an OS credential,
// never through sudo, and only after the exact installed artifact has passed every trust check.
func remoteIDCommand(console rdConsoleContext, artifactTrusted bool) (rdCommandSpec, bool) {
	if !artifactTrusted || !validConsoleIdentity(console.User, console.UID) || console.GID < 0 ||
		console.Home == "" || console.Home == "/" {
		return rdCommandSpec{}, false
	}
	return rdCommandSpec{Name: rustDeskBin, Args: []string{"--get-id"}}, true
}

func probeServingConfiguration(ctx context.Context, f *remoteProbeFacts, console rdConsoleContext, haveConsole bool) {
	probeServingConfigurationWithRead(ctx, f, console, haveConsole, rdReadAsUser)
}

type rdServingConfigReader func(context.Context, rdConsoleContext, string) ([]byte, bool, error)

func probeServingConfigurationWithRead(ctx context.Context, f *remoteProbeFacts, console rdConsoleContext,
	haveConsole bool, read rdServingConfigReader) {
	if !haveConsole || !validConsoleIdentity(console.User, console.UID) {
		return
	}
	dir := filepath.Join(console.Home, "Library", "Preferences", "com.carriez.RustDesk")
	config, exists, err := read(ctx, console, filepath.Join(dir, "RustDesk2.toml"))
	if err == nil && exists {
		text := string(config)
		if rdTomlFormatSupported(text) {
			f.RelayConfigKnown, f.RelayConfigExists = true, true
			f.ActualRendezvous, _ = rdTomlValueInSection(text, "", "rendezvous_server")
			f.ActualNatType, _ = rdTomlValueInSection(text, "", "nat_type")
			f.ActualCustomRendezvous, _ = rdTomlValueInSection(text, "options", "custom-rendezvous-server")
			f.ActualRelay, _ = rdTomlValueInSection(text, "options", "relay-server")
			f.ActualRelayKey, _ = rdTomlValueInSection(text, "options", "key")
			f.ActualAPIServer, _ = rdTomlValueInSection(text, "options", "api-server")
			f.StopService, _ = rdTomlValueInSection(text, "options", "stop-service")
			f.ApproveMode, _ = rdTomlValueInSection(text, "options", "approve-mode")
			f.VerificationMethod, _ = rdTomlValueInSection(text, "options", "verification-method")
		}
	} else if err == nil {
		f.RelayConfigKnown = true
	}
	credential, exists, err := read(ctx, console, filepath.Join(dir, "RustDesk.toml"))
	if err == nil && exists {
		text := string(credential)
		if rdTomlFormatSupported(text) {
			f.CredentialKnown = true
			f.EncryptedCredential, _ = rdTomlValueInSection(text, "", "password")
			f.CredentialSalt, _ = rdTomlValueInSection(text, "", "salt")
		}
	} else if err == nil {
		f.CredentialKnown = true
	}
}

func probeNetwork(ctx context.Context, f *remoteProbeFacts) {
	if rdValidateRelay(f.ExpectedRelayHost, f.ExpectedRelayKey) != nil {
		return
	}
	f.RendezvousKnown = true
	f.RendezvousUp = remoteDial(ctx, net.JoinHostPort(f.ExpectedRelayHost, "21116"))
	f.RelayKnown = true
	f.RelayUp = remoteDial(ctx, net.JoinHostPort(f.ExpectedRelayHost, "21117"))
}

func remoteDial(ctx context.Context, address string) bool {
	dialCtx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	conn, err := (&net.Dialer{}).DialContext(dialCtx, "tcp", address)
	if err != nil {
		return false
	}
	_ = conn.Close()
	return true
}

func launchdRunning(output string) bool {
	for _, line := range strings.Split(output, "\n") {
		if strings.TrimSpace(line) == "state = running" {
			return true
		}
	}
	return false
}

func launchdJobIdentityMatches(output, program string, arguments []string) bool {
	programMatch := false
	parsedArguments := make([]string, 0, len(arguments))
	inArguments := false
	argumentsClosed := false
	for _, line := range strings.Split(output, "\n") {
		line = strings.TrimSpace(line)
		if line == "program = "+program {
			programMatch = true
		}
		switch {
		case line == "arguments = {":
			inArguments = true
			argumentsClosed = false
		case inArguments && line == "}":
			inArguments = false
			argumentsClosed = true
		case inArguments && line != "":
			// Current launchctl prints one raw argv value per line. Retain compatibility with the
			// indexed debug form used by earlier macOS fixtures, but require a contiguous exact index.
			if strings.HasPrefix(line, "[") {
				prefix := fmt.Sprintf("[%d] = ", len(parsedArguments))
				if !strings.HasPrefix(line, prefix) {
					return false
				}
				line = strings.TrimPrefix(line, prefix)
			}
			parsedArguments = append(parsedArguments, line)
		}
	}
	if !programMatch || inArguments || !argumentsClosed || len(parsedArguments) != len(arguments) {
		return false
	}
	for index, argument := range arguments {
		if parsedArguments[index] != argument {
			return false
		}
	}
	return true
}

func remoteRun(parent context.Context, timeout time.Duration, name string, args ...string) (string, error) {
	return rdRunContext(parent, timeout, name, args...)
}
