# Refund rails — the two questions this lane could not take (`J260`, `J261`)

> **AUTHORITATIVE TEXT MOVED TO `docs/development/OWNER-DECISION-PACKAGE.md` §V (2026-12-02).**
> That is where the owner reads these two decisions and where the declared/decided/open counters are
> derived from. What follows is this lane's own evidence record, kept because it carries the
> measurements behind both questions. If the two ever disagree, the package wins — and the fix is to
> edit the package, not this file.

**Opened 2026-12-02 by the refund-rails lane, under the owner's `I6`, `J1`, `J7` and `J49` rulings.**

**WHY THEY ARE HERE AND NOT IN `OWNER-DECISION-PACKAGE.md`.** That file's declared-decision and
open counts are ratcheted by `Tests\Unit\Governance\OwnerDecisionBriefQuotesMeasuredFiguresTest`
against the brief's own quoted figures, so adding a `### J<n>` heading moves two numbers in a second
document. This lane was instructed not to touch global counters or totals, and two lanes editing the
same counter is the collision that instruction exists to prevent. **The integrator should move these
two sections into the package and re-derive those figures once**, which moves the counter under one
pair of hands. Both ids are cited from first-party source
(`RefundIntegrityService::hasGatewayRefundDriver()`'s docblock cites `J261`;
`ReturnFlagWholeOrderEntitlementTest` cites `J260`), so they need to be findable, which is what this
file is for in the meantime.

---

### `J260` — a whole-order return on an order with NO recorded payment is capped at the written-down total. Should the merchant be told so?

**It is a WORDING question with a money consequence, not a money question.** The figure is already
decided by `J39` and `J7` and is not being re-opened here.

`J49`(B) is implemented: a whole return made through `Order::product_return()` is now treated as a
whole-order return, so it carries the shipping and the tax. **Measured** on the canonical
500 goods / 20 shipping / 20 tax order with every line returned through that door:

| population | before | after |
|---|---|---|
| a `store_order_financials` row recording 540.00 paid | ceiling **40.00** | ceiling **540.00** |
| **no** financial row at all | ceiling **40.00** | ceiling **40.00** — unchanged |

The first row is the fix: a **500.00 shortfall** to a customer who returned everything, closed. The
second is deliberately **not** closed, and the reason is the owner's own two sentences. `J39` ends
*"Never refund more than the eligible amount actually paid"*, and `J7` says *"Do not automatically
settle an amount that cannot be justified by authoritative payment evidence."* With no ledger figure
the only stand-in is the order's stored total — which the return itself wrote down — and **nothing on
an `orders` row distinguishes a COD order (whose driver collects what is still owed, so the
written-down total IS what arrived) from a card order (collected in full, up front, so it is not).**

Raising it was the first form of the fix, and an existing test caught it:
`RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
drives a COD order whose driver collected 240.00, and the reconstructed total made the bound 540.00
— admitting more than twice what was taken.

**So the engineering is settled and the gap is in what the merchant is told.** Today they get the
generic ceiling refusal. The entitlement now reports both figures (`order_total` 540.00 from
`TOTAL_BEFORE_LINE_RETURNS`, `order_total_recorded` 40.00), so a sentence is one line of work.

**The options.**

1. **Say nothing** — the shipped behaviour. Zero work, and the merchant hits a silent dead end on an
   order whose goods all came back. This is the `GAP-316` failure mode: a refusal naming the only
   thing they cannot change while withholding the only thing they can.
2. **Tell them, and name the remedy**: *"this order records no payment, so the refund is limited to
   the amount still outstanding; record the payment against the order to refund what was paid."*
   Recording the payment is a route they already have, and it is what moves the ceiling to 540.00.
   **Engineering's preference**, because the figure does not change and the dead end stops being
   silent.
3. **Raise the ceiling for this population too** — pays out the full 540.00 with no payment evidence.
   Named for completeness; it is the one that contradicts `J39`'s last sentence.

**What it blocks:** nothing. Option 2 is a translated sentence on an existing refusal arm.

---

### `J261` — which gateways are contractually in use, so a refund rail can name the original captured payment?

**This is the single input that unblocks `I6`, and it is not a schema question first — it may be
answerable with no migration at all.**

The `I6` ruling refused a deferral and asked for *"supported refund rails … Respect provider
capabilities, original captured payments"*. The rail is built — `RefundDriver`, `RefundOutcome`,
`RefundDriverRegistry`, and `hasGatewayRefundDriver()` is a real lookup rather than a literal — and
it is **empty**, for a measured reason with two axes:

* **Ten gateways have a refund contract available in this repository**, because the provider's own
  SDK is an installed composer dependency: stripe, mollie, braintree, midtrans, xendit, iyzipay,
  authorizenet, yookassa, paypal, coingate. An SDK shipped by the provider *is* the provider's
  documented contract, so a driver against one invents nothing.
* **Three rails record the provider's own capture identifier**, measured from
  `GuardsGatewayReturn::gatewayTransactionIdentity()`, the single producer of
  `order_gateway_references.reference`: khalti (`payload.token`), cinetpay (`cpm_trans_id`) and the
  shared storefront return (`tap_id`, supplied only by the Tap and benefit rails). Every other rail
  — five other claim labels, and 26 of the 28 `PaymentService::process*` methods behind
  `storefront-return` — records `checkout:<nonce>`, **this server's own nonce**, which names no
  payment at any provider. `orders` carries no gateway reference of any kind.

**The intersection is empty.** A Stripe driver written today would have nothing to pass as
`payment_intent` or `charge`; a Tap driver has an identifier and no contract here to use it with.
That is `I6`'s *"Missing credentials or provider capabilities are genuine dependencies"*, as a
measurement, and `GatewayRefundRailTest::test_the_refund_contracts_and_the_identifiable_captures_do_not_intersect`
asserts it as a set relation so it cannot decay.

**What is being asked:** name the gateways actually in contractual use. Most gateway returns already
*carry* a transaction identifier in the request; the platform does not read it, because reading an
unused rail's field would be guessing at a contract. For a named gateway that question becomes
answerable from its own integration document, and a driver follows. **No gateway was contacted and
none may be.**

**The options.**

1. **Name the live gateways** (engineering's preference). For each, its integration document supplies
   the refund endpoint, field names, amount unit, idempotency semantics and partial-refund support,
   and the capture identifier can be read at the return without a schema change.
2. **Persist a provider capture identifier for every rail** — a schema decision, and therefore a
   persistent migration, which is reserved to the owner.
3. **Leave it** — the rail stays empty, every online refund stays `Accept` rather than `Refunded`,
   and a merchant refunding a card payment does it in the gateway's own console with the platform
   holding no record. `orders.final_price`, the merchant's wallet and the settlement figures all stay
   at the pre-refund amount for a refund that really happened, and the divergence grows with volume.

**One thing is settled either way and needs no ruling:** nothing is ever labelled refunded without
the provider's own reference. `RefundOutcome` cannot be constructed as settled without one, and
`settlementStatusFor()` additionally requires a live driver at the moment the status is written.

**What it blocks:** `P04-P6-05` / `GAP-141` implementation, and the verification half of it.

---

## `J7` — not a question, a blocked measurement

The owner already ruled: *"A missing `final_price` is **unknown, not zero and not an unlimited refund
entitlement** … Obtain the required production aggregate through an authorized operator."* No
decision is outstanding from engineering's side. What is outstanding is the aggregate, and it now has
an instrument: **`tests/Support/Security/bin/report-null-final-price-refund-ceiling.php`**, read-only
(enforced by `Tests\Support\Security\ReadOnlyPdoConnection`, not promised in a comment), to be run by
an authorised operator against the database they are authorised to read. It prints the count, how
many are delivered, **how many have `store_order_financials.paid_amount > 0`** — the column that
could make the ruling unnecessary, because for those rows a bound already exists — how many already
carry a refund request, the `payment_type` breakdown and the date range. No row content.

**No production access was used by this lane and none is implied.**
