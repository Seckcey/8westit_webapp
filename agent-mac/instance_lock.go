package main

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
)

var errAgentAlreadyRunning = errors.New("another Milepost agent instance is already running")

type agentInstanceLock struct {
	file *os.File
}

func acquireAgentInstanceLock() (*agentInstanceLock, error) {
	return acquireAgentInstanceLockAt(filepath.Join(baseDir(), "agent.lock"))
}

func acquireAgentInstanceLockAt(lockPath string) (*agentInstanceLock, error) {
	dir := filepath.Dir(lockPath)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	info, err := os.Lstat(dir)
	if err != nil || !info.IsDir() || info.Mode()&os.ModeSymlink != 0 {
		return nil, errRDUnsafeFile
	}
	if err := agentHardenLockDir(dir); err != nil {
		return nil, err
	}
	file, err := agentOpenLock(lockPath)
	if err != nil {
		return nil, err
	}
	closeOnError := true
	defer func() {
		if closeOnError {
			_ = file.Close()
		}
	}()
	fileInfo, err := file.Stat()
	if err != nil || !fileInfo.Mode().IsRegular() {
		return nil, errRDUnsafeFile
	}
	if err := agentHardenLockFile(file); err != nil {
		return nil, err
	}
	if err := agentTryLock(file); err != nil {
		if errors.Is(err, errAgentAlreadyRunning) {
			return nil, err
		}
		return nil, fmt.Errorf("locking agent state: %w", err)
	}
	closeOnError = false
	return &agentInstanceLock{file: file}, nil
}

func (l *agentInstanceLock) Close() error {
	if l == nil || l.file == nil {
		return nil
	}
	unlockErr := agentUnlock(l.file)
	closeErr := l.file.Close()
	l.file = nil
	if unlockErr != nil {
		return unlockErr
	}
	return closeErr
}
