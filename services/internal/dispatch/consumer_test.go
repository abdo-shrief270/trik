package dispatch

import (
	"testing"

	"github.com/twmb/franz-go/pkg/kgo"
)

func TestAPartitionIsCommittedUpToTheFirstOpenRecord(t *testing.T) {
	p := &partition{}
	var open []*entry
	for i := range 4 {
		open = append(open, p.add(&kgo.Record{Offset: int64(10 + i)}))
	}
	at := func() int64 {
		if p.settled == nil {
			return -1
		}
		return p.settled.Offset
	}
	for _, step := range []struct {
		finish int
		want   int64
	}{{2, -1}, {0, 10}, {1, 12}, {3, 13}} {
		p.finish(open[step.finish])
		if at() != step.want {
			t.Fatalf("after %d: %d, want %d", step.finish, at(), step.want)
		}
	}
}
