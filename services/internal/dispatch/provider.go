package dispatch

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptrace"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
	"unicode/utf8"
)

const (
	Sent    = "sent"
	Failed  = "failed"
	Retry   = "retry"   // the provider said it did not take it: again later
	Release = "release" // begun, never called: as if it had not been begun

	codeUnknown = "send-outcome-unknown"

	// CallTimeout is the most one call may take. PHP's worker and the lease of a begun send (120 s) count on it.
	CallTimeout = 20 * time.Second

	maxAttempts = 5 // DrainBroadcast::MAX_SEND_ATTEMPTS
)

// Error is what whatsapp_broadcast_sends.error holds, as ProviderRequestFailed::toArray() writes it.
type Error struct {
	Message   string  `json:"message"`
	Retryable bool    `json:"retryable"`
	Status    *int    `json:"http_status"`
	Code      *string `json:"code"`
}

// Outcome is how one call ended.
type Outcome struct {
	Result    string
	MessageID string
	Error     *Error
	Wait      int // seconds, for Retry
	// Throttled: the number's rate or one customer's: the whole number pauses for Wait. Down: the provider may be out of order.
	Throttled bool
	Down      bool
}

// Kind is a label for metrics and logs: never anything the provider wrote.
func (o Outcome) Kind() string {
	switch {
	case o.Result == Failed && o.Error != nil && o.Error.Code != nil && *o.Error.Code == codeUnknown:
		return "unknown"
	case o.Throttled:
		return "throttled"
	}
	return o.Result
}

// Number is what a call needs to know about the sender. Never log it.
type Number struct {
	Provider    string
	ExternalID  string
	Credentials map[string]string
}

func (n Number) String() string   { return "number on " + n.Provider } // %v and %+v never show a credential
func (n Number) GoString() string { return n.String() }

// tag is what Meta gives back with every status of a message, so that a receipt finds its send also when the answer never
// came: Modules\WhatsApp\Domain\SendTag. 360dialog doesn't document it.
func (n Number) tag(id string) string {
	if n.Provider != "meta_cloud" {
		return ""
	}
	return "trik:" + id
}

// ErrCredentials: the number has no usable credentials here.
var ErrCredentials = errors.New("no usable credentials")

// Sender calls Meta's Cloud API, or 360dialog's copy of it.
type Sender struct {
	client  *http.Client
	graph   string
	d360    string
	timeout time.Duration
}

var plainID = regexp.MustCompile(`^[0-9A-Za-z_-]{1,64}$`)

// NewSender takes the base addresses as Laravel's settings give them (META_GRAPH_URL and _VERSION, D360_BASE_URL): https only.
func NewSender(graphURL, graphVersion, d360URL string, conns int, timeout time.Duration) (*Sender, error) {
	for _, raw := range []string{graphURL, d360URL} {
		if u, err := url.Parse(raw); err != nil || u.Scheme != "https" || u.Host == "" || u.RawQuery != "" || u.User != nil {
			return nil, errors.New("a provider's address must be a plain https:// address")
		}
	}
	if !plainVersion.MatchString(graphVersion) {
		return nil, errors.New("META_GRAPH_VERSION must look like v24.0")
	}
	t := http.DefaultTransport.(*http.Transport).Clone()
	t.Proxy = nil
	t.ForceAttemptHTTP2 = true
	t.MaxIdleConns, t.MaxIdleConnsPerHost = conns, conns
	t.IdleConnTimeout = 90 * time.Second
	t.TLSHandshakeTimeout = 5 * time.Second
	t.HTTP2 = &http.HTTP2Config{SendPingTimeout: 15 * time.Second, PingTimeout: 10 * time.Second} // finds a dead connection
	return &Sender{
		client: &http.Client{Transport: t, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }},
		graph:  strings.TrimRight(graphURL, "/") + "/" + graphVersion, d360: strings.TrimRight(d360URL, "/"), timeout: min(timeout, CallTimeout),
	}, nil
}

var plainVersion = regexp.MustCompile(`^v\d{1,3}\.\d{1,2}$`)

func (s *Sender) request(ctx context.Context, n Number, body []byte) (*http.Request, error) {
	address, header, value := "", "", ""
	switch n.Provider {
	case "meta_cloud":
		if !plainID.MatchString(n.ExternalID) || n.Credentials["access_token"] == "" {
			return nil, ErrCredentials
		}
		address, header, value = s.graph+"/"+n.ExternalID+"/messages", "Authorization", "Bearer "+n.Credentials["access_token"]
		if proof := n.Credentials["appsecret_proof"]; proof != "" {
			address += "?appsecret_proof=" + url.QueryEscape(proof)
		}
	case "360dialog":
		if n.Credentials["api_key"] == "" {
			return nil, ErrCredentials
		}
		address, header, value = s.d360+"/messages", "D360-API-KEY", n.Credentials["api_key"]
	default:
		return nil, ErrCredentials
	}
	r, err := http.NewRequestWithContext(ctx, http.MethodPost, address, bytes.NewReader(body))
	if err != nil {
		return nil, ErrCredentials // the error quotes the address, which may hold the proof
	}
	r.Header.Set(header, value)
	r.Header.Set("Content-Type", "application/json")
	r.Header.Set("Accept", "application/json")
	return r, nil
}

// Send makes the one call of an attempt. It never says "again" unless the request can't have been taken: it never left,
// or the provider itself refused it. A POST isn't repeated by the HTTP client either, except where the protocol says
// that the server did not see it.
func (s *Sender) Send(ctx context.Context, n Number, body []byte, attempt int, turn func()) Outcome {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	// for the connection, then again for the call itself: waiting for its turn must not eat the time an answer has
	clock := time.AfterFunc(s.timeout, cancel)
	defer clock.Stop()
	var left atomic.Bool
	var once sync.Once
	ctx = httptrace.WithClientTrace(ctx, &httptrace.ClientTrace{
		GotConn: func(httptrace.GotConnInfo) {
			once.Do(func() {
				clock.Stop()
				turn()
				clock.Reset(s.timeout)
			})
		},
		WroteHeaders: func() { left.Store(true) },
	})
	req, err := s.request(ctx, n, body)
	if err != nil {
		return Outcome{Result: Release, Down: true, Error: failure("The number's credentials could not be used.", true, 0, "credentials-unusable")}
	}
	res, err := s.client.Do(req)
	if err != nil {
		if left.Load() {
			return unknown(true) // no answer: the customer may have it
		}
		return again(Outcome{Down: true, Error: failure("Could not reach "+n.Provider+".", true, 0, "")}, attempt, 0)
	}
	defer res.Body.Close()
	answer, err := io.ReadAll(io.LimitReader(res.Body, 64<<10))
	if err != nil {
		if res.StatusCode >= 400 && res.StatusCode < 500 && res.StatusCode != http.StatusTooManyRequests {
			answer = nil
		} else {
			return unknown(true)
		}
	}
	return n.outcome(res.StatusCode, res.Header.Get("Retry-After"), answer, attempt)
}

// Meta's codes worth another try, and the ones that mean "too fast": CloudApiProvider::RETRYABLE_CODES,
// ProviderRequestFailed::throttled().
var (
	retryable = map[string]bool{"1": true, "2": true, "4": true, "80007": true, "130429": true, "131000": true, "131016": true, "131048": true, "131056": true, "133004": true}
	throttled = map[string]bool{"4": true, "80007": true, "130429": true, "131056": true}
	backoff   = []int{2, 5, 15, 30, 60} // SendRate::THROTTLE_BACKOFF
)

// outcome reads an answer as CloudApiProvider does (packages/contracts/fixtures/whatsapp-send-answers.json holds both to it). A 5xx
// that doesn't say why (a gateway's page, not the API's error) may hide a message that was taken, so it isn't sent again.
func (n Number) outcome(status int, retryAfter string, body []byte, attempt int) Outcome {
	if status < 300 {
		var ok struct {
			Messages []struct {
				ID string `json:"id"`
			} `json:"messages"`
		}
		_ = json.Unmarshal(body, &ok)
		if len(ok.Messages) == 0 || ok.Messages[0].ID == "" || len(ok.Messages[0].ID) > 255 {
			return Outcome{Result: Failed, Error: failure("Provider accepted the message but returned no id.", false, 0, "")}
		}
		return Outcome{Result: Sent, MessageID: ok.Messages[0].ID}
	}
	code, message, said := n.reason(body)
	if message == "" {
		message = fmt.Sprintf("HTTP %d", status)
	}
	o := Outcome{Throttled: status == http.StatusTooManyRequests || throttled[code]}
	again_ := status == http.StatusTooManyRequests || status >= 500 || retryable[code]
	o.Error = failure(message, again_, status, code)
	if !again_ || status < 400 {
		o.Result, o.Error.Retryable = Failed, false
		return o
	}
	if status >= 500 && !said {
		return unknown(true)
	}
	o.Down = !o.Throttled && status >= 500
	wait := 0
	if after, err := strconv.ParseFloat(strings.TrimSpace(retryAfter), 64); err == nil && o.Throttled {
		wait = max(1, min(600, int(after)))
	}
	return again(o, attempt, wait)
}

func again(o Outcome, attempt, wait int) Outcome {
	if wait == 0 {
		if o.Throttled {
			wait = backoff[min(max(0, attempt-1), len(backoff)-1)]
		} else {
			wait = min(60, 1<<min(max(1, attempt), 6))
		}
	}
	o.Result, o.Wait = Retry, wait
	if attempt >= maxAttempts {
		o.Result = Failed // Wait stays: a throttled number pauses all the same
	}
	return o
}

func unknown(down bool) Outcome {
	return Outcome{Result: Failed, Down: down, Error: failure("The send stopped while the message was at WhatsApp; it is not sent again, so the customer never gets it twice.", false, 0, codeUnknown)}
}

func failure(message string, retryable bool, status int, code string) *Error {
	e := &Error{Message: message, Retryable: retryable}
	if status > 0 {
		e.Status = &status
	}
	if code != "" {
		e.Code = &code
	}
	return e
}

// reason finds the code and the text in an answer; said: the API's own error, not some page.
func (n Number) reason(body []byte) (code, message string, said bool) {
	var answer map[string]json.RawMessage
	_ = json.Unmarshal(body, &answer)
	raw := answer["error"]
	if len(raw) == 0 || string(raw) == "null" {
		raw = answer["meta"]
	}
	var e struct {
		Code      any `json:"code"`
		Message   any `json:"message"`
		Developer any `json:"developer_message"`
	}
	d := json.NewDecoder(bytes.NewReader(raw))
	d.UseNumber()
	said = len(raw) > 0 && raw[0] == '{' && d.Decode(&e) == nil
	switch c := e.Code.(type) {
	case json.Number:
		code = c.String()
	case string:
		code = c
	}
	if e.Message == nil {
		e.Message = e.Developer
	}
	said = said && (e.Code != nil || e.Message != nil)
	if e.Message == nil {
		message = string(body)
	} else if m, ok := e.Message.(string); ok {
		message = m
	}
	return clip(n.hide(code), 48), clip(n.hide(message), 1000), said
}

// hide takes the number's credentials out of a text: Meta quotes a malformed token in its message.
func (n Number) hide(text string) string {
	for _, secret := range n.Credentials {
		if len(secret) >= 4 {
			text = strings.ReplaceAll(text, secret, "[hidden]")
		}
	}
	return text
}

// clip makes a text safe for jsonb (valid UTF-8, no NUL) and short.
func clip(text string, runes int) string {
	text = strings.ToValidUTF8(strings.ReplaceAll(text, "\x00", ""), "")
	if utf8.RuneCountInString(text) <= runes {
		return text
	}
	return string([]rune(text)[:runes])
}
