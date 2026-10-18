package main

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/url"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"
)

const westyTestNow = int64(1_800_000_000)

var westyTestPortal = &url.URL{Scheme: "https", Host: "support.8westit.com"}

func westyTestPairing() map[string]any {
	id := strings.Repeat("a", 32)
	return map[string]any{"ok": true, "contract": "westy-desktop-v1", "pairing_id": id,
		"native_capability": strings.Repeat("b", 64), "native_url": "https://support.8westit.com/api/desktop_native.php",
		"portal_url": "https://safeharbor.8westit.com/portal/desktop.php?pair=" + id, "expires_at": westyTestNow + 1800}
}

func westyTestBody(t *testing.T, fields map[string]any) []byte {
	t.Helper()
	body, err := json.Marshal(fields)
	if err != nil {
		t.Fatal(err)
	}
	return body
}

func TestWestyPeerFromKernelRequiresOneConsoleUserAndSession(t *testing.T) {
	cred := [8]uint32{0, 501, 1, 20}
	token := [8]uint32{501, 501, 20, 501, 20, 4242, 100017, 7}
	peer, err := westyPeerFromKernel(cred, token)
	if err != nil || peer != (westyPeer{UID: 501, Session: 100017}) {
		t.Fatalf("valid console peer = %+v, %v", peer, err)
	}
	for name, mutate := range map[string]func(c, k *[8]uint32){
		"unknown xucred version":   func(c, k *[8]uint32) { c[0] = 1 },
		"effective uid differs":    func(c, k *[8]uint32) { k[1] = 502 },
		"real uid differs":         func(c, k *[8]uint32) { k[3] = 0 },
		"root peer":                func(c, k *[8]uint32) { c[1], k[1], k[3] = 0, 0, 0 },
		"system account":           func(c, k *[8]uint32) { c[1], k[1], k[3] = 500, 500, 500 },
		"uid beyond int32":         func(c, k *[8]uint32) { c[1], k[1], k[3] = 1<<31, 1<<31, 1<<31 },
		"default audit session":    func(c, k *[8]uint32) { k[6] = 0 },
		"session beyond int32":     func(c, k *[8]uint32) { k[6] = 1 << 31 },
		"unassigned audit session": func(c, k *[8]uint32) { k[6] = 0xffffffff },
	} {
		c, k := cred, token
		mutate(&c, &k)
		if _, err := westyPeerFromKernel(c, k); !errors.Is(err, errWestyPeer) {
			t.Fatalf("%s: accepted", name)
		}
	}
}

func TestWestyBrokerRequestIsExact(t *testing.T) {
	for line, want := range map[string]string{
		`{"contract":"westy-desktop-v1","action":"pair"}` + "\n":          "pair",
		`{"action":"remote_status","contract":"westy-desktop-v1"}` + "\n": "remote_status",
	} {
		if got, ok := parseWestyBrokerRequest([]byte(line)); !ok || got != want {
			t.Fatalf("%q = %q %v", line, got, ok)
		}
	}
	for _, line := range []string{
		`{"contract":"westy-desktop-v1","action":"pair","token":"x"}`,
		`{"contract":"westy-desktop-v1"}`,
		`{"contract":"westy-desktop-v2","action":"pair"}`,
		`{"contract":"westy-desktop-v1","action":"shell"}`,
		`{"contract":"westy-desktop-v1","action":"pair"} {}`,
		`{"contract":"westy-desktop-v1","action":1}`,
		`["westy-desktop-v1","pair"]`,
		`null`,
	} {
		if _, ok := parseWestyBrokerRequest([]byte(line + "\n")); ok {
			t.Fatalf("accepted %q", line)
		}
	}
	if _, ok := readWestyBrokerLine(strings.NewReader(`{"contract":"westy-desktop-v1","action":"pair"}`)); ok {
		t.Fatal("a request without its newline was accepted")
	}
	if _, ok := readWestyBrokerLine(strings.NewReader(strings.Repeat(" ", westyBrokerRequestLimit) + "\n")); ok {
		t.Fatal("an oversized request was accepted")
	}
}

func TestWestyPairBodyIsTheExactMacIdentity(t *testing.T) {
	body := westyPairBody(westyPeer{UID: 501, Session: 100017})
	want := map[string]any{"contract": "westy-desktop-v1", "macos_uid": 501, "macos_session": 100017, "companion_version": "0.1.0"}
	if !reflect.DeepEqual(body, want) {
		t.Fatalf("pair body = %#v", body)
	}
}

func TestWestyPairingReplyRelaysOnlyTheValidatedAllowlist(t *testing.T) {
	reply := westyPairingReply(http.StatusOK, westyTestBody(t, westyTestPairing()), westyTestPortal, westyTestNow)
	keys := make([]string, 0, len(reply))
	for key := range reply {
		keys = append(keys, key)
	}
	sort.Strings(keys)
	if !reflect.DeepEqual(keys, []string{"contract", "expires_at", "native_capability", "native_url", "ok", "pairing_id", "portal_url"}) ||
		reply["ok"] != true || reply["pairing_id"] != strings.Repeat("a", 32) {
		t.Fatalf("valid pairing reply = %#v", reply)
	}
	invalid := map[string]func(map[string]any){
		"unknown key":           func(f map[string]any) { f["token"] = "agent bearer" },
		"reason beside success": func(f map[string]any) { f["reason"] = "x" },
		"missing capability":    func(f map[string]any) { delete(f, "native_capability") },
		"wrong contract":        func(f map[string]any) { f["contract"] = "westy-desktop-v2" },
		"uppercase pairing id":  func(f map[string]any) { f["pairing_id"] = strings.Repeat("A", 32) },
		"short capability":      func(f map[string]any) { f["native_capability"] = strings.Repeat("b", 63) },
		"foreign native host":   func(f map[string]any) { f["native_url"] = "https://attacker.example/api/desktop_native.php" },
		"native over http":      func(f map[string]any) { f["native_url"] = "http://support.8westit.com/api/desktop_native.php" },
		"native with query":     func(f map[string]any) { f["native_url"] = "https://support.8westit.com/api/desktop_native.php?x=1" },
		"native with userinfo":  func(f map[string]any) { f["native_url"] = "https://u@support.8westit.com/api/desktop_native.php" },
		"native with port":      func(f map[string]any) { f["native_url"] = "https://support.8westit.com:8443/api/desktop_native.php" },
		"native other path":     func(f map[string]any) { f["native_url"] = "https://support.8westit.com/api/heartbeat.php" },
		"portal for other pair": func(f map[string]any) {
			f["portal_url"] = "https://safeharbor.8westit.com/portal/desktop.php?pair=" + strings.Repeat("c", 32)
		},
		"portal extra query": func(f map[string]any) { f["portal_url"] = f["portal_url"].(string) + "&next=https://x" },
		"portal fragment":    func(f map[string]any) { f["portal_url"] = f["portal_url"].(string) + "#x" },
		"portal other path": func(f map[string]any) {
			f["portal_url"] = "https://safeharbor.8westit.com/login.php?pair=" + strings.Repeat("a", 32)
		},
		"portal over http": func(f map[string]any) {
			f["portal_url"] = "http://safeharbor.8westit.com/portal/desktop.php?pair=" + strings.Repeat("a", 32)
		},
		"expired":                 func(f map[string]any) { f["expires_at"] = westyTestNow },
		"beyond the hour":         func(f map[string]any) { f["expires_at"] = westyTestNow + 3601 },
		"fractional expiry":       func(f map[string]any) { f["expires_at"] = float64(westyTestNow) + 0.5 },
		"string ok":               func(f map[string]any) { f["ok"] = "true" },
		"encoded native path":     func(f map[string]any) { f["native_url"] = "https://support.8westit.com/api/desktop%5Fnative.php" },
		"whitespace in portal":    func(f map[string]any) { f["portal_url"] = " " + f["portal_url"].(string) },
		"backslash native":        func(f map[string]any) { f["native_url"] = `https://support.8westit.com\api/desktop_native.php` },
		"empty native host":       func(f map[string]any) { f["native_url"] = "https:///api/desktop_native.php" },
		"capability not a string": func(f map[string]any) { f["native_capability"] = 7 },
	}
	for name, mutate := range invalid {
		fields := westyTestPairing()
		mutate(fields)
		got := westyPairingReply(http.StatusOK, westyTestBody(t, fields), westyTestPortal, westyTestNow)
		if !reflect.DeepEqual(got, westyRefusal("pairing_invalid")) {
			t.Fatalf("%s: %#v", name, got)
		}
	}
	for name, tc := range map[string]struct {
		status int
		body   string
		reason string
	}{
		"portal refusal relayed":     {http.StatusForbidden, `{"ok":false,"reason":"device_unavailable"}`, "device_unavailable"},
		"rate limit relayed":         {http.StatusTooManyRequests, `{"ok":false,"reason":"rate_limit"}`, "rate_limit"},
		"agent auth error":           {http.StatusUnauthorized, `{"ok":false,"error":"Unauthorized"}`, "pairing_backend_unavailable"},
		"untrusted reason grammar":   {http.StatusForbidden, `{"ok":false,"reason":"<script>"}`, "pairing_backend_unavailable"},
		"html error page":            {http.StatusBadGateway, `<html>bad gateway</html>`, "pairing_backend_unavailable"},
		"non-200 claiming success":   {http.StatusForbidden, `{"ok":true,"reason":"x"}`, "pairing_backend_unavailable"},
		"200 refusal relayed":        {http.StatusOK, `{"ok":false,"reason":"capability_disabled"}`, "capability_disabled"},
		"200 refusal without reason": {http.StatusOK, `{"ok":false}`, "pairing_unavailable"},
		"200 non-object":             {http.StatusOK, `[]`, "pairing_invalid"},
		"200 empty":                  {http.StatusOK, ``, "pairing_invalid"},
		"200 oversized":              {http.StatusOK, `{"ok":false,"reason":"` + strings.Repeat("a", westyBrokerReplyLimit) + `"}`, "pairing_invalid"},
	} {
		got := westyPairingReply(tc.status, []byte(tc.body), westyTestPortal, westyTestNow)
		if !reflect.DeepEqual(got, westyRefusal(tc.reason)) {
			t.Fatalf("%s: %#v", name, got)
		}
	}
}

func TestWestyRemoteStatusIsBoundToTheConsoleUser(t *testing.T) {
	rep := foldRemoteFacts(remoteProbeFacts{InstalledKnown: true, Installed: true, Version: rustDeskVersionPinned,
		MachineServiceKnown: true, MachineServiceUp: true, ConsoleKnown: true, ConsoleUser: "pat", ConsoleUID: 501,
		SessionServerKnown: true, SessionServerUp: true, DeviceIDKnown: true, DeviceID: "123456789"}, time.Unix(westyTestNow, 0))
	got := westyRemoteStatusFrom(&rep, remoteProbeInput{ConsoleUID: 501}, 501)
	want := westyRemoteStatus{Installed: "present", MachineService: "running", SessionServer: "running", Approval: "unknown", DeviceID: "123456789"}
	if got != want {
		t.Fatalf("console status = %+v", got)
	}
	for name, status := range map[string]westyRemoteStatus{
		"no snapshot yet":      westyRemoteStatusFrom(nil, remoteProbeInput{ConsoleUID: 501}, 501),
		"another console user": westyRemoteStatusFrom(&rep, remoteProbeInput{ConsoleUID: 502}, 501),
		"another peer user":    westyRemoteStatusFrom(&rep, remoteProbeInput{ConsoleUID: 501}, 502),
		"no console user":      westyRemoteStatusFrom(&rep, remoteProbeInput{ConsoleUID: 0}, 0),
		"no console in snapshot": func() westyRemoteStatus {
			empty := foldRemoteFacts(remoteProbeFacts{ConsoleKnown: true}, time.Unix(westyTestNow, 0))
			return westyRemoteStatusFrom(&empty, remoteProbeInput{ConsoleUID: 501}, 501)
		}(),
	} {
		if status != unknownWestyRemoteStatus() || status.DeviceID != "" {
			t.Fatalf("%s leaked %+v", name, status)
		}
	}
	encoded, _ := json.Marshal(got)
	if strings.Contains(string(encoded), "credential") || strings.Contains(string(encoded), "relay") {
		t.Fatalf("remote status carries non-setup state: %s", encoded)
	}
}

type westyTestHarness struct {
	clock     time.Time
	console   int
	peers     []westyPeer
	peerCalls int
	pairs     []westyPeer
	status    int
	body      []byte
	pairErr   error
	onPair    func()
}

func (h *westyTestHarness) broker() *westyBroker {
	return newWestyBroker(westyBrokerDeps{
		peer: func(net.Conn) (westyPeer, error) {
			if len(h.peers) == 0 {
				return westyPeer{}, errWestyPeer
			}
			peer := h.peers[min(h.peerCalls, len(h.peers)-1)]
			h.peerCalls++
			return peer, nil
		},
		consoleUID: func() int { return h.console },
		pair: func(ctx context.Context, peer westyPeer) (int, []byte, error) {
			if _, ok := ctx.Deadline(); !ok {
				return 0, nil, errors.New("pairing call has no deadline")
			}
			h.pairs = append(h.pairs, peer)
			if h.onPair != nil {
				h.onPair()
			}
			return h.status, h.body, h.pairErr
		},
		remote: func(uid int) westyRemoteStatus {
			return westyRemoteStatus{Installed: "present", MachineService: "running", SessionServer: "running",
				Approval: "click_allowed", DeviceID: "123456789"}
		},
		portal: westyTestPortal,
		now:    func() time.Time { return h.clock },
	})
}

// exchange runs one connection through serve and returns the raw reply ("" when the broker closed
// without replying).
func westyExchange(t *testing.T, broker *westyBroker, request string) string {
	t.Helper()
	client, server := net.Pipe()
	done := make(chan struct{})
	go func() { broker.serve(server); close(done) }()
	_ = client.SetDeadline(time.Now().Add(5 * time.Second))
	go func() { _, _ = io.WriteString(client, request) }()
	reply, _ := io.ReadAll(client)
	_ = client.Close()
	<-done
	return string(reply)
}

func TestWestyBrokerServesOnlyTheConsoleUser(t *testing.T) {
	pair := `{"contract":"westy-desktop-v1","action":"pair"}` + "\n"
	h := &westyTestHarness{clock: time.Unix(westyTestNow, 0), console: 501, peers: []westyPeer{{UID: 501, Session: 100017}},
		status: http.StatusOK}
	h.body = westyTestBody(t, westyTestPairing())
	broker := h.broker()

	var reply map[string]any
	if err := json.Unmarshal([]byte(westyExchange(t, broker, pair)), &reply); err != nil || reply["ok"] != true ||
		reply["native_capability"] != strings.Repeat("b", 64) {
		t.Fatalf("console pairing reply = %#v %v", reply, err)
	}
	if len(h.pairs) != 1 || h.pairs[0] != (westyPeer{UID: 501, Session: 100017}) {
		t.Fatalf("portal pairing identity = %+v", h.pairs)
	}
	if got := westyExchange(t, broker, pair); got != `{"ok":false,"reason":"rate_limit"}`+"\n" || len(h.pairs) != 1 {
		t.Fatalf("pairing inside the spacing window = %q", got)
	}
	h.clock = h.clock.Add(westyBrokerPairSpacing)
	if got := westyExchange(t, broker, pair); !strings.HasPrefix(got, `{"contract":"westy-desktop-v1"`) || len(h.pairs) != 2 {
		t.Fatalf("pairing after the spacing window = %q", got)
	}

	status := westyExchange(t, broker, `{"contract":"westy-desktop-v1","action":"remote_status"}`+"\n")
	if status != `{"ok":true,"remote":{"installed":"present","machine_service":"running","session_server":"running","approval":"click_allowed","device_id":"123456789"}}`+"\n" {
		t.Fatalf("remote status = %q", status)
	}
	if got := westyExchange(t, broker, `{"contract":"westy-desktop-v1","action":"remote_status"}`+"\n"); got != `{"ok":false,"reason":"rate_limit"}`+"\n" {
		t.Fatalf("status inside the spacing window = %q", got)
	}

	h.clock = h.clock.Add(time.Minute)
	h.peers, h.peerCalls = []westyPeer{{UID: 502, Session: 100020}}, 0
	if got := westyExchange(t, broker, pair); got != "" || len(h.pairs) != 2 {
		t.Fatalf("another user's process received %q", got)
	}
	h.peers, h.peerCalls = nil, 0
	if got := westyExchange(t, broker, pair); got != "" {
		t.Fatalf("an unidentified peer received %q", got)
	}
	h.peers, h.peerCalls = []westyPeer{{UID: 501, Session: 100017}, {UID: 501, Session: 100099}}, 0
	if got := westyExchange(t, broker, pair); got != "" || len(h.pairs) != 2 {
		t.Fatalf("a request written from another login session received %q", got)
	}
	h.peers, h.peerCalls = []westyPeer{{UID: 501, Session: 100017}}, 0
	for _, request := range []string{`{"contract":"westy-desktop-v1","action":"terminal"}` + "\n",
		`{"contract":"westy-desktop-v1","action":"pair"}`, "\n", strings.Repeat("x", 300) + "\n"} {
		h.peerCalls = 0
		if got := westyExchange(t, broker, request); got != "" {
			t.Fatalf("malformed request %q received %q", request, got)
		}
	}
	if len(h.pairs) != 2 {
		t.Fatalf("a refused request reached the portal: %+v", h.pairs)
	}

	h.peerCalls = 0
	h.onPair = func() { h.console = 0 }
	if got := westyExchange(t, broker, pair); got != "" || len(h.pairs) != 3 {
		t.Fatalf("a pairing was handed over after the console changed: %q", got)
	}
	h.onPair, h.console = nil, 501
	h.clock = h.clock.Add(time.Minute)
	h.peerCalls, h.pairErr = 0, errors.New("network down")
	if got := westyExchange(t, broker, pair); got != `{"ok":false,"reason":"pairing_backend_unavailable"}`+"\n" {
		t.Fatalf("portal failure reply = %q", got)
	}
}

func TestWestyCapabilityIsAdvertisedOnlyWhileTheBrokerServes(t *testing.T) {
	defer westyBrokerListening.Store(westyBrokerListening.Load())
	has := func() bool {
		for _, capability := range currentCapabilities() {
			if capability == westyBrokerCapability {
				return true
			}
		}
		return false
	}
	westyBrokerListening.Store(false)
	if has() {
		t.Fatal("capability advertised without a listening broker")
	}
	westyBrokerListening.Store(true)
	if !has() {
		t.Fatal("listening broker is not advertised")
	}
}
