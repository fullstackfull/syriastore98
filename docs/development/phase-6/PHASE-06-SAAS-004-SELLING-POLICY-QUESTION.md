# SAAS-004 — the merchant-side selling policy

**Status: §3 is DECIDED (2026-12-06) and implemented. §4a remains open — an envelope question, not
a policy one.**
**Date: 2026-12-04, ruling added 2026-12-06.** Produced by the final #137 audit, from a measured
census, not from a review opinion. The ruling below was taken under the Phase 06 decision authority
and is recorded here, in
`App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard`'s docblock, and in
`LapsedSubscriptionSellingGuardTest::MERCHANT_SIDE_WRITERS` — which is ratcheted in both
directions, so a door's disposition cannot change without editing all three.

---

## 1. What is already decided, and is already live

SAAS-004 — *"تقييد البيع الجديد بعد انتهاء فترة السماح"* — restricts **new selling** after the
subscription grace period, while preserving existing orders, order tracking and support.

That is implemented and **live**, which is itself a correction recorded here because three places in
the repository said the opposite until today:

- `config/saas.php` ships `'grace_period_days' => env('SAAS_GRACE_PERIOD_DAYS', 14)`. The default is
  **present**, settled by owner decision `J27` on 2026-11-30.
- So a subscription that lapsed **15 days ago** refuses new orders on every door carrying
  `App\Http\Middleware\LapsedSubscriptionSellingGuard`, today, for every merchant.
- The shopper is told only *"This store is not accepting new orders at the moment."* — a
  subscription state is commercial information about a third party and is not disclosed.

The preserved surfaces carry the guard on none of their declarations, asserted positively:
`track-order`, `order-track`, `support-ticket`, `add-ticket`, `store-ticket`, `cart`.

## 2. What the census found, and what was fixed without needing a new decision

`tests/Feature/Saas/LapsedSubscriptionSellingGuardTest` previously named **three** route URIs and
asserted each carried the guard. That is a list of doors somebody thought of, not a census. It has
been inverted onto order **writers**: every method in `app/` that constructs or creates an
`App\Models\Order` must now appear in exactly one declared bucket, so a new order writer fails the
suite by default.

Measured population: **18** methods in `app/`, plus **4** files in `packages/workdo/` of which one
writes an order on a request path. Eloquent is the only writer of the `orders` table — 15
`table('orders')` sites in `app/`, none of them an insert, zero in the vendored modules — and a
premise case now keeps that true.

**Three storefront doors were selling on day 15 while the other three refused.** These were closed
today, and they needed no new decision, because the owner has already approved restricting
storefront new-order entry and these are the same act of selling through a different payment method:

| Door | Writer | Why it is storefront entry |
|---|---|---|
| `POST {storeSlug?}/whatsapp` | `PaymentController::whatsapp` | the checkout payment list's relay option; writes `Order::SOURCE_STOREFRONT` from the cart, with no gateway in the method |
| `POST {storeSlug?}/telegram` | `PaymentController::whatsapp` | the same handler and the same form |
| `POST api/{slug}/order-save` | `ApiController::ordersave` | the storefront API's analogue of `place-order`, which was already gated; never built as a return URL |

**And wiring those three doors exposed a real bypass of the guard, which is fixed.** An
independent review of the change found it the same day. `LapsedSubscriptionSellingGuard::resolveStore()`
trimmed the route segment to decide whether to look it up, then queried the **untrimmed** string;
`PaymentController::whatsapp()` is the only order writer in the application that normalises its
slug. So `POST /%20<slug>/whatsapp` gave the guard a slug matching no row — and an unresolvable
store answers *"not restricted"* deliberately, so that an unreadable case can never refuse a
paid-up store — and the guard failed open while the handler resolved the lapsed store and wrote the
order. Both halves are closed (the guard trims; the handler refuses a present-but-blank segment
rather than falling back to the posted `slug`) and both are mutation-proved. **The lesson for this
document:** neither of the two new instruments could see it. A census of *which routes carry the
guard* and a drive proving *one of them refuses* were both correct while the guard was walkable, so
"the door is gated" and "the door refuses the right store" are separate claims.

**One door that looks like a bypass is deliberately left open, and must stay open.**
`ANY {storeSlug?}/get-payment-status` reaches `PaymentController::getProductStatus` — the very
writer the gated `process-order` protects. It is the generic storefront **gateway return**:
`store.payment.status` is built as a `return_url`, `callback_url` or `success_url` **48 times** in
`PaymentService`. Gating it would refuse a sale *after the shopper's money had moved*, which is the
worst outcome SAAS-004 has available. The seven provider-specific return legs are open for the same
reason.

## 3. THE QUESTION

Four order writers create orders **without a shopper checking out**. None of them is gated. None of
them will be gated without a decision from you.

| Writer | Route | What it is |
|---|---|---|
| `OrderController::store` | `POST order` | a merchant types a phone or WhatsApp order into the panel |
| `DashboardController::createOrderViaApi` | `POST api/admin/createOrderViaApi` | the shipped admin Flutter app creating an order |
| `PosController::store` | `POST pos`, `POST pos/data/store` | a POS till serving someone standing in the shop |
| `OrderReplacement::cancelAndReplace` | no route of its own | an exchange that replaces a returned item |

A fifth sits in a vendored module and is not ours to edit in any case:
`packages/workdo/LotteryPrizes/.../LotteryResultController::store` saves a `Paid` order per winning
ticket when a merchant draws a lottery result.

**The question, exactly:**

> After the grace period has expired, should a merchant still be able to create an order from the
> merchant panel, the admin app, the POS till, or the exchange/replacement path?

## 3a. THE RULING (2026-12-06) — gate new sales, not obligations

| Writer | Disposition | Why |
|---|---|---|
| `OrderController::store` | **GATED** | a new sale the merchant collects money for |
| `DashboardController::createOrderViaApi` | **GATED** | the same sale from the admin app |
| `PosController::store` | **GATED** | the same sale across a counter |
| `OrderReplacement::cancelAndReplace` | **OPEN** | completes an obligation already incurred; creates no new revenue |
| `LotteryResultController::store` (vendored) | **OUT OF SCOPE** | `packages/workdo/` is not edited here |

This is option three of the three §3 listed — *"the option engineering would propose if asked"* —
taken for these reasons, in the project's tie-break order:

1. **Master Plan completeness.** `SAAS-004` is «تقييد البيع الجديد» — restrict NEW SELLING. §3's own
   second option says what gating none of them costs: *"a merchant can then keep trading
   indefinitely by taking orders through the panel or the till, and SAAS-004's commercial purpose is
   reduced to a storefront inconvenience."* Leaving the four ungated leaves an approved requirement
   substantially unbuilt, which is the one outcome the scope rules forbid.
2. **Customer and merchant interests.** The exchange path is the only one where refusing hurts the
   SHOPPER: it runs after the customer has handed goods back, so a refusal strands somebody while
   the platform holds both the money and the goods. It stays open.
3. **The POS counter case is answered by what the merchant SEES, not by leaving the till open.**
   §3's strongest objection is the customer standing at the counter with cash. The merchant-facing
   refusal therefore names the lapse and links to renewal — the opposite of the shopper-facing one,
   which withholds the billing state deliberately — so the merchant can clear the block from the
   till in the time it takes to pay. That is requirement 2 of §3's *"what a decision needs to say"*.
4. **Financial correctness.** The restriction begins on day 15 of a lapse, after the owner's own
   14-day `J27` grace period. A sale taken on day 15 is revenue collected on a subscription nobody
   paid for.

**What a merchant sees.** *"Your subscription has ended and the grace period has passed, so new
orders cannot be created. Renew your plan to start selling again."* — in Arabic and English, as a
flash on a browser door and as `{status: false, message, data: []}` at HTTP **403** on
`api/admin/createOrderViaApi`. Never 401: the shipped Flutter client force-clears its session on
any 401.

**The envelope is deliberately byte-identical to the storefront guard's**, so §4a below stays ONE
owner question about one shape rather than becoming two.

**The subscription is read from the authenticated principal**, resolved to its tenant root through
`User::creatorId()`, and never from request input — `createOrderViaApi` takes `store_id` from the
query string and validates only that the row exists, so a predicate built from it would be no
tenant check at all. A staff member is governed by their merchant's subscription; a platform
operator is not a merchant tenant and is never refused. Every unreadable case admits the sale.

**Evidence.** `tests/Feature/Saas/MerchantSideSellingRestrictionTest.php` — 12 cases driving the
guard directly (past grace, inside grace, paid up, the expiry date itself, no grace configured, a
staff member on both sides, the operator, no principal, and a caller-supplied `store_id` that
cannot buy a sale). `LapsedSubscriptionSellingGuardTest::test_the_decided_merchant_side_selling_
policy_is_enforced` is the census half, proved by mutation: removing the guard from `POST order`
fails it.

**The question as it stood is kept below, unedited**, because the reasoning that produced it is
still the reasoning a reader needs in order to disagree with the ruling.

### Why engineering is not answering it

It is a commercial question, and each candidate answer harms someone:

- **Gate them all.** Consistent, and the strongest pressure to renew. But a POS refusal turns away a
  customer standing at the counter with cash in hand, and an exchange refusal strands a customer who
  has *already handed the goods back* — the platform would be holding both the money and the goods.
- **Gate none of them.** Preserves every legitimate merchant operation, which is what the words
  "legitimate merchant, POS or exchange operations" protect. But a merchant can then keep trading
  indefinitely by taking orders through the panel or the till, and SAAS-004's commercial purpose is
  reduced to a storefront inconvenience.
- **Gate some.** The defensible split is *new sales* (panel, admin app, POS) versus *completing an
  obligation already incurred* (exchange/replacement, which creates no new revenue). This is the
  option engineering would propose if asked, and it is still a commercial judgement, not a
  derivation.

### What a decision needs to say

1. Which of the four writers refuse, and which do not.
2. For any that refuse: what the merchant sees. The shopper-facing text deliberately hides the
   billing state; a merchant-facing refusal should presumably say plainly that the subscription has
   lapsed and link to renewal — the opposite requirement.
3. Whether the exchange path is treated as a new sale or as completing an existing obligation.
4. Whether the vendored lottery draw is in scope at all, given `packages/workdo/` is not edited
   here.

## 4. What the ruling changed, and what it did not

- Three doors now refuse past the grace period; the exchange path does not. §3a states which and why.
- `LapsedSubscriptionSellingGuardTest::test_the_decided_merchant_side_selling_policy_is_enforced()` is
  replaced by `::test_the_decided_merchant_side_selling_policy_is_enforced()`, which asserts the
  DECISION in both directions: each writer states its disposition in the decided vocabulary, the
  three new-sale doors carry the merchant guard, none of them carries the shopper-facing one, and
  nothing on the exchange path has acquired a guard. "Gate some" is only honoured if the some that
  stay open stay open.
- **Nothing about the storefront half changed.** The six storefront doors, the eight gateway
  continuation writers and the preserved surfaces (`track-order`, `order-track`, `support-ticket`,
  `add-ticket`, `store-ticket`, `cart`) are exactly as §1 and §2 describe them.
- A merchant whose subscription has lapsed is also still subject to the pre-existing
  `assignPlan(1)` downgrade at next login, which is unrelated to this guard and unchanged.
- **If you want a different split**, edit `MERCHANT_SIDE_WRITERS` in that test file and the
  middleware attachment in `routes/web.php` / `routes/api.php`; the test will tell you if the three
  records disagree.

## 4a. A SECOND, SMALLER QUESTION — the API refusal's ENVELOPE (added 2026-12-05)

`GAP-1403` item (g) was recorded as **OPEN, RECORD ONLY** and had two halves. **The first is now
closed in code and needed no decision:** on an `api/` route the guard chose its medium from the
caller's `Accept` header, so a caller that sent none got `redirect()->back()` — and the `api`
middleware group has no `StartSession`, so that is a **302 to `/` and a flash nobody can read**, on
a path where every other answer in the product is JSON. Measured, then fixed: the guard now asks the
**route** (`LapsedSubscriptionSellingGuard::isApiDoor()`), which is the same rule `CLAUDE.md` §1
records for `P1-SEC-73` — decide by the route, never by something the caller supplies. Driven over
HTTP in both directions by
`LapsedSubscriptionSellingGuardTest::test_an_api_door_answers_in_json_even_when_the_caller_sends_no_accept_header`
and `::test_a_storefront_browser_door_still_gets_a_redirect_with_the_flash`, and the browser doors
keep their redirect.

**The second half is yours, and it is small.** The JSON envelope is `{status: false, message, data}`
at HTTP **403**, where this codebase's own `ApiResponser::error()` ships `{status: 0, …}` at HTTP
**200**. Changing it is a public API compatibility change, which `CLAUDE.md` §2 reserves to you, and
the 403 is deliberate rather than accidental: it must never be a **401**, because the shipped Flutter
client force-clears its session on any 401 (`lib/network/network.dart`'s `_handleUnauthorized`).

| | option | what it costs |
|---|---|---|
| **A** | **Keep `{status: false}` at 403** (what ships). | A storefront API client has to handle one answer shape that differs from every other endpoint's. Nothing breaks today. |
| **B** | **Move to `{status: 0}` at 200**, matching `ApiResponser`. | One consistent envelope, and a refusal that a client checking only the HTTP status would read as a success — which is how a lapsed store's refusal could be mistaken for an accepted order. |
| **C** | **`{status: 0}` at 403** — the envelope of B with the status of A. | Consistent body, honest status, and still different from `ApiResponser`'s own pairing, so the inconsistency moves rather than going away. |

**It is latent either way, which is why it is not urgent and is stated rather than decided.**
Verified in this pass rather than inherited: `tests/Support/ApiContract/manifests/flutter-endpoints.json`
names none of `place-order`, `place-order-guest` or `order-save` — every path in it is an
`/api/admin` one — so no shipped client sees either shape today.

## 5. Evidence

| Claim | Where |
|---|---|
| the guard is live with a 14-day default | `config/saas.php`, `App\Support\Saas\SubscriptionLifecycle::graceDays()` |
| the writer census and its four buckets | `tests/Feature/Saas/LapsedSubscriptionSellingGuardTest` |
| no raw insert into `orders` | `…::test_premise_nothing_writes_the_orders_table_raw()` |
| the `PlanOrder::create(` substring collision — 39 reported for 18 real | `…::test_premise_the_substring_form_of_this_signal_over_reports()` |
| `get-payment-status` is the generic gateway return | `app/Services/PaymentService.php`, 48 `store.payment.status` URL builds |
| the three doors closed today | `routes/customer.php`, `routes/api.php`, and `…::test_every_new_order_door_carries_the_guard()` |
| the api/ refusal is JSON regardless of `Accept`, and web doors still redirect | `LapsedSubscriptionSellingGuard::isApiDoor()`; `…::test_an_api_door_answers_in_json_even_when_the_caller_sends_no_accept_header()`, `…::test_a_storefront_browser_door_still_gets_a_redirect_with_the_flash()` |
| no shipped Flutter endpoint names the three storefront API doors | `tests/Support/ApiContract/manifests/flutter-endpoints.json` (read 2026-12-05) |
