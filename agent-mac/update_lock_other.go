//go:build !darwin

package main

import "sync"

var testUpdateLock sync.Mutex

type mutexUpdateLock struct{}

func (*mutexUpdateLock) Close() error        { testUpdateLock.Unlock(); return nil }
func acquireUpdateLock() (updateLock, error) { testUpdateLock.Lock(); return &mutexUpdateLock{}, nil }
