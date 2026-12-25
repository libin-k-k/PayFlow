# MySQL Schema Reference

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

## Double-Entry Ledger and Refunds

### `ledger_accounts`
- Primary key: `id` (`VARCHAR(36)`)
- Unique: `(scope_key, code, currency)` (`scope_key` is `merchant_id` for merchant accounts or `PLATFORM` for platform accounts)
- Codes: `PROVIDER_CLEARING`, `MERCHANT_PAYABLE`, `PLATFORM_FEE_REVENUE`, `SETTLEMENT_CLEARING`

### `ledger_transactions`
- Primary key: `id` (`VARCHAR(36)`)
- Unique: `idempotency_key` (prevents duplicate financial postings)
- Fields: `merchant_id`, `reference_type`, `reference_id`, `currency`, `description`, `posted_at`

### `ledger_entries`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign keys: `ledger_transaction_id` -> `ledger_transactions.id`, `ledger_account_id` -> `ledger_accounts.id`
- Fields: `direction` (`DEBIT`, `CREDIT`), `amount_minor` (`BIGINT UNSIGNED`), `currency`, `created_at`
- Immutable: rows are never updated or deleted after posting.

### `refunds`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign keys: `payment_id` -> `payments.id`, `merchant_id` -> `merchants.id`
- Fields: `refund_reference`, `amount_minor`, `currency`, `status`, `reason`, `processed_at`

## Outbox, Settlements, Reconciliation, Disputes, and Audit

### `outbox_events`
- Primary key: `id` (`VARCHAR(36)`)
- Fields: `merchant_id`, `aggregate_type`, `aggregate_id`, `event_type`, `payload` (`JSON`), `status` (`PENDING`, `PUBLISHED`, `FAILED`), `published_at`
- Written inside the same MySQL transaction as financial state changes.

### `settlements` and `settlement_items`
- `settlements`: batch header per `merchant_id` (`batch_reference`, `gross_amount_minor`, `fee_amount_minor`, `net_amount_minor`, `currency`, `status`, `payout_reference`, `settled_at`).
- `settlement_items`: links `settlement_id` and `payment_id` with a **unique constraint on `payment_id`** so no captured payment can be settled twice.

### `reconciliation_runs`
- Primary key: `id` (`VARCHAR(36)`)
- Fields: `merchant_id`, `provider_name`, `matched_count`, `mismatched_count`, `missing_in_payflow_count`, `discrepancies` (`JSON`), `status`, `completed_at`

### `disputes`
- Primary key: `id` (`VARCHAR(36)`)
- Foreign keys: `payment_id` -> `payments.id`, `merchant_id` -> `merchants.id`
- Fields: `reason`, `amount_minor`, `currency`, `status` (`OPEN`, `UNDER_REVIEW`, `WON`, `LOST`), `resolution_notes`, `resolved_at`

### `audit_logs`
- Primary key: `id` (`VARCHAR(36)`)
- Fields: `merchant_id`, `actor_id`, `action`, `resource_type`, `resource_id`, `metadata` (`JSON`), `created_at`
- Append-only trail of sensitive merchant and platform operations.

## Auth and RBAC Tables

- **Laravel Passport:** `oauth_clients`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_auth_codes`, `oauth_device_codes`
- **Spatie Laravel Permission:** `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` (all scoped to the `api` guard)
