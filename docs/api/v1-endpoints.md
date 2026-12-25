# PayFlow API Reference

## Laravel Financial Core (`/api/v1`)

Base URL (local): `http://localhost:8000/api/v1`

### Response Envelope

Every endpoint returns a consistent JSON envelope with `meta.request_id` for log correlation.

Success:

```json
{
  "success": true,
  "data": {},
  "meta": {
    "request_id": "req_01..."
  }
}
```

Error:

```json
{
  "success": false,
  "error": {
    "code": "INVALID_CREDENTIALS",
    "message": "The provided email or password is incorrect."
  },
  "meta": {
    "request_id": "req_01..."
  }
}
```

### Public & Session Endpoints

| Method | Path | Auth | Description |
|---|---|---|---|
| `GET` | `/health` | Public | Laravel Core health check (`service`, `status`, `timestamp`) |
| `POST` | `/auth/login` | Public | Authenticate user, issue a Passport Bearer token, and set the httpOnly `payflow_access_token` cookie |
| `GET` | `/auth/me` | `auth:api` | Return current user, roles, and linked merchant. Panels send the cookie plus `X-PayFlow-Panel: 1`. |
| `POST` | `/auth/logout` | `auth:api` | Revoke current Passport access token and clear the panel cookie |

### Merchant Portal Endpoints (`auth:api` + `merchant.context`)

All merchant endpoints derive `merchant_id` from the authenticated user's linked merchant, never from request parameters.

| Method | Path | Permission (`api` guard) | Description |
|---|---|---|---|
| `GET` | `/merchant/dashboard` | `dashboard.view` | Merchant KPI metrics and recent payments |
| `GET` | `/merchant/profile` | `dashboard.view` | Read authenticated merchant profile |
| `PATCH` | `/merchant/profile` | `merchant.profile.update` | Update `business_name` and contact `email` |
| `GET` | `/merchant/orders` | `orders.view` | Tenant-scoped orders list |
| `POST` | `/merchant/orders` | `orders.create` | Create a tenant-scoped order |
| `GET` | `/merchant/orders/{id}` | `orders.view` | Get a single merchant order |
| `GET` | `/merchant/payments` | `payments.view` | Tenant-scoped payments list (`?status=CAPTURED`) |
| `POST` | `/merchant/payments` | `payments.create` | Create payment (`Idempotency-Key` header required) |
| `GET` | `/merchant/payments/{id}` | `payments.view` | Get payment details and `status_history` |
| `POST` | `/merchant/payments/{id}/transition` | `payments.manage` | Apply a validated payment state transition |
| `GET` | `/merchant/refunds` | `refunds.view` | Tenant-scoped refunds list |
| `POST` | `/merchant/refunds` | `refunds.create` | Create partial or full refund (over-refund protected) |
| `GET` | `/merchant/ledger/balance` | `dashboard.view` | Authoritative merchant payable balance from ledger |
| `GET` | `/merchant/ledger/entries` | `dashboard.view` | Immutable double-entry ledger lines |
| `GET` | `/merchant/settlements` | `settlements.view` | Tenant-scoped settlement batches |
| `POST` | `/merchant/settlements/batches` | `settlements.manage` | Create settlement batch and simulated payout |
| `GET` | `/merchant/reconciliation/runs` | `settlements.view` | List automated reconciliation runs |
| `POST` | `/merchant/reconciliation/runs` | `settlements.manage` | Reconcile provider statements against PayFlow payments |
| `GET` | `/merchant/disputes` | `disputes.manage` | List merchant disputes |
| `POST` | `/merchant/disputes` | `disputes.manage` | Open a dispute on a captured payment |
| `POST` | `/merchant/disputes/{id}/resolve` | `disputes.manage` | Update or resolve a dispute (`UNDER_REVIEW`, `WON`, `LOST`) |
| `GET` | `/merchant/audit-logs` | `dashboard.view` | Tenant-scoped immutable audit log trail |
| `GET` | `/merchant/api-keys` | `api_keys.view` | List merchant API key metadata (no secrets) |
| `POST` | `/merchant/api-keys` | `api_keys.create` | Create API key (returns `secret_key` once) |
| `POST` | `/merchant/api-keys/{id}/revoke` | `api_keys.revoke` | Revoke an active merchant API key |
| `GET` | `/merchant/webhook-endpoint` | `webhooks.view` | Read the merchant webhook URL. The signing secret is never returned. |
| `PUT` | `/merchant/webhook-endpoint` | `webhooks.manage` | Create or update the webhook URL. The secret is returned only when the endpoint is first created. |
| `POST` | `/merchant/webhook-endpoint/rotate-secret` | `webhooks.manage` | Rotate the webhook signing secret and return it once. |

### Platform Admin Endpoints (`auth:api` + `permission:` middleware)

Used by the Control Panel. Operators sign in through `POST /auth/login` and receive a Bearer token. Accounts without a `platform.*` permission are refused by the Control Panel. The server checks the permission on every request. Super Admin passes all checks.

Go service calls go through Laravel, which signs them with `INTERNAL_LARAVEL_SERVICE_SECRET`. Browsers never call the Go services directly. A Go service that is unreachable or rejects the signature returns `503` with `UPSTREAM_UNAVAILABLE`, and the response never includes internal addresses.

| Method | Path | Permission | Description |
|---|---|---|---|
| `GET` | `/admin/system-health` | `platform.providers.view` | Coarse `ONLINE` or `OFFLINE` status for each service |
| `GET` | `/admin/providers/status` | `platform.providers.view` | Circuit breaker state per provider (proxied to the orchestrator) |
| `GET` | `/admin/providers/routing` | `platform.providers.view` | Live failover order, supported methods, and circuit state |
| `GET` | `/admin/kyc` | `platform.kyc.view` | Merchant KYC list (`?kyc_status=`, `?per_page=`) |
| `PATCH` | `/admin/merchants/{id}/kyc` | `platform.kyc.manage` | Set KYC status with a required `reason`. Writes an audit log entry. |
| `GET` | `/admin/settlements` | `platform.settlements.view` | Settlement batches across merchants |
| `GET` | `/admin/reconciliation/runs` | `platform.reconciliation.view` | Reconciliation runs across merchants |
| `GET` | `/admin/disputes` | `platform.disputes.view` | Dispute list across merchants |
| `POST` | `/admin/disputes/{id}/resolve` | `platform.disputes.manage` | Set `UNDER_REVIEW`, `WON`, or `LOST`. Writes an audit log entry. |
| `GET` | `/admin/webhooks/dlq` | `platform.webhooks.view` | Dead-lettered webhook events (proxied to the webhook engine) |
| `POST` | `/admin/webhooks/dlq/{eventId}/replay` | `platform.webhooks.manage` | Replay a dead-lettered event. Writes an audit log entry. A failed replay (`DEAD_LETTERED` or `REJECTED`) is returned as data with its outcome. |
| `POST` | `/admin/risk/evaluate` | `platform.risk.evaluate` | Explainable risk decision for a payment attempt (proxied to the risk engine) |
| `GET` | `/admin/merchants` | `platform.merchants.view` | Merchant list (`?status=`, `?per_page=` up to 100). Contact fields are not included. |
| `PATCH` | `/admin/merchants/{id}/status` | `platform.merchants.manage` | Set `ACTIVE` or `SUSPENDED` with a required `reason`. Writes an audit log entry. |
| `GET` | `/admin/payments` | `platform.payments.view` | Payment list across merchants (`?status=`, `?merchant_id=`, `?per_page=`) |
| `GET` | `/admin/audit-logs` | `platform.audit.view` | Platform audit log (`?action=`, `?merchant_id=`, `?per_page=` up to 100) |

---

---

## Go Processing Services

Only `GET /health` is public. `GET /metrics` requires `Authorization: Bearer <METRICS_TOKEN>`. Every other Go endpoint requires the signed service headers described in the README (section 8.2.1) and accepts only the `laravel-core` caller.

Webhook targets must be `https` URLs that resolve to public addresses. Loopback, private, link-local, reserved, and metadata destinations are refused, redirects are not followed, and an unsafe target returns `422` with `TARGET_URL_NOT_ALLOWED`.

### Payment Orchestrator (`http://localhost:8081`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics. Requires `Authorization: Bearer <METRICS_TOKEN>`. |
| `POST` | `/v1/payments/process` | Route and execute payment with circuit breakers and timeout handling |
| `POST` | `/v1/payments/inquire` | Provider status inquiry for timeout recovery |
| `GET` | `/v1/providers/status` | Per-provider circuit breaker states (`CLOSED`, `OPEN`, `HALF_OPEN`) |
| `GET` | `/v1/providers/routing` | Live failover order, supported methods, and circuit state |

### Webhook Engine (`http://localhost:8082`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics. Requires `Authorization: Bearer <METRICS_TOKEN>`. |
| `PUT` | `/v1/webhooks/endpoints/{endpoint_id}` | Register or update a merchant-owned webhook URL and signing secret. Called by Laravel only. |
| `POST` | `/v1/webhooks/dispatch` | Accept a webhook for durable delivery using `endpoint_id` and `merchant_id`. Returns `202` with `ACCEPTED`. Duplicate `event_id` values are not delivered twice. Caller-supplied `target_url` or `secret` is rejected. |
| `GET` | `/v1/webhooks/dlq` | List dead-lettered webhook events (secrets redacted) |
| `POST` | `/v1/webhooks/dlq/{event_id}/replay` | Replay a dead-lettered webhook event |

### Risk Engine (`http://localhost:8083`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics. Requires `Authorization: Bearer <METRICS_TOKEN>`. |
| `POST` | `/v1/evaluate` | Evaluate payment risk (`0-100`) and return `approve` / `manual_review` / `reject` with rule reasons. Client IP is taken from the signed body only. |
