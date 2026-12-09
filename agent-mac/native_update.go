package main

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"
)

const (
	nativeReleaseSchema  = "milepost.native_release.v1"
	nativeUpdateKeyPath  = "/Library/Application Support/Milepost/update-public-key"
	maxNativeUpdateBytes = 100 * 1024 * 1024
)

var releaseCommitRE = regexp.MustCompile(`^[0-9a-f]{40}$`)

type nativeReleaseManifest struct {
	Schema       string `json:"schema"`
	Platform     string `json:"platform"`
	Architecture string `json:"architecture"`
	Version      string `json:"version"`
	SHA256       string `json:"sha256"`
	SizeBytes    int64  `json:"size_bytes"`
	SourceCommit string `json:"source_commit"`
	IssuedAt     int64  `json:"issued_at"`
	ExpiresAt    int64  `json:"expires_at"`
	ArtifactPath string `json:"artifact_path"`
}

func prepareNativeUpdate(ctx context.Context, c *client, jobID int64) (string, string, error) {
	body, err := c.getBounded(ctx, "/api/native_update.php?arch="+runtime.GOARCH, 64*1024)
	if err != nil {
		return "", "Update manifest is unavailable.", err
	}
	var envelope struct {
		OK           bool   `json:"ok"`
		ManifestB64  string `json:"manifest_b64"`
		SignatureB64 string `json:"signature_b64"`
	}
	if err := decodeClosedJSON(body, &envelope); err != nil || !envelope.OK {
		return "", "Update manifest response is invalid.", fmt.Errorf("invalid update envelope")
	}
	manifest, err := nativeUpdateKeyReader(loadNativeUpdateKey).verifyNativeManifestEnvelope(envelope.ManifestB64, envelope.SignatureB64, time.Now())
	if err != nil {
		return "", "Signed update manifest was refused: " + err.Error(), err
	}
	nonce, err := newUpdateNonce()
	if err != nil {
		return "", "Update transaction identity could not be created.", err
	}
	tx := updateTransaction{Schema: updateTransactionSchema, Nonce: nonce, JobID: jobID, ExpectedVersion: manifest.Version,
		ExpectedSHA256: manifest.SHA256, ManifestB64: envelope.ManifestB64, SignatureB64: envelope.SignatureB64,
		Phase: "staged", NotBefore: time.Now().Add(5 * time.Second).Unix()}
	if err := createUpdateTransaction(tx); err != nil {
		return "", "Another update transaction is active.", err
	}
	cancel := true
	defer func() {
		if cancel {
			_ = cancelUnarmedUpdateTransaction(nonce, jobID)
		}
	}()
	artifact, err := c.getBounded(ctx, manifest.ArtifactPath, manifest.SizeBytes+1)
	if err != nil {
		return "", "Update artifact download failed.", err
	}
	if int64(len(artifact)) != manifest.SizeBytes {
		return "", "Update artifact size verification failed.", fmt.Errorf("size mismatch")
	}
	digest := sha256.Sum256(artifact)
	if hex.EncodeToString(digest[:]) != manifest.SHA256 {
		return "", "Update artifact hash verification failed.", fmt.Errorf("digest mismatch")
	}
	if !machOMatchesArchitecture(artifact, manifest.Architecture) {
		return "", "Update artifact architecture verification failed.", fmt.Errorf("architecture mismatch")
	}
	target := productionUpdatePaths(nonce).Candidate
	if err := os.MkdirAll(filepath.Dir(target), 0700); err != nil {
		return "", "Update staging directory is unavailable.", err
	}
	if err := writeFileAtomic(target, artifact, 0755); err != nil {
		return "", "Verified update could not be staged.", err
	}
	cancel = false
	return nonce, "Verified update " + manifest.Version + " was handed to the recovery watchdog.", nil
}

// Update preparation and the watchdog both read the installed key on every verification.
type nativeUpdateKeyReader func(string) (ed25519.PublicKey, error)

func (readKey nativeUpdateKeyReader) verifyNativeManifestEnvelope(manifestB64, signatureB64 string, now time.Time) (nativeReleaseManifest, error) {
	var manifest nativeReleaseManifest
	key, err := readKey(nativeUpdateKeyPath)
	if err != nil {
		return manifest, fmt.Errorf("secure update key unavailable")
	}
	manifestBytes, err := decodeCanonicalBase64(manifestB64)
	if err != nil {
		return manifest, fmt.Errorf("manifest encoding invalid")
	}
	signature, err := decodeCanonicalBase64(signatureB64)
	if err != nil || len(signature) != ed25519.SignatureSize {
		return manifest, fmt.Errorf("signature encoding invalid")
	}
	if len(key) != ed25519.PublicKeySize || !ed25519.Verify(key, manifestBytes, signature) {
		return manifest, fmt.Errorf("signature verification failed")
	}
	if err := decodeClosedJSON(manifestBytes, &manifest); err != nil {
		return manifest, fmt.Errorf("manifest JSON invalid")
	}
	if err := validateNativeRelease(manifest, now); err != nil {
		return manifest, err
	}
	return manifest, nil
}

func (c *client) getBounded(ctx context.Context, path string, limit int64) ([]byte, error) {
	if !strings.HasPrefix(path, "/api/") || strings.Contains(path, "#") {
		return nil, fmt.Errorf("update path refused")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.baseURL+path, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+c.bearerToken())
	req.Header.Set("User-Agent", "MilepostMacAgent/"+agentVersion)
	h := *c.http
	h.Timeout = 0 // The operation context supplies the reviewed 1..900 second bound.
	h.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	resp, err := h.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	b, err := io.ReadAll(io.LimitReader(resp.Body, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(b)) > limit {
		return nil, fmt.Errorf("response exceeds bound")
	}
	return b, nil
}

func loadNativeUpdateKey(path string) (ed25519.PublicKey, error) {
	if err := platformValidateUpdateKey(path); err != nil {
		return nil, err
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	raw, err := decodeCanonicalBase64(strings.TrimSpace(string(b)))
	if err != nil || len(raw) != ed25519.PublicKeySize {
		return nil, fmt.Errorf("invalid update key")
	}
	return ed25519.PublicKey(raw), nil
}
func decodeCanonicalBase64(s string) ([]byte, error) {
	b, e := base64.StdEncoding.DecodeString(s)
	if e != nil || base64.StdEncoding.EncodeToString(b) != s {
		return nil, fmt.Errorf("non-canonical base64")
	}
	return b, nil
}
func decodeClosedJSON(b []byte, v any) error {
	d := json.NewDecoder(bytes.NewReader(b))
	d.DisallowUnknownFields()
	if e := d.Decode(v); e != nil {
		return e
	}
	if d.Decode(&struct{}{}) != io.EOF {
		return fmt.Errorf("trailing JSON")
	}
	return nil
}

func validateNativeRelease(m nativeReleaseManifest, now time.Time) error {
	if m.Schema != nativeReleaseSchema || m.Platform != "macos" || m.Architecture != runtime.GOARCH {
		return fmt.Errorf("platform or architecture mismatch")
	}
	if !releaseCommitRE.MatchString(m.SourceCommit) || len(m.SHA256) != 64 {
		return fmt.Errorf("release identity invalid")
	}
	if _, e := hex.DecodeString(m.SHA256); e != nil {
		return fmt.Errorf("release digest invalid")
	}
	if m.SizeBytes < 1 || m.SizeBytes > maxNativeUpdateBytes {
		return fmt.Errorf("release size invalid")
	}
	expectedArtifactPath := "/api/native_update.php?artifact=1&arch=" + m.Architecture + "&version=" + m.Version
	if m.ArtifactPath != expectedArtifactPath {
		return fmt.Errorf("artifact path invalid")
	}
	if m.IssuedAt > now.Unix()+300 || m.ExpiresAt <= now.Unix() || m.ExpiresAt <= m.IssuedAt || m.ExpiresAt-m.IssuedAt > 7*86400 {
		return fmt.Errorf("release freshness invalid")
	}
	if compareVersions(m.Version, agentVersion) <= 0 {
		return fmt.Errorf("release is not newer")
	}
	return nil
}

func compareVersions(a, b string) int {
	pa, ea := parseVersion(a)
	pb, eb := parseVersion(b)
	if ea != nil || eb != nil {
		return -1
	}
	for i := 0; i < 3; i++ {
		if pa[i] < pb[i] {
			return -1
		}
		if pa[i] > pb[i] {
			return 1
		}
	}
	return 0
}
func parseVersion(s string) ([3]int, error) {
	var out [3]int
	p := strings.Split(s, ".")
	if len(p) != 3 {
		return out, errors.New("version")
	}
	for i, v := range p {
		n, e := strconv.Atoi(v)
		if e != nil || n < 0 || n > 9999 {
			return out, errors.New("version")
		}
		out[i] = n
	}
	return out, nil
}
func machOMatchesArchitecture(b []byte, arch string) bool {
	if len(b) < 8 || binary.LittleEndian.Uint32(b[:4]) != 0xfeedfacf {
		return false
	}
	cpu := binary.LittleEndian.Uint32(b[4:8])
	return arch == "amd64" && cpu == 0x01000007 || arch == "arm64" && cpu == 0x0100000c
}

func writeFileAtomic(path string, data []byte, mode os.FileMode) error {
	dir := filepath.Dir(path)
	tmp, err := os.CreateTemp(dir, ".update-*")
	if err != nil {
		return err
	}
	name := tmp.Name()
	ok := false
	defer func() {
		tmp.Close()
		if !ok {
			os.Remove(name)
		}
	}()
	if err = tmp.Chmod(mode); err == nil {
		_, err = tmp.Write(data)
	}
	if err == nil {
		err = tmp.Sync()
	}
	if e := tmp.Close(); err == nil {
		err = e
	}
	if err == nil {
		err = os.Rename(name, path)
	}
	if err == nil {
		ok = true
	}
	return err
}
