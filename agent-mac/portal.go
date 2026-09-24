package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"
)

type relayRotation struct {
	HostPresent bool
	Host        string
	KeyPresent  bool
	Key         string
}

type heartbeatResponse struct {
	PendingJobs int
	RustDesk    relayRotation
}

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
var advertisedCapabilities = []string{"heartbeat_presence", "inventory", "macos_rustdesk_remote_in", "macos_host_health"}

// heartbeatBody builds the heartbeat payload. Pure. The historical rustdesk_pass key is always empty
// for Mac 0.3.0; rustdesk_status.remote carries credential presence without exposing its value.
// public_ip is derived server-side from the connection, so it is not sent.
func heartbeatBody(lastUser, localIP, agentVersion string, rd rdReport) map[string]any {
	body := map[string]any{
		"last_user":        lastUser,
		"local_ip":         localIP,
		"agent_version":    agentVersion,
		"rustdesk_id":      rd.ID,
		"rustdesk_pass":    "", // Mac credentials are never transmitted; key retained for old portals.
		"rustdesk_version": rd.Version,
		"capabilities":     advertisedCapabilities,
	}
	if rd.Status != nil {
		body["rustdesk_status"] = rd.Status
	}
	return body
}

// enrollResponse is the subset of the enroll reply we consume. Remaining unknown keys (realtime_url,
// update, …) are ignored. M1 consumes the RustDesk relay block.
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

// parseHeartbeatResponse deliberately preserves key presence. A present empty string is a policy
// rotation that clears the old relay value; an absent or non-string key leaves that value unchanged.
func parseHeartbeatResponse(body []byte) heartbeatResponse {
	var wire struct {
		PendingJobs int             `json:"pending_jobs"`
		RustDesk    json.RawMessage `json:"rustdesk"`
	}
	if json.Unmarshal(body, &wire) != nil {
		return heartbeatResponse{}
	}
	response := heartbeatResponse{PendingJobs: wire.PendingJobs}
	if len(wire.RustDesk) == 0 || bytes.Equal(bytes.TrimSpace(wire.RustDesk), []byte("null")) {
		return response
	}
	var relay map[string]json.RawMessage
	if json.Unmarshal(wire.RustDesk, &relay) != nil {
		return response
	}
	if raw, ok := relay["relay_host"]; ok && !bytes.Equal(bytes.TrimSpace(raw), []byte("null")) {
		var value string
		if json.Unmarshal(raw, &value) == nil {
			response.RustDesk.HostPresent = true
			response.RustDesk.Host = value
		}
	}
	if raw, ok := relay["relay_key"]; ok && !bytes.Equal(bytes.TrimSpace(raw), []byte("null")) {
		var value string
		if json.Unmarshal(raw, &value) == nil {
			response.RustDesk.KeyPresent = true
			response.RustDesk.Key = value
		}
	}
	return response
}

// heartbeat reports liveness. The relay block is advisory configuration from the authenticated
// portal response; callers persist rotations before scheduling provisioning.
func (c *client) heartbeat(lastUser, localIP, agentVersion string, rd rdReport) (status int, response heartbeatResponse, err error) {
	st, body, err := c.post("/api/heartbeat.php", true, heartbeatBody(lastUser, localIP, agentVersion, rd))
	if err != nil {
		return 0, heartbeatResponse{}, err
	}
	return st, parseHeartbeatResponse(body), nil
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
