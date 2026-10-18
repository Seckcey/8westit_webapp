package main

import (
	"crypto/ed25519"
	"crypto/tls"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"runtime"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestPortalClientRefusesRedirectsAndRequiresTLS12(t *testing.T) {
	var reached atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { reached.Add(1) }))
	defer target.Close()
	origin := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, target.URL, http.StatusTemporaryRedirect)
	}))
	defer origin.Close()
	c := newClient(origin.URL)
	c.setToken("secret")
	status, _, err := c.request(http.MethodGet, "/api/jobs.php", true, nil)
	if err != nil || status != http.StatusTemporaryRedirect || reached.Load() != 0 {
		t.Fatalf("redirect followed: status=%d reached=%d err=%v", status, reached.Load(), err)
	}
	transport, ok := c.http.Transport.(*http.Transport)
	if !ok || transport.TLSClientConfig == nil || transport.TLSClientConfig.MinVersion != tls.VersionTLS12 {
		t.Fatal("TLS 1.2 floor missing")
	}
}

func TestPortalClientRejectsOversizedResponse(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(strings.Repeat("x", (1<<20)+1))) }))
	defer server.Close()
	c := newClient(server.URL)
	if _, _, err := c.request(http.MethodGet, "/api/jobs.php", false, nil); err == nil {
		t.Fatal("oversized response accepted")
	}
}

func TestNativeReleaseSignatureAndClosedManifest(t *testing.T) {
	pub, priv, err := ed25519.GenerateKey(nil)
	if err != nil {
		t.Fatal(err)
	}
	now := time.Unix(2_000_000_000, 0)
	m := nativeReleaseManifest{Schema: nativeReleaseSchema, Platform: "macos", Architecture: runtime.GOARCH, Version: "0.6.1",
		SHA256: strings.Repeat("a", 64), SizeBytes: 1234, SourceCommit: strings.Repeat("b", 40), IssuedAt: now.Unix() - 60, ExpiresAt: now.Unix() + 3600, ArtifactPath: "/api/native_update.php?artifact=1&arch=" + runtime.GOARCH + "&version=0.6.1"}
	b, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}
	sig := ed25519.Sign(priv, b)
	if !ed25519.Verify(pub, b, sig) {
		t.Fatal("valid signature refused")
	}
	if err := validateNativeRelease(m, now); err != nil {
		t.Fatalf("valid release refused: %v", err)
	}
	var decoded nativeReleaseManifest
	if err := decodeClosedJSON(append(b[:len(b)-1], []byte(`,"url":"https://evil.test"}`)...), &decoded); err == nil {
		t.Fatal("unknown manifest field accepted")
	}
	if _, err := decodeCanonicalBase64(base64.StdEncoding.EncodeToString(pub)); err != nil {
		t.Fatal(err)
	}
}

func TestNativeReleaseRefusesDowngradeStaleAndArbitraryPath(t *testing.T) {
	now := time.Now()
	base := nativeReleaseManifest{Schema: nativeReleaseSchema, Platform: "macos", Architecture: runtime.GOARCH, Version: "0.6.1", SHA256: strings.Repeat("a", 64), SizeBytes: 1, SourceCommit: strings.Repeat("b", 40), IssuedAt: now.Unix() - 10, ExpiresAt: now.Unix() + 60, ArtifactPath: "/api/native_update.php?artifact=1&arch=" + runtime.GOARCH + "&version=0.6.1"}
	for name, mutate := range map[string]func(*nativeReleaseManifest){"downgrade": func(m *nativeReleaseManifest) { m.Version = "0.4.9" }, "expired": func(m *nativeReleaseManifest) { m.ExpiresAt = now.Unix() - 1 }, "url": func(m *nativeReleaseManifest) { m.ArtifactPath = "https://evil.test/a" }} {
		m := base
		mutate(&m)
		if err := validateNativeRelease(m, now); err == nil {
			t.Fatalf("%s release accepted", name)
		}
	}
}

func TestMachOArchitectureCheck(t *testing.T) {
	amd := []byte{0xcf, 0xfa, 0xed, 0xfe, 0x07, 0x00, 0x00, 0x01}
	arm := []byte{0xcf, 0xfa, 0xed, 0xfe, 0x0c, 0x00, 0x00, 0x01}
	if !machOMatchesArchitecture(amd, "amd64") || machOMatchesArchitecture(amd, "arm64") || !machOMatchesArchitecture(arm, "arm64") {
		t.Fatal("Mach-O architecture check failed")
	}
}
