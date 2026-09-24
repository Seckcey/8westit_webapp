//go:build darwin

package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

const nativeJobUser = "_milepostjobs"

type platformOperationExecutor struct{}

func platformNativeCapabilities() []string {
	caps := []string{}
	if os.Geteuid() == 0 {
		if _, err := user.Lookup(nativeJobUser); err == nil {
			caps = append(caps, "native_command_macos")
		}
	}
	if os.Geteuid() == 0 && trustedOperationsPolicyPresent() {
		caps = append(caps, "native_privileged_macos")
	}
	if updateWatchdogReady() {
		caps = append(caps, "native_update_macos")
	}
	return caps
}

func platformValidateRootManagedFile(path string, expected os.FileMode) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm() != expected {
		return fmt.Errorf("root-managed file mode invalid")
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok || st.Uid != 0 || st.Nlink != 1 {
		return fmt.Errorf("root-managed file owner invalid")
	}
	return nil
}

func platformWatchdogLoaded() bool {
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	return exec.CommandContext(ctx, "/bin/launchctl", "print", "system/com.8westit.agent-update-watchdog").Run() == nil
}

func platformValidateUpdateKey(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode()&0077 != 0 {
		return fmt.Errorf("update key permissions invalid")
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok || st.Uid != 0 || st.Nlink != 1 {
		return fmt.Errorf("update key owner invalid")
	}
	return nil
}

type cappedBuffer struct {
	bytes.Buffer
	limit     int
	truncated bool
	mu        sync.Mutex
}

func (b *cappedBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	n := len(p)
	remaining := b.limit - b.Len()
	if remaining > 0 {
		if len(p) > remaining {
			_, _ = b.Buffer.Write(p[:remaining])
			b.truncated = true
		} else {
			_, _ = b.Buffer.Write(p)
		}
	} else if len(p) > 0 {
		b.truncated = true
	}
	return n, nil
}

func runNative(ctx context.Context, name string, args []string, stdin string, cred *syscall.Credential, dir string) (int, string, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Env = []string{"PATH=/usr/bin:/bin:/usr/sbin:/sbin", "HOME=/var/empty", "TMPDIR=/var/tmp", "LANG=C", "LC_ALL=C"}
	cmd.Dir = dir
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true, Credential: cred}
	cmd.Cancel = func() error {
		if cmd.Process == nil {
			return nil
		}
		return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
	cmd.WaitDelay = 2 * time.Second
	if stdin != "" {
		cmd.Stdin = strings.NewReader(stdin)
	}
	const marker = "\n...[truncated]"
	out := &cappedBuffer{limit: maxJobOutputBytes - len(marker)}
	cmd.Stdout = out
	cmd.Stderr = out
	err := cmd.Run()
	exit := 0
	if err != nil {
		exit = 1
		var ee *exec.ExitError
		if errors.As(err, &ee) {
			exit = ee.ExitCode()
		}
	}
	text := out.String()
	if out.truncated {
		text += marker
	}
	return exit, text, err
}

func (platformOperationExecutor) Execute(ctx context.Context, jobID int64, p nativeJobPayload) (int, string, error) {
	switch p.Operation {
	case "command":
		return executeIsolatedCommand(ctx, jobID, p.Args)
	case "diagnostics":
		return executeDiagnostics(ctx, p.Args)
	case "services":
		return executeServices(ctx, p.Args)
	case "service_control":
		return executeServiceControl(ctx, p.Args)
	case "logs":
		return executeLogs(ctx, p.Args)
	case "processes":
		return executeProcesses(ctx, p.Args)
	case "package_scan":
		var a struct{}
		if err := decodeArgs(p.Args, &a); err != nil {
			return 64, "", err
		}
		return runNative(ctx, "/usr/sbin/softwareupdate", []string{"--list"}, "", nil, "/")
	case "package_install":
		return executePackageInstall(ctx, p.Args)
	case "reboot":
		return executeReboot(ctx, p.Args)
	case "agent_update":
		var a struct{}
		if err := decodeArgs(p.Args, &a); err != nil {
			return 64, "", err
		}
		return 69, "Secure update is unavailable until restart rollback readiness is installed.", fmt.Errorf("update unavailable")
	default:
		return 64, "", fmt.Errorf("unsupported operation")
	}
}

func executeIsolatedCommand(ctx context.Context, jobID int64, raw json.RawMessage) (int, string, error) {
	var a struct {
		Script string `json:"script"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if a.Script == "" || len(a.Script) > 32768 {
		return 64, "", fmt.Errorf("script must be 1..32768 bytes")
	}
	u, err := user.Lookup(nativeJobUser)
	if err != nil {
		return 69, "Isolated command account is unavailable.", err
	}
	uid, _ := strconv.ParseUint(u.Uid, 10, 32)
	gid, _ := strconv.ParseUint(u.Gid, 10, 32)
	if uid == 0 || gid == 0 {
		return 69, "Isolated command account is invalid.", fmt.Errorf("invalid job identity")
	}
	dir := filepath.Join("/var/tmp/milepost-jobs", strconv.FormatInt(jobID, 10))
	parentInfo, err := os.Lstat(filepath.Dir(dir))
	if err != nil || !parentInfo.IsDir() || parentInfo.Mode()&0022 != 0 {
		return 73, "", fmt.Errorf("job workspace parent is unsafe")
	}
	parentStat, ok := parentInfo.Sys().(*syscall.Stat_t)
	if !ok || parentStat.Uid != 0 {
		return 73, "", fmt.Errorf("job workspace parent owner is unsafe")
	}
	if err := os.Mkdir(dir, 0700); err != nil {
		return 73, "", err
	}
	defer os.RemoveAll(dir)
	if err := os.Chown(dir, int(uid), int(gid)); err != nil {
		return 73, "", err
	}
	cred := &syscall.Credential{Uid: uint32(uid), Gid: uint32(gid), Groups: []uint32{}}
	return runNative(ctx, "/bin/sh", []string{"-s"}, a.Script, cred, dir)
}

func executeDiagnostics(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Sections []string `json:"sections,omitempty"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	allowed := map[string]bool{"system": true, "network": true, "storage": true, "security": true}
	if len(a.Sections) == 0 {
		a.Sections = []string{"system", "network", "storage", "security"}
	}
	for _, s := range a.Sections {
		if !allowed[s] {
			return 64, "", fmt.Errorf("unsupported diagnostics section")
		}
	}
	var out strings.Builder
	commands := map[string]struct {
		name string
		args []string
	}{
		"system":  {"/usr/sbin/system_profiler", []string{"SPSoftwareDataType", "SPHardwareDataType", "-detailLevel", "mini"}},
		"network": {"/usr/sbin/scutil", []string{"--nwi"}}, "storage": {"/bin/df", []string{"-h", "/"}},
		"security": {"/usr/bin/fdesetup", []string{"status"}}}
	for _, s := range a.Sections {
		c := commands[s]
		exit, text, err := runNative(ctx, c.name, c.args, "", nil, "/")
		fmt.Fprintf(&out, "[%s]\n%s\n", s, text)
		if err != nil {
			return exit, boundedOutput(out.String()), err
		}
	}
	return 0, boundedOutput(out.String()), nil
}

func executeServices(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Names []string `json:"names,omitempty"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if len(a.Names) > 64 {
		return 64, "", fmt.Errorf("too many service names")
	}
	for _, n := range a.Names {
		if !validServiceLabel(n) {
			return 64, "", fmt.Errorf("invalid service name")
		}
	}
	exit, out, err := runNative(ctx, "/bin/launchctl", []string{"list"}, "", nil, "/")
	if len(a.Names) == 0 || err != nil {
		return exit, out, err
	}
	wanted := map[string]bool{}
	for _, n := range a.Names {
		wanted[n] = true
	}
	var filtered strings.Builder
	for _, line := range strings.Split(out, "\n") {
		fields := strings.Fields(line)
		if len(fields) >= 3 && wanted[fields[len(fields)-1]] {
			filtered.WriteString(line + "\n")
		}
	}
	return 0, filtered.String(), nil
}

func executeServiceControl(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Name   string `json:"name"`
		Action string `json:"action"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if !validServiceLabel(a.Name) || !map[string]bool{"start": true, "stop": true, "restart": true}[a.Action] {
		return 64, "", fmt.Errorf("invalid service control")
	}
	policy, err := loadOperationsPolicy()
	if err != nil || !policyAllowsService(policy, a.Name) {
		return 77, "Service is not allowed by local policy.", fmt.Errorf("service policy refusal")
	}
	target := "system/" + a.Name
	args := []string{}
	switch a.Action {
	case "start":
		args = []string{"kickstart", target}
	case "restart":
		args = []string{"kickstart", "-k", target}
	case "stop":
		args = []string{"kill", "SIGTERM", target}
	}
	return runNative(ctx, "/bin/launchctl", args, "", nil, "/")
}

func executeLogs(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Source          string `json:"source"`
		LookbackMinutes int    `json:"lookback_minutes"`
		Lines           int    `json:"lines"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if a.LookbackMinutes < 1 || a.LookbackMinutes > 1440 || a.Lines < 1 || a.Lines > 500 {
		return 64, "", fmt.Errorf("log bounds invalid")
	}
	if a.Source == "application" {
		return runNative(ctx, "/usr/bin/tail", []string{"-n", strconv.Itoa(a.Lines), "/Library/Logs/8WestIT/agent.log"}, "", nil, "/")
	}
	predicate := "messageType == error OR messageType == fault"
	if a.Source == "install" {
		predicate = `process == "softwareupdated" OR process == "installer"`
	} else if a.Source != "system" {
		return 64, "", fmt.Errorf("invalid log source")
	}
	return runNative(ctx, "/usr/bin/log", []string{"show", "--last", strconv.Itoa(a.LookbackMinutes) + "m", "--style", "compact", "--predicate", predicate}, "", nil, "/")
}

func executeProcesses(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Limit int    `json:"limit"`
		Sort  string `json:"sort"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if a.Sort == "" {
		a.Sort = "cpu"
	}
	if a.Limit < 1 || a.Limit > 200 || (a.Sort != "cpu" && a.Sort != "memory") {
		return 64, "", fmt.Errorf("process bounds invalid")
	}
	exit, out, err := runNative(ctx, "/bin/ps", []string{"-A", "-c", "-o", "pid=,user=,%cpu=,%mem=,etime=,comm="}, "", nil, "/")
	if err != nil {
		return exit, out, err
	}
	lines := strings.Split(strings.TrimSpace(out), "\n")
	sort.SliceStable(lines, func(i, j int) bool {
		fi := strings.Fields(lines[i])
		fj := strings.Fields(lines[j])
		idx := 2
		if a.Sort == "memory" {
			idx = 3
		}
		if len(fi) <= idx || len(fj) <= idx {
			return false
		}
		x, _ := strconv.ParseFloat(fi[idx], 64)
		y, _ := strconv.ParseFloat(fj[idx], 64)
		return x > y
	})
	if len(lines) > a.Limit {
		lines = lines[:a.Limit]
	}
	return 0, strings.Join(lines, "\n") + "\n", nil
}

func executePackageInstall(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		Kind    string `json:"kind"`
		Label   string `json:"label"`
		Restart string `json:"restart"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if a.Kind != "softwareupdate" || a.Restart != "never" || a.Label == "" || len(a.Label) > 256 || strings.ContainsAny(a.Label, "\r\n\x00") {
		return 64, "", fmt.Errorf("invalid package install")
	}
	// softwareupdate does not restart unless --restart is supplied. Apple-silicon ownership/password
	// requirements are returned honestly by the native tool; this agent never supplies a password.
	return runNative(ctx, "/usr/sbin/softwareupdate", []string{"--install", a.Label}, "", nil, "/")
}

func executeReboot(ctx context.Context, raw json.RawMessage) (int, string, error) {
	var a struct {
		DelaySeconds int `json:"delay_seconds"`
	}
	if err := decodeArgs(raw, &a); err != nil {
		return 64, "", err
	}
	if a.DelaySeconds < 60 || a.DelaySeconds > 300 {
		return 64, "", fmt.Errorf("reboot delay invalid")
	}
	p, err := loadOperationsPolicy()
	if err != nil || !p.AllowReboot {
		return 77, "Reboot is disabled by local policy.", fmt.Errorf("reboot policy refusal")
	}
	minutes := (a.DelaySeconds + 59) / 60
	return runNative(ctx, "/sbin/shutdown", []string{"-r", "+" + strconv.Itoa(minutes)}, "", nil, "/")
}

type operationsPolicy struct {
	Schema        string   `json:"schema"`
	ServiceLabels []string `json:"service_labels"`
	AllowReboot   bool     `json:"allow_reboot"`
}

func operationsPolicyPath() string { return filepath.Join(baseDir(), "operations-policy.json") }
func trustedOperationsPolicyPresent() bool {
	p, e := loadOperationsPolicy()
	return e == nil && p.Schema == "milepost.macos_operations_policy.v1"
}
func loadOperationsPolicy() (operationsPolicy, error) {
	var p operationsPolicy
	path := operationsPolicyPath()
	info, e := os.Lstat(path)
	if e != nil {
		return p, e
	}
	st, ok := info.Sys().(*syscall.Stat_t)
	if !info.Mode().IsRegular() || info.Mode()&0077 != 0 || !ok || st.Uid != 0 {
		return p, fmt.Errorf("unsafe operations policy")
	}
	b, e := os.ReadFile(path)
	if e != nil {
		return p, e
	}
	d := json.NewDecoder(bytes.NewReader(b))
	d.DisallowUnknownFields()
	if e = d.Decode(&p); e != nil || p.Schema != "milepost.macos_operations_policy.v1" {
		return p, fmt.Errorf("invalid operations policy")
	}
	return p, nil
}
func policyAllowsService(p operationsPolicy, n string) bool {
	if n == "com.8westit.agent" {
		return false
	}
	for _, v := range p.ServiceLabels {
		if v == n {
			return true
		}
	}
	return false
}
