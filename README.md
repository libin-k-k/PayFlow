# PayFlow

<p align="center">
  <img alt="PayFlow banner" src="docs/assets/payflow-banner.png" width="100%" />
</p>

### Hybrid Distributed Payment Infrastructure & Orchestration Platform

**PayFlow** is an open-source payment gateway and orchestration simulation platform built with **Laravel (PHP 8.4)**, **Go (1.27)**, **React + TypeScript + Tailwind CSS**, **MySQL 8.4**, and **Redis 7**. It models how modern payment aggregators separate financial correctness from high-concurrency processing: double-entry accounting, DB-backed idempotency, provider timeout recovery, circuit breakers, transactional outbox delivery, settlements, reconciliation, and explainable risk scoring.

> **Disclaimer:** PayFlow runs with simulated payment providers only. It does not collect, hold, or transfer real money, and it does not store real card credentials.

<p align="center">
  <img alt="Laravel" src="https://img.shields.io/badge/Laravel-Financial%20Core-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" />
  <img alt="Go" src="https://img.shields.io/badge/Go-1.27%20Processing%20Services-00ADD8?style=for-the-badge&logo=go&logoColor=white" />
  <img alt="React" src="https://img.shields.io/badge/React-19%20Dashboards-61DAFB?style=for-the-badge&logo=react&logoColor=0B0D12" />
  <img alt="MySQL" src="https://img.shields.io/badge/MySQL-8.4%20Source%20of%20Truth-4479A1?style=for-the-badge&logo=mysql&logoColor=white" />
  <img alt="Redis" src="https://img.shields.io/badge/Redis-7%20Cache%20%26%20Queues-DC382D?style=for-the-badge&logo=redis&logoColor=white" />
  <img alt="Prometheus" src="https://img.shields.io/badge/Prometheus-Metrics-E6522C?style=for-the-badge&logo=prometheus&logoColor=white" />
  <img alt="Docker" src="https://img.shields.io/badge/Docker-Compose-2496ED?style=for-the-badge&logo=docker&logoColor=white" />
</p>

> **How to read this document**
>
> | Audience | Start here |
> |---|---|
> | **Hiring Manager / Recruiter** | [1. Overview & Problem Statement](#1-overview--problem-statement) -> [2. Key Capabilities](#2-key-capabilities) |
> | **CTO / Staff Engineer** | [3. System Architecture](#3-system-architecture) -> [4. Payment Lifecycle & State Machine](#4-payment-lifecycle--state-machine) |
> | **Backend / FinTech Engineer** | [5. Financial Ledger & Data Integrity](#5-financial-ledger--data-integrity) -> [6. Distributed Reliability & Security](#6-distributed-reliability--security) |
> | **Developer (Run Locally)** | [7. Monorepo Structure](#7-monorepo-structure) -> [8. Getting Started](#8-getting-started) |

---

## Table of Contents

1. [Overview & Problem Statement](#1-overview--problem-statement)
2. [Key Capabilities](#2-key-capabilities)
3. [System Architecture](#3-system-architecture)
4. [Payment Lifecycle & State Machine](#4-payment-lifecycle--state-machine)
5. [Financial Ledger & Data Integrity](#5-financial-ledger--data-integrity)
6. [Distributed Reliability & Security](#6-distributed-reliability--security)
7. [Monorepo Structure](#7-monorepo-structure)
8. [Getting Started](#8-getting-started)
9. [Services & Application URLs](#9-services--application-urls)
10. [Testing, Observability & CI/CD](#10-testing-observability--cicd)
11. [Known Limitations](#11-known-limitations)
12. [Documentation](#12-documentation)
13. [Author & License](#13-author--license)

---

## 1. Overview & Problem Statement

### Why payment systems fail in production

Most payment bugs are not syntax errors. They happen at the boundary between network unreliability and financial state:

| Failure Mode | Real-World Cost | How PayFlow Handles It |
|---|---|---|
| Client retries after a network drop | Duplicate customer charges | DB-backed `Idempotency-Key` with row locks and SHA-256 payload hashing |
| Upstream gateway times out | Marking a captured payment as `FAILED` | Timeout moves payment to `UNKNOWN` and triggers provider status inquiry |
| Floating-point money math | Rounding drift across thousands of orders | Integer minor units (`BIGINT UNSIGNED`) across every table and API |
| Concurrent refund requests | Refunding more than the captured amount | `SELECT ... FOR UPDATE` on parent payment before creating refunds |
| Unreliable webhook delivery | Merchants miss payment confirmations | Transactional outbox + Go Webhook Engine with HMAC, backoff retries, and DLQ |
| Double settlement runs | Paying out the same captured payment twice | Unique DB constraint on `settlement_items.payment_id` |

### Architectural Thesis

> Financial domain rules and transactional integrity belong in **Laravel + MySQL**. High-concurrency provider routing, webhook delivery, and risk evaluation belong in **Go**. No Go service ever writes directly to Laravel-owned financial tables.

---

## 2. Key Capabilities

- **Modular Financial Core (Laravel):** DDD-layered modules (`Authentication`, `Merchant`, `Orders`, `Payments`, `Refunds`, `Ledger`, `Settlements`, `Reconciliation`, `Disputes`, `Audit`) with module-scoped API routes and standardized `/api/v1/` envelopes.
- **Payment Orchestration (Go):** Method-aware provider routing (`UPI`, `CARD`, `NETBANKING`, `WALLET`), per-provider 3-state circuit breakers (`CLOSED`, `OPEN`, `HALF_OPEN`), automatic failover, and timeout recovery via status inquiry.
- **Double-Entry Financial Ledger:** Balanced journal postings (`SUM(DEBIT) == SUM(CREDIT)`), automated platform fee calculation, immutable entries, and reversal-based refund and settlement accounting.
- **Transactional Outbox & Webhook Engine (Go):** Atomic event recording in MySQL, HMAC-SHA256 payload signing (`timestamp.body`), `event_id` deduplication, exponential backoff with jitter, and replayable dead-letter queue (DLQ).
- **Settlements & Reconciliation:** Batch settlement generation with zero double-settlement guarantees and automated provider statement reconciliation to surface amount or status mismatches.
- **Explainable Risk Engine (Go) & Disputes:** Deterministic risk scoring (`0-100`) using amount thresholds, IP velocity windows, and HMAC duplicate fingerprints, paired with dispute lifecycle tracking (`OPEN -> UNDER_REVIEW / WON / LOST`) and immutable audit logs.
- **Merchant & Control Panels (React):** Two standalone React + TypeScript + Tailwind CSS frontends with a strict 4-file CSS architecture (`color.css`, `style.css`, `responsive.css`, `animation.css`). The Merchant Panel uses a light treasury workspace for payments, refunds, disputes, settlements, ledger reports, and webhook endpoint setup. The Control Admin Panel uses a dark operations console for merchant status, KYC review, platform payments, settlements, reconciliation, disputes, audit logs, service health, provider circuit breakers, routing, webhook DLQ inspection, and sample risk evaluation. Both share the PayFlow mark as the sidebar logo and browser favicon, tokenized colors, accessible status badges, a fixed desktop sidebar with a thin overlay scroll treatment, and responsive layouts.

---

## 3. System Architecture

### 3.1 System Context

```mermaid
flowchart TB
  subgraph Clients["Frontend & Merchant Clients"]
    MP["Merchant Panel<br/>React :5173"]
    CP["Control Admin Panel<br/>React :5174"]
    EXT["Merchant Backend / SDK"]
  end

  subgraph Core["Financial Core Plane"]
    LARAVEL["Laravel Financial Core API<br/>PHP 8.4 · Passport · Spatie RBAC · :8000"]
  end

  subgraph Processing["Go Processing Plane"]
    ORCH["Payment Orchestrator<br/>Go :8081<br/>Routing · Circuit Breakers"]
    WH["Webhook Engine<br/>Go :8082<br/>HMAC · Retries · DLQ"]
    RISK["Risk Engine<br/>Go :8083<br/>Velocity · Rule Scoring"]
  end

  subgraph Data["Data & Observability"]
    MYSQL[("MySQL 8.4<br/>Financial Source of Truth")]
    REDIS[("Redis 7<br/>Cache · Queues")]
    PROM["Prometheus :9090<br/>Grafana :3000"]
  end

  MP -->|"REST /api/v1 (Bearer)"| LARAVEL
  CP -->|"REST /api/v1 (Bearer)"| LARAVEL
  EXT -->|"REST /api/v1 + Idempotency-Key"| LARAVEL

  LARAVEL --> MYSQL
  LARAVEL --> REDIS
  LARAVEL -->|"Process / Inquire"| ORCH
  LARAVEL -->|"Outbox Events"| WH
  LARAVEL -->|"Pre-Auth Score"| RISK

  ORCH -.->|"/metrics"| PROM
  WH -.->|"/metrics"| PROM
  RISK -.->|"/metrics"| PROM
```

### 3.2 Service Ownership Map

| Service | Stack | Responsibility | Data Ownership |
|---|---|---|---|
| `apps/backend/laravel-core` | Laravel (PHP 8.4) | Merchants, auth, RBAC, API keys, orders, payments, refunds, ledger, settlements, reconciliation, disputes, audit logs, outbox | Owns all MySQL financial tables |
| `apps/services/payment-orchestrator` | Go 1.27 | Provider selection, failover routing, circuit breakers, timeouts, status inquiry | Stateless + in-memory breaker state |
| `apps/services/webhook-engine` | Go 1.27 | HMAC-SHA256 signing, event deduplication, exponential backoff retries, DLQ & replay | Delivery & DLQ state |
| `apps/services/risk-engine` | Go 1.27 | Velocity checks, duplicate fingerprinting, explainable risk scoring (`approve` / `manual_review` / `reject`) | Sliding-window risk state |
| `apps/merchant-panel` | React + Vite + Tailwind | Merchant self-service portal (payments, refunds, disputes, ledger reports, API keys, profile) | Consumes Laravel API |
| `apps/control-panel` | React + Vite + Tailwind | Internal platform operations console (health, providers, webhooks, risk) | Consumes Laravel and Go service APIs |

### 3.3 Why Hybrid Laravel + Go

- **Laravel** accelerates complex business workflows: relational migrations, transactional outbox writes, double-entry accounting, RBAC policies, and merchant onboarding.
- **Go** handles I/O-heavy, latency-sensitive paths with low memory overhead, native concurrency, and explicit `context` timeout propagation.
- **Strict boundary:** Go services communicate with Laravel only through authenticated HTTP contracts and never touch MySQL financial tables directly. See [ADR-001](docs/decisions/ADR-001-hybrid-laravel-go-architecture.md) for the full trade-off analysis.

---

## 4. Payment Lifecycle & State Machine

### 4.1 End-to-End Flow

```mermaid
sequenceDiagram
  autonumber
  participant M as Merchant Client
  participant L as Laravel Core
  participant R as Risk Engine (Go)
  participant O as Payment Orchestrator (Go)
  participant DB as MySQL
  participant W as Webhook Engine (Go)

  M->>L: POST payment + Idempotency-Key
  L->>DB: Lock & check idempotency_keys (SHA-256 hash)
  L->>R: Evaluate velocity & amount risk
  R-->>L: approve / manual_review / reject + reasons
  L->>DB: Create payment (CREATED -> PROCESSING)
  L->>O: Route to provider (circuit breaker protected)
  alt Provider Captures
    O-->>L: CAPTURED
    L->>DB: Update status + post balanced ledger + write outbox_events
    L->>W: Dispatch signed webhook (HMAC-SHA256)
  else Provider Timeout
    O-->>L: UNKNOWN (timeout != failure)
    L->>DB: Record UNKNOWN status
    L->>O: Run status inquiry to reconcile final state
  end
  L-->>M: Standardized /api/v1 envelope
```

### 4.2 Payment State Machine

```mermaid
stateDiagram-v2
  [*] --> CREATED
  CREATED --> PROCESSING
  CREATED --> CANCELLED
  CREATED --> EXPIRED
  PROCESSING --> AUTHORIZED
  PROCESSING --> CAPTURED
  PROCESSING --> FAILED
  PROCESSING --> UNKNOWN
  PROCESSING --> PENDING
  UNKNOWN --> PENDING
  UNKNOWN --> AUTHORIZED
  UNKNOWN --> CAPTURED
  UNKNOWN --> FAILED
  PENDING --> AUTHORIZED
  PENDING --> CAPTURED
  PENDING --> FAILED
  AUTHORIZED --> CAPTURED
  AUTHORIZED --> CANCELLED
  AUTHORIZED --> FAILED
  CAPTURED --> [*]
  FAILED --> [*]
  CANCELLED --> [*]
  EXPIRED --> [*]
```

Every transition is validated by `PaymentStateMachine` and appended to `payment_status_histories` for full lifecycle traceability.

---

## 5. Financial Ledger & Data Integrity

### 5.1 Double-Entry Accounting

Every financial event posts a balanced journal transaction in `ledger_transactions` and `ledger_entries`. If `SUM(DEBIT) != SUM(CREDIT)`, `LedgerService` throws `UnbalancedLedgerTransactionException` and aborts the database transaction.

| Financial Event | Debit Account | Credit Account(s) |
|---|---|---|
| **Payment Capture** (1.5% platform fee) | `PROVIDER_CLEARING` (gross amount) | `MERCHANT_PAYABLE` (net amount), `PLATFORM_FEE_REVENUE` (fee) |
| **Refund** | `MERCHANT_PAYABLE` (refund amount) | `PROVIDER_CLEARING` (refund amount) |
| **Settlement Payout** | `MERCHANT_PAYABLE` (batch net) | `SETTLEMENT_CLEARING` (batch net) |

### 5.2 Core Data Invariants

- **MySQL is the single source of truth:** Redis is used only for caching, rate limiting, and queues, never for balances or idempotency.
- **Integer minor units only:** Amounts are stored as `BIGINT UNSIGNED` integers (for example, `100.50` = `10050` paise) with explicit `CHAR(3)` currency codes.
- **Immutable ledger entries:** Posted rows are never updated or deleted; corrections and refunds always create reversal entries.
- **Idempotent financial postings:** `ledger_transactions.idempotency_key` enforces uniqueness at the database level so retries can never double-post money.
- **Authoritative balances:** Merchant balances are derived directly from ledger entries rather than mutable balance counters.

---

## 6. Distributed Reliability & Security

- **Authentication & RBAC:** Laravel Passport (`auth:api`) personal access tokens paired with `spatie/laravel-permission` on the `api` guard. `super_admin` bypasses checks via `Gate::before`.
- **Multi-Tenant Isolation:** Merchant identity is always resolved from the authenticated token (`merchant.context` middleware), never trusted from request payloads or query parameters. Cross-tenant access attempts are blocked at the query and authorization layers.
- **API Key Hygiene:** Generated keys follow `pf_{mode}_{48_hex}`. Only the SHA-256 hash and a 16-character prefix are persisted; the raw secret is shown once at creation time.
- **Circuit Breakers & Failover:** Each simulated gateway (`razorpay_sim`, `stripe_sim`, `payu_sim`) has its own circuit breaker. Repeated provider failures open the breaker and route eligible payment methods to healthy fallback providers. After the reset timeout the breaker enters `HALF_OPEN` and admits only a bounded number of probe requests (default 1). Extra concurrent traffic fails over. The breaker closes only after the configured success threshold.
- **Transactional Outbox & At-Least-Once Webhooks:** Outbox rows are written inside the financial DB transaction. `payflow:outbox-dispatch` claims committed rows, then calls the Go Webhook Engine after the claim transaction commits. The engine accepts a dispatch, persists the event, and returns `202`. Background workers sign with `HMAC-SHA256(secret, timestamp + "." + body)`, retry transient `5xx` / network errors with exponential backoff + jitter, and move terminal failures to a replayable DLQ. Duplicate `event_id` values are claimed atomically. Delivery state survives process restart.
- **Structured Observability:** Services emit structured logs with correlation metadata and expose Prometheus `/metrics` endpoints.

---

## 7. Monorepo Structure

```text
payflow/
├── apps/
│   ├── backend/laravel-core/           # Modular Laravel financial core (DDD modules)
│   │   ├── app/Modules/                # Authentication, Merchant, Orders, Payments,
│   │   │                               # Refunds, Ledger, Settlements, Reconciliation,
│   │   │                               # Disputes, Audit
│   │   └── tests/                      # PHPUnit unit & feature suites
│   ├── services/
│   │   ├── payment-orchestrator/       # Go: routing, circuit breakers, timeout recovery
│   │   ├── webhook-engine/             # Go: HMAC signing, retries, DLQ & replay
│   │   └── risk-engine/                # Go: velocity windows & explainable scoring
│   ├── merchant-panel/                 # React merchant workspace (4-file CSS architecture)
│   └── control-panel/                  # React control console (4-file CSS architecture)
├── packages/api-contracts/             # OpenAPI v1 specification
├── docs/                               # Architecture docs, schema, security, ADRs
│   └── assets/                         # PayFlow logo and README banner
├── infrastructure/
│   ├── docker/                         # Service Dockerfiles & Nginx config
│   ├── mysql/                          # MySQL configuration
│   ├── redis/                          # Redis configuration
│   └── monitoring/                     # Prometheus, Grafana & monitoring compose overlay
├── tests/load/                         # k6 load tests & failure injection scripts
├── .github/workflows/ci.yml            # 5-job GitHub Actions CI pipeline
├── docker-compose.yml
├── docker-compose.prod.yml
└── Makefile
```

---

## 8. Getting Started

### 8.1 Prerequisites

- PHP 8.4 and Composer
- Go 1.27
- Node.js 22+ and npm
- MySQL 8.4+ and Redis 7+ (or Docker with Docker Compose)

### 8.2 Clone & Configure Environment

```bash
git clone https://github.com/libin-k-k/PayFlow.git
cd PayFlow
cp .env.example .env
```

Generate a Laravel `APP_KEY` and put it in the root `.env`. Compose will not start Laravel without it:

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"
```

Key environment variables in `.env`:

| Variable Group | Variables |
|---|---|
| Application | `APP_ENV`, `APP_DEBUG`, `APP_KEY` (required by Compose Laravel containers) |
| Database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_ROOT_PASSWORD` |
| Cache & Queue | `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` (required by Compose) |
| Go Services | `PAYMENT_ORCHESTRATOR_PORT`, `WEBHOOK_ENGINE_PORT`, `RISK_ENGINE_PORT` |
| Circuit breaker | `CIRCUIT_FAILURE_THRESHOLD` (default 3), `CIRCUIT_SUCCESS_THRESHOLD` (default 1), `CIRCUIT_HALF_OPEN_MAX_PROBES` (default 1), `CIRCUIT_RESET_TIMEOUT` (default `30s`) |
| Internal auth | `INTERNAL_LARAVEL_SERVICE_SECRET` (required, at least 32 bytes, shared by Laravel and the Go services) |
| Operator seed | `PAYFLOW_SUPER_ADMIN_PASSWORD` (required when `APP_ENV=production`) |
| CORS | `CORS_ALLOWED_ORIGINS` (exact origins, comma-separated, no wildcards; used by the Laravel API and the Go services) |
| Webhook targets | `APP_ENV`, `WEBHOOK_ALLOW_HTTP_TARGETS`, `WEBHOOK_ALLOW_PRIVATE_TARGETS` (dev and test only) |
| Webhook state | `WEBHOOK_STATE_KEY` (required, at least 32 bytes; encrypts Redis or file state), `WEBHOOK_STATE_KEY_PREVIOUS` (optional rotation), `REDIS_HOST` (required when `APP_ENV=production`; Compose shares webhook state in Redis), `WEBHOOK_STATE_PATH` (local file fallback when Redis is not configured) |
| Metrics | `METRICS_TOKEN` (required; Prometheus sends `Authorization: Bearer`) |
| Outbox dispatcher | `OUTBOX_BATCH_SIZE`, `OUTBOX_MAX_ATTEMPTS`, `OUTBOX_LEASE_SECONDS`, `OUTBOX_BASE_BACKOFF_SECONDS`, `OUTBOX_MAX_BACKOFF_SECONDS` |
| Risk engine | `RISK_FINGERPRINT_SECRET` (required, at least 32 bytes), `RISK_FINGERPRINT_SECRET_PREVIOUS` (optional rotation), `REDIS_HOST` (required when `APP_ENV=production`; Compose shares velocity windows in Redis), `RISK_VELOCITY_LIMIT`, `RISK_VELOCITY_WINDOW`, `RISK_DUPLICATE_WINDOW`, `RISK_MAX_IP_ENTRIES`, `RISK_MAX_FINGERPRINT_ENTRIES` |
| Frontend | `VITE_API_BASE_URL` |

Generate the internal service secret, webhook state key, Redis password, and metrics token with `openssl rand -hex 32`. Put them in `INTERNAL_LARAVEL_SERVICE_SECRET`, `WEBHOOK_STATE_KEY`, `REDIS_PASSWORD`, and `METRICS_TOKEN`. Docker Compose hands the service secret to each Go service as `laravel-core=<secret>`, and refuses to start the stack while `APP_KEY`, those values, or the database passwords are missing from `.env`. `.env.example` is for local Compose only. Production must replace the sample database passwords and set `APP_ENV=production`.

When running Laravel outside Docker, also configure `apps/backend/laravel-core/.env` with your local MySQL credentials.

### 8.2.1 Go Service Authentication

The sensitive endpoints of the Go services accept only requests signed by `laravel-core`. Each request carries these headers:

| Header | Value |
|---|---|
| `X-PayFlow-Service-Id` | Caller id, for example `laravel-core` |
| `X-PayFlow-Service-Timestamp` | Unix seconds, accepted within 5 minutes of server time |
| `X-PayFlow-Service-Nonce` | Unique value per request, rejected if reused within the replay window |
| `X-PayFlow-Service-Signature` | Hex HMAC-SHA256 over `METHOD`, request URI, service id, timestamp, nonce, and SHA-256 of the body, joined by newlines |

Missing or invalid credentials return `401`. A valid caller outside the endpoint allowlist returns `403`. `/health` stays public. `/metrics` requires `Authorization: Bearer <METRICS_TOKEN>`. Request bodies are capped at 1 MiB.

Browsers never receive these secrets. The Control Panel calls `/api/v1/admin/*` on Laravel, and Laravel signs the request to the Go service (`providers`, `providers/routing`, `webhooks/dlq`, `risk/evaluate`, and `system-health`). Laravel also exposes admin routes for KYC, settlements, reconciliation, and disputes.

### 8.3 Run with Docker Compose

```bash
make up
```

`make up` builds the stack, then runs `php artisan migrate --force --seed` inside `laravel-core`. That creates the financial tables and demo accounts. If local MySQL or Redis already occupy `3306` or `6379`, publish alternate host ports:

```bash
MYSQL_HOST_PORT=3307 REDIS_HOST_PORT=6380 make up
```

Re-run schema updates later with:

```bash
make migrate
```

Stop all containers:

```bash
make down
```

Local Compose publishes MySQL, Redis, and the Go services on `127.0.0.1` only. For a host that should not expose those ports at all:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d
```

Compose waits for health checks before starting dependents. Laravel, Nginx, the Go services, and both panels define health checks. Redis joins both `payflow-data` and `payflow-internal` so Laravel, the webhook engine, and the risk engine can share it.

### 8.4 Run Locally (Without Docker)

**1. Laravel Financial Core:**

```bash
cd apps/backend/laravel-core
composer install
php artisan passport:keys
php artisan migrate --seed
php artisan serve --port=8000
php artisan payflow:outbox-dispatch --loop
```

Laravel reads `INTERNAL_LARAVEL_SERVICE_SECRET`, `CORS_ALLOWED_ORIGINS`, and the Go service URLs (`ORCHESTRATOR_INTERNAL_URL`, `WEBHOOK_INTERNAL_URL`, `RISK_INTERNAL_URL`) from `apps/backend/laravel-core/.env`.

Seeded demo accounts created by `php artisan migrate --seed`:

| Role | Email | Password |
|---|---|---|
| Platform Super Admin (Control Panel) | `superadmin@payflow.test` | `PayFlow@2026` (dev and test only, set `PAYFLOW_SUPER_ADMIN_PASSWORD` elsewhere) |
| Acme Commerce Pvt Ltd (Merchant) | `merchant@acme.test` | `PayFlow@2026` |
| Nova Digital Retail (Merchant) | `merchant@nova.test` | `PayFlow@2026` |

**2. Go Services (run each in a separate terminal):**

```bash
export INTERNAL_SERVICE_CLIENTS="laravel-core=$INTERNAL_LARAVEL_SERVICE_SECRET"
export METRICS_TOKEN
cd apps/services/payment-orchestrator && go run ./cmd/server
cd apps/services/webhook-engine && WEBHOOK_STATE_PATH=data/webhook-state.json WEBHOOK_STATE_KEY="$WEBHOOK_STATE_KEY" go run ./cmd/server
cd apps/services/risk-engine && RISK_FINGERPRINT_SECRET="$RISK_FINGERPRINT_SECRET" go run ./cmd/server
```

Each Go process refuses to start without a strong `METRICS_TOKEN`. Compose also requires `REDIS_PASSWORD` and starts Redis with `requirepass`.

**3. React Applications:**

```bash
cd apps/merchant-panel && npm install && npm run dev
cd apps/control-panel && npm install && npm run dev
```

The Control Panel sign-in page accepts platform operator accounts only. Merchant accounts are refused there.

---

## 9. Services & Application URLs

| Service | Stack | Path | Local URL |
|---|---|---|---|
| Financial Core API | Laravel (PHP 8.4) + Nginx | `apps/backend/laravel-core` | `http://localhost:8000` |
| Outbox Dispatcher | Laravel Artisan | `apps/backend/laravel-core` | no public port (`payflow:outbox-dispatch --loop`) |
| Payment Orchestrator | Go 1.27 | `apps/services/payment-orchestrator` | `http://localhost:8081` |
| Webhook Engine | Go 1.27 | `apps/services/webhook-engine` | `http://localhost:8082` |
| Risk Engine | Go 1.27 | `apps/services/risk-engine` | `http://localhost:8083` |
| Merchant Panel | React + Vite + Tailwind | `apps/merchant-panel` | `http://localhost:5173` |
| Control Admin Panel | React + Vite + Tailwind | `apps/control-panel` | `http://localhost:5174` |
| Primary Database | MySQL 8.4 | `infrastructure/mysql` | `localhost:3306` |
| Cache & Queue | Redis 7 | `infrastructure/redis` | `localhost:6379` |
| Prometheus | Prometheus v3.2 | `infrastructure/monitoring` | `http://localhost:9090` |
| Grafana | Grafana 11.5 | `infrastructure/monitoring` | `http://localhost:3000` |

---

## 10. Testing, Observability & CI/CD

### Backend Tests & Builds

```bash
# Run Laravel PHPUnit + all 3 Go test suites
make test

# Build Go binaries
make build-go

# Build Merchant Panel and Control Panel production bundles
make build-frontend
```

Security and tenancy checks covered by PHPUnit, live API smoke, and the notes in [Security Testing Notes](docs/security/security-testing.md).

### Monitoring Stack (Prometheus & Grafana)

```bash
# Prometheus reads the scrape token from this gitignored file.
# Use the same value as METRICS_TOKEN in .env.
cp infrastructure/monitoring/metrics_token.example infrastructure/monitoring/metrics_token
docker compose -f docker-compose.yml -f infrastructure/monitoring/docker-compose.monitoring.yml up -d
```

### Load Testing & Failure Injection

```bash
# k6 smoke load test (thresholds: read p95 < 200ms, write p95 < 400ms, error rate < 1%)
k6 run tests/load/k6-payments-smoke.js

# Inject provider timeouts, status inquiries, and high-risk duplicate attempts
bash tests/load/failure-injection.sh
```

### Continuous Integration (GitHub Actions)

Every push and pull request runs `.github/workflows/ci.yml` across five jobs:

- **hygiene:** Verifies no `.env` files are committed and validates `docker-compose.yml` plus the production overlay.
- **laravel-core:** Boots MySQL 8.4 and Redis 7, runs `composer validate`, Laravel Pint, migrations, and PHPUnit.
- **go-services:** Runs `gofmt`, `go vet`, `go test -race`, and `go build` across all three Go services.
- **react-panels:** Runs `oxlint` and `tsc -b && vite build` for both React panels.
- **docker-build:** Validates Docker image builds for all six services after tests pass.

---

## 11. Known Limitations

- Payment providers (`razorpay_sim`, `stripe_sim`, `payu_sim`) are deterministic simulators designed for testing routing, timeouts, and circuit breakers rather than live acquiring rails.
- Compose stores webhook delivery state in Redis, encrypted with `WEBHOOK_STATE_KEY`. Set `WEBHOOK_STATE_KEY_PREVIOUS` while rotating that key. Local tests can still use the encrypted file store when `REDIS_HOST` is empty.
- Compose stores risk velocity and duplicate windows in Redis so more than one risk-engine instance shares the same counters. Fingerprint keys are HMAC digests, not raw email addresses.
- Merchants register one webhook URL through the Merchant Panel Webhooks page or `PUT /api/v1/merchant/webhook-endpoint`. The signing secret is shown once. Laravel then registers that endpoint with the webhook engine. If that sync fails, Laravel rolls the change back and returns `503`. Dispatch uses `endpoint_id` and `merchant_id`. The engine rejects caller-supplied `target_url` or `secret` values and still validates the registered destination before delivery.
- The Control Panel and Merchant Panel authenticate with an httpOnly `payflow_access_token` cookie. API clients can still send a Bearer token. Cookie requests must include `X-PayFlow-Panel: 1`.
- Control Panel KYC, settlements, reconciliation, disputes, and routing screens call the Laravel admin API.
- Neither React panel has a component test runner yet. CI currently runs lint and production builds.
- Designed for single-node Docker Compose parity out of the box; multi-region deployment and MySQL read-replica routing are out of scope for the local simulation stack.

---

## 12. Documentation

Detailed technical references and API contracts live under `docs/` and `packages/`:

- [System Architecture Overview](docs/architecture/overview.md)
- [ADR-001: Hybrid Laravel + Go Architecture](docs/decisions/ADR-001-hybrid-laravel-go-architecture.md)
- [Database Schema & Invariants](docs/database/schema.md)
- [Payment Lifecycle & State Machine](docs/payment-lifecycle/state-machine.md)
- [Double-Entry Ledger Design](docs/ledger/double-entry.md)
- [Authentication & Multi-Tenant Security](docs/security/auth-and-tenancy.md)
- [Security Testing Notes](docs/security/security-testing.md)
- [Initial Audit Report](docs/audit/initial-audit.md)
- [Final Audit Report](docs/audit/final-audit-report.md)
- [Live Recheck](docs/audit/live-recheck.md)
- [Live Recheck Final Report](docs/audit/live-recheck-final.md)
- [API v1 Reference](docs/api/v1-endpoints.md)
- [OpenAPI v1 Contract](packages/api-contracts/openapi-v1.yaml)

---

## 13. Author & License

**Developer:** Libin K K  
**Portfolio:** https://www.libinkk.in  
**GitHub:** https://github.com/libin-k-k  

Licensed under the MIT License.
