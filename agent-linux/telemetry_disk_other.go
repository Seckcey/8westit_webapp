//go:build !linux

package main

func collectDiskTelemetry(_ []telemetryMount) []map[string]any { return []map[string]any{} }
