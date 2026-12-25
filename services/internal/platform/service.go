package platform

import (
	"context"
	"errors"
	"net/http"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"github.com/prometheus/client_golang/prometheus/promhttp"
)

// Check says whether something the service needs answers now.
type Check func(context.Context) error

// Probe answers `<service> healthcheck`, the container's health check: the image has no shell and no curl. It asks this
// container's own /readyz and ends the process; without that argument it does nothing.
func Probe() {
	if len(os.Args) < 2 || os.Args[1] != "healthcheck" {
		return
	}
	if !ready((&Env{}).Str("OPS_ADDR", ":9100")) {
		os.Exit(1)
	}
	os.Exit(0)
}

func ready(addr string) bool {
	if strings.HasPrefix(addr, ":") {
		addr = "127.0.0.1" + addr
	}
	res, err := (&http.Client{Timeout: 4 * time.Second}).Get("http://" + addr + "/readyz")
	if err != nil {
		return false
	}
	res.Body.Close()
	return res.StatusCode == http.StatusOK
}

// Signals gives a context that ends at SIGINT or SIGTERM.
func Signals() (context.Context, context.CancelFunc) {
	return signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
}

// Ops answers /healthz (the process runs), /readyz (what it needs answers) and /metrics. Serve it on a port the edge
// doesn't know: metrics are never public.
func Ops(checks map[string]Check) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusOK) })
	mux.HandleFunc("GET /readyz", func(w http.ResponseWriter, r *http.Request) {
		ctx, cancel := context.WithTimeout(r.Context(), 2*time.Second)
		defer cancel()
		for name, check := range checks {
			if err := check(ctx); err != nil {
				http.Error(w, name+" is not ready", http.StatusServiceUnavailable) // the reason may hold an address: not here
				return
			}
		}
		w.WriteHeader(http.StatusOK)
	})
	mux.Handle("GET /metrics", promhttp.Handler())
	return mux
}

// ServeOps serves Ops on addr until ctx ends, then for up to grace.
func ServeOps(ctx context.Context, addr string, checks map[string]Check, grace time.Duration) error {
	return Serve(ctx, &http.Server{Addr: addr, Handler: Ops(checks), ReadHeaderTimeout: 5 * time.Second}, grace)
}

// Serve runs an HTTP server until ctx ends, then lets requests in hand finish for up to grace.
func Serve(ctx context.Context, srv *http.Server, grace time.Duration) error {
	failed := make(chan error, 1)
	go func() { failed <- srv.ListenAndServe() }()
	select {
	case err := <-failed:
		return err
	case <-ctx.Done():
	}
	stop, cancel := context.WithTimeout(context.Background(), grace)
	defer cancel()
	if err := srv.Shutdown(stop); err != nil {
		return err
	}
	if err := <-failed; !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

// Run runs every part of a service until ctx ends or one part stops, then lets the others stop too. It gives the first error.
func Run(ctx context.Context, parts ...func(context.Context) error) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	ended := make(chan error, len(parts))
	for _, part := range parts {
		go func() { ended <- part(ctx) }()
	}
	var first error
	for range parts {
		if err := <-ended; err != nil && first == nil {
			first = err
		}
		cancel()
	}
	return first
}
