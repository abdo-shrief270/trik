package main

import (
	"bytes"
	"compress/gzip"
	"crypto/hmac"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

const testSecret = "load-test-secret-of-this-test"

// trik is an intake that refuses every third call at first and remembers what it took.
type trik struct {
	sync.Mutex
	calls    int
	messages []string
	receipts map[string][]string
	bodies   map[string]int // how often each delivery got its 200
	slow     time.Duration
	noTag    int // receipts without what was sent along with their message
}

func (s *trik) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(r.Body)
	mac := hmac.New(sha256.New, []byte(testSecret))
	mac.Write(body)
	time.Sleep(s.slow)
	s.Lock()
	defer s.Unlock()
	s.calls++
	if r.Header.Get("X-Hub-Signature-256") != "sha256="+hex.EncodeToString(mac.Sum(nil)) || r.URL.Path != path || r.Host != apiHost {
		w.WriteHeader(http.StatusUnauthorized)
		return
	}
	if s.slow == 0 && s.calls%3 == 0 && s.calls < 100 { // then it is well again: a test that waits longer and longer proves nothing more
		w.WriteHeader(http.StatusServiceUnavailable)
		return
	}
	if s.bodies != nil {
		if s.bodies[string(body)]++; s.bodies[string(body)] > 1 {
			return // the second time: an intake takes it, the inbox shows it once
		}
	}
	var d struct {
		Entry []struct {
			Changes []struct {
				Value struct {
					Messages []struct{ ID string }
					Statuses []struct {
						ID, Status string
						Tag        string `json:"biz_opaque_callback_data"`
					}
				}
			}
		}
	}
	_ = json.Unmarshal(body, &d)
	for _, m := range d.Entry[0].Changes[0].Value.Messages {
		s.messages = append(s.messages, m.ID)
	}
	for _, x := range d.Entry[0].Changes[0].Value.Statuses {
		s.receipts[x.ID] = append(s.receipts[x.ID], x.Status)
		if to, ours := strings.CutPrefix(x.ID, "wamid.load.t.s."); ours && x.Tag != "tag of "+strings.Split(to, ".")[0] {
			s.noTag++
		}
	}
}

func TestItTellsTheTruthAboutWhatItDid(t *testing.T) {
	intake := &trik{receipts: map[string][]string{}, bodies: map[string]int{}}
	edge := httptest.NewTLSServer(intake)
	defer edge.Close()
	m := &meta{token: "secret-token"}
	srv := httptest.NewTLSServer(m.routes())
	defer srv.Close()
	client := &http.Client{Transport: &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}}}
	ask := func(method, at, token string, body any) (int, []byte) {
		raw, _ := json.Marshal(body)
		req, _ := http.NewRequest(method, srv.URL+at, bytes.NewReader(raw))
		req.Header.Set("Authorization", "Bearer "+token)
		res, err := client.Do(req)
		if err != nil {
			return 0, nil
		}
		defer res.Body.Close()
		out, _ := io.ReadAll(res.Body)
		return res.StatusCode, out
	}
	if code, _ := ask("POST", "/start", "wrong", nil); code != http.StatusForbidden {
		t.Fatalf("a stranger got %d", code)
	}
	p := plan{Run: "t", Target: "trik.chat:443", Secret: testSecret, Numbers: []string{"100", "200"}, Seconds: 2, CustomersPerSecond: 60, Contacts: 20, AnswerMs: 10, ReceiptsMs: [3]int{1, 2, 3}, Early: 100_000, Again: 20_000}
	if code, _ := ask("POST", "/plan", m.token, p); code != http.StatusBadRequest {
		t.Fatalf("a plan against a real name got %d", code)
	}
	p.Target = strings.TrimPrefix(edge.URL, "https://")
	if code, why := ask("POST", "/plan", m.token, p); code != http.StatusOK {
		t.Fatalf("%d %s", code, why)
	}
	ask("POST", "/start", m.token, nil)

	// two campaign messages, one of them to the same customer again: the test must be able to see that
	for _, to := range []string{"201", "202", "202"} {
		if code, out := ask("POST", "/v24.0/100/messages", "load-test", map[string]string{"to": to, "biz_opaque_callback_data": "tag of " + to}); code != 200 || !strings.Contains(string(out), "wamid.load.t.s."+to) {
			t.Fatalf("%d %s", code, out)
		}
	}
	var state struct {
		Elapsed             float64
		Waiting, Overdue    int
		Coming              int
		Again               int `json:"sent_again"`
		Customers, Receipts figures
	}
	for end := time.Now().Add(20 * time.Second); time.Now().Before(end); time.Sleep(50 * time.Millisecond) {
		_, out := ask("GET", "/state?without=0-0", m.token, nil)
		if err := json.Unmarshal(out, &state); err != nil {
			t.Fatal(err)
		}
		if state.Elapsed > 2.5 && state.Waiting+state.Coming == 0 && state.Receipts.Acked == 9 {
			break
		}
	}
	if state.Customers.Acked != 120 || state.Receipts.Acked != 9 || state.Overdue != 0 || state.Customers.Answers["503"] == 0 || state.Customers.P99 < state.Customers.P50 {
		t.Fatalf("%+v", state)
	}
	_, packed := ask("GET", "/truth", m.token, nil)
	z, err := gzip.NewReader(bytes.NewReader(packed))
	if err != nil {
		t.Fatal(err)
	}
	truth, _ := io.ReadAll(z)
	want := map[string]int{} // customer: messages in a row
	for _, id := range intake.messages {
		var number, contact, n int
		if _, err := fmt.Sscanf(strings.ReplaceAll(strings.TrimPrefix(id, "wamid.load.t."), ".", " "), "%d %d %d", &number, &contact, &n); err != nil {
			t.Fatal(id, err)
		}
		who := fmt.Sprintf("%d.%d", number, contact)
		if want[who]++; want[who] != n {
			t.Fatalf("%s wrote message %d before %d", who, n, want[who])
		}
	}
	lines := strings.Split(strings.TrimSpace(string(truth)), "\n")
	customers, twice, wrote := 0, 0, 0
	for _, n := range intake.bodies {
		wrote++
		twice += n - 1
	}
	if state.Again == 0 || twice != state.Again {
		t.Errorf("%d of %d deliveries came again, the state says %d", twice, wrote, state.Again)
	}
	for _, line := range lines {
		f := strings.Fields(line)
		if f[0] == "c" {
			customers++
			if fmt.Sprint(want[f[1]]) != f[2] {
				t.Errorf("%s: %d were taken", line, want[f[1]])
			}
		}
	}
	if customers != len(want) {
		t.Errorf("%d customers in the truth, %d wrote", customers, len(want))
	}
	if intake.noTag > 0 {
		t.Errorf("%d receipts don't give back what came with their message", intake.noTag)
	}
	for _, line := range []string{"s 201 1 wamid.load.t.s.201.1 1 111 0", "s 202 2 wamid.load.t.s.202.2 1 111 0"} {
		if !strings.Contains(string(truth), line+"\n") {
			t.Errorf("%q isn't in the truth", line)
		}
	}
}

func TestFaultsComeAtTheirRate(t *testing.T) {
	r := &run{plan: plan{Faults: faultRate{Throttled: 10_000, Refused: 20_000, Busy: 5_000, Gateway: 5_000, NeverAnswer: 10_000, Hang: 5_000}}}
	got := map[string]int{}
	for range 100_000 {
		got[r.fault()]++
	}
	for name, want := range map[string]int{"throttled": 10_000, "refused": 20_000, "busy": 5_000, "gateway": 5_000, "no answer": 10_000, "hang": 5_000, "": 45_000} {
		if n := got[name]; n < want*9/10 || n > want*11/10 {
			t.Errorf("%q came %d times, not about %d", name, n, want)
		}
	}
}

func TestPercentiles(t *testing.T) {
	var h histogram
	for i := range 1000 {
		h.add(time.Duration(i+1) * time.Millisecond)
	}
	for share, want := range map[float64]float64{.5: 500, .95: 950, .99: 990} {
		if got := h.at(share); got < want || got > want*1.06 {
			t.Errorf("p%v = %v, not about %v", share*100, got, want)
		}
	}
}

// A customer writes several messages one right after the other: with seconds between them nothing could show them in another order.
func TestCustomersWriteSeveralInARow(t *testing.T) {
	r, err := newRun(plan{Run: "t", Target: "127.0.0.1:1", Secret: testSecret, Numbers: []string{"1"}, Seconds: 10, CustomersPerSecond: 10, Contacts: 50})
	if err != nil {
		t.Fatal(err)
	}
	last := -1
	for i := range 40 {
		c := r.free()
		if i%inARow == 0 && c.id == last || i%inARow != 0 && c.id != last {
			t.Fatalf("message %d is customer %d's, after one of %d", i, c.id, last)
		}
		last = c.id
		if c.more--; c.more >= 0 { // as write() does after the 200
			r.next <- c
		} else {
			c.more = inARow - 1
			r.idle <- c
		}
	}
}

func TestAMessageIsDueWhenThePlanSaysSo(t *testing.T) {
	r := &run{plan: plan{Seconds: 100, CustomersPerSecond: 50}}
	for _, n := range []int{1, 10, 249, 250, 251, 4000} {
		if at := r.at(n).Seconds(); r.due(at+0.001) < n || r.due(at-0.03) >= n {
			t.Errorf("message %d at %.3f s: %d are due then, %d a moment before", n, at, r.due(at+0.001), r.due(at-0.03))
		}
	}
}

// A call that had to wait for its turn is as slow as the customer saw it: otherwise a Trik that stands still looks fast.
func TestTheTimeRunsFromWhenACallWasDue(t *testing.T) {
	intake := &trik{receipts: map[string][]string{}, slow: 100 * time.Millisecond}
	edge := httptest.NewTLSServer(intake)
	defer edge.Close()
	r, err := newRun(plan{Run: "t", Target: strings.TrimPrefix(edge.URL, "https://"), Secret: testSecret, Numbers: []string{"1"}, Seconds: 1, CustomersPerSecond: 1, Contacts: 1})
	if err != nil {
		t.Fatal(err)
	}
	defer r.stop()
	r.turns = make(chan struct{}, 1)
	r.began.Store(time.Now().UnixNano())
	var all sync.WaitGroup
	for range 10 {
		all.Add(1)
		r.waiting.Add(1)
		go func() {
			defer all.Done()
			r.deliver(1, "1", map[string]any{"statuses": []any{map[string]string{"id": "x", "status": "sent"}}}, time.Now())
		}()
	}
	all.Wait()
	state := r.state(nil)
	if f := state["receipts"].(figures); f.P50 < 300 || f.P99 < 800 || f.Acked != 10 {
		t.Errorf("ten calls of 100 ms each, one at a time: %+v", f)
	}
	if late := state["late_p99_ms"].(float64); late < 700 || r.busiest.Load() != 1 {
		t.Errorf("the last one began %.0f ms late, %d at a time", late, r.busiest.Load())
	}
}
