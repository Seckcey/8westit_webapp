package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"
)

type fakeHostSource struct {
	files          map[string][]byte
	fileErrors     map[string]error
	commands       map[string]commandResult
	network        []networkFact
	networkPartial bool
	networkErr     error
	filesystems    map[string][2]uint64
	statErrors     map[string]error
	arch           string
	cpus           int
}

func (f *fakeHostSource) ReadFile(path string, maximum int64) ([]byte, error) {
	if err, ok := f.fileErrors[path]; ok {
		return nil, err
	}
	b, ok := f.files[path]
	if !ok {
		return nil, os.ErrNotExist
	}
	copyB := append([]byte(nil), b...)
	if int64(len(copyB)) > maximum {
		return copyB[:maximum], errFactTruncated
	}
	return copyB, nil
}

func commandKey(candidates, args []string) string {
	return candidates[0] + "\x00" + strings.Join(args, "\x00")
}

func (f *fakeHostSource) Run(_ context.Context, candidates, args []string, _ time.Duration, _ int) commandResult {
	if result, ok := f.commands[commandKey(candidates, args)]; ok {
		return result
	}
	return commandResult{ExitCode: -1}
}

func (f *fakeHostSource) NetworkInterfaces() ([]networkFact, bool, error) {
	return append([]networkFact(nil), f.network...), f.networkPartial, f.networkErr
}

func (f *fakeHostSource) FilesystemStats(path string) (uint64, uint64, error) {
	if err := f.statErrors[path]; err != nil {
		return 0, 0, err
	}
	values, ok := f.filesystems[path]
	if !ok {
		return 0, 0, errors.New("missing fixture")
	}
	return values[0], values[1], nil
}

func (f *fakeHostSource) Architecture() string { return f.arch }
func (f *fakeHostSource) CPUCount() int        { return f.cpus }

func healthyFixture() *fakeHostSource {
	f := &fakeHostSource{
		files: map[string][]byte{
			"/etc/os-release":                  []byte("ID=ubuntu\nNAME=Ubuntu\nPRETTY_NAME=\"Ubuntu 24.04.3 LTS\"\nVERSION_ID=\"24.04\"\nVERSION_CODENAME=noble\nUNSAFE=ignored\n"),
			"/proc/sys/kernel/osrelease":       []byte("6.8.0-79-generic\n"),
			"/proc/uptime":                     []byte("90061.75 1.0\n"),
			"/proc/loadavg":                    []byte("0.25 1.50 2.75 1/100 10\n"),
			"/proc/meminfo":                    []byte("MemTotal:       16384000 kB\nMemFree: 1000 kB\nMemAvailable: 8192000 kB\nSwapTotal: 1024 kB\nSwapFree: 512 kB\n"),
			"/proc/cpuinfo":                    []byte("processor: 0\nmodel name: Test CPU 9000\nprocessor: 1\n"),
			"/sys/class/dmi/id/sys_vendor":     []byte("Example Vendor\n"),
			"/sys/class/dmi/id/product_name":   []byte("Example Model\n"),
			"/sys/class/dmi/id/product_serial": []byte("SERIAL-1\n"),
			"/proc/self/mounts":                []byte("/dev/vda1 / ext4 rw 0 0\nproc /proc proc rw 0 0\nserver:/data /srv/data nfs4 rw 0 0\n/dev/vdb1 /space\\040name xfs rw 0 0\n"),
		},
		fileErrors: map[string]error{"/var/run/reboot-required": os.ErrNotExist},
		commands:   map[string]commandResult{},
		network: []networkFact{{Name: "eth0", MAC: "00:11:22:33:44:55", MTU: 1500,
			IPv4: []string{"192.0.2.10"}, IPv6: []string{"2001:db8::10"}}},
		filesystems: map[string][2]uint64{
			"/":           {100_000_000_000, 40_000_000_000},
			"/srv/data":   {200_000_000_000, 100_000_000_000},
			"/space name": {50_000_000_000, 25_000_000_000},
		},
		statErrors: map[string]error{}, arch: "amd64", cpus: 2,
	}
	f.commands[commandKey([]string{"/usr/bin/dpkg-query", "/bin/dpkg-query"}, []string{"-W", "-f=${binary:Package}\\t${Version}\\n"})] = commandResult{
		Output: "bash\t5.2.21-2ubuntu4\ncoreutils\t9.4-3ubuntu6\n", ExitCode: 0, Found: true,
	}
	f.commands[commandKey([]string{"/usr/bin/systemctl", "/bin/systemctl"}, []string{"is-system-running"})] = commandResult{
		Output: "degraded\n", ExitCode: 1, Found: true, Err: errors.New("exit status 1"),
	}
	f.commands[commandKey([]string{"/usr/bin/systemctl", "/bin/systemctl"}, []string{"list-units", "--type=service", "--state=failed", "--all", "--no-legend", "--no-pager", "--plain"})] = commandResult{
		Output: "broken.service loaded failed failed Broken service\n", ExitCode: 0, Found: true,
	}
	f.commands[commandKey([]string{"/usr/bin/who", "/bin/who"}, nil)] = commandResult{
		Output: "alice pts/0 2026-08-16 10:00\nalice pts/1 2026-08-16 10:01\nbob pts/2 2026-08-16 10:02\n", ExitCode: 0, Found: true,
	}
	f.commands[commandKey([]string{"/usr/bin/apt-get", "/bin/apt-get"}, []string{"-s", "-o", "Debug::NoLocking=1", "-o", "APT::Get::Show-Upgraded=true", "upgrade"})] = commandResult{
		Output: "Reading package lists...\nInst openssl [1] (2 repo)\nInst bash [1] (2 repo)\n", ExitCode: 0, Found: true,
	}
	return f
}

func TestCollectHealthyExactLinuxHealthV1(t *testing.T) {
	collector := &linuxInventoryCollector{source: healthyFixture()}
	inv := collector.Collect(context.Background())
	health := inv["linux_health"].(map[string]any)

	exactKeys := []string{
		"architecture", "collection_status", "failed_unit_count", "failed_units", "kernel_release",
		"load_15m", "load_1m", "load_5m", "logged_in_session_count", "logged_in_users",
		"memory_available_bytes", "memory_total_bytes", "package_backend", "reboot_required", "schema",
		"systemd_state", "updates_available", "uptime_seconds",
	}
	actualKeys := make([]string, 0, len(health))
	for key := range health {
		actualKeys = append(actualKeys, key)
	}
	sort.Strings(actualKeys)
	sort.Strings(exactKeys)
	if !reflect.DeepEqual(actualKeys, exactKeys) {
		t.Fatalf("linux_health keys mismatch\n got: %v\nwant: %v", actualKeys, exactKeys)
	}
	if health["schema"] != linuxHealthSchema || health["systemd_state"] != "degraded" || health["package_backend"] != "apt" {
		t.Fatalf("unexpected contract identity: %#v", health)
	}
	if health["failed_unit_count"] != 1 || health["logged_in_session_count"] != 3 {
		t.Fatalf("unexpected counts: %#v", health)
	}
	if !reflect.DeepEqual(health["logged_in_users"], []string{"alice", "bob"}) {
		t.Fatalf("users not bounded/deduped: %#v", health["logged_in_users"])
	}
	if health["updates_available"] != 2 || health["reboot_required"] != false {
		t.Fatalf("update facts mismatch: %#v", health)
	}
	if statuses := health["collection_status"].([]string); !reflect.DeepEqual(statuses, []string{"mounts_partial"}) {
		t.Fatalf("unsafe remote mount omission was not reported honestly: %v", statuses)
	}
	if _, exists := health["os_release"]; exists {
		t.Fatal("unlisted os_release leaked into closed health contract")
	}
	if _, exists := health["memory"]; exists {
		t.Fatal("unlisted nested memory leaked into closed health contract")
	}

	system := inv["system"].(map[string]any)
	if system["os"] != "Ubuntu 24.04.3 LTS" || system["manufacturer"] != "Example Vendor" || system["uptime"] != "1d 1h 1m" {
		t.Fatalf("generic system schema mismatch: %#v", system)
	}
	cpu := inv["cpu"].(map[string]any)
	if cpu["name"] != "Test CPU 9000" || cpu["cores"] != 2 || cpu["load_5m"] != 1.5 {
		t.Fatalf("generic CPU schema mismatch: %#v", cpu)
	}
	if len(inv["disks"].([]map[string]any)) != 2 || len(inv["software"].([]map[string]any)) != 2 {
		t.Fatalf("bounded inventory rows missing: %#v", inv)
	}
	if inventorySize(inv) > maxInventoryBytes {
		t.Fatalf("inventory exceeds cap: %d", inventorySize(inv))
	}
}

func TestCollectUnavailableFactsAreHonest(t *testing.T) {
	source := &fakeHostSource{
		files: map[string][]byte{}, fileErrors: map[string]error{}, commands: map[string]commandResult{},
		filesystems: map[string][2]uint64{}, statErrors: map[string]error{}, networkErr: errors.New("no net"),
		arch: "arm64", cpus: 8,
	}
	inv := (&linuxInventoryCollector{source: source}).Collect(context.Background())
	health := inv["linux_health"].(map[string]any)
	if health["package_backend"] != "unknown" || health["systemd_state"] != "unknown" {
		t.Fatalf("unsupported backends guessed: %#v", health)
	}
	if health["updates_available"] != nil || health["reboot_required"] != nil {
		t.Fatalf("unknown optional facts must be null: %#v", health)
	}
	want := []string{"os_release_unavailable", "hardware_partial", "cpu_partial", "mounts_partial", "network_partial", "packages_unavailable", "systemd_unavailable", "updates_unknown", "reboot_status_unknown", "users_unavailable"}
	if got := health["collection_status"].([]string); !reflect.DeepEqual(got, want) {
		t.Fatalf("collection status mismatch\n got %v\nwant %v", got, want)
	}
	if system := inv["system"].(map[string]any); system["os"] != "Linux" {
		t.Fatalf("OS fallback is not honest: %#v", system)
	}
}

func TestNetworkPartialAndAddressTruncationAreSurfaced(t *testing.T) {
	source := healthyFixture()
	for i := 0; i < maxNetworkAddresses+1; i++ {
		source.network[0].IPv4 = append(source.network[0].IPv4, fmt.Sprintf("192.0.2.%d", i+20))
	}
	rows, complete, truncated := (&linuxInventoryCollector{source: source}).network()
	if complete || !truncated || len(rows) != 1 {
		t.Fatalf("collector hid address truncation: complete=%v truncated=%v rows=%#v", complete, truncated, rows)
	}
	if got := strings.Count(rows[0]["ipv4"].(string), ",") + 1; got != maxNetworkAddresses {
		t.Fatalf("bounded IPv4 output has %d addresses, want %d", got, maxNetworkAddresses)
	}

	source = healthyFixture()
	source.networkPartial = true
	inv := (&linuxInventoryCollector{source: source}).Collect(context.Background())
	statuses := inv["linux_health"].(map[string]any)["collection_status"].([]string)
	found := false
	for _, status := range statuses {
		if status == "network_partial" {
			found = true
		}
	}
	if !found {
		t.Fatalf("source-level partial interface collection was not disclosed: %v", statuses)
	}
}

func TestParsersAreBoundedAndSanitized(t *testing.T) {
	osr := parseOSRelease("# comment\nID=ubuntu\nPRETTY_NAME=\"Good\\\" OS\"\nUNSAFE=drop\nNAME='Name'\n")
	if osr["PRETTY_NAME"] != `Good" OS` || osr["UNSAFE"] != "" || osr["NAME"] != "Name" {
		t.Fatalf("os-release parser: %#v", osr)
	}

	mounts, truncated, unsupported := parseMounts("proc /proc proc rw 0 0\n/dev/a / ext4 rw 0 0\n/dev/b /space\\040here xfs rw 0 0\n/dev/c /extra ext4 rw 0 0\nserver:/share /remote nfs4 rw 0 0\nsshfs /user fuse.sshfs rw 0 0\n", 2)
	if !truncated || !unsupported || len(mounts) != 2 || mounts[1].Path != "/space here" {
		t.Fatalf("mount parser: %#v truncated=%v unsupported=%v", mounts, truncated, unsupported)
	}

	packages, truncated := parseDPKGPackages("good\t1\nbad-control\x00\t2\nthird\t3\n", 2)
	if !truncated || len(packages) != 2 || strings.Contains(packages[1]["name"].(string), "\x00") {
		t.Fatalf("package parser not bounded/sanitized: %#v", packages)
	}

	var units strings.Builder
	for i := 0; i < 53; i++ {
		prefix := ""
		if i == 0 {
			prefix = "● "
		}
		fmt.Fprintf(&units, "%sunit-%02d.service loaded failed failed Unit description\n", prefix, i)
	}
	rows, total, truncated := parseSystemdUnits(units.String(), 50)
	if !truncated || len(rows) != 50 || total != 53 {
		t.Fatalf("failed units bounds: rows=%d total=%d truncated=%v", len(rows), total, truncated)
	}
	unexpectedRows, _, _ := parseSystemdUnits("odd.service loaded surprise odd Description\n", 50)
	if unexpectedRows[0]["active_state"] != "unknown" {
		t.Fatalf("unexpected systemd active state was not quarantined: %#v", unexpectedRows)
	}

	users, sessions, truncatedUsers := parseWho("alice pts/0\nalice pts/1\nbob pts/2\n", 1)
	if !truncatedUsers || sessions != 3 || !reflect.DeepEqual(users, []string{"alice"}) {
		t.Fatalf("who parser: %v %d %v", users, sessions, truncatedUsers)
	}
}

func TestBoundedBufferNeverGrowsPastLimit(t *testing.T) {
	b := &boundedBuffer{maximum: 5}
	if n, err := b.Write([]byte("123456789")); err != nil || n != 9 {
		t.Fatalf("write contract: n=%d err=%v", n, err)
	}
	if b.String() != "12345" || !b.truncated {
		t.Fatalf("buffer not capped: %q truncated=%v", b.String(), b.truncated)
	}
}

func TestHealthNumbersStayInsidePortalLiteralBounds(t *testing.T) {
	source := healthyFixture()
	source.files["/proc/uptime"] = []byte("3155760001 0\n")
	source.files["/proc/loadavg"] = []byte("1000000.01 0 0 1/1 1\n")
	source.files["/proc/meminfo"] = []byte("MemTotal: 1125899906842625 kB\nMemAvailable: 1 kB\n")
	health := (&linuxInventoryCollector{source: source}).Collect(context.Background())["linux_health"].(map[string]any)
	for _, field := range []string{"uptime_seconds", "load_1m", "load_5m", "load_15m", "memory_total_bytes", "memory_available_bytes"} {
		if _, exists := health[field]; exists {
			t.Fatalf("out-of-contract numeric fact %s was emitted: %#v", field, health[field])
		}
	}
	if got := health["collection_status"].([]string); !reflect.DeepEqual(got, []string{"cpu_partial", "mounts_partial"}) {
		t.Fatalf("numeric refusal status mismatch: %v", got)
	}

	if clean := sanitizeString("safe\u200bvalue\n", 64); clean != "safevalue" {
		t.Fatalf("portal-rejected control/format rune survived sanitization: %q", clean)
	}
}

func TestInterruptedSystemdProbeCannotReportHealthyState(t *testing.T) {
	source := healthyFixture()
	source.commands[commandKey([]string{"/usr/bin/systemctl", "/bin/systemctl"}, []string{"is-system-running"})] = commandResult{
		Output: "running\n", ExitCode: -1, Found: true, Err: context.DeadlineExceeded,
	}
	state, _, _, ok, _ := (&linuxInventoryCollector{source: source}).systemd(context.Background())
	if ok || state != "unknown" {
		t.Fatalf("interrupted systemd probe leaked a healthy state: state=%q ok=%v", state, ok)
	}
}

func TestClosedCollectionStatusVocabulary(t *testing.T) {
	allowed := map[string]bool{}
	for _, status := range collectionStatusOrder {
		if allowed[status] {
			t.Fatalf("duplicate status %q", status)
		}
		allowed[status] = true
	}
	if len(allowed) != 13 {
		t.Fatalf("unexpected status vocabulary size: %d", len(allowed))
	}
}
