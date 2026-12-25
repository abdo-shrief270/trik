package intake

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"reflect"
	"strconv"
	"strings"
	"sync"
	"testing"
	"testing/iotest"
	"time"

	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
)

type fakeProducer struct {
	mu      sync.Mutex
	records []*kgo.Record
	answer  func(*kgo.Record, func(*kgo.Record, error))
}

func (f *fakeProducer) TryProduce(_ context.Context, r *kgo.Record, done func(*kgo.Record, error)) {
	f.mu.Lock()
	f.records = append(f.records, r)
	f.mu.Unlock()
	if f.answer != nil {
		f.answer(r, done)
		return
	}
	done(r, nil)
}

const secret = "test-app-secret"

func newIntake(t testing.TB, p *fakeProducer, change func(*Config)) *Intake {
	proxies, ok := ParseProxies("192.0.2.10, 10.0.0.0/8")
	if !ok {
		t.Fatal("proxies")
	}
	cfg := Config{Secret: []byte(secret), Proxies: proxies, Memory: 64 << 20, Wait: 200 * time.Millisecond}
	if change != nil {
		change(&cfg)
	}
	return New(cfg, p, slog.New(slog.DiscardHandler))
}

func sign(body []byte) string {
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write(body)
	return "sha256=" + hex.EncodeToString(mac.Sum(nil))
}

func post(i http.Handler, body []byte, signature string, more ...string) *httptest.ResponseRecorder {
	r := httptest.NewRequest(http.MethodPost, Path, bytes.NewReader(body))
	r.RemoteAddr = "192.0.2.10:4000"
	r.Header.Set("X-Forwarded-For", "203.0.113.7")
	if signature != "" {
		r.Header.Set("X-Hub-Signature-256", signature)
	}
	for n := 0; n < len(more); n += 2 {
		r.Header.Set(more[n], more[n+1])
	}
	w := httptest.NewRecorder()
	i.ServeHTTP(w, r)
	return w
}

func message(number string) []byte {
	return []byte(`{"object":"whatsapp_business_account","entry":[{"id":"1001","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"` + number + `"},"messages":[{"id":"wamid.1"}]}}]}]}`)
}

// The answers are Laravel's: MetaWebhookFixtureTest.php holds the endpoint in PHP to the same ones.
func TestAnswersAreLaravels(t *testing.T) {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/meta-webhook.json")
	if err != nil {
		t.Fatal(err)
	}
	var f struct {
		Answers map[string]struct {
			Status  int
			Headers map[string]string
			Body    map[string]any
		}
	}
	if err := json.Unmarshal(raw, &f); err != nil {
		t.Fatal(err)
	}
	i := newIntake(t, &fakeProducer{}, nil)
	got := map[string]*httptest.ResponseRecorder{
		"accepted":      post(i, message("1"), sign(message("1"))),
		"bad signature": post(i, message("1"), "sha256=bad"),
		"too large":     post(i, make([]byte, MaxBody+1), ""),
	}
	for range failuresAllowed {
		got["too many bad calls"] = post(i, message("1"), "")
	}
	for name, want := range f.Answers {
		w := got[name]
		if w == nil {
			t.Fatalf("%s isn't tested", name)
		}
		var body map[string]any
		json.Unmarshal(w.Body.Bytes(), &body)
		if want.Status != 200 {
			if id := body["request_id"]; id == "" || id != w.Header().Get("X-Request-Id") {
				t.Errorf("%s: request id %v", name, id)
			}
			delete(body, "request_id")
		}
		if w.Code != want.Status || !reflect.DeepEqual(body, want.Body) {
			t.Errorf("%s: %d %v, want %d %v", name, w.Code, body, want.Status, want.Body)
		}
		for h, v := range want.Headers {
			if w.Header().Get(h) != v {
				t.Errorf("%s: %s is %q, want %q", name, h, w.Header().Get(h), v)
			}
		}
	}
	if s, _ := strconv.Atoi(got["too many bad calls"].Header().Get("Retry-After")); s < 55 || s > 60 {
		t.Errorf("Retry-After %d", s)
	}
}

func TestOnlyTheExactSignatureIsTaken(t *testing.T) {
	p := &fakeProducer{}
	i := newIntake(t, p, nil)
	body := message("1")
	good := sign(body)
	for name, signature := range map[string]string{
		"none": "", "no prefix": good[7:], "capitals": "sha256=" + strings.ToUpper(good[7:]), "cut": good[:len(good)-1],
		"longer": good + "0", "another body": sign(append(body, ' ')), "sha1": "sha1=" + good[7:],
	} {
		if w := post(i, body, signature); w.Code != 401 {
			t.Errorf("%s: %d", name, w.Code)
		}
	}
	if len(p.records) != 0 {
		t.Fatal("something was stored")
	}
	if w := post(newIntake(t, p, func(c *Config) { c.Secret = nil }), body, good); w.Code != 401 {
		t.Fatalf("without a secret: %d", w.Code)
	}
}

func TestAnAddressIsRefusedForAMinuteAndNobodyElseIs(t *testing.T) {
	i := newIntake(t, &fakeProducer{}, nil)
	now := time.Now()
	i.failures.now = func() time.Time { return now }
	for n := range failuresAllowed {
		// what a stranger puts in front of the edge's own value changes nothing
		if w := post(i, message("1"), "x", "X-Forwarded-For", fmt.Sprintf("198.51.100.%d, 203.0.113.7", n)); w.Code != 401 {
			t.Fatalf("call %d: %d", n+1, w.Code)
		}
	}
	good := sign(message("1"))
	if w := post(i, message("1"), good); w.Code != 429 {
		t.Fatalf("call 61: %d", w.Code)
	}
	if w := post(i, message("1"), good, "X-Forwarded-For", "203.0.113.8"); w.Code != 200 {
		t.Fatalf("another address: %d", w.Code)
	}
	now = now.Add(failureWindow)
	if w := post(i, message("1"), good); w.Code != 200 {
		t.Fatalf("a minute later: %d", w.Code)
	}
}

func TestTheAddressComesFromTheEdgeOnly(t *testing.T) {
	proxies, _ := ParseProxies("192.0.2.10,10.0.0.0/8")
	for _, c := range []struct{ peer, forwarded, want string }{
		{"192.0.2.10:1", "203.0.113.7", "203.0.113.7"},
		{"203.0.113.9:1", "203.0.113.7", "203.0.113.9"}, // not the edge: its header means nothing
		{"192.0.2.10:1", "1.1.1.1, 203.0.113.7, 10.1.2.3", "203.0.113.7"},
		{"192.0.2.10:1", "1.1.1.1, nonsense", "1.1.1.1"},
		{"192.0.2.10:1", "", "192.0.2.10"},
		{"192.0.2.10:1", "2001:db8::1", "2001:db8::1"},
		{"[::ffff:192.0.2.10]:1", "::ffff:203.0.113.7", "203.0.113.7"},
		{"192.0.2.10:1", "203.0.113.7:8443", "203.0.113.7"},
	} {
		r := httptest.NewRequest(http.MethodPost, Path, nil)
		r.RemoteAddr = c.peer
		if c.forwarded != "" {
			r.Header.Set("X-Forwarded-For", c.forwarded)
		}
		if got := clientAddr(r, proxies).String(); got != c.want {
			t.Errorf("%s with %q: %s, want %s", c.peer, c.forwarded, got, c.want)
		}
	}
	if _, ok := ParseProxies("*"); ok {
		t.Error("everybody is a proxy")
	}
}

func TestManyAddressesDontGrowWithoutEnd(t *testing.T) {
	f := newFailures()
	for n := range mostAddresses + 500 {
		addr := httptest.NewRequest(http.MethodPost, Path, nil)
		addr.RemoteAddr = fmt.Sprintf("[2001:db8::%x:%x]:1", n>>16, n&0xffff)
		f.add(clientAddr(addr, nil))
	}
	if len(f.of) > mostAddresses {
		t.Fatalf("%d addresses", len(f.of))
	}
}

func TestNo200BeforeRedpandaHasEveryPart(t *testing.T) {
	two := []byte(strings.Replace(string(message("1")), `"entry":[`, `"entry":[{"id":"9","changes":[{"field":"messages","value":{"metadata":{"phone_number_id":"2"},"statuses":[{"id":"w"}]}}]},`, 1))
	for name, answer := range map[string]func(*kgo.Record, func(*kgo.Record, error)){
		"one part fails": func(r *kgo.Record, done func(*kgo.Record, error)) {
			if string(r.Key) == "1" {
				done(r, errors.New("no"))
				return
			}
			done(r, nil)
		},
		"one part never answers": func(r *kgo.Record, done func(*kgo.Record, error)) {
			if string(r.Key) == "2" {
				done(r, nil)
			}
		},
		"the queue is full": func(r *kgo.Record, done func(*kgo.Record, error)) { done(r, kgo.ErrMaxBuffered) },
	} {
		p := &fakeProducer{answer: answer}
		w := post(newIntake(t, p, nil), two, sign(two))
		if w.Code != 503 || w.Header().Get("Retry-After") == "" || len(p.records) != 2 {
			t.Errorf("%s: %d, %d records", name, w.Code, len(p.records))
		}
	}
	p := &fakeProducer{}
	if w := post(newIntake(t, p, nil), two, sign(two)); w.Code != 200 {
		t.Fatal(w.Code)
	}
	if p.records[0].Topic != deliveries.StatusesTopic || p.records[1].Topic != deliveries.Topic {
		t.Fatalf("topics %s, %s", p.records[0].Topic, p.records[1].Topic)
	}
}

func TestASignedDeliveryWithNothingInItIsAccepted(t *testing.T) {
	for _, body := range []string{"", "null", "not json", `{"entry":[]}`} {
		p := &fakeProducer{}
		if w := post(newIntake(t, p, nil), []byte(body), sign([]byte(body))); w.Code != 200 || len(p.records) != 0 {
			t.Errorf("%q: %d, %d records", body, w.Code, len(p.records))
		}
	}
}

func TestBodiesAreBounded(t *testing.T) {
	i := newIntake(t, &fakeProducer{}, nil)
	try := func(body io.Reader, length int64) int {
		r := httptest.NewRequest(http.MethodPost, Path, body)
		r.ContentLength = length
		w := httptest.NewRecorder()
		i.ServeHTTP(w, r)
		return w.Code
	}
	if got := try(bytes.NewReader(make([]byte, MaxBody+1)), -1); got != 413 {
		t.Errorf("too much without a length: %d", got)
	}
	if got := try(bytes.NewReader(make([]byte, MaxBody)), MaxBody); got != 401 { // read, then not signed
		t.Errorf("exactly the limit: %d", got)
	}
	if got := try(iotest.ErrReader(io.ErrUnexpectedEOF), 100); got != 400 {
		t.Errorf("cut off: %d", got)
	}
	if left := i.memory.left.Load(); left != i.memory.size {
		t.Errorf("%d bytes were not given back", i.memory.size-left)
	}
}

// 40 slow requests with large bodies want five times the memory there is: some are told to come back, none is lost silently.
// Strangers who announce much and send nothing: what they hold is what a small request holds, or a few hundred of them
// would leave no memory for Meta.
func TestAnAnnouncedBodyTakesNoMemoryUntilItArrives(t *testing.T) {
	i := newIntake(t, &fakeProducer{}, func(c *Config) { c.Memory = 16 << 20 })
	const strangers = 500
	release, waiting := make(chan struct{}), make(chan struct{}, strangers)
	var wg sync.WaitGroup
	for range strangers {
		wg.Go(func() {
			r := httptest.NewRequest(http.MethodPost, Path, readerFunc(func([]byte) (int, error) {
				waiting <- struct{}{}
				<-release
				return 0, io.ErrUnexpectedEOF
			}))
			r.ContentLength = 60_000
			i.ServeHTTP(httptest.NewRecorder(), r)
		})
	}
	for range strangers {
		select {
		case <-waiting:
		case <-time.After(10 * time.Second):
			t.Fatal("some were refused: the memory is gone")
		}
	}
	if got := post(i, message("1"), sign(message("1"))).Code; got != 200 {
		t.Errorf("Meta got %d", got)
	}
	close(release)
	wg.Wait()
}

type readerFunc func([]byte) (int, error)

func (f readerFunc) Read(b []byte) (int, error) { return f(b) }

func TestOverloadIsRefusedNotQueued(t *testing.T) {
	big := []byte(strings.Replace(string(message("1")), `"wamid.1"`, `"`+strings.Repeat("a", 1<<20)+`"`, 1))
	p := &fakeProducer{answer: func(r *kgo.Record, done func(*kgo.Record, error)) {
		time.AfterFunc(50*time.Millisecond, func() { done(r, nil) })
	}}
	i := newIntake(t, p, func(c *Config) { c.Memory = 32 << 20; c.Wait = 5 * time.Second })
	codes := make(chan int, 40)
	var wg sync.WaitGroup
	for range 40 {
		wg.Go(func() { codes <- post(i, big, sign(big)).Code })
	}
	wg.Wait()
	close(codes)
	count := map[int]int{}
	for c := range codes {
		count[c]++
	}
	if count[200] == 0 || count[503] == 0 || count[200]+count[503] != 40 || len(p.records) != count[200] {
		t.Fatalf("answers %v, %d records", count, len(p.records))
	}
	if left := i.memory.left.Load(); left != i.memory.size {
		t.Fatalf("%d bytes were not given back", i.memory.size-left)
	}
}

// The producer keeps the order in which it gets a number's records, so they must reach it in the order of their times.
func TestRecordsReachTheProducerInTheOrderOfTheirTimes(t *testing.T) {
	p := &fakeProducer{}
	i := newIntake(t, p, nil)
	var wg sync.WaitGroup
	for n := range 32 {
		wg.Go(func() {
			body := message(strconv.Itoa(n % 3))
			for range 50 {
				post(i, body, sign(body))
			}
		})
	}
	wg.Wait()
	if len(p.records) != 1600 {
		t.Fatalf("%d records", len(p.records))
	}
	last := ""
	for _, r := range p.records {
		d, err := deliveries.Read(r)
		if err != nil {
			t.Fatal(err)
		}
		if stamp := d.At.Format("20060102150405.000000") + d.ID.String(); stamp <= last {
			t.Fatalf("%s after %s", stamp, last)
		} else {
			last = stamp
		}
	}
}

func BenchmarkIntakeAStatus(b *testing.B) {
	i := newIntake(b, &fakeProducer{answer: func(r *kgo.Record, done func(*kgo.Record, error)) { done(r, nil) }}, nil)
	body := []byte(`{"object":"whatsapp_business_account","entry":[{"id":"106540000001","changes":[{"value":{"messaging_product":"whatsapp","metadata":{"display_phone_number":"15550000001","phone_number_id":"106540000002"},"statuses":[{"id":"wamid.HBgMMjAxMDAwMDAwMDAxFQIAERgSQTAwMDAwMDAwMDAwMDAwMDAwAA==","status":"delivered","timestamp":"1766600000","recipient_id":"201000000001","conversation":{"id":"abcdef0123456789abcdef0123456789","origin":{"type":"marketing"}},"pricing":{"billable":true,"pricing_model":"PMP","category":"marketing","type":"regular"}}]},"field":"messages"}]}]}`)
	signature := sign(body)
	b.ReportAllocs()
	b.RunParallel(func(pb *testing.PB) {
		for pb.Next() {
			if post(i, body, signature).Code != 200 {
				b.Error("not accepted")
			}
		}
	})
}
