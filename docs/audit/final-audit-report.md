# PayFlow Final Audit Report

Generated: 2026-12-25
Scope: Verification of `Issue.txt` against the current repository after the P0, P1, frontend, infrastructure, and documentation work.

PayFlow remains an educational payment simulation. It is not a production payment processor.

## 1. What changed

### P0 security
- Go services require HMAC service authentication. `/health` and `/metrics` stay public.
- Webhook delivery validates destinations, blocks private and metadata targets, and does not follow redirects.
- Laravel CORS uses an exact origin allowlist from `CORS_ALLOWED_ORIGINS`.
- Control Panel routes require a platform operator session. Admin APIs enforce `platform.*` permissions on Laravel.
- Compose requires database passwords and internal secrets. Placeholder secrets are rejected by the services.

### P1 reliability and financial integrity
- Payment orchestrator circuit breaker is concurrency-safe, with half-open probe limits.
- Webhook engine stores delivery state on disk, claims `event_id` atomically, and accepts dispatch asynchronously (`202 ACCEPTED`).
- Risk engine stores HMAC fingerprints, evicts expired entries, caps memory, and ignores forwarded client IP headers.
- Laravel writes outbox rows in the financial transaction. `payflow:outbox-dispatch` claims rows, then calls the webhook engine after commit.
- Merchants register one webhook URL through `PUT /api/v1/merchant/webhook-endpoint`.

### Frontend
- Control Panel merchants, transactions, dashboard totals, and audit logs call Laravel admin APIs.
- Merchant status changes require a reason and a confirmation step.
- Merchant Panel has a Webhooks page for URL save and secret rotation.
- Both API clients use a 15 second timeout and honor `AbortController` cancellation.
- `.pf-page` animation lives in `animation.css`. Hardcoded `#fff` was replaced with a color token.
- Control Panel `/health` is read as the raw Laravel health payload, so the sidebar badge can show `ONLINE`.

### Infrastructure and docs
- Go images are pinned to `golang:1.27.4-alpine` and run as user `payflow`.
- Dockerfiles have `.dockerignore` files and no longer copy `.env`.
- Compose defines `payflow-public`, `payflow-internal`, and `payflow-data` networks plus health checks.
- `docker-compose.prod.yml` removes host ports for MySQL, Redis, and the Go services.
- README, architecture, API, OpenAPI, and security docs now match PHP 8.4 and Go 1.27.

## 2. Validation actually run

| Check | Result |
|---|---|
| `php artisan test` | 75 passed, 449 assertions |
| `./vendor/bin/pint --test` | passed |
| `go test -race -count=1 ./...` for all three Go services | passed |
| Merchant Panel `npm run lint` and `npm run build` | passed, with existing oxlint warnings |
| Control Panel `npm run lint` and `npm run build` | passed, with oxlint warnings |
| `docker compose --env-file .env.example config` and production overlay | passed |
| Docker image builds for Laravel, three Go services, and both panels | passed |
| `php artisan migrate --seed` on the local MySQL database | pending migrations applied |
| Browser: Control Panel login, dashboard totals, merchants, status confirmation, transactions filter, audit empty state | passed against local API on port 8001 |
| Browser: Merchant Panel login, webhooks empty state, save HTTPS URL, payments page | passed against local API on port 8001 |

Frontend component tests were not run. Neither panel has a test runner.

A full live flow across the already-running Compose stack was not re-verified. That stack was started earlier, still publishes some ports on `0.0.0.0`, still returns `Access-Control-Allow-Origin: *`, and does not include `laravel-outbox`. Browser checks used the current source through `php artisan serve` and Vite, not those older containers.

The local root `.env` is missing `DB_ROOT_PASSWORD`, `INTERNAL_LARAVEL_SERVICE_SECRET`, and `RISK_FINGERPRINT_SECRET`, so `docker compose ps` against that file fails until those values are added.

## 3. Remaining limitations

- Bearer tokens stay in `localStorage`.
- Risk velocity windows stay in process memory.
- Webhook state is a local file. Multi-instance workers need a shared store.
- Control Panel KYC, settlements, reconciliation, disputes, and routing pages are still placeholders.
- Go `/metrics` endpoints are still coarse process metrics, not the full payment, webhook, and risk metric set listed in `Issue.txt`.
- Login is limited to 5 attempts per minute. Other API routes are limited to 60 requests per minute. There is no separate WAF.
- php-fpm still starts as root, which is the image default. Go services run as non-root.
- An existing `webhook_data` volume created by an older root container may need ownership repair before the non-root webhook process can write.
- Grafana still has a local default admin password in the monitoring overlay. Bind addresses are now `127.0.0.1`.

## 4. Acceptance notes

Security items that were re-checked in code and tests: Go auth, webhook SSRF controls, admin RBAC, merchant tenant isolation tests already in PHPUnit, CORS allowlist in current Laravel config, and secret placeholders rejected at startup.

Financial items previously verified and left intact: integer minor units, balanced ledger posts, idempotency uniqueness, refund locking, settlement locking, and transactional outbox writes.

This report does not claim the running Compose containers were rebuilt. Rebuild with a complete `.env` before treating the Docker stack as current.
