package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// Westy Companion for Mac pairing broker (0.6.0). The companion runs in the console user's login
// session and cannot hold the agent bearer token, so it asks this root agent over a local Unix socket.
// The broker serves exactly two requests: "pair" (mint one westy-desktop-v1 pairing through the
// agent-authenticated portal endpoint) and "remote_status" (enum-only RustDesk setup facts for the
// companion's Remote support helper). There is no observation, input, shell, file, token-export or
// arbitrary HTTP path. The portal keeps every Mac pairing chat-only (presence, bind, state, renew, stop).
//
// Peer identity comes from the kernel, never from the request: LOCAL_PEERCRED (captured at connect)
// supplies the UID, LOCAL_PEERTOKEN the audit session, and both must name the current console user.
// Without a code-signing peer check (no cgo), any process of that user can pair — acceptable only
// because a Mac pairing carries no execution authority. Any future Mac execution path must add a
// signed-peer check first.
const (
	westyBrokerContract        = "westy-desktop-v1"
	westyCompanionVersion      = "0.1.0"
	westyBrokerSocketDir       = "/var/run/com.8westit.agent"
	westyBrokerSocketPath      = westyBrokerSocketDir + "/westy.sock"
	westyBrokerCapability      = "macos_westy_companion"
	westyBrokerRequestLimit    = 256
	westyBrokerReplyLimit      = 8192
	westyBrokerRequestTimeout  = 2 * time.Second
	westyBrokerExchangeTimeout = 15 * time.Second
	westyBrokerPortalTimeout   = 10 * time.Second
	westyBrokerPairSpacing     = 5 * time.Second
	westyBrokerStatusSpacing   = time.Second
	westyBrokerRetryDelay      = 5 * time.Minute
	westyPairingMaxLifetime    = int64(3600)
	westyMinimumUserUID        = 501
	westyMaximumKernelID       = 2147483647
	westyNativePath            = "/api/desktop_native.php"
	westyPortalPath            = "/portal/desktop.php"
)

// westyBrokerListening gates the capability advertisement: the portal admits a Mac pairing only for a
// stable 0.6.0+ agent that says its broker is actually serving.
var westyBrokerListening atomic.Bool

var (
	westyHexID         = regexp.MustCompile(`\A[a-f0-9]{32}\z`)
	westyHexCapability = regexp.MustCompile(`\A[a-f0-9]{64}\z`)
	westyReasonToken   = regexp.MustCompile(`\A[a-z][a-z0-9_]{0,47}\z`)
	errWestyPeer       = errors.New("westy companion peer rejected")
)

// westyPeer is the kernel-attested identity of a connected companion.
type westyPeer struct {
	UID     int
	Session int
}

// westyPeerFromKernel validates the raw LOCAL_PEERCRED (struct xucred, first 32 bytes) and
// LOCAL_PEERTOKEN (audit_token_t) words. Pure, so it is unit-tested on every platform.
// xucred: [0]=cr_version [1]=cr_uid. audit_token_t: [1]=euid [3]=ruid [6]=asid.
func westyPeerFromKernel(cred, token [8]uint32) (westyPeer, error) {
	uid := cred[1]
	if cred[0] != 0 || token[1] != uid || token[3] != uid {
		return westyPeer{}, errWestyPeer
	}
	if uid < westyMinimumUserUID || uid > westyMaximumKernelID {
		return westyPeer{}, errWestyPeer
	}
	session := token[6]
	if session < 1 || session > westyMaximumKernelID {
		return westyPeer{}, errWestyPeer
	}
	return westyPeer{UID: int(uid), Session: int(session)}, nil
}

// westyRemoteStatus is the companion's view of this Mac's RustDesk setup. Every field is a fixed
// enum from the agent's own readiness snapshot, plus the RustDesk ID the console user can already
// see in the RustDesk window. It never carries credential, relay or policy state.
type westyRemoteStatus struct {
	Installed      string `json:"installed"`
	MachineService string `json:"machine_service"`
	SessionServer  string `json:"session_server"`
	Approval       string `json:"approval"`
	DeviceID       string `json:"device_id"`
}

func unknownWestyRemoteStatus() westyRemoteStatus {
	return westyRemoteStatus{Installed: "unknown", MachineService: "unknown", SessionServer: "unknown", Approval: "unknown"}
}

// westyRemoteStatusFrom projects a readiness snapshot. A snapshot bound to another console user (or
// none yet) reports unknown, so one user can never read another user's RustDesk ID.
func westyRemoteStatusFrom(rep *remoteEndpointReport, input remoteProbeInput, uid int) westyRemoteStatus {
	if rep == nil || uid < westyMinimumUserUID || input.ConsoleUID != uid || rep.Runtime.SessionKind != "console_user" {
		return unknownWestyRemoteStatus()
	}
	status := westyRemoteStatus{Installed: rep.Artifact.Installed, MachineService: rep.Runtime.MachineService,
		SessionServer: rep.Runtime.SessionServer, Approval: rep.Configuration.Approval}
	if rep.Identity.DeviceID == "present" && validRustDeskID(rep.observedDeviceID) {
		status.DeviceID = rep.observedDeviceID
	}
	return status
}

type westyBrokerDeps struct {
	peer       func(net.Conn) (westyPeer, error)
	consoleUID func() int
	pair       func(ctx context.Context, peer westyPeer) (int, []byte, error)
	remote     func(uid int) westyRemoteStatus
	portal     *url.URL
	now        func() time.Time
}

type westyBroker struct {
	deps       westyBrokerDeps
	mu         sync.Mutex
	nextPair   time.Time
	nextStatus time.Time
}

func newWestyBroker(deps westyBrokerDeps) *westyBroker {
	if deps.now == nil {
		deps.now = time.Now
	}
	return &westyBroker{deps: deps}
}

// parseWestyBrokerRequest accepts exactly {"contract":"westy-desktop-v1","action":"pair"|"remote_status"}.
func parseWestyBrokerRequest(line []byte) (string, bool) {
	var fields map[string]json.RawMessage
	decoder := json.NewDecoder(bytes.NewReader(line))
	if decoder.Decode(&fields) != nil || len(fields) != 2 {
		return "", false
	}
	if _, err := decoder.Token(); err != io.EOF {
		return "", false
	}
	var contract, action string
	if json.Unmarshal(fields["contract"], &contract) != nil || json.Unmarshal(fields["action"], &action) != nil {
		return "", false
	}
	if contract != westyBrokerContract || (action != "pair" && action != "remote_status") {
		return "", false
	}
	return action, true
}

// readWestyBrokerLine reads one newline-terminated request of at most westyBrokerRequestLimit bytes.
func readWestyBrokerLine(r io.Reader) ([]byte, bool) {
	line, err := bufio.NewReader(io.LimitReader(r, westyBrokerRequestLimit)).ReadBytes('\n')
	if err != nil || len(line) < 2 {
		return nil, false
	}
	return line, true
}

// serve handles one connection: verify the kernel peer, read one exact request, write one reply.
// Connections are served one at a time, so a slow client can only delay its own console user.
func (b *westyBroker) serve(conn net.Conn) {
	defer conn.Close()
	started := time.Now() // I/O deadlines use the real clock; deps.now drives only policy time.
	_ = conn.SetDeadline(started.Add(westyBrokerExchangeTimeout))
	peer, err := b.deps.peer(conn)
	if err != nil || peer.UID != b.deps.consoleUID() {
		return // Not the console user: close without a reply.
	}
	_ = conn.SetReadDeadline(started.Add(westyBrokerRequestTimeout))
	line, ok := readWestyBrokerLine(conn)
	if !ok {
		return
	}
	// Re-read the kernel identity after the exact request arrived: the process that wrote it must be
	// the same console user and login session that connected.
	if writer, err := b.deps.peer(conn); err != nil || writer != peer {
		return
	}
	action, ok := parseWestyBrokerRequest(line)
	if !ok {
		return
	}
	var reply map[string]any
	switch action {
	case "remote_status":
		if !b.admit(&b.nextStatus, westyBrokerStatusSpacing) {
			reply = westyRefusal("rate_limit")
		} else {
			reply = map[string]any{"ok": true, "remote": b.deps.remote(peer.UID)}
		}
	case "pair":
		if !b.admit(&b.nextPair, westyBrokerPairSpacing) {
			reply = westyRefusal("rate_limit")
		} else {
			reply = b.pair(peer)
		}
	}
	// The console may have changed while the portal call ran: never hand a pairing to a former user.
	if peer.UID != b.deps.consoleUID() {
		return
	}
	encoded, err := json.Marshal(reply)
	if err != nil || len(encoded)+1 > westyBrokerReplyLimit {
		return
	}
	_, _ = conn.Write(append(encoded, '\n'))
}

func (b *westyBroker) admit(next *time.Time, spacing time.Duration) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	now := b.deps.now()
	if now.Before(*next) {
		return false
	}
	*next = now.Add(spacing)
	return true
}

func westyRefusal(reason string) map[string]any { return map[string]any{"ok": false, "reason": reason} }

func (b *westyBroker) pair(peer westyPeer) map[string]any {
	ctx, cancel := context.WithTimeout(context.Background(), westyBrokerPortalTimeout)
	defer cancel()
	status, body, err := b.deps.pair(ctx, peer)
	if err != nil {
		return westyRefusal("pairing_backend_unavailable")
	}
	return westyPairingReply(status, body, b.deps.portal, b.deps.now().Unix())
}

// westyPairingReply validates the portal's reply against the exact westy-desktop-v1 allowlist and
// returns only those keys. Every other outcome is a refusal carrying one fixed-grammar reason token.
func westyPairingReply(status int, body []byte, portal *url.URL, now int64) map[string]any {
	fields, ok := westyReplyFields(body)
	if status != http.StatusOK {
		// desktop_http_fail replies {"ok":false,"reason":"..."}; anything else is an unavailable backend.
		var refused bool
		var reason string
		if !ok || len(fields) != 2 || json.Unmarshal(fields["ok"], &refused) != nil || refused ||
			json.Unmarshal(fields["reason"], &reason) != nil || !westyReasonToken.MatchString(reason) {
			return westyRefusal("pairing_backend_unavailable")
		}
		return westyRefusal(reason)
	}
	var accepted bool
	if !ok || json.Unmarshal(fields["ok"], &accepted) != nil {
		return westyRefusal("pairing_invalid")
	}
	if !accepted {
		var reason string
		if json.Unmarshal(fields["reason"], &reason) != nil || !westyReasonToken.MatchString(reason) {
			reason = "pairing_unavailable"
		}
		return westyRefusal(reason)
	}
	var contract, pairingID, capability, nativeURL, portalURL string
	var expiresAt int64
	for _, item := range []struct {
		key    string
		target any
	}{{"contract", &contract}, {"pairing_id", &pairingID}, {"native_capability", &capability},
		{"native_url", &nativeURL}, {"portal_url", &portalURL}, {"expires_at", &expiresAt}} {
		raw, present := fields[item.key]
		if !present || json.Unmarshal(raw, item.target) != nil {
			return westyRefusal("pairing_invalid")
		}
	}
	if _, present := fields["reason"]; present || contract != westyBrokerContract || !westyHexID.MatchString(pairingID) ||
		!westyHexCapability.MatchString(capability) || expiresAt <= now || expiresAt > now+westyPairingMaxLifetime ||
		!westyNativeURLAllowed(nativeURL, portal) || !westyPortalURLAllowed(portalURL, pairingID) {
		return westyRefusal("pairing_invalid")
	}
	return map[string]any{"ok": true, "contract": contract, "pairing_id": pairingID, "native_capability": capability,
		"native_url": nativeURL, "portal_url": portalURL, "expires_at": expiresAt}
}

// westyReplyFields decodes one bounded JSON object whose keys are all on the pairing allowlist.
func westyReplyFields(body []byte) (map[string]json.RawMessage, bool) {
	var fields map[string]json.RawMessage
	if len(body) == 0 || len(body) > westyBrokerReplyLimit || json.Unmarshal(body, &fields) != nil || fields == nil {
		return nil, false
	}
	allowed := map[string]bool{"ok": true, "reason": true, "contract": true, "pairing_id": true,
		"native_capability": true, "native_url": true, "portal_url": true, "expires_at": true}
	for key := range fields {
		if !allowed[key] {
			return nil, false
		}
	}
	return fields, true
}

// westyNativeURLAllowed pins the native endpoint to this agent's own portal origin: the companion
// sends its capability nowhere else.
func westyNativeURLAllowed(raw string, portal *url.URL) bool {
	parsed, ok := westyStrictHTTPSURL(raw)
	return ok && portal != nil && strings.EqualFold(parsed.Host, portal.Host) && parsed.Path == westyNativePath && parsed.RawQuery == ""
}

// westyPortalURLAllowed accepts only the Safeharbor desktop page for exactly this pairing.
func westyPortalURLAllowed(raw, pairingID string) bool {
	parsed, ok := westyStrictHTTPSURL(raw)
	return ok && parsed.Path == westyPortalPath && parsed.RawQuery == "pair="+pairingID
}

func westyStrictHTTPSURL(raw string) (*url.URL, bool) {
	if len(raw) > 512 || strings.ContainsAny(raw, " \t\r\n\\") {
		return nil, false
	}
	parsed, err := url.Parse(raw)
	if err != nil || parsed.Scheme != "https" || parsed.Host == "" || parsed.User != nil || parsed.Fragment != "" ||
		parsed.Opaque != "" || parsed.Port() != "" || parsed.RawPath != "" {
		return nil, false
	}
	return parsed, true
}

// westyPairBody is the exact westy-desktop-v1 Mac pairing identity. Pure.
func westyPairBody(peer westyPeer) map[string]any {
	return map[string]any{"contract": westyBrokerContract, "macos_uid": peer.UID, "macos_session": peer.Session,
		"companion_version": westyCompanionVersion}
}

// newAgentWestyBroker wires the broker to this agent's portal client and readiness snapshot.
func newAgentWestyBroker(cli *client, portalURL string, probe *remoteProbeCache) (*westyBroker, bool) {
	portal, err := url.Parse(portalURL)
	if err != nil || portal.Scheme != "https" || portal.Host == "" {
		return nil, false
	}
	return newWestyBroker(westyBrokerDeps{
		peer:       westyPeerIdentity,
		consoleUID: func() int { return currentConsoleSession().UID },
		pair: func(ctx context.Context, peer westyPeer) (int, []byte, error) {
			return cli.postContext(ctx, "/api/desktop_pair.php", true, westyPairBody(peer))
		},
		remote: func(uid int) westyRemoteStatus {
			return westyRemoteStatusFrom(probe.snapshot(), probe.inputSnapshot(), uid)
		},
		portal: portal,
	}), true
}

// startWestyBroker binds the socket before the first heartbeat (so that heartbeat can already
// advertise the capability), then serves and re-listens in the background for the agent's life.
// Failure is optional-feature failure: it is logged, the capability is withdrawn, and the core
// agent keeps running.
func startWestyBroker(ctx context.Context, cli *client, portalURL string, probe *remoteProbeCache) {
	broker, ok := newAgentWestyBroker(cli, portalURL, probe)
	if !ok {
		log.Printf("westy companion broker disabled: portal URL is not usable")
		return
	}
	listener, err := listenWestyBroker(westyBrokerSocketDir, westyBrokerSocketPath)
	go func() {
		for {
			if err != nil {
				log.Printf("westy companion broker unavailable: %v", err)
			} else {
				westyBrokerListening.Store(true)
				log.Printf("westy companion broker listening")
				stop := context.AfterFunc(ctx, func() { _ = listener.Close() })
				serveWestyListener(ctx, listener, broker)
				stop()
				westyBrokerListening.Store(false)
				_ = listener.Close()
			}
			select {
			case <-ctx.Done():
				return
			case <-time.After(westyBrokerRetryDelay):
			}
			listener, err = listenWestyBroker(westyBrokerSocketDir, westyBrokerSocketPath)
		}
	}()
}

// serveWestyListener serves connections one at a time until the listener closes or keeps failing.
func serveWestyListener(ctx context.Context, listener net.Listener, broker *westyBroker) {
	for failures := 0; failures < 10; {
		conn, err := listener.Accept()
		if err != nil {
			if ctx.Err() != nil {
				return
			}
			failures++
			select {
			case <-ctx.Done():
				return
			case <-time.After(time.Second):
			}
			continue
		}
		failures = 0
		broker.serve(conn)
	}
}
