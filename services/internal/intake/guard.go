package intake

import (
	"net/http"
	"net/netip"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// Bad calls per address, as WebhookController counts them (FAILURES_PER_MINUTE): 60 in the minute that starts with the
// first, then every call from there is refused until the minute is over. Counted in this process only.
const (
	failuresAllowed = 60
	failureWindow   = time.Minute
	mostAddresses   = 100_000 // about 10 MB; past it, the place of another address is taken
)

type failures struct {
	mu    sync.Mutex
	of    map[netip.Addr]failed
	swept time.Time
	now   func() time.Time
}

type failed struct {
	count int
	until time.Time
}

func newFailures() *failures { return &failures{of: map[netip.Addr]failed{}, now: time.Now} }

// wait says for how long calls from addr are refused; 0 = they aren't.
func (f *failures) wait(addr netip.Addr) time.Duration {
	f.mu.Lock()
	defer f.mu.Unlock()
	if e := f.of[addr]; e.count >= failuresAllowed {
		return max(0, e.until.Sub(f.now()))
	}
	return 0
}

func (f *failures) add(addr netip.Addr) {
	f.mu.Lock()
	defer f.mu.Unlock()
	now := f.now()
	e, known := f.of[addr]
	if !e.until.After(now) {
		e = failed{until: now.Add(failureWindow)}
	}
	e.count++
	if !known && len(f.of) >= mostAddresses {
		f.makeRoom(now)
	}
	f.of[addr] = e
}

func (f *failures) makeRoom(now time.Time) {
	if now.Sub(f.swept) >= time.Second {
		f.swept = now
		for addr, e := range f.of {
			if !e.until.After(now) {
				delete(f.of, addr)
			}
		}
	}
	for addr := range f.of {
		if len(f.of) < mostAddresses {
			return
		}
		delete(f.of, addr)
	}
}

// clientAddr is the visitor's address, as Laravel finds it (TRUSTED_PROXIES): X-Forwarded-For counts only when the call
// comes from the edge, which replaces what the visitor sent. From the right, the first address that isn't a proxy.
func clientAddr(r *http.Request, trusted []netip.Prefix) netip.Addr {
	peer, _ := netip.ParseAddrPort(r.RemoteAddr)
	addr := peer.Addr().Unmap()
	isProxy := func(a netip.Addr) bool {
		for _, p := range trusted {
			if p.Contains(a) {
				return true
			}
		}
		return false
	}
	if !isProxy(addr) {
		return addr
	}
	list := strings.Split(strings.Join(r.Header.Values("X-Forwarded-For"), ","), ",")
	for i := len(list) - 1; i >= 0; i-- {
		text := strings.TrimSpace(list[i])
		a, err := netip.ParseAddr(text)
		if err != nil {
			with, err := netip.ParseAddrPort(text)
			if err != nil {
				continue
			}
			a = with.Addr()
		}
		if addr = a.Unmap().WithZone(""); !isProxy(addr) {
			return addr
		}
	}
	return addr
}

// ParseProxies reads TRUSTED_PROXIES: addresses and networks, separated by commas.
func ParseProxies(list string) ([]netip.Prefix, bool) {
	var all []netip.Prefix
	for text := range strings.SplitSeq(list, ",") {
		text = strings.TrimSpace(text)
		if text == "" {
			continue
		}
		p, err := netip.ParsePrefix(text)
		if err != nil {
			a, err := netip.ParseAddr(text)
			if err != nil {
				return nil, false
			}
			p = netip.PrefixFrom(a.Unmap(), a.Unmap().BitLen())
		}
		all = append(all, p)
	}
	return all, true
}

// budget is the memory all requests in hand may use together. Every request takes some at once, so it also bounds how
// many there are.
type budget struct {
	left atomic.Int64
	size int64
}

func newBudget(size int64) *budget {
	b := &budget{size: size}
	b.left.Store(size)
	return b
}

func (b *budget) take(n int64) bool {
	if b.left.Add(-n) >= 0 {
		return true
	}
	b.left.Add(n)
	return false
}

func (b *budget) give(n int64) { b.left.Add(n) }
