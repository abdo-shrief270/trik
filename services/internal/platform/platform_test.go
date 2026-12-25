package platform

import (
	"context"
	"errors"
	"maps"
	"net"
	"net/http"
	"net/http/httptest"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/twmb/franz-go/pkg/kgo"
	"github.com/twmb/franz-go/pkg/sasl"
)

func TestEnvNamesEveryProblemAndNoValue(t *testing.T) {
	t.Setenv("SIZE", "s3cret-by-mistake")
	t.Setenv("WAIT", "-1s")
	e := &Env{}
	e.Required("MISSING")
	if got := e.Int("SIZE", 5, 1, 10); got != 5 {
		t.Fatalf("SIZE = %d", got)
	}
	e.Duration("WAIT", time.Second)
	err := e.Err()
	if err == nil {
		t.Fatal("no error")
	}
	for _, want := range []string{"MISSING", "SIZE", "WAIT"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("%q isn't named in %q", want, err)
		}
	}
	if strings.Contains(err.Error(), "s3cret") {
		t.Errorf("the value is in the error: %q", err)
	}
}

func TestTheTwoWaysToNameTheShards(t *testing.T) {
	t.Setenv("DATABASE_URLS", " postgres://one  postgres://two ")
	t.Setenv("DATABASE_URL", "postgres://one")
	t.Setenv("DATABASE_URL_SHARD_2", "postgres://two")
	t.Setenv("DATABASE_URL_SHARD_3", " ")
	t.Setenv("DATABASE_URL_SHARD_X", "postgres://no")
	e := &Env{}
	if got := e.ShardList(); !slices.Equal(got, []string{"postgres://one", "postgres://two"}) {
		t.Errorf("DATABASE_URLS: %v", got)
	}
	if got := e.Shards(); !maps.Equal(got, map[int]string{1: "postgres://one", 2: "postgres://two"}) {
		t.Errorf("DATABASE_URL and the others: %v", got)
	}
	if err := e.Err(); err != nil {
		t.Error(err)
	}
	t.Setenv("DATABASE_URLS", "")
	t.Setenv("DATABASE_URL", "")
	e = &Env{}
	e.ShardList()
	e.Shards()
	if err := e.Err(); err == nil || err.Error() != "settings: DATABASE_URLS is not set; DATABASE_URL is not set" {
		t.Errorf("without them: %v", err)
	}
}

func TestADeadRecordKeepsWhatItWas(t *testing.T) {
	r := &kgo.Record{Topic: "t", Key: []byte("k"), Value: []byte("v"), Headers: []kgo.RecordHeader{{Key: "id", Value: []byte("1")}}}
	d := DeadRecord("t", r, "too large", kgo.RecordHeader{Key: "from", Value: []byte("3:7")})
	var headers []string
	for _, h := range d.Headers {
		headers = append(headers, h.Key+"="+string(h.Value))
	}
	if d.Topic != "t.dead" || string(d.Key) != "k" || string(d.Value) != "v" || !slices.Equal(headers, []string{"id=1", "reason=too large", "from=3:7"}) || len(r.Headers) != 1 {
		t.Errorf("%s %s %s %v; the record itself: %v", d.Topic, d.Key, d.Value, headers, r.Headers)
	}
}

func TestBrokersCarryTheLogin(t *testing.T) {
	t.Setenv("REDPANDA_BROKERS", "one:9092,two:9092")
	if got := (&Env{}).Brokers(); got != "one:9092,two:9092" {
		t.Fatalf("without a user: %q", got)
	}
	t.Setenv("REDPANDA_USERNAME", "writer")
	e := &Env{}
	e.Brokers()
	if err := e.Err(); err == nil || !strings.Contains(err.Error(), "REDPANDA_PASSWORD") {
		t.Fatalf("a user without a password: %v", err)
	}
	t.Setenv("REDPANDA_PASSWORD", "p@ss:word")
	client, err := Producer((&Env{}).Brokers(), time.Second)
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	if seeds := client.OptValue(kgo.SeedBrokers).([]string); !slices.Equal(seeds, []string{"one:9092", "two:9092"}) {
		t.Fatalf("seeds: %v", seeds)
	}
	if logins := client.OptValue(kgo.SASL).([]sasl.Mechanism); len(logins) != 1 || logins[0].Name() != "SCRAM-SHA-512" {
		t.Fatalf("logins: %v", logins)
	}
}

func TestProbeAsksForReadiness(t *testing.T) {
	var broken atomic.Bool
	srv := httptest.NewServer(Ops(map[string]Check{"redpanda": func(context.Context) error {
		if broken.Load() {
			return errors.New("away")
		}
		return nil
	}}))
	defer srv.Close()
	_, port, _ := net.SplitHostPort(srv.Listener.Addr().String())
	if !ready(":" + port) {
		t.Error("ready, but the probe says no")
	}
	broken.Store(true)
	if ready(":" + port) {
		t.Error("not ready, but the probe says yes")
	}
	srv.Close()
	if ready(":" + port) {
		t.Error("nobody listens, but the probe says yes")
	}
}

func TestReadyzFailsWithoutSayingWhy(t *testing.T) {
	h := Ops(map[string]Check{"redpanda": func(context.Context) error { return errors.New("dial 10.0.0.9:9092") }})
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest(http.MethodGet, "/readyz", nil))
	if w.Code != http.StatusServiceUnavailable || strings.Contains(w.Body.String(), "10.0.0.9") {
		t.Fatalf("%d %q", w.Code, w.Body)
	}
}

func TestServeLetsARequestInHandFinish(t *testing.T) {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := l.Addr().String()
	l.Close()
	started := make(chan struct{})
	srv := &http.Server{Addr: addr, Handler: http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		close(started)
		time.Sleep(200 * time.Millisecond)
		w.WriteHeader(http.StatusNoContent)
	})}
	ctx, stop := context.WithCancel(context.Background())
	served, code := make(chan error, 1), make(chan int, 1)
	go func() { served <- Serve(ctx, srv, 2*time.Second) }()
	go func() {
		for range 50 {
			if r, err := http.Get("http://" + addr); err == nil {
				r.Body.Close()
				code <- r.StatusCode
				return
			}
			time.Sleep(10 * time.Millisecond)
		}
		code <- 0
	}()
	select {
	case <-started:
	case <-time.After(3 * time.Second):
		t.Fatal("the server never answered")
	}
	stop()
	if got := <-code; got != http.StatusNoContent {
		t.Fatalf("the request in hand got %d", got)
	}
	if err := <-served; err != nil {
		t.Fatal(err)
	}
}
