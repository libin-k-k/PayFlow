# Payment Lifecycle and State Machine

PayFlow enforces payment state transitions in `App\Modules\Payments\Domain\PaymentStateMachine` and records every state change in `payment_status_histories`.

## Valid States

`CREATED`, `PROCESSING`, `AUTHORIZED`, `CAPTURED`, `FAILED`, `CANCELLED`, `UNKNOWN`, `PENDING`, `EXPIRED`.

## Allowed Transitions

| From | Allowed Next States |
|---|---|
| `CREATED` | `PROCESSING`, `CANCELLED`, `EXPIRED` |
| `PROCESSING` | `AUTHORIZED`, `CAPTURED`, `FAILED`, `CANCELLED`, `UNKNOWN`, `PENDING`, `EXPIRED` |
| `AUTHORIZED` | `CAPTURED`, `CANCELLED`, `FAILED`, `EXPIRED` |
| `UNKNOWN` | `AUTHORIZED`, `CAPTURED`, `FAILED`, `PENDING` |
| `PENDING` | `AUTHORIZED`, `CAPTURED`, `FAILED`, `EXPIRED` |
| `CAPTURED` | none (terminal) |
| `FAILED` | none (terminal) |
| `CANCELLED` | none (terminal) |
| `EXPIRED` | none (terminal) |

## Timeout Recovery Rule

A provider timeout never transitions a payment directly to `FAILED`. Instead, the payment moves from `PROCESSING` to `UNKNOWN` or `PENDING`, followed by a status inquiry using the original `provider_reference` to recover the authoritative outcome (`CAPTURED`, `AUTHORIZED`, or `FAILED`).

## DB-Backed Idempotency

`POST /api/v1/merchant/payments` requires an `Idempotency-Key` header:

1. `merchant_id` is derived from authenticated credentials, never from the request body.
2. The request payload is normalized and hashed with SHA-256 (`request_hash`).
3. `(merchant_id, idempotency_key)` is enforced by a unique MySQL constraint in `idempotency_keys`.
4. Identical retries replay the stored response with `X-Idempotency-Replayed: true`.
5. Reusing a key with a different payload returns `409 IDEMPOTENCY_CONFLICT`.
