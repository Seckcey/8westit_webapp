//go:build !linux

package main

import "context"

type updatePortal interface{}

func prepareLinuxUpdate(context.Context, updatePortal, privilegedHelper, string, nativeJobPayload) operationResult {
	return operationResult{Status: "error", ExitCode: 69, Output: "Linux update is unavailable on this platform"}
}
