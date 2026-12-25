package main

import (
	"net/http"
	"os"
	"time"

	"trik.chat/services/internal/platform"
)

func main() {
	log := platform.Logger("message-writer")
	env := &platform.Env{}
	addr := env.Str("OPS_ADDR", ":9100")
	if err := env.Err(); err != nil {
		log.Error("not started", "err", err)
		os.Exit(1)
	}
	ctx, stop := platform.Signals()
	defer stop()

	srv := &http.Server{Addr: addr, Handler: platform.Ops(nil), ReadHeaderTimeout: 5 * time.Second}
	log.Info("started", "ops", addr)
	if err := platform.Serve(ctx, srv, 10*time.Second); err != nil {
		log.Error("stopped", "err", err)
		os.Exit(1)
	}
	log.Info("stopped")
}
