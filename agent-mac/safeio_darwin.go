//go:build darwin

package main

import (
	"bytes"
	"context"
	"os"
	"os/exec"
	"syscall"
	"time"
)

func rdRootOwnership() (int, int) { return 0, 0 }
func rdEffectiveUID() int         { return os.Geteuid() }

func rdSyncDirectory(path string) error {
	dir, err := os.Open(path)
	if err != nil {
		return err
	}
	// os.File.Sync uses F_FULLFSYNC on Darwin, which is appropriate for file contents but is not
	// consistently supported for directory descriptors. Plain fsync is the directory-entry
	// durability primitive after rename; propagate any real filesystem refusal fail-closed.
	if err := syscall.Fsync(int(dir.Fd())); err != nil {
		_ = dir.Close()
		return err
	}
	return dir.Close()
}

func rdOpenRegularNoFollow(path string) (*os.File, error) {
	fd, err := syscall.Open(path, syscall.O_RDONLY|syscall.O_NONBLOCK|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), path), nil
}

func rdArtifactMetadataSafe(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && stat.Uid == 0 && info.Mode().Perm()&0o022 == 0
}

func rdInternalUserReadMetadataAllowed(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return false
	}
	return rdUserMetadataAllowed(int(stat.Uid), os.Geteuid(), info.Mode())
}

func rdRunAsUser(ctx context.Context, uid, gid int, home, user, name string, args ...string) (string, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	// A non-nil empty Groups slice explicitly calls setgroups(0) before setgid/setuid. RustDesk needs
	// only the console user's UID, primary GID, and home; retaining root groups is unsafe, while copying
	// directory-service memberships can exceed macOS NGROUPS_MAX and fail the child launch.
	cmd.SysProcAttr = &syscall.SysProcAttr{Credential: &syscall.Credential{
		Uid: uint32(uid), Gid: uint32(gid), Groups: make([]uint32, 0),
	}}
	cmd.Dir = home
	cmd.Env = rdUserEnvironment(home, user)
	cmd.WaitDelay = 2 * time.Second
	return rdRunCommandBounded(cmd)
}

func rdWriteAsUser(ctx context.Context, uid, gid int, home, user, path string, data []byte) error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	cmd := exec.CommandContext(ctx, exe, "--internal-rustdesk-user-write", path)
	cmd.SysProcAttr = &syscall.SysProcAttr{Credential: &syscall.Credential{
		Uid: uint32(uid), Gid: uint32(gid), Groups: make([]uint32, 0),
	}}
	cmd.Dir = home
	cmd.Env = rdUserEnvironment(home, user)
	cmd.Stdin = bytes.NewReader(data)
	cmd.WaitDelay = 2 * time.Second
	return cmd.Run()
}
