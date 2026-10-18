package main

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"sync"
	"time"
)

type relayRotation struct {
	HostPresent bool
	Host        string
	KeyPresent  bool
	Key         string
}

type heartbeatResponse struct {
	OK          bool
	PendingJobs int
	RustDesk    relayRotation
	// Present only for a managed-credential Mac on a portal that implements the 0.6.0 contract.
	RustDeskCredential rdCredentialAck
}

// client talks to the Milepost portal API over HTTPS/JSON with a bearer token — the exact same contract
// the Windows agent uses (verified against portal/public/api/{enroll,heartbeat,inventory}.php).
type client struct {
	baseURL string
	token   string
	tokenMu sync.RWMutex
	http    *http.Client
}

func (c *client) setToken(token string) { c.tokenMu.Lock(); c.token = token; c.tokenMu.Unlock() }
func (c *client) bearerToken() string   { c.tokenMu.RLock(); defer c.tokenMu.RUnlock(); return c.token }

func newClient(baseURL string) *client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	return &client{baseURL: baseURL, http: &http.Client{
		Timeout:       30 * time.Second,
		Transport:     transport,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}}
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
// whitelists it against its own registry (mp_capabilities_registry()), and old portals ignore unknown
// keys. Native command/privilege keys are added dynamically only when their local prerequisites hold.
var advertisedCapabilities = []string{"heartbeat_presence", "inventory", "macos_rustdesk_remote_in", "macos_host_health",
	"macos_rustdesk_managed_credential", "macos_rustdesk_attended"}

func currentCapabilities() []string {
	capabilities := append([]string(nil), advertisedCapabilities...)
	capabilities = append(capabilities, "native_jobs_macos", "native_telemetry_macos")
	if westyBrokerListening.Load() {
		// Only while the local companion broker is actually serving (see westy_broker.go).
		capabilities = append(capabilities, westyBrokerCapability)
	}
	return append(capabilities, platformNativeCapabilities()...)
}

// heartbeatBody builds the heartbeat payload. Pure. rustdesk_pass carries only rd.ManagedCredential:
// the in-memory copy of a password this agent just applied, offered beside a same-heartbeat
// agent_managed readiness fact until the portal echoes its digest (see rdCredentialHandoff). It is
// otherwise empty. public_ip is derived server-side from the connection, so it is not sent.
func heartbeatBody(lastUser, localIP, agentVersion string, rd rdReport) map[string]any {
	body := map[string]any{
		"last_user":        lastUser,
		"local_ip":         localIP,
		"agent_version":    agentVersion,
		"rustdesk_id":      rd.ID,
		"rustdesk_pass":    rd.ManagedCredential,
		"rustdesk_version": rd.Version,
		"capabilities":     currentCapabilities(),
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
		OK                 bool            `json:"ok"`
		PendingJobs        int             `json:"pending_jobs"`
		RustDesk           json.RawMessage `json:"rustdesk"`
		RustDeskCredential *struct {
			Digest *string `json:"digest"`
		} `json:"rustdesk_credential"`
	}
	if json.Unmarshal(body, &wire) != nil {
		return heartbeatResponse{}
	}
	response := heartbeatResponse{OK: wire.OK, PendingJobs: wire.PendingJobs}
	if wire.RustDeskCredential != nil && wire.RustDeskCredential.Digest != nil &&
		validCredentialDigest(*wire.RustDeskCredential.Digest) {
		response.RustDeskCredential = rdCredentialAck{Present: true, Digest: *wire.RustDeskCredential.Digest}
	}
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

type claimedNativeJob struct {
	ID      int64  `json:"id"`
	JobType string `json:"job_type"`
	Payload string `json:"payload"`
}

func (c *client) claimNativeJob() (*claimedNativeJob, error) {
	status, body, err := c.request(http.MethodGet, "/api/jobs.php", true, nil)
	if err != nil {
		return nil, err
	}
	if status != http.StatusOK {
		return nil, fmt.Errorf("job claim HTTP %d", status)
	}
	var response struct {
		OK  bool              `json:"ok"`
		Job *claimedNativeJob `json:"job"`
	}
	if err := json.Unmarshal(body, &response); err != nil || !response.OK {
		return nil, fmt.Errorf("job claim response invalid")
	}
	return response.Job, nil
}

func (c *client) postNativeJobResult(result nativeJobResult) (bool, error) {
	status, body, err := c.post("/api/jobs.php", true, map[string]any{
		"job_id": result.JobID, "status": result.Status, "exit_code": result.ExitCode, "output": result.Output,
	})
	if err != nil {
		return false, err
	}
	// The portal treats an identical retry as success. Every other response remains in the outbox;
	// in particular, 409 is a conflicting result and must never be silently acknowledged.
	var response struct {
		OK bool `json:"ok"`
	}
	if status == http.StatusOK && decodeClosedJSON(body, &response) == nil && response.OK {
		return true, nil
	}
	return false, fmt.Errorf("job result acknowledgement invalid (HTTP %d)", status)
}

func (c *client) postNativeTelemetry(report nativeTelemetry) error {
	status, _, err := c.post("/api/native_telemetry.php", true, map[string]any{"native_telemetry": report})
	if err != nil {
		return err
	}
	if status != http.StatusOK {
		return fmt.Errorf("native telemetry HTTP %d", status)
	}
	return nil
}

// post is the single HTTP seam: JSON body, optional bearer auth, returns status + raw body.
func (c *client) post(path string, auth bool, payload any) (int, []byte, error) {
	return c.postContext(context.Background(), path, auth, payload)
}

// postContext is post with a caller deadline (the companion broker bounds its pairing call).
func (c *client) postContext(ctx context.Context, path string, auth bool, payload any) (int, []byte, error) {
	buf, err := json.Marshal(payload)
	if err != nil {
		return 0, nil, err
	}
	return c.requestContext(ctx, http.MethodPost, path, auth, bytes.NewReader(buf))
}

func (c *client) request(method, path string, auth bool, requestBody io.Reader) (int, []byte, error) {
	return c.requestContext(context.Background(), method, path, auth, requestBody)
}

func (c *client) requestContext(ctx context.Context, method, path string, auth bool, requestBody io.Reader) (int, []byte, error) {
	req, err := http.NewRequestWithContext(ctx, method, c.baseURL+path, requestBody)
	if err != nil {
		return 0, nil, err
	}
	if method == http.MethodPost {
		req.Header.Set("Content-Type", "application/json")
	}
	req.Header.Set("User-Agent", "MilepostMacAgent/"+agentVersion)
	if token := c.bearerToken(); auth && token != "" {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer resp.Body.Close()
	body, readErr := io.ReadAll(io.LimitReader(resp.Body, (1<<20)+1))
	if readErr != nil {
		return 0, nil, readErr
	}
	if len(body) > 1<<20 {
		return 0, nil, fmt.Errorf("response exceeds bound")
	}
	return resp.StatusCode, body, nil
}
