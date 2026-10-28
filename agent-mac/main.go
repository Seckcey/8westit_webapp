// Command milepost-agent is the Milepost macOS endpoint agent. It enrolls, heartbeats, uploads
// inventory/telemetry, executes capability-gated native jobs, provisions a reviewed RustDesk build,
// and reports bounded Remote In readiness. The resident process runs as a root LaunchDaemon.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"
)

// agentVersion is reported to the portal (agents.agent_version, <=32 chars). Bump on release.
const agentVersion = "0.6.1"

const (
	inventoryInterval   = 30 * time.Minute
	rdProvisionTimeout  = 5 * time.Minute
	consoleWatchCadence = 1 * time.Second
)

func main() {
	// Hidden user read/write modes run only after dropping to the console UID/GID. Root-only uninstall
	// helpers parse/scrub bounded ownership state. Handle all before normal config/enrollment startup.
	if len(os.Args) == 3 && os.Args[1] == "--internal-rustdesk-user-write" {
		if err := rdInternalUserWrite(os.Args[2], os.Stdin); err != nil {
			fmt.Fprintln(os.Stderr, "RustDesk user configuration write failed")
			os.Exit(1)
		}
		return
	}
	if len(os.Args) == 3 && os.Args[1] == "--internal-rustdesk-user-read" {
		if err := rdInternalUserRead(os.Args[2], os.Stdout); err != nil {
			if errors.Is(err, os.ErrNotExist) {
				os.Exit(3)
			}
			fmt.Fprintln(os.Stderr, "RustDesk user configuration read failed")
			os.Exit(1)
		}
		return
	}
	if len(os.Args) >= 2 && os.Args[1] == "--internal-rustdesk-scrub-access" {
		if err := rdInternalAccessScrub(os.Args[2:]); err != nil {
			fmt.Fprintln(os.Stderr, "RustDesk remote-access cleanup failed")
			os.Exit(1)
		}
		return
	}
	if len(os.Args) == 2 && os.Args[1] == "--internal-rustdesk-managed-uids" {
		if err := rdInternalManagedUIDs(os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, "RustDesk managed-session evidence read failed")
			os.Exit(1)
		}
		return
	}
	if len(os.Args) == 2 && os.Args[1] == "--internal-update-watchdog" {
		log.SetFlags(log.LstdFlags | log.LUTC)
		log.SetPrefix("milepost-update-watchdog: ")
		if os.Geteuid() != 0 || runUpdateWatchdog() != nil {
			fmt.Fprintln(os.Stderr, "Milepost update recovery watchdog failed")
			os.Exit(1)
		}
		return
	}

	once := flag.Bool("once", false, "run one heartbeat-first provisioning and verification cycle, then exit")
	showVer := flag.Bool("version", false, "print the agent version and exit")
	flag.Parse()
	if *showVer {
		fmt.Println("milepost-agent (macOS) " + agentVersion)
		return
	}

	log.SetFlags(log.LstdFlags | log.LUTC)
	log.SetPrefix("milepost-agent: ")
	instanceLock, err := acquireAgentInstanceLock()
	if err != nil {
		log.Fatalf("instance lock: %v", err)
	}
	defer instanceLock.Close()
	cfg, err := loadConfig()
	if err != nil {
		log.Fatalf("config: %v (is the agent installed? see agent-mac/README.md)", err)
	}
	cli := newClient(cfg.PortalURL)
	st, err := loadState()
	if err != nil {
		log.Fatalf("state: %v", err)
	}
	if migrated, changed := retireLegacyRustDeskCredential(st); changed {
		// Mac 0.3.0 retires the historical plaintext-at-rest password before any network call.
		st = migrated
		if err := saveState(st); err != nil {
			log.Fatalf("legacy RustDesk credential removal could not be persisted: %v", err)
		}
	}
	// Enrollment is network I/O and can consume the full client timeout. Close any persisted
	// endpoint whose authorization/session evidence is not safe before that call, including a
	// token-empty restart and a corrupt ledger with a separately bounded active-UID set.
	if err := preNetworkEndpointClosure(&st, currentConsoleSession(), rdRunContext); err != nil {
		if !errors.Is(err, errRustDeskClosureUnproven) {
			log.Fatalf("pre-network RustDesk closure: %v", err)
		}
		// RustDesk stays off: every later provisioning pass proves each previous session stopped
		// before it starts anything. Exiting would take the whole Mac offline, not just RustDesk.
		log.Printf("pre-network RustDesk closure: %v - RustDesk stays off; the agent keeps reporting", err)
	}
	if st, err = ensureEnrolled(cli, cfg, st); err != nil {
		if *once {
			log.Fatalf("enroll: %v", err)
		}
		log.Printf("enroll failed: %v - will retry", err)
	}
	if *once {
		if err := runOnce(cli, cfg, &st); err != nil {
			log.Printf("one-shot verification incomplete: %v", err)
			os.Exit(1)
		}
		return
	}
	runLoop(cli, cfg, st)
}

func retireLegacyRustDeskCredential(st state) (state, bool) {
	changed := false
	if st.RustDeskPass != "" {
		st.RustDeskPass = ""
		changed = true
	}
	uidChanged, err := addRustDeskManagedUID(&st, 0)
	if err == nil && uidChanged {
		changed = true
	}
	return st, changed
}

// ensureEnrolled acquires and persists a bearer token. The UUID is saved even when enrollment fails
// so retries reattach the same portal row rather than orphaning devices.
func ensureEnrolled(cli *client, cfg config, st state) (state, error) {
	if st.Token != "" {
		cli.setToken(st.Token)
		return st, nil
	}
	if cfg.EnrollmentKey == "" {
		return st, fmt.Errorf("no token and no enrollment_key in config.json")
	}
	if !validUUID(st.AgentUID) {
		uid, err := newUUIDv4()
		if err != nil {
			return st, err
		}
		st.AgentUID = uid
	}
	resp, err := cli.enroll(cfg.EnrollmentKey, st.AgentUID, hostname(), "macOS", productVersion(), agentVersion)
	if err != nil {
		_ = saveState(st)
		return st, err
	}
	st.Token = resp.Token
	st.RelayHost = resp.RustDesk.RelayHost
	st.RelayKey = resp.RustDesk.RelayKey
	if err := saveState(st); err != nil {
		return st, fmt.Errorf("saving token: %w", err)
	}
	cli.setToken(st.Token)
	log.Printf("enrolled (uid=%s)", st.AgentUID)
	return st, nil
}

// remoteInputTracker gives every token/relay transition an in-process epoch. The epoch closes the
// A -> B -> A race: a late worker result for the first A cannot be accepted as the later A.
type remoteInputTracker struct {
	initialized         bool
	epoch               uint64
	last                remoteProbeInput
	lastConsoleUID      int
	lastConsoleUser     string
	lastSupervisorEpoch uint64
}

func (t *remoteInputTracker) update(st state) remoteProbeInput {
	next, _, _ := t.updateForConsole(st, t.lastConsoleUID)
	return next
}

// updateForConsole advances the private input epoch when the serving login context changes, even
// when portal policy is unchanged. No username is stored in the worker binding or serialized in
// the readiness envelope.
func (t *remoteInputTracker) updateForConsole(st state, consoleUID int) (remoteProbeInput, bool, bool) {
	if consoleUID <= 0 {
		consoleUID = 0
	}
	next := remoteProbeInput{Token: st.Token, RelayHost: st.RelayHost, RelayKey: st.RelayKey, ConsoleUID: consoleUID,
		CredentialFingerprint: st.RustDeskCredentialFingerprint, CredentialUID: st.RustDeskCredentialUID}
	consoleChanged := t.initialized && consoleUID != t.lastConsoleUID
	changed := !t.initialized || next.Token != t.last.Token || next.RelayHost != t.last.RelayHost ||
		next.RelayKey != t.last.RelayKey || consoleUID != t.lastConsoleUID
	if changed {
		t.epoch++
		t.initialized = true
	}
	next.Epoch = t.epoch
	t.last = next
	t.lastConsoleUID = consoleUID
	return next, changed, consoleChanged
}

// updateForSession also treats a different nonempty account marker at the same UID as a fresh
// serving generation. The marker stays process-private and is never copied into remoteProbeInput or
// readiness JSON; this closes UID-reuse/login-session transitions without reporting a username.
func (t *remoteInputTracker) updateForSession(st state, console consoleSession) (remoteProbeInput, bool, bool) {
	priorUID := t.lastConsoleUID
	priorUser := t.lastConsoleUser
	next, changed, consoleChanged := t.updateForConsole(st, console.UID)
	user := console.User
	if console.UID <= 0 {
		user = ""
	}
	if priorUID == console.UID && console.UID > 0 && priorUser != "" && user != priorUser {
		t.epoch++
		next.Epoch = t.epoch
		t.last = next
		changed = true
		consoleChanged = true
	}
	t.lastConsoleUser = user
	return next, changed, consoleChanged
}

func (t *remoteInputTracker) updateForSupervisedSession(st state, console consoleSession,
	supervisorEpoch uint64) (remoteProbeInput, bool, bool) {
	next, changed, consoleChanged := t.updateForSession(st, console)
	if supervisorEpoch > t.lastSupervisorEpoch {
		t.lastSupervisorEpoch = supervisorEpoch
		if !consoleChanged {
			t.epoch++
			next.Epoch = t.epoch
			t.last = next
		}
		changed = true
		consoleChanged = true
	}
	return next, changed, consoleChanged
}

// applyRelayRotation distinguishes absent fields from present empty strings. Empty is an intentional
// clear and is persisted; invalid non-empty policy is also persisted, then provisioning fails closed.
func applyRelayRotation(st *state, rotation relayRotation) bool {
	changed := false
	if rotation.HostPresent {
		host := rotation.Host
		if st.RelayHost != host {
			st.RelayHost = host
			changed = true
		}
	}
	if rotation.KeyPresent {
		key := rotation.Key
		if st.RelayKey != key {
			st.RelayKey = key
			changed = true
		}
	}
	return changed
}

// sendBlockedRemoteTransition overwrites server-side readiness after a relay/token transition. The
// heartbeat endpoint intentionally preserves absent values, so cache invalidation alone is not a
// fail-closed signal. The small cap handles a bounded A -> B -> A response sequence without allowing
// a misbehaving server to hold the agent in an unbounded loop.
func sendBlockedRemoteTransition(cli *client, st *state, rd rdReport, console consoleSession,
	tracker *remoteInputTracker, probe *remoteProbeCache, current remoteProbeInput) remoteProbeInput {
	for attempt := 0; attempt < 3; attempt++ {
		transition := transitioningRemoteEndpoint(current, time.Now())
		probe.publishForInput(current, transition)
		status, response, err := cli.heartbeat(console.User, primaryLocalIP(), agentVersion,
			reportWithRemote(rd, &transition))
		if err != nil || status != http.StatusOK {
			log.Printf("readiness-transition heartbeat: status=%d err=%v", status, err)
			return current
		}
		if !applyRelayRotation(st, response.RustDesk) {
			return current
		}
		if saveErr := saveState(*st); saveErr != nil {
			log.Printf("relay rotation save: %v", saveErr)
		}
		current = tracker.update(*st)
		probe.updateInput(current)
	}
	return current
}

type rdProvisionInput struct {
	Binding remoteProbeInput
	State   state
	Disable bool
	// CredentialOnly reconciles the managed unattended password against the already running serving
	// session without stopping, rewriting, or restarting RustDesk. Normal passes reconcile it too.
	CredentialOnly bool
}

type rdProvisionResult struct {
	Binding  remoteProbeInput
	State    state
	Report   rdReport
	TimedOut bool
	// AppliedCredential is a password RustDesk just accepted. It lives only in process memory until the
	// portal acknowledges its digest; it is never persisted or logged.
	AppliedCredential string
	// CredentialOnly results carry no new artifact observation; the current version report is kept.
	CredentialOnly bool
}

type rdProvisionFunc func(context.Context, rdProvisionInput) rdProvisionResult

// rdProvisionCoordinator serializes heavyweight provisioning away from heartbeat. Normal work may
// be superseded, but an authorization-closing disable is a non-overwriteable barrier: any fresh
// provisioning request waits until that verified-absence pass has completed.
type rdProvisionCoordinator struct {
	ctx       context.Context
	timeout   time.Duration
	provision rdProvisionFunc
	cleanup   rdCommandRunner
	results   chan rdProvisionResult

	mu                   sync.Mutex
	running              bool
	active               remoteProbeInput
	activeDisable        bool
	activeCredentialOnly bool
	activeDone           chan struct{}
	cancelActive         context.CancelFunc
	pendingDisable       *rdProvisionInput
	pendingNormal        *rdProvisionInput
	// Lowest priority: queued only behind no other work and subsumed by any normal pass.
	pendingCredential *rdProvisionInput
	// The only in-memory copy of a freshly applied managed password, until the portal echoes it.
	credential rdCredentialHandoff
	// A console transition is a persistent authorization barrier, not an edge-triggered
	// cancellation. The supervisor advances this private epoch before doing any local cleanup.
	// Normal work is discarded until the main loop acknowledges the exact latest epoch after a
	// final absence proof; an older A -> B event therefore cannot reopen a newer B -> A boundary.
	consoleBarrierEpoch  uint64
	consoleBarrierActive bool
}

func newRDProvisionCoordinator(ctx context.Context, timeout time.Duration, provision rdProvisionFunc) *rdProvisionCoordinator {
	if timeout <= 0 {
		timeout = rdProvisionTimeout
	}
	if provision == nil {
		provision = runRDProvision
	}
	return &rdProvisionCoordinator{
		ctx: ctx, timeout: timeout, provision: provision, cleanup: rdRunContext,
		results: make(chan rdProvisionResult, 1),
	}
}

func (c *rdProvisionCoordinator) request(binding remoteProbeInput, st state) bool {
	return c.requestMode(binding, st, false)
}

func (c *rdProvisionCoordinator) requestDisable(binding remoteProbeInput, st state) bool {
	return c.requestMode(binding, st, true)
}

func (c *rdProvisionCoordinator) requestMode(binding remoteProbeInput, st state, disable bool) bool {
	in := rdProvisionInput{Binding: binding, State: st, Disable: disable}
	c.mu.Lock()
	defer c.mu.Unlock()
	if !disable && (binding.Token == "" || st.Token == "") {
		// A relay policy without a current portal bearer is not authorization. Never retain or
		// execute normal work after failed enrollment/re-enrollment, including a later startup or
		// network-error reconciliation tick. Disable requests remain permitted.
		return false
	}
	if !disable && c.consoleBarrierActive {
		// Never retain a normal request observed on the far side of a console edge. Its binding may
		// describe the prior user even when it arrives after the supervisor's first local stop.
		return false
	}
	if c.running {
		if c.active == binding && c.activeDisable == disable && !c.activeCredentialOnly {
			return true
		}
		// Policy/revocation supersession cancels an old normal side-effecting context, not just its
		// eventual report. The newest request still waits for serialized worker exit before start.
		// A disable transition is an authorization closure and must run through verified absence.
		// Fresh normal work waits behind it; only an older normal provisioning pass is cancellable.
		copy := in
		if disable {
			// Anything queued before an authorization-closing disable belongs to the old policy
			// generation. A later successfully enrolled request may enqueue a new normal explicitly.
			c.pendingNormal = nil
			c.pendingCredential = nil
			c.pendingDisable = &copy
			if !c.activeDisable && c.cancelActive != nil {
				c.cancelActive()
			}
		} else {
			c.pendingNormal = &copy
			c.pendingCredential = nil
			// A normal policy change may supersede only another normal pass. It never
			// cancels or replaces an active/pending revocation barrier.
			if !c.activeDisable && c.pendingDisable == nil && c.cancelActive != nil {
				c.cancelActive()
			}
		}
		return true
	}
	c.startLocked(in)
	return true
}

// requestCredential queues credential-only reconciliation. It never cancels other work, never crosses
// a console barrier or a missing bearer, and is absorbed by any active or pending normal pass.
func (c *rdProvisionCoordinator) requestCredential(binding remoteProbeInput, st state) bool {
	in := rdProvisionInput{Binding: binding, State: st, CredentialOnly: true}
	c.mu.Lock()
	defer c.mu.Unlock()
	if binding.Token == "" || st.Token == "" || c.consoleBarrierActive {
		return false
	}
	if c.running {
		if c.active == binding && !c.activeDisable {
			return true
		}
		if c.pendingDisable == nil && c.pendingNormal == nil {
			copy := in
			c.pendingCredential = &copy
		}
		return true
	}
	c.startLocked(in)
	return true
}

func (c *rdProvisionCoordinator) startLocked(in rdProvisionInput) {
	c.running = true
	c.active = in.Binding
	c.activeDisable = in.Disable
	c.activeCredentialOnly = in.CredentialOnly
	done := make(chan struct{})
	c.activeDone = done
	workCtx, cancel := context.WithTimeout(c.ctx, c.timeout)
	c.cancelActive = cancel
	go func(workCtx context.Context, cancel context.CancelFunc) {
		result := c.provision(workCtx, in)
		result.Binding = in.Binding
		result.TimedOut = workCtx.Err() == context.DeadlineExceeded
		cancel()

		select {
		case c.results <- result:
		default:
			select {
			case <-c.results:
			default:
			}
			select {
			case c.results <- result:
			default:
			}
		}
		close(done)

		c.mu.Lock()
		c.cancelActive = nil
		if c.pendingDisable != nil {
			next := *c.pendingDisable
			c.pendingDisable = nil
			c.startLocked(next)
		} else if c.pendingNormal != nil && !c.consoleBarrierActive {
			next := *c.pendingNormal
			c.pendingNormal = nil
			c.pendingCredential = nil
			c.startLocked(next)
		} else if c.pendingCredential != nil && !c.consoleBarrierActive {
			next := *c.pendingCredential
			c.pendingCredential = nil
			c.startLocked(next)
		} else {
			// A barrier discards, rather than defers, any stale normal generation. The exact event
			// handler queues a fresh binding only after its epoch-specific absence proof is accepted.
			c.pendingNormal = nil
			c.pendingCredential = nil
			c.running = false
			c.active = remoteProbeInput{}
			c.activeDisable = false
			c.activeCredentialOnly = false
			c.activeDone = nil
		}
		c.mu.Unlock()
	}(workCtx, cancel)
}

// raiseConsoleTransition atomically erects a persistent normal-work barrier, discards queued work
// for the prior console generation, and cancels an active normal pass. The returned epoch may be
// released only after the matching latest transition has completed its final absence proof. The
// returned channel closes when the worker active at the edge has exited.
func (c *rdProvisionCoordinator) raiseConsoleTransition() (uint64, <-chan struct{}) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.consoleBarrierEpoch++
	c.consoleBarrierActive = true
	c.pendingNormal = nil
	c.pendingCredential = nil
	c.credential.pending = ""
	if !c.running {
		done := make(chan struct{})
		close(done)
		return c.consoleBarrierEpoch, done
	}
	if !c.activeDisable && c.cancelActive != nil {
		c.cancelActive()
	}
	return c.consoleBarrierEpoch, c.activeDone
}

// holdCredential keeps a freshly applied password for the heartbeat handoff. A console edge drops it:
// it belonged to the previous serving user and the agent rotates for the new one.
func (c *rdProvisionCoordinator) holdCredential(password string) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if !c.consoleBarrierActive {
		c.credential.pending = password
	}
}

func (c *rdProvisionCoordinator) offerCredential(remote *remoteEndpointReport) string {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.consoleBarrierActive {
		return ""
	}
	return c.credential.offer(remote)
}

func (c *rdProvisionCoordinator) observeCredentialAck(st *state, ack rdCredentialAck) bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.credential.observe(st, ack)
}

// managedCredentialWanted is pure scheduling: rotate on request, or when the healthy serving session's
// RustDesk no longer holds the credential this agent applied.
func managedCredentialWanted(st state, remote *remoteEndpointReport) bool {
	if st.RustDeskCredentialRotate {
		return true
	}
	return remote != nil && remote.Runtime.SessionServer == "running" &&
		remote.Configuration.ServingContext == "console_user" &&
		remote.Configuration.Relay == "match" &&
		(remote.Configuration.Credential == "configured_unbound" || remote.Configuration.Credential == "missing")
}

// releaseConsoleTransition accepts only the current barrier epoch. A stale completion is harmless:
// the barrier stays closed and a later event must prove absence for the newer epoch.
func (c *rdProvisionCoordinator) releaseConsoleTransition(epoch uint64) bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	if !c.consoleBarrierActive || epoch == 0 || epoch != c.consoleBarrierEpoch {
		return false
	}
	c.consoleBarrierActive = false
	return true
}

func (c *rdProvisionCoordinator) takeResult() (rdProvisionResult, bool) {
	select {
	case result := <-c.results:
		return result, true
	default:
		return rdProvisionResult{}, false
	}
}

func runRDProvision(ctx context.Context, in rdProvisionInput) rdProvisionResult {
	stCopy := in.State
	if in.Disable {
		report := rdDisableOwnedEndpoint(ctx, &stCopy, rdRunContext, "portal_token_revoked")
		return rdProvisionResult{Binding: in.Binding, State: stCopy, Report: report}
	}
	if in.Binding.Token == "" || stCopy.Token == "" {
		report := rdDisableOwnedEndpoint(ctx, &stCopy, rdRunContext, "authorization_unavailable")
		return rdProvisionResult{Binding: in.Binding, State: stCopy, Report: report}
	}
	p := &rdProvisioner{
		relayHost: stCopy.RelayHost, relayKey: stCopy.RelayKey, expectedConsoleUID: in.Binding.ConsoleUID, st: &stCopy,
	}
	if in.CredentialOnly {
		// No stop, config write, bootstrap, or restart: an active remote session continues.
		p.defaults()
		applied := rdReconcileManagedCredential(ctx, &stCopy, in.Binding, rdCredentialDeps{})
		return rdProvisionResult{Binding: in.Binding, State: stCopy, Report: rdReport{Status: p.statusBlob()},
			AppliedCredential: applied, CredentialOnly: true}
	}
	report := p.ensure(ctx)
	applied := ""
	if stCopy.RustDeskProvisionStatus == "ok" {
		applied = rdReconcileManagedCredential(ctx, &stCopy, in.Binding, rdCredentialDeps{})
		report.Status = p.statusBlob()
	}
	return rdProvisionResult{Binding: in.Binding, State: stCopy, Report: report, AppliedCredential: applied}
}

func applyProvisionResult(current remoteProbeInput, st *state, rd *rdReport, result rdProvisionResult) bool {
	if result.Binding != current {
		return false
	}
	st.RustDeskProvisionStatus = result.State.RustDeskProvisionStatus
	st.RustDeskProvisionDetail = result.State.RustDeskProvisionDetail
	st.RustDeskProvisionAt = result.State.RustDeskProvisionAt
	st.RustDeskManagedUID = 0
	st.RustDeskManagedUIDs = append([]int(nil), result.State.RustDeskManagedUIDs...)
	st.RustDeskActiveUIDs = append([]int(nil), result.State.RustDeskActiveUIDs...)
	st.RustDeskUIDLedger = result.State.RustDeskUIDLedger
	st.RustDeskCredentialUID = result.State.RustDeskCredentialUID
	st.RustDeskCredentialFingerprint = result.State.RustDeskCredentialFingerprint
	st.RustDeskCredentialDigest = result.State.RustDeskCredentialDigest
	st.RustDeskCredentialAppliedAt = result.State.RustDeskCredentialAppliedAt
	st.RustDeskCredentialAttemptAt = result.State.RustDeskCredentialAttemptAt
	st.RustDeskCredentialStatus = result.State.RustDeskCredentialStatus
	st.RustDeskCredentialDetail = result.State.RustDeskCredentialDetail
	st.RustDeskCredentialAt = result.State.RustDeskCredentialAt
	if result.AppliedCredential != "" {
		st.RustDeskCredentialRotate = false
	}
	if result.CredentialOnly {
		result.Report.Version = rd.Version
	}
	*rd = result.Report
	return true
}

func requestProvisionWithRecordedUID(st *state, current remoteProbeInput, provision *rdProvisionCoordinator) bool {
	if current.Token == "" || st.Token == "" {
		// Persistent fail-closed scheduling guard. A 401/failing enrollment retains relay policy for
		// future recovery, but that policy alone must never reopen the local endpoint.
		provision.requestDisable(current, *st)
		return false
	}
	changed, err := addRustDeskActiveUID(st, current.ConsoleUID)
	if err != nil {
		log.Printf("RustDesk managed-session ledger: %v", err)
		// Raw bounded active evidence may still be sufficient to reduce execution. A corrupt
		// ownership relation must queue the priority disable path and must never fall through to a
		// normal start request.
		provision.requestDisable(current, *st)
		return false
	}
	if changed {
		if err := saveState(*st); err != nil {
			log.Printf("RustDesk managed-session ledger save: %v", err)
			return false
		}
	}
	return provision.request(current, *st)
}

func requestDisableWithRecordedUID(st *state, current remoteProbeInput, provision *rdProvisionCoordinator) bool {
	// Revocation owns only UIDs already recorded by a successful provisioning intent. Never infer
	// cleanup ownership from whichever unrelated user happens to be at the console during a 401.
	changed, err := migrateRustDeskUIDLedger(st)
	if err != nil {
		log.Printf("RustDesk managed-session ledger: %v", err)
		provision.requestDisable(current, *st)
		return false
	}
	saved := true
	if changed {
		if err := saveState(*st); err != nil {
			// Revocation cleanup still reduces execution even if durability is degraded. The worker
			// receives the in-memory UID evidence and never starts a new endpoint.
			log.Printf("RustDesk revocation ledger save: %v", err)
			saved = false
		}
	}
	provision.requestDisable(current, *st)
	return saved
}

func runLoop(cli *client, cfg config, st state) {
	heartbeatCadence := 60 * time.Second
	log.Printf("started (version %s, portal %s, heartbeat %s)", agentVersion, cfg.PortalURL, heartbeatCadence)
	ticker := time.NewTicker(heartbeatCadence)
	defer ticker.Stop()
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	tracker := &remoteInputTracker{}
	probe := &remoteProbeCache{}
	initialConsole := currentConsoleSession()
	startupReady := closeStartupActiveMismatch(&st, initialConsole, rdRunContext)
	initialInput, _, _ := tracker.updateForConsole(st, initialConsole.UID)
	probe.updateInput(initialInput)
	// A process restart has no trustworthy in-memory console generation. Publish an explicit blocked
	// envelope before the first heartbeat so the portal cannot preserve a prior user's ready receipt
	// while the initial same-observation probe is still running.
	probe.publishForInput(initialInput, transitioningRemoteEndpoint(initialInput, time.Now()))
	go probe.run(ctx, heartbeatCadence, collectRemoteEndpoint)
	provision := newRDProvisionCoordinator(ctx, rdProvisionTimeout, nil)
	supervisor := newConsoleSupervisor(ctx, initialConsole, consoleWatchCadence, currentConsoleSession,
		provision, rdRunContext, st)
	go supervisor.run()

	// The optional Westy Companion broker binds before the first heartbeat so that heartbeat can
	// already advertise it. Its failure never blocks presence, provisioning, or native work.
	startWestyBroker(ctx, cli, cfg.PortalURL, probe)

	rd := rdReport{Status: map[string]any{}}
	if !startupReady {
		// The first heartbeat already says why RustDesk is off, with the closure's fixed reason.
		rd = rdStateReport(&st)
	}
	runCycleForSupervisorEpoch(cli, cfg, &st, initialConsole, true, &rd, true,
		tracker, probe, provision, 0, startupReady)
	// Start only after the first heartbeat advertises the native capability set. Slow endpoint work
	// and result retries remain independent of presence and the console-session safety supervisor.
	go newNativeJobManager(cli).run(ctx)
	go runNativeTelemetryLoop(ctx, cli)
	lastInventory := time.Now()
	for {
		select {
		case <-ctx.Done():
			return
		case <-supervisor.notify:
			event := supervisor.latestEvent()
			// Fast user switching is an authorization boundary, not a normal 60-second
			// heartbeat concern. The independent supervisor has already canceled normal work
			// and begun local retirement, even if this loop was blocked in HTTP or inventory.
			runCycleForSupervisorTransition(cli, cfg, &st, event.Session, false, &rd, true,
				tracker, probe, provision, event.Epoch, true, event.Transition, collectInventory)
		case <-ticker.C:
			doInventory := time.Since(lastInventory) >= inventoryInterval
			runCycle(cli, cfg, &st, currentConsoleSession(), doInventory, &rd, false, tracker, probe, provision)
			if doInventory {
				lastInventory = time.Now()
			}
		}
	}
}

type consoleTransitionEvent struct {
	Session    consoleSession
	Epoch      uint64
	Transition *consoleTransitionWork
}

type consoleSupervisor struct {
	ctx       context.Context
	cadence   time.Duration
	observe   func() consoleSession
	provision *rdProvisionCoordinator
	runLocal  rdCommandRunner
	notify    chan struct{}

	mu       sync.Mutex
	latest   consoleTransitionEvent
	last     consoleSession
	evidence state
}

func newConsoleSupervisor(ctx context.Context, initial consoleSession, cadence time.Duration,
	observe func() consoleSession, provision *rdProvisionCoordinator, run rdCommandRunner,
	evidence state) *consoleSupervisor {
	if cadence <= 0 || cadence > consoleWatchCadence {
		cadence = consoleWatchCadence
	}
	return &consoleSupervisor{
		ctx: ctx, cadence: cadence, observe: observe, provision: provision, runLocal: run,
		notify: make(chan struct{}, 1), last: initial, evidence: evidence,
	}
}

func (s *consoleSupervisor) run() {
	ticker := time.NewTicker(s.cadence)
	defer ticker.Stop()
	for {
		select {
		case <-s.ctx.Done():
			return
		case <-ticker.C:
			if current, err := loadState(); err == nil {
				s.evidence = current
			}
			next := s.observe()
			if next == s.last {
				continue
			}
			s.last = next
			s.mu.Lock()
			nextEpoch := s.latest.Epoch + 1
			s.mu.Unlock()

			// Never wait for the portal loop. Raise the persistent barrier before cancellation or
			// cleanup, then run initial-stop / worker-exit / final-proof locally. Each observed
			// A -> B -> A edge receives both a monotonic supervisor epoch and a distinct coordinator
			// barrier epoch even when notification delivery is coalesced.
			evidence := s.evidence
			evidence.RustDeskManagedUIDs = append([]int(nil), s.evidence.RustDeskManagedUIDs...)
			evidence.RustDeskActiveUIDs = append([]int(nil), s.evidence.RustDeskActiveUIDs...)
			transition := startConsoleTransition(&evidence, s.provision, s.runLocal)
			s.mu.Lock()
			s.latest = consoleTransitionEvent{Session: next, Epoch: nextEpoch, Transition: transition}
			s.mu.Unlock()
			select {
			case s.notify <- struct{}{}:
			default:
			}
		}
	}
}

func (s *consoleSupervisor) latestEvent() consoleTransitionEvent {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.latest
}

func closeStartupActiveMismatch(st *state, console consoleSession, run rdCommandRunner) bool {
	changed, err := migrateRustDeskUIDLedger(st)
	if err != nil {
		report := rdDisableOwnedEndpoint(context.Background(), st, run, "startup_console_mismatch_disabled")
		_ = saveState(*st)
		return report.Status["provision_detail"] == "startup_console_mismatch_disabled"
	}
	mismatch := false
	for _, uid := range st.RustDeskActiveUIDs {
		if console.UID <= 0 || uid != console.UID {
			mismatch = true
			break
		}
	}
	if !mismatch {
		return !changed || saveState(*st) == nil
	}
	report := rdDisableOwnedEndpoint(context.Background(), st, run, "startup_console_mismatch_disabled")
	if err := saveState(*st); err != nil {
		return false
	}
	return report.Status["provision_detail"] == "startup_console_mismatch_disabled"
}

// errRustDeskClosureUnproven marks a closure that ran and was saved but could not prove every
// previous session stopped. RustDesk stays off; only a failure to save the evidence is fatal.
var errRustDeskClosureUnproven = errors.New("endpoint closure was not proven")

// preNetworkEndpointClosure is shared by normal startup and --once. It performs no enrollment,
// heartbeat, inventory, config write, bootstrap, kickstart, or RustDesk execution. When the bearer
// token is absent, the serving console no longer matches the durable active set, or the ownership
// ledger is corrupt, it uses only the exact package-owned stop/absence path and persists the result.
func preNetworkEndpointClosure(st *state, console consoleSession, run rdCommandRunner) error {
	changed, ledgerErr := migrateRustDeskUIDLedger(st)
	if ledgerErr != nil {
		report := rdDisableOwnedEndpoint(context.Background(), st, run, "pre_network_endpoint_disabled")
		if saveErr := saveState(*st); saveErr != nil {
			return fmt.Errorf("corrupt ledger closure could not be saved: %w", saveErr)
		}
		return fmt.Errorf("%w: managed-session ledger invalid after fail-closed cleanup (%v)",
			errRustDeskClosureUnproven, report.Status["provision_detail"])
	}
	mustDisable := st.Token == "" && len(st.RustDeskActiveUIDs) > 0
	for _, uid := range st.RustDeskActiveUIDs {
		if console.UID <= 0 || uid != console.UID {
			mustDisable = true
			break
		}
	}
	if mustDisable {
		report := rdDisableOwnedEndpoint(context.Background(), st, run, "pre_network_endpoint_disabled")
		if saveErr := saveState(*st); saveErr != nil {
			return fmt.Errorf("endpoint closure could not be saved: %w", saveErr)
		}
		if report.Status["provision_detail"] != "pre_network_endpoint_disabled" {
			return fmt.Errorf("%w (%v)", errRustDeskClosureUnproven, report.Status["provision_detail"])
		}
		return nil
	}
	if changed {
		if err := saveState(*st); err != nil {
			return fmt.Errorf("managed-session ledger migration could not be saved: %w", err)
		}
	}
	return nil
}

// runCycle sends presence first. Provisioning requests and result application are O(1) operations;
// no five-minute RustDesk pass runs on this goroutine.
func runCycle(cli *client, cfg config, st *state, console consoleSession, doInventory bool, rd *rdReport, doProvision bool,
	tracker *remoteInputTracker, probe *remoteProbeCache, provision *rdProvisionCoordinator) {
	runCycleForSupervisorEpoch(cli, cfg, st, console, doInventory, rd, doProvision,
		tracker, probe, provision, 0, true)
}

func runCycleForSupervisorEpoch(cli *client, cfg config, st *state, console consoleSession, doInventory bool,
	rd *rdReport, doProvision bool, tracker *remoteInputTracker, probe *remoteProbeCache,
	provision *rdProvisionCoordinator, supervisorEpoch uint64, allowProvision bool) {
	runCycleForSupervisorTransition(cli, cfg, st, console, doInventory, rd, doProvision,
		tracker, probe, provision, supervisorEpoch, allowProvision, nil, collectInventory)
}

func runCycleForSupervisorTransition(cli *client, cfg config, st *state, console consoleSession, doInventory bool,
	rd *rdReport, doProvision bool, tracker *remoteInputTracker, probe *remoteProbeCache,
	provision *rdProvisionCoordinator, supervisorEpoch uint64, allowProvision bool,
	supervisedTransition *consoleTransitionWork, inventorySnapshot func() map[string]any) {
	current, inputChanged, consoleChanged := tracker.updateForSupervisedSession(*st, console, supervisorEpoch)
	probe.updateInput(current)
	remote := probe.snapshot()
	remoteNeedsReconcile := remote != nil && (remote.Configuration.Relay != "match" ||
		remote.Runtime.MachineService != "running" ||
		(console.UID > 0 && remote.Runtime.SessionServer != "running"))
	if consoleChanged {
		transition := transitioningRemoteEndpoint(current, time.Now())
		probe.publishForInput(current, transition)
		remote = &transition
	}
	var consoleTransition *consoleTransitionWork
	if consoleChanged {
		if supervisedTransition != nil {
			consoleTransition = supervisedTransition
		} else {
			// A local session observation can beat the one-second supervisor. Raise the same
			// persistent barrier and start retirement before the explicit blocked heartbeat.
			consoleTransition = startConsoleTransition(st, provision, provision.cleanup)
		}
	}
	primary := reportWithRemote(*rd, remote)
	if !consoleChanged {
		primary.ManagedCredential = provision.offerCredential(remote)
	}
	status, response, err := cli.heartbeat(console.User, primaryLocalIP(), agentVersion, primary)
	primary.ManagedCredential = ""
	consoleClosureReady := true
	if consoleTransition != nil {
		closureResult := <-consoleTransition.Done
		closure, ready, saveErr := finalizeConsoleTransition(st, provision, provision.cleanup,
			consoleTransition.BarrierEpoch, closureResult.Ready, saveState)
		*rd = closure
		consoleClosureReady = ready
		if saveErr != nil {
			log.Printf("console-transition closure save: %v", saveErr)
		}
	}
	relayChanged := false
	switch {
	case err != nil:
		log.Printf("heartbeat error: %v", err)
	case status == http.StatusUnauthorized:
		log.Printf("heartbeat unauthorized - re-enrolling")
		st.Token = ""
		cli.setToken("")
		current = tracker.update(*st)
		probe.updateInput(current)
		if saveErr := saveState(*st); saveErr != nil {
			log.Printf("revoked token state save: %v", saveErr)
		}
		// An authenticated 401 is revocation, not an ordinary network outage. Queue exact,
		// verified retirement before attempting enrollment so a slow/failed enrollment cannot
		// leave the previously authorized endpoint serving.
		requestDisableWithRecordedUID(st, current, provision)
		if next, enrollErr := ensureEnrolled(cli, cfg, *st); enrollErr != nil {
			log.Printf("re-enroll failed: %v", enrollErr)
		} else {
			*st = next
			current = tracker.update(*st)
			probe.updateInput(current)
			current = sendBlockedRemoteTransition(cli, st, *rd, console, tracker, probe, current)
			// Re-enrollment can rotate both the HMAC key and relay policy. Queue the new
			// generation before returning so a startup 401 cannot defer reconciliation
			// until the next 30-minute inventory/provisioning cycle.
			requestProvisionWithRecordedUID(st, current, provision)
		}
		return
	case status != http.StatusOK:
		log.Printf("heartbeat HTTP %d", status)
	default:
		if shouldCommitUpgradeHeartbeat(status, response) {
			recordUpgradeHeartbeatSuccess()
		}
		relayChanged = applyRelayRotation(st, response.RustDesk)
		if relayChanged {
			if saveErr := saveState(*st); saveErr != nil {
				log.Printf("relay rotation save: %v", saveErr)
			}
			current = tracker.update(*st)
			probe.updateInput(current)
			current = sendBlockedRemoteTransition(cli, st, *rd, console, tracker, probe, current)
		}
		if response.PendingJobs > 0 {
			log.Printf("heartbeat ok (%d native job(s) pending; worker polls independently)", response.PendingJobs)
		}
		provision.observeCredentialAck(st, response.RustDeskCredential)
	}

	applied := false
	for {
		result, ok := provision.takeResult()
		if !ok {
			break
		}
		current = tracker.update(*st)
		if !applyProvisionResult(current, st, rd, result) {
			log.Printf("discarded RustDesk provisioning result for superseded policy generation")
			continue
		}
		if result.AppliedCredential != "" {
			provision.holdCredential(result.AppliedCredential)
			log.Printf("managed RustDesk unattended password applied; awaiting portal acknowledgement")
		}
		applied = true
		if result.TimedOut {
			log.Printf("RustDesk provisioning exceeded %s and was cancelled", rdProvisionTimeout)
		}
		if saveErr := saveState(*st); saveErr != nil {
			log.Printf("RustDesk provisioning state save: %v", saveErr)
		}
	}
	if applied {
		// The primary heartbeat above never waited for provisioning. This bounded follow-up avoids an
		// extra minute of status lag while still ingesting a policy rotation in its response.
		followSnapshot := probe.snapshot()
		follow := reportWithRemote(*rd, followSnapshot)
		follow.ManagedCredential = provision.offerCredential(followSnapshot)
		followStatus, followResponse, followErr := cli.heartbeat(console.User, primaryLocalIP(), agentVersion, follow)
		follow.ManagedCredential = ""
		if followErr == nil && followStatus == http.StatusOK {
			provision.observeCredentialAck(st, followResponse.RustDeskCredential)
		}
		if followErr != nil || followStatus != http.StatusOK {
			log.Printf("post-provision heartbeat: status=%d err=%v", followStatus, followErr)
		} else if applyRelayRotation(st, followResponse.RustDesk) {
			if saveErr := saveState(*st); saveErr != nil {
				log.Printf("relay rotation save: %v", saveErr)
			}
			current = tracker.update(*st)
			probe.updateInput(current)
			current = sendBlockedRemoteTransition(cli, st, *rd, console, tracker, probe, current)
			relayChanged = true
		}
	}
	normalProvision := allowProvision && consoleClosureReady &&
		(doProvision || relayChanged || inputChanged || remoteNeedsReconcile)
	if normalProvision {
		current = tracker.update(*st)
		requestProvisionWithRecordedUID(st, current, provision)
	} else if allowProvision && consoleClosureReady && managedCredentialWanted(*st, probe.snapshot()) &&
		rdCredentialRetryAllowed(*st, time.Now()) {
		// Credential-only work never restarts RustDesk, so an active session is not interrupted.
		current = tracker.update(*st)
		provision.requestCredential(current, *st)
	}

	if doInventory {
		inventoryStatus, inventoryErr := cli.postInventory(inventorySnapshot())
		if inventoryErr != nil {
			log.Printf("inventory error: %v", inventoryErr)
		} else if inventoryStatus != http.StatusOK {
			log.Printf("inventory HTTP %d", inventoryStatus)
		} else {
			log.Printf("inventory uploaded")
		}
	}
}

func shouldCommitUpgradeHeartbeat(status int, response heartbeatResponse) bool {
	return status == http.StatusOK && response.OK
}

type consoleTransitionGuard struct {
	activeDone <-chan struct{}
	firstDone  <-chan rdReport
}

type consoleTransitionResult struct {
	Report rdReport
	Ready  bool
}

type consoleTransitionWork struct {
	BarrierEpoch uint64
	Done         <-chan consoleTransitionResult
}

// finalizeConsoleTransition applies a last proof to a private copy of the main loop's current
// evidence, persists that closure, and only then releases the exact barrier epoch. A failed proof
// or save retains both the prior active-UID evidence and the barrier so no later tick can reopen the
// endpoint from stale state.
func finalizeConsoleTransition(st *state, provision *rdProvisionCoordinator, run rdCommandRunner,
	barrierEpoch uint64, independentReady bool, save func(state) error) (rdReport, bool, error) {
	closureState := *st
	closureState.RustDeskManagedUIDs = append([]int(nil), st.RustDeskManagedUIDs...)
	closureState.RustDeskActiveUIDs = append([]int(nil), st.RustDeskActiveUIDs...)
	closure := rdDisableOwnedEndpoint(context.Background(), &closureState, run,
		"console_transition_disabled")
	if !independentReady || closure.Status["provision_detail"] != "console_transition_disabled" {
		return closure, false, nil
	}
	if err := save(closureState); err != nil {
		return closure, false, err
	}
	*st = closureState
	return closure, provision.releaseConsoleTransition(barrierEpoch), nil
}

// startConsoleTransition raises the persistent barrier before doing anything else, immediately
// starts a first stop proof from a private durable-ledger copy, waits for the worker that was active
// at the edge, and then proves absence again. It runs independently of portal and inventory I/O.
func startConsoleTransition(st *state, provision *rdProvisionCoordinator,
	run rdCommandRunner) *consoleTransitionWork {
	barrierEpoch, activeDone := provision.raiseConsoleTransition()
	firstState := *st
	firstState.RustDeskManagedUIDs = append([]int(nil), st.RustDeskManagedUIDs...)
	firstState.RustDeskActiveUIDs = append([]int(nil), st.RustDeskActiveUIDs...)
	firstDone := make(chan rdReport, 1)
	go func() {
		firstDone <- rdDisableOwnedEndpoint(context.Background(), &firstState, run, "console_transition_disabled")
	}()
	guard := &consoleTransitionGuard{activeDone: activeDone, firstDone: firstDone}
	proofState := *st
	proofState.RustDeskManagedUIDs = append([]int(nil), st.RustDeskManagedUIDs...)
	proofState.RustDeskActiveUIDs = append([]int(nil), st.RustDeskActiveUIDs...)
	done := make(chan consoleTransitionResult, 1)
	go func() {
		report, ready := finishConsoleTransition(&proofState, guard, run, rdSafetyCleanupTimeout)
		done <- consoleTransitionResult{Report: report, Ready: ready}
	}()
	return &consoleTransitionWork{BarrierEpoch: barrierEpoch, Done: done}
}

// finishConsoleTransition waits for both the immediate stop and the canceled worker, then proves
// absence again from the original durable evidence. New provisioning is allowed only after this
// final proof succeeds.
func finishConsoleTransition(st *state, guard *consoleTransitionGuard, run rdCommandRunner,
	waitTimeout time.Duration) (rdReport, bool) {
	if waitTimeout <= 0 || waitTimeout > rdSafetyCleanupTimeout {
		waitTimeout = rdSafetyCleanupTimeout
	}
	workerExited, firstStopped := false, false
	timer := time.NewTimer(waitTimeout)
	for !workerExited || !firstStopped {
		select {
		case <-guard.activeDone:
			workerExited = true
			guard.activeDone = nil
		case <-guard.firstDone:
			firstStopped = true
			guard.firstDone = nil
		case <-timer.C:
			workerExited = false
			firstStopped = false
			goto finalProof
		}
	}
	if !timer.Stop() {
		<-timer.C
	}

finalProof:
	report := rdDisableOwnedEndpoint(context.Background(), st, run, "console_transition_disabled")
	ready := workerExited && firstStopped && report.Status["provision_detail"] == "console_transition_disabled"
	return report, ready
}

type runOnceConsoleWatch struct {
	ctx      context.Context
	cancel   context.CancelFunc
	done     chan struct{}
	cadence  time.Duration
	observe  func() consoleSession
	runLocal rdCommandRunner
	fallback state

	mu           sync.Mutex
	last         consoleSession
	latest       consoleSession
	epoch        uint64
	activeCancel context.CancelFunc
	stopOnce     sync.Once
}

func startRunOnceConsoleWatch(initial consoleSession, cadence time.Duration,
	observe func() consoleSession, run rdCommandRunner, evidence state) *runOnceConsoleWatch {
	if cadence <= 0 || cadence > consoleWatchCadence {
		cadence = consoleWatchCadence
	}
	ctx, cancel := context.WithCancel(context.Background())
	evidence.RustDeskManagedUIDs = append([]int(nil), evidence.RustDeskManagedUIDs...)
	evidence.RustDeskActiveUIDs = append([]int(nil), evidence.RustDeskActiveUIDs...)
	watch := &runOnceConsoleWatch{ctx: ctx, cancel: cancel, done: make(chan struct{}),
		cadence: cadence, observe: observe, runLocal: run, fallback: evidence,
		last: initial, latest: initial}
	go watch.run()
	return watch
}

func (w *runOnceConsoleWatch) run() {
	defer close(w.done)
	ticker := time.NewTicker(w.cadence)
	defer ticker.Stop()
	for {
		select {
		case <-w.ctx.Done():
			return
		case <-ticker.C:
			next := w.observe()
			w.mu.Lock()
			if next == w.last {
				w.mu.Unlock()
				continue
			}
			w.last = next
			w.latest = next
			w.epoch++
			cancelActive := w.activeCancel
			w.mu.Unlock()
			if cancelActive != nil {
				cancelActive()
			}
			// Local retirement never waits for the one-shot HTTP/provision path. The final deferred
			// closure repeats this proof from current in-memory evidence after all work has stopped.
			go func(fallback state) {
				evidence, err := loadState()
				if err != nil {
					evidence = fallback
				}
				evidence.RustDeskManagedUIDs = append([]int(nil), evidence.RustDeskManagedUIDs...)
				evidence.RustDeskActiveUIDs = append([]int(nil), evidence.RustDeskActiveUIDs...)
				rdDisableOwnedEndpoint(context.Background(), &evidence, w.runLocal,
					"console_transition_disabled")
			}(w.fallback)
		}
	}
}

func (w *runOnceConsoleWatch) setActiveCancel(cancel context.CancelFunc) {
	w.mu.Lock()
	w.activeCancel = cancel
	changed := w.epoch > 0
	w.mu.Unlock()
	if changed {
		cancel()
	}
}

func (w *runOnceConsoleWatch) clearActiveCancel() {
	w.mu.Lock()
	w.activeCancel = nil
	w.mu.Unlock()
}

func (w *runOnceConsoleWatch) changed() bool {
	w.mu.Lock()
	defer w.mu.Unlock()
	return w.epoch > 0
}

func (w *runOnceConsoleWatch) stop() (consoleSession, uint64) {
	w.stopOnce.Do(func() {
		w.cancel()
		<-w.done
	})
	w.mu.Lock()
	defer w.mu.Unlock()
	return w.latest, w.epoch
}

func finalizeRunOnceConsoleTransition(cli *client, st *state, tracker *remoteInputTracker,
	run rdCommandRunner, latest consoleSession, watchEpoch uint64) error {
	closure := rdDisableOwnedEndpoint(context.Background(), st, run, "console_transition_disabled")
	saveErr := saveState(*st)
	current, _, _ := tracker.updateForSupervisedSession(*st, latest, watchEpoch)
	transition := transitioningRemoteEndpoint(current, time.Now())
	status, _, heartbeatErr := cli.heartbeat(latest.User, primaryLocalIP(), agentVersion,
		reportWithRemote(closure, &transition))
	if closure.Status["provision_detail"] != "console_transition_disabled" {
		return fmt.Errorf("console changed during one-shot; endpoint closure was not proven")
	}
	if saveErr != nil {
		return fmt.Errorf("console changed during one-shot; closure could not be saved")
	}
	if heartbeatErr != nil || status != http.StatusOK {
		return fmt.Errorf("console changed during one-shot; blocked readiness heartbeat failed")
	}
	return fmt.Errorf("console changed during one-shot; endpoint disabled and verification must be retried")
}

// runOnce is deliberately synchronous after its first heartbeat. It is an operator-invoked install
// verification, not the resident heartbeat loop, so waiting up to the provisioning watchdog is safe.
func runOnce(cli *client, cfg config, st *state) error {
	return runOnceWith(cli, cfg, st, rdRunContext, currentConsoleSession)
}

func runOnceWith(cli *client, cfg config, st *state, run rdCommandRunner,
	observeConsole func() consoleSession) error {
	return runOnceWithOptions(cli, cfg, st, run, observeConsole, consoleWatchCadence, nil)
}

func runOnceWithOptions(cli *client, cfg config, st *state, run rdCommandRunner,
	observeConsole func() consoleSession, watchCadence time.Duration,
	provision rdProvisionFunc) (returnErr error) {
	tracker := &remoteInputTracker{}
	console := observeConsole()
	current, _, _ := tracker.updateForSession(*st, console)
	watch := startRunOnceConsoleWatch(console, watchCadence, observeConsole, run, *st)
	defer func() {
		latest, epoch := watch.stop()
		if epoch > 0 {
			returnErr = finalizeRunOnceConsoleTransition(cli, st, tracker, run, latest, epoch)
		}
	}()
	if err := preNetworkEndpointClosure(st, console, run); err != nil {
		return fmt.Errorf("pre-network endpoint closure failed: %w", err)
	}
	current = tracker.update(*st)
	var response heartbeatResponse
	for attempt := 0; attempt < 2; attempt++ {
		if watch.changed() {
			return fmt.Errorf("console changed before initial heartbeat completed")
		}
		transition := transitioningRemoteEndpoint(current, time.Now())
		status, nextResponse, err := cli.heartbeat(console.User, primaryLocalIP(), agentVersion,
			reportWithRemote(rdReport{Status: map[string]any{}}, &transition))
		if err != nil {
			return fmt.Errorf("initial heartbeat failed")
		}
		if watch.changed() {
			return fmt.Errorf("console changed during initial heartbeat")
		}
		if status == http.StatusUnauthorized && attempt == 0 {
			st.Token = ""
			cli.setToken("")
			current = tracker.update(*st)
			if _, ledgerErr := migrateRustDeskUIDLedger(st); ledgerErr != nil {
				rdDisableOwnedEndpoint(context.Background(), st, run, "portal_token_revoked")
				if saveErr := saveState(*st); saveErr != nil {
					return fmt.Errorf("revoked corrupt endpoint state could not be saved")
				}
				return fmt.Errorf("revoked endpoint ledger invalid after fail-closed cleanup")
			}
			if saveErr := saveState(*st); saveErr != nil {
				return fmt.Errorf("revoked token state could not be saved")
			}
			disableCtx, cancelDisable := context.WithTimeout(context.Background(), rdProvisionTimeout)
			disableReport := rdDisableOwnedEndpoint(disableCtx, st, run, "portal_token_revoked")
			cancelDisable()
			if saveErr := saveState(*st); saveErr != nil {
				return fmt.Errorf("revoked endpoint state could not be saved")
			}
			if disableReport.Status["provision_detail"] != "portal_token_revoked" {
				return fmt.Errorf("revoked endpoint could not be disabled")
			}
			next, enrollErr := ensureEnrolled(cli, cfg, *st)
			if enrollErr != nil {
				return fmt.Errorf("re-enroll failed")
			}
			*st = next
			current = tracker.update(*st)
			continue
		}
		if status != http.StatusOK {
			return fmt.Errorf("initial heartbeat HTTP %d", status)
		}
		response = nextResponse
		break
	}
	if watch.changed() {
		return fmt.Errorf("console changed during initial heartbeat")
	}
	if applyRelayRotation(st, response.RustDesk) {
		if saveErr := saveState(*st); saveErr != nil {
			return fmt.Errorf("relay rotation could not be saved")
		}
		current = tracker.update(*st)
	}
	if watch.changed() {
		return fmt.Errorf("console changed before one-shot provisioning")
	}
	var onceErr error
	setIncomplete := func(err error) {
		if onceErr == nil {
			onceErr = err
		}
	}

	if changed, ledgerErr := addRustDeskActiveUID(st, current.ConsoleUID); ledgerErr != nil {
		rdDisableOwnedEndpoint(context.Background(), st, run, "managed_session_ledger_invalid")
		if saveErr := saveState(*st); saveErr != nil {
			return fmt.Errorf("managed-session cleanup state could not be saved")
		}
		return fmt.Errorf("managed-session ledger invalid after fail-closed cleanup")
	} else if changed {
		if saveErr := saveState(*st); saveErr != nil {
			return fmt.Errorf("managed-session ledger could not be saved")
		}
	}
	if watch.changed() {
		return fmt.Errorf("console changed before one-shot worker start")
	}
	provisionCtx, cancelProvision := context.WithTimeout(context.Background(), rdProvisionTimeout)
	watch.setActiveCancel(cancelProvision)
	var result rdProvisionResult
	if provision != nil {
		result = provision(provisionCtx, rdProvisionInput{Binding: current, State: *st})
	} else {
		stCopy := *st
		p := &rdProvisioner{relayHost: stCopy.RelayHost, relayKey: stCopy.RelayKey,
			expectedConsoleUID: current.ConsoleUID, st: &stCopy, run: run}
		result = rdProvisionResult{Binding: current, State: stCopy, Report: p.ensure(provisionCtx)}
		result.State = stCopy
	}
	result.TimedOut = provisionCtx.Err() == context.DeadlineExceeded
	cancelProvision()
	watch.clearActiveCancel()
	if watch.changed() {
		return fmt.Errorf("console changed during one-shot provisioning")
	}
	var rd rdReport
	latestConsole := observeConsole()
	latestInput, _, consoleChanged := tracker.updateForSession(*st, latestConsole)
	if consoleChanged {
		current = latestInput
		setIncomplete(errors.New("console session changed during provisioning"))
		closure := rdDisableOwnedEndpoint(context.Background(), st, run, "console_transition_disabled")
		if saveErr := saveState(*st); saveErr != nil {
			setIncomplete(errors.New("console-transition closure could not be saved"))
		}
		if closure.Status["provision_detail"] != "console_transition_disabled" {
			setIncomplete(errors.New("console-transition endpoint closure failed"))
		}
	}
	if applyProvisionResult(current, st, &rd, result) {
		if saveErr := saveState(*st); saveErr != nil {
			setIncomplete(errors.New("provisioning result could not be saved"))
		}
	}
	if result.TimedOut {
		log.Printf("RustDesk provisioning exceeded %s and was cancelled", rdProvisionTimeout)
		setIncomplete(errors.New("provisioning timed out"))
	}
	if result.State.RustDeskProvisionStatus != "ok" {
		setIncomplete(errors.New("local RustDesk prerequisites were not applied"))
	}

	probeCtx, cancelProbe := context.WithTimeout(context.Background(), remoteProbeTimeout)
	remote := collectRemoteEndpoint(probeCtx, current)
	cancelProbe()
	if watch.changed() {
		return fmt.Errorf("console changed during one-shot readiness probe")
	}
	verificationStatus, verificationResponse, verificationErr := cli.heartbeat(
		latestConsole.User, primaryLocalIP(), agentVersion, reportWithRemote(rd, &remote))
	if verificationErr != nil || verificationStatus != http.StatusOK {
		log.Printf("verification heartbeat: status=%d err=%v", verificationStatus, verificationErr)
		setIncomplete(errors.New("verification heartbeat failed"))
	} else if applyRelayRotation(st, verificationResponse.RustDesk) {
		if saveErr := saveState(*st); saveErr != nil {
			log.Printf("relay rotation save: %v", saveErr)
			setIncomplete(errors.New("relay rotation could not be saved"))
		}
		log.Printf("relay policy changed after verification; the resident agent will reconcile it")
		setIncomplete(errors.New("relay policy changed during verification"))
	}
	if watch.changed() {
		return fmt.Errorf("console changed during one-shot verification heartbeat")
	}
	inventoryStatus, inventoryErr := cli.postInventory(collectInventory())
	if inventoryErr != nil || inventoryStatus != http.StatusOK {
		log.Printf("inventory: status=%d err=%v", inventoryStatus, inventoryErr)
		setIncomplete(errors.New("inventory upload failed"))
	} else {
		log.Printf("inventory uploaded")
	}
	return onceErr
}

// hostname prefers the friendly ComputerName, falling back to the network hostname.
func hostname() string {
	if out, err := exec.Command("scutil", "--get", "ComputerName").Output(); err == nil {
		if value := strings.TrimSpace(string(out)); value != "" {
			return value
		}
	}
	if value, err := os.Hostname(); err == nil {
		return value
	}
	return "mac"
}

func productVersion() string {
	if out, err := exec.Command("sw_vers", "-productVersion").Output(); err == nil {
		return strings.TrimSpace(string(out))
	}
	return ""
}

type consoleSession struct {
	User string
	UID  int
}

func currentConsoleSession() consoleSession {
	out, err := exec.Command("stat", "-f%Su %u", "/dev/console").Output()
	if err != nil {
		return consoleSession{}
	}
	fields := strings.Fields(string(out))
	if len(fields) != 2 || fields[0] == "root" || fields[0] == "loginwindow" {
		return consoleSession{}
	}
	uid, err := strconv.Atoi(fields[1])
	if err != nil || !validConsoleIdentity(fields[0], uid) {
		return consoleSession{}
	}
	return consoleSession{User: fields[0], UID: uid}
}

func loggedInUser() string {
	return currentConsoleSession().User
}

func primaryLocalIP() string {
	interfaces, err := net.Interfaces()
	if err != nil {
		return ""
	}
	for _, networkInterface := range interfaces {
		if networkInterface.Flags&net.FlagLoopback != 0 || networkInterface.Flags&net.FlagUp == 0 {
			continue
		}
		addresses, _ := networkInterface.Addrs()
		for _, address := range addresses {
			if network, ok := address.(*net.IPNet); ok {
				if ipv4 := network.IP.To4(); ipv4 != nil && network.IP.IsGlobalUnicast() {
					return ipv4.String()
				}
			}
		}
	}
	return ""
}
