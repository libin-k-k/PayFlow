# Double-Entry Ledger, Refunds, and Settlements

PayFlow implements an immutable double-entry accounting ledger in MySQL (`ledger_accounts`, `ledger_transactions`, `ledger_entries`).

## Invariants

1. **Integer minor units only:** All amounts are positive `BIGINT UNSIGNED` integers (e.g. `100.50` INR = `10050` paise).
2. **Balanced journals:** Every `ledger_transaction` enforces `SUM(DEBIT) === SUM(CREDIT)` before writing. Unbalanced journals throw `UnbalancedLedgerTransactionException`.
3. **Immutability:** Posted `ledger_entries` are never updated or deleted. Corrections and refunds create compensating reversal entries.
4. **Zero duplicate postings:** Every `ledger_transaction` has a unique `idempotency_key` (e.g. `capture:<payment_id>`, `refund:<refund_id>`, `settlement:<settlement_id>`).
5. **Reproducible balances:** Merchant payable balances are computed directly from `ledger_entries` (`SUM(CREDIT) - SUM(DEBIT)` on `MERCHANT_PAYABLE`).

## Capture Posting Example

For a 10,000 INR (`1000000` paise) payment with a 1.50% (`150` bps) platform fee (`15000` paise):

| Account | Direction | Amount (minor) |
|---|---|---:|
| `PROVIDER_CLEARING` | `DEBIT` | `1000000` |
| `MERCHANT_PAYABLE` | `CREDIT` | `985000` |
| `PLATFORM_FEE_REVENUE` | `CREDIT` | `15000` |

## Refund Reversal

When a refund of `200000` paise is created, `CreateRefundHandler` locks the parent `payments` row (`SELECT ... FOR UPDATE`), verifies `already_refunded + amount_minor <= payment.amount_minor`, creates the `refunds` row, writes an `outbox_events` row, and posts a balanced reversal journal in the same MySQL transaction:

| Account | Direction | Amount (minor) |
|---|---|---:|
| `MERCHANT_PAYABLE` | `DEBIT` | `200000` |
| `PROVIDER_CLEARING` | `CREDIT` | `200000` |

## Settlement Payout

When `CreateSettlementBatchHandler` creates a settlement batch for unsettled captured payments, it inserts rows into `settlement_items` (where `payment_id` is unique to prevent double settlement) and posts a payout journal for the batch net amount:

| Account | Direction | Amount (minor) |
|---|---|---:|
| `MERCHANT_PAYABLE` | `DEBIT` | `985000` |
| `SETTLEMENT_CLEARING` | `CREDIT` | `985000` |
