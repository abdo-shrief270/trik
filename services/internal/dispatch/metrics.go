package dispatch

import "github.com/prometheus/client_golang/prometheus"

// Metrics carry no number, workspace or customer: labels are the provider and words from this package.
type Metrics struct {
	sends        *prometheus.CounterVec
	handedBack   *prometheus.CounterVec
	throttles    *prometheus.CounterVec
	holds        prometheus.Counter
	records      *prometheus.CounterVec
	storeErrors  *prometheus.CounterVec
	callSeconds  *prometheus.HistogramVec
	planSeconds  prometheus.Histogram
	turnSeconds  prometheus.Histogram
	writeSeconds prometheus.Histogram
	batchSize    *prometheus.HistogramVec
	calls        prometheus.Gauge
	outcomes     prometheus.Gauge
	buffered     prometheus.Gauge
	lag          *prometheus.GaugeVec
}

func NewMetrics(r prometheus.Registerer) *Metrics {
	name := func(n, help string) prometheus.Opts {
		return prometheus.Opts{Namespace: "trik", Subsystem: "dispatcher", Name: n, Help: help}
	}
	hist := func(n, help string, buckets ...float64) prometheus.HistogramOpts {
		return prometheus.HistogramOpts{Namespace: "trik", Subsystem: "dispatcher", Name: n, Help: help, Buckets: buckets}
	}
	m := &Metrics{
		sends:        prometheus.NewCounterVec(prometheus.CounterOpts(name("sends_total", "Attempts by how they ended: sent, failed, retry, throttled, unknown (never sent again), release (begun, not called).")), []string{"provider", "outcome"}),
		handedBack:   prometheus.NewCounterVec(prometheus.CounterOpts(name("handed_back_total", "Sends not begun, by reason.")), []string{"reason"}),
		throttles:    prometheus.NewCounterVec(prometheus.CounterOpts(name("throttles_total", "Answers that paused a whole number.")), []string{"provider"}),
		holds:        prometheus.NewCounter(prometheus.CounterOpts(name("holds_total", "Times a number's campaigns were held because the provider was failing."))),
		records:      prometheus.NewCounterVec(prometheus.CounterOpts(name("records_total", "Records read, by result: taken, dead.")), []string{"result"}),
		storeErrors:  prometheus.NewCounterVec(prometheus.CounterOpts(name("database_errors_total", "Database calls that failed and were tried again.")), []string{"call"}),
		callSeconds:  prometheus.NewHistogramVec(hist("call_seconds", "One call to the provider.", .05, .1, .2, .3, .5, 1, 2, 5, 10, 20), []string{"provider"}),
		planSeconds:  prometheus.NewHistogram(hist("planned_to_begun_seconds", "From Laravel's plan to the begin.", .1, .5, 1, 2, 5, 10, 20, 30, 60, 120, 300)),
		turnSeconds:  prometheus.NewHistogram(hist("turn_seconds", "How far ahead a number's next free moment was.", .001, .01, .05, .1, .25, .5, 1, 5)),
		writeSeconds: prometheus.NewHistogram(hist("outcome_write_seconds", "From the provider's answer to the stored outcome.", .01, .025, .05, .1, .25, .5, 1, 5, 30)),
		batchSize:    prometheus.NewHistogramVec(hist("database_batch_sends", "Sends in one database call.", 1, 5, 20, 50, 100, 200, 500, 1000), []string{"call"}),
		calls:        prometheus.NewGauge(prometheus.GaugeOpts(name("calls_in_flight", "Sends begun whose call hasn't ended."))),
		outcomes:     prometheus.NewGauge(prometheus.GaugeOpts(name("outcomes_waiting", "Outcomes not stored yet."))),
		buffered:     prometheus.NewGauge(prometheus.GaugeOpts(name("buffered_bytes", "Records in memory."))),
		lag:          prometheus.NewGaugeVec(prometheus.GaugeOpts(name("lag_records", "Records not finished yet, by partition.")), []string{"partition"}),
	}
	r.MustRegister(m.sends, m.handedBack, m.throttles, m.holds, m.records, m.storeErrors, m.callSeconds, m.planSeconds, m.turnSeconds, m.writeSeconds,
		m.batchSize, m.calls, m.outcomes, m.buffered, m.lag)
	return m
}
