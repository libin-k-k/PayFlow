# Authentication, RBAC, Multi-Tenant Isolation, and Audit

## Authentication

- API authentication uses **Laravel Passport** personal access tokens on the `api` guard (`Authorization: Bearer <token>`).
- Merchant Panel and Control Panel sessions use the httpOnly `payflow_access_token` cookie. Cookie requests must send `X-PayFlow-Panel: 1`. API clients can still send a Bearer token.
- API `401`, `403`, and `422` responses use the standard PayFlow error envelope and do not include exception class names or stack traces.
- `POST /api/v1/auth/logout` revokes the active Passport token so subsequent requests return `401 Unauthorized`.
- Users without a linked merchant (except `super_admin`) receive `403 MERCHANT_NOT_ASSIGNED` on login.
- Users linked to a non-active merchant (for example, `SUSPENDED`) receive `403 MERCHANT_SUSPENDED` on login.
- `POST /api/v1/auth/login` is limited to 5 attempts per minute per email and IP. Other API routes are limited to 60 requests per minute.

## Role-Based Access Control (RBAC)

Roles and permissions are managed by `spatie/laravel-permission` on the `api` guard and seeded idempotently via `RolePermissionSeeder` and `SuperAdminSeeder`:

- `super_admin`: Platform super admin role. Has zero directly attached permissions and bypasses all authorization checks via `Gate::before`.
- `platform_ops`: Internal operations access across platform management and audit views.
- `merchant_owner`: Full merchant portal access including API key management, profile updates, settlements, and disputes.
- `merchant_finance`: Dashboard, payments, orders, refunds, settlements, reconciliation, and disputes.
- `merchant_developer`: Dashboard, payments, orders, and API key view/create/revoke.
- `merchant_viewer`: Read-only access to dashboard, payments, orders, and settlements.

## Multi-Tenant Isolation

- The `merchant.context` middleware resolves the authenticated user's merchant from the database and attaches `authenticated_merchant_id` and `authenticated_merchant` to the request.
- Controllers and handlers never trust a `merchant_id` supplied by the frontend.
- Every read and mutation filters by `authenticated_merchant_id`. Attempting to mutate another merchant's resource returns `404` rather than leaking existence.

## API Key Security

- Generated keys use the format `pf_{mode}_{48_hex_chars}` (`mode` is `test` or `live`).
- Only `key_prefix` (first 16 characters) and `key_hash` (`SHA-256` hex digest) are stored in MySQL.
- The plaintext `secret_key` is returned once in the `201 Created` response of `POST /api/v1/merchant/api-keys` and is never returned again in list endpoints or logs.

## Webhook Signing (HMAC-SHA256)

- Outbound webhooks from the Go Webhook Engine are signed with `HMAC-SHA256(secret, timestamp + "." + body)` so merchant receivers can verify payload authenticity and reject replayed requests.
- Dead-letter queue listing endpoints redact webhook signing secrets before returning metadata.

## Immutable Audit Trail

- Sensitive merchant operations (such as opening or resolving disputes) write append-only records to `audit_logs` via `AuditLogger`, capturing `merchant_id`, `actor_id`, `action`, `resource_type`, `resource_id`, and structured metadata.
- Platform operators with `platform.audit.view` can read those records through `GET /api/v1/admin/audit-logs`.

## Security testing

The checks run against auth, tenancy, ledger settlement, webhook secret redaction, and API error envelopes are recorded in [Security Testing Notes](security-testing.md).
