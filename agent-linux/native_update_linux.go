//go:build linux

package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
)

const agentUpdateCandidatePath = "/var/lib/milepost-agent/update-candidate.deb"
const maxAgentUpdateBytes = 100 * 1024 * 1024

type updatePortal interface {
	getBounded(context.Context, string, string, int64) (int, []byte, error)
}

type updateEnvelope struct {
	OK           bool   `json:"ok"`
	ManifestB64  string `json:"manifest_b64"`
	SignatureB64 string `json:"signature_b64"`
}
type untrustedReleaseManifest struct {
	Schema         string `json:"schema"`
	Platform       string `json:"platform"`
	Architecture   string `json:"architecture"`
	Version        string `json:"version"`
	PackageVersion string `json:"package_version"`
	SHA256         string `json:"sha256"`
	SizeBytes      int64  `json:"size_bytes"`
	SourceCommit   string `json:"source_commit"`
	IssuedAt       int64  `json:"issued_at"`
	ExpiresAt      int64  `json:"expires_at"`
	ArtifactPath   string `json:"artifact_path"`
}

func prepareLinuxUpdate(ctx context.Context, portal updatePortal, helper privilegedHelper, token string, payload nativeJobPayload) operationResult {
	var noArgs struct{}
	if err := decodeExactArgs(payload.Args, &noArgs); err != nil {
		return invalidArgs(err)
	}
	if portal == nil || helper == nil {
		return operationResult{Status: "error", ExitCode: 69, Output: "secure update dependencies are unavailable"}
	}
	manifestPath := "/api/native_update.php?arch=" + runtime.GOARCH
	status, body, err := portal.getBounded(ctx, manifestPath, token, 64*1024)
	if err != nil {
		return updateFailure(err, "update manifest download failed")
	}
	if status != 200 {
		return operationResult{Status: "error", ExitCode: 69, Output: fmt.Sprintf("update manifest returned HTTP %d", status)}
	}
	var envelope updateEnvelope
	if decodeClosedUpdateJSON(body, &envelope) != nil || !envelope.OK || len(envelope.ManifestB64) > 32*1024 || len(envelope.SignatureB64) > 1024 {
		return operationResult{Status: "error", ExitCode: 65, Output: "update manifest envelope is invalid"}
	}
	raw, err := decodeCanonicalUpdateBase64(envelope.ManifestB64)
	if err != nil {
		return operationResult{Status: "error", ExitCode: 65, Output: "update manifest encoding is invalid"}
	}
	if _, err := decodeCanonicalUpdateBase64(envelope.SignatureB64); err != nil {
		return operationResult{Status: "error", ExitCode: 65, Output: "update signature encoding is invalid"}
	}
	var manifest untrustedReleaseManifest
	if err := decodeClosedUpdateJSON(raw, &manifest); err != nil {
		return operationResult{Status: "error", ExitCode: 65, Output: "update manifest shape is invalid"}
	}
	if err := validateUntrustedReleaseRouting(manifest); err != nil {
		return operationResult{Status: "error", ExitCode: 65, Output: "update routing refused: " + err.Error()}
	}
	status, artifact, err := portal.getBounded(ctx, manifest.ArtifactPath, token, maxAgentUpdateBytes)
	if err != nil {
		return updateFailure(err, "update artifact download failed")
	}
	if status != 200 {
		return operationResult{Status: "error", ExitCode: 69, Output: fmt.Sprintf("update artifact returned HTTP %d", status)}
	}
	if int64(len(artifact)) != manifest.SizeBytes {
		return operationResult{Status: "error", ExitCode: 65, Output: "update artifact size mismatch"}
	}
	digest := sha256.Sum256(artifact)
	if hex.EncodeToString(digest[:]) != manifest.SHA256 {
		return operationResult{Status: "error", ExitCode: 65, Output: "update artifact digest mismatch"}
	}
	if err := writeAgentUpdateCandidate(agentUpdateCandidatePath, artifact); err != nil {
		return operationResult{Status: "error", ExitCode: 70, Output: "verified update could not be staged"}
	}
	if !updateKeyRE.MatchString(payload.UpdateKey) {
		_ = os.Remove(agentUpdateCandidatePath)
		return operationResult{Status: "error", ExitCode: 70, Output: "update correlation is unavailable"}
	}
	internalArgs, _ := json.Marshal(internalUpdateRequest{ManifestB64: envelope.ManifestB64, SignatureB64: envelope.SignatureB64, JobKey: payload.UpdateKey})
	internal := payload
	internal.Args = internalArgs
	result := helper.Execute(ctx, internal)
	if !result.Pending && result.Status != "done" {
		_ = os.Remove(agentUpdateCandidatePath)
	}
	return result
}

type internalUpdateRequest struct {
	ManifestB64  string `json:"manifest_b64"`
	SignatureB64 string `json:"signature_b64"`
	JobKey       string `json:"job_key"`
}

func validateUntrustedReleaseRouting(m untrustedReleaseManifest) error {
	version := regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)
	digest := regexp.MustCompile(`^[0-9a-f]{64}$`)
	commit := regexp.MustCompile(`^[0-9a-f]{40}$`)
	if m.Schema != "milepost.native_release.v1" || m.Platform != "linux" || m.Architecture != runtime.GOARCH {
		return errors.New("platform or architecture mismatch")
	}
	if !version.MatchString(m.Version) || m.PackageVersion == "" || !strings.HasPrefix(m.PackageVersion, m.Version+"-") || !digest.MatchString(m.SHA256) || !commit.MatchString(m.SourceCommit) || m.SizeBytes < 1 || m.SizeBytes > maxAgentUpdateBytes {
		return errors.New("release identity invalid")
	}
	want := fmt.Sprintf("/api/native_update.php?artifact=1&arch=%s&version=%s", runtime.GOARCH, m.Version)
	if m.ArtifactPath != want {
		return errors.New("artifact path invalid")
	}
	return nil
}
func decodeCanonicalUpdateBase64(s string) ([]byte, error) {
	b, e := base64.StdEncoding.Strict().DecodeString(s)
	if e != nil || base64.StdEncoding.EncodeToString(b) != s {
		return nil, errors.New("noncanonical base64")
	}
	return b, nil
}
func decodeClosedUpdateJSON(b []byte, dst any) error {
	d := json.NewDecoder(bytes.NewReader(b))
	d.DisallowUnknownFields()
	if e := d.Decode(dst); e != nil {
		return e
	}
	if d.Decode(&struct{}{}) != io.EOF {
		return errors.New("trailing JSON")
	}
	return nil
}
func writeAgentUpdateCandidate(path string, data []byte) error {
	dir := filepath.Dir(path)
	if err := ensurePrivateDirectory(dir); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(dir, ".update-candidate-")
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
	if err = tmp.Chmod(0o600); err == nil {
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
		err = syncDirectory(dir)
	}
	if err == nil {
		ok = true
	}
	return err
}
func updateFailure(err error, message string) operationResult {
	if errors.Is(err, errUnauthorized) {
		return operationResult{Status: "error", ExitCode: 77, Output: "portal authentication rejected", Err: errUnauthorized}
	}
	return operationResult{Status: "error", ExitCode: 69, Output: message}
}
