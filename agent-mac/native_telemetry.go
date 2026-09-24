package main

import (
	"context"
	"log"
	"runtime"
	"strconv"
	"strings"
	"time"
)

const nativeTelemetrySchema = "milepost.native_telemetry.v1"

type nativeTelemetry struct {
	Schema        string  `json:"schema"`
	UptimeSeconds *uint64 `json:"uptime_seconds"`
	CPU           struct {
		LogicalCount   int      `json:"logical_count"`
		UtilizationPct *float64 `json:"utilization_pct"`
		Load1M         *float64 `json:"load_1m"`
		Load5M         *float64 `json:"load_5m"`
		Load15M        *float64 `json:"load_15m"`
	} `json:"cpu"`
	Memory struct {
		TotalBytes     *uint64 `json:"total_bytes"`
		AvailableBytes *uint64 `json:"available_bytes"`
		SwapTotalBytes *uint64 `json:"swap_total_bytes"`
		SwapFreeBytes  *uint64 `json:"swap_free_bytes"`
	} `json:"memory"`
	Disks     []nativeTelemetryDisk `json:"disks"`
	Processes struct {
		Total   *int `json:"total"`
		Running *int `json:"running"`
		Blocked *int `json:"blocked"`
	} `json:"processes"`
	Services struct {
		FailedCount *int     `json:"failed_count"`
		SystemState *string  `json:"system_state"`
		FailedUnits []string `json:"failed_units"`
	} `json:"services"`
	Updates struct {
		Backend        string `json:"backend"`
		Available      *int   `json:"available"`
		RebootRequired *bool  `json:"reboot_required"`
		ScanStatus     string `json:"scan_status"`
	} `json:"updates"`
	Hardware struct {
		Architecture   string  `json:"architecture"`
		KernelRelease  *string `json:"kernel_release"`
		Virtualization *string `json:"virtualization"`
	} `json:"hardware"`
	Security struct {
		FileVaultEnabled           *bool `json:"filevault_enabled"`
		SIPEnabled                 *bool `json:"sip_enabled"`
		ApplicationFirewallEnabled *bool `json:"application_firewall_enabled"`
	} `json:"security"`
	CollectionStatus []string `json:"collection_status"`
}

type nativeTelemetryDisk struct {
	Mountpoint     string  `json:"mountpoint"`
	FSType         *string `json:"fs_type"`
	TotalBytes     *uint64 `json:"total_bytes"`
	AvailableBytes *uint64 `json:"available_bytes"`
	FreeBytes      *uint64 `json:"free_bytes"`
}

func collectNativeTelemetry() nativeTelemetry {
	return collectNativeTelemetryWithHealth(collectMacOSHealth())
}

func collectNativeTelemetryWithHealth(health map[string]any) nativeTelemetry {
	var t nativeTelemetry
	t.Schema = nativeTelemetrySchema
	t.CPU.LogicalCount = runtime.NumCPU()
	t.Updates.Backend = "softwareupdate"
	t.Updates.ScanStatus = "not_run"
	t.Disks = []nativeTelemetryDisk{}
	t.Services.FailedUnits = []string{}
	if v, ok := health["uptime_seconds"].(uint64); ok {
		t.UptimeSeconds = &v
	}
	if v, ok := health["load_1m"].(float64); ok {
		t.CPU.Load1M = &v
	}
	if v, ok := health["load_5m"].(float64); ok {
		t.CPU.Load5M = &v
	}
	if v, ok := health["load_15m"].(float64); ok {
		t.CPU.Load15M = &v
	}
	if v, ok := health["memory_total_bytes"].(uint64); ok {
		t.Memory.TotalBytes = &v
	}
	if v, ok := health["memory_available_bytes"].(uint64); ok {
		t.Memory.AvailableBytes = &v
	}
	if v, ok := health["filevault_enabled"].(bool); ok {
		t.Security.FileVaultEnabled = &v
	}
	if v, ok := health["sip_enabled"].(bool); ok {
		t.Security.SIPEnabled = &v
	}
	if v, ok := health["application_firewall_enabled"].(bool); ok {
		t.Security.ApplicationFirewallEnabled = &v
	}
	if statuses, ok := health["collection_status"].([]string); ok {
		t.CollectionStatus = append(t.CollectionStatus, statuses...)
	}
	t.Hardware.Architecture = runtime.GOARCH
	if out := run("/usr/sbin/sysctl", "-n", "kern.osrelease"); out != "" {
		v := strings.TrimSpace(out)
		t.Hardware.KernelRelease = &v
	} else {
		t.CollectionStatus = append(t.CollectionStatus, "kernel_release_unavailable")
	}
	if out := run("/bin/df", "-kP", "/"); out != "" {
		lines := strings.Split(strings.TrimSpace(out), "\n")
		if len(lines) >= 2 {
			f := strings.Fields(lines[len(lines)-1])
			if len(f) >= 6 {
				total, e1 := strconv.ParseUint(f[1], 10, 64)
				avail, e2 := strconv.ParseUint(f[3], 10, 64)
				if e1 == nil && e2 == nil {
					total *= 1024
					avail *= 1024
					t.Disks = append(t.Disks, nativeTelemetryDisk{Mountpoint: "/", TotalBytes: &total, AvailableBytes: &avail, FreeBytes: &avail})
				}
			}
		}
	}
	if len(t.Disks) == 0 {
		t.CollectionStatus = append(t.CollectionStatus, "storage_unavailable")
	}
	if out := run("/bin/ps", "-A", "-c", "-o", "state="); out != "" {
		total, running, blocked := 0, 0, 0
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			s := strings.TrimSpace(line)
			if s == "" {
				continue
			}
			total++
			if strings.HasPrefix(s, "R") {
				running++
			}
			if strings.HasPrefix(s, "D") {
				blocked++
			}
		}
		t.Processes.Total = &total
		t.Processes.Running = &running
		t.Processes.Blocked = &blocked
	} else {
		t.CollectionStatus = append(t.CollectionStatus, "processes_unavailable")
	}
	if out := run("/bin/launchctl", "list"); out != "" {
		failed := 0
		for _, line := range strings.Split(out, "\n") {
			f := strings.Fields(line)
			if len(f) >= 3 && f[1] != "0" && f[1] != "-" {
				failed++
			}
		}
		state := "available"
		t.Services.FailedCount = &failed
		t.Services.SystemState = &state
	} else {
		t.CollectionStatus = append(t.CollectionStatus, "services_unavailable")
	}
	t.CollectionStatus = append(t.CollectionStatus, "cpu_utilization_not_collected", "swap_not_collected", "update_scan_not_run")
	return t
}

func runNativeTelemetryLoop(ctx context.Context, cli *client) {
	ticker := time.NewTicker(60 * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			if err := cli.postNativeTelemetry(collectNativeTelemetry()); err != nil {
				log.Printf("native telemetry: %v", err)
			}
		}
	}
}
