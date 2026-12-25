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
| `POST` | `/auth/login` | Public | Authenticate user and issue Passport Bearer token |
| `GET` | `/auth/me` | `auth:api` | Return current user, roles, and linked merchant |
| `POST` | `/auth/logout` | `auth:api` | Revoke current Passport access token |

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

---

## Go Processing Services

### Payment Orchestrator (`http://localhost:8081`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics |
| `POST` | `/v1/payments/process` | Route and execute payment with circuit breakers and timeout handling |
| `POST` | `/v1/payments/inquire` | Provider status inquiry for timeout recovery |
| `GET` | `/v1/providers/status` | Per-provider circuit breaker states (`CLOSED`, `OPEN`, `HALF_OPEN`) |

### Webhook Engine (`http://localhost:8082`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics |
| `POST` | `/v1/webhooks/dispatch` | Dispatch HMAC-SHA256 signed webhook with backoff retries and DLQ |
| `GET` | `/v1/webhooks/dlq` | List dead-lettered webhook events (secrets redacted) |
| `POST` | `/v1/webhooks/dlq/{event_id}/replay` | Replay a dead-lettered webhook event |

### Risk Engine (`http://localhost:8083`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Service health check |
| `GET` | `/metrics` | Prometheus metrics |
| `POST` | `/v1/evaluate` | Evaluate payment risk (`0-100`) and return `approve` / `manual_review` / `reject` with rule reasons |
