//go:build !darwin

package main

import (
	"context"
	"fmt"
	"os"
)

type platformOperationExecutor struct{}

func platformNativeCapabilities() []string                      { return nil }
func platformValidateUpdateKey(string) error                    { return nil }
func platformValidateRootManagedFile(string, os.FileMode) error { return nil }
func platformWatchdogLoaded() bool                              { return false }

func (platformOperationExecutor) Execute(context.Context, int64, nativeJobPayload) (int, string, error) {
	return 69, "Native macOS operations are unavailable on this platform.", fmt.Errorf("unsupported platform")
}
