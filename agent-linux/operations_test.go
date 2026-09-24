package main

import (
	"context"
	"encoding/json"
	"errors"
	"testing"
	"time"
)

type operationSource struct {
	args   []string
	result commandResult
}

func (s *operationSource) ReadFile(string, int64) ([]byte, error) { return nil, errors.New("missing") }
func (s *operationSource) Run(_ context.Context, _ []string, args []string, _ time.Duration, _ int) commandResult {
	s.args = append([]string(nil), args...)
	return s.result
}
func (*operationSource) NetworkInterfaces() ([]networkFact, bool, error) { return nil, false, nil }
func (*operationSource) FilesystemStats(string) (uint64, uint64, error)  { return 0, 0, nil }
func (*operationSource) Architecture() string                            { return "amd64" }
func (*operationSource) CPUCount() int                                   { return 2 }

type helperFake struct {
	called       bool
	confirmCalls int
	result       operationResult
	status       helperStatus
}

func (h *helperFake) Execute(context.Context, nativeJobPayload) operationResult {
	h.called = true
	return h.result
}
func (h *helperFake) Status(context.Context) helperStatus { return h.status }
func (h *helperFake) ConfirmUpdate(context.Context) error { h.confirmCalls++; return nil }
func (h *helperFake) UpdateResult(context.Context, string) updateResolution {
	return updateResolution{Err: errors.New("unavailable")}
}

func opPayload(operation, args string) nativeJobPayload {
	return nativeJobPayload{Schema: "milepost.native_job.v1", Operation: operation, Args: json.RawMessage(args), TimeoutSeconds: 30}
}

func TestReadOperationsUseFixedExecutablesAndRejectInjectedNames(t *testing.T) {
	source := &operationSource{result: commandResult{Found: true, Output: "ok"}}
	executor := &operationExecutor{source: source, helper: &helperFake{}}
	result := executor.Execute(context.Background(), opPayload("services", `{"names":["ssh.service;reboot"]}`), "")
	if result.Status != "error" || len(source.args) != 0 {
		t.Fatalf("injected service reached command: %+v %#v", result, source.args)
	}
	result = executor.Execute(context.Background(), opPayload("package_scan", `{"names":["openssl"]}`), "")
	if result.Status != "done" {
		t.Fatalf("package scan=%+v", result)
	}
	if got := source.args[len(source.args)-1]; got != "openssl" {
		t.Fatalf("package argument=%q", got)
	}
}

func TestPrivilegedOperationsOnlyReachHelper(t *testing.T) {
	helper := &helperFake{result: operationResult{Status: "error", ExitCode: 77, Output: "denied"}}
	executor := &operationExecutor{source: &operationSource{}, helper: helper}
	result := executor.Execute(context.Background(), opPayload("reboot", `{}`), "")
	if !helper.called || result.ExitCode != 77 {
		t.Fatalf("helper boundary not used: %+v", result)
	}
}
