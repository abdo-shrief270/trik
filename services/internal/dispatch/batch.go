// Package dispatch sends campaign batches: at most once, within each number's rate, in batched database writes (ADR 0017).
package dispatch

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"sync/atomic"
	"time"
)

const Schema = "whatsapp.send_batch.v1"

// maxSends is far above what Laravel puts in a record (200).
const maxSends = 1000

// Batch is one record of trik.whatsapp.sends: packages/contracts/events/whatsapp.send_batch.v1.schema.json.
type Batch struct {
	Workspace string
	Shard     int
	Number    string
	Broadcast string
	// Lease is what the sends' lease_until must still be, as text: it is compared to the microsecond, never computed with.
	Lease   string
	expires time.Time
	planned time.Time
	from    string
	to      string
	tmpl    template
	Sends   []Send

	bytes int64
	// gone: the partition went to another dispatcher, which has this record too. Nothing more is begun from it here.
	gone func() bool
	// done runs once, when every send is settled: begun and its outcome stored, handed back, or not this record's any more.
	done func()
	left atomic.Int64
}

type Send struct {
	ID         string
	components json.RawMessage
}

type template struct {
	Name     string `json:"name"`
	Language struct {
		Code string `json:"code"`
	} `json:"language"`
	Components json.RawMessage `json:"components,omitempty"`
}

var uuid = regexp.MustCompile(`^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$`)

// ParseBatch reads a record's value. The error says what is wrong and never holds content.
func ParseBatch(value []byte) (*Batch, error) {
	var r struct {
		Schema    string    `json:"schema"`
		Workspace string    `json:"workspace_id"`
		Planned   time.Time `json:"occurred_at"`
		Data      struct {
			Shard     int      `json:"shard"`
			Number    string   `json:"number_id"`
			Broadcast string   `json:"broadcast_id"`
			Lease     string   `json:"lease"`
			From      string   `json:"created_from"`
			To        string   `json:"created_to"`
			Template  template `json:"template"`
			Sends     []struct {
				ID         string          `json:"id"`
				Components json.RawMessage `json:"components"`
			} `json:"sends"`
		} `json:"data"`
	}
	if json.Unmarshal(value, &r) != nil {
		return nil, errors.New("not a send batch in JSON")
	}
	d := r.Data
	if r.Schema != Schema {
		return nil, errors.New("another schema than " + Schema)
	}
	for name, id := range map[string]string{"workspace_id": r.Workspace, "number_id": d.Number, "broadcast_id": d.Broadcast} {
		if !uuid.MatchString(id) {
			return nil, fmt.Errorf("%s is not an id", name)
		}
	}
	expires, err := time.Parse(time.RFC3339Nano, d.Lease)
	if err != nil {
		return nil, errors.New("lease is not a time")
	}
	for name, at := range map[string]string{"created_from": d.From, "created_to": d.To} {
		if _, err := time.Parse(time.RFC3339Nano, at); err != nil {
			return nil, fmt.Errorf("%s is not a time", name)
		}
	}
	if d.Template.Name == "" || d.Template.Language.Code == "" {
		return nil, errors.New("no template")
	}
	if len(d.Sends) == 0 || len(d.Sends) > maxSends {
		return nil, errors.New("no sends, or too many")
	}
	b := &Batch{Workspace: r.Workspace, Shard: max(1, d.Shard), Number: d.Number, Broadcast: d.Broadcast, Lease: d.Lease, expires: expires,
		planned: r.Planned, from: d.From, to: d.To, tmpl: d.Template, Sends: make([]Send, len(d.Sends)), bytes: int64(len(value)), gone: func() bool { return false }}
	for i, s := range d.Sends {
		if !uuid.MatchString(s.ID) {
			return nil, errors.New("a send without an id")
		}
		b.Sends[i] = Send{ID: s.ID, components: s.Components}
	}
	b.left.Store(int64(len(d.Sends)))
	return b, nil
}

// settle counts sends that need nothing more from this record.
func (b *Batch) settle(n int) {
	if n > 0 && b.left.Add(int64(-n)) == 0 && b.done != nil {
		b.done()
	}
}

func (b *Batch) ids(sends []Send) []string {
	out := make([]string, len(sends))
	for i, s := range sends {
		out[i] = s.ID
	}
	return out
}

// Body is the provider's request, as Modules\WhatsApp\Infrastructure\Providers\CloudApiPayload builds it
// (packages/contracts/fixtures/whatsapp.send_batch.v1.json holds both to it).
// tag comes back with every status of the message (Number.tag); "" for a provider that doesn't document it.
func (b *Batch) Body(to string, components json.RawMessage, tag string) ([]byte, error) {
	t := b.tmpl
	if len(components) > 0 {
		t.Components = components
	}
	return json.Marshal(struct {
		Product   string   `json:"messaging_product"`
		Recipient string   `json:"recipient_type"`
		To        string   `json:"to"`
		Type      string   `json:"type"`
		Template  template `json:"template"`
		Tag       string   `json:"biz_opaque_callback_data,omitempty"`
	}{"whatsapp", "individual", to, "template", t, tag})
}
