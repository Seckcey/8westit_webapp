//go:build linux

package main

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

func requireUnprivilegedRuntime() error {
	if os.Geteuid() == 0 {
		return errors.New("refusing to run as root; use the dedicated milepost-agent service account")
	}
	return nil
}

func protectedFileStat(path string) (os.FileInfo, *syscall.Stat_t, error) {
	info, err := os.Lstat(path)
	if err != nil {
		return nil, nil, err
	}
	if !info.Mode().IsRegular() || info.Mode()&os.ModeSymlink != 0 {
		return nil, nil, fmt.Errorf("%s must be a regular non-symlink file", filepath.Base(path))
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return nil, nil, fmt.Errorf("%s ownership is unavailable", filepath.Base(path))
	}
	return info, st, nil
}

func validateProtectedConfig(path string) error {
	info, st, err := protectedFileStat(path)
	if err != nil {
		return err
	}
	if st.Nlink != 1 || validateOwnershipMode(st.Uid, st.Gid, 0, uint32(os.Getegid()), info.Mode(), 0o640) != nil {
		return fmt.Errorf("%s must be a single-link root-owned file, group-owned by the service, and mode 0640", filepath.Base(path))
	}
	return nil
}

func validateProtectedState(path string) error {
	info, st, err := protectedFileStat(path)
	if err != nil {
		return err
	}
	if st.Nlink != 1 || validateOwnershipMode(st.Uid, st.Gid, uint32(os.Geteuid()), uint32(os.Getegid()), info.Mode(), 0o600) != nil {
		return fmt.Errorf("%s must be a single-link service-owned file with mode 0600", filepath.Base(path))
	}
	return nil
}

func validateOpenedProtectedConfig(f *os.File) error {
	return validateOpenedProtectedFile(f, 0, uint32(os.Getegid()), 0o640, "config.json")
}

func validateOpenedProtectedState(f *os.File) error {
	return validateOpenedProtectedFile(f, uint32(os.Geteuid()), uint32(os.Getegid()), 0o600, "state.json")
}

func validateOpenedProtectedFile(f *os.File, expectedUID, expectedGID uint32, expectedMode os.FileMode, label string) error {
	info, err := f.Stat()
	if err != nil {
		return fmt.Errorf("inspect opened %s: %w", label, err)
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok || !info.Mode().IsRegular() || st.Nlink != 1 ||
		validateOwnershipMode(st.Uid, st.Gid, expectedUID, expectedGID, info.Mode(), expectedMode) != nil {
		return fmt.Errorf("opened %s metadata does not match the protected-file policy", label)
	}
	return nil
}

func openProtectedFile(path string) (*os.File, error) {
	fd, err := syscall.Open(path, syscall.O_RDONLY|syscall.O_CLOEXEC|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), path)
	if f == nil {
		_ = syscall.Close(fd)
		return nil, errors.New("open protected file")
	}
	return f, nil
}

func ensurePrivateDirectory(path string) error {
	if err := os.MkdirAll(path, 0o700); err != nil {
		return err
	}
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.IsDir() || info.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("%s must be a non-symlink directory", path)
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok || st.Uid != uint32(os.Geteuid()) || st.Gid != uint32(os.Getegid()) {
		return fmt.Errorf("%s must be owned by the service account", path)
	}
	if err := os.Chmod(path, 0o700); err != nil {
		return err
	}
	return nil
}

func syncDirectory(path string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer f.Close()
	return f.Sync()
}

type processLock struct{ file *os.File }

func acquireProcessLock(path string) (*processLock, error) {
	if err := ensurePrivateDirectory(filepath.Dir(path)); err != nil {
		return nil, err
	}
	fd, err := syscall.Open(path, syscall.O_CREAT|syscall.O_RDWR|syscall.O_CLOEXEC|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), path)
	if f == nil {
		_ = syscall.Close(fd)
		return nil, errors.New("open process lock")
	}
	info, statErr := f.Stat()
	if statErr != nil {
		_ = f.Close()
		return nil, errors.New("inspect process lock")
	}
	st, statOK := info.Sys().(*syscall.Stat_t)
	if !statOK || !info.Mode().IsRegular() || st.Nlink != 1 ||
		validateOwnershipMode(st.Uid, st.Gid, uint32(os.Geteuid()), uint32(os.Getegid()), info.Mode(), 0o600) != nil {
		_ = f.Close()
		return nil, errors.New("process lock must be a single-link service-owned file with mode 0600")
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = f.Close()
		return nil, errors.New("another instance is already running")
	}
	if err := f.Truncate(0); err == nil {
		_, _ = fmt.Fprintf(f, "%d\n", os.Getpid())
		_ = f.Sync()
	}
	return &processLock{file: f}, nil
}

func (l *processLock) Close() error {
	if l == nil || l.file == nil {
		return nil
	}
	_ = syscall.Flock(int(l.file.Fd()), syscall.LOCK_UN)
	return l.file.Close()
}

func filesystemStats(path string) (total, free uint64, err error) {
	var st syscall.Statfs_t
	if err = syscall.Statfs(path, &st); err != nil {
		return 0, 0, err
	}
	if st.Bsize <= 0 {
		return 0, 0, errors.New("filesystem reported an invalid block size")
	}
	blockSize := uint64(st.Bsize)
	if uint64(st.Blocks) > ^uint64(0)/blockSize || uint64(st.Bavail) > ^uint64(0)/blockSize {
		return 0, 0, errors.New("filesystem size overflow")
	}
	return uint64(st.Blocks) * blockSize, uint64(st.Bavail) * blockSize, nil
}
