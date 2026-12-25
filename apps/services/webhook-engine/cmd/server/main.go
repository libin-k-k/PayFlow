package main

import (
	"context"
	"errors"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/handler"
	"github.com/payflow/webhook-engine/internal/security"
)

func main() {
	httpCfg, err := security.LoadHTTPConfig(os.Getenv)
	if err != nil {
		slog.Error("invalid webhook-engine configuration", "error", err)
		os.Exit(1)
	}
	policy, err := delivery.LoadOutboundPolicy(os.Getenv)
	if err != nil {
		slog.Error("invalid webhook-engine configuration", "error", err)
		os.Exit(1)
	}
	store, err := delivery.OpenStoreFromEnv(os.Getenv)
	if err != nil {
		slog.Error("invalid webhook-engine configuration", "error", err)
		os.Exit(1)
	}

	port := os.Getenv("PORT")
	if port == "" {
		port = "8082"
	}

	engine := delivery.NewEngine(delivery.EngineConfig{
		MaxAttempts: 3,
		BaseBackoff: 100 * time.Millisecond,
		Outbound:    policy,
		Store:       store,
	})
	defer engine.Close()

	server := &http.Server{
		Addr:              ":" + port,
		Handler:           handler.NewHTTPHandler(engine, httpCfg),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      60 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	go func() {
		slog.Info("starting webhook-engine", "addr", server.Addr)
		if err := server.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			slog.Error("server error", "error", err)
			stop()
		}
	}()

	<-ctx.Done()

	shutdownCtx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	if err := server.Shutdown(shutdownCtx); err != nil {
		slog.Error("graceful shutdown failed", "error", err)
	}
}
