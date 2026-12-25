package deliveries

import (
	"crypto/rand"
	"crypto/sha256"
	"errors"
	"strings"
	"time"
	"uuid"

	"github.com/twmb/franz-go/pkg/kgo"
)

const (
	Topic         = "trik.whatsapp.deliveries" // what customers write, and news about accounts
	StatusesTopic = "trik.whatsapp.statuses"   // deliveries with nothing but statuses: three of every four
	DeadSuffix    = ".dead"
	Account       = "waba:" // before a business account's id in a key: news about the account, not a customer's message

	// MaxRecord is the largest part. The topics need the same max.message.bytes: Meta's body can have 5 MiB.
	MaxRecord = 8 << 20

	version    = "1"
	timeLayout = "2006-01-02T15:04:05.000000Z"
)

// Clock gives each record its time and id. Both only go up, also when the machine's clock is set back, so within one
// intake the order of the rows (created_at, then id) is the order in which the records were accepted. Not safe for
// use by several goroutines: whoever takes a time must hand its record over before anybody takes the next one.
type Clock struct{ last int64 }

func (c *Clock) Next() (uuid.UUID, time.Time) {
	us := max(time.Now().UnixMicro(), c.last+1)
	c.last = us
	return newID(us), time.UnixMicro(us).UTC()
}

// newID is a UUIDv7 with the microseconds in the 12 bits after the milliseconds (RFC 9562, method 3): it sorts as its time.
func newID(us int64) (id uuid.UUID) {
	rand.Read(id[8:])
	ms, part := uint64(us/1000), uint16(us%1000*4096/1000)
	for i := range 6 {
		id[i] = byte(ms >> (40 - 8*i))
	}
	id[6], id[7] = 0x70|byte(part>>8), byte(part)
	id[8] = id[8]&0x3f | 0x80
	return id
}

// ForWorkspace is the row's id where one record becomes a row in several workspaces (a business account shared by two of
// them): the record's own id would let only the first one in. It is the same at every try, whoever else is on the account.
func ForWorkspace(id, workspace uuid.UUID) uuid.UUID {
	sum := sha256.Sum256(append(id[:], workspace[:]...))
	copy(id[8:], sum[:8])
	id[8] = id[8]&0x3f | 0x80
	return id
}

// Record is a part on its way to the writer.
func Record(p Part, id uuid.UUID, at time.Time) *kgo.Record {
	topic := Topic
	if p.Statuses {
		topic = StatusesTopic
	}
	return &kgo.Record{Topic: topic, Key: []byte(p.Key), Value: p.Value, Headers: []kgo.RecordHeader{
		{Key: "id", Value: []byte(id.String())},
		{Key: "received_at", Value: []byte(at.UTC().Format(timeLayout))},
		{Key: "v", Value: []byte(version)},
	}}
}

// Delivery is a record as the writer reads it.
type Delivery struct {
	Key   string
	ID    uuid.UUID
	At    time.Time
	Value []byte
}

func Read(r *kgo.Record) (Delivery, error) {
	h := map[string]string{}
	for _, header := range r.Headers {
		h[header.Key] = string(header.Value)
	}
	if h["v"] != version {
		return Delivery{}, errors.New("version")
	}
	id, err := uuid.Parse(h["id"])
	if err != nil || strings.Contains(h["id"], "{") {
		return Delivery{}, errors.New("id")
	}
	at, err := time.Parse(time.RFC3339Nano, h["received_at"])
	if err != nil {
		return Delivery{}, errors.New("received_at")
	}
	if len(r.Key) == 0 || len(r.Value) == 0 {
		return Delivery{}, errors.New("empty")
	}
	return Delivery{Key: string(r.Key), ID: id, At: at, Value: r.Value}, nil
}
