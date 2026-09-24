package main

import "testing"

func TestNativeTelemetryParsers(t *testing.T) {
	memory := parseNativeMemory("MemTotal: 1024 kB\nMemAvailable: 512 kB\nSwapTotal: 64 kB\nSwapFree: 32 kB\n")
	if memory["total_bytes"] != uint64(1048576) || memory["swap_free_bytes"] != uint64(32768) {
		t.Fatalf("memory=%+v", memory)
	}
	idle, total, ok := parseCPUStat("cpu  10 2 3 40 5 0 0 0 0 0\n")
	if !ok || idle != 45 || total != 60 {
		t.Fatalf("cpu idle=%d total=%d ok=%v", idle, total, ok)
	}
	ioStats, ok := parseDiskstats("   8       0 sda 10 0 20 0 30 0 40 0 0 0 0 0\n   8 1 sda1 99 0 99 0 99 0 99 0 0 0 0 0\n 253 0 dm-0 99 0 99 0 99 0 99 0 0 0 0 0\n")
	if !ok || ioStats["read_bytes"] != uint64(10240) || ioStats["write_ops"] != uint64(30) {
		t.Fatalf("io=%+v", ioStats)
	}
	if wholeBlockDevice("sda1") || wholeBlockDevice("dm-0") || !wholeBlockDevice("nvme0n1") {
		t.Fatal("diskstats whole-device filter accepted a partition/layer or rejected NVMe")
	}
}

func TestTelemetryMountParserPreservesReadOnly(t *testing.T) {
	mounts := parseTelemetryMounts("/dev/sda1 / ext4 rw,relatime 0 0\n/dev/sdb1 /data xfs ro,nosuid 0 0\n")
	if len(mounts) != 2 || mounts[0].ReadOnly || !mounts[1].ReadOnly {
		t.Fatalf("mounts=%+v", mounts)
	}
}
