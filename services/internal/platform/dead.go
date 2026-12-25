package platform

import (
	"slices"

	"github.com/twmb/franz-go/pkg/kgo"
)

// DeadTopic is where the records of a topic go that nobody can handle (services/topics.sh makes it).
func DeadTopic(topic string) string { return topic + ".dead" }

// DeadRecord is r on its way there: as it was, with the reason and where it was. A service writes it until Redpanda has it,
// and doesn't commit past r before that. How it waits, and how it writes the place, is its own.
func DeadRecord(topic string, r *kgo.Record, reason string, place ...kgo.RecordHeader) *kgo.Record {
	headers := append(slices.Clone(r.Headers), kgo.RecordHeader{Key: "reason", Value: []byte(reason)})
	return &kgo.Record{Topic: DeadTopic(topic), Key: r.Key, Value: r.Value, Headers: append(headers, place...)}
}
