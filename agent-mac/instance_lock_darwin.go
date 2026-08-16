//go:build darwin

package main

import (
	"errors"
	"os"
	"syscall"
)

func agentOpenLock(path string) (*os.File, error) {
	fd, err := syscall.Open(path, syscall.O_RDWR|syscall.O_CREAT|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0o600)
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), path), nil
}

func agentHardenLockDir(path string) error {
	if err := os.Chmod(path, 0o700); err != nil {
		return err
	}
	if os.Geteuid() == 0 {
		return os.Chown(path, 0, 0)
	}
	return nil
}

func agentHardenLockFile(file *os.File) error {
	if err := file.Chmod(0o600); err != nil {
		return err
	}
	if os.Geteuid() == 0 {
		return file.Chown(0, 0)
	}
	return nil
}

func agentTryLock(file *os.File) error {
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		if errors.Is(err, syscall.EWOULDBLOCK) || errors.Is(err, syscall.EAGAIN) {
			return errAgentAlreadyRunning
		}
		return err
	}
	return nil
}

func agentUnlock(file *os.File) error {
	return syscall.Flock(int(file.Fd()), syscall.LOCK_UN)
}
