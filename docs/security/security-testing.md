# Security Testing Notes

This document records the security and tenancy checks run against PayFlow, and why each check exists. PayFlow is a simulation platform. These tests protect financial isolation, credential hygiene, and fail-closed API behavior. They are not a substitute for a production penetration test.

Related design notes: [Authentication & Multi-Tenant Security](auth-and-tenancy.md).

## Why these tests exist

Payment systems fail in ways that look like ordinary bugs:

- A merchant token that can read another merchant's payment is a data leak.
- A retry without idempotency can charge twice.
- A timeout treated as `FAILED` can hide a captured payment.
- An error body that includes a stack trace can leak file paths and internals.
- A webhook DLQ that returns the signing secret lets anyone forge merchant events.

The checks below were chosen to catch those cases in CI, on the live Docker stack, and in the merchant UI.

## Automated checks

### Laravel PHPUnit

Command: `cd apps/backend/laravel-core && php artisan test`

| Check | Why it is tested |
|---|---|
| Invalid login returns `INVALID_CREDENTIALS` | Prevents account enumeration through different error shapes for unknown email vs wrong password. |
| Unauthenticated `/auth/me` and merchant routes return `401` | Protected financial routes must fail closed. |
| Logout revokes the Passport token | A stolen token after logout must stop working. |
| Viewer cannot update profile or revoke API keys | RBAC must block write actions even when the user can read the same merchant. |
| Merchant A cannot read or refund Merchant B payments | Tenant identity comes from the token, never from a client-supplied `merchant_id`. |
| Cross-tenant access returns `404` | Avoids confirming that another merchant's resource exists. |
| Payment create requires `Idempotency-Key` and replays the same payload | Client retries after a network drop must not create a second payment. |
| Same idempotency key with a different payload returns `409` | Stops a reused key from silently applying a different charge. |
| Capture posts a balanced double-entry journal | Ledger integrity is a security property: money cannot appear or disappear. |
| Over-refund is rejected | Concurrent or repeated refunds must not exceed the captured amount. |
| Seeded captured payments have capture journals | Settlement must not pay out a capture that was never posted to the ledger. |
| API `401` / `403` / `422` responses use the PayFlow envelope and omit `exception` / `trace` | Error bodies must not leak stack traces or framework internals. |

Latest local run after the final fix pass: 31 tests, 267 assertions, all passing.

### Go service tests

Commands: `go test ./...` in `payment-orchestrator`, `webhook-engine`, and `risk-engine`.

| Check | Why it is tested |
|---|---|
| Provider timeout returns `UNKNOWN`, never `FAILED` | A timeout is not proof of failure. Marking it failed can hide a later capture. |
| Status inquiry can recover a timed-out payment | Recovery must use the original provider reference instead of starting a second charge. |
| Circuit breaker opens after repeated provider failures | A failing provider should stop receiving traffic and fail over when the method allows it. |
| Webhook HMAC uses `timestamp.body` | Receivers can reject tampered or replayed payloads. |
| Duplicate `event_id` is treated as already processed | At-least-once delivery must not create duplicate merchant side effects. |
| DLQ listing redacts the webhook secret | Operators can inspect failed deliveries without exposing signing material. |
| Dispatch rejects caller-supplied `target_url` and `secret` | Delivery uses the Laravel-registered endpoint owned by the merchant. |
| Cross-merchant `endpoint_id` returns `403` | Merchant A cannot deliver through merchant B's registered endpoint. |
| Encrypted webhook state file hides signing secrets | A copied state file is not enough to forge merchant events. |
| Wrong `WEBHOOK_STATE_KEY` fails to open the snapshot | A stolen file without the current or previous key stays unreadable. |
| `WEBHOOK_STATE_KEY_PREVIOUS` can open an old snapshot | Key rotation must not drop registered endpoints or pending deliveries. |
| Risk score stays in `0-100` with `approve` / `manual_review` / `reject` | Decisions must stay explainable and bounded. |

## Live stack smoke

These checks ran against the Docker Compose stack after migrations, permission reseed, and Go service rebuilds.

| Check | Why it is tested |
|---|---|
| Laravel, orchestrator, webhook, and risk `/health` return 200 | A demo or CI stack with stale images can look healthy while serving old contracts. |
| Login, `/auth/me`, logout, then reuse of the revoked token | Confirms Passport issue and revoke on the real MySQL-backed stack. |
| Unauthenticated dashboard returns enveloped `UNAUTHENTICATED` | Live `APP_DEBUG=true` previously returned a raw `Unauthenticated.` body. |
| Merchant owner can create orders and payments | Stale seeded permissions previously returned Spatie `403` with a stack trace. |
| Payment show includes status history | Missing `payment_status_histories` after skipped migrations caused live 500s. |
| Cross-tenant payment read returns `404` | Confirms isolation on MySQL, not only sqlite PHPUnit. |
| Partial refund succeeds and over-refund is rejected | Live refund path writes ledger reversals and enforces remaining balance. |
| Capture posts ledger credits and settlement cannot proceed without a capture journal | Prevents payable balance from going negative. |
| Orchestrator timeout returns `UNKNOWN` | Live timeout handling must match the recovery rule. |
| Risk `/v1/evaluate` returns decision + integer score | An old stub returning `allow` / `0.05` is a contract and scoring bug. |
| Webhook DLQ list returns items without secrets | Live DLQ inspection must stay redacted. |
| Validation and permission errors omit `exception` and `trace` | Live debug mode must not become an information leak. |

Latest live smoke after fixes: 58 checks, 0 failures.

## UI checks tied to security

| Check | Why it is tested |
|---|---|
| Merchant login uses the seeded Passport flow | The panel must not invent a client-side session. |
| API keys page shows prefix only, never a stored secret | Secrets are returned once at creation. |
| Reports page reads ledger balance from Laravel | The UI must not compute money from cached client state. |
| Control panel webhook DLQ view shows event metadata only | Signing secrets stay off the ops console. |

## Findings fixed during the final pass

1. Live MySQL was missing later financial tables because migrations had not been run after image rebuilds. `make up` now runs `migrate --force --seed`.
2. Live merchant write permissions were stale. Role permission seeding is part of that migrate step.
3. Go containers were serving old routes and an old risk stub. Images were rebuilt from current source.
4. Auth and permission failures returned framework JSON, and debug mode leaked stack traces. API exceptions now return the standard envelope.
5. Seeded captured payments had no ledger journals, so settlement could debit payable without matching credits. Demo seed now posts capture journals, and settlement refuses a capture with no journal.

## What this does not cover

- No real card data, CVV, or live acquiring credentials are in scope. Providers are simulators.
- Compose stores webhook delivery state and risk velocity windows in Redis. Local tests can still use the encrypted file store and in-memory risk windows when Redis is not configured.
- Control panel merchant, payment, and audit screens call Laravel admin APIs. Frontend route guards are not a security boundary.
- This is not a third-party audit, WAF review, or production key-management review.
