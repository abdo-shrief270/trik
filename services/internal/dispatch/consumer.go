package dispatch

import (
	"context"
	"errors"
	"log/slog"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	"github.com/twmb/franz-go/pkg/kerr"
	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/platform"
)

// Consumer feeds the engine from Redpanda. A record's offset is committed once its sends are settled and every record
// before it on the partition is too; until then another dispatcher may read it again, which sends nothing twice.
type Consumer struct {
	engine *Engine
	client *kgo.Client
	topic  string
	limit  int64
	m      *Metrics
	log    *slog.Logger

	mu    sync.Mutex
	parts map[int32]*partition
}

// partition is what this process holds of one partition, while it has it.
type partition struct {
	gone atomic.Bool

	mu       sync.Mutex
	open     []*entry // in order
	settled  *kgo.Record
	reported int64
	end      int64
}

type entry struct {
	record *kgo.Record
	done   bool
}

func (p *partition) add(r *kgo.Record) *entry {
	p.mu.Lock()
	defer p.mu.Unlock()
	e := &entry{record: r}
	p.open = append(p.open, e)
	return e
}

func (p *partition) finish(e *entry) {
	p.mu.Lock()
	defer p.mu.Unlock()
	e.done = true
	for len(p.open) > 0 && p.open[0].done {
		p.settled = p.open[0].record
		p.open[0] = nil
		p.open = p.open[1:]
	}
}

// NewConsumer joins the group. limit: records in memory, in bytes; above it nothing more is read.
func NewConsumer(engine *Engine, brokers, group, topic string, limit int64, m *Metrics, log *slog.Logger) (*Consumer, error) {
	c := &Consumer{engine: engine, topic: topic, limit: limit, m: m, log: log, parts: map[int32]*partition{}}
	lost := func(ctx context.Context, revoked map[string][]int32, commit bool) {
		if commit {
			c.commit(ctx)
		}
		c.mu.Lock()
		defer c.mu.Unlock()
		for _, id := range revoked[topic] {
			if p := c.parts[id]; p != nil {
				p.gone.Store(true) // the next dispatcher has these records: nothing more is begun here
				delete(c.parts, id)
				m.lag.DeleteLabelValues(strconv.Itoa(int(id)))
			}
		}
	}
	client, err := platform.Consumer(brokers, group, []string{topic},
		kgo.OnPartitionsRevoked(func(ctx context.Context, _ *kgo.Client, r map[string][]int32) { lost(ctx, r, true) }),
		kgo.OnPartitionsLost(func(ctx context.Context, _ *kgo.Client, r map[string][]int32) { lost(ctx, r, false) }),
		// cooperative: only the partitions that move stop
		kgo.Balancers(kgo.CooperativeStickyBalancer()),
		kgo.FetchMaxBytes(16<<20), kgo.FetchMaxPartitionBytes(4<<20), kgo.FetchMaxWait(500*time.Millisecond),
		kgo.ProducerBatchMaxBytes(8<<20), // the .dead topic takes whatever the topic took (services/topics.sh)
		kgo.SessionTimeout(10*time.Second), kgo.HeartbeatInterval(2*time.Second),
	)
	c.client = client
	return c, err
}

func (c *Consumer) Ping(ctx context.Context) error { return c.client.Ping(ctx) }

// Run reads until ctx ends.
func (c *Consumer) Run(ctx context.Context) {
	go func() {
		t := time.NewTicker(time.Second)
		defer t.Stop()
		for {
			select {
			case <-t.C:
				c.commit(ctx)
			case <-ctx.Done():
				return
			}
		}
	}()
	for ctx.Err() == nil {
		if c.engine.Buffered() > c.limit {
			sleep(ctx, 20*time.Millisecond)
			continue
		}
		fetches := c.client.PollRecords(ctx, 200)
		fetches.EachError(func(_ string, partition int32, err error) {
			if ctx.Err() == nil {
				c.log.Error("reading failed", "partition", partition, "err", reasonOf(err))
				sleep(ctx, time.Second)
			}
		})
		fetches.EachPartition(func(f kgo.FetchTopicPartition) {
			if len(f.Records) == 0 {
				return
			}
			c.mu.Lock()
			p := c.parts[f.Partition]
			if p == nil {
				p = &partition{}
				c.parts[f.Partition] = p
			}
			c.mu.Unlock()
			p.mu.Lock()
			p.end = f.HighWatermark
			p.mu.Unlock()
			for _, r := range f.Records {
				c.take(p, r)
			}
		})
		c.client.AllowRebalance()
	}
}

func (c *Consumer) take(p *partition, r *kgo.Record) {
	e := p.add(r)
	b, err := ParseBatch(r.Value)
	if err == nil {
		b.gone = p.gone.Load
		b.done = func() { p.finish(e) }
		err = c.engine.Submit(b)
	}
	if err == nil {
		c.m.records.WithLabelValues("taken").Inc()
		return
	}
	c.m.records.WithLabelValues("dead").Inc()
	c.log.Error("a record can't be handled", "partition", r.Partition, "offset", r.Offset, "reason", err.Error())
	go c.bury(p, e, err.Error())
}

// bury puts a record on the .dead topic; its partition goes on meanwhile, but isn't committed past it before that.
func (c *Consumer) bury(p *partition, e *entry, reason string) {
	dead := &kgo.Record{Topic: c.topic + ".dead", Key: e.record.Key, Value: e.record.Value, Headers: []kgo.RecordHeader{
		{Key: "reason", Value: []byte(reason)}, {Key: "partition", Value: []byte(strconv.Itoa(int(e.record.Partition)))}, {Key: "offset", Value: []byte(strconv.FormatInt(e.record.Offset, 10))},
	}}
	for delay := time.Second; ; delay = min(2*delay, time.Minute) {
		err := c.client.ProduceSync(c.engine.running, dead).FirstErr()
		if err == nil {
			p.finish(e)
			return
		}
		if c.engine.stopping() {
			return
		}
		c.log.Error("the .dead topic can't be written", "err", reasonOf(err))
		if !c.engine.pause(delay) {
			return
		}
	}
}

func (c *Consumer) commit(ctx context.Context) {
	c.mu.Lock()
	var records []*kgo.Record
	for id, p := range c.parts {
		p.mu.Lock()
		if p.settled != nil && p.settled.Offset+1 > p.reported {
			records = append(records, p.settled)
		}
		next := p.end
		if len(p.open) > 0 {
			next = p.open[0].record.Offset
		} else if p.settled != nil {
			next = p.settled.Offset + 1
		}
		c.m.lag.WithLabelValues(strconv.Itoa(int(id))).Set(float64(max(0, p.end-next)))
		p.mu.Unlock()
	}
	c.mu.Unlock()
	if len(records) == 0 {
		return
	}
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	if err := c.client.CommitRecords(ctx, records...); err != nil {
		if ctx.Err() == nil {
			c.log.Warn("offsets were not committed", "err", reasonOf(err))
		}
		return
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	for _, r := range records {
		if p := c.parts[r.Partition]; p != nil {
			p.mu.Lock()
			p.reported = max(p.reported, r.Offset+1)
			p.mu.Unlock()
		}
	}
}

// Close commits what the engine finished while stopping, and leaves the group.
func (c *Consumer) Close() {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	c.commit(ctx)
	c.client.AllowRebalance()
	c.client.CloseAllowingRebalance()
}

func sleep(ctx context.Context, d time.Duration) {
	select {
	case <-time.After(d):
	case <-ctx.Done():
	}
}

// reasonOf names a Kafka error; anything else may hold an address.
func reasonOf(err error) string {
	var k *kerr.Error
	if errors.As(err, &k) {
		return k.Message
	}
	if errors.Is(err, context.DeadlineExceeded) || errors.Is(err, context.Canceled) {
		return "timeout"
	}
	return "Redpanda can't be reached"
}
