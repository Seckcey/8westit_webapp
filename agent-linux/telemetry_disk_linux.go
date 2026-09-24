//go:build linux

package main

import "syscall"

func collectDiskTelemetry(mounts []telemetryMount) []map[string]any {
	rows := []map[string]any{}
	for _, mount := range mounts {
		var s syscall.Statfs_t
		if syscall.Statfs(mount.Path, &s) != nil {
			continue
		}
		rows = append(rows, map[string]any{
			"mountpoint": mount.Path, "fs_type": mount.Type, "total_bytes": s.Blocks * uint64(s.Bsize), "free_bytes": s.Bfree * uint64(s.Bsize), "available_bytes": s.Bavail * uint64(s.Bsize), "inodes_total": s.Files, "inodes_free": s.Ffree, "read_only": mount.ReadOnly,
		})
	}
	return rows
}
