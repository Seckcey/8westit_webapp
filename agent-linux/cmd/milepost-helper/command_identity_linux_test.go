//go:build linux

package main

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

const (
	commandIdentityHelperEnv = "MILEPOST_COMMAND_IDENTITY_HELPER"
	capSetUID                = uintptr(7)
	prSetNoNewPrivs          = uintptr(38)
)

// TestHelperCommandIdentityDropsCapabilitiesAndSupplementaryGroups starts a fresh
// copy of the Go test binary with the same ambient capability needed by the
// systemd helper unit and a deliberately unsafe supplementary group. The
// subprocess then exercises run's real credential transition.
func TestHelperCommandIdentityDropsCapabilitiesAndSupplementaryGroups(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("requires root in an isolated Linux test environment")
	}
	command := exec.Command(os.Args[0], "-test.run=^TestHelperCommandIdentityHelperProcess$")
	command.Env = append(os.Environ(), commandIdentityHelperEnv+"=1")
	command.SysProcAttr = &syscall.SysProcAttr{
		Credential:  &syscall.Credential{Uid: 0, Gid: 0, Groups: []uint32{12345}},
		AmbientCaps: []uintptr{capSetUID},
	}
	if output, err := command.CombinedOutput(); err != nil {
		t.Fatalf("isolated identity subprocess failed: %v\n%s", err, output)
	}
}

func TestHelperCommandIdentityHelperProcess(t *testing.T) {
	if os.Getenv(commandIdentityHelperEnv) != "1" {
		return
	}
	if os.Geteuid() != 0 || os.Getegid() != 0 {
		t.Fatalf("helper fixture did not start as root: uid=%d gid=%d", os.Geteuid(), os.Getegid())
	}
	groups, err := os.Getgroups()
	if err != nil || !intPresent(groups, 12345) {
		t.Fatalf("supplementary-group fixture missing: groups=%v error=%v", groups, err)
	}
	status, err := os.ReadFile("/proc/self/status")
	if err != nil {
		t.Fatal(err)
	}
	match := regexp.MustCompile(`(?m)^CapAmb:\s+([0-9a-fA-F]+)$`).FindSubmatch(status)
	if len(match) != 2 {
		t.Fatalf("ambient capability fixture missing from status:\n%s", status)
	}
	ambient, err := strconv.ParseUint(string(match[1]), 16, 64)
	if err != nil || ambient&(uint64(1)<<capSetUID) == 0 {
		t.Fatalf("CAP_SETUID fixture missing: CapAmb=%q error=%v", match[1], err)
	}
	// no_new_privs is per-thread; keep the fork on the thread that sets it.
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	if _, _, errno := syscall.RawSyscall6(syscall.SYS_PRCTL, prSetNoNewPrivs, 1, 0, 0, 0, 0); errno != 0 {
		t.Fatalf("enable no_new_privs fixture: %v", errno)
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	script := `
printf 'uid='
/usr/bin/id -u
printf 'gid='
/usr/bin/id -g
while IFS= read -r line; do
  case "$line" in
		Groups:*|CapPrm:*|CapEff:*|CapAmb:*|NoNewPrivs:*) printf '%s\n' "$line" ;;
  esac
done < /proc/self/status
`
	result := run(ctx, "/bin/sh", []string{"-s"}, script,
		&identity{uid: 65534, gid: 65534}, "/", fixedEnv())
	if result.Status != "done" || result.ExitCode != 0 {
		t.Fatalf("isolated command failed: %+v", result)
	}
	for _, expected := range []string{"uid=65534", "gid=65534"} {
		if !linePresent(result.Output, expected) {
			t.Errorf("missing %q in command identity output:\n%s", expected, result.Output)
		}
	}
	if !regexp.MustCompile(`(?m)^Groups:\s*$`).MatchString(result.Output) {
		t.Errorf("supplementary groups survived credential drop:\n%s", result.Output)
	}
	for _, field := range []string{"CapPrm", "CapEff", "CapAmb"} {
		pattern := regexp.MustCompile(`(?m)^` + field + `:\s+0+$`)
		if !pattern.MatchString(result.Output) {
			t.Errorf("%s was not cleared by credential drop:\n%s", field, result.Output)
		}
	}
	if !regexp.MustCompile(`(?m)^NoNewPrivs:\s+1$`).MatchString(result.Output) {
		t.Errorf("no_new_privs was not inherited by isolated command:\n%s", result.Output)
	}
}

func TestHelperCommandStartupFailureReportsFixedExecutableError(t *testing.T) {
	executable := filepath.Join(t.TempDir(), "missing-interpreter")
	if err := os.WriteFile(executable, []byte("#!/milepost-test-interpreter-does-not-exist\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), time.Second)
	defer cancel()
	result := run(ctx, executable, nil, "", nil, "", fixedEnv())
	if result.Status != "error" || result.ExitCode != 126 {
		t.Fatalf("startup failure result = %+v", result)
	}
	const prefix = "fixed executable could not start or complete: "
	if !strings.HasPrefix(result.Output, prefix) || !strings.Contains(result.Output, "no such file or directory") {
		t.Fatalf("startup failure output = %q", result.Output)
	}
	if len(result.Output) > 512 {
		t.Fatalf("startup failure output exceeded its bound: %q", result.Output)
	}
}

func linePresent(output, expected string) bool {
	for _, line := range strings.Split(output, "\n") {
		if line == expected {
			return true
		}
	}
	return false
}

func intPresent(values []int, expected int) bool {
	for _, value := range values {
		if value == expected {
			return true
		}
	}
	return false
}
