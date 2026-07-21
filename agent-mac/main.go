// Command milepost-agent is the Milepost macOS endpoint agent (Phase 7 — presence + inventory since
// slice 7.1; RustDesk remote-in provisioning since slice 7.2).
//
// It enrolls with the portal, then heartbeats (so the device shows online/offline), periodically uploads
// a hardware/software inventory snapshot, and provisions the hash-pinned RustDesk client against the
// 8 West relay so the Dashboard "Remote In" button works — using the SAME portal API the Windows agent
// uses. It still does NOT execute jobs, patch, or self-update (later slices). Runs as a launchd
// LaunchDaemon (root). Config + state live under /Library/Application Support/8WestIT/Agent.
package main

import (
	"flag"
	"fmt"
	"log"
	"net"
	"os"
	"os/exec"
	"strings"
	"time"
)

// agentVersion is reported to the portal (agents.agent_version, <=32 chars). Bump on release.
const agentVersion = "0.2.1"

const inventoryInterval = 30 * time.Minute

func main() {
	once := flag.Bool("once", false, "run a single heartbeat + inventory cycle, then exit (install verification)")
	showVer := flag.Bool("version", false, "print the agent version and exit")
	flag.Parse()

	if *showVer {
		fmt.Println("milepost-agent (macOS) " + agentVersion)
		return
	}

	log.SetFlags(log.LstdFlags | log.LUTC)
	log.SetPrefix("milepost-agent: ")

	cfg, err := loadConfig()
	if err != nil {
		log.Fatalf("config: %v (is the agent installed? see agent-mac/README.md)", err)
	}
	cli := newClient(cfg.PortalURL)

	st, err := loadState()
	if err != nil {
		log.Fatalf("state: %v", err)
	}

	if st, err = ensureEnrolled(cli, cfg, st); err != nil {
		if *once {
			log.Fatalf("enroll: %v", err)
		}
		log.Printf("enroll failed: %v — will retry", err)
	}

	if *once {
		var rd rdReport
		runCycle(cli, cfg, &st, true, &rd, true)
		return
	}

	runLoop(cli, cfg, st)
}

// ensureEnrolled makes sure we hold a bearer token: if state has none, generate a UUID (if needed),
// enroll with the pre-shared key, and persist the token. Sets cli.token. Idempotent.
func ensureEnrolled(cli *client, cfg config, st state) (state, error) {
	if st.Token != "" {
		cli.token = st.Token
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
		// Persist the UUID even on failure so retries reuse the same identity (re-enroll re-attaches the
		// same agent row rather than orphaning a new one).
		_ = saveState(st)
		return st, err
	}
	st.Token = resp.Token
	st.RelayHost = resp.RustDesk.RelayHost
	st.RelayKey = resp.RustDesk.RelayKey
	if err := saveState(st); err != nil {
		return st, fmt.Errorf("saving token: %w", err)
	}
	cli.token = st.Token
	log.Printf("enrolled (uid=%s)", st.AgentUID)
	return st, nil
}

// ensureRelayInfo backfills the RustDesk relay host/key for agents enrolled before slice 7.2: the
// relay block arrives only in the enroll response, so re-enroll once (same UUID — enroll.php upserts
// the same agent row) when it is missing and the pre-shared key is still on disk.
func ensureRelayInfo(cli *client, cfg config, st state) state {
	if st.RelayHost != "" || cfg.EnrollmentKey == "" || !validUUID(st.AgentUID) {
		return st
	}
	resp, err := cli.enroll(cfg.EnrollmentKey, st.AgentUID, hostname(), "macOS", productVersion(), agentVersion)
	if err != nil {
		log.Printf("relay backfill enroll failed: %v", err)
		return st
	}
	st.Token = resp.Token
	st.RelayHost = resp.RustDesk.RelayHost
	st.RelayKey = resp.RustDesk.RelayKey
	cli.token = st.Token
	if err := saveState(st); err != nil {
		log.Printf("relay backfill save: %v", err)
	}
	return st
}

// runLoop heartbeats on the enroll-provided cadence and uploads inventory on its own slower timer,
// re-enrolling if the token is ever rejected. RustDesk provisioning runs on the inventory cadence
// (first cycle + every 30 min): a full ensure() is subprocess-heavy, so between runs the heartbeat
// re-sends the last report (the server keeps prior values regardless).
func runLoop(cli *client, cfg config, st state) {
	hb := 60 * time.Second
	log.Printf("started (version %s, portal %s, heartbeat %s)", agentVersion, cfg.PortalURL, hb)
	tick := time.NewTicker(hb)
	defer tick.Stop()

	var rd rdReport
	runCycle(cli, cfg, &st, true, &rd, true) // first cycle immediately (heartbeat + inventory + provision)
	lastInv := time.Now()

	for range tick.C {
		doInv := time.Since(lastInv) >= inventoryInterval
		runCycle(cli, cfg, &st, doInv, &rd, doInv)
		if doInv {
			lastInv = time.Now()
		}
	}
}

// runCycle does one heartbeat and (when doInventory) one inventory upload. A 401 triggers a re-enroll so
// the next cycle recovers automatically. When doProvision, the RustDesk chain runs first so the heartbeat
// carries fresh remote-in state.
func runCycle(cli *client, cfg config, st *state, doInventory bool, rd *rdReport, doProvision bool) {
	if doProvision {
		*st = ensureRelayInfo(cli, cfg, *st)
		// Identity ops must target the console user's session — that's the RustDesk instance that
		// actually serves the screen on macOS (root has a separate, non-serving identity).
		p := &rdProvisioner{relayHost: st.RelayHost, relayKey: st.RelayKey, consoleUser: loggedInUser(), st: st}
		*rd = p.ensure()
		_ = saveState(*st) // persist the provisioning record (incl. a newly verified password)
	}

	status, pending, err := cli.heartbeat(loggedInUser(), primaryLocalIP(), agentVersion, *rd)
	switch {
	case err != nil:
		log.Printf("heartbeat error: %v", err)
	case status == 401:
		log.Printf("heartbeat unauthorized — re-enrolling")
		st.Token = ""
		cli.token = ""
		if ns, e := ensureEnrolled(cli, cfg, *st); e != nil {
			log.Printf("re-enroll failed: %v", e)
		} else {
			*st = ns
		}
		return
	case status != 200:
		log.Printf("heartbeat HTTP %d", status)
	default:
		if pending > 0 {
			// Slice 7.1 has no job runner yet; note it so operators know jobs are queued for a Mac.
			log.Printf("heartbeat ok (%d job(s) queued — job execution arrives in a later slice)", pending)
		}
	}

	if doInventory {
		if st, err := cli.postInventory(collectInventory()); err != nil {
			log.Printf("inventory error: %v", err)
		} else if st != 200 {
			log.Printf("inventory HTTP %d", st)
		} else {
			log.Printf("inventory uploaded")
		}
	}
}

/* ── Small macOS facts (thin exec/stdlib wrappers) ───────────────────────────────────────────────── */

// hostname prefers the friendly ComputerName, falling back to the network hostname.
func hostname() string {
	if out, err := exec.Command("scutil", "--get", "ComputerName").Output(); err == nil {
		if s := strings.TrimSpace(string(out)); s != "" {
			return s
		}
	}
	if h, err := os.Hostname(); err == nil {
		return h
	}
	return "mac"
}

func productVersion() string {
	if out, err := exec.Command("sw_vers", "-productVersion").Output(); err == nil {
		return strings.TrimSpace(string(out))
	}
	return ""
}

// loggedInUser is the current console user (empty if none / at the login window).
func loggedInUser() string {
	if out, err := exec.Command("stat", "-f%Su", "/dev/console").Output(); err == nil {
		u := strings.TrimSpace(string(out))
		if u == "root" {
			return "" // no interactive user logged in
		}
		return u
	}
	return ""
}

// primaryLocalIP returns the first non-loopback global-unicast IPv4 address, or "".
func primaryLocalIP() string {
	ifaces, err := net.Interfaces()
	if err != nil {
		return ""
	}
	for _, ifi := range ifaces {
		if ifi.Flags&net.FlagLoopback != 0 || ifi.Flags&net.FlagUp == 0 {
			continue
		}
		addrs, _ := ifi.Addrs()
		for _, a := range addrs {
			if ipn, ok := a.(*net.IPNet); ok {
				if v4 := ipn.IP.To4(); v4 != nil && ipn.IP.IsGlobalUnicast() {
					return v4.String()
				}
			}
		}
	}
	return ""
}
