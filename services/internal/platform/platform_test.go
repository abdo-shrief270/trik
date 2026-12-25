package platform

import (
	"context"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestEnvNamesEveryProblemAndNoValue(t *testing.T) {
	t.Setenv("SIZE", "s3cret-by-mistake")
	t.Setenv("WAIT", "-1s")
	e := &Env{}
	e.Required("MISSING")
	if got := e.Int("SIZE", 5, 1, 10); got != 5 {
		t.Fatalf("SIZE = %d", got)
	}
	e.Duration("WAIT", time.Second)
	err := e.Err()
	if err == nil {
		t.Fatal("no error")
	}
	for _, want := range []string{"MISSING", "SIZE", "WAIT"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("%q isn't named in %q", want, err)
		}
	}
	if strings.Contains(err.Error(), "s3cret") {
		t.Errorf("the value is in the error: %q", err)
	}
}

func TestReadyzFailsWithoutSayingWhy(t *testing.T) {
	h := Ops(map[string]Check{"redpanda": func(context.Context) error { return errors.New("dial 10.0.0.9:9092") }})
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest(http.MethodGet, "/readyz", nil))
	if w.Code != http.StatusServiceUnavailable || strings.Contains(w.Body.String(), "10.0.0.9") {
		t.Fatalf("%d %q", w.Code, w.Body)
	}
}

func TestServeLetsARequestInHandFinish(t *testing.T) {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := l.Addr().String()
	l.Close()
	started := make(chan struct{})
	srv := &http.Server{Addr: addr, Handler: http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		close(started)
		time.Sleep(200 * time.Millisecond)
		w.WriteHeader(http.StatusNoContent)
	})}
	ctx, stop := context.WithCancel(context.Background())
	served, code := make(chan error, 1), make(chan int, 1)
	go func() { served <- Serve(ctx, srv, 2*time.Second) }()
	go func() {
		for range 50 {
			if r, err := http.Get("http://" + addr); err == nil {
				r.Body.Close()
				code <- r.StatusCode
				return
			}
			time.Sleep(10 * time.Millisecond)
		}
		code <- 0
	}()
	select {
	case <-started:
	case <-time.After(3 * time.Second):
		t.Fatal("the server never answered")
	}
	stop()
	if got := <-code; got != http.StatusNoContent {
		t.Fatalf("the request in hand got %d", got)
	}
	if err := <-served; err != nil {
		t.Fatal(err)
	}
}
