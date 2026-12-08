# Phase 04 — `J40`, `J41`, `J74`: return inspection, exchanges, and the reader-side inventory guard

**Branch:** `claude/w6-returns`, based on `15fc26810`. **Development and test only.** No production
access, migration, deployment or merge to `main` is authorised by the rulings this document
implements, and none has been attempted.

This is the lane record for three owner rulings taken on 2026-12-02. It exists because two of the
three **overruled a standing engineering recommendation**, and a reader who finds `GAP-363`'s *"OPEN
as `J40`"* or `GAP-365`'s *"No exchange engine was built, deliberately"* needs the chain from the
recommendation to the ruling to the code in one place.

---

## 1. The rulings, verbatim

> **`J40`** — Implement return inspection and explicit restock eligibility. Support optional
> inspection policies without silently blocking existing merchants. Never restock damaged,
> unreceived or otherwise ineligible inventory as though it were available.

> **`J41`** — Implement exchanges as auditable operations linked to the original delivered order. Do
> not reopen the delivered order. Use the actual original refundable amount and the explicitly
> quoted replacement price. Any difference must be collected or refunded through approved financial
> rails. No fabricated settlement or double inventory movement. **Obtain independent financial
> review before integration.**

> **`J74`** — Authorize the reader-side inventory guard in development and test. Overselling must
> require explicit permission. Measure legacy NULL behaviour and prepare a safe migration or
> compatibility policy. Do not silently reinterpret existing production records.

And the standing frame they were given under:

> The primary objective remains COMPLETE DELIVERY of the original approved Master Product Plan. **Do
> not achieve closure by silently removing functionality, reducing original scope, lowering design
> standards or converting missing implementation into accepted deferrals.** The following rulings
> authorize **development and test implementation only**.

---

## 2. What each ruling overruled, and what was built

### `J40` — the optional inspection policy (`GAP-1000`)

`GAP-363` (2026-11-26) shipped the recorded-verdict half: `order_return_inspections`,
`App\Services\ReturnInspection` with `resellable`/`damaged`/`quarantined`, and `blocksRestock()`
consulted at all three post-delivery restock doors. It left two things unbuilt, and the `J40` entry
of `OWNER-DECISION-PACKAGE.md` recommended leaving one of them unbuilt permanently:

> **Recommendation.** Do not mandate inspection: leave *"requiring an inspection before any
> restock"* unbuilt, and do not add the per-store boolean either.

**The ruling overruled that, and answered its objection in its own words.** The objection was
measured and correct — *"every store on the platform has zero verdicts, so mandating inspection
would stop every restock everywhere on day one"* — and the ruling's word is **optional**. An opt-in
policy stops nothing for a merchant who has not asked for it, which is the whole of *"without
silently blocking existing merchants"*.

Built:

| | |
|---|---|
| `RefundPolicy::REQUIRE_INSPECTION` | `require_inspection` in `order_refund_settings`, the shape the other three toggles use. **Absent is OFF**, which is the state of every store on the platform because nothing seeds that table. |
| the merchant control | a switch on the Settings screen's Refund tab, with a help line saying what it does to stock — the other three switches change a form or a figure and this one holds inventory off the shelf. `OrderRefundController::updateStatus()` needed no change: it writes one row per posted name. |
| `ReturnInspection::VERDICT_NOT_RECEIVED` | the ruling names *"unreceived"* inventory explicitly and the vocabulary had no way to say it. `quarantined` means something materially different — **received**, set aside, not yet judged — and the merchant screen renders it as a hold on goods they physically have. |
| `ReturnInspection::restockEligibility()` | the ruling's own phrase is *"explicit restock eligibility"*. Five states, one map, and `blocksRestock()` is derived from it so the three doors and the merchant screen cannot disagree about one line. |

**The finding worth carrying: the failure direction now follows the store's own choice, which
nothing else in this codebase does.** `GAP-363` records that this gate fails **OPEN** on an
unreadable verdict table — it blocks an action rather than refusing one, so failing closed would
withhold a merchant's own goods on no evidence and would break every environment that has not run
the migration. That reasoning is unchanged for a store that has not opted in. For one that **has**,
it inverts on its own premise: the merchant has said *do not return goods to sale until somebody has
looked*, and *"I could not read whether anybody looked"* is not somebody having looked. An unreadable
**settings** table leaves the policy OFF, so the gate degrades to exactly the pre-ruling behaviour
rather than to a platform-wide block.

### `J41` — the exchange (`GAP-1001`)

`GAP-365`'s measurement is why a new mechanism exists rather than a reuse, and it is now pinned
rather than cited: `Order::performProductReturn()` refuses unless `delivered_status == 1` and
`OrderReplacement::cancelAndReplace()` refuses anything but `0`, so **no order can be both**.

Built: `order_exchanges` (additive, dev/test), `App\Services\OrderExchange`,
`OrderController::order_exchange()`, `POST order-exchange`.

The six clauses, and where each is enforced:

| clause | enforcement |
|---|---|
| *linked to the original delivered order* | a row naming `original_order_id`; the order must be `delivered_status == 1` |
| *do not reopen the delivered order* | **no statement in the service writes `orders`.** The test compares the WHOLE raw row before and after, so a column nobody thought about is covered |
| *the actual original refundable amount* | `RefundIntegrityService::refundEntitlementLimit()` + `settlementAmount()`. **No arithmetic in the service produces the credit** |
| *the explicitly quoted replacement price* | required; absent, empty, non-numeric or negative is a refusal. **Never the catalogue** |
| *through approved financial rails* / *no fabricated settlement* | `RefundDriverRegistry` + the provider's capture reference from `order_gateway_references`; `settled` is written only from `RefundOutcome::isGenuineSettlement()`, which **cannot be constructed** without the provider's own reference |
| *no double inventory movement* | the returned unit's restock belongs to the return door and is subject to `J40`'s gate, so the exchange **restocks nothing** and decrements the replacement once |

**The per-line credit, because the obvious route is wrong in two different ways.** The entitlement
engine answers for an ORDER, and an exchange is per line. Reading the line's `final_price` bypasses
every bound the engine carries — measured: a delivered **unpaid** COD order with a 200.00 line has
an entitlement of **0.00**, and a line-priced implementation credits 200.00. Handing the engine an
order carrying only that line is also wrong, and silently: its `whole_order_returned` predicate is
*"every line has given back as much as it was ordered"*, so a one-line view is a whole-order return
and the engine correctly adds **shipping and tax**. What is done is a non-persisted view carrying
**every** line with the returned flag left on only the exchanged one, so the engine computes that
line's value and withholds shipping and tax because the view is a partial return — which it is. A
second, independent bound sums the credits already committed to other exchanges on the order.

### `J74` — the reader-side inventory guard (`GAP-500`, `GAP-1002`)

`GAP-500` (raised 2026-12-01) named the question and warned: *"Do **not** widen the `'not_allow'`
comparison on its own: the `notify_customer` and `null` branches are the live readers that would move
with it."*

Built: `BackorderPolicy::permitsOversell()`, asked by **both** readers —
`ProductStockService::mustNotOversell()` and `PaymentController::assertStockAvailable()`.

**Four answers, not two, and the third is the whole compatibility argument:**

| stored state | answer | changed? |
|---|---|---|
| `not_allow` | refuse | no |
| `notify_customer`, `allow` | permit | no |
| `track_stock` present and `0` | permit | no — see below |
| NULL, `0`, `''` on a tracked row, a typo | **refuse** | **yes** |

`products.track_stock = 0` means the merchant told the system not to count this product's units;
availability for them is `stock_status == 'out_of_stock'`, read that way by both of `Cart`'s cart
builders, six sites in `Api\ApiController` and `StorefrontSeo::availabilityFor()`. A guard that read
`''` as *"nobody chose, so refuse"* would start applying `WHERE product_stock >= ?` to a column those
rows do not maintain, and **every sale of every untracked product would stop** — removing shipped
functionality, which the standing frame forbids. `product_variants` has no `track_stock` column at
all, so the clause requires the column to be **present**: a `(int) ($row->track_stock ?? null) === 0`
test would read every variant in the platform as untracked and permit an oversell on all of them
while reading as though it refused.

**`GAP-1002` is the finding that decided the shape of the fix, and nothing had recorded it.**
Inverting `ProductStockService::mustNotOversell()` alone changes **no checkout outcome**. Measured,
not reasoned: after that inversion the storefront oversell pin was still green — two `orders` rows
for one unit, `products.product_stock` at **−1**. Censused with the tokenizer over comment-stripped
`app/`: **all 36 `decrementStockOrFail()` call sites pass `$rejectOnShortfall = false`; zero honour
the refusal.** That is correct and must stay correct, for the reason
`PaymentController::assertCartAvailable()`'s own docblock gives. The reader that actually refuses a
checkout is the **pre-flight**, which runs before any cart row is deleted and before the gateway, and
that is where the second half of the change went. The lesson generalises: *a guard's remedy is where
the refusal is acted on, not where the question is asked.*

### The legacy-NULL measurement, and the migration that is prepared and not applied

*"Measure legacy NULL behaviour"* is an instruction to measure, so the before and after figures are
in `tests/Feature/Commerce/J74LegacyBackorderNullMeasurementTest`'s own docblock, shape by shape,
with the base-commit run recorded (`1 passed, 13 assertions` on `15fc26810`). Four of the seven
values the column can hold oversold on no merchant decision at all.

*"Prepare a safe migration **or** compatibility policy"* — both were produced, because they answer
different questions and only one is authorised to run:

| | where | state |
|---|---|---|
| the compatibility policy | `BackorderPolicy::permitsOversell()` | **shipped** — reads a row more strictly without rewriting it |
| the migration | `database/migrations/_j74_pending/0001_draft_make_legacy_backorder_choice_explicit.php.draft` | **not applied anywhere, including development** |

The draft rewrites stored merchant choices, which is precisely what *"do not silently reinterpret
existing production records"* governs, so it keeps the `.php.draft` extension and lives in a
subdirectory Laravel's non-recursive discovery never reaches — **both properties asserted**, because
a `.php` file under `database/migrations/` runs on every `RefreshDatabase` and every deploy. Its
preconditions, the two `SELECT` statements an operator can run to size the population, and the
collation trap are in `database/migrations/_j74_pending/README.md`. **No production row count is
offered**: no production access, and a dev-fixture count would be a number about the fixture.

It changes **no behaviour** on the day it runs — the shipped reader already refuses every row it
would rewrite — so it can wait indefinitely without anything being unsafe.

### The double payout this lane found in its own diff (`GAP-1004`)

Worth its own section because it is the most serious thing in this change and it was not found by a
test that was written to find it — it was found by asking, of the lane's own work, *"what else pays
for this line?"*

**Neither the refund surface nor `RefundIntegrityService` reads `order_exchanges`, and the exchange
did not read `order_refunds`.** So one returned line could be paid twice. Measured on the canonical
fixture rather than reasoned: a 200.00 line, a 200.00 refund recorded `Refunded`, then an exchange →
credit **200.00**. The customer received 200.00 in cash **and** a 130.00 replacement for a 200.00
line: **330.00 given back against a 280.00 order.**

**The framing that makes the fix coherent rather than a patch: the order's refundable entitlement is
a POT, and both doors draw from it.** `creditAlreadyCommitted()` now sums the order's paid and
approved refunds as well as its existing exchange credits, and the exchange credits what is left.
`Pending` and `Cancel` do not count — a bound that counted every refund row would short every
customer whose request was refused, which is the opposite defect and invisible unless driven. The
bound can only ever REDUCE a credit, so no refund figure moves and no customer is paid more than
before, which is what keeps it inside a lane's authority.

**The exchange-then-refund ordering is NOT closed**, because closing it means teaching the
entitlement engine to subtract exchange credits — a change to a refund amount, reserved to the owner
even as a conservative tightening. Same disposition as `GAP-398` on the same engine. The exposure
needs a merchant to record an exchange and then approve a refund for the same line, both of which
they control, and the exchange is in the audit log with its credit, so the double is visible after
the fact. The remedy is one read of the same method once authorised.

### The independent financial review returned DO NOT INTEGRATE, and what it found

`J41` ends *"Obtain independent financial review before integration."* The review ran against the
pushed branch, drove its figures through the real service, the real entitlement engine and the real
`OrderRefundController`, and returned **DO NOT INTEGRATE** with eight findings. Every one is
addressed below; `tests/Feature/Commerce/J41ExchangeFinancialReviewTest` is one case per finding and
**each was red before its fix**, with nine mutants on the new guards, all caught.

| # | finding | figure | disposition |
|---|---|---|---|
| 1 | **Two payout channels against one returned line.** The exchange credits the line in goods, `OrderRefundController` pays it in cash, neither reads the other, and `paid_amount` cannot connect them because `OrderEntitlementReversal` preserves it (`P4-F124`). | 200.00 line on an order paid 280.00: **270.00 cash + 130.00 goods = 400.00 out, net loss 200.00** | **CLOSED, both orderings.** My own `GAP-1004` had deferred the exchange-then-refund half as owner-reserved **and the deferral was wrong**: I reasoned about the wrong remedy. Teaching the engine to subtract would change a refund amount; a **refusal** changes nothing in the world, and the refund door now refuses a line an exchange has paid for — at the approval door and again at the payout door. |
| 2 | **`refundDrawsOnTheSameGoods()` was dead code on production data.** `order_refunds.product_refund_id` holds a **JSON array of objects**; the filter asked `filter_var(..., FILTER_VALIDATE_INT)`, which is `false` on that string, so every production row took the *"count it"* arm. | the 150.00 under-credit **was still live on the commit reporting its fix** | **CLOSED.** The column is `json_decode`d and every entry's inner id collected. And the premise is now pinned against the WRITER (`test_premise_the_only_writer_of_product_refund_id_emits_json_entries`) rather than against a remembered shape — which is the case that would have caught it. |
| 3 | **An approved-then-cancelled refund froze a 0.00 credit**, leaving the customer charged for the replacement and owed nothing for the goods. | 200.00 of goods, customer owed 0.00 | **CLOSED, and NOT raised as an owner question.** The review framed it as a choice between two wrong answers; there is a third that is a refusal. No exchange may be recorded while a refund on the order is in `Accept`, and `LEGAL_TRANSITIONS` makes `Refunded` and `Cancel` **terminal** — so at the only moment the credit is read, every refund it can see is in a state it can never leave. The snapshot is stable by construction. Both resolutions are driven. |
| 4 | **The ceiling was passed AS the requested amount**, so every loose arm of the engine became an automatic payout: an unreadable line took the order-total fallback. | **280.00 credited for a 100.00 line** | **CLOSED two ways.** An unreadable line is refused outright, and the credit is additionally capped at the value the order's own line record carries — a CEILING that can only reduce, which is what keeps it inside a lane's authority. |
| 5 | **`lineOnlyView()`'s docblock was wrong in the direction that gains money.** The view reads as a whole-order return whenever every OTHER line sits at `qty 0`. | **230.00 credited for a 200.00 line**, picking up delivery and tax | **CLOSED.** The claim is corrected in place and the line ceiling holds the money. |
| 6 | **A row saying the merchant owes was born saying the customer owes** (`direction refund_to_customer` with `settlement_state collection_due`), and `storeSettlement()` swallows its own write failure. | captured from the real INSERT bindings | **CLOSED.** A direction-appropriate initial state, `SETTLEMENT_REFUND_PENDING_RAIL`. |
| 7 | **A `rejected` or `unknown` capture was handed to a refund driver and the row written `settled`.** The suite could not see it because every fixture wrote `CONFIRMED`. | — | **CLOSED.** `capture_state = confirmed` only, with `unknown` excluded deliberately rather than by omission. |
| 8 | **`units` moved stock and touched no money**, unbounded. | same quote at 1 / 2 / 5 units: identical credit, stock 50 → 49 / 48 / 45 | **CLOSED.** Bounded by what the line records as returned, refused rather than clamped, and `replacement_price` is now stated to be a TOTAL in the service, the migration and the merchant-facing sentence. |
| 9 | **The clamp was silent** — `settlementAmount()` returns `capped` and the caller discarded it, so a clamped credit looked unclamped on an operation whose first ruling clause is *"auditable"*. | one ordering stores 200.00 then 30.00, the other 50.00 then 180.00 | **CLOSED.** A `credit_clamped_by` column records which bound produced the figure. |
| 10 | **The order-level bound was read outside the transaction** while the unique index is per line, so two concurrent exchanges on different lines both read `committed = 0.00`. | reasoned, not driven (one SQLite process cannot interleave) | **CLOSED.** The whole computation moved inside the transaction, which now opens with a `lockForUpdate()` over the order's exchange rows. |
| 11 | **The second bound was exercised by no test anywhere.** | changing `creditAlreadyCommitted()` to `return 0.0` left the suite green | **CLOSED.** `test_two_exchanges_on_one_order_cannot_together_exceed_its_entitlement` drives both lines of one order and asserts the aggregate. |
| 12 | `settleRefundDifference()` was `public static` with an unvalidated `$storeId`, reaching a cross-store settlement write. | latent, no caller | **CLOSED.** `private`. The retry story it invited is a stated gap rather than an open method. |

**Two residuals the review raised and this lane did not take**, both recorded rather than silently
left: `settleRefundDifference()` rounds a half cent up if ever handed a non-2dp amount, and the
minor-unit multiplier is hard-coded at 100, so a three-decimal currency would be asked for a tenth
of the amount. Neither is reachable today — the only caller passes a 2dp figure and the registry is
empty — and both belong with whoever writes the first real driver.

**And then the bound itself was wrong in the other direction.** Found by driving the question this
lane had put to its own independent financial reviewer rather than waiting for the answer. Summing
EVERY paid refund subtracts a figure that is not of the same kind: the whole-order entitlement counts
only RETURNED goods, while an unfiltered refund sum counts money paid for goods the customer still
has. On the same fixture, a 50.00 refund recorded against the OTHER line — never returned — credited
**150.00** where 200.00 is owed, turning a −70.00 difference into −20.00: the customer asked for
50.00 they do not owe. A refund now counts only when it names a product the order records as
returned, and an unattributable one counts deliberately, because ignoring it risks paying for the
same goods twice and that is the worse direction.

**One mutant on that bound SURVIVES and is recorded rather than replaced with a weaker one.**
Removing the per-row `max(0.0, …)` floor leaves every case green: the floor is not what protects the
credit, the outer `min()` against the per-line entitlement is, and the two behaviours cannot disagree
about the credit at all. The test's prose had claimed the floor was the protection and is corrected.

**And it found a second defect in the same fix.** A `REFUSED_NO_ENTITLEMENT_LEFT` arm refused an
exchange whose entitlement was spent, while **permitting the identical case** where the entitlement
was legitimately 0.00 (an unpaid COD order). Both produce credit 0.00 and the whole quoted price
owed; the arm refused one of them. That is CLAUDE.md's *"a check that can never disagree with the one
before it is a trap, not depth"* with a worse edge — it removed a legitimate operation. Removed: a
spent entitlement is a 0.00 credit, which keeps the audit link between the return and the replacement
instead of destroying it.

### A SECOND independent review, of the guard the FIRST one asked for (2026-12-02)

Finding 1 above closed the double payout with a guard,
`OrderRefundController::exchangeAlreadyPaidForALine`. **That guard then merged onto the refund money
path with nobody having read it**, and a later independent review read it. It returned three
findings against the guard itself and two observations. All five are addressed here; they are driven
by `tests/Feature/Commerce/RefundExchangeGuardReadsTheRefundTest` and each was **red before its
fix**, verified by reverting each fix separately and re-running.

| # | finding | measured | disposition |
|---|---|---|---|
| 1 | **The approval door passed the REFUND row where the guard read an ORDER id.** `updateRefundStatus()` resolves one row — an `OrderRefund` from `findRefundInCurrentStore()` — and called the two-parameter guard as `($order, $order)`; the guard derived its question from the first, so the query was `where('original_order_id', $refund->id)`. Different key spaces. | HTTP **200**, `{"status":"Accept"}`, stored status `Accept`, once the fixture's ids were made to differ | **CLOSED.** The guard takes ONE parameter, **type-hinted `OrderRefund`**, and derives `store_id` and `order_id` from it. The type hint is the half that stops the mistake returning: the defect was an `Order`-shaped read of a refund row, and that no longer compiles. **Not a live double payment** — the payout door's call was correct, so the cash was always stopped — but the documented *"refuses at the approval door and again at the payout door"* was false for the first half, and finding 3 is reachable only through it. The **false-refusal** direction is real too and is driven: another order of the same store carrying the refund's id, with an exchange on a product the refund also names, declined a legitimate refund. |
| 1b | **The only test of it could not tell the correct code from the incorrect code.** `J41ExchangeFinancialReviewTest` creates one `orders` row and then its first `order_refunds` row, so under `RefreshDatabase` both ids were **1** and the wrong read landed on the right row by arithmetic coincidence. | `store_id=2 order_id=1 refund_id=1`; with the ids separated, the approval case went red and the payout case stayed green — **that asymmetry is the finding** | **CLOSED and kept permanently.** `separateTheRefundIdSpaceFromTheOrderIdSpace()` burns one inert `order_refunds` row at an explicit high id, so every refund id in that file is above 500 and clear of any order id those fixtures can reach — different by construction rather than different today. The premise is asserted at `refundNaming()`, the one place that creates a refund there, so a case added later inherits it. Same shape and same remedy as the tenancy skill's `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()`. |
| 3 | **`CancelRefundStatus()` had no exchange check**, and finding 1 funnelled the merchant into it. That door has no payout, which is why it read as the harmless one; it writes the order's `product_json`, `product_price` and `final_price` **upwards**. | the five-step sequence, every step a merchant click in one tenant on one order: refund `Processing` → exchange recorded at full credit → approval **succeeds** (finding 1) → Refund correctly refused → the refund is now in `Accept`, which blocks every further exchange, **so Cancel is the only door still answering** | **CLOSED** with the same refusal, because it changes nothing in the world. End state before the fix: the order bills the customer in full for goods they returned, the exchange row says they were credited, the merchant owes a difference no rail will pay, and `RefundStock()` refuses because `Cancel` ∉ `RESTOCKABLE_STATES` — so the returned units are never credited to inventory while the replacement units have left. **Widening `aRefundIsAwaitingSettlement()` to include `Processing` was considered and rejected**: it would block an exchange whenever ANY refund request exists on the order, a far larger behaviour change. **What the refusal costs, said plainly:** a refund already in `Accept` against an exchanged line can now be neither paid nor cancelled, so it is frozen — which is the only state in which no wrong figure is written, and it is unreachable going forward now that the approval door refuses the same predicate. |
| 4 | **A merchant may bulk-delete its own `order_refunds` rows with no permission check**, which removes the one-row-per-order premise the no-double-payment argument rests on. | `GAP-1229`, measured end to end by `tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php` | **RULED AND LANDED 2026-12-03.** Option D approved with option A as the floor: deletion is prohibited for merchants, staff and the platform operator alike, and an audited correction path replaces it — `docs/development/phase-4/PHASE-04-J334-REFUND-RECORD-PROTECTION.md`. The retention PERIOD is still the owner's. |
| 5 | **"FAILS CLOSED" was declared in a docblock and open two paragraphs below it.** An individual `product_refund_id` entry failing `FILTER_VALIDATE_INT` was `continue`d — the one entry that could not be shown NOT to overlap being the one let through — and `OrderExchange::productsAlreadyExchanged()` answered `[]`, *"nothing has been exchanged"*, for an identifier it had just established it could not read. | not reachable from the shipped writer, asserted as a premise rather than remembered | **CLOSED by tightening, not by correcting the sentences.** Both refuse now. It is a CLASS removal: a refusal changes nothing in the world, which is this project's test for a tightening a lane may make on its own authority. **The missing-table case stays `[]` deliberately** — *"there is no `order_exchanges` table"* is a complete answer, since with no table no exchange can exist, and failing closed on it would refuse every refund on every installation that has not run the migration. That is the lockout direction `FinancePermission` is on record for. |

**ONE THING THE REVIEW REPORTED THAT IS NOT TRUE OF THIS TREE, recorded because the next reader will
meet the same confusion.** It reported that a shipping gate named `theShippingColumnWillBeZeroed`
does not exist and that the `delivery_price` zeroing is conditioned only on the client flag. Both
halves are already closed here: the gate is in `RefundAmonut()` as the full three-term conjunction
(`isTrendingChecked == 'true' && ($entitlement['shipping'] ?? 0.0) > 0 && $targetStatus ===
STATE_REFUNDED`, which is `GAP-1220`'s fix), with a separate `shipping_offered` refusal above it. The
review had been pointed at a worktree holding the returns branch, which predates the refund merges.
**The loose `== 'true'` comparison beside it is also deliberately left alone**: tightening it to
`FILTER_VALIDATE_BOOLEAN` would *widen* what the flag accepts on a money path.

**AND ONE FINDING IN THE MEASURING INSTRUMENT, which is the reason to assert rather than print.** The
first run of the `GAP-1229` script read *"the guard does not narrow `ids`; only the global scope
protects the other tenant"* — false in both halves. `BulkDeleteTenantGuard::isBulkDeleteRoute()` asks
`$request->route()`, and a bare `Request::create()` answers null, so the guard was never armed. It
was caught only because the narrowed list was compared against an EXPECTED value rather than printed
for a human to read.

---

## 3. What was deliberately not done

* **The ~40 display readers of `stock_order_status` are not moved** (`GAP-1008`, raised by the
  independent tenancy review). Both of `Cart`'s builders, `CartController`, ~30 sites in
  `Api\ApiController` and `ProductController` still compare against the literal, so a NULL-choice
  product is shown as available and the checkout now refuses it — and `Cart:1104` /
  `ApiController:2221` still let a shopper raise its quantity past stock. Those readers decide what a
  shopper SEES, which is a Phase 03 storefront change, and most of the divergence disappears on its
  own if the owner rules `GAP-1006` the other way. Sequence: `GAP-1006` first.
* **The inspection switch can stick ON** (`GAP-1009`, same review). `RefundPolicy::allows()` reads
  per store with the highest id winning; the Refund tab writes one row per USER. The shape is
  pre-existing and shared with the other three toggles; what `J40` changed is that this is the first
  value in that table that withholds inventory. The remedy is the writer's and changes the other
  three toggles too.
* ~~**No merchant UI for the exchange** (`GAP-1003`).~~ **CLOSED 2026-12-05.** This read: *"The
  operation is reachable and returns its figures; a replacement-product picker and a quoted-price
  field is a Phase 02 UI slice ... and shipping a half-designed money input on a delivered order is
  worse than shipping none. Its shape also depends on the owner question in §4."* The picker, the
  quoted-price field and the units field now exist on the refund-details screen; a merchant sees an
  exchange on the order itself, and a shopper sees it on their returns list.
  **THE "ITS SHAPE DEPENDS ON THE OWNER QUESTION" CLAUSE WAS NOT DISCHARGED, IT WAS OVERTAKEN** —
  see the two `Blocks:` corrections below, which are the consequence and are the thing an owner
  needs to read.
* **No requirement-status promotion.** `P04-P1-05`'s status label is untouched. The traceability
  document's status totals, its headline, its per-phase table and `CLAUDE.md` §4's figures are
  asserted against each other by `MasterPlanTraceabilityCountsTest`, so a promotion moves four
  documents at once and is the integrator's reconciliation to make and re-derive once. The rows that
  are now promotable, and why, are named in the lane's handover report.
* **No new `RET-00x` requirement rows** in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, for the same
  reason: adding recovered requirements moves the asserted recovered-requirement totals.
* **The inspection policy is per STORE**, not per product or per return reason. A merchant cannot
  require inspection only for damaged-on-arrival returns.
* **No exchange settlement is ever marked collected by this code.** There is no code path that writes
  `settled` for the collect direction — see §4.

---

## 4. The owner questions this lane raises: `J330`, `J331`, `J332`, `J334`

**None of the three is written into `docs/development/OWNER-DECISION-PACKAGE.md` by this lane**, and
none is cited by id in `MASTER-PLAN-GAP-REGISTER.md` either: any `` `J<n>` `` in that register is an escalation by
default and `OwnerDecisionPackageIntegrityTest` requires a matching heading in the package, which
moving would also move counters a second gate asserts. The integrator moves the heading and
re-derives those figures once.

### `J334` — may a merchant delete its own refund records, and under what retention rule? · RULED 2026-12-03

> **RULED 2026-12-03: option D approved, with option A as the immediate floor — and IMPLEMENTED the
> same day.** Deletion of a financial refund record is prohibited for merchants, staff **and** the
> platform operator, with no operator exemption; the original record and its settlement history are
> preserved; and a restricted, audited correction path annotates through explicit compensating events
> rather than deleting evidence. Nothing that hides a record from the duplicate-payment check was
> introduced, which the ruling forbids by name. **The retention PERIOD remains the owner's and no
> default was taken.** Implementation, evidence and the mutation run:
> `docs/development/phase-4/PHASE-04-J334-REFUND-RECORD-PROTECTION.md`; the ruling's own text is
> `docs/development/OWNER-RULINGS-2026-12-03.md` §5. **Gate: a mandatory independent financial AND
> security review — not held.**
>
> The question is left below as this lane asked it. Two of its three reasons for escalating were
> answered by the ruling — the shipped-surface change, and the operator being refused with no
> correction path — and the third, the retention rule, is still open, which is why the ruling says to
> complete the prohibition without waiting for it.

**Raised 2026-12-02 by the second independent review; measured as `GAP-1229`.** This lane did not
land the remedy, because it is a behaviour change on a shipped surface and a retention question, both
of which `CLAUDE.md` §2 reserves.

**THE MEASUREMENT, so the question is not asked in the abstract.**
`tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php`, 0 unexpected readings:

* `App\Http\Middleware\BulkDeleteTenantGuard` maps `'order-refunds' => App\Models\OrderRefund`, and
  `order-refunds` is in **none** of `FINANCIAL_RECORDS` (which holds `'plan-order'` and nothing else),
  `PLATFORM_GLOBAL`, `PERMISSIONS` (26 entries) or `CUSTOMER_KEYED`.
* **Reachability needs two rows and neither is a permission.** `POST bulk-delete` does not exist with
  `add_on_managers` empty, and `BulkDelete` is not in `PackageServiceProvider`'s `$staticAddons`; one
  row makes the module loadable — and `loadDynamicAddons()` has no `is_enable` predicate, so a
  **disabled** row still registers the route — while a `userActiveModule` row for the owner carries it
  past the module's own `['auth','web','PlanModuleCheck:BulkDelete']`.
* **Driven:** a merchant holding neither `Manage Order Refund Request` nor any `Delete *` name, two
  tenants, HTTP **200**, the guard narrowed `ids` to the caller's own row, and the caller's own
  `Refunded` row is **gone**. The other tenant's is intact.
* **The tenancy half is closed twice** — the guard's narrowing, and `OrderRefund` IS in
  `scoped_models`, so even the vendored unpredicated `whereIn('id', …)->delete()` carries a `store_id`
  predicate. **What is open is authorization**, and `order-refunds` is the only merchant-data type on
  this door that asks for nothing.
* **What it re-opens:** the storefront creator's raw `exists()` on `order_id` answers **false**
  afterwards, so a new `Processing` row may be created, approved and paid — while
  `store_order_financials.paid_amount` survives at **280.00**, because `OrderEntitlementReversal`
  preserves it by design (`P4-F124`). The ceiling has not shrunk.

**THE QUESTION.** Adding `'order-refunds'` to `FINANCIAL_RECORDS` is one line and is the same family
as the owner's 2026-11-11 instruction that put `'plan-order'` there — *"treat financial-record
deletion as prohibited pending an approved retention and correction policy"*. A refund record is a
record of money paid out, so on the plain words of that instruction it belongs there. **Three things
make it the owner's and not a lane's:**

1. it **removes a working screen's function** for every merchant with `BulkDelete` active;
2. that list is checked **ahead of the operator bypass**, deliberately, so it refuses the platform
   operator too — and there is then **no correction path** for a refund row created in error;
3. it is a retention rule, and the 2026-11-11 instruction made the prohibition explicitly *pending a
   policy* rather than permanent.

**A SMALLER ALTERNATIVE, NAMED AND NOT RECOMMENDED AS A SUBSTITUTE.** Adding
`'order-refunds' => 'Manage Order Refund Request'` to `PERMISSIONS` would make the door ask the
permission its own single-record siblings ask — strictly smaller, squarely within the existing
pattern, and it leaves the screen working. It is weaker where it matters: that permission is held by
the role every merchant owner has, so it narrows **staff** and not the owner, and the owner is the
party the record is evidence against. It is worth landing **as well** if the first is refused, not
instead of it if the first is granted.

**INDEPENDENT OF THE ANSWER, `GAP-1227`(2) STILL STANDS.** `order_refunds` carries no unique index on
`order_id`, so the storefront's creation guard is a TOCTOU whoever may delete — a persistent
migration on a live table, and the owner's.

**ONE CORRECTION TO `GAP-1227`(1), which registered the deletion path but not this.** Its disposition
says containment *"is not an edit here"* because the module is vendored. That is wrong about WHERE:
the containment point is the **first-party host middleware**, so either remedy above is a host edit
and no `packages/workdo/` change is implied.

### `J331` — the legacy NULL backorder rows: does the strict reader apply to them, or does the backfill run first?

**This is `J74`'s own part 2, which the ruling left open, and this lane's change decides it by
default unless the owner says otherwise.** The `J74` entry of `OWNER-DECISION-PACKAGE.md` put it in
these words: *"The existing NULL rows — a behaviour change for any live product currently relying on
the permissive default, or a persistent backfill migration. **Both are yours.**"*

**What ships, stated plainly, because it is a live behaviour change in a shipped flow.** Two shipped
checkout surfaces — the storefront's own `POST {slug}/process-order` pre-flight and the WhatsApp
order path, which share `PaymentController::assertStockAvailable()` — **now refuse a product with no
recorded backorder choice when it is at or below its stock**, where they previously sold it. The
backfill that would make those rows explicit is deliberately **unapplied**
(`database/migrations/_j74_pending/`), so **the refusal lands on live rows.**

Set beside the ruling's last sentence — *"Do not silently reinterpret existing production records"* —
that is the question. The change is not silent: it is measured shape by shape, the two pins that
encoded the old behaviour were **inverted rather than weakened** (old text quoted verbatim, the
ruling cited, `allow` and `notify_customer` still asserted orderable), and this entry exists. But
whether a documented reinterpretation satisfies a ruling that also asks for *"a safe migration or
compatibility policy"* is the owner's reading, not engineering's.

**The population cannot be sized from here.** No production access, and a dev-fixture count would be
a number about the fixture. What IS measured: every first-party writer now stores an explicit word,
so NULL arises only from legacy rows and from `packages/workdo/AuctionProductController`'s five
unfixable sites; and the shipped web create form has always posted `not_allow` checked, so rows
created by clicking were never in this population.

| | option | what it costs |
|---|---|---|
| **A** | **The strict reader applies to legacy rows** (what ships). | Any product whose backorder choice was never recorded stops selling below stock in two shipped flows. For a merchant who was relying on the permissive default, that is lost revenue they did not ask for. It is also exactly what `INV-004` asks for, and the refusal is the safe direction for stock. |
| **B** | **Run the backfill first, then the strict reader applies to explicit rows only.** | Needs the migration authorised and a production read; after it every row says `not_allow` and the behaviour is identical to A — so this is A with the record made honest first, at the cost of rewriting stored merchant choices. |
| **C** | **The absent value keeps its old permissive meaning; the strict default applies forward only.** | No live behaviour changes. But nothing can tell a legacy NULL from a new one, so the only honest implementation is a dated or configured cutoff, and `INV-004`'s *«افتراضياً»* stays unsatisfied for the existing catalogue indefinitely. |

**Engineering's recommendation is B**, because it is the only one that leaves no row whose stored
value disagrees with how the platform reads it — and the ruling asked for the migration to be
*prepared*, which it is. **A is what ships because B needs an authorisation this lane does not
have**, and C would require inventing a cutoff. `Blocks: NOTHING` on this branch, which is not
authorised to merge or release; it blocks the production posture.

### `J332` — the exchange and the refund door differ by the delivery charge, and the divergence is `J1`'s

**Measured by the independent financial review, both figures, on one order.** Single-line order,
goods 200.00 / delivery 20.00 / tax 10.00, paid 230.00:

* the **exchange** credits **230.00** — the engine reads a wholly-returned order and includes
  delivery and tax, which is `J39`'s ruling working as intended;
* the **refund door's** maximum for the same goods is **210.00**, because
  `RefundPolicy::allows(SHIPPING_DEDUCT, …)` measures **false** — nothing seeds
  `order_refund_settings`, so that is **every store on the platform** — and under `J1` the door
  *refuses with 422* a request that asks for the shipping while the policy is off.

So the two doors pay a different amount for the same returned goods, by exactly the delivery charge,
and the exchange additionally funds the **second** delivery out of the same credit while consulting
no policy at all.

**Neither figure is wrong on its own terms.** `J39` put the tax and shipping of a wholly-returned
order inside the ceiling; `J1` said the merchant's disclosed deduct-shipping policy must be honoured
*"where applicable"*. Whether an exchange is a place that policy applies is a reading of `J1`, and
making the exchange honour it would change a credit by 20.00 on every single-line exchange at every
store — a money-policy change this project reserves to the owner even as a tightening (`GAP-398`'s
disposition on the same engine).

| | option | what it costs |
|---|---|---|
| **A** | The exchange ignores the policy (what ships). | A customer exchanging a whole single-line order is credited 20.00 more than the same customer refunding it. The merchant also pays the outbound delivery on the replacement out of that credit. |
| **B** | The exchange consults `SHIPPING_DEDUCT` like the refund door. | The two doors agree. Every single-line exchange credits 20.00 less than today at every store, since the policy is off everywhere. |

**Engineering recommends B on consistency grounds and does not take it**, because it reduces a
customer credit platform-wide.

> **`Blocks:` CORRECTED 2026-12-05 — THIS NOW BLOCKS SOMETHING SHIPPING.** The line read
> *"`Blocks: NOTHING shipping` — no screen exposes the exchange yet (`GAP-1003`)"*. That premise is
> retired: the merchant control shipped on 2026-12-05 and the shopper can read the figures on their
> own returns list, so option A's 20.00-per-exchange divergence from the refund door is a **released
> money behaviour** rather than a dormant one. Nothing was changed in either direction — the
> divergence is exactly as it was — but the deferral no longer rests on the ground it was granted
> on, and `CLAUDE.md` §2 reserves material changes to prices and business rules to the owner while
> §4.1 requires a deferral to rest on an actual owner decision. **Carried to the owner as live.**

### `J330` — may an exchange be recorded while no approved rail can settle its difference?

**The measurement.** `J41` says *"Any difference must be collected or refunded through approved
financial rails"* and *"No fabricated settlement"*. Measured over `app/`:

* **Money owed TO the customer** (the replacement costs less) goes through `RefundDriverRegistry`,
  which is **empty**, for the measurement in its own docblock: of the ten gateways whose refund
  contract is in this repository none records a provider capture reference, and of the three that
  record one none has a refund contract here. So the exchange records the registry's own cause for
  that gateway and no settlement reference. The rail itself is real and tested — a driver registered
  through the registry's seam settles on the provider's confirmation and reports `awaiting` on a mere
  acceptance — so the day a driver lands, exchanges use it with no edit.
* **Money owed TO the merchant** (the replacement costs more) has **no platform rail at all.** The
  two nearest things are not it: the `PartialPayments` module's `pending_payment` is a **vendored**
  table driven by the shopper at a checkout, and `cod_collection_events` records cash a courier
  **already took** rather than requesting any.

So for the common case — a customer swapping up — the ruling's two sentences point in different
directions: the difference *must* go through an approved rail, and there is none, and nothing may be
fabricated.

**The options.**

| | option | what it costs |
|---|---|---|
| **A** | **Record the exchange with the difference marked due and the absent rail named** (what ships today). | An exchange can exist whose money the platform has not collected and does not track to settlement. The merchant collects by whatever means they have — cash at the counter, a separate invoice — and the platform's record says plainly that it did not settle it. |
| **B** | **Refuse any exchange whose difference no rail can settle.** | Exchanges become unusable on this platform today for every uneven swap, in both directions, because neither rail exists. Even swaps would still work. This removes a capability the ruling asked for. |
| **C** | Build a collection rail: a first-party "amount owed on a delivered order" record a shopper can pay through the existing checkout. | Real work, a new money path, and a new shopper-facing flow — and it is a product decision about whether merchants may bill a customer after delivery at all. |

**Engineering recommends A**, which is what ships: it removes no capability, fabricates nothing, and
the record is explicit about what the platform did and did not do. **It is not engineering's to
choose**, because the question is whether a merchant may record a commercial obligation the platform
cannot collect — a business rule about what a customer owes. The owner's standing instruction is
explicit that an engineering recommendation of "none" is not a permanent deferral, so this is raised
as a question with options rather than settled by the code that happens to be written.

> **`Blocks:` CORRECTED 2026-12-05 — THIS NOW BLOCKS SOMETHING SHIPPING, AND IT IS THE MORE
> SERIOUS OF THE TWO.** The line read *"`Blocks: NOTHING SHIPPING.` Option A is live behind the new
> door and no screen exposes it yet (`GAP-1003`), so answering this changes a state constant and the
> UI slice's shape, not a released behaviour."* All three clauses are now false. The concrete path:
> a merchant quotes a replacement above the credit, the row stores
> `direction = collect_from_customer`, `settlement_state = collection_due`,
> `settlement_rail = no_platform_rail_can_request_a_further_payment`, and the shopper is then told
> in their own account — **"You owe the difference"**, with the figure. That is an obligation this
> platform has, by its own record, **no rail at all** to collect, stated to a customer with no
> acceptance step. Engineering did not settle it and must not. **Carried to the owner as live.**
>
> If the owner cannot be reached before this merges, the one limb that could be withheld without
> removing any merchant capability is the shopper-facing `collect_from_customer` sentence; the
> merchant-side record and the figures would be unaffected. That is an option for the owner, not a
> decision taken here.

#### `J330` IS ANSWERED. THE OWNER RULED **OPTION C** ON 2026-12-05, AND IT IS BUILT.

The ruling, verbatim:

> "Approve option C as the product completion target. Build the actual collection rail for
> legitimate exchanges where the customer owes a difference. Do not indefinitely defer this original
> functionality. Use the existing approved payment architecture. Provide an explicit payment request
> and customer acceptance flow. Bind the amount, currency, exchange, original order, merchant and
> customer. Verify authoritative payment confirmation. Prevent duplicate collection and cross-tenant
> payment attribution. Until the difference is genuinely settled, display an honest pending-payment
> state. Do not treat an obligation as collected merely because it was recorded. Do not perform
> irreversible fulfilment or financial effects that depend on unpaid settlement. Preserve valid
> refund-difference workflows when the merchant owes the customer. Mandatory independent financial
> and security review."

**This SUPERSEDES the option-A ruling of 2026-12-03 (`OWNER-RULINGS-2026-12-03.md` §10) and relaxes
none of its clauses** — every one survives inside option C: nothing is fabricated, the record still
says plainly what the platform has and has not collected, and the absent-rail state is still what an
un-migrated environment reports.

**Everything above this subsection is kept as the measurement that produced the question**, including
*"Engineering recommends A"* and *"Carried to the owner as live"*. Both were true when written; the
second is now discharged. The recommendation is not deleted, because an answered question whose
reasoning has been erased cannot be audited — the hazard `CLAUDE.md` records is a document that
contradicts the code, not one that says when it was overtaken.

**What exists now.** The option-A row above reads *"what ships today"*; what ships now is:

| | |
|---|---|
| the record | `exchange_payment_requests`, created by `2026_12_05_000400_create_exchange_payment_requests_table`. It binds `store_id`, `order_exchange_id`, `original_order_id`, `customer_id`, `amount`, `currency_code`, the requesting user, the state, each timestamp, and the provider's own reference once confirmed. **Production execution of the migration is NOT authorised**, and the whole rail is gated on the table's existence (`ExchangeDifferenceCollection::mechanismIsAvailable()`), exactly as `CodCollectionService::isAvailable()` gates its own. |
| the rail | `App\Services\ExchangeDifferenceCollection` — request, accept or decline, confirm, withdraw. No Eloquent model, for the three reasons `OrderExchange`'s own "NO ELOQUENT MODEL" section gives. |
| what `settled` requires | a provider reference, BY CONSTRUCTION. `App\Services\Payments\Collections\ExchangeCollectionOutcome::settled()` throws without one, the way `RefundOutcome` does, and `OrderExchange::settleCollectionFrom()` is the only path to `settlement_state = settled` in the collect direction. Confirmation comes from `PaymentVerificationService` / `PaymentVerificationResult`; the capture is checked against `order_gateway_references`. |
| duplicate collection | a UNIQUE key on `blocking_exchange_id`, which holds the exchange id while a request is live or paid and is NULL once it is refused. One live-or-paid request per exchange at the ENGINE, with re-quoting after a refusal still possible. |
| cross-tenant attribution | a UNIQUE key on `provider_reference` **platform-wide**, not per store — a `(store_id, provider_reference)` key would admit store B settling with store A's capture — plus a table-wide read of `order_gateway_references` that catches the FIRST use of a foreign capture, which the index cannot. |
| the honest pending state | the shopper's returns screen (`front_end/sections/order_return_list`) now offers the payment and then says *"Awaiting your payment"* until a provider confirms; the merchant's exchange record and refund detail mirror it. The **"You owe the difference."** sentence is KEPT — it is true — and the actionable next step is beside it rather than instead of it. |
| no irreversible effect while unpaid | the only pre-existing effect is a reversible stock RESERVATION by `ProductStockService` before the insert; **nothing in `app/` fulfils an exchange replacement at all**, so the deliverable is a read-only gate, `replacementMayBeReleased()`, plus a merchant-facing hold warning. With no table it answers YES — an un-migrated environment is inert, not locked. |
| the refund direction | `settleRefundDifference()` is **unchanged**, and `tests/Feature/Commerce/Refund*` (349 tests, 8,617 assertions) plus the six existing exchange files (129 tests, 886 assertions) are green on the branch. |

**The one sub-choice that was commercially undefined, and the conservative half taken:** there is
**no merchant cash self-attestation door**. A merchant who takes the difference in cash cannot mark
it settled, because `D-29.4` says a merchant's statement alone is not payment proof and the ruling
says *"verify authoritative payment confirmation"*. Opening that door is an owner decision.

**Evidence:** `tests/Feature/Commerce/J330ExchangeDifferenceCollectionTest` (28 tests),
`tests/Feature/Commerce/J330ExchangeCollectionDoorTest` (12),
`tests/Unit/Database/ExchangePaymentRequestSchemaTest` (5), and
`tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php` — **42 checks,
0 failed on 10.11.14-MariaDB**, registered on the roster in `run-mysql-verifications.sh`. The
ruling's *"mandatory independent financial and security review"* is OWNER-ARRANGED and is **not
discharged by any of that**.

**ONE DEFECT IN THIS RAIL'S OWN MERCHANT SCREEN, FOUND AND CLOSED 2026-12-05 BY A CENSUS AND NOT BY
A TEST OF THE RAIL.** `OrderActionPermissionCensusTest::test_the_census_covers_every_order_route`
reported `POST order-exchange-collection` as a route nothing asserted was both REFUSED and HIDDEN.
The refusal half was covered; **the hidden half was genuinely absent, and so was the control's
gate** — the request and withdraw forms in `order/partials/exchange-record.blade.php` carried no
permission condition at all. The order detail screen is admitted on `Show Order`
(`OrderController::mayUseOrderScreen()`, and `OrderDocumentAccessGuard::PERMISSION` over HTTP) while
the door authorises `OrderPolicy::updateStatus` — `Manage Order` — so order-desk staff who may read
an order and may not change its commercial state were offered a button whose only possible answer
was an `AuthorizationException`. **The same divergence is what `ExchangeControlRendersTest` already
existed for at the exchange-RECORDING panel on the refund-details screen**, which is why the gap is
worth recording rather than quietly patching: the lesson did not transfer to the next control, on
the next screen.

Both forms are now gated on `$ssExchangeMayCollect`, computed in `OrderController::order_view()`
from `Gate::allows('updateStatus', $order)` — the door's own ability, asked of the order row the
screen is already showing. **It changes no enforcement**: `order_exchange_collection()` authorises
the same gate again, so this is an affordance and never the check. The collection **state** stays
readable to anyone who may read the order; what is withheld is the action.
`tests/Feature/Merchant/ExchangeCollectionControlVisibilityTest` asserts the refusal for both forms,
a same-fixture positive control for the owning merchant, and that the state is still printed — and
the gate was reverted once to confirm all of it goes red (2 failed) rather than passing for the
wrong reason.

---

## 5. Evidence

| what | run |
|---|---|
| `tests/Unit/Commerce/J74ReaderSideOversellGuardTest` | 10 passed, 29 assertions |
| `tests/Feature/Commerce/J74LegacyBackorderNullMeasurementTest` | 8 passed, 39 assertions |
| `tests/Feature/Commerce/J40RestockEligibilityTest` | 13 passed, 57 assertions |
| `tests/Feature/Commerce/J41OrderExchangeTest` | 28 passed, 142 assertions |
| `tests/Feature/Commerce/J41OrderExchangeDoorTest` | 6 passed, 54 assertions |
| `tests/Feature/Commerce` (whole directory, the J74 blast radius) | 2202 passed, 30337 assertions, 0 failed |
| `tests/Feature/Tenancy` | 502 passed, 2393 assertions |
| `tests/Unit/Governance` | 141 passed, 1632 assertions |
| `tests/Feature/Journeys` | 35 passed, 1284 assertions |

**Mutation results, after the fixes were reverted and confirmed red — fifteen mutants, fourteen caught and one recorded as surviving:**

| mutant | caught by |
|---|---|
| `mustNotOversell()` back to the one-word comparison | `J74LegacyBackorderNullMeasurementTest`, 3 cases |
| the `not_received` verdict removed from the map | `J40RestockEligibilityTest`, 1 case |
| the inspection policy consult removed | `J40RestockEligibilityTest`, 3 cases |
| the exchange credit priced off the line rather than the engine | `J41OrderExchangeTest`, **1 case — the unpaid-COD one, and only that one** |
| the exchange also restocking the returned line | `J41OrderExchangeTest`, 1 case |
| `settled` written on any non-rejected provider answer | `J41OrderExchangeTest`, 1 case |
| the replacement's store predicate removed | `J41OrderExchangeTest`, 1 case |
| a write to the original order's `delivered_status` | `J41OrderExchangeTest`, 1 case |
| a catalogue-price fallback for an absent quote | `J41OrderExchangeTest`, 1 case |
| the refund sum dropped from the committed-credit bound | `J41OrderExchangeTest`, 1 case |
| every refund row counted regardless of state | `J41OrderExchangeTest`, 1 case |
| the store predicate dropped from the refund read | `J41OrderExchangeTest`, 1 case |
| the refund attribution filter removed | `J41OrderExchangeTest`, 1 case |
| an unattributable refund ignored | `J41OrderExchangeTest`, 1 case |
| the per-row floor on `refund_amount` removed | **NOTHING — recorded as surviving, see above** |

**The fourth is the one worth reading.** On the paid fixture the line's value and the engine's figure
are both 200.00, so every other money assertion in that file passes for a line-priced
implementation. It is caught only by the fixture where the two readings **disagree** — a delivered
unpaid COD order, where the line is 200.00 and the entitlement is 0.00. That is CLAUDE.md's *"the
test cannot tell the two readings apart"* arriving on a money path.

**One defect was found in this lane's own fix by its own test.** `OrderExchange::lineOnlyView()`
first copied five named columns of the order, and the entitlement engine also reads `payment_status`
— whose accessor is a **static method** on `Order`, so an unset attribute of that name is resolved as
a relationship and throws. The throw was the lucky outcome: any other missed column would have read
NULL and silently changed the credit. A list of "columns I thought of" handed to a money engine is
the dangerous-spellings shape, and the whole attribute bag is copied now.
