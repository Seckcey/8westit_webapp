package main

import (
	"net/http"
	"testing"
)

func TestUUIDShapeMatchesPortalContract(t *testing.T) {
	for i := 0; i < 200; i++ {
		u, err := newUUIDv4()
		if err != nil {
			t.Fatalf("newUUIDv4: %v", err)
		}
		if len(u) != 36 {
			t.Fatalf("uuid len = %d, want 36 (%q)", len(u), u)
		}
		if !validUUID(u) {
			t.Fatalf("generated uuid fails the portal regex: %q", u)
		}
		if u[14] != '4' {
			t.Fatalf("version nibble not 4: %q", u)
		}
	}
	// Negative cases the portal would reject / we must reject.
	for _, bad := range []string{"", "not-a-uuid", "ZZZZZZZZ-0000-0000-0000-000000000000", "1234"} {
		if validUUID(bad) {
			t.Fatalf("validUUID accepted a bad value: %q", bad)
		}
	}
}

func TestEnrollBody(t *testing.T) {
	b := enrollBody("KEY", "UID", "HOST", "macOS", "14.5", "0.1.0")
	for _, k := range []string{"enrollment_key", "agent_uid", "hostname", "os_name", "os_version", "agent_version"} {
		if _, ok := b[k]; !ok {
			t.Fatalf("enroll body missing %q", k)
		}
	}
	if b["os_name"] != "macOS" || b["agent_version"] != "0.1.0" {
		t.Fatalf("enroll body values wrong: %+v", b)
	}
}

func TestHeartbeatBodyOmitsRustDesk(t *testing.T) {
	b := heartbeatBody("alice", "192.168.1.5", "0.1.0")
	if len(b) != 3 {
		t.Fatalf("heartbeat body should carry exactly last_user/local_ip/agent_version, got %+v", b)
	}
	for _, k := range []string{"rustdesk_id", "rustdesk_pass", "public_ip"} {
		if _, ok := b[k]; ok {
			t.Fatalf("heartbeat body must not include %q in slice 7.1 (%+v)", k, b)
		}
	}
}

func TestParseEnrollResponse(t *testing.T) {
	ok, err := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true,"token":"abc","heartbeat_secs":45}`))
	if err != nil || ok.Token != "abc" || ok.HeartbeatSecs != 45 {
		t.Fatalf("good response: %+v err=%v", ok, err)
	}
	if _, err := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true}`)); err == nil {
		t.Fatal("missing token should be an error")
	}
	if _, err := parseEnrollResponse(403, []byte(`{"ok":false,"error":"Enrollment key not recognized"}`)); err == nil {
		t.Fatal("403 should be an error")
	}
	if _, err := parseEnrollResponse(200, []byte(`not json`)); err == nil {
		t.Fatal("unreadable body should be an error")
	}
	// heartbeat_secs defaulting
	d, _ := parseEnrollResponse(http.StatusOK, []byte(`{"ok":true,"token":"x"}`))
	if d.HeartbeatSecs != 60 {
		t.Fatalf("heartbeat_secs should default to 60, got %d", d.HeartbeatSecs)
	}
}

func TestParseHardwareAppleSilicon(t *testing.T) {
	text := `Hardware:

    Hardware Overview:

      Model Name: MacBook Pro
      Model Identifier: MacBookPro18,3
      Chip: Apple M1 Pro
      Total Number of Cores: 10 (8 performance and 2 efficiency)
      Memory: 16 GB
      Serial Number (system): ABC123XYZ9
`
	hw := parseHardware(text)
	if hw["model"] != "MacBook Pro" {
		t.Fatalf("model = %q", hw["model"])
	}
	if hw["chip"] != "Apple M1 Pro" {
		t.Fatalf("chip = %q", hw["chip"])
	}
	if hw["cores"] != "10" {
		t.Fatalf("cores = %q (want 10)", hw["cores"])
	}
	if hw["memory"] != "16 GB" {
		t.Fatalf("memory = %q", hw["memory"])
	}
	if hw["serial"] != "ABC123XYZ9" {
		t.Fatalf("serial = %q", hw["serial"])
	}
}

func TestParseHardwareIntel(t *testing.T) {
	text := `      Processor Name: 6-Core Intel Core i7
      Processor Speed: 2.6 GHz
      Total Number of Cores: 6
      Memory: 32 GB
      Serial Number (system): INTEL00001
`
	hw := parseHardware(text)
	if hw["chip"] != "6-Core Intel Core i7" {
		t.Fatalf("chip = %q", hw["chip"])
	}
	if hw["cores"] != "6" || hw["memory"] != "32 GB" || hw["serial"] != "INTEL00001" {
		t.Fatalf("intel parse wrong: %+v", hw)
	}
}

func TestParseDf(t *testing.T) {
	text := `Filesystem    1024-blocks      Used Available Capacity  iused ifree %iused  Mounted on
/dev/disk3s1s1  971350180  20000000 900000000    3%    500 9000000    0%   /
/dev/disk3s5    971350180  50000000 900000000    6%   1000 9000000    0%   /System/Volumes/Data
map auto_home           0         0         0   100%      0       0     -   /System/Volumes/Data/home
`
	disks := parseDf(text)
	if len(disks) != 2 {
		t.Fatalf("expected 2 /dev volumes, got %d (%+v)", len(disks), disks)
	}
	if disks[0]["drive"] != "/" {
		t.Fatalf("first mount = %v", disks[0]["drive"])
	}
	// 971350180 blocks * 1024 / 1e9 ≈ 994.66 -> "994.7"
	if disks[0]["size_gb"] != "994.7" {
		t.Fatalf("size_gb = %v (want 994.7)", disks[0]["size_gb"])
	}
	if disks[0]["free_gb"] != "921.6" {
		t.Fatalf("free_gb = %v (want 921.6)", disks[0]["free_gb"])
	}
}

func TestMemGB(t *testing.T) {
	cases := map[string]string{"16 GB": "16", "8 GB": "8", "1 TB": "1024", "": "", "weird": ""}
	for in, want := range cases {
		if got := memGB(in); got != want {
			t.Fatalf("memGB(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestLeadingIntAndKbToGB(t *testing.T) {
	if leadingInt("10 (8 performance and 2 efficiency)") != "10" {
		t.Fatal("leadingInt cores")
	}
	if leadingInt("no digits") != "" {
		t.Fatal("leadingInt empty")
	}
	if kbToGB("976562") != "1" { // ~1e9 bytes
		t.Fatalf("kbToGB = %q", kbToGB("976562"))
	}
	if kbToGB("bad") != "" {
		t.Fatal("kbToGB bad input")
	}
}

func TestConfigRequiresHTTPS(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("MP_AGENT_DIR", dir)
	// no config file yet
	if _, err := loadConfig(); err == nil {
		t.Fatal("missing config should error")
	}
	if err := saveConfig(config{PortalURL: "http://insecure.example"}); err != nil {
		t.Fatal(err)
	}
	if _, err := loadConfig(); err == nil {
		t.Fatal("http:// portal must be rejected")
	}
	if err := saveConfig(config{PortalURL: "https://support.8westit.com/", EnrollmentKey: "k"}); err != nil {
		t.Fatal(err)
	}
	c, err := loadConfig()
	if err != nil {
		t.Fatalf("valid config: %v", err)
	}
	if c.PortalURL != "https://support.8westit.com" { // trailing slash trimmed
		t.Fatalf("portal url = %q", c.PortalURL)
	}
}

func TestStateRoundTrip(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("MP_AGENT_DIR", dir)
	if s, err := loadState(); err != nil || s.Token != "" {
		t.Fatalf("empty state expected, got %+v err=%v", s, err)
	}
	uid, _ := newUUIDv4()
	if err := saveState(state{AgentUID: uid, Token: "tok"}); err != nil {
		t.Fatal(err)
	}
	s, err := loadState()
	if err != nil || s.AgentUID != uid || s.Token != "tok" {
		t.Fatalf("state round-trip wrong: %+v err=%v", s, err)
	}
}
