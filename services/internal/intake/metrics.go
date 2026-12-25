package intake

import (
	"sync/atomic"

	"github.com/prometheus/client_golang/prometheus"
	"github.com/prometheus/client_golang/prometheus/promauto"
)

// No label ever holds a number, an address or anything else from a request.
var (
	answers = promauto.NewCounterVec(prometheus.CounterOpts{
		Name: "trik_intake_answers_total", Help: "Requests by what they were answered."}, []string{"answer"})
	seconds = promauto.NewHistogramVec(prometheus.HistogramOpts{
		Name: "trik_intake_answer_seconds", Help: "From the request's headers to the answer.",
		Buckets: []float64{.001, .0025, .005, .01, .02, .03, .05, .075, .1, .25, .5, 1, 2.5, 5, 10}}, []string{"answer"})
	records = promauto.NewCounterVec(prometheus.CounterOpts{
		Name: "trik_intake_records_total", Help: "Records Redpanda has, by kind (messages, statuses)."}, []string{"kind"})
	refusals = promauto.NewCounterVec(prometheus.CounterOpts{
		Name: "trik_intake_not_stored_total", Help: "Deliveries answered 503 because Redpanda didn't take them."}, []string{"reason"})
	bodyBytes = promauto.NewHistogram(prometheus.HistogramOpts{
		Name: "trik_intake_body_bytes", Help: "Size of signed bodies.", Buckets: prometheus.ExponentialBuckets(256, 4, 8)})
	partsPerDelivery = promauto.NewHistogram(prometheus.HistogramOpts{
		Name: "trik_intake_parts", Help: "Records a delivery becomes.", Buckets: []float64{0, 1, 2, 5, 10, 50, 250}})
	memoryInUse = newGauge("trik_intake_memory_bytes", "Memory set aside for requests in hand.")
)

type gauge struct {
	read atomic.Pointer[func() float64]
}

func newGauge(name, help string) *gauge {
	g := &gauge{}
	promauto.NewGaugeFunc(prometheus.GaugeOpts{Name: name, Help: help}, func() float64 {
		if read := g.read.Load(); read != nil {
			return (*read)()
		}
		return 0
	})
	return g
}

func (g *gauge) Set(read func() float64) { g.read.Store(&read) }
