package dispatch

import (
	"context"
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

var onMeta = Number{Provider: "meta_cloud", ExternalID: "123456", Credentials: map[string]string{"access_token": "EAA-secret-token", "appsecret_proof": "proof-of-secret"}}

// CloudApiProvider's answers; the lines marked * are those that may hide a message that was taken.
func TestAnswers(t *testing.T) {
	graph := func(code int) string {
		return fmt.Sprintf(`{"error":{"message":"said Meta","code":%d}}`, code)
	}
	for _, c := range []struct {
		name          string
		status        int
		after, body   string
		attempt       int
		result, code  string
		wait          int
		throttled     bool
		down          bool
		message       string
		saysRetryable bool
	}{
		{"taken", 200, "", `{"messages":[{"id":"wamid.1"}]}`, 1, Sent, "", 0, false, false, "", false},
		{"taken, no id", 200, "", `{}`, 1, Failed, "", 0, false, false, "Provider accepted the message but returned no id.", false},
		{"not on WhatsApp", 400, "", graph(131026), 1, Failed, "131026", 0, false, false, "said Meta", false},
		{"token over", 401, "", graph(190), 1, Failed, "190", 0, false, false, "said Meta", false},
		{"429 with Retry-After", 429, "20", graph(130429), 1, Retry, "130429", 20, true, false, "said Meta", true},
		{"429, a very long Retry-After", 429, "86400", "", 1, Retry, "", 600, true, false, "HTTP 429", true},
		{"429, a date", 429, "Wed, 21 Oct 2026 07:28:00 GMT", graph(4), 2, Retry, "4", 5, true, false, "said Meta", true},
		{"throttled with 400", 400, "", graph(131056), 3, Retry, "131056", 15, true, false, "said Meta", true},
		{"throttled for the last time", 429, "9", graph(130429), 5, Failed, "130429", 9, true, false, "said Meta", true},
		{"temporary with 400", 400, "", graph(131016), 1, Retry, "131016", 2, false, false, "said Meta", true},
		{"500 with Meta's error", 500, "", graph(131000), 3, Retry, "131000", 8, false, true, "said Meta", true},
		{"500, last attempt", 500, "", graph(131000), 5, Failed, "131000", 32, false, true, "said Meta", true},
		{"503 with Meta's error", 503, "", graph(2), 1, Retry, "2", 2, false, true, "said Meta", true},
		{"360dialog's error", 500, "", `{"meta":{"code":1000,"developer_message":"channel"}}`, 1, Retry, "1000", 2, false, true, "channel", true},
		{"* 502 from a gateway", 502, "", "<html>", 1, Failed, codeUnknown, 0, false, true, "", false},
		{"* 503 from a gateway, which may have passed it on", 503, "", "upstream connect error or disconnect/reset before headers", 1, Failed, codeUnknown, 0, false, true, "", false},
		{"* 504 from a gateway", 504, "", "", 1, Failed, codeUnknown, 0, false, true, "", false},
		{"* a redirect", 302, "", "", 1, Failed, "", 0, false, false, "HTTP 302", false},
		{"a token quoted back", 400, "", `{"error":{"message":"Malformed access token EAA-secret-token\u0000","code":190}}`, 1, Failed, "190", 0, false, false, "Malformed access token [hidden]", false},
	} {
		o := onMeta.outcome(c.status, c.after, []byte(c.body), c.attempt)
		code := ""
		if o.Error != nil && o.Error.Code != nil {
			code = *o.Error.Code
		}
		if o.Result != c.result || code != c.code || o.Wait != c.wait || o.Throttled != c.throttled || o.Down != c.down {
			t.Errorf("%s: %+v code %q", c.name, o, code)
		}
		if c.message != "" && (o.Error == nil || o.Error.Message != c.message || o.Error.Retryable != c.saysRetryable) {
			t.Errorf("%s: %+v", c.name, o.Error)
		}
	}
}

// Laravel's campaigns are held to the same answers (SendAnswersTest).
func TestAnswersAsLaravelReadsThem(t *testing.T) {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/whatsapp-send-answers.json")
	if err != nil {
		t.Fatal(err)
	}
	var file struct {
		Answers []struct {
			Name, Body, Then string
			Status           int
		}
	}
	if err := json.Unmarshal(raw, &file); err != nil || len(file.Answers) == 0 {
		t.Fatal("no answers", err)
	}
	for _, a := range file.Answers {
		o := onMeta.outcome(a.Status, "", []byte(a.Body), 1)
		if got := map[string]string{Sent: "sent", Failed: "failed", Retry: "again", "throttled": "again", "unknown": "unknown"}[o.Kind()]; got != a.Then {
			t.Errorf("%s: %s, not %s", a.Name, got, a.Then)
		}
	}
}

func testSender(t *testing.T, s *httptest.Server, timeout time.Duration) *Sender {
	t.Helper()
	sender, err := NewSender(s.URL, "v24.0", s.URL, 10, timeout)
	if err != nil {
		t.Fatal(err)
	}
	pool := s.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs
	tr := sender.client.Transport.(*http.Transport)
	tr.TLSClientConfig = s.Client().Transport.(*http.Transport).TLSClientConfig.Clone()
	tr.TLSClientConfig.RootCAs = pool
	return sender
}

func TestTheRequestCarriesTheNumbersCredentials(t *testing.T) {
	seen := make(chan *http.Request, 2)
	s := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		seen <- r
		_, _ = w.Write([]byte(`{"messages":[{"id":"wamid.1"}]}`))
	}))
	defer s.Close()
	sender := testSender(t, s, time.Second)
	if o := sender.Send(t.Context(), onMeta, []byte("{}"), 1, func() {}); o.Result != Sent || o.MessageID != "wamid.1" {
		t.Fatalf("%+v", o)
	}
	if r := <-seen; r.URL.String() != "/v24.0/123456/messages?appsecret_proof=proof-of-secret" || r.Header.Get("Authorization") != "Bearer EAA-secret-token" || r.Header.Get("Content-Type") != "application/json" {
		t.Errorf("%s %v", r.URL, r.Header)
	}
	d360 := Number{Provider: "360dialog", ExternalID: "channel", Credentials: map[string]string{"api_key": "key-of-channel"}}
	sender.Send(t.Context(), d360, []byte("{}"), 1, func() {})
	if r := <-seen; r.URL.String() != "/messages" || r.Header.Get("D360-API-KEY") != "key-of-channel" || r.Header.Get("Authorization") != "" {
		t.Errorf("%s %v", r.URL, r.Header)
	}
	for _, text := range []string{fmt.Sprint(onMeta), fmt.Sprintf("%+v", onMeta), fmt.Sprintf("%#v", onMeta)} {
		if strings.Contains(text, "secret") {
			t.Errorf("printed: %s", text)
		}
	}
	for _, provider := range []string{"fake", "lab", ""} {
		if (Number{Provider: provider, ExternalID: "1", Credentials: onMeta.Credentials}).usable() {
			t.Errorf("%q can be called", provider)
		}
	}
}

func TestOnlyACallThatNeverLeftIsMadeAgain(t *testing.T) {
	var calls atomic.Int32
	s := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls.Add(1)
		if r.Header.Get("Authorization") == "Bearer drop" {
			panic(http.ErrAbortHandler) // the connection breaks after the request arrived
		}
		<-r.Context().Done()
	}))
	s.EnableHTTP2 = true
	s.StartTLS()
	defer s.Close()
	defer s.CloseClientConnections()
	sender := testSender(t, s, 300*time.Millisecond)

	for _, token := range []string{"hang", "drop"} {
		calls.Store(0)
		o := sender.Send(context.Background(), Number{Provider: "meta_cloud", ExternalID: "1", Credentials: map[string]string{"access_token": token}}, []byte("{}"), 1, func() {})
		if o.Kind() != "unknown" || o.Result != Failed || !o.Down || calls.Load() != 1 {
			t.Errorf("%s: %+v after %d calls", token, o, calls.Load())
		}
	}

	l, _ := net.Listen("tcp", "127.0.0.1:0")
	closed := "https://" + l.Addr().String()
	l.Close()
	nobody, _ := NewSender(closed, "v24.0", closed, 1, time.Second)
	if o := nobody.Send(context.Background(), onMeta, []byte("{}"), 1, func() {}); o.Result != Retry || o.Wait != 2 || !o.Down || strings.Contains(o.Error.Message, "proof") {
		t.Errorf("nobody there: %+v %+v", o, o.Error)
	}
}

func TestWaitingForItsTurnDoesNotShortenACall(t *testing.T) {
	s := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		time.Sleep(200 * time.Millisecond)
		_, _ = w.Write([]byte(`{"messages":[{"id":"wamid.1"}]}`))
	}))
	defer s.Close()
	if o := testSender(t, s, 400*time.Millisecond).Send(t.Context(), onMeta, []byte("{}"), 1, func() { time.Sleep(500 * time.Millisecond) }); o.Result != Sent {
		t.Errorf("%+v", o)
	}
}

func TestProviderAddresses(t *testing.T) {
	for _, bad := range [][3]string{{"http://graph.test", "v24.0", "https://d.test"}, {"https://graph.test", "24", "https://d.test"}, {"https://u:p@graph.test", "v24.0", "https://d.test"}, {"https://graph.test", "v24.0", ""}} {
		if _, err := NewSender(bad[0], bad[1], bad[2], 1, time.Second); err == nil || strings.Contains(err.Error(), "graph.test") {
			t.Errorf("%v: %v", bad, err)
		}
	}
}
