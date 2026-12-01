# ACTS v3 — Slot/Waitlist, Payments, Vouchers & Discounts

Companion to `acts_v3_schema.sql`. Covers the four rules-heavy subsystems.

## 1. Registration payment states

Status is **derived**, never entered: from `amount_paid` (P), effective deposit
D = `COALESCE(occurrence.deposit_override, event.deposit_default)`, and
`amount_owed` (O).

| Status | Condition |
|---|---|
| `unpaid` | P = 0 |
| `partial` | 0 < P < D (D > 0) |
| `deposit_paid` | qualified, P < O |
| `fully_paid` | P ≥ O |

**Slot qualification:** `(D > 0 AND P ≥ D) OR (D = 0 AND P > 0)` — i.e. an
unpaid registration never holds a slot; with no deposit configured, the first
cent received locks one.

Every payment or refund: update amounts → recompute status → write
`registration_status_history` → run `rebalance_slots()` — all in one transaction.

## 2. The slot invariant

> At any moment, the slot-holders of occurrence *O* are exactly the first
> `capacity(O)` registrations of *O* that are qualified (status
> `deposit_paid`/`fully_paid`), ordered by `(deposit_paid_at ASC, id ASC)`.

FIFO is therefore by **time the deposit threshold was reached**, not by
registration creation. One rule implies everything: first-come locking,
waitlisting, promotion on refund, and promotion on capacity increase.

```
rebalance_slots(O):                      -- inside the payment/refund transaction
  SELECT * FROM occurrences WHERE id = O FOR UPDATE
  if O.capacity == 0: clear all slot_number in O; return
  qualified = registrations of O with status IN ('deposit_paid','fully_paid')
              ORDER BY deposit_paid_at, id
  holders   = first O.capacity rows of qualified
  for r in holders without slot_number: assign smallest free number;
                                        emit slot_acquired(r)
  for r with slot_number not in holders: clear; emit slot_lost(r)
  for r in qualified beyond capacity:    emit waitlist_position(r, n) on change
```

- `slot_number` is display-only ("Slot #3"); the ordered list is authoritative.
- A **nightly job re-runs rebalance for every occurrence** to heal any drift
  (manual edits, failed transactions). It must be a no-op when state is correct.
- Edge cases fall out of the invariant automatically:
  - refund below D → slot released, next waiter promoted in the same rebalance;
  - capacity raised → waitlisted registrants promoted immediately;
  - voucher credit counts as payment (`method='voucher'`) toward qualification;
  - discount removed (owed rises) can demote `fully_paid` → `deposit_paid`; fine.

## 3. Payment gateway abstraction

Any processor can be snapped in by implementing one interface and registering a
factory; the active one is chosen via `system_properties.payment_gateway`.

```php
enum FlowType: string {
    case Redirect   = 'redirect';     // full redirect to processor-hosted page
    case ServerPost = 'server_post';  // server posts payment data to processor
}

interface PaymentGateway {
    public function name(): string;
    /** @return FlowType[] flows this implementation supports */
    public function supportedFlows(): array;

    /** Begin a charge. Redirect -> returns URL; ServerPost -> returns target +
     *  fields (or performs the API call). Card data never enters our process. */
    public function initiate(PaymentIntent $intent, FlowType $flow): InitiationResult;

    /** Synchronous response (return-URL params or posted form).
     *  MUST verify signature/hash before trusting anything. */
    public function handleResponse(ServerRequest $req): PaymentResult;

    /** Optional async notification; null if not applicable or verification failed. */
    public function handleWebhook(ServerRequest $req): ?PaymentResult;

    public function refund(string $gatewayTxId, string $amount): RefundResult;
}

final class GatewayRegistry {
    /** @param array<string, callable(): PaymentGateway> $factories */
    public function __construct(private array $factories) {}
    public function make(string $name): PaymentGateway;  // name from system_properties
}
```

Rules:
- Chosen flow = `gateway.supportedFlows() ∩ configured preference`.
  Authorize.net implements both: Accept Hosted → `Redirect`, SIM-style post →
  `ServerPost`. (Legacy AIM direct-post is **not** a target: it transmits raw
  card data and should not be re-implemented.)
- Persist metadata only: `gateway_name`, `gateway_tx_id`, `card_last4` (as
  returned), amount. No PAN/CVV in DB, sessions, or logs.
- Amounts are **signed**: payments positive, refunds negative (same table);
  a refund's ledger posting is the exact reversal of its payment
  (`receivable +X`, `cash −X`).
- Success handling is idempotent via `UNIQUE(gateway_name, gateway_tx_id)` on
  `payments`: return URL and webhook may both arrive; the second is a no-op.
- On success, one transaction: insert payment → update invoice/registration →
  recompute status → `rebalance_slots()` → post ledger entries.

## 4. Vouchers

**Scope** (creator-selected): `event_id` NULL = any event; else
`all_occurrences = 1` = every occurrence of that event *including ones added
later*; `= 0` = only occurrences listed in `voucher_occurrences`.

**Per-registration cap:** `max_per_registration` is optional. On redemption
against invoice *I*:

```
applied = min(voucher.balance,
              I.amount_due - I.amount_paid,        -- invoice remaining
              voucher.max_per_registration ?? ∞)   -- per-registration cap
```

Any uncovered remainder stays on the invoice, payable by the registrant (CC/
cash). A capped $500 voucher with `max_per_registration = 150` thus covers at
most $150 of each camp week while its balance lasts.

**Lifecycle & accounting:** active → redeemed (balance 0) or expired (nightly
job flips `expires_at < now`, then posts liability → revenue). Partial redemptions
are allowed (`voucher_invoices` rows accumulate); `redeemed_at` set when balance
hits 0.

## 5. Discount codes

**Scope & shape:** same scoping as vouchers (`event_id` / `all_occurrences` /
discount_occurrences), plus validity dates and optional `max_uses`. Type is
`percent` (1–100) or `amount` (dollars).

**Qualification conditions** — rows in `discount_conditions`; **all** listed
conditions must hold (AND). Adding a new condition type later = new enum value
+ one evaluator class; no structural migration.

| Condition | Check |
|---|---|
| `sibling_registration` | Registrant's profile is a slave on an unbroken `profile_link`; ≥ 1 *other* slave of the same master has an active registration for the same occurrence. `params = {"scope":"event"}` relaxes to any occurrence of the event. |
| `other_occurrence_registration` | Same profile holds another active registration for a *different* occurrence of the same event (multi-week discount). |
| `manual_approval` | Application row is created `pending_approval`; an account holding permission `discount.approve` approves or rejects. Only `applied` rows reduce what's owed. Registrar and registrant are emailed on submission/decision. |

**Amount math (deterministic, order-independent):** every applied discount is
computed against the *undiscounted* base `B = occurrence.price + Σ selections`,
summed, and capped so `amount_owed = max(0, B − Σ discounts)` never goes
negative. Applying/removing a discount recomputes `amount_owed`, re-issues or
adjusts the invoice, recomputes status, and runs `rebalance_slots()`.

**Application flow:** code entered at registration → scope check (event/
occurrence, dates, `max_uses`) → condition evaluation → pending_approval or
immediate apply. `discounts.uses` increments on apply, decrements on removal.

## 6. Order of operations (money math)

1. `base = occurrence.price + Σ option selections`
2. `amount_owed = max(0, base − Σ applied discounts)`
3. Invoice issued/adjusted for `amount_owed`
4. Payments reduce the invoice: CC/cash via gateway; voucher credits capped per §4
5. Status derived from `amount_paid` vs D and `amount_owed` (§1)
6. Slots derived from the qualified set (§2)

## 7. Ledger events (debit + / credit −; each row-set sums to 0)

| Event | Entries |
|---|---|
| CC/cash payment X on invoice | `cash +X`, `receivable −X` |
| Voucher purchased for X by CC | `cash +X`, `voucher_liability −X` |
| Voucher redemption A against invoice | `voucher_liability +A`, `receivable −A` |
| Voucher expiration B | `voucher_liability +B`, `revenue −B` |
| Discount D applied to registration | `discount +D`, `receivable −D` (reversed on removal) |
| Refund X | `receivable +X`, `cash −X` (exact reversal of the payment) |

**Invariants enforced by tests:** `SUM(ledger_entries.amount) = 0` overall and
per period; net `voucher_liability` balance equals Σ active voucher balances;
at season close, outstanding receivables = 0 (the "→ = 0 at year-end" rule).
