# ADR-001: Hybrid Laravel and Go Architecture

**Status:** Accepted
**Date:** 2026-12-25

## Context

PayFlow models a distributed payment gateway and orchestration platform. The system handles two distinct workloads:

1. Transactional financial domain workflows: merchant onboarding, authentication, RBAC, orders, payment state transitions, double-entry ledger postings, refunds, settlements, reconciliation, disputes, and audit trails.
2. High-concurrency network and processing workloads: provider routing, timeout management, circuit breakers, webhook HMAC signing and delivery retries, and low-latency risk evaluation.

All financial state must remain strongly consistent with MySQL as the single source of truth.

## Problem

Running both workloads inside a single PHP-FPM monolith creates thread/worker saturation when upstream payment providers slow down or webhook targets fail and retry. Conversely, implementing complex financial accounting, migrations, RBAC, and admin workflows solely in Go slows down domain iteration without improving ledger correctness.

## Decision

Split PayFlow along clear service ownership boundaries:

- **Laravel Financial Core (`apps/backend/laravel-core`)** owns all financial tables in MySQL (merchants, users, API keys, orders, payments, refunds, ledger, settlements, reconciliation, disputes, audit logs, and the transactional outbox). It exposes `/api/v1/` endpoints authenticated via Laravel Passport and Spatie RBAC.
- **Go Processing Services (`apps/services/`)** run as independent HTTP services:
  - `payment-orchestrator`: provider selection, routing, timeouts, circuit breakers, response normalization.
  - `webhook-engine`: HMAC signing, merchant event delivery, backoff retries, dead-letter handling.
  - `risk-engine`: velocity checks, duplicate detection, explainable risk scoring.
- **Strict database ownership**: Go services never read or write Laravel-owned financial tables directly. All cross-service communication uses authenticated internal APIs and versioned event contracts.
- **Separate React Panels (`apps/merchant-panel`, `apps/control-panel`)** consume only the Laravel Core API and never hold secret API keys.

## Alternatives Considered

- **Single Laravel monolith**: Rejected because slow provider calls and high-volume webhook retries compete with synchronous API workers under load.
- **All-Go microservices**: Rejected because financial domain modeling, schema migrations, OAuth2 token management, and RBAC are faster and safer to evolve in Laravel while still allowing Go where concurrency matters.
- **Shared MySQL database across services**: Rejected because direct cross-service writes break domain invariants, bypass state machines, and couple schema changes across languages.

## Consequences

- Positive: Financial invariants stay centralized in one transactional boundary with MySQL ACID guarantees.
- Positive: Provider timeouts and webhook retry storms are isolated in Go services with bounded goroutine pools and circuit breakers.
- Negative / Trade-offs: Requires maintaining internal API contracts, request correlation IDs (`request_id`, `correlation_id`), and Docker Compose multi-service orchestration.

## Risks

- **Contract drift between Laravel and Go**: Mitigate by maintaining shared schemas under `packages/api-contracts/` and running contract tests in CI.
- **Network latency or partial failure between services**: Mitigate by keeping DB transactions short, never holding DB locks during HTTP calls, and using the transactional outbox pattern for asynchronous events.
