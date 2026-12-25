//go:build integration

package writer

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"math/rand/v2"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"
	"uuid"

	"github.com/jackc/pgx/v5/pgxpool"
	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
	"trik.chat/services/internal/intake"
	"trik.chat/services/internal/platform"
)

// The receiving path against a real Redpanda and a real PostgreSQL with Laravel's own migrations (services/test/receiving.sh
// sets them up). Everything is killed here with SIGKILL, never asked to stop.
var (
	brokers   = os.Getenv("TEST_BROKERS")
	urls      = strings.Fields(os.Getenv("TEST_INGEST_URLS")) // as trik_ingest, one per shard
	ownerURLs = strings.Fields(os.Getenv("TEST_OWNER_URLS"))  // the same databases as their owner
	container = os.Getenv("TEST_REDPANDA_CONTAINER")
)

const secret = "test-app-secret"

func TestMain(m *testing.M) {
	if batches := os.Getenv("TEST_WRITER"); batches != "" {
		asWriter(batches)
	}
	if brokers == "" || len(urls) != 2 || len(ownerURLs) != 2 || container == "" {
		fmt.Fprintln(os.Stderr, "set TEST_BROKERS, TEST_INGEST_URLS, TEST_OWNER_URLS and TEST_REDPANDA_CONTAINER: services/test/receiving.sh does")
		os.Exit(1)
	}
	os.Exit(m.Run())
}

// asWriter is the writer as a process of its own. With "kill:n" it dies when its nth batch is in the database and its
// offsets are not committed; with "early:n" just before its nth insert, when nothing may be committed yet.
func asWriter(how string) {
	ctx, stop := platform.Signals()
	defer stop()
	kill, early := 0, 0
	fmt.Sscanf(how, "kill:%d", &kill)
	fmt.Sscanf(how, "early:%d", &early)
	var done, inserts atomic.Int64
	err := runWriter(ctx, urls, func(w *Writer) {
		w.cfg.Batch = 7                   // many small batches: many moments to die at
		w.shards = slices.Clone(w.shards) // the lanes share them
		for i, shard := range w.shards {
			w.shards[i] = dying{shard, func() {
				if n := inserts.Add(1); early > 0 && n == int64(early) {
					die()
				}
			}}
		}
		w.beforeCommit = func() {
			if n := done.Add(1); kill > 0 && n == int64(kill) {
				die()
			}
		}
	})
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	os.Exit(0)
}

func die() {
	syscall.Kill(os.Getpid(), syscall.SIGKILL)
	select {}
}

type dying struct {
	Shard
	beforeInsert func()
}

func (d dying) Store(ctx context.Context, rows []Row, onlyStatuses bool) ([]string, error) {
	d.beforeInsert()
	return d.Shard.Store(ctx, rows, onlyStatuses)
}

func runWriter(ctx context.Context, urls []string, change func(*Writer)) error {
	var shards []Shard
	for _, url := range urls {
		pool, err := platform.Postgres(ctx, url, 4)
		if err != nil {
			return err
		}
		defer pool.Close()
		shards = append(shards, Postgres{pool})
	}
	dead, err := Publisher(brokers)
	if err != nil {
		return err
	}
	defer dead.Close()
	var parts []func(context.Context) error
	for _, lane := range Lanes {
		reader, err := Reader(brokers, lane, 25*time.Millisecond)
		if err != nil {
			return err
		}
		defer reader.CloseAllowingRebalance()
		w := New(Config{Batch: 1000, Bytes: 4 << 20, Remember: 5 * time.Second, Grace: 5 * time.Second}, lane, reader, Publish(dead), shards, slog.New(slog.NewTextHandler(os.Stderr, nil)))
		if change != nil {
			change(w)
		}
		parts = append(parts, w.Run)
	}
	return platform.Run(ctx, parts...)
}

type process struct {
	*exec.Cmd
	ended chan struct{}
}

func startWriter(t *testing.T, how string) *process {
	t.Helper()
	cmd := exec.Command(os.Args[0])
	cmd.Env = append(os.Environ(), "TEST_WRITER="+how)
	cmd.Stderr = os.Stderr
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	p := &process{cmd, make(chan struct{})}
	go func() { cmd.Wait(); close(p.ended) }()
	t.Cleanup(p.kill)
	return p
}

func (p *process) kill() {
	p.Process.Kill()
	<-p.ended
}

// inProcess runs a writer in the test itself, until the test ends.
func inProcess(t *testing.T, urls []string) {
	t.Helper()
	ctx, stop := context.WithCancel(context.Background())
	ended := make(chan error, 1)
	go func() { ended <- runWriter(ctx, urls, nil) }()
	t.Cleanup(func() {
		stop()
		if err := <-ended; err != nil {
			t.Error(err)
		}
	})
}

// world is a set of workspaces and numbers nobody else uses.
type world struct {
	t      *testing.T
	owners []*pgxpool.Pool
	url    string
}

func newWorld(t *testing.T) *world {
	w := &world{t: t}
	for _, url := range ownerURLs {
		pool, err := pgxpool.New(t.Context(), url)
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(pool.Close)
		w.owners = append(w.owners, pool)
	}
	producer, err := platform.Producer(brokers, 3*time.Second, kgo.ProducerLinger(5*time.Millisecond), kgo.ProducerBatchMaxBytes(deliveries.MaxRecord))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(producer.Close)
	server := httptest.NewServer(intake.New(intake.Config{Secret: []byte(secret), Memory: 64 << 20, Wait: 3 * time.Second}, producer, slog.New(slog.NewTextHandler(os.Stderr, nil))))
	t.Cleanup(server.Close)
	w.url = server.URL + intake.Path
	return w
}

func (w *world) exec(shard int, sql string, args ...any) {
	w.t.Helper()
	if _, err := w.owners[shard].Exec(context.Background(), sql, args...); err != nil {
		w.t.Fatal(err)
	}
}

func (w *world) workspace(shard int) uuid.UUID {
	w.t.Helper()
	id := uuid.NewV7()
	w.exec(shard, `insert into workspaces_organizations (id, name) values ($1, 'Go')`, id.String())
	w.exec(shard, `insert into workspaces (id, organization_id, name, slug) values ($1, $1, 'Go', $2)`, id.String(), "go-"+id.String())
	return id
}

func (w *world) number(shard int, workspace uuid.UUID, external, waba string) {
	w.t.Helper()
	w.exec(shard, `insert into whatsapp_numbers (id, workspace_id, provider, external_id, waba_id, credentials, created_at) values ($1, $2, 'meta_cloud', $3, $4, '', now() - interval '1 day')`,
		uuid.NewV7().String(), workspace.String(), external, waba)
}

// post sends as Meta does and gives the answer, 0 for none.
func (w *world) post(body string) int {
	mac := hmac.New(sha256.New, []byte(secret))
	io.WriteString(mac, body)
	r, _ := http.NewRequest(http.MethodPost, w.url, strings.NewReader(body))
	r.Header.Set("X-Hub-Signature-256", "sha256="+hex.EncodeToString(mac.Sum(nil)))
	answer, err := http.DefaultClient.Do(r)
	if err != nil {
		return 0
	}
	io.Copy(io.Discard, answer.Body)
	answer.Body.Close()
	return answer.StatusCode
}

func says(number, customer, words string) string {
	return `{"object":"whatsapp_business_account","entry":[{"id":"1","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"` + number +
		`"},"messages":[{"from":"` + customer + `","type":"text","text":{"body":"` + words + `"}}]}}]}]}`
}

const fromAndText = `payload #>> '{entry,0,changes,0,value,messages,0,from}', payload #>> '{entry,0,changes,0,value,messages,0,text,body}'`

// rows gives each customer's words of these workspaces, in the order the drain takes them.
func (w *world) rows(workspaces ...uuid.UUID) map[string][]string {
	w.t.Helper()
	ids := make([]string, len(workspaces))
	for i, id := range workspaces {
		ids[i] = id.String()
	}
	all := map[string][]string{}
	for _, owner := range w.owners {
		found, err := owner.Query(context.Background(), `select `+fromAndText+` from whatsapp_webhook_events where workspace_id = any($1::text[]::uuid[]) and payload::text like '%"from"%' order by created_at, id`, ids)
		if err != nil {
			w.t.Fatal(err)
		}
		for found.Next() {
			var from, text string
			if err := found.Scan(&from, &text); err != nil {
				w.t.Fatal(err)
			}
			all[from] = append(all[from], text)
		}
		if err := found.Err(); err != nil {
			w.t.Fatal(err)
		}
	}
	return all
}

func (w *world) count(workspace uuid.UUID) (n int) {
	for _, owner := range w.owners {
		var some int
		if err := owner.QueryRow(context.Background(), `select count(*) from whatsapp_webhook_events where workspace_id = $1`, workspace.String()).Scan(&some); err != nil {
			w.t.Fatal(err)
		}
		n += some
	}
	return n
}

func until(t *testing.T, what string, limit time.Duration, ok func() bool) {
	t.Helper()
	for end := time.Now().Add(limit); !ok(); time.Sleep(50 * time.Millisecond) {
		if time.Now().After(end) {
			t.Fatalf("not in %s: %s", limit, what)
		}
	}
}

func unique(prefix string) string { return prefix + uuid.New().String()[:13] }

func TestEachDeliveryReachesItsWorkspaceOnItsShard(t *testing.T) {
	w := newWorld(t)
	a, b, c := w.workspace(0), w.workspace(0), w.workspace(1)
	na, nb, nc, waba := unique("a-"), unique("b-"), unique("c-"), fmt.Sprint(rand.Int64N(1e15)+1e15)
	w.number(0, a, na, waba)
	w.number(0, b, nb, waba)
	w.number(1, c, nc, waba)
	inProcess(t, urls)

	one := strings.TrimSuffix(strings.TrimPrefix(says(nb, "2", "ب"), `{"object":"whatsapp_business_account","entry":[`), `]}`)
	if got := w.post(strings.Replace(says(na, "1", "one"), `"entry":[`, `"entry":[`+one+`,`, 1)); got != 200 { // two numbers in one delivery
		t.Fatal(got)
	}
	for _, body := range []string{
		says(nc, "3", "three"), says(unique("nobody-"), "9", "lost"), says(na, "1", `\u0000`), says(na, "1", "after"),
		`{"entry":[{"id":"1","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"` + na + `"},"statuses":[{"id":"w"}]}}]}]}`,
		`{"entry":[{"id":"` + waba + `","changes":[{"field":"account_update","value":{"event":"X"}}]}]}`,
	} {
		if got := w.post(body); got != 200 {
			t.Fatalf("%d for %s", got, body)
		}
	}
	until(t, "all rows", 20*time.Second, func() bool { return w.count(a) == 4 && w.count(b) == 2 && w.count(c) == 2 })
	got := w.rows(a, b, c)
	if fmt.Sprint(got) != "map[1:[one after] 2:[ب] 3:[three]]" {
		t.Fatal(got)
	}
	var statuses, provider string
	if err := w.owners[0].QueryRow(t.Context(), `select string_agg(only_statuses::text, ' ' order by only_statuses), min(provider) from whatsapp_webhook_events where workspace_id = $1`, a.String()).Scan(&statuses, &provider); err != nil || statuses != "false false false true" || provider != "meta_cloud" {
		t.Fatalf("%s %s %v", statuses, provider, err)
	}

	// what PostgreSQL can't take is in .dead, with its words and the reason
	reader, err := kgo.NewClient(kgo.SeedBrokers(brokers), kgo.ConsumeTopics(deliveries.Topic+deliveries.DeadSuffix), kgo.ConsumeResetOffset(kgo.NewOffset().AtStart()))
	if err != nil {
		t.Fatal(err)
	}
	defer reader.Close()
	ctx, cancel := context.WithTimeout(t.Context(), 10*time.Second)
	defer cancel()
	for found := false; !found; {
		f := reader.PollFetches(ctx)
		if ctx.Err() != nil {
			t.Fatal("not in .dead")
		}
		f.EachRecord(func(r *kgo.Record) {
			found = found || string(r.Key) == na && bytes.Contains(r.Value, []byte(`\u0000`)) && strings.HasPrefix(string(r.Headers[len(r.Headers)-2].Value), "sqlstate_22")
		})
	}
}

// Many customers write 1, 2, 3, 4, each in a delivery of its own, while writers die in the worst moment, are killed at any
// moment, and take over from each other. At no time may the database hold a later one without the earlier ones.
func TestOrderAndCountSurviveKilledWriters(t *testing.T) {
	const customers, numbers = 120, 6
	w := newWorld(t)
	var workspaces []uuid.UUID
	var on []string
	for n := range numbers {
		ws := w.workspace(n % 2)
		on = append(on, unique("n-"))
		w.number(n%2, ws, on[n], "")
		workspaces = append(workspaces, ws)
	}
	inOrder := func(final bool) bool {
		for customer, words := range w.rows(workspaces...) {
			if all := []string{"1", "2", "3", "4"}; len(words) > 4 || !slices.Equal(words, all[:len(words)]) || final && len(words) != 4 {
				t.Errorf("customer %s: %v", customer, words)
				return false
			}
		}
		return true
	}

	first, second := startWriter(t, "kill:3"), startWriter(t, "run")
	var posting sync.WaitGroup
	for c := range customers {
		posting.Go(func() {
			for n := 1; n <= 4; n++ {
				time.Sleep(rand.N(1500 * time.Millisecond))
				if got := w.post(says(on[c%numbers], fmt.Sprintf("c%03d", c), fmt.Sprint(n))); got != 200 {
					t.Errorf("answer %d", got)
				}
			}
		})
	}
	watched, stop := make(chan struct{}), make(chan struct{})
	go func() {
		defer close(watched)
		for {
			select {
			case <-stop:
				return
			case <-time.After(20 * time.Millisecond):
				if !inOrder(false) {
					return
				}
			}
		}
	}()
	select {
	case <-first.ended:
	case <-time.After(60 * time.Second):
		t.Error("the first writer never got to its third batch")
	}
	third := startWriter(t, "early:5")
	time.Sleep(time.Second)
	second.kill()
	posting.Wait()
	<-third.ended
	startWriter(t, "run")
	until(t, "4 messages of each customer", 60*time.Second, func() bool {
		n := 0
		for _, words := range w.rows(workspaces...) {
			n += len(words)
		}
		return n >= 4*customers
	})
	time.Sleep(500 * time.Millisecond) // something double would come now
	close(stop)
	<-watched
	inOrder(true)
	if got := len(w.rows(workspaces...)); got != customers {
		t.Fatalf("%d customers", got)
	}
}

// Redpanda is killed in the middle of requests. Whatever got a 200 is there, once; whatever didn't is sent again, as Meta
// does, and is there too.
func TestARedpandaKilledDuringRequestsLosesNothing(t *testing.T) {
	const customers = 40
	w := newWorld(t)
	ws, number := w.workspace(0), unique("k-")
	w.number(0, ws, number, "")
	docker := func(args ...string) {
		t.Helper()
		if out, err := exec.Command("docker", append(args, container)...).CombinedOutput(); err != nil {
			t.Fatalf("docker %s: %s", args, out)
		}
	}
	t.Cleanup(func() { exec.Command("docker", "start", container).Run() })

	stop := make(chan struct{})
	var refused atomic.Int64
	var posting sync.WaitGroup
	var mu sync.Mutex
	sent := map[string][]string{} // each customer's words, and how often each was sent
	times := map[string]int{}
	for c := range customers {
		posting.Go(func() {
			customer := fmt.Sprintf("k%02d", c)
			for n := 1; ; n++ {
				select {
				case <-stop:
					return
				default:
				}
				word := fmt.Sprintf("%04d", n)
				tries := 1
				for ; w.post(says(number, customer, word)) != 200; tries++ {
					refused.Add(1)
					time.Sleep(200 * time.Millisecond)
				}
				mu.Lock()
				sent[customer] = append(sent[customer], word)
				times[customer+word] = tries
				mu.Unlock()
			}
		})
	}
	time.Sleep(time.Second)
	docker("kill")
	time.Sleep(2 * time.Second)
	docker("start")
	until(t, "Redpanda takes deliveries again", 60*time.Second, func() bool { return w.post(says(number, "probe", "x")) == 200 })
	time.Sleep(time.Second)
	close(stop)
	posting.Wait()
	if refused.Load() == 0 {
		t.Fatal("no request met the dead Redpanda")
	}

	inProcess(t, urls)
	last := -1
	until(t, "the writer is done", 60*time.Second, func() bool {
		time.Sleep(time.Second)
		n := w.count(ws)
		done := n == last && n > 0
		last = n
		return done
	})
	rows, repeated := w.rows(ws), 0
	for customer, words := range sent {
		got := rows[customer]
		for _, word := range words {
			n := 0
			for _, g := range got {
				if g == word {
					n++
				}
			}
			if n == 0 || n > times[customer+word] {
				t.Fatalf("%s %s is there %d times, sent %d times", customer, word, n, times[customer+word])
			}
			repeated += n - 1
		}
		if !slices.IsSorted(got) {
			t.Fatalf("%s: %v", customer, got)
		}
	}
	t.Logf("%d rows; %d requests refused; %d rows are repeats of a delivery that got no 200", last, refused.Load(), repeated)
}

func TestADatabaseThatIsAwayHoldsEverythingInOrder(t *testing.T) {
	w := newWorld(t)
	ws, number := w.workspace(0), unique("d-")
	w.number(0, ws, number, "")
	proxy := newProxy(t, urls[0])
	inProcess(t, []string{proxy.url, urls[1]})

	send := func(from, to int) {
		for n := from; n < to; n++ {
			if got := w.post(says(number, "d", fmt.Sprintf("%03d", n))); got != 200 {
				t.Fatal(got)
			}
		}
	}
	send(0, 50)
	until(t, "the first 50", 20*time.Second, func() bool { return w.count(ws) == 50 })
	proxy.cut(true)
	send(50, 100)
	time.Sleep(2 * time.Second)
	if n := w.count(ws); n != 50 {
		t.Fatalf("%d rows through a cut line", n)
	}
	proxy.cut(false)
	until(t, "the rest", 20*time.Second, func() bool { return w.count(ws) == 100 })
	if got := w.rows(ws)["d"]; !slices.IsSorted(got) || len(slices.Compact(got)) != 100 {
		t.Fatal(got)
	}
}

// proxy is a line to PostgreSQL that can be cut.
type proxy struct {
	url  string
	away atomic.Bool
	mu   sync.Mutex
	open []net.Conn
}

func newProxy(t *testing.T, url string) *proxy {
	cfg, err := pgxpool.ParseConfig(url)
	if err != nil {
		t.Fatal(err)
	}
	real := net.JoinHostPort(cfg.ConnConfig.Host, fmt.Sprint(cfg.ConnConfig.Port))
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { l.Close() })
	p := &proxy{url: strings.Replace(url, real, l.Addr().String(), 1)}
	if p.url == url {
		t.Fatal("the address isn't in the url")
	}
	go func() {
		for {
			from, err := l.Accept()
			if errors.Is(err, net.ErrClosed) {
				return
			}
			to, err := net.Dial("tcp", real)
			if err != nil || p.away.Load() {
				from.Close()
				if to != nil {
					to.Close()
				}
				continue
			}
			p.mu.Lock()
			p.open = append(p.open, from, to)
			p.mu.Unlock()
			go func() { io.Copy(from, to); from.Close() }()
			go func() { io.Copy(to, from); to.Close() }()
		}
	}()
	return p
}

func (p *proxy) cut(away bool) {
	p.away.Store(away)
	p.mu.Lock()
	defer p.mu.Unlock()
	if away {
		for _, c := range p.open {
			c.Close()
		}
		p.open = nil
	}
}

// One connection, 1,000 statuses of 200 workspaces per insert, routing included: what a lane can store in a second on this
// machine. go test -tags integration -bench Store -run xxx
func BenchmarkStoreABatchOf1000(b *testing.B) {
	w := &world{t: &testing.T{}}
	pool, err := pgxpool.New(b.Context(), ownerURLs[0])
	if err != nil {
		b.Fatal(err)
	}
	defer pool.Close()
	w.owners = []*pgxpool.Pool{pool}
	ingest, err := platform.Postgres(b.Context(), urls[0], 1)
	if err != nil {
		b.Fatal(err)
	}
	defer ingest.Close()
	keys := make([]string, 200)
	for i := range keys {
		keys[i] = unique("bench-")
		w.number(0, w.workspace(0), keys[i], "")
	}
	writer := New(Config{Batch: 1000, Bytes: 4 << 20}, Lanes[1], nil, nil, []Shard{Postgres{ingest}}, slog.New(slog.DiscardHandler))
	var clock deliveries.Clock
	status := `{"object":"whatsapp_business_account","entry":[{"id":"106540000001","changes":[{"value":{"messaging_product":"whatsapp","metadata":{"display_phone_number":"15550000001","phone_number_id":"106540000002"},"statuses":[{"id":"wamid.HBgMMjAxMDAwMDAwMDAxFQIAERgSQTAwMDAwMDAwMDAwMDAwMDAwAA==","status":"delivered","timestamp":"1766600000","recipient_id":"201000000001","conversation":{"id":"abcdef0123456789abcdef0123456789","origin":{"type":"marketing"}},"pricing":{"billable":true,"pricing_model":"PMP","category":"marketing","type":"regular"}}]},"field":"messages"}]}]}`
	for b.Loop() {
		batch := make([]*kgo.Record, 1000)
		for i := range batch {
			id, at := clock.Next()
			batch[i] = deliveries.Record(deliveries.Part{Key: keys[i%len(keys)], Value: []byte(status), Statuses: true}, id, at)
		}
		if err := writer.handle(b.Context(), batch); err != nil {
			b.Fatal(err)
		}
	}
	b.ReportMetric(float64(b.N*1000)/b.Elapsed().Seconds(), "records/s")
}
