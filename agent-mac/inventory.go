package main

import (
	"context"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// collectInventory builds the inventory snapshot in the exact shape the portal renderer expects
// (lib/inventory_view.php): system{manufacturer,model,serial,ram_gb,os,os_build,uptime}, cpu{name,cores},
// disks[]{drive,size_gb,free_gb}, network[]{name,ipv4,mac}, software[]{name,version,publisher}. Every
// section is best-effort: a failed command yields an empty section, never a crash. The exec calls live
// here; the parsing/assembly is in pure helpers below so it can be unit-tested without macOS.
func collectInventory() map[string]any {
	hw := parseHardware(run("system_profiler", "SPHardwareDataType"))
	name := firstNonEmpty(run("sw_vers", "-productName"), "macOS")
	ver := strings.TrimSpace(run("sw_vers", "-productVersion"))
	build := strings.TrimSpace(run("sw_vers", "-buildVersion"))

	system := map[string]any{
		"manufacturer": "Apple",
		"os":           strings.TrimSpace(name + " " + ver),
		"os_build":     build,
	}
	if v := hw["model"]; v != "" {
		system["model"] = v
	}
	if v := hw["serial"]; v != "" {
		system["serial"] = v
	}
	if gb := memGB(hw["memory"]); gb != "" {
		system["ram_gb"] = gb
	}
	if up := uptimeString(); up != "" {
		system["uptime"] = up
	}

	cpu := map[string]any{}
	if v := hw["chip"]; v != "" {
		cpu["name"] = v
	}
	if v := hw["cores"]; v != "" {
		cpu["cores"] = v
	}

	health := collectMacOSHealth()
	inv := map[string]any{
		"system":           system,
		"cpu":              cpu,
		"disks":            parseDf(run("df", "-k")),
		"network":          collectNetwork(),
		"software":         collectSoftware(),
		"macos_health":     health,
		"native_telemetry": collectNativeTelemetryWithHealth(health),
	}
	return inv
}

/* ── Pure parsers (unit-tested; no exec) ─────────────────────────────────────────────────────────── */

// parseHardware extracts fields from `system_profiler SPHardwareDataType` "Key: Value" output. Handles
// both Apple-silicon ("Chip:") and Intel ("Processor Name:") layouts. Returns normalized keys:
// model, chip, cores, memory, serial.
func parseHardware(text string) map[string]string {
	kv := map[string]string{}
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		i := strings.Index(line, ": ")
		if i <= 0 {
			continue
		}
		kv[strings.TrimSpace(line[:i])] = strings.TrimSpace(line[i+2:])
	}
	out := map[string]string{}
	out["model"] = firstNonEmpty(kv["Model Name"], kv["Model Identifier"])
	out["chip"] = firstNonEmpty(kv["Chip"], kv["Processor Name"])
	out["memory"] = kv["Memory"]
	out["serial"] = kv["Serial Number (system)"]
	if c := leadingInt(kv["Total Number of Cores"]); c != "" {
		out["cores"] = c // e.g. "10 (8 performance and 2 efficiency)" -> "10"
	}
	return out
}

// parseDf turns `df -k` output into disk rows for real (/dev/*) volumes: {drive: mountpoint, size_gb,
// free_gb}. 1024-blocks and Available are columns 2 and 4; the mount point is the final field.
func parseDf(text string) []map[string]any {
	var out []map[string]any
	seen := map[string]bool{}
	lines := strings.Split(text, "\n")
	for i, line := range lines {
		if i == 0 || strings.TrimSpace(line) == "" {
			continue // header / blanks
		}
		f := strings.Fields(line)
		if len(f) < 6 || !strings.HasPrefix(f[0], "/dev/") {
			continue
		}
		mount := f[len(f)-1]
		if seen[mount] {
			continue
		}
		seen[mount] = true
		out = append(out, map[string]any{
			"drive":   mount,
			"size_gb": kbToGB(f[1]),
			"free_gb": kbToGB(f[3]),
		})
	}
	return out
}

// memGB converts a system_profiler "Memory" value ("16 GB", "8 GB") to a numeric GB string. Returns "".
func memGB(s string) string {
	f := strings.Fields(strings.TrimSpace(s))
	if len(f) == 0 {
		return ""
	}
	n, err := strconv.ParseFloat(f[0], 64)
	if err != nil {
		return ""
	}
	if len(f) > 1 {
		switch strings.ToUpper(f[1]) {
		case "TB":
			n *= 1024
		case "MB":
			n /= 1024
		}
	}
	return trimFloat(n)
}

var leadingIntRE = regexp.MustCompile(`^\s*(\d+)`)

// leadingInt returns the leading integer of a string ("10 (8 performance…)" -> "10"), or "".
func leadingInt(s string) string {
	m := leadingIntRE.FindStringSubmatch(s)
	if len(m) == 2 {
		return m[1]
	}
	return ""
}

// kbToGB converts a 1024-byte-block count (as a string) to a GB string rounded to 1 decimal.
func kbToGB(kb string) string {
	n, err := strconv.ParseFloat(strings.TrimSpace(kb), 64)
	if err != nil {
		return ""
	}
	return trimFloat(n * 1024 / 1e9)
}

// trimFloat renders a float to 1 decimal without a trailing ".0" for whole numbers.
func trimFloat(n float64) string {
	s := strconv.FormatFloat(n, 'f', 1, 64)
	return strings.TrimSuffix(s, ".0")
}

func firstNonEmpty(a ...string) string {
	for _, s := range a {
		if strings.TrimSpace(s) != "" {
			return strings.TrimSpace(s)
		}
	}
	return ""
}

/* ── Collectors that touch the OS (not unit-tested) ──────────────────────────────────────────────── */

// collectNetwork lists active non-loopback interfaces with an IPv4 address, via the stdlib (no ifconfig
// parsing): {name, ipv4, mac}.
func collectNetwork() []map[string]any {
	var out []map[string]any
	ifaces, err := net.Interfaces()
	if err != nil {
		return out
	}
	for _, ifi := range ifaces {
		if ifi.Flags&net.FlagLoopback != 0 || ifi.Flags&net.FlagUp == 0 {
			continue
		}
		addrs, err := ifi.Addrs()
		if err != nil {
			continue
		}
		ipv4 := ""
		for _, a := range addrs {
			if ipn, ok := a.(*net.IPNet); ok {
				if v4 := ipn.IP.To4(); v4 != nil {
					ipv4 = v4.String()
					break
				}
			}
		}
		if ipv4 == "" {
			continue // only report interfaces that actually have an IPv4
		}
		out = append(out, map[string]any{
			"name": ifi.Name,
			"ipv4": ipv4,
			"mac":  ifi.HardwareAddr.String(),
		})
	}
	return out
}

// collectSoftware lists installed .app bundles under the standard application directories, with a
// best-effort version from each bundle's Info.plist (via `defaults`, which reads binary or XML plists).
// Bounded in count and per-lookup time so an inventory pass can't hang. Publisher is left blank in 7.1.
func collectSoftware() []map[string]any {
	const maxApps = 600
	var out []map[string]any
	seen := map[string]bool{}
	for _, dir := range []string{"/Applications", "/System/Applications"} {
		entries, err := os.ReadDir(dir)
		if err != nil {
			continue
		}
		for _, e := range entries {
			if len(out) >= maxApps {
				return out
			}
			if !strings.HasSuffix(e.Name(), ".app") {
				continue
			}
			name := strings.TrimSuffix(e.Name(), ".app")
			if seen[name] {
				continue
			}
			seen[name] = true
			out = append(out, map[string]any{
				"name":      name,
				"version":   appVersion(filepath.Join(dir, e.Name())),
				"publisher": "",
			})
		}
	}
	return out
}

// appVersion reads CFBundleShortVersionString from an app bundle, best-effort with a short timeout.
func appVersion(appPath string) string {
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, "defaults", "read", filepath.Join(appPath, "Contents", "Info"), "CFBundleShortVersionString").Output()
	if err != nil {
		return ""
	}
	return strings.TrimSpace(string(out))
}

// uptimeString formats system uptime from `sysctl -n kern.boottime` (e.g. "{ sec = 1719... }").
func uptimeString() string {
	raw := run("sysctl", "-n", "kern.boottime")
	m := regexp.MustCompile(`sec\s*=\s*(\d+)`).FindStringSubmatch(raw)
	if len(m) != 2 {
		return ""
	}
	secs, err := strconv.ParseInt(m[1], 10, 64)
	if err != nil {
		return ""
	}
	d := time.Since(time.Unix(secs, 0))
	if d < 0 {
		return ""
	}
	days := int(d.Hours()) / 24
	hrs := int(d.Hours()) % 24
	mins := int(d.Minutes()) % 60
	if days > 0 {
		return strconv.Itoa(days) + "d " + strconv.Itoa(hrs) + "h " + strconv.Itoa(mins) + "m"
	}
	return strconv.Itoa(hrs) + "h " + strconv.Itoa(mins) + "m"
}

// run executes a command with a bounded timeout and returns stdout (trimmed of nothing here — callers
// trim as needed). Any error yields "" so every inventory section degrades gracefully.
func run(name string, args ...string) string {
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, name, args...).Output()
	if err != nil {
		return ""
	}
	return string(out)
}
