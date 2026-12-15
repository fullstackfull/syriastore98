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

> **CORRECTED 2026-12-13, lane f-payments — THE PREMISE BELOW IS STALE AND IT IS STALE IN THE
> DIRECTION THAT UNDERSTATES WHAT SHIPS. THE QUESTION ITSELF IS UNCHANGED AND STILL OPEN.** When this
> section was written the registry held no drivers, and the paragraphs below say so (*"it is
> **empty**"*, *"The intersection is empty"*, *"A Stripe driver written today would have nothing to
> pass"*). Since then a refund rail has been built for every gateway whose refund contract is
> installed here and whose capture is nameable — the live list is
> `RefundDriverRegistry::paymentTypes()` and is deliberately **not** restated here, because a count
> written in prose beside a list that moves is this repository's most-repeated documentation defect.
> Three things follow, and the third is why the question stays open:
>
> 1. **An approved refund on an order paid through one of those gateways now really creates a refund
>    at the provider.** The blocker this section recorded was not a credential: it was a capture
>    reference this platform was HANDED and dropped, at a different point for each gateway. Each rail
>    was a reading task, and `CaptureHandoff` + `order_gateway_references` is where the reference now
>    lands. **Each rail still ships inert** — it is reachable only for a store with that provider
>    configured AND an order whose reference was recorded, which only orders placed after each rail
>    can have.
> 2. **The remaining gateways are now refused for FOUR measured reasons rather than one**, which is
>    what `RefundDriverRegistry::unsupportedMatrix()` publishes: no refund contract in this repository
>    at all (the default — `coingate`'s real position, its installed SDK having no refund method
>    anywhere); **no capture taken on the storefront leg at all** (`paypal` — `GAP-483`, and the
>    consequence there is larger than refunds: the shopper is never charged); retired by owner
>    decision (`yookassa`, `payhere`); or a capture reference recorded with no contract to name it to
>    (`khalti`, `cinetpay`, `Tap`, `benefit`).
> 3. **`J261` IS STILL THE QUESTION, AND `GAP-483` HAS JOINED IT.** Naming the gateways in
>    contractual use is what says which of these rails matter, which residuals need a provider
>    answer (two rails have no provider-side idempotency and no refunded-so-far total, so the only
>    guard against a second payout is this platform's own entitlement cap, and a refund a merchant
>    makes by hand in the provider's console is invisible to it), and whether the PayPal capture
>    should be taken at all. **The mandatory independent financial review has not been waived.**
> `P04-P6-05` in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` carries the per-rail measurements.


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

---

# Two more, opened 2026-12-02 by the refund-remediation lane (`J370`, `J371`)

**Raised under `J1`, `J7` and `J39`, after remediating the fourteen findings two independent reviews
raised against the merged `I6`/`J1` refund change.** The same convention as the two above: these are
written here rather than as `### J<n>` headings in `docs/development/OWNER-DECISION-PACKAGE.md`,
because that document's declared/open counters are ratcheted against its own quoted figures and a
lane adding a heading moves two numbers in a second document. **The integrator should move both
sections into the package and re-derive those figures once.** Both ids are cited from first-party
source, so they must be findable: `J370` from `ReturnFlagWholeOrderEntitlementTest`'s class docblock
and `GAP-1111`; `J371` from `GAP-1118`.

---

## `J370` — may an order with NO ledger row be bounded by its reconstructed original total?

**What the owner already ruled.** `J39`: *"Use the original recorded order amounts, not current tax
settings … **Never refund more than the eligible amount actually paid.**"* `J7`: *"A missing
`final_price` is unknown, not zero and not an unlimited refund entitlement. **Do not automatically
settle an amount that cannot be justified by authoritative payment evidence.**"*

**The measurement.** `J49`(B) exists because a customer who returned every unit of a 540.00 order
could be refunded 40.00. It closed that **for orders with a `store_order_financials` row**. With no
such row the ceiling is still **40.00** — basis `amount_actually_paid`, bound
`orders.final_price_no_financial_row` — while `order_total` correctly reports 540.00. The merged
change's own headline claimed 540.00 *"in BOTH populations"*; that was false and is corrected
(`GAP-1111`).

**Why engineering cannot take it.** With no ledger row the only figure available is
`orders.final_price`, which `Order::product_return()` has written DOWN. The engine **cannot tell a
COD order collected AFTER the return** — where the written-down figure IS what the driver took —
**from a card order collected in full up front.** The first form of the `J49`(B) fix used the
reconstruction here and
`RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
caught it admitting more than twice what was collected. Raising this bound pays out more on a live
population on the strength of a figure `J7` calls unknown.

**The options.**

1. **Leave it.** The shortfall stands for this population; a merchant who wants to refund more
   records the payment against the order first, which gives the bound a figure. Conservative, and
   consistent with `J7`.
2. **Bound such an order by the reconstruction** (`Order::originalRecordedTotalFor()`), accepting
   that a post-return COD collection can then be over-refunded.
3. **Bound by the reconstruction only where the order's own `payment_status` says the whole order
   was paid before any return.** Needs a rule for distinguishing the COD case, and the engine holds
   no timestamp that separates them — so this option is a question about what evidence exists, not a
   design engineering can simply adopt.

**It also wants one operator fact, which no code here can obtain:** a production count of orders
with **no `store_order_financials` row**, and of those how many carry a refund request. The known
causes are orders predating the table and orders whose financial insert failed — `OrderObserver`
logs *"Order financial record was not written; the wallet credit for this order is lost."* **No
production access was used by this lane and none is implied.**

**What it blocks:** closing `GAP-1111`; the `J49`(B) claim being true of every order.

---

## `J371` — for a store that has NEVER configured the Refund tab, is shipping refundable?

**What the owner ruled.** `J1`: *"Honour the merchant's disclosed deduct-shipping refund policy
**where applicable**. Never deduct shipping twice. Do not apply retrospective financial changes.
**Preserve statutory and customer refund rights.**"* `J39`: *"**Goods plus shipping.**"*

**What was implemented, and it is not in question.** The refund entitlement now consults
`order_refund_settings.shiping_deduct` (`GAP-1100`), so a store whose disclosed policy is that
shipping is deducted is not made to refund it. That is `J1`'s first sentence.

**The question is the DEFAULT, and the population is most stores.** `RefundPolicy::allows()` is
default-deny, for the reason that class states: **nothing seeds that table**, and the settings screen
renders an absent row as an OFF switch, so *"never configured"* and *"configured off"* are the same
claim to a merchant. So a store that has never opened the Refund tab now gets **no shipping in the
refund ceiling**. Two readings, both defensible:

1. **Absent is OFF (implemented).** It matches what the screen shows and what the product has always
   done: the *"Refund Shipping Amount"* box renders only when the row is ON, so such a merchant has
   never been able to put shipping into a refund through their own screen. Before `J49`(B) the
   ceiling for this shape was 40.00 for everybody.
2. **Absent is NO DISCLOSURE, so `J39`'s unnarrowed *"Goods plus shipping"* applies.** `J1` says
   *"where applicable"*, and reading silence as a disclosure invents one — against *"Preserve
   statutory and customer refund rights"*.

**MEASURED, AND IT IS WHY THIS IS NOT URGENT: THE TWO READINGS PAY THE SAME FIGURE THROUGH THE
SCREEN.** `refund_details.blade.php` has no editable amount input; the refund button posts the text
of a rendered cell, which for a policy-OFF store is the returned goods. So the payout is goods +
recorded tax (520.00 on the canonical order) under either reading, and they differ only in what a
**hand-crafted** POST can collect. Pinned by
`RefundShippingEntitlementPolicyTest::test_the_screens_own_figure_pays_the_same_either_way_so_the_overpayout_needed_a_crafted_post`.

**ONE THING MAKES THE DISCLOSURE ITSELF DOUBTFUL FOR BOTH POPULATIONS, AND IT IS WHY THIS IS ASKED
AT ALL.** The switch's label was **backwards** — *"Shipment amount deduct during"* in English and
Arabic, on a setting the code reads as *"shipping MAY be refunded"* (`GAP-1114`, corrected to
*"Refund the shipping amount"* in the same change). A merchant who switched it ON believing it
DEDUCTS shipping was switching shipping refunds on. So the stored rows may not mean what the
merchants who set them intended, in either direction, and since `J1` that choice decides money.

**The options.**

1. **Keep absent-is-OFF** (implemented). No screen-reachable payout changes.
2. **Treat an absent row as no disclosure** and grant the shipping until a merchant says otherwise.
3. **Keep absent-is-OFF and prompt merchants to confirm the setting once**, given the label was
   backwards. A product decision, not an engineering one.

**What it blocks:** nothing today — option 1 is live and no screen-reachable figure moves. It is
asked because the population is most stores and the decision is monetary.
