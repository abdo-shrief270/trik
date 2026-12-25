package dispatch

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgconn"
	"github.com/jackc/pgx/v5/pgxpool"

	"trik.chat/services/internal/laravel"
)

// The states whatsapp_dispatch_begin answers for a number.
const (
	Go           = "go"
	Expired      = "expired" // the lease is over: Laravel plans these sends again
	Cooling      = "cooling"
	Held         = "held"
	Busy         = "busy" // another dispatcher had the number a moment ago: wait, then ask again
	Suspended    = "suspended"
	Disconnected = "disconnected"
	Refused      = "refused" // no such number here, or not one to send from
)

// Request asks to begin sends of one batch.
type Request struct {
	Workspace string   `json:"workspace"`
	Number    string   `json:"number"`
	Broadcast string   `json:"broadcast"`
	Lease     string   `json:"lease"`
	From      string   `json:"from"`
	To        string   `json:"to"`
	IDs       []string `json:"ids"`
}

// Grant is the answer: the sends begun, and when the first may go out; the next ones follow at PerSecond.
type Grant struct {
	State     string  `json:"state"`
	WaitUS    int64   `json:"wait_us"`
	PerSecond int     `json:"per_second"`
	Lease     string  `json:"lease"`
	Sends     []Begun `json:"sends"`
}

func (g Grant) Wait() time.Duration { return time.Duration(g.WaitUS) * time.Microsecond }

// Begun is one send whose attempt is counted. Phone is personal data: it goes to the provider and nowhere else.
type Begun struct {
	ID      string
	At      string
	Attempt int
	Phone   string
}

func (b *Begun) UnmarshalJSON(raw []byte) error {
	return json.Unmarshal(raw, &[]any{&b.ID, &b.At, &b.Attempt, &b.Phone})
}

// Result is an outcome as the database takes it.
type Result struct {
	Workspace string `json:"workspace"`
	Number    string `json:"number"`
	Broadcast string `json:"broadcast"`
	ID        string `json:"id"`
	At        string `json:"at"`
	Lease     string `json:"lease"`
	Attempt   int    `json:"attempt"`
	Result    string `json:"result"`
	MessageID string `json:"message_id,omitempty"`
	Error     *Error `json:"error,omitempty"`
	Wait      int    `json:"wait,omitempty"`
}

// Store is a shard's database, seen through the few functions the role trik_dispatch may run.
type Store struct {
	pool     *pgxpool.Pool
	crypt    *laravel.Encrypter
	instance string
}

func NewStore(pool *pgxpool.Pool, crypt *laravel.Encrypter, instance string) *Store {
	return &Store{pool: pool, crypt: crypt, instance: instance}
}

const queryTimeout = 10 * time.Second

func (s *Store) Ping(ctx context.Context) error { return s.pool.Ping(ctx) }

// Number reads and opens the credentials: ErrCredentials when there are none this service can use.
func (s *Store) Number(ctx context.Context, workspace, number string) (Number, bool, error) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	var n Number
	var sealed string
	err := s.pool.QueryRow(ctx, "select provider, external_id, credentials from whatsapp_dispatch_number($1, $2)", workspace, number).Scan(&n.Provider, &n.ExternalID, &sealed)
	if errors.Is(err, pgx.ErrNoRows) {
		return Number{}, false, nil
	}
	if err != nil {
		return Number{}, false, safe(err)
	}
	plain, err := s.crypt.Decrypt(sealed)
	if err != nil {
		return Number{}, true, ErrCredentials
	}
	var credentials map[string]any // `[]` once disconnected; a value may be null
	if json.Unmarshal(plain, &credentials) != nil {
		return Number{}, true, ErrCredentials
	}
	n.Credentials = map[string]string{}
	for k, v := range credentials {
		if text, ok := v.(string); ok {
			n.Credentials[k] = text
		}
	}
	return n, true, nil
}

func (s *Store) Begin(ctx context.Context, requests []Request) ([]Grant, error) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	var raw []byte
	if err := s.pool.QueryRow(ctx, "select whatsapp_dispatch_begin($1, $2)", s.instance, asJSON(requests)).Scan(&raw); err != nil {
		return nil, safe(err)
	}
	var grants []Grant
	if json.Unmarshal(raw, &grants) != nil || len(grants) != len(requests) {
		return nil, errors.New("whatsapp_dispatch_begin answered something else")
	}
	return grants, nil
}

// Finish stores outcomes; it returns the ids to send again, because somebody else holds their row right now.
func (s *Store) Finish(ctx context.Context, results []Result, wait bool) ([]string, error) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	var raw []byte
	if err := s.pool.QueryRow(ctx, "select whatsapp_dispatch_finish($1, $2)", asJSON(results), wait).Scan(&raw); err != nil {
		return nil, safe(err)
	}
	var again []string
	if json.Unmarshal(raw, &again) != nil {
		return nil, errors.New("whatsapp_dispatch_finish answered something else")
	}
	return again, nil
}

// Release hands sends back that were not begun.
func (s *Store) Release(ctx context.Context, b *Batch, ids []string) error {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	// the times go as text: a Go time could round them
	_, err := s.pool.Exec(ctx, "select whatsapp_dispatch_release($1, $2, $3, $4::text::timestamptz, $5::text::timestamptz, $6::text::timestamptz, $7::text[]::uuid[])",
		b.Workspace, b.Number, b.Broadcast, b.Lease, b.from, b.to, ids)
	return safe(err)
}

func (s *Store) Pause(ctx context.Context, workspace, number string, cool, hold int) error {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	_, err := s.pool.Exec(ctx, "select whatsapp_dispatch_pause($1, $2, $3, $4)", workspace, number, cool, hold)
	return safe(err)
}

// asJSON gives pgx the text itself: it would otherwise send bytes as bytea.
func asJSON(v any) string {
	raw, _ := json.Marshal(v) // plain structs of text and numbers
	return string(raw)
}

// DataError is an error of the values, not of the database: trying again gives the same.
type DataError struct{ Code string }

func (e DataError) Error() string { return "the database refused a value (" + e.Code + ")" }

// safe keeps PostgreSQL's code and drops its text, which may quote a row.
func safe(err error) error {
	var pg *pgconn.PgError
	switch {
	case err == nil:
		return nil
	case errors.As(err, &pg):
		if c := pg.Code; len(c) == 5 && (c[:2] == "22" || c[:2] == "23") {
			return DataError{c}
		}
		return fmt.Errorf("database error %s", pg.Code)
	case errors.Is(err, context.Canceled):
		return context.Canceled
	case errors.Is(err, context.DeadlineExceeded):
		return context.DeadlineExceeded
	}
	return errors.New("the database can't be reached")
}
