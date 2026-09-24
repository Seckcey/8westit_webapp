package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const maxUpdatePackageBytes = 100 * 1024 * 1024

var (
	versionRE        = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)
	packageVersionRE = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+-[1-9][0-9]*$`)
	hexDigestRE      = regexp.MustCompile(`^[0-9a-f]{64}$`)
	commitRE         = regexp.MustCompile(`^[0-9a-f]{40}$`)
)

type releaseManifest struct {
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

// verifyReleaseEnvelope is deliberately independent from portal input. The root helper is the release
// authority and must verify the exact signed UTF-8 bytes with its own root-owned Ed25519 public key.
func verifyReleaseEnvelope(manifestB64, signatureB64 string, publicKey ed25519.PublicKey, architecture, currentVersion string, now time.Time) (releaseManifest, []byte, error) {
	var manifest releaseManifest
	if len(publicKey) != ed25519.PublicKeySize {
		return manifest, nil, errors.New("invalid release public key")
	}
	raw, err := base64.StdEncoding.Strict().DecodeString(manifestB64)
	if err != nil || len(raw) == 0 || len(raw) > 16*1024 || !json.Valid(raw) {
		return manifest, nil, errors.New("invalid signed manifest encoding")
	}
	signature, err := base64.StdEncoding.Strict().DecodeString(signatureB64)
	if err != nil || len(signature) != ed25519.SignatureSize || !ed25519.Verify(publicKey, raw, signature) {
		return manifest, nil, errors.New("release signature verification failed")
	}
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&manifest); err != nil || decoder.Decode(&struct{}{}) != io.EOF {
		return manifest, nil, errors.New("signed manifest field set is invalid")
	}
	if manifest.Schema != "milepost.native_release.v1" || manifest.Platform != "linux" || manifest.Architecture != architecture {
		return manifest, nil, errors.New("signed manifest target is invalid")
	}
	if !versionRE.MatchString(manifest.Version) || !packageVersionRE.MatchString(manifest.PackageVersion) || !versionRE.MatchString(currentVersion) {
		return manifest, nil, errors.New("signed manifest version is invalid")
	}
	comparison, err := compareVersions(manifest.Version, currentVersion)
	if err != nil || comparison <= 0 || !strings.HasPrefix(manifest.PackageVersion, manifest.Version+"-") {
		return manifest, nil, errors.New("release is not a strict version upgrade")
	}
	if !hexDigestRE.MatchString(manifest.SHA256) || manifest.SizeBytes < 1 || manifest.SizeBytes > maxUpdatePackageBytes || !commitRE.MatchString(manifest.SourceCommit) {
		return manifest, nil, errors.New("signed artifact identity is invalid")
	}
	expectedArtifactPath := fmt.Sprintf("/api/native_update.php?artifact=1&arch=%s&version=%s", manifest.Architecture, manifest.Version)
	if manifest.ArtifactPath != expectedArtifactPath {
		return manifest, nil, errors.New("signed artifact path is not the fixed update endpoint")
	}
	unix := now.Unix()
	if manifest.IssuedAt > unix+300 || manifest.ExpiresAt <= unix || manifest.ExpiresAt <= manifest.IssuedAt || manifest.ExpiresAt-manifest.IssuedAt > int64(7*24*time.Hour/time.Second) {
		return manifest, nil, errors.New("signed manifest is outside its validity window")
	}
	return manifest, raw, nil
}

func verifyCandidate(reader io.Reader, manifest releaseManifest) error {
	hash := sha256.New()
	written, err := io.Copy(hash, io.LimitReader(reader, maxUpdatePackageBytes+1))
	if err != nil || written != manifest.SizeBytes || written > maxUpdatePackageBytes {
		return errors.New("candidate byte size does not match signed manifest")
	}
	if hex.EncodeToString(hash.Sum(nil)) != manifest.SHA256 {
		return errors.New("candidate digest does not match signed manifest")
	}
	return nil
}

func compareVersions(left, right string) (int, error) {
	parse := func(value string) ([3]int64, error) {
		var out [3]int64
		parts := strings.Split(value, ".")
		if len(parts) != 3 {
			return out, errors.New("invalid version")
		}
		for i, part := range parts {
			n, err := strconv.ParseInt(part, 10, 32)
			if err != nil {
				return out, fmt.Errorf("invalid version component")
			}
			out[i] = n
		}
		return out, nil
	}
	a, err := parse(left)
	if err != nil {
		return 0, err
	}
	b, err := parse(right)
	if err != nil {
		return 0, err
	}
	for i := range a {
		if a[i] < b[i] {
			return -1, nil
		}
		if a[i] > b[i] {
			return 1, nil
		}
	}
	return 0, nil
}
