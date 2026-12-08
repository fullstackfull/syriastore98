# Recommendations — owner-decision package, range 1 (`A4` … `J36`)

**What this is.** One row per decision for the owner's one-page brief, covering the 21 decisions in
range 1 of `docs/development/OWNER-DECISION-PACKAGE.md`. Every row is written to stand alone, so the
package does not have to be open beside it. The full recommendation, with its measurement and its
cost, is in each entry of the package itself.

**What this is NOT.** Not an answer. The package's own rule governs here too: *a recommendation in
this file is a recommendation; only a dated `DECIDED` line is an answer.* Nothing below is decided.

**The standing rule that shaped eight of these rows.** Engineering does not invent financial,
commercial, legal, consent or authorization policy. Where an option would do that, the
recommendation is either the most reversible option that creates nothing new, or an explicit
*"engineering recommends none"* with the smallest safe interim posture attached. Both are real
recommendations; neither is a deferral. The eight are listed under NOTES.

**Compiled** 2026-12-02. Every state-of-play claim a single command could settle was re-measured that
day; one was stale (see NOTES).

---

## The 21 decisions

| id | the question in one line | recommended answer | blocks |
|---|---|---|---|
| `A4` | Open the Paytm provider callback route? | **No — leave `PAYTM_CALLBACK_ENABLED` at the shipped empty value** until one real sandbox payment has been driven by somebody holding Paytm credentials. Cost: the provider-callback path stays unverified end to end, so the first real settlement is also the handler's first live execution. | IMPLEMENTATION |
| `B3` | How is `P04-FIN-04`'s order↔wallet axis measured, when it needs a restored copy of production? | **Have the operator run the committed `report-settlement-entitlement.php` in production and return only its aggregate output.** Restoring a copy here is forbidden while incident #120 is open, so it is not a real alternative. Cost: the axis stays unmeasured until somebody with production access runs it. | RELEASE |
| `C3` | May a holder of `Manage Store Setting` alone write four specific setting names? | **No recommendation — already answered.** The owner's `D10` ruling (2026-10-22) says *preserve the existing delegation; do not narrow it.* Cost of that answer: a `Manage Store Setting` holder may place script on a payment-bearing page by design, and `D10` requires the risk documented rather than removed. | NOTHING |
| `D1` | Is an abandoned-basket recovery nudge transactional or promotional, and how is the backlog released? | **On the classification, engineering recommends none — it is the consent decision.** Interim: leave `marketing_consent.enforcement` at `off` and `nudge_min_interval_seconds` at `null`; nothing sends. **On the backlog, "only candidates newer than a date"**, the date being the approval day — the queue already stores `detected_at`, so it needs no new mechanism. Cost: every basket abandoned before approval is never recovered. | IMPLEMENTATION |
| `D2` | Should threshold alerts be delivered, and should trend/anomaly/forecast be built? | **(a) Leave delivery off** — the alert keeps being written with `push_sent => false` and nothing is dispatched, so no classification is made; the cost is that the merchant must come looking. **(b) Engineering recommends none** — a baseline, a notion of normal or a forecast model is the business definition the requirement names as the trap. | IMPLEMENTATION |
| `E1` | Does 24 premium-verified surfaces of 295 satisfy the premium objective? | **Take the second option: "name the areas owed a second premium pass".** Accepting would put the owner's name on a judgement about 225 surfaces nobody has shown them. Cost: capture and review work on a Phase 2.5 surface not yet authorised to start, and `GAP-078` stays open. | RELEASE |
| `E3` | What should happen to the security attestation's human checklist? | **It must stay red, and a named person must work `.github/SECURITY-DIFF-REVIEW.md` and leave the marker.** There is no option to weigh: **the only alternative is automation writing the marker, which would be a falsified security approval and is never recommended.** Cost: no release may truthfully claim a security sign-off until a human gives one. | RELEASE |
| `E4` | `ADM-001` / `ADM-002`: do these recovered requirements describe what exists, a superset, or a replacement? | **`ADM-001`: rule "describes what exists", with `J35`'s decision queues as the one named increment. `ADM-002`: rule on what shipped, not on "not started" — it IS built now (see NOTES)**, read-only by design, managing through the subsystems' existing doors. Cost: coverage would close against surfaces the owner has not accepted, and no operator-side write surface is ever built. | IMPLEMENTATION |
| `E6` | Accept the two `/superadmin` platform screens (revenue, resources)? | **Do not accept on the evidence that exists — take AR/EN × light/dark captures with `APP_DEBUG=false` first, then accept or name what is owed.** Both screens exist and are reachable; what is missing is the capture set. Cost: `GAP-192` stays open until the owner looks. | RELEASE |
| `J14` | Should a basket holding another store's product complete without it, or keep being refused? | **Keep (B), "keep the present refusal and only make it name the offending line".** (A) empties the foreign-product gate's own input against six security cases, and needs a second workstream or behaviour depends on which checkout the shopper reached. Cost: the foreign line's price stays folded into the displayed total (87.00 measured on a 10.00 basket), so (B) gives the affordance and not the arithmetic. | NOTHING |
| `J15` | The storefront focus ring is one fixed colour: a second tone, an outline-plus-shadow pair, or per-theme tokens? | **Per-theme ring tokens.** All 104 failing focus stops sit on theme-owned brand surfaces (76 techzonix purple, 8 greentic green) or a third party's panel; stylique is at 0 and already lands 8.27:1. One second tone cannot serve a purple bar and a green bar. Cost: three declarations to maintain, and **12 of the 104 are a third-party widget's panel that per-theme tokens do not fix.** | NOTHING |
| `J16` | Should the admin API match the merchant web's refusal of operator coupon/tax/shipping writes, or the web match the API? | **Engineering recommends neither — either side resolves a divergence from the owner's own 2026-10-28 ruling, which is authorization policy.** Interim: change nothing; the divergence is already held by two tests that carry `PENDING_AN_OWNER_DECISION` in their names. Cost: what the platform permits depends on which client the operator opened. | NOTHING |
| `J18` | Which discounts may stack, in what order, against which base? | **Engineering recommends none — every option changes what shoppers pay and `PRICE-004` states no rule.** Interim: leave the five compounding layers as pinned and keep `apply_smaller_price_rule` disabled. **One thing engineering can say without choosing: express the answer in the merchants' own existing vocabulary (`all_rules_condition`, `rule_status`).** Cost: `GAP-143`'s 267.00-vs-245.00 and `GAP-346`'s flash-sale half stay unrepaired. | IMPLEMENTATION |
| `J19` | Must a product review require a completed purchase, and what happens to reviews already published? | **Engineering recommends none — it is a trust policy about whose words appear on a merchant's page.** Interim: add no column, change no review's visibility. **One half engineering can ground, because it is a measured impossibility: any rule can only apply forward**, since `product_reviews` has no column in which an existing review could be classified. Cost: the badge truthfully means "verified since <date>", not "verified". | IMPLEMENTATION |
| `J22` | 39 ungated landing-page editor routes are reachable only because they crash: withdraw to 404, or gate and repair? | **Withdraw — "withdraw the 37 routes to 404".** The 500 is the only thing between a roleless staff member and the platform owner's landing-page editor; "fix the 500" is the cheap edit that lands the escalation, and gating propagates a gate that refuses the platform operator. Cost: kept names return 404, so a merchant's buttons stay visibly broken, and the editor stays unbuilt. | NOTHING |
| `J24` | A precision caveat on eleven merchant surfaces overstates its risk a thousandfold: re-word, or withdraw? | **Re-word, not withdraw — and the words cannot be finalised until `SHOW CREATE TABLE orders` is read on production.** The sentence is wrong in magnitude, not existence: a real accumulation error of about a thousandth of a cent does exist, so withdrawal would claim none at all. Cost: merchants keep reading an overstated sentence until the owner writes the replacement; one content decision fixes English and Arabic together. | NOTHING |
| `J28` | Does renewing a plan ADD unused time, or restart from today? | **Engineering recommends neither — it decides what a merchant receives for money already taken, which is billing policy.** Interim, and it is what ships: expiry recomputes from now, pinned as a measurement in three directions. **Cost, and this one grows while nobody decides:** every early renewal discards the remainder (20 of 30 days monthly, worse yearly), so each renewal taken meanwhile turns a reversal into a retrospective refund question. | RELEASE |
| `J29` | What allowance does a merchant with no readable plan get? | **Engineering recommends none of "zero, one, or a free-plan allowance" — an allowance is a commercial grant.** Interim: keep the exhausted-allowance refusal, which grants nothing and has replaced two crashes. Cost: such a merchant cannot add a store or product and is told their allowance is exhausted — true about the allowance, misleading about their situation. One wording repair needs no ruling. | NOTHING |
| `J34` | What review standard must a marketplace app meet? | **Record a deferral alongside `MARKET-003`, for the reason already given on 2026-11-30 — and record it as the owner's, because an engineering report deferring something is not a deferral.** There are no submissions to review. Cost: the machinery stays weaker than it looks (`Check_Parent_Module()` has never fired; nothing compares two versions), so an app admitted before a bar exists is not reversible. | NOTHING |
| `J35` | Must the platform dashboard carry operator decision queues? **DECIDED 2026-12-06 — decided WIDER than this recommendation, under the Phase 06 delegated authority, for the reason this row itself names: the narrow answer leaves five of six by-construction populations invisible. Six populations ship in one read-and-route list at `platform/decisions`, with both of this row's exclusions honoured and asserted; see `docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md`. The recommendation is kept below unedited.** | **Yes — but add no queue derived from `plan_orders.payment_status`, whose `pending` means "awaiting the payer OR the operator"; surface instead the one queue whose rows are the operator's by construction, `platform/approvals`.** Cost: this is the narrow answer — the other candidate queues stay unsurfaced, and separating payer from operator on plan orders still needs a workflow definition nobody has written. | NOTHING |
| `J36` | Which of 27 storefront product reads must filter `status`, and which must not? | **Adopt the three-way partition the measurements imply: discovery filters; fulfilment does not; and the pricing quote is a third kind that must not filter either** — with the predicate, `tax_guest` quotes 0.00 tax instead of 15.00 and reintroduces `P4-F079`, and since the order writers are in the same population a shopper would be shown one total and billed another. Cost: "unpublish" never means "unreachable", which needs an availability gate at the order writer, not a `status` predicate. | NOTHING |

**Totals:** 21 rows. **Recommended on all 21** (none was found closed in the package's own dated
`DECIDED` blocks). `Blocks:` 6 IMPLEMENTATION, 5 RELEASE, 10 NOTHING. On eight, engineering
recommends **no option** and says which policy choosing would have invented.

---

## ALREADY ANSWERED

**One of the 21 is answered — but NOT by one of the package's seven dated `DECIDED` blocks, which is
why it still carries a recommendation.** The brief's rule was to add no recommendation where a
`DECIDED` block closes the entry. `C3` is closed in a *different* document, so instead of a
recommended answer its entry now records where the answer is, what the answer is, and what accepting
it costs — which is what a reader of the package needs in order not to re-ask it.

| id | answered by | the answer, verbatim where quoted |
|---|---|---|
| `C3` (`GAP-044` / `D10`) | the `D10` row of `docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md`, an owner decision of **2026-10-22** — not a block in the package | *"preserve the existing delegation — any holder of `Manage Store Setting` may edit permitted store JS/CSS and analytics; do not narrow it to the owner or invent a new mandatory permission"*, with five conditions: tenant ownership, authentication, CSRF, no crossing into another merchant's or the operator's origin, no server-side secrets, and the delegation risk documented. The same file records that this is the **opposite** of the narrowing this project had recommended. |

The citation in the entry (`:299`) was re-measured on 2026-12-02 and still points at the `D10` row,
so that one has not rotted. What remains on `GAP-044` is engineering verification of `D10`'s five
conditions and a stale ledger row, which `MASTER-PLAN-GAP-REGISTER.md` already records — not a
decision.

Separately confirmed closed by the package's own `DECIDED` blocks and therefore **not** in this
range's 21 at all: `J30`, `J31`, `J32`, `J33`, `J43`, `J44`, `J27`, `J21`, `H1`, `H2`, `H3`.

---

## NOTES

### One state-of-play claim was measured STALE

**`E4`'s `ADM-002` reading.** The entry says *"`ADM-002` ('a Store 360° space'): **not located** —
zero hits across `app/`, `resources/`, `routes/` and `packages/workdo/`. Phase 06 scope, not
started."* Re-run on **2026-12-02** over the same four trees: **10 files**, and a deliberate
implementation rather than an incidental name —

- `app/Support/Operator/StoreThreeSixty.php`, whose docblock names `ADM-002` and quotes the recovered
  text «مساحة Store 360° لمراجعة حالة كل متجر وإدارته من أنظمته الأصلية» verbatim;
- `app/Http/Controllers/StoreThreeSixtyController.php` (`index`, `show`);
- `resources/views/superadmin/store_360_index.blade.php` and `store_360.blade.php`;
- the routes `platform/stores` and `platform/stores/{store}`;
- `App\Http\Middleware\PlatformOperatorOnly` and `App\Listeners\SuperAdminMenuListener`;
- both `resources/lang/en.json` and `resources/lang/ar.json`.

**The package already contradicted itself on this**, which is how the staleness was cheap to catch:
its own INDEX §6 lists "the Store 360 screens" among the surfaces newly owed human acceptance. Per
the brief, the stale sentence was **left intact** and a new dated line records the measurement beside
it, so the recommendation rests on the measurement and the reader can still see why the question was
asked. The recommendation changed as a result: `ADM-002` is no longer a scope question but a question
about whether what shipped satisfies the recovered text's last clause.

### One citation was measured ROTTED — claim true, number wrong

**`J16`** cites the operator-write refusal as `":229 READ AND EXPORT ONLY"`. Measured 2026-12-02: the
comment is at `CouponController.php:263` and `refuseOperatorWrite()` is declared at `:286`. The
claim is unchanged and still true; only the key rotted, which is the exact failure `CLAUDE.md` §3
describes when it asks for the method rather than the line. Recorded as a dated line in the entry.
Nothing was edited away.

### Everything else was re-measured and is NOT stale

`config/marketing_consent.php` ships `enforcement => 'off'` and `config/marketing.php` ships
`nudge_min_interval_seconds => null` (`D1`'s two switches) · `StoreNotificationService` writes
`push_sent => false` at six sites (`D2`) · `config/payments.php` reads
`env('PAYTM_CALLBACK_ENABLED', '')` (`A4`) · `report-settlement-entitlement.php` is present (`B3`) ·
`.github/SECURITY-DIFF-REVIEW.md` is present and `ci.yml` carries the attestation gate (`E3`) · both
platform screens and their routes exist (`E6`) · `GAP-078` still reads PARTIALLY IMPLEMENTED on the
24-of-295 basis (`E1`) · `apply_smaller_price_rule` is still commented out and still asserted so
(`J18`) · `product_reviews` has no `verified`, `is_verified`, `verified_purchase` or `order_id`
column (`J19`) · all 14 of the LandingPage module's `Manage LandingPage` gates are a bare
`isAbleTo()` with no operator-first test (`J22`) · `MetricCaveat::FLOAT_PRECISION`'s live string is
byte-identical to the package's quotation, and the caveat is at **four** code sites on **eleven**
merchant surfaces — two different populations (`J24`) · `User::assignPlan()` recomputes expiry from
`Carbon::now()` and `SubscriptionRenewalTest` pins it three ways (`J28`) · the unreadable-plan
refusal is now a real refusal rather than the measured HTTP 500 (`J29`) ·
`ModuleController::Check_Parent_Module()` exists and **0 of 70** manifests declare `parent_module`
(`J34`) · `platform/approvals` is backed by `OperatorActionApproval` with approve/reject, and
`<x-ss.attention>` is already used on four views (`J35`) ·
`GuestTaxEndpointTest::test_a_deactivated_product_is_still_quoted_its_correct_tax` is present
(`J36`).

**One claim adjacent to this range is stale and was NOT touched, because it is not in range 1.**
`J27`'s body says `config/saas.php`'s grace value *"ships **NULL**, so the whole mechanism is inert"*.
Measured 2026-12-02: it ships **14**, per the owner's `DECIDED 2026-11-30` ruling, and the config's
own docblock records that decision. `J27` is closed and belongs to no lane's recommendation set, so
this is recorded here for whoever reconciles the package rather than fixed in passing.

### The eight on which engineering recommends NO option, and the policy each would have invented

| id | the policy engineering would have had to invent |
|---|---|
| `D1` (part 1) | **Consent.** Classifying a recovery nudge as transactional decides whether the platform may message a shopper who has recorded no permission. |
| `D2` (part a) | **Consent.** Same classification, for a merchant-addressed alert. Measured and worth knowing: `config/marketing_consent.php` already exempts "transactional and operational" messages, so the question is whether a threshold alert belongs inside that category — still a consent call. |
| `D2` (part b) | **An analytics definition.** A baseline, a notion of normal, or a forecast model — the requirement row names inventing one as the trap. |
| `E3` | **A security attestation.** Only a named person may sign it; **adding the marker from automation would be a falsified security approval**, so that option is refused outright rather than weighed. |
| `J16` | **Authorization.** Either side resolves a divergence from the owner's own 2026-10-28 ruling — one narrows the ruling, the other extends it to a surface it does not name. |
| `J18` | **Pricing.** Every stacking rule changes what shoppers pay, and `PRICE-004` states none. |
| `J19` | **A trust policy.** Whether a review requires a purchase decides whose words appear on a merchant's product page, and what happens to words already published. |
| `J28` | **Billing.** Add-unused-time versus restart-from-today decides what a merchant receives for money already taken. |

Each of the eight carries the smallest safe interim posture in its entry, and each says in terms that
the choice remains the owner's. Three of them additionally carry one half engineering *can* ground,
because it rests on a mechanism or a measured impossibility rather than a preference: `D1`'s backlog
cut-off, `J18`'s existing merchant-facing vocabulary, and `J19`'s forward-only application.

### Two things a reader should not mistake

1. **`E3` is not a decision and is not presented as one.** Its entry says so itself; the
   recommendation exists to make the refusal explicit, not to open a question.
2. **`J36`'s recommendation sits above its entry's closing figures paragraph**, not at the end of the
   entry, so the edit stays clear of the next range's territory in the shared file. Placement only;
   nothing about the entry changed.
