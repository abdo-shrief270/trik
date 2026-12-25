// Package intake takes Meta's deliveries at Trik's own address (ADR 0017): it checks the signature over the raw body, cuts
// the delivery into one record per number and answers 200 once Redpanda has every record on disk. To a stranger, and to
// Meta, it answers what Laravel's WebhookController::meta() does.
package intake

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"math"
	"net/http"
	"net/netip"
	"regexp"
	"strconv"
	"sync"
	"time"
	"uuid"

	"github.com/twmb/franz-go/pkg/kgo"

	"trik.chat/services/internal/deliveries"
)

const (
	Path    = "/webhooks/whatsapp/meta_cloud"
	MaxBody = 5_242_880 // the same as config trik.max_body_bytes.whatsapp_webhooks, and the edge's

	perRequest = 16 << 10 // the connection, its buffers and a usual body
	perByte    = 3        // a body, what it becomes, and room to grow
)

type Producer interface {
	TryProduce(context.Context, *kgo.Record, func(*kgo.Record, error))
}

type Config struct {
	Secret  []byte
	Proxies []netip.Prefix
	Memory  int64         // for all requests in hand
	Wait    time.Duration // for Redpanda, then 503
}

type Intake struct {
	cfg      Config
	producer Producer
	log      *slog.Logger
	failures *failures
	memory   *budget

	// accept is held from taking a record's time until the record is in the producer's queue: records of one number
	// go to Redpanda, and later into the database, in the order of their times.
	accept sync.Mutex
	clock  deliveries.Clock

	warned struct {
		sync.Mutex
		at time.Time
	}
}

func New(cfg Config, producer Producer, log *slog.Logger) *Intake {
	i := &Intake{cfg: cfg, producer: producer, log: log, failures: newFailures(), memory: newBudget(cfg.Memory)}
	memoryInUse.Set(func() float64 { return float64(i.memory.size - i.memory.left.Load()) })
	return i
}

func (i *Intake) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	started := time.Now()
	a := i.answer(w.Header(), r)
	if a.wait > 0 {
		w.Header().Set("Retry-After", strconv.Itoa(int(math.Ceil(a.wait.Seconds()))))
	}
	a.write(w, r)
	answers.WithLabelValues(a.metric).Inc()
	seconds.WithLabelValues(a.metric).Observe(time.Since(started).Seconds())
}

func (i *Intake) answer(h http.Header, r *http.Request) answer {
	if r.URL.Path != Path {
		return notFound
	}
	if r.Method != http.MethodPost {
		h.Set("Allow", http.MethodPost)
		return notAllowed
	}
	if r.ContentLength > MaxBody {
		return tooLarge
	}
	from := clientAddr(r, i.cfg.Proxies)
	if wait := i.failures.wait(from); wait > 0 {
		return tooManyBadCalls.after(wait)
	}

	held := int64(0)
	hold := func(n int64) bool {
		if n <= held {
			return true
		}
		if !i.memory.take(n - held) {
			return false
		}
		held = n
		return true
	}
	defer func() { i.memory.give(held) }()
	if !hold(perRequest) {
		return busy
	}
	body, problem := read(r, hold)
	if problem != nil {
		return *problem
	}

	if !signed(body, r.Header.Get("X-Hub-Signature-256"), i.cfg.Secret) {
		i.failures.add(from)
		return badSignature
	}
	parts, err := deliveries.Split(body, deliveries.MaxRecord-4096)
	if err != nil {
		return tooLarge
	}
	bodyBytes.Observe(float64(len(body)))
	partsPerDelivery.Observe(float64(len(parts)))
	if len(parts) == 0 {
		return nothingInIt
	}
	if err := i.store(parts); err != nil {
		i.warn(err)
		return notStored
	}
	return accepted
}

// read takes the body in, never more of it in memory than hold allows.
func read(r *http.Request, hold func(int64) bool) ([]byte, *answer) {
	// one more, to see the end without growing. No more than this for an announcement: memory a stranger only announces,
	// and sends slowly, would be missing for Meta
	size := int64(4 << 10)
	if n := r.ContentLength; n >= 0 && n < size {
		size = n + 1
	}
	if !hold(size * perByte) {
		return nil, &busy
	}
	buf := make([]byte, 0, size)
	for {
		if len(buf) == cap(buf) {
			grown := min(2*cap(buf), MaxBody+1)
			if !hold(int64(grown) * perByte) {
				return nil, &busy
			}
			buf = append(make([]byte, 0, grown), buf...)
		}
		n, err := r.Body.Read(buf[len(buf):cap(buf)])
		buf = buf[:len(buf)+n]
		if len(buf) > MaxBody {
			return nil, &tooLarge
		}
		if errors.Is(err, io.EOF) {
			return buf, nil
		}
		if err != nil {
			return nil, &cutOff
		}
	}
}

func signed(body []byte, signature string, secret []byte) bool {
	if len(secret) == 0 {
		return false
	}
	mac := hmac.New(sha256.New, secret)
	mac.Write(body)
	want := make([]byte, 0, 7+64)
	want = hex.AppendEncode(append(want, "sha256="...), mac.Sum(nil))
	return hmac.Equal(want, []byte(signature))
}

var errWait = errors.New("no answer in time")

// store is done when Redpanda has every part, or fails when one of them isn't there in time. Meta sends the delivery again
// then, all of it: the parts that did arrive are stopped as Meta's repeats are.
func (i *Intake) store(parts []deliveries.Part) error {
	done := make(chan error, len(parts))
	i.accept.Lock()
	for _, p := range parts {
		id, at := i.clock.Next()
		// not the request's context: a visitor who hangs up must not pull a record out of the queue
		i.producer.TryProduce(context.Background(), deliveries.Record(p, id, at), func(_ *kgo.Record, err error) { done <- err })
	}
	i.accept.Unlock()

	late := time.NewTimer(i.cfg.Wait)
	defer late.Stop()
	for range parts {
		select {
		case err := <-done:
			if err != nil {
				return err
			}
		case <-late.C:
			return errWait
		}
	}
	for _, p := range parts {
		records.WithLabelValues(kind(p)).Inc()
	}
	return nil
}

func kind(p deliveries.Part) string {
	if p.Statuses {
		return "statuses"
	}
	return "messages"
}

// warn says that Redpanda doesn't take records, once in ten seconds: under load it is thousands of requests.
func (i *Intake) warn(err error) {
	reason := "failed"
	switch {
	case errors.Is(err, errWait), errors.Is(err, kgo.ErrRecordTimeout):
		reason = "timeout"
	case errors.Is(err, kgo.ErrMaxBuffered):
		reason = "queue_full"
	}
	refusals.WithLabelValues(reason).Inc()
	i.warned.Lock()
	defer i.warned.Unlock()
	if time.Since(i.warned.at) > 10*time.Second {
		i.warned.at = time.Now()
		i.log.Warn("deliveries are not stored; Meta sends them again", "reason", reason, "err", err)
	}
}

type answer struct {
	metric string
	status int
	code   string
	detail string
	wait   time.Duration
}

func (a answer) after(wait time.Duration) answer {
	a.wait = wait
	return a
}

var (
	accepted    = answer{metric: "accepted", status: 200}
	nothingInIt = answer{metric: "nothing_in_it", status: 200}

	badSignature    = answer{metric: "bad_signature", status: 401, code: "invalid-signature", detail: "Invalid signature."}
	tooManyBadCalls = answer{metric: "too_many_bad_calls", status: 429, code: "rate-limited", detail: "Too many invalid webhook deliveries."}
	tooLarge        = answer{metric: "too_large", status: 413, code: "payload-too-large", detail: "The request body is larger than " + strconv.Itoa(MaxBody) + " bytes."}
	notFound        = answer{metric: "other", status: 404, code: "not-found"}
	notAllowed      = answer{metric: "other", status: 405, code: "method-not-allowed"}
	cutOff          = answer{metric: "cut_off", status: 400, code: "bad-request", detail: "The request ended early."}
	busy            = answer{metric: "busy", status: 503, code: "unavailable", detail: "Try again shortly.", wait: time.Second}
	notStored       = answer{metric: "not_stored", status: 503, code: "unavailable", detail: "Try again shortly.", wait: time.Second}
)

var requestID = regexp.MustCompile(`^[A-Za-z0-9._-]{8,64}$`)

func (a answer) write(w http.ResponseWriter, r *http.Request) {
	id := r.Header.Get("X-Request-Id")
	if !requestID.MatchString(id) {
		id = uuid.NewV7().String()
	}
	h := w.Header()
	h.Set("X-Request-Id", id)
	h.Set("Cache-Control", "no-cache, private")
	h.Set("X-Content-Type-Options", "nosniff")
	h.Set("X-Frame-Options", "DENY")
	h.Set("Referrer-Policy", "no-referrer")
	h.Set("Cross-Origin-Resource-Policy", "same-site")
	if a.code == "" {
		h.Set("Content-Type", "application/json")
		w.WriteHeader(a.status)
		io.WriteString(w, `{"ok":true}`)
		return
	}
	h.Set("Content-Type", "application/problem+json")
	title := http.StatusText(a.status)
	if a.status == http.StatusRequestEntityTooLarge {
		title = "Content Too Large" // as Symfony names it
	}
	body, _ := json.Marshal(struct {
		Type      string `json:"type"`
		Title     string `json:"title"`
		Status    int    `json:"status"`
		Detail    string `json:"detail,omitempty"`
		Code      string `json:"code"`
		Instance  string `json:"instance"`
		RequestID string `json:"request_id"`
	}{"https://trik.chat/problems/" + a.code, title, a.status, a.detail, a.code, r.URL.Path, id})
	w.WriteHeader(a.status)
	w.Write(body)
}
