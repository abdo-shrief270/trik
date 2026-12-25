package main

import (
	"context"
	"log/slog"
	"net/http"
	"os"
	"time"

	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
	"trik.chat/services/internal/intake"
	"trik.chat/services/internal/platform"
)

func main() {
	log := platform.Logger("webhook-intake")
	if err := run(log); err != nil {
		log.Error("stopped", "err", err)
		os.Exit(1)
	}
	log.Info("stopped")
}

func run(log *slog.Logger) error {
	env := &platform.Env{}
	addr := env.Str("HTTP_ADDR", ":8080")
	ops := env.Str("OPS_ADDR", ":9100")
	brokers := env.Required("REDPANDA_BROKERS")
	secret := env.Required("META_APP_SECRET")
	proxies, ok := intake.ParseProxies(env.Str("TRUSTED_PROXIES", "127.0.0.1,::1"))
	memory := env.Int("INTAKE_MEMORY_MB", 64, 16, 4096)
	wait := env.Duration("INTAKE_WAIT", 5*time.Second)
	linger := env.Duration("INTAKE_LINGER", 5*time.Millisecond)
	env.Check("TRUSTED_PROXIES", ok, "must be addresses or networks, separated by commas")
	if err := env.Err(); err != nil {
		return err
	}

	producer, err := platform.Producer(brokers, wait,
		kgo.ClientID("webhook-intake"),
		kgo.ProducerLinger(linger),
		kgo.ProducerBatchMaxBytes(deliveries.MaxRecord),
		kgo.MaxBufferedRecords(100_000),
		kgo.MaxBufferedBytes(memory<<20),
	)
	if err != nil {
		return err
	}
	defer producer.Close()

	handler := intake.New(intake.Config{Secret: []byte(secret), Proxies: proxies, Memory: int64(memory) << 20, Wait: wait}, producer, log)
	server := &http.Server{
		Addr: addr, Handler: handler, MaxHeaderBytes: 16 << 10,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		WriteTimeout:      15*time.Second + wait + 5*time.Second,
		IdleTimeout:       3 * time.Minute,                                         // longer than the edge keeps one: it never sends into a closing connection
		ErrorLog:          slog.NewLogLogger(slog.DiscardHandler, slog.LevelError), // it names strangers' addresses
	}
	health := &http.Server{Addr: ops, ReadHeaderTimeout: 5 * time.Second, Handler: platform.Ops(map[string]platform.Check{
		"redpanda": platform.Topics(producer, deliveries.Topic, deliveries.StatusesTopic),
	})}

	ctx, stop := platform.Signals()
	defer stop()
	log.Info("started", "http", addr, "ops", ops)
	return platform.Run(ctx,
		// requests in hand get their answer: each waits for Redpanda for at most `wait`
		func(ctx context.Context) error { return platform.Serve(ctx, server, wait+10*time.Second) },
		func(ctx context.Context) error { return platform.Serve(ctx, health, 5*time.Second) },
	)
}
