package writer

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"testing"
	"time"
	"uuid"

	"github.com/jackc/pgx/v5/pgconn"
	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
)

// fakeShard is a database in memory: all rows of a call or none, as PostgreSQL does it.
type fakeShard struct {
	numbers  map[string]Route
	accounts map[string][]Route
	inactive map[uuid.UUID]bool
	refuse   func(Row) bool
	fail     func(rows []Row) error
	rows     []Row
	lookups  int
	calls    int
}

func (f *fakeShard) Numbers(_ context.Context, ids []string) (map[string]Route, error) {
	f.lookups++
	found := map[string]Route{}
	for _, id := range ids {
		if r, ok := f.numbers[id]; ok {
			found[id] = r
		}
	}
	return found, nil
}

func (f *fakeShard) Accounts(_ context.Context, ids []string) (map[string][]Route, error) {
	found := map[string][]Route{}
	for _, id := range ids {
		if r := f.accounts[id]; r != nil {
			found[id] = r
		}
	}
	return found, nil
}

func (f *fakeShard) Store(_ context.Context, rows []Row, _ bool) ([]string, error) {
	f.calls++
	if f.fail != nil {
		if err := f.fail(rows); err != nil {
			return nil, err
		}
	}
	outcomes := make([]string, len(rows))
	for i, r := range rows {
		outcomes[i] = Stored
		if f.inactive[r.Route.Number] || f.refuse != nil && f.refuse(r) {
			outcomes[i] = Refused
			continue
		}
		for _, have := range f.rows {
			if have.ID == r.ID && have.At.Equal(r.At) {
				outcomes[i] = Repeated
			}
		}
		if outcomes[i] == Stored {
			f.rows = append(f.rows, r)
		}
	}
	return outcomes, nil
}

func (f *fakeShard) values() string {
	all := make([]string, len(f.rows))
	for i, r := range f.rows {
		all[i] = string(r.Value)
	}
	return strings.Join(all, " ")
}

type made struct {
	clock deliveries.Clock
	n     int64
}

func (m *made) record(key, value string) *kgo.Record {
	id, at := m.clock.Next()
	r := deliveries.Record(deliveries.Part{Key: key, Value: []byte(value)}, id, at)
	r.Offset = m.n
	m.n++
	return r
}

func newWriter(shards ...Shard) (*Writer, *[]*kgo.Record) {
	dead := &[]*kgo.Record{}
	return New(Config{Batch: 100, Bytes: 1 << 20, Remember: time.Minute}, Lanes[0], nil,
		func(_ context.Context, r *kgo.Record) error { *dead = append(*dead, r); return nil }, shards, slog.New(slog.DiscardHandler)), dead
}

func route() Route { return Route{uuid.New(), uuid.New()} }

func TestABadRecordIsPutAwayAndTheRestKeepsItsOrder(t *testing.T) {
	bad := &pgconn.PgError{Code: "22P05", Message: "a customer's words"}
	shard := &fakeShard{numbers: map[string]Route{"1": route()}, fail: func(rows []Row) error {
		for _, r := range rows {
			if strings.HasPrefix(string(r.Value), "bad") {
				return bad
			}
		}
		return nil
	}}
	w, dead := newWriter(shard)
	var m made
	var batch []*kgo.Record
	var want []string
	for n := range 60 {
		value := fmt.Sprint(n)
		if n == 0 || n == 17 || n == 18 || n == 59 {
			value = "bad" + value
		} else {
			want = append(want, value)
		}
		batch = append(batch, m.record("1", value))
	}
	broken := m.record("1", "x")
	broken.Headers = nil
	if err := w.handle(t.Context(), append(batch, broken)); err != nil {
		t.Fatal(err)
	}
	if got := shard.values(); got != strings.Join(want, " ") {
		t.Fatalf("stored %s", got)
	}
	reasons := map[string]int{}
	for _, r := range *dead {
		if r.Topic != "trik.whatsapp.deliveries.dead" {
			t.Fatal(r.Topic)
		}
		for _, h := range r.Headers {
			if h.Key == "reason" {
				reasons[string(h.Value)]++
			}
		}
	}
	if reasons["sqlstate_22P05"] != 4 || reasons["version"] != 1 || len(reasons) != 2 {
		t.Fatalf("reasons %v", reasons)
	}
	if shard.calls > 60 {
		t.Errorf("%d statements for 4 bad records", shard.calls)
	}
}

func TestTheDatabaseBeingAwayLosesNothingAndDoesntSpin(t *testing.T) {
	tries := 0
	shard := &fakeShard{numbers: map[string]Route{"1": route()}, fail: func([]Row) error {
		if tries++; tries < 4 {
			return errors.New("connection refused")
		}
		return nil
	}}
	w, dead := newWriter(shard)
	var m made
	started := time.Now()
	if err := w.handle(t.Context(), []*kgo.Record{m.record("1", "a"), m.record("1", "b")}); err != nil {
		t.Fatal(err)
	}
	if shard.values() != "a b" || len(*dead) != 0 || time.Since(started) < 300*time.Millisecond {
		t.Fatalf("%q, %d dead, after %s", shard.values(), len(*dead), time.Since(started))
	}

	// a missing right isn't the record's fault either, and a stop ends the waiting
	shard.fail = func([]Row) error { return &pgconn.PgError{Code: "42501"} }
	ctx, cancel := context.WithTimeout(t.Context(), 300*time.Millisecond)
	defer cancel()
	if err := w.handle(ctx, []*kgo.Record{m.record("1", "c")}); err == nil || len(*dead) != 0 {
		t.Fatalf("%v, %d dead", err, len(*dead))
	}
}

func TestANumberConnectedAMomentAgoWorksAndOneThatLeftStops(t *testing.T) {
	first, second := &fakeShard{numbers: map[string]Route{}, inactive: map[uuid.UUID]bool{}}, &fakeShard{numbers: map[string]Route{}}
	w, _ := newWriter(first, second)
	var m made
	send := func(value string) {
		t.Helper()
		if err := w.handle(t.Context(), []*kgo.Record{m.record("1", value)}); err != nil {
			t.Fatal(err)
		}
	}
	send("before")
	old := route()
	first.numbers["1"] = old
	send("connected")
	send("remembered")
	if first.values() != "connected remembered" || first.lookups != 2 {
		t.Fatalf("%q after %d lookups", first.values(), first.lookups)
	}
	// disconnected: the route is still remembered, the insert refuses it
	first.inactive[old.Number] = true
	delete(first.numbers, "1")
	send("left")
	// and connected on another shard: refused there, asked again, stored here
	w.routes.of["1"] = remembered{[]target{{old, 0}}, time.Now().Add(time.Minute)}
	second.numbers["1"] = route()
	send("moved")
	if first.values() != "connected remembered" || second.values() != "moved" {
		t.Fatalf("%q and %q", first.values(), second.values())
	}
}

// The first record is refused by a route that is out of date; the second, in the next statement, must wait for it.
func TestARefusedRecordIsNotOvertaken(t *testing.T) {
	old, now := route(), route()
	shard := &fakeShard{numbers: map[string]Route{"1": now, "2": route()}, inactive: map[uuid.UUID]bool{old.Number: true}}
	w, _ := newWriter(shard)
	w.cfg.Batch = 1
	w.routes.of["1"] = remembered{[]target{{old, 0}}, time.Now().Add(time.Minute)}
	shard.fail = func(rows []Row) error {
		if string(rows[0].Value) == "x" {
			delete(shard.inactive, old.Number) // connected again just after "a" was refused: "b" would pass now
		}
		return nil
	}
	var m made
	if err := w.handle(t.Context(), []*kgo.Record{m.record("1", "a"), m.record("2", "x"), m.record("1", "b")}); err != nil {
		t.Fatal(err)
	}
	if got := shard.values(); got != "x a b" {
		t.Fatalf("stored %q", got)
	}
}

// A record that came before the number was here is refused for good; the ones after it are the number's own and were
// acknowledged, also when they are in a later statement or a later half of one with a bad record in it.
func TestARecordRefusedForGoodTakesNoneOfTheLaterOnesWithIt(t *testing.T) {
	for name, batch := range map[string]int{"a statement each": 1, "one statement": 100} {
		t.Run(name, func(t *testing.T) {
			shard := &fakeShard{numbers: map[string]Route{"1": route()}, refuse: func(r Row) bool { return string(r.Value) == "too early" }}
			shard.fail = func(rows []Row) error {
				for _, r := range rows {
					if string(r.Value) == "bad" {
						return &pgconn.PgError{Code: "22P05"}
					}
				}
				return nil
			}
			w, dead := newWriter(shard)
			w.cfg.Batch = batch
			var m made
			if err := w.handle(t.Context(), []*kgo.Record{m.record("1", "too early"), m.record("1", "a"), m.record("1", "bad"), m.record("1", "b"), m.record("1", "c")}); err != nil {
				t.Fatal(err)
			}
			if got := shard.values(); got != "a b c" || len(*dead) != 1 {
				t.Fatalf("stored %q, %d dead", got, len(*dead))
			}
		})
	}
}

func TestAccountNewsGoesToEveryWorkspaceOnce(t *testing.T) {
	a, b, c := route(), route(), route()
	first := &fakeShard{accounts: map[string][]Route{"9": {a, b}}}
	second := &fakeShard{accounts: map[string][]Route{"9": {c}}}
	w, _ := newWriter(first, second)
	var m made
	news := m.record("waba:9", "news")
	for range 2 { // the second time as after a kill before the offsets were committed
		if err := w.handle(t.Context(), []*kgo.Record{news}); err != nil {
			t.Fatal(err)
		}
	}
	if len(first.rows) != 2 || len(second.rows) != 1 || first.rows[0].ID == first.rows[1].ID {
		t.Fatalf("%d and %d rows", len(first.rows), len(second.rows))
	}
}

func TestReasonsNeverQuoteTheRecord(t *testing.T) {
	err := fmt.Errorf("x: %w", &pgconn.PgError{Code: "22P02", Message: "invalid input", Detail: `Token "201000000001" is invalid.`})
	if got := reason(err); got != "sqlstate_22P02" {
		t.Fatal(got)
	}
	if got := reason(errors.New("dial tcp 10.0.0.9:5432 password=x")); got != "not_reachable" {
		t.Fatal(got)
	}
}

func BenchmarkHandleABatchOf1000(b *testing.B) {
	shard := &nowhere{fakeShard{numbers: map[string]Route{}}}
	for n := range 200 {
		shard.numbers[fmt.Sprint(n)] = route()
	}
	w, _ := newWriter(shard)
	w.cfg.Batch = 1000
	var m made
	batch := make([]*kgo.Record, 1000)
	for n := range batch {
		batch[n] = m.record(fmt.Sprint(n%200), strings.Repeat("x", 700))
	}
	for b.Loop() {
		if err := w.handle(b.Context(), batch); err != nil {
			b.Fatal(err)
		}
	}
	b.ReportMetric(float64(b.N*1000)/b.Elapsed().Seconds(), "records/s")
}

type nowhere struct{ fakeShard }

func (*nowhere) Store(_ context.Context, rows []Row, _ bool) ([]string, error) {
	outcomes := make([]string, len(rows))
	for i := range outcomes {
		outcomes[i] = Stored
	}
	return outcomes, nil
}
