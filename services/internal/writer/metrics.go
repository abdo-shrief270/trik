package writer

import (
	"github.com/prometheus/client_golang/prometheus"
	"github.com/prometheus/client_golang/prometheus/promauto"
)

// lane is "messages" or "statuses". No label ever holds a number, a workspace or anything else from a record.
var (
	handled = promauto.NewCounterVec(prometheus.CounterOpts{
		Name: "trik_writer_deliveries_total", Help: "By outcome: stored, repeated (was there already), unknown (nobody's number), refused (disconnected or moved), dead."}, []string{"lane", "outcome"})
	troubles = promauto.NewCounterVec(prometheus.CounterOpts{
		Name: "trik_writer_retries_total", Help: "Tries that failed, by what was away: postgres, redpanda, commit."}, []string{"lane", "what"})
	batch = promauto.NewHistogramVec(prometheus.HistogramOpts{
		Name: "trik_writer_batch_records", Help: "Records taken together.", Buckets: []float64{1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000}}, []string{"lane"})
	storeSeconds = promauto.NewHistogramVec(prometheus.HistogramOpts{
		Name: "trik_writer_store_seconds", Help: "One insert, with its commit.", Buckets: []float64{.001, .0025, .005, .01, .025, .05, .1, .25, .5, 1, 2.5, 5, 20}}, []string{"lane"})
	waited = promauto.NewHistogramVec(prometheus.HistogramOpts{
		Name: "trik_writer_wait_seconds", Help: "From the intake's accept to the row.", Buckets: []float64{.01, .025, .05, .1, .25, .5, 1, 2.5, 5, 10, 30, 60, 300, 3600}}, []string{"lane"})
	lag = promauto.NewGaugeVec(prometheus.GaugeOpts{
		Name: "trik_writer_lag_records", Help: "Records in the partition that aren't stored yet."}, []string{"lane", "partition"})
)
