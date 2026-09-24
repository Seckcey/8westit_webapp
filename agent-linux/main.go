// Command milepost-agent is the outbound Milepost Linux native endpoint agent.
// It reports presence/telemetry and executes durable policy-gated jobs without a network listener.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"
)

const (
	agentVersion      = "0.2.3"
	linuxEnrollmentOS = "Linux"
	heartbeatInterval = 60 * time.Second
	inventoryInterval = 30 * time.Minute
	// Optional capabilities reflect the root helper's current policy and update
	// readiness. Keep this probe well below the independent heartbeat cadence.
	helperCapabilityProbeTimeout = 2 * time.Second
	// A local inventory pass is bounded below the heartbeat cadence. Even if every optional
	// package/service probe is slow, the next presence heartbeat is not held indefinitely.
	inventoryCollectionTimeout = 20 * time.Second
	// Collection and upload share one total deadline. A platform call that ignores cancellation is
	// never joined by the presence loop, and the coordinator never launches a second copy.
	inventoryTaskTimeout = inventoryCollectionTimeout + requestTimeout + 2*time.Second

	defaultConfigPath  = "/etc/milepost-agent/config.json"
	defaultStatePath   = "/var/lib/milepost-agent/state.json"
	defaultLockPath    = "/run/milepost-agent/agent.lock"
	defaultJournalPath = "/var/lib/milepost-agent/jobs.json"
)

var advertisedCapabilities = []string{
	"heartbeat_presence",
	"inventory",
	"linux_host_health",
	"native_jobs_linux",
	"native_telemetry_linux",
}

var errEnrollmentBlocked = errors.New("authentication rejected; explicit local re-enrollment required")

func main() {
	once := flag.Bool("once", false, "run one heartbeat and inventory cycle, then exit")
	showVersion := flag.Bool("version", false, "print the agent version and exit")
	printTelemetry := flag.Bool("print-telemetry", false, "print one bounded native telemetry sample without configuration or network access")
	flag.Parse()

	if flag.NArg() != 0 {
		fmt.Fprintln(os.Stderr, "milepost-agent: positional arguments are not accepted")
		os.Exit(2)
	}
	if *showVersion {
		fmt.Println("milepost-agent (linux) " + agentVersion)
		return
	}
	if *printTelemetry {
		ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
		defer cancel()
		encoded, err := json.Marshal(newNativeTelemetryCollector().Collect(ctx))
		if err != nil || len(encoded) > 64*1024 {
			fmt.Fprintln(os.Stderr, "milepost-agent: telemetry sample exceeded its bound")
			os.Exit(1)
		}
		fmt.Println(string(encoded))
		return
	}
	if err := requireUnprivilegedRuntime(); err != nil {
		fmt.Fprintln(os.Stderr, "milepost-agent:", err)
		os.Exit(1)
	}

	lock, err := acquireProcessLock(defaultLockPath)
	if err != nil {
		fmt.Fprintln(os.Stderr, "milepost-agent:", err)
		os.Exit(1)
	}
	defer lock.Close()

	log.SetFlags(log.Ldate | log.Ltime | log.LUTC)
	log.SetPrefix("milepost-agent: ")

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	store := newFileStore(defaultConfigPath, defaultStatePath)
	cfg, err := store.loadConfig()
	if err != nil {
		log.Printf("configuration refused: %v", err)
		os.Exit(1)
	}
	runner, err := newAgentRunner(cfg, store)
	if err != nil {
		log.Printf("startup refused: %v", err)
		os.Exit(1)
	}
	runErr := runner.run(ctx, *once)
	if runErr != nil && !errors.Is(runErr, context.Canceled) {
		log.Printf("stopped: %v", runErr)
	}
	if exitCode := agentExitCode(runErr); exitCode != 0 {
		os.Exit(exitCode)
	}
}

// A durable enrollment block is an intentional contained state, not a crash. Returning success keeps
// Restart=on-failure from exhausting systemd's start limit while an operator performs local recovery.
func agentExitCode(err error) int {
	if err == nil || errors.Is(err, context.Canceled) || errors.Is(err, errEnrollmentBlocked) {
		return 0
	}
	return 1
}

type agentRunner struct {
	cfg             config
	store           stateStore
	state           agentState
	credentialEpoch uint64
	portal          portalAPI
	collector       agentCollector
	localIP         localIPProvider
	lastUser        string
	enrollmentOS    string
	enrollmentReady bool
	inventoryCancel context.CancelFunc
	jobs            *jobManager
	jobErrors       <-chan error
	capabilities    []string
	telemetry       telemetrySampler
	telemetryPortal nativeTelemetryPortal
	operations      *operationExecutor
	// launchInventory is an injectable scheduling seam used by deterministic concurrency tests.
	// Production leaves it nil and launchInventoryTask starts a goroutine directly.
	launchInventory func(func())
}

type stateStore interface {
	loadState() (agentState, error)
	saveState(agentState) error
}

type portalAPI interface {
	enroll(context.Context, enrollRequest) (enrollResponse, error)
	heartbeat(context.Context, string, heartbeatRequest) error
	postInventory(context.Context, string, map[string]any) error
}

type agentCollector interface {
	OSRelease() map[string]string
	KernelRelease() string
	Collect(context.Context) map[string]any
}

func newAgentRunner(cfg config, store stateStore) (*agentRunner, error) {
	p, err := newPortalClient(cfg.PortalURL)
	if err != nil {
		return nil, err
	}
	operations := newOperationExecutor(p)
	return &agentRunner{
		cfg:             cfg,
		store:           store,
		portal:          p,
		collector:       newLinuxInventoryCollector(),
		localIP:         newLocalIPCache(),
		jobs:            newJobManager(p, operations, defaultJournalPath),
		telemetry:       newNativeTelemetryCollector(),
		telemetryPortal: p,
		operations:      operations,
	}, nil
}

func (r *agentRunner) run(ctx context.Context, once bool) error {
	st, err := r.store.loadState()
	if err != nil {
		return fmt.Errorf("state refused: %w", err)
	}
	if st.AgentUID == "" && st.Token != "" {
		return errors.New("persisted bearer token has no agent_uid; refusing to create a replacement identity or use the network")
	}
	if st.AgentUID == "" {
		st.AgentUID, err = newUUIDv4()
		if err != nil {
			return fmt.Errorf("create identity: %w", err)
		}
		if err := r.store.saveState(st); err != nil {
			return fmt.Errorf("persist identity: %w", err)
		}
	}
	if !validUUID(st.AgentUID) {
		return errors.New("persisted agent_uid is invalid; refusing to replace endpoint identity")
	}
	if st.Token != "" && !validBearerToken(st.Token) {
		return errors.New("persisted bearer token is invalid; refusing authenticated traffic")
	}
	if st.EnrollmentBlocked {
		if st.Token != "" {
			return errors.New("persisted enrollment block cannot retain a bearer token")
		}
		return errEnrollmentBlocked
	}
	r.state = st
	r.credentialEpoch = 1
	r.capabilities = append([]string(nil), advertisedCapabilities...)
	r.prepareEnrollmentFacts()
	if r.localIP == nil {
		r.localIP = newLocalIPCache()
	}
	defer r.localIP.Stop()

	if st.Token == "" {
		if err := r.enrollAndPersist(ctx); err != nil {
			return err
		}
	}

	if once {
		return r.runCycle(ctx, true)
	}
	if r.jobs != nil || (r.telemetry != nil && r.telemetryPortal != nil) {
		jobErrors := make(chan error, 2)
		r.jobErrors = jobErrors
		if r.jobs != nil {
			go func() { jobErrors <- r.jobs.Run(ctx, r.state.Token) }()
		}
		if r.telemetry != nil && r.telemetryPortal != nil {
			go func() { jobErrors <- nativeTelemetryLoop(ctx, r.state.Token, r.telemetryPortal, r.telemetry) }()
		}
	}

	heartbeats := time.NewTicker(heartbeatInterval)
	defer heartbeats.Stop()
	inventories := time.NewTicker(inventoryInterval)
	defer inventories.Stop()
	return r.runResident(ctx, heartbeats.C, inventories.C)
}

func (r *agentRunner) enrollAndPersist(ctx context.Context) error {
	if r.state.EnrollmentBlocked {
		return errEnrollmentBlocked
	}
	host, err := os.Hostname()
	if err != nil || strings.TrimSpace(host) == "" {
		host = "linux"
	}
	r.prepareEnrollmentFacts()
	resp, err := r.portal.enroll(ctx, enrollRequest{
		EnrollmentKey: r.cfg.EnrollmentKey,
		AgentUID:      r.state.AgentUID,
		Hostname:      sanitizeString(host, 128),
		// This binary's compiled target is the authoritative platform signal. Distro labels stay
		// in inventory.system.os; using them here could conflict with another family token (for
		// example Windowsfx) and make the portal reject otherwise valid Linux health inventory.
		OSName:       linuxEnrollmentOS,
		OSVersion:    r.enrollmentOS,
		AgentVersion: agentVersion,
	})
	if err != nil {
		return fmt.Errorf("enrollment failed: %w", err)
	}
	if !validBearerToken(resp.Token) {
		return errors.New("enrollment returned an invalid credential")
	}
	prior := r.state.Token
	r.state.Token = resp.Token
	r.state.EnrollmentBlocked = false
	if err := r.store.saveState(r.state); err != nil {
		r.state.Token = prior
		return fmt.Errorf("persist enrollment credential: %w", err)
	}
	r.credentialEpoch++
	log.Printf("enrollment accepted for stable endpoint identity")
	return nil
}

func (r *agentRunner) prepareEnrollmentFacts() {
	if r.enrollmentReady {
		return
	}
	osRelease := r.collector.OSRelease()
	r.enrollmentOS = sanitizeString(firstNonEmpty(osRelease["VERSION_ID"], r.collector.KernelRelease()), 64)
	r.enrollmentReady = true
}

func (r *agentRunner) runCycle(ctx context.Context, doInventory bool) error {
	if err := r.runHeartbeat(ctx); err != nil {
		return err
	}
	if !doInventory {
		return nil
	}

	snapshot := r.currentCredential()
	result := r.collectAndPostInventory(ctx, snapshot)
	current, succeeded, err := r.applyInventoryResult(ctx, result)
	if !current {
		return errors.New("inventory result ignored after credential rotation")
	}
	if err != nil {
		return err
	}
	if !succeeded {
		return errors.New("inventory did not receive a portal receipt")
	}
	log.Printf("inventory uploaded")
	return nil
}

func (r *agentRunner) runHeartbeat(ctx context.Context) error {
	if r.state.EnrollmentBlocked {
		if strings.TrimSpace(r.state.Token) != "" {
			return errors.New("blocked enrollment state retained a bearer token")
		}
		// Reassert the durable stop after a prior revocation write failure. No enrollment or
		// authenticated request may run while this marker is set.
		if err := r.store.saveState(r.state); err != nil {
			return fmt.Errorf("authentication rejected; persist local enrollment block: %w", err)
		}
		return errEnrollmentBlocked
	}
	if strings.TrimSpace(r.state.Token) == "" {
		return errors.New("authenticated cycle refused: bearer token is absent")
	}
	if r.localIP != nil {
		r.localIP.RequestRefresh()
	}
	hb := heartbeatRequest{
		LastUser:     r.lastUser,
		LocalIP:      r.currentLocalIP(),
		AgentVersion: agentVersion,
		Capabilities: r.capabilitiesForHeartbeat(ctx),
	}
	if err := r.portal.heartbeat(ctx, r.state.Token, hb); err != nil {
		if errors.Is(err, errUnauthorized) {
			return r.recoverUnauthorized(ctx)
		}
		return fmt.Errorf("heartbeat: %w", err)
	}
	if r.operations != nil && r.operations.helper != nil {
		confirmCtx, cancel := context.WithTimeout(ctx, 2*time.Second)
		_ = r.operations.helper.ConfirmUpdate(confirmCtx)
		cancel()
	}
	return nil
}

type credentialSnapshot struct {
	Token string
	Epoch uint64
}

type inventoryResult struct {
	Credential credentialSnapshot
	LastUser   string
	UsersKnown bool
	Err        error
}

func (r *agentRunner) currentCredential() credentialSnapshot {
	return credentialSnapshot{Token: r.state.Token, Epoch: r.credentialEpoch}
}

func (r *agentRunner) credentialMatches(snapshot credentialSnapshot) bool {
	return snapshot.Epoch == r.credentialEpoch && snapshot.Token == r.state.Token
}

func (r *agentRunner) collectAndPostInventory(ctx context.Context, snapshot credentialSnapshot) inventoryResult {
	result := inventoryResult{Credential: snapshot}
	collectionCtx, cancelCollection := context.WithTimeout(ctx, inventoryCollectionTimeout)
	inv := r.collector.Collect(collectionCtx)
	if r.telemetry != nil {
		r.telemetry.UpdateInventory(inv)
		inv["native_telemetry"] = r.telemetry.Collect(collectionCtx)
	}
	collectionErr := collectionCtx.Err()
	cancelCollection()
	if collectionErr != nil {
		result.Err = fmt.Errorf("inventory collection: %w", collectionErr)
		return result
	}
	if err := ctx.Err(); err != nil {
		result.Err = fmt.Errorf("inventory task: %w", err)
		return result
	}
	result.LastUser, result.UsersKnown = inventoryLastUser(inv)
	if err := r.portal.postInventory(ctx, snapshot.Token, inv); err != nil {
		result.Err = err
	}
	return result
}

func inventoryLastUser(inventory map[string]any) (string, bool) {
	health, ok := inventory["linux_health"].(map[string]any)
	if !ok {
		return "", false
	}
	if statuses, ok := health["collection_status"].([]string); ok {
		for _, status := range statuses {
			if status == "users_unavailable" {
				return "", false
			}
		}
	}
	users, ok := health["logged_in_users"].([]string)
	if !ok {
		return "", false
	}
	if len(users) == 0 {
		return "", true
	}
	return sanitizeString(users[0], 128), true
}

// applyInventoryResult is called only by the coordinator. A result created with an older
// credential epoch is ignored, including an old-token 401 that arrives after a newer token was
// durably installed.
func (r *agentRunner) applyInventoryResult(ctx context.Context, result inventoryResult) (current, succeeded bool, err error) {
	if !r.credentialMatches(result.Credential) {
		return false, false, nil
	}
	if result.UsersKnown {
		r.lastUser = result.LastUser
	}
	if result.Err == nil {
		return true, true, nil
	}
	if errors.Is(result.Err, errUnauthorized) {
		return true, false, r.recoverUnauthorized(ctx)
	}
	return true, false, fmt.Errorf("inventory: %w", result.Err)
}

func (r *agentRunner) currentLocalIP() string {
	if r.localIP == nil {
		return ""
	}
	return r.localIP.Current()
}

func (r *agentRunner) currentCapabilities() []string {
	if len(r.capabilities) == 0 {
		return advertisedCapabilities
	}
	return r.capabilities
}

// capabilitiesForHeartbeat returns a fresh snapshot so helper recovery or
// failure is reflected by the next heartbeat without mutating shared runner
// state. The fixed unprivileged capabilities remain available when the helper
// is absent, times out, or reports no optional operations.
func (r *agentRunner) capabilitiesForHeartbeat(ctx context.Context) []string {
	capabilities := append([]string(nil), advertisedCapabilities...)
	executor := r.operations
	if executor == nil || executor.helper == nil {
		return capabilities
	}
	statusCtx, cancel := context.WithTimeout(ctx, helperCapabilityProbeTimeout)
	status := executor.helper.Status(statusCtx)
	cancel()
	if !status.Available {
		return capabilities
	}
	if status.Command {
		capabilities = append(capabilities, "native_command_linux")
	}
	if status.ServiceControl || status.PackageInstall || status.Reboot {
		capabilities = append(capabilities, "native_privileged_linux")
	}
	if status.AgentUpdate {
		capabilities = append(capabilities, "native_update_linux")
	}
	return capabilities
}

func (r *agentRunner) runResident(ctx context.Context, heartbeatTicks, inventoryTicks <-chan time.Time) error {
	results := make(chan inventoryResult, 1)
	inventoryDue := true
	inventoryRunning := false

	startInventory := func() {
		if !inventoryDue || inventoryRunning || strings.TrimSpace(r.state.Token) == "" {
			return
		}
		snapshot := r.currentCredential()
		inventoryDue = false
		inventoryRunning = true
		taskCtx, cancel := context.WithTimeout(ctx, inventoryTaskTimeout)
		r.inventoryCancel = cancel
		r.launchInventoryTask(func() {
			defer cancel()
			result := r.collectAndPostInventory(taskCtx, snapshot)
			select {
			case results <- result:
			case <-ctx.Done():
			}
		})
	}

	if r.localIP != nil {
		r.localIP.RequestRefresh()
	}
	if err := r.runHeartbeat(ctx); err != nil {
		if errors.Is(err, errEnrollmentBlocked) {
			return err
		}
		log.Printf("presence failed: %v", err)
	} else {
		startInventory()
	}

	for {
		select {
		case jobErr, ok := <-r.jobErrors:
			if !ok {
				r.jobErrors = nil
				continue
			}
			if errors.Is(jobErr, errUnauthorized) {
				return r.recoverUnauthorized(ctx)
			}
			if jobErr != nil && !errors.Is(jobErr, context.Canceled) {
				log.Printf("native job worker stopped: %v", jobErr)
			}
		case <-ctx.Done():
			r.cancelRunningInventory()
			if r.localIP != nil {
				r.localIP.Stop()
			}
			return ctx.Err()
		case _, ok := <-heartbeatTicks:
			if !ok {
				heartbeatTicks = nil
				continue
			}
			if err := r.runHeartbeat(ctx); err != nil {
				if errors.Is(err, errEnrollmentBlocked) {
					return err
				}
				log.Printf("presence failed: %v", err)
				continue
			}
			// Failed inventory remains due and is retried only after the next independent presence
			// receipt, avoiding a tight retry loop when collection or the portal is unavailable.
			startInventory()
		case _, ok := <-inventoryTicks:
			if !ok {
				inventoryTicks = nil
				continue
			}
			inventoryDue = true
			startInventory()
		case result := <-results:
			r.inventoryCancel = nil
			inventoryRunning = false
			current, succeeded, err := r.applyInventoryResult(ctx, result)
			if !current {
				inventoryDue = true
				continue
			}
			if err != nil {
				inventoryDue = true
				if errors.Is(err, errEnrollmentBlocked) {
					return err
				}
				log.Printf("inventory failed: %v", err)
				continue
			}
			if succeeded {
				log.Printf("inventory uploaded")
			}
		}
	}
}

func (r *agentRunner) launchInventoryTask(task func()) {
	if r.launchInventory != nil {
		r.launchInventory(task)
		return
	}
	go task()
}

func (r *agentRunner) cancelRunningInventory() {
	if r.inventoryCancel == nil {
		return
	}
	r.inventoryCancel()
	r.inventoryCancel = nil
}

// recoverUnauthorized turns any current-credential 401 into a durable local enrollment block. The
// retained enrollment key is never used automatically: an administrative reset/archive must stop the
// endpoint until a local operator explicitly replaces its identity/configuration.
func (r *agentRunner) recoverUnauthorized(_ context.Context) error {
	r.state.Token = ""
	r.state.EnrollmentBlocked = true
	r.credentialEpoch++
	// Cancel before attempting the durable write. Even if persistence fails and the resident loop
	// remains alive to retry it, a current-token 401 must prevent an in-flight collector from
	// reaching the inventory endpoint after it eventually returns.
	r.cancelRunningInventory()
	if err := r.store.saveState(r.state); err != nil {
		return fmt.Errorf("authentication rejected; persist local enrollment block: %w", err)
	}
	return errEnrollmentBlocked
}
