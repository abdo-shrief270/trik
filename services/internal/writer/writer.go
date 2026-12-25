// Package writer takes deliveries from Redpanda and stores them in batches in whatsapp_webhook_events, where Laravel's
// drain finds them (ADR 0017). It decides nothing about a message: it finds whose number it is, and keeps the order.
package writer

import (
	"context"
	"log/slog"
	"math/rand/v2"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"
	"uuid"

	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
)

// Lane is one topic with its own reader, so a flood in one never holds up the other. Statuses and messages need no order
// between them: a status only ever moves a sent message forward. A service that applies statuses itself would read the
// statuses' topic in a group of its own, and this writer then runs without that lane (WRITER_LANES).
type Lane struct {
	Name         string
	Topic        string
	Group        string
	OnlyStatuses bool
}

var Lanes = []Lane{
	{Name: "messages", Topic: deliveries.Topic, Group: "message-writer"},
	{Name: "statuses", Topic: deliveries.StatusesTopic, Group: "message-writer-statuses", OnlyStatuses: true},
}

// Route is where a key's deliveries go.
type Route struct{ Workspace, Number uuid.UUID }

// Row is one record for one workspace.
type Row struct {
	ID    uuid.UUID
	Route Route
	At    time.Time
	Value []byte

	item *item
}

// What became of a row. Refused: the number isn't that workspace's, isn't connected any more, or receives through its
// seller's own Meta app.
const (
	Stored   = "stored"
	Repeated = "repeated"
	Refused  = "refused"
)

// Shard is one database (ADR 0015).
type Shard interface {
	Numbers(ctx context.Context, ids []string) (map[string]Route, error)
	Accounts(ctx context.Context, ids []string) (map[string][]Route, error)
	// Store keeps all rows or none, and says what became of each.
	Store(ctx context.Context, rows []Row, onlyStatuses bool) ([]string, error)
}

type Config struct {
	Batch    int           // records
	Bytes    int           // of payload in one statement
	Remember time.Duration // where a number's deliveries go
	Grace    time.Duration // for the batch in hand, when asked to stop
}

type Writer struct {
	cfg     Config
	lane    Lane
	reader  *kgo.Client
	publish func(context.Context, *kgo.Record) error
	shards  []Shard
	log     *slog.Logger
	routes  routes

	// tests stop the process here: the rows are in the database, the offsets aren't committed
	beforeCommit func()
}

type item struct {
	record *kgo.Record
	deliveries.Delivery
}

func New(cfg Config, lane Lane, reader *kgo.Client, publish func(context.Context, *kgo.Record) error, shards []Shard, log *slog.Logger) *Writer {
	return &Writer{cfg: cfg, lane: lane, reader: reader, publish: publish, shards: shards, log: log.With("lane", lane.Name),
		routes: routes{of: map[string]remembered{}, keep: cfg.Remember}, beforeCommit: func() {}}
}

// Run reads until ctx ends. One batch at a time: a partition's records are stored in their order, and a batch's offsets
// are committed only when all of it is stored, so a later one never overtakes it, whoever reads the partition next.
func (w *Writer) Run(ctx context.Context) error {
	work, stop := context.WithCancel(context.WithoutCancel(ctx))
	defer stop()
	defer context.AfterFunc(ctx, func() { time.AfterFunc(w.cfg.Grace, stop) })()

	for ctx.Err() == nil {
		fetches := w.reader.PollRecords(ctx, w.cfg.Batch)
		if fetches.IsClientClosed() {
			return nil
		}
		fetches.EachError(func(_ string, _ int32, err error) {
			if ctx.Err() == nil {
				w.trouble("redpanda", err)
			}
		})
		records := fetches.Records()
		if len(records) == 0 {
			w.reader.AllowRebalance()
			if fetches.Err() != nil {
				sleep(ctx, time.Second)
			}
			continue
		}
		if err := w.handle(work, records); err != nil {
			return nil // asked to stop while the database or Redpanda was away: the next reader starts with this batch
		}
		w.beforeCommit()
		if err := w.reader.CommitRecords(work, records...); err != nil {
			w.trouble("commit", err) // the rows are stored; read again, they are repeats
		}
		w.reader.AllowRebalance()
		fetches.EachPartition(func(p kgo.FetchTopicPartition) {
			if n := len(p.Records); n > 0 {
				lag.WithLabelValues(w.lane.Name, strconv.Itoa(int(p.Partition))).Set(float64(max(0, p.HighWatermark-p.Records[n-1].Offset-1)))
			}
		})
	}
	return nil
}

// Released forgets the lag of partitions that another writer reads now.
func Released(lane Lane) func(context.Context, *kgo.Client, map[string][]int32) {
	return func(_ context.Context, _ *kgo.Client, gone map[string][]int32) {
		for _, partitions := range gone {
			for _, p := range partitions {
				lag.DeleteLabelValues(lane.Name, strconv.Itoa(int(p)))
			}
		}
	}
}

// handle stores a batch, or puts away what can't be stored. It fails only when ctx ends first.
func (w *Writer) handle(ctx context.Context, records []*kgo.Record) error {
	batch.WithLabelValues(w.lane.Name).Observe(float64(len(records)))
	items := make([]*item, 0, len(records))
	for _, r := range records {
		d, err := deliveries.Read(r)
		if err != nil {
			if err := w.bury(ctx, r, err.Error()); err != nil {
				return err
			}
			continue
		}
		items = append(items, &item{r, d})
	}
	refused, err := w.pass(ctx, items, false)
	if err != nil {
		return err
	}
	if len(refused) == 0 {
		return nil
	}
	// connected, moved or disconnected since it was looked up: ask again, once
	for _, it := range refused {
		delete(w.routes.of, it.Key)
	}
	refused, err = w.pass(ctx, refused, true)
	for range refused {
		w.count("refused", 1)
	}
	return err
}

// pass routes and stores the items and gives back those whose number refused them. Once a key is refused, its later
// records are given back too: stored now, they would overtake the one that was refused. The last pass asks the database
// about each: nobody asks again for a record that is only held back, and it was acknowledged.
func (w *Writer) pass(ctx context.Context, items []*item, last bool) ([]*item, error) {
	found, err := w.find(ctx, items)
	if err != nil {
		return nil, err
	}
	perShard := make([][]Row, len(w.shards))
	for _, it := range items {
		targets := found[it.Key]
		if len(targets) == 0 {
			w.count("unknown", 1)
			continue
		}
		for _, t := range targets {
			id := it.ID
			if strings.HasPrefix(it.Key, deliveries.Account) {
				id = deliveries.ForWorkspace(id, t.Workspace)
			}
			perShard[t.shard] = append(perShard[t.shard], Row{ID: id, Route: t.Route, At: it.At, Value: it.Value, item: it})
		}
	}
	refusedKeys := map[string]bool{}
	var refused []*item
	refuse := func(it *item) {
		refusedKeys[it.Key] = true
		if !slices.Contains(refused, it) {
			refused = append(refused, it)
		}
	}
	holdBack := func(r Row) bool {
		if last || !refusedKeys[r.item.Key] {
			return false
		}
		refuse(r.item)
		return true
	}
	for i, rows := range perShard {
		for len(rows) > 0 {
			n, size := 0, 0
			for ; n < min(len(rows), w.cfg.Batch) && (size == 0 || size+len(rows[n].Value) <= w.cfg.Bytes); n++ {
				size += len(rows[n].Value)
			}
			if err := w.store(ctx, w.shards[i], rows[:n], holdBack, refuse); err != nil {
				return nil, err
			}
			rows = rows[n:]
		}
	}
	return refused, nil
}

// store keeps the rows in their order. A row the database can't take is found by halving, and put away.
func (w *Writer) store(ctx context.Context, shard Shard, rows []Row, holdBack func(Row) bool, refuse func(*item)) error {
	if rows = slices.DeleteFunc(rows, holdBack); len(rows) == 0 {
		return nil
	}
	started := time.Now()
	var outcomes []string
	var badRecord error
	err := w.retry(ctx, "postgres", func(ctx context.Context) error {
		var err error
		if outcomes, err = shard.Store(ctx, rows, w.lane.OnlyStatuses); recordsFault(err) {
			badRecord, err = err, nil
		}
		return err
	})
	if err != nil {
		return err
	}
	if badRecord != nil {
		if len(rows) == 1 {
			return w.bury(ctx, rows[0].item.record, reason(badRecord))
		}
		half := len(rows) / 2
		if err := w.store(ctx, shard, rows[:half], holdBack, refuse); err != nil {
			return err
		}
		return w.store(ctx, shard, rows[half:], holdBack, refuse)
	}
	storeSeconds.WithLabelValues(w.lane.Name).Observe(time.Since(started).Seconds())
	stored, repeated := 0, 0
	for i, outcome := range outcomes {
		switch outcome {
		case Stored:
			stored++
			waited.WithLabelValues(w.lane.Name).Observe(time.Since(rows[i].At).Seconds())
		case Repeated:
			repeated++
		default:
			refuse(rows[i].item)
		}
	}
	w.count("stored", stored)
	w.count("repeated", repeated)
	return nil
}

// bury puts a record that can't be stored into the topic's .dead, with the reason and where it was.
func (w *Writer) bury(ctx context.Context, r *kgo.Record, why string) error {
	dead := &kgo.Record{Topic: w.lane.Topic + deliveries.DeadSuffix, Key: r.Key, Value: r.Value, Headers: append(slices.Clone(r.Headers),
		kgo.RecordHeader{Key: "reason", Value: []byte(why)},
		kgo.RecordHeader{Key: "from", Value: []byte(strconv.Itoa(int(r.Partition)) + ":" + strconv.FormatInt(r.Offset, 10))})}
	if err := w.retry(ctx, "redpanda", func(ctx context.Context) error { return w.publish(ctx, dead) }); err != nil {
		return err
	}
	w.count("dead", 1)
	w.log.Warn("a record can't be stored and is in .dead", "reason", why, "partition", r.Partition, "offset", r.Offset)
	return nil
}

// retry tries until it works or ctx ends, slower and slower up to once in five seconds.
func (w *Writer) retry(ctx context.Context, what string, try func(context.Context) error) error {
	pause := 100 * time.Millisecond
	for {
		once, cancel := context.WithTimeout(ctx, 20*time.Second)
		err := try(once)
		cancel()
		if err == nil {
			return nil
		}
		if ctx.Err() != nil {
			return ctx.Err()
		}
		w.trouble(what, err)
		if sleep(ctx, pause/2+rand.N(pause/2)); ctx.Err() != nil {
			return ctx.Err()
		}
		pause = min(2*pause, 5*time.Second)
	}
}

func sleep(ctx context.Context, d time.Duration) {
	select {
	case <-ctx.Done():
	case <-time.After(d):
	}
}

func (w *Writer) count(outcome string, n int) {
	if n > 0 {
		handled.WithLabelValues(w.lane.Name, outcome).Add(float64(n))
	}
}

func (w *Writer) trouble(what string, err error) {
	troubles.WithLabelValues(w.lane.Name, what).Inc()
	w.log.Warn("trying again", "what", what, "reason", reason(err))
}

type target struct {
	Route
	shard int
}

type remembered struct {
	targets []target
	until   time.Time
}

// routes remembers where a number's deliveries go, for a few seconds. It never remembers that a number is unknown (one
// connected a moment ago gets its next message), and what it remembers is checked again by the insert (one that was
// disconnected or moved stops at once).
type routes struct {
	of   map[string]remembered
	keep time.Duration
}

const mostRoutes = 100_000

// find looks up all the keys of a batch, with one query per kind and shard. A number is on one shard, an account can be
// on several (WebhookRouter::onTrikApp and byWaba).
func (w *Writer) find(ctx context.Context, items []*item) (map[string][]target, error) {
	found := map[string][]target{}
	var numbers, accounts []string
	now := time.Now()
	for _, it := range items {
		if _, seen := found[it.Key]; seen {
			continue
		}
		found[it.Key] = nil
		if r, ok := w.routes.of[it.Key]; ok && now.Before(r.until) {
			found[it.Key] = r.targets
			continue
		}
		id, account := strings.CutPrefix(it.Key, deliveries.Account)
		switch {
		case len(it.Key) > 255 || strings.ContainsRune(it.Key, 0) || !utf8.ValidString(it.Key): // nobody's
		case account:
			accounts = append(accounts, id)
		default:
			numbers = append(numbers, id)
		}
	}
	for i, shard := range w.shards {
		if len(numbers) > 0 {
			var some map[string]Route
			if err := w.retry(ctx, "postgres", func(ctx context.Context) (err error) { some, err = shard.Numbers(ctx, numbers); return err }); err != nil {
				return nil, err
			}
			for id, r := range some {
				found[id] = []target{{r, i}}
			}
			numbers = slices.DeleteFunc(numbers, func(id string) bool { _, ok := some[id]; return ok })
		}
		if len(accounts) > 0 {
			var some map[string][]Route
			if err := w.retry(ctx, "postgres", func(ctx context.Context) (err error) { some, err = shard.Accounts(ctx, accounts); return err }); err != nil {
				return nil, err
			}
			for id, all := range some {
				for _, r := range all {
					found[deliveries.Account+id] = append(found[deliveries.Account+id], target{r, i})
				}
			}
		}
	}
	if len(w.routes.of) > mostRoutes {
		clear(w.routes.of)
	}
	for key, targets := range found {
		if len(targets) > 0 {
			if r, ok := w.routes.of[key]; !ok || !now.Before(r.until) {
				w.routes.of[key] = remembered{targets, now.Add(w.routes.keep)}
			}
		}
	}
	return found, nil
}
