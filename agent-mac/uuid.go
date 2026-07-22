package main

import (
	"crypto/rand"
	"fmt"
	"regexp"
)

// agentUIDRE matches the exact GUID shape the portal's enroll.php requires: /^[0-9a-fA-F-]{36}$/ — a
// canonical UUID (32 hex + 4 hyphens). We keep our own regex so a malformed persisted value is caught
// before an enroll attempt, and so the format contract is asserted in tests.
var agentUIDRE = regexp.MustCompile(`^[0-9a-fA-F-]{36}$`)

// newUUIDv4 returns a lowercase RFC-4122 version-4 UUID using only crypto/rand — no external dependency.
// Format: 8-4-4-4-12 hex with the version (4) and variant (10xx) bits set.
func newUUIDv4() (string, error) {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		return "", err
	}
	b[6] = (b[6] & 0x0f) | 0x40 // version 4
	b[8] = (b[8] & 0x3f) | 0x80 // variant 10xx
	return fmt.Sprintf("%02x%02x%02x%02x-%02x%02x-%02x%02x-%02x%02x-%02x%02x%02x%02x%02x%02x",
		b[0], b[1], b[2], b[3], b[4], b[5], b[6], b[7],
		b[8], b[9], b[10], b[11], b[12], b[13], b[14], b[15]), nil
}

// validUUID reports whether s satisfies the portal's agent_uid contract.
func validUUID(s string) bool { return agentUIDRE.MatchString(s) }
