# PayFlow Live Recheck

Generated: 2026-12-26
Scope: Follow-up inspection of `issue.txt` against current `main`, plus the test run on the same day.

Current source has since closed the gaps recorded below. Signed dispatch now requires a trusted `endpoint_id`, caller `target_url` and `secret` are rejected, webhook secrets are encrypted, `/metrics` requires `METRICS_TOKEN`, and the later remaining-issue pass added admin operations screens, cookie sessions, Redis-backed webhook and risk state, and a Redis password. Use `docs/audit/live-recheck-final.md` for the current verification record.

Status values: VERIFIED SAFE, PARTIALLY FIXED, NOT FIXED, NOT VERIFIED, NOT APPLICABLE.

## Summary

The earlier report that Go auth, durable webhook storage, and asynchronous dispatch are unused is stale for current source. Those paths are wired in the server entry points, and the 2026-12-26 test run confirmed them on freshly started current binaries.

The remaining P0 gap in current source is that a signed webhook dispatch still carries `target_url` and `secret` in the JSON body. Laravel fills those fields from the merchant's registered endpoint, but the Go API still trusts whatever the signed caller sends.

A separate runtime finding: the Docker Compose stack that is currently running on this machine is an older image set. Unsigned requests to its Go services succeed. That stack was not rebuilt from the current Compose files.

## Executed results (2026-12-26)

| Check | Result |
|---|---|
| `php artisan test` | passed, 75 tests, 449 assertions |
| `./vendor/bin/pint --test` | passed |
| `gofmt`, `go vet`, `go test -race -count=1 ./...`, `go build ./...` for all three Go services | passed |
| Named webhook restart and HTTP 202 tests | passed |
| Named Go auth, replay, CORS tests | passed |
| Merchant and Control Panel `npm run lint` | exit 0, with existing oxlint warnings |
| Merchant and Control Panel `npm run build` | passed |
| `docker compose --env-file .env.example config` | passed |
| Production overlay Compose config | passed |
| Six Docker image builds tagged `*:recheck` | passed; layers were cached from the previous build |
| Live HTTP checks against current binaries on ports 18081-18083 | 30 of 31 scripted checks passed; the one failure was an over-strict DLQ assertion, rechecked below |

Live current-binary checks that passed:

- Empty `INTERNAL_SERVICE_CLIENTS` refuses orchestrator startup.
- Production webhook startup refuses an empty `WEBHOOK_STATE_PATH`.
- Risk engine refuses a placeholder fingerprint secret.
- Wildcard CORS refuses orchestrator startup.
- Unsigned sensitive routes return 401.
- A signed orchestrator request returns 200, and the same nonce replay returns 401.
- An unknown service id returns 401.
- Signed risk evaluation returns 200, including when `X-Forwarded-For` is spoofed.
- Signed webhook dispatch returns 202 in about 1 ms.
- Duplicate `event_id` is accepted as deduplicated.
- State file is created with mode `0600` and survives process restart.
- Allowed CORS origin `OPTIONS` returns 204. Disallowed origin returns 403.
- Signed dispatch to `https://127.0.0.1/internal` returns 422.

Live current-binary checks that document remaining gaps:

- A signed dispatch with a caller-chosen HTTPS URL and secret still returns 202.
- DLQ JSON includes `"secret":""`. The actual signing secret value was not present.

Stale running Docker stack on ports 8081-8083:

- Unsigned `GET /v1/providers/status` returned 200.
- Unsigned `GET /v1/webhooks/dlq` returned 200.
- Unsigned `POST /v1/evaluate` returned 422 from the handler, so the request was not authenticated.
- Those containers still publish ports on `0.0.0.0`.

## Findings

### LR-1. Go service authentication
- Severity: P0
- Status: VERIFIED SAFE for current source
- Files: `apps/services/*/cmd/server/main.go`, `internal/security/auth.go`, `internal/security/config.go`, Laravel `InternalServiceClient.php`
- What the source does: Each `main` loads `security.LoadHTTPConfig` and passes that config into the HTTP handler. Sensitive routes use `verifier.Require("laravel-core")`. `/health` and `/metrics` stay public. A missing verifier fails closed. Laravel signs `method`, request URI, service id, timestamp, nonce, and SHA-256 body with the same HMAC scheme. Startup rejects a missing, short, or `change-me` secret.
- Test execution: named auth tests passed. Live current binaries returned 401 without credentials, 200 with a valid signature, and 401 on nonce replay.
- Runtime note: the already-running Docker Go containers do not enforce this. They need a rebuild from current source before they match the repository.

### LR-2. Webhook endpoint ownership
- Severity: P0
- Status: PARTIALLY FIXED
- Files: `apps/services/webhook-engine/internal/handler/http.go`, `apps/backend/laravel-core/app/Shared/Infrastructure/OutboxDispatcher.php`
- What the source does: `POST /v1/webhooks/dispatch` still requires `target_url` and `secret` in the body. The outbox dispatcher does not take those values from an external client. It loads the active `merchant_webhook_endpoints` row for the outbox `merchant_id`, decrypts the stored secret, and then posts both fields to Go.
- Test execution: live signed dispatch with `https://example.org/other-merchant` and a caller-chosen secret returned 202. Loopback HTTPS was still rejected with 422.
- Remaining gap: Any caller that can sign as `laravel-core` can still name an arbitrary HTTPS target and secret. Go does not resolve a trusted endpoint id. There is no test that a signed payload for merchant A is refused when it points at merchant B's URL.

### LR-3. Durable webhook storage
- Severity: P0
- Status: VERIFIED SAFE for the single-node file store
- Files: `apps/services/webhook-engine/cmd/server/main.go`, `internal/delivery/store.go`, `docker-compose.yml`
- What the source does: Startup calls `OpenStoreFromEnv` and injects the store into `EngineConfig`. Production without `WEBHOOK_STATE_PATH` exits. Compose sets `WEBHOOK_STATE_PATH=/var/lib/payflow/webhook/state.json` and mounts `webhook_data`. Snapshots are written to a temp file with mode `0600` and renamed into place.
- Test execution: `TestFileStoreSurvivesRestart`, `TestPendingDeliveryRecoversAfterRestart`, and `TestProductionRequiresStatePath` passed. A live current binary wrote a `0600` state file and kept the event id after restart.
- Limitation: This is one file on one node. It is not a multi-instance transactional store. Signing secrets are stored in that file in plaintext.

### LR-4. Asynchronous webhook acceptance
- Severity: P0
- Status: VERIFIED SAFE
- Files: `apps/services/webhook-engine/internal/handler/http.go`, `internal/delivery/engine.go`
- What the source does: The HTTP dispatch handler calls `engine.Accept`, not the blocking `Dispatch`. `Accept` persists the claim and returns `ACCEPTED`, which the handler maps to HTTP 202. Workers deliver afterward. Duplicate `event_id` claims do not start a second delivery.
- Test execution: `TestHTTPDispatchReturnsAcceptedWithoutWaiting` passed. Live signed dispatch returned 202 in about 1 ms.
- Note: DLQ replay still waits for a terminal result. That is separate from the public dispatch handler.

### LR-5. Compose port and credential safety
- Severity: P0
- Status: PARTIALLY FIXED
- Files: `docker-compose.yml`, `docker-compose.prod.yml`, `.env.example`
- What the source does: Local MySQL, Redis, Go, Nginx, and panel ports bind to `127.0.0.1`. Database passwords use `:?` and have no silent production fallback. The production overlay clears host ports for MySQL, Redis, and the three Go services. Nginx `:8000` and the two panels stay published, which is the public edge.
- Test execution: both Compose configs succeeded with `.env.example`. Rendered dev ports all used `host_ip: 127.0.0.1`. Rendered prod config kept only Nginx and the two panels published.
- Remaining gap: Compose checks that secrets are present, not that they are strong. `.env.example` still contains `DB_PASSWORD=secret` and `DB_ROOT_PASSWORD=rootsecret` as local examples, plus `change-me` service secrets that the Go processes refuse at startup. The production overlay does not set `APP_ENV=production`. The currently running containers still bind `0.0.0.0` because they were started from the older Compose file.

### LR-6. CORS
- Severity: P1
- Status: VERIFIED SAFE
- Files: `apps/services/*/internal/security/config.go`
- What the source does: Origins come from `CORS_ALLOWED_ORIGINS`. Matching is exact. `*` is rejected at startup. `OPTIONS` returns the allowlist methods and headers. Authentication is a separate middleware. Laravel `config/cors.php` uses the same environment list and does not fall back to `*`.
- Test execution: named CORS tests passed. Live current orchestrator echoed `http://127.0.0.1:5175` and rejected `http://evil.example`. Wildcard startup failed.

### LR-7. Webhook secret handling
- Severity: P1
- Status: PARTIALLY FIXED
- Files: `internal/delivery/store.go`, `internal/delivery/engine.go`
- What the source does: `ListDLQ` does not copy `rec.Secret` into the response event. Delivery logs do not include the secret. The state file is mode `0600`.
- Test execution: live DLQ JSON contained `"secret":""` and did not contain the signing secret value. The empty field is present because `WebhookEvent.Secret` has no `omitempty` tag.
- Remaining gap: The secret is still plaintext in the snapshot, and it still travels in the signed dispatch body (LR-2).

### LR-8. Webhook HTTP limits
- Severity: P1
- Status: VERIFIED SAFE
- Files: Go `cmd/server/main.go`, `internal/security/auth.go`, `internal/delivery/engine.go`, `internal/delivery/outbound.go`
- What the source does: Servers set read-header, read, and idle timeouts. Signed bodies are capped at 1 MiB. Worker count defaults to a fixed pool. Outbound responses are size-capped, and permanent 4xx responses stop retrying. Redirects are disabled.
- Test execution: webhook reliability tests passed, including permanent 4xx routing to the DLQ and a later replay.

### LR-9. Risk engine
- Severity: P1
- Status: VERIFIED SAFE
- Files: `apps/services/risk-engine/cmd/server/main.go`, `internal/scoring/evaluator.go`, `internal/handler/http.go`
- What the source does: Startup uses `NewEvaluatorFromEnv` and refuses a weak fingerprint secret. Keys are HMAC digests, with an optional previous secret. Velocity and fingerprint maps have TTL eviction and max sizes. The handler ignores `X-Forwarded-For` and `X-Real-IP`.
- Test execution: `go test -race` for risk-engine passed. Live signed evaluate returned 200 with a spoofed `X-Forwarded-For` header. Placeholder fingerprint secret refused startup.

### LR-10. Payment orchestrator
- Severity: P1
- Status: VERIFIED SAFE
- Files: `internal/resilience/circuit_breaker.go`, `internal/routing/router.go`, `cmd/server/main.go`
- What the source does: Startup loads breaker settings. Half-open probes are counted and released, including on panic. Routing uses `Available()`. Provider timeout becomes `UNKNOWN` and is recovered by inquiry, not by a blind second charge.
- Test execution: `go test -race` for payment-orchestrator passed, including the resilience package.

### LR-11. Laravel internal client
- Severity: P1
- Status: VERIFIED SAFE
- Files: `app/Shared/Infrastructure/InternalServiceClient.php`
- What the source does: Service id is fixed to `laravel-core`. Each call uses a fresh nonce and unix timestamp. The signed URI is the path plus query, matching `r.URL.RequestURI()` on the Go side. Connect timeout is 2s and the request timeout is 5s. Redirects are off. 401 and 403 become a generic upstream failure and the secret is not logged. The React panels do not import this client.
- Test execution: the full PHPUnit suite passed, including `InternalServiceClientTest`.

### LR-12. Admin authorization
- Severity: P1
- Status: VERIFIED SAFE
- Files: `app/Modules/Platform/Presentation/Routes/api.php`, Control Panel `ProtectedRoute.tsx`
- What the source does: Admin routes use `auth:api` plus a `platform.*` permission. Merchant users are rejected by `PlatformAdminAccessTest`. Status changes and webhook replays write audit rows. The React route guard is not the security boundary.
- Test execution: the full PHPUnit suite passed, including `PlatformAdminAccessTest`.

### LR-13. React lint warnings
- Severity: P1
- Status: NOT FIXED
- Files: `apps/control-panel/src/modules/{merchants,transactions,audit-logs}/*.tsx`, `apps/merchant-panel/src/hooks/useAuth.tsx` and several merchant pages
- What the source does: Data-loading effects call `setIsLoading(true)` before the request.
- Test execution: both lint commands exited 0. Merchant panel reported `set-state-in-effect` on Payments, Webhooks, Developers, Settings, and `useAuth`, plus a fast-refresh export warning on `useAuth`. Control panel reported `set-state-in-effect` on Transactions, Audit Logs, and Merchants. Both production builds passed.

### LR-14. GitHub Actions
- Severity: P2
- Status: PARTIALLY FIXED
- Files: `.github/workflows/ci.yml`
- What the source does: Hygiene validates both Compose files. Go jobs run `go test -race`. React jobs lint and build. Docker build covers all six images. Service auth tests and webhook restart tests are in the Go suites.
- Test execution: the local equivalents of those jobs passed. All six Docker builds completed. A live GitHub Actions log was not opened, so the Node 20 deprecation warning itself is NOT VERIFIED.
- Remaining gap: `actions/checkout@v4`, `actions/setup-node@v4`, and `actions/cache@v4` still target the Node 20 action runtime.

### LR-15. README claims
- Severity: P2
- Status: PARTIALLY FIXED
- Files: `README.md`, `docs/audit/final-audit-report.md`
- What the source does: Versions match PHP 8.4 and Go 1.27. Known limitations still say tokens stay in `localStorage`, risk state is in memory, and webhook state is a single file.
- Remaining gap: The README describes webhook dispatch as if the engine owns destination policy, but it does not say that the signed dispatch body still includes the URL and secret. That should stay documented as a limitation until LR-2 is closed.

## What this pass did not execute

- A GitHub Actions run on GitHub itself.
- Rebuild and restart of the already-running Docker Compose stack.
- Browser flows against the React panels.
- Secret rotation in the Merchant Panel.
