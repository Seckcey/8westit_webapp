package main

import (
	"net"
	"strings"
	"sync"
	"time"
)

const (
	localIPCacheTTL      = 5 * time.Minute
	localIPRetryInterval = time.Minute
)

// localIPProvider keeps network enumeration outside the heartbeat path. Current is always a
// bounded in-memory read; RequestRefresh coalesces concurrent refreshes and never waits for the
// operating system. Stop deliberately does not join a possibly wedged kernel enumeration.
type localIPProvider interface {
	Current() string
	RequestRefresh()
	Stop()
}

type asyncLocalIPCache struct {
	mu           sync.Mutex
	value        string
	refreshAfter time.Time
	inFlight     bool
	stopped      bool
	enumerate    func() string
	now          func() time.Time
	ttl          time.Duration
	retry        time.Duration
}

func newLocalIPCache() *asyncLocalIPCache {
	return newAsyncLocalIPCache(enumeratePrimaryLocalIP, time.Now, localIPCacheTTL, localIPRetryInterval)
}

func newAsyncLocalIPCache(enumerate func() string, now func() time.Time, ttl, retry time.Duration) *asyncLocalIPCache {
	return &asyncLocalIPCache{enumerate: enumerate, now: now, ttl: ttl, retry: retry}
}

func (c *asyncLocalIPCache) Current() string {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.value
}

func (c *asyncLocalIPCache) RequestRefresh() {
	c.mu.Lock()
	now := c.now()
	if c.stopped || c.inFlight || (!c.refreshAfter.IsZero() && now.Before(c.refreshAfter)) {
		c.mu.Unlock()
		return
	}
	c.inFlight = true
	c.mu.Unlock()

	go func() {
		candidate := ""
		func() {
			// A platform fact source should not panic, but a recovered panic must still release the
			// single-flight guard and leave the last known-good address intact.
			defer func() { _ = recover() }()
			candidate = strings.TrimSpace(c.enumerate())
		}()

		c.mu.Lock()
		defer c.mu.Unlock()
		c.inFlight = false
		if c.stopped {
			return
		}
		now := c.now()
		if validPresenceIPv4(candidate) {
			c.value = candidate
			c.refreshAfter = now.Add(c.ttl)
			return
		}
		// Enumeration failures never erase the last good value and are retried at a bounded
		// cadence. The in-flight guard remains held until enumerate actually returns, so a stuck
		// operating-system call cannot accumulate refresh goroutines.
		c.refreshAfter = now.Add(c.retry)
	}()
}

func (c *asyncLocalIPCache) Stop() {
	c.mu.Lock()
	c.stopped = true
	c.mu.Unlock()
}

func validPresenceIPv4(candidate string) bool {
	if candidate == "" || len(candidate) > 15 || strings.TrimSpace(candidate) != candidate {
		return false
	}
	ip := net.ParseIP(candidate)
	if ip == nil || ip.To4() == nil || !ip.IsGlobalUnicast() {
		return false
	}
	return ip.To4().String() == candidate
}

func enumeratePrimaryLocalIP() string {
	interfaces, err := net.Interfaces()
	if err != nil {
		return ""
	}
	return primaryLocalIPFrom(interfaces, func(iface net.Interface) ([]net.Addr, error) {
		return iface.Addrs()
	})
}

func primaryLocalIPFrom(interfaces []net.Interface, addressesFor func(net.Interface) ([]net.Addr, error)) string {
	// The Go network API materializes the host's interface slice, but all agent-controlled work is
	// explicitly capped: at most maxInterfaces entries, maxNetworkAddressCandidates addresses per
	// entry, and the first canonical global-unicast IPv4. This probe runs single-flight off the
	// presence path, so a platform call cannot multiply or delay heartbeat transmission.
	if len(interfaces) > maxInterfaces {
		interfaces = interfaces[:maxInterfaces]
	}
	for _, iface := range interfaces {
		if iface.Flags&net.FlagUp == 0 || iface.Flags&net.FlagLoopback != 0 {
			continue
		}
		addresses, err := addressesFor(iface)
		if err != nil {
			continue
		}
		if len(addresses) > maxNetworkAddressCandidates {
			addresses = addresses[:maxNetworkAddressCandidates]
		}
		for _, address := range addresses {
			ip, _, err := net.ParseCIDR(address.String())
			if err != nil {
				continue
			}
			candidate := ip.String()
			if validPresenceIPv4(candidate) {
				return candidate
			}
		}
	}
	return ""
}
