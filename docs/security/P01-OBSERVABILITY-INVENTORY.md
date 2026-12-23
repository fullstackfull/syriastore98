# P01 — security and financial observability: what is logged, where it goes, and who sees it

> **Each row below is keyed on its FILE and its MESSAGE — not on a line number (2026-12-01).**
> The old `file:line` keys drifted whenever anything above a logged line was edited, and
> `(file, message)` is what the repair tool already used to identify a row in order to re-point
> it: the message was always the stable half. So an edit above a logged line now changes nothing
> here, and the message column is part of what
> `tests/Feature/Security/SecurityLogInventoryTest` compares — under the old key a message could
> be rewritten in the code or in this table and neither direction noticed.
>
> A file holding several identical messages disambiguates them by order, `(n of m)`.
>
> What still needs a person is a log line being **added or deleted**, because a new row needs a
> stated destination and reader. To regenerate the key cells:
> `python3 docs/development/phase-1/tools/resync-observability-inventory.py --write`.
> It refuses to write when a line was added or deleted rather than moved.
>
> **To find a row's code**, open the file and search the message. There is deliberately no line
> number: a pointer that is wrong is worse than a pointer that is absent, because it sends a
> reader to the wrong place to verify a correct statement and they conclude the statement is
> wrong. Measured across this repository on 2026-12-01: 1,364 hard-stale line citations in
> `docs/`, and in the worst single census 12 of 13 citations were stale while every claim they
> carried was still true.

**P1-PLT-05.** Phase 01 added a large number of refusal and anomaly log lines across the order,
payment, refund, stock and tenancy paths. Each was added with its own package and justified there.
Nobody had ever asked the next question: **when one of them fires in production, where does it
land and who reads it?**

This document answers that, and every claim in it was executed rather than read off a config file.
Three things follow, and the third is the one that matters most.

---

## 1. The inventory

`tests/Feature/Security/SecurityLogInventoryTest.php` regenerates the census below from `app/` and
fails if this document and the source disagree in **either** direction — a line added to `app/` and
not listed here, or a line listed here that no longer exists. So this is a ratchet, not a snapshot
that silently rots.

The two headings below carry their own row counts, and they **are** asserted --
`SecurityLogInventoryTest::test_each_level_heading_states_the_number_of_rows_beneath_it` counts the
rows under each heading and fails on a disagreement. This paragraph said they were not, which was
true when it was written and stopped being true when that test was added; both figures had drifted
by then (the headings said 37 and 263 against 36 and 270 actual rows), which is what prompted it.
Re-derive a heading from the rows rather than adjusting it by the difference: adjusting is how it
drifted.

**THE CENSUS READS `app/` AND NOTHING ELSE, and one load-bearing warning therefore lives outside
it.** `routes/web.php`'s `zid/events` closure logs a warning when `application.uninstall` appears in
a webhook body but NOT in the resolved event name. That line is the entire reason P1-SEC-41 could be
fixed fail-safe rather than escalated untouched: not unlinking a merchant is visible and reversible
*because of it*. It is named here rather than added as a row, because a row would put the documented
count one above the source count the ratchet measures and fail the test for the opposite reason. It
is not unasserted, though -- `ZidWebhookSecretTest` pins it through the logger's own `MessageLogged`
event. If a second security warning is ever added under `routes/`, widening the scan is a better
answer than a second paragraph here.

Only `critical` and `warning` are enumerated. They are the levels Phase 01 used for *a control
fired* or *something happened that a human should look at*. `error` (95 call sites) is almost
entirely pre-existing third-party-integration failure reporting, `info` (22) and `debug` (1) are
diagnostics; none of them is a security signal and enumerating them would bury the ones that are.


### `critical` — 41 lines
> **[2026-11-01] THIS COUNT WAS STALE, AND NOT BY THIS CHANGE'S DOING.** It read **21** against a
> table of **28** rows before F241 and F263 added two more; the `warning` heading read **166**
> against **174**. The rows themselves were right — `SecurityLogInventoryTest` asserts the table
> against `app/` in both directions and has been green — so what drifted was a number in prose that
> nothing checked, while the thing that matters was ratcheted. Recorded rather than quietly
> corrected, because "the heading is stale and the table is not" is the shape of drift to expect in
> this file, and the next reader should know which half to trust. Measured now: 30 + 179 = **209**,
> which is what the resync tool reports as the source total.

| line | message |
|---|---|
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | Insufficient stock on an order path that cannot refuse; order kept, stock oversold |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | Stock compensation could not determine whether the order row survived; assuming it did and leaving the stock consumed. |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | Stock compensation failed: inventory was consumed and could not be returned. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return gave up after the capture was classified: |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: the basket names a product or variant row that no longer exists. |
| `app/Http/Controllers/KhaltiPaymnetController.php` | Khalti order written for RECONCILIATION: the gateway could not be asked whether money moved |
| `app/Http/Controllers/OrderRefundController.php` | A refund the gateway has paid could not be recorded; the order still shows it as open |
| `app/Http/Controllers/PaymentCallbackController.php` | Paytm plan callback: the payment is verified but could not be settled. Nothing was activated and this needs a human. |
| `app/Http/Controllers/PaymentController.php` | Paymera trigger verified the payment but wrote no order; the capture is unreconciled |
| `app/Http/Controllers/PaymentController.php` (1 of 2) | Paymera write threw and a committed order cannot be ruled out; the claim is kept so no replay can write a second order |
| `app/Http/Controllers/PaymentController.php` (1 of 2) | Order write failed before the transaction opened; stock decrements were given back |
| `app/Http/Controllers/PaymentController.php` (1 of 2) | Order write failed and was rolled back; stock decrements were given back |
| `app/Http/Controllers/PaymentController.php` | Paymera status poll ABANDONED: no API credential is configured |
| `app/Http/Controllers/PaymentController.php` | Paymera callback REJECTED: the payment status could not be established |
| `app/Http/Controllers/PaymentController.php` (2 of 2) | Order write failed before the transaction opened; stock decrements were given back |
| `app/Http/Controllers/PaymentController.php` (2 of 2) | Order write failed and was rolled back; stock decrements were given back |
| `app/Http/Controllers/PaymentController.php` | Paymera payment verified but no order was written; the capture is unreconciled |
| `app/Http/Controllers/PaymentController.php` (2 of 2) | Paymera write threw and a committed order cannot be ruled out; the claim is kept so no replay can write a second order |
| `app/Http/Controllers/PaymentController.php` | Paymera callback REJECTED: inbound signature not verified |
| `app/Http/Controllers/PaymentController.php` | Paymera callback REJECTED: captured amount not verified |
| `app/Http/Controllers/PosController.php` | POS sale failed after stock may have moved; the claim was released so the till can retry |
| `app/Observers/OrderObserver.php` | Order financial record was not written; the wallet credit for this order is lost. |
| `app/Providers/PackageServiceProvider.php` | addon loader: the dynamic add-on pass failed, so some modules are not loaded |
| `app/Providers/PackageServiceProvider.php` | addon loader: a module failed to load and its features are absent |
| `app/Services/CodCollectionService.php` | COD collection cannot be recorded: cod_collection_events has no table |
| `app/Services/ExchangeDifferenceCollection.php` | An exchange difference was paid and could not be recorded as settled |
| `app/Services/OrderEntitlementReversal.php` | Entitlement reversal failed; the order was still cancelled or refunded. |
| `app/Services/OrderEntitlementReversal.php` | Entitlement reversal could not find the wallet named by the financial record. |
| `app/Services/OrderExchange.php` | A collected exchange difference could not be recorded on the exchange |
| `app/Services/Payments/Refunds/RefundDriverRegistry.php` | A registered refund driver could not be constructed; the payment type is treated as having none |
| `app/Services/RefundIntegrityService.php` | Refund NOT recorded as settled: the provider settled something other than this refund |
| `app/Services/RefundIntegrityService.php` | Refund entitlement could not read what was paid; the order total stood in |
| `app/Services/RefundIntegrityService.php` | Refund entitlement read the first of several financial records for one order |
| `app/Services/RefundIntegrityService.php` | Refund entitlement ignored the recorded payment: it is in another currency |
| `app/Services/PaymentService.php` | Insufficient stock on an order path that cannot refuse; order kept, stock oversold |
| `app/Services/PaymentService.php` | Order write failed and was rolled back; stock decrements were given back |
| `app/Services/ProductStockService.php` (1 of 2) | Stock decremented below zero on an order path that cannot refuse |
| `app/Services/ProductStockService.php` (2 of 2) | Stock decremented below zero on an order path that cannot refuse |
| `app/Support/Modules/ModuleTrust.php` | module trust: the review register exists and could not be read, so the package is refused |
| `app/Support/Modules/ModuleTrust.php` | module trust: an upload could not be recorded because the review register is not migrated |
| `app/Support/Modules/ModuleTrust.php` | module trust: an upload could not be recorded, so nothing holds this package back from loading |
### `warning` — 465 lines

> **[2026-12-16, INTEGRATION] 458 -> 460, AND THE WAY IT NEARLY LANDED AT 459 IS THE REASON THIS
> NOTE EXISTS: TWO BRANCHES BUMPED THIS HEADING TO THE SAME VALUE AND GIT MERGED THEM SILENTLY.**
> `8b905e08d` added the *Webhook withheld* row for S39-6 and wrote 458 -> 459. `8c720c8ae` added
> the auction-return refusal row and wrote 458 -> 459 as well. Each was correct on its own branch.
> `git merge-tree` reported **no conflict** -- identical replacements of identical text are not a
> conflict -- so the merge produced a heading of 459 above 460 rows, i.e. a figure that was wrong
> in a merge whose every hunk applied cleanly. `SecurityLogInventoryTest` catches it, which is the
> whole argument for the test: nothing in the diff, the conflict report or either branch's own
> green run could have. **The merging session re-derived the figure from the rows rather than
> adding the two branches' deltas**, as that test's own failure message instructs -- the two
> happen to agree here, and would not if one branch had removed a row. A COUNTER IN A DOCUMENT IS
> SAFE FROM A MERGE ONLY IF SOMETHING RE-COUNTS IT AFTERWARDS.
>
> **[2026-12-07, INTEGRATION, p-h-saas] 445 -> 447, TWO LINES, RE-DERIVED BY THE INSTRUMENT.**
> Lane p-h-saas documented two new `warning` rows (SaaS/operator surfaces). The heading is the
> count of `warning` rows in the table below, which `SecurityLogInventoryTest` names in its own
> failure message (*"the `warning` heading says 445 lines and 447 rows sit under it"*); the rows
> are the measurement and the heading only reports them, so this is 447 and not 445 + a guess.
> (A SEPARATE, PRE-EXISTING gap is tracked at the Feature-characterization milestone and is NOT
> p-h's: fifteen `warning` lines from already-merged lanes — bundle/cart/gateway/shipments/stock —
> are in `app/` on the integration branch but were never added to this inventory; measured on
> `HEAD` before this merge, so `SecurityLogInventoryTest`'s source-completeness limb was already
> red there. The resync tool refuses to invent their destinations, so each needs a hand-written
> entry; that is prior-lane debt, not this lane's.)

> **[2026-12-06, INTEGRATION, FOURTH PASS] 426 -> 431, FIVE LINES, AND THE TWO BRANCHES'
> HEADINGS SAID 426 AND 419.** Lane B's `INV-003` branch is right about its own tree and short
> against the merge; this branch's 426 was right about the tree before the merge and is short
> by the same five. NEITHER number is the merged one, which is the whole reason this heading is
> **RE-DERIVED BY THE INSTRUMENT**: it is `SecurityLogInventoryTest`'s own failure message,
> *"the `warning` heading says 426 lines and 431 rows sit under it"*, and not either lane's
> figure plus a difference. The rows are the measurement; the heading only reports them.

> **[2026-12-06, INTEGRATION, THIRD PASS] 425 -> 426, ONE LINE, AND THE TWO BRANCHES' HEADINGS SAID
> 425 AND 413.** This branch's own paragraph below is right about its own tree (412 -> 413, one
> `INV-002` line) and thirteen short against the merge, for the same reason the second pass records:
> a lane measures its own tree and cannot see the other eleven. The heading is **RE-DERIVED BY THE
> INSTRUMENT**, not by arithmetic -- and the way it was derived is worth stating, because my first
> attempt was a second copy of the counter and it was wrong in both directions. I wrote an ad-hoc
> row counter and it read `critical` 41 and `warning` 483 against a real 40 and 426, because it
> counted every table row in the section rather than the rows whose first cell is a backticked
> `app/` path, which is the rule `SecurityLogInventoryTest` itself applies. **A second copy of an
> instrument is the same hazard as a second copy of a figure.** So the number here is the one the
> test's own failure message states, read by putting the previous head's figure in the heading and
> letting the test name the difference.

> **[2026-12-06, INTEGRATION, SECOND PASS] THE HEADING ENDED AT 425, NOT AT ANY LANE'S FIGURE —
> FOUR LANES, ELEVEN LINES, AND THREE OF THEM ARRIVED UNDOCUMENTED.** The paragraph above records 412 -> 414 from two
> lanes that both honestly said 412. A third lane then took the heading to 416 **without adding
> a provenance paragraph for its two lines**, which is the one thing this document asks of a
> change; its rows are in the table and their destination and reader are not written down, so
> whoever owns those two lines should add them. A fourth lane's two `CHAN-004` lines are
> described in the paragraph below. **AND I COMPOUNDED IT: the lane-G merge was committed with
> this file's conflict markers still in it and pushed** — the merge resolved the census tests
> and the catalogues and I ran the tenancy and governance gates, neither of which reads this
> document, so nothing said so. Markers are now checked before every integration commit. The
> heading is RE-DERIVED from the rows beneath it, as it was last time and as
> `SecurityLogInventoryTest`'s own failure message prescribes; it is not any lane's figure plus
> a difference. **IT TOOK FOUR RE-DERIVATIONS TO SETTLE — 414, 422, 423, 425 — and two of those
> readings were wrong because of MY edit, not a lane's: I filed two `warning` rows above the
> `warning` heading, which made `critical` read two high, and I very nearly recorded that as a
> drift other lanes had caused. The rows are the measurement; the section a row sits in is part
> of the row.** The three undocumented lines are described in the paragraph below.


> **[2026-12-06, INTEGRATION] 412 -> 414, AND BOTH CONTRIBUTING BRANCHES HONESTLY SAID 412.**
> Two lanes each took 410 -> 412 by TWO DIFFERENT LINES — `INV-002`'s stock-hold pair and
> `ORD-008`'s pick-list pair — so each branch's own paragraph below is right about its own tree
> and two short against the merge. The heading is RE-DERIVED from the rows, not adjusted by the
> difference: `SecurityLogInventoryTest::test_each_level_heading_states_the_number_of_rows_beneath_it`
> counted 414 rows under this heading and its own failure message prescribes re-deriving, which is
> how the figure drifted before. `resync-observability-inventory.py` reports 454 source lines and
> 454 documented across all levels, 0 re-keyed, so no row needed a new destination or reader.
> **THE RULE FOR THE NEXT MERGE: two branches that agree on a figure can still both be wrong about
> the merged tree — count the rows.**

> **[2026-12-06, LATER THE SAME DAY] 412 -> 413. ONE LINE, FROM THE SAME `INV-002` SLICE AFTER THE
> COORDINATOR RULED THAT A HOLD BINDS.** `ProductStockService::classifyRefusal()`'s *"INV-002: stock
> decrement refused because the units are held for other orders"*. **IT IS A NEW FACT AND NOT A
> RE-WORDING, AND THAT IS WHY THE TWO PRE-EXISTING REFUSAL LINES BESIDE IT WERE LEFT BYTE FOR
> BYTE:** *"Stock decrement rejected: insufficient stock"* now has a sibling that means something
> different — the units were ON THE SHELF and promised to somebody else — and an operator reading
> the old message about a held refusal would conclude the shop was out of stock and go looking for
> goods that are standing there. The two old messages are rows in this inventory, so re-using either
> would also have been a silent change to a declared line.
> **DESTINATION: the single unrotated `storage/logs/laravel.log`, with no retention and no alerting
> — §2's finding applies to this line exactly as it does to the other 412, and nothing in the
> binding ruling improves it.** **READER: the platform operator, when a merchant reports that a
> shopper was refused a product the shelf still holds** — this line is the only record that
> distinguishes that refusal from an empty shelf, and the merchant's own surface for it is the
> stock-hold screen's *"All of it is promised"* sentence. It carries no customer name, address or
> price: the context is the store id, the product and variant ids, the quantity asked for, the
> recorded column figure and the units held.
> **WHY A `warning` AND NOT AN `info`:** a bound refusal is a sale the shop declined while holding
> the goods, which is a merchant decision working as configured in the common case and a stuck or
> orphaned hold in the case worth looking at — and the two are indistinguishable from the gate.
> Expiry-on-read bounds the damage (a lapsed hold stops binding with no sweep), so this is never a
> permanent block; it is still a declined sale, which `info` would bury.
> **[2026-12-06] 410 -> 412. TWO LINES, FROM `INV-002`, THE STOCK-HOLD LEDGER.** Both are
> `warning`. `StockHolds::place()`'s *"stock hold not recorded: no store"* fires when a hold is
> asked for with no resolvable store, which the service refuses rather than filing under a guessed
> tenant — the same reasoning, and deliberately the same message shape, as
> `StockMovement::record()`'s *"stock movement not recorded: no store"* two rows below it.
> `ProductStockService::releaseConsumedHolds()`'s *"INV-002: a consumed stock hold could not be
> released"* is the one that matters operationally, and it is logged rather than thrown ON PURPOSE:
> the stock decrement it follows has already been applied and committed, so raising there would
> report a sale as failed that really succeeded — the F121/F123 shape this project has been bitten
> by twice. The worst case the line represents is a hold that outlives the sale it was for, which
> makes the free-to-reserve figure PESSIMISTIC and is correctable by the merchant from the
> stock-hold screen; nothing is oversold by it. **DESTINATION: the single unrotated
> `storage/logs/laravel.log`, with no retention and no alerting — §2's finding applies to these two
> exactly as it does to the other 410, and nothing in `INV-002` improves it.** **READER: the
> platform operator, when a merchant reports that the reserved figure on the stock-hold screen does
> not match what they expect** — the second line is the only record of a hold that survived its own
> sale, and the screen's over-committed figure is the surface a merchant sees instead. Neither line
> carries a customer name, an address or a price: the context is the store id, the product and
> variant ids, the holder type and id, and the units.


> **[2026-12-06, INTEGRATION] THREE MORE LINES, FROM THE COUPON-CAP COMPENSATORS, AND THEY ARRIVED
> UNDOCUMENTED — found by `SecurityLogInventoryTest`'s source limb, not by the heading count.**
> `ApiController` — *a cart line could not be restored after a checkout refusal* — and
> `ClaimsCheckoutIntake` — *storefront intake claim could not be released; it will expire on its own*
> — and `CouponRedemptionGuard` — *coupon redemption cap overrun admitted post-capture*.
>
> **WHY THESE THREE EXIST IS THE REASON THEY MATTER.** They are the give-backs added when an
> independent review found that a coupon-cap refusal left stock decremented, the cart row deleted and
> a 120-second intake claim held, because the basket loop runs BEFORE `beginTransaction()` — so
> `rollBack()` read as though it undid those and undid none of them. Each line therefore fires only
> when a COMPENSATION itself fails, which is the one case where the shopper has been refused AND the
> shop has been left inconsistent. The third is different in kind: it records a cap overrun that was
> admitted after the capture, i.e. money already taken against a coupon that should have been
> refused.
>
> **DESTINATION:** the single unrotated `storage/logs/laravel.log`, with no retention and no
> alerting — §2's finding applies to these three exactly as to the others, and nothing in this fix
> improves it. **READER: whoever reconciles a coupon's redemptions against what was charged.** The
> third line is the only record that a cap was exceeded on a captured order, and the
> `coupon:duplicate-redemptions` command is the tool that reads the consequence; the first two are
> what explain a shopper's missing cart line or a shelf that is short. Context is the store id, the
> coupon id, the cart line id and the counts — **no customer name, no address, no card detail.**
>
> **NONE OF THE THREE FIRES IN NORMAL USE**, which is the property that keeps them out of the noise
> floor: a successful refusal gives everything back silently.

> **[2026-12-06] 410 -> 412 with `CHAN-004` / `P04-CH-01` obligation 4, the external-order IMPORT.**
> `ChannelOrderFetcher` — *a channel order fetch got no usable answer* — and `ChannelOrderImporter`
> — *a channel order total disagreed with its own lines*. Both rows are below, and the section
> "The two rows added 2026-12-06" carries their destination and reader. The importer's third line is
> a `Log::error`, which this census does not scan (`LEVELS` is `critical` and `warning`), so it is
> deliberately absent from the count and named in that section anyway.

> **[2026-12-06, INTEGRATION, lane p-d-money] THE TWO BRANCH HEADINGS READ 431 (this branch) and 424 (p-d-money).** Neither is the merged figure: p-d-money adds its own `warning` lines (the `GatewayCredentialWrite` empty-value save, the Xendit plan-rail `GAP-449` lines, and the plan-coupon recorder) that this branch's tree never had, and this branch carries lines p-d-money's did not. The heading below is **RE-DERIVED BY THE INSTRUMENT** — `SecurityLogInventoryTest`'s own `test_each_level_heading_states_the_number_of_rows_beneath_it` failure message — and is not either lane's figure plus a difference.
> **[2026-12-05] 386 -> 390. FOUR LINES, AND ONLY TWO OF THEM WERE NEW — THE OTHER TWO HAD ALREADY
> MERGED AND THIS RATCHET WAS RED ON THE INTEGRATION HEAD.** Measured on `dfc8fc04e`:
> `OrderFulfilment`'s *"Order fulfilment stages could not be read; they read as not started"* and
> `WarehouseInventory`'s *"Warehouse transfer could not be recorded"* were both in `app/` and in
> neither table, so `test_the_observability_inventory_matches_the_source` was already failing before
> the Phase 06 work below touched anything. They are registered here rather than left for whoever
> notices next: both sit beside a sibling line already in this table, so the destination and reader
> are that sibling's, and a REQUIRED gate left red is how an undeclared failure becomes the parked
> baseline `CLAUDE.md` §3 forbids. The lane that merged them is named in the Phase 06 report, not
> accused here — the pattern, not the author, is the finding.
>
> The two that ARE new are `IAM-004`'s, from `App\Support\Audit\CatalogueAudit`. **Destination and
> reader:** the default channel, read by the platform operator, like every other line in this
> section. Both record that the CENTRAL AUDIT TRAIL has a hole, not that a merchant's write failed —
> the write stands either way, deliberately, because the trail is a record and nothing in this
> product refuses a catalogue save because it could not be logged. The first fires when
> `AuditLog::record()` throws; the second when a door hands the seam no subject, which is a coding
> fault at that door rather than a runtime condition and is why it refuses to write a subject-less
> row at all (a mutation proved such a row reads as coverage). Neither message carries an
> apostrophe, for the extractor this file's own tooling uses.
> **[2026-12-03, same day] 375 -> 376. THE INDEPENDENT FINANCIAL REVIEW OF `J49-A` FOUND THE
> RULING'S OWN NAMED REGRESSION STILL REACHABLE**, through the coupon arm: `taxable_base` is
> `goods - coupon` under the tax-on-top identity, so a coupon approaching the goods value drives the
> denominator toward zero and the pro-rata share explodes -- measured, a posted 1.00 settled 21.00 on
> a basis of 0.01. The share is now taken only where the implied rate is possible (`tax <= basis`),
> and this line is what a withheld payout of that cause says. It is deliberately NOT the same line as
> the no-basis one directly above: the basis exists and the order decomposes, so a reader chasing the
> payout is sent to the coupon rather than to the recorded total. Destination and reader are the
> refund family's, below.
> **[2026-12-03] 374 -> 375. ONE LINE, FROM THE OWNER'S `J49-A` RULING (`GAP-398`).** A whole-order
> physical return no longer completes a partial payout with the order's ENTIRE recorded tax; it adds
> only that payout's own pro-rata share, derived from the tax-exclusive basis
> (`order_total - shipping - tax`). Where that basis cannot be derived -- a coupon or a recorded
> total that leaves it at or below zero -- the tax is WITHHELD rather than guessed, and this is the
> line that says so. It is the third member of a family whose other two were already here, and it
> fires on the arm where the service has a shape it understands (`CHARGE_TAX_ON_TOP`) but no
> denominator to apportion by, which is the one a reader would otherwise have to infer from an
> absence. Destination and reader are the refund family's, below.
> **[2026-11-26] 238 -> 259. TWENTY-ONE LINES THIS DOCUMENT'S OWN RATCHET COULD NOT SEE.** Not
> twenty-one new log calls: twenty-one that have been in `app/` all along, invisible because their
> message sits on the line *after* the call while the census matched one line at a time. The ratchet
> is what changed; the section below says why that is the finding.
>
> **[2026-11-25, third pass] 237 -> 238.** One `warning` line on the admin order-status door, for a
> payment status moved on an order that is already cancelled or returned. Its destination and reader
> are in their own section below.
>
> **[2026-11-25, second pass] 235 -> 236.** The independent financial review of #204 found that a
> refunded Paytm capture still reported `TXN_SUCCESS` and would have been settled days later; the
> verifier now refuses any refund-shaped field it cannot read as zero, and says so. Its destination
> and reader are in the same section as the other eighteen.
>
> **[2026-11-25] 218 -> 235, and `critical` 36 -> 37 (#204).** Seventeen `warning` lines and one
> `critical` added by the disabled-application payment boundary and the payment reconciliation
> surface; six existing rows moved and two were deleted because the lines they named are gone. The
> moves were re-pointed by (file, message), and the deletions are real: the callback's
> "the purchaser no longer exists" and "assignPlan refused" lines were replaced by one line that
> covers every way a verified payment fails to settle, because the settlement is now one
> transaction and the two cases are no longer distinguishable from outside it. Destination and
> reader for all eighteen are in their own section below.
>
> **[2026-11-24] 217 -> 218.** One line added by the P06-2B review follow-up
> (`ModuleAvailability could not read the enable flag`, with its destination and reader in its own
> section below). `resync-observability-inventory.py` REFUSED to write it, correctly and for the
> third time: the line is NEW, not moved.

> **[2026-11-21] 216 -> 217.** One line added by ANA-009 (`Metric threshold alert could not be recorded`, with its destination
> and reader in its own section below). `resync-observability-inventory.py` REFUSED to write it, correctly: the line is NEW, not
> moved, and a new row needs a stated destination and reader that only a person can give it.

> **[2026-11-21] 215 -> 216.** One line added by GAP-223(b) (`Report refused: operator has selected no merchant store`, with
> its destination and reader in its own section below). `resync-observability-inventory.py` REFUSED to write it, which is the
> tool working as designed: it re-points rows that MOVED and will not invent a destination for a row that is NEW.

> **[2026-11-19] 212 -> 213.** One line added by P1-SEC-73 (the second row below, `a platform upload was refused`, with its
> destination and reader in its own section, after the P1-SEC-72 one). The tables now hold **36 `critical` and 212 `warning`** --
> 248 -- plus this one.

> **[2026-11-18] 211 -> 212, AND BOTH HEADINGS HAD DRIFTED AGAIN.** One line added by P1-SEC-72 (the first row below, with its
> destination and reader in its own section). Counting the rows for that edit: the tables held **36 `critical` and 211
> `warning`** -- 247, the figure `resync-observability-inventory.py` reports as `source lines` -- while the headings read 31 and
> 204. Both are corrected here. Nothing was wrong with the rows, which the ratchet compares against `app/` one by one; what
> drifted is, once more, the number in prose that nothing asserts.

> **[2026-11-02, second edit] 186 -> 190, and BOTH HEADINGS WERE STALE BEFORE IT.** Measured
> against `app/` with the test's own regex: **27 `critical`, 190 `warning`, 217 total** — which is
> the total `resync-observability-inventory.py` reports. The headings read 30 and 183, so
> `critical` over-counted by three and `warning` under-counted by seven, and they had been wrong
> *before* this change too (186 actual against 183 claimed). Part of the `critical` discrepancy
> is now explained rather than just corrected: the `OtpIntegrationController` refusal row was
> sitting in the `critical` table while the source line is a `Log::warning`. It has been moved
> down here, where the code puts it.
>
> **The headings are not asserted by the ratchet** — the test compares table rows against `app/`
> and never reads a heading — which is exactly why they drift. Recount before trusting one:
> `php` the regex in `SecurityLogInventoryTest::censusFromSource()`, or read
> `resync-observability-inventory.py`'s `source lines` figure.

> **[2026-11-02] 181 -> 183.** Two lines added by the GATE F wave-5 security fixes, both below
> with their own destination. `SecurityLogInventoryTest` is what required this edit rather than
> permitting it: it failed on the two undocumented lines, and
> `resync-observability-inventory.py` **refused** to add them -- by design, because it re-points
> rows that MOVED and will not invent a destination for a row that is NEW. That is the right
> division: the tool can follow code, only a person can say who reads a line.

> **[2026-11-26] 278 -> 282. MARKET-004, the module trust boundary.** Four lines in
> `App\Support\Modules\ModuleTrust`, which is the gate that stops an uploaded package's
> providers being registered before anybody has reviewed it (`GAP-348`). They are the only
> record that a package was refused, or that the register could not be read and the package
> was therefore trusted — so they are the trail for the one failure direction that fails
> OPEN by design. **Re-pointing note:** the same resync moved **21** existing rows whose
> `file:line` keys had drifted when thirteen workstream branches merged. That is the
> instrument working as intended, and it is also the standing argument against a `file:line`
> key: `SecurityLogInventoryTest` diffs by key, so a drifted row reads as an undocumented
> line, while `resync-observability-inventory.py` matches by MESSAGE and can repair it. The
> two disagree about what a row is, which is why the tool refuses to write while any row is
> genuinely missing — it will not paper over a new line by re-pointing an old one.
>
> **[2026-11-26] 272 -> 278. RET-002, the condition of a returned item.** Six lines, and the three
> that say *"withheld a line from sale"* are the ones a reader will want: one per restock door
> (`OrderRefundController::RefundStock()`, `Order::performProductReturn()`,
> `OrderController::restoreReturnedStock()`), each written when a merchant's recorded inspection
> keeps goods off the shelf. They are the only trace of a stock credit that did NOT happen, so
> without them an inventory figure a merchant queries has no explanation.
>
> The other three are `App\Services\ReturnInspection`'s own refusals: a verdict outside the
> vocabulary (REFUSED rather than stored, because the `resellable` column defaults to 0 and a typo
> would otherwise block a line), and the two reads that fail OPEN — the gate blocks nothing when it
> cannot read, which is the opposite direction from `RefundPolicy::allows()` and is why the reason
> has to be readable rather than silent. `ReturnInspection`'s two `error` lines (a verdict that
> could not be written, an attribution that could not be recorded) are not enumerated here: only
> `critical` and `warning` are.

| line | message |
|---|---|
| `app/Console/Commands/ZidProcessEvents.php` | a channel order import was not recorded in the ledger |
| `app/Helper/helper.php` | paid download url not issued |
| `app/Helper/helper.php` | an image upload was refused |
| `app/Http/Controllers/AccountProfileController.php` | A refund request carried attachments to a store that accepts none; nothing was stored |
| `app/Http/Controllers/Api/ApiController.php` (1 of 3) | order: refused, basket holds a non-positive quantity |
| `app/Http/Controllers/Api/ApiController.php` (1 of 2) | coupon: refused an implausible discounted total |
| `app/Http/Controllers/Api/ApiController.php` | ordersave refused: basket names a product this store does not sell |
| `app/Http/Controllers/Api/ApiController.php` (1 of 2) | Storefront order intake refused as a duplicate submission |
| `app/Http/Controllers/Api/ApiController.php` (1 of 2) | Storefront intake claim could not record the order id; a retry inside the window will be refused rather than answered. |
| `app/Http/Controllers/Api/ApiController.php` (1 of 2) | Storefront intake claim could not be released; it will expire on its own. |
| `app/Http/Controllers/Api/ApiController.php` | Coupon refused: the basket could not be priced |
| `app/Http/Controllers/Api/ApiController.php` | Coupon refused: its stored maximum spend is not a usable limit |
| `app/Http/Controllers/Api/ApiController.php` (2 of 3) | order: refused, basket holds a non-positive quantity |
| `app/Http/Controllers/Api/ApiController.php` | place_order refused: basket names a product this store does not sell |
| `app/Http/Controllers/Api/ApiController.php` (2 of 2) | Storefront order intake refused as a duplicate submission |
| `app/Http/Controllers/Api/ApiController.php` (2 of 2) | Storefront intake claim could not record the order id; a retry inside the window will be refused rather than answered. |
| `app/Http/Controllers/Api/ApiController.php` (2 of 2) | Storefront intake claim could not be released; it will expire on its own. |
| `app/Http/Controllers/Api/ApiController.php` | shipping quote refused a cart line naming another store |
| `app/Http/Controllers/Api/ApiController.php` (3 of 3) | order: refused, basket holds a non-positive quantity |
| `app/Http/Controllers/Api/ApiController.php` (2 of 2) | coupon: refused an implausible discounted total |
| `app/Http/Controllers/Api/ApiController.php` | payment_sheet refused: basket names a product this store does not sell |
| `app/Http/Controllers/Api/ApiController.php` | payment_sheet: refused, basket holds a non-positive quantity |
| `app/Http/Controllers/Api/AuthController.php` | register: social identity verification refused |
| `app/Http/Controllers/Api/DashboardController.php` | Payment status changed on a settled order |
| `app/Http/Controllers/Api/DashboardController.php` | COD settlement refused: no authoritative cash-collection evidence |
| `app/Http/Controllers/Api/DashboardController.php` | api category delete refused: products would be cascade-deleted with it |
| `app/Http/Controllers/Api/DashboardController.php` | api variant delete refused: the variant is still referenced |
| `app/Http/Controllers/Api/DeliverySyriaOrderController.php` | Delivery Syria invalid credentials |
| `app/Http/Controllers/Api/DeliverySyriaOrderController.php` | Delivery Syria order status transition refused |
| `app/Http/Controllers/Auth/RegisteredUserController.php` | Registration refused: no Role named |
| `app/Http/Controllers/AuthorizeNetPaymnetController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/AuthorizeNetPaymnetController.php` | AuthorizeNet capture refused: no server-computed payable in the stored state. |
| `app/Http/Controllers/BenefitPaymentController.php` | Benefit plan activation refused: the charge did not capture. |
| `app/Http/Controllers/CartController.php` | abandoned-cart e-mail nudge failed |
| `app/Http/Controllers/CartController.php` | abandoned-cart WhatsApp nudge failed |
| `app/Http/Controllers/CartController.php` | product_cart: refused a non-positive or non-integer quantity |
| `app/Http/Controllers/CartController.php` | product_cart: refused a product belonging to another store |
| `app/Http/Controllers/CashfreeController.php` | Cashfree plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/CashfreeController.php` | Cashfree plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/CashfreeController.php` | Cashfree plan activation refused: the intent names a plan that no longer exists. |
| `app/Http/Controllers/CategoryController.php` | category update refused: the category belongs to another store |
| `app/Http/Controllers/CategoryController.php` | category delete refused: the category belongs to another store |
| `app/Http/Controllers/CategoryController.php` | category delete refused: products would be cascade-deleted with it |
| `app/Http/Controllers/CinetPayController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | stock evidence not attributed: the order carries no usable id or store |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | stock evidence incomplete: fewer movements recorded than stock decrements applied |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | stock evidence not attributed: stock moved for this request and no row now owns the order |
| `app/Http/Controllers/Concerns/AppliesCartStockChanges.php` | stock evidence not attributed: the attempt threw |
| `app/Http/Controllers/Concerns/ClaimsCheckoutIntake.php` | Storefront intake claim could not be released; it will expire on its own. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: basket names a product from another store. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: the gateway request could not be built. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: basket holds a non-positive quantity. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: the stored checkout belongs to another rail. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: no server-stored checkout state. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return carries no claimable identity; falling back to the session control alone. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: already claimed. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway reference exceeded the column and was recorded as a digest. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: a durable reference for this capture is already recorded. |
| `app/Http/Controllers/Concerns/ResolvesPendingPartialPayment.php` | Gateway capture not reconciled: the settled balance belongs to another store. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: the durable reference is already recorded. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return refused: the payment identity is absent or unusable. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Gateway return: the reward redemption was withdrawn, the customer is not the one who initiated. |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | checkout refused: every line in the basket names a product this store does not sell |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan purchase refused before any write: the provider has no usable credentials. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan activation refused: this provider reference has already activated a plan. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan activation refused: provider is disabled pending verification. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan activation not re-run: the period this payment bought has already ended. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | Plan payment return could not be finished. |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | A plan coupon redemption was recorded without its serialising lock |
| `app/Http/Controllers/Concerns/GuardsPlanActivation.php` | A plan coupon was redeemed beyond its limit |
| `app/Support/Delivery/DeliverySyriaEndpoint.php` | Delivery Syria parcel request is going to the hardcoded tunnel |

> **[2026-12-06] 419 -> 420. ONE LINE, AND IT IS THE PRODUCT OF ITS OWN SLICE RATHER THAN A
> BY-PRODUCT: `GAP-447`, found by inverting an instrument.** Two live first-party calls POSTed and
> GETed to `https://jingle-name-buddhism.ngrok-free.dev` — a FREE, re-registrable `ngrok` tunnel
> subdomain — carrying the customer's name, phone, address and order value, under the merchant's own
> `deliverysyria_secret` bearer token. The destination now comes from
> `config('delivery_syria.base_url')` through one shared resolver, and this line fires on every
> parcel request that still falls back to the tunnel. **It is deliberately one line per REQUEST, not
> one per process:** each parcel push is a discrete disclosure of one customer's address to a third
> party, and a once-per-boot notice would under-report exactly the thing being reported. DESTINATION:
> the operator's log. READER: whoever deploys this platform — the remedy is one line of `.env`, which
> the context names. The line disappears when `DELIVERY_SYRIA_BASE_URL` is set to the courier's
> confirmed API base; it is NOT silently repointed here, because the two parcel paths are known in
> this repository only from the tunnel and guessing a provider's API base on a fulfilment path is
> the class of invention this project forbids.

> **[2026-12-06] 418 -> 419. ONE LINE, FROM `F-2`, AND IT RECORDS A DISCOUNT THAT WAS GIVEN AND
> SHOULD NOT HAVE BEEN.** `GuardsPlanActivation::recordPlanCouponRedemption()` is the shared
> recorder three plan-payment handlers now use. It runs AFTER the capture, so it never refuses: the
> money has already moved and the discount has already been given, and refusing to record would
> hide it. The cap belongs at the initiator, which checks `limit == used_coupon()` before the
> charge — a plain count with no lock, so a concurrent pair can both pass it. This line is the only
> statement that a plan coupon paid for more purchases than it was issued for, and it names the
> coupon, the limit, the count before the redemption and the purchasing merchant. It fires on no
> ordinary redemption; a run of them is an over-redemption and a figure to reconcile, not noise.

> **[2026-12-06] 420 -> 421. THE SECOND LINE IN THAT RECORDER, AND IT EXISTS BECAUSE THE FIX FAILS
> OPEN ON PURPOSE.** The count the deactivation and the over-redemption line rest on is now taken
> under a lock, in one transaction with the insert (`GAP-446` residual, measured on MariaDB by
> `verify-plan-coupon-redemption-cap-on-mysql.php`: 1 grant of a cap of 1 from eight simultaneous
> processes, against 8 unguarded). If that transaction cannot be taken — a lock wait timeout, a
> deadlock, an engine without row locks — the redemption is STILL recorded, without the lock, and
> this line says so. The alternative is an exception reaching each handler's own `catch`, which
> would mean money moved and no redemption recorded: strictly worse than an imprecise audit.
> DESTINATION: the operator's log. READER: whoever reconciles plan-coupon redemptions — a run of
> these means the figures in the line above are approximate for those rows, which is exactly what a
> reconciler needs to know and cannot otherwise tell.
| `app/Http/Controllers/Concerns/RefusesDeferredGateway.php` | Paid plan checkout refused before any charge: this gateway is deferred from Phase 02. |
| `app/Http/Controllers/Concerns/RefusesDeferredGateway.php` | Paid plan activation refused: this gateway is deferred from Phase 02 and its payment evidence cannot be verified. |
| `app/Http/Controllers/Concerns/ResolvesPendingPartialPayment.php` | Pending partial payment lookup failed; the payment is refused. |
| `app/Http/Controllers/Concerns/RestoresCancelledOrderStock.php` | Order cancellation skipped a line whose product is not in the order |
| `app/Http/Controllers/Concerns/RestoresCancelledOrderStock.php` | Order cancellation skipped a line the stock record says never took stock out |
| `app/Http/Controllers/Concerns/RestoresCancelledOrderStock.php` | Order cancellation skipped a line whose variant does not belong to its product |
| `app/Http/Controllers/Concerns/RestoresCancelledOrderStock.php` | Order cancellation skipped a line with an unusable product id or quantity |
| `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` | Newsletter subscription failed during customer registration |
| `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` | Customer OTP send did not succeed. |
| `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` | Customer OTP send threw. |
| `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` | customer login: refused a social row still holding its module-assigned password |
| `app/Http/Controllers/CyberSourceController.php` | CyberSource plan purchase refused: the posted plan id matches no plan. |
| `app/Http/Controllers/DeliverySyriaStatusController.php` | Zid store not found for order status sync. |
| `app/Http/Controllers/DeliverySyriaStatusController.php` | Delivery Syria status webhook: invalid credentials. |
| `app/Http/Controllers/ESewaPaymentController.php` | Plan payment return rejected: claimed amount does not match the plan price. |
| `app/Http/Controllers/EasebuzzController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/KhaltiPaymnetController.php` | Khalti plan purchase NOT activated: the capture was not confirmed for the server price |
| `app/Http/Controllers/KhaltiPaymnetController.php` | Khalti verification refused: no server-computed payable in the stored state. |
| `app/Http/Controllers/KhaltiPaymnetController.php` | Khalti order refused before any stock moved: the gateway rejected the capture |
| `app/Http/Controllers/MolliePaymentController.php` | Mollie plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/MolliePaymentController.php` | Mollie plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/MolliePaymentController.php` | Mollie plan activation refused: the intent names a plan that no longer exists. |
| `app/Http/Controllers/XenditPaymentController.php` | Xendit plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/XenditPaymentController.php` | Xendit plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/XenditPaymentController.php` | Xendit plan activation refused: the intent names a plan that no longer exists. |
| `app/Http/Controllers/ToyyibpayController.php` | Toyyibpay plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/ToyyibpayController.php` | Toyyibpay plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/ToyyibpayController.php` | Toyyibpay plan activation refused: the intent names a plan that no longer exists. |
| `app/Http/Controllers/NMIPayController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/NMIPayController.php` | Checkout: client-supplied shipping_final_price discarded (server value used) |
| `app/Http/Controllers/OrderController.php` | order receipt could not be rendered |
| `app/Http/Controllers/CodCollectionController.php` | COD collection recording attempted while the mechanism is unavailable |
| `app/Http/Controllers/CodCollectionController.php` | COD collection could not be written although the event was verifiable |
| `app/Http/Controllers/Api/CodCourierConfirmationController.php` | COD courier confirmation attempted while the mechanism is unavailable |
| `app/Http/Controllers/Api/CodCourierConfirmationController.php` | COD courier confirmation could not be written although the event was verifiable |
| `app/Http/Controllers/Api/CodCollectionRecordingController.php` | COD collection recording attempted over the admin API while the mechanism is unavailable |
| `app/Http/Controllers/Api/CodCollectionRecordingController.php` | COD collection could not be written over the admin API although the event was verifiable |
| `app/Http/Controllers/OrderController.php` | order packing list could not be rendered |
| `app/Http/Controllers/OrderPickListController.php` | order pick list could not be built |
| `app/Http/Controllers/Api/OrderPickListApiController.php` | order pick list could not be built |
| `app/Services/CouponRedemptionGuard.php` | coupon redemption cap overrun admitted post-capture |
| `app/Support/Orders/BarcodeImage.php` | a pick list barcode could not be rendered |
| `app/Http/Controllers/OrderController.php` | COD settlement refused: no authoritative cash-collection evidence |
| `app/Http/Controllers/OrderController.php` | Return approval withheld a line from sale: its recorded condition is not resellable |
| `app/Http/Controllers/OrderController.php` | Return approval restored no stock: order carries no readable product_json |
| `app/Http/Controllers/OrderController.php` | Return approval skipped a line whose stock was already credited |
| `app/Http/Controllers/OrderController.php` | Return approval skipped a line with an unusable product id or quantity |
| `app/Http/Controllers/OrderController.php` | Return approval skipped a line whose product is not in the order |
| `app/Http/Controllers/OrderController.php` | Return approval skipped a line whose variant does not belong to its product |
| `app/Http/Controllers/OrderController.php` | Order replacement refused. |
| `app/Http/Controllers/OrderController.php` | Payment status changed on a settled order |
| `app/Http/Controllers/OrderController.php` | Customer cancellation endpoint refused a status it does not serve |
| `app/Http/Controllers/OrderController.php` | Order assignment refused: the delivery boy is not in a store this caller owns |
| `app/Http/Controllers/OrderController.php` | Manual order total did not match its components; the computed total was stored |
| `app/Http/Controllers/OrderController.php` | Status Change webhook skipped: no store could be resolved for the order |
| `app/Http/Controllers/OrderRefundController.php` | A refund the gateway has paid was recorded over an order or request that had moved meanwhile |
| `app/Http/Controllers/OrderRefundController.php` | Refund refused the shipping component: the store does not offer a shipping refund |
| `app/Http/Controllers/OrderRefundController.php` | Refund transition refused: illegal transition |
| `app/Http/Controllers/OrderRefundController.php` | Refund transition refused: unrecognised current state |
| `app/Http/Controllers/OrderRefundController.php` | Refund settled but the order totals were left unchanged: product_json is unparseable |
| `app/Http/Controllers/OrderRefundController.php` | Refund restock withheld a line from sale: its recorded condition is not resellable |
| `app/Http/Controllers/OrderRefundController.php` | Refund cancellation refused: the record does not match the order |
| `app/Http/Controllers/OrderRefundController.php` | Refund restock skipped a line with an unusable quantity |
| `app/Http/Controllers/OrderRefundController.php` | Refund restock clamped to the units the order lines lost |
| `app/Http/Controllers/OrderRefundController.php` | Refund screen could not resolve the variant the order names; the line shows the product name |
| `app/Http/Controllers/OtpIntegrationController.php` (1 of 2) | OTP test refused: the provider address is not a permitted outbound host. |
| `app/Http/Controllers/OtpIntegrationController.php` (2 of 2) | OTP test refused: the provider address is not a permitted outbound host. |
| `app/Http/Controllers/OtpIntegrationController.php` | OTP test failed with an exception. |
| `app/Http/Controllers/OzowController.php` | Ozow plan return refused: no TransactionId to key on. |
| `app/Http/Controllers/PaidDownloadController.php` | paid download refused: resolved path escapes the uploads root |
| `app/Http/Controllers/PaidDownloadController.php` | paid download refused |
| `app/Http/Controllers/PaiementProPaymentController.php` | PaiementPro return recorded PENDING: this gateway is not provider-verified |
| `app/Http/Controllers/PaiementProPaymentController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/PayHerePaymnetController.php` | PayHere plan checkout refused: the integration is retired (owner decision). |
| `app/Http/Controllers/PayHerePaymnetController.php` | PayHere plan checkout refused: the PayHere SDK is not installed. |
| `app/Http/Controllers/PayUPaymentController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/PaymentCallbackController.php` | Paytm plan callback refused: no usable order reference. |
| `app/Http/Controllers/PaymentCallbackController.php` | Paytm plan callback refused: the provider did not confirm the payment. |
| `app/Http/Controllers/PaymentCallbackController.php` (1 of 4) | Paytm plan callback refused at the intent. |
| `app/Http/Controllers/PaymentCallbackController.php` (2 of 4) | Paytm plan callback refused at the intent. |
| `app/Http/Controllers/PaymentCallbackController.php` (3 of 4) | Paytm plan callback refused at the intent. |
| `app/Http/Controllers/PaymentCallbackController.php` (4 of 4) | Paytm plan callback refused at the intent. |
| `app/Http/Controllers/PaymentController.php` | Paymera trigger replay refused the order number: the session presenting the reference did not place the order |
| `app/Http/Controllers/PaymentController.php` | Paymera trigger refused: the caller does not own the store the pending payment belongs to |
| `app/Http/Controllers/PaymentController.php` | Paymera trigger refused: this payment is already being written. |
| `app/Http/Controllers/PaymentController.php` | Paymera trigger could not identify the order it created; the pending record names none |
| `app/Http/Controllers/PaymentController.php` | checkout: refused, basket names a product from another store |
| `app/Http/Controllers/PaymentController.php` | checkout: refused, basket holds a non-positive quantity |
| `app/Http/Controllers/PaymentController.php` | Web checkout intake refused as a duplicate submission |
| `app/Http/Controllers/PaymentController.php` (1 of 2) | Checkout refused: the request named a customer the intake did not resolve |
| `app/Http/Controllers/PaymentController.php` (2 of 2) | Checkout refused: the request named a customer the intake did not resolve |
| `app/Http/Controllers/PaymentController.php` | Checkout refused: this payment method cannot settle an outstanding balance. |
| `app/Http/Controllers/PaymentController.php` | Checkout refused: no recorded balance matches this pending payment. |
| `app/Http/Controllers/PaymentController.php` | Checkout refused: the posted pending-payment amount disagrees with the record. |
| `app/Http/Controllers/PaymentController.php` | Benefit return refused: the capture was not established |
| `app/Http/Controllers/PaymentController.php` | Storefront gateway return refused: the store does not offer the relay payment channel its stored checkout names |
| `app/Http/Controllers/PaymentController.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Http/Controllers/PaymentController.php` (1 of 2) | WhatsApp URL built for a cart line that is short on stock |
| `app/Http/Controllers/PaymentController.php` (2 of 2) | WhatsApp URL built for a cart line that is short on stock |
| `app/Http/Controllers/PaymentController.php` | Telegram order message not sent: the store has no bot token or chat id |
| `app/Http/Controllers/PaymentController.php` | Telegram refused an order message |
| `app/Http/Controllers/PaymentController.php` | Telegram order message could not be sent |
| `app/Http/Controllers/PaymentController.php` | Whatsapp order writer: posted slug does not match the route slug; the route wins. |
| `app/Http/Controllers/PaymentController.php` | Order intake refused: this basket is already being written. |
| `app/Http/Controllers/PaymentController.php` | Paymera replay refused: the session presenting the reference did not place the order |
| `app/Http/Controllers/PaymentController.php` | Paymera callback refused: this payment is already being written. |
| `app/Http/Controllers/PaymentController.php` | Paymera callback could not identify the order it created; the pending record names none |
| `app/Http/Controllers/PaymentController.php` | Paymera pending record vanished before the order was created |
| `app/Http/Controllers/PaymentController.php` | Paymera callback signature NOT verified and not enforced |
| `app/Http/Controllers/PaymentController.php` | Tap storefront return refused: the capture was not established |
| `app/Http/Controllers/PaymentController.php` | PayPal storefront return refused: the capture was not taken |
| `app/Http/Controllers/PaystackPaymentController.php` | Paystack plan activation refused: the transaction is not a matching success. |
| `app/Http/Controllers/PaystackPaymentController.php` | Paystack plan activation refused: the captured payment does not match the plan being activated. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan return refused: no merchant key is configured, so the checksum proves nothing. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan activation refused: the provider did not confirm the payment. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan activation refused: the payment does not match the recorded purchase intent. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan activation refused: the intent names a plan that no longer exists. |
| `app/Http/Controllers/PaytmPaymentController.php` | Paytm plan return refused: the route names a plan that no longer exists. |
| `app/Http/Controllers/PosController.php` | POS sale refused as a duplicate submission |
| `app/Http/Controllers/PosController.php` | POS sale skipped a line whose product is not this store |
| `app/Http/Controllers/ProductController.php` | variant panel refused: the product is missing or belongs to another store |
| `app/Http/Controllers/ProductController.php` | product image delete refused: the image belongs to another store |
| `app/Http/Controllers/ProductController.php` | product image row deleted but the file was not unlinked: StoredUpload refused |
| `app/Http/Controllers/ProductController.php` | variant image upload refused: the variant is missing or belongs to another store |
| `app/Http/Controllers/ProductController.php` | variant image row replaced but the old file was not unlinked: StoredUpload |
| `app/Http/Controllers/ProductController.php` | variant image delete refused: the variant is missing or belongs to another store |
| `app/Http/Controllers/ProductController.php` | variant image row deleted but the file was not unlinked: StoredUpload refused |
| `app/Http/Controllers/ProductController.php` | attribute combination edit refused: the product belongs to another store |
| `app/Http/Controllers/ProductController.php` | product variant delete refused: the variant belongs to another store |
| `app/Http/Controllers/ProductController.php` | product variant delete refused: the variant is still referenced |
| `app/Http/Controllers/SavedViewController.php` | Saved view apply refused: not the owner or no such view |
| `app/Http/Controllers/SavedViewController.php` | Saved view delete refused: not the owner or no such view |
| `app/Http/Controllers/SenangPayController.php` | SenangPay return refused: the return hash could not be verified. |
| `app/Http/Controllers/SenangPayController.php` | SenangPay plan return refused: return hash mismatch. |
| `app/Http/Controllers/SenangPayController.php` | SenangPay plan checkout could not be started; the merchant was returned to the plan list. |
| `app/Http/Controllers/ShippingController.php` | shipping class write refused: the platform operator has read rights only |
| `app/Http/Controllers/ShippingMethodController.php` | shipping method write refused: the platform operator has read rights only |
| `app/Http/Controllers/SofortController.php` | Sofort return rejected: plaintext plan parameter disagrees with the signed token. |
| `app/Http/Controllers/SofortController.php` | Plan payment return rejected: claimed amount does not match the plan price. |
| `app/Http/Controllers/StoreFinanceController.php` (1 of 3) | Manual wallet change refused as a duplicate submission |
| `app/Http/Controllers/StoreFinanceController.php` (2 of 3) | Manual wallet change refused as a duplicate submission |
| `app/Http/Controllers/StoreFinanceController.php` | Financial action refused: operator has selected no merchant store |
| `app/Http/Controllers/StoreFinanceController.php` (3 of 3) | Manual wallet change refused as a duplicate submission |
| `app/Http/Controllers/TapPaymnetController.php` (1 of 2) | Tap plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/TapPaymnetController.php` (2 of 2) | Tap plan activation refused: the payment does not match a recorded purchase intent. |
| `app/Http/Controllers/TapPaymnetController.php` (1 of 2) | Tap plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/TapPaymnetController.php` (2 of 2) | Tap plan purchase refused: the purchase intent could not be recorded. |
| `app/Http/Controllers/TaxMethodController.php` | tax method write refused: the platform operator has read rights only |
| `app/Http/Controllers/ThemeCustomizeController.php` | Theme editor read refused. |
| `app/Http/Controllers/ThemeCustomizeController.php` | theme settings write refused |
| `app/Http/Controllers/ThemeVersionController.php` | Theme publication refused. |
| `app/Http/Controllers/WishlistController.php` | abandoned-wishlist e-mail nudge failed |
| `app/Http/Controllers/WishlistController.php` | abandoned-wishlist WhatsApp nudge failed |
| `app/Http/Controllers/WoocomProductController.php` | woocommerce product edit refused: the mapped product is not in this store |
| `app/Http/Controllers/ZidOAuthController.php` | DS exchange failed |
| `app/Http/Controllers/ZidOAuthController.php` | Zid subscribe $event could not be attempted |
| `app/Http/Middleware/ActiveTheme.php` | Storefront visit log failed |
| `app/Http/Middleware/AuctionBidIdentityGuard.php` | P1-SEC-61 auction bid refused: products.slug collision across stores. |
| `app/Http/Middleware/AuctionBidIdentityGuard.php` | P1-SEC-61 auction bid refused: bid target does not belong to this storefront. |
| `app/Http/Middleware/AuctionOrderStatusTransitionGuard.php` | auction order status transition refused |
| `app/Http/Middleware/AuctionReturnProductOwnershipGuard.php` | auction return product ownership refused |
| `app/Http/Middleware/BulkDeleteTenantGuard.php` | bulk category delete refused: products would be cascade-deleted with the categories |
| `app/Http/Middleware/BundleProductMemberOwnershipGuard.php` | bundle product member write refused |
| `app/Http/Middleware/DisabledModuleRouteGuard.php` | Disabled-module payment return refused: no initiation record is installed and the session holds none of the vendored payment state. |
| `app/Http/Middleware/DisabledModuleRouteGuard.php` | Disabled-module payment return passed through on the vendored session state: the initiation record is not installed. |
| `app/Http/Middleware/DisabledModuleRouteGuard.php` | Disabled-module payment return was allowed and then refused downstream; the initiation was put back. |
| `app/Http/Middleware/DisabledModuleRouteGuard.php` | Disabled-module payment return refused. |
| `app/Http/Middleware/FlashedMessageSafety.php` | an exception object was flashed to a session and was replaced before it could be rendered |
| `app/Http/Middleware/LotteryDrawOwnershipGuard.php` | lottery draw refused |
| `app/Http/Middleware/ModuleOrderMutationGuard.php` | Webhook withheld: the payload would have described an order in another store |
| `app/Http/Middleware/ModuleOrderMutationGuard.php` | module order mutation refused |
| `app/Http/Middleware/ModuleResourceOwnershipGuard.php` | module resource mutation refused |
| `app/Http/Middleware/RefuseCrossStoreCustomerSession.php` | refused a storefront sign-in that resolved a customer of another store |
| `app/Http/Middleware/ThemeDraftAccess.php` | Theme draft access refused. |
| `app/Http/Middleware/ThemeEditorAccess.php` | Theme editor access refused. |
| `app/Models/Cart.php` | flat-rate shipping refused a cart line naming another store |
| `app/Models/Order.php` | Order return withheld a line from sale: its recorded condition is not resellable |
| `app/Models/Order.php` | Order return refused: the order carries no readable product_json |
| `app/Models/Order.php` | Order return refused: the order lines are not in a shape this workflow can return |
| `app/Models/Order.php` | order return refused: the order carries no store_id |
| `app/Models/Product.php` | refused to price a product that belongs to another store |
| `app/Models/Utility.php` | New Order webhook skipped: no store could be resolved for the order |
| `app/Models/Utility.php` | New Order webhook skipped: the resolved store does not exist |
| `app/Observers/OrderObserver.php` | Gateway capture not bound: the order belongs to another store. |
| `app/Observers/OrderObserver.php` | Gateway capture was not bound to the order it produced. |
| `app/Services/CodCollectionService.php` | COD collection refused: the event is not verifiable |
| `app/Services/CodCollectionService.php` | COD collection refused: the event could not be written |
| `app/Services/ExchangeDifferenceCollection.php` | An exchange payment request could not be recorded; nothing was asked of the customer |
| `app/Services/ExchangeDifferenceCollection.php` | A payment was confirmed against a closed exchange payment request; nothing was settled |
| `app/Services/ExchangeDifferenceCollection.php` | A capture recorded against another store was presented to pay an exchange difference |
| `app/Services/ExchangeDifferenceCollection.php` | Whether an exchange replacement may be released could not be read; it was withheld |
| `app/Services/ExchangeDifferenceCollection.php` | The payment request governing an exchange could not be read |
| `app/Services/ExchangeDifferenceCollection.php` | The payment requests against an order could not be listed |
| `app/Services/ExchangeDifferenceCollection.php` | The outstanding exchange payment requests of a shopper could not be read |
| `app/Services/DeliveryBoyNotificationService.php` | No active Delivery Firebase devices found for delivery boy. |
| `app/Services/GatewayReference.php` | gateway reference not recorded: the table is absent |
| `app/Services/GatewayReference.php` | gateway reference not recorded: the store id or reference is unusable |
| `app/Services/GatewayReference.php` | gateway capture replayed: the reference is already recorded |
| `app/Services/GatewayReference.php` | gateway capture replayed (23000): the reference is already recorded |
| `app/Services/GatewayReference.php` | Gateway capture not reconciled against a settled balance. |
| `app/Services/Payments/Refunds/GatewayRefundExecutor.php` | Gateway refund not attempted: no provider capture reference is recorded for this order |
| `app/Services/Payments/Refunds/GatewayRefundExecutor.php` | Gateway refund not attempted: the store has not configured the provider this order names |
| `app/Services/Payments/Refunds/GatewayRefundExecutor.php` | A gateway refund the provider acted on could not be recorded against its order |
| `app/Services/Payments/Refunds/CaptureHandoff.php` | Gateway capture reference not bound: it does not belong to this order |
| `app/Services/Payments/Refunds/CaptureHandoff.php` | Gateway capture reference was not recorded against the order |
| `app/Services/ImageVariants.php` | an image variant could not be generated |
| `app/Services/ImageVariants.php` | an image variant directory does not resolve to the folder beside its original and was not used |
| `app/Services/Marketing/CampaignSender.php` | A campaign recipient could not be sent to |
| `app/Services/Marketing/RecoveryNudgeReleaser.php` | A recovery nudge transport raised instead of reporting failure |
| `app/Services/Marketing/EnforceMarketingConsentOnMail.php` | Marketing email held by consent enforcement |
| `app/Services/Marketing/EnforceMarketingConsentOnMail.php` | Marketing email would be held by consent enforcement (report mode; it was sent) |
| `app/Services/Marketing/EnforceMarketingConsentOnMail.php` | Email sender is not classified for marketing consent |
| `app/Services/Marketing/EnforceMarketingConsentOnMail.php` | Marketing consent listener failed |
| `app/Services/Marketing/MailCampaignTransport.php` | A campaign message could not be sent |
| `app/Services/Marketing/MailCampaignTransport.php` | A campaign unsubscribe link could not be issued |
| `app/Services/Marketing/MailRecoveryNudgeTransport.php` | A recovery nudge could not be sent |
| `app/Services/Marketing/MailRecoveryNudgeTransport.php` | A recovery unsubscribe link could not be issued |
| `app/Services/Marketing/MarketingSendGate.php` | Marketing consent store could not be read |
| `app/Services/Marketing/MarketingSendGate.php` | Marketing message held by consent enforcement |
| `app/Services/Marketing/MarketingSendGate.php` | Marketing message would be held by consent enforcement (report mode; it was sent) |
| `app/Services/ModulePaymentLedger.php` | Module payment initiation not recorded. |
| `app/Services/ModulePaymentLedger.php` | Module payment initiation could not be marked abandoned. |
| `app/Services/ModulePaymentLedger.php` | Module payment initiation could not be completed. |
| `app/Services/ModulePaymentLedger.php` | Module payment initiation could not be reopened after a refused request. |
| `app/Services/ModulePaymentLedger.php` | Module payment refusal not stored: the hourly bound for this module is reached. |
| `app/Services/ModulePaymentLedger.php` | Module payment refusal not recorded. |
| `app/Services/OrderEntitlementReversal.php` | Entitlement reversal found no financial record for the order. |
| `app/Services/OrderExchange.php` | The exchange credit already committed against an order could not be read; the exchange was refused |
| `app/Services/OrderExchange.php` | An exchange credit was capped at the line value the order records |
| `app/Services/OrderExchange.php` | Whether a refund on an order is awaiting settlement could not be read; the exchange was refused |
| `app/Services/OrderExchange.php` | Whether an exchange already paid for a line could not be read; the refund was refused |
| `app/Services/OrderExchange.php` | An exchange check was asked about an identifier it could not read; the refund was refused |
| `app/Services/OrderExchange.php` | The exchanges recorded against an order could not be listed |
| `app/Services/OrderExchange.php` | The gateway capture reference for an exchange refund could not be read |
| `app/Services/OrderExchange.php` | An exchange collection was reported without authoritative confirmation; nothing was settled |
| `app/Services/OrderExchange.php` | A collected exchange difference matched no collection that was still due |
| `app/Services/OrderFinancialService.php` | OrderFinancialService: an order line names a product that is not |
| `app/Services/OrderFinancialService.php` | Refused to credit a financial record whose entitlement was reversed. |
| `app/Services/OrderFinancialService.php` | Crediting a financial record whose order row could not be read; the historical total was used. |
| `app/Services/OrderFinancialService.php` | Refused to credit a settled order; its goods were cancelled or returned. |
| `app/Services/OrderFinancialService.php` | Refused to credit a cash-on-delivery order with no authoritative collection evidence. |
| `app/Services/OrderFinancialService.php` | Refused to credit a cash-on-delivery order at creation with no authoritative collection evidence. |
| `app/Services/OrderFulfilment.php` | An order fulfilment stage could not be read; it reads as not started |
| `app/Services/OrderFulfilment.php` | Order fulfilment stages could not be read; they read as not started |
| `app/Services/OrderFulfilment.php` | An order fulfilment stage was refused: it is not one this platform records |
| `app/Services/OrderShipments.php` | The shipments recorded against an order could not be listed |
| `app/Services/OrderShipments.php` | A shipment could not be read |
| `app/Services/OrderShipments.php` | A shipment was refused: it would exceed the units still available to ship |
| `app/Services/OrderShipments.php` | The shipped units of an order could not be read, so no shipment may be recorded against it |
| `app/Services/OrderShipments.php` | The units an exchange withdrew from an order could not be read; no shipment may be recorded against it |
| `app/Services/OrderShipments.php` | The recorded shipments of an order and its order status disagree |
| `app/Services/OrderShipments.php` | An order could not be read for its shipments |
| `app/Services/OrderTaxResolver.php` | Checkout: client-supplied tax_price discarded (server value used) |
| `app/Services/OrderTaxResolver.php` | Checkout: non-numeric client tax_price discarded |
| `app/Services/OrderTotalReconciler.php` | Order total reconciliation mismatch (warn-only) |
| `app/Services/PaymentFailure.php` | Payment could not be started |
| `app/Services/PaymentService.php` | Benefit charge returned no redirect url |
| `app/Services/PaymentService.php` | Pending partial payment refused: the balance named does not belong to this customer. |
| `app/Services/PaymentService.php` | cod/bank_transfer order writer refused: basket names a product from another store |
| `app/Services/PaymentService.php` | cod/bank_transfer order writer refused: basket holds an unusable quantity |
| `app/Services/PaymentService.php` | Checkout: client-supplied shipping_final_price discarded (server value used) |
| `app/Services/PaymentService.php` | PayHere storefront checkout refused: the integration is retired (owner decision). |
| `app/Services/PaymentService.php` | PayHere checkout could not be started; the payer was returned to the checkout. |
| `app/Services/PaymentService.php` | SenangPay checkout could not be started; the payer was returned to the checkout. |
| `app/Services/PaymentVerificationService.php` | Order recorded as PENDING: no gateway verification for this payment |
| `app/Services/PaymentVerificationService.php` | Order recorded as PENDING: the verification belongs to a different checkout |
| `app/Services/PaymentVerificationService.php` | Order recorded as PENDING: the verification record is for another payment type |
| `app/Services/PaymentVerificationService.php` | COD_SETTLEMENT=order is NO LONGER HONOURED and is ignored |
| `app/Services/PaymentVerificationService.php` | Unrecognised COD settlement policy; settle-on-delivery is in force regardless |
| `app/Services/PaytmTransactionVerifier.php` | Paytm transaction status could not be verified. |
| `app/Services/PaytmTransactionVerifier.php` | Paytm transaction status carried a checksum that did not verify. |
| `app/Services/PaytmTransactionVerifier.php` | Paytm transaction status answered for a different order than the one asked about. |
| `app/Services/PaytmTransactionVerifier.php` | Paytm transaction status answered for a different merchant than the one asked about. |
| `app/Services/PaytmTransactionVerifier.php` | Paytm reported a successful transaction that also mentions a refund; not verifying it. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent not recorded: provider or currency missing. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent not recorded: no usable purchaser or plan. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent not recorded: the expected amount is not numeric. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent not recorded. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent refusal not recorded. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent recoverable refusal not recorded. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent order not attached. |
| `app/Services/PlanPurchaseIntent.php` | Plan purchase intent refused: the provider reference is longer than the column that keys it. |
| `app/Services/PlatformContentWriteGuard.php` | Refused a non-operator write to the official website content |
| `app/Services/PlatformUploadPolicy.php` | a platform upload was refused |
| `app/Services/ProductStockService.php` | Stock decrement rejected: insufficient stock |
| `app/Services/ProductStockService.php` | Variant stock decrement rejected: insufficient stock |
| `app/Services/ProductStockService.php` | Warehouse sourcing was not recorded for a stock decrement |
| `app/Services/ProductStockService.php` | Could not flush the model cache after a stock change |
| `app/Services/ProductStockService.php` | INV-002: a consumed stock hold could not be released |
| `app/Services/ProductStockService.php` | INV-002: stock decrement refused because the units are held for other orders |
| `app/Services/RefundIntegrityService.php` | Refund recorded as approved but NOT settled: no gateway refund was made |
| `app/Services/RefundIntegrityService.php` | Refund recorded as approved but NOT settled: a driver exists and was not asked |
| `app/Services/RefundIntegrityService.php` | Refund recorded as approved but NOT settled: no provider settlement evidence |
| `app/Services/RefundIntegrityService.php` | Refunds awaiting settlement could not be listed. |
| `app/Services/RefundIntegrityService.php` | Refund recorded as approved but NOT settled: the provider answer is not a settlement |
| `app/Services/RefundIntegrityService.php` | Refund entitlement could not read what this order has already refunded; the bound was not reduced |
| `app/Services/RefundIntegrityService.php` | Refund entitlement could not read what this order has in flight at its gateway; the bound was not reduced |

> **[2026-12-06] 417 -> 418. ONE LINE, FROM `P04-P6-04`, AND IT GUARDS A MEASURED DOUBLE PAYOUT.**
> `RefundIntegrityService::refundsInFlightAtTheProvider()` reads `order_gateway_references` for
> refunds this order has already sent its gateway and the gateway has not confirmed, and the
> entitlement cap subtracts them. A read that FAILS does not reduce the ceiling — the same
> fail-safe-for-the-merchant direction as its sibling two rows above, and the same hazard: an
> asynchronous rail leaves a payout in flight with the refund row still `Accept`, so a merchant
> pressing again at a different figure derives a different idempotency key and the provider makes a
> SECOND real refund. Measured before the fix: 160.00 asked for against a 100.00 entitlement. This
> line is the only statement that the subtraction did not happen.
| `app/Services/RefundIntegrityService.php` | Refund entitlement was reduced by what this order has already refunded |
| `app/Services/RefundIntegrityService.php` | Refund entitlement is nil: this order has already been refunded in full |
| `app/Services/RefundIntegrityService.php` | Refund entitlement fell back to the order total: the order carries no readable lines |
| `app/Services/RefundIntegrityService.php` | Refund entitlement fell back to the order total: a line is not an array |
| `app/Services/RefundIntegrityService.php` | Refund entitlement fell back to the order total: no line records what it lost |
| `app/Services/RefundIntegrityService.php` | Refund entitlement is nil: the order records no payment to refund |
| `app/Services/RefundIntegrityService.php` | Refund entitlement was bounded by the amount recorded as paid |
| `app/Services/RefundIntegrityService.php` | Refund entitlement bounded by the order total: the order has no financial record |
| `app/Services/RefundIntegrityService.php` | Refund entitlement bounded by the order total: the financial record states a payment but no amount |
| `app/Services/RefundIntegrityService.php` | Refund entitlement withheld the tax: the recorded tax is not a number |
| `app/Services/RefundIntegrityService.php` | Refund entitlement withheld the tax: the order records no total to bound it by |
| `app/Services/RefundIntegrityService.php` | Refund entitlement is nil: no recorded amount bounds this refund |
| `app/Services/RefundIntegrityService.php` | Refund entitlement bounded by the order total: the order records a payment the ledger does not |
| `app/Services/RefundIntegrityService.php` | Refund tax withheld: the order charge does not decompose into its own components |
| `app/Services/RefundIntegrityService.php` | Refund tax withheld: the order records tax on top of its lines but no tax-exclusive basis can be derived |
| `app/Services/RefundIntegrityService.php` | Refund tax withheld: the order records more tax than the basis it could have been charged on |
| `app/Services/RefundIntegrityService.php` | Refund entitlement found settled refunds on an order that records no payment |
| `app/Services/RefundIntegrityService.php` | Refund entitlement stood the recorded payment in for an order with no recorded total |
> **[2026-12-14] 453 -> 454. ONE LINE, FROM `GAP-294`, AND IT IS THE ONLY STATEMENT THAT A REFUND
> CEILING CAME FROM THE LEDGER RATHER THAN FROM THE ORDER.** `orders.final_price` is nullable, and
> the entitlement's no-counter fallback arm — the one kept so that no legacy refund becomes
> unpayable — stands the order's own recorded total in as the ceiling. For an order whose total was
> never written that stand-in is `0.00`, so the arm that exists to keep a legacy refund payable
> refused every one of them. The fix substitutes what `store_order_financials` records as collected,
> and only where that record is the authoritative payment in the order's own currency; nothing is
> reconstructed from the order's components and the figure still cannot exceed what was paid. The
> substitution is a money decision taken on evidence the order itself does not carry, and this line
> is the only place it is stated. It names the site, the order, the store, the bound's source and
> its amount, and the stored total through `var_export` — so `null` and `"0.00"` are
> distinguishable in the log, which is the distinction the whole arm turns on. The reader is
> whoever reconciles a refund against the ledger: the same operator as the three `bounded by the
> order total` rows above, reading here for the opposite case — a ceiling that was substituted,
> where those three say one was not.
| `app/Services/RefundPolicy.php` | A store refund policy could not be read; the action was refused |
| `app/Services/RefundPolicy.php` | A store shipping-refund policy confirmation could not be read; the policy is treated as unconfirmed |
| `app/Services/Reports/ScheduledReportRunner.php` | scheduled analytics report: stored recipient differs from the owner address; using the owner |
| `app/Services/Reports/ScheduledReportRunner.php` | scheduled analytics report failed |
| `app/Services/ReturnInspection.php` | A return inspection was refused: the condition verdict is not one this platform knows |
| `app/Services/ReturnInspection.php` | The condition of a returned line could not be read; the restock was not blocked |
| `app/Services/ReturnInspection.php` | The return inspections for an order could not be listed |
| `app/Services/ReturnInspection.php` | Restock withheld: this store requires an inspection before returned goods go back on sale |
| `app/Services/ReturnWindowPolicy.php` | return-policy terms were not recorded for an order |
| `app/Services/ShopifyAdminApi.php` | a Shopify Admin API address was refused before the request was made |
| `app/Services/ShopifyAdminApi.php` | a Shopify Admin API call answered with a redirect, which was not followed |
| `app/Services/ShopifyAdminApi.php` | a Shopify Admin API write used a method this client does not make |
| `app/Services/SocialIdentity/JwksProvider.php` | social-identity: provider key fetch failed |
| `app/Services/SocialIdentity/SocialIdentityVerifier.php` | social-identity: facebook debug_token call failed |
| `app/Services/StockCorrections.php` | INV-003: stock correction not recorded: no store |
| `app/Services/StockCorrections.php` | INV-003: stock correction not recorded: no product |
| `app/Services/StockCorrections.php` | INV-003: stock correction not recorded: no resulting figure |
| `app/Services/StockCorrections.php` | INV-003: stock correction not recorded: unknown source or event |
| `app/Services/StockCorrections.php` | INV-003: stock correction not recorded |
| `app/Services/StockHolds.php` | stock hold not recorded: no store |
| `app/Services/StockMovement.php` | stock movement not recorded: no store |
| `app/Services/StockMovement.php` | stock movement not recorded |
| `app/Services/StockMovement.php` | stock movement not readable |
| `app/Services/StockMovement.php` | stock movement not attributed |
| `app/Services/StoreNotificationService.php` | No active Firebase devices found for store. |
| `app/Services/StoreNotificationService.php` | Metric threshold alert could not be recorded |
| `app/Services/StoreNotificationService.php` | A declined plan request could not be shown to the merchant: no store. |
| `app/Services/StoredUpload.php` | a stored upload path points outside the uploads directory and was not touched |
| `app/Services/StoredUpload.php` | a stored upload path resolved outside the folder its caller confined it to and was not touched |
| `app/Services/StoredUpload.php` | a stored upload path names a platform default and was not touched |
| `app/Services/StoredUpload.php` | a stored upload path names another tenant |
| `app/Services/WarehouseInventory.php` | Warehouse sourcing could not be recorded |
| `app/Services/WarehouseInventory.php` | Warehouse transfer could not be recorded |
| `app/Services/WebuzoDomainService.php` | New Webuzo domain added but old domain could not be deleted |
| `app/Services/WorkspacePreferences.php` | WorkspacePreferences could not read a stored preference. |
| `app/Services/WorkspacePreferences.php` | WorkspacePreferences could not store a preference durably. |
| `app/Support/Audit/CatalogueAudit.php` | CatalogueAudit was asked to record a catalogue write with no subject; nothing was written. |
| `app/Support/Audit/CatalogueAudit.php` | CatalogueAudit could not record a catalogue write; the write itself stands. |
| `app/Support/Channels/ChannelCatalogue.php` | a sales channel was not registered |
| `app/Support/Channels/ChannelDataOwnership.php` | a channel sync was not allowed to overwrite a field the platform owns |
| `app/Support/Channels/ExternalOrderImport.php` | a repeat channel order sighting was not timestamped |
| `app/Support/Channels/ChannelOutboundSync.php` | a channel push was refused before anything was sent |
| `app/Support/Channels/ChannelOutboundSync.php` | a channel push reached the provider and failed |
| `app/Support/Channels/ChannelOrderFetcher.php` | a channel order fetch got no usable answer |
| `app/Support/Channels/ChannelOrderImporter.php` | a channel order total disagreed with its own lines |
| `app/Support/Payments/GatewayCredentialWrite.php` | Gateway setting save ignored an empty value and kept the stored one |
| `app/Support/Commerce/CartLineProduct.php` | shipping quote refused a basket line naming another store |
| `app/Support/Shipping/OrderShippingMethod.php` | order refused a shipping method belonging to another store |
| `app/Support/Commerce/VerifiedPurchaseReversal.php` (1 of 2) | Verified-purchase withdrawal failed; a review may still claim a purchase that was undone. |
| `app/Support/Commerce/VerifiedPurchaseReversal.php` (2 of 2) | Verified-purchase withdrawal failed; a review may still claim a purchase that was undone. |
| `app/Support/Commerce/VerifiedPurchaseReversal.php` | Verified-purchase withdrawal refused: the refund row names an order in another store. |
| `app/Support/Orders/ShipmentSentences.php` | A shipment refusal had no merchant-facing sentence |
| `app/Support/Events/FinancialEventClaim.php` | a financial event claim could not be completed |
| `app/Support/Events/FinancialEventClaim.php` | a financial event claim was released after a failed effect |
| `app/Support/Control/FeatureControl.php` | FeatureControl refused a target with an unknown type or an empty key. |
| `app/Support/Control/FeatureControl.php` | FeatureControl could not resolve a subject; plan and pilot targeting will not match. |
| `app/Support/Control/FeatureControl.php` | FeatureControl could not read a feature flag; treating it as not controlled. |
| `app/Support/Control/FeatureControl.php` | FeatureControl could not read the targets of a feature flag. |
| `app/Support/Control/MaintenanceAnnouncements.php` | MaintenanceAnnouncements could not read the live announcements. |
| `app/Support/Control/MerchantFeatureExplanations.php` | MerchantFeatureExplanations could not read the feature flags. |
| `app/Support/Control/PlatformChangeLog.php` | PlatformChangeLog recorded an unknown subject type. |
| `app/Support/Control/PlatformChangeLog.php` | PlatformChangeLog recorded an unknown action. |
| `app/Support/Control/PlatformChangeLog.php` | PlatformChangeLog could not record a platform control change. |
| `app/Support/Control/PlatformChangeLog.php` | PlatformChangeLog could not read which subjects carry an action. |
| `app/Support/Control/ReleaseNotes.php` | ReleaseNotes could not read the release notes. |
| `app/Support/Docs/DocumentationEditorialAccess.php` | DocumentationEditorialAccess could not read the delegations. |
| `app/Support/Docs/DocumentationReviewHistory.php` | DocumentationReviewHistory could not read the history of an article. |
| `app/Support/Help/MerchantAnnouncements.php` | MerchantAnnouncements could not read the announcement feed. |
| `app/Support/Help/MerchantAnnouncements.php` | MerchantAnnouncements stopped scanning the announcement feed at its ceiling. |
| `app/Support/Modules/ModuleAvailability.php` | ModuleAvailability could not read the enable flag; treating the module as available. |
| `app/Support/Modules/ModuleSeedGuard.php` | Refused to seed a package whose name is not a plain module name |
| `app/Support/Modules/ModuleSeedGuard.php` | Refused to seed a package whose seeders require a role that does not exist |
| `app/Support/Modules/ModuleTrust.php` | module trust: an uploaded package was not loaded because no approved review decision exists for it |
| `app/Support/Security/ObjectFreeEncrypter.php` | a decrypted payload was not plain data and was refused |
| `app/Support/StoreBoundFilesystem.php` | a delete outside the current store was refused |
| `app/Support/Tenancy/OperatorStoreSelection.php` | Report refused: operator has selected no merchant store |
<!-- counts: error=95 info=22 debug=1 -->

---

### The row added 2026-12-16 (`S39-3` / `P1-INV-16`, the auction return's product limb), with its destination and reader

**A refusal on a route whose handler is LATENT, which is the only unusual thing about this row.**
`POST auction-order-return` reaches `AuctionProductOrder::product_return()`, a vendored method that
restocks `Product::find($request->product_id)` with no store predicate — `Product` is absent from
`config/tenancy.php`'s `scoped_models`, so there is no scope to fall back on.
`AuctionReturnProductOwnershipGuard` authorises that request value against the caller's store. The
path is latent today for three measured reasons (queue §S39-3), so in production this line should
fire **never**: a merchant returning their own auction order names their own product, and the
handler faults before any write regardless. That makes the line a **tripwire** rather than
diagnostics — if it ever fires, someone POSTed another store's product id at this door.

| | |
|---|---|
| **line** | `app/Http/Middleware/AuctionReturnProductOwnershipGuard.php` :: *auction return product ownership refused* |
| **level** | `warning` |
| **destination** | the application log, exactly as every other ownership-guard refusal in this table — same channel, same retention, no new sink. `ModuleOrderMutationGuard`'s *module order mutation refused* lands in the same place from the same route. |
| **reader** | whoever reads refusals on this route. The caller is told only *"This product is not from this store."*, so the `reason` key is the only record of WHICH question failed — `anonymous`, `unusable product`, `unreadable table` or `product outside store`, four states a single 403 cannot distinguish and which mean four different things (defence in depth, a malformed id, a missing table, and a genuine cross-tenant attempt). The context is `reason`, `uri`, `user_id` and `current_store`: **no product id, no price, no customer field, no credential.** The product id is deliberately absent — it is the attacker-controlled value and the store pair is what identifies the attempt. |
| **it cannot become noise** | The guard returns `$next()` without logging for every non-matching route, for an absent `product_id`, for an id with no row, and for the platform operator. Only a present-and-unusable id or a product outside the caller's store logs, and both are states the shipped UI cannot produce — the module ships no markup carrying the `order_return` class that its own view binds the handler to, so there is no legitimate caller to generate a false positive. |

**Why this row exists before the defect it guards is reachable.** The queue's §S39-3 records that a
loop-shape fix alone arms the unscoped restock: measured, another store's `product_variants.stock`
moved 4 → 9 and committed before the money tail threw. A guard written after that revival would be
written under time pressure; this one is in place with its refusal already named and routed.

### The row added 2026-12-17 (`GAP-322`, the auction status door's transition rules), with its destination and reader

`POST auction-order-status-change/{id}` reaches `AuctionProductOrder::order_status_change()`, the
first-party writer's whole branch chain hand-copied over `auction_product_orders` with LOOSE
comparisons and **no** call to `FulfilmentStateMachine`. Measured on the live door before the guard
existed: `{"delivered": true}` ran the cancel arm (0 → 2, `cancel_date` stamped) because
`true == 'cancel'` is TRUE under PHP 8, a CANCELLED order was shipped (2 → 6), and a DELIVERED one
moved back to `pickedup` (1 → 5). `AuctionOrderStatusTransitionGuard` asks the machine instead.

| | |
|---|---|
| **line** | `app/Http/Middleware/AuctionOrderStatusTransitionGuard.php` :: *auction order status transition refused* |
| **level** | `warning` |
| **destination** | the application log, the same channel and retention as every guard refusal above it — no new sink. Its two nearest siblings on the same route, `ModuleOrderMutationGuard`'s *module order mutation refused* and `AuctionReturnProductOwnershipGuard`'s *auction return product ownership refused*, land in the same place. |
| **reader** | whoever reads refusals on this route, and the `reason` key is the only record of WHICH rule answered: `non-string status`, `transition not permitted` or `unreadable table`. The three mean different things — a caller sending something no button can send, a merchant attempting a move the state machine forbids, and the module's table not being there at all — and the caller is told only the machine's sentence, which for `cancel` and `return` is the one the vendored handler itself would have sent. Context is `reason`, `uri`, `user_id` and `current_store`: **no order id, no money, no customer field, no credential.** |
| **it cannot become noise** | The guard returns `$next()` without logging for every non-matching route, for an absent `delivered` key, for an ungoverned word (`banana`, and the literal `''`), for an id with no usable value, for a row that does not exist, and for every PERMITTED transition. What remains is a non-string and a forbidden move, and the shipped screen can produce neither — its buttons post one of six words, and the ones it offers are the permitted ones. |

**Why this row's refusal is 200 and not 403, which matters to whoever reads the log beside the
response.** Both siblings above answer a JSON **403** because their question is authorization. This
guard's question is a business rule, and the product already answers those with
`['status' => 'error', 'message' => ...]` at HTTP 200 — the vendored handler's own two refusals and
the first-party `Order::refuseIllegalTransition()` both do. So a reader correlating the log with
response codes will NOT find a 403 beside this line; the row did not move, and that is the signal.

**One thing this line will never record, stated so nobody waits for it.** The vendored `return` arm
writes `return_date` and `return_status`, and `auction_product_orders` has **neither column**, so
from the only state its own rule admits the door answers HTTP 500
(`no such column: return_date`, measured). The machine PERMITS `return` out of `STATE_DELIVERED`, so
this guard passes it and logs nothing; the 500 is a separate finding on `GAP-322`'s row with its own
next action, and masking it here would have been the easier and worse choice.

**And the level heading above is not asserted by anything.** `### `warning` — 462 lines` was
461 before this row and was accurate; `SecurityLogInventoryTest` checks the ROWS in both directions
and never reads that number, so it is a reader's aid that drifts silently. It was re-counted against
the rows of both sections before this edit (`critical` 40/40, `warning` 461/461) rather than
incremented on faith.

### The row added 2026-12-14 (`GAP-214`, a reward redemption priced from a customer the order is not written for), with its destination and reader

`app/Http/Controllers/Concerns/GuardsGatewayReturn.php` — *Gateway return: the reward redemption was
withdrawn, the customer is not the one who initiated.*

**Why it exists.** At a gateway return the reward-point discount was priced from the customer stored
at initiation while the order — and therefore the vendored listener's debit — was written for
whoever was signed in at the return. A shopper who started a checkout as customer A and completed
the return as customer B got a discount computed from A's balance while B was debited: **A's points
were never spent and stayed redeemable.** The delegated product decision (option (a) of
`docs/development/phase-5/PHASE-05-D6-WIRING-MEASUREMENT.md` §6 item 1) is that such a redemption is
**refused**, which here means the flag is withdrawn so the vendored listener takes its accrual branch
rather than spending a balance for nothing. This line is the record that a redemption a shopper asked
for was not applied.

**What it carries, and what it does not.** The gateway label, the request path and method, the IP, the
stored customer id and the authenticated customer id, the store, and the `get_debug_type()` of the
stored and request-bag `customer_id` values. The types are there because two of the ways this fires
are a non-scalar or a multipart FILE part reaching `customer_id` — `Request::all()` is
`array_replace_recursive(input(), allFiles())` — and without the type a reader cannot tell that case
from an ordinary switch of account. **No basket, no amount and no points balance**: the amounts are
unchanged by this line's own path (the discount simply does not apply) and the balance is the
listener's business.

**Expected to mean a switched session, not always an attack.** The ordinary cause is a shopper who
signed in, or signed in as somebody else, between initiation and the return — a shared device, a
second tab, a session that expired into a different login. It also fires for a guest-to-guest return
where no positive customer id was ever stored, which is refused because the listener would debit
`Customer::find(0)`. `warning` rather than `info` because a shopper was shown a discount at the quote
and is charged without it, and will ask why.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a shopper disputes a gateway-paid total, alongside
`tests/Feature/Commerce/RewardRedemptionGatewayReturnGateTest`, which drives the A-then-B scenario on
four rails with raw ledger rows and pins the matching-customer control byte for byte.

---

### The row added 2026-12-16 (`S39-6`, a webhook that would have described another store's order)

`app/Http/Middleware/ModuleOrderMutationGuard.php` — *Webhook withheld: the payload would have described an order in another store*

**Why it exists.** `AuctionOrdersController`'s status change authorises the id against
`auction_product_orders` and then hands the SAME integer to `Order::order_detail()`, the **host**
table, whose id sequence is independent — so the outbound webhook body carried another tenant's
billing and delivery name, address, email, telephone, line items and totals. Measured on the wire
before the fix. The containment is a **suppression, not a refusal**: the merchant's status change on
their own auction order still completes, and only the outbound copy is withheld, because refusing
would false-deny on every id collision across the two sequences — which is frequent and is why the
work queue's own entry said the fix belonged at the leak rather than at the guard.

| | |
|---|---|
| **destination** | the application log, the same channel and retention as every other row here. No new sink, no new channel. |
| **reader** | whoever audits whether an outbound integration ever described a row outside the caller's tenant, and a merchant support case asking why a configured webhook did not fire for one status change. It carries `route`, `row_id`, `host_table` and `actor_id` — the two sides of the decision and who drove it. |
| **why it is a `warning` and not `info`** | It marks a control refusing something that would otherwise have left the platform. On a healthy tenant it is never reached: it fires only when an auction order id collides with a host order id belonging to a different store, which is a provable cross-tenant read, not a configuration mistake. |
| **it cannot become noise** | Only the `auction-order-status-change/{id}` target carries `host_order_table`, so one route can reach it — on the merchant path AND, since the second round, on the platform operator's, which the first round's operator short-circuit had exempted. The other three arming conditions — an unusable id, an unreadable table, no host row — are deliberately silent: they are the ordinary absent-row cases and withholding the webhook is the whole of the answer, so logging them would turn a routine 404-shaped request into a line a human is asked to read. |
| **the message carries no apostrophe, on purpose** | `SecurityLogInventoryTest` keys this inventory on `(file, message)` and captures the message with `[^'"]{10,200}`, so an escaped apostrophe truncates the captured text at the backslash and the documented row reads as a sentence fragment. The first draft was *"another store's order"*; it is now *"an order in another store"*. The census's own shape decided the wording, which is the same lesson as the `GAP-280` row below whose message had to become a constant. |

---

### The two rows added 2026-12-14 (`GAP-280`, a cart line this store does not sell)

`app/Models/Product.php` — *refused to price a product that belongs to another store*
`app/Http/Controllers/Concerns/GuardsGatewayReturn.php` — *checkout refused: every line in the basket names a product this store does not sell*

**A THIRD LINE WAS REPORTED BY THIS LANE AND IS NOT IN THIS SECTION, BECAUSE IT WAS ALREADY DOCUMENTED BEFORE THE LANE HANDED BACK.** `RefundIntegrityService` :: *Refund entitlement stood the recorded payment in for an order with no recorded total* is `GAP-294`'s line; it was on the branch point with no row here, so `SecurityLogInventoryTest`'s source-completeness limb was already red there, and the integrator added its row at `09f64d839` — see *The row added 2026-12-14 (`GAP-294`…)*. Worth recording for a reason beyond bookkeeping: **THREE SEPARATE LANES FOUND THAT ONE MISSING ROW INDEPENDENTLY**, two of them by running the resync tool before committing and one by baselining the required gate, and each correctly declined to invent a destination and reader for a line it had not written. The duplicate row this lane prepared was dropped at the merge rather than updated, which is this project's standing rule for a duplicated figure: delete the copy.

| | |
|---|---|
| **destination** | the application log, the same channel and retention as every other row here. No new sink, no new channel. |
| **reader** | for the `Product.php` line: a merchant or operator asked why a basket shows a line that is not priced, and whoever audits whether a cart read ever priced another store's catalogue. It carries `slug`, `slug_store_id`, `product_store_id`, `product_id` and `variant_id` — both store ids, which is the whole content of the decision. For the refund line: the independent financial reviewer reconciling one refund against one order. |
| **why the `Product.php` line is a `warning` and not `info`** | It marks a control refusing something. `Product::ProductPrice()` re-finds the product with an unscoped `Product::find()`, so it could price a product belonging to another store for any caller that hands it a mismatched slug and id; the line fires only when that provably happened, which on a healthy tenant is never. A basket cannot reach it through the first-party cart writer (`ForeignProductShippingQuoteTest` pins the refusal), so one firing means a `carts` row was written by something else — a vendored module writer — and that is worth a human. |
| **it cannot become noise** | Both readers now EXCLUDE such a line before pricing it, so the engine's own refusal is reached only by a caller outside the two cart reads, and only for a provable store mismatch. A `NULL` `store_id` — the legacy and nullable case — is priced as before and logs nothing. |
| **the second row was ALMOST invisible to this census, and that is why its message is a constant** | `GuardsGatewayReturn::emptyBasketForeignRefusal()`'s line was first written as `$where . ' refused: …'`, with the calling handler's name concatenated in front. The census matches a quote immediately after the opening parenthesis, so it saw **nothing** — a `warning` with no row here and therefore, in this document's own words, no stated destination, and no ratchet that would ever have asked. It was found by running the resync tool before committing rather than by a red test. The sentence is now a constant and the caller's label rides in the context as `where`, which the six call sites pass unchanged. The same test records 23 call sites that were invisible for the neighbouring reason — the message sat on the line below the call — and treats the invisibility as the defect rather than the formatting; this is that lesson applied one syntax over. |

---

### The three rows added 2026-12-06 (`P05-09`, the campaign composer), with their destination and reader

`app/Services/Marketing/CampaignSender.php` — *A campaign recipient could not be sent to*
`app/Services/Marketing/MailCampaignTransport.php` — *A campaign message could not be sent*
`app/Services/Marketing/MailCampaignTransport.php` — *A campaign unsubscribe link could not be issued*

**Why they exist.** `P05-09` gives a merchant a campaign composer: one message, one customer
segment, one send. Three things can go wrong on that path that are **not** consent refusals, and the
whole design rests on a merchant being able to tell the two apart — a consent exclusion is the
product working correctly, a send failure is it not working, and a merchant who reads them as one
line draws the wrong conclusion in both directions. Each of these three records the second kind.

- **The sender's line** fires when the transport *throws* rather than answering false. The shipped
  transport catches its own exceptions, so this names a replacement transport or a bug in one; the
  recipient is still recorded `failed` and the campaign continues, because one recipient's mail
  server must not end everybody else's campaign.
- **The transport's send line** fires when Laravel's mailer throws. The merchant sees the recipient
  as `failed`, with the sentence *"The message could not be sent. This is not a consent refusal."*
- **The transport's unsubscribe line** fires when no unsubscribe token could be minted — the store
  has no slug, or the consent migrations have not reached this environment. **The message is then
  NOT sent**, which is where this transport departs from
  `StampUnsubscribeLinkOnMail`: that seam stamps opportunistically on behalf of senders it does not
  own and is inert while the gate's mode is `off` (the shipped default), whereas a bulk promotional
  message that cannot carry a way out is refused. So this line is the only record of a campaign
  recipient dropped for a reason that is neither consent nor a mail failure.

**What they carry, and what they do not.** The store id, the campaign id where the sender knows it,
and the exception CLASS. **No address, and no exception message**: a `QueryException`'s message is
the failing statement with its bound values substituted, which on this path includes the contact
hash. That is the same rule `MarketingSendGate` and `StampUnsubscribeLinkOnMail` already follow, and
it is why the class is logged rather than the text.

**Every one of the three writes is guarded by its own `try`/`catch`, and the decision is taken
before the line is written.** A log channel that throws — an unwritable file, a full disk — must not
be able to turn a failed send into an exception out of the loop, or a refused message into a sent
one. Both existing consent classes record the same discipline after a measured incident.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). These are read
when a merchant asks why a campaign's result shows failures, alongside the campaign's own screen,
which lists every recipient with its outcome and reason.
`tests/Feature/Marketing/CampaignSendTest` and `CampaignMailTransportTest` drive all three paths.

### The three rows added 2026-12-06 (`GAP-449`, the Xendit plan rail's intent binding), with their destination and reader

The Xendit SaaS-plan return activated whatever plan its own return URL named, and a STOREFRONT
Xendit purchase activated one with no plan purchase at all — both halves are measured in
`MASTER-PLAN-GAP-REGISTER.md`'s `GAP-449` row. The three lines are the same three the Mollie rail
above already carries, in the same order, because the fix is the same shape: the intent could not be
recorded at initiation (fail closed, nothing captured yet), the return's reference matches no
recorded intent (a substitution attempt, a stranger, or an invented reference), and the intent names
a plan that has since been deleted.

**DESTINATION:** the `stack` channel, as every `warning` in this inventory — `storage/logs/` on the
`daily` driver, 14 days.

**READER:** an operator reading refusals on a plan rail. The second line is the one that matters:
with the gateway reachable, it is what distinguishes *"somebody presented a reference that is not
theirs"* from an ordinary abandoned checkout, and `PlanPurchaseIntent::recordRefusal()` writes the
durable half beside it. The third cannot be produced by an unreachable gateway at all, which is why
`PlanIntentBoundProvidersTest` keys its substitution assertion on it rather than on an activation
that never happens in this container.

### The three rows added 2026-12-07 (the Toyyibpay plan rail's intent + replay binding), with their destination and reader

The Toyyibpay SaaS-plan return had the same forgeable shape the Xendit and Mollie rails above were
hardened against: the handler read the plan from its own return URL and activated it, so a return
replayed or redirected to a different plan id activated that plan with no matching capture. The fix
is the same three-line shape as Xendit's, in the same order — the intent could not be recorded at
initiation (fail closed, nothing captured yet), the return's `billcode` matches no recorded intent
(a substitution attempt, a stranger, or an invented reference), and the intent names a plan that has
since been deleted — so the rows read identically with `Toyyibpay` in place of `Xendit`.

**The rail itself is disabled** (`PLAN_ACTIVATION_TOYYIBPAY=false`, and `PlanPurchaseIntent` is a
dev/test table that returns `available() === false` in production, so the initiator fails closed
there). These lines are part of the hardening that is a **precondition of ever enabling it** — a
provider-and-security verification the owner has not authorised — not evidence that it is live. They
are inventoried now because the code that emits them is merged now: a `warning` with no stated
destination is exactly what this document exists to refuse, whether or not its rail is switched on.

**DESTINATION:** the `stack` channel, as every `warning` in this inventory — `storage/logs/` on the
`daily` driver, 30 days.

**READER:** an operator reading refusals on a plan rail, once the rail is enabled. As with Xendit,
the second line is the load-bearing one — it distinguishes a presented reference that is not the
buyer's from an ordinary abandoned checkout — and `GuardsPlanActivation::refusePlanActivationReplay()`
writes the durable replay record beside it. `PlanPaymentNewlyGuardedTest` keys its
forged-return-without-an-intent assertion on this rail refusing to activate, rather than on an
activation that cannot occur while the rail is disabled.

### The row added 2026-12-03 (owner ruling `J181`, a coupon's unusable spend ceiling), with its destination and reader

`app/Http/Controllers/Api/ApiController.php` — *Coupon refused: its stored maximum spend is not a
usable limit*

**Why it exists.** The owner ruled on 2026-12-03 (`J181`, option B) that a blank or absent
`coupons.maximum_spend` means **no maximum** and that **zero must never mean unlimited**. Until that
ruling a stored `0` WAS unlimited at eligibility, because the shipped condition was
`$coupon->maximum_spend == null` and `0 == null` is TRUE in PHP. So the reading had to change — and
the same ruling says historical values must not be reinterpreted **silently**.

This line is how the change is not silent. Every refusal that rests on a stored maximum which is not
a usable ceiling says so, with the value, so a merchant's row can be found and corrected rather than
guessed at. `App\Support\Commerce\CouponSpendRule`'s docblock records why an unusable ceiling is
refused rather than read as "a ceiling of zero": both readings refuse the same baskets, and refusing
declines to decide what the merchant meant. **No migration rewrites a stored value.**

**What it carries, and what it does not.** The store, the coupon id and the stored `maximum_spend`
— which is the whole of what a human needs to fix the row. No basket, no customer and no discount
figure: this is a configuration fault, not a transaction.

**Expected to mean a row written before the ruling, not an attack.** The save path now refuses a
zero ceiling for **every** coupon type, above the `percentage` exemption and above the
blank-minimum gate, so no new ambiguous row can be created through the product. A firing therefore
names a pre-ruling row or a direct database write. `warning` rather than `info` because a coupon the
merchant believes is live is being refused, and the merchant will ask why.

**How many such rows exist is a read-only question and is answered separately.**
`tests/Support/Security/bin/report-ambiguous-coupon-maximum-spend.php` counts them against whatever
database it is pointed at and writes nothing. It is a script and not a test because the answer is a
property of a deployment, not of the code.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a merchant asks why a coupon stopped applying, alongside
`tests/Feature/Commerce/CouponSpendLimitRulingTest`, which drives all three states of the maximum
through both cart readers and the save path.


### The row added 2026-12-02 (`CHAN-001`…`CHAN-004` obligation 4, the import ledger), with its destination and reader

`app/Console/Commands/ZidProcessEvents.php` — *a channel order import was not recorded in the ledger*

**Why it exists.** §04-G's fourth obligation is «استيراد الطلبات الخارجية دون تكرار» — importing
external orders without duplication. `ExternalOrderImport` is the cross-channel claim point a second
importer would use, and `ZidProcessEvents::recordExternalImport()` writes to it **after** the order
row has already been written. A failure there must not propagate: losing an imported order because a
ledger insert failed would be strictly worse than an unrecorded import, and
`ZidExternalOrderImportTest::test_a_ledger_failure_does_not_stop_an_order_import` drops the table
mid-run to assert exactly that. The `catch (\Throwable)` is deliberate, and this line is what stops
it being silent — the same reasoning `StockMovement::record()`'s lines carry.

**It carries the channel, the external order id and the engine's message.** No customer name, no
address and no total: the order's own row holds those, and a log is not a second copy of a channel's
payload.

**THE ORDINARY ABSENT CASE LOGS NOTHING, which is worth stating.** The `channel_order_imports`
migration is development-and-test only, so in production the table does not exist — and
`available()` is checked first and returns before anything is attempted. This line fires only when
the table exists and the write fails, which is a real database problem worth seeing.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when the channel import ledger disagrees with `zid_orders`, alongside
`tests/Feature/Commerce/ZidExternalOrderImportTest` and `tests/Unit/Commerce/ExternalOrderImportTest`.


### The row added 2026-12-03 (`CHAN-001`…`CHAN-004` obligation 4, the ledger's fail-closed guard), with its destination and reader

`app/Support/Channels/ExternalOrderImport.php` — *a repeat channel order sighting was not
timestamped*

**Why it exists, and it is the smaller half of a defect fix.** `claim()`'s `catch (QueryException)`
was **unconditional**, so every database error on the INSERT answered `already_imported` — with no
row written and nothing logged. Since the class is the gate a second importer uses, that answer
makes the importer SKIP the order: a silently dropped external order rather than a duplicate, which
is the worse of the two because a duplicate is visible. The fix reaches `already_imported` only
through a row it has SEEN, and reports anything else at `error` as
*a channel order import could not be claimed and is NOT a duplicate* — `error` being the level this
inventory deliberately does not enumerate, and stated here so a reader of this row knows the louder
line exists beside it.

**THIS row is the bookkeeping half.** Once the row is known to exist the answer is settled, so
moving `last_seen_at` is isolated: letting a failed timestamp write turn a known duplicate into a
refusal would reopen the defect from the other side and admit the duplicate the class exists to
refuse. What is lost when this fires is a stale `last_seen_at`, nothing more — and an unreported
stale timestamp is a data-quality loss nobody could ever account for, which is why it is not
swallowed. `first_seen_at` is never touched on a repeat by design.

**It carries the channel code and the external order id, and the engine's message.** No tenant, no
customer, no total: the failing statement is the `last_seen_at` UPDATE, whose bindings are two
timestamps and the three key columns. **The `error` line beside it is different and is said here
rather than left to be found** — its message is the failing INSERT's, so it echoes that statement's
bindings, `store_id` among them. That is a tenant id and nothing else; no name, address or amount
reaches either line. `store_id` is NULL for every row the one channel that imports orders writes
today, so in practice there is nothing there to carry.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a ledger row's `last_seen_at` disagrees with the channel's own event history, alongside
`tests/Unit/Commerce/ExternalOrderImportTest`.


### The three rows added 2026-12-02 (`CHAN-001`…`CHAN-004` obligation 2, the OUTBOUND door), with their destination and reader

`app/Support/Channels/ChannelOutboundSync.php` — *a channel push was refused before anything was
sent*
`app/Support/Channels/ChannelOutboundSync.php` — *a channel push reached the provider and failed*
`app/Services/ShopifyAdminApi.php` — *a Shopify Admin API write used a method this client does not
make*

**Why they exist.** §04-G's second obligation is governed TWO-WAY sync, and the outbound half did
not exist: `ShopifyAdminApi` set `CURLOPT_CUSTOMREQUEST => 'GET'` and offered no write at all, which
is what `P04-CH-01`'s row measured. `ChannelOutboundSync` is the door that now governs an outward
write, and the owner's ruling requires that *"credential-dependent verification"* be separated from
*"missing code"* — so the refusal is logged with the OUTCOME and what is MISSING, and the two kinds
of unfinished are different outcomes: `refused_no_provider_write_capability` (WooCommerce has no
write client) against `refused_no_verified_credential` (Shopify's client exists and needs a token
with `write_products`).

The second line is the one that matters operationally: the governance passed, the provider WAS
dialled, and it did not accept the write. A merchant's channel price then silently disagrees with
the channel's, which is `ChannelOrderConflicts`'s subject in the catalogue instead of the order.

The third is the client refusing a verb it does not make, before a byte leaves. It cannot fire from
any shipped path — `push()` only ever passes `PUT` — so it is a guard against a future caller.

**NO TOKEN AND NO PRICE IS LOGGED.** The lines carry the store id, the channel code, the product id
and the outcome. The Shopify token is read straight into the transport and never into a context
array, and the price is deliberately out: a push is a money-adjacent action and a log is not a
ledger.

**NONE OF THE THREE CAN FIRE IN PRODUCTION AS THE PRODUCT STANDS.** Nothing calls `push()` — no
route, no command, no listener — because a merchant-facing "publish to channel" surface belongs to a
UI phase and a scheduled pusher changes a third party's catalogue on its own timetable, which is the
owner's (`J292`). They are latent by construction, which is the honest state of a credential-blocked
capability and is stated here rather than discovered.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). These are read
when a channel push is investigated, alongside `tests/Unit/Commerce/ChannelOutboundSyncTest`, whose
seventeen cases drive every outcome and assert that not one refusal dials anything.


### The two rows added 2026-12-06 (`CHAN-004` obligation 4, the external-order IMPORT), with their destination and reader

`app/Support/Channels/ChannelOrderFetcher.php` — *a channel order fetch got no usable answer*
`app/Support/Channels/ChannelOrderImporter.php` — *a channel order total disagreed with its own
lines*

**Why they exist.** §04-G's fourth obligation is importing external orders without duplication, and
until this change nothing imported one: `ExternalOrderImport` claimed an external order and recorded
what local row it became, with no code that could make one. `ChannelOrderImporter` is that code and
`ChannelOrderFetcher` is the one call that leaves the machine.

**The first line is the one that must not be silent.** A channel that is asked for its orders and
does not answer usably is indistinguishable, from the merchant's side, from a channel with nothing
new — and *"you have no orders"* is the wrong sentence for a broken integration. The fetcher keeps
the two apart in code (a `null` answer against an empty list) and this line is the operational half
of that distinction.

**The second is a money line and it does NOT stop the import.** The channel's claimed total and the
sum of its own lines can disagree, and the likeliest cause is something the channel models and this
platform does not: a channel-side discount, a gift card, a rounding rule, a fee. Refusing would drop
an order the shopper has already paid for, so the COMPUTED total is stored — a figure derivable from
the lines this platform holds — and the divergence is recorded with both numbers so somebody can
read it. That is the same treatment `OrderController::store()` gives a merchant's own posted figure.

**A THIRD LINE EXISTS AND IS NOT COUNTED HERE.** `ChannelOrderImporter` also writes
`Log::error('a channel order could not be imported', …)` when the order write itself throws. This
census scans `critical` and `warning` only, so it is outside the ratchet — named here rather than
left for a reader to wonder about, which is the same reason the rows above state what they omit.

**NO TOKEN, NO CUSTOMER NAME AND NO ADDRESS IS LOGGED.** The lines carry the store id, the channel
code, the external order id, and for the money line the two totals and their difference. The Shopify
token is read straight into the transport and never into a context array, and the shopper's details
go to `order_billing_details` rather than to a log.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). These are read
when an import is investigated, alongside `tests/Unit/Commerce/ChannelOrderImportTest` and
`tests/Feature/Commerce/MerchantChannelImportScreenTest`, whose cases drive every outcome and assert
that not one of them dials a provider.


### The row added 2026-12-02 (`CHAN-001`…`CHAN-004` obligation 2, the inbound sync guard), with its destination and reader

`app/Support/Channels/ChannelDataOwnership.php` — *a channel sync was not allowed to overwrite a
field the platform owns*

**Why it exists.** `applyInbound()` is the inbound half of §04-G's «مزامنة ثنائية محكومة مع ملكية
واضحة للبيانات» — governed two-way sync with clear data ownership. It is called by
`ShopifyProductController::edit()`, `WoocomProductController::edit()` and, in its tenant-free form,
by `ZidProcessEvents::saveOrder()`. When a channel payload offers a column the platform owns, the
column is **silently not applied** and the handler carries on, because refusing the whole resync
over one field would break an integration that is otherwise working. A silent withholding with no
record is the thing this inventory exists to stop, so the line names the store, the channel and
exactly which columns were withheld.

**It carries no value, only column NAMES.** The merchant's price and the channel's price are both
left out on purpose: this line can fire on a catalogue sync of any size and a log is not where a
price belongs. The disagreement itself is reportable through
`ChannelDataOwnership::inboundConflicts()`, which returns both sides to a caller rather than writing
them anywhere.

**IT CANNOT FIRE IN PRODUCTION AS THE PRODUCT STANDS, and that is worth stating rather than
discovering.** `UNREGISTERED_AUTHORITY` is `channel`, `sales_channels` is a development-and-test-only
migration so no channel is registered, and the three callers offer no absolutely-platform-owned
column. So `$withheld` is empty on every call and this line is latent. It becomes live the first
time a channel is registered with `catalogue_authority = platform`, which is the owner's decision
(`J290`).

**Expected to mean a governed channel doing its job, not a fault:** the normal case is a Shopify
resync whose price the merchant has taken ownership of. It is `warning` rather than `info` because
the alternative is a sync that appears to have applied and did not.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a merchant asks why a channel's price is not reaching their product, alongside
`tests/Unit/Commerce/ChannelDataOwnershipTest` and
`tests/Feature/Commerce/ChannelInboundOwnershipTest`, which pin the rule and its application at
each door.


### The row added 2026-12-02 (`CHAN-001`…`CHAN-004` obligation 1, the sales-channel registry), with its destination and reader

`app/Support/Channels/ChannelCatalogue.php` — *a sales channel was not registered*

**Why it exists.** `ChannelCatalogue::registerChannel()` answers `null` rather than raising when a
channel cannot be recorded, because its caller's next move is to look the existing one up. The one
expected cause is the `(store_id, code)` unique index: this store already has a channel with that
code. Without this line the `QueryException` would be swallowed with no trace, and a merchant who
had just typed a duplicate code would see nothing — a silent `null` is exactly the shape CLAUDE.md
records as *"a 302 from a missing row and a 302 from a gate are the same status and opposite
facts"*, one level down.

**It carries the store id, the code and the engine's own message, and nothing else.** No credential
and no catalogue content: the channel's `code` and `name` are merchant-typed labels, not a token.
`sales_channels` holds no secret — a channel's credentials stay where they already live
(`zid_stores`, the Shopify settings rows), which is why this line can name the channel at all.

**Expected to be rare and to mean a user error rather than a data problem:** a merchant registering
a code they already use. It is `warning` rather than `info` because the alternative branch returns
`null` silently, and a refusal with no record is the thing this inventory exists to stop.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a merchant reports that a channel they tried to add is missing, alongside
`tests/Unit/Commerce/ChannelCataloguePerChannelRulesTest`, whose cases pin the registry's refusals
to their reasons.

### The four rows added 2026-12-02 by the independent financial reviews of `J41`, with their destination and reader

**Three, then a fourth when the SECOND review read the guard the first one asked for.** Four
`warning` lines in `App\Services\OrderExchange`, every one of them a line a review's
findings made necessary. They are grouped here rather than merged into the section above because
their reason is different: those three mark a failed read, these mark **a money decision that a
reader would otherwise have no way to see**.

| | |
|---|---|
| **lines** | `app/Services/OrderExchange.php` :: *An exchange credit was capped at the line value the order records* · *Whether a refund on an order is awaiting settlement could not be read; the exchange was refused* · *Whether an exchange already paid for a line could not be read; the refund was refused* · *An exchange check was asked about an identifier it could not read; the refund was refused* |
| **level** | `warning`, all four |
| **destination** | the application log, the same channel and retention as every other row here. No new sink. |
| **reader** | a reviewer reconciling one exchange, and whoever reads the merchant's log. Each carries `store_id` and `order_id`; the first also carries the engine's figure, the line value and the entitlement basis, which is the whole content of the decision. |
| **why the FIRST one exists at all** | The review found that the credit was computed by passing the engine's CEILING as the requested amount, so a loose arm of the engine became an automatic payout — measured at **280.00 for a 100.00 line** on an order with an unreadable line, and **230.00 for a 200.00 line** when the other lines sat at `qty 0`. The fix is a ceiling at the value the order's own record carries, and a ceiling that fires silently is the same defect one layer along: the row would carry a figure smaller than the engine's with nothing saying which bound produced it. The `credit_clamped_by` column records THAT a clamp fired; this line records the two figures it chose between. |
| **why the OTHER two exist** | Both are reads that fail CLOSED on a money path, and a refusal nobody can explain is the trap this document exists for. The second refuses an exchange because it could not be shown that no refund is in flight; the third refuses a REFUND because it could not be shown that no exchange has already paid for the line — the guard that closes the double-payout channel the review's decisive finding measured at **400.00 of value out for 200.00 of goods**. A merchant whose refund is refused with no readable reason would reasonably retry it. |
| **why the FOURTH exists** | The SECOND independent review, of the guard the first one's finding 1 produced, found that `productsAlreadyExchanged()` answered `[]` — *"no product of this order has been exchanged"* — for a store or order id that failed `FILTER_VALIDATE_INT`, four lines below its own paragraph declaring that it FAILS CLOSED. It now answers `null`, so the caller refuses, and the refusal says which identifier could not be read. **Not reachable from the shipped writer** (`AccountProfileController::order_refund_request()` sets both ids from rows it has resolved, asserted as a premise), so this is a class removal — and a line on a path that is supposed to be unreachable is exactly the one that must speak if it ever fires. The MISSING-TABLE case deliberately still answers `[]` and logs nothing: with no `order_exchanges` table no exchange can exist, so there is nothing to double-pay, and failing closed on it would refuse every refund on every installation that has not run the migration. |
| **none can become noise** | The first fires only when the engine's figure genuinely exceeds the line's recorded value, which on a well-formed order it does not; the next two only from a `catch` over a single indexed read; and the fourth only from an identifier no shipped writer produces. |

### The three rows added 2026-12-02 (the owner's `J41` exchange), with their destination and reader

Three `warning` lines, all in `App\Services\OrderExchange`, and each one marks a read that FAILED
on a path that then decides money. The class's two `error` lines (an exchange rolled back, a
settlement state that could not be stored) are not enumerated here, because this document covers
`critical` and `warning` only.

| | |
|---|---|
| **lines** | `app/Services/OrderExchange.php` :: *The exchange credit already committed against an order could not be read; the exchange was refused* · *The exchanges recorded against an order could not be listed* · *The gateway capture reference for an exchange refund could not be read* |
| **level** | `warning`, all three |
| **destination** | the application log, the same channel and retention as every other row in this table. No new sink. |
| **reader** | whoever reads the merchant's log on their behalf, and a reviewer reconstructing one exchange. Each line carries `store_id` and `order_id`, and the first two carry nothing else a tenant could not already see. |
| **why each one has to exist** | The **first** is the only trace of a REFUSED exchange whose refusal came from a failed read rather than from a rule: that bound stops a customer being credited twice against one order, so it fails CLOSED — *"I could not read what is already committed"* must not read as *"nothing is"* — and a refusal nobody can explain is the trap this document exists for. The **second** is a read for a screen and fails to an empty list, so without the line a merchant would see an order with no exchanges and no indication that the question could not be answered. The **third** decides whether a refund driver is called at all: with no capture reference the provider is **not asked**, which is correct (`RefundDriver` rule 1), but *"the reference could not be read"* and *"this gateway records none"* are different facts and only this line separates them. |
| **it cannot become noise** | All three are in `catch` blocks over a single indexed read. In a healthy installation none fires. |

**The exchange's ordinary refusals are NOT logged here**, deliberately: they are returned to the
caller as named states with worded messages (`OrderController::exchangeRefusalMessage()`), so a
merchant who quotes no price gets a sentence rather than a log line, and the log stays the place
where something went wrong rather than the place where somebody mistyped.

### The five rows added 2026-12-06 (`INV-003`, the absolute-correction record), with their destination and reader

**Five rows for one writer, and the split is the point: four are REFUSALS of a malformed
correction and the fifth is the engine refusing a well-formed one.** `App\Services\StockCorrections`
records what a merchant or an import SET a stock figure to, so that the merchant's own screen can
answer *"why is this 7 and not 9"*. It is not authoritative, nothing reads it to decide a sale, and
— this is why it logs at all — **it must never fail the product save it describes.** So every
refusal is silent to the caller by design, and a line in the log is the only trace that a correction
was asked for and not written.

| | |
|---|---|
| **line** | `app/Services/StockCorrections.php` :: *INV-003: stock correction not recorded: no store* |
| **level** | `warning` |
| **destination** | the application log, exactly as its sibling *"stock hold not recorded: no store"* and *"stock movement not recorded: no store"* rows beside it — same channel, same retention, no new sink |
| **reader** | whoever reads the log on the merchant's behalf. A correction that cannot name a store is not evidence and must not be written, because a row with no tenant is a row another tenant's query could read; the line says one was offered. The context is the whole correction array — `store_id`, `product_id`, `variant_id`, the two figures, the source and the event. **No customer field, no price, no credential**: the record holds stock figures and an actor id, and nothing else. |
| **it cannot become noise** | Both callers derive the store from the PARENT PRODUCT they already hold, so a line here means the product row itself carried no `store_id` — which the catalogue does not produce. |

| | |
|---|---|
| **line** | `app/Services/StockCorrections.php` :: *INV-003: stock correction not recorded: no product* |
| **level** | `warning` |
| **destination** | as above; no new sink |
| **reader** | the same reader. A correction that cannot name the row it corrected is a timestamp with nothing in it, and a history full of those is worse than an empty one because the merchant scrolls through it believing it says something. Same context, same absence of personal and financial fields. |
| **it cannot become noise** | The recording call sites run AFTER the product save, so an id is present in every path that reaches them. |

| | |
|---|---|
| **line** | `app/Services/StockCorrections.php` :: *INV-003: stock correction not recorded: no resulting figure* |
| **level** | `warning` |
| **destination** | as above; no new sink |
| **reader** | the same reader, and this is the row that matters most of the five. The resulting figure is the statement the row exists to make: without it the correction says nothing, so it is refused rather than stored as a NULL a screen would render as a blank. A merchant whose history is missing an edit has no way to tell that from *"nothing happened"*, and this line is the difference. |
| **it cannot become noise** | Fires only when a caller offers a non-numeric figure — i.e. a code defect in a new recording site, which is exactly when somebody should read it. |

| | |
|---|---|
| **line** | `app/Services/StockCorrections.php` :: *INV-003: stock correction not recorded: unknown source or event* |
| **level** | `warning` |
| **destination** | as above; no new sink |
| **reader** | whoever adds the NEXT absolute stock writer. The vocabulary is a declared SAFE SET (`StockCorrections::SOURCES` / `::EVENTS`) and an unknown word is refused rather than coerced into a neighbouring one, because a coerced word reads as a fact on the merchant's screen — *"you typed this"* where an import overwrote it. The context is the offered source and event only. |
| **it cannot become noise** | A fifth writer arriving must add itself to both constants AND to `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS`; until it does, every one of its corrections logs here instead of writing a row nobody can read. |

| | |
|---|---|
| **line** | `app/Services/StockCorrections.php` :: *INV-003: stock correction not recorded* |
| **level** | `warning` |
| **destination** | as above; no new sink |
| **reader** | whoever maintains the installation. This is the only one of the five that reports the ENGINE refusing a well-formed correction, and **whether it ever fires at all is decided by one line of `config/database.php`** — measured both ways on MariaDB 10.11.14 on 2026-12-06. With strict mode, as a server ships it, a note cut mid-letter by `substr()` is rejected (`1366 Incorrect string value`) and this line is the only trace that an edit went unrecorded. With this repository's own `'strict' => false` connection the same insert is ACCEPTED and the note stored mangled, so **nothing fires and the gap is in the text rather than in the row** — 95 of 191 Arabic letters silently gone. Both are invisible to a suite that runs on SQLite, which has no character set to violate. The byte-truncation is fixed (`mb_substr`); the context here is the exception message and the correction array. |
| **it cannot become noise** | The three structural refusals above have already run, so this fires only on a database-level failure. The byte-truncation defect it caught is fixed (`mb_substr`) and kept as a permanent control in `tests/Support/Security/bin/verify-inv003-stock-corrections-on-mysql.php` §F. |

**Why `record()` logs rather than throwing, stated once for all five.** The stock write has already
happened by the time it is called — the product is saved, the import has committed — so raising
here would turn a successful save into an error for the sake of a record nothing reads to decide
anything. The same posture as `StockMovement::record()` and for the same reason. The cost is that a
gap in the record is invisible at the door, which is precisely what these five lines are for.

### The two rows added 2026-12-06 (`ORD-008`, the wave pick list), with their destination and reader

**Two rows for one feature, and they are at different layers on purpose.** `ORD-008`'s first noun
is «Picking». Four of its five nouns were already built; what was absent was a pick list across
SEVERAL orders, which `App\Support\Orders\PickList` and `OrderPickListController` now print. Both
lines below are on paths that produce **no** line in normal use, which is the property that keeps
them out of the noise floor.

| | |
|---|---|
| **line** | `app/Http/Controllers/OrderPickListController.php` :: *order pick list could not be built* |
| **level** | `warning` |
| **destination** | the application log, exactly as its sibling *"order packing list could not be rendered"* row above it — same channel, same retention, no new sink |
| **reader** | whoever reads the log on the merchant's behalf. The handler answers the caller a generic *"Something was wrong."*, so without this line a merchant reporting "the pick list will not print" leaves no trace to diagnose. The context is the exception class, its message, its `file:line` and the `store_id` — **no customer field, no price, no credential**, and no order id, because the ids that could be in the request are the merchant's own and the store id is enough to find the wave. |
| **it cannot become noise** | The builder's own refusals (a foreign id, an unreadable order, an empty wave) are ANSWERS and log nothing; this fires only on a thrown exception. |

| | |
|---|---|
| **line** | `app/Support/Orders/BarcodeImage.php` :: *a pick list barcode could not be rendered* |
| **level** | `warning` |
| **destination** | the application log, same channel and retention; no new sink |
| **reader** | whoever maintains the installation. This is the row that matters most of the two, because its failure is **otherwise completely silent**: the document falls back to printing the code as characters, which looks like a design choice rather than a fault. `gd` is not guaranteed on every host and `Code128` cannot encode every byte a `product_code` column may hold, so a host where every barcode silently stopped rendering would never be reported by a merchant. The context is the exception class, its message and the symbology — **not the code itself**, which is catalogue data and not needed to diagnose a renderer. |
| **it cannot become noise** | An absent, empty or non-scalar code answers `null` without logging, so only a code that was genuinely offered to the renderer and rejected produces a line. A host with no `gd` would log once per SKU per print, which is the correct volume for a broken renderer: loud enough to notice, bounded by the document. |

**Why `BarcodeImage` logs at all rather than letting the exception escape.** A picking list that
answers HTTP 500 because one SKU has an odd code is worse than one that prints the code as text —
and the handler's own `try` would swallow it into the generic refusal above, losing which SKU and
which symbology. Catching at the renderer keeps the document printable and the cause nameable.

### The row added 2026-12-13 (the wave pick list on the admin API), with its destination and reader

**The same message from a second handler, and it is a second ROW rather than a shared one.**
`GET api/admin/orders/pick-list` is the Flutter half of the wave document and calls the same
`App\Support\Orders\PickList` builder behind the same `try`, so its one log line reads identically
to the web twin's. The inventory is keyed on **(file, message)**, which is what makes two rows
correct here: the two handlers have different callers, and a line that could have come from either
would leave the reader unable to say whether a merchant's browser or their phone failed.

| | |
|---|---|
| **line** | `app/Http/Controllers/Api/OrderPickListApiController.php` :: *order pick list could not be built* |
| **level** | `warning` |
| **destination** | the application log, exactly as its web twin's row above — same channel, same retention, no new sink |
| **reader** | whoever reads the log on the merchant's behalf. The handler answers the caller a generic *"Something was wrong."* inside the `status: 0` envelope, so without this line a merchant reporting *"the pick list will not load in the app"* leaves no trace to diagnose — and on this surface that report arrives from a phone in a warehouse, where there is no browser console and no printed sheet to inspect. The context is the exception class, its message, its `file:line`, the `store_id` and a `surface` key naming this door — **no customer field, no price, no credential**, and no order id, because the ids that could be in the request are the merchant's own and the store id is enough to find the wave. |
| **it cannot become noise** | The builder's own refusals (a foreign id, an unreadable order, an empty wave) are ANSWERS and log nothing; so are all three of this handler's gate refusals. The line fires only on a thrown exception. |

**Why `surface` is in the context when the file name is already in the log record.** The two
handlers' messages are identical by design, and a log aggregator that groups on the message alone
would merge a browser failure with a phone failure into one series. The key costs nothing and is the
only thing in the payload that distinguishes them without parsing a path.

### The row added 2026-12-02 (the owner's `J40` inspection policy), with its destination and reader

**One row, and it is deliberately one rather than three.** `J40` of 2026-12-02 —
*"Implement return inspection and explicit restock eligibility. Support optional inspection policies
without silently blocking existing merchants. Never restock damaged, unreceived or otherwise
ineligible inventory as though it were available."* — gives a line a **second** reason to be
withheld from sale: the store switched `require_inspection` on and nothing is recorded for that
line.

| | |
|---|---|
| **line** | `app/Services/ReturnInspection.php` :: *Restock withheld: this store requires an inspection before returned goods go back on sale* |
| **level** | `warning` |
| **destination** | the application log, exactly as the three sibling *"withheld a line from sale"* rows above it — same channel, same retention, no new sink |
| **reader** | the merchant, through whoever reads the log on their behalf. It is the only trace of a stock credit that did not happen for this reason, so without it an inventory figure the merchant queries has no explanation. The `site` key names which of the three doors asked, and the `order_id` / `product_id` / `variant_id` keys name the line. |
| **why it is at the SERVICE and not at the three doors** | The doors' own rows say *"its recorded condition is not resellable"*, which is **false** for a policy refusal: there is no recorded condition. Three new door-level messages would have said the same thing three times and put three rows here. The service is also the only place that knows which of the two causes fired, so the three doors now log their existing message **only** for `INELIGIBLE_RECORDED` and this one line covers the policy case for all of them. |
| **it cannot become noise** | A store with the policy OFF — every store on the platform, since nothing seeds `order_refund_settings` — produces no line at all. `J40RestockEligibilityTest::test_no_policy_logs_no_refusal` is what keeps that true. |

**The three existing rows are unchanged**, which was the point of routing the new cause here: no
`(file, message)` key moved, so nothing else in this table needed re-pointing.

### The twenty-one rows added 2026-11-26 — and the ratchet hole that hid them

**These are not new log lines. They are old ones this document never knew about**, and that is the
finding rather than the rows. `SecurityLogInventoryTest` claims to census every `critical` and
`warning` in `app/`, in both directions. It matched its pattern against **one line at a time**, so
every call written as `Log::warning(` with the message on the following line matched the level, found
no opening quote, and was **silently skipped**. Twenty-one call sites across nine files were
accountable to nothing — including one added on 2026-11-25, which is the only reason this came to
light. Formatting decided whether a log line had a stated destination.

**A wider match was the wrong fix and was tried first:** joining every line with the two after it and
making the pattern dot-all reported **591** undeclared lines, because each call then matched from
three overlapping windows and absorbed its neighbours' messages. The fix is an *opener-only*
lookahead — the next line is consulted only when the current one ends in `Log::level(` with nothing
after the parenthesis. Unambiguous, keeps the **call's** position (which is what decides a row's
`(n of m)` ordinal; the table stopped keying on the line itself on 2026-12-01), and cannot
double-count.

**Destination.** The default channel, as every other row here.

**Reader, and why these twenty-one share one section rather than having twenty-one.** Nineteen are
*refusals by a tenant or integrity guard* — "belongs to another store", "products would be
cascade-deleted with it", "the variant is still referenced" — written where a door declines to act on
another store's row, or on a row something else still points at. Their reader is the merchant's own
operator asking **why an action was refused**, and the platform operator asking **whether a refusal
is a misconfiguration or an attempt**. `warning` and not `critical` because each is a control
working: the refusal is correct behaviour and the line is its audit trail.

Two groups are different and worth reading first:

- **`ProductController.php:3611`, `:3814`, `:3906` — the row was deleted and the FILE WAS NOT.** The
  database no longer references an image still on disk. Nobody is harmed and nothing is exposed, but
  storage grows silently and a later integrity sweep finds orphans it cannot attribute. The reader is
  whoever runs that sweep.
- **`PaymentController.php:4625` and `:4660` — a WhatsApp checkout URL built for a line short on
  stock.** The one pair here that is **not** a refusal: the URL is still built and the shopper still
  sends it, so a merchant may receive an order they cannot fulfil. The reader is the merchant, and it
  is the only entry with money behind it.

**Not changed, and said because the next reader will wonder:** none of the twenty-one was reworded or
re-levelled to suit this table. They are recorded as they stand.

### The eighteen rows added 2026-11-25 (#204), with their destination and reader

**One `critical`** — `app/Http/Controllers/PaymentCallbackController.php:280`, *Paytm plan callback:
the payment is verified but could not be settled. Nothing was activated and this needs a human.*

**Seventeen `warning`** — three more refusal lines in the same controller, four in
`DisabledModuleRouteGuard`, six in `ModulePaymentLedger`, and two in `PaytmTransactionVerifier`.

**Where they land:** the application log, via `Log::warning` / `Log::critical`.

**WHAT NONE OF THEM CONTAINS, and it is the reason to read this section rather than skim it:** no
payment reference, no card data, no provider credential and no driver message. The ledger's catch
blocks log the exception CLASS and not `getMessage()`, because a `QueryException` renders the SQL
with its bindings — and one of those bindings is the 128-bit reference that authenticates a payer's
return, so the message would have put a live credential in the log. Independent review found that;
the context keys are the module, the route PATTERN and a boolean.

**Who reads them, and what they do:**

| line | what it means | the action |
|---|---|---|
| `PaymentCallbackController:280` (`critical`) | a Paytm plan payment is **verified by the provider** and could not be settled — a purchaser or plan that no longer exists, a transaction already recorded as somebody's order, or a settlement that raised. Nothing was activated and the intent was left open | the platform operator, and it is **never expected**. `payments:reconcile` lists the same purchase with its reason; the money is real and the entitlement is not |
| `PaymentCallbackController:107`, `:159`, `:173`, `:221`, `:238`, `:252` | the callback refused: no reference, a provider that did not confirm, or an intent that does not match. Routine for an unopened gate and for probes | nobody, in volume. Read when a buyer reports a Paytm purchase that did not activate — the reason says which of the six it was |
| `DisabledModuleRouteGuard:322` | a payment return to a **switched-off** application was refused for want of an initiation. **May be a payer whose money was taken and whose session expired** | the operator, through `payments:reconcile`, which lists these with their repeat counts. Caller-driven volume, so the row is what to read, not the log |
| `DisabledModuleRouteGuard:297` | a return this boundary allowed was then refused further down, so the initiation was put back | the operator. Expected for Campaigns while that module is off (its writer is behind its own entitlement gate) and worth investigating for the other two |
| `DisabledModuleRouteGuard:220` | a return was refused because **neither** this host's initiation record nor the vendored session state was present | the operator. On an installation where `module_payment_initiations` has not been migrated this is the only control, so a burst means somebody is probing a disabled module's return URL |
| `DisabledModuleRouteGuard:228` | a return was allowed on the vendored session state alone, because the initiation record is not installed | the operator, **once**: it says the boundary is running in its weaker mode and the migration is outstanding |
| `ModulePaymentLedger:164`, `:187`, `:237`, `:276`, `:392` | the record could not be written. Every one of these **fails open on purpose** — a failure to record must never become a failure to pay | the operator. Each means the boundary has lost part of its evidence while the payment path keeps working; the action is to make the table readable, not to change any module's flag. Never expected |
| `ModulePaymentLedger:371` | the hourly bound on stored refusals for one module is reached, so further distinct refusals that hour are logged and not stored | the operator. It means anonymous traffic is hitting a disabled module's return URL hard enough to matter, and that a genuine refused payer in that window may be in the log rather than in the list |
| `PaytmTransactionVerifier:242`, `:248` | the provider's status response was **about a different order or a different merchant** than the one asked about | the operator, and it is never expected behind a validated certificate: it needs Paytm itself to answer the wrong question. Nothing was activated |
| `PaytmTransactionVerifier:311` | a successful transaction whose response **also mentions a refund**. Nothing was activated, and the intent is left open | the operator. This is how a payment the operator refunded in the Paytm dashboard stops being settled by a later reconciliation run — so it is EXPECTED for a refunded sale, and worth reading because it names the purchase a person has to decide about. It also fires if Paytm ever sends a refund-shaped field this server cannot interpret, which is deliberate: no contract for reading one is established here |

### The row added 2026-11-25 (the settled-order payment echo fix / GAP-257), with its destination and reader

`app/Http/Controllers/Api/DashboardController.php:1044` —
*Payment status changed on a settled order.*

**Why it exists at all, and why it is a log rather than a refusal.** `updateStatus` now lets an
echoed `delivered_status` through, because the shipped app sends the order's own value on every
payment-only change and two guards were reading that echo as a transition — so a merchant could not
record a payment on a cancelled or returned order at all. The request that is now permitted can
also move money: `payment_status` reaches `OrderFinancialService::syncFromOrder()` through
`OrderObserver`, and a `Paid` there runs `markFinancialAsPaid()`.

P4-F124's guard already covers the common case — it returns early when the financial row is already
`cancelled` or `refunded` — but **not every case**: a RETURNED order's row is moved to `refunded`
only by the refund door, so a returned-but-unrefunded order's `Paid` credits the full
`customer_total`. A refusal here would re-break the regression the fix closes, and would leave the
web twin open regardless: `OrderController::order_payment_status` writes `payment_status` with no
`delivered_status` predicate of any kind, behind the same `Manage Order` ability. **So the rule
question was registered as `GAP-257` for an owner decision, and this line is what made the
interval reconstructible.**

**AND THE OWNER ANSWERED IT ON 2026-11-29 AS `J20`: "Terminal for credit, pay what it is now
worth."** This line is unchanged, and so is this door: it still refuses nothing, which is what the
ruling asked for, because refusing here would re-break recording a genuine late payment on a
settled order. The CREDIT is refused one layer down, in
`OrderFinancialService::markFinancialAsPaid()`, which both callers of the credit go through. So
what this line traces is no longer a credit that happened — it is a payment recorded on a settled
order whose wallet did not move, and the `customer_total` figure above is the BEFORE one. The new
refusal has its own row and its own section below.

**Destination.** The default channel, as every other row in this inventory — so whatever
`LOG_CHANNEL` resolves to on the host, which §2 of this document measures rather than assumes.

**Reader: the merchant's own operator, after the fact, not an alert.** It carries the actor, the
store, the order both ways round and both payment values, which is exactly the set needed to decide
whether a credit was legitimate. It is **expected to fire occasionally** — a COD bag handed over on
a returned order and a bank transfer clearing after a cancellation are ordinary — so it is
deliberately `warning` and not `critical`: it is the audit trail for a permitted action, not a
report of a fault. If it fires on an order whose financial row is non-terminal, that is the
GAP-257 shape and the wallet is worth checking against `payments:reconcile`.

### The SECOND copy of that row, added 2026-11-26 (`GAP-257`, the panel door)

`app/Http/Controllers/OrderController.php:2270` —
*Payment status changed on a settled order.*

**Why a second copy, and why it is the more important one.** The section above says in its own text
that the web twin — `OrderController::order_payment_status` — "writes `payment_status` with no
`delivered_status` predicate of any kind, behind the same `Manage Order` ability", and that the API
line "is what makes the interval reconstructible". **It made it reconstructible on one of the two
doors.** The panel door had no audit line at all, so a merchant crediting a cancelled or returned
order's wallet from the panel left nothing naming the actor — and the panel is the OLDER and WIDER
door, because it never had a `delivered_status` predicate to begin with.

**The predicate WAS identical to the API twin's, deliberately:** a settled `delivered_status`
(2 or 3) and a `payment_status` that actually changes (`strcasecmp`). Two copies of one decision
are a drift risk, and the mitigation was that both were asserted — `SettledOrderPaymentCreditTest`
pins this one in both directions, including a case proving it does NOT fire on a live order or on
a `Paid` → `Paid` no-op, so a routine payment edit does not bury the settled-order case.

**UNDER `J20` (2026-11-29) IT IS ONE COPY, NOT TWO EDITED IN STEP, AND IT IS WIDER.** The literal
list is now `App\Services\SettledOrderRule::isSettled()`, read by this door, by the API twin AND
by the credit refusal in `OrderFinancialService::markFinancialAsPaid()` — so the trace and the
money rule cannot disagree about what "settled" means, and a comment-stripped census asserts all
three still read it. The widening is `delivered_status = 3 OR return_price > 0`, the platform's own
wider test: `Order::product_return()` leaves `delivered_status` at **1** and writes `return_price`,
so the LINE-level return — the shape that credited the wrong figure — was outside BOTH traces.
Both doors' lines now also carry `return_price`, so a line-level return is distinguishable from an
order-level one.

**What was measured rather than traced, and what the measurement is now.** The section above
described the uncovered cases from a reading of the chain. They were driven through this route and
read off the raw `store_wallets` row: a RETURNED order moved the wallet **0.00 → 100.00**, and a
cancellation whose financial row is non-terminal ended with **two `order_paid` credits and one
`order_cancelled` debit for one order**, the wallet keeping **100.00**. The rule question was asked
as `OWNER-DECISION-PACKAGE.md` **J20**, which `GAP-257` had named as an owner decision without ever
being put into that file. **It was answered on 2026-11-29 and both figures are now 0.00**; the
cases that held them are inverted rather than deleted, with the same fixtures and sequences.

**Destination.** The default channel, as every other row in this inventory.

**Reader: the same reader, for the same purpose** — the merchant's own operator, after the fact, not
an alert. Same fields, so the two doors' traces are directly comparable: actor, store, order both
ways round, `delivered_status`, and both payment values. **Expected to fire occasionally** for the
same ordinary reasons (a COD bag handed over on a returned order, a bank transfer clearing after a
cancellation), which is why it is `warning` and not `critical`. If it fires on an order whose
financial row is non-terminal, that is the `GAP-257` shape and the wallet is worth checking against
`payments:reconcile`.

### The four rows added 2026-12-02 (owner decision `J23`, the tap plan charge binding), with their destination and reader

`app/Http/Controllers/TapPaymnetController.php` — *Tap plan purchase refused: the purchase intent
could not be recorded.* (2 of them, the two refusing arms of `planPayWithTap()`) and *Tap plan
activation refused: the payment does not match a recorded purchase intent.* (2 of them, the two
refusing arms of `planGetTapStatus()`).

**Why they exist.** `J23`: *"Bind provider-confirmed payments to the intended plan, merchant,
currency and server-owned payable amount."* Before it, `planGetTapStatus()` verified that a charge
was `CAPTURED` and then activated whatever plan the RETURN URL named, at a price recomputed from
that same URL-named plan — so one genuine payment for the cheapest plan bought the dearest, on the
FIRST return rather than by replay. The charge is now bound to a `PlanPurchaseIntent` recorded at
initiation and keyed on tap's own charge id. **These four lines exist because the refusals do**:
before `J23` this rail had no refusal to record.

**Which refusal is which, and why an operator needs the distinction.** The return line's context
carries `state` (the intent outcome), `amount_verdict` (matches / underpaid / overpaid /
scale-unresolved / unreadable), `reason` and `recoverable`. The last two decide what a person should
do: an UNDERPAYMENT is the substitution attempt and its refusal is terminal, while an OVERPAYMENT
and an amount that looks like a MINOR-UNIT report are refused **recoverably** — the intent row stays
`pending` with a reason, so `PlanPurchaseIntent::unreconciled()` surfaces a captured payment that
activated nothing and a person can settle it. The minor-unit reason names owner question **`J5`**
first, before the 255-character cut, because a reader who sees only "amount mismatch" would go
looking for a fraudulent payment where the real answer is a currency-exponent fact nobody has read.

**What they carry, and what they deliberately do not** — `J63`'s rule: the state, the verdict, the
server's own reason, and the purchaser's user id. No credential, no provider payload, no payment
instrument. The amounts that appear inside the recorded `failure_reason` are the platform's own
figures about its own plan, never the buyer's instrument.

**Expected population.** The initiator lines fire where the purchase-intent record is absent, which
is **every installation that has not run that migration** — it is development and test only today.
That is deliberate and is `J23`'s one cost on this rail: a Tap plan purchase refuses rather than
completing unbound, and it refuses at INITIATION so no money moves (`D-33`'s lesson, that a refusal
on the return lands after the provider may already have captured). If these lines appear in volume,
the remedy is the migration, not the guard.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). They are read
when a merchant reports a Tap plan purchase that took money and activated nothing, alongside
`PlanPurchaseIntent::unreconciled()` and `tests/Feature/Security/TapPlanChargeBindingTest`, which
drives every case of the binding over the real routes. The case COUNT is deliberately not
quoted: a figure duplicated into a second place is only safe if something checks it, and
nothing checks this sentence — it said "fourteen" against a real sixteen within the same
session, two cases having been added by the self-review of this very change.

**One `info` line sits beside them and is deliberately NOT in this inventory**, because `info` is
below its floor and because the line is on the SUCCESS path: *"Tap plan activation: the captured
amount was not reported, so only the intent binding applied."* It records that the secondary amount
control could not run — tap's charge-object field names cannot be confirmed from this environment —
and `GuardsPlanActivation::refusePlanActivationReplay()` sets the level rule for exactly this shape:
*"logging it at warning would put the success path into whatever anybody alerts on."*


### The row added 2026-12-02 (owner decision `J4`, the shared tap capture predicate), with its destination and reader

`app/Http/Controllers/BenefitPaymentController.php` — *Benefit plan activation refused: the charge
did not capture.*

**Why it exists.** `call_back()` is the SaaS plan return for Benefit, and until `J4` it gated on the
ACQUIRER's approval code rather than on tap's own charge state. Two consequences, and the second is
why this row exists: an authorised-but-uncaptured charge carries that approval, so the rail could
activate a subscription from which no money had moved; and **a refusal recorded nothing at all**, so
a merchant reporting "I paid and the plan did not activate" left an operator with no reason to read
and no reference to reconcile. The gate is now
`App\Support\Payments\TapChargeCapture::isCapturedStatus()`, shared with the storefront Benefit
branch and the Tap plan rail, and this line names the state that refused.

**What it carries, and what it deliberately does not** — `J63`'s rule applied to a sibling rail:
*"keep necessary sanitized diagnostic information in authorized operator logs. Never expose
credentials, sensitive provider payloads or customer payment data."* The context is the charge's
state name, which comes from tap's own fixed vocabulary (`App\Package\Reference::$CHARGE_STATUS`),
the plan id, the purchaser's user id, and the charge reference. No secret key, no gateway free text,
no payment instrument. The MERCHANT-facing sentence is unchanged and stays generic.

**Expected to be rare and to mean a real payment problem:** a declined, abandoned, voided or
timed-out charge arriving at the return, or a body this rail cannot read. Note that paid activations
on Benefit are refused ABOVE this by `RefusesDeferredGateway` (owner decision `D-33`), so the
reachable population here is the zero-price branch and any payment that was in flight when that
deferral landed — which is exactly the population an operator would otherwise never hear about.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). It is read
when a merchant asks why a Benefit plan purchase activated nothing, alongside
`tests/Unit/Payments/SharedCapturePredicateTest`, which pins the predicate in both directions and
the three rails that share it.


### The row added 2026-12-01 (`P01-B1`/`P01-B2`, the status-change webhook sink), with its destination and reader

`app/Http/Controllers/OrderController.php` — *Status Change webhook skipped: no store could be
resolved for the order.*

**Why it exists.** The status-change webhook used to look its sink up by `getCurrentStore()` — the
CALLER's selected store — while the payload is the order's own detail. `OrderPolicy::allow()`
returns true on `isPlatformAdmin()` before it compares stores, so the platform operator legitimately
changes any store's order status, and the order's customer name, address, e-mail, phone, line items
and totals were POSTed to whichever store the operator happened to have selected. The sink now comes
from `$d_order->store_id`, and this line is the arm where **neither** the order's store nor a
current store resolves: the webhook is skipped rather than guessed.

**It is the same shape as `Utility::paymentWebhook()`'s**, which was given this repair under
`P1-ORD-01` for the New Order webhook and whose own skip lines are already in this inventory. The
Status Change sink beside it was missed.

**Expected to be rare and to mean a data problem rather than a user error:** an order row whose
`store_id` is null, read by a caller with no current store. That is why it is `warning` and why the
status change itself still succeeds — the order's state is not held hostage to a webhook.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a merchant asks why a status change fired no webhook, or alongside
`tests/Feature/Security/StatusChangeWebhookGoesToTheOrdersStoreTest`, whose two cases pin the sink
to the order's store and the merchant's own path to their own endpoint.


### The two rows added 2026-12-06 (`SAAS-003` plan-request refusals and `J45` announcement audiences), with their destination and reader

`app/Services/StoreNotificationService.php` — *a declined plan request could not be shown to the
merchant: no store*; and `app/Support/Control/PlatformChangeLog.php` — *PlatformChangeLog could not
read which subjects carry an action*.

**Both were added by the Phase 06 lane and both went undeclared for a whole working block, which is
the lesson worth more than the rows.** `tests/Feature/Security` is in no lane's per-slice set, so
this ratchet fired on nobody until the directory was run deliberately. Two added lines, found by
running the suite rather than by the change that added them — the same shape as the four tenancy
censuses the same branch left red. **A new log line is a census edit, and this census takes two
seconds.**

**Why the first exists.** `StoreNotificationService::planRequestDeclined()` writes the
merchant's in-product notification when the operator refuses a plan request, and a notification row
needs a `store_id`. The method takes the merchant's `current_store` and falls back to any store they
own; if there is neither, the merchant genuinely has no storefront to be notified in, so the method
returns null and this line records that a refusal the operator DID issue was never shown to the
person it concerns. **That is a real support case and not noise:** the operator sees "declined", the
merchant sees nothing, and without this line the two reports cannot be reconciled. It carries the
merchant id and nothing else — no plan, no reason, no prose the operator typed, because the reason
is the operator's own words about an account and belongs in the notification rather than in a log.

**Why the second exists.** `PlatformChangeLog::subjectsWithAction()` answers "which of these
subjects carry this action" in one existence query, for the operator's announcement screens
(`MaintenanceAnnouncements`, two call sites). It fails **closed-to-nothing**, like every other read
in that class: an unreadable change log answers *"none of them"* and logs. The line is the only
record that the answer was an error rather than a fact, and it carries the subject type, the action
and the exception message.

**AND THE FAIL-CLOSED DIRECTION IS WHY THIS LINE MATTERS MORE THAN ITS SIBLINGS.** A caller that
used `subjectsWithAction()` as a GUARD would, on an unreadable log, be told nothing had ever been
published and would let a published announcement be retargeted — the defect `J45` closed. The guard
therefore carries a second source (`MaintenanceAnnouncements::audienceIsFrozen()` also reads the
row's own `is_published` flag, and its docblock records why), so this line is the trace that the
first source was unavailable and the second one carried the decision alone.

**Both are `warning` and not `critical`.** Neither loses money or crosses a tenant boundary: the
first is a notification that could not be addressed, the second is a degraded read with a declared
fallback and a second source behind it.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). The first is
read when an operator reports that a merchant says they were never told their request was refused;
the second when an announcement screen shows an audience that disagrees with the change log, which
is exactly when knowing the log was unreadable changes the diagnosis.

### The two rows added 2026-12-01 (`MARKET-002`, the `package:seed` guard), with their destination and reader

`app/Support/Modules/ModuleSeedGuard.php` — *a package name that is not a plain module name was
refused before it reached a path or a command line*, and *a module enable was refused because its
installer expects a role this platform does not have*.

**Why they exist.** `ModuleController::enable()` runs a vendored package's seeder through
`Artisan::call('package:seed <name>')`, and **38 of the literal `Role::where('name', …)->first()`
sites across 36 packages under `packages/workdo/` dereference that lookup with no null check** —
measured, and asserted in both directions by `tests/Unit/Modules/VendoredSeederRoleLookupCensusTest`
(40 sites in 38 of the 217 seeder files; `admin` 35, `super admin` 4, `company` 1). On an
installation without the role each names, the enable was a **fatal error**. The guard refuses
before running anything, and a refusal that leaves no record is a refusal a reader cannot
reconcile against the operator's report that "enabling the app did nothing".

**Both lines carry the module name, and the role line carries the missing roles.** That is the whole
actionable content: the operator is told on screen which role to create, and the log says which
package asked for it, so the two halves can be matched afterwards.

**The thrown and non-zero-exit arms log at `error`, not here.** `Log::error` is outside this
document's declared census (`SecurityLogInventoryTest::LEVELS` is `critical` and `warning`), and
those two arms deliberately keep the exception's own text **out of the operator's screen** and in
the log, because a seeder's message can carry a SQL statement and column values while the screen is
reachable by a permission-holder rather than only by the platform owner.

**Expected to fire for an ordinary reason: a fresh installation that has no `admin` role yet.** That
is why both are `warning` and not `critical`, and why the guard **creates no role** — which
permissions a new one would carry is a business rule, not a guard's decision.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). These are read
when an operator reports that a module would not enable, or alongside
`tests/Feature/Modules/ModuleSeedGuardTest` when somebody asks what the guard refused and why.

**A CORRECTION TO THIS DOCUMENT'S OWN CONVENTION, made the same day and worth recording.** These
two rows first carried a PARAPHRASE in the description column (*"module seeding: a package name
that is not a plain module name was refused…"*). The column is the **literal log message**, because
`resync-observability-inventory.py` identifies a row by `(file, message)` — the parts that do not
move.

**And this entry is why the whole table was re-keyed on 2026-12-01.** As written, the paragraph was
a complaint that one of two instruments could not see a paraphrase: *"a paraphrase passes
`SecurityLogInventoryTest`, which keys on `file:line`, and is invisible to the tool, which then
reports the row as 'document has 1 row, source has 0 lines'."* Found by running the resync script
rather than by the ratchet — which is to say, found by the thing that used the right key. The
ratchet now uses it too, so a paraphrase fails the test instead of only confusing the tool.


### The row added 2026-11-30 (`GAP-389` door 3, the relay channel gate), with its destination and reader

`app/Http/Controllers/PaymentController.php` — *Storefront gateway return refused: the store does
not offer the relay payment channel its stored checkout names.*

**Why it exists, and why it is the one line of the three doors that needed one.** The other two
relay gates answer `$this->error()` — HTTP 200 with `{status: 0}` and the refusal sentence in the
body — so the caller is told, on the spot, in words. This door answers a **302 to the store's
checkout page with a flash**, which is the right envelope for a browser mid-redirect from a hosted
gateway and the shape of the five refusals beside it, but a flash is gone on the next page view and
carries nothing a merchant could reconcile against. Without this line a refusal here would leave no
record at all of a checkout that was stopped — and this is the handler `store.payment.status`, which
`app/Services/PaymentService.php` names 48 times as a `return_url`, `cancel_url` or `callback_url`.

**It carries both stores on purpose.** `route_slug` is the url the shopper arrived on and
`stored_slug`/`store_id` are the store the order would have been written to; those differ whenever a
return URL names a different tenant from the checkout, which is measured and is exactly why the gate
judges the second one. A reader who sees them disagree is looking at a cross-store return, not at a
merchant who forgot to switch a toggle on.

**Expected to fire, rarely, for an ordinary reason: a merchant switched the channel off while a
checkout was in flight.** That is why it is `warning` and not `critical`, and why the refusal is
written to consume neither the stored state nor the 48-hour gateway-return claim — the shopper
completes the same checkout the moment the channel comes back.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact.** Nothing on this platform alerts anybody (`J42`). This is read
when a merchant asks why a shopper could not finish, or alongside
`tests/Feature/Security/RelayChannelOrderGateTest` when somebody asks what the gate refused.


### The six rows added 2026-12-02 (`J57`, the COD collection and settlement workflow), with their destination and reader — **and one row REMOVED**

`app/Services/OrderFinancialService.php` — *Refused to credit a cash-on-delivery order with no
authoritative collection evidence.*

`app/Http/Controllers/OrderController.php` and `app/Http/Controllers/Api/DashboardController.php` —
*COD settlement refused: no authoritative cash-collection evidence* (one each; the two payment-status
doors).

`app/Http/Controllers/CodCollectionController.php` — *COD collection recording attempted while the
mechanism is unavailable* and *COD collection could not be written although the event was
verifiable*.

`app/Services/CodCollectionService.php` — *COD collection refused: the event could not be written*.

### The eleven rows added 2026-12-05 (owner Decision 1 / `J330`, the exchange-difference collection rail), with their destination and reader

**Nine `warning` and two `critical`.** `J330` built the collection direction of an exchange — the
case where the replacement costs MORE than the credit and the customer owes the difference. Before
this ruling that direction had no rail at all: the exchange was recorded `collection_due` and
nothing on the platform could ask for the money, accept it, or confirm it. The ruling requires that
*"until the difference is genuinely settled"* the state shown is honest, and that an obligation is
**never** treated as collected merely because it was recorded. Both of those are claims about state
transitions that a log line is the only trace of when the transition fails.

| | |
|---|---|
| **the two `critical` lines** | `app/Services/ExchangeDifferenceCollection.php` :: *An exchange difference was paid and could not be recorded as settled* · `app/Services/OrderExchange.php` :: *A collected exchange difference could not be recorded on the exchange* |
| **level** | `critical`, both |
| **destination** | the application log, the same channel and retention as every other row in this table. No new sink. |
| **reader** | a human, the same day. These two are the ONLY rows of this group that mean the platform holds the customer's money and cannot say so. |
| **why `critical` and not `warning`** | Everything else on this rail fails CLOSED and costs nobody anything: a request that cannot be written is a request nobody made, and a replacement that cannot be cleared stays withheld. These two fail **after** a provider has confirmed a capture, so the money has moved and the obligation still reads as outstanding — the shopper is shown *"awaiting payment"* for something they have paid, and the merchant may withhold a replacement they should hand over. Neither can be corrected by retrying the payment, which is exactly the case this document reserves `critical` for. Both carry the request id, the exchange id, the store, the provider and the provider's reference, which is everything a person needs to settle the row by hand. |
| **they cannot become noise** | Both sit in a `catch` over a single conditional `UPDATE` keyed on a primary key, or on a zero-rows-matched result from one. In a healthy installation neither fires, and `J330ExchangeDifferenceCollectionTest` drives the success path of both. |

| | |
|---|---|
| **the nine `warning` lines** | `app/Services/ExchangeDifferenceCollection.php` :: *An exchange payment request could not be recorded; nothing was asked of the customer* · *A payment was confirmed against a closed exchange payment request; nothing was settled* · *A capture recorded against another store was presented to pay an exchange difference* · *Whether an exchange replacement may be released could not be read; it was withheld* · *The payment request governing an exchange could not be read* · *The payment requests against an order could not be listed* · *The outstanding exchange payment requests of a shopper could not be read* — and `app/Services/OrderExchange.php` :: *An exchange collection was reported without authoritative confirmation; nothing was settled* · *A collected exchange difference matched no collection that was still due* |
| **level** | `warning`, all nine |
| **destination** | the application log, the same channel and retention as every other row in this table. No new sink. |
| **reader** | whoever reads the merchant's log on their behalf, and a reviewer reconstructing one exchange. Every line carries `store_id` and the exchange or request id; none carries a payment credential, a card detail or any customer field beyond the id already on the order. |
| **the two that are SECURITY signals rather than fault reports** | *A capture recorded against another store was presented to pay an exchange difference* fires when a provider reference that `order_gateway_references` attributes to a DIFFERENT store is offered to settle this store's obligation. That is the cross-tenant payment attribution the ruling names, and the refusal is silent to the caller by design, so this line is its only trace. *An exchange collection was reported without authoritative confirmation; nothing was settled* fires when something hands `OrderExchange::settleCollectionFrom()` an outcome that is not a genuine settlement — the only way that call can be reached without a provider reference, since the outcome type refuses to be constructed without one. Both are *a control fired*, which is the level's stated purpose. |
| **the three read failures** | *The payment request governing an exchange could not be read*, *The payment requests against an order could not be listed* and *The outstanding exchange payment requests of a shopper could not be read* each back a SCREEN and fail to an empty answer, so without the line a shopper or merchant sees an exchange with no payment state and no indication that the question could not be answered — the same argument as the sibling *"The exchanges recorded against an order could not be listed"* row above. |
| **the fail-closed pair** | *An exchange payment request could not be recorded; nothing was asked of the customer* and *Whether an exchange replacement may be released could not be read; it was withheld* are both refusals that came from a failed read rather than from a rule. The second is the one worth reading twice: it withholds a replacement, which is a merchant-visible consequence of a database error, and a merchant who cannot explain why a release is blocked would otherwise have nothing to look at. |
| **the reconciliation line** | *A payment was confirmed against a closed exchange payment request; nothing was settled* and *A collected exchange difference matched no collection that was still due* both mean a confirmation arrived for something that is no longer outstanding — a declined request paid anyway, or a second confirmation of a settled one. Neither is an error on the platform's part and neither changes a row, but both describe money whose obligation does not exist, so a person has to decide whether to refund it. |
| **they cannot become noise** | Seven of the nine are in `catch` blocks over a single indexed read or write. The remaining two fire only on a state that the ordinary flow cannot produce. |

**The rail's ordinary refusals are NOT logged**, on the same reasoning as `J41`'s section above:
a merchant who asks for a difference on an even exchange, or a shopper who answers a request that
is no longer theirs, gets a named state and a worded sentence
(`OrderController::exchangeCollectionMessage()`), not a log line.

### The four rows added 2026-12-05 (`J270`'s merchant door, and the financial-claim ledger), with their destination and reader

**THIS SECTION EXISTS BECAUSE THE GATE WENT RED ON THE INTEGRATOR, NOT IN THE LANE.** Both pairs
below were written on branches that merged cleanly and whose own slices were green;
`tests/Feature/Security` is in no lane's per-slice set, so the first run that saw them was the
integration gate, two merges later. That is now the third recorded instance of the same shape in
this document — an addition, a removal and now a merge — and it is the argument for the rule rather
than for the rule's wording: **a `Log::` call added anywhere under `app/` is an edit to this file**,
and a lane that cannot run `tests/Feature/Security` should say so rather than assume its slice
covers the ratchets.

**TWO FOR THE MERCHANT RECORDING DOOR OVER THE ADMIN API** (`J270`).
`app/Http/Controllers/Api/CodCollectionRecordingController.php` is the merchant's own app reaching
the surface `CodCollectionController` gives the panel, and its two `warning` lines are the exact
counterparts of that controller's two, for the third door:

- *COD collection recording attempted over the admin API while the mechanism is unavailable* —
  **destination:** the default `stack` channel, as every row here. **Reader: the platform operator,
  with a reader TODAY rather than in principle**, for the same reason its courier counterpart has
  one: `cod_collection_events` exists in no environment, so every merchant who tries gets this
  refusal and the count of these lines is the measure of demand for the GATE F promotion. It
  carries the order, the store, the acting merchant and the gate by name. Unlike the courier door
  it uses the PANEL's sentence rather than the driver's short one, because the principal here is a
  merchant who can act on "GATE F" and a driver is not.
- *COD collection could not be written over the admin API although the event was verifiable* —
  **reader: the platform operator.** The rules passed and the INSERT did not, the designed cause
  being the table's `unique('order_id')` already holding an event — which is what makes a REPLAYED
  recording a refusal rather than a second collection. **The sentence the merchant is shown is now
  chosen by a READ rather than assumed**: until 2026-12-05 every failed write here answered *"This
  order already has a recorded cash collection"*, which is false in the cross-store case, where the
  index holds a row for the same `order_id` under a different store and this door's own lookup
  (order AND store) finds nothing. `CodCollectionService::writeFailureMessage()` is the single
  definition, so the log line and the merchant's sentence cannot drift apart.

**TWO FOR THE FINANCIAL EVENT CLAIM LEDGER.** `app/Support/Events/FinancialEventClaim.php` is the
once-only guard in front of effects that move money, and both lines fire on the paths where the
guard itself could not finish:

- *a financial event claim could not be completed* — **destination:** the `stack` channel.
  **Reader: the platform operator, as a reconciliation signal.** The effect ran and the ledger row
  could not be stamped `completed_at`, so the claim stays open: a replay of the same event will be
  refused rather than re-applied, which is the safe direction, but it means an operator reading a
  run of these on one event type is looking at effects that happened and are not recorded as
  having happened. It carries the event type, the key and the driver's message.
- *a financial event claim was released after a failed effect* — **reader: the platform operator.**
  The complement: the effect failed, so the claim was deliberately released to let a retry through.
  This one is not an error — it is the compensating action succeeding — and it is logged at
  `warning` rather than `info` on purpose, because a release is the only moment at which a
  money-moving event becomes repeatable, and the operator should be able to find every one of them.

### The two rows added 2026-12-06 (`GAP-407` / `J67`, the part-payment capture reconciliation), with their destination and reader

**Destination.** Both go to the application's default channel, so they reach the platform
operator's log and nothing else. Neither is shown to a merchant or a shopper, and neither carries a
reference, an amount or a customer identifier — only ids and a reason.

**Reader, and what each one means.** They are the two fail-safe exits of the reconciliation that
closes `GAP-407`: a capture claimed above a partial-payment settle branch is moved to
`GatewayReference::SETTLED_BALANCE` by the branch that settled the balance, so the merchant's
review queue stops listing a row they could never clear. Both lines mean *the reconciliation did
not happen*, and in both cases the capture STAYS VISIBLE in that queue — which is the wrong-way-safe
direction, and the reason neither is an `error`.

| line | what it says, and what the reader does |
|---|---|
| `ResolvesPendingPartialPayment` — *Gateway capture not reconciled: the settled balance belongs to another store.* | The capture claim's store and the settled balance row's store disagree. Today they cannot — each handler settles the balance for the store it resolved the checkout state for — so this line means a genuine defect in a handler, not a merchant action. The operator reads it as *a code path has diverged*; the capture is left in the queue rather than reconciled across tenants. |
| `GatewayReference` — *Gateway capture not reconciled against a settled balance.* | The UPDATE itself threw. The money has already arrived and the balance is already settled, so the only thing lost is the queue tidy-up; letting it throw would have turned a cosmetic row into a 500 after the charge. The operator reads it as *check the `order_gateway_references` table*, and the merchant sees the pre-existing behaviour — one unresolved capture to follow up. |

**NEITHER LINE CAN REPORT A WRONG RECONCILIATION, which is the asymmetry worth stating.** The only
thing a silent failure here can produce is a queue entry that did not need to be there. The
opposite error — a capture reconciled when it should not be — is refused by the service rather than
logged: a bound row, a `rejected` row and another store's row are all left exactly as they are, and
`PartialPaymentCaptureQueueTest` asserts each of those three refusals.

### The three rows added 2026-12-03, with their destination and reader

**TWO FOR THE AUTHORIZED COURIER CONFIRMATION SURFACE** (`J270`, owner ruling 2026-12-03). The
ruling required *"the missing authorized courier confirmation surface"*, and
`app/Http/Controllers/Api/CodCourierConfirmationController.php` is it. Its two `warning` lines are
the exact counterparts of `CodCollectionController`'s two above, for the other door:

- *COD courier confirmation attempted while the mechanism is unavailable* — **destination:** the
  default `stack` channel, as every row here. **Reader: the platform operator, and this one has a
  reader TODAY rather than in principle** — `cod_collection_events` exists in no environment, so
  **every** legitimately assigned courier gets this refusal, and the count of these lines is the
  measure of demand for the GATE F promotion. It carries the order, the store, the courier and the
  gate by name. **AND IT IS NOW THE ONLY PLACE THAT DETAIL GOES:** the sentence returned to the
  driver was reduced to *"Cash collection recording is not available yet."* on the same day (F7 of
  the 2026-12-03 review — the previous wording named GATE F, "the owner" and a pending migration to
  the least-trusted principal class on the platform), so an operator reading this log learns
  strictly more than the driver's screen says, which is the right direction.
- *COD courier confirmation could not be written although the event was verifiable* — **reader: the
  platform operator**, and it means what its counterpart means: the rules passed and the INSERT did
  not, so the most likely cause is the table's `unique('order_id')` already holding an event for
  this order. One event per order is deliberate; a run of these lines on one order says somebody is
  re-confirming, and the driver is told so.

**ONE FOR THE CHECKOUT SHIPPING REPAIR, AND IT ARRIVED IN A COMMIT THAT LEFT THIS GATE RED.**
`app/Http/Controllers/NMIPayController.php` — *Checkout: client-supplied shipping_final_price
discarded (server value used)*. **Destination:** the `stack` channel. **Reader: the platform
operator, as a tamper signal.** The handler recomputes the shipping component server-side and uses
its own figure; this line fires when the posted one disagreed, so a sustained run of it on one store
means a client is sending a shipping price the server does not agree with. **WORTH RECORDING AS A
PROCESS FACT:** the line was added in `1b7e28771` and this inventory was not, so a REQUIRED CI gate
went red on a commit whose own subject was a different repair — the same shape this document records
for a REMOVAL two sections above. A `Log::` call added anywhere under `app/` is an edit to this file.

**ONE ROW WAS REMOVED AND THAT IS THE PART TO READ, because a removal breaks a ratchet as surely as
an addition and reads as a tidy-up.** *COD collection refused: the amount collected does not settle
the order* no longer exists as a MESSAGE. The amount rule did not go anywhere — it moved into
`CodCollectionService::refusalFor()`, which RETURNS the sentence so the recording door can show the
merchant which of the four approved fields is wrong. It is now carried in the `reason` key of the
surviving *COD collection refused: the event is not verifiable* line, so nothing is lost from the
trail; what changed is that one message no longer appears in `app/`.

**Why they exist.** The owner's `J57` ruling withholds money, and like `J20` above it the decision
is INVISIBLE to the person it affects: a merchant marks a COD order paid, the request succeeds, and
the wallet simply does not move. The owner's decision of 2026-10-24 requires a verified cash
collection event before a COD order settles, and the predicate implementing it
(`PaymentVerificationService::codMayBeSettled()`) had **zero callers in `app/`** until `J57` — so
the first of these lines is also the first observable evidence that the rule is being applied at
all.

**The credit refusal is the money one.** It carries the financial id, the order, the store, the
`payment_type`, the machine-readable `reason` (no event recorded · the recorded event does not
settle this order · the evidence is not of an authoritative kind) and whether the collection
mechanism is available at all. Those five reasons are not interchangeable: *no event recorded* with
`mechanism_available: false` is the expected steady state until the owner promotes the
collection-events migration, while the same reason with `mechanism_available: true` means a merchant
has a recording surface and did not use it. **It is expected to fire, constantly, today**, which is
why it is `warning` and not `critical`.

**The two door lines are the audit trail of a REFUSED request** and can only fire once the mechanism
is available — before then the doors still write `payment_status` (decision `J20`: a genuine late
payment must stay recordable, and with no table a merchant has no alternative route). They carry
both payment statuses and the actor, so a refused settlement can be reconstructed and, if it was
genuine, followed by a recorded collection.

**`COD collection recording attempted while the mechanism is unavailable` is for the OPERATOR, not
the merchant,** and it is the one worth counting: it measures demand for a feature held behind
GATE F. A rising rate is the argument for promoting the migration.

**`COD collection could not be written although the event was verifiable` should essentially never
fire.** The door asks `refusalFor()` and `isAvailable()` before it, so reaching this means a write
failed for a reason neither names — a unique-index collision on `order_id` being the designed one,
since the draft schema permits exactly one event per order and partial collection is a concept this
product does not have. The service's own paired line names that cause.

**Destination.** The default channel, as every other row in this inventory.

**Reader: a human, after the fact; nothing alerts anybody (`J42`).** The credit refusal is read by
the merchant's own operator when a merchant asks why a COD order is marked paid and the balance did
not move; the recording-attempt line is read by the platform operator when deciding whether
`J271`'s accounting question and the migration are worth taking.


### The five rows added 2026-11-29 (`J39` and `J20`, the two money rulings), with their destination and reader

`app/Services/OrderFinancialService.php` — *Refused to credit a settled order; its goods were
cancelled or returned.* and *Crediting a financial record whose order row could not be read; the
historical total was used.*

`app/Services/RefundIntegrityService.php` — three lines, all *Refund entitlement fell back to the
order total: …* (no readable lines · a line is not an array · no line records what it lost).

**Why they exist.** Both of the owner's money rulings of 2026-11-29 make a decision that is
INVISIBLE to the person it affects. `J20` withholds a wallet credit for a cancelled or returned
order, and `J39` caps a refund at what came back; in each case the merchant's figure simply does
not appear, and a merchant who cannot tell why cannot ask the right question. `markFinancialAsPaid()`'s
existing terminal-row refusal already logs for exactly this reason, in as many words: *"so a
merchant's refused correction is reconstructible"*. These follow it.

**The refusal line is the money one.** It carries the financial id, the order, the store, the
`delivered_status`, the `return_price` and the entitlement state — enough to decide after the fact
whether a withheld credit should be restored through `StoreFinanceController::addBalance()`, which
is the deliberate route and needs an explicit amount and a reason. **It is expected to fire** for
ordinary reasons (a COD bag handed back on a returned order, a bank transfer clearing after a
cancellation), which is why it is `warning` and not `critical`: it is the audit trail of a permitted
request whose wallet did not move, not a fault.

**The two fallback lines are the opposite: they say a CONTROL DID NOT APPLY.** `J39`'s ceiling is
computed from the order's own per-line `refunded_value` counters, and when those cannot be read the
limit falls back to the ORDER TOTAL — the pre-ruling ceiling — deliberately, because capping a
legacy refund at 0.00 would make it unpayable. That fallback is null-permissive by design and is
therefore the one thing in this family worth COUNTING: a rising rate means refunds are being capped
more loosely than the ruling intends. On MySQL it is reachable by SIZE as well as by age, because
`orders.product_json` is `text()` and `strict => false` truncates it silently past roughly 792
lines (`tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php` §F).

**The order-unreadable line is DEFENSIVE and should essentially never fire.** A
`store_order_financials` row cannot outlive its order — `fk_order_financial_order` is
`cascadeOnDelete()`, measured on InnoDB — so the only shape that reaches it is an order and its
financial row naming different stores. If it fires, that is a data disagreement worth investigating
in its own right, and the credit it accompanied was taken off the historical snapshot rather than
off the order's current worth.

**Destination.** The default channel, as every other row in this inventory.

**Reader: the merchant's own operator, after the fact, not an alert.** Nothing on this platform
alerts anybody (`J42`), so these are read when a merchant asks why a figure is missing, or during a
wallet reconciliation against `payments:reconcile`.

### The six rows added 2026-12-02 (the refund remediation of `I6` / `J1`), with their destination and reader

`app/Services/RefundIntegrityService.php` — *Refund recorded as approved but NOT settled: the
provider answer is not a settlement.* (`warning`), *Refund NOT recorded as settled: the provider
settled something other than this refund.* (**`critical`**), *Refund entitlement was reduced by what
this order has already refunded.* (`warning`), *Refund entitlement is nil: this order has already
been refunded in full.* (`warning`) and *Refund entitlement could not read what this order has
already refunded; the bound was not reduced.* (`warning`). Plus
`app/Services/Payments/Refunds/RefundDriverRegistry.php` — *A registered refund driver could not be
constructed; the payment type is treated as having none.* (**`critical`**).

**DESTINATION AND READER: the same as the three `J39` rows below — the platform log, read by whoever
is reconciling a merchant's refunds, and there is no screen.** That is stated rather than implied,
because `RefundIntegrityService::awaitingSettlement()` was written as the *"destination"* for this
family's refusals and **has no production caller and no view** (`GAP-1111`'s sibling finding). A
`PENDING` refund outcome therefore appears on no surface at all, and these lines are the only place
such a refund is visible.

**THE TWO `critical` ROWS ARE THE ONES TO ALERT ON, and neither can fire today.** *The provider
settled something other than this refund* fires when a refund driver reports a settlement whose
amount or currency is not the one it was asked for — `I6`'s *"Respect provider capabilities,
original captured payments, currency, partial refunds"* as a gate rather than a rule (`GAP-1108`).
*A registered refund driver could not be constructed* fires when a driver is in the registry and
`app()` cannot build it, which means a rail the platform believes it has is not there and every
refund on that type is silently taking the no-driver path (`GAP-1115`). **`RefundDriverRegistry` is
empty**, so both are unreachable until the first driver lands — which is exactly why they are
written now: the first driver's author should not also have to invent the observability.

**THE THREE `warning` ROWS ABOUT PRIOR REFUNDS ARE EXPECTED TO FIRE, and the middle one is the money
one.** *Refund entitlement was reduced by what this order has already refunded* carries the bound
before and after, the source of each and the figure subtracted, which is enough to reconstruct the
arithmetic after the fact; `GAP-1103` measured 1080.00 paid against 540.00 collected before it
existed. *Is nil: already refunded in full* is its terminal form and is the refusal a merchant sees
(*"This order has already been refunded in full"*, translated in both languages) — it is `warning`
rather than `critical` because a fully refunded order being refused a second payout is the control
working. *Could not read what this order has already refunded* is the one that means a control was
NOT applied: the subtraction failed open, so the bound stands unreduced. It needs a reader, because
failing open is the right direction for a merchant's finance screen and the wrong one for a money
bound, and the only thing that makes it safe is that no shipped door creates a second refund row per
order (asserted by `RefundCumulativeCapTest`).

### The three rows added 2026-11-30 (the owner's `J39` TAX ruling), with their destination and reader

`app/Services/RefundIntegrityService.php` — *Refund entitlement was bounded by the amount recorded
as paid.* (RENAMED from *… by the total recorded for the order* on 2026-11-30 by the owner's `J39`-b,
which changed WHICH figure bounds a refund — see the section below), *Refund entitlement withheld the
tax: the recorded tax is not a number.* and *Refund entitlement withheld the tax: the order records
no total to bound it by.*

**Why they exist.** The owner extended `J39` on 2026-11-30: *"A full refund must include the
applicable tax actually paid by the customer … Never refund more than the eligible amount actually
paid."* So a whole-order return's ceiling is now goods + shipping + `orders.tax_price`, bounded by
the total the order records as charged — and all three of those sentences describe a decision that
is INVISIBLE to the merchant it affects, which is the same reason the five rows above this one
exist. A merchant whose figure was reduced, or who expected the tax back and did not get it, cannot
otherwise ask the right question.

**The BOUND line is the money one, and it is EXPECTED to fire.** `goods + shipping + tax` exceeds
what the order records as charged in two ordinary, non-faulty shapes, and the line names which:
INCLUSIVE-TAX PRICING on a guest order (`Cart::cart_list_cookie()` records the tax and does not add
it to the charge, while `Api\ApiController::cart_list()` adds it unconditionally — both were read),
and an UN-PRORATED COUPON, the lines being stored pre-coupon while `final_price` is post-coupon. It
carries the computed ceiling, the recorded total and all three components, which is enough to
reconstruct the arithmetic after the fact. `warning`, not `critical`: the bound doing its job is
not a fault. It is worth COUNTING per store, though — a store whose every refund trips it is a
store on inclusive pricing, and that is a product fact somebody should know.

**The two WITHHELD lines say a control could not be applied**, and they are the pair to the three
fallback lines above. *Not a number* should essentially never fire on production MySQL: under
`strict => false` the engine COERCES a non-numeric write into the `double` at write time, so the
branch is measured UNREACHABLE there (§H.6 of
`tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`) and is reached only by an
engine with type affinity, i.e. the suite's SQLite. If it ever does fire in production, the tax
column holds something no order writer put there. **AND UNTIL 2026-11-30 IT COULD NOT FIRE FROM THE
LIVE CALLER ON ANY ENGINE**, which is a different fact and was corrected by the owner's `J39`-d:
`Order::$casts` casts `tax_price` to float before `is_numeric()` sees it, so the only shape that
reached the branch was a `DB::table()` stdClass — which this harness and the suite pass, and
`RefundAmonut()` never does. The service now reads the raw stored attribute for a persisted model,
so the line is reachable from the product; the ENGINE statement above is unchanged. *No total to bound it by* is the `GAP-294` shape
— orders really do carry a NULL `final_price` — and it is the honest one to count: the tax is
withheld because "never more than actually paid" cannot be checked against a charge that was never
recorded, so a rising rate means taxed refunds are being under-paid for a data reason upstream.

**Destination.** The default channel, as every other row in this inventory.

**Reader: the merchant's own operator, after the fact, not an alert** — `J42` again. Read when a
merchant asks why a refund was reduced, or why a tax-inclusive order did not refund its tax.


### The six rows added 2026-11-30 (the owner's `J39`-b, batch five), with their destination and reader

`app/Services/RefundIntegrityService.php` — *Refund entitlement is nil: the order records no payment
to refund.*, *Refund entitlement was bounded by the amount recorded as paid.* (the rename above),
*Refund entitlement could not read what was paid; the order total stood in.*, *Refund entitlement
bounded by the order total: the order has no financial record.*, *Refund entitlement read the first
of several financial records for one order.* and *Refund entitlement bounded by the order total: the
financial record states a payment but no amount.*

**Why they exist.** The owner's `J39`-b of 2026-11-30 replaced `orders.final_price` with
`store_order_financials.paid_amount` as the bound on a refund, after an independent financial review
measured a delivered, `Unpaid`, `cod` order admitting a **540.00** refund against a `paid_amount` of
**0.00**. The bound has FIVE outcomes and four of them are a decision the merchant cannot see: their
refund was refused, or reduced, or bounded by a figure that is not the one the ruling names. Each
line says which, with the order, the computed ceiling, the bound and its source.

**`is nil` IS THE REFUSAL, and it is the one to count.** It fires when the ledger says nothing was
ever collected, which is an ordinary state for a COD order nobody has marked paid — so it is
`warning`, not `critical`, and a store whose every refund trips it is a store that is not recording
its COD collections. That is a product fact somebody should know, and the merchant's own remedy
(record the payment, then refund) is in the refusal they are shown.

**The two `bounded by the order total` lines say the AUTHORITATIVE FIGURE WAS NOT AVAILABLE**, and
they are deliberately fail-open: the ledger table's migration backfills nothing and its writer
(`OrderObserver::created`) swallows its own failure, so "no row" means an order older than the table
or one whose observer threw — refusing those would refuse a legitimate refund on a real, paid,
historical order. Both are therefore worth COUNTING rather than alerting: a rising rate means
refunds are being bounded by what an order is WORTH rather than by what arrived, which is the
pre-ruling behaviour.

**`could not read what was paid` and `read the first of several` are DEFENSIVE and are `critical`.**
The first means the GATE F table is absent or unreadable — an unmigrated environment, where every
refund refusing would be worse than the old bound. The second means two ledger rows exist for one
order, which is enforced impossible three ways -- `createForOrder()`'s `$exists` guard, the
migration's `uq_store_order_financial_order` UNIQUE index, and that same index in the measured
production DDL -- so if it fires the schema is not the one this platform was measured on. The
LOWEST id is used, because summing could add a duplicate's figure to the bound and that is the only
direction that could over-refund.

**One line is deliberately NOT in this inventory:** `Refund amount completed with the tax the
customer paid`, in `settlementAmount()`, is `Log::info`. This census tracks `warning` and `critical`
only, and the completion is also recorded in the audit row (`tax_added`), which is the durable
record a reviewer wants.

**Destination.** The default channel, as every other row in this inventory.

**Reader: the merchant's own operator, after the fact, not an alert** — `J42` again.

### The four rows added 2026-11-30 (the SECOND independent financial review: `F1`, `F2`, `F3`, `F4`), with their destination and reader

`app/Services/RefundIntegrityService.php` — *Refund entitlement ignored the recorded payment: it is
in another currency.* (`critical`), *Refund entitlement is nil: no recorded amount bounds this
refund.*, *Refund entitlement bounded by the order total: the order records a payment the ledger
does not.* and *Refund tax withheld: the order charge does not decompose into its own components.*

**Why they exist.** The second independent review of `bcb23ad2e` returned DO NOT INTEGRATE, and
three of its findings were blocking. Each fix makes a decision a merchant cannot see, so each says
which decision it made and on what evidence. `docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md`
§7 carries the measurements.

**THE CURRENCY LINE IS `critical` AND IS THE ONLY ONE OF THE FOUR THAT MEANS TWO TABLES DISAGREE.**
`StoreCurrencyConversionService::convertStoreCurrentValues()` rewrites an order's money columns and
`orders.currency_code` and does not touch `store_order_financials`, so a refund was bounded by a
figure in the previous denomination: measured, an order converted to SYP (charged 7,020,000) settled
**540.00** off an untouched USD ledger row — an error that is a RATIO. The bound now falls back to
the order's own total and this line says so. It is `critical` rather than `warning` because it also
fires on a shape that is NOT a conversion: the two writers derive the code from different fallback
chains, so a store with no `defult_currancy` setting and a wallet in another currency disagrees with
nothing having happened, and takes the looser historical bound. A rising count on one store is that,
and somebody should look.

**`is nil: no recorded amount` IS A SECOND REFUSAL AND NOT A RENAME OF THE FIRST.** `is nil: the
order records no payment to refund` means the ledger says nothing arrived. This one means there is
no figure of ANY kind — a `paid`/`0.00` row beside a NULL or zero `final_price`, which
`createForOrder()` writes by construction for an order created `Paid` with no total (GAP-294). The
old guard was `$bound > 0`, so that shape applied NO bound at all and admitted its whole goods
ceiling. The two are separate lines because the merchant's remedy differs: record the PAYMENT for
the first, record the order's TOTAL for this one.

**`the order records a payment the ledger does not` IS FAIL-OPEN, like its two siblings, and it has
a named cause.** `markFinancialAsPaid()` returns before writing when
`SettledOrderRule::isSettled()` is true — the `J20` refusal of the WALLET CREDIT — so a COD order
whose line was returned and whose remaining total was then collected carries `orders.payment_status`
`Paid` beside `paid_amount` 0.00. Before this line existed that order's remaining goods were
**permanently** unrefundable, with advice to record a payment the platform refuses again. Worth
COUNTING: a rising rate means collections are not reaching the ledger.

**`Refund tax withheld: the order charge does not decompose` IS THE ONE OF THE FOUR THAT IS ABOUT
DATA RATHER THAN ABOUT A DECISION.** It fires when an order's goods, shipping, tax and coupon do not
add up to its own recorded charge in either way this platform knows how to charge tax — the
reachable cause being a prior settled refund having written `final_price` down. The conservative
answer is taken (no tax is added), and a money column that does not reconcile with its own
components is worth a `warning` even then.

**One more line is deliberately NOT in this inventory**, beside the completion's own: *Refund tax not
added: the order records the tax inside its line prices* is `Log::info`, because an inclusive-pricing
store trips it on every full refund and that is ordinary operation, not a signal.

**Destination.** The default channel, as every other row in this inventory.

**Reader: the merchant's own operator, after the fact, not an alert** — `J42` again, except the
currency line, which is a two-table disagreement an operator should chase.

### The row added 2026-11-24 (P06-2B review F9), with its destination and reader

`app/Support/Modules/ModuleAvailability.php:99` —
*ModuleAvailability could not read the enable flag; treating the module as available.*

**Why it exists at all.** `ModuleAvailability::isDisabled()` is the predicate behind
`DisabledModuleRouteGuard`: it answers whether an application has been switched off, and the guard
refuses that application's authenticated routes when it says yes. It is deliberately **fail-open** —
a database that cannot be read must not make every module's routes refuse — and until this row it
swallowed its `Throwable` with **no log at all**.

Independent review named the shape: its sibling at `PackageServiceProvider` logs `critical` for the
same class of failure, and this project's own P1-PLT-04 lesson was that a broken install *did not
fail, it DISAPPEARED*. An availability control that silently stops controlling is exactly that, so
it now says so while keeping the open direction.

**Where it lands:** the application log, via `Log::warning`, with `module` and `exception` so the
reader knows which application stopped being gated and why.

**Who reads it, and what they do.** The platform operator. This line means route-level enforcement
of the disabled-application boundary is **not happening** for the named module — the module's
authenticated routes are being served whatever its `add_on_managers.is_enable` says. The action is
to check that `add_on_managers` is readable (the message carries the database error), not to change
the module's flag. **It is never expected in normal operation**, so one occurrence is worth
investigating; it cannot be caused by a module simply having no row, which is a separate, silent and
correct "not disabled".

### The row added 2026-11-21 (ANA-009), with its destination and reader

**`StoreNotificationService::metricThresholdBreached()` — "Metric threshold alert could not be
recorded", `warning`, one line.** Fires when a merchant's own metric floor was breached, the breach
was computed correctly, and the NOTICE about it could not be written. The `try/catch` around it is
deliberate and matches its siblings in the same service: the alert runs inside an hourly command
that sweeps every store with a configured floor, so an exception on one store must not stop the
other stores' alerts. Swallowing it silently would be the defect; this line is the swallow's record.

**Where it lands:** the application log, via `Log::warning`, with `store_id` and `metric` so one
store's failing alert can be told from a platform-wide one.

**Who reads it, and what to do when it fires:** whoever maintains the analytics alerts. A SINGLE
occurrence is already worth reading, because the consequence is silence: the merchant asked to be
told when a figure fell below their number, the figure did fall below it, and they were not told.
Nothing on any screen says so — the only other trace is the absence of a row in
`store_notifications`. A BURST across many `store_id` values is a platform fault (the notifications
table, the store-owner lookup) rather than one merchant's; a burst on ONE `store_id` points at that
store's row (an owner `created_by` that no longer resolves to a user is the known shape, and
`getStoreOwnerId()` returning null is handled separately and writes nothing).

**Why `warning` and not `critical`:** no money moved, no figure is wrong and nothing is
inconsistent. What is lost is a notification, and the figure it was about is still correct on the
merchant's own screens. It is `warning` rather than `error` for the same reason as its siblings in
this service: the tick continued and every other store's alert was still written.

**What this line does NOT cover, because the feature does not do it:** delivery. ANA-009 writes a
notification and sends no e-mail and no push (`push_sent` is written `false`, and
`MetricThresholdAlertTest::test_the_alert_is_not_pushed_and_that_is_the_contract` pins that). So
there is no send-failure line here to look for, and the absence of one is not evidence that sending
worked.

### The row added 2026-11-21 (GAP-223(b)), with its destination and reader

**`OperatorStoreSelection::logRefusal()` — "Report refused: operator has selected no merchant
store", `warning`, one line.** Fires when a platform operator opens a report surface without having
selected a merchant store. Before GAP-223(b) that principal was silently served STORE 1 -- an
ordinary merchant's tenant, not a platform scope -- because `getCurrentStore()` ends in a hard-coded
literal 1 for `type = 'super admin'`. The report now scopes to `OperatorStoreSelection::NO_STORE`,
which selects no rows, and this line is what distinguishes that deliberate refusal from a tenant
that genuinely has no data.

**Where it lands:** the application log, via `Log::warning` — the same channel and the same message
text as its finance sibling at `StoreFinanceController:365`, deliberately, so a reader grepping one
finds both halves of the same rule.

**Who reads it, and what to do when it fires:** nobody needs to act on a single occurrence — it is
the expected outcome of an operator browsing before choosing a store, and the remedy is in their
hands (select a store, or use the platform-wide analytics surface, which is separately authorized).
It is worth reading in two situations. A BURST from one `user_id` means an operator is repeatedly
hitting empty reports and has not understood that a selection is required, which is a product
problem rather than a security one: the screens narrow silently and do not yet carry an on-screen
notice saying why they are empty. That notice is recorded as outstanding UI work on the `GAP-223`
row, and this log is the only present signal that it is needed. And its ABSENCE matters: if these
stop appearing entirely while operators still use reports without choosing a store, the guard has
been bypassed or removed, and `OperatorUnchosenStoreReportsTest` is what should have caught that.

**Why `warning` and not `critical`:** nothing is lost, nothing is inconsistent, and no money moved.
A refusal that works is not an incident.

---

### The three rows added 2026-10-28 (D-13 / D-22), with their destination and reader

The ratchet's resync tool refuses to write when a line is **added** rather than moved, because a new
row needs a destination and a reader that only a person can state. These are those statements.

**`PaymentController` — "the capture is unreconciled and the record is left retryable", `critical`,
two lines (the browser callback and the gateway trigger).** F186. Fires when Paymera's payment
verification succeeded and the shared order writer then returned without writing a row — an empty
basket, a stock failure, a quantity or foreign-product refusal, a missing product row, `User not
found`. None of those throws, so the F96 catch does not run and this is the ONLY record that money
reached the gateway and produced nothing. **What to do when it fires:** the capture is real and
owed an order. `paymeraOrderEstablished()` has left `$pending['processed']` false, so a retry
within the pending record's two-hour life — once the 60-minute `paymera_claim_<reference>` lapses —
will write the order if the cause was transient. If it is not transient, the payment needs manual
reconciliation against the gateway; it is NOT refunded or voided by anything in this codebase. No
line numbers are cited here on purpose: this file's table is machine-resynced and prose citations
rot.

**`GuardsGatewayReturn.php:946` — `logGatewayExitAfterCapture()`, `critical`.** Fires when a gateway
return gives up *after* the capture has been classified. **Why it has to exist:** D-13 hoisted the
Khalti verification above the cart read, which is what stops stock being taken before the payment is
known — and in doing so opened roughly 450 lines between *"the gateway confirmed this capture"* and
the order write. Several exits in that window previously returned `{status: 0}` with no log at all,
and before the hoist they ran *before* the verify call, so their silence cost nothing. Now it would.
**Reader:** whoever reconciles payments. `capture_was_confirmed` is the field to search on — `true`
means money moved and that shopper has no order. **Destination:** the same channel as every other
row here (section 2), so it reaches larabug with the same caveat recorded there.

**`GuardsGatewayReturn.php:959` — `gatewayReturnMissingProductRefusal()`, `critical`.** Fires when a
gateway return's basket names a `products` or `product_variants` row that no longer exists — F121,
which used to answer with an unhandled `ErrorException` from the cart read. Wired on all four
handlers D-18 names. **Reader:** the same person, for the same reason: on Khalti it carries the
verification outcome, so a confirmed capture with no order is searchable; on PaiementPro, CinetPay
and Easebuzz it carries `null` there, which is the honest value — those gateways verify nothing, so
the capture state is genuinely **unknown** rather than known-absent. **Destination:** as above.

**`KhaltiPaymnetController.php:461` — the rejected-capture refusal, `warning`.** Fires when Khalti
was reached and did not confirm, now *before* any stock moves. `warning` rather than `critical`
because on this branch the gateway answered and the answer was no: nothing was taken and nothing
needs settling. One caveat worth having in writing — `verifyKhaltiCapture()` classifies **any**
non-200, non-zero HTTP status as REJECTED, a 502 included, so a run of these may mean Khalti is
unwell rather than that shoppers are being refused. **Reader:** whoever watches gateway health.
**Destination:** as above.

---

### The three rows added 2026-10-29 (F95 / F96), with their destination and reader

All three are `warning`, and they share one shape: **a duplicate write was refused**. None of them
means money or stock moved — each means the *second* caller was turned away before it could — so
`warning` rather than `critical` is the honest level. What makes them worth logging at all is that
the refusal is **invisible to the shopper**: each answers with the same success-shaped response the
legitimate first request gets, deliberately, so a replay cannot be told apart from a completion.
Without the line there is no record that the guard ever fired.

**`PaymentController.php:687` — `handlePaymeraCallback`, and `:1107` — `handlePaymeraTrigger`,
`warning`.** Fire when the durable claim on a Paymera payment reference could not be taken, i.e.
another request is already inside the order writer for that same payment (F96). **Reader:** whoever
reconciles payments. `paymera_reference` is the field to search on, and these two lines are the only
evidence that the ten-second lock would otherwise have lapsed mid-write — **a run of them on one
reference means the writer is slow**, most likely waiting on SMTP or SMS inside its stock loop,
which is the restructuring F96's row still has open. One line per refused replay is proportionate:
a replay is a browser refresh or a gateway retry, not an attack.

**`PaymentController.php:3802` — `whatsapp()` (serving both the WhatsApp and Telegram intake
routes), `warning`.** Fires when the intake lock for one basket could not be taken, i.e. two
concurrent posts are racing the same cart (F95). **Reader:** whoever watches the storefront. It
carries `path`, `store_id` and `authenticated_customer`, and `path` is the field that distinguishes
the two routes. **This one doubles as the only signal on an unthrottled route** — F95's rate half is
still the owner's decision, so until a throttle exists this line is what a repeated-submission
pattern would show up in. **Destination:** the same channel as every other row here (section 2),
with the same caveat.

### The two rows added 2026-10-29 by the review of that change, `critical`

**`PaymentController.php`, in `handlePaymeraCallback` and in `handlePaymeraTrigger` — the
post-commit throw.** (No line numbers here on purpose: this slice rotted hand-written line
references four times, so the prose names the methods instead — and since 2026-12-01 the table
above names no lines either, for the same reason.) These are `critical` where the three refusals above are `warning`, and the
difference is the whole point of the line: it fires when **a committed order cannot be ruled out**
and the request then threw — so money may have moved, stock may have moved, and the buyer was handed
a 500.

**THE WORDING IS DELIBERATE AND IT WAS CORRECTED ONCE.** The test behind it is a high-water mark
over the store's paymera orders, not a per-payment identity — an `orders` row carries no paymera
reference — so with two Paymera payments running in one store it can read the *other* payment's
row. An earlier version of this line asserted *"AFTER the order committed"*, which on that path
would have told the reconciler a commit happened when none had. A reader must therefore **check**,
not assume: the line narrows the search to one store and one reference, it does not settle it. The duplicate-write claim is
deliberately **kept** in that arm — releasing it would let the buyer's refresh write a second order
— so the shopper's refresh lands on the completion page with **no order number**, because
`OrderCompleteBinding::remember()` is the last statement of the tail that threw and was never
reached.

Which makes this line the **only** record that the order exists. **Reader:** whoever reconciles
payments, and this one is not a health signal to watch for trends — a single occurrence is a real
order a real buyer does not know they have. Search on `paymera_reference`; `error` carries the
throw's message, and the plausible causes are all in the writer's unguarded post-commit tail (the
store notification, the activity log, `$owner->email` on a store whose owner row is missing, three
order notes, an event with synchronous listeners, the affiliate transaction).

**Destination:** the same channel as every other row here (section 2), with the same caveat — which
matters more for these two than for most, because nothing else in the system knows.

### The two rows added 2026-10-29 for F192, `critical`

**`PaymentController.php` — the pre-transaction stock give-back, once in each order writer.** They
are `critical` for the same reason the transaction's own give-back is: inventory moved and no order
accounts for it. What distinguishes them from that one is **which window** the failure happened in,
and the message says so — *"before the transaction opened"* against *"was rolled back"*. Keep them
distinguishable: a run of the pre-transaction line points at a throw between the stock loop and
`beginTransaction`, which is a different code region with different causes.

**Reader:** whoever reconciles inventory. `restored_lines` is the count given back and `error`
carries the throw's message. On a gateway-return path this line also means the buyer has **paid**,
so a single occurrence is worth a look rather than a trend.

**What they do NOT mean:** that stock was lost. They fire when it was given *back*. The silent case
is the one to fear, and it is now covered in both windows of both writers.

**Destination:** the same channel as every other row here (section 2), with the same caveat.

---

### The seven rows added 2026-11-01 (F241 and F263), with their destination and reader

The resync tool refuses to write when a line is **added** rather than moved, because a new row needs
a destination and a reader that only a person can state. These are those statements. **No line
numbers are cited in this prose on purpose:** the table above is machine-resynced and prose citations
rot — that rule is this document's own, learned from P1-ORD-15.

**`PaymentCallbackController` — the F241 Paytm plan callback. Five lines, and the route is GATED
OFF.** `config('payments.paytm_callback_enabled')` opens only on an unambiguous yes, and it ships
shut because no LIVE Paytm transaction has been verified from this container — there are no Paytm
credentials here and no network path to `securegw.paytm.in`. So none of these five can fire in a
deployment that has not deliberately opened the gate. They are inventoried now rather than when it
opens, because the lines exist in `app/` and a line with no stated destination is exactly what this
document exists to prevent.

- **"no usable order reference", `warning`.** Read by whoever opened the gate, during the first
  sandbox run. A burst means Paytm is posting a field this handler does not read — it accepts
  `ORDERID` and `orderid` only — so it is a misconfiguration rather than an attack.
- **"the provider did not confirm the payment", `warning`.** The one to watch. It covers an
  unreachable status endpoint, a failed checksum and a malformed response alike, so a steady stream
  is an outage while a single line beside a complaining merchant is a captured payment that could
  not be confirmed. **It does not depend on anybody reading the log:** the refusal is also recorded
  against the intent, so `PlanPurchaseIntent::unreconciled()` surfaces it for a human.
- **"refused at the intent", `warning`.** `state` is what distinguishes a benign replay — a provider
  retrying a delivery it already made, answered 200 on purpose so it stops retrying — from an amount
  or currency mismatch, which is a misconfiguration and is kept OPEN by `recordRecoverableRefusal()`
  rather than closed, because closing an intent over a display-label mismatch would destroy a
  captured payment.
- **"the purchaser no longer exists", `critical`.** **A person, the same day.** Money has moved, the
  intent is spent, and no plan was granted. It cannot be retried, and that is the deliberate trade:
  the alternative leaves the intent open while a plan may or may not exist, which is the ambiguity
  `unreconciled()` exists to prevent. Resolve by granting the plan by hand or refunding.
- **"assignPlan refused", `critical`.** **A person, the same day**, for the same reason. `reason`
  carries `assignPlan()`'s own message, which is where to start.

**`ShippingController` and `TaxMethodController` — the F263 platform-operator write refusals,
`warning`, one line each.** Twins of the `ShippingMethodController` row already in the table, and
they exist for the same reason: the refusal is the owner's F157 decision — *the operator reads and
exports, it does not rewrite a merchant's commercial settings* — and without a line an operator who
tried would see only "Permission denied." and reasonably report it as a bug. Read by whoever supports
the operator. Repeated lines from one operator mean the **decision** needs revisiting, not the code.
The tax one is worth distinguishing from the shipping one because a tax rate is a money input: an
operator trying to correct a merchant's rate is a support request this line turns into a visible
event.

**None of the seven carries a credential, a token, an email address or a card field.** The Paytm rows
log the merchant order reference, the provider's own status and reason strings, and internal ids; the
two F263 rows log the acting user's id, their `current_store` and the permission name.

### The two rows added 2026-11-02 (F283), with their destination and reader

**Both are tenant refusals on a shipping calculation, and the pair is deliberate: one guards the
QUOTE and one guards the PAYABLE.** They are the same sentence on purpose, distinguished only by
which calculation refused, because the thing an operator needs to know first is which of the two
fired.

- **`Api\ApiController::productOfCartLineStore()` — "shipping quote refused a cart line naming
  another store's product", `warning`.** Read by whoever investigates a shopper complaining that a
  quote looks wrong, and by security if it ever appears in volume. It fires when a cart row in one
  store names a product in another — a row every cart writer refuses today
  (`addtocart`'s hard store match, `product_cart`'s provable-mismatch refusal, and
  `ModuleCartWriteGuard` for the two module routes), so **a single line means a row that predates
  those guards or a writer that escaped them, and a burst means a new writer has been added without
  one.** It logs the cart's store, the product's store and the product id: no price, no customer
  field, no credential. The quote still answers — the line simply contributes nothing — so nothing
  else surfaces this.
- **`Cart::productOfStoreForShipping()` — "flat-rate shipping refused a cart line naming another
  store's product", `warning`.** The same condition on the path that **charges money**: this
  method's result becomes `$order_array['delivery_charge']` and from there
  `orders.delivery_price` and `orders.final_price`. **Read with more urgency than its twin for
  exactly that reason** — a line here means a foreign row reached an order's shipping arithmetic,
  so the orders written around that time are worth checking even though the refusal means the
  figure itself is sound. Same fields, same absence of anything sensitive.

**Neither is reachable by an anonymous caller**: both sit behind a slug-resolved store and, on the
API path, `resolveStoreCustomer()`.

**A THIRD JOINED THE FAMILY 2026-11-30 (P4-F077), AND IT IS THE ONE AN ANONYMOUS CALLER CAN REACH.**

- **`App\Support\Commerce\CartLineProduct::ofStore()` — "shipping quote refused a basket line
  naming another store's product", `warning`.** The same condition again, now on the **web**
  storefront quote (`CartController::get_shipping_method`), which had no predicate at all until
  `P4-F077`. Read exactly like its API twin, with one difference that matters operationally: that
  route carries **no authentication** and serves the GUEST basket, so this line can be produced by
  a visitor with no account — and the figure it guards is the one this project's
  `P01-COMMERCE-SEC-01` note records becoming `cartlist_final_price`, the payable, and for
  AuthorizeNet the amount captured. So read it with the urgency of the `Cart` row above, not of the
  API one. Same three fields — basket store, product store, product id — and nothing sensitive: no
  price, no customer field, no cookie.

  The decision itself lives in **one** place for the web quote and is pinned equal to the API twin's
  private copy by `tests/Unit/Commerce/CartLineProductAgreesWithTheApiQuoteTest`, so the two cannot
  answer differently about one basket without a test saying so.

**AND A FOURTH JOINED THE FAMILY 2026-12-05 (`P04-RET-01`), ON THE WRITE RATHER THAN THE QUOTE.**

- **`App\Support\Shipping\OrderShippingMethod::idForStore()` — "order refused a shipping method
  belonging to another store", `warning`.** The three above guard a shipping **figure**; this one
  guards the **stored foreign key**. Twelve order writers assigned the posted `method_id` straight
  into `orders.delivery_id` with no ownership predicate, so an order could record another tenant's
  `shipping_methods` row — measured through `POST api/{slug}/order-save` with two tenants
  (`OrderShippingMethodOwnershipTest`), and published as open by
  `App\Support\Shipping\CarrierPerformance`'s own header before it was closed.

  **Read it as the only signal that this happened at all**, because the three `F263` quote paths
  refuse a foreign method silently: they answer a zero charge and log nothing. A single line is a
  client sending a stale or guessed id. A burst on one store is somebody enumerating
  `shipping_methods.id`, which is a global auto-increment and therefore enumerable.

  **The order is still written**, for the amount the already-scoped quote produced, with
  `delivery_id` = 0 (`CarrierPerformance::NO_CARRIER`, a row of the merchant's carrier report rather
  than a dropped bucket) — refusing the checkout would mean an HTTP 422 on ten gateway returns that
  run *after* money has moved. Three fields: the order's store, the refused id, and the writer that
  refused it. **Deliberately not the foreign method's own store id or name** — that would put one
  tenant's data in another tenant's log context in order to describe a refusal. No customer field,
  no price, no credential.

**AND ONE MORE, SAME DAY (`P04-RET-02`, owner Decision 10), ABOUT A SNAPSHOT THAT DID NOT HAPPEN.**

- **`App\Services\ReturnWindowPolicy::captureForOrder()` — "return-policy terms were not recorded
  for an order", `warning`.** Decision 10 requires the approved return-policy terms to be persisted
  **on the order**, so that a later merchant setting change cannot silently move an existing
  customer's entitlement. The capture runs from `OrderObserver::created()`, which
  **deliberately swallows every exception** — an order must never fail to be written because a
  downstream recorder did — so without this line a missing snapshot would be indistinguishable from
  an order placed before the feature existed.

  **Read it as "this order will never be refused a return"**, not as a lost right. An order with no
  snapshot answers `policy_not_recorded`, is not enforceable, and a return on it is permitted
  however old it is: the failure mode is deliberately open, because Decision 10 forbids
  retrospective denial of existing legitimate return rights. So the line is an **operational**
  signal (the table is missing, the write raced, the unique key rejected a replay) and never a
  customer-facing refusal. Three fields: the order's store, the order id, and the reason the write
  did not stand. No customer field, no address, no price, no credential.

  Reachable by any authenticated shopper of the store (and, on the gateway writers, by a gateway
  return carrying a stored checkout state), so volume rather than existence is the signal.

### The three rows added 2026-11-15 (Phase 03 M4), with their destination and reader

**All three are theme-editor refusals, and they exist because M4 narrowed who may change a live
storefront.** The owner's decision of 2026-11-15 restricts live theme writes, publishing and
rollback to the verified tenant owner, a same-tenant holder of `Manage Themes`, or the platform
operator naming a store explicitly. A refusal is therefore the normal consequence of a merchant who
has delegated editing without granting the permission — and also what an attempt to act on another
tenant's store looks like. The three are deliberately distinguishable by which layer refused.

- **`ThemeEditorAccess::handle()` — "Theme editor access refused.", `warning`.** The middleware on
  all eight theme routes, so this is the **outermost** refusal and the one that fires most often.
  Read by support when a merchant says "I cannot open the theme editor": the usual answer is that
  they or their staff member holds no `Manage Themes` and does not own the store. It logs the route
  name, the HTTP method, the user id and the gate's reason — no store settings, no payload, no
  credential. **A burst from one user id is a misconfigured role; a burst from many is a seeding or
  migration problem with that permission**, which matters because `Manage Themes` is granted by
  `Utility::addNewData()` on login rather than by a migration.

- **`ThemeCustomizeController::editorStoreId()` — "Theme editor read refused.", `warning`.** The
  same question asked again inside the handler, as defence in depth. **It should be rare**, because
  the middleware refuses first: a line here means a request reached the controller that the
  middleware admitted, so it is worth reading as a possible gap between the two rather than as an
  ordinary permission failure. Logs the action, the user id and the reason.

- **`ThemeVersionController::refuseWithAudit()` — "Theme publication refused.", `warning`,
  alongside an `audit_logs` row.** The one that **matters most to read**, because publishing and
  rollback change what shoppers see. It fires for a stale optimistic-concurrency expectation — two
  people with the editor open — as well as for an authorization refusal, so a single line is
  usually two merchants colliding and **a repeated line for one store is worth asking about**.
  Logs the action, the store id, the theme and the reason; the paired audit row carries the actor,
  the version id and the same reason.

**The store id in all three comes from `ThemeEditorGate`, never `getCurrentStore()`** — that
resolver returns the literal `1` for an operator whose `current_store` is empty, so logging through
it would attribute an operator's refusal to whichever store happens to be 1. The audit row is
written directly for the same reason rather than through `AuditLog::record()`, which does use it.

**A fourth was added 2026-11-15 with M4-7**, and its rarity is the point.
`ThemeDraftAccess::handle()` — **"Theme draft access refused.", `warning`.** It guards the WIDER
draft boundary (tenant membership) rather than the narrow publish one, so it refuses only a
principal who is not a member of the tenant at all. **A merchant or staff member should never
produce this line**: the ones who legitimately cannot publish are admitted here and refused later by
`theme.editor`. So unlike its editor-access sibling, a line here is not the ordinary
"staff lacks `Manage Themes`" case — it means someone reached a draft endpoint for a store they do
not belong to, and is worth reading as such. Same fields: route, user id, gate reason.

**None is reachable anonymously**: every theme route sits behind `auth` and the `theme.editor`
middleware, and the middleware redirects an unauthenticated caller to sign-in before any of this
runs.

### The row added 2026-11-18 (P1-SEC-72), with its destination and reader

**`upload_theme_image()` -- "an image upload was refused", `warning`.** The helper behind seven upload call sites (a storefront
customer's avatar, the admin API's three payment images, the web payment settings, two vendored sign-in settings handlers) used
to store whatever it was handed under the extension the client named; it now stores images only. **This is the line it writes
when it refuses for TYPE, NAME or SIZE.** A refusal for the plan's storage and a failed write write none (the caller's own
answer says so), and neither does an upload PHP itself dropped, in the avatar handler: its own `'image' => 'required'` refuses
that first. It goes where every row in this table goes (section 2).

- **What it holds:** `sent` (`file`, or the PHP type of whatever came instead of one), `client_extension` (a word from a fixed
  list -- `php`, `html`, `png`, ... -- or `none`, or `other`; **never the client's own characters**: an "extension" is whatever
  follows the last dot of a name a stranger typed, and for `scan.Jane Roe` that is a person's name), `sniffed_type` (what the
  bytes are; null for an upload PHP dropped), `kilobytes` (the same), `customer_upload` (true for the storefront avatar, false
  for the panel's callers) and `store`. **Not the file's name**, and never its content. `ThemeImageUploadTypeTest` pins the keys
  and the vocabulary.
- **How to read it:** a `client_extension` of `php`, `phtml`, `phar`, `html`, `js`, `htaccess` or `svg` with
  `customer_upload: true` is somebody trying the door P1-SEC-72 closed, and a run of them from one store is somebody working
  at it. An image type with an image extension and a large `kilobytes` is a shopper with a picture over the ceiling **where PHP's
  `upload_max_filesize` is above 2M**; where it is 2M (its default, and this machine's) PHP refuses a larger file first, at the
  handler, and this line is not written. From the panel (`customer_upload: false`) the ordinary cause is a merchant who picked a
  PDF for a gateway logo.
- **How often:** the storefront path is behind the API group's throttle (120 requests a minute for one client), which is the
  ceiling on this line too.
- **WHAT IT CANNOT TELL ANYONE, and this is the part to read twice:** it records attempts made AFTER the fix is deployed.
  Before the fix the same request SUCCEEDED and this line did not exist, so an empty log of this kind is not evidence that
  nothing was ever stored. **But the API log did record the avatar route** (`API_log`, in the section 2 table: daily, 15
  days): `APILog` writes the URL, the scrubbed input, the status and the scrubbed response, and the avatar handler's response IS
  the stored path, so each upload left a line naming it, extension included. It is the one read-only record of whether the door
  was used, and it expires. For the three admin payment routes it says that a file was sent, not where it went; for the web
  payment settings, nothing. Whether anything was stored is answered by looking at `uploads/` and at `storage/logs/api-*.log`
  on the server, which is the owner's to do (P01-SECURITY-WORK-QUEUE, P1-SEC-72 f).

### The row added 2026-11-19 (P1-SEC-73), with its destination and reader

**`PlatformUploadPolicy::refusal()` -- "a platform upload was refused", `warning`.** The policy behind the platform's four
uploader functions (`Utility::upload_file`, `keyWiseUpload_file`, `jsonUpload_file`, and `multi_upload_file` in helper.php: 128
calls, 72 first-party and 56 in vendored modules -- `php tests/Support/Security/bin/census-platform-uploader-callers.php`) writes this
line when it refuses a file for ANY reason. It goes where every row in this table goes (section 2).

- **What it holds:** `reason` (`not_a_file`, `no_types`, `name`, `inner_extension`, `rule`, `extension`, `client_extension`), `sent`
  (`file`, or the PHP type of whatever came instead of one), `client_extension` (a word from the fixed list in
  `ThemeImageUpload::extensionWord()`, `none` or `other`; null when no file came -- never the client's own characters) and
  `shopper` (true when the request was NOT a panel request: a route that demands no panel login, or a customer's or a driver's
  token -- a visitor holding a `web` login on a storefront route is still a shopper). **Not the file's name**, and never its
  content. `PlatformUploaderTypeTest` pins the keys, the vocabulary, and the reason each hostile name is refused for.
- **How to read it:** `reason: name` or `inner_extension`, with `shopper: true` and an extension of `php`, `html`, `js` or
  `htaccess`, is somebody trying a door. `reason: rule` with an image extension is a file whose bytes are not what its name says,
  or one over the size, or a type the list does not carry. **`reason: extension` is a file whose type the list accepts but whose
  STORED name does not end in one of the list's extensions** -- a caller that builds a name which does not end in its extension, or a
  fixed name over a client upload of another type; with `shopper: false` and an ordinary extension it is a legitimate upload
  refused, and the caller needs the shape fixed (as the guest checkout's receipt did).
- **How often:** the API paths are behind the API group's throttle; the storefront paths (tickets, a guest checkout) have none, so
  a run of these from one visitor is an unthrottled door being tried.
- **WHAT IT CANNOT TELL ANYONE:** it records attempts made after the policy is deployed. Before it the same files were stored and
  nothing was logged, so an empty log of this kind is not evidence that nothing was ever stored; what is on disk is the owner's to
  look at (P01-SECURITY-WORK-QUEUE, P1-SEC-73 f).

### The row added 2026-11-19 (P1-SEC-70), with its destination and reader

**`StoreBoundFilesystem::refused()` -- "a delete outside the current store was refused", `warning`.** During a POST to one of the two vendored
sign-in handlers (`SignInWithFacebookController@facebookSettings`, `SignInWithLinkedInController@LinkedinSettings`) the `File` facade is a
`StoreBoundFilesystem` (`SignInImageDeleteGuard`, on the `web` group). The vendored handler's `File::delete(base_path($row->value))` is carried out
only if the file, **as the operating system resolves it**, is in a folder the signed-in user's CURRENT store (or one its owner also runs) may delete
from AND the row the handler chose is that store's; otherwise it is refused and this line is written. It goes where every row in this table goes
(section 2).

- **What it holds:** `store`, the signed-in user's current store (an integer; `0` when no store resolves), and `reason`: **`row`** (the row the
  handler chose is not this store's -- another tenant's, or one with no store), **`path`** (the file is in an upload folder this store may not delete
  from), **`outside`** (the file is neither in an upload folder nor in a framework working area: `.env`, `config/...`, a vendored asset), **`no store`**,
  or **`directory`** (a `deleteDirectory()` / `cleanDirectory()` call). **Not the path** -- the path is a settings row's value, which another tenant may
  have written -- and not the other store's id.
- **How to read it:** one line means a handler was about to delete a file that this store may not. **`row` is common and harmless**: the tenant that
  first saved the form owns the row the handler finds, so every LATER tenant's save names that tenant's file -- expect one `row` line per save by
  every tenant but the first, for as long as the modules stay as they are. **`path` and `outside` are somebody trying a door**: a merchant wrote a
  `*_sign_in_image` row naming somebody else's file, or a file that is not an upload at all (and, on a case-insensitive collation, probably under an
  accent-spelled name that the write-side rule never saw), and what tells them apart is the row -- its `name` (compare `HEX(name)`), `store_id` and
  `value` in `settings` -- not the log.
- **WHAT IT CANNOT TELL ANYONE:** attempts made before it was deployed; **an allowed delete writes nothing, so the absence of a line proves nothing
  about what was deleted**; and that the same defect leaves a tenant's *own* previous image on disk when an older row of that name is somebody
  else's (a leak of disk, not logged).

### The row added 2026-11-19 (P1-SEC-77), with its destination and reader

**`ObjectFreeEncrypter::decrypt()` -- "a decrypted payload was not plain data and was refused", `warning`.** The container's encrypter
(`AppServiceProvider::register()` extends the framework's) decrypts and verifies exactly as the framework does and then looks at the decrypted
bytes BEFORE PHP does: they must be, exactly, the serialization of plain data (null, a boolean, an integer, a float, a string, or an array of
those). A payload that **decrypted correctly -- valid MAC, under this application's key -- and is anything else** (an object, an enum, a
custom-serialised object, a reference, trailing bytes, a nest deeper than sixteen levels) is refused with the `DecryptException` a tampered
payload gets, and this line is written. It goes where every row in this table goes (section 2).

- **What it holds:** nothing. **No class name, no payload, no route** -- the class name is the attacker's text, and the encrypter does not know
  the request. The line's timestamp is what ties it to an entry in the web server's access log.
- **How to read it:** the application never encrypts anything but an id or an array of scalars -- a census of every `encrypt(` call in `app/`,
  `resources/` and the modules finds an id (`$plan->id`, `$order->id`, `$user->id`, `$ticket->ticket_id`) or an array of scalars (a gateway's
  return payload). So one line is one of two things: **somebody who holds the key (it is in the public history: P1-SEC-40) forged a payload,
  which is the attack this exists to stop**; or **a flow somebody added encrypts something that is not plain data and now fails**, which is how
  that regression would announce itself instead of failing in silence. A payment return URL or an order link in the access log at that second
  says which.
- **WHAT IT CANNOT TELL ANYONE:** attempts made before it was deployed; which route or which of the 107 call sites was reached (the line is
  written inside the encrypter); and anything about a forged payload that **is** plain data -- an encrypted id is still a forged id, and the
  ownership checks (P1-SEC-68 and the guards) are what judge that. Nothing is logged for a ciphertext whose MAC is wrong: the framework throws
  before this runs.

## 2. Where these lines actually go

**A rotating file, 30 days, floored at `warning`. Mixed with everything else. Still nothing alerts.**

**CORRECTED 2026-12-06 (`P01-F7`). Everything in this section up to that date described a different
configuration, and the three sentences that mattered most were: one file, unrotated, and a level
that could silence this whole document.** The table below is the configuration as it now is; the
previous one is kept underneath it, because the change is the evidence.

| setting | value | consequence |
|---|---|---|
| `LOG_CHANNEL` | `stack` | the stack is the only channel in play |
| `stack` | `['daily', 'larabug']`, **a literal in `config/logging.php`** | the destination is the rotating channel. `LOG_STACK` in `.env.example` is **INERT** here — the config hard-codes this array and never reads that variable, so the old row implying otherwise was describing Laravel's default file and not this one |
| `daily` | `storage_path('logs/laravel.log')`, driver `daily` | `laravel-YYYY-MM-DD.log` beside the path the rest of this document names, so an operator looking in the same place still finds today's lines |
| `days` | **30** | the longest window the product itself gives a question about one of these lines — the order-document token's 30 days, the return window — so a line is kept for as long as the thing it explains can still be asked about, and no longer. It was 14 on the unused channel, which is shorter than those windows |
| `level` | `SecurityLogLevel::clamped(env('LOG_LEVEL', 'debug'))` | **the floor.** Every row in section 1 is `warning` or `critical`; the level now resolves to the MORE VERBOSE of `LOG_LEVEL` and `warning`, so `LOG_LEVEL=error` can no longer discard them. It only ever makes a channel more verbose, never less |
| `single` | still defined, no longer the default | kept because `emergency` and other callers name it; its level is floored too |
| `slack` | `critical`, **no webhook configured** | an alert channel that is inert; its volume is `J42`'s to decide |
| `API_log` | `daily`, 15 days | used by the API paths only |
| `PayTabs` | `single`, own file | one gateway has its own file; the other fifty do not |

**WHAT THAT CHANGED AND WHAT IT DID NOT.** A `Log::critical('Order write failed and was rolled back;
stock decrements were given back')` still lands in the same file as every `debug` line the framework
emits, and is still found only by a human who goes looking — but the file now rotates, it is bounded
at 30 days, and no environment variable can make the line vanish. **There is still no alerting for
any of the lines in section 1**, and that part is owner decision `J42` (thresholds, recipients,
response targets, merchant visibility, retention):
`PlatformIncidentPolicy::isAlertingConfigured()` returns **false** and `IncidentStateMachineTest`
pins it so it cannot be switched on silently.

**THE READER THAT DOES NOT NEED AN ADDRESS.** Since 2026-12-06 an operator-only screen inside the
platform — *Security log*, `GET platform/security-log`, under **Platform command** in the operator's
sidebar — reads these files and lists the `warning` and `critical` records newest-first with their
level, time, message, pretty-printed context and stack frames, filterable by day, by severity and by
a substring of the message or context. It needs no email address, no webhook and no provider
account, so it is not part of `J42`; what it replaces is the step where an operator has to know to
open a file over SSH. **It is a READER, not an alert: nobody is notified by it, and the screen says
so in both languages above the list** — an operator must not read an empty list as confirmation that
somebody would have been paged.

**WHAT IT IS CAREFUL ABOUT**, each for a reason recorded in `App\Services\Observability\SecurityLogReader`:
the files come from the destination channel's own configured path, never from request input, and a
`file` parameter is a SELECTOR compared against the basenames the reader itself found — so a
traversal selects nothing rather than being refused by a special case; each file is read **backwards
from its end in bounded chunks**, because a day of `debug` logging on a busy store is hundreds of
megabytes and `file_get_contents` on it is an out-of-memory 500 on the one screen that must not fall
over; a cut list and a cut stack trace both SAY they were cut; and the screen reports whether the
configured level still admits a `warning` at all, so it can tell an operator that the list they are
reading cannot be complete.

**IT IS PLATFORM-GLOBAL AND THEREFORE OPERATOR-ONLY.** These lines name store ids, gateways, order
ids and refusal reasons across every tenant, in one file; there is no honest per-tenant view of it,
so there is no merchant-visible version. The gate is `users.type`, not a permission — a merchant
creates their own roles through the product, and Laratrust has no super-admin bypass here, so a
permission gate would be wrong in both directions at once — and it is applied on the route **and**
again inside the handler, because a later declaration of the same method+URI silently replaces the
route's middleware.

**Asserted, not described, and the door is driven directly:**
`tests/Feature/Security/SecurityLogScreenDoorTest` calls the handler on a bare instance as well as
over HTTP, because a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
test; `tests/Unit/Observability/SecurityLogReaderTest` drives the traversal, the tail bound and the
truncation markers in both directions; `tests/Feature/Security/SecurityLogScreenBilingualTest`
renders it in Arabic and English and asserts the machine text stays `dir="ltr"` on an RTL page.

**WHAT STILL STOPS, AND WHY IT IS NOT A CHOICE ANYBODY HERE CAN MAKE.** Everything in `J42` that is
a *mechanism* is now closed: the lines are enumerated, the level is floored, the destination rotates
with a chosen retention, a record provably arrives, and an operator can read it. What remains is
**where an alert goes** — an email address or distribution list, a webhook URL, or a provider account
for SMS or paging — together with the thresholds and response targets that are stated relative to it,
and whether any of it is surfaced to merchants. None of those can be invented: a fabricated
destination is worse than none, because it reads as alerting while delivering nowhere. That half of
`J42` therefore stops here and says so, and `PlatformIncidentPolicy::isAlertingConfigured()` stays
**false** with `IncidentStateMachineTest` pinning it, so it cannot be switched on silently in the
meantime.

**Asserted, not described:** `SecurityLogInventoryTest::test_the_documented_channel_and_retention_still_describe_the_config`
holds this table against `config/logging.php`, and
`tests/Feature/Security/ObservabilityReachesTheChannelTest` drives a real record and reads it back
out of the destination — because every other ratchet in this area compares one document with
another, and two documents can agree while nothing is written at all.

<details><summary>The pre-2026-12-06 configuration, kept verbatim as the evidence of what changed</summary>

**One file. Unrotated. Mixed with everything else. Nothing alerts.**

Traced through `.env.example` and `config/logging.php` rather than assumed:

| setting | value | consequence |
|---|---|---|
| `LOG_CHANNEL` | `stack` | the stack is the only channel in play |
| `LOG_STACK` | `single` | …so the stack is `['single']` plus the `larabug` channel the config hard-codes |
| `single` | `storage_path('logs/laravel.log')` | **one file, no rotation, no retention, no size bound** |
| `LOG_LEVEL` | `debug` | every framework and vendor debug line shares that file |
| `daily` | defined, **unused** | the rotating channel exists and nothing selects it |
| `API_log` | `daily`, 15 days | used by the API paths only |
| `PayTabs` | `single`, own file | one gateway has its own file; the other fifty do not |

So a `Log::critical('Order write failed and was rolled back; stock decrements were given back')`
lands in the same unrotated file as every `debug` line the framework emits, and is found only by a
human who already knows to go looking. **There is no channel, no retention policy and no alerting
for any of the lines in section 1.**

</details>

### The five rows added or changed 2026-11-02 (P1-SEC-55), with their destination and reader

`resync-observability-inventory.py` re-pointed three rows that only moved and **refused** the five
below, which is the division working as intended: the tool can follow code, only a person can say
who reads a line. These are those statements.

**`OtpIntegrationController` — "OTP test refused: the provider address is not a permitted outbound
host.", `warning`, TWO lines (the SMS branch and the WhatsApp branch).** A merchant pressed *test*
and `SafeRemoteFetch::check` refused the destination, so **nothing was sent and no credential left
the server.** Context: `store_id`, `base_url`, `came_from_request`, and `channel` on the WhatsApp
line. **Reader: the platform operator, when a merchant reports that testing their OTP provider does
not work.** It is the only record of *why* the refusal happened, because the caller is deliberately
told nothing more than "that address is not allowed" — a precise reason would make the endpoint an
internal-network oracle, which is the defect P1-SEC-55 closed.

**The message text changed** from "the base URL is not a permitted outbound host" because the base
URL is no longer what is judged: `OtpTransport` passes the complete url, path included, so what is
judged is what is requested. One row became two because the WhatsApp branch had no guard at all.
`came_from_request` distinguishes a merchant testing an unsaved address from a stored one already
in the integration row — the second is the more serious reading and the field is how an operator
tells them apart.

**`OtpIntegrationController` — "OTP test failed with an exception.", `warning`, one line.** Replaces
returning `$e->getMessage()` to the caller. The exception text is the thing that turned this
endpoint into a port scanner (`cURL error 7: ... port 6379 ... Connection refused`), so it is logged
with `store_id` and handed to nobody. **Reader: the platform operator.** `OtpTransport` does not
throw for a network failure — it answers `FAILED` with no detail — so this path is now reached only
by a genuine programming fault, which is exactly what belongs in a log.

**`CustomerLoginController` — "Customer OTP send did not succeed.", `warning`, one line.** The
customer-facing half, and the one that mattered most: the route carries **no auth**
(`web, ActiveTheme, ThemeLanguage, ThrottleRequests:auth`), and it used to flash the provider's own
body to the anonymous caller. Measured: a remote banner surfaced as
`session('error') = 'INTERNAL-SERVICE-BANNER: redis 7.0.11 on 127.0.0.1'`. The caller now gets one
fixed string and the detail comes here: `store_id`, `customer_id`, `channel`, the transport
`outcome`, and the provider's `status` and `message`. **Reader: the platform operator, for a
merchant whose customers cannot receive a reset code.**

**`CustomerLoginController` — "Customer OTP send threw.", `warning`, one line.** The other half of
the same oracle: a cURL failure names the host and the port it could not reach, and it was flashed
to the same anonymous caller. Context: `store_slug` and the exception message. **Reader: the
platform operator.**

**None of the five carries the `api_secret`, a token, an email address, a phone number or a card
field.** The two `CustomerLoginController` rows log a `customer_id` — an internal integer, not a
contact detail — and `provider_message`, which is the provider's own text about its own API and is
not read back to any customer. The `base_url` on the refusal rows is a merchant-configured endpoint,
which is the subject of the finding and the reason the row exists.

**Section 2 applies to all five.** They land in `storage/logs/` under the `stack`/`daily` channel
like every other row in this document, and nothing forwards them. That is a deployment decision,
not a code one.

---

### The expectation this records

This document does **not** change `config/logging.php`. Logging configuration is deployment
configuration, and changing it is a production change outside what this task authorises. What it
records is the expectation the next operator decision should meet:

1. **A dedicated channel.** These lines deserve their own destination, not `laravel.log`. The
   `daily` driver already in `config/logging.php` is the smallest step; a `security` channel at
   `warning` with its own path is the honest one.
2. **A retention.** `single` has none. `API_log` already demonstrates the pattern (`'days' => 15`).
   A financial-dispute window is longer than fifteen days; the `critical` lines in section 1 touch
   money that a merchant may query months later.
3. **Alerting on `critical`.** Eleven call sites. Every one of them means money or stock has
   already moved in a way the code could not refuse — an oversold unit, a rolled-back order write,
   a Paymera callback rejected for an unverifiable amount or signature. These are not "look at the
   log next week" events. `config/logging.php` already ships a `slack` channel definition, unused.
4. **A volume estimate before 1–3 are acted on.** Not done here, because it needs production
   traffic this session cannot see. The `warning` set includes refusals a storefront can emit on
   ordinary bad input, so routing all 81 somewhere alerting would be noisy; the split between
   "a control refused something routine" and "a control refused something that should not have
   happened" is an operator judgement on real volumes.

---

## 3. larabug — and the finding that matters

`config/larabug.php`'s `blacklist` was already reviewed and substantially extended under P1-SEC-14:
cookies and sessions, every gateway secret and key, card numbers and expiries under each spelling
the payment forms use, one-time codes, pins, signatures and CSRF values. That review stands.

**But the blacklist is not what governs the lines in section 1, and enabling larabug would not send
them anywhere.** Read from the installed package rather than from its README:

- `vendor/larabug/larabug/src/Logger/LaraBugHandler::write()` returns immediately unless
  `$record['context']['exception']` is an instance of `Throwable`. **Every line in section 1 is a
  `Log::warning`/`Log::critical` with a plain context array and no exception**, so the handler
  discards all of them.
- The handler is constructed as `new LaraBugHandler($app['larabug'])`
  (`src/ServiceProvider.php:62`), taking the constructor default `Logger::ERROR`, so even an
  exception logged at `warning` would not reach it.
- `config/larabug.php` gates on `'environments' => ['production']` and on `LB_KEY` /
  `LB_PROJECT_KEY`, both of which default to `''`. The channel is therefore inert in every
  environment this repository configures.
- The blacklist is applied by `LaraBug::filterVariables()` to **request variables on an exception
  report** — not to log context.

So the standing question "review larabug's blacklist before anyone enables it" has two answers:
the blacklist itself is in good order, **and** enabling larabug would not be an answer to section 2,
because it is an exception reporter and these are not exceptions. Anyone who turns it on expecting
to see the Phase 01 security signals will see none of them.

### What a reader should take from this

The security logging Phase 01 added is real and it is in the right places. The gap is entirely on
the receiving side, and it is a deployment decision rather than a code one — which is exactly why
it is written down here instead of being quietly fixed.

### The six rows added 2026-12-02 — `J45`/`J46`/`J47`/`J53`/`I19`

All six are `warning`, all six are **reads that fail soft**, and that is the single fact a reader of
this section needs: each one is a surface answering *"nothing to show"* because a table it wanted
could not be read, on a database where the table may legitimately be absent. Every migration in
this family is approved for development and isolated testing only, so first-party code genuinely
runs without them.

**Their destination** is the application log, `storage/logs/laravel.log`, through the default stack —
the same destination as every other row in this document. None of them is a security refusal and
none carries a principal, a tenant id or any user-supplied value: each logs only the message and the
exception text.

**Their reader is whoever is asked why a surface is empty**, and that is the whole reason they exist
rather than being swallowed. Each of these six surfaces answers "nothing to say" on a read failure
*by design*, because a merchant panel that 500s over a banner, a feature list or a release note is a
worse outcome than one that misses it — so the log line is the only place the difference between
"there is nothing" and "we could not look" is recorded. Without it, a misconfigured environment and
an empty table are indistinguishable from outside.

| row | the surface it explains |
|---|---|
| `WorkspacePreferences could not read a stored preference.` | the collapsed navigation rail falls back to the employee's session, so the panel still renders and the preference simply does not follow them to another device (`J53`) |
| `WorkspacePreferences could not store a preference durably.` | the same, on the write: the session was written and reports success, so the employee's own device is correct and only the cross-device half is lost |
| `MerchantFeatureExplanations could not read the feature flags.` | the merchant's `my-features` screen shows its empty state (`J47`) |
| `ReleaseNotes could not read the release notes.` | the merchant's `What's new` screen and the operator's list show their empty states (`J46`) |
| `DocumentationEditorialAccess could not read the delegations.` | the editorial gate fails **CLOSED** — operator-only, which is how the product behaved before `I19` — and this line is what distinguishes that from "nobody is delegated" (`I19`) |
| `DocumentationReviewHistory could not read the history of an article.` | the editorial screen shows no review history for an article (`I19`). The message carries **no apostrophe** deliberately: the first draft said *an article's history* and this document's own census matched it as *could not read an article*, stopping at the escaped quote, so the row and the source could never agree |

### The eight rows added 2026-12-05 (`INV-008`, recorded shipments), with their destination and reader

The owner's ruling of 2026-12-05 approves *"proper recorded shipments with an independent shipment
data model"*, requires that shipment quantities be prevented from *"exceeding legitimate remaining
quantities"*, that *"inventory integrity, cancellation, return and exchange consistency"* be
preserved, and that order-level fulfilment be derived or reconciled from the shipment rows *"so the
two cannot silently disagree"*. **Seven of these eight rows exist because of that last word.**

`App\Services\OrderShipments` is a raw-query service over two development-and-test tables
(`order_shipments`, `order_shipment_lines`). It holds no Eloquent model, deliberately, and it writes
`store_id` explicitly at every statement. Every one of its reads can fail for a reason that is not
the caller's fault — the tables are not migrated on this installation, a column is unreadable, a row
was written by something else — and **every one of those failures has to come out as "no shipment may
be recorded" rather than as "nothing is shipped"**, because the two look identical on a merchant's
screen and only one of them is safe. These lines are what separates them in the log.

| the line | why it exists, and what its absence would hide |
|---|---|
| `The shipments recorded against an order could not be listed` | the panel and the API draw an order with NO parcels. Indistinguishable from an order that genuinely has none, which is the ordinary case, so without this line a store whose tables are half-migrated looks like a store nobody has shipped from |
| `A shipment could not be read` | one parcel, by id, for a state move or a post-write re-read. The handler then answers *"That shipment was not found on this order"* — the same sentence a cross-order id gets, which is deliberate (it names no row to a caller who may not own one) and is exactly why the real reason has to be in the log |
| `A shipment was refused: it would exceed the units still available to ship` | **THE OVER-SHIP BOUND FIRING.** Not an error: the refusal is the product working, and it is recorded because a merchant repeatedly hitting it is either mis-reading a screen or has a line whose cancelled/returned/exchanged withdrawal nobody told them about. It carries the order, the line key, the units asked for and the units available — no principal and no customer data |
| `The shipped units of an order could not be read, so no shipment may be recorded against it` | the committed-units read that the bound is computed FROM. Fails CLOSED: with this unreadable the service refuses the whole write rather than treating zero as "nothing shipped yet", which would let a second parcel ship units a first already took |
| `The units an exchange withdrew from an order could not be read; no shipment may be recorded against it` | the same, for the exchange side of the withdrawal. `max(returned, exchanged)` is the withdrawal because an exchanged unit is a SUBSET of a returned one, so an unreadable exchange table makes the remaining figure too HIGH — the one direction that oversells. It refuses |
| `The recorded shipments of an order and its order status disagree` | **THE RECONCILIATION, AND THE ONE ROW THAT IS NOT A FAILED READ.** `orders.delivered_status` is written by nine other doors, by the shipped Flutter app and by a courier webhook, and `INV-008` is not authorised to change what it means, so the two CAN drift. `ShipmentState::reconcile()` classifies every way they can, the order screen prints the finding and this line records it. The ruling's operative word is *silently*: the disagreement is permitted, its being unnoticed is not |
| `An order could not be read for its shipments` | the order row itself. Guards the case where a caller holds an id for a row that has gone, which would otherwise make the position read as an order with nothing to ship |
| `A shipment refusal had no merchant-facing sentence` | `App\Support\Orders\ShipmentSentences` maps every refusal outcome to one bilingual sentence. A new outcome added to the service and not to the table would otherwise reach a merchant as *"Something was wrong."* — a screen that says nothing actionable, and the only signal that a sentence is missing. It carries the outcome key |

**Their destination** is the application log, `storage/logs/laravel.log`, through the default stack —
the same destination as every other row in this document. They carry order ids, store ids, shipment
ids, line keys and unit counts; **no principal, no customer name, no address and no payment
identifier**. The one line that carries a free-text value is the refusal-sentence row, and the value
is the service's own outcome constant.

**Their reader is the platform, and for six of the eight that is the only correct reader.** A
merchant told *"the shipments table could not be read"* learns nothing they can act on and would
reasonably conclude their own data was lost; what they are shown instead is the refusal sentence that
says what to do next (*"Shipments are not available on this installation yet."*, *"That is more than
this order has left to ship. Nothing was recorded."*). **The reconciliation row is the exception and
is read by BOTH**: the merchant sees the verdict on the order screen in their own language, and the
platform gets the line — because a divergence a merchant can see and nobody records is a divergence
that is noticed once and then lived with.

**What to do when the read-failure rows fire** is one thing in almost every case: the two tables are
not migrated on that installation. **No production migration is authorised** (the ruling says so in
terms), so the honest response is that the feature is off there, which is what the merchant is told.
A read failure *with* the tables present is a real fault and belongs with the schema.

**TWO OF THESE MESSAGES WERE REWORDED TO BE VISIBLE TO THIS DOCUMENT'S OWN CENSUS, which is worth
recording because the next person will hit it.** `SecurityLogInventoryTest::censusFromSource()`
matches a message with `[^\'"]{10,200}`, so a single-quoted PHP string containing an escaped
apostrophe is captured only up to the backslash — and `'An order\'s shipped units could not be
read…'` yields nine characters, below the ten-character floor, so the line was **invisible to the
census and would have carried no entry here at all**. The two lines now read *"The shipped units of
an order…"* and *"The recorded shipments of an order…"*. The same correction is recorded one section
up for a documentation row, in the opposite direction (there the census matched a TRUNCATED message
and the row could never agree with it); **both were found by the test rather than by reading it,
which is the argument for keeping the ratchet rather than for widening the regex.** Measured
repo-wide on 2026-12-05: these were the only two `critical`/`warning` call sites in `app/` with an
escaped apostrophe inside the first ten characters, so nothing else is currently hidden — but the
hole is in the instrument and not in the two lines, and `GAP`-worthy if a lane ever needs an
apostrophe early in a message.

### The row added 2026-12-02 (`J45`, the announcement feed's scan ceiling), with its destination and reader

One `warning`, and it is **not** a read that failed — which is what makes it different from the six
below and worth its own section. `App\Support\Help\MerchantAnnouncements::rows()` serves the
merchant's durable list and `GET api/admin/announcements`, and it pages through the published
announcements applying `J45`'s audience predicate in PHP until the caller's page size is filled. The
scan is bounded (`MAX_SCAN`, ten pages). This line fires when that bound is reached with the page
still unfilled, which means a merchant's own announcement may sit below the floor.

**Its destination** is the application log, `storage/logs/laravel.log`, through the default stack —
the same destination as every other row in this document. It carries three integers (`scanned`,
`served`, `wanted`) and no principal, no tenant id, no store id and no user-supplied value.

**IT IS WRITTEN AT MOST ONCE PER PROCESS, AND THAT IS PART OF THE ROW RATHER THAN A TUNING
DETAIL** (added 2026-12-02 by an independent review of the change that added this row). The scan is
reached by every reader who is the audience for fewer rows than the page size asks for, so
unthrottled the line fired **once per request per merchant** past `MAX_SCAN` published rows — which
would have made the line that records an incomplete list the most common line in the log, and a line
that describes the ordinary state is a line nobody reads. What it reports is a property of the
TABLE, that the published history is deeper than the scan will go, not of the request that happened
to notice it, so a second line from the same worker carries nothing the first did not. **The cost,
said plainly: after the first report a worker stays silent for the rest of its life, so this line
says the condition EXISTS and never how often it is met.** The count was never the signal;
`scanned`, `served` and `wanted` are, and the first report carries them. `MerchantAnnouncements`'
private `$ceilingReported` is the flag, and `MerchantAnnouncementFeedTest::the_scan_ceiling_is_reported_once_per_process_rather_than_once_per_request`
asserts both halves — that the first report happens, and that the later ones do not — because a
throttle and a deleted call look identical to a case that only counts the second.

**The rate changed for a second reason too, and it is the one that matters more:** the two merchant
doors were asking the reader for `MAX_LIMIT` rows rather than a screenful, which is what drove the
scan to its ceiling in the first place. They now ask for `MerchantAnnouncements::SCREENFUL`, so the
bound is reached far less often; `GAP-1301` carries what is left of it, which is a reader who is the
audience for NOTHING, for whom no page size helps.

**Its reader is the platform, and that choice is the control rather than an accident.** Telling the
MERCHANT that rows were skipped would be a statement about how many of the platform's newest
announcements are not theirs — the enumeration channel the same change closed, arriving as a
message instead of as a row count. So the merchant is served the announcements that were found and
the platform is told that the list is no longer complete. Without this line the truncation is
silent, and "you have no older announcements" and "we stopped looking" are the same screen.

**What to do when it fires** is a product decision rather than a tuning one: `GAP-1301` records the
residual and `J420` asks the owner whether the durable list should paginate, or whether published
announcements should age out. Raising `MAX_SCAN` moves the floor without removing it; only matching
the audience in SQL removes it, and `2026_12_02_000100`'s own docblock rules that out on collation
grounds — a `whereIn` over pilot slugs groups one way on MySQL and another under SQLite.

**The fifth row is the one worth looking at twice**, because it is the only one whose surface fails
CLOSED rather than soft. `DocumentationEditorialAccess` answers *may this person read unreleased
platform content*, so an unreadable table must answer **no**; the other five answer *what is there*,
so an unreadable table answers *nothing*. Those are opposite requirements, which is why the two
documentation classes are two classes — one `tableExists()` cannot serve both — and why this row's
absence from the log would be the most misleading of the six: a delegated reviewer refused by a
database fault looks exactly like a delegation that was never granted.

### The lines added 2026-12-05 by `J332` — exchange and refund entitlement consistency

The owner's `J332` of 2026-12-03 (**option B approved**) made the exchange door take its original
shipping refund entitlement from the one entitlement calculation the refund door uses, kept the four
components of an exchange separate, and required that the original delivery charge is never counted
twice. Three lines came with it: **one `warning`, which is in the census above, and two `info`,
which are deliberately not** — this document enumerates `critical` and `warning` only, for the
reason its own opening states, and `SecurityLogInventoryTest` asserts that set in both directions.
The two `info` lines are recorded here all the same, because a money decision a reader cannot see is
the trap this document exists for and the level does not change that.

| | |
|---|---|
| **the one `warning` line** | `app/Services/RefundPolicy.php` :: *A store shipping-refund policy confirmation could not be read; the policy is treated as unconfirmed* |
| **the two `info` lines** | `app/Services/OrderExchange.php` :: *An exchange credit was narrowed to the merchandise component of the entitlement* · *An exchange withheld the original shipping entitlement: the order's remaining entitlement cannot carry it* |
| **destination** | the application log, the same channel and retention as every other row here. No new sink. |
| **reader** | a reviewer reconciling one exchange against one order, and the independent financial review `J332` requires. Every one carries `store_id` and `order_id`; the two that record a decision also carry both figures it chose between, which is the whole content of the decision. |
| **why the `warning` exists** | `RefundPolicy::shippingRefundDisclosure()` answers whether the merchant has made the `J371` confirmation, and it fails to *unconfirmed* on an unreadable table. The consequence of being wrong is a merchant being asked again to confirm something they have already confirmed, which costs a prompt and no money — but a prompt that reappears for no visible reason is a support ticket, and the line is what answers it. |
| **why the two `info` lines are not `warning`** | Neither marks a failure or a control refusing anything. The first records that the engine's per-line entitlement contained more than merchandise — the recorded carriage and tax of a view that read as a whole-order return — and was narrowed to the component the ruling names; on a well-formed order with a readable line value the line ceiling has already done that, so this is the arm that holds where the ceiling cannot answer. The second records that an order's remaining entitlement could not carry the whole recorded delivery charge, so the component was withheld rather than apportioned. Both are the ordinary operation of a bound rather than a fault, which is the distinction this document's level split rests on. |
| **a line this change deliberately does NOT add** | A first form of the fix gave the *"has another exchange already taken the delivery charge"* read its own query and its own fail-closed `warning`. It is gone, and not by relaxing anything: that answer now comes from `creditAlreadyCommitted()`'s existing read of the same rows, which already fails closed by answering `null` and making `record()` refuse the whole exchange. One snapshot of one set under one lock, one `catch`, one row in this document — a second query would have been a second snapshot to keep consistent and a second line to read. |
| **none can become noise** | The `warning` line fires only from a `catch` over a single indexed read. The first `info` fires only when the engine's goods figure for a narrowed view exceeds the line's own recorded value, and the second only on an order whose exchanges and settled refunds have already consumed all but part of its entitlement. |

### The three rows added 2026-12-06 (`MKT-007`, the recovery release sweep), with their destination and reader

`app/Services/Marketing/MailRecoveryNudgeTransport.php` — *A recovery nudge could not be sent*
`app/Services/Marketing/MailRecoveryNudgeTransport.php` — *A recovery unsubscribe link could not be issued*
`app/Services/Marketing/RecoveryNudgeReleaser.php` — *A recovery nudge transport raised instead of reporting failure*

**Why they exist.** `MKT-007`'s detection half has existed since 2026-11-21 and sent nothing; this
is the half that sends. A merchant switches automatic follow-up on, and from then on a scheduled
sweep mails the shoppers who left a basket or an unpaid order *and* have a current, explicit consent
event on file for that address in that store. **Nobody is watching when it runs**, which is the
whole reason these three lines exist: the merchant sees a queue whose rows carry a hold reason, and
a reason is written for every refusal the pipeline itself decides — but a mail server that refuses,
an unsubscribe link that cannot be minted, or a transport binding that raises instead of returning
false are not decisions and would otherwise be visible nowhere at all.

- **A recovery nudge could not be sent** — the mailer threw. The candidate is recorded
  `transport_failed` and the ledger claim is released, so the next sweep retries it rather than the
  basket becoming permanently unreachable. One row per failed recipient; the sweep continues,
  because one shopper's mail server must not end everybody else's follow-up.
- **A recovery unsubscribe link could not be issued** — the store's slug could not be read or the
  token could not be minted. **The message is then not sent at all**, and that is the point: an
  automated message goes to somebody who did not ask for that particular message, so a message that
  cannot carry a way out is refused. This line is the only record of a follow-up that was withheld
  for that reason, and a store whose slug is unreadable would otherwise look like a store with no
  consenting shoppers.
- **A recovery nudge transport raised instead of reporting failure** — the seam's contract is a
  boolean, and the shipped binding honours it. This fires when some binding does not. It matters
  more than it looks: without the surrounding `catch`, an exception would escape with a reservation
  standing and no release, which makes that basket unrepeatable for ever — strictly worse than the
  duplicate the reservation prevents.

**What they carry, and what they do not.** The store id, and the exception's CLASS. No address, no
shopper name, no basket contents and no exception message: an exception string can carry the
recipient it failed on, and these logs are read by whoever administers the server rather than by the
merchant whose customer it is. The hold reason the merchant needs is on the candidate row, on their
own screen, in their own language.

**Destination.** The default log channel, like every other line in this document; no new channel and
no external sink.

**Reader.** A human after the fact — the person asked why a store's follow-up is quiet, or why a
sweep that reports `ran, sent 0` sent nothing. None of the three is read by code and none changes
any outcome.

**None can become noise.** Each sits inside a `catch` over a single operation, and the first two are
additionally bounded by the merchant's own daily cap: a store that cannot mail at all logs at most
`daily_cap` lines a day, not one per queued row. The third cannot fire at all against the shipped
binding.

---

## Integration additions (2026-12-07) — refusal and anomaly lines from the integrated lanes

The sales-channels, storefront, payments (Powertranz / SenangPay), inventory (`INV-003`), shipments
and returns-inspection lanes each added refusal or anomaly log lines on their own paths. They are
listed here so each has a stated destination and reader; `SecurityLogInventoryTest` is what required
it, and it was the integration — not any one lane — that had to add them, because that test lives in
`tests/Feature/Security` and is in no lane's per-slice set.

**Destination.** The default log channel, exactly like every row above — each is a context-only
record (no exception in its context), so larabug's Monolog handler discards it whatever its level
and it is never delivered to an external sink. No new channel is introduced.

**Reader.** A human after the fact, reading the application log: a payment that would not resume, a
stock figure that moved under a count, a shipment or inspection worklist that could not be read.
None is read by code and none changes an outcome — each guards a single refusal or sits inside a
`catch` over one operation.

| File | Message |
| --- | --- |
| `app/Http/Controllers/BundleSelectionController.php` | bundle add: validated selection produced no cart lines |
| `app/Http/Controllers/CartController.php` | product_cart: refused an unacceptable product personalisation |
| `app/Http/Controllers/Concerns/GuardsGatewayReturn.php` | Provider capture reference already recorded for this store and gateway. |
| `app/Http/Controllers/PowertranzPaymentController.php` | Powertranz return refused: the slug names no store. |
| `app/Http/Controllers/PowertranzPaymentController.php` | Powertranz return refused: the stored checkout belongs to another store. |
| `app/Http/Controllers/PowertranzPaymentController.php` | Powertranz return refused: this store has no usable Powertranz endpoint. |
| `app/Http/Controllers/SenangPayController.php` | SenangPay storefront return refused: return hash mismatch. |
| `app/Services/OrderShipments.php` | A shipment queue page could not be completed |
| `app/Services/OrderShipments.php` | The store shipment queue could not be read |
| `app/Services/ProductStockService.php` | INV-003: counted stock not applied: the figure had moved |
| `app/Services/ProductStockService.php` | INV-003: stock adjustment refused: not enough units to remove |
| `app/Services/ReturnInspection.php` | The return inspections for a page of orders could not be listed |
| `app/Support/Commerce/ProviderCaptureReference.php` | Provider capture reference not carried: no checkout state to attach it to. |
| `app/Support/Orders/ReturnInspectionQueue.php` | The return inspection worklist could not be read |
