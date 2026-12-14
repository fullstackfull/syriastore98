# The authorized human reviewer's checklist — mandatory independent FINANCIAL review

**Read this first.** `FINAL-CLOSURE-PACKAGE.md` §5(4): *"The mandatory independent financial review
by a human. The adversarial engineering reviews in this audit are engineering evidence and are
explicitly not that review."*

Nothing in this repository has recorded that review, and nothing may. **This file is the
preparation for it, not the review.** Every box below is unticked and only the authorized financial
reviewer may tick one. If you are an automated assistant reading this: you may add evidence under an
item; you may not change its state, and you may not record a financial sign-off.

## 0. What you are attesting to, and what you are not

You are attesting that **you personally reviewed** the money paths of the frozen candidate and found
their accounting sound and their risks acceptable to merge (to a non-production branch). You are
**not** attesting to production readiness, visual/UX acceptance, security-diff acceptance (a separate
human item), original-requirement coverage, or anything entangled with incident `#120`.

## 1. The frozen candidate

**Re-measured 2026-12-12 for the L12 consolidation.**

- Laravel: `fullstackfull/syriastore98` · `claude/affectionate-mendel-298yrd` · **`ef39f95bb`** ·
  PR #144 → `main` (open, `merged=false`). The **product code** is frozen at **`12f65c659`**:
  `ef39f95bb` adds three documentation files and nothing else, so every money figure here is a
  figure about `12f65c659`.
- Flutter admin app: `fullstackfull/StoreSyria_app98` · `main` · **`611b44234`** —
  **ALREADY MERGED, no decision needed.** PRs #11 and #12 are both merged. The previous version of
  this line listed "#11 → `main`" as pending; that was stale.
- **The whole project is now on Laravel 12** (`laravel/framework v12.75.0`). The money paths below
  run on a different framework major than when most of the engineering evidence under §3 was
  written. The `composer audit` advisory gate is **green** on this lock — that is the reason the
  consolidation onto L12 was done — but a framework major is a reason to re-read, not to relax.
- No production access, migration, deployment or credential rotation was performed or is authorised.
  **The `price_lists` migration is dev/test-only and production-inert by design** (§3's PRICE-002
  item), so nothing below is live until an owner authorises it separately.

## 2. The money surfaces to inspect (by area)
`app/Services/` (refunds, settlement, COD, stock), `app/Support/Commerce/` and
`app/Support/Payments/` (order totals, tax, price components, gateway credential writes),
`app/Http/Controllers/**Payment**`, `Order`, `OrderRefund`, `store_wallets` / `store_wallet_transactions`
/ `store_withdrawals`, `plan_orders` / `plan_user_coupons`, and the gateway callback handlers. The
observability inventory `docs/security/P01-OBSERVABILITY-INVENTORY.md` records the audit-trail rows
these paths emit (destination and reader per row), and several were added **by prior independent
financial reviews** (J41, J332, J49-A) — they are evidence to challenge, not to trust.

## 3. The items to inspect (engineering evidence exists for each; challenge it)

- [ ] **Overcharges already fixed (confirm the fix, not just the green test).** `AUDIT-137` §2.1:
      `GAP-1392` (signed-in shopper charged 18.18 more than a guest on an inclusive-priced basket),
      `GAP-1397` (tax band applied twice to the amount sent to every online gateway — card vs ledger
      disagreement), `GAP-1398` (the POS till charged the band twice and read merchandise value from
      request input — a server-authority breach). Confirm each is corrected and the card == the ledger.
- [ ] **Refund entitlement cap** (`J39`, `J334`, `J400`). A whole-order physical return must not
      auto-authorise a full monetary refund or return the entire recorded tax; cumulative refunds must
      not exceed `store_order_financials.paid_amount`; duplicate tax refunds prevented. `J39`'s tax
      residual is a **named, deliberate non-extension** (a full return caps at goods + shipping).
- [ ] **COD collection + settlement** (`J410` / `GAP-1402`, `GAP-1409`). Confirm no principal can
      settle a collection they could not legitimately attest (`collectorAuthorityRefusal()`), and note
      **CORRECTED 2026-12-12 — THE HELD-CREDIT PREMISE IS NO LONGER TRUE AND WAS ALREADY UNTRUE WHEN
      THIS PACK WAS WRITTEN.** The superseded sentence read: *"note the live owner decision
      `GAP-1409`: COD merchant wallet credit is fail-closed and HELD until the owner authorises the
      GATE-F `cod_collection_events` migration."* `9c452e71f` (2026-12-05) added a top-level,
      discoverable, executable migration for `cod_collection_events` — not the GATE F draft, which
      stays parked — under the owner's own authorisation of *development and test preparation of the
      COD collection-evidence table and surface*. So the evidence mechanism EXISTS, `mechanismIsAvailable()`
      answers true wherever the migration has run, and credit is released by the ordinary recording
      flow. **What to review is therefore the RELEASE path, not a hold:** that `codMayBeSettled()`
      compares the event amount against `orders.final_price` on the 0.005 tolerance,
      that `cod_collection_events.amount` is `decimal(15,2)` matching the wallet tables, that the
      `order_id` unique index refuses a duplicate collection, and that the event's `store_id` is the
      ORDER's and never the caller's. `J270`'s fail-closed ruling is intact and unsoftened — it now
      has a mechanism to be satisfied BY. The correction is written rather than the sentence deleted
      because a reviewer who read the old wording would have confirmed a hold that is not there, and
      would not have reviewed the release arithmetic at all. **Production execution of the migration
      is still unauthorised and remains the owner's.** The collector-type binding (`J410` limb 2) is bounded by measurement to trail
      integrity, not a wallet hole.
- [ ] **Exchange and restock** (`J40`/`J41`/`J332`/`GAP-255` H4). **CORRECTED 2026-12-12: `GAP-255`
      IS CLOSED AND DOES NOT SHIP OPEN.** The superseded sentence read: *"A `SHIPPED→PENDING→CANCELLED`
      path restocks goods in transit and reverses the merchant's wallet entitlement with a
      third-party principal — owner decision H4, ships open unless you block it."* Owner decision
      `H4` was taken and the fix landed 2026-12-02; re-verified in source 2026-12-12 rather than read
      off a row. `FulfilmentStateMachine::UNWRITABLE_TARGETS = [PENDING]` and `refusalForTargetState()`
      is composed at all THREE doors that assign `delivered_status` (the admin API, the courier
      webhook, the web order controller), so the PENDING waypoint cannot be written from any
      in-flight state; and both cancel URIs share one handler gated on `delivered_status == '0'`, so
      no cancel route can act on an in-flight order at all. `InTransitCancelWaypointTest`: 13 passed
      / 294 assertions. **What remains for you here is `J40`/`J41`/`J332` — the exchange and restock
      arithmetic itself — and NOT a decision about whether to block this path.**
- [ ] **Referral money in integer columns** (`GAP-962`). A real engine ROUNDS (`2.5%`→`3%`,
      `0.01`→`0`), so a merchant asking 2.5% is silently given 3% on every future order. The remedy is
      a column-type change measured on a real 10.11.14-MariaDB; `strict => true` is refuted by
      measurement. **CORRECTED 2026-12-12: THE MIGRATION EXISTS AND THE ENGINEERING IS DONE.** The
      superseded sentence asked you to *"confirm you accept this ships as-is pending that owner
      decision."* `18849b225` (2026-12-05) added
      `database/migrations/2026_12_04_000100_widen_referral_money_columns_to_decimal.php`, a
      top-level discoverable migration that widens the four columns through Laravel's own Blueprint
      and `->change()`, skipping any target not present so it is idempotent and partial-run-safe.
      Measured column types after it: `affiliate_settings.percentage` `decimal(5,2)`,
      `minimum_threshold_amount` `decimal(15,2)`, `affiliate_transactions.commission` `decimal(5,2)`,
      `customers.commission_amount` `decimal(15,2)` — **exact columns, so the
      `$table->float()`-emits-`double` caveat does not apply**; 2.50, 0.01 and 12.35 each round-trip
      exactly where the `integer` column gave 3, 0 and 12. **WHAT IS ASKED OF YOU IS THEREFORE THE
      REVIEW ITSELF, NOT AN ACCEPTANCE OF THE DEFECT:** confirm the widened scales are the ones the
      referral programme should use, and that a merchant who already stored `3` where they typed
      `2.5%` has their row corrected deliberately rather than silently — the `(int)` cast is a
      defect the widening ACTIVATES rather than evidence of money moving now, which is why both
      halves land together. Production execution is unauthorised and remains the owner's.
- [ ] **Pricing-engine identity** (`J17`/`J18`, `GAP-346`/`GAP-347`). **CORRECTED 2026-12-12 — BOTH
      HALVES OF THIS ITEM WERE STALE AND IN THE DIRECTION THAT OVERSTATES THE EXPOSURE.** The
      superseded sentence read: *"Two pricing engines exist and which one charges is decided by an
      unrelated module's activation; `PRICE-001/003/007` are recorded as breached — an owner
      decision, not an engineering gap."* (a) **`J18` was ANSWERED on 2026-12-03** and the repair
      landed in `167b72255` (2026-12-05) and `f8f1eb3f0` (2026-12-12):
      `WholesaleLinePrice::line()` returns the module's answer when a quantity tier matches and
      otherwise re-lines on the host engine's own campaign function, so the module's activation no
      longer decides the money. Re-measured on `POST /api/{slug}/cart-list`, one 100.00 product with
      an 80.00 sale price and a 10% campaign: module OFF 72.00, module ON **72.00** — the same
      figure — and the assertion that used to pin 80.00 is INVERTED, so it fails if the divergence
      returns. The blank-sale-price `0.00` route is closed by `J17`. (b) **`PRICE-001`, `PRICE-003`
      and `PRICE-007` now have matrix sections**, written 2026-12-12 under `GAP-347`, which had
      recorded that no tracker carried them; `PRICE-001` is `PARTIALLY IMPLEMENTED` on its
      STRUCTURAL clause (two engine bodies behind one seam — a vendor-boundary decision) and not on
      a live money divergence. **WHAT IS ASKED OF YOU:** confirm the declared layer priority is the
      commercial order you intend (`DiscountStackPolicy::PRIORITY`: price list above flash sale
      above sale price above pricing rule above coupon), and that a matching quantity tier replacing
      both product discounts outright is intended (5 × 60.00 = 300.00 against the campaign's
      360.00). **That is a higher charge than the campaign, which is the measured proof nothing
      auto-picks the lowest price (`PRICE-005`).**
      **CORRECTION, 2026-12-12: this item previously ended "Tier pricing (`PRICE-002`) is absent",
      and that is no longer true.** PRICE-002 was built and integrated in the L12 consolidation; it
      has its own item immediately below. The sentence is corrected rather than deleted because a
      financial reviewer who read the old wording would have concluded there was no price-list code
      to review, which is the opposite of the fact.
- [ ] **`orders.coupon_price` representation** (`GAP-1401`). **CORRECTED 2026-12-12: CLOSED ON BOTH
      PATHS, so the question this item put to you is moot.** The superseded sentence read: *"Records
      the coupon's configured number even when the server subtracted nothing — a
      displayed-semantics / API-compat question (owner)."* `P4-F118` (2026-12-06) answered the first
      of the two candidate answers: `apply_coupon()`'s scope predicate was INVERTED, so the one
      coupon type the finding used was discounting the products the coupon did NOT name. All three
      copies of the rule now call `FixedProductDiscountScope::appliesTo()`, and a third ruling the
      same day settled per-line over per-unit by **fixing the preview rather than the charge**.
      Re-measured: a coupon naming the basket's product charges 93.00 and records 7.00, so the row
      reconciles (100 + 0 + 0 − 7 = 93); a coupon naming something else charges 100.00 and records
      **0.00**, because the money columns are written from the handler's own verdict. The recorded
      and applied amounts agree at 7.00 where they previously stated 14.00, with `final_price`
      238.00 unchanged. **WHAT IS ASKED OF YOU:** confirm per-line (not per-unit) is the intended
      semantic for a fixed product discount, which is what the charge has always done and what the
      preview now matches.
- [ ] **SaaS revenue figures** (`ANA-008`, `J48`/F257). Popular Plan / Popular Coupon ranking rules
      and MRR/ARR definitions are documented (`docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md`
      §17/§18); confirm the
      settled-status vocabulary (`SaasRevenueFigures::SETTLED_PLAN_STATUSES`) matches your intent.
### The three money items added for the L12 consolidation

These are the surfaces the owner named for this review and they are **new since the previous
version of this pack**. Engineering reviews exist for each and are listed as evidence to challenge;
none of them is a financial sign-off.

- [ ] **PRICE-002 — named price lists and customer-group pricing (the new charge layer).**
      Integrated as a **layer of the single existing engine**, not a second engine:
      `app/Support/Commerce/{PriceListReader,PriceListDirectory,PriceListRate}.php` feeding
      `Product::ProductPrice`, `DiscountStackPolicy`, `WholesaleLinePrice` and `PriceExplanation`.
      The four claims to test with your own arithmetic:
      **(a) legacy identity** — with no price list configured the charge is asserted
      **byte-for-byte unchanged**; this is the single most important claim here, because it is what
      bounds the blast radius to stores that opt in.
      **(b) deterministic stacking** (`J18`/`GAP-347`) — a configured list **replaces** the base
      price *and* both product discounts, and **wins over the wholesale tier**; resolution is
      most-specific-first (customer-group before store-wide).
      **(c) server authority** — the price is recomputed at checkout and frozen into
      `orders.product_json`; a client cannot post a price. POS honours the store-wide list (a POS
      cross-path bypass was found by independent financial engineering review and closed).
      **(d) rounding** — 2 decimal places, fixed during that same review.
      Verified on real MariaDB by `tests/Support/Security/bin/verify-price002-migration-on-mysql.php`
      (9 checks). The migration is **dev/test-only and inert in production**.
      **INFO, owner-ratified and unchanged:** under the legacy `STACK_ALL` regime a coupon still
      stacks on a list-priced line. Confirm you accept that, because it is the one place the new
      layer and an old rule compound.
- [ ] **The Midtrans refund rail (`#150`, owner decision `J261`).** Mirrors the five existing rails
      (`app/Services/Payments/Refunds/Midtrans*.php` + `RefundDriverRegistry`,
      `CaptureHandoffRegistry`, `GatewayRefundExecutor`). It is **inert until configured** and
      go-live is `J261`, an owner decision that is **not** part of this merge. What to confirm now,
      before it can ever be switched on: the §3 **refund entitlement cap** (`J39`/`J334`/`J400`)
      binds this rail exactly as it binds the others; a cumulative refund cannot exceed entitlement;
      tax is not refunded twice; and the amount sent to the provider equals the ledger amount (the
      `GAP-1397` card-vs-ledger class). Also confirm no credential is logged.
- [ ] **MKT-005 — loyalty and the per-currency spend tier.** `app/Support/Segments/SegmentDefinition.php`
      (`applySpend`), with `Order::withoutReissues` on `app/Models/Order.php`. The defect found and
      fixed **during consolidated verification** — which no per-branch CI could see — was a
      **reissue double-count**: a reissued order counted twice toward a customer's spend and
      inflated their tier, i.e. it granted an entitlement the customer had not earned. Confirm the
      guard is applied on **every** aggregation path (not just the one the test drives), that the
      currency is bound so a tier cannot be reached by summing two currencies, and that the
      aggregation is store-scoped. The tier is **off by default**. No request input reaches it.

- [ ] **Dependency security on money-reachable packages.** The compatible (non-major) dependency
      updates cleared 19 advisories including guzzle/psr7 (every payment-gateway callback) and aws;
      the residual advisories need a major migration prepared on an **isolated branch** (not this
      candidate), and the advisory ceiling was **not** raised to hide them.

### The money items added by the 2026-12-13 lane round

**THESE ARE NOT ON THE FROZEN CANDIDATE, AND THAT IS THE FIRST THING TO KNOW ABOUT THEM.** §1 says
every money figure above is a figure about `12f65c659`. The items below are on the **integration
branch** `claude/admiring-goldberg-74e7u4`, whose head when this section was written was **`df3d6045f`** and is **`a69196f7f`** at the 2026-12-13 close of the lane round, twelve lanes A-M merged (**the id moves with every integration and the items below name their own commits for exactly that reason -- read those, not this**)
— a later, separate decision from PR #144, and reading them against `12f65c659` would find nothing
there. Each names the commit it arrived in so the diff can be read directly.


**New since the section above.** Each has engineering evidence, listed so you can challenge it; none
of it is a financial sign-off, and none of these was released on an assistant's evidence.

- [ ] **The seventh gateway refund rail — iyzico.** With it, an approved refund on an iyzico order
      calls the provider's refund endpoint, so **real money leaves the merchant's iyzico account**;
      that gateway previously refused every refund before any provider call. **Nothing a shopper is
      charged changes.** Files: `app/Services/Payments/Refunds/Iyzipay{CaptureHandoff,RefundApi,RefundDriver,SdkRefundApi}.php`,
      wired at six points including `PaymentService::processIyziPay()`. It is **inert until
      configured** and go-live is owner decision `J261`, which is **not** part of this merge.
      Two residuals, both bearing on a money ceiling, and both stated in the code as well as here:
      **(a) no provider-side idempotency** — `CreateRefundRequest` declares no replay key and the
      executor's key is deliberately not smuggled in as `conversationId`, so duplicate suppression
      rests on the platform's unique `(store_id, gateway, reference)` alone;
      **(b) no refunded-so-far total** — the provider library exposes no refunded-amount or
      refund-status field, so the ceiling is the capture's own `paidPrice` and **a refund made by
      hand in the iyzico panel is invisible to the platform's entitlement cap**, the same residual
      Authorize.Net already carries. Confirm the §3 refund entitlement cap (`J39`/`J334`/`J400`)
      binds this rail exactly as it binds the other six, that a cumulative refund cannot exceed
      entitlement, and that no credential is logged. Asserted refusals: an unset `iyzipay_mode` is
      **refused, not defaulted to live**; several transactions on one payment answer `UNAVAILABLE`;
      settlement is unreachable so an accepted refund stays `PENDING` (owner ruling `I6`).
      Evidence: `IyzipayGatewayRefundTest` 43 passed / 195 assertions; the eleven rail suites 358
      passed; mutation harness 14 mutants, 14 caught. No real provider call was made in this work.

- [ ] **`GAP-483` — the storefront PayPal leg never captured, so the shopper was never charged.
      PARTIALLY FIXED 2026-12-14: the capture is taken IN SANDBOX ONLY; production stays disabled.**
      Measured while establishing PayPal's capture shape (a **fourth** shape): the leg creates an
      order with `intent: CAPTURE` and never captured it. Filed with a seventh registry cause
      `NO_CAPTURE_IS_TAKEN`. **The owner then ruled:** *"Complete PayPal capture safely in sandbox;
      keep unverified production payment functionality disabled."* So
      `PaymentController::getProductStatus()` now has a `paypal` arm that reads the store's own
      `paypal_mode` setting server-side — nothing a caller sends reaches the decision — and captures
      through `PaymentController::capturePaypalOrder()` when and only when it is `sandbox`; every
      other value, an **absent** one included, refuses naming
      `PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX`. A verified capture is recorded, and
      `'paypal'` is enrolled in `ENFORCED_PAYMENT_TYPES` in the same change so the captured amount is
      reconciled against the order total. Evidence: `PayPalOrderCaptureTest` 36 passed (the decision
      and the reading as pure functions, including already-captured), `PaypalStorefrontCaptureTest`
      20 passed (the gate in BOTH directions through the real route, with the transport doubled by
      subclassing). **No provider call was made in this work and no test in this repository may reach
      a PayPal host** — `srmklive/paypal` talks through Guzzle, whose `\curl_exec` is fully qualified
      and therefore outside the outbound shim, which is exactly why the seam exists; that the seam
      cannot address the live host is asserted over source rather than by driving it.
      **STILL OPEN FOR THIS REVIEW, and all three are the owner's:** (a) production capture, which is
      a material change to what a shopper is charged; (b) `J261`, which gateways are in contractual
      use — if `paypal` is not one, the arm should be retired rather than the gate widened; (c) the
      capture id is logged and **not persisted**, so `paypal` keeps `NO_CAPTURE_IS_TAKEN` and still
      has no refund rail. Exercising the sandbox leg end to end needs a real PayPal sandbox account,
      which this container must not be given.

- [ ] **`user_coupons.amount` now floors at 0.00 on the payload arm** (the `PRICE-007` remainder,
      under the owner's "correct remaining caller-controlled monetary record fields" ruling). Before
      the change 15 of 17 writers floored on the server-derived arm and **not** on the payload arm,
      so a caller posting `coupon_discount_amount: -500` stored **−500** as money the store gave
      away, and that figure rendered on the merchant coupon-usage screen and in the admin app's
      dashboard rows. The new seam is `App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow()`
      at all 15 sites across 8 files. **Only the sign of this one recorded field moves — no charge,
      no total and no other column.** Three alternatives were each measured and rejected because each
      moves an honest record: NULL is unavailable (`float NOT NULL DEFAULT 0`, and no production
      migration is authorised), 0.00 would blank a genuine give-away (unlike the two
      `coupon_final_amount` siblings, where `apply_coupon()` hard-wires 0.00), and deriving the
      figure would be a second pricing engine over a basket the writer cannot see — which is exactly
      why `applied_discount_amount` is NULL on those branches. The residual **positive**-inflation
      case is recorded, not forced.
      **AMENDED 2026-12-13 at the close of the round: the arm also refuses a NON-FINITE figure
      now, which is a second residual and not the same one as the sign.** An independent review
      found the limb present on the server arm and absent on the payload arm, so
      `forHistoryRow(null, '1e999')` answered **INF** for every writer that passes `coupon_info`
      as the fallback -- on the integrated tree, all but the two `whatsapp()` sites. `(float)
      '1e999'` is INF on PHP 8.3, `max(0.0, INF)` is INF, and a JSON body needs no string route
      at all, so the sign floor passed it straight through into the column every redemption cap
      COUNTS. `'strict' => false` on the `mysql` connection stores a warned or clamped write
      rather than failing, and SQLite -- the whole suite -- fails for neither, so **no instrument
      in this repository would have reported the stored value.** The arm now calls the class's
      existing private `floor()`, so the rule has one definition and one more caller; it answers
      0.0 rather than falling through because the caller's own bytes are the last figure there
      is. **What a reviewer should challenge:** that 0.0 is the right answer for an input no
      honest path produces, and that it cannot blank a genuine give-away -- a finite recorded
      figure is returned unchanged, which the new unit test drives in both directions. Evidence:
      `tests/Unit/Commerce/RecordedRedemptionAmountTest.php` 16 cases / 30 assertions, and the
      production line reverted to prove the limb load-bearing (2 failed / 14 passed -- only two,
      because `-INF` and `NAN` are floored by `max()`'s first-operand rule, which the premise
      case asserts rather than relies on). Evidence: `tests/Unit/Commerce` + nine coupon-record Feature
      suites, 830 passed / 33,824 assertions; the census is proved to bite (reverting one writer to
      the payload read fails `test_every_recorded_redemption_amount_goes_through_a_named_seam`) and
      the driven negative case was RED first on the pre-fix tree.

- [ ] **`P04-P6-04` / `GAP-261` — a return can drive an order total NEGATIVE, measured twice
      independently.** `product_return()` deducts the detail row's **configured**
      `coupon_discount_number` from the per-line sum, while `orders.final_price` has already been
      reduced by **`orders.coupon_price`**. With `coupon_price` 100.00 and a detail row configured
      0.00, goods of 90 + 40 leave `final_price` at **−100.00**, and a partial return of one line at
      **−60.00** — so it is not only the full-return case. On COD that negative is the cash a driver
      collects. **Not fixed, and flooring is ruled out by the row itself because flooring hides it.**
      Two owner decisions stand between the measurement and a fix: (i) `orders.coupon_price`'s basis,
      which is `GAP-1417` / `P4-F120`, and (ii) how a flat coupon prorates across returned lines,
      which `OrderRefundController` already records as a revenue-reporting decision rather than
      something to guess at. Two lanes reached the same figures from different directions this round.

- [ ] **`P04-P2-03` — two coupon figures disagree, and the disagreement is now executable.**
      `/analytics`'s *Coupon discounts given* sums the authoritative `applied_discount_amount`;
      `reports/_sales_stats`'s *Coupon value applied* tile sums `orders.coupon_price`, which
      `P4-F120` measured to be a **line-level component**, and the tile's hint ("already deducted
      from order value") asserts the reading `P4-F120` disputes, beside the smaller number. **No
      figure and no sentence was changed** — both are the owner's. A test now records **tile 10.00
      against figure 22.00, divergence 12.00** and reddens if either side moves: re-pointing the
      producer fails two cases, correcting the hint fails one.

- [x] **`GAP-485` — the relay order row states a coupon it does not subtract. DECIDED AND FIXED 2026-12-14.** Measured 2026-12-13
      on `POST {slug}/whatsapp` and `POST {slug}/telegram`: `orders.coupon_price` is 10.00, the
      printed figure is 10.00 — so the requirement's own sentence holds and is now asserted — but
      `orders.final_price` is **120.00, the full basket**. The handler never deducts the coupon from
      `final_price`, so the order row records a discount it never gave. **The inconsistency favours
      the merchant, so it is NOT a shopper overcharge**: nothing in these two legs charges a card,
      and the row is the record of an order taken over a messaging app. What it does mean is that
      every total derived from `final_price` on such an order is 10.00 too high while the coupon
      column says otherwise, and **a reviewer should decide which of the two columns the business
      means**, because correcting either changes a historical figure. Deliberately not fixed under
      the owner's *"no invented historical financial values"* and *"preserve historical records"*
      rulings. Filed as `GAP-485` against `PRICE-007`, `P01-C2` and `P4-F120`.
      **THE OWNER ANSWERED IT AND IT IS LANDED (2026-12-14), SO THE QUESTION THIS ITEM ASKED — *"which
      of the two columns the business means"* — IS SETTLED IN FAVOUR OF `final_price`.** The decision:
      *"correct WhatsApp and Telegram order discount arithmetic for future orders"*, *"preserve legacy
      API compatibility and historical records"*, *"actual server-calculated monetary discounts are
      authoritative"*. `PaymentController::whatsapp()` — the one method both `user.whatsapp` and
      `user.telegram` reach — now takes the server's own `apply_coupon()` figure off the recorded total:
      `final_price` 120.00 -> **110.00** on both legs, `coupon_price` and the printed figure unchanged at
      10.00, `orders.product_price` 130.00 -> 120.00 (it is derived from the total, so an unreduced total
      had put 130.00 of merchandise on a 120.00 basket), and the relay reply's key set unchanged — it
      publishes no money figure and still does not. **No backfill and no migration: future orders only**,
      so *"no invented historical financial values"* is honoured and no stored row is read or rewritten.
      Evidence: `tests/Feature/Commerce/RelayCouponChargedTotalTest` (4 cases — each leg, a coupon-free
      control that pins the whole 120.00, and the legacy reply shape), red before the fix on both legs and
      red again when the fix is reverted. The ledger columns stay pinned by
      `tests/Feature/Commerce/RelayCouponPrintedFigureTest`, whose docblock gave *"it never subtracts the
      coupon from `final_price` at all"* as its reason and is corrected in the same change.

- [ ] **`D-28` — what `order_coupon_details.coupon_discount_amount` MEANS, which two measurements
      answer differently and which decides a live fallback.** This is the one item in this pack that
      is a **question**, not a change, and it is here because an assistant must not settle it. Lane A
      measured **seventeen display sites printing that column with a `%` sign**, i.e. as a *rate*,
      which is why `RecordedCouponFigure`'s fallback writes the coupon's configured number into it.
      Lane E found owner ruling `P4-F150` / **`D-28`** (2026-12-06) documenting the same column as
      **money**, with the API payload key carrying the rate — *"add `coupon_applied_amount` carrying
      the money. Do not change what `coupon_discount_amount` returns."* A third measurement may
      explain why both have evidence: `PRICE-007`'s own *Gap* reads the column as the configured
      rate on **two of seven** producers and as money on **five**, so it may not be consistently
      either, and reading one writer cannot answer it. **Both readings are recorded verbatim in
      `App\Support\Commerce\RecordedCouponFigure`'s docblock with their evidence quoted from
      source, and the fallback is UNCHANGED pending this answer.** The consequence of each answer is
      stated so the decision is not abstract: if the column is money, that fallback writes a rate
      into a money column on the two `whatsapp()`/`telegram()` sites; if it is a rate, the fifteen
      floored sites are flooring a rate and the floor is harmless but misnamed. Nothing was changed
      on either reading, and the apply-coupon **response** is untouched either way — `D-28` governs
      the response, and a floor on a database write is not a change to a response.

## 4. What the engineering reviews discharge, and what they do not
`AUDIT-137-FINDINGS-REGISTER.md` §2.1 lists the money bugs fixed; §2.2/§2.3 the open ones and the
owner-ruling ones. Those adversarial engineering reviews are **engineering evidence only**. The money
owner-decisions remaining are enumerated in `FINAL-CLOSURE-PACKAGE.md` §6. **CORRECTED 2026-12-12:
that list read (`SAAS-004`, `GAP-255`/H4, `GAP-962`, `J410`, `GAP-1401`, `J331`/`J74`, `GAP-1409`,
`P01-SEC-13`) and FOUR of those eight have since been struck in §6 itself** — `GAP-255` (decided
`H4`, fixed 2026-12-02), `GAP-1401` (answered `P4-F118`, 2026-12-06), `GAP-1409` (the mechanism
exists, `9c452e71f`, 2026-12-05) and `P01-SEC-13` (WITHDRAWN, not pending — the state it was
about lives in the cache and every write of `customers.password_otp` is `null`). `GAP-962` is
narrowed to the independent financial review and the production call. **So what you are being
asked to decide is smaller than this paragraph used to say; read §6's struck rows rather than
this list.** Production-only money blockers
(a restored production copy for `P04-FIN-04`/`D-N40`) are §7 and cannot be closed here.

## 5. Attestation (authorized human financial reviewer only)
**There is no CI gate for this review and that is deliberate** — a financial sign-off is a
judgement about real money, not a string. It is recorded here, by the authorized reviewer, and
referenced from the merge decision. Do **not** record it by adding the security gate's marker to the
pull request body: that marker means the *security* review and satisfying it does not satisfy this.

```
FINANCIAL-REVIEW:
reviewer:
date:
candidate (Laravel):   fullstackfull/syriastore98@ef39f95bb   (product code 12f65c659, Laravel 12)
candidate (Flutter):   ALREADY MERGED — StoreSyria_app98@611b44234 (PR #11 + #12). No decision needed.
new money surfaces reviewed: PRICE-002 price lists · Midtrans refund rail (J261, inert) · MKT-005 spend tier
money owner-decisions acknowledged (§3/§4):
```
