package main

import (
	"context"
	"log/slog"
	"net/http"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"trik.chat/services/internal/deliveries"
	"trik.chat/services/internal/platform"
	"trik.chat/services/internal/writer"
)

func main() {
	log := platform.Logger("message-writer")
	if err := run(log); err != nil {
		log.Error("stopped", "err", err)
		os.Exit(1)
	}
	log.Info("stopped")
}

func run(log *slog.Logger) error {
	env := &platform.Env{}
	ops := env.Str("OPS_ADDR", ":9100")
	brokers := env.Required("REDPANDA_BROKERS")
	urls := strings.Fields(env.Required("DATABASE_URLS"))
	wanted := strings.Split(env.Str("WRITER_LANES", "messages,statuses"), ",")
	cfg := writer.Config{
		Batch:    env.Int("WRITER_BATCH", 1000, 1, 10_000),
		Bytes:    4 << 20,
		Remember: env.Duration("WRITER_ROUTE_CACHE", 5*time.Second),
		Grace:    10 * time.Second,
	}
	wait := env.Duration("WRITER_WAIT", 25*time.Millisecond)
	var lanes []writer.Lane
	for _, name := range wanted {
		i := slices.IndexFunc(writer.Lanes, func(l writer.Lane) bool { return l.Name == strings.TrimSpace(name) })
		env.Check("WRITER_LANES", i >= 0, "takes messages and statuses, separated by commas")
		if i >= 0 && !slices.Contains(lanes, writer.Lanes[i]) {
			lanes = append(lanes, writer.Lanes[i])
		}
	}
	if err := env.Err(); err != nil {
		return err
	}

	ctx, stop := platform.Signals()
	defer stop()
	checks := map[string]platform.Check{}
	var shards []writer.Shard
	for i, url := range urls {
		pool, err := platform.Postgres(ctx, url, int32(2*len(lanes)))
		if err != nil {
			return err
		}
		defer pool.Close()
		shard := writer.Postgres{Pool: pool}
		shards = append(shards, shard)
		checks["postgres "+strconv.Itoa(i+1)] = shard.Ready
	}
	dead, err := writer.Publisher(brokers)
	if err != nil {
		return err
	}
	defer dead.Close()

	parts := []func(context.Context) error{}
	for _, lane := range lanes {
		reader, err := writer.Reader(brokers, lane, wait)
		if err != nil {
			return err
		}
		defer reader.CloseAllowingRebalance() // leaves the group: another writer goes on at once
		checks["redpanda "+lane.Name] = platform.Topics(reader, lane.Topic, lane.Topic+deliveries.DeadSuffix)
		parts = append(parts, writer.New(cfg, lane, reader, writer.Publish(dead), shards, log).Run)
	}
	health := &http.Server{Addr: ops, Handler: platform.Ops(checks), ReadHeaderTimeout: 5 * time.Second}
	parts = append(parts, func(ctx context.Context) error { return platform.Serve(ctx, health, 5*time.Second) })
	log.Info("started", "ops", ops, "databases", len(urls), "lanes", len(lanes))
	return platform.Run(ctx, parts...)
}
