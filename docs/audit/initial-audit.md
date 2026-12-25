# PayFlow Initial Technical Audit Report

Generated: 2026-12-25
Scope: Full repository inventory and verification of issues listed in `Issue.txt` against actual source code.

## 1. Repository Inventory

### Applications & Services
- **Backend Financial Core (`apps/backend/laravel-core`)**: Laravel 13, PHP 8.4, MySQL 8.4, Laravel Passport, Spatie Permission.
  - Modules under `app/Modules/`: `Audit`, `Disputes`, `Ledger`, `Orders`, `Payments`, `Reconciliation`, `Refunds`, `Settlements` (plus auth/merchant portal routes).
  - Tests: `HealthTest`, `MerchantPortalApiTest`, `LedgerAndRefundsApiTest`, `SettlementsAndReconciliationApiTest`.
- **Payment Orchestrator (`apps/services/payment-orchestrator`)**: Go HTTP service (`:8081`).
  - Packages: `internal/{application,domain,infrastructure,providers,resilience,routing}`.
- **Webhook Engine (`apps/services/webhook-engine`)**: Go HTTP service (`:8082`).
  - Packages: `internal/{delivery,handler}`.
- **Risk Engine (`apps/services/risk-engine`)**: Go HTTP service (`:8083`).
  - Packages: `internal/{handler,scoring}`.
- **Merchant Panel (`apps/merchant-panel`)**: React + TypeScript + Vite + Tailwind CSS (`:5173`).
  - Has mandatory 4 CSS files under `src/styles/`: `color.css`, `style.css`, `responsive.css`, `animation.css`.
- **Control Panel (`apps/control-panel`)**: React + TypeScript + Vite + Tailwind CSS (`:5174`).
  - Has mandatory 4 CSS files under `src/styles/`: `color.css`, `style.css`, `responsive.css`, `animation.css`.
- **Infrastructure & CI**:
  - `docker-compose.yml`, `infrastructure/monitoring/docker-compose.monitoring.yml`, `infrastructure/monitoring/prometheus.yml`.
  - `.github/workflows/ci.yml` (hygiene, laravel-core, go-services with `-race`, react-panels, docker-build).

---

## 2. Verified P0 - Critical Security Issues

### P0-1: Webhook Engine SSRF & Untrusted Destination/Secret Acceptance
- **Severity**: P0 (Critical)
- **Affected Files**:
  - `apps/services/webhook-engine/internal/delivery/engine.go`
  - `apps/services/webhook-engine/internal/handler/http.go`
- **Verified Behavior**:
  - `POST /v1/webhooks/dispatch` accepts arbitrary `target_url` and `secret` directly in the request body.
  - `NewEngine` creates a default `&http.Client{Timeout: 5 * time.Second}` with no custom `DialContext`, no redirect restriction, and no scheme/IP/DNS validation.
- **Reproduction Scenario**:
  - Send `POST /v1/webhooks/dispatch` with `target_url: "http://169.254.169.254/latest/meta-data/"` or `"http://127.0.0.1:8000/api/v1/health"`. The service performs the outbound HTTP request directly.
- **Recommended Fix**:
  - Add strict URL scheme validation (`https` required in production, configurable for local dev/tests).
  - Resolve DNS and validate all resolved IP addresses inside a custom `net.Dialer` `Control` / `DialContext` hook (blocking loopback, private RFC1918, link-local, multicast, unspecified, and cloud metadata IPs) to prevent DNS rebinding.
  - Disable HTTP redirects (`CheckRedirect` returning `http.ErrUseLastResponse` or error).
  - Set explicit transport timeouts (dial, TLS handshake, response header, overall).
  - Add automated SSRF security tests covering localhost, private IPv4/IPv6, link-local, metadata, redirects, and malformed URLs.

### P0-2: Unauthenticated Internal Go Service Endpoints
- **Severity**: P0 (Critical)
- **Affected Files**:
  - `apps/services/payment-orchestrator/internal/infrastructure/http.go`
  - `apps/services/webhook-engine/internal/handler/http.go`
  - `apps/services/risk-engine/internal/handler/http.go`
- **Verified Behavior**:
  - All sensitive endpoints (`POST /v1/payments/process`, `POST /v1/payments/inquire`, `GET /v1/providers/status`, `POST /v1/webhooks/dispatch`, `GET /v1/webhooks/dlq`, `POST /v1/webhooks/dlq/{event_id}/replay`, `POST /v1/evaluate`) have zero authentication or authorization middleware.
- **Reproduction Scenario**:
  - Any unauthenticated caller on the network can invoke `POST http://localhost:8081/v1/payments/process` or `POST http://localhost:8082/v1/webhooks/dispatch` without credentials and receive `200 OK`.
- **Recommended Fix**:
  - Implement shared internal service-to-service authentication middleware (HMAC-SHA256 signed request headers with timestamp replay window or constant-time bearer service token via environment configuration).
  - Return `401 Unauthorized` on missing/invalid credentials and `403 Forbidden` on unauthorized service identity.
  - Keep `/health` intentionally minimal and non-sensitive.

### P0-3: Unrestricted Wildcard CORS on All Go Services
- **Severity**: P0 (Critical)
- **Affected Files**:
  - `apps/services/payment-orchestrator/internal/infrastructure/http.go` (`withCORS`)
  - `apps/services/webhook-engine/internal/handler/http.go` (`withCORS`)
  - `apps/services/risk-engine/internal/handler/http.go` (`withCORS`)
- **Verified Behavior**:
  - All three services hardcode `Access-Control-Allow-Origin: *`.
- **Reproduction Scenario**:
  - Any browser origin can make cross-origin requests to internal Go services.
- **Recommended Fix**:
  - Replace wildcard `*` with an explicit allowlist loaded from environment configuration (e.g., `CORS_ALLOWED_ORIGINS`), separating development and production defaults, and omit `Access-Control-Allow-Origin` for disallowed origins.

### P0-4: Control Admin Panel Missing Authentication & Backend Admin Authorization
- **Severity**: P0 (Critical)
- **Affected Files**:
  - `apps/control-panel/src/app/App.tsx`
  - `apps/control-panel/src/services/api.ts`
  - `apps/backend/laravel-core/routes/api.php`
- **Verified Behavior**:
  - `apps/control-panel/src/app/App.tsx` renders all 13 admin pages directly with no login screen, no auth context, and no route guards.
  - `apps/control-panel/src/services/api.ts` calls Go services directly (`localhost:8081/8082/8083`) without any auth token.
  - Laravel has no `/api/v1/admin/*` endpoints or admin role/permission enforcement for platform operations.
- **Reproduction Scenario**:
  - Open `http://localhost:5174/` in a browser; full admin UI loads immediately without authentication.
- **Recommended Fix**:
  - Implement Laravel admin authentication and RBAC-protected `/api/v1/admin/*` routes with backend authorization tests.
  - Add login flow, auth provider, protected routes, token expiration handling, and logout to `apps/control-panel`.
  - Route Control Panel requests through authenticated Laravel admin APIs rather than unauthenticated direct browser-to-Go calls.

### P0-5: Default Weak Credentials & Exposed Internal Ports in Docker Compose
- **Severity**: P0 (Critical)
- **Affected Files**:
  - `docker-compose.yml`
  - `.env.example`
- **Verified Behavior**:
  - `docker-compose.yml` falls back to `secret` / `rootsecret` for MySQL passwords and publishes MySQL (`3306`), Redis (`6379`), and all three Go services (`8081`, `8082`, `8083`) to all host interfaces (`0.0.0.0`).
- **Recommended Fix**:
  - Bind local dev ports explicitly to `127.0.0.1` or isolate internal services on a private Docker network.
  - Separate production compose/config so missing required secrets fail closed.

---

## 3. Verified P1 - Reliability, Financial & Frontend Issues

### P1-1: Circuit Breaker Allows Unlimited Concurrent Probes in HALF_OPEN State
- **Severity**: P1 (High)
- **Affected File**: `apps/services/payment-orchestrator/internal/resilience/circuit_breaker.go`
- **Verified Behavior**:
  - In `Allow()` (lines 65-80), once `cb.state == StateHalfOpen`, every subsequent concurrent call returns `true` without any probe limit.
  - Single success immediately closes the breaker without a configurable `successThreshold`.
- **Recommended Fix**:
  - Track `halfOpenInFlight` and `halfOpenMaxProbes` (default 1) plus `halfOpenSuccesses` / `successThreshold` under the mutex, releasing the probe slot on completion. Add concurrent `-race` tests.

### P1-2: Webhook Engine Non-Atomic Deduplication, In-Memory State, and Synchronous Delivery
- **Severity**: P1 (High)
- **Affected File**: `apps/services/webhook-engine/internal/delivery/engine.go`
- **Verified Behavior**:
  - `Dispatch()` checks `e.delivered[event.EventID]`, unlocks, executes HTTP delivery, and only records in `e.delivered` after success. Concurrent requests with the same `event_id` both execute outbound HTTP calls.
  - `delivered` and `dlq` are in-memory maps lost on service restart.
  - `POST /v1/webhooks/dispatch` blocks synchronously across retries.
- **Recommended Fix**:
  - Atomically claim `event_id` as `IN_FLIGHT` under lock (or Redis/DB store) before delivery so concurrent duplicates are deduplicated immediately.
  - Add bounded async worker pool and durable backing store (or pluggable store interface with Redis/file persistence).
  - Add timestamp replay window validation to `VerifySignature` in `signer.go`.

### P1-3: Risk Engine Unbounded Memory Growth & Plaintext Email Fingerprints
- **Severity**: P1 (High)
- **Affected File**: `apps/services/risk-engine/internal/scoring/evaluator.go`
- **Verified Behavior**:
  - `ipHits` and `fingerprints` maps grow without bound; expired entries for inactive IPs/fingerprints are never evicted.
  - `fingerprints` map keys contain raw plaintext `CustomerEmail` (`fmt.Sprintf("%s|%s|...", ..., req.CustomerEmail, ...)`).
- **Recommended Fix**:
  - Hash fingerprint keys using keyed HMAC-SHA256 (never store plaintext email in memory keys).
  - Add periodic/lazy TTL eviction and max-entry cap for both `ipHits` and `fingerprints`.
  - Validate IP address format (`netip.ParseAddr`) and avoid trusting spoofed headers.

### P1-4: Transactional Outbox Dispatcher Missing
- **Severity**: P1 (High)
- **Affected File**: `apps/backend/laravel-core/app/Shared/Infrastructure/OutboxService.php`
- **Verified Behavior**:
  - `OutboxService::record()` writes `PENDING` rows to `outbox_events` inside the DB transaction (good), but no worker/command currently polls and dispatches `PENDING` outbox events to `webhook-engine`.
- **Recommended Fix**:
  - Implement an idempotent outbox relay command/job with `SKIP LOCKED` row claiming, retry backoff, and dead-letter status handling.

---

## 4. Verified Safe (Already Handled Correctly)

- **Double-Entry Ledger (`LedgerService.php`)**: Uses integer minor units (`intdiv`, zero floats), enforces `SUM(debits) === SUM(credits)` before posting, enforces idempotency key per journal, and computes merchant balances directly from `ledger_entries`.
- **Refund Concurrency (`CreateRefundHandler.php`)**: Wraps refund creation in `DB::transaction()` with `lockForUpdate()` on the `Payment` row, checks `alreadyRefundedMinor + amountMinor > payment->amount_minor`, and posts ledger + outbox atomically.
- **Settlement Integrity (`CreateSettlementBatchHandler.php`)**: Uses `DB::transaction()` + `lockForUpdate()` on eligible `CAPTURED` payments, excludes already-settled payments via `whereNotExists` on `settlement_items`, verifies capture ledger exists, and posts settlement payout + outbox atomically.
- **Payment Idempotency (`CreatePaymentHandler.php`)**: Uses `DB::transaction()` + `lockForUpdate()` on `IdempotencyKey`, hashes request payload with SHA-256, compares with `hash_equals`, replays original response on match, and rejects payload mismatch with `IDEMPOTENCY_CONFLICT`.
- **Provider Timeout Handling (`orchestrator.go`)**: Explicitly returns `UNKNOWN` on `context.DeadlineExceeded` instead of `FAILED`, preventing blind retries.
- **Webhook HMAC Primitive (`signer.go`)**: Uses HMAC-SHA256 with constant-time `hmac.Equal`.
- **Frontend 4-File CSS Architecture**: Both `apps/merchant-panel` and `apps/control-panel` contain `color.css`, `style.css`, `responsive.css`, and `animation.css` under `src/styles/`.

---

## 5. Recommended Next Execution Order

1. **Phase 2 (P0 Security)**: Fix P0-1 (Webhook SSRF), P0-2 (Go Service Auth), P0-3 (CORS), P0-4 (Control Panel Auth + Laravel Admin RBAC), P0-5 (Docker secrets/ports).
2. **Phase 3 & 4 (P1 Reliability)**: Fix Circuit Breaker half-open concurrency, Webhook atomic dedup/durability, Risk Engine memory bounds + hashed fingerprints, and Laravel Outbox dispatcher.
3. **Phase 5-8 (Frontend, Infra, Docs, Full Validation)**: Run full test suites (PHPUnit, `go test -race`, frontend lint/build, Docker builds) and produce `docs/audit/final-audit-report.md`.
