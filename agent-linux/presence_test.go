package main

import (
	"net"
	"runtime"
	"sync/atomic"
	"testing"
	"time"
)

func waitForCondition(t *testing.T, description string, condition func() bool) {
	t.Helper()
	deadline := time.Now().Add(time.Second)
	for !condition() {
		if time.Now().After(deadline) {
			t.Fatalf("timed out waiting for %s", description)
		}
		runtime.Gosched()
	}
}

func TestLocalIPEnumerationCapsInterfacesAndAddressCandidates(t *testing.T) {
	interfaces := make([]net.Interface, maxInterfaces+8)
	for i := range interfaces {
		interfaces[i] = net.Interface{Index: i + 1, Name: "test", Flags: net.FlagUp}
	}
	var interfaceCalls atomic.Int32
	got := primaryLocalIPFrom(interfaces, func(iface net.Interface) ([]net.Addr, error) {
		interfaceCalls.Add(1)
		if iface.Index == maxInterfaces+1 {
			return []net.Addr{&net.IPNet{IP: net.ParseIP("192.0.2.55"), Mask: net.CIDRMask(24, 32)}}, nil
		}
		return nil, nil
	})
	if got != "" || interfaceCalls.Load() != maxInterfaces {
		t.Fatalf("interface enumeration exceeded its cap: ip=%q calls=%d", got, interfaceCalls.Load())
	}

	addresses := make([]net.Addr, maxNetworkAddressCandidates+1)
	for i := 0; i < maxNetworkAddressCandidates; i++ {
		addresses[i] = &net.IPNet{IP: net.ParseIP("2001:db8::1"), Mask: net.CIDRMask(64, 128)}
	}
	addresses[maxNetworkAddressCandidates] = &net.IPNet{IP: net.ParseIP("198.51.100.77"), Mask: net.CIDRMask(24, 32)}
	got = primaryLocalIPFrom([]net.Interface{{Index: 1, Flags: net.FlagUp}}, func(net.Interface) ([]net.Addr, error) {
		return addresses, nil
	})
	if got != "" {
		t.Fatalf("address enumeration inspected a candidate beyond its cap: %q", got)
	}
}

func TestLocalIPCacheIsNonblockingSingleFlightAndRetainsLastGoodValue(t *testing.T) {
	secondStarted := make(chan struct{}, 1)
	releaseSecond := make(chan struct{})
	thirdStarted := make(chan struct{}, 1)
	releaseThird := make(chan struct{})
	var calls atomic.Int32
	enumerate := func() string {
		switch calls.Add(1) {
		case 1:
			return "192.0.2.44"
		case 2:
			secondStarted <- struct{}{}
			<-releaseSecond
			return "not-an-ip"
		case 3:
			thirdStarted <- struct{}{}
			<-releaseThird
			return "198.51.100.99"
		default:
			return ""
		}
	}
	cache := newAsyncLocalIPCache(enumerate, time.Now, 0, 0)

	cache.RequestRefresh()
	waitForCondition(t, "initial local IP cache fill", func() bool { return cache.Current() == "192.0.2.44" })

	returned := make(chan struct{})
	go func() {
		cache.RequestRefresh()
		close(returned)
	}()
	select {
	case <-returned:
	case <-time.After(time.Second):
		t.Fatal("RequestRefresh blocked on network enumeration")
	}
	awaitSignal(t, secondStarted, "blocked local IP refresh")
	for i := 0; i < 20; i++ {
		cache.RequestRefresh()
	}
	if got := calls.Load(); got != 2 {
		t.Fatalf("blocked refresh was not single-flight: calls=%d", got)
	}
	if got := cache.Current(); got != "192.0.2.44" {
		t.Fatalf("blocked refresh erased last known-good address: %q", got)
	}
	close(releaseSecond)
	waitForCondition(t, "failed local IP refresh cleanup", func() bool {
		cache.mu.Lock()
		defer cache.mu.Unlock()
		return !cache.inFlight
	})
	if got := cache.Current(); got != "192.0.2.44" {
		t.Fatalf("failed refresh erased last known-good address: %q", got)
	}

	cache.RequestRefresh()
	awaitSignal(t, thirdStarted, "second blocked local IP refresh")
	if got := calls.Load(); got != 3 {
		t.Fatalf("local IP refresh count drifted before shutdown: calls=%d", got)
	}

	stopped := make(chan struct{})
	go func() {
		cache.Stop()
		close(stopped)
	}()
	select {
	case <-stopped:
	case <-time.After(time.Second):
		t.Fatal("local IP cache shutdown waited for blocked enumeration")
	}
	close(releaseThird)
	waitForCondition(t, "blocked local IP refresh cleanup", func() bool {
		cache.mu.Lock()
		defer cache.mu.Unlock()
		return !cache.inFlight
	})
	if got := cache.Current(); got != "192.0.2.44" {
		t.Fatalf("failed or stopped refresh erased last known-good address: %q", got)
	}
}

func TestPresenceIPv4ValidationIsClosed(t *testing.T) {
	for _, candidate := range []string{"192.0.2.10", "198.51.100.20", "203.0.113.30"} {
		if !validPresenceIPv4(candidate) {
			t.Errorf("valid global IPv4 refused: %q", candidate)
		}
	}
	for _, candidate := range []string{"", " 192.0.2.10", "127.0.0.1", "169.254.1.2", "::1", "2001:db8::1", "::ffff:192.0.2.10", "not-an-ip"} {
		if validPresenceIPv4(candidate) {
			t.Errorf("unsafe local IP candidate accepted: %q", candidate)
		}
	}
}
