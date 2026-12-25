package platform

import (
	"context"
	"fmt"
	"strings"
	"time"

	"github.com/jackc/pgx/v5/pgxpool"
	"github.com/twmb/franz-go/pkg/kerr"
	"github.com/twmb/franz-go/pkg/kgo"
	"github.com/twmb/franz-go/pkg/kmsg"
	"github.com/twmb/franz-go/pkg/sasl/scram"
)

// Brokers reads where Redpanda is and, when this service has a user there, its name and password. The answer is one string,
// for Producer and Consumer only: it holds the password, so never log it.
func (e *Env) Brokers() string {
	brokers, user := e.Required("REDPANDA_BROKERS"), e.Str("REDPANDA_USERNAME", "")
	if user == "" {
		return brokers
	}
	return user + ":" + e.Required("REDPANDA_PASSWORD") + "@" + brokers
}

func at(brokers string) []kgo.Opt {
	i := strings.LastIndex(brokers, "@")
	opts := []kgo.Opt{kgo.SeedBrokers(strings.Split(brokers[i+1:], ",")...)}
	if i >= 0 {
		user, password, _ := strings.Cut(brokers[:i], ":")
		opts = append(opts, kgo.SASL(scram.Auth{User: user, Pass: password}.AsSha512Mechanism())) // never the password itself on the wire
	}
	return opts
}

// Producer writes durably: acks from every replica, idempotent (franz-go's defaults), and gives up after timeout, so a
// caller can answer "try again" instead of holding a request.
func Producer(brokers string, timeout time.Duration, more ...kgo.Opt) (*kgo.Client, error) {
	return kgo.NewClient(append(append(at(brokers),
		kgo.RequiredAcks(kgo.AllISRAcks()),
		kgo.RecordDeliveryTimeout(timeout),
	), more...)...)
}

// Consumer reads topics as one member of a group. Offsets are never committed by themselves: commit after the work is
// stored. A rebalance waits for the batch in hand, so call AllowRebalance after each one.
func Consumer(brokers, group string, topics []string, more ...kgo.Opt) (*kgo.Client, error) {
	return kgo.NewClient(append(append(at(brokers),
		kgo.ConsumerGroup(group),
		kgo.ConsumeTopics(topics...),
		kgo.ConsumeResetOffset(kgo.NewOffset().AtStart()),
		kgo.DisableAutoCommit(),
		kgo.BlockRebalanceOnPoll(),
	), more...)...)
}

// Topics checks that Redpanda answers and has these topics.
func Topics(client *kgo.Client, names ...string) Check {
	return func(ctx context.Context) error {
		ask := kmsg.NewPtrMetadataRequest()
		for _, name := range names {
			topic := kmsg.NewMetadataRequestTopic()
			topic.Topic = &name
			ask.Topics = append(ask.Topics, topic)
		}
		answer, err := ask.RequestWith(ctx, client)
		if err != nil {
			return err
		}
		for _, topic := range answer.Topics {
			if err := kerr.ErrorForCode(topic.ErrorCode); err != nil {
				return err
			}
		}
		return nil
	}
}

// Postgres opens a pool. The error never holds the address or the password.
func Postgres(ctx context.Context, url string, conns int32) (*pgxpool.Pool, error) {
	cfg, err := pgxpool.ParseConfig(url)
	if err != nil {
		return nil, fmt.Errorf("the database address can't be read")
	}
	cfg.MaxConns = conns
	return pgxpool.NewWithConfig(ctx, cfg)
}
