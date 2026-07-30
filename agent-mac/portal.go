package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"
)

// client talks to the Milepost portal API over HTTPS/JSON with a bearer token — the exact same contract
// the Windows agent uses (verified against portal/public/api/{enroll,heartbeat,inventory}.php).
type client struct {
	baseURL string
	token   string
	http    *http.Client
}

func newClient(baseURL string) *client {
	return &client{baseURL: baseURL, http: &http.Client{Timeout: 30 * time.Second}}
}

// enrollBody builds the enroll request payload. Pure (no I/O) so it is unit-tested.
func enrollBody(enrollKey, agentUID, hostname, osName, osVersion, agentVersion string) map[string]any {
	return map[string]any{
		"enrollment_key": enrollKey,
		"agent_uid":      agentUID,
		"hostname":       hostname,
		"os_name":        osName,
		"os_version":     osVersion,
		"agent_version":  agentVersion,
	}
}

// advertisedCapabilities is the capability set this build reports on every heartbeat (Phase 6 R3).
// A compile-time constant on purpose — the set is version-pinned by construction, the portal
// whitelists it against its own registry (mp_capabilities_registry()), and old portals ignore the
// unknown key. The Mac agent heartbeats, uploads inventory, and provisions RustDesk remote-in; it
// still does NOT run jobs, metrics, or self-update, so those keys stay absent.
var advertisedCapabilities = []string{"heartbeat_presence", "inventory"}

// heartbeatBody builds the heartbeat payload. Pure. Slice 7.2 adds the RustDesk fields with the
// Windows reliability semantics: rustdesk_pass is "" unless the password verifiably applied, and the
// server's CASE guard keeps the prior stored value on "". public_ip is derived server-side from the
// connection, so it is not sent.
func heartbeatBody(lastUser, localIP, agentVersion string, rd rdReport) map[string]any {
	body := map[string]any{
		"last_user":        lastUser,
		"local_ip":         localIP,
		"agent_version":    agentVersion,
		"rustdesk_id":      rd.ID,
		"rustdesk_pass":    rd.Pass,
		"rustdesk_version": rd.Version,
		"capabilities":     advertisedCapabilities,
	}
	if rd.Status != nil {
		body["rustdesk_status"] = rd.Status
	}
	return body
}

// enrollResponse is the subset of the enroll reply we consume. Remaining unknown keys (realtime_url,
// update, …) are ignored. Slice 7.2 consumes the rustdesk relay block.
type enrollResponse struct {
	OK            bool   `json:"ok"`
	Token         string `json:"token"`
	HeartbeatSecs int    `json:"heartbeat_secs"`
	Error         string `json:"error"`
	RustDesk      struct {
		RelayHost string `json:"relay_host"`
		RelayKey  string `json:"relay_key"`
	} `json:"rustdesk"`
}

// parseEnrollResponse maps an HTTP status + body to the token (and heartbeat cadence) or a clear error.
// Pure — the network call is separate — so success/failure handling is unit-tested.
func parseEnrollResponse(status int, body []byte) (enrollResponse, error) {
	var r enrollResponse
	if err := json.Unmarshal(body, &r); err != nil {
		return r, fmt.Errorf("enroll: unreadable response (HTTP %d)", status)
	}
	if status != http.StatusOK || !r.OK || r.Token == "" {
		msg := r.Error
		if msg == "" {
			msg = fmt.Sprintf("HTTP %d", status)
		}
		return r, fmt.Errorf("enroll rejected: %s", msg)
	}
	if r.HeartbeatSecs <= 0 {
		r.HeartbeatSecs = 60
	}
	return r, nil
}

// enroll presents the enrollment key + UUID, returns the issued token and heartbeat cadence.
func (c *client) enroll(enrollKey, agentUID, hostname, osName, osVersion, agentVersion string) (enrollResponse, error) {
	status, body, err := c.post("/api/enroll.php", false, enrollBody(enrollKey, agentUID, hostname, osName, osVersion, agentVersion))
	if err != nil {
		return enrollResponse{}, err
	}
	return parseEnrollResponse(status, body)
}

// heartbeat reports liveness. Returns pending job count and the HTTP status (401 => token no longer valid).
func (c *client) heartbeat(lastUser, localIP, agentVersion string, rd rdReport) (status int, pending int, err error) {
	st, body, err := c.post("/api/heartbeat.php", true, heartbeatBody(lastUser, localIP, agentVersion, rd))
	if err != nil {
		return 0, 0, err
	}
	var r struct {
		OK          bool `json:"ok"`
		PendingJobs int  `json:"pending_jobs"`
	}
	_ = json.Unmarshal(body, &r) // pending count is advisory; a decode miss is non-fatal
	return st, r.PendingJobs, nil
}

// postInventory uploads the current inventory snapshot.
func (c *client) postInventory(inv map[string]any) (int, error) {
	st, _, err := c.post("/api/inventory.php", true, inv)
	return st, err
}

// post is the single HTTP seam: JSON body, optional bearer auth, returns status + raw body.
func (c *client) post(path string, auth bool, payload any) (int, []byte, error) {
	buf, err := json.Marshal(payload)
	if err != nil {
		return 0, nil, err
	}
	req, err := http.NewRequest(http.MethodPost, c.baseURL+path, bytes.NewReader(buf))
	if err != nil {
		return 0, nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", "MilepostMacAgent/"+agentVersion)
	if auth && c.token != "" {
		req.Header.Set("Authorization", "Bearer "+c.token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	return resp.StatusCode, body, nil
}
