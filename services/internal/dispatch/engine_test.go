package dispatch

import (
	"bytes"
	"context"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/prometheus/client_golang/prometheus"

	"trik.chat/services/internal/dispatchtest"
	"trik.chat/services/internal/laravel"
	"trik.chat/services/internal/platform"
)

type rig struct {
	t        testing.TB
	db       *dispatchtest.DB
	provider *dispatchtest.Provider
	log      *safeBuffer
	app      string // names its engines' database connections
}

type safeBuffer struct {
	mu sync.Mutex
	b  bytes.Buffer
}

func (s *safeBuffer) Write(p []byte) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.Write(p)
}
func (s *safeBuffer) String() string { s.mu.Lock(); defer s.mu.Unlock(); return s.b.String() }

func newRig(t testing.TB) *rig {
	return &rig{t: t, db: dispatchtest.Open(t), provider: dispatchtest.NewProvider(t), log: &safeBuffer{}, app: fmt.Sprintf("engine-%d-%d", os.Getpid(), engines.Add(1))}
}

// engine is one dispatcher without Redpanda. Its database connection has the rights of trik_dispatch.
func (r *rig) engine(caller Caller, timeout time.Duration) (*Engine, *prometheus.Registry) {
	r.t.Helper()
	pool, err := platform.Postgres(context.Background(), dispatchtest.RoleURL(r.t)+"&application_name="+r.app, 10)
	if err != nil {
		r.t.Fatal(err)
	}
	crypt, err := laravel.NewEncrypter(dispatchtest.Key, "")
	if err != nil {
		r.t.Fatal(err)
	}
	if caller == nil {
		sender, err := NewSender(r.provider.URL, "v24.0", r.provider.URL, 100, timeout)
		if err != nil {
			r.t.Fatal(err)
		}
		sender.client.Transport.(*http.Transport).TLSClientConfig = r.provider.Client().Transport.(*http.Transport).TLSClientConfig.Clone()
		caller = sender
	}
	registry := prometheus.NewRegistry()
	e := NewEngine(map[int]*Store{1: NewStore(pool, crypt, fmt.Sprintf("test-%d", engines.Add(1)))}, caller, 2000, NewMetrics(registry), slog.New(slog.NewJSONHandler(r.log, nil)))
	r.t.Cleanup(func() {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		e.Stop(ctx)
		pool.Close()
	})
	return e, registry
}

var engines atomic.Int64

// submit gives records to an engine; the channel closes when all of them are settled.
func (r *rig) submit(e *Engine, records ...[]byte) <-chan struct{} {
	r.t.Helper()
	all := make(chan struct{})
	var left atomic.Int64
	left.Store(int64(len(records)))
	for _, raw := range records {
		b, err := ParseBatch(raw)
		if err != nil {
			r.t.Fatal(err)
		}
		b.done = func() {
			if left.Add(-1) == 0 {
				close(all)
			}
		}
		if err := e.Submit(b); err != nil {
			r.t.Fatal(err)
		}
	}
	return all
}

func (r *rig) settled(done <-chan struct{}) {
	r.t.Helper()
	select {
	case <-done:
	case <-time.After(30 * time.Second):
		r.t.Fatalf("not settled after 30 seconds; %d calls\n%s", r.provider.Calls(), r.log)
	}
}

// clean: the provider saw nothing odd, nobody got a message twice, and no phone or token is in the log or the metrics.
func (r *rig) clean(registry *prometheus.Registry, campaigns ...*dispatchtest.Campaign) {
	r.t.Helper()
	if p := r.provider.Problems(); len(p) > 0 {
		r.t.Errorf("requests: %v", p[:min(3, len(p))])
	}
	if most := r.provider.Most(); most > 1 {
		r.t.Errorf("a customer got the same message %d times", most)
	}
	text := r.log.String()
	if registry != nil {
		families, err := registry.Gather()
		if err != nil {
			r.t.Fatal(err)
		}
		text += fmt.Sprint(families)
	}
	if strings.Contains(text, dispatchtest.Token) {
		r.t.Error("the token is in the log or the metrics")
	}
	for _, c := range campaigns {
		c.CheckCounters()
		for _, id := range append(c.Phones(), c.Number, c.Workspace) {
			if strings.Contains(text, id) && id != c.Number {
				r.t.Fatalf("a phone or a workspace is in the log or the metrics: %s", text)
			}
		}
	}
}

func TestSendsEveryMessageOnce(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	a, b := r.db.Campaign(230, 1000), r.db.Campaign(70, 500)
	records := append(a.Plan(100), b.Plan(50)...)
	// every record three times, as after a crash or a rebalance
	r.settled(r.submit(e, append(append(append([][]byte{}, records...), records...), records...)...))
	if a.Count(Sent) != 230 || b.Count(Sent) != 70 || r.provider.Calls() != 300 {
		t.Errorf("%d + %d sent, %d calls", a.Count(Sent), b.Count(Sent), r.provider.Calls())
	}
	if n := r.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = any($1::text[]::uuid[]) and provider_message_id = 'wamid.' || contact_phone || '.1' and lease_until is null and attempts = 1", []string{a.Broadcast, b.Broadcast}); n != 300 {
		t.Errorf("%d have their message id", n)
	}
	r.clean(metrics, a, b)
}

func TestTwoDispatchersShareANumberWithoutPassingItsRate(t *testing.T) {
	r := newRig(t)
	provider := &instant{delay: 50 * time.Millisecond, keep: true} // seen where requests leave: how they arrive depends on the machine
	one, _ := r.engine(provider, time.Second)
	two, metrics := r.engine(provider, time.Second)
	c := r.db.Campaign(320, 95)
	records := c.Plan(40)
	// as in a rebalance: both have all of it, and the first loses the partition in the middle
	var gone atomic.Bool
	for _, raw := range records {
		b, _ := ParseBatch(raw)
		b.gone = gone.Load
		if err := one.Submit(b); err != nil {
			t.Fatal(err)
		}
	}
	dispatchtest.Eventually(t, "the first one sends", func() bool { return provider.n.Load() > 60 })
	done := r.submit(two, records...)
	time.Sleep(300 * time.Millisecond)
	gone.Store(true)
	r.settled(done)
	dispatchtest.Eventually(t, "every outcome is stored", func() bool { return c.Count(Sent) == 320 })
	sort.Slice(provider.left, func(i, j int) bool { return provider.left[i].Before(provider.left[j]) })
	most, from := 0, 0
	for i, at := range provider.left {
		for at.Sub(provider.left[from]) >= time.Second {
			from++
		}
		most = max(most, i-from+1)
	}
	if most > 100 || len(provider.left) != 320 {
		t.Errorf("%d messages, %d in one second from a number that may send 100", len(provider.left), most)
	}
	r.clean(metrics, c)
}

func TestAThrottledOrSlowNumberHoldsNobodyElseUp(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 5*time.Second)
	slow, throttled, fine := r.db.Campaign(60, 100), r.db.Campaign(60, 100), r.db.Campaign(60, 100)
	release := make(chan struct{})
	kind := map[string]int{}
	for i, c := range []*dispatchtest.Campaign{slow, throttled} {
		for _, p := range c.Phones() {
			kind[p] = i + 1
		}
	}
	r.provider.Decide = func(phone string, _ int) dispatchtest.Answer {
		switch kind[phone] {
		case 1:
			return dispatchtest.Answer{Hold: release}
		case 2:
			return dispatchtest.Answer{Status: 429, RetryAfter: "33", Body: `{"error":{"code":130429,"message":"slow down"}}`}
		}
		return dispatchtest.Answer{}
	}
	waiting := r.submit(e, slow.Plan(20)...)
	paused := r.submit(e, throttled.Plan(20)...)
	started := time.Now()
	r.settled(r.submit(e, fine.Plan(20)...))
	if took := time.Since(started); took > 3*time.Second {
		t.Errorf("the healthy number took %s", took)
	}
	r.settled(paused) // handed back, not waited for
	if n := r.db.Int("select ceil(extract(epoch from cool_until - now()))::int from whatsapp_number_pace where number_id = $1", throttled.Number); n < 25 || n > 33 {
		t.Errorf("paused for %d seconds", n)
	}
	if n := r.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'queued' and lease_until is null", throttled.Broadcast); n == 0 || throttled.Count("queued") != 60 {
		t.Errorf("%d free, %d queued", n, throttled.Count("queued"))
	}
	close(release)
	r.settled(waiting)
	if slow.Count(Sent) != 60 || fine.Count(Sent) != 60 {
		t.Errorf("%d and %d sent", slow.Count(Sent), fine.Count(Sent))
	}
	r.clean(metrics, slow, throttled, fine)
}

func TestACancelStopsWhatIsNotBegun(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	c := r.db.Campaign(200, 50)
	done := r.submit(e, c.Plan(100)...)
	dispatchtest.Eventually(t, "it sends", func() bool { return r.provider.Calls() > 20 })
	// CancelBroadcast
	r.db.Must(`with x as (update whatsapp_broadcast_sends set status = 'cancelled', lease_until = null where broadcast_id = $1 and status = 'queued' returning 1)
		update whatsapp_broadcast_stats set queued = queued - (select count(*) from x), cancelled = cancelled + (select count(*) from x) where broadcast_id = $1`, c.Broadcast)
	at := r.provider.Calls()
	r.settled(done)
	if after := r.provider.Calls() - at; after > 25 { // half a second's worth at the very most: what was begun
		t.Errorf("%d messages left after the cancel", after)
	}
	if c.Count(Sent) != r.provider.Calls() || c.Count("cancelled") != 200-r.provider.Calls() {
		t.Errorf("%d calls, %d sent, %d cancelled", r.provider.Calls(), c.Count(Sent), c.Count("cancelled"))
	}
	r.clean(metrics, c)
}

func TestNothingLeavesForWhoMayNotSend(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	for name, sql := range map[string]string{
		"suspended":    "update workspaces set suspended_at = now() where id = (select workspace_id from whatsapp_numbers where id = $1)",
		"disconnected": "update whatsapp_numbers set status = 'disconnected' where id = $1",
		"blocked":      "insert into contacts_contacts (id, workspace_id, phone, blocked_at, created_at, updated_at) select uuidv7(), workspace_id, contact_phone, now(), now(), now() from whatsapp_broadcast_sends where number_id = $1",
		"paused":       "update whatsapp_number_pace set cool_until = now() + interval '1 minute' where number_id = $1",
		"held":         "update whatsapp_number_pace set hold_until = now() + interval '1 minute' where number_id = $1",
		"lease over":   "update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where number_id = $1",
		"leased again": "update whatsapp_broadcast_sends set lease_until = now() + interval '200 seconds' where number_id = $1",
		"other key":    "update whatsapp_numbers set credentials = 'e30=' where id = $1",
	} {
		c := r.db.Campaign(5, 100)
		records := c.Plan(5)
		r.db.Must(sql, c.Number)
		r.settled(r.submit(e, records...))
		if c.Count("queued") != 5 || r.db.Int("select sum(attempts)::int from whatsapp_broadcast_sends where broadcast_id = $1", c.Broadcast) != 0 {
			t.Errorf("%s: %d queued", name, c.Count("queued"))
		}
		free := r.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and lease_until is null", c.Broadcast)
		if want := map[bool]int{true: 0, false: 5}[name == "lease over" || name == "leased again"]; free != want {
			t.Errorf("%s: %d handed back", name, free)
		}
		r.clean(metrics, c)
	}
	if r.provider.Calls() != 0 {
		t.Errorf("%d calls", r.provider.Calls())
	}
}

func TestAnUnansweredMessageIsNeverSentAgain(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 400*time.Millisecond)
	c := r.db.Campaign(12, 100)
	silent := map[string]bool{}
	for i, p := range c.Phones() {
		silent[p] = i%4 == 0
	}
	r.provider.Decide = func(phone string, _ int) dispatchtest.Answer { return dispatchtest.Answer{Hang: silent[phone]} }
	records := c.Plan(12)
	r.settled(r.submit(e, records...))
	if c.Code(codeUnknown) != 3 || c.Count(Sent) != 9 {
		t.Errorf("%d unknown, %d sent", c.Code(codeUnknown), c.Count(Sent))
	}
	r.settled(r.submit(e, records...))
	if plan := c.Plan(12); len(plan) != 0 {
		t.Error("Laravel could plan them again")
	}
	r.clean(metrics, c)
}

func TestAFailingProviderIsProbedNotHammered(t *testing.T) {
	r := newRig(t)
	e, _ := r.engine(nil, 10*time.Second)
	c := r.db.Campaign(200, 200)
	var broken atomic.Bool
	broken.Store(true)
	r.provider.Decide = func(string, int) dispatchtest.Answer {
		if broken.Load() {
			return dispatchtest.Answer{Status: 503, Body: `{"error":{"code":2,"message":"Service temporarily unavailable"}}`}
		}
		return dispatchtest.Answer{}
	}
	r.settled(r.submit(e, c.Plan(50)...))
	first := r.provider.Calls()
	if first < probes || first > 120 || c.Count("queued") != 200 {
		t.Errorf("%d calls to a provider that is down, %d queued", first, c.Count("queued"))
	}
	r.db.Must("update whatsapp_broadcast_sends set lease_until = null where broadcast_id = $1", c.Broadcast)
	// after the pause: a few probes, then twice as long a pause
	r.db.Must("update whatsapp_number_pace set hold_until = null where number_id = $1", c.Number)
	time.Sleep(2100 * time.Millisecond)
	r.settled(r.submit(e, c.Plan(50)...))
	if again := r.provider.Calls() - first; again < 1 || again > probes {
		t.Errorf("%d probes", again)
	}
	if hold := r.db.Int("select ceil(extract(epoch from hold_until - now()))::int from whatsapp_number_pace where number_id = $1", c.Number); hold < 3 || hold > 4 {
		t.Errorf("held for %d seconds", hold)
	}
	broken.Store(false)
	time.Sleep(4100 * time.Millisecond)
	r.db.Must("update whatsapp_broadcast_sends set lease_until = null where broadcast_id = $1", c.Broadcast)
	r.settled(r.submit(e, c.Plan(50)...))
	if c.Count(Sent) != 200 {
		t.Errorf("%d sent", c.Count(Sent))
	}
	c.CheckCounters()
}

func TestADatabaseThatBreaksLosesNoOutcome(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	c := r.db.Campaign(300, 300)
	r.provider.Delay = 50 * time.Millisecond
	done := r.submit(e, c.Plan(100)...)
	cut := 0
	for range 6 {
		time.Sleep(120 * time.Millisecond)
		// this engine's only: the other package's dispatchers use the same server at the same time
		cut += r.db.Int("select count(pg_terminate_backend(pid))::int from pg_stat_activity where application_name = $1", r.app)
	}
	r.settled(done)
	if cut < 3 {
		t.Errorf("only %d connections were cut", cut)
	}
	// what was begun by a call whose answer got lost is in doubt; everything else is sent, and nothing twice
	doubt := r.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'queued' and attempts > 0 and error is null", c.Broadcast)
	if c.Count(Sent)+doubt != 300 || c.Count(Sent) != r.provider.Calls() {
		t.Errorf("%d sent, %d in doubt, %d calls", c.Count(Sent), doubt, r.provider.Calls())
	}
	r.clean(metrics, c)
}

func TestOutcomesWaitForNobodyAndArePassedOverForNobody(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	busy, free := r.db.Campaign(30, 200), r.db.Campaign(30, 200)
	tx, err := r.db.Begin(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback(context.Background()) //nolint:errcheck
	if _, err := tx.Exec(t.Context(), "select 1 from whatsapp_broadcast_stats where broadcast_id = $1 for update", busy.Broadcast); err != nil {
		t.Fatal(err)
	}
	held := r.submit(e, busy.Plan(30)...)
	r.settled(r.submit(e, free.Plan(30)...))
	dispatchtest.Eventually(t, "the other one's messages are out", func() bool { return r.provider.Calls() == 60 })
	time.Sleep(500 * time.Millisecond) // long enough to be passed over five times
	_ = tx.Rollback(context.Background())
	r.settled(held)
	if busy.Count(Sent) != 30 || free.Count(Sent) != 30 {
		t.Errorf("%d and %d sent", busy.Count(Sent), free.Count(Sent))
	}
	r.clean(metrics, busy, free)
}

func TestStoppingFinishesWhatIsBegunAndLeavesTheRest(t *testing.T) {
	r := newRig(t)
	e, metrics := r.engine(nil, 10*time.Second)
	r.provider.Delay = 100 * time.Millisecond
	c := r.db.Campaign(200, 100)
	records := c.Plan(100)
	r.submit(e, records...)
	dispatchtest.Eventually(t, "it sends", func() bool { return r.provider.Calls() > 20 })
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if lost := e.Stop(ctx); lost != 0 {
		t.Errorf("%d outcomes lost", lost)
	}
	if n := r.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'queued' and attempts > 0", c.Broadcast); n != 0 {
		t.Errorf("%d in doubt after a clean stop", n)
	}
	next, _ := r.engine(nil, 10*time.Second) // the same records, the lease still good
	r.settled(r.submit(next, records...))
	if c.Count(Sent) != 200 {
		t.Errorf("%d sent", c.Count(Sent))
	}
	r.clean(metrics, c)
}

func TestARecordForAnotherDatabaseIsRefused(t *testing.T) {
	r := newRig(t)
	e, _ := r.engine(nil, 10*time.Second)
	b, _ := ParseBatch(readFixture(t).Record)
	b.Shard = 7
	if err := e.Submit(b); err != ErrShard {
		t.Fatal(err)
	}
}

// instant is a provider that takes every message after some milliseconds, without a network.
type instant struct {
	delay time.Duration
	n     atomic.Int64
	mu    sync.Mutex
	left  []time.Time // when each request left, if somebody wants to know
	keep  bool
}

func (i *instant) Send(_ context.Context, _ Number, _ []byte, _ int, turn func()) Outcome {
	turn()
	if i.keep {
		i.mu.Lock()
		i.left = append(i.left, time.Now())
		i.mu.Unlock()
	}
	time.Sleep(i.delay)
	return Outcome{Result: Sent, MessageID: fmt.Sprint("wamid.", i.n.Add(1))}
}

// BenchmarkEngine: everything but Redpanda and TLS, with a real database: 60 numbers at 95 a second plus two at 950.
// Run it with -benchtime 1x.
func BenchmarkEngine(b *testing.B) {
	r := newRig(b)
	fake := &instant{delay: 150 * time.Millisecond}
	e, registry := r.engine(fake, time.Second)
	total, records := 0, [][]byte{}
	for i := range 62 {
		sends, rate := 380, 95
		if i >= 60 {
			sends, rate = 3800, 950
		}
		c := r.db.Campaign(sends, rate)
		records = append(records, c.Plan(200)...)
		total += sends
	}
	r.db.Must("analyze whatsapp_broadcast_sends")
	b.ResetTimer()
	started := time.Now()
	for range b.N {
		r.settled(r.submit(e, records...))
	}
	b.ReportMetric(float64(total)/time.Since(started).Seconds(), "sends/s")
	families, _ := registry.Gather()
	for _, f := range families {
		if f.GetName() == "trik_dispatcher_database_batch_sends" {
			for _, m := range f.GetMetric() {
				b.ReportMetric(float64(m.GetHistogram().GetSampleCount())/time.Since(started).Seconds(), m.GetLabel()[0].GetValue()+"-calls/s")
			}
		}
	}
	if fake.n.Load() != int64(total) {
		b.Errorf("%d of %d", fake.n.Load(), total)
	}
}
