//go:build !linux

package main

import (
	"context"
)

const defaultHelperSocket = ""

type unavailableHelper struct{}

func newHelperClient(_ string) privilegedHelper               { return unavailableHelper{} }
func (unavailableHelper) Status(context.Context) helperStatus { return helperStatus{} }
func (unavailableHelper) ConfirmUpdate(context.Context) error { return nil }
func (unavailableHelper) UpdateResult(context.Context, string) updateResolution {
	return updateResolution{Err: context.Canceled}
}
func (unavailableHelper) Execute(context.Context, nativeJobPayload) operationResult {
	return operationResult{Status: "error", ExitCode: 69, Output: "privileged helper is unavailable on this platform"}
}
