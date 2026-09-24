package main

import (
	"bytes"
	"context"
	"errors"
	"io"
	"math"
	"os"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	macOSHealthSchema      = "milepost.macos_health.v1"
	macOSHealthTimeout     = 3 * time.Second
	macOSHealthWaitDelay   = 500 * time.Millisecond
	macOSHealthOutputLimit = 16 * 1024
	macOSHealthMaxUptime   = uint64(3_155_760_000)
	macOSHealthMaxLoad     = float64(1_000_000)
	macOSHealthMaxMemory   = uint64(1_152_921_504_606_846_976)
)

var macOSHealthStatusOrder = []string{
	"uptime_unavailable",
	"load_unavailable",
	"memory_total_unavailable",
	"memory_available_unavailable",
	"memory_available_estimated",
	"filevault_unknown",
	"sip_unknown",
	"application_firewall_unknown",
	"collection_truncated",
	"collection_timeout",
}

type macOSHealthCommandResult struct {
	Output    string
	OK        bool
	TimedOut  bool
	Truncated bool
}

type macOSHealthSource interface {
	Run(context.Context, string, []string, time.Duration, int) macOSHealthCommandResult
}

type realMacOSHealthSource struct{}

// healthBoundedBuffer satisfies io.Writer while retaining only a fixed prefix. Native health
// commands have tiny expected responses; retaining a bounded prefix prevents a compromised helper
// from growing the agent without limit.
type healthBoundedBuffer struct {
	bytes.Buffer
	maximum   int
	truncated bool
}

func (b *healthBoundedBuffer) Write(p []byte) (int, error) {
	written := len(p)
	remaining := b.maximum - b.Len()
	if remaining > 0 {
		if len(p) > remaining {
			b.truncated = true
			p = p[:remaining]
		}
		_, _ = b.Buffer.Write(p)
	} else if len(p) > 0 {
		b.truncated = true
	}
	return written, nil
}

func (realMacOSHealthSource) Run(parent context.Context, path string, args []string, timeout time.Duration, maximum int) macOSHealthCommandResult {
	ctx, cancel := context.WithTimeout(parent, timeout)
	defer cancel()
	stdout := &healthBoundedBuffer{maximum: maximum}
	cmd := exec.CommandContext(ctx, path, args...)
	// CommandContext kills the direct child on cancellation. WaitDelay additionally bounds a wait
	// for pipes inherited by a descendant after that direct child exits.
	cmd.WaitDelay = macOSHealthWaitDelay
	env := os.Environ()
	filtered := env[:0]
	for _, entry := range env {
		if strings.HasPrefix(entry, "LC_ALL=") || strings.HasPrefix(entry, "LANG=") {
			continue
		}
		filtered = append(filtered, entry)
	}
	cmd.Env = append(filtered, "LC_ALL=C", "LANG=C")
	cmd.Stdout = stdout
	cmd.Stderr = io.Discard
	err := cmd.Run()
	return macOSHealthCommandResult{
		Output:    stdout.String(),
		OK:        err == nil && !stdout.truncated,
		TimedOut:  errors.Is(ctx.Err(), context.DeadlineExceeded),
		Truncated: stdout.truncated,
	}
}

type macOSHealthCollector struct {
	source macOSHealthSource
	now    func() time.Time
}

func collectMacOSHealth() map[string]any {
	return (&macOSHealthCollector{source: realMacOSHealthSource{}, now: time.Now}).Collect(context.Background())
}

// Collect reports only read-only host facts. Every native call has an absolute executable path,
// fixed arguments, a short timeout, and bounded output. Unknown observations remain null and receive
// a closed status code; command output and errors never enter the report.
func (c *macOSHealthCollector) Collect(ctx context.Context) map[string]any {
	statuses := map[string]bool{}
	timedOut := false
	truncated := false
	run := func(path string, args ...string) macOSHealthCommandResult {
		result := c.source.Run(ctx, path, args, macOSHealthTimeout, macOSHealthOutputLimit)
		if result.TimedOut {
			timedOut = true
		}
		if result.Truncated {
			truncated = true
		}
		return result
	}

	health := map[string]any{
		"schema":                       macOSHealthSchema,
		"uptime_seconds":               nil,
		"load_1m":                      nil,
		"load_5m":                      nil,
		"load_15m":                     nil,
		"memory_total_bytes":           nil,
		"memory_available_bytes":       nil,
		"filevault_enabled":            nil,
		"sip_enabled":                  nil,
		"application_firewall_enabled": nil,
	}

	boot := run("/usr/sbin/sysctl", "-n", "kern.boottime")
	if boot.OK && !boot.Truncated {
		if seconds, ok := parseMacOSUptime(boot.Output, c.now()); ok {
			health["uptime_seconds"] = seconds
		} else {
			statuses["uptime_unavailable"] = true
		}
	} else {
		statuses["uptime_unavailable"] = true
	}

	load := run("/usr/sbin/sysctl", "-n", "vm.loadavg")
	if values, ok := parseMacOSLoadAverage(load.Output); load.OK && !load.Truncated && ok {
		health["load_1m"] = values[0]
		health["load_5m"] = values[1]
		health["load_15m"] = values[2]
	} else {
		statuses["load_unavailable"] = true
	}

	totalResult := run("/usr/sbin/sysctl", "-n", "hw.memsize")
	total, totalOK := parseMacOSMemoryTotal(totalResult.Output)
	if !totalResult.OK || totalResult.Truncated || !totalOK {
		statuses["memory_total_unavailable"] = true
	} else {
		health["memory_total_bytes"] = total
	}
	vmStat := run("/usr/bin/vm_stat")
	available, availableOK := parseMacOSAvailableMemory(vmStat.Output, total, totalOK)
	if !vmStat.OK || vmStat.Truncated || !availableOK {
		statuses["memory_available_unavailable"] = true
	} else {
		health["memory_available_bytes"] = available
		statuses["memory_available_estimated"] = true
	}

	fileVault := run("/usr/bin/fdesetup", "status")
	if value, ok := parseMacOSFileVault(fileVault.Output); fileVault.OK && !fileVault.Truncated && ok {
		health["filevault_enabled"] = value
	} else {
		statuses["filevault_unknown"] = true
	}
	sip := run("/usr/bin/csrutil", "status")
	if value, ok := parseMacOSSIP(sip.Output); sip.OK && !sip.Truncated && ok {
		health["sip_enabled"] = value
	} else {
		statuses["sip_unknown"] = true
	}
	firewall := run("/usr/libexec/ApplicationFirewall/socketfilterfw", "--getglobalstate")
	if value, ok := parseMacOSApplicationFirewall(firewall.Output); firewall.OK && !firewall.Truncated && ok {
		health["application_firewall_enabled"] = value
	} else {
		statuses["application_firewall_unknown"] = true
	}

	if truncated {
		statuses["collection_truncated"] = true
	}
	if timedOut {
		statuses["collection_timeout"] = true
	}
	health["collection_status"] = orderedMacOSHealthStatus(statuses)
	return health
}

var macOSBootTimeRE = regexp.MustCompile(`sec\s*=\s*(\d+)`)

func parseMacOSUptime(text string, now time.Time) (uint64, bool) {
	match := macOSBootTimeRE.FindStringSubmatch(text)
	if len(match) != 2 {
		return 0, false
	}
	boot, err := strconv.ParseInt(match[1], 10, 64)
	if err != nil || boot < 0 || now.Unix() < boot {
		return 0, false
	}
	seconds := uint64(now.Unix() - boot)
	return seconds, seconds <= macOSHealthMaxUptime
}

func parseMacOSLoadAverage(text string) ([3]float64, bool) {
	var values [3]float64
	fields := strings.Fields(strings.NewReplacer("{", " ", "}", " ").Replace(text))
	if len(fields) != 3 {
		return values, false
	}
	for index := range values {
		value, err := strconv.ParseFloat(fields[index], 64)
		if err != nil || math.IsNaN(value) || math.IsInf(value, 0) || value < 0 || value > macOSHealthMaxLoad {
			return [3]float64{}, false
		}
		values[index] = math.Round(value*100) / 100
	}
	return values, true
}

func parseMacOSMemoryTotal(text string) (uint64, bool) {
	value, err := strconv.ParseUint(strings.TrimSpace(text), 10, 64)
	return value, err == nil && value > 0 && value <= macOSHealthMaxMemory
}

var macOSVMPageSizeRE = regexp.MustCompile(`page size of\s+(\d+)\s+bytes`)

// parseMacOSAvailableMemory uses free + inactive + speculative VM pages. This is a useful, stable
// pressure-oriented estimate, not an exact Apple "available" metric; the report always carries
// memory_available_estimated when this value is emitted.
func parseMacOSAvailableMemory(text string, total uint64, totalKnown bool) (uint64, bool) {
	pageMatch := macOSVMPageSizeRE.FindStringSubmatch(text)
	if len(pageMatch) != 2 {
		return 0, false
	}
	pageSize, err := strconv.ParseUint(pageMatch[1], 10, 64)
	if err != nil || pageSize == 0 || pageSize > 1<<20 {
		return 0, false
	}
	wanted := map[string]bool{"Pages free": true, "Pages inactive": true, "Pages speculative": true}
	counts := map[string]uint64{}
	for _, line := range strings.Split(text, "\n") {
		key, raw, ok := strings.Cut(line, ":")
		key = strings.TrimSpace(key)
		if !ok || !wanted[key] {
			continue
		}
		value := strings.TrimSuffix(strings.TrimSpace(raw), ".")
		count, parseErr := strconv.ParseUint(value, 10, 64)
		if parseErr != nil {
			return 0, false
		}
		counts[key] = count
	}
	for key := range wanted {
		if _, ok := counts[key]; !ok {
			return 0, false
		}
	}
	pages := counts["Pages free"]
	for _, key := range []string{"Pages inactive", "Pages speculative"} {
		if math.MaxUint64-pages < counts[key] {
			return 0, false
		}
		pages += counts[key]
	}
	if pages > math.MaxUint64/pageSize {
		return 0, false
	}
	available := pages * pageSize
	if available > macOSHealthMaxMemory || (totalKnown && available > total) {
		return 0, false
	}
	return available, true
}

func parseMacOSFileVault(text string) (bool, bool) {
	switch strings.TrimSpace(text) {
	case "FileVault is On.":
		return true, true
	case "FileVault is Off.":
		return false, true
	default:
		return false, false
	}
}

func parseMacOSSIP(text string) (bool, bool) {
	switch strings.TrimSpace(text) {
	case "System Integrity Protection status: enabled.":
		return true, true
	case "System Integrity Protection status: disabled.":
		return false, true
	default:
		return false, false
	}
}

func parseMacOSApplicationFirewall(text string) (bool, bool) {
	trimmed := strings.TrimSpace(text)
	if strings.HasPrefix(trimmed, "Firewall is enabled. (State = ") && strings.HasSuffix(trimmed, ")") {
		state := strings.TrimSuffix(strings.TrimPrefix(trimmed, "Firewall is enabled. (State = "), ")")
		value, err := strconv.Atoi(state)
		return true, err == nil && value > 0
	}
	if trimmed == "Firewall is disabled. (State = 0)" {
		return false, true
	}
	return false, false
}

func orderedMacOSHealthStatus(statuses map[string]bool) []string {
	out := make([]string, 0, len(statuses))
	for _, status := range macOSHealthStatusOrder {
		if statuses[status] {
			out = append(out, status)
		}
	}
	return out
}
