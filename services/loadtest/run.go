package main

import (
	"bytes"
	"cmp"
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
	"math"
	"math/big"
	"math/rand/v2"
	"net"
	"net/http"
	"runtime"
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
	inARow    = 4                // messages a customer writes one right after the other, as people do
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
	Again      int       `json:"again"`       // of 100,000 deliveries that got their 200: Meta sends them once more all the same
	Faults     faultRate `json:"faults"`
}

// faultRate: of 100,000 sends.
type faultRate struct {
	Throttled   int `json:"throttled"` // 429, not taken: the whole number pauses
	Refused     int `json:"refused"`   // 400, never deliverable
	Busy        int `json:"busy"`      // 500 with the API's own error, not taken: worth another try
	Gateway     int `json:"gateway"`   // 502 from something in between, half of them taken
	NeverAnswer int `json:"no_answer"` // taken, and the connection ends without an answer
	Hang        int `json:"hang"`      // taken, and nothing is said until the caller gives up
}

type contact struct {
	number, id int
	phone      string
	taken      int // messages 1…taken got their 200; only one is on its way at a time, so this is the order to expect
	more       int // messages left to write in a row
}

type sent struct {
	number   int
	taken    int    // how often the customer got it: more than once is what must never happen
	wamid    string // the last one's
	answered bool
	refused  bool    // Meta said no, for good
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
	next  chan *contact // customers in the middle of several messages: they go first
	all   []*contact

	waiting atomic.Int64 // deliveries that haven't got their 200 yet
	coming  atomic.Int64 // receipts, and deliveries to send again, whose moment is still to come: the run isn't over
	overdue atomic.Int64 // messages no customer was free to write
	busiest atomic.Int64 // the most calls there ever were at a time; as many as turns: Trik was too slow for more

	mu     sync.Mutex
	sends  map[string]*sent
	index  map[string]int
	perSec map[[2]int]int // number, second: messages taken
	calls  int
	others int // calls that didn't come from a Go program: Laravel sent them itself
	early  int
	again  int

	cpusMost, worked float64 // CPUs this program used in its busiest seconds: near the machine's, Meta is the slow one
	looked           time.Time
	faults           map[string]int
	errors           map[string]int // why there was no answer
	seconds          [2][]tally     // customers' messages, receipts
}

// tally is one second of one kind of delivery.
type tally struct {
	acked, tries int
	answers      map[int]int // status; 0: no answer
	times        histogram   // of the calls that got a 200
	late         histogram   // from when a call was due to when it began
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
	r.idle, r.next = make(chan *contact, len(r.all)), make(chan *contact, len(r.all))
	for _, c := range r.all {
		c.more = inARow - 1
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
				c := r.free()
				if c == nil {
					break // everybody waits for an answer: later
				}
				go r.write(c, began.Add(r.at(written+1)))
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

// at is when a message is due: due() the other way round. What a slow answer holds up is late from here on, not from when it could begin at last.
func (r *run) at(message int) time.Duration {
	slow, rate := min(10, float64(r.Seconds)/10), float64(r.CustomersPerSecond)
	seconds := float64(message)/rate + slow/2
	if seconds < slow {
		seconds = math.Sqrt(2 * slow * float64(message) / rate)
	}
	return time.Duration(seconds * float64(time.Second))
}

// free is who writes next: one with more to say, at once after the last answer, before one who begins.
func (r *run) free() *contact {
	select {
	case c := <-r.next:
		return c
	default:
	}
	select {
	case c := <-r.idle:
		return c
	default:
		return nil
	}
}

func (r *run) write(c *contact, due time.Time) {
	n := c.taken + 1
	value := map[string]any{
		"contacts": []any{map[string]any{"profile": map[string]any{"name": "Load " + c.phone}, "wa_id": c.phone}},
		"messages": []any{map[string]any{"from": c.phone, "id": id(r.Run, c.number, c.id, n), "timestamp": fmt.Sprint(time.Now().Unix()), "type": "text",
			"text": map[string]any{"body": fmt.Sprintf("Message %d of a load test. رسالة رقم %d", n, n)}}},
	}
	r.waiting.Add(1)
	if r.deliver(0, r.Numbers[c.number], value, due) {
		r.mu.Lock()
		c.taken = n
		r.mu.Unlock()
		// until here this customer was busy: their next message can't overtake this one
		if c.more--; c.more >= 0 {
			r.next <- c
		} else {
			c.more = inARow - 1
			r.idle <- c
		}
	}
}

// deliver sends one delivery until it gets its 200, as Meta does (Meta waits longer between tries). The caller counted it as waiting.
func (r *run) deliver(kind int, number string, value map[string]any, due time.Time) bool {
	value["messaging_product"], value["metadata"] = "whatsapp", map[string]any{"display_phone_number": number, "phone_number_id": number}
	body, _ := json.Marshal(map[string]any{"object": "whatsapp_business_account", "entry": []any{map[string]any{"id": "load", "changes": []any{map[string]any{"field": "messages", "value": value}}}}})
	mac := hmac.New(sha256.New, r.secret)
	mac.Write(body)
	signature := "sha256=" + hex.EncodeToString(mac.Sum(nil))
	for wait := 500 * time.Millisecond; ; wait = min(2*wait, 30*time.Second) {
		select {
		case <-r.ctx.Done():
			return false
		case r.turns <- struct{}{}:
		}
		asked := time.Now()
		if now := int64(len(r.turns)); now > r.busiest.Load() {
			r.busiest.Store(now) // two at the same moment may lose one: near enough
		}
		status := r.call(body, signature)
		<-r.turns
		if r.ctx.Err() != nil {
			return false // cut off by the end of the run, not by Trik
		}
		r.count(kind, due, asked, status)
		if status == http.StatusOK {
			r.waiting.Add(-1)
			if rand.N(100_000) < r.Again {
				r.coming.Add(1)
				go r.repeat(body, signature)
			}
			return true
		}
		if r.elapsed() > time.Duration(r.Seconds)*time.Second+giveUp {
			return false
		}
		pause := wait/2 + rand.N(wait)
		due = time.Now().Add(pause)
		select {
		case <-r.ctx.Done():
			return false
		case <-time.After(pause):
		}
	}
}

// repeat sends a delivery again that already got its 200, seconds later: Meta promises "at least once", not "once".
func (r *run) repeat(body []byte, signature string) {
	defer r.coming.Add(-1)
	select {
	case <-r.ctx.Done():
		return
	case <-time.After(time.Second + rand.N(4*time.Second)):
	}
	if r.call(body, signature) == http.StatusOK {
		r.mu.Lock()
		r.again++
		r.mu.Unlock()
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

// count adds a call to the second it began in; its time runs from when it was due, waiting on this side included.
func (r *run) count(kind int, due, asked time.Time, status int) {
	took := time.Since(due)
	second := max(0, int(asked.Sub(time.Unix(0, r.began.Load())).Seconds()))
	r.mu.Lock()
	defer r.mu.Unlock()
	for len(r.seconds[kind]) <= second {
		r.seconds[kind] = append(r.seconds[kind], tally{answers: map[int]int{}})
	}
	t := &r.seconds[kind][second]
	t.tries++
	t.answers[status]++
	t.late.add(asked.Sub(due))
	if status == http.StatusOK {
		t.acked++
		t.times.add(took)
	}
}

// graph is the Graph API: one campaign message.
func (r *run) graph(w http.ResponseWriter, req *http.Request) {
	number, known := r.index[req.PathValue("number")]
	var message struct {
		To  string `json:"to"`
		Tag string `json:"biz_opaque_callback_data"`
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
	taken := fault == "" || fault == "no answer" || fault == "hang" || (fault == "gateway" && rand.N(2) == 0)
	r.mu.Lock()
	r.calls++
	if !strings.HasPrefix(req.UserAgent(), "Go-http-client/") {
		r.others++
	}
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
	} else if fault == "refused" {
		if r.sends[message.To] == nil {
			r.sends[message.To] = &sent{number: number}
		}
		r.sends[message.To].refused = true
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
		r.coming.Add(3)
		r.receipts(req.PathValue("number"), message.To, wamid, message.Tag, time.Now().Add(after), receipts)
	}
	time.Sleep(wait)
	switch fault {
	case "throttled":
		if rand.N(2) == 0 {
			answer(w, http.StatusBadRequest, 131056, "Pair rate limit hit")
			return
		}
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
	case "hang":
		select {
		case <-req.Context().Done():
		case <-r.ctx.Done():
		}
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
	}{{f.Throttled, "throttled"}, {f.Refused, "refused"}, {f.Busy, "busy"}, {f.Gateway, "gateway"}, {f.NeverAnswer, "no answer"}, {f.Hang, "hang"}} {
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

// tag is what the sender gave along: Meta gives it back with every status.
func (r *run) receipts(number, to, wamid, tag string, answer time.Time, receipts [3]int) {
	for i, status := range []string{"sent", "delivered", "read"} {
		due := answer.Add(time.Duration(receipts[i]) * time.Millisecond)
		go func() {
			time.Sleep(time.Until(due))
			r.waiting.Add(1)
			r.coming.Add(-1)
			receipt := map[string]any{"id": wamid, "status": status, "timestamp": fmt.Sprint(time.Now().Unix()), "recipient_id": to,
				"pricing": map[string]any{"billable": true, "pricing_model": "PMP", "type": "regular", "category": "marketing"}}
			if tag != "" {
				receipt["biz_opaque_callback_data"] = tag
			}
			if r.deliver(1, number, map[string]any{"statuses": []any{receipt}}, due) {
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
// `s` who was called for a campaign message, how often they got it, its id, whether Trik was told, which receipts got a 200, and
// whether Meta refused it for good.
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
		fmt.Fprintf(w, "s %s %d %s %s %s%s%s %s\n", to, s.taken, cmp.Or(s.wamid, "-"), flag[s.answered], flag[s.receipts[0]], flag[s.receipts[1]], flag[s.receipts[2]], flag[s.refused])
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
	if now, worked := time.Now(), cpuSeconds(); now.Sub(r.looked) > 2*time.Second { // since the last look
		if !r.looked.IsZero() {
			r.cpusMost = max(r.cpusMost, (worked-r.worked)/now.Sub(r.looked).Seconds())
		}
		r.looked, r.worked = now, worked
	}
	out := map[string]any{"elapsed": r.elapsed().Seconds(), "waiting": r.waiting.Load(), "coming": r.coming.Load(), "overdue": r.overdue.Load(), "calls": r.calls, "calls_by_laravel": r.others, "early": r.early, "errors": r.errors, "faults": r.faults, "sent_again": r.again,
		"calls_at_once": r.busiest.Load(), "calls_at_most": cap(r.turns), "cpus_most": r.cpusMost, "cpus": runtime.NumCPU()}
	busiest, taken := 0, []int{}
	for k, n := range r.perSec {
		busiest = max(busiest, n)
		for len(taken) <= k[1] {
			taken = append(taken, 0)
		}
		taken[k[1]] += n
	}
	out["sends_per_second"], out["busiest_number_per_second"] = taken, busiest
	late := histogram{}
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
				late.merge(t.late)
			}
		}
		f.P50, f.P95, f.P99 = times.at(.5), times.at(.95), times.at(.99)
		out[name] = f
	}
	out["late_p99_ms"] = late.at(.99)
	return out
}

// cpuSeconds is what this program worked so far.
func cpuSeconds() float64 {
	var u syscall.Rusage
	_ = syscall.Getrusage(syscall.RUSAGE_SELF, &u)
	return time.Duration(u.Utime.Nano() + u.Stime.Nano()).Seconds()
}

// histogram counts times in steps of 5%, from 0.1 ms up.
type histogram []int

const step = 1.05

var limits = func() (out []time.Duration) {
	for at := float64(100 * time.Microsecond); at < float64(time.Hour); at *= step {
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
