//go:build darwin

package main

import (
	"net"
	"os"
	"path/filepath"
	"syscall"
	"testing"
)

// westyShortTempDir keeps socket paths under the 104-byte sun_path limit.
func westyShortTempDir(t *testing.T) string {
	t.Helper()
	dir, err := os.MkdirTemp("/tmp", "wb")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(dir) })
	return dir
}

// The raw-word offsets are the whole peer check, so prove them against this real kernel: the
// connecting process's uid and pid must appear exactly where westyPeerFromKernel reads them.
func TestWestyKernelPeerWordsMatchThisProcess(t *testing.T) {
	path := filepath.Join(westyShortTempDir(t), "peer.sock")
	listener, err := net.ListenUnix("unix", &net.UnixAddr{Name: path, Net: "unix"})
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()
	client, err := net.DialUnix("unix", nil, &net.UnixAddr{Name: path, Net: "unix"})
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	server, err := listener.AcceptUnix()
	if err != nil {
		t.Fatal(err)
	}
	defer server.Close()
	if _, err := client.Write([]byte("x\n")); err != nil {
		t.Fatal(err)
	}
	buffer := make([]byte, 2)
	if _, err := server.Read(buffer); err != nil {
		t.Fatal(err)
	}
	cred, token, err := westyPeerWords(server)
	if err != nil {
		t.Fatalf("LOCAL_PEERCRED/LOCAL_PEERTOKEN unavailable: %v", err)
	}
	euid, ruid, pid := uint32(os.Geteuid()), uint32(os.Getuid()), uint32(os.Getpid())
	if cred[0] != 0 || cred[1] != euid {
		t.Fatalf("xucred words = %v, want version 0 and uid %d", cred, euid)
	}
	if token[1] != euid || token[3] != ruid || token[5] != pid {
		t.Fatalf("audit token words = %v, want euid %d ruid %d pid %d", token, euid, ruid, pid)
	}
	t.Logf("audit session %d", token[6])
	// The companion verifies the listener the same way from its side of the connection.
	listenerCred, _, err := westyPeerWords(client)
	if err != nil || listenerCred[0] != 0 || listenerCred[1] != euid {
		t.Fatalf("listener xucred from the client side = %v, %v", listenerCred, err)
	}
}

func TestWestyListenerOwnsItsDirectoryAndFailsClosed(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("socket ownership checks require root")
	}
	base := westyShortTempDir(t)
	dir := filepath.Join(base, "com.8westit.agent")
	path := filepath.Join(dir, "westy.sock")
	listener, err := listenWestyBroker(dir, path)
	if err != nil {
		t.Fatal(err)
	}
	dirInfo, _ := os.Lstat(dir)
	sockInfo, _ := os.Lstat(path)
	if dirInfo.Mode().Perm() != 0o755 || dirInfo.Sys().(*syscall.Stat_t).Uid != 0 ||
		sockInfo.Mode()&os.ModeType != os.ModeSocket || sockInfo.Mode().Perm() != 0o666 {
		t.Fatalf("modes: directory %v, socket %v", dirInfo.Mode(), sockInfo.Mode())
	}
	_ = listener.Close()
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatal("closing the listener left its socket behind")
	}

	// A stale socket from a killed agent is replaced.
	stale, err := net.ListenUnix("unix", &net.UnixAddr{Name: path, Net: "unix"})
	if err != nil {
		t.Fatal(err)
	}
	stale.SetUnlinkOnClose(false)
	_ = stale.Close()
	listener, err = listenWestyBroker(dir, path)
	if err != nil {
		t.Fatalf("stale socket was not replaced: %v", err)
	}
	_ = listener.Close()

	// Anything else at the socket path, or a directory that is not root's, fails closed.
	if err := os.WriteFile(path, []byte("not a socket"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := listenWestyBroker(dir, path); err == nil {
		t.Fatal("a regular file at the socket path was accepted")
	}
	_ = os.Remove(path)
	if err := os.Symlink("/etc/hosts", path); err != nil {
		t.Fatal(err)
	}
	if _, err := listenWestyBroker(dir, path); err == nil {
		t.Fatal("a symlink at the socket path was accepted")
	}
	_ = os.Remove(path)
	if err := os.Chown(dir, 501, 20); err != nil {
		t.Fatal(err)
	}
	if _, err := listenWestyBroker(dir, path); err == nil {
		t.Fatal("a directory owned by another user was accepted")
	}
	linked := filepath.Join(base, "linked")
	if err := os.Symlink(base, linked); err != nil {
		t.Fatal(err)
	}
	if _, err := listenWestyBroker(linked, filepath.Join(linked, "westy.sock")); err == nil {
		t.Fatal("a symlinked socket directory was accepted")
	}
}
