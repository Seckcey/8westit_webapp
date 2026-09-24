//go:build linux

package main

import (
	"net"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestSystemdReadyNotification(t *testing.T) {
	dir, err := os.MkdirTemp("", "mp-ready-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(dir) })
	for _, address := range []string{filepath.Join(dir, "notify"), "@" + filepath.Base(dir)} {
		t.Run(address, func(t *testing.T) {
			listener, err := net.ListenUnixgram("unixgram", &net.UnixAddr{Name: address, Net: "unixgram"})
			if err != nil {
				t.Fatal(err)
			}
			defer listener.Close()
			if err := notifySystemdReady(address); err != nil {
				t.Fatal(err)
			}
			if err := listener.SetReadDeadline(time.Now().Add(time.Second)); err != nil {
				t.Fatal(err)
			}
			buffer := make([]byte, 128)
			n, _, err := listener.ReadFromUnix(buffer)
			if err != nil || string(buffer[:n]) != "READY=1" {
				t.Fatalf("notification = %q, error = %v", buffer[:n], err)
			}
		})
	}
}

func TestSystemdReadyNotificationFailsClosed(t *testing.T) {
	for _, address := range []string{"", "relative", "/", "@", "/tmp/notify\x00", "/tmp/notify\n", "/missing-milepost-notify/socket"} {
		if err := notifySystemdReady(address); err == nil {
			t.Errorf("accepted unavailable or invalid notification address %q", address)
		}
	}
}
