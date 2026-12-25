# PayFlow Live Recheck Final Report

Generated: 2026-12-26
Scope: Remaining issues from `docs/audit/live-recheck.md` and `issue.txt`.

Status values: FIXED, VERIFIED SAFE, PARTIALLY FIXED, NOT FIXED, NOT VERIFIED, NOT APPLICABLE.

## Executed verification

| Check | Result |
|---|---|
| `php artisan test` | passed, 75 tests, 450 assertions |
| `./vendor/bin/pint --test` | passed |
| `gofmt`, `go vet`, `go test -race -count=1 ./...`, `go build ./...` for all three Go services | passed |
| Merchant and Control Panel `npm run lint` | exit 0; remaining fetch-on-mount oxlint warnings listed under LR-13 |
| Merchant and Control Panel `npm run build` | passed |
| `docker compose --env-file .env.example config` | passed |
| Production overlay Compose config | passed; rendered `APP_ENV=production` |
| Six Docker image builds tagged `*:recheck` | passed |
| Live webhook ownership checks on a current binary | passed |

## Findings

### LR-1. Go service authentication
- Severity: P0
- Path: `apps/services/*/cmd/server/main.go`, `internal/security/auth.go`
- Root cause: Earlier report assumed handlers started without auth. Current mains already load `LoadHTTPConfig`.
- Fix: No rewrite. Sensitive routes stay behind `laravel-core` HMAC.
- Regression test: `tests/service_auth_test.go` in all three services.
- Test execution result: `go test -race` passed.
- Status: VERIFIED SAFE

### LR-2. Webhook endpoint ownership
- Severity: P0
- Path: `apps/services/webhook-engine/internal/handler/http.go`, `apps/backend/laravel-core/app/Shared/Infrastructure/OutboxDispatcher.php`
- Root cause: Dispatch accepted `target_url` and `secret` from the signed JSON body.
- Fix: Laravel registers the merchant endpoint with `PUT /v1/webhooks/endpoints/{endpoint_id}`. Dispatch now requires `endpoint_id` and `merchant_id`. Caller-supplied URL or secret is rejected. Cross-merchant endpoint use returns 403.
- Regression test: `tests/ownership_test.go`, `TestDispatchRejectsCallerSuppliedTargetAndSecret`, `OutboxDispatchTest`.
- Test execution result: Go race tests passed. Live binary returned 422 for caller URL/secret, 404 for unknown endpoint, 202 for owned dispatch, and 403 for merchant B using merchant A's endpoint.
- Status: FIXED

### LR-3. Durable webhook storage
- Severity: P0
- Path: `apps/services/webhook-engine/internal/delivery/store.go`, `cmd/server/main.go`
- Root cause: Earlier report assumed a nil store. Startup already opened the file store.
- Fix: Running service now also requires `WEBHOOK_STATE_KEY` and encrypts the snapshot.
- Regression test: `TestFileStoreSurvivesRestart`, `TestPendingDeliveryRecoversAfterRestart`, `TestProductionRequiresStatePath`, `TestStoreRequiresStateKey`.
- Test execution result: those tests passed. Live restart kept the registered endpoint and accepted a new dispatch with 202.
- Status: VERIFIED SAFE for the single-node encrypted file store

### LR-4. Asynchronous webhook acceptance
- Severity: P0
- Path: `apps/services/webhook-engine/internal/handler/http.go`
- Root cause: Earlier report assumed the handler called blocking `Dispatch()`.
- Fix: Handler still uses `AcceptRegistered()` and returns 202 after durable claim.
- Regression test: `TestHTTPDispatchReturnsAcceptedWithoutWaiting`
- Test execution result: passed. Live owned dispatch returned 202.
- Status: VERIFIED SAFE

### LR-5. Compose port and credential safety
- Severity: P0
- Path: `docker-compose.yml`, `docker-compose.prod.yml`, `.env.example`, `AppServiceProvider.php`
- Root cause: Example credentials could look production-safe, and the production overlay did not force `APP_ENV=production`. Laravel did not refuse weak production database passwords.
- Fix: `.env.example` is labeled local-only. Production overlay sets `APP_ENV=production` and `APP_DEBUG=false`. Laravel refuses weak production database passwords when `DB_PASSWORD` is present. Compose still requires the secrets to be set.
- Regression test: Compose config for both files. Image build of laravel-core after the production guard.
- Test execution result: both Compose configs passed. Production render showed `APP_ENV=production`. All six image builds passed.
- Status: FIXED for repository config. The already-running local Docker stack was not restarted in this pass.

### LR-6. CORS
- Severity: P1
- Path: `apps/services/*/internal/security/config.go`
- Root cause: Earlier wildcard CORS is already gone.
- Fix: Webhook CORS now also allows `PUT` for endpoint registration.
- Regression test: `TestCORSAllowlist`
- Test execution result: passed.
- Status: VERIFIED SAFE

### LR-7. Webhook secret handling
- Severity: P1
- Path: `internal/delivery/store.go`, `internal/delivery/engine.go`
- Root cause: State file stored signing secrets in plaintext. DLQ JSON included an empty `secret` field.
- Fix: Snapshots are AES-GCM encrypted with `WEBHOOK_STATE_KEY`. `WebhookEvent.Secret` uses `omitempty`, and DLQ listing still omits the secret value. File mode remains `0600`.
- Regression test: `TestEncryptedStateFileHidesSecretsAndOmitsDLQSecret`, `TestPermanent4xxRoutesToDLQAndReplaySucceeds`
- Test execution result: passed. Live state file did not contain the signing secret.
- Status: FIXED

### LR-8. Webhook HTTP limits
- Severity: P1
- Path: Go `cmd/server/main.go`
- Root cause: Servers had read and idle timeouts, but no write timeout.
- Fix: All three Go servers now set `WriteTimeout` to 60 seconds.
- Regression test: existing webhook reliability tests.
- Test execution result: passed.
- Status: FIXED

### LR-9. Risk engine
- Severity: P1
- Path: `apps/services/risk-engine`
- Root cause: None remaining from the live recheck.
- Fix: None required.
- Regression test: risk-engine race tests.
- Test execution result: passed.
- Status: VERIFIED SAFE

### LR-10. Payment orchestrator
- Severity: P1
- Path: `apps/services/payment-orchestrator`
- Root cause: None remaining from the live recheck.
- Fix: None required.
- Regression test: orchestrator race tests.
- Test execution result: passed.
- Status: VERIFIED SAFE

### LR-11. Laravel internal client
- Severity: P1
- Path: `app/Shared/Infrastructure/InternalServiceClient.php`
- Root cause: Client could POST and GET, but endpoint registration needs PUT.
- Fix: Added signed `put()`. Dispatch no longer sends the webhook secret.
- Regression test: `InternalServiceClientTest`, `OutboxDispatchTest`
- Test execution result: PHPUnit passed.
- Status: FIXED

### LR-12. Admin authorization
- Severity: P1
- Path: Platform admin routes and Control Panel
- Root cause: None remaining from the live recheck.
- Fix: None required.
- Regression test: `PlatformAdminAccessTest` inside the PHPUnit suite.
- Test execution result: PHPUnit passed.
- Status: VERIFIED SAFE

### LR-13. React lint warnings
- Severity: P1
- Path: Merchant and Control Panel pages, `apps/merchant-panel/src/hooks/useAuth.tsx`
- Root cause: Effects reset loading and error state synchronously before fetching.
- Fix: Initial loading now comes from `useState(true)`. Filter and pagination clicks set loading. `useAuth` is exported from `auth-context.ts`. Fetch completion still updates state from the mount effect.
- Regression test: `npm run lint` and `npm run build`
- Test execution result: builds passed. Lint still reports `set-state-in-effect` on Webhooks, Developers, Settings, Merchants, Transactions, and Audit Logs because those effects still start the fetch. Payments, dashboard, and `useAuth` warnings are gone.
- Status: PARTIALLY FIXED

### LR-14. GitHub Actions
- Severity: P2
- Path: `.github/workflows/ci.yml`
- Root cause: Workflow used action majors that still run on Node 20.
- Fix: checkout v7, cache v6, setup-go v7, setup-node v7, setup-buildx v4, build-push v7. `setup-php@v2` was left unchanged.
- Regression test: local equivalents of the workflow jobs.
- Test execution result: local jobs passed. A GitHub-hosted Actions run was not executed, so the hosted Node 20 warning is NOT VERIFIED.
- Status: PARTIALLY FIXED

### LR-15. README claims
- Severity: P2
- Path: `README.md`, `docs/api/v1-endpoints.md`, `docs/architecture/overview.md`
- Root cause: Docs did not describe endpoint registration or encrypted webhook state.
- Fix: README, API reference, architecture overview, and security testing notes now describe `endpoint_id` dispatch, `WEBHOOK_STATE_KEY`, and local-only example credentials.
- Regression test: docs updated after the tests above passed.
- Test execution result: documentation matches the executed behavior.
- Status: FIXED

## Known remaining limitations

- Webhook state is still a single encrypted file. It is not a multi-instance store.
- Risk velocity windows still live in process memory.
- Panel tokens still live in `localStorage`.
- The Docker Compose stack already running on this machine was not rebuilt onto the new images.
- GitHub Actions was not run on GitHub in this pass.
