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

	"github.com/payflow/risk-engine/internal/handler"
	"github.com/payflow/risk-engine/internal/scoring"
	"github.com/payflow/risk-engine/internal/security"
)

func main() {
	httpCfg, err := security.LoadHTTPConfig(os.Getenv)
	if err != nil {
		slog.Error("invalid risk-engine configuration", "error", err)
		os.Exit(1)
	}
	evaluator, err := scoring.NewEvaluatorFromEnv(os.Getenv)
	if err != nil {
		slog.Error("invalid risk-engine configuration", "error", err)
		os.Exit(1)
	}

	port := os.Getenv("PORT")
	if port == "" {
		port = "8083"
	}

	server := &http.Server{
		Addr:              ":" + port,
		Handler:           handler.NewHTTPHandlerWithEvaluator(evaluator, httpCfg),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      60 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	go func() {
		slog.Info("starting risk-engine", "addr", server.Addr)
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
