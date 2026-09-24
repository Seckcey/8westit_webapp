package main

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"
)

type macOSHealthCall struct {
	path    string
	args    []string
	timeout time.Duration
	maximum int
}

type fakeMacOSHealthSource struct {
	results map[string]macOSHealthCommandResult
	calls   []macOSHealthCall
}

func macOSHealthCommandKey(path string, args ...string) string {
	return path + "\x00" + strings.Join(args, "\x00")
}

func (f *fakeMacOSHealthSource) Run(_ context.Context, path string, args []string, timeout time.Duration, maximum int) macOSHealthCommandResult {
	f.calls = append(f.calls, macOSHealthCall{path: path, args: append([]string(nil), args...), timeout: timeout, maximum: maximum})
	return f.results[macOSHealthCommandKey(path, args...)]
}

func healthyMacOSHealthFixture(now time.Time) *fakeMacOSHealthSource {
	boot := now.Unix() - 90061
	return &fakeMacOSHealthSource{results: map[string]macOSHealthCommandResult{
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "kern.boottime"): {
			Output: "{ sec = " + strconvFormatInt(boot) + ", usec = 0 } Tue Sep 22 10:00:00 2026\n", OK: true,
		},
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "vm.loadavg"): {
			Output: "{ 0.256 1.504 2.75 }\n", OK: true,
		},
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "hw.memsize"): {
			Output: "17179869184\n", OK: true,
		},
		macOSHealthCommandKey("/usr/bin/vm_stat"): {
			Output: "Mach Virtual Memory Statistics: (page size of 16384 bytes)\nPages free: 100000.\nPages active: 200000.\nPages inactive: 400000.\nPages speculative: 10000.\n", OK: true,
		},
		macOSHealthCommandKey("/usr/bin/fdesetup", "status"): {
			Output: "FileVault is On.\n", OK: true,
		},
		macOSHealthCommandKey("/usr/bin/csrutil", "status"): {
			Output: "System Integrity Protection status: enabled.\n", OK: true,
		},
		macOSHealthCommandKey("/usr/libexec/ApplicationFirewall/socketfilterfw", "--getglobalstate"): {
			Output: "Firewall is disabled. (State = 0)\n", OK: true,
		},
	}}
}

func strconvFormatInt(value int64) string {
	// Keeping fixture construction local avoids a fragile hard-coded Unix timestamp.
	return fmt.Sprintf("%d", value)
}

func TestCollectMacOSHealthExactV1Contract(t *testing.T) {
	now := time.Date(2026, 9, 23, 20, 0, 0, 0, time.UTC)
	source := healthyMacOSHealthFixture(now)
	health := (&macOSHealthCollector{source: source, now: func() time.Time { return now }}).Collect(context.Background())

	wantKeys := []string{
		"application_firewall_enabled", "collection_status", "filevault_enabled", "load_15m",
		"load_1m", "load_5m", "memory_available_bytes", "memory_total_bytes", "schema",
		"sip_enabled", "uptime_seconds",
	}
	gotKeys := make([]string, 0, len(health))
	for key := range health {
		gotKeys = append(gotKeys, key)
	}
	sort.Strings(wantKeys)
	sort.Strings(gotKeys)
	if !reflect.DeepEqual(gotKeys, wantKeys) {
		t.Fatalf("macos_health keys mismatch\n got: %v\nwant: %v", gotKeys, wantKeys)
	}
	if health["schema"] != macOSHealthSchema || health["uptime_seconds"] != uint64(90061) {
		t.Fatalf("identity/uptime mismatch: %#v", health)
	}
	if health["load_1m"] != 0.26 || health["load_5m"] != 1.5 || health["load_15m"] != 2.75 {
		t.Fatalf("load mismatch: %#v", health)
	}
	if health["memory_total_bytes"] != uint64(17179869184) || health["memory_available_bytes"] != uint64(8355840000) {
		t.Fatalf("memory mismatch: %#v", health)
	}
	if health["filevault_enabled"] != true || health["sip_enabled"] != true || health["application_firewall_enabled"] != false {
		t.Fatalf("security posture mismatch: %#v", health)
	}
	if !reflect.DeepEqual(health["collection_status"], []string{"memory_available_estimated"}) {
		t.Fatalf("estimate disclosure missing: %#v", health["collection_status"])
	}
}

func TestCollectMacOSHealthTimeoutAndUnknownAreExplicit(t *testing.T) {
	source := &fakeMacOSHealthSource{results: map[string]macOSHealthCommandResult{
		macOSHealthCommandKey("/usr/bin/fdesetup", "status"): {Output: "Encryption in progress", OK: true},
		macOSHealthCommandKey("/usr/bin/csrutil", "status"): {
			Output: "System Integrity Protection status: unknown (Custom Configuration).", OK: true,
		},
		macOSHealthCommandKey("/usr/libexec/ApplicationFirewall/socketfilterfw", "--getglobalstate"): {
			TimedOut: true,
		},
	}}
	health := (&macOSHealthCollector{source: source, now: time.Now}).Collect(context.Background())
	for _, field := range []string{
		"uptime_seconds", "load_1m", "load_5m", "load_15m", "memory_total_bytes",
		"memory_available_bytes", "filevault_enabled", "sip_enabled", "application_firewall_enabled",
	} {
		if health[field] != nil {
			t.Fatalf("unknown %s was guessed: %#v", field, health[field])
		}
	}
	want := []string{
		"uptime_unavailable", "load_unavailable", "memory_total_unavailable",
		"memory_available_unavailable", "filevault_unknown", "sip_unknown",
		"application_firewall_unknown", "collection_timeout",
	}
	if !reflect.DeepEqual(health["collection_status"], want) {
		t.Fatalf("unknown status mismatch\n got: %v\nwant: %v", health["collection_status"], want)
	}
}

func TestCollectMacOSHealthRejectsValidLookingTruncatedOutput(t *testing.T) {
	now := time.Now()
	source := healthyMacOSHealthFixture(now)
	key := macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "kern.boottime")
	result := source.results[key]
	result.Truncated = true
	source.results[key] = result
	health := (&macOSHealthCollector{source: source, now: func() time.Time { return now }}).Collect(context.Background())
	if health["uptime_seconds"] != nil {
		t.Fatalf("valid-looking truncated uptime was accepted: %#v", health["uptime_seconds"])
	}
	statuses := health["collection_status"].([]string)
	if !reflect.DeepEqual(statuses, []string{"uptime_unavailable", "memory_available_estimated", "collection_truncated"}) {
		t.Fatalf("truncation was not reported explicitly: %v", statuses)
	}
}

func TestMacOSHealthParsersRejectAmbiguousAndOutOfBoundsValues(t *testing.T) {
	now := time.Unix(2_000_000_000, 0)
	if _, ok := parseMacOSUptime("{ sec = 2000000001, usec = 0 }", now); ok {
		t.Fatal("future boot time accepted")
	}
	if _, ok := parseMacOSLoadAverage("{ NaN 1 2 }"); ok {
		t.Fatal("non-finite load accepted")
	}
	if _, ok := parseMacOSLoadAverage("{ 1 2 }"); ok {
		t.Fatal("partial load accepted")
	}
	if _, ok := parseMacOSMemoryTotal("1152921504606846977"); ok {
		t.Fatal("out-of-contract memory total accepted")
	}
	vm := "Mach Virtual Memory Statistics: (page size of 4096 bytes)\nPages free: 10.\nPages inactive: 20.\nPages speculative: 5.\n"
	if got, ok := parseMacOSAvailableMemory(vm, 1024, true); ok || got != 0 {
		t.Fatal("available memory above total accepted")
	}
	for name, parse := range map[string]func(string) (bool, bool){
		"filevault transition": parseMacOSFileVault,
		"sip custom":           parseMacOSSIP,
		"firewall malformed":   parseMacOSApplicationFirewall,
	} {
		if value, ok := parse("unknown raw response"); ok || value {
			t.Fatalf("%s guessed a boolean", name)
		}
	}
}

func TestMacOSHealthUsesOnlyFixedBoundedNativeCommands(t *testing.T) {
	now := time.Now()
	source := healthyMacOSHealthFixture(now)
	(&macOSHealthCollector{source: source, now: func() time.Time { return now }}).Collect(context.Background())
	want := []string{
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "kern.boottime"),
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "vm.loadavg"),
		macOSHealthCommandKey("/usr/sbin/sysctl", "-n", "hw.memsize"),
		macOSHealthCommandKey("/usr/bin/vm_stat"),
		macOSHealthCommandKey("/usr/bin/fdesetup", "status"),
		macOSHealthCommandKey("/usr/bin/csrutil", "status"),
		macOSHealthCommandKey("/usr/libexec/ApplicationFirewall/socketfilterfw", "--getglobalstate"),
	}
	if len(source.calls) != len(want) {
		t.Fatalf("command count=%d want=%d", len(source.calls), len(want))
	}
	for index, call := range source.calls {
		if got := macOSHealthCommandKey(call.path, call.args...); got != want[index] {
			t.Fatalf("command %d changed: %q want %q", index, got, want[index])
		}
		if call.timeout != macOSHealthTimeout || call.maximum != macOSHealthOutputLimit {
			t.Fatalf("command %d is not bounded: %#v", index, call)
		}
	}
}

func TestMacOSHealthReportNeverIncludesRawCommandOutput(t *testing.T) {
	now := time.Now()
	source := healthyMacOSHealthFixture(now)
	secret := "PRIVATE-RAW-OUTPUT-MUST-NOT-PERSIST"
	result := source.results[macOSHealthCommandKey("/usr/bin/fdesetup", "status")]
	result.Output = secret
	source.results[macOSHealthCommandKey("/usr/bin/fdesetup", "status")] = result
	health := (&macOSHealthCollector{source: source, now: func() time.Time { return now }}).Collect(context.Background())
	encoded, err := json.Marshal(health)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(encoded), secret) {
		t.Fatalf("raw command output leaked: %s", encoded)
	}
	if len(encoded) > 1024 {
		t.Fatalf("health report unexpectedly large: %d bytes", len(encoded))
	}
}

func TestHealthBoundedBufferRetainsOnlyLimit(t *testing.T) {
	buffer := &healthBoundedBuffer{maximum: 5}
	if written, err := buffer.Write([]byte("123456789")); err != nil || written != 9 {
		t.Fatalf("writer contract: written=%d err=%v", written, err)
	}
	if buffer.String() != "12345" || !buffer.truncated {
		t.Fatalf("buffer was not bounded/truncation-marked: %q truncated=%v", buffer.String(), buffer.truncated)
	}
}

func TestRealMacOSHealthSourceForcesCLocale(t *testing.T) {
	result := (realMacOSHealthSource{}).Run(context.Background(), os.Args[0], []string{
		"-test.run=^TestMacOSHealthCommandHelper$", "--", "health-locale-helper",
	}, 2*time.Second, 1024)
	if !result.OK || result.TimedOut || result.Truncated || !strings.Contains(result.Output, "C|C") {
		t.Fatalf("locale was not forced: %#v", result)
	}
}

func TestRealMacOSHealthSourceBoundsInheritedPipeWait(t *testing.T) {
	started := time.Now()
	result := (realMacOSHealthSource{}).Run(context.Background(), os.Args[0], []string{
		"-test.run=^TestMacOSHealthCommandHelper$", "--", "health-pipe-helper",
	}, 3*time.Second, 1024)
	elapsed := time.Since(started)
	if result.OK {
		t.Fatalf("inherited pipe wait was accepted as a complete command: %#v", result)
	}
	if elapsed > 2*time.Second {
		t.Fatalf("inherited stdout held command for %s despite WaitDelay", elapsed)
	}
}

// TestMacOSHealthCommandHelper is run only in subprocesses started by the two real-source tests.
func TestMacOSHealthCommandHelper(t *testing.T) {
	marker := ""
	for _, arg := range os.Args {
		if strings.HasPrefix(arg, "health-") {
			marker = arg
		}
	}
	switch marker {
	case "health-locale-helper":
		fmt.Printf("%s|%s", os.Getenv("LC_ALL"), os.Getenv("LANG"))
	case "health-pipe-helper":
		child := exec.Command(os.Args[0], "-test.run=^TestMacOSHealthCommandHelper$", "--", "health-pipe-sleeper")
		child.Stdout = os.Stdout
		child.Stderr = os.Stderr
		if err := child.Start(); err != nil {
			t.Fatal(err)
		}
	case "health-pipe-sleeper":
		time.Sleep(3 * time.Second)
	}
}
