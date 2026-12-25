// Package dispatchtest has what the dispatcher's tests share: a fake provider and a campaign in a real database.
package dispatchtest

import (
	"context"
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/jackc/pgx/v5/pgxpool"
)

// Key is a test's APP_KEY: 32 times the same letter.
var Key = "base64:" + base64.StdEncoding.EncodeToString([]byte(strings.Repeat("k", 32)))

// Token is the access token of every number here. No log, error or metric may hold it.
var Token = "EAA" + strings.Repeat("x", 24)

// Seal encrypts as Laravel does (the opposite of laravel.Encrypter).
func Seal(key string, plain []byte) string {
	raw, _ := base64.StdEncoding.DecodeString(strings.TrimPrefix(key, "base64:"))
	pad := aes.BlockSize - len(plain)%aes.BlockSize
	plain = append(append([]byte{}, plain...), []byte(strings.Repeat(string(rune(pad)), pad))...)
	iv := make([]byte, aes.BlockSize)
	_, _ = rand.Read(iv)
	block, _ := aes.NewCipher(raw)
	cipher.NewCBCEncrypter(block, iv).CryptBlocks(plain, plain)
	p := map[string]string{"iv": base64.StdEncoding.EncodeToString(iv), "value": base64.StdEncoding.EncodeToString(plain), "tag": ""}
	h := hmac.New(sha256.New, raw)
	h.Write([]byte(p["iv"] + p["value"]))
	p["mac"] = hex.EncodeToString(h.Sum(nil))
	out, _ := json.Marshal(p)
	return base64.StdEncoding.EncodeToString(out)
}

// Need returns a setting of the integration tests, or skips. CI sets REQUIRE_INTEGRATION, where skipping is a failure.
func Need(t testing.TB, name string) string {
	t.Helper()
	v := os.Getenv(name)
	if v == "" {
		if os.Getenv("REQUIRE_INTEGRATION") != "" {
			t.Fatalf("%s is not set", name)
		}
		t.Skipf("%s is not set (services/README.md)", name)
	}
	return v
}

// DB is the database as its owner sees it: PostgreSQL with Laravel's migrations, from TEST_DATABASE_URL.
type DB struct {
	*pgxpool.Pool
	t testing.TB
}

func Open(t testing.TB) *DB {
	t.Helper()
	pool, err := pgxpool.New(t.Context(), Need(t, "TEST_DATABASE_URL"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(pool.Close)
	return &DB{pool, t}
}

// RoleURL is the database as the dispatcher sees it: with the rights of trik_dispatch only.
func RoleURL(t testing.TB) string {
	u := Need(t, "TEST_DATABASE_URL")
	sep := "?"
	if strings.Contains(u, "?") {
		sep = "&"
	}
	return u + sep + "options=-c%20role%3Dtrik_dispatch"
}

func (d *DB) Must(sql string, args ...any) {
	d.t.Helper()
	if _, err := d.Exec(context.Background(), sql, args...); err != nil {
		d.t.Fatalf("%s: %v", sql, err)
	}
}

func (d *DB) Int(sql string, args ...any) int {
	d.t.Helper()
	var n int
	if err := d.QueryRow(context.Background(), sql, args...).Scan(&n); err != nil {
		d.t.Fatalf("%s: %v", sql, err)
	}
	return n
}

func (d *DB) text(sql string, args ...any) string {
	d.t.Helper()
	var s string
	if err := d.QueryRow(context.Background(), sql, args...).Scan(&s); err != nil {
		d.t.Fatalf("%s: %v", sql, err)
	}
	return s
}

// Campaign is a broadcast from one number.
type Campaign struct {
	db                           *DB
	Workspace, Number, Broadcast string
	External                     string
}

// Campaign makes a workspace, a number on Meta that was handed over, and count queued sends. perSecond is the number's
// clock. The workspace, and so everything, is deleted when the test ends.
func (d *DB) Campaign(count, perSecond int) *Campaign {
	d.t.Helper()
	c := &Campaign{db: d}
	c.Workspace, c.Number, c.Broadcast = d.text("select uuidv7()"), d.text("select uuidv7()"), d.text("select uuidv7()")
	c.External = fmt.Sprint(time.Now().UnixNano())
	d.Must("insert into workspaces_organizations (id, name, created_at, updated_at) values ($1, 'dispatcher test', now(), now())", c.Workspace)
	d.Must("insert into workspaces (id, name, slug, organization_id, created_at, updated_at) values ($1::uuid, 'dispatcher test', $1::uuid::text, $1::uuid, now(), now())", c.Workspace)
	d.Must("insert into whatsapp_numbers (id, workspace_id, provider, external_id, credentials, created_at, updated_at) values ($1, $2, 'meta_cloud', $3, $4, now(), now())",
		c.Number, c.Workspace, c.External, Seal(Key, []byte(`{"access_token":"`+Token+`"}`)))
	d.Must("insert into whatsapp_number_pace (number_id, workspace_id, per_second, next_at) values ($1, $2, $3, now())", c.Number, c.Workspace, perSecond)
	d.t.Cleanup(func() {
		ctx := context.Background()
		_, _ = d.Exec(ctx, "delete from workspaces where id = $1", c.Workspace)
		_, _ = d.Exec(ctx, "delete from workspaces_organizations where id = $1", c.Workspace)
	})
	c.Add(count)
	return c
}

// Existing is a campaign somebody else made.
func (d *DB) Existing(workspace, number, external, broadcast string) *Campaign {
	return &Campaign{db: d, Workspace: workspace, Number: number, External: external, Broadcast: broadcast}
}

// Add queues more sends, to phones nobody else in the database has.
func (c *Campaign) Add(count int) {
	c.db.t.Helper()
	c.db.Must(`insert into whatsapp_broadcast_sends (id, workspace_id, number_id, broadcast_id, contact_phone, template, status, created_at, updated_at)
		select uuidv7(), $1, $2, $3, '2' || lpad((('x' || substr(md5(uuidv7()::text), 1, 12))::bit(48)::bigint)::text, 15, '0'), 't', 'queued', now(), now() from generate_series(1, $4::int)`,
		c.Workspace, c.Number, c.Broadcast, count)
	c.db.Must(`insert into whatsapp_broadcast_stats (broadcast_id, workspace_id, number_id, queued) values ($1, $2, $3, $4)
		on conflict (broadcast_id) do update set queued = whatsapp_broadcast_stats.queued + excluded.queued`, c.Broadcast, c.Workspace, c.Number, count)
}

// Plan leases what nobody holds, as BroadcastHandover does, and gives the records.
func (c *Campaign) Plan(perRecord int) [][]byte {
	c.db.t.Helper()
	rows, err := c.db.Query(context.Background(), `with lease as materialized (select clock_timestamp() + interval '300 seconds' as until),
		free as (select id, created_at from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'queued' and (lease_until is null or lease_until < now()) and not (attempts > 0 and error is null) order by id for update skip locked)
		update whatsapp_broadcast_sends t set lease_until = lease.until from free, lease where t.id = free.id and t.created_at = free.created_at
		returning t.id::text, to_json(t.created_at) #>> '{}', to_json(t.lease_until) #>> '{}'`, c.Broadcast)
	if err != nil {
		c.db.t.Fatal(err)
	}
	defer rows.Close()
	var ids []string
	from, to, lease := "", "", ""
	for rows.Next() {
		var id, at string
		if err := rows.Scan(&id, &at, &lease); err != nil {
			c.db.t.Fatal(err)
		}
		ids = append(ids, id)
		if from == "" || at < from {
			from = at
		}
		to = max(to, at)
	}
	sort.Strings(ids)
	var out [][]byte
	for len(ids) > 0 {
		n := min(perRecord, len(ids))
		sends := make([]map[string]any, n)
		for i, id := range ids[:n] {
			sends[i] = map[string]any{"id": id}
		}
		ids = ids[n:]
		raw, _ := json.Marshal(map[string]any{"event_id": c.Broadcast, "schema": "whatsapp.send_batch.v1", "occurred_at": time.Now().UTC().Format(time.RFC3339Nano), "workspace_id": c.Workspace,
			"data": map[string]any{"shard": 1, "number_id": c.Number, "broadcast_id": c.Broadcast, "lease": lease, "created_from": from, "created_to": to,
				"template": map[string]any{"name": "t", "language": map[string]any{"code": "ar"}}, "sends": sends}})
		out = append(out, raw)
	}
	return out
}

// Count of the sends in a status; the counters must say the same.
func (c *Campaign) Count(status string) int {
	c.db.t.Helper()
	return c.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = $2", c.Broadcast, status)
}

func (c *Campaign) CheckCounters() {
	c.db.t.Helper()
	for _, status := range []string{"queued", "sent", "failed", "cancelled"} {
		if real, counted := c.Count(status), c.db.Int(`select "`+status+`" from whatsapp_broadcast_stats where broadcast_id = $1`, c.Broadcast); real != counted {
			c.db.t.Errorf("%d sends are %s, the counters say %d", real, status, counted)
		}
	}
}

// Code counts the failed sends with an error code.
func (c *Campaign) Code(code string) int {
	c.db.t.Helper()
	return c.db.Int("select count(*) from whatsapp_broadcast_sends where broadcast_id = $1 and status = 'failed' and error ->> 'code' = $2", c.Broadcast, code)
}

func (c *Campaign) Phones() []string {
	c.db.t.Helper()
	rows, err := c.db.Query(context.Background(), "select contact_phone from whatsapp_broadcast_sends where broadcast_id = $1", c.Broadcast)
	if err != nil {
		c.db.t.Fatal(err)
	}
	defer rows.Close()
	var out []string
	for rows.Next() {
		var p string
		_ = rows.Scan(&p)
		out = append(out, p)
	}
	return out
}

// Answer is what the fake provider does with one request.
type Answer struct {
	Status     int
	Body       string
	RetryAfter string
	Hold       <-chan struct{} // answers only when it is closed
	Hang       bool            // never answers
}

// Provider stands in for graph.facebook.com, over TLS and HTTP/2.
type Provider struct {
	*httptest.Server
	// Plain is the same provider over HTTP/1.1, for PHP.
	Plain *httptest.Server
	// Decide answers the nth request to a phone (from 1); nil: every message is taken.
	Decide func(phone string, nth int) Answer
	Delay  time.Duration

	mu       sync.Mutex
	calls    map[string]int
	times    map[string][]time.Time // by number
	problems []string
	total    int
	http1    int
}

func NewProvider(t testing.TB) *Provider {
	p := &Provider{calls: map[string]int{}, times: map[string][]time.Time{}}
	p.Server = httptest.NewUnstartedServer(p)
	p.EnableHTTP2 = true
	p.StartTLS()
	p.Plain = httptest.NewServer(p)
	t.Cleanup(func() { p.CloseClientConnections(); p.Close(); p.Plain.Close() })
	return p
}

// CertFile is for SSL_CERT_FILE: the dispatcher trusts this server and nothing else.
func (p *Provider) CertFile(t testing.TB) string {
	path := filepath.Join(t.TempDir(), "provider.pem")
	if err := os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: p.Certificate().Raw}), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

func (p *Provider) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	at := time.Now()
	var body struct {
		To string `json:"to"`
	}
	raw, _ := io.ReadAll(r.Body)
	_ = json.Unmarshal(raw, &body)
	p.mu.Lock()
	p.total++
	if r.TLS == nil {
		p.http1++
	}
	p.calls[body.To]++
	nth := p.calls[body.To]
	id := fmt.Sprintf("wamid.%s.%d", body.To, nth)
	p.times[r.URL.Path] = append(p.times[r.URL.Path], at)
	if (r.TLS != nil && r.ProtoMajor != 2) || r.Header.Get("Authorization") != "Bearer "+Token || r.Method != http.MethodPost || !strings.HasSuffix(r.URL.Path, "/messages") || body.To == "" {
		p.problems = append(p.problems, fmt.Sprintf("%s %s %s", r.Proto, r.Method, r.URL.Path))
	}
	decide := p.Decide
	p.mu.Unlock()

	a := Answer{}
	if decide != nil {
		a = decide(body.To, nth)
	}
	time.Sleep(p.Delay)
	if a.Hang {
		<-r.Context().Done()
		return
	}
	if a.Hold != nil {
		<-a.Hold
	}
	if a.Status == 0 {
		a.Status, a.Body = http.StatusOK, `{"messaging_product":"whatsapp","messages":[{"id":"`+id+`"}]}`
	}
	if a.RetryAfter != "" {
		w.Header().Set("Retry-After", a.RetryAfter)
	}
	w.WriteHeader(a.Status)
	_, _ = io.WriteString(w, a.Body)
}

// Calls is how many requests came in all.
func (p *Provider) Calls() int {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.total
}

// OverHTTP1 is how many of them came over the plain server.
func (p *Provider) OverHTTP1() int {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.http1
}

// To is how many requests came for a phone.
func (p *Provider) To(phone string) int {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.calls[phone]
}

// Most is the most requests one phone got: 2 is the bug this service must never have.
func (p *Provider) Most() int {
	p.mu.Lock()
	defer p.mu.Unlock()
	most := 0
	for _, n := range p.calls {
		most = max(most, n)
	}
	return most
}

func (p *Provider) Problems() []string {
	p.mu.Lock()
	defer p.mu.Unlock()
	return append([]string{}, p.problems...)
}

// Fastest is the most requests of one number in any whole second.
func (p *Provider) Fastest(c *Campaign) int {
	p.mu.Lock()
	defer p.mu.Unlock()
	times := []time.Time{}
	for path, t := range p.times {
		if strings.HasSuffix(path, "/"+c.External+"/messages") {
			times = append(times, t...)
		}
	}
	sort.Slice(times, func(i, j int) bool { return times[i].Before(times[j]) })
	most, from := 0, 0
	for i, t := range times {
		for t.Sub(times[from]) >= time.Second {
			from++
		}
		most = max(most, i-from+1)
	}
	return most
}

// Eventually waits for a condition, 30 seconds at most.
func Eventually(t testing.TB, what string, ok func() bool) {
	t.Helper()
	for end := time.Now().Add(30 * time.Second); time.Now().Before(end); time.Sleep(20 * time.Millisecond) {
		if ok() {
			return
		}
	}
	t.Fatalf("still not after 30 seconds: %s", what)
}
