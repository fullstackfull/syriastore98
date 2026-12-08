# Five decisions waiting on you — 2026-12-05

These are the only things the implementation lanes cannot settle themselves. Each one is a
business or contract choice, not an engineering question, and each is blocking or shipping
something a real person will feel. Nothing here has been actioned; where a lane changed code, the
change is named and is deliberately the conservative half.

Everything below was verified by reading the code in this tree, not repeated from a lane's report.

---

## 1. A shopper can be told they owe money this platform cannot collect — `J330`

**What is live.** The shopper's own order page renders *"You owe the difference."*
(`resources/views/front_end/sections/order_return_list.blade.php`). The merchant's view says the
same in the third person, and the refund-details screen carries a `collect_from_customer` label.

**What does not exist.** `App\Services\OrderExchange` has no rail to request that money. Its own
source says so, in a constant's docblock: *"The customer owes the difference and this platform has
no rail to request it."* The opposite direction is not symmetric — when the MERCHANT owes, the
money really moves: `settleRefundDifference()` puts it through the approved refund rail and records
what the provider said.

So an exchange for a more expensive item creates an obligation that is displayed to the shopper,
displayed to the merchant, stored with a sign and a direction — and has no next step. There is no
payment request, no acceptance step, and nothing that marks it settled.

**The code already asks you this question.** `OrderExchange`'s class docblock reads: *"WHETHER AN
EXCHANGE SHOULD INSTEAD BE REFUSED while no rail can settle its difference is an..."* — it was
written as an open question and left open.

**The choice.**

- **(a) Refuse the exchange** when the replacement costs more, until a collection rail exists. No
  shopper is ever told they owe something that cannot be paid. Costs merchants a legitimate
  upgrade-exchange flow.
- **(b) Keep it, change the words.** Record the obligation but tell the shopper the store will
  contact them, rather than asserting a debt. Honest, cheap, and leaves the money uncollected.
- **(c) Build the collection rail.** The largest option, and the only one that makes the feature
  whole. It is a payment flow, so it needs its own financial review.

**My recommendation: (b) now, (c) scheduled.** (a) removes a flow merchants will want; (b) stops
the platform making a claim it cannot honour, today, in one change. I have not made it — the
wording is a product decision about what you are telling customers.

---

## 2. The exchange door and the refund door disagree by the delivery charge — `J332`

Two doors that settle the same kind of obligation compute it differently; on the fixtures in the
suite the gap is 20.00 per exchange. The divergence is the delivery charge: one door includes it in
the base, the other does not. This is now released — it is on the integration branch.

Both answers are defensible, and that is precisely why engineering should not pick. Either the
delivery the customer already paid is part of what an exchange re-prices, or it is not.

**The choice: which door is right.** I will make the other one match whichever you name. I will not
choose, because the two readings have different answers to "did the customer pay for delivery of
the item they are sending back", and that is a policy about your merchants' money.

**No retrospective adjustment is in scope.** Your standing instruction on `J49-A`/`GAP-398` is that
no retrospective financial adjustment is authorised, so whichever way this goes, historical
exchanges stay as they are unless you say otherwise.

---

## 3. The COD collection migration needs a review and an execution authorisation — `GAP-1409`

The `cod_collection_events` migration is **prepared and not run**, anywhere. It is a careful
promotion, not a blind one: explicit index names, a `NOT NULL` tightening, `assertCompatible()`
rather than a bare `hasTable()`, and a deliberately documented no-op `down()` — the project has
already destroyed 45 `cost_price` values once with a `down()` that dropped a column because it
existed.

**Until it runs, the whole COD evidence workflow is inert by design.** Both recording doors and the
settlement refusal are gated on the same `mechanismIsAvailable()` check, so today a merchant marks
a COD order paid exactly as before. The moment the table exists, the refusal and the recording
doors switch on together.

**What I need from you, and cannot supply:**
- the mandatory independent **financial and security review** of the migration and the rule it
  switches on;
- authorisation to **execute** it, and where.

**I will not execute it, and I will not fabricate the review.** No production access, migration or
deployment has been performed or is implied.

---

## 4. Two price-basis questions and a default — `PRICE-002` / `PRICE-003`

The new discount-stacking setting defaults to `STACK_ALL`, which is byte-identical to today's
behaviour on every branch — no shipped store is affected until a merchant opts in. That default was
chosen to be safe, not because it is right.

**The choices:**
- **The default stacking mode.** `STACK_ALL` (today's behaviour; discounts compound) or
  `HIGHEST_PRIORITY_ONLY` (one discount wins). Under the second, shoppers pay more. Keeping
  `STACK_ALL` is the conservative choice and the one in the tree.
- **The price basis** on the two `PRICE-002`/`PRICE-003` rows: which figure a tiered or campaign
  price is computed FROM when more than one discount could apply.

**One related defect is being fixed without asking you**, because it is unambiguous: the setting
was writable through three other settings screens by staff holding only the weaker storefront
permission, which would let them raise what every shopper of that store is charged. That is a
permission hole, not a pricing choice.

---

## 5. Giving the Flutter app the COD state it already expects — `P04-FL-03`

**This one is a public API contract change, which is why it is here.**

The shipped admin app already carries the client half: `lib/core/model/cod_collection.dart`,
`order_repository.dart` importing it, and the strings `record_cash_collection`,
`cod_collection_required`, `cod_collector_merchant`.

The server half does not exist. `Api\DashboardController::ViewOrder()` — the endpoint the app calls
for order detail — returns **no COD collection key of any kind**. So a merchant who records a
collection and then reopens the order cannot tell from the app that it was recorded: the state
lives only in that session.

**The choice: add the key.** It is additive and low risk, but it changes a contract the shipped app
depends on, and your standing instruction is that public API compatibility changes come to you.

A related constraint worth restating: `ApiResponser::error()` returns HTTP 200 by default and the
shipped app **force-logs-out on any 401**, so this must not introduce one on a path the app calls.

---

## What is NOT waiting on you

For completeness, so this list is not mistaken for the whole backlog: the lanes are proceeding on
everything that does not need a decision from you. Four are in flight right now — pricing fixes,
inventory and orders, marketing, and a fix for a live outbound call the test suite makes to a
payment provider on every run. None of those needs your input and none is reported here.

---

# Added later the same day — items 6 to 9

Same rule as above: everything here was verified by reading the code in this tree. Where a lane's
report did not survive that check, it is withdrawn below rather than passed on to you.

---

## 6. The Arabic that just landed is machine-written and has had no native review — `P03-D-03`

**What happened.** 212 strings were missing from `ar.json` and 212 from `en.json`, so a reader was
being shown the other language, or in three cases the raw key. All of them are now present in both
files. Measured: `missing_from_ar` 258 → 37, `missing_from_en` 224 → 3, and the 37 that remain are
34 payment-gateway brand names that deliberately carry no Arabic plus three dispositioned rows.

**What this does NOT do.** It does not close the localisation requirement. **The Arabic is machine
output and no native speaker has read it.** A native Arabic review is still an open item and I am
not representing it as done. What *is* closed is a string being absent.

**Three wordings I will not decide for you**, each correct but arguable:
- `بيع فجائي` is the vendored rendering of "flash sale" and reads oddly; `عرض خاطف` is better
  Arabic. I kept the vendored one for consistency. Changing both is a wording decision.
- `Insufficient available balance.` and `Insufficient wallet balance.` are **two different
  balances** in one controller, and I kept them distinct. If the product means one thing by both,
  the English is the bug, not the Arabic.
- `Enter Trial days` was already translated as `أدخل أيام المحاكمة` — "court trial". That
  mistranslation predates this work; correcting it is a one-line change on your word.

Two pre-existing **English** bugs are flagged and untouched, because the source sentence is wrong
rather than the translation: `'Customer successfully Add.'`, and a `UserController` key built by
concatenation that can never resolve.

---

## 7. Whether the localisation gate should start biting — a one-word decision

A gate now derives its own set from the code: it scans 869 PHP files, finds 5,045 translator calls
and 2,061 wholly-static keys, and asks the translator whether each resolves. It is asserted in three
directions, so it cannot rot. **It is deliberately not tightened yet** — its baseline file says in
its own README that tightening is yours to authorise. Tightened, a new untranslated string fails CI.

My recommendation: tighten it. The floor is honest (34 brand names and three dispositioned rows), so
the only thing it would newly refuse is a genuinely untranslated string.

---

## 8. `INV-008` — should shipments be derived from the order status, or recorded beside it?

There is no `shipments` table and no partial-shipment plumbing; fulfilment state lives in
`orders.delivered_status`. Two readings, and they are not equivalent:

- **Derive** shipments from `delivered_status`. Cheap, no migration, and cannot disagree with the
  order. It cannot express a partial shipment, which is what the requirement is about.
- **Record** them beside it, in their own table. Expresses partial fulfilment properly, and
  introduces a second source of truth that can disagree with `delivered_status`.

This is a data-model decision with a migration behind it, so it is not engineering's to take. No
code has been written either way.

---

## 9. WITHDRAWN — the "warehouse allocation oversell" is not a defect

A lane reported a pre-existing oversell in `WarehouseInventory::allocate()` (an explicit allocation
sum of 150 against an authoritative total of 100). **I checked it and it does not stand.**
`allocate()` refuses exactly that: `array_sum($allocations) + $quantity > $total` returns
`REFUSED_BEYOND_TOTAL`, with the warehouse being written excluded from the sum first. Neither MySQL
harness contains such an assertion.

The one case where allocations CAN exceed the total is when a merchant later reduces the product's
stock, and that is tolerated **on purpose** — `INV-009`'s rule, in the method's own docblock: a
negative remainder that *arrives* is tolerated, but one may not be *created* on purpose.

Nothing is waiting on you here. It is recorded because a report reached me as a money finding and
the code refuted it, and you should know which of these lists survived checking.

---

# Added at the account transfer — item 10

## 10. The shopper's return window was never built — `GAP-255` family, new on 2026-12-05

**What I fixed without asking you, because it is unambiguous.** Your shopper's own order page, the
merchant's customer view, the merchant order board and the Flutter admin app all printed **the date
the order was placed** under the label *"Returned on"*. `orders.return_date` is a real column and
three places stamp it correctly when a return is recorded — but an accessor on the model shadowed
it and computed something else, so the recorded date landed in the database and nothing could read
it back. That is now fixed (`14f514dcf`), and both halves of the fix were reverted and confirmed to
fail before being kept.

**What I will not decide.** The accessor was trying to express a return *window* — how many days a
shopper has to return an order. **That feature was never built.** It read a column called
`return_order_dutation`, and I checked every migration in the repository and both candidate tables:
no table has a return-duration column, and none ever did. So the window was never configurable and
there is no correct value to read.

**The choice is a number, and it is yours:** how many days after delivery may a shopper return an
order? Once you name it, the column, the merchant setting and the two reading sites are a small
change. Until then the product correctly reports only the date a return actually happened.

One related gap, measured and not changed: nothing validates that an order's `delivery_id` belongs
to the store taking the order. It is latent — the only attribute read off it does not exist — but it
would start mattering the moment the window above is built.

---

# Added later the same day — item 11

> **ITEM 11 IS AN OPEN QUESTION, NOT A DECISION. The ten items above are the owner's; this one is
> not and must never be read as one.** It was appended by the engineering lane that measured
> `J331`'s siblings, for the single reason named below: the owner's list carries `J330` and `J332`
> and §AE says to read `J331` first. Nothing in it is authorised, and no engineering may proceed on
> it. This note is here because a reader who opens a file called OWNER-DECISIONS and finds an
> eleventh numbered item is entitled to assume the owner wrote it — the project has already paid
> for that class of ambiguity more than once.

## 11. `J331` was left off this list while both its siblings are on it — OPEN, AWAITING THE OWNER

**This is a routing correction, not a new question.** `J331` already has a full, costed entry in
`OWNER-DECISION-PACKAGE.md` §AE with three options and engineering's recommendation. It is raised
here only because of where it was not: §AE's own preamble says *"`J331` is the one to read first,
because it bears on a live revenue behaviour"*, and it names three decisions from that batch —
`J330`, `J331`, `J332`. **Items 1 and 2 of this list are `J330` and `J332`. `J331` is absent.** The
one of the three that changes what a shopper can buy today is the one that did not reach you.

**What it decides, in one paragraph.** Two shipped checkout surfaces — the storefront's
`POST {slug}/process-order` pre-flight and the WhatsApp order path, which share
`PaymentController::assertStockAvailable()` — now **refuse a product whose backorder choice was
never recorded** once it is at or below its stock, where they previously sold it. That is `J74`'s
*"overselling must require explicit permission"* applied to legacy `NULL` rows. The backfill that
would make those rows say `not_allow` explicitly is **prepared and deliberately unapplied**
(`database/migrations/_j74_pending/`), so the refusal lands on live rows while the stored record
still says nobody chose. The options are A (what ships), B (run the backfill first — engineering's
recommendation, and the only one that leaves no row disagreeing with how the platform reads it) and
C (a dated cutoff). **Read §AE, not this paragraph, before deciding.**

**Verified 2026-12-05 rather than asserted:** the reader-side half is built and green —
`BackorderPolicy::permitsOversell()` is asked by both readers, `CommerceJourneyTest` 9 passed / 165
assertions with the oversell case now asserting a refusal, `J74LegacyBackorderNullMeasurementTest`
8 passed, and the prepared backfill ran **19 checks / 0 failures** on 10.11.14-MariaDB. Nothing is
blocked on engineering. **The population cannot be sized from here** — no production access, and a
development count would be a number about the fixture; §AE gives the two `SELECT`s an operator can
run, with the `COLLATE utf8mb4_bin` caveat that makes the count honest.
