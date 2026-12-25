package main

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/hmac"
	crand "crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"math/big"
	"math/rand/v2"
	"net"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"
)

const (
	apiHost   = "api.load.test" // exists nowhere: a real server refuses it
	graphHost = "graph.load.test"
	path      = "/webhooks/whatsapp/meta_cloud"
	giveUp    = 10 * time.Minute // after the last message, how long a refused delivery is sent again
)

// plan is what tests/load/peak/trik.sh asks for.
type plan struct {
	Run     string   `json:"run"`
	Target  string   `json:"target"` // address:port of the edge
	Secret  string   `json:"secret"`
	Numbers []string `json:"numbers"` // Meta's phone number ids
	Seconds int      `json:"seconds"`

	CustomersPerSecond int `json:"customers_per_second"` // messages customers write
	SendsPerSecond     int `json:"sends_per_second"`     // campaign messages Trik will send, for the size of things only
	Contacts           int `json:"contacts"`             // customers per number

	AnswerMs   int       `json:"answer_ms"`   // the Graph API's usual answer time
	ReceiptsMs [3]int    `json:"receipts_ms"` // sent, delivered, read: after the answer
	Early      int       `json:"early"`       // of 100,000 sends: the receipts start before the answer
	Faults     faultRate `json:"faults"`
}

// faultRate: of 100,000 sends.
type faultRate struct {
	Throttled   int `json:"throttled"` // 429, not taken: the whole number pauses
	Refused     int `json:"refused"`   // 400, never deliverable
	Busy        int `json:"busy"`      // 500 with the API's own error, not taken: worth another try
	Gateway     int `json:"gateway"`   // 502 from something in between, half of them taken
	NeverAnswer int `json:"no_answer"` // taken, and the connection ends without an answer
}

type contact struct {
	number, id int
	phone      string
	taken      int // messages 1…taken got their 200; only one is on its way at a time, so this is the order to expect
}

type sent struct {
	number   int
	taken    int    // how often the customer got it: more than once is what must never happen
	wamid    string // the last one's
	answered bool
	receipts [3]bool // got their 200
}

type run struct {
	plan
	ctx    context.Context
	stop   context.CancelFunc
	client *http.Client
	secret []byte

	turns chan struct{} // one per call at a time: what waits for its turn waits here, where no clock runs
	began atomic.Int64  // unix nanoseconds; 0: not yet
	idle  chan *contact
	all   []*contact

	waiting atomic.Int64 // deliveries that haven't got their 200 yet
	overdue atomic.Int64 // messages no customer was free to write

	mu      sync.Mutex
	sends   map[string]*sent
	index   map[string]int
	perSec  map[[2]int]int // number, second: messages taken
	calls   int
	early   int
	faults  map[string]int
	errors  map[string]int // why there was no answer
	seconds [2][]tally     // customers' messages, receipts
}

// tally is one second of one kind of delivery.
type tally struct {
	acked, tries int
	answers      map[int]int // status; 0: no answer
	times        histogram   // of the calls that got a 200
}

func newRun(p plan) (*run, error) {
	host, _, err := net.SplitHostPort(p.Target)
	if err != nil || net.ParseIP(host) == nil {
		return nil, errors.New("target must be an IP address and a port: this never calls a name that somebody could own")
	}
	if len(p.Secret) < 16 || len(p.Numbers) == 0 || p.Seconds < 1 || p.Contacts < 1 || p.Contacts > 99_999 || len(p.Numbers) > 999 {
		return nil, errors.New("the plan is not complete")
	}
	r := &run{plan: p, secret: []byte(p.Secret), sends: map[string]*sent{}, index: map[string]int{}, perSec: map[[2]int]int{}, faults: map[string]int{}, errors: map[string]int{}}
	r.ctx, r.stop = context.WithCancel(context.Background())
	// enough for every delivery to take a fifth of a second; many more would only keep a server down that is in trouble
	calls := 100 + (p.CustomersPerSecond+3*p.SendsPerSecond)/5
	r.turns = make(chan struct{}, calls)
	t := &http.Transport{
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{Timeout: 5 * time.Second}).DialContext(ctx, "tcp", p.Target)
		},
		TLSClientConfig:     &tls.Config{ServerName: apiHost, InsecureSkipVerify: true, ClientSessionCache: tls.NewLRUClientSessionCache(calls)}, // the test's own certificate
		TLSNextProto:        map[string]func(string, *tls.Conn) http.RoundTripper{},                                                              // HTTP/1.1, many connections, as a CDN keeps them
		MaxIdleConnsPerHost: calls, MaxConnsPerHost: calls, IdleConnTimeout: 90 * time.Second, TLSHandshakeTimeout: 10 * time.Second,
	}
	r.client = &http.Client{Transport: t, Timeout: 15 * time.Second}
	for i, number := range p.Numbers {
		r.index[number] = i
		for c := range p.Contacts {
			r.all = append(r.all, &contact{number: i, id: c, phone: fmt.Sprintf("2015%03d%05d", i, c)})
		}
	}
	rand.Shuffle(len(r.all), func(i, j int) { r.all[i], r.all[j] = r.all[j], r.all[i] })
	r.idle = make(chan *contact, len(r.all))
	for _, c := range r.all {
		r.idle <- c
	}
	return r, nil
}

func (r *run) start() {
	if !r.began.CompareAndSwap(0, time.Now().UnixNano()) {
		return
	}
	go func() { // the customers: what is due by now, whatever happened to what was written before; the first seconds slowly, as a day begins
		tick := time.NewTicker(5 * time.Millisecond)
		defer tick.Stop()
		written, began := 0, time.Unix(0, r.began.Load())
		for written < r.CustomersPerSecond*r.Seconds {
			select {
			case <-r.ctx.Done():
				return
			case <-tick.C:
			}
			due := min(r.due(time.Since(began).Seconds()), r.CustomersPerSecond*r.Seconds)
			for ; written < due; written++ {
				select {
				case c := <-r.idle:
					go r.write(c)
					continue
				default:
				}
				break // everybody waits for an answer: later
			}
			r.overdue.Store(int64(due - written))
		}
	}()
}

// due is how many messages were to be written by then: the rate grows for the first ten seconds, or a tenth of a short run.
func (r *run) due(seconds float64) int {
	slow := min(10, float64(r.Seconds)/10)
	if seconds < slow {
		return int(float64(r.CustomersPerSecond) * seconds * seconds / (2 * slow))
	}
	return int(float64(r.CustomersPerSecond) * (seconds - slow/2))
}

func (r *run) write(c *contact) {
	n := c.taken + 1
	value := map[string]any{
		"contacts": []any{map[string]any{"profile": map[string]any{"name": "Load " + c.phone}, "wa_id": c.phone}},
		"messages": []any{map[string]any{"from": c.phone, "id": id(r.Run, c.number, c.id, n), "timestamp": fmt.Sprint(time.Now().Unix()), "type": "text",
			"text": map[string]any{"body": fmt.Sprintf("Message %d of a load test. رسالة رقم %d", n, n)}}},
	}
	if r.deliver(0, r.Numbers[c.number], value) {
		r.mu.Lock()
		c.taken = n
		r.mu.Unlock()
		r.idle <- c // until here this customer was busy: their next message can't overtake this one
	}
}

// deliver sends one delivery until it gets its 200, as Meta does (Meta waits longer between tries).
func (r *run) deliver(kind int, number string, value map[string]any) bool {
	value["messaging_product"], value["metadata"] = "whatsapp", map[string]any{"display_phone_number": number, "phone_number_id": number}
	body, _ := json.Marshal(map[string]any{"object": "whatsapp_business_account", "entry": []any{map[string]any{"id": "load", "changes": []any{map[string]any{"field": "messages", "value": value}}}}})
	mac := hmac.New(sha256.New, r.secret)
	mac.Write(body)
	signature := "sha256=" + hex.EncodeToString(mac.Sum(nil))
	r.waiting.Add(1)
	for wait := 500 * time.Millisecond; ; wait = min(2*wait, 30*time.Second) {
		select {
		case <-r.ctx.Done():
			return false
		case r.turns <- struct{}{}:
		}
		asked := time.Now()
		status := r.call(body, signature)
		<-r.turns
		if r.ctx.Err() != nil {
			return false // cut off by the end of the run, not by Trik
		}
		r.count(kind, asked, status)
		if status == http.StatusOK {
			r.waiting.Add(-1)
			return true
		}
		if r.elapsed() > time.Duration(r.Seconds)*time.Second+giveUp {
			return false
		}
		select {
		case <-r.ctx.Done():
			return false
		case <-time.After(wait/2 + rand.N(wait)):
		}
	}
}

func (r *run) call(body []byte, signature string) int {
	req, _ := http.NewRequestWithContext(r.ctx, http.MethodPost, "https://"+apiHost+path, bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Hub-Signature-256", signature)
	res, err := r.client.Do(req)
	if err != nil {
		r.mu.Lock()
		r.errors[why(err)]++
		r.mu.Unlock()
		return 0
	}
	defer res.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(res.Body, 64<<10))
	return res.StatusCode
}

func why(err error) string {
	var timeout net.Error
	switch {
	case errors.As(err, &timeout) && timeout.Timeout():
		return "timeout"
	case errors.Is(err, syscall.ECONNREFUSED):
		return "refused"
	case errors.Is(err, syscall.EADDRNOTAVAIL):
		return "no port left on this machine"
	case errors.Is(err, syscall.ECONNRESET), errors.Is(err, io.EOF), errors.Is(err, syscall.EPIPE):
		return "cut off"
	}
	return "other"
}

func (r *run) elapsed() time.Duration {
	if began := r.began.Load(); began > 0 {
		return time.Since(time.Unix(0, began))
	}
	return 0
}

func (r *run) count(kind int, asked time.Time, status int) {
	took := time.Since(asked)
	second := max(0, int(asked.Sub(time.Unix(0, r.began.Load())).Seconds()))
	r.mu.Lock()
	defer r.mu.Unlock()
	for len(r.seconds[kind]) <= second {
		r.seconds[kind] = append(r.seconds[kind], tally{answers: map[int]int{}})
	}
	t := &r.seconds[kind][second]
	t.tries++
	t.answers[status]++
	if status == http.StatusOK {
		t.acked++
		t.times.add(took)
	}
}

// graph is the Graph API: one campaign message.
func (r *run) graph(w http.ResponseWriter, req *http.Request) {
	number, known := r.index[req.PathValue("number")]
	var message struct {
		To string `json:"to"`
	}
	if err := json.NewDecoder(io.LimitReader(req.Body, 1<<20)).Decode(&message); err != nil || !known || message.To == "" || req.Header.Get("Authorization") != "Bearer load-test" {
		answer(w, http.StatusBadRequest, 100, "Invalid parameter")
		return
	}
	// 0.5 to 1.5 times the usual time, one in a hundred much slower
	wait := time.Duration(float64(r.AnswerMs)*(0.5+rand.Float64())) * time.Millisecond
	if rand.N(100) == 0 {
		wait *= 5
	}
	fault := r.fault()
	taken := fault == "" || fault == "no answer" || (fault == "gateway" && rand.N(2) == 0)
	r.mu.Lock()
	r.calls++
	if fault != "" {
		r.faults[fault]++
	}
	wamid := ""
	if taken {
		s := r.sends[message.To]
		if s == nil {
			s = &sent{number: number}
			r.sends[message.To] = s
		}
		s.taken++
		wamid = id(r.Run, "s", message.To, s.taken)
		s.wamid, s.answered = wamid, fault == ""
		r.perSec[[2]int{number, int(r.elapsed().Seconds())}]++
	}
	r.mu.Unlock()
	if taken {
		after, receipts := wait, r.ReceiptsMs
		if rand.N(100_000) < r.Early { // the receipts take another road than the answer: "sent" is there before it, for one in three all of them
			r.mu.Lock()
			r.early++
			r.mu.Unlock()
			after, receipts[0] = wait/3, 0
			if rand.N(3) == 0 {
				receipts = [3]int{}
			}
		}
		go r.receipts(req.PathValue("number"), message.To, wamid, after, receipts)
	}
	time.Sleep(wait)
	switch fault {
	case "throttled":
		w.Header().Set("Retry-After", "2")
		answer(w, http.StatusTooManyRequests, 130429, "Rate limit hit")
	case "refused":
		answer(w, http.StatusBadRequest, 131026, "Message undeliverable")
	case "busy":
		answer(w, http.StatusInternalServerError, 131016, "Service temporarily unavailable")
	case "gateway":
		http.Error(w, "<html>502 Bad Gateway</html>", http.StatusBadGateway)
	case "no answer":
		panic(http.ErrAbortHandler)
	default:
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"messaging_product": "whatsapp", "contacts": []any{map[string]string{"input": message.To, "wa_id": message.To}}, "messages": []any{map[string]string{"id": wamid}}})
	}
}

func (r *run) fault() string {
	n, f := rand.N(100_000), r.Faults
	for _, x := range []struct {
		rate int
		name string
	}{{f.Throttled, "throttled"}, {f.Refused, "refused"}, {f.Busy, "busy"}, {f.Gateway, "gateway"}, {f.NeverAnswer, "no answer"}} {
		if n -= x.rate; n < 0 {
			return x.name
		}
	}
	return ""
}

func answer(w http.ResponseWriter, status, code int, message string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"error": map[string]any{"message": message, "code": code, "type": "OAuthException"}})
}

func (r *run) receipts(number, to, wamid string, after time.Duration, receipts [3]int) {
	for i, status := range []string{"sent", "delivered", "read"} {
		at := after + time.Duration(receipts[i])*time.Millisecond
		go func() {
			time.Sleep(at)
			receipt := map[string]any{"id": wamid, "status": status, "timestamp": fmt.Sprint(time.Now().Unix()), "recipient_id": to,
				"pricing": map[string]any{"billable": true, "pricing_model": "PMP", "type": "regular", "category": "marketing"}}
			if r.deliver(1, number, map[string]any{"statuses": []any{receipt}}) {
				r.mu.Lock()
				if s := r.sends[to]; s.wamid == wamid {
					s.receipts[i] = true
				}
				r.mu.Unlock()
			}
		}()
	}
}

// truth is what Trik's database must agree with, a line each: `c` a customer and how many of their messages got a 200;
// `s` who got a campaign message, how often, its id, whether Trik was told, and which receipts got a 200.
func (r *run) truth(w io.Writer) {
	r.mu.Lock()
	defer r.mu.Unlock()
	flag := map[bool]string{true: "1", false: "0"}
	for _, c := range r.all {
		if c.taken > 0 {
			fmt.Fprintf(w, "c %d.%d %d\n", c.number, c.id, c.taken)
		}
	}
	for to, s := range r.sends {
		fmt.Fprintf(w, "s %s %d %s %s %s%s%s\n", to, s.taken, s.wamid, flag[s.answered], flag[s.receipts[0]], flag[s.receipts[1]], flag[s.receipts[2]])
	}
}

type figures struct {
	Acked   int            `json:"acked"`
	Tries   int            `json:"tries"`
	Answers map[string]int `json:"answers"`
	P50     float64        `json:"p50_ms"`
	P95     float64        `json:"p95_ms"`
	P99     float64        `json:"p99_ms"`
	Second  []int          `json:"per_second"`
}

func (r *run) state(without [][2]int) map[string]any {
	r.mu.Lock()
	defer r.mu.Unlock()
	out := map[string]any{"elapsed": r.elapsed().Seconds(), "waiting": r.waiting.Load(), "overdue": r.overdue.Load(), "calls": r.calls, "early": r.early, "errors": r.errors, "faults": r.faults, "recipients": len(r.sends)}
	busiest, taken := 0, []int{}
	for k, n := range r.perSec {
		busiest = max(busiest, n)
		for len(taken) <= k[1] {
			taken = append(taken, 0)
		}
		taken[k[1]] += n
	}
	out["sends_per_second"], out["busiest_number_per_second"] = taken, busiest
	for kind, name := range []string{"customers", "receipts"} {
		f, times := figures{Answers: map[string]int{}, Second: []int{}}, histogram{}
		for i, t := range r.seconds[kind] {
			f.Acked, f.Tries, f.Second = f.Acked+t.acked, f.Tries+t.tries, append(f.Second, t.acked)
			for status, n := range t.answers {
				f.Answers[fmt.Sprint(status)] += n
			}
			calm := true
			for _, s := range without {
				calm = calm && (i < s[0] || i > s[1])
			}
			if calm {
				times.merge(t.times)
			}
		}
		f.P50, f.P95, f.P99 = times.at(.5), times.at(.95), times.at(.99)
		out[name] = f
	}
	return out
}

// histogram counts times in steps of 5%, from 0.1 ms up.
type histogram []int

const step = 1.05

var limits = func() (out []time.Duration) {
	for at := float64(100 * time.Microsecond); at < float64(time.Minute); at *= step {
		out = append(out, time.Duration(at))
	}
	return out
}()

func (h *histogram) add(d time.Duration) {
	lo, hi := 0, len(limits)-1
	for lo < hi {
		if mid := (lo + hi) / 2; limits[mid] >= d {
			hi = mid
		} else {
			lo = mid + 1
		}
	}
	h.grow(lo + 1)
	(*h)[lo]++
}

func (h *histogram) grow(n int) {
	for len(*h) < n {
		*h = append(*h, 0)
	}
}

func (h *histogram) merge(other histogram) {
	h.grow(len(other))
	for i, n := range other {
		(*h)[i] += n
	}
}

// at gives the time in milliseconds under which this share of the calls stayed.
func (h histogram) at(share float64) float64 {
	total := 0
	for _, n := range h {
		total += n
	}
	seen := 0
	for i, n := range h {
		if seen += n; n > 0 && float64(seen) >= share*float64(total) {
			return float64(limits[i].Microseconds()) / 1000
		}
	}
	return 0
}

// certificate makes the certificate of the Graph API that doesn't exist; it is its own authority, which the test's dispatcher trusts.
func certificate() (tls.Certificate, []byte, error) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), crand.Reader)
	if err != nil {
		return tls.Certificate{}, nil, err
	}
	t := &x509.Certificate{SerialNumber: big.NewInt(time.Now().UnixNano()), Subject: pkix.Name{CommonName: graphHost}, DNSNames: []string{graphHost},
		NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(7 * 24 * time.Hour), IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign | x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
	der, err := x509.CreateCertificate(crand.Reader, t, t, &key.PublicKey, key)
	if err != nil {
		return tls.Certificate{}, nil, err
	}
	ca := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}, []byte(strings.TrimSpace(string(ca)) + "\n"), nil
}
