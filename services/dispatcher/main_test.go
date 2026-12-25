package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"

	"github.com/twmb/franz-go/pkg/kgo"
	"github.com/twmb/franz-go/pkg/kmsg"

	"trik.chat/services/internal/dispatchtest"
)

// The dispatcher as it runs: its own process, Redpanda, PostgreSQL with Laravel's schema and the role trik_dispatch, and
// a fake Graph API. The process is this test binary, started again (TestMain), so it can be killed.

func TestMain(m *testing.M) {
	if os.Getenv("DISPATCHER_CHILD") != "" {
		main()
		return
	}
	os.Exit(m.Run())
}

type world struct {
	t        *testing.T
	db       *dispatchtest.DB
	provider *dispatchtest.Provider
	kafka    *kgo.Client
	topic    string
	cert     string
	mu       sync.Mutex
	output   bytes.Buffer
}

func (w *world) Write(p []byte) (int, error) {
	w.mu.Lock()
	defer w.mu.Unlock()
	return w.output.Write(p)
}

func newWorld(t *testing.T) *world {
	brokers := dispatchtest.Need(t, "TEST_REDPANDA_BROKERS")
	w := &world{t: t, db: dispatchtest.Open(t), provider: dispatchtest.NewProvider(t), topic: fmt.Sprintf("trik.test.%d.whatsapp.sends", time.Now().UnixNano())}
	w.cert = w.provider.CertFile(t)
	var err error
	if w.kafka, err = kgo.NewClient(kgo.SeedBrokers(strings.Split(brokers, ",")...), kgo.DefaultProduceTopic(w.topic), kgo.RecordPartitioner(kgo.StickyKeyPartitioner(nil))); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(w.kafka.Close)
	create, remove := kmsg.NewPtrCreateTopicsRequest(), kmsg.NewPtrDeleteTopicsRequest()
	for name, partitions := range map[string]int32{w.topic: 6, w.topic + ".dead": 1} {
		topic := kmsg.NewCreateTopicsRequestTopic()
		topic.Topic, topic.NumPartitions, topic.ReplicationFactor = name, partitions, 1
		create.Topics = append(create.Topics, topic)
		gone := kmsg.NewDeleteTopicsRequestTopic()
		gone.Topic = kmsg.StringPtr(name)
		remove.Topics = append(remove.Topics, gone)
		remove.TopicNames = append(remove.TopicNames, name)
	}
	if _, err := create.RequestWith(t.Context(), w.kafka); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _, _ = remove.RequestWith(context.Background(), w.kafka) })
	t.Cleanup(func() {
		w.mu.Lock()
		defer w.mu.Unlock()
		if t.Failed() {
			t.Logf("the dispatchers said:\n%s", w.output.String())
		}
	})
	return w
}

func (w *world) publish(key string, records ...[]byte) {
	w.t.Helper()
	for _, r := range records {
		if err := w.kafka.ProduceSync(w.t.Context(), &kgo.Record{Key: []byte(key), Value: r}).FirstErr(); err != nil {
			w.t.Fatal(err)
		}
	}
}

type child struct {
	*exec.Cmd
	ops   string
	ended chan error
}

func (w *world) start() *child {
	w.t.Helper()
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		w.t.Fatal(err)
	}
	c := &child{Cmd: exec.Command(os.Args[0]), ops: l.Addr().String(), ended: make(chan error, 1)}
	l.Close()
	c.Env = append(os.Environ(), "DISPATCHER_CHILD=1", "OPS_ADDR="+c.ops, "REDPANDA_BROKERS="+os.Getenv("TEST_REDPANDA_BROKERS"), "SENDS_TOPIC="+w.topic, "SENDS_GROUP="+w.topic,
		"DATABASE_URL="+dispatchtest.RoleURL(w.t), "APP_KEY="+dispatchtest.Key, "META_GRAPH_URL="+w.provider.URL, "D360_BASE_URL="+w.provider.URL, "CALL_TIMEOUT=10s", "SSL_CERT_FILE="+w.cert)
	c.Stdout, c.Stderr = w, w
	if err := c.Start(); err != nil {
		w.t.Fatal(err)
	}
	go func() { c.ended <- c.Wait() }()
	w.t.Cleanup(func() { _ = c.Process.Kill() })
	return c
}

// kill is the power going out.
func (c *child) kill() { _ = c.Process.Signal(syscall.SIGKILL); <-c.ended }

func (c *child) get(path string) (int, string) {
	r, err := http.Get("http://" + c.ops + path)
	if err != nil {
		return 0, ""
	}
	defer r.Body.Close()
	body, _ := io.ReadAll(r.Body)
	return r.StatusCode, string(body)
}

func (w *world) begun(c *dispatchtest.Campaign) int {
	return w.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and attempts > 0", c.Broadcast)
}

func (w *world) inDoubt(c *dispatchtest.Campaign) int {
	return w.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'queued' and attempts = 1 and error is null", c.Broadcast)
}

func TestKilledAtTheWorstMoments(t *testing.T) {
	const sends = 60
	for _, moment := range []struct {
		name string
		// prepare returns what ends the hindrance once the process is dead
		prepare func(w *world, c *dispatchtest.Campaign) (over func())
		reached func(w *world, c *dispatchtest.Campaign) bool
		called  bool // the provider had messages when the process died
	}{
		{
			"after the begin, before the call",
			func(w *world, c *dispatchtest.Campaign) func() {
				w.db.Must("update whatsapp_number_pace set next_at = clock_timestamp() + interval '60 seconds' where number_id = $1", c.Number)
				return func() {
					w.db.Must("update whatsapp_number_pace set next_at = now(), holder_until = now() where number_id = $1", c.Number)
				}
			},
			func(w *world, c *dispatchtest.Campaign) bool { return w.begun(c) > 0 }, false,
		},
		{
			"during the call",
			func(w *world, _ *dispatchtest.Campaign) func() {
				var hang atomic.Bool
				hang.Store(true)
				w.provider.Decide = func(string, int) dispatchtest.Answer { return dispatchtest.Answer{Hang: hang.Load()} }
				return func() { hang.Store(false) }
			},
			func(w *world, _ *dispatchtest.Campaign) bool { return w.provider.Calls() >= 5 }, true,
		},
		{
			"after the call, before the outcome",
			func(w *world, c *dispatchtest.Campaign) func() {
				tx, err := w.db.Begin(context.Background())
				if err != nil {
					w.t.Fatal(err)
				}
				if _, err := tx.Exec(context.Background(), "select 1 from whatsapp_broadcast_stats where broadcast_id = $1 for update", c.Broadcast); err != nil {
					w.t.Fatal(err)
				}
				return func() {
					// the database would finish the dead process's last call once it gets the lock
					if _, err := tx.Exec(context.Background(), "select pg_terminate_backend(pid) from pg_stat_activity where pg_backend_pid() = any(pg_blocking_pids(pid))"); err != nil {
						w.t.Error(err)
					}
					_ = tx.Rollback(context.Background())
				}
			},
			func(w *world, _ *dispatchtest.Campaign) bool { return w.provider.Calls() >= 10 }, true,
		},
	} {
		t.Run(moment.name, func(t *testing.T) {
			t.Parallel()
			w := newWorld(t)
			c := w.db.Campaign(sends, 50)
			over := moment.prepare(w, c)
			first := w.start()
			w.publish(c.Number, c.Plan(20)...)
			dispatchtest.Eventually(t, moment.name, func() bool { return moment.reached(w, c) })
			first.kill()
			over()
			before, begun := w.provider.Calls(), w.begun(c)
			if (before > 0) != moment.called || begun < before || begun == sends || c.Count("sent") != 0 {
				t.Fatalf("killed too early or too late: %d calls, %d begun, %d sent", before, begun, c.Count("sent"))
			}

			w.start() // reads the same records again
			dispatchtest.Eventually(t, "the rest is sent", func() bool { return c.Count("sent") == sends-begun })
			time.Sleep(300 * time.Millisecond)
			if w.inDoubt(c) != begun || w.provider.Calls() != before+sends-begun || w.provider.Most() != 1 {
				t.Errorf("%d in doubt of %d begun, %d calls after %d, %d to one customer", w.inDoubt(c), begun, w.provider.Calls(), before, w.provider.Most())
			}
			// once their lease is over Laravel gives them up; it can't plan them again
			w.db.Must("update whatsapp_broadcast_sends set lease_until = now() - interval '1 second' where broadcast_id = $1 and status = 'queued'", c.Broadcast)
			if len(c.Plan(20)) != 0 {
				t.Error("a send in doubt can be planned again")
			}
			c.CheckCounters()
		})
	}
}

func TestDispatchersComeAndGo(t *testing.T) {
	w := newWorld(t)
	w.provider.Delay = 30 * time.Millisecond
	var campaigns []*dispatchtest.Campaign
	for range 8 {
		c := w.db.Campaign(400, 95)
		campaigns = append(campaigns, c)
		w.publish(c.Number, c.Plan(50)...)
	}
	sent := func() (n int) {
		for _, c := range campaigns {
			n += c.Count("sent")
		}
		return n
	}
	one := w.start()
	dispatchtest.Eventually(t, "one sends", func() bool { return sent() > 200 })
	two := w.start()
	time.Sleep(1500 * time.Millisecond)
	_ = one.Process.Signal(syscall.SIGTERM)
	select {
	case err := <-one.ended:
		if err != nil {
			t.Errorf("a clean stop ended with %v", err)
		}
	case <-time.After(15 * time.Second):
		t.Fatal("it does not stop")
	}
	dispatchtest.Eventually(t, "everything is sent", func() bool { return sent() == 3200 })
	if w.provider.Calls() != 3200 || w.provider.Most() != 1 || len(w.provider.Problems()) > 0 {
		t.Errorf("%d calls, %d to one customer, %v", w.provider.Calls(), w.provider.Most(), w.provider.Problems())
	}
	for _, c := range campaigns {
		// as they arrive on a busy machine; how they leave is checked to the message in internal/dispatch
		if most := w.provider.Fastest(c); most > 150 {
			t.Errorf("%d messages in one second from a number that may send 100", most)
		}
		c.CheckCounters()
	}

	if code, _ := two.get("/readyz"); code != http.StatusOK {
		t.Errorf("/readyz says %d", code)
	}
	dispatchtest.Eventually(t, "the lag is gone", func() bool {
		_, metrics := two.get("/metrics")
		lines, behind := 0, 0
		for line := range strings.Lines(metrics) {
			if strings.HasPrefix(line, "trik_dispatcher_lag_records{") {
				lines++
				if !strings.HasSuffix(line, "} 0\n") {
					behind++
				}
			}
		}
		return lines > 0 && behind == 0
	})
	_, metrics := two.get("/metrics")
	w.mu.Lock()
	said := w.output.String() + metrics
	w.mu.Unlock()
	if strings.Contains(said, dispatchtest.Token) || strings.Contains(said, dispatchtest.Key) {
		t.Error("a secret is in the log or the metrics")
	}
	for _, c := range campaigns {
		for _, phone := range c.Phones() {
			if strings.Contains(said, phone) {
				t.Fatal("a phone is in the log or the metrics")
			}
		}
	}
}

func TestABadRecordIsPutAsideAndTheRestGoesOn(t *testing.T) {
	w := newWorld(t)
	c := w.db.Campaign(10, 100)
	w.publish(c.Number, []byte(`{"schema":"something else"}`))
	w.publish(c.Number, c.Plan(10)...)
	child := w.start()
	dispatchtest.Eventually(t, "the good one is sent", func() bool { return c.Count("sent") == 10 })

	w.kafka.AddConsumeTopics(w.topic + ".dead")
	ctx, cancel := context.WithTimeout(t.Context(), 10*time.Second)
	defer cancel()
	dead := w.kafka.PollFetches(ctx).Records()
	if len(dead) != 1 || string(dead[0].Value) != `{"schema":"something else"}` || dead[0].Headers[0].Key != "reason" || !strings.Contains(string(dead[0].Headers[0].Value), "schema") {
		t.Errorf("%v", dead)
	}

	// what is done is committed: a new process starts after it
	_ = child.Process.Signal(syscall.SIGTERM)
	if err := <-child.ended; err != nil {
		t.Error(err)
	}
	offsets := kmsg.NewPtrOffsetFetchRequest()
	offsets.Group = w.topic
	topic := kmsg.NewOffsetFetchRequestTopic()
	topic.Topic, topic.Partitions = w.topic, []int32{0, 1, 2, 3, 4, 5}
	offsets.Topics = append(offsets.Topics, topic)
	group := kmsg.NewOffsetFetchRequestGroup()
	group.Group = w.topic
	member := kmsg.NewOffsetFetchRequestGroupTopic()
	member.Topic, member.Partitions = w.topic, topic.Partitions
	group.Topics = append(group.Topics, member)
	offsets.Groups = append(offsets.Groups, group)
	answer, err := offsets.RequestWith(t.Context(), w.kafka)
	if err != nil {
		t.Fatal(err)
	}
	committed := int64(0)
	for _, g := range answer.Groups {
		for _, p := range g.Topics[0].Partitions {
			committed = max(committed, p.Offset)
		}
	}
	for _, tp := range answer.Topics {
		for _, p := range tp.Partitions {
			committed = max(committed, p.Offset)
		}
	}
	if committed != 2 {
		t.Errorf("committed up to %d, want 2", committed)
	}
}

// The whole way, with the real Laravel (testdata/laravel.php): it plans, publishes and sends, and the switch goes off and on
// again in the middle of the campaign.
func TestLaravelAndTheDispatcherTogether(t *testing.T) {
	laravel := dispatchtest.Need(t, "TEST_LARAVEL_URL")
	w := newWorld(t)
	settings := url.Values{"graph": {w.provider.Plain.URL}, "token": {dispatchtest.Token}, "rate": {"100"}, "window": {"1"}, "seconds": {"1"}, "prefix": {strings.TrimSuffix(w.topic, "whatsapp.sends")}}
	ask := func(path string, into any, more ...string) {
		t.Helper()
		q := url.Values{}
		for k, v := range settings {
			q[k] = v
		}
		for i := 0; i < len(more); i += 2 {
			q.Set(more[i], more[i+1])
		}
		r, err := http.Get(laravel + path + "?" + q.Encode())
		if err != nil {
			t.Fatal(err)
		}
		defer r.Body.Close()
		body, _ := io.ReadAll(r.Body)
		if r.StatusCode != http.StatusOK || json.Unmarshal(body, into) != nil {
			t.Fatalf("Laravel answered %d: %.2000s", r.StatusCode, body)
		}
	}
	var made struct{ Workspace, Number, External, Broadcast string }
	ask("/campaign", &made, "sends", "600")
	c := w.db.Existing(made.Workspace, made.Number, made.External, made.Broadcast)
	w.start()
	byGo := func() int {
		return w.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'sent' and provider_message_id is not null", c.Broadcast)
	}
	var run struct{ Ms int }
	runs, atMost := map[string]int{}, time.Now().Add(60*time.Second)
	for c.Count("queued") > 0 {
		if time.Now().After(atMost) {
			t.Fatalf("%d are still queued", c.Count("queued"))
		}
		on := "1"
		if n := byGo(); n > 150 && n < 400 {
			on = "0" // a PHP run sends for a second, while the dispatcher finishes what it holds
		}
		runs[on]++
		ask("/run", &run, "workspace", c.Workspace, "number", c.Number, "broadcast", c.Broadcast, "on", on)
		time.Sleep(200 * time.Millisecond)
	}
	php := w.provider.OverHTTP1()
	t.Logf("%d messages from PHP, %d from the dispatcher; runs: %v; at most %d in one second", php, w.provider.Calls()-php, runs, w.provider.Fastest(c))
	if c.Count("sent") != 600 || w.provider.Calls() != 600 || w.provider.Most() != 1 || len(w.provider.Problems()) > 0 {
		t.Errorf("%d sent, %d calls, %d to one customer, %v", c.Count("sent"), w.provider.Calls(), w.provider.Most(), w.provider.Problems())
	}
	if php < 20 || php > 500 || runs["0"] == 0 {
		t.Error("the switch made no difference")
	}
	if most := w.provider.Fastest(c); most > 150 {
		t.Errorf("%d messages in one second from a number that may send 100", most)
	}
	c.CheckCounters()
}

// WhatsApp reports on messages while the answers to their sends are still on the way: Laravel applies those statuses before
// the dispatcher has written one id. None may be lost, and none may count twice.
func TestStatusesThatComeBeforeTheDispatcherWritesItsBatch(t *testing.T) {
	laravel := dispatchtest.Need(t, "TEST_LARAVEL_URL")
	w := newWorld(t)
	answers := make(chan struct{})
	w.provider.Decide = func(string, int) dispatchtest.Answer { return dispatchtest.Answer{Hold: answers} }
	const sends, early = 60, 30
	c := w.db.Campaign(sends, 100)
	w.publish(c.Number, c.Plan(20)...)
	w.start()
	dispatchtest.Eventually(t, "messages are at the provider", func() bool { return w.provider.Calls() >= early })

	tell := func(path string, statuses [][2]string) {
		t.Helper()
		body, _ := json.Marshal(statuses)
		r, err := http.Post(laravel+path+"?"+url.Values{"workspace": {c.Workspace}, "number": {c.Number}}.Encode(), "application/json", bytes.NewReader(body))
		if err != nil {
			t.Fatal(err)
		}
		defer r.Body.Close()
		if said, _ := io.ReadAll(r.Body); r.StatusCode != http.StatusOK || string(said) != "{}" {
			t.Fatalf("Laravel answered %d: %.2000s", r.StatusCode, said)
		}
	}
	var statuses [][2]string
	for _, phone := range c.Phones() {
		if w.provider.To(phone) == 0 || len(statuses) == 3*early {
			continue
		}
		id := "wamid." + phone + ".1"
		statuses = append(statuses, [2]string{id, "delivered"}, [2]string{id, "delivered"}, [2]string{id, "sent"})
		if len(statuses) <= early { // a third of them
			statuses[len(statuses)-1][1] = "read"
		}
	}
	tell("/statuses", statuses)
	if n := c.Count("queued"); n != sends {
		t.Fatalf("the statuses came too late: %d of %d are queued", n, sends)
	}
	close(answers)
	dispatchtest.Eventually(t, "everything is sent", func() bool { return c.Count("queued") == 0 })

	for _, when := range []string{"what came early", "and Meta says it all again"} {
		if when != "what came early" {
			tell("/statuses", statuses)
		}
		tell("/early", nil)
		delivered, read, sent := c.Count("delivered"), c.Count("read"), c.Count("sent")
		if read != early/3 || delivered != early-read || sent != sends-early {
			t.Errorf("%s: %d sent, %d delivered, %d read", when, sent, delivered, read)
		}
		c.CheckCounters()
		if n := w.db.Int("select delivered * 1000 + read from whatsapp_broadcast_stats where broadcast_id = $1", c.Broadcast); n != delivered*1000+read {
			t.Errorf("%s: the counters say %d delivered, %d read", when, n/1000, n%1000)
		}
		if n := w.db.Int("select coalesce(sum(billable + free), 0)::int from message_costs_daily where workspace_id = $1", c.Workspace); n != early {
			t.Errorf("%s: the cost meter has %d messages, %d were delivered", when, n, early)
		}
		if n := w.db.Int("select count(*) from whatsapp_early_statuses where workspace_id = $1", c.Workspace); n != 0 {
			t.Errorf("%s: %d statuses are still kept", when, n)
		}
	}
}

func TestItNamesWhatIsMissingAndNoSecret(t *testing.T) {
	cmd := exec.Command(os.Args[0])
	cmd.Env = []string{"DISPATCHER_CHILD=1", "APP_KEY=not-a-key", "DATABASE_CONNS=1"}
	out, err := cmd.CombinedOutput()
	for _, want := range []string{"REDPANDA_BROKERS", "DATABASE_URL", "DATABASE_CONNS"} {
		if !strings.Contains(string(out), want) {
			t.Errorf("%s isn't named: %s", want, out)
		}
	}
	if err == nil || strings.Contains(string(out), "not-a-key") {
		t.Errorf("%v %s", err, out)
	}
}
