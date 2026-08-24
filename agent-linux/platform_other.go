//go:build !linux

package main

import (
	"errors"
	"os"
	"path/filepath"
)

// Non-Linux implementations exist only so the pure test suite can run on developer workstations.
func requireUnprivilegedRuntime() error { return nil }

func validateProtectedConfig(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode()&os.ModeSymlink != 0 {
		return errors.New("protected path must be a regular non-symlink file")
	}
	return nil
}

func validateProtectedState(path string) error        { return validateProtectedConfig(path) }
func openProtectedFile(path string) (*os.File, error) { return os.Open(path) }

func validateOpenedProtectedConfig(f *os.File) error { return validateOpenedRegularFile(f) }
func validateOpenedProtectedState(f *os.File) error  { return validateOpenedRegularFile(f) }

func validateOpenedRegularFile(f *os.File) error {
	info, err := f.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return errors.New("opened protected path must be a regular file")
	}
	return nil
}

func ensurePrivateDirectory(path string) error { return os.MkdirAll(path, 0o700) }
func syncDirectory(string) error               { return nil }

type processLock struct {
	file *os.File
	path string
}

func acquireProcessLock(path string) (*processLock, error) {
	if err := ensurePrivateDirectory(filepath.Dir(path)); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_RDWR, 0o600)
	if err != nil {
		return nil, errors.New("another instance is already running")
	}
	return &processLock{file: f, path: path}, nil
}

func (l *processLock) Close() error {
	if l == nil {
		return nil
	}
	if l.file != nil {
		_ = l.file.Close()
	}
	return os.Remove(l.path)
}

func filesystemStats(string) (uint64, uint64, error) {
	return 0, 0, errors.New("filesystem stats are supported only on Linux")
}
