package main

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"strings"
	"time"
)

const (
	maxRequestBytes  = 1_400_000
	maxResponseBytes = 64 * 1024
	requestTimeout   = 15 * time.Second
)

var errUnauthorized = errors.New("portal authentication rejected")

type enrollRequest struct {
	EnrollmentKey string `json:"enrollment_key"`
	AgentUID      string `json:"agent_uid"`
	Hostname      string `json:"hostname"`
	OSName        string `json:"os_name"`
	OSVersion     string `json:"os_version"`
	AgentVersion  string `json:"agent_version"`
}

type enrollResponse struct {
	OK    bool   `json:"ok"`
	Token string `json:"token"`
}

type heartbeatRequest struct {
	LastUser     string   `json:"last_user"`
	LocalIP      string   `json:"local_ip"`
	AgentVersion string   `json:"agent_version"`
	Capabilities []string `json:"capabilities"`
}

type portalClient struct {
	baseURL string
	http    *http.Client
}

func newPortalClient(baseURL string) (*portalClient, error) {
	normalized, err := normalizePortalURL(baseURL)
	if err != nil {
		return nil, err
	}
	dialer := &net.Dialer{Timeout: 5 * time.Second, KeepAlive: 30 * time.Second}
	transport := &http.Transport{
		Proxy:                 http.ProxyFromEnvironment,
		DialContext:           dialer.DialContext,
		ForceAttemptHTTP2:     true,
		MaxIdleConns:          4,
		MaxIdleConnsPerHost:   2,
		MaxConnsPerHost:       2,
		IdleConnTimeout:       30 * time.Second,
		TLSHandshakeTimeout:   5 * time.Second,
		ResponseHeaderTimeout: 10 * time.Second,
		ExpectContinueTimeout: time.Second,
		TLSClientConfig:       &tls.Config{MinVersion: tls.VersionTLS12},
	}
	return &portalClient{
		baseURL: normalized,
		http: &http.Client{
			Transport: transport,
			Timeout:   requestTimeout,
			// Exact API endpoints must not redirect. This prevents a 307/308 from replaying the
			// enrollment key or bearer-authorized body anywhere else.
			CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
				return http.ErrUseLastResponse
			},
		},
	}, nil
}

func (c *portalClient) enroll(ctx context.Context, req enrollRequest) (enrollResponse, error) {
	var response enrollResponse
	status, body, err := c.post(ctx, "/api/enroll.php", false, "", req)
	if err != nil {
		return response, err
	}
	if status != http.StatusOK {
		return response, fmt.Errorf("portal returned HTTP %d", status)
	}
	if err := decodeJSONResponse(body, &response); err != nil {
		return response, fmt.Errorf("enrollment response: %w", err)
	}
	if !response.OK || response.Token == "" {
		return response, errors.New("portal did not accept enrollment")
	}
	return response, nil
}

func (c *portalClient) heartbeat(ctx context.Context, token string, req heartbeatRequest) error {
	status, body, err := c.post(ctx, "/api/heartbeat.php", true, token, req)
	if err != nil {
		return err
	}
	return requireOKResponse(status, body)
}

func (c *portalClient) postInventory(ctx context.Context, token string, inventory map[string]any) error {
	status, body, err := c.post(ctx, "/api/inventory.php", true, token, inventory)
	if err != nil {
		return err
	}
	return requireOKResponse(status, body)
}

func (c *portalClient) post(ctx context.Context, path string, authenticated bool, token string, payload any) (int, []byte, error) {
	body, err := json.Marshal(payload)
	if err != nil {
		return 0, nil, fmt.Errorf("encode request: %w", err)
	}
	if len(body) > maxRequestBytes {
		return 0, nil, errors.New("request exceeds bounded payload limit")
	}
	token = strings.TrimSpace(token)
	if authenticated && !validBearerToken(token) {
		return 0, nil, errors.New("authenticated request refused without a valid bearer token")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.baseURL+path, bytes.NewReader(body))
	if err != nil {
		return 0, nil, errors.New("construct portal request")
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "MilepostLinuxAgent/"+agentVersion)
	if authenticated {
		req.Header.Set("Authorization", "Bearer "+token)
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return 0, nil, fmt.Errorf("portal request failed: %w", err)
	}
	defer resp.Body.Close()
	// Authentication rejection is authoritative as soon as the response headers arrive. Do not
	// let an oversized, malformed, stalled, or unreadable error body prevent the caller from
	// durably clearing a rejected bearer credential.
	if authenticated && resp.StatusCode == http.StatusUnauthorized {
		return resp.StatusCode, nil, errUnauthorized
	}
	limited := io.LimitReader(resp.Body, maxResponseBytes+1)
	responseBody, err := io.ReadAll(limited)
	if err != nil {
		return resp.StatusCode, nil, errors.New("read portal response")
	}
	if len(responseBody) > maxResponseBytes {
		return resp.StatusCode, nil, errors.New("portal response exceeds bounded limit")
	}
	return resp.StatusCode, responseBody, nil
}

func requireOKResponse(status int, body []byte) error {
	if status == http.StatusUnauthorized {
		return errUnauthorized
	}
	if status != http.StatusOK {
		return fmt.Errorf("portal returned HTTP %d", status)
	}
	var response struct {
		OK bool `json:"ok"`
	}
	if err := decodeJSONResponse(body, &response); err != nil {
		return fmt.Errorf("portal response: %w", err)
	}
	if !response.OK {
		return errors.New("portal response did not confirm success")
	}
	return nil
}

func decodeJSONResponse(body []byte, dst any) error {
	dec := json.NewDecoder(bytes.NewReader(body))
	if err := dec.Decode(dst); err != nil {
		return errors.New("invalid JSON")
	}
	if dec.Decode(&struct{}{}) != io.EOF {
		return errors.New("trailing response data")
	}
	return nil
}
