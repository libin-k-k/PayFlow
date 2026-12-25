# PayFlow Live Recheck Final Report

Generated: 2026-12-26
Scope: Focused re-audit of current `main` against `issue.txt`. Already implemented fixes were re-verified from source and tests. Only remaining verified gaps were changed.

Status values: FIXED, VERIFIED SAFE, PARTIALLY FIXED, NOT FIXED, NOT VERIFIED.

## Executed verification

| Check | Result |
|---|---|
| `php artisan test` | passed, 84 tests, 523 assertions |
| `./vendor/bin/pint --test` | passed |
| `gofmt`, `go vet`, `go test -race -count=1 ./...`, `go build ./...` for payment-orchestrator, webhook-engine, and risk-engine | passed |
| Merchant and Control Panel `npm run lint` | passed with no warnings |
| Merchant and Control Panel `npm run build` | passed |
| `docker compose config -q` and production overlay | passed |
| Live Compose rebuild onto current source | passed; Redis requires AUTH; `/metrics` without token returns 401 |
| Browser: Merchant Panel login, webhooks, settings, developers | passed against Compose on ports 5173 and 8000 |
| Browser: Control Panel login, KYC, routing, settlements, reconciliation, disputes, merchants, transactions, audit logs | passed against Compose on ports 5174 and 8000 |
| Latest GitHub Actions run on `main` | [run 26](https://github.com/libin-k-k/PayFlow/actions/runs/51831218926) for `f78b8f8` completed successfully, all 13 jobs |

The remaining-issue fixes in this pass are committed on `main`. GitHub Actions for this commit set runs after the push; the last hosted success is still run 26 on `f78b8f8`.

## Findings

### P0-ORCH. Payment orchestrator HTTP handler and auth
- Severity: P0
- Affected file: `apps/services/payment-orchestrator/cmd/server/main.go`, `internal/infrastructure/http.go`, `internal/security/`
- Root cause: The issue report assumed `NewHTTPHandler()` took no config while `main.go` passed `httpCfg`. Current source declares `NewHTTPHandler(cfg security.HTTPConfig)` and `main.go` calls `infrastructure.NewHTTPHandler(httpCfg)`.
- Fix: No handler rewrite. Sensitive routes already use the configured HMAC verifier, allow only `laravel-core`, and apply the configured CORS allowlist. `/health` stays public.
- Regression test: `TestSensitiveRoutesRejectUnauthenticatedCallers`, `TestInvalidSignatureIsUnauthorized`, `TestSignedRequestCannotBeReplayed`, `TestHTTPProcessAndProvidersStatusEndpoints`, `TestSignatureMatchesCrossLanguageVector`, Laravel `InternalServiceClientTest`.
- Actual test result: orchestrator `go test -race` passed. Laravel signs the same canonical string as Go.
- Status: VERIFIED SAFE. Invalid-signature and authorized inquire coverage was added in this pass.

### P1-WH-OWN. Webhook endpoint ownership
- Severity: P1
- Affected file: `apps/services/webhook-engine/internal/handler/http.go`, `internal/delivery/engine.go`, `apps/backend/laravel-core/app/Shared/Infrastructure/OutboxDispatcher.php`
- Root cause: An older contract accepted `target_url` and `secret` on dispatch. Current dispatch requires `endpoint_id` and `merchant_id`. Caller-supplied URL or secret returns 422. URL and signing secret are resolved from the Laravel-registered endpoint. Cross-merchant use returns 403. Registration still applies SSRF checks. Responses do not return the signing secret. DLQ listing omits the secret.
- Fix: No ownership rewrite in this pass.
- Regression test: `TestDispatchUsesRegisteredEndpointAndRejectsCrossMerchant`, `TestDispatchRejectsCallerSuppliedTargetAndSecret`, `OutboxDispatchTest`.
- Actual test result: webhook-engine `go test -race` passed. PHPUnit passed.
- Status: VERIFIED SAFE

### P1-WH-ENC. Webhook secret encryption
- Severity: P1
- Affected file: `apps/services/webhook-engine/internal/delivery/store.go`, `cmd/server/main.go`
- Root cause: Snapshots were already AES-GCM encrypted with `WEBHOOK_STATE_KEY`, startup already failed without a strong key, and the file mode was already `0600`. Key rotation was missing: a new key could not open a snapshot sealed with the previous key.
- Fix: `WEBHOOK_STATE_KEY_PREVIOUS` can decrypt an existing snapshot. New writes always use the current key. A weak previous key fails startup. Decrypt errors do not include key material.
- Regression test: `TestEncryptedStateFileHidesSecretsAndOmitsDLQSecret`, `TestEncryptedStateRejectsWrongKey`, `TestEncryptedStateRotatesWithPreviousKey`, `TestStoreRequiresStateKey`, `TestStoreRejectsWeakPreviousKey`, `TestFileStoreSurvivesRestart`.
- Actual test result: those tests passed under `go test -race`.
- Status: FIXED

### P1-DOCKER. Docker security
- Severity: P1
- Affected file: `docker-compose.yml`, `docker-compose.prod.yml`, `.env.example`
- Root cause: The issue asked to confirm production defaults, localhost binds, internal Go services, published gateway ports, health checks, and that `docker-compose.prod.yml` exists.
- Fix: Local Compose binds MySQL, Redis, and Go ports to `127.0.0.1`. The production overlay removes those host ports. Compose now also requires `APP_KEY` for Laravel containers. The previously running stack was rebuilt from current source after pending migrations and permission seed.
- Regression test: development and production `docker compose config`. Live unsigned probes against ports 8081-8083.
- Actual test result: both configs passed. After rebuild, unsigned orchestrator, webhook, and risk calls returned 401. Host ports are bound to `127.0.0.1`. Merchant login returned 200. Laravel webhook upsert synced to the engine and a signed dispatch returned 202.
- Status: FIXED for the stale live stack and missing Compose `APP_KEY`

### P1-CORS. CORS allowlists
- Severity: P1
- Affected file: `apps/services/*/internal/security/config.go`, `apps/backend/laravel-core/config/cors.php`
- Root cause: The issue asked to remove wildcard CORS from sensitive internal APIs.
- Fix: No CORS rewrite. Go `ParseOrigins` rejects `*`. Laravel CORS reads `CORS_ALLOWED_ORIGINS` and does not default to `*`. CORS is not used as authentication.
- Regression test: `TestHealthIsPublicAndCORSIsAllowlisted`, `TestCORSAllowlist`, `TestConfigFailsClosed`.
- Actual test result: Go race tests passed.
- Status: VERIFIED SAFE

### P2-DOCS. Toolchain documentation
- Severity: P2
- Affected file: `README.md`, `composer.json`, `go.mod` files, Dockerfiles, `.github/workflows/ci.yml`
- Root cause: The issue said README still documented PHP 8.3 and Go 1.24. Current README, architecture docs, CI, and Dockerfiles use PHP 8.4 and Go 1.27. `composer.json` still allows `php: ^8.3`, which is the package constraint. Runtime images and CI use PHP 8.4. Dependencies were not upgraded or downgraded.
- Fix: README now also documents `WEBHOOK_STATE_KEY_PREVIOUS`.
- Regression test: source inspection of README, Composer, Go modules, Dockerfiles, and CI.
- Actual test result: documented toolchain matches Dockerfiles and CI. README no longer mentions PHP 8.3 or Go 1.24.
- Status: VERIFIED SAFE

### P2-CI. Tests, builds, and GitHub Actions
- Severity: P2
- Affected file: `.github/workflows/ci.yml`
- Root cause: The issue required executing Laravel, Go, frontend, and Docker checks, and verifying the latest GitHub Actions run.
- Fix: No workflow rewrite in this pass.
- Regression test: local equivalents of the workflow jobs, plus the hosted run for current `origin/main`.
- Actual test result: local commands listed above passed. Hosted run 26 succeeded on `f78b8f8`.
- Status: VERIFIED SAFE for the last hosted run on `f78b8f8`. The remaining-issue commits are verified locally; the hosted run for those commits is pending the push.

## Remaining-issue pass

### WH-SYNC. Webhook endpoint sync failure
- Severity: P1
- Affected file: `apps/backend/laravel-core/app/Modules/Merchant/Presentation/Controllers/WebhookEndpointController.php`
- Root cause: Laravel saved the merchant webhook URL or rotated secret even when the webhook engine registration failed.
- Fix: Upsert and rotate now return `503 WEBHOOK_ENGINE_UNAVAILABLE` and roll the MySQL change back when sync fails.
- Regression test: `MerchantWebhookEndpointTest`.
- Actual test result: PHPUnit passed. Live upsert returned 200 and Redis stored `payflow:wh:ep`.
- Status: FIXED

### ADMIN-UI. Control Panel operations screens
- Severity: P1
- Affected file: Control Panel KYC, settlements, reconciliation, disputes, and routing pages; `PlatformAdminController`
- Root cause: Those screens were placeholders and had no matching admin APIs or permission guards.
- Fix: Laravel now exposes `/admin/kyc`, `/admin/settlements`, `/admin/reconciliation/runs`, `/admin/disputes`, and `/admin/providers/routing`. The pages call those APIs and routes require `platform.*` permissions.
- Regression test: `PlatformAdminOperationsTest`, `PlatformAdminAccessTest`.
- Actual test result: live admin GETs returned 200. Browser pages rendered live rows.
- Status: FIXED

### COOKIE-AUTH. Panel tokens in localStorage
- Severity: P1
- Affected file: `AuthController`, `AuthenticatePanelCookie`, both panel API clients
- Root cause: Panels stored the Passport token in `localStorage`.
- Fix: Login sets an httpOnly `payflow_access_token` cookie. Panels send `credentials: 'include'` and `X-PayFlow-Panel: 1`. API clients can still use Bearer tokens.
- Regression test: `AuthenticationApiTest`.
- Actual test result: live cookie login restored `/auth/me`. Browser sessions survived reload on Settings and Developers.
- Status: FIXED

### WH-REDIS. Webhook state store
- Severity: P1
- Affected file: `apps/services/webhook-engine/internal/delivery/`
- Root cause: Delivery state lived in one encrypted file, so two engine instances could not share claims.
- Fix: Compose sets `REDIS_HOST` and the engine stores AES-GCM records in Redis with `SET NX` claims. Production requires Redis. Local tests can still use the file store.
- Regression test: `TestRedisStoreSharesClaimsAcrossClients`, `TestProductionRequiresRedis`.
- Actual test result: webhook-engine `go test -race` passed. Live engine started against Compose Redis.
- Status: FIXED

### RISK-REDIS. Risk velocity windows
- Severity: P1
- Affected file: `apps/services/risk-engine/internal/scoring/`
- Root cause: IP velocity and duplicate fingerprints lived in process memory.
- Fix: Compose risk-engine uses Redis ZSET and fingerprint keys. Production requires Redis. Redis errors fail closed with `RISK_STORE_UNAVAILABLE`.
- Regression test: `TestRedisWindowsShareVelocityAndDuplicates`, `TestProductionRequiresRedis`.
- Actual test result: risk-engine `go test -race` passed. Live evaluate wrote `payflow:risk:ip` and `payflow:risk:fp`.
- Status: FIXED

### REDIS-AUTH. Redis password
- Severity: P1
- Affected file: `docker-compose.yml`, Laravel `AppServiceProvider`
- Root cause: Compose Redis had no `requirepass`.
- Fix: Compose starts Redis with `REDIS_PASSWORD`. Laravel production refuses a weak Redis password. Redis is attached to `payflow-internal` so the Go services can reach it.
- Regression test: Compose config and live `redis-cli ping`.
- Actual test result: unauthenticated ping returned `NOAUTH`. Authenticated ping returned `PONG`.
- Status: FIXED

### METRICS-AUTH. Public `/metrics`
- Severity: P2
- Affected file: Go `LoadHTTPConfig`, Prometheus scrape config
- Root cause: `/metrics` was unauthenticated.
- Fix: Each Go service requires `METRICS_TOKEN`. Prometheus reads the same token from a gitignored credentials file.
- Regression test: service auth tests for `/metrics` with and without the bearer token.
- Actual test result: live `/metrics` returned 401 without the token and 200 with it. `/health` stayed 200.
- Status: FIXED

### LINT-EFFECT. React fetch-on-mount warnings
- Severity: P2
- Affected file: Merchant and Control Panel pages
- Root cause: Fetch-on-mount effects called local `load()` helpers that set state.
- Fix: Those pages now start the request in the effect and apply results in promise callbacks.
- Regression test: `npm run lint` and `npm run build` for both panels.
- Actual test result: both lint runs exited 0 with no warnings.
- Status: FIXED

## Known remaining limitations

- Local Compose still publishes MySQL, Redis, and Go ports on loopback. Production overlay removes those publishes.
- Go `/metrics` endpoints are still coarse process metrics, not a full payment, webhook, and risk metric set.
- GitHub Actions has not yet run on the remaining-issue commits.
