package main

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"
)

// native_operations_test.php runs this alongside an unmodified copy of the helper's release verifier.
func TestPortalSigningDomains(t *testing.T) {
	var v struct {
		PublicKey []byte
		Manifest  string
		Release   string
		Grant     string
		Now       int64
	}
	data, err := os.ReadFile("vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &v); err != nil {
		t.Fatal(err)
	}
	checkRelease := func(manifest, signature string) error {
		_, _, err := verifyReleaseEnvelope(manifest, signature, v.PublicKey, "amd64", "0.0.0", time.Unix(v.Now, 0))
		return err
	}
	if err := checkRelease(v.Manifest, v.Release); err != nil {
		t.Fatalf("helper rejected the real portal release: %v", err)
	}
	parts := strings.Split(v.Grant, ".")
	if len(parts) != 10 || parts[0] != "v3" {
		t.Fatal("expected a portal v3 grant")
	}
	message := []byte("milepost-linux-terminal-grant-v3|v2." + strings.Join(parts[1:8], "."))
	grantSig, err := hex.DecodeString(parts[9])
	if err != nil || !ed25519.Verify(v.PublicKey, message, grantSig) {
		t.Fatal("Go could not verify the portal terminal signature")
	}
	grantB64 := base64.StdEncoding.EncodeToString(grantSig)
	if checkRelease(base64.StdEncoding.EncodeToString(message), grantB64) == nil || checkRelease(v.Manifest, grantB64) == nil {
		t.Fatal("helper accepted a terminal signature as a release")
	}
	releaseSig, err := base64.StdEncoding.DecodeString(v.Release)
	if err != nil || ed25519.Verify(v.PublicKey, message, releaseSig) {
		t.Fatal("release signature crossed into the terminal domain")
	}
}
