package main

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"flag"
	"os"
	"runtime"
	"strings"
	"testing"
	"time"
)

var terminalVectors = flag.String("terminal-vectors", "", "path to the portal's synthetic signed vectors")

// The PHP harness overlays only this test into the shipped Mac agent package.
func TestMacPortalSigningDomains(t *testing.T) {
	var v struct {
		PublicKey []byte
		Grant     string
		Now       int64
		Mac       map[string]struct {
			Manifest  string `json:"manifest_b64"`
			Signature string `json:"signature_b64"`
		}
	}
	data, err := os.ReadFile(*terminalVectors)
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &v); err != nil {
		t.Fatal(err)
	}
	release := v.Mac[runtime.GOARCH]
	readKey := nativeUpdateKeyReader(func(path string) (ed25519.PublicKey, error) {
		if path != nativeUpdateKeyPath {
			t.Fatal("Mac verifier requested an unexpected trust path")
		}
		return v.PublicKey, nil
	})
	checkRelease := func(manifest, signature string) error {
		_, err := readKey.verifyNativeManifestEnvelope(manifest, signature, time.Unix(v.Now, 0))
		return err
	}
	if err := checkRelease(release.Manifest, release.Signature); err != nil {
		t.Fatalf("Mac verifier rejected the real portal release: %v", err)
	}
	parts := strings.Split(v.Grant, ".")
	if len(parts) != 10 || parts[0] != "v3" {
		t.Fatal("expected a portal v3 grant")
	}
	signature, err := hex.DecodeString(parts[9])
	if err != nil {
		t.Fatal(err)
	}
	grantSignature := base64.StdEncoding.EncodeToString(signature)
	message := []byte("milepost-linux-terminal-grant-v3|v2." + strings.Join(parts[1:8], "."))
	if checkRelease(base64.StdEncoding.EncodeToString(message), grantSignature) == nil || checkRelease(release.Manifest, grantSignature) == nil {
		t.Fatal("Mac verifier accepted a terminal signature as a release")
	}
}
