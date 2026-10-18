//go:build !darwin

package main

import (
	"errors"
	"net"
)

var errWestyUnsupported = errors.New("the Westy Companion broker requires macOS")

func listenWestyBroker(string, string) (net.Listener, error) { return nil, errWestyUnsupported }
func westyPeerIdentity(net.Conn) (westyPeer, error)          { return westyPeer{}, errWestyUnsupported }
