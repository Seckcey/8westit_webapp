//go:build linux

package main

import (
	"errors"
	"net"
	"strings"
	"time"
)

// notifySystemdReady is sent by the main helper process only after its socket
// has the required ownership and mode. No child process can signal readiness.
func notifySystemdReady(address string) error {
	if address == "" {
		return errors.New("systemd notification address is required")
	}
	if len(address) < 2 || (address[0] != '/' && address[0] != '@') || strings.ContainsAny(address, "\x00\r\n") {
		return errors.New("invalid systemd notification address")
	}
	connection, err := net.DialUnix("unixgram", nil, &net.UnixAddr{Name: address, Net: "unixgram"})
	if err != nil {
		return err
	}
	defer connection.Close()
	if err := connection.SetWriteDeadline(time.Now().Add(time.Second)); err != nil {
		return err
	}
	_, err = connection.Write([]byte("READY=1"))
	return err
}
