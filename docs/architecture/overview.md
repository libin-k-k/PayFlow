# PayFlow System Architecture

PayFlow is a hybrid distributed payment infrastructure simulation platform built with **Laravel (PHP 8.4)**, **Go (1.27)**, **React + TypeScript + Tailwind CSS**, **MySQL 8.4**, and **Redis 7**.

## Service Ownership

| Service | Stack | Path | Port | Responsibility |
|---|---|---|---|---|
| Financial Core API | Laravel (PHP 8.4) | `apps/backend/laravel-core` | `8000` | Merchants, auth, RBAC, API keys, orders, payments, refunds, ledger, settlements, reconciliation, disputes, audit logs, transactional outbox |
| Payment Orchestrator | Go 1.27 | `apps/services/payment-orchestrator` | `8081` | Provider selection, method-aware routing, timeouts, circuit breakers, status inquiry |
| Webhook Engine | Go 1.27 | `apps/services/webhook-engine` | `8082` | HMAC-SHA256 signing, event deduplication, exponential backoff retries, DLQ & replay |
| Risk Engine | Go 1.27 | `apps/services/risk-engine` | `8083` | Velocity checks, duplicate fingerprinting, explainable risk scoring (`0-100`) |
| Merchant Panel | React + Vite + Tailwind | `apps/merchant-panel` | `5173` | Merchant-facing dashboard |
| Control Admin Panel | React + Vite + Tailwind | `apps/control-panel` | `5174` | Internal platform administration console |
| Observability | Prometheus + Grafana | `infrastructure/monitoring` | `9090` / `3000` | Metrics scraping (`/metrics` with `METRICS_TOKEN`) and dashboards |

## Modular Laravel Core

`apps/backend/laravel-core` follows a DDD-inspired modular monolith structure under `app/Modules/<Module>/` (`Domain`, `Application`, `Infrastructure`, `Presentation`). Each module owns its own route file (`Presentation/Routes/api.php`) auto-loaded inside the `/api/v1` prefix by `routes/api.php`:

- `Authentication`, `Merchant`, `Orders`, `Payments`, `Refunds`, `Ledger`, `Settlements`, `Reconciliation`, `Disputes`, `Audit`, `Platform`.

## Core Boundaries

1. **MySQL is the financial source of truth:** Redis is used only for caching, rate limiting, and queues.
2. **Strict table ownership:** Only `laravel-core` reads or writes financial tables in MySQL. Go services communicate with Laravel over authenticated internal APIs and versioned event contracts.
3. **Short database transactions:** Never hold MySQL locks while making HTTP calls to Go services or external providers.
4. **Transactional outbox:** Financial state changes write domain events to `outbox_events` in the same MySQL transaction as the state update, guaranteeing at-least-once delivery to the Webhook Engine. Laravel registers the merchant webhook endpoint with the engine, then dispatch sends `endpoint_id` rather than a caller-chosen URL or secret.
5. **Integer minor units:** All monetary amounts are stored as integer minor units (`BIGINT UNSIGNED`, e.g. `100.50` INR = `10050` paise).

## Architecture Decision Records

Decisions are tracked under `docs/decisions/`:

- [ADR-001: Hybrid Laravel and Go Architecture](decisions/ADR-001-hybrid-laravel-go-architecture.md)
