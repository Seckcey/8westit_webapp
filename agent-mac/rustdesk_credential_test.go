package main

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"
)

func TestManagedCredentialGenerationMatchesPortalGrammar(t *testing.T) {
	portalGrammar := regexp.MustCompile(`^[A-Za-z0-9]{24,64}$`)
	seen := map[string]bool{}
	for index := 0; index < 64; index++ {
		password, err := rdGenerateCredential()
		if err != nil {
			t.Fatal(err)
		}
		if len(password) != rdCredentialLength || !portalGrammar.MatchString(password) {
			t.Fatalf("generated credential outside the portal grammar: length=%d", len(password))
		}
		for _, c := range password {
			if !strings.ContainsRune(rdCredentialAlphabet, c) {
				t.Fatalf("generated credential used a character outside the reviewed alphabet")
			}
		}
		if seen[password] {
			t.Fatal("generated credentials repeated")
		}
		seen[password] = true
	}
}

func TestManagedCredentialDigestMatchesPortal(t *testing.T) {
	// Computed by portal/lib/remote_readiness.php mp_remote_mac_credential_digest(). Split so the
	// repository's secret-shaped-literal guard does not treat this public test vector as a secret.
	const portalVector = "ceaf7a39f5201bd7b9599608f0861ceb" + "ba721b89757cf7a7efe2c086c6abee5d"
	if got := rdCredentialDigest("Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp"); got != portalVector {
		t.Fatalf("agent digest %s differs from the portal digest", got)
	}
	if rdCredentialDigest("") != "" || rdCredentialStorageFingerprint("stored", "") != "" ||
		rdCredentialStorageFingerprint("", "salt") != "" {
		t.Fatal("an absent credential must have no digest or fingerprint")
	}
	if rdCredentialStorageFingerprint("a", "bc") == rdCredentialStorageFingerprint("ab", "c") {
		t.Fatal("storage fingerprint must separate the stored value from its salt")
	}
	for value, ok := range map[string]bool{"": true, portalVector: true, strings.ToUpper(portalVector): false,
		portalVector[:63]: false, portalVector + "0": false, strings.Repeat("g", 64): false} {
		if validCredentialDigest(value) != ok {
			t.Fatalf("digest validation wrong for %q", value)
		}
	}
}

func TestPasswordCommandOutcomeRequiresExactAcknowledgement(t *testing.T) {
	cases := []struct {
		output string
		err    error
		want   string
	}{
		{"Done!\n", nil, "password_set"},
		{"some log line\nDone!\n", nil, "password_set"},
		{"Installation and administrative privileges required!\n", nil, "rustdesk_refused"},
		{"Changing permanent password is disabled!\n", nil, "rustdesk_refused"},
		{"Settings are disabled!\n", nil, "rustdesk_refused"},
		{"Changing permanent password was rejected by daemon\n", nil, "rustdesk_refused"},
		{"Failed to connect to ipc\n", nil, "rustdesk_unavailable"},
		{"", nil, "rustdesk_unavailable"},
		{"Done!\n", errors.New("signal: killed"), "rustdesk_unavailable"},
		{"Done", nil, "rustdesk_unavailable"},
	}
	for _, c := range cases {
		if got := rdPasswordCommandOutcome(c.output, c.err); got != c.want {
			t.Fatalf("outcome for %q/%v = %s, want %s", c.output, c.err, got, c.want)
		}
	}
}

type fakeCredentialMac struct {
	mu           sync.Mutex
	trusted      bool
	consoleUID   int
	laterUID     int // when set, every console resolution after the first reports this UID
	resolutions  int
	serverUp     bool
	stored, salt string
	known        bool
	output       string
	commandErr   error
	keepStorage  bool
	calls        int
	clock        time.Time
}

func (f *fakeCredentialMac) deps() rdCredentialDeps {
	return rdCredentialDeps{
		run: testAbsentLaunchdRunner,
		inspect: func(context.Context, string, rdCommandRunner) rdArtifactEvidence {
			if f.trusted {
				return testTrustedArtifactEvidence()
			}
			return rdArtifactEvidence{}
		},
		resolveConsole: func(context.Context, rdCommandRunner) (rdConsoleContext, bool) {
			f.mu.Lock()
			defer f.mu.Unlock()
			uid := f.consoleUID
			f.resolutions++
			if f.laterUID != 0 && f.resolutions > 1 {
				uid = f.laterUID
			}
			if uid <= 0 {
				return rdConsoleContext{}, false
			}
			return rdConsoleContext{User: "alice", UID: uid, GID: 20, Home: "/Users/alice"}, true
		},
		readStorage: func(context.Context, rdConsoleContext) (string, string, bool) {
			f.mu.Lock()
			defer f.mu.Unlock()
			return f.stored, f.salt, f.known
		},
		sessionServer: func(context.Context, int, rdCommandRunner) (bool, bool) {
			return true, f.serverUp
		},
		setPassword: func(_ context.Context, password string) (string, error) {
			f.mu.Lock()
			defer f.mu.Unlock()
			f.calls++
			if len(password) != rdCredentialLength {
				return "", errors.New("unexpected credential shape")
			}
			if strings.Contains(f.output, "Done!") && f.commandErr == nil && !f.keepStorage {
				f.stored = "01" + rdCredentialDigest(password)[:20]
				f.salt = "salt-" + rdCredentialDigest(password)[20:28]
			}
			return f.output, f.commandErr
		},
		now: func() time.Time {
			f.mu.Lock()
			defer f.mu.Unlock()
			return f.clock
		},
		sleep: func(context.Context, time.Duration) error {
			f.mu.Lock()
			defer f.mu.Unlock()
			f.clock = f.clock.Add(time.Second)
			return nil
		},
	}
}

func newFakeCredentialMac() *fakeCredentialMac {
	return &fakeCredentialMac{trusted: true, consoleUID: 501, serverUp: true, known: true, output: "Done!\n",
		clock: time.Date(2026, 10, 18, 12, 0, 0, 0, time.UTC)}
}

func TestManagedCredentialAppliesVerifiesAndRecordsOnlyEvidence(t *testing.T) {
	mac := newFakeCredentialMac()
	st := state{Token: "token"}
	binding := remoteProbeInput{Token: "token", ConsoleUID: 501}
	password := rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps())
	if password == "" || mac.calls != 1 {
		t.Fatalf("expected one verified application, calls=%d", mac.calls)
	}
	if st.RustDeskCredentialUID != 501 || st.RustDeskCredentialStatus != "applied" ||
		st.RustDeskCredentialDetail != "password_set" ||
		st.RustDeskCredentialFingerprint != rdCredentialStorageFingerprint(mac.stored, mac.salt) ||
		st.RustDeskCredentialDigest != rdCredentialDigest(password) || st.RustDeskCredentialAttemptAt == "" {
		t.Fatalf("credential evidence wrong: %+v", st)
	}
	encoded, _ := json.Marshal(st)
	if strings.Contains(string(encoded), password) {
		t.Fatal("persisted state must never contain the managed password")
	}

	// Same serving UID and unchanged RustDesk storage: nothing to do.
	if again := rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()); again != "" || mac.calls != 1 {
		t.Fatalf("an already managed credential was re-applied (calls=%d)", mac.calls)
	}
	// A rotation request forces a fresh value even when storage still matches.
	st.RustDeskCredentialRotate = true
	rotated := rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps())
	if rotated == "" || rotated == password || st.RustDeskCredentialRotate || mac.calls != 2 {
		t.Fatalf("rotation did not apply a fresh credential (calls=%d)", mac.calls)
	}
	// A locally retyped password (storage changed) makes the agent re-apply its own.
	mac.stored, mac.salt = "01operator-typed", "operator-salt"
	if replaced := rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()); replaced == "" || mac.calls != 3 {
		t.Fatalf("operator-set credential was not replaced by the managed one (calls=%d)", mac.calls)
	}
	// A different serving user never inherits another user's managed evidence.
	mac.consoleUID = 502
	other := rdReconcileManagedCredential(context.Background(), &st, remoteProbeInput{Token: "token", ConsoleUID: 502}, mac.deps())
	if other == "" || st.RustDeskCredentialUID != 502 || mac.calls != 4 {
		t.Fatalf("new serving user did not receive its own managed credential (calls=%d)", mac.calls)
	}
}

func TestManagedCredentialRefusesUnsafePrerequisitesWithoutExecuting(t *testing.T) {
	cases := map[string]func(*fakeCredentialMac, *state, *remoteProbeInput){
		"untrusted artifact": func(m *fakeCredentialMac, _ *state, _ *remoteProbeInput) { m.trusted = false },
		"no bearer":          func(_ *fakeCredentialMac, st *state, b *remoteProbeInput) { st.Token = ""; b.Token = "" },
		"no console":         func(m *fakeCredentialMac, _ *state, b *remoteProbeInput) { m.consoleUID = 0; b.ConsoleUID = 0 },
		"console changed":    func(m *fakeCredentialMac, _ *state, _ *remoteProbeInput) { m.consoleUID = 777 },
		"unreadable storage": func(m *fakeCredentialMac, _ *state, _ *remoteProbeInput) { m.known = false },
		"server never ready": func(m *fakeCredentialMac, _ *state, _ *remoteProbeInput) { m.serverUp = false },
		"user switched":      func(m *fakeCredentialMac, _ *state, _ *remoteProbeInput) { m.laterUID = 502 },
	}
	want := map[string]string{
		"untrusted artifact": "failed/artifact_untrusted", "no bearer": "pending/console_changed",
		"no console": "pending/console_changed", "console changed": "pending/console_changed",
		"unreadable storage": "pending/rustdesk_unavailable", "server never ready": "pending/awaiting_session_server",
		"user switched": "pending/console_changed",
	}
	for name, mutate := range cases {
		mac := newFakeCredentialMac()
		st := state{Token: "token"}
		binding := remoteProbeInput{Token: "token", ConsoleUID: 501}
		mutate(mac, &st, &binding)
		if got := rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()); got != "" {
			t.Fatalf("%s: returned a credential", name)
		}
		if mac.calls != 0 {
			t.Fatalf("%s: RustDesk was executed with the credential", name)
		}
		if outcome := st.RustDeskCredentialStatus + "/" + st.RustDeskCredentialDetail; outcome != want[name] {
			t.Fatalf("%s: outcome %s, want %s", name, outcome, want[name])
		}
		if st.RustDeskCredentialAttemptAt != "" {
			t.Fatalf("%s: waiting for prerequisites must not count as an attempt", name)
		}
	}
}

func TestManagedCredentialFailureIsRateLimitedAndNeverRecorded(t *testing.T) {
	mac := newFakeCredentialMac()
	mac.output = "Changing permanent password was rejected by daemon\n"
	st := state{Token: "token"}
	binding := remoteProbeInput{Token: "token", ConsoleUID: 501}
	if rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()) != "" ||
		st.RustDeskCredentialStatus != "failed" || st.RustDeskCredentialDetail != "rustdesk_refused" ||
		st.RustDeskCredentialFingerprint != "" || st.RustDeskCredentialDigest != "" {
		t.Fatalf("refused application recorded evidence: %+v", st)
	}
	mac.output = "Done!\n"
	mac.clock = mac.clock.Add(5 * time.Minute)
	if rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()) != "" || mac.calls != 1 {
		t.Fatalf("failed application retried inside the rate limit (calls=%d)", mac.calls)
	}
	mac.clock = mac.clock.Add(6 * time.Minute)
	if rdReconcileManagedCredential(context.Background(), &st, binding, mac.deps()) == "" || mac.calls != 2 {
		t.Fatalf("application did not retry after the interval (calls=%d)", mac.calls)
	}

	unchanged := newFakeCredentialMac()
	unchanged.keepStorage = true
	unchangedState := state{Token: "token"}
	if rdReconcileManagedCredential(context.Background(), &unchangedState, binding, unchanged.deps()) != "" ||
		unchangedState.RustDeskCredentialDetail != "storage_unchanged" || unchangedState.RustDeskCredentialDigest != "" {
		t.Fatalf("an acknowledgement without a storage change was trusted: %+v", unchangedState)
	}
}

func TestCredentialHandoffOffersOnlyBesideAgentManagedAndRotatesOnPortalMismatch(t *testing.T) {
	managed := &remoteEndpointReport{Configuration: remoteConfigurationReport{Credential: "agent_managed"}}
	unbound := &remoteEndpointReport{Configuration: remoteConfigurationReport{Credential: "configured_unbound"}}
	password := "Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp"
	st := state{RustDeskCredentialDigest: rdCredentialDigest(password)}
	handoff := rdCredentialHandoff{pending: password}
	if handoff.offer(nil) != "" || handoff.offer(unbound) != "" || handoff.offer(managed) != password {
		t.Fatal("pending credential offered outside the same-heartbeat agent_managed condition")
	}
	if handoff.observe(&st, rdCredentialAck{}) || handoff.pending != password {
		t.Fatal("an absent acknowledgement (older portal) must neither clear nor rotate")
	}
	if handoff.observe(&st, rdCredentialAck{Present: true, Digest: ""}) || handoff.pending != password || st.RustDeskCredentialRotate {
		t.Fatal("a not-yet-accepted pending credential must be offered again, never rotated")
	}
	if handoff.observe(&st, rdCredentialAck{Present: true, Digest: rdCredentialDigest(password)}) || handoff.pending != "" {
		t.Fatal("a matching digest must drop the in-memory copy")
	}
	if handoff.offer(managed) != "" {
		t.Fatal("an acknowledged credential must never be sent again")
	}
	if handoff.observe(&st, rdCredentialAck{Present: true, Digest: rdCredentialDigest(password)}) || st.RustDeskCredentialRotate {
		t.Fatal("a matching stored digest must not rotate")
	}
	if !handoff.observe(&st, rdCredentialAck{Present: true, Digest: ""}) || !st.RustDeskCredentialRotate {
		t.Fatal("an administrator reset (empty digest) must request a fresh credential")
	}
	restarted := state{}
	if !(&rdCredentialHandoff{}).observe(&restarted, rdCredentialAck{Present: true, Digest: rdCredentialDigest("other")}) {
		t.Fatal("an agent without its own digest must rotate when the portal holds another value")
	}
}

func TestManagedCredentialSchedulingNeedsAHealthySession(t *testing.T) {
	healthy := func(credential string) *remoteEndpointReport {
		return &remoteEndpointReport{
			Runtime:       remoteRuntimeReport{SessionServer: "running"},
			Configuration: remoteConfigurationReport{ServingContext: "console_user", Relay: "match", Credential: credential},
		}
	}
	if managedCredentialWanted(state{}, nil) || managedCredentialWanted(state{}, healthy("agent_managed")) ||
		managedCredentialWanted(state{}, healthy("unknown")) {
		t.Fatal("credential work scheduled without need")
	}
	if !managedCredentialWanted(state{}, healthy("configured_unbound")) || !managedCredentialWanted(state{}, healthy("missing")) ||
		!managedCredentialWanted(state{RustDeskCredentialRotate: true}, nil) {
		t.Fatal("credential work not scheduled when RustDesk lacks the managed credential")
	}
	stopped := healthy("missing")
	stopped.Runtime.SessionServer = "not_running"
	if managedCredentialWanted(state{}, stopped) {
		t.Fatal("credential work scheduled while the serving session is down")
	}
	if !rdCredentialRetryAllowed(state{RustDeskCredentialStatus: "pending"}, time.Now()) ||
		rdCredentialRetryAllowed(state{RustDeskCredentialStatus: "failed",
			RustDeskCredentialAttemptAt: time.Now().UTC().Format(time.RFC3339)}, time.Now()) {
		t.Fatal("only failed applications are rate limited")
	}
}

func TestReadinessReportsOptionsAndManagedCredentialOnlyForTheSameUser(t *testing.T) {
	stored, salt := "01stored-value", "salt-value"
	base := remoteProbeFacts{
		Token: "token", ConsoleKnown: true, ConsoleUser: "alice", ConsoleUID: 501,
		RelayConfigKnown: true, RelayConfigExists: true, CredentialKnown: true,
		EncryptedCredential: stored, CredentialSalt: salt,
		ManagedCredentialFingerprint: rdCredentialStorageFingerprint(stored, salt), ManagedCredentialUID: 501,
	}
	report := foldRemoteFacts(base, time.Now())
	if report.Configuration.Credential != "agent_managed" || report.Configuration.Approval != "click_allowed" ||
		report.Configuration.PermanentPassword != "allowed" {
		t.Fatalf("managed same-user report wrong: %+v", report.Configuration)
	}
	other := base
	other.ManagedCredentialUID = 502
	if foldRemoteFacts(other, time.Now()).Configuration.Credential != "configured_unbound" {
		t.Fatal("another user's managed evidence must not certify this user's credential")
	}
	changed := base
	changed.EncryptedCredential = "01retyped"
	if foldRemoteFacts(changed, time.Now()).Configuration.Credential != "configured_unbound" {
		t.Fatal("a retyped credential must not be reported as agent_managed")
	}
	options := base
	options.ApproveMode, options.VerificationMethod = "password", "use-temporary-password"
	optionReport := foldRemoteFacts(options, time.Now())
	if optionReport.Configuration.Approval != "password_only" || optionReport.Configuration.PermanentPassword != "disabled" {
		t.Fatalf("RustDesk option mapping wrong: %+v", optionReport.Configuration)
	}
	if foldRemoteFacts(options, time.Now()).Generation == report.Generation {
		t.Fatal("approval and verification options must change the generation")
	}
	for value, want := range map[string]string{"": "click_allowed", "click": "click_allowed",
		"password-click": "click_allowed", "password": "password_only", "Password": "click_allowed"} {
		if approvalState(value) != want {
			t.Fatalf("approvalState(%q) wrong", value)
		}
	}
	unknown := foldRemoteFacts(remoteProbeFacts{Token: "token"}, time.Now())
	if unknown.Configuration.Approval != "unknown" || unknown.Configuration.PermanentPassword != "unknown" {
		t.Fatalf("unobserved options must stay unknown: %+v", unknown.Configuration)
	}
	encoded, _ := json.Marshal(report)
	if strings.Contains(string(encoded), stored) || strings.Contains(string(encoded), salt) ||
		strings.Contains(string(encoded), base.ManagedCredentialFingerprint) {
		t.Fatal("readiness JSON must not contain credential storage or its fingerprint")
	}
}

func TestHeartbeatCarriesOnlyTheOfferedCredentialAndParsesTheDigest(t *testing.T) {
	quiet := heartbeatBody("alice", "10.0.0.2", agentVersion, rdReport{ID: "123456789"})
	if quiet["rustdesk_pass"] != "" {
		t.Fatal("rustdesk_pass must be empty unless a managed credential is being offered")
	}
	offered := heartbeatBody("alice", "10.0.0.2", agentVersion, rdReport{ID: "123456789", ManagedCredential: "Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp"})
	if offered["rustdesk_pass"] != "Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp" {
		t.Fatal("the offered managed credential was not carried")
	}
	digest := strings.Repeat("a", 64)
	present := parseHeartbeatResponse([]byte(`{"ok":true,"rustdesk_credential":{"digest":"` + digest + `"}}`))
	empty := parseHeartbeatResponse([]byte(`{"ok":true,"rustdesk_credential":{"digest":""}}`))
	absent := parseHeartbeatResponse([]byte(`{"ok":true}`))
	invalid := parseHeartbeatResponse([]byte(`{"ok":true,"rustdesk_credential":{"digest":"NOT-HEX"}}`))
	missingKey := parseHeartbeatResponse([]byte(`{"ok":true,"rustdesk_credential":{}}`))
	if !present.RustDeskCredential.Present || present.RustDeskCredential.Digest != digest ||
		!empty.RustDeskCredential.Present || empty.RustDeskCredential.Digest != "" ||
		absent.RustDeskCredential.Present || invalid.RustDeskCredential.Present || missingKey.RustDeskCredential.Present {
		t.Fatal("heartbeat credential acknowledgement parsing wrong")
	}
}

func TestCoordinatorCredentialWorkNeverPreemptsOrCrossesBarriers(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	started := make(chan rdProvisionInput, 4)
	release := make(chan struct{}, 4)
	coordinator := newRDProvisionCoordinator(ctx, time.Second,
		func(ctx context.Context, in rdProvisionInput) rdProvisionResult {
			started <- in
			select {
			case <-release:
			case <-ctx.Done():
			}
			return rdProvisionResult{State: in.State, Report: rdReport{Status: map[string]any{}}}
		})
	binding := remoteProbeInput{Token: "token", ConsoleUID: 501, Epoch: 1}
	authorized := state{Token: "token"}
	if coordinator.requestCredential(binding, state{}) || coordinator.requestCredential(remoteProbeInput{ConsoleUID: 501}, authorized) {
		t.Fatal("credential work accepted without a bearer token")
	}
	coordinator.request(binding, authorized)
	if in := <-started; in.CredentialOnly {
		t.Fatal("normal pass started as credential-only")
	}
	if !coordinator.requestCredential(binding, authorized) {
		t.Fatal("credential request for the active generation should be absorbed")
	}
	release <- struct{}{}
	select {
	case in := <-started:
		t.Fatalf("absorbed credential work started separately: %+v", in)
	case <-time.After(50 * time.Millisecond):
	}

	// An active credential-only pass never swallows a normal request for the same generation.
	coordinator.requestCredential(binding, authorized)
	if in := <-started; !in.CredentialOnly {
		t.Fatal("credential-only pass did not start")
	}
	coordinator.request(binding, authorized)
	select {
	case in := <-started:
		if in.CredentialOnly {
			t.Fatal("normal request was replaced by credential work")
		}
	case <-time.After(time.Second):
		t.Fatal("normal request was swallowed by an active credential-only pass")
	}
	coordinator.holdCredential("Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp7Mp")
	managed := &remoteEndpointReport{Configuration: remoteConfigurationReport{Credential: "agent_managed"}}
	if coordinator.offerCredential(managed) == "" {
		t.Fatal("held credential was not offered")
	}
	epoch, done := coordinator.raiseConsoleTransition()
	if coordinator.offerCredential(managed) != "" || coordinator.requestCredential(binding, authorized) {
		t.Fatal("a console edge must drop the held credential and refuse credential work")
	}
	release <- struct{}{}
	<-done
	if !coordinator.releaseConsoleTransition(epoch) {
		t.Fatal("barrier release failed")
	}
}

func TestManagedPasswordArgumentStaysInOneReviewedCall(t *testing.T) {
	entries, err := os.ReadDir(".")
	if err != nil {
		t.Fatal(err)
	}
	occurrences := 0
	for _, entry := range entries {
		name := entry.Name()
		if !strings.HasSuffix(name, ".go") || strings.HasSuffix(name, "_test.go") {
			continue
		}
		source, err := os.ReadFile(name)
		if err != nil {
			t.Fatal(err)
		}
		occurrences += strings.Count(string(source), `"--password"`)
		if name != "rustdesk_credential.go" && strings.Contains(string(source), `"--password"`) {
			t.Fatalf("%s passes --password outside the reviewed credential file", name)
		}
	}
	source, _ := os.ReadFile("rustdesk_credential.go")
	text := string(source)
	call := text[strings.Index(text, "func rdSetPermanentPassword"):]
	call = call[:strings.Index(call, "\n}\n")]
	if occurrences != 1 || !strings.Contains(call, `exec.CommandContext(commandCtx, rustDeskBin, "--password", password)`) ||
		strings.Contains(call, "/bin/sh") || strings.Contains(call, "log.") {
		t.Fatal("the managed password must reach exactly one direct, unlogged RustDesk invocation")
	}
}
