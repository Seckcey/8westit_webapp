package main

import (
	"bytes"
	"context"
	"errors"
	"io"
	"net"
	"os"
	"os/exec"
	"runtime"
	"sort"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

var errFactTruncated = errors.New("fact exceeded bounded read limit")

const commandWaitDelay = 250 * time.Millisecond

type commandResult struct {
	Output    string
	ExitCode  int
	Found     bool
	Truncated bool
	Err       error
}

type networkFact struct {
	Name string
	MAC  string
	MTU  int
	IPv4 []string
	IPv6 []string
}

type hostSource interface {
	ReadFile(string, int64) ([]byte, error)
	Run(context.Context, []string, []string, time.Duration, int) commandResult
	NetworkInterfaces() ([]networkFact, bool, error)
	FilesystemStats(string) (uint64, uint64, error)
	Architecture() string
	CPUCount() int
}

type realHostSource struct{}

func (realHostSource) ReadFile(path string, maximum int64) ([]byte, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	b, err := io.ReadAll(io.LimitReader(f, maximum+1))
	if err != nil {
		return nil, err
	}
	if int64(len(b)) > maximum {
		return b[:maximum], errFactTruncated
	}
	return b, nil
}

func (realHostSource) Run(ctx context.Context, candidates, args []string, timeout time.Duration, maximum int) commandResult {
	path := ""
	for _, candidate := range candidates {
		info, err := os.Stat(candidate)
		if err == nil && info.Mode().IsRegular() && info.Mode().Perm()&0o111 != 0 {
			path = candidate
			break
		}
	}
	if path == "" {
		return commandResult{ExitCode: -1}
	}
	commandCtx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	cmd := exec.CommandContext(commandCtx, path, args...)
	configureProcessGroup(cmd)
	cmd.Cancel = func() error { return killProcessGroup(cmd.Process) }
	// Some helpers may spawn a descendant that retains stdout/stderr after the direct process
	// exits. Bound os/exec's pipe-copy wait so such a descendant cannot hold an inventory pass
	// (and therefore the presence loop) indefinitely.
	cmd.WaitDelay = commandWaitDelay
	cmd.Env = []string{
		"PATH=/usr/sbin:/usr/bin:/sbin:/bin",
		"LANG=C",
		"LC_ALL=C",
		"SYSTEMD_COLORS=0",
		"SYSTEMD_PAGER=cat",
	}
	stdout := &boundedBuffer{maximum: maximum}
	stderr := &boundedBuffer{maximum: 16 * 1024}
	cmd.Stdout = stdout
	cmd.Stderr = stderr
	err := cmd.Run()
	result := commandResult{Output: stdout.String(), ExitCode: 0, Found: true, Truncated: stdout.truncated}
	if err == nil {
		return result
	}
	result.Err = err
	result.ExitCode = -1
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) {
		result.ExitCode = exitErr.ExitCode()
	}
	if commandCtx.Err() != nil {
		result.Err = commandCtx.Err()
	}
	return result
}

func (realHostSource) NetworkInterfaces() ([]networkFact, bool, error) {
	interfaces, err := net.Interfaces()
	if err != nil {
		return nil, false, err
	}
	return collectNetworkInterfaces(interfaces, func(iface net.Interface) ([]net.Addr, error) {
		return iface.Addrs()
	})
}

func collectNetworkInterfaces(interfaces []net.Interface, addressesFor func(net.Interface) ([]net.Addr, error)) ([]networkFact, bool, error) {
	sort.Slice(interfaces, func(i, j int) bool {
		if interfaces[i].Name == interfaces[j].Name {
			return interfaces[i].Index < interfaces[j].Index
		}
		return interfaces[i].Name < interfaces[j].Name
	})
	var out []networkFact
	partial := false
	for _, iface := range interfaces {
		if iface.Flags&net.FlagLoopback != 0 || iface.Flags&net.FlagUp == 0 {
			continue
		}
		if len(out) >= maxInterfaces {
			partial = true
			break
		}
		fact := networkFact{Name: iface.Name, MAC: iface.HardwareAddr.String(), MTU: iface.MTU}
		addresses, err := addressesFor(iface)
		if err != nil {
			partial = true
			out = append(out, fact)
			continue
		}
		if len(addresses) > maxNetworkAddressCandidates {
			partial = true
			addresses = addresses[:maxNetworkAddressCandidates]
		}
		for _, address := range addresses {
			ip, _, err := net.ParseCIDR(address.String())
			if err != nil {
				partial = true
				continue
			}
			if !ip.IsGlobalUnicast() {
				continue
			}
			if ip.To4() != nil {
				if len(fact.IPv4) < maxNetworkAddresses {
					fact.IPv4 = append(fact.IPv4, ip.String())
				} else {
					partial = true
				}
			} else {
				if len(fact.IPv6) < maxNetworkAddresses {
					fact.IPv6 = append(fact.IPv6, ip.String())
				} else {
					partial = true
				}
			}
		}
		sort.Strings(fact.IPv4)
		sort.Strings(fact.IPv6)
		out = append(out, fact)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, partial, nil
}

func (realHostSource) FilesystemStats(path string) (uint64, uint64, error) {
	return filesystemStats(path)
}

func (realHostSource) Architecture() string { return runtime.GOARCH }
func (realHostSource) CPUCount() int        { return runtime.NumCPU() }

type boundedBuffer struct {
	buf       bytes.Buffer
	maximum   int
	truncated bool
}

func (b *boundedBuffer) Write(p []byte) (int, error) {
	original := len(p)
	remaining := b.maximum - b.buf.Len()
	if remaining <= 0 {
		b.truncated = true
		return original, nil
	}
	if len(p) > remaining {
		_, _ = b.buf.Write(p[:remaining])
		b.truncated = true
		return original, nil
	}
	_, _ = b.buf.Write(p)
	return original, nil
}

func (b *boundedBuffer) String() string { return b.buf.String() }

func sanitizeString(value string, maximum int) string {
	value = strings.TrimSpace(value)
	var out strings.Builder
	for _, r := range value {
		if unicode.IsControl(r) || unicode.In(r, unicode.Cf) {
			continue
		}
		out.WriteRune(r)
		if out.Len() >= maximum {
			break
		}
	}
	value = out.String()
	if len(value) > maximum {
		value = value[:maximum]
		for !utf8.ValidString(value) {
			value = value[:len(value)-1]
		}
	}
	return strings.TrimSpace(value)
}
