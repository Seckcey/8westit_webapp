package main

import (
	"context"
	"errors"
	"fmt"
	"net"
	"os"
	"os/exec"
	"runtime"
	"testing"
	"time"
)

const pipeHolderTestName = "TestRealHostSourceBoundsInheritedHelperPipe"

type fixtureAddress string

func (fixtureAddress) Network() string  { return "ip" }
func (a fixtureAddress) String() string { return string(a) }

func hasHelperArgument(want string) bool {
	for _, arg := range os.Args {
		if arg == want {
			return true
		}
	}
	return false
}

func TestRealHostSourceBoundsInheritedHelperPipe(t *testing.T) {
	if hasHelperArgument("milepost-pipe-child") {
		time.Sleep(2 * time.Second)
		return
	}
	if hasHelperArgument("milepost-pipe-parent") {
		executable, err := os.Executable()
		if err != nil {
			os.Exit(2)
		}
		child := exec.Command(executable, "-test.run=^"+pipeHolderTestName+"$", "--", "milepost-pipe-child")
		child.Stdout = os.Stdout
		child.Stderr = os.Stderr
		if err := child.Start(); err != nil {
			os.Exit(3)
		}
		return
	}
	if commandWaitDelay <= 0 || commandWaitDelay > 500*time.Millisecond {
		t.Fatalf("command pipe wait is not tightly bounded: %s", commandWaitDelay)
	}
	if runtime.GOOS != "linux" {
		t.Skip("Linux executable-mode and inherited-pipe behavior is validated on native Linux CI")
	}

	executable, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	started := time.Now()
	result := (realHostSource{}).Run(
		context.Background(),
		[]string{executable},
		[]string{"-test.run=^" + pipeHolderTestName + "$", "--", "milepost-pipe-parent"},
		5*time.Second,
		4096,
	)
	elapsed := time.Since(started)
	if !result.Found {
		t.Fatal("native helper executable was not found")
	}
	if result.Err == nil {
		t.Fatal("inherited helper pipe unexpectedly completed without a bounded wait error")
	}
	if elapsed >= 1500*time.Millisecond {
		t.Fatalf("descendant-held helper pipe exceeded the wait bound: %s", elapsed)
	}
}

func TestCollectNetworkInterfacesBoundsRowsAndAddresses(t *testing.T) {
	interfaces := make([]net.Interface, 0, maxInterfaces+2)
	for i := 0; i < maxInterfaces+2; i++ {
		interfaces = append(interfaces, net.Interface{Index: i + 1, Name: fmt.Sprintf("eth%03d", i), Flags: net.FlagUp, MTU: 1500})
	}
	addressReader := func(net.Interface) ([]net.Addr, error) {
		addresses := make([]net.Addr, 0, 2*(maxNetworkAddresses+1))
		for i := 0; i < maxNetworkAddresses+1; i++ {
			addresses = append(addresses, fixtureAddress(fmt.Sprintf("192.0.2.%d/32", i+1)))
			addresses = append(addresses, fixtureAddress(fmt.Sprintf("2001:db8::%x/128", i+1)))
		}
		return addresses, nil
	}

	facts, partial, err := collectNetworkInterfaces(interfaces, addressReader)
	if err != nil {
		t.Fatal(err)
	}
	if !partial || len(facts) != maxInterfaces {
		t.Fatalf("interface cap not surfaced honestly: partial=%v rows=%d", partial, len(facts))
	}
	for _, fact := range facts {
		if len(fact.IPv4) != maxNetworkAddresses || len(fact.IPv6) != maxNetworkAddresses {
			t.Fatalf("address cap mismatch for %s: ipv4=%d ipv6=%d", fact.Name, len(fact.IPv4), len(fact.IPv6))
		}
	}
}

func TestCollectNetworkInterfacesPreservesPartialInterfaceRow(t *testing.T) {
	interfaces := []net.Interface{
		{Index: 1, Name: "eth0", Flags: net.FlagUp, MTU: 1500},
		{Index: 2, Name: "eth1", Flags: net.FlagUp, MTU: 1500},
	}
	facts, partial, err := collectNetworkInterfaces(interfaces, func(iface net.Interface) ([]net.Addr, error) {
		if iface.Name == "eth1" {
			return nil, errors.New("address enumeration failed")
		}
		return []net.Addr{fixtureAddress("192.0.2.10/32")}, nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if !partial || len(facts) != 2 || facts[1].Name != "eth1" || len(facts[1].IPv4) != 0 || len(facts[1].IPv6) != 0 {
		t.Fatalf("partial address enumeration was silently omitted: partial=%v facts=%#v", partial, facts)
	}
}
