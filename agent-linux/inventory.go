package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"
)

const (
	linuxHealthSchema           = "milepost.linux_health.v1"
	maxPackages                 = 2000
	maxMounts                   = 128
	maxInterfaces               = 64
	maxNetworkAddresses         = 16
	maxNetworkAddressCandidates = 64
	maxFailedUnits              = 50
	maxLoggedUsers              = 32
	maxInventoryBytes           = 1_300_000
	maxUptimeSeconds            = 3_155_760_000
	maxHealthLoad               = 1_000_000
	maxMemoryBytes              = 1_152_921_504_606_846_976
	maxHealthCount              = 1_000_000
)

var collectionStatusOrder = []string{
	"os_release_unavailable",
	"hardware_partial",
	"cpu_partial",
	"mounts_partial",
	"network_partial",
	"packages_unavailable",
	"packages_truncated",
	"systemd_unavailable",
	"failed_units_truncated",
	"updates_unknown",
	"reboot_status_unknown",
	"users_unavailable",
	"inventory_truncated",
}

type linuxInventoryCollector struct{ source hostSource }

func newLinuxInventoryCollector() *linuxInventoryCollector {
	return &linuxInventoryCollector{source: realHostSource{}}
}

func (c *linuxInventoryCollector) OSRelease() map[string]string {
	b, err := c.source.ReadFile("/etc/os-release", 64*1024)
	if err != nil {
		return map[string]string{}
	}
	return parseOSRelease(string(b))
}

func (c *linuxInventoryCollector) KernelRelease() string {
	b, err := c.source.ReadFile("/proc/sys/kernel/osrelease", 512)
	if err != nil {
		return ""
	}
	return sanitizeString(string(b), 128)
}

func (c *linuxInventoryCollector) Collect(ctx context.Context) map[string]any {
	statuses := map[string]bool{}
	osRelease := c.OSRelease()
	if len(osRelease) == 0 {
		statuses["os_release_unavailable"] = true
	}

	kernelRelease := c.KernelRelease()
	uptimeSeconds, uptimeOK := c.uptimeSeconds()
	load, loadOK := c.loadAverage()
	memory, memoryOK := c.memory()
	cpuName := c.cpuName()
	if cpuName == "" || !loadOK || !memoryOK {
		statuses["cpu_partial"] = true
	}

	hardware, hardwareComplete := c.hardware()
	if !hardwareComplete {
		statuses["hardware_partial"] = true
	}
	system := map[string]any{
		"os": firstNonEmpty(osRelease["PRETTY_NAME"], osRelease["NAME"], "Linux"),
	}
	if kernelRelease != "" {
		system["os_build"] = kernelRelease
	}
	for key, value := range hardware {
		if value != "" {
			system[key] = value
		}
	}
	if total, ok := memory["total_bytes"].(uint64); memoryOK && ok && total > 0 {
		system["ram_gb"] = bytesToGB(total)
	}
	if uptimeOK {
		system["uptime"] = formatUptime(uptimeSeconds)
	}

	cpu := map[string]any{"cores": c.cpuCount()}
	if cpuName != "" {
		cpu["name"] = cpuName
	}
	if loadOK {
		cpu["load_1m"] = load[0]
		cpu["load_5m"] = load[1]
		cpu["load_15m"] = load[2]
	}

	disks, mountsOK, mountsTruncated := c.filesystems()
	if !mountsOK || mountsTruncated {
		statuses["mounts_partial"] = true
	}
	network, networkOK, networkTruncated := c.network()
	if !networkOK || networkTruncated {
		statuses["network_partial"] = true
	}

	software, packageBackend, packagesOK, packagesTruncated := c.packages(ctx)
	if !packagesOK {
		statuses["packages_unavailable"] = true
	}
	if packagesTruncated {
		statuses["packages_truncated"] = true
	}

	systemdState, failedUnits, failedUnitCount, systemdOK, failedTruncated := c.systemd(ctx)
	if !systemdOK {
		statuses["systemd_unavailable"] = true
	}
	if failedTruncated {
		statuses["failed_units_truncated"] = true
	}

	users, sessionCount, usersOK, usersTruncated := c.loggedInUsers(ctx)
	if !usersOK {
		statuses["users_unavailable"] = true
	}
	if usersTruncated {
		statuses["inventory_truncated"] = true
	}

	updatesAvailable, updatesKnown := c.updatesAvailable(ctx, packageBackend)
	if !updatesKnown {
		statuses["updates_unknown"] = true
	}
	rebootRequired, rebootKnown := c.rebootRequired(packageBackend)
	if !rebootKnown {
		statuses["reboot_status_unknown"] = true
	}

	health := map[string]any{
		"schema":                  linuxHealthSchema,
		"architecture":            sanitizeString(c.source.Architecture(), 32),
		"package_backend":         packageBackend,
		"systemd_state":           systemdState,
		"failed_unit_count":       failedUnitCount,
		"failed_units":            failedUnits,
		"logged_in_users":         users,
		"logged_in_session_count": sessionCount,
		"updates_available":       nil,
		"reboot_required":         nil,
	}
	if kernelRelease != "" {
		health["kernel_release"] = kernelRelease
	}
	if uptimeOK {
		health["uptime_seconds"] = uptimeSeconds
	}
	if loadOK {
		health["load_1m"] = load[0]
		health["load_5m"] = load[1]
		health["load_15m"] = load[2]
	}
	if memoryOK {
		health["memory_total_bytes"] = memory["total_bytes"]
		health["memory_available_bytes"] = memory["available_bytes"]
	}
	if updatesKnown {
		health["updates_available"] = updatesAvailable
	}
	if rebootKnown {
		health["reboot_required"] = rebootRequired
	}

	inv := map[string]any{
		"system":       system,
		"cpu":          cpu,
		"disks":        disks,
		"network":      network,
		"software":     software,
		"linux_health": health,
	}
	health["collection_status"] = orderedCollectionStatus(statuses)
	if inventorySize(inv) > maxInventoryBytes {
		statuses["inventory_truncated"] = true
		health["collection_status"] = orderedCollectionStatus(statuses)
		for len(software) > 0 && inventorySize(inv) > maxInventoryBytes {
			cut := len(software) / 10
			if cut < 1 {
				cut = 1
			}
			software = software[:len(software)-cut]
			inv["software"] = software
		}
	}
	return inv
}

func (c *linuxInventoryCollector) hardware() (map[string]string, bool) {
	paths := map[string][]string{
		"manufacturer": {"/sys/class/dmi/id/sys_vendor"},
		"model":        {"/sys/class/dmi/id/product_name", "/proc/device-tree/model"},
		"serial":       {"/sys/class/dmi/id/product_serial", "/proc/device-tree/serial-number"},
	}
	out := map[string]string{}
	complete := true
	for key, candidates := range paths {
		for _, path := range candidates {
			b, err := c.source.ReadFile(path, 1024)
			if err == nil {
				out[key] = sanitizeString(strings.TrimRight(string(b), "\x00"), 128)
				if out[key] != "" {
					break
				}
			}
		}
		if out[key] == "" {
			complete = false
		}
	}
	return out, complete
}

func (c *linuxInventoryCollector) cpuName() string {
	b, err := c.source.ReadFile("/proc/cpuinfo", 512*1024)
	if err != nil && !errors.Is(err, errFactTruncated) {
		return ""
	}
	for _, line := range strings.Split(string(b), "\n") {
		key, value, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		switch strings.ToLower(strings.TrimSpace(key)) {
		case "model name", "hardware", "processor":
			if clean := sanitizeString(value, 160); clean != "" && !allDigits(clean) {
				return clean
			}
		}
	}
	return ""
}

func (c *linuxInventoryCollector) cpuCount() int {
	count := c.source.CPUCount()
	if count < 1 {
		count = 1
	}
	if count > 4096 {
		count = 4096
	}
	return count
}

func (c *linuxInventoryCollector) uptimeSeconds() (uint64, bool) {
	b, err := c.source.ReadFile("/proc/uptime", 256)
	if err != nil {
		return 0, false
	}
	fields := strings.Fields(string(b))
	if len(fields) == 0 {
		return 0, false
	}
	seconds, err := strconv.ParseFloat(fields[0], 64)
	if err != nil || seconds < 0 || seconds > maxUptimeSeconds {
		return 0, false
	}
	return uint64(seconds), true
}

func (c *linuxInventoryCollector) loadAverage() ([3]float64, bool) {
	var result [3]float64
	b, err := c.source.ReadFile("/proc/loadavg", 256)
	if err != nil {
		return result, false
	}
	fields := strings.Fields(string(b))
	if len(fields) < 3 {
		return result, false
	}
	for i := 0; i < 3; i++ {
		value, err := strconv.ParseFloat(fields[i], 64)
		if err != nil || math.IsNaN(value) || math.IsInf(value, 0) || value < 0 || value > maxHealthLoad {
			return [3]float64{}, false
		}
		result[i] = math.Round(value*100) / 100
	}
	return result, true
}

func (c *linuxInventoryCollector) memory() (map[string]any, bool) {
	b, err := c.source.ReadFile("/proc/meminfo", 64*1024)
	if err != nil {
		return map[string]any{}, false
	}
	wanted := map[string]string{
		"MemTotal":     "total_bytes",
		"MemAvailable": "available_bytes",
		"MemFree":      "free_bytes",
		"SwapTotal":    "swap_total_bytes",
		"SwapFree":     "swap_free_bytes",
	}
	out := map[string]any{}
	for _, line := range strings.Split(string(b), "\n") {
		key, rest, ok := strings.Cut(line, ":")
		name, wantedKey := wanted[strings.TrimSpace(key)]
		if !ok || !wantedKey {
			continue
		}
		fields := strings.Fields(rest)
		if len(fields) == 0 {
			continue
		}
		kb, err := strconv.ParseUint(fields[0], 10, 64)
		if err == nil && kb <= math.MaxUint64/1024 {
			out[name] = kb * 1024
		}
	}
	_, totalOK := out["total_bytes"]
	_, availableOK := out["available_bytes"]
	if !totalOK || !availableOK {
		return out, false
	}
	total := out["total_bytes"].(uint64)
	available := out["available_bytes"].(uint64)
	return out, total <= maxMemoryBytes && available <= total
}

func (c *linuxInventoryCollector) filesystems() ([]map[string]any, bool, bool) {
	b, err := c.source.ReadFile("/proc/self/mounts", 512*1024)
	if err != nil && !errors.Is(err, errFactTruncated) {
		return []map[string]any{}, false, false
	}
	mounts, parseTruncated, unsupported := parseMounts(string(b), maxMounts)
	rows := make([]map[string]any, 0, len(mounts))
	partial := errors.Is(err, errFactTruncated) || unsupported
	for _, mount := range mounts {
		total, free, statErr := c.source.FilesystemStats(mount.Path)
		if statErr != nil || total == 0 {
			partial = true
			continue
		}
		rows = append(rows, map[string]any{
			"drive":      mount.Path,
			"size_gb":    bytesToGB(total),
			"free_gb":    bytesToGB(free),
			"filesystem": mount.Type,
		})
	}
	return rows, !partial, parseTruncated || errors.Is(err, errFactTruncated)
}

func (c *linuxInventoryCollector) network() ([]map[string]any, bool, bool) {
	facts, sourcePartial, err := c.source.NetworkInterfaces()
	if err != nil {
		return []map[string]any{}, false, false
	}
	truncated := len(facts) > maxInterfaces
	if truncated {
		facts = facts[:maxInterfaces]
	}
	rows := make([]map[string]any, 0, len(facts))
	for _, fact := range facts {
		if len(fact.IPv4) > maxNetworkAddresses || len(fact.IPv6) > maxNetworkAddresses {
			truncated = true
		}
		row := map[string]any{
			"name": sanitizeString(fact.Name, 64),
			"mac":  sanitizeString(fact.MAC, 32),
			"mtu":  fact.MTU,
		}
		if len(fact.IPv4) > 0 {
			row["ipv4"] = strings.Join(limitStrings(fact.IPv4, maxNetworkAddresses, 45), ", ")
		}
		if len(fact.IPv6) > 0 {
			row["ipv6"] = strings.Join(limitStrings(fact.IPv6, maxNetworkAddresses, 64), ", ")
		}
		rows = append(rows, row)
	}
	return rows, !sourcePartial && !truncated, truncated
}

func (c *linuxInventoryCollector) packages(ctx context.Context) ([]map[string]any, string, bool, bool) {
	result := c.source.Run(ctx,
		[]string{"/usr/bin/dpkg-query", "/bin/dpkg-query"},
		[]string{"-W", "-f=${binary:Package}\\t${Version}\\n"},
		30*time.Second, 2*1024*1024)
	if !result.Found || result.ExitCode != 0 || result.Err != nil && result.ExitCode < 0 {
		return []map[string]any{}, "unknown", false, result.Truncated
	}
	rows, truncated := parseDPKGPackages(result.Output, maxPackages)
	return rows, "apt", true, truncated || result.Truncated
}

func (c *linuxInventoryCollector) systemd(ctx context.Context) (string, []map[string]any, int, bool, bool) {
	stateResult := c.source.Run(ctx,
		[]string{"/usr/bin/systemctl", "/bin/systemctl"},
		[]string{"is-system-running"}, 8*time.Second, 4096)
	if !stateResult.Found {
		return "unknown", []map[string]any{}, 0, false, false
	}
	state := normalizeSystemdState(stateResult.Output)
	stateInterrupted := stateResult.Truncated || errors.Is(stateResult.Err, context.Canceled) || errors.Is(stateResult.Err, context.DeadlineExceeded)
	stateOK := !stateInterrupted && (state != "unknown" || strings.TrimSpace(stateResult.Output) == "unknown")
	if stateInterrupted {
		state = "unknown"
	}
	failedResult := c.source.Run(ctx,
		[]string{"/usr/bin/systemctl", "/bin/systemctl"},
		[]string{"list-units", "--type=service", "--state=failed", "--all", "--no-legend", "--no-pager", "--plain"},
		10*time.Second, 512*1024)
	if !failedResult.Found || failedResult.ExitCode != 0 || failedResult.Err != nil {
		return state, []map[string]any{}, 0, false, failedResult.Truncated
	}
	failed, failedCount, truncated := parseSystemdUnits(failedResult.Output, maxFailedUnits)
	return state, failed, failedCount, stateOK, truncated || failedResult.Truncated
}

func (c *linuxInventoryCollector) loggedInUsers(ctx context.Context) ([]string, int, bool, bool) {
	result := c.source.Run(ctx, []string{"/usr/bin/who", "/bin/who"}, nil, 5*time.Second, 128*1024)
	if !result.Found || result.ExitCode != 0 || result.Err != nil {
		return []string{}, 0, false, result.Truncated
	}
	users, sessions, truncated := parseWho(result.Output, maxLoggedUsers)
	return users, sessions, true, truncated || result.Truncated
}

func (c *linuxInventoryCollector) updatesAvailable(ctx context.Context, backend string) (int, bool) {
	if backend != "apt" {
		return 0, false
	}
	result := c.source.Run(ctx,
		[]string{"/usr/bin/apt-get", "/bin/apt-get"},
		[]string{"-s", "-o", "Debug::NoLocking=1", "-o", "APT::Get::Show-Upgraded=true", "upgrade"},
		30*time.Second, 1024*1024)
	if !result.Found || result.ExitCode != 0 || result.Err != nil || result.Truncated {
		return 0, false
	}
	count := 0
	for _, line := range strings.Split(result.Output, "\n") {
		if strings.HasPrefix(line, "Inst ") {
			count++
			if count > 100000 {
				return 0, false
			}
		}
	}
	return count, true
}

func (c *linuxInventoryCollector) rebootRequired(backend string) (bool, bool) {
	if backend != "apt" {
		return false, false
	}
	_, err := c.source.ReadFile("/var/run/reboot-required", 4096)
	if err == nil || errors.Is(err, errFactTruncated) {
		return true, true
	}
	if errors.Is(err, os.ErrNotExist) {
		return false, true
	}
	return false, false
}

type mountFact struct {
	Path string
	Type string
}

func parseMounts(text string, maximum int) ([]mountFact, bool, bool) {
	pseudo := map[string]bool{
		"proc": true, "sysfs": true, "devtmpfs": true, "devpts": true, "tmpfs": true,
		"securityfs": true, "cgroup": true, "cgroup2": true, "pstore": true, "debugfs": true,
		"tracefs": true, "configfs": true, "fusectl": true, "mqueue": true, "hugetlbfs": true,
		"rpc_pipefs": true, "autofs": true, "binfmt_misc": true, "efivarfs": true, "bpf": true,
		"selinuxfs": true, "nsfs": true, "sockfs": true, "pipefs": true, "ramfs": true,
	}
	// Statfs can block indefinitely on a dead network or userspace filesystem. Probe only known
	// in-kernel local filesystems and report unsupported real mounts through mounts_partial.
	local := map[string]bool{
		"rootfs": true, "ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true,
		"f2fs": true, "bcachefs": true, "jfs": true, "nilfs2": true, "reiserfs": true,
		"vfat": true, "msdos": true, "exfat": true, "ntfs": true, "ntfs3": true,
		"hfs": true, "hfsplus": true, "udf": true, "iso9660": true, "squashfs": true,
		"erofs": true, "zfs": true, "ubifs": true, "jffs2": true, "overlay": true, "aufs": true,
	}
	seen := map[string]bool{}
	var out []mountFact
	truncated := false
	unsupported := false
	for _, line := range strings.Split(text, "\n") {
		fields := strings.Fields(line)
		if len(fields) < 3 || pseudo[fields[2]] {
			continue
		}
		if !local[fields[2]] {
			unsupported = true
			continue
		}
		mount := decodeMountField(fields[1])
		if mount == "" || !strings.HasPrefix(mount, "/") || seen[mount] {
			continue
		}
		if len(out) >= maximum {
			truncated = true
			continue
		}
		seen[mount] = true
		out = append(out, mountFact{Path: sanitizeString(mount, 512), Type: sanitizeString(fields[2], 64)})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Path < out[j].Path })
	return out, truncated, unsupported
}

func decodeMountField(value string) string {
	replacer := strings.NewReplacer(`\040`, " ", `\011`, "\t", `\012`, "\n", `\134`, `\`)
	return replacer.Replace(value)
}

func parseDPKGPackages(text string, maximum int) ([]map[string]any, bool) {
	rows := make([]map[string]any, 0)
	truncated := false
	for _, line := range strings.Split(text, "\n") {
		if strings.TrimSpace(line) == "" {
			continue
		}
		name, version, ok := strings.Cut(line, "\t")
		name = sanitizeString(name, 192)
		version = sanitizeString(version, 192)
		if !ok || name == "" {
			continue
		}
		if len(rows) >= maximum {
			truncated = true
			continue
		}
		rows = append(rows, map[string]any{"name": name, "version": version, "publisher": ""})
	}
	return rows, truncated
}

func parseSystemdUnits(text string, maximum int) ([]map[string]any, int, bool) {
	var rows []map[string]any
	total := 0
	truncated := false
	for _, line := range strings.Split(text, "\n") {
		fields := strings.Fields(line)
		if len(fields) > 0 && fields[0] == "●" {
			fields = fields[1:]
		}
		if len(fields) < 4 {
			continue
		}
		name := sanitizeString(strings.TrimPrefix(fields[0], "●"), 256)
		if name == "" || !strings.HasSuffix(name, ".service") {
			continue
		}
		if total < maxHealthCount {
			total++
		} else {
			truncated = true
		}
		if len(rows) >= maximum {
			truncated = true
		} else {
			rows = append(rows, map[string]any{
				"name":         name,
				"active_state": normalizeUnitActiveState(fields[2]),
				"sub_state":    sanitizeString(fields[3], 32),
			})
		}
	}
	sort.Slice(rows, func(i, j int) bool { return rows[i]["name"].(string) < rows[j]["name"].(string) })
	return rows, total, truncated
}

func normalizeUnitActiveState(value string) string {
	state := sanitizeString(value, 32)
	switch state {
	case "active", "reloading", "inactive", "failed", "activating", "deactivating", "maintenance", "unknown":
		return state
	default:
		return "unknown"
	}
}

func normalizeSystemdState(value string) string {
	state := strings.TrimSpace(strings.SplitN(value, "\n", 2)[0])
	switch state {
	case "running", "degraded", "maintenance", "starting", "stopping", "offline", "unknown":
		return state
	default:
		return "unknown"
	}
}

func parseWho(text string, maximum int) ([]string, int, bool) {
	seen := map[string]bool{}
	users := []string{}
	sessions := 0
	truncated := false
	for _, line := range strings.Split(text, "\n") {
		fields := strings.Fields(line)
		if len(fields) == 0 {
			continue
		}
		if sessions < maxHealthCount {
			sessions++
		} else {
			truncated = true
		}
		user := sanitizeString(fields[0], 64)
		if user == "" || seen[user] {
			continue
		}
		if len(users) >= maximum {
			truncated = true
			continue
		}
		seen[user] = true
		users = append(users, user)
	}
	return users, sessions, truncated
}

func parseOSRelease(text string) map[string]string {
	allowed := map[string]bool{
		"ID": true, "NAME": true, "PRETTY_NAME": true, "VERSION_ID": true, "VERSION_CODENAME": true,
	}
	out := map[string]string{}
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		key = strings.TrimSpace(key)
		if !ok || !allowed[key] {
			continue
		}
		value = strings.TrimSpace(value)
		if len(value) >= 2 && ((value[0] == '"' && value[len(value)-1] == '"') || (value[0] == '\'' && value[len(value)-1] == '\'')) {
			quote := value[0]
			value = value[1 : len(value)-1]
			if quote == '"' {
				value = strings.NewReplacer(`\"`, `"`, `\\`, `\`, `\$`, `$`, "`", "`").Replace(value)
			}
		}
		out[key] = sanitizeString(value, 256)
	}
	return out
}

func orderedCollectionStatus(status map[string]bool) []string {
	out := []string{}
	for _, key := range collectionStatusOrder {
		if status[key] {
			out = append(out, key)
		}
	}
	return out
}

func inventorySize(value map[string]any) int {
	b, err := json.Marshal(value)
	if err != nil {
		return maxInventoryBytes + 1
	}
	return len(b)
}

func bytesToGB(value uint64) string {
	return strconv.FormatFloat(float64(value)/1_000_000_000, 'f', 1, 64)
}

func formatUptime(seconds uint64) string {
	days := seconds / 86400
	hours := seconds % 86400 / 3600
	minutes := seconds % 3600 / 60
	if days > 0 {
		return fmt.Sprintf("%dd %dh %dm", days, hours, minutes)
	}
	return fmt.Sprintf("%dh %dm", hours, minutes)
}

func firstNonEmpty(values ...string) string {
	for _, value := range values {
		if strings.TrimSpace(value) != "" {
			return strings.TrimSpace(value)
		}
	}
	return ""
}

func allDigits(value string) bool {
	if value == "" {
		return false
	}
	for _, r := range value {
		if r < '0' || r > '9' {
			return false
		}
	}
	return true
}

func limitStrings(values []string, maximum, stringMaximum int) []string {
	if len(values) > maximum {
		values = values[:maximum]
	}
	out := make([]string, 0, len(values))
	for _, value := range values {
		if clean := sanitizeString(value, stringMaximum); clean != "" {
			out = append(out, clean)
		}
	}
	return out
}
