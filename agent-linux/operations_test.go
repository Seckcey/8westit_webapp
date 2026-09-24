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
	if got := source.args[len(source.args)-1]; got != "upgrade" || source.args[0] != "-s" {
		t.Fatalf("software check must only simulate an upgrade: %#v", source.args)
	}
}

func TestAvailableUpdatesAreCandidatesNotInstalledInventory(t *testing.T) {
	rows, err := parseAvailableUpdates("Reading package lists...\nInst openssl [3.0.1] (3.0.2 Ubuntu:24.04/noble-updates [amd64])\nInst curl (8.5.0 Ubuntu:24.04/noble [amd64])\nConf openssl (3.0.2 Ubuntu [amd64])\n", nil)
	if err != nil || len(rows) != 2 || rows[0]["name"] != "curl" || rows[1]["installed"] != "3.0.1" || rows[1]["available"] != "3.0.2" {
		t.Fatalf("candidate interpretation failed: %#v %v", rows, err)
	}
	rows, err = parseAvailableUpdates("Inst openssl [3.0.1] (3.0.2 Ubuntu [amd64])\nInst curl [8.4] (8.5 Ubuntu [amd64])", []string{"openssl"})
	if err != nil || len(rows) != 1 || rows[0]["name"] != "openssl" {
		t.Fatalf("selection failed: %#v %v", rows, err)
	}
	if _, err = parseAvailableUpdates("Inst malformed", nil); err == nil {
		t.Fatal("malformed results must not become zero updates")
	}
	for _, command := range []commandResult{{Found: false}, {Found: true, ExitCode: 1}, {Found: true, Truncated: true}, {Found: true, Err: context.DeadlineExceeded}} {
		source := &operationSource{result: command}
		helper := &helperFake{}
		executor := &operationExecutor{source: source, helper: helper}
		result := executor.Execute(context.Background(), opPayload("package_scan", `{}`), "")
		if result.Status != "error" || helper.called {
			t.Fatalf("failed check claimed success or used helper: %+v", result)
		}
	}
}

func TestAvailableUpdatesAcceptAptDependencyAnnotations(t *testing.T) {
	output := "Inst console-setup-linux [1.226ubuntu1] (1.226ubuntu1.1 Ubuntu:24.04/noble-updates [all]) []\n" +
		"Inst libkrb5support0 [1.20.1-6ubuntu2.7] (1.20.1-6ubuntu2.10 Ubuntu:24.04/noble-updates [amd64]) [libk5crypto3:amd64 ]\n"
	rows, err := parseAvailableUpdates(output, nil)
	if err != nil || len(rows) != 2 || rows[0]["name"] != "console-setup-linux" || rows[1]["available"] != "1.20.1-6ubuntu2.10" {
		t.Fatalf("apt dependency annotations rejected valid candidates: %#v %v", rows, err)
	}
	for _, suffix := range []string{" [unterminated", " [] unexpected", " [bad;annotation]"} {
		if _, err := parseAvailableUpdates("Inst curl [8.4] (8.5 Ubuntu [amd64])"+suffix, nil); err == nil {
			t.Fatalf("unsupported annotation accepted: %q", suffix)
		}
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
