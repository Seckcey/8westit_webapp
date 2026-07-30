package main

import (
	"net/http"
	"strings"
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

func TestHeartbeatBodyCarriesRustDesk(t *testing.T) {
	// Slice 7.2: the RustDesk fields ride the heartbeat with Windows semantics — pass is "" unless
	// verified (the server keeps prior values on ""), and public_ip is never sent (server derives it).
	rd := rdReport{ID: "123456789", Pass: "", Version: "1.4.8",
		Status: map[string]any{"installed": true}}
	b := heartbeatBody("alice", "192.168.1.5", "0.2.0", rd)
	if b["rustdesk_id"] != "123456789" || b["rustdesk_pass"] != "" || b["rustdesk_version"] != "1.4.8" {
		t.Fatalf("rustdesk fields wrong: %+v", b)
	}
	if _, ok := b["rustdesk_status"]; !ok {
		t.Fatalf("rustdesk_status missing: %+v", b)
	}
	if _, ok := b["public_ip"]; ok {
		t.Fatalf("public_ip must never be sent (%+v)", b)
	}
	// Phase 6 R3: the heartbeat advertises exactly what this build can do — presence + inventory.
	// Jobs/metrics/self-update stay absent until they ship; the planned 6.1 sensor must never appear.
	caps, ok := b["capabilities"].([]string)
	if !ok || len(caps) != 2 || caps[0] != "heartbeat_presence" || caps[1] != "inventory" {
		t.Fatalf("capabilities wrong: %+v", b["capabilities"])
	}
	for _, c := range caps {
		if c == "sensor_script_signals" {
			t.Fatal("planned capability must never be advertised before it ships")
		}
	}
	// No status blob -> key omitted entirely (older-portal friendliness).
	b2 := heartbeatBody("alice", "10.0.0.2", "0.2.0", rdReport{})
	if _, ok := b2["rustdesk_status"]; ok {
		t.Fatalf("empty status must omit rustdesk_status (%+v)", b2)
	}
}

func TestEnrollResponseCapturesRelay(t *testing.T) {
	r, err := parseEnrollResponse(http.StatusOK,
		[]byte(`{"ok":true,"token":"abc","heartbeat_secs":60,"rustdesk":{"relay_host":"relay.8westit.com","relay_key":"PUBKEY"}}`))
	if err != nil || r.RustDesk.RelayHost != "relay.8westit.com" || r.RustDesk.RelayKey != "PUBKEY" {
		t.Fatalf("relay block not captured: %+v err=%v", r, err)
	}
}

func TestRdTomlContent(t *testing.T) {
	got := rdTomlContent("relay.8westit.com", "PUBKEY")
	for _, want := range []string{
		"rendezvous_server = 'relay.8westit.com:21116'",
		"custom-rendezvous-server = 'relay.8westit.com'",
		"relay-server = 'relay.8westit.com'",
		"api-server = ''",
		"key = 'PUBKEY'",
	} {
		if !strings.Contains(got, want) {
			t.Fatalf("toml missing %q:\n%s", want, got)
		}
	}
	if strings.Contains(rdTomlContent("h", ""), "key =") {
		t.Fatal("empty relay key must omit the key line")
	}
}

func TestRdParseTomlValue(t *testing.T) {
	toml := "id = 'X'\npassword = 'ENCVALUE'\n[options]\nkey = 'k'\n"
	if v := rdParseTomlValue(toml, "password"); v != "ENCVALUE" {
		t.Fatalf("password parse: %q", v)
	}
	if v := rdParseTomlValue(toml, "missing"); v != "" {
		t.Fatalf("missing key should be empty, got %q", v)
	}
	// "pass" must not match "password"'s prefix rule in reverse: an unrelated key is not found.
	if v := rdParseTomlValue("passwordx = 'a'", "password"); v != "" {
		t.Fatalf("prefix collision: %q", v)
	}
}

func TestRdNewPassword(t *testing.T) {
	pw, err := rdNewPassword()
	if err != nil || len(pw) != 16 {
		t.Fatalf("pw=%q err=%v", pw, err)
	}
	for _, c := range pw {
		if !((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9')) {
			t.Fatalf("unsafe character %q in password", c)
		}
	}
	pw2, _ := rdNewPassword()
	if pw == pw2 {
		t.Fatal("two generated passwords should differ")
	}
}

func TestRdProvisionerTargetsConsoleUserContext(t *testing.T) {
	// The serving RustDesk instance lives in the console user's session; identity ops must target
	// that context (the root fallback exists only for the login window). Regression test for the
	// wrong-ID / unapplied-password dogfood bug (2026-07-21).
	withUser := &rdProvisioner{consoleUser: "frank"}
	if got := withUser.rdCfgDir(); !strings.Contains(got, "/Library/Preferences/com.carriez.RustDesk") ||
		strings.HasPrefix(got, "/var/root") {
		t.Fatalf("console-user cfg dir wrong: %q", got)
	}
	noUser := &rdProvisioner{}
	if got := noUser.rdCfgDir(); got != "/var/root/Library/Preferences/com.carriez.RustDesk" {
		t.Fatalf("root fallback cfg dir wrong: %q", got)
	}
}

func TestRdEvaluateApply(t *testing.T) {
	// Ported from the Windows EvaluateApplyResult semantics (RustDesk exit code is always 0;
	// "Done!" is the daemon ack; before/after are tri-state definitive config snapshots).
	s := func(v string) *string { return &v }
	cases := []struct {
		name     string
		doneSeen bool
		before   *string
		after    *string
		want     bool
	}{
		{"ack + verified change", true, s(""), s("ENC1"), true},
		{"ack, definitively unchanged", true, s("ENC1"), s("ENC1"), false},
		{"ack, config unreadable", true, nil, nil, true},
		{"no ack, verified change", false, s("ENC1"), s("ENC2"), true},
		{"no ack, unchanged", false, s("ENC1"), s("ENC1"), false},
		{"no ack, before unreadable", false, nil, s("ENC2"), false}, // ENC2 could be the OLD value
		{"no ack, nothing read", false, nil, nil, false},
		{"no ack, changed to empty", false, s("ENC1"), s(""), false},
	}
	for _, c := range cases {
		if got, _ := rdEvaluateApply(c.doneSeen, c.before, c.after); got != c.want {
			t.Fatalf("%s: got %v want %v", c.name, got, c.want)
		}
	}
}

func TestRdPinForArch(t *testing.T) {
	for _, arch := range []string{"arm64", "amd64"} {
		u, s, err := rdPinForArch(arch)
		if err != nil || !strings.HasPrefix(u, "https://github.com/rustdesk/rustdesk/releases/download/") || len(s) != 64 {
			t.Fatalf("%s: url=%q sha=%q err=%v", arch, u, s, err)
		}
	}
	if _, _, err := rdPinForArch("mips"); err == nil {
		t.Fatal("unknown arch must error")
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
