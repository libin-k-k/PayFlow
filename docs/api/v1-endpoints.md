# Financial Core API (`/api/v1`)

Base URL (local): `http://localhost:8000/api/v1`

## Response Envelope

Every endpoint returns a consistent JSON envelope with a `meta.request_id` for log correlation.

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

## Public Endpoints

| Method | Path | Description |
|---|---|---|
| `GET` | `/health` | Laravel Core health check |
| `POST` | `/auth/login` | Authenticate user and issue Passport Bearer token |

## Authenticated Session Endpoints (`auth:api`)

| Method | Path | Description |
|---|---|---|
| `GET` | `/auth/me` | Return current user, roles, and linked merchant |
| `POST` | `/auth/logout` | Revoke current Passport access token |

## Merchant Portal Endpoints (`auth:api` + `merchant.context`)

All merchant endpoints derive `merchant_id` from the authenticated user's linked merchant, never from request parameters.

| Method | Path | Permission (`api` guard) | Description |
|---|---|---|---|
| `GET` | `/merchant/dashboard` | `dashboard.view` | Merchant KPI metrics and 5 most recent payments |
| `GET` | `/merchant/profile` | `dashboard.view` | Read authenticated merchant profile |
| `PATCH` | `/merchant/profile` | `merchant.profile.update` | Update `business_name` and contact `email` |
| `GET` | `/merchant/payments` | `payments.view` | Tenant-scoped payments list (`?status=CAPTURED`) |
| `POST` | `/merchant/payments` | `payments.create` | Create payment (`Idempotency-Key` header required) |
| `GET` | `/merchant/payments/{id}` | `payments.view` | Get payment details and `status_history` |
| `POST` | `/merchant/payments/{id}/transition` | `payments.manage` | Apply a validated payment state transition |
| `GET` | `/merchant/orders` | `orders.view` | Tenant-scoped orders list |
| `POST` | `/merchant/orders` | `orders.create` | Create a tenant-scoped order |
| `GET` | `/merchant/orders/{id}` | `orders.view` | Get a single merchant order |
| `GET` | `/merchant/settlements` | `settlements.view` | Tenant-scoped settlement batches |
| `GET` | `/merchant/api-keys` | `api_keys.view` | List merchant API key metadata (no secrets) |
| `POST` | `/merchant/api-keys` | `api_keys.create` | Create API key (returns `secret_key` once) |
| `POST` | `/merchant/api-keys/{id}/revoke` | `api_keys.revoke` | Revoke an active merchant API key |
