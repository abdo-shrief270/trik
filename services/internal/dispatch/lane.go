package dispatch

import (
	"context"
	"encoding/json"
	"errors"
	"sync"
	"time"
)

const (
	// ahead: a lane asks for its next moments this long before the last ones it got are over.
	ahead = 60 * time.Millisecond
	// probes: calls at once while the provider was failing and has not answered well since (PHP's eight drains).
	probes = 8
	// tooLate: a begun send that couldn't be called for this long isn't any more. Its lease is 120 seconds.
	tooLate = 60 * time.Second
)

// lane is one number's sending: its batches in order, its rate, its pauses.
type lane struct {
	e    *Engine
	wake chan struct{} // a call ended

	mu      sync.Mutex
	queue   []*Batch
	running bool
	used    time.Time

	perSecond int
	next      time.Time // no call before this moment: the last one given here plus the number's gap
	last      time.Time // the last call
	inFlight  int

	pausedUntil time.Time
	pausedFor   string
	failures    int // in a row
	trips       int
	probing     bool
	tripped     time.Time
}

func (l *lane) idleSince(now time.Time) time.Duration {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.running || l.inFlight > 0 {
		return 0
	}
	return now.Sub(l.used)
}

func (l *lane) run() {
	for {
		l.mu.Lock()
		if len(l.queue) == 0 || l.e.stopping() {
			for _, b := range l.queue {
				l.e.free(b)
			}
			l.queue, l.running, l.used = nil, false, time.Now()
			l.mu.Unlock()
			return
		}
		b := l.queue[0]
		l.queue = l.queue[1:]
		l.mu.Unlock()
		if !l.process(b) {
			l.e.free(b)
		}
	}
}

// process begins every send of the batch, or hands back what can't be begun now. False: left as it is (this process
// stops, or the partition went to another dispatcher), so its record stays uncommitted.
func (l *lane) process(b *Batch) bool {
	e, store := l.e, l.e.stores[b.Shard]
	rest := b.Sends
	if reason := l.paused(); reason != "" {
		return l.handBack(b, rest, reason)
	}
	number, found, err := l.open(store, b)
	switch {
	case errors.Is(err, errStopping):
		return false
	case errors.Is(err, ErrCredentials):
		// Laravel read them when it planned this batch: most likely this service's APP_KEY is another one
		e.log.Error("the number's credentials can't be used here: is APP_KEY the API's?", "number_id", b.Number)
		l.hold(store, b, 60)
		return l.handBack(b, rest, "credentials")
	case err != nil:
		return l.giveUp(b, len(rest))
	case !found:
		return l.handBack(b, rest, "number")
	}

	var missed []Send
	for delay := 100 * time.Millisecond; len(rest) > 0; {
		if e.stopping() || b.gone() {
			return false
		}
		if reason := l.paused(); reason != "" {
			return l.handBack(b, append(rest, missed...), reason)
		}
		n := l.room(len(rest))
		if n == 0 {
			select {
			case <-l.wake:
			case <-e.running.Done():
			}
			continue
		}
		if e.calls.Acquire(e.running, int64(n)) != nil {
			return false
		}
		part := rest[:n]
		grant, err := e.begin(b.Shard, Request{Workspace: b.Workspace, Number: b.Number, Broadcast: b.Broadcast, Lease: b.Lease, From: b.from, To: b.to, IDs: b.ids(part)})
		e.calls.Release(int64(n - len(grant.Sends)))
		if err != nil {
			if errors.Is(err, errStopping) {
				return false
			}
			if errors.As(err, new(DataError)) || time.Now().After(b.expires) {
				return l.giveUp(b, len(rest)+len(missed))
			}
			// again with the same sends: if that call did reach the database, they are begun, and begin nothing now
			if !e.pause(delay) {
				return false
			}
			delay = min(2*delay, 2*time.Second)
			continue
		}
		delay = 100 * time.Millisecond

		switch grant.State {
		case Go:
			missed = append(missed, l.start(b, number, part, grant)...)
			rest = rest[n:]
			if len(rest) > 0 {
				l.untilNext()
			}
		case Busy:
			if !e.pause(min(max(grant.Wait(), 20*time.Millisecond), 2*time.Second)) {
				return false
			}
		case Expired:
			return l.giveUp(b, len(rest)+len(missed))
		default: // cooling, held, suspended, disconnected, refused
			return l.handBack(b, append(rest, missed...), grant.State)
		}
	}
	if len(missed) > 0 {
		return l.handBack(b, missed, "not_ours") // cancelled, or not this record's any more; a no-op for those
	}
	return true
}

// open reads the number's credentials, trying again while the batch is worth it.
func (l *lane) open(store *Store, b *Batch) (Number, bool, error) {
	for delay := 100 * time.Millisecond; ; delay = min(2*delay, 2*time.Second) {
		n, found, err := store.Number(context.Background(), b.Workspace, b.Number)
		if err == nil && found && !n.usable() {
			err = ErrCredentials
		}
		if err == nil || errors.Is(err, ErrCredentials) || time.Now().After(b.expires) {
			return n, found, err
		}
		l.e.m.storeErrors.WithLabelValues("number").Inc()
		if !l.e.pause(delay) || b.gone() {
			return Number{}, false, errStopping
		}
	}
}

func (n Number) usable() bool {
	switch n.Provider {
	case "meta_cloud":
		return plainID.MatchString(n.ExternalID) && n.Credentials["access_token"] != ""
	case "360dialog":
		return n.Credentials["api_key"] != ""
	}
	return false
}

// room is how many sends to begin now: a fifth of a second's worth, so that a cancel stops the rest, and never more
// calls at once than the number sends in a second.
func (l *lane) room(left int) int {
	l.mu.Lock()
	defer l.mu.Unlock()
	limit, step := max(probes, l.perSecond), min(max(1, l.perSecond/5), 200)
	if l.perSecond == 0 {
		step = probes
	}
	if l.probing {
		limit, step = probes, min(step, probes)
	}
	return max(0, min(left, step, limit-l.inFlight))
}

// start calls the provider for each begun send at its moment; it returns the sends that were not begun.
func (l *lane) start(b *Batch, number Number, part []Send, grant Grant) []Send {
	now := time.Now()
	gap := time.Second / time.Duration(max(1, grant.PerSecond))
	l.mu.Lock()
	first := now.Add(grant.Wait())
	if first.Before(l.next) {
		first = l.next
	}
	l.perSecond = grant.PerSecond
	if len(grant.Sends) > 0 {
		l.next = first.Add(time.Duration(len(grant.Sends)) * gap)
	}
	l.inFlight += len(grant.Sends)
	l.mu.Unlock()

	own := make(map[string]json.RawMessage, len(part))
	for _, s := range part {
		own[s.ID] = s.components
	}
	l.e.m.turnSeconds.Observe(grant.Wait().Seconds())
	end := first.Add(time.Duration(len(grant.Sends)) * gap)
	for i, s := range grant.Sends {
		components := own[s.ID]
		delete(own, s.ID)
		l.e.m.calls.Inc()
		l.e.m.planSeconds.Observe(max(0, now.Sub(b.planned).Seconds()))
		l.e.callsWG.Go(func() { l.call(b, number, components, s, grant.Lease, now, first.Add(time.Duration(i)*gap), end, gap) })
	}
	var missed []Send
	if len(own) > 0 {
		for _, s := range part {
			if _, ok := own[s.ID]; ok {
				missed = append(missed, s)
			}
		}
	}
	return missed
}

func (l *lane) call(b *Batch, number Number, components json.RawMessage, s Begun, lease string, begun, at, end time.Time, gap time.Duration) {
	defer func() {
		l.e.calls.Release(1)
		l.e.m.calls.Dec()
		l.mu.Lock()
		l.inFlight--
		l.mu.Unlock()
		select {
		case l.wake <- struct{}{}:
		default:
		}
	}()
	time.Sleep(time.Until(at))

	var o Outcome
	body, err := b.Body(s.Phone, components, number.tag(s.ID))
	switch {
	case err != nil:
		o = Outcome{Result: Failed, Error: failure("The message could not be built.", false, 0, "")}
	// the wall clock: a machine that slept has no other
	case l.paused() != "" || time.Now().Round(0).Sub(begun.Round(0)) > tooLate:
		o = Outcome{Result: Release, Error: failure("The number was paused before this message was sent.", true, 0, "number-paused")}
	default:
		called := time.Now()
		o = l.e.caller.Send(context.Background(), number, body, s.Attempt, func() { l.turn(at, end, gap) })
		l.e.m.callSeconds.WithLabelValues(number.Provider).Observe(time.Since(called).Seconds())
		l.watch(b, number.Provider, o, called)
	}
	l.e.m.sends.WithLabelValues(number.Provider, o.Kind()).Inc()
	l.e.write(b, Result{Workspace: b.Workspace, Number: b.Number, Broadcast: b.Broadcast, ID: s.ID, At: s.At, Lease: lease, Attempt: s.Attempt,
		Result: o.Result, MessageID: o.MessageID, Error: o.Error, Wait: o.Wait})
}

// turn is the last thing before a request leaves. After a hold-up (a busy machine, a new connection) the calls don't catch
// up in a burst: they keep their distance, and what follows moves back with them.
func (l *lane) turn(at, end time.Time, gap time.Duration) {
	l.mu.Lock()
	moment := time.Now()
	if free := l.last.Add(gap); free.After(moment) {
		moment = free
	}
	l.last = moment
	if moved := end.Add(moment.Sub(at)); moved.After(l.next) {
		l.next = moved
	}
	l.mu.Unlock()
	time.Sleep(time.Until(moment))
}

// watch pauses the number after a throttle, for everybody who sends from it; and its campaigns while the provider
// fails: after eight failures in a row, then after each failed probe, twice as long each time (at most a minute).
func (l *lane) watch(b *Batch, provider string, o Outcome, called time.Time) {
	store := l.e.stores[b.Shard]
	switch {
	case o.Throttled:
		l.e.m.throttles.WithLabelValues(provider).Inc()
		if l.pause(o.Wait, Cooling) { // the other calls in flight get the same answer: once is enough
			l.tell(store, b, o.Wait, 0)
		}
	case o.Down:
		l.mu.Lock()
		l.failures++
		trip := called.After(l.tripped) && (l.probing || l.failures >= probes)
		if trip {
			l.trips = min(l.trips+1, 6)
			l.failures, l.probing, l.tripped = 0, true, time.Now()
		}
		seconds := min(60, 1<<l.trips)
		l.mu.Unlock()
		if trip {
			l.hold(store, b, seconds)
		}
	case o.Result != Release:
		l.mu.Lock()
		l.failures, l.trips, l.probing = 0, 0, false
		l.mu.Unlock()
	}
}

func (l *lane) hold(store *Store, b *Batch, seconds int) {
	l.e.m.holds.Inc()
	l.pause(seconds, Held)
	l.tell(store, b, 0, seconds)
}

// pause is false when the number is paused that long already.
func (l *lane) pause(seconds int, reason string) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	if until := time.Now().Add(time.Duration(seconds) * time.Second); until.After(l.pausedUntil.Add(time.Second)) {
		l.pausedUntil, l.pausedFor = until, reason
		return true
	}
	return false
}

// tell writes the pause down, so Laravel and the other senders of the number keep it too.
func (l *lane) tell(store *Store, b *Batch, cool, hold int) {
	for range 3 {
		if store.Pause(l.e.abandon, b.Workspace, b.Number, cool, hold) == nil {
			return
		}
		l.e.m.storeErrors.WithLabelValues("pause").Inc()
	}
}

func (l *lane) paused() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	if time.Now().Before(l.pausedUntil) {
		return l.pausedFor
	}
	return ""
}

func (l *lane) untilNext() {
	l.mu.Lock()
	next := l.next
	l.mu.Unlock()
	l.e.pause(time.Until(next.Add(-ahead)))
}

// handBack frees sends that were not begun: Laravel plans them again when it's their time. If that fails, their lease
// ends by itself.
func (l *lane) handBack(b *Batch, sends []Send, reason string) bool {
	for try := range 3 {
		if l.e.stores[b.Shard].Release(l.e.abandon, b, b.ids(sends)) == nil {
			break
		}
		l.e.m.storeErrors.WithLabelValues("release").Inc()
		l.e.pause(time.Duration(try+1) * 100 * time.Millisecond)
	}
	l.e.m.handedBack.WithLabelValues(reason).Add(float64(len(sends)))
	b.settle(len(sends))
	return true
}

// giveUp lets go of sends whose lease is over.
func (l *lane) giveUp(b *Batch, n int) bool {
	l.e.m.handedBack.WithLabelValues(Expired).Add(float64(n))
	b.settle(n)
	return true
}
