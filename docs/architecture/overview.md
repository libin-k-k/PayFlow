# PayFlow System Architecture

PayFlow is a hybrid distributed payment infrastructure simulation platform built with Laravel, Go, React, Tailwind CSS, MySQL, and Redis.

## Service Ownership

| Service | Stack | Path | Port | Responsibility |
|---|---|---|---|---|
| Financial Core API | Laravel (PHP 8.3+) | `apps/backend/laravel-core` | `8000` | Merchants, auth, RBAC, API keys, orders, payments, refunds, ledger, settlements, reconciliation, disputes, audit logs, transactional outbox |
| Payment Orchestrator | Go | `apps/services/payment-orchestrator` | `8081` | Provider selection, routing rules, timeouts, circuit breakers, response normalization |
| Webhook Engine | Go | `apps/services/webhook-engine` | `8082` | HMAC signing, merchant event delivery, retries, replay, dead-letter queue |
| Risk Engine | Go | `apps/services/risk-engine` | `8083` | Velocity checks, duplicate detection, explainable risk scoring |
| Merchant Panel | React + Vite + Tailwind | `apps/merchant-panel` | `5173` | Merchant-facing dashboard |
| Control Admin Panel | React + Vite + Tailwind | `apps/control-panel` | `5174` | Internal platform administration console |

## Core Boundaries

1. **MySQL is the financial source of truth**: Redis is used only for caching, rate limiting, and queues.
2. **Strict table ownership**: Only `laravel-core` reads or writes financial tables in MySQL. Go services communicate with Laravel over authenticated internal APIs and event contracts.
3. **Short database transactions**: Never hold MySQL locks while making HTTP calls to Go services or external providers.
4. **Integer minor units**: All monetary amounts are stored as integer minor units (for example, `100.50` INR is stored as `10050` paise).

## Architecture Decision Records

Decisions are tracked under `docs/decisions/`:

- `ADR-001-hybrid-laravel-go-architecture.md`
