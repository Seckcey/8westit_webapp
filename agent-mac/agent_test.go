package main

import (
	"context"
	"encoding/json"
	"net/http"
	"os"
	"strings"
	"testing"
	"time"
)

func TestUUIDShapeMatchesPortalContract(t *testing.T) {
	for i := 0; i < 200; i++ {
		u, err := newUUIDv4()
		if err != nil {
			t.Fatalf("newUUIDv4: %v", err)
		}
		if len(u) != 36 {
			t.Fatalf("uuid len = %d, want 36 (%q)", len(u), u)
		}
		if !validUUID(u) {
			t.Fatalf("generated uuid fails the portal regex: %q", u)
		}
		if u[14] != '4' {
			t.Fatalf("version nibble not 4: %q", u)
		}
	}
	// Negative cases the portal would reject / we must reject.
	for _, bad := range []string{"", "not-a-uuid", "ZZZZZZZZ-0000-0000-0000-000000000000", "1234"} {
		if validUUID(bad) {
			t.Fatalf("validUUID accepted a bad value: %q", bad)
		}
	}
}

func TestEnrollBody(t *testing.T) {
	b := enrollBody("KEY", "UID", "HOST", "macOS", "14.5", "0.1.0")
	for _, k := range []string{"enrollment_key", "agent_uid", "hostname", "os_name", "os_version", "agent_version"} {
		if _, ok := b[k]; !ok {
			t.Fatalf("enroll body missing %q", k)
		}
	}
	if b["os_name"] != "macOS" || b["agent_version"] != "0.1.0" {
		t.Fatalf("enroll body values wrong: %+v", b)
	}
}

func TestHeartbeatBodyCarriesRustDesk(t *testing.T) {
	// Legacy RustDesk fields ride the heartbeat while the nested readiness report is independent;
	// public_ip is never sent because the server derives it.
	rd := rdReport{ID: "123456789", Version: "1.4.8",
		Status: map[string]any{"installed": true}}
	b := heartbeatBody("alice", "192.168.1.5", "0.2.0", rd)
	if b["rustdesk_id"] != "123456789" || b["rustdesk_pass"] != "" || b["rustdesk_version"] != "1.4.8" {
		t.Fatalf("rustdesk fields wrong: %+v", b)
	}
	if _, ok := b["rustdesk_status"]; !ok {
		t.Fatalf("rustdesk_status missing: %+v", b)
	}
	if _, ok := b["public_ip"]; ok {
		t.Fatalf("public_ip must never be sent (%+v)", b)
	}
	// The heartbeat advertises the installed native job journal and telemetry loops. Platform-specific
	// command and privilege capabilities are added only when their local prerequisites are present.
	caps, ok := b["capabilities"].([]string)
	if !ok || len(caps) < 8 || caps[0] != "heartbeat_presence" || caps[1] != "inventory" ||
		caps[2] != "macos_rustdesk_remote_in" || caps[3] != "macos_host_health" ||
		caps[4] != "macos_rustdesk_managed_credential" || caps[5] != "macos_rustdesk_attended" ||
		caps[6] != "native_jobs_macos" || caps[7] != "native_telemetry_macos" {
		t.Fatalf("capabilities wrong: %+v", b["capabilities"])
	}
	for _, c := range caps {
		if c == "sensor_script_signals" {
			t.Fatal("planned capability must never be advertised before it ships")
		}
	}
	// No status blob -> key omitted entirely (older-portal friendliness).
	b2 := heartbeatBody("alice", "10.0.0.2", "0.2.0", rdReport{})
	if _, ok := b2["rustdesk_status"]; ok {
		t.Fatalf("empty status must omit rustdesk_status (%+v)", b2)
	}
}

func TestMacOSHostHealthReleaseVersion(t *testing.T) {
	if agentVersion != "0.6.1" {
		t.Fatalf("this source is the Mac agent 0.6.1 release (Remote In and Westy pairing need 0.6.0 or later), got %q", agentVersion)
	}
}

func TestRetireLegacyRustDeskCredential(t *testing.T) {
	st := state{Token: "keep-token", RustDeskPass: "retired-plaintext"}
	migrated, changed := retireLegacyRustDeskCredential(st)
	if !changed || migrated.RustDeskPass != "" || migrated.Token != st.Token {
		t.Fatalf("legacy credential migration wrong: %+v changed=%v", migrated, changed)
	}
	if _, changed := retireLegacyRustDeskCredential(migrated); changed {
		t.Fatal("credential migration must be idempotent")
	}
}

func completeRemoteFacts() remoteProbeFacts {
	return remoteProbeFacts{
		Token: "agent-token", InstalledKnown: true, Installed: true, Architecture: "arm64",
		Version: rustDeskVersionPinned, BundleID: rustDeskBundleIDPinned, TeamID: rustDeskTeamIDPinned,
		ArtifactDigest: "private-artifact-fingerprint", SignatureKnown: true, SignatureValid: true,
		GatekeeperKnown: true, GatekeeperOK: true, MachineServiceKnown: true, MachineServiceUp: true,
		ConsoleKnown: true, ConsoleUser: "alice", ConsoleUID: 501, SessionServerKnown: true,
		SessionServerUp: true, RelayConfigKnown: true, RelayConfigExists: true,
		ActualRendezvous: "relay.private.example:21116", ActualCustomRendezvous: "relay.private.example",
		ActualRelay:    "relay.private.example",
		ActualNatType:  "1",
		ActualRelayKey: "private-relay-key", ExpectedRelayHost: "relay.private.example",
		ExpectedRelayKey: "private-relay-key", CredentialKnown: true,
		EncryptedCredential: "private-encrypted-credential", CredentialSalt: "private-credential-salt",
		DeviceIDKnown: true, DeviceID: "123456789",
		RendezvousKnown: true, RendezvousUp: true, RelayKnown: true, RelayUp: true,
	}
}

func TestFoldRemoteFactsUsesOnlyBoundedStates(t *testing.T) {
	rep := foldRemoteFacts(completeRemoteFacts(), time.Date(2026, 8, 14, 20, 0, 0, 0, time.UTC))
	if rep.Schema != remoteSchema || rep.Provider != "rustdesk" || rep.ObservedAt != "2026-08-14T20:00:00Z" {
		t.Fatalf("report envelope wrong: %+v", rep)
	}
	if rep.Artifact.Installed != "present" || rep.Artifact.Version != "match" ||
		rep.Artifact.BundleID != "match" || rep.Artifact.TeamID != "match" ||
		rep.Artifact.Signature != "valid" || rep.Artifact.Gatekeeper != "accepted" {
		t.Fatalf("artifact fold wrong: %+v", rep.Artifact)
	}
	if rep.Runtime.MachineService != "running" || rep.Runtime.SessionKind != "console_user" ||
		rep.Runtime.SessionServer != "running" || rep.Configuration.Relay != "match" ||
		rep.Configuration.StopService != "clear" || rep.Configuration.Credential != "configured_unbound" ||
		rep.Identity.DeviceID != "present" || rep.Network.Rendezvous != "reachable" || rep.Network.Relay != "reachable" {
		t.Fatalf("readiness fold wrong: %+v", rep)
	}
	if len(rep.Generation) != 32 || strings.ToLower(rep.Generation) != rep.Generation {
		t.Fatalf("generation must be 32 lowercase hex: %q", rep.Generation)
	}
	if len(rep.Identity.DeviceIDBinding) != 64 || rep.Identity.DeviceIDBinding != deviceIDBinding("123456789") {
		t.Fatalf("device ID binding wrong: %q", rep.Identity.DeviceIDBinding)
	}
}

func TestRustDeskReviewedArtifactIdentityPinsExactCase(t *testing.T) {
	if rustDeskVersionPinned != "1.4.8" || rustDeskBundleIDPinned != "com.carriez.rustdesk" ||
		rustDeskTeamIDPinned != "HZF9JMC8YN" {
		t.Fatalf("reviewed artifact identity pins drifted: version=%q bundle=%q team=%q",
			rustDeskVersionPinned, rustDeskBundleIDPinned, rustDeskTeamIDPinned)
	}
}

func TestRemoteGenerationStableAndBindsDeterminants(t *testing.T) {
	base := completeRemoteFacts()
	want := remoteGeneration(base)
	if got := remoteGeneration(base); got != want {
		t.Fatalf("same inputs changed generation: %q != %q", got, want)
	}
	cases := map[string]func(*remoteProbeFacts){
		"token":      func(f *remoteProbeFacts) { f.Token += "-next" },
		"artifact":   func(f *remoteProbeFacts) { f.ArtifactDigest += "-next" },
		"version":    func(f *remoteProbeFacts) { f.Version = "different" },
		"bundle":     func(f *remoteProbeFacts) { f.BundleID = "different" },
		"team":       func(f *remoteProbeFacts) { f.TeamID = "different" },
		"relay":      func(f *remoteProbeFacts) { f.ActualRelay = "different" },
		"stop":       func(f *remoteProbeFacts) { f.StopService = "Y" },
		"device_id":  func(f *remoteProbeFacts) { f.DeviceID = "987654321" },
		"credential": func(f *remoteProbeFacts) { f.EncryptedCredential += "-next" },
		"salt":       func(f *remoteProbeFacts) { f.CredentialSalt += "-next" },
	}
	for name, change := range cases {
		changed := base
		change(&changed)
		if got := remoteGeneration(changed); got == want {
			t.Fatalf("%s did not change generation", name)
		}
	}
}

func TestRemoteReportNeverSerializesPrivateProbeValues(t *testing.T) {
	facts := completeRemoteFacts()
	rep := foldRemoteFacts(facts, time.Now())
	b, err := json.Marshal(rep)
	if err != nil {
		t.Fatal(err)
	}
	serialized := string(b)
	for _, secret := range []string{
		facts.Token, facts.ArtifactDigest, facts.ConsoleUser, facts.DeviceID, facts.ActualRendezvous, facts.ActualCustomRendezvous,
		facts.ActualRelay, facts.ActualRelayKey, facts.ExpectedRelayHost, facts.ExpectedRelayKey,
		facts.EncryptedCredential, facts.CredentialSalt, rustDeskApp, rustDeskBin,
	} {
		if secret != "" && strings.Contains(serialized, secret) {
			t.Fatalf("private probe value serialized: %q in %s", secret, serialized)
		}
	}
	if len(b) > 2048 {
		t.Fatalf("remote report exceeds bounded heartbeat budget: %d bytes", len(b))
	}
}

func TestHeartbeatIDAndReadinessUseSameProbeObservation(t *testing.T) {
	remote := foldRemoteFacts(completeRemoteFacts(), time.Now())
	got := reportWithRemote(rdReport{ID: "stale-legacy-id", Status: map[string]any{"installed": true}}, &remote)
	if got.ID != "123456789" {
		t.Fatalf("heartbeat retained stale ID instead of probe observation: %q", got.ID)
	}
	noUserFacts := completeRemoteFacts()
	noUserFacts.ConsoleUser = ""
	noUserFacts.ConsoleUID = -1
	blocked := foldRemoteFacts(noUserFacts, time.Now())
	got = reportWithRemote(rdReport{ID: "stale-legacy-id"}, &blocked)
	if got.ID != "" || blocked.Identity.DeviceIDBinding != "" {
		t.Fatalf("no-console report must clear request ID and binding: id=%q binding=%q", got.ID, blocked.Identity.DeviceIDBinding)
	}
}

func TestRemoteIDCommandNeverTargetsRootOrLoginWindow(t *testing.T) {
	for _, user := range []string{"", "root", "loginwindow"} {
		console := rdConsoleContext{User: user, UID: 501, GID: 20, Home: "/Users/alice"}
		if command, ok := remoteIDCommand(console, true); ok || command.Name != "" || command.Args != nil {
			t.Fatalf("identity command exists for non-serving context %q: %+v", user, command)
		}
	}
	console := rdConsoleContext{User: "alice", UID: 501, GID: 20, Home: "/Users/alice"}
	if command, ok := remoteIDCommand(console, false); ok || command.Name != "" {
		t.Fatalf("untrusted artifact received identity command: %+v", command)
	}
	command, ok := remoteIDCommand(console, true)
	if !ok || command.Name != rustDeskBin || strings.Join(command.Args, " ") != "--get-id" {
		t.Fatalf("console-user identity command wrong: %+v %v", command, ok)
	}
}

func TestRustDeskProvisioningSourceHasNoPasswordArgument(t *testing.T) {
	forbidden := "--" + "password"
	for _, path := range []string{"rustdesk.go", "remote_readiness.go", "main.go", "portal.go"} {
		b, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		if strings.Contains(string(b), forbidden) {
			t.Fatalf("RustDesk plaintext password argument path exists in %s", path)
		}
	}
}

func TestRemoteProbeCacheSnapshotDoesNotWaitForProbe(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	cache := &remoteProbeCache{}
	started := make(chan struct{})
	blocked := make(chan struct{})
	go cache.run(ctx, time.Hour, func(ctx context.Context, in remoteProbeInput) remoteEndpointReport {
		close(started)
		select {
		case <-ctx.Done():
		case <-blocked:
		}
		return foldRemoteFacts(remoteProbeFacts{Token: in.Token}, time.Now())
	})
	<-started
	done := make(chan *remoteEndpointReport, 1)
	go func() { done <- cache.snapshot() }()
	select {
	case <-done:
	case <-time.After(100 * time.Millisecond):
		t.Fatal("heartbeat snapshot blocked behind active probe")
	}
	close(blocked)
}

func TestRemoteProbeCacheClearsReportWhenGenerationInputsRotate(t *testing.T) {
	cache := &remoteProbeCache{}
	initial := remoteProbeInput{Token: "token-a", RelayHost: "relay-a", RelayKey: "key-a"}
	cache.updateInput(initial)
	cache.publish(foldRemoteFacts(completeRemoteFacts(), time.Now()))
	if cache.snapshot() == nil {
		t.Fatal("published report missing")
	}
	cache.updateInput(initial)
	if cache.snapshot() == nil {
		t.Fatal("unchanged inputs should retain current report")
	}
	for name, changed := range map[string]remoteProbeInput{
		"token": {Token: "token-b", RelayHost: "relay-a", RelayKey: "key-a"},
		"host":  {Token: "token-b", RelayHost: "relay-b", RelayKey: "key-a"},
		"key":   {Token: "token-b", RelayHost: "relay-b", RelayKey: "key-b"},
	} {
		cache.publish(foldRemoteFacts(completeRemoteFacts(), time.Now()))
		cache.updateInput(changed)
		if cache.snapshot() != nil {
			t.Fatalf("%s rotation retained stale report", name)
		}
	}
}

func TestRemoteProbeCacheRejectsLateResultForSupersededInput(t *testing.T) {
	cache := &remoteProbeCache{}
	oldInput := remoteProbeInput{Token: "old", RelayHost: "relay-a", RelayKey: "key-a"}
	cache.updateInput(oldInput)
	cache.updateInput(remoteProbeInput{Token: "new", RelayHost: "relay-b", RelayKey: "key-b"})
	cache.publishForInput(oldInput, foldRemoteFacts(completeRemoteFacts(), time.Now()))
	if cache.snapshot() != nil {
		t.Fatal("late probe for superseded inputs republished stale readiness")
	}
}

func TestEnrollResponseCapturesRelay(t *testing.T) {
	r, err := parseEnrollResponse(http.StatusOK,
		[]byte(`{"ok":true,"token":"abc","heartbeat_secs":60,"rustdesk":{"relay_host":"relay.8westit.com","relay_key":"PUBKEY"}}`))
	if err != nil || r.RustDesk.RelayHost != "relay.8westit.com" || r.RustDesk.RelayKey != "PUBKEY" {
		t.Fatalf("relay block not captured: %+v err=%v", r, err)
	}
}

func TestRdTomlContent(t *testing.T) {
	got := rdTomlContent("relay.8westit.com", "PUBKEY")
	for _, want := range []string{
		"rendezvous_server = 'relay.8westit.com:21116'",
		"custom-rendezvous-server = 'relay.8westit.com'",
		"relay-server = 'relay.8westit.com'",
		"api-server = ''",
		"key = 'PUBKEY'",
	} {
		if !strings.Contains(got, want) {
			t.Fatalf("toml missing %q:\n%s", want, got)
		}
	}
	if !strings.Contains(rdTomlContent("h", ""), "key = ''") {
		t.Fatal("an explicit relay-key clear must be persisted")
	}
}

func TestRdParseTomlValue(t *testing.T) {
	toml := "id = 'X'\npassword = 'ENCVALUE'\n[options]\nkey = 'k'\n"
	if v := rdParseTomlValue(toml, "password"); v != "ENCVALUE" {
		t.Fatalf("password parse: %q", v)
	}
	if v := rdParseTomlValue(toml, "missing"); v != "" {
		t.Fatalf("missing key should be empty, got %q", v)
	}
	// "pass" must not match "password"'s prefix rule in reverse: an unrelated key is not found.
	if v := rdParseTomlValue("passwordx = 'a'", "password"); v != "" {
		t.Fatalf("prefix collision: %q", v)
	}
}

func TestRdPinForArch(t *testing.T) {
	for _, arch := range []string{"arm64", "amd64"} {
		u, s, err := rdPinForArch(arch)
		if err != nil || !strings.HasPrefix(u, "https://github.com/rustdesk/rustdesk/releases/download/") || len(s) != 64 {
			t.Fatalf("%s: url=%q sha=%q err=%v", arch, u, s, err)
		}
	}
	if _, _, err := rdPinForArch("mips"); err == nil {
		t.Fatal("unknown arch must error")
	}
}

func TestParseEnrollResponse(t *testing.T) {
	ok, err := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true,"token":"abc","heartbeat_secs":45}`))
	if err != nil || ok.Token != "abc" || ok.HeartbeatSecs != 45 {
		t.Fatalf("good response: %+v err=%v", ok, err)
	}
	if _, err := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true}`)); err == nil {
		t.Fatal("missing token should be an error")
	}
	if _, err := parseEnrollResponse(403, []byte(`{"ok":false,"error":"Enrollment key not recognized"}`)); err == nil {
		t.Fatal("403 should be an error")
	}
	if _, err := parseEnrollResponse(200, []byte(`not json`)); err == nil {
		t.Fatal("unreadable body should be an error")
	}
	// heartbeat_secs defaulting
	d, _ := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true,"token":"x"}`))
	if d.HeartbeatSecs != 60 {
		t.Fatalf("heartbeat_secs should default to 60, got %d", d.HeartbeatSecs)
	}
}

func TestParseHardwareAppleSilicon(t *testing.T) {
	text := `Hardware:

    Hardware Overview:

      Model Name: MacBook Pro
      Model Identifier: MacBookPro18,3
      Chip: Apple M1 Pro
      Total Number of Cores: 10 (8 performance and 2 efficiency)
      Memory: 16 GB
      Serial Number (system): ABC123XYZ9
`
	hw := parseHardware(text)
	if hw["model"] != "MacBook Pro" {
		t.Fatalf("model = %q", hw["model"])
	}
	if hw["chip"] != "Apple M1 Pro" {
		t.Fatalf("chip = %q", hw["chip"])
	}
	if hw["cores"] != "10" {
		t.Fatalf("cores = %q (want 10)", hw["cores"])
	}
	if hw["memory"] != "16 GB" {
		t.Fatalf("memory = %q", hw["memory"])
	}
	if hw["serial"] != "ABC123XYZ9" {
		t.Fatalf("serial = %q", hw["serial"])
	}
}

func TestParseHardwareIntel(t *testing.T) {
	text := `      Processor Name: 6-Core Intel Core i7
      Processor Speed: 2.6 GHz
      Total Number of Cores: 6
      Memory: 32 GB
      Serial Number (system): INTEL00001
`
	hw := parseHardware(text)
	if hw["chip"] != "6-Core Intel Core i7" {
		t.Fatalf("chip = %q", hw["chip"])
	}
	if hw["cores"] != "6" || hw["memory"] != "32 GB" || hw["serial"] != "INTEL00001" {
		t.Fatalf("intel parse wrong: %+v", hw)
	}
}

func TestParseDf(t *testing.T) {
	text := `Filesystem    1024-blocks      Used Available Capacity  iused ifree %iused  Mounted on
/dev/disk3s1s1  971350180  20000000 900000000    3%    500 9000000    0%   /
/dev/disk3s5    971350180  50000000 900000000    6%   1000 9000000    0%   /System/Volumes/Data
map auto_home           0         0         0   100%      0       0     -   /System/Volumes/Data/home
`
	disks := parseDf(text)
	if len(disks) != 2 {
		t.Fatalf("expected 2 /dev volumes, got %d (%+v)", len(disks), disks)
	}
	if disks[0]["drive"] != "/" {
		t.Fatalf("first mount = %v", disks[0]["drive"])
	}
	// 971350180 blocks * 1024 / 1e9 ≈ 994.66 -> "994.7"
	if disks[0]["size_gb"] != "994.7" {
		t.Fatalf("size_gb = %v (want 994.7)", disks[0]["size_gb"])
	}
	if disks[0]["free_gb"] != "921.6" {
		t.Fatalf("free_gb = %v (want 921.6)", disks[0]["free_gb"])
	}
}

func TestMemGB(t *testing.T) {
	cases := map[string]string{"16 GB": "16", "8 GB": "8", "1 TB": "1024", "": "", "weird": ""}
	for in, want := range cases {
		if got := memGB(in); got != want {
			t.Fatalf("memGB(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestLeadingIntAndKbToGB(t *testing.T) {
	if leadingInt("10 (8 performance and 2 efficiency)") != "10" {
		t.Fatal("leadingInt cores")
	}
	if leadingInt("no digits") != "" {
		t.Fatal("leadingInt empty")
	}
	if kbToGB("976562") != "1" { // ~1e9 bytes
		t.Fatalf("kbToGB = %q", kbToGB("976562"))
	}
	if kbToGB("bad") != "" {
		t.Fatal("kbToGB bad input")
	}
}

func TestConfigRequiresHTTPS(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("MP_AGENT_DIR", dir)
	// no config file yet
	if _, err := loadConfig(); err == nil {
		t.Fatal("missing config should error")
	}
	if err := saveConfig(config{PortalURL: "http://insecure.example"}); err != nil {
		t.Fatal(err)
	}
	if _, err := loadConfig(); err == nil {
		t.Fatal("http:// portal must be rejected")
	}
	if err := saveConfig(config{PortalURL: "https://support.8westit.com/", EnrollmentKey: "k"}); err != nil {
		t.Fatal(err)
	}
	c, err := loadConfig()
	if err != nil {
		t.Fatalf("valid config: %v", err)
	}
	if c.PortalURL != "https://support.8westit.com" { // trailing slash trimmed
		t.Fatalf("portal url = %q", c.PortalURL)
	}
}

func TestStateRoundTrip(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("MP_AGENT_DIR", dir)
	if s, err := loadState(); err != nil || s.Token != "" {
		t.Fatalf("empty state expected, got %+v err=%v", s, err)
	}
	uid, _ := newUUIDv4()
	if err := saveState(state{AgentUID: uid, Token: "tok"}); err != nil {
		t.Fatal(err)
	}
	s, err := loadState()
	if err != nil || s.AgentUID != uid || s.Token != "tok" {
		t.Fatalf("state round-trip wrong: %+v err=%v", s, err)
	}
}
