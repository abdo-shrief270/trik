// Loadtest plays Meta for the load test of the Go services (ADR 0017, docs/runbooks/load-test.md), on a machine of its own:
// customers who write, the Graph API that takes campaign messages (slowly, refusing some, forgetting to answer others), and the
// "sent, delivered, read" that follow each one. It never forgets what it did: tests/load/peak/check.py compares that with Trik's
// database. Only for test servers: it calls one address it is given, under a host name that exists nowhere, with a secret made for the test.
package main

import (
	"compress/gzip"
	"context"
	"crypto/subtle"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"trik.chat/services/internal/platform"
)

// meta is one run at a time: a new plan starts from nothing.
type meta struct {
	token string
	ca    []byte
	run   atomic.Pointer[run]
}

func main() {
	env := &platform.Env{}
	addr, token := env.Str("LISTEN", ":8443"), env.Required("LOAD_TOKEN")
	if err := env.Err(); err != nil {
		log.Fatal(err)
	}
	cert, ca, err := certificate()
	if err != nil {
		log.Fatal(err)
	}
	m := &meta{token: token, ca: ca}
	srv := &http.Server{Addr: addr, Handler: m.routes(), TLSConfig: &tls.Config{Certificates: []tls.Certificate{cert}}, ReadHeaderTimeout: 10 * time.Second}
	ctx, stop := platform.Signals()
	defer stop()
	go func() {
		<-ctx.Done()
		end, cancel := context.WithTimeout(context.Background(), time.Second)
		defer cancel()
		_ = srv.Shutdown(end)
	}()
	log.Printf("Meta is ready on %s", addr)
	if err := srv.ListenAndServeTLS("", ""); err != http.ErrServerClosed {
		log.Fatal(err)
	}
}

func (m *meta) routes() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /ca.pem", func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write(m.ca) })
	mux.HandleFunc("POST /plan", m.mine(func(w http.ResponseWriter, r *http.Request) {
		var p plan
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<20)).Decode(&p); err != nil {
			http.Error(w, err.Error(), http.StatusBadRequest)
			return
		}
		next, err := newRun(p)
		if err != nil {
			http.Error(w, err.Error(), http.StatusBadRequest)
			return
		}
		if old := m.run.Swap(next); old != nil {
			old.stop()
		}
	}))
	mux.HandleFunc("POST /start", m.mine(m.with(func(_ http.ResponseWriter, _ *http.Request, r *run) { r.start() })))
	mux.HandleFunc("POST /stop", m.mine(m.with(func(_ http.ResponseWriter, _ *http.Request, r *run) { r.stop() })))
	mux.HandleFunc("GET /state", m.mine(m.with(func(w http.ResponseWriter, req *http.Request, r *run) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(r.state(spans(req.URL.Query().Get("without"))))
	})))
	mux.HandleFunc("GET /truth", m.mine(m.with(func(w http.ResponseWriter, _ *http.Request, r *run) {
		z := gzip.NewWriter(w)
		defer z.Close()
		r.truth(z)
	})))
	mux.HandleFunc("POST /{version}/{number}/messages", m.with(func(w http.ResponseWriter, req *http.Request, r *run) { r.graph(w, req) }))
	return mux
}

func (m *meta) mine(next http.HandlerFunc) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if subtle.ConstantTimeCompare([]byte(r.Header.Get("Authorization")), []byte("Bearer "+m.token)) != 1 {
			http.Error(w, "not the token this side printed", http.StatusForbidden)
			return
		}
		next(w, r)
	}
}

func (m *meta) with(next func(http.ResponseWriter, *http.Request, *run)) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if now := m.run.Load(); now != nil {
			next(w, r, now)
			return
		}
		http.Error(w, "no plan yet", http.StatusServiceUnavailable)
	}
}

// spans reads "10-25,40-55": seconds of the run to leave out of the times (something was killed then).
func spans(text string) (out [][2]int) {
	for _, part := range strings.Split(text, ",") {
		from, to, ok := strings.Cut(part, "-")
		a, err := strconv.Atoi(from)
		b, err2 := strconv.Atoi(to)
		if ok && err == nil && err2 == nil {
			out = append(out, [2]int{a, b})
		}
	}
	return out
}

func init() { log.SetOutput(os.Stdout); log.SetFlags(log.Ltime) }

func id(parts ...any) string {
	return "wamid.load." + strings.ReplaceAll(strings.TrimSpace(fmt.Sprintln(parts...)), " ", ".")
}
