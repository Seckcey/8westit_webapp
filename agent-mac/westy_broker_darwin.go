//go:build darwin

package main

import (
	"errors"
	"fmt"
	"net"
	"os"
	"syscall"
)

const (
	westySolLocal       = 0     // SOL_LOCAL, <sys/un.h>
	westyLocalPeerCred  = 0x001 // LOCAL_PEERCRED: struct xucred captured when the peer connected
	westyLocalPeerToken = 0x006 // LOCAL_PEERTOKEN: the peer's audit_token_t
)

// listenWestyBroker creates the root-owned 0755 socket directory and a 0666 socket inside it. Only
// root can create entries in that directory, so a companion that checks the directory knows the
// listener is the agent. The socket mode lets the console user connect; the kernel peer check then
// decides everything. Anything unexpected at either path fails closed (/var/run is reset at boot).
func listenWestyBroker(dir, path string) (net.Listener, error) {
	if err := os.Mkdir(dir, 0o755); err != nil && !errors.Is(err, os.ErrExist) {
		return nil, err
	}
	info, err := os.Lstat(dir)
	if err != nil {
		return nil, err
	}
	if st, ok := info.Sys().(*syscall.Stat_t); !ok || !info.IsDir() || st.Uid != 0 {
		return nil, fmt.Errorf("socket directory is not a root-owned directory")
	}
	if err := os.Chmod(dir, 0o755); err != nil {
		return nil, err
	}
	if existing, err := os.Lstat(path); err == nil {
		st, ok := existing.Sys().(*syscall.Stat_t)
		if existing.Mode()&os.ModeType != os.ModeSocket || !ok || st.Uid != 0 {
			return nil, fmt.Errorf("socket path holds an unexpected file")
		}
		if err := os.Remove(path); err != nil {
			return nil, err
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	listener, err := net.ListenUnix("unix", &net.UnixAddr{Name: path, Net: "unix"})
	if err != nil {
		return nil, err
	}
	listener.SetUnlinkOnClose(true)
	if err := os.Chmod(path, 0o666); err != nil {
		_ = listener.Close()
		return nil, err
	}
	return listener, nil
}

func westyPeerIdentity(conn net.Conn) (westyPeer, error) {
	cred, token, err := westyPeerWords(conn)
	if err != nil {
		return westyPeer{}, err
	}
	return westyPeerFromKernel(cred, token)
}

// westyPeerWords reads the raw kernel words for a connected Unix socket. The standard library has no
// xucred or audit_token_t helper; GetsockoptICMPv6Filter is a plain 32-byte getsockopt buffer
// ([8]uint32), which is exactly one audit_token_t and the documented, truncated head of a struct
// xucred (cr_version, cr_uid, ...). No cgo is needed, so the universal build stays CGO_ENABLED=0.
func westyPeerWords(conn net.Conn) (cred, token [8]uint32, err error) {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return cred, token, errWestyPeer
	}
	raw, err := unixConn.SyscallConn()
	if err != nil {
		return cred, token, err
	}
	var credErr, tokenErr error
	if err := raw.Control(func(fd uintptr) {
		var value *syscall.ICMPv6Filter
		if value, credErr = syscall.GetsockoptICMPv6Filter(int(fd), westySolLocal, westyLocalPeerCred); credErr == nil {
			cred = value.Filt
		}
		if value, tokenErr = syscall.GetsockoptICMPv6Filter(int(fd), westySolLocal, westyLocalPeerToken); tokenErr == nil {
			token = value.Filt
		}
	}); err != nil {
		return cred, token, err
	}
	if credErr != nil {
		return cred, token, credErr
	}
	return cred, token, tokenErr
}
