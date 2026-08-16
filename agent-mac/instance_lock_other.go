//go:build !darwin

package main

import (
	"os"
	"sync"
)

var agentTestLocks sync.Map

func agentOpenLock(path string) (*os.File, error) {
	if info, err := os.Lstat(path); err == nil {
		if !info.Mode().IsRegular() || info.Mode()&os.ModeSymlink != 0 {
			return nil, errRDUnsafeFile
		}
	} else if !os.IsNotExist(err) {
		return nil, err
	}
	return os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0o600)
}

func agentHardenLockDir(path string) error    { return os.Chmod(path, 0o700) }
func agentHardenLockFile(file *os.File) error { return file.Chmod(0o600) }
func agentUnlock(file *os.File) error         { agentTestLocks.Delete(file.Name()); return nil }
func agentTryLock(file *os.File) error {
	if _, loaded := agentTestLocks.LoadOrStore(file.Name(), struct{}{}); loaded {
		return errAgentAlreadyRunning
	}
	return nil
}
