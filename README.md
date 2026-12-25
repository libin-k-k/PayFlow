# PayFlow - Open-Source Payment Infrastructure & Orchestration Platform

PayFlow is an open-source payment gateway and orchestration simulation platform built with **Laravel**, **Go**, **React**, **Tailwind CSS**, **MySQL**, and **Redis**. It is designed as a hands-on engineering project to model how modern payment aggregators handle payment lifecycles, provider routing, double-entry accounting, refunds, settlements, webhooks, reconciliation, and risk checks.

> **Note:** PayFlow runs with simulated payment providers only. It does not collect, hold, or transfer real money, and it does not store real card credentials.

## Why This Architecture

Payment systems have two very different workloads:

- **Financial domain and business rules** (orders, merchant accounts, double-entry ledgers, refunds, settlements, disputes, audit trails) live in **Laravel** with **MySQL** as the single financial source of truth.
- **High-concurrency processing workloads** (provider routing, circuit breakers, webhook delivery retries, and risk evaluation) run as independent **Go** services.
- **Merchant and operations dashboards** run as two separate **React + TypeScript + Tailwind CSS** apps.

No Go service writes directly to Laravel-owned financial tables. Services talk over authenticated internal APIs and event contracts.

## Services and Ports

| Service | Stack | Path | Local Port |
|---|---|---|---|
| Financial Core API | Laravel (PHP 8.3+) + Nginx | `apps/backend/laravel-core` | `8000` |
| Payment Orchestrator | Go | `apps/services/payment-orchestrator` | `8081` |
| Webhook Engine | Go | `apps/services/webhook-engine` | `8082` |
| Risk Engine | Go | `apps/services/risk-engine` | `8083` |
| Merchant Panel | React + Vite + Tailwind CSS | `apps/merchant-panel` | `5173` |
| Control Admin Panel | React + Vite + Tailwind CSS | `apps/control-panel` | `5174` |
| Primary Database | MySQL 8.4 | `infrastructure/mysql` | `3306` |
| Cache & Queue | Redis 7 | `infrastructure/redis` | `6379` |

## Repository Layout

```text
payflow/
├── apps/
│   ├── backend/laravel-core/           # Modular Laravel financial core
│   ├── services/
│   │   ├── payment-orchestrator/       # Provider routing, timeouts, circuit breakers
│   │   ├── webhook-engine/             # HMAC signing, retries, dead-letter queue
│   │   └── risk-engine/                # Velocity and risk rule evaluation
│   ├── merchant-panel/                 # Merchant dashboard (React + Tailwind CSS)
│   └── control-panel/                  # Internal admin console (React + Tailwind CSS)
├── packages/                           # Shared API contracts, types, and SDKs
├── infrastructure/                     # Docker, Nginx, MySQL, Redis, monitoring configs
├── docs/                               # Architecture docs and ADRs
├── tests/                              # Integration, contract, load, and e2e tests
├── docker-compose.yml
└── Makefile
```

## Core Engineering Principles

- **MySQL is the source of truth:** Redis is used for caching, rate limiting, and queues, never as authoritative financial storage.
- **Integer minor units for money:** Amounts are stored as integers (for example, `100.50` is stored as `10050`), never floating-point numbers.
- **Double-entry ledger:** Every posted journal transaction balances debits and credits. Posted entries are immutable; corrections use reversal entries.
- **Idempotent APIs:** Payment creation uses `Idempotency-Key` enforced by database uniqueness constraints and payload hashes.
- **Safe timeout handling:** A provider timeout never assumes payment failure. Attempts move to `UNKNOWN` or `PENDING` and recover through provider status inquiry.
- **Multi-tenant isolation:** Tenant identity is derived from authenticated credentials, never from frontend-supplied IDs.

## Getting Started

### Prerequisites

- PHP 8.3+ and Composer
- Go 1.24+
- Node.js 22+ and npm
- MySQL 8+ and Redis 7+ (or Docker with Docker Compose)

### 1. Configure Environment Variables

Copy the example environment file and set your local database and service values:

```bash
cp .env.example .env
```

Key variables in `.env`:

- `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `REDIS_HOST`, `REDIS_PORT`
- `PAYMENT_ORCHESTRATOR_PORT`, `WEBHOOK_ENGINE_PORT`, `RISK_ENGINE_PORT`
- `VITE_API_BASE_URL`

Also configure `apps/backend/laravel-core/.env` with your local MySQL credentials when running Laravel outside Docker.

### 2. Run with Docker Compose

```bash
make up
```

To stop all containers:

```bash
make down
```

### 3. Run Locally (Without Docker)

**Laravel Core:**

```bash
cd apps/backend/laravel-core
composer install
php artisan passport:keys
php artisan migrate --seed
php artisan serve --port=8000
```

Running `php artisan migrate --seed` (or `php artisan db:seed`) creates the Laravel Passport personal access client, seeds RBAC roles and permissions (via `spatie/laravel-permission` on the Passport `api` guard), seeds the `super_admin` user (with `Gate::before` bypassing all permission checks), and creates two demo merchants with sample orders, payments, settlements, and API keys:

- **Platform Super Admin:** `superadmin@payflow.test` / `PayFlow@2026` (`super_admin` role, bypasses all permissions via `Gate::before`)
- **Acme Commerce Pvt Ltd:** `merchant@acme.test` / `PayFlow@2026`
- **Nova Digital Retail:** `merchant@nova.test` / `PayFlow@2026`

**Go Services (run each in its own terminal):**

```bash
cd apps/services/payment-orchestrator && go run ./cmd/server
cd apps/services/webhook-engine && go run ./cmd/server
cd apps/services/risk-engine && go run ./cmd/server
```

**React Panels:**

```bash
cd apps/merchant-panel && npm install && npm run dev
cd apps/control-panel && npm install && npm run dev
```

## Available Endpoints (Current)

- `GET http://localhost:8000/api/v1/health` - Laravel Core health check
- `POST http://localhost:8000/api/v1/auth/login` - Merchant session login
- `GET http://localhost:8000/api/v1/auth/me` - Current authenticated merchant session
- `POST http://localhost:8000/api/v1/auth/logout` - Revoke current merchant session
- `GET http://localhost:8000/api/v1/merchant/dashboard` - Merchant KPI summary and recent payments
- `GET http://localhost:8000/api/v1/merchant/profile` - Authenticated merchant profile details
- `PATCH http://localhost:8000/api/v1/merchant/profile` - Update merchant business name and contact email
- `GET http://localhost:8000/api/v1/merchant/payments` - Tenant-scoped payments list (`?status=CAPTURED`)
- `POST http://localhost:8000/api/v1/merchant/payments` - Create payment with `Idempotency-Key` header
- `GET http://localhost:8000/api/v1/merchant/payments/{id}` - Payment details and status history
- `POST http://localhost:8000/api/v1/merchant/payments/{id}/transition` - Validated payment state transition
- `GET http://localhost:8000/api/v1/merchant/orders` - Tenant-scoped orders list
- `POST http://localhost:8000/api/v1/merchant/orders` - Create a tenant-scoped order
- `GET http://localhost:8000/api/v1/merchant/orders/{id}` - Single order details
- `GET http://localhost:8000/api/v1/merchant/settlements` - Tenant-scoped settlement batches
- `POST http://localhost:8000/api/v1/merchant/settlements/batches` - Create a settlement batch and simulated payout (zero double-settlement)
- `GET http://localhost:8000/api/v1/merchant/reconciliation/runs` - List automated reconciliation runs
- `POST http://localhost:8000/api/v1/merchant/reconciliation/runs` - Run provider statement reconciliation against PayFlow payments
- `GET http://localhost:8000/api/v1/merchant/disputes` - List merchant disputes
- `POST http://localhost:8000/api/v1/merchant/disputes` - Open a dispute on a captured payment
- `POST http://localhost:8000/api/v1/merchant/disputes/{id}/resolve` - Update or resolve a dispute (`UNDER_REVIEW`, `WON`, `LOST`)
- `GET http://localhost:8000/api/v1/merchant/audit-logs` - Tenant-scoped immutable audit log trail
- `GET http://localhost:8000/api/v1/merchant/refunds` - Tenant-scoped refunds list
- `POST http://localhost:8000/api/v1/merchant/refunds` - Create a partial or full refund with over-refund protection
- `GET http://localhost:8000/api/v1/merchant/ledger/balance` - Authoritative merchant payable balance from ledger entries
- `GET http://localhost:8000/api/v1/merchant/ledger/entries` - Immutable double-entry ledger lines
- `GET http://localhost:8000/api/v1/merchant/api-keys` - Tenant-scoped API key metadata
- `POST http://localhost:8000/api/v1/merchant/api-keys` - Create a merchant API key (returns secret once)
- `POST http://localhost:8000/api/v1/merchant/api-keys/{id}/revoke` - Revoke a merchant API key
- `GET http://localhost:8081/health` - Payment Orchestrator health check
- `POST http://localhost:8081/v1/payments/process` - Route and execute payment with circuit breakers and timeout handling
- `POST http://localhost:8081/v1/payments/inquire` - Provider status inquiry for timeout recovery
- `GET http://localhost:8081/v1/providers/status` - Per-provider circuit breaker states (`CLOSED`, `OPEN`, `HALF_OPEN`)
- `GET http://localhost:8082/health` - Webhook Engine health check
- `POST http://localhost:8082/v1/webhooks/dispatch` - Dispatch HMAC-SHA256 signed webhook with backoff retries and DLQ
- `GET http://localhost:8082/v1/webhooks/dlq` - List dead-lettered webhook events
- `POST http://localhost:8082/v1/webhooks/dlq/{event_id}/replay` - Replay a dead-lettered webhook event
- `GET http://localhost:8083/health` - Risk Engine health check
- `POST http://localhost:8083/v1/evaluate` - Risk Engine evaluation stub

## Testing and Builds

Run all backend tests (Laravel PHPUnit + all 3 Go services):

```bash
make test
```

Build all Go services:

```bash
make build-go
```

Build both React panels:

```bash
make build-frontend
```

### Monitoring and Load Testing

Start Prometheus (`:9090`) and Grafana (`:3000`) alongside the core stack:

```bash
docker compose -f docker-compose.yml -f infrastructure/monitoring/docker-compose.monitoring.yml up -d
```

Run k6 smoke load test and failure injection checks:

```bash
k6 run tests/load/k6-payments-smoke.js
bash tests/load/failure-injection.sh
```

## Continuous Integration (GitHub Actions)

Every push and pull request runs `.github/workflows/ci.yml` with five jobs:

- **hygiene:** Verifies no `.env` files are tracked in git and validates `docker-compose.yml`.
- **laravel-core:** Boots MySQL 8.4 and Redis 7 service containers, runs `composer validate`, Laravel Pint style checks, database migrations, and PHPUnit.
- **go-services:** Runs `gofmt`, `go vet`, `go test -race`, and `go build` across `payment-orchestrator`, `webhook-engine`, and `risk-engine`.
- **react-panels:** Runs `oxlint` and `tsc -b && vite build` for both `merchant-panel` and `control-panel`.
- **docker-build:** Validates Docker builds for all six services after tests pass.

## Roadmap

1. **Phase 1:** Monorepo setup, Docker stack, MySQL foundation, authentication, merchant module.
2. **Phase 2:** Orders, payments, payment state machine, DB-backed idempotency, OpenAPI docs.
3. **Phase 3:** Go Payment Orchestrator, provider simulators, routing rules, timeouts, circuit breakers.
4. **Phase 4:** Double-entry ledger, platform fees, merchant balances, refund engine.
5. **Phase 5:** Transactional outbox, Go Webhook Engine, retry scheduler, dead-letter queue.
6. **Phase 6:** Settlement batches, simulated payouts, automated reconciliation.
7. **Phase 7:** Go Risk Engine, dispute workflows, RBAC, audit logs.
8. **Phase 8:** Prometheus, Grafana, load testing, failure injection testing.
