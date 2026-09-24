package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"strings"
	"testing"
	"time"
)

func signedRelease(t *testing.T, mutate func(map[string]any)) (string, string, ed25519.PublicKey, []byte) {
	t.Helper()
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	candidate := []byte("candidate-package")
	digest := sha256.Sum256(candidate)
	now := time.Unix(1_800_000_000, 0)
	value := map[string]any{"schema": "milepost.native_release.v1", "platform": "linux", "architecture": "amd64", "version": "0.3.0", "package_version": "0.3.0-1", "sha256": hex.EncodeToString(digest[:]), "size_bytes": len(candidate), "source_commit": strings.Repeat("a", 40), "issued_at": now.Unix() - 60, "expires_at": now.Unix() + 3600, "artifact_path": "/api/native_update.php?artifact=1&arch=amd64&version=0.3.0"}
	if mutate != nil {
		mutate(value)
	}
	raw, _ := json.Marshal(value)
	sig := ed25519.Sign(priv, raw)
	return base64.StdEncoding.EncodeToString(raw), base64.StdEncoding.EncodeToString(sig), pub, candidate
}

func TestSignedReleaseAndCandidateVerification(t *testing.T) {
	m, s, p, c := signedRelease(t, nil)
	manifest, _, err := verifyReleaseEnvelope(m, s, p, "amd64", "0.2.0", time.Unix(1_800_000_000, 0))
	if err != nil {
		t.Fatal(err)
	}
	if err := verifyCandidate(strings.NewReader(string(c)), manifest); err != nil {
		t.Fatal(err)
	}
	if err := verifyCandidate(strings.NewReader("tampered"), manifest); err == nil {
		t.Fatal("tampered candidate accepted")
	}
}

func TestSignedReleaseFailsClosed(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	for name, mutate := range map[string]func(map[string]any){
		"downgrade":      func(v map[string]any) { v["version"] = "0.1.0"; v["package_version"] = "0.1.0-1" },
		"arbitrary path": func(v map[string]any) { v["artifact_path"] = "https://evil.example/x" },
		"expired":        func(v map[string]any) { v["expires_at"] = now.Unix() - 1 },
		"wrong arch":     func(v map[string]any) { v["architecture"] = "arm64" },
		"unknown field":  func(v map[string]any) { v["url"] = "https://evil.example" },
	} {
		t.Run(name, func(t *testing.T) {
			m, s, p, _ := signedRelease(t, mutate)
			if _, _, err := verifyReleaseEnvelope(m, s, p, "amd64", "0.2.0", now); err == nil {
				t.Fatal("unsafe release accepted")
			}
		})
	}
	m, s, p, _ := signedRelease(t, nil)
	raw, _ := base64.StdEncoding.DecodeString(m)
	raw[len(raw)-2] ^= 1
	m = base64.StdEncoding.EncodeToString(raw)
	if _, _, err := verifyReleaseEnvelope(m, s, p, "amd64", "0.2.0", now); err == nil {
		t.Fatal("tampered manifest accepted")
	}
}
