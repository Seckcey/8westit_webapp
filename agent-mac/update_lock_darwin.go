//go:build darwin

package main

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

type flockUpdateLock struct{ file *os.File }

func (l *flockUpdateLock) Close() error {
	_ = syscall.Flock(int(l.file.Fd()), syscall.LOCK_UN)
	return l.file.Close()
}

func acquireUpdateLock() (updateLock, error) {
	if err := os.MkdirAll(updateRoot, 0700); err != nil {
		return nil, err
	}
	path := filepath.Join(updateRoot, ".watchdog.lock")
	f, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = f.Close()
		return nil, fmt.Errorf("update transaction busy")
	}
	return &flockUpdateLock{file: f}, nil
}
