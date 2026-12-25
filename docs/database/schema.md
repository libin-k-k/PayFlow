# MySQL Schema Reference (Phase 1)

MySQL 8.4 is the single financial source of truth for PayFlow. All monetary columns use integer minor units (`BIGINT UNSIGNED` where non-negative), currencies use 3-character ISO-4217 uppercase codes (`CHAR(3)`), and timestamps are stored in UTC.

## Core Domain Tables

### `merchants`
- Primary key: `id` (`VARCHAR(36)`)
- Unique: `code` (`VARCHAR(64)`)
- Fields: `business_name`, `legal_name`, `email`, `status` (`ACTIVE`, `SUSPENDED`), `kyc_status`, `currency` (`CHAR(3)`), `settlement_cycle` (e.g. `T+1`)
- Indexes: `(status, created_at)`

### `merchant_users`
- Pivot linking `merchants` and `users` with `role` (`owner`, `finance`, `developer`, `viewer`).
- Enforces multi-tenant membership for merchant portal users.

### `api_keys`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign key: `merchant_id` -> `merchants.id` (cascade delete)
- Unique: `key_hash` (`CHAR(64)`, SHA-256 hex digest of the secret key)
- Fields: `name`, `mode` (`test`, `live`), `key_prefix` (first 16 chars), `status` (`ACTIVE`, `REVOKED`), `last_used_at`, `revoked_at`
- Indexes: `(merchant_id, status, created_at)`

### `orders`
- Stores merchant order records scoped by `merchant_id`, `merchant_order_id`, `amount_minor`, `currency`, `status`, `customer_email`, `description`.

### `payments`
- Stores payment records linked to `merchant_id` and `order_id`, with `payment_reference`, `amount_minor`, `fee_minor`, `currency`, `status`, `payment_method`, `provider_name`, `provider_reference`, `captured_at`.

### `settlements`
- Stores settlement batch records per `merchant_id` with `batch_reference`, `gross_amount_minor`, `fee_amount_minor`, `net_amount_minor`, `currency`, `status`, `payout_reference`, `settled_at`.

### `idempotency_keys`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign key: `merchant_id` -> `merchants.id` (cascade delete)
- Unique: `(merchant_id, idempotency_key)`
- Fields: `request_hash` (`CHAR(64)`), `resource_type`, `resource_id`, `response_status`, `response_body` (`JSON`), `expires_at`

### `payment_status_histories`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign keys: `payment_id` -> `payments.id`, `merchant_id` -> `merchants.id`
- Fields: `from_status`, `to_status`, `reason`, `created_at`
- Indexes: `(payment_id, created_at)`, `(merchant_id, created_at)`

## Auth and RBAC Tables

- **Laravel Passport**: `oauth_clients`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_auth_codes`, `oauth_device_codes`
- **Spatie Laravel Permission**: `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` (all scoped to the `api` guard)
