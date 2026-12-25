package writer

import (
	"context"
	"time"

	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
	"trik.chat/services/internal/platform"
)

// Reader reads a lane. Redpanda answers when it has 64 KB or after wait: under load a batch fills by itself while the one
// before it is stored.
func Reader(brokers string, lane Lane, wait time.Duration) (*kgo.Client, error) {
	return platform.Consumer(brokers, lane.Group, []string{lane.Topic},
		kgo.ClientID("message-writer"),
		kgo.FetchMinBytes(64<<10),
		kgo.FetchMaxWait(wait),
		// compressed: what is in memory can be several times as much
		kgo.FetchMaxBytes(8<<20),
		kgo.FetchMaxPartitionBytes(2<<20),
		// a writer that was killed is missed after this (Redpanda takes no less than 6 s), and its partitions wait so
		// long; one that stops says so
		kgo.SessionTimeout(6*time.Second),
		kgo.HeartbeatInterval(1500*time.Millisecond),
		// one killed while the partitions are being shared out is waited for this long (60 s by default), by every
		// partition. A writer whose batch takes longer loses its partitions: what both store, they store once
		kgo.RebalanceTimeout(15*time.Second),
		kgo.OnPartitionsRevoked(Released(lane)),
		kgo.OnPartitionsLost(Released(lane)),
	)
}

// Publisher writes to the .dead topics.
func Publisher(brokers string) (*kgo.Client, error) {
	return platform.Producer(brokers, 10*time.Second, kgo.ClientID("message-writer"), kgo.ProducerBatchMaxBytes(deliveries.MaxRecord))
}

func Publish(client *kgo.Client) func(context.Context, *kgo.Record) error {
	return func(ctx context.Context, r *kgo.Record) error { return client.ProduceSync(ctx, r).FirstErr() }
}
