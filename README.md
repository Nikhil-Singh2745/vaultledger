# VaultLedger

A Stripe-inspired payment orchestration engine built with Laravel 12 and SQLite.

This is the first in a series of standalone PHP projects I had built in the past to model specific, technically interesting subsystems from well-known products. Originally, these were closed source but i decided to open source them one by one. None of these have frontends. None of them are production-ready end-to-end applications. That's intentional — the goal is to go deep on the engineering, not wide on the feature set.

---

## What This Is

VaultLedger models the core infrastructure that makes a payment processor work: the state machine that governs a payment's lifecycle, the double-entry ledger that tracks every cent, the idempotency layer that makes the API safe to retry, and the webhook engine that keeps downstream systems informed.

It does not process real money. It has no authentication. It won't scale to millions of transactions without meaningful changes. It's an accurate model of the engineering, not a deployable product.

---

## What I Built

### Payment State Machine

A hand-rolled finite state machine with the following topology:

```
created -> processing -> authorized -> captured -> partially_refunded -> refunded
    |           |             |            |                                 |
    v           v             v            v                                 v
 canceled    failed        canceled     disputed                          (terminal)
                            failed
```

Every transition is validated by guards before it executes. Guards check preconditions like "the capture amount cannot exceed the authorized amount" and "you cannot refund more than you've captured." If a guard fails, the API returns a 422 with a machine-readable `error.code` field — the same pattern Stripe uses.

State transitions are wrapped in database transactions. The payment record is updated, the event is written, and the ledger entries are recorded atomically. If any of that fails, nothing is committed.

### Event Sourcing

The `payments` table is a projection. The source of truth is the `payment_events` table — an append-only, immutable log of every state change, with a full JSON snapshot of the payment at the time of the event.

I can rebuild the current state of any payment by replaying its events chronologically. There's an Artisan command (`vaultledger:verify-projections`) that does exactly that across all payments and reports any inconsistencies between the event log and the stored projection.

### Double-Entry Accounting Ledger

Every money movement creates a balanced debit/credit pair. If the entries don't balance, the transaction is rejected. Ledger entries are immutable — there's no `updateEntry()` method and model events block direct mutations. Corrections are new entries. That's how accounting works.

The system accounts and their roles:

| Account | Type | Purpose |
|---|---|---|
| `gateway_clearing` | ASSET | Funds authorized (held) at the gateway |
| `operating_cash` | ASSET | Settled cash after capture |
| `customer_funds` | LIABILITY | Customer funds the platform is holding |
| `merchant_payable` | LIABILITY | Net amounts owed to merchants |
| `platform_revenue` | REVENUE | Platform fee income (2.9% + $0.30) |
| `refund_payable` | LIABILITY | Refunds owed back to customers |

A complete lifecycle (create → authorize → capture → refund) results in seven ledger transactions. The books balance at every step.

### Money Value Object

Amounts are stored as integer cents throughout. No floats anywhere near money — that's a requirement, not a preference.

The `Money` class handles:

- Currency-safe arithmetic (you cannot add USD to EUR)
- Foemmel's allocation algorithm for distributing amounts across ratios without losing cents to rounding
- Zero-decimal currency support (JPY, KRW, and others where 1 unit is not subdivided)
- Serialization and comparison

### Idempotency Layer

A middleware intercepts all mutating requests that include an `Idempotency-Key` header. The algorithm:

1. Compute a fingerprint: `sha256(method|path|body)`
2. If the key exists, is completed, and the fingerprint matches — replay the stored response immediately
3. If the key exists, is completed, and the fingerprint doesn't match — return 422 (same key, different request body is a client error)
4. If the key exists but is still locked (in-flight) — return 409
5. If the key is expired — delete it and treat the request as new
6. New key: atomic insert, lock, execute, cache response, complete

The locking is done with a unique constraint and a conditional update instead of `SELECT FOR UPDATE`. That makes it work with SQLite.

### Webhook Delivery Engine

Webhook endpoints subscribe to event types (with wildcard support: `payment.*` matches everything under `payment`). When an event fires, a queued job is dispatched for each subscribed endpoint.

Each delivery attempt:

- Signs the payload with HMAC-SHA256 in the format `t={timestamp},v1={hmac}` (same as Stripe's signature scheme)
- Uses a 10-second HTTP timeout
- On failure, schedules a retry with exponential backoff and 10% jitter

Retry schedule (max 5 attempts): 1 min → 5 min → 30 min → 2 hr → 8 hr

After 5 failures, the delivery moves to the dead letter queue. A circuit breaker per endpoint tracks consecutive failures. After 5 consecutive failures, the circuit opens and new deliveries go directly to the dead letter queue without attempting delivery. The circuit tests itself after a 30-minute cooldown.

---

## Tech Stack

- **Framework**: Laravel 12
- **Database**: SQLite (zero external dependencies — clone and run)
- **Queue**: Laravel database queues (no Redis)
- **PHP**: 8.2+
- **Testing**: PestPHP via PHPUnit

I used PHP because it's what I'm building in for this series and Laravel's tooling (migrations, Eloquent, queued jobs, Artisan commands) accelerates this kind of backend work without getting in the way.

---

## Architecture

```
HTTP Request
    │
    ▼
IdempotencyMiddleware
    │
    ▼
PaymentController  (validates input, formats output)
    │
    ▼
PaymentOrchestrator  (coordinates the full lifecycle)
    │
    ├── PaymentStateMachine  (validates transitions, executes guards)
    │       ├── TransitionGuard  (precondition checks)
    │       ├── EventProjector   (records immutable events)
    │       └── LedgerService    (double-entry bookkeeping)
    │
    ├── SimulatedGateway  (deterministic fake payment provider)
    │
    └── DeliverWebhookJob  (async, database queue)
            ├── WebhookDeliveryService  (HTTP + HMAC signature + backoff)
            └── CircuitBreaker  (per-endpoint failure tracking)
```

---

## Engineering Decisions

### ULIDs instead of UUIDs

UUIDs are random. ULIDs are time-ordered and sortable. For tables like `payment_events` and `ledger_entries` that are append-only and queried in chronological order, time-ordered primary keys give better index locality. The performance difference on SQLite at this scale is negligible, but the pattern is correct for what this models.

### Separate `external_id` from the primary key

Internal ULID primary keys are for joins and foreign keys. The `external_id` (e.g., `pay_01J3X...`) is what the API exposes. This decouples the public API surface from the internal data model. Route model binding resolves by `external_id`, not by the ULID primary key. Changing one doesn't affect the other.

### Hand-rolled state machine

I didn't use a state machine library. The implementation is under 150 lines. The state graph is defined as a PHP array in `PaymentState::allowedTransitions()`, and the machine walks it. Using a library here would have added a dependency and hidden the pattern I was specifically trying to model.

### Events as the source of truth, projection as the read model

The `payment_events` table is never updated or deleted from. The `payments` table is rebuilt from those events. This means I can add new event types, replay history, or reconstruct state after a bug without any data loss. The verification command exists to make this non-theoretical.

### Immutable ledger entries

Real double-entry bookkeeping doesn't allow edits. A posted entry is permanent. Corrections require new offsetting entries. This is enforced at the model level — model events block updates and deletes. The API has no endpoint to modify an entry directly. This isn't just aesthetics; it's what makes the audit trail trustworthy.

### Circuit breaker state persisted on the model

The circuit breaker state (CLOSED/OPEN/HALF_OPEN) is stored on the `webhook_endpoints` table alongside the endpoint URL and secret. This means no Redis, no separate state store, no additional infrastructure. It persists across deploys and restarts. The tradeoff is that it's not well-suited to horizontally scaled workers racing to update the same row — acceptable here, and a known limitation.

### Simulated gateway keyed on amount

The simulated gateway's behavior is determined by the last two digits of the payment amount. `66` → decline, `77` → timeout, `99` → 3DS required, anything else → success. This makes every test scenario reproducible with a specific input, no mocking required.

### No authentication

This is an API modeling exercise, not a product. Adding API key auth would be straightforward (middleware + `api_keys` table), but it would also add noise without adding insight into the interesting parts. The README notes this. Anyone building on this would add it.

---

## API

All responses use Stripe-style JSON: prefixed `id` fields, an `object` field indicating the resource type, and Unix timestamps. Errors follow Stripe's error object structure with a machine-readable `code`.

### Payments

```bash
# Create
POST /api/v1/payments
{"amount": 5000, "currency": "usd", "payment_method": "card", "description": "optional"}

# Get
GET /api/v1/payments/{id}

# Authorize (hits simulated gateway)
POST /api/v1/payments/{id}/authorize

# Capture (full or partial)
POST /api/v1/payments/{id}/capture
{"amount": 4000}  # optional — defaults to full authorized amount

# Refund (full or partial)
POST /api/v1/payments/{id}/refund
{"amount": 1000}  # optional — defaults to full capturable amount

# Cancel
POST /api/v1/payments/{id}/cancel

# Event history (immutable log)
GET /api/v1/payments/{id}/events
```

### Webhook Endpoints

```bash
POST   /api/v1/webhook-endpoints
{"url": "https://your-server/webhook", "events": ["payment.*"]}

GET    /api/v1/webhook-endpoints

GET    /api/v1/webhook-endpoints/{id}/deliveries

DELETE /api/v1/webhook-endpoints/{id}
```

### Ledger

```bash
GET /api/v1/ledger/balances?currency=USD
GET /api/v1/ledger/accounts
GET /api/v1/ledger/accounts/{id}/entries
```

---

## Simulated Gateway Behavior

Behavior is determined by `amount % 100`:

| Amount ends in | Behavior |
|---|---|
| `00` | Success |
| `99` | 3D Secure required |
| `66` | Hard decline |
| `77` | Gateway timeout (throws exception) |
| Anything else | Success |

---

## Setup

```bash
composer install

# SQLite extension required
sudo apt-get install php8.2-sqlite3

php artisan migrate
php artisan vaultledger:seed-accounts

# Run the demo simulation
php artisan vaultledger:simulate-payment --amount=5000 --currency=USD

# Start the server
php artisan serve
```

---

## Tests

```bash
php artisan test
php artisan test --filter MoneyTest
php artisan test --filter PaymentLifecycleTest
```

84 tests, 167 assertions.

---

## Artisan Commands

| Command | Purpose |
|---|---|
| `vaultledger:seed-accounts` | Create system ledger accounts (idempotent) |
| `vaultledger:simulate-payment` | Walk a payment through the full lifecycle with console output at each step |
| `vaultledger:verify-projections` | Replay all events and compare against stored projections |
| `vaultledger:cleanup-idempotency` | Purge expired idempotency keys |
| `vaultledger:retry-dead-letters` | Re-queue permanently failed webhook deliveries |

---

## FAQ

**Why PHP?**

It's what I'm using for this project series. PHP 8.2 is a capable language for backend systems work and Laravel's ecosystem is genuinely good. The language isn't the interesting part of any of these projects.

**Is this production-ready?**

No. It's missing API authentication, rate limiting, proper secrets management, a real payment gateway, and it's running on SQLite. Anyone who looks at this and asks "but can I deploy it?" has missed the point.

**Why SQLite?**

Zero setup. Anyone can clone this and run `php artisan migrate` without installing a database server. The project models correct behavior, not production infrastructure. If this were targeting production, PostgreSQL is the obvious choice — advisory locks for the idempotency layer, better concurrency, proper `LISTEN/NOTIFY` for queue workers.

**Why not use a state machine library?**

The state machine is the thing I was building. It's 150 lines. If the answer to "how does the state machine work?" is "it uses a library," I haven't learned anything. At scale, a library might be worth the dependency. Here, it isn't.

**Why are ledger entries immutable?**

Because that's how accounting works. If you allow updates to posted entries, your audit trail is meaningless. Corrections create new offsetting entries. This is enforced in code, not just convention.

**Why not use Redis for the circuit breaker state?**

Because I didn't want to add a Redis dependency to something that was designed to have zero external dependencies. The tradeoff is that distributed workers could race on circuit state updates. For a portfolio project running with a single worker, this doesn't matter. The limitation is documented.

**Why Foemmel's algorithm for money allocation?**

Because naive percentage-based splitting loses cents to rounding. If you split $1.00 three ways at 33.3% each, you get $0.33 + $0.33 + $0.33 = $0.99. Foemmel distributes the remainder one cent at a time to the largest fractional parts until it's gone. Every cent is accounted for.

**Why HMAC-SHA256 for webhook signatures?**

It's the established pattern (Stripe, GitHub, and most others use it). The recipient can verify the payload wasn't tampered with using the shared secret. Including a timestamp in the signed payload prevents replay attacks. There's nothing novel here — it's just the right way to do it.

**Why no frontend?**

Frontends are out of scope for this project series. The interesting engineering in Stripe isn't their checkout form — it's everything behind it. This project is about the backend.

---

*Part of a series of PHP backend projects modeling specific subsystems from well-known products.*
