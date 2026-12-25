package dispatch

import (
	"context"
	"errors"
	"hash/fnv"
	"log/slog"
	"sync"
	"sync/atomic"
	"time"

	"golang.org/x/sync/semaphore"
)

// Caller makes one call to the provider. It runs turn once it has a connection, right before the request leaves: calls
// that waited together for a new connection must not leave together.
type Caller interface {
	Send(ctx context.Context, n Number, body []byte, attempt int, turn func()) Outcome
}

// Engine sends batches: a lane per number, and per database a few goroutines that begin sends and store outcomes for
// all numbers together.
type Engine struct {
	stores map[int]*Store
	caller Caller
	m      *Metrics
	log    *slog.Logger

	calls    *semaphore.Weighted // over all numbers: memory and connections are finite
	begins   map[int]chan *beginning
	writers  map[int][]*writer
	buffered atomic.Int64

	mu     sync.Mutex
	lanes  map[string]*lane
	swept  time.Time
	closed bool

	running context.Context // ends at Stop: nothing more is begun
	halt    context.CancelFunc
	drained chan struct{} // every call has ended
	abandon context.Context
	cancel  context.CancelFunc

	lanesWG, callsWG, beginWG, writeWG sync.WaitGroup
	lost                               atomic.Int64
}

const (
	beginners   = 2
	writersEach = 4
	// linger lets one database call serve many numbers; a lane asks this much and `ahead` before it needs the answer.
	beginLinger = 10 * time.Millisecond
	writeLinger = 30 * time.Millisecond
	maxRequests = 200
	maxResults  = 500
)

func NewEngine(stores map[int]*Store, caller Caller, maxCalls int, m *Metrics, log *slog.Logger) *Engine {
	e := &Engine{stores: stores, caller: caller, m: m, log: log, calls: semaphore.NewWeighted(int64(maxCalls)), begins: map[int]chan *beginning{},
		writers: map[int][]*writer{}, lanes: map[string]*lane{}, drained: make(chan struct{})}
	e.running, e.halt = context.WithCancel(context.Background())
	e.abandon, e.cancel = context.WithCancel(context.Background())
	for shard, store := range stores {
		ch := make(chan *beginning)
		e.begins[shard] = ch
		for range beginners {
			e.beginWG.Go(func() { e.beginLoop(store, ch) })
		}
		for range writersEach {
			w := &writer{e: e, store: store, wake: make(chan struct{}, 1)}
			e.writers[shard] = append(e.writers[shard], w)
			e.writeWG.Go(w.loop)
		}
	}
	return e
}

// ErrShard: a record for a database this service wasn't given.
var ErrShard = errors.New("no database for this shard")

// Submit takes a batch; it never waits. done runs once everything of it is settled, and never if this process stops,
// or loses the partition, before that.
func (e *Engine) Submit(b *Batch) error {
	if e.stores[b.Shard] == nil {
		return ErrShard
	}
	done := b.done
	b.done = func() {
		e.free(b)
		if done != nil {
			done()
		}
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.closed {
		return nil
	}
	e.m.buffered.Set(float64(e.buffered.Add(b.bytes)))
	if now := time.Now(); now.Sub(e.swept) > time.Minute {
		e.swept = now
		for id, l := range e.lanes {
			if l.idleSince(now) > 10*time.Minute {
				delete(e.lanes, id)
			}
		}
	}
	l := e.lanes[b.Number]
	if l == nil {
		l = &lane{e: e, wake: make(chan struct{}, 1), used: time.Now()}
		e.lanes[b.Number] = l
	}
	l.mu.Lock()
	defer l.mu.Unlock()
	l.queue = append(l.queue, b)
	if !l.running {
		l.running = true
		e.lanesWG.Go(l.run)
	}
	return nil
}

func (e *Engine) free(b *Batch) { e.m.buffered.Set(float64(e.buffered.Add(-b.bytes))) }

// Buffered is the size of the records in memory.
func (e *Engine) Buffered() int64 { return e.buffered.Load() }

// Stop begins nothing more, lets the calls in hand end and stores their outcomes, until ctx ends. What wasn't begun
// stays leased and its record uncommitted: the next dispatcher carries on with it. It returns how many outcomes were
// not stored (those sends are in doubt: never sent again).
func (e *Engine) Stop(ctx context.Context) int64 {
	e.mu.Lock()
	already := e.closed
	e.closed = true
	e.mu.Unlock()
	if already {
		return e.lost.Load()
	}
	e.halt()
	stored := make(chan struct{})
	go func() {
		e.lanesWG.Wait()
		e.beginWG.Wait()
		e.callsWG.Wait()
		close(e.drained)
		e.writeWG.Wait()
		close(stored)
	}()
	select {
	case <-stored:
	case <-ctx.Done():
		e.cancel()
		select { // the writers give up at once; calls still at the provider don't hold us
		case <-stored:
		case <-time.After(time.Second):
		}
	}
	e.cancel()
	return e.lost.Load()
}

func (e *Engine) stopping() bool { return e.running.Err() != nil }

// pause waits for d; false when the engine stops first.
func (e *Engine) pause(d time.Duration) bool {
	if d <= 0 {
		return !e.stopping()
	}
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-t.C:
		return true
	case <-e.running.Done():
		return false
	}
}

// beginning is one lane's request, waiting for the next database call.
type beginning struct {
	Request
	answer chan began
}

type began struct {
	grant Grant
	err   error
}

// begin asks for one lane, together with whoever asks now.
func (e *Engine) begin(shard int, r Request) (Grant, error) {
	b := &beginning{Request: r, answer: make(chan began, 1)}
	select {
	case e.begins[shard] <- b:
	case <-e.running.Done():
		return Grant{}, errStopping
	}
	a := <-b.answer // always answered: a begin that reached the database must be known
	return a.grant, a.err
}

var errStopping = errors.New("stopping")

func (e *Engine) beginLoop(store *Store, in chan *beginning) {
	for {
		var group []*beginning
		select {
		case b := <-in:
			group = append(group, b)
		case <-e.running.Done():
			return
		}
		linger := time.NewTimer(beginLinger)
	gather:
		for len(group) < maxRequests {
			select {
			case b := <-in:
				group = append(group, b)
			case <-linger.C:
				break gather
			}
		}
		linger.Stop()
		e.answer(store, group)
	}
}

func (e *Engine) answer(store *Store, group []*beginning) {
	requests, sends := make([]Request, len(group)), 0
	for i, b := range group {
		requests[i] = b.Request
		sends += len(b.IDs)
	}
	e.m.batchSize.WithLabelValues("begin").Observe(float64(sends))
	grants, err := store.Begin(context.Background(), requests)
	if err != nil {
		e.m.storeErrors.WithLabelValues("begin").Inc()
		if errors.As(err, new(DataError)) && len(group) > 1 { // one bad request must not stop the others
			for i := range group {
				e.answer(store, group[i:i+1])
			}
			return
		}
	}
	for i, b := range group {
		if err != nil {
			b.answer <- began{err: err}
		} else {
			b.answer <- began{grant: grants[i]}
		}
	}
}

// written is an outcome on its way to the database.
type written struct {
	Result
	batch *Batch
	at    time.Time
	tries int
}

// writer stores outcomes. A broadcast always goes to the same writer: its counters are one row.
type writer struct {
	e       *Engine
	store   *Store
	mu      sync.Mutex
	pending []*written
	wake    chan struct{}
}

func (e *Engine) write(b *Batch, r Result) {
	h := fnv.New32a()
	h.Write([]byte(b.Broadcast))
	w := e.writers[b.Shard][h.Sum32()%writersEach]
	e.m.outcomes.Inc()
	w.add(&written{Result: r, batch: b, at: time.Now()})
}

func (w *writer) add(o ...*written) {
	w.mu.Lock()
	w.pending = append(w.pending, o...)
	w.mu.Unlock()
	select {
	case w.wake <- struct{}{}:
	default:
	}
}

func (w *writer) take() []*written {
	w.mu.Lock()
	defer w.mu.Unlock()
	n := min(len(w.pending), maxResults)
	out := w.pending[:n:n]
	w.pending = w.pending[n:]
	if len(w.pending) > 0 {
		select {
		case w.wake <- struct{}{}:
		default:
		}
	}
	return out
}

func (w *writer) loop() {
	for {
		select {
		case <-w.wake:
		case <-w.e.drained: // no call will add more
			for group := w.take(); len(group) > 0; group = w.take() {
				w.store_(group)
			}
			return
		}
		if t := time.NewTimer(writeLinger); true {
			select {
			case <-t.C:
			case <-w.e.drained:
				t.Stop()
			}
		}
		if group := w.take(); len(group) > 0 {
			w.store_(group)
		}
	}
}

// store_ keeps trying: a customer has the message, and only this process knows its id.
func (w *writer) store_(group []*written) {
	results := make([]Result, len(group))
	waited := true
	for i, o := range group {
		results[i] = o.Result
		waited = waited && o.tries >= 5 && o.Broadcast == group[0].Broadcast
	}
	w.e.m.batchSize.WithLabelValues("finish").Observe(float64(len(group)))
	for delay := 100 * time.Millisecond; ; delay = min(2*delay, 2*time.Second) {
		again, err := w.store.Finish(w.e.abandon, results, waited)
		if err == nil {
			w.stored(group, again)
			return
		}
		w.e.m.storeErrors.WithLabelValues("finish").Inc()
		if errors.As(err, new(DataError)) {
			w.refused(group, err)
			return
		}
		select {
		case <-time.After(delay):
		case <-w.e.abandon.Done():
			w.e.lost.Add(int64(len(group)))
			return
		}
	}
}

func (w *writer) stored(group []*written, again []string) {
	busy := make(map[string]bool, len(again))
	for _, id := range again {
		busy[id] = true
	}
	var later, starved []*written
	for _, o := range group {
		if !busy[o.ID] {
			w.settle(o)
			continue
		}
		if o.tries++; o.tries >= 5 {
			starved = append(starved, o)
		} else {
			later = append(later, o)
		}
	}
	// passed over five times: one broadcast at a time, waiting for its counters
	for len(starved) > 0 {
		var one, rest []*written
		for _, o := range starved {
			if o.Broadcast == starved[0].Broadcast {
				one = append(one, o)
			} else {
				rest = append(rest, o)
			}
		}
		starved = rest
		if one[0].tries > 40 { // a row held for a very long time: don't spin on it
			w.e.pauseOr(time.Second)
		}
		w.store_(one)
	}
	if len(later) > 0 {
		w.add(later...)
	}
}

func (e *Engine) pauseOr(d time.Duration) {
	select {
	case <-time.After(d):
	case <-e.abandon.Done():
	}
}

// refused: a value the database doesn't take. One by one, then without the provider's words, then given up (in doubt).
func (w *writer) refused(group []*written, err error) {
	if len(group) > 1 {
		for i := range group {
			w.store_(group[i : i+1])
		}
		return
	}
	o := group[0]
	if o.tries < 1000 && o.Error != nil {
		o.tries = 1000
		o.Error = &Error{Message: "The provider's answer could not be stored.", Retryable: o.Error.Retryable, Status: o.Error.Status}
		w.store_(group)
		return
	}
	w.e.lost.Add(1)
	w.e.log.Error("an outcome could not be stored", "send_id", o.ID, "err", err)
	w.settle(o)
}

func (w *writer) settle(o *written) {
	w.e.m.outcomes.Dec()
	w.e.m.writeSeconds.Observe(time.Since(o.at).Seconds())
	o.batch.settle(1)
}
