// Dispatcher sends the campaign batches Laravel has planned (ADR 0017, README.md).
package main

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"log/slog"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/prometheus/client_golang/prometheus"

	"trik.chat/services/internal/dispatch"
	"trik.chat/services/internal/laravel"
	"trik.chat/services/internal/platform"
)

// grace is what a call in hand may still take, and the time to store its outcome: give the container 30 seconds to stop.
const grace = dispatch.CallTimeout + 5*time.Second

func main() {
	log := platform.Logger("dispatcher")
	ctx, stop := platform.Signals()
	defer stop()
	if err := run(ctx, log); err != nil {
		log.Error("stopped", "err", err)
		os.Exit(1)
	}
	log.Info("stopped")
}

func run(ctx context.Context, log *slog.Logger) error {
	env := &platform.Env{}
	addr := env.Str("OPS_ADDR", ":9100")
	brokers := env.Required("REDPANDA_BROKERS")
	topic, group := env.Str("SENDS_TOPIC", "trik.whatsapp.sends"), env.Str("SENDS_GROUP", "trik-dispatcher")
	databases := databases(env)
	conns := env.Int("DATABASE_CONNS", 10, 4, 100)
	key, previous := env.Required("APP_KEY"), env.Str("APP_PREVIOUS_KEYS", "")
	graph, version, d360 := env.Str("META_GRAPH_URL", "https://graph.facebook.com"), env.Str("META_GRAPH_VERSION", "v24.0"), env.Str("D360_BASE_URL", "https://waba-v2.360dialog.io")
	calls := env.Int("MAX_CALLS", 2000, 10, 20000)
	buffer := env.Int("MAX_BUFFER_MB", 64, 1, 1024)
	timeout := env.Duration("CALL_TIMEOUT", dispatch.CallTimeout)
	if err := env.Err(); err != nil {
		return err
	}
	if timeout > dispatch.CallTimeout {
		return errors.New("settings: CALL_TIMEOUT can't be more than 20s")
	}
	crypt, err := laravel.NewEncrypter(key, previous)
	if err != nil {
		return err
	}
	sender, err := dispatch.NewSender(graph, version, d360, 256, timeout)
	if err != nil {
		return err
	}

	id := make([]byte, 16) // this process, not this machine: after a restart it is another dispatcher
	_, _ = rand.Read(id)
	checks, stores := map[string]platform.Check{}, map[int]*dispatch.Store{}
	for shard, address := range databases {
		pool, err := platform.Postgres(ctx, address, int32(conns))
		if err != nil {
			return err
		}
		defer pool.Close()
		stores[shard] = dispatch.NewStore(pool, crypt, hex.EncodeToString(id))
		checks["database "+strconv.Itoa(shard)] = stores[shard].Ping
	}
	metrics := dispatch.NewMetrics(prometheus.DefaultRegisterer)
	engine := dispatch.NewEngine(stores, sender, calls, metrics, log)
	consumer, err := dispatch.NewConsumer(engine, brokers, group, topic, int64(buffer)<<20, metrics, log)
	if err != nil {
		return errors.New("REDPANDA_BROKERS can't be used")
	}
	checks["redpanda"] = consumer.Ping

	ctx, stop := context.WithCancel(ctx)
	defer stop()
	served := make(chan error, 1)
	go func() {
		srv := &http.Server{Addr: addr, Handler: platform.Ops(checks), ReadHeaderTimeout: 5 * time.Second}
		served <- platform.Serve(ctx, srv, time.Second)
		stop()
	}()
	log.Info("started", "ops", addr, "topic", topic, "databases", len(stores))
	consumer.Run(ctx)

	end, cancel := context.WithTimeout(context.Background(), grace)
	defer cancel()
	if lost := engine.Stop(end); lost > 0 {
		log.Error("outcomes were not stored: these sends are in doubt and are never sent again", "sends", lost)
	}
	consumer.Close()
	return <-served
}

var shardKey = regexp.MustCompile(`^DATABASE_URL_SHARD_(\d{1,4})$`)

// databases: DATABASE_URL is shard 1's; another shard's is DATABASE_URL_SHARD_<id> (ADR 0015).
func databases(env *platform.Env) map[int]string {
	out := map[int]string{1: env.Required("DATABASE_URL")}
	for _, pair := range os.Environ() {
		name, _, _ := strings.Cut(pair, "=")
		if m := shardKey.FindStringSubmatch(name); m != nil {
			if id, _ := strconv.Atoi(m[1]); env.Str(name, "") != "" {
				out[id] = env.Str(name, "")
			}
		}
	}
	return out
}
