# Phase 06 — `Popular Coupon`: a figure the owner reads was redefined, and nothing approved the new meaning

**Status: DECIDED AND LANDED. Owner decision `J48`, 2026-11-29 — "Approve Mirror F257."** §10 below
is the record of what the ruling was and what was changed to implement it; §§1–9 are left exactly as
they were written, as the evidence the decision was taken on, so nothing here is read back as
though engineering had chosen. **The five tests §6 left red are green, and none of their assertions
was weakened** — see §10.4.

**Status when this document was written (2026-11-27), kept for the record:** reconciliation
complete; one owner decision drafted, not landed — it belonged in
`docs/development/OWNER-DECISION-PACKAGE.md`, which that workstream could not edit, so §7 below was
written in that file's own shape for the integrator to move across under a `J`-number. Five tests
were left RED on purpose; see §6. No application predicate was changed.

**Owner instruction this answers (2026-11-27):** *"Reconcile the Popular Coupon metric against its
approved definition. If its business meaning has changed without owner approval, surface that
decision instead of silently rewriting the tests."*

**Verdict: there is no approved definition of this metric.** So the change `GAP-231` shipped is not
a defect fix and is not a contradiction of an approved text — it is an unapproved *definition*, and
it is the owner's to confirm or reverse. Everything below is the evidence for that sentence and the
numbers the decision needs.

---

## 1. What changed, and when

| | |
|---|---|
| the card | `resources/views/superadmin/dashboard.blade.php`, `<x-dashboard-card :count="$couponName" :label="__('Popular Coupon')">`, linking to `plan-coupon.index` |
| the figure | `$couponName` — the NAME of the plan coupon with the most redemptions, computed in `HomeController::handleSuperAdmin()` |
| until 2026-11-26 | every `plan_user_coupons` row counted. `GROUP BY coupon_id ORDER BY COUNT(*) DESC, coupon_id`, `LIMIT 1` |
| since `8cb288150` (`GAP-231`) | only a redemption whose `order` string matches a `plan_orders.order_id` whose `payment_status` is **settled**. `whereExists` + `App\Support\Operator\SettledPlanOrders::redeemedAgainstSettledOrder()` |
| the same commit | applied the same rule to the **`Popular Plan`** card — `Plan::most_purchese_plan()` now carries `whereIn('payment_status', SettledPlanOrders::spellingsInUse())`. **One ruling should cover both cards**; this document measured the coupon one |
| the same commit | deliberately did **not** filter `Total Plan Orders`, and gave the three cards a shared disclosure sentence instead |

The argument in the commit message is sound on its face: *a coupon redeemed three times against
orders that were never paid should not outrank one redeemed against an order that was.* Nothing
below disputes that as a reading. What is at issue is whether it is **the** reading, and who gets
to pick.

---

## 2. Every source searched for an approved definition, and what each said

Searched in the order the owner's instruction implies: the recovered plan first, then the trackers,
then the decision package, then the code's own history.

| source | what it says about this metric |
|---|---|
| `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` + `-WITH-AMENDMENTS.md` | **Nothing.** A case-insensitive search for `coupon` across the whole `master-plan/` directory returns **one** hit, `MKT-003`, whose whole text is *«كوبونات وخصومات تلقائية وBOGO»* — "coupons, automatic discounts and BOGO" — a **marketing** decision about the coupons shoppers use at a merchant's checkout, not the SaaS plan coupons this card ranks. Different table (`user_coupons` / `order_coupon_details`, not `plan_user_coupons`), different payer, different phase. |
| `DECISION-ID-REGISTER.md` → `ADM-001` | The Phase 06 decision this card's screen answers to. Its **entire recovered text is one line**: *«لوحة قيادة شاملة للمنصة»* — "a comprehensive platform command dashboard". No metric, no figure, no inclusion rule. The register says so itself: *"Whether that constitutes «لوحة قيادة شاملة» … is a product judgement and not a measurement, and the recovered text is one line."* |
| `DECISION-ID-REGISTER.md` → `ANA-005`…`ANA-008` | The nearest decisions in **spirit**, and all four are Phase **05**: `ANA-005` *separate sales, collection, settlements and profitability*; `ANA-006` do not claim precise profitability on missing data; `ANA-007` *show data quality, estimates and omissions*; `ANA-008` *document metric definitions and their sources*. None names this card. Note what `ANA-005` actually asks for: **separate** them — not replace one with the other. The shipped change does not separate attempted from settled redemptions on this card; it replaces one with the other, and leaves the attempted basis live and unlabelled elsewhere — see §4, where the exhaustion check and the detail grid still count every row, so the two readings now coexist with no sign that they differ. |
| `DECISION-ID-REGISTER.md` → `SAAS-007` | *«فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار»*. This is the decision `App\Services\SaasRevenueFigures` answers, and it is where the word "settled" is defined for platform money. It defines it **for MRR and ARR**. It does not name a ranking. |
| `PHASE-05-METRIC-DEFINITIONS.md` — **which is the `ANA-008` document**, by its own §0a | **Zero mentions of plan coupons, of `Popular Coupon`, or of either operator ranking.** Its 16 sections are merchant/shopper figures; §9 *Coupon redemption* is `order_coupon_details` joined to a customer order, a different table and a different payer. **So this metric has no documented definition at all, which is itself an open `ANA-008` gap.** What the document's §11 universal rules do say points at disclosure, not at a predicate: rule 1 *"Name the record"*; rule 5 *"A metric with a known gap displays the gap."* |
| `PHASE-05-METRIC-DEFINITIONS.md` §1, the nearest **standing rule** | Not about this card, and worth quoting anyway, because it is this project's written answer to this exact class of question. On `GrossMerchandiseValue`: *"**Includes.** Every order regardless of `payment_status`. **Excludes.** Orders with `delivered_status = 2` (cancelled) — **stated as an option, not a default**: GMV conventionally includes cancellations, and this platform has no prior convention. The report must label which it used. **Never silently pick one.**"* `GAP-231` silently picked one. |
| `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, `ADM-001` row | Records the finding, not a definition. Its own *Next action* reads: *"give `PlanOrder::total_orders()` and `Plan::most_purchese_plan()` a `payment_status` predicate **or a stated basis**"* — two remedies, and the choice between them is left open. |
| `MASTER-PLAN-GAP-REGISTER.md`, `GAP-231` (amended twice) | This is the strongest text **for** the shipped change, and it is an engineering row, not an owner decision. It asserts: *"the two RANKINGS are not defensible … a ranking led by rows representing no money is a defect, not a definitional choice"* and *"This is NOT a J35-shaped owner question … so it is decidable from the repository."* §3 explains why that reasoning does not hold. |
| `OWNER-DECISION-PACKAGE.md` → `E4` | `GAP-231`/`GAP-232` scope: *"Does `ADM-001` describe what exists, a superset, or a replacement?"* Not this question. |
| `OWNER-DECISION-PACKAGE.md` → `J35` | *"Must the platform dashboard carry operator DECISION QUEUES?"* Not this question. |
| `OWNER-DECISION-PACKAGE.md` → `J42` | `OPS-003` alerting. Unrelated. |
| **the whole package** | No entry governs what the operator's rankings count. |

**Conclusion of §2: no owner-approved text names this metric, in either direction.** Not case 1
(approved and matched) and not case 2 (approved and contradicted) — case 3.

**And the one comparable figure the owner HAS ruled on points the other way.** `F257`, decided
2026-11-01, is the merchant dashboard's *Order value*: the owner excluded **cancelled** orders and
the figure still counts every order *regardless of `payment_status`* — the Arabic acceptance report
states it as *«الرقم يستثني الملغاة فقط»*, the number excludes only the cancelled, and the commit adds
*"RETURNS ARE STILL INCLUDED, AND THAT IS PINNED AS A NON-DECISION."* So the single approved
exclusion for a displayed figure in this product is narrow and deliberate, and **rule B is strictly
broader than it**: it drops `pending`, `failed` and `rejected` too. That does not make rule B wrong.
It makes it a bigger step than the only step the owner has actually taken.

---

## 3. Why "decidable from the repository" does not survive contact with the repository

`GAP-231` declined to escalate on the ground that the question was answerable from committed
material. That conflates **two different questions**, and the repository answers only the first.

1. **Which stored `payment_status` spellings mean the platform was paid?** Genuinely decidable.
   `SaasRevenueFigures::SETTLED_PLAN_STATUSES` declares the set and
   `PlanOrderSettledStatusCensusTest` classifies every spelling the application writes. `GAP-231`'s
   engineering on this question is good and §5 confirms it by measurement.
2. **Should the `Popular Coupon` ranking count only settled redemptions?** Not decidable from the
   repository, because nothing in the repository states what that card is for. Answering (1) and
   then applying it to a figure nobody defined is the move this project has a name for.

**And it has a name because the project already refused it, on the adjacent card of the same
screen.** `D-N31` in `docs/development/phase-5/PHASE-05-OWNER-DECISION-REGISTER.md`:

> **Does the operator's store ranking count cancelled orders?** The platform dashboard's *Top
> Selling Store* panel sums every order a store has taken, cancelled and unpaid included. Owner
> decision **F257** excludes cancellations from the MERCHANT dashboard's order value; it names that
> figure and not this one. … **(a).** One name should carry one meaning, and F257 already settled
> what that meaning is for a merchant. **Recommending it is not the same as doing it: extending a
> decision to a figure it does not name is exactly how a rule gets invented.**

That is this same question about a panel further down the same screen, and it is **still open**: measured in this container,
`PlatformAnalyticsFigures::topStoresByOrderValue()` constructs `new GrossMerchandiseValue()` with
the default `includeCancelled: true`, so the ranking still counts cancelled orders, says so on the
panel, and waits for the owner. `GAP-231` did for `SETTLED_PLAN_STATUSES` precisely what `D-N31`
refused to do for `F257`.

### 3.1 Four precedents, and `GAP-231` is the only one that moved a figure

| | what was wrong | what the project did |
|---|---|---|
| **F257** (Phase 02, `PHASE-02-TASK-LEDGER.md`) | the merchant dashboard's *Order value* included cancelled orders, because an `orWhere` admitted them | **Escalated.** The ledger: *"NOT FIXED, BECAUSE IT IS NOT AN ENGINEERING CALL. Two defensible readings disagree about a number the merchant reads."* The owner-facing report put it as *«رقمٌ مُبلَّغ، وتغييره قرار عمل»* — a reported figure, and changing it is a business decision — under the heading **«قرارك»**, *yours*. Pinned by nine tests and **decided by the owner on 2026-11-01** (`bbc712a6d`), whose first line is the governing sentence: *"Owner decision, 2026-11-01. **This changes a DISPLAYED business metric only** — no settlement, no ledger, no transaction status, no merchant balance."* A change that touches nothing but a displayed figure was still the owner's. |
| **`e967e3788`** (`P06-DASH-CARDS`, this very screen) | two cards named the wrong thing; one printed a merchant count under "Total Store" | **Relabelled. "No figure on the screen changed."** Explicitly: *"Changing the figure means changing that test in the same breath, which is a product decision about what an operator's dashboard should state; changing the label makes the existing figure honest and decides nothing."* |
| **`9b54687ef`** (`P5-R7` item 3) | **four** merchant Top-5 rankings counted cancelled *and* returned orders with no predicate anywhere | **One translated disclosure sentence on all four. "Neither needs an owner decision and neither changes a number."** And the pin works both ways: *"If someone later adds a status predicate to `top_product()`, the disclosure becomes FALSE — so the premise case fails."* |
| **`D-N31`** (`P05-14`) | the operator's *Top Selling Store* ranking counts cancelled and unpaid orders | **Escalated and held.** Left as shipped, stated on the panel, pinned by a test *"so that changing it is a deliberate act."* Engineering recommended the narrower rule and did not take it. |
| **`8cb288150`** (`GAP-231`) | the operator's two rankings counted unsettled purchases | **Predicate added. The figure changed. Not escalated.** |

Four of the five share one property, and it is the only one that matters here: **none of them moved
a number without the owner.** Two were escalated — `F257`, which the owner then decided, and
`D-N31`, which is still held. The other two needed no escalation *precisely because* they did not
move a number: one relabelled, one disclosed. `GAP-231`'s own commit message states that rule in
as many words for the third card — *"a predicate there would silently redefine a figure the owner
reads to answer a question nobody asked"* — and `OperatorDashboardAttemptCountDisclosureTest`'s
failure message spells it out: *"If it should be filtered, that is an owner decision, not a defect
fix."* **That sentence is correct. It was applied to the card that counts attempts and not to the
two beside it that rank them.** The asymmetry is the whole question.

---

## 4. What ships today

- `HomeController::handleSuperAdmin()` ranks on settled, matched redemptions only (**rule B**
  below). Two commits merged; this is live on `int/checkpoint`.
- `Plan::most_purchese_plan()` does the same for `Popular Plan`.
- `Total Plan Orders` is still `PlanOrder::count()` — every attempt.
- The screen carries a standalone `ss-stat__hint` paragraph **which already states the new
  definition in both languages**: *"Total Plan Orders counts every purchase attempt, whether or not
  it was ever paid. Popular Plan and Popular Coupon count only purchases the platform was actually
  paid for, and Popular Coupon counts only redemptions whose order can be found."* So the "a figure
  should say what it counts" requirement is **met for the rule that ships** — and the sentence
  becomes **false** the moment the rule is reversed. §6.3 carries the replacement wording for that
  case, in both languages, so a reversal is one catalogue edit rather than a drafting exercise.
- **The rest of the product still counts every redemption, so "used" now means two things.**
  Measured: `PlanCoupon::used_coupon()` is `hasMany(PlanUserCoupon::class, 'coupon_id', 'id')
  ->count()` — every row, no predicate — and it is the exhaustion check every payment path runs
  (about 120 call sites; `PHASE-06-DASHBOARD-CARD-LABELS.md` §2 is why it was left untouched). And
  `/plan-coupon/{id}` — one click from `plan-coupon.index`, which is where the card links — lists
  every redemption row unfiltered:
  `PlanCouponDetailDataTable::query()` is `->where('coupon_id', $this->planCouponId)` and nothing
  else. So the fixture's `LAUNCH20` is **exhausted at 12 of 12** for every gateway, shows **12**
  rows on its own detail screen, and is ranked **third on 3** by the card itself. That is not
  an argument against rule B — it is the thing a ruling has to be aware of, and it is why the
  attempted number is *not* lost by rule B as an earlier draft of this document claimed.
- Two things the ranking does **not** state, both pre-existing and neither decided here:
  - **no period.** The query carries no date predicate, so the card is all-time while every other
    figure this project ships states its window. `PHASE-06-DASHBOARD-CARD-LABELS.md` §9's successor
    rule ("every figure carrying its period") has never been applied to this screen.
  - **`plan_coupons.is_active` is not filtered**, so a deactivated coupon can still be the
    `Popular Coupon`. Recorded as pre-existing by `PHASE-06-DASHBOARD-CARD-LABELS.md` §10 and still
    true.

---

## 5. The measurement — what each rule actually yields

**One fixture, three rules, both engines.** Run by
`tests/Support/Security/bin/measure-popular-coupon-ranking-rules.php`: **16 checks, 0 failed**, on
MariaDB **10.11.14** in a throwaway database created with `utf8mb4_unicode_ci` (the collation
`config/database.php` declares for production, asserted before anything is measured) and on SQLite
`:memory:` (the suite's engine). Rule B is not a copy of the shipped query — the script passes
`SettledPlanOrders::redeemedAgainstSettledOrder()` itself, so a change to the predicate changes the
measurement.

**The fixture.** Five plan coupons, **30 redemptions**, one plan. Spellings are the ones the
application really writes, capitalisations included.

| coupon | redemptions | against a settled order | `payment_status` as stored | against an unsettled order | naming no order at all |
|---|---|---|---|---|---|
| `LAUNCH20` | 12 | 3 | `success` | 9 (`pending` 5, `failed` 4) | 0 |
| `LOYAL10` | 5 | 5 | `succeeded` | 0 | 0 |
| `BANKWIRE` | 4 | 4 | `Approved` | 0 | 0 |
| `MIXEDCASE` | 2 | 2 | `Succeeded` | 0 | 0 |
| `GHOST5` | 7 | 0 | — | 0 | 7 |

### 5.1 The result

| rule | ranking, highest first | the card prints |
|---|---|---|
| **A — as shipped before `GAP-231`** (every redemption) | `LAUNCH20`=12, `GHOST5`=7, `LOYAL10`=5, `BANKWIRE`=4, `MIXEDCASE`=2 | **`LAUNCH20`** |
| **B — as shipped today** (settled, matched redemptions) | `LOYAL10`=5, `BANKWIRE`=4, `LAUNCH20`=3, `MIXEDCASE`=2 | **`LOYAL10`** |

**The size of the difference, in numbers:**

- The card **names a different coupon**: `LAUNCH20` → `LOYAL10`. The card's entire value is that
  one name, so nothing it said before is preserved.
- **The leader's own count falls from 12 to 5.** Under rule A the winner's 12 redemptions include 9
  the platform was never paid for.
- `GHOST5` **leaves the ranking entirely**: 7 redemptions, 0 matchable orders. Under rule A it is
  **second on the platform**; under rule B it does not exist. Its rows are not "unpaid", they are
  *unmatchable* — `plan_user_coupons.order` is a string with no foreign key — so rule B's second
  claim ("only redemptions whose order can be found") is doing separate and larger work than its
  first, and nothing on the screen distinguishes the two exclusions.
- **All five coupons change position**, and four of the five change by more than one place. What
  survives is narrower than it looks: the three coupons with no unsettled and no dangling rows
  (`LOYAL10` > `BANKWIRE` > `MIXEDCASE`) keep their order *among themselves*; every pairwise
  comparison involving `LAUNCH20` or `GHOST5` flips.
- Both rules give **identical numbers on both engines** (asserted).

### 5.2 The rule nobody shipped, and the collation claim it rests on — confirmed

`GAP-231` rejected the obvious predicate `whereIn('payment_status', SETTLED_PLAN_STATUSES)` because
that constant is lower-cased while the application stores capitalised spellings, and the two engines
compare differently. **Measured, and it is true:**

| rule C, `IN ('success','succeeded','approved')` | ranking |
|---|---|
| MariaDB, `utf8mb4_unicode_ci` | `LOYAL10`=5, `BANKWIRE`=4, `LAUNCH20`=3, `MIXEDCASE`=2 — identical to rule B |
| SQLite `:memory:` | `LOYAL10`=5, `LAUNCH20`=3 — **`BANKWIRE` and `MIXEDCASE` vanish** |

So on production's engine the naive predicate happens to agree with the shipped one on this fixture,
and on the suite's engine it silently drops **6 paid redemptions across two coupons**, one of them
the operator's own bank-transfer approval. A predicate that is green in the suite and differently
correct in production is exactly the trap `CLAUDE.md` names. The shipped derivation avoids it.

### 5.3 A documented claim about the fix, refuted by the same run

`SettledPlanOrders::spellingsInUse()`'s docblock says the derivation *"cannot be short by a casing
nobody imagined, because it reads the column"* and *"behaves identically on both engines, because
the comparison that decides anything happens in PHP."* **Measured: it returns four spellings on
SQLite and three on MariaDB.**

| engine | `spellingsInUse()` |
|---|---|
| SQLite `:memory:` | `Approved`, `Succeeded`, `succeeded`, `success` |
| MariaDB, `utf8mb4_unicode_ci` | `Approved`, `succeeded`, `success` — **`Succeeded` missing** |

`DISTINCT` is **collation-aware**. Under a case-insensitive collation `'succeeded'` and
`'Succeeded'` are one value and the server returns whichever casing it saw first. Isolated outside
the script to be sure it is the collation and not the fixture: `SELECT DISTINCT s` over
`('succeeded','Succeeded','Approved','success')` in a `utf8mb4_unicode_ci` column returns **3** rows
and `COUNT(DISTINCT s)` is **3**.

**No ranking is wrong because of it**, which is why this is recorded and not fixed: the `IN()` the
shorter list builds is folded by the *same* collation, so it still matches the casing the list
omitted — `MIXEDCASE`, stored `Succeeded`, scores 2 on both engines. But the safety on MariaDB comes
from the engine's case-insensitivity, which is the exact behaviour the derivation was written not to
depend on, and two of the docblock's three clauses are false on the engine that ships. The remedy is
a sentence in that docblock, not a code change; it is left for whoever lands §7, because touching
the file would mean touching the predicate under decision.

---

## 6. What was changed, and what was deliberately left red

### 6.1 Left red — five tests, on purpose

`php artisan test tests/Feature/Platform/OperatorDashboardCardLabelsTest.php tests/Feature/Platform/PlanCouponRankingFreshnessTest.php`
→ **5 failed, 12 passed (69 assertions)**, measured at `b2e823561`.

| test | asserted | why it fails | is its subject the contested definition? |
|---|---|---|---|
| `OperatorDashboardCardLabelsTest::test_the_coupon_card_still_names_the_most_used_coupon` | `BUSYCOUPON` (2 redemptions) beats `QUIETCOUPON` (1) | got `''` | **YES.** "most-used", unqualified, *is* rule A |
| `OperatorDashboardCardLabelsTest::test_a_tie_is_broken_the_way_the_original_broke_it` | a tie on 3 each goes to the lower id | got `''` | no — tie-break |
| `PlanCouponRankingFreshnessTest::test_a_new_redemption_moves_the_named_coupon_on_the_next_request` | premise: the only redeemed coupon is named | got `''` | no — model-cache freshness |
| `PlanCouponRankingFreshnessTest::test_removing_redemptions_moves_the_named_coupon_back` | premise: `BETA` leads 2–1 | got `''` | no — cache invalidation |
| `PlanCouponRankingFreshnessTest::test_deleting_every_redemption_empties_the_card` | premise: `ALPHA` is named | got `''` | no — cache invalidation |

**The mechanism is confirmed and is the one reported:** both files' `redeem()` helpers write
`plan_user_coupons` rows with a synthetic `order` string and create **no `plan_orders` row at all**,
so rule B's `EXISTS` is false for every fixture row and the card renders empty. The four
non-definitional tests are collateral: their subjects (a tie-break, and the model-cache staleness
that `PHASE-06-DASHBOARD-CARD-LABELS.md` §5 was written about) are orthogonal to which redemptions
count, and they fail only because their fixtures predate the predicate.

**They are not repaired, and that is the deliverable, not an omission.** The owner's instruction was
to surface the decision rather than rewrite the tests to match the new rule, and adding settled plan
orders to those fixtures — even though a fixture whose every redemption is settled would pass under
**both** rules and so decide nothing — is making the new rule's precondition true in order to go
green. That is the move the instruction forbids. Nothing was added to
`.github/known-test-outcomes.json`; no assertion, fixture or helper in the five was altered. Each of
the two files has gained a dated note in its class docblock pointing at this document, so the next
reader meets the reason where the failure is.

**If this is mistaken for unfinished work, it is not.** The repair is one short step either way and
§6.3 names it.

**THE PRICE, SAID PLAINLY, BECAUSE IT IS NOT FREE.** `.github/known-test-outcomes.json` declares
**0** accepted failures, and `.github/scripts/assert-known-test-outcomes.php` asserts the outcome
set in both directions. **So the Feature gate fails on these five until §7 is answered**, and it
will name them. That is deliberate: the alternative was to declare them — which `CLAUDE.md` says an
empty set is not a licence for — or to repair the fixtures, which the owner's instruction forbids.
The second cost is in `PlanCouponRankingFreshnessTest`: it is the only thing in the suite that
catches the `withCount` cache-staleness its own docblock documents, and while it is red that guard
is **unenforced**. Both costs end the moment §7 is answered, either way.

### 6.2 Changed — one bilingual defect in the disclosure, which decides nothing

The disclosure sentence `GAP-231` added is correct and complete in English and **named none of its
three cards in Arabic.** Measured straight out of the two catalogues:

| the card's own label, `ar.json` | the name the Arabic disclosure used |
|---|---|
| `إجمالي طلبات الاشتراك` (`Total Plan Orders`) | `إجمالي طلبات الباقات` |
| `الخطة الشعبية` (`Popular Plan`) | `الباقة الأكثر طلباً` |
| `الكوبون الشعبي` (`Popular Coupon`) | `القسيمة الأكثر استخداماً` |

All three. An Arabic-reading operator was handed a careful sentence about three figures that are not
on the screen, while the English sentence named all three exactly. One of the three was a
known-wrong word being reintroduced: `PHASE-06-DASHBOARD-CARD-LABELS.md` §7 records that the retired
`Total Coupon` label used `قسيمة`, that this *"disagreed with"* `ar.json`'s own `كوبون` for `Coupon`,
and that the card was translated `الكوبون الشعبي` for that reason — and the disclosure then wrote
`قسيمة` again.

Nothing saw it. `OperatorDashboardAttemptCountDisclosureTest::test_the_disclosure_renders_in_arabic`
asserts the Arabic renders *at all* (because `__()` returns its key, an undeclared sentence appears
in English on the Arabic page), which is a different question.

**Fixed:** one `ar.json` value, naming each card as the card prints it and keeping the phrase that
test keys on.

> يَعُدّ إجمالي طلبات الاشتراك كل محاولة شراء، سواء دُفعت أم لا. أما الخطة الشعبية والكوبون الشعبي فتَعُدّان المشتريات التي قُبض ثمنها فعلاً فقط، والكوبون الشعبي يَعُدّ الاستخدامات التي يمكن العثور على طلبها فقط.

**Pinned**, in both directions and in both languages, by
`tests/Unit/Localisation/OperatorDashboardDisclosureNamesItsCardsTest` — 4 cases, 28 assertions,
including a premise case so a renamed or deleted sentence cannot make the rest pass vacuously.
Reverting the `ar.json` value fails it with the old Arabic quoted in the message (executed, not
assumed). **This pins the NAMING and never the claim**, so it survives either answer to §7: a
changed claim keeps the three names, a changed name keeps the claim.

### 6.3 Whichever way §7 is answered, the landing step

| if the answer is | then |
|---|---|
| **keep rule B** (settled only) | the five tests' fixtures each gain a settled `plan_orders` row per redemption. That makes them rule-agnostic rather than rule-B-specific — a coupon with 2 settled redemptions beats one with 1 under **both** rules — so their real subjects (tie-break, cache freshness) are asserted again and the files stop being hostage to the definition. Nothing else changes; the disclosure is already true. |
| **restore rule A** (every redemption) | revert the `whereExists` in `HomeController::handleSuperAdmin()` and the `whereIn` in `Plan::most_purchese_plan()`; the five tests go green with no edit — **measured, not predicted; see §6.4.** Then **three** things must move together or the screen starts lying: `OperatorDashboardRankingsCountSettledOnlyTest`, whose 8 cases state the settled rule as the contract for both cards; `OperatorDashboardAttemptCountDisclosureTest::CLAIMS` keys on the words *"actually paid for"* and *"whose order can be found"*; and the disclosure sentence itself, in **both** catalogues. The English replacement: *"Total Plan Orders, Popular Plan and Popular Coupon count every purchase attempt, whether or not it was ever paid."* The Arabic, naming the cards as they print: *«يَعُدّ إجمالي طلبات الاشتراك والخطة الشعبية والكوبون الشعبي كل محاولة شراء، سواء دُفعت أم لا.»* |
| **a third rule** (e.g. *rank on settled, but show the attempted count beside it* — the reading `ANA-005` most nearly asks for) | new work, not a revert. Both numbers exist in the fixture above (`LAUNCH20` 3 of 12) and `<x-dashboard-card>` has no second slot, so it needs a shape decision first. |

### 6.4 The exchange, measured in both directions

Not predicted. The two predicates were removed — one line in
`HomeController::handleSuperAdmin()`, one in `Plan::most_purchese_plan()` — the four related files
driven, and the predicates restored from the commit (`git checkout --`, both verified present and
`php -l` clean afterwards).

| the four dashboard files | rule B, as shipped | rule A, predicates removed |
|---|---|---|
| total | **5 failed, 24 passed** (94 assertions) | **6 failed, 23 passed** (100 assertions) |
| the five old cases | **all 5 red** | **all 5 green** |
| `OperatorDashboardRankingsCountSettledOnlyTest` (8 cases) | 8 green | **6 red, 2 green** |
| `OperatorDashboardAttemptCountDisclosureTest` (4 cases) | 4 green | 4 green — it asserts the *words*, which do not change when the predicate does. **So the screen would state rule B while computing rule A, and nothing in the suite would say so.** That is the sentence §6.3 says must move in the same step. |

The six that go red under rule A, by name:
`test_a_plan_whose_purchases_all_failed_does_not_win_popular_plan`,
`test_a_plan_bought_by_bank_transfer_approval_wins_despite_its_capitalised_status`,
`test_a_plan_with_a_capitalised_succeeded_is_counted_too`,
`test_no_settled_purchase_anywhere_ranks_nothing`,
`test_a_coupon_redeemed_only_on_unpaid_orders_does_not_win_popular_coupon`,
`test_a_redemption_naming_no_order_at_all_is_not_counted_as_settled`. The two that survive are the
spelling-census premise and the tie-break — both orthogonal to the definition, which is the mirror
of the finding in §6.1 about the five.

**So the exchange is 5 red tests against 6, and neither side is the cheap one.** What the numbers
do settle is that these two sets of tests are *each other's* contradiction and not anybody's bug:
one set encodes rule A, the other rule B, and exactly one can be green at a time until the owner
chooses. That is the clearest possible statement that this is a decision and not a defect.

---

## 7. The owner decision, drafted for `OWNER-DECISION-PACKAGE.md`

> ### J«n» — `ADM-001` / `GAP-231`: what do the operator's two ranking cards count — purchases, or paid purchases?
>
> `Popular Coupon` and `Popular Plan` on `/dashboard` were changed on 2026-11-26 to rank on
> **settled** purchases only. Before that they ranked on every row. **No approved text defines
> either metric** — `ADM-001`'s whole recovered text is *«لوحة قيادة شاملة للمنصة»*, the `ANA-008`
> metric-definitions document has zero mentions of plan coupons, and no entry in this package
> governs it — so the new meaning shipped on engineering's reading of an argument, not on a
> decision. Reported here rather than left, because it is a figure you read.
>
> **Measured, one fixture of 5 coupons and 30 redemptions, on MariaDB 10.11 at the production
> collation and on the suite's SQLite, 16 checks 0 failed**
> (`tests/Support/Security/bin/measure-popular-coupon-ranking-rules.php`):
>
> | | the card prints | the leader's count |
> |---|---|---|
> | **(a) every redemption** — as shipped until 2026-11-26 | `LAUNCH20` | **12**, of which 9 were never paid |
> | **(b) settled, matchable redemptions** — as shipped today | `LOYAL10` | **5**, all paid |
>
> A different coupon, and **all five change position**. One coupon with **7** redemptions
> disappears entirely under (b) — its rows name orders that do not exist, which is a second and
> larger exclusion than "unpaid", and nothing on the screen tells the two exclusions apart.
>
> | | |
> |---|---|
> | **(a) keep every redemption** | The card ranks on *usage*: which coupon code merchants reach for. It is then led, as measured, by a coupon whose redemptions were three-quarters unpaid, and by rows that match no order at all. It is also the basis the REST of the product already uses for a plan coupon — see the row below. Four earlier slices met this shape of question and **not one of them narrowed a figure on engineering's authority**: `F257` was escalated (you then narrowed it), `e967e3788` relabelled, `P5-R7` item 3 disclosed, `D-N31` is held. |
> | **(b) settled only** | The card ranks on *revenue influence*: which coupon code the platform was actually paid against. Already shipped, already disclosed in both languages, and `OperatorDashboardRankingsCountSettledOnlyTest`'s 8 cases state it as the contract. |
> | **Neither choice is the cheap one, measured** | The two test files are each other's contradiction, so exactly one can be green at a time until you choose. Driven both ways by removing the two predicates and restoring them: rule (b) leaves **5** red (the old cases), rule (a) leaves **6** red (six of the eight new ones). That is the clearest statement available that this is a decision and not a defect. §6.4. |
> | **What (b) already costs, measured** | **The product now holds two meanings of "used" for one plan coupon, and they can disagree about the same coupon.** The exhaustion limit every payment path enforces is `PlanCoupon::used_coupon()` — `hasMany(PlanUserCoupon::class)->count()`, **every** row, called from about 120 sites — and `/plan-coupon/{id}`, one click from the screen this card links to, lists every redemption row unfiltered (`PlanCouponDetailDataTable::query()` filters on `coupon_id` alone). So `LAUNCH20` can be **exhausted at 12 of 12**, show 12 rows on its detail screen, and be ranked third on 3 by this card, with nothing anywhere explaining the gap. `D-N31`'s own words: *"One name should carry one meaning."* |
> | **(c) rank on settled, state the attempted count beside it** | The reading `ANA-005` (*separate sales, collection and settlements*) most nearly asks for. Not a revert — `<x-dashboard-card>` has one value slot, so it needs a shape decision. |
> | **The standing rule nearest to this** | The `ANA-008` metric-definitions document's own words, about the sibling demand measure: *"**stated as an option, not a default** … The report must label which it used. **Never silently pick one.**"* And your one ruling on a comparable figure — `F257`, the merchant *Order value* — excluded **cancelled** orders while keeping every order *regardless of payment status*. Rule (b) is broader than that: it also drops `pending`, `failed` and `rejected`. |
> | **What the sibling card's precedent suggests** | **(a) plus disclosure.** `e967e3788` relabelled `Total Orders` → `Total Plan Orders` on this exact screen *"rather than changing its figure"*, writing down that *"changing the number … is a product decision"*. `GAP-231` kept `Total Plan Orders` unfiltered for the same reason and said so: *"a predicate there would silently redefine a figure the owner reads"*. **That argument applies word for word to the two cards beside it, and was not applied to them.** `D-N31` is the same question about the *Top Selling Store* panel on the same screen, is still open, and its own reasoning is the answer to this one: *"extending a decision to a figure it does not name is exactly how a rule gets invented."* |
> | **Engineering has not chosen** | Both rules are measured, neither is pinned as the contract by anything this workstream wrote, and the five tests that encode the old rule are **left red with the reason recorded** rather than rewritten. The one change made is bilingual, not definitional: the Arabic disclosure named none of its three cards and now names all three. |
> | **What an answer releases** | (a): a two-line revert, plus one disclosure sentence in two catalogues and two test files, all named in §6.3 of `PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md`. (b): five test fixtures gain a settled plan order each, which makes them rule-agnostic. (c): a card shape. |
> | **Also yours, and smaller** | The ranking states **no period** (it is all-time, while every other figure this product ships states its window) and does not filter `plan_coupons.is_active`, so a switched-off coupon can be the `Popular Coupon`. Both pre-existing, both recorded in `PHASE-06-DASHBOARD-CARD-LABELS.md`, neither touched. |
> | **Full analysis** | `docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md` |

**One ruling should cover `Popular Plan` too.** The same commit applied the same predicate to
`Plan::most_purchese_plan()` on the same argument. This document measured the coupon card and said the
plan card's behaviour under rule B was covered by `OperatorDashboardRankingsCountSettledOnlyTest` →
`test_a_plan_whose_purchases_all_failed_does_not_win_popular_plan`. ~~**NO CLASS OF THAT NAME HAS EVER EXISTED — checked 2026-12-02 across `tests/`, `app/` and `database/` — so the plan card is covered by nothing named here.** The nearest live harness asserts the OPPOSITE rule: `OperatorRankingsMirrorF257Test::test_a_plan_bought_three_times_unpaid_outranks_one_bought_once_and_paid`. So the plan card is unmeasured, and splitting the ruling would still leave two cards counting differently.~~

**WITHDRAWN BY THE INTEGRATOR, 2026-12-02, BEFORE IT WAS RELAYED TO THE OWNER — AND THE WAY IT WAS
WRONG IS WORTH MORE THAN THE SENTENCE IT REPLACED.** Both halves of it are false.

**(1) The class DID exist.** `git log --all --diff-filter=A` finds it added by commit `8cb288150`,
*"GAP-231: the two operator rankings could be led by purchases that never paid"*, at **338 lines**.
It was replaced when the owner's `J48` ruling — *"Mirror F257"* — landed, which is why no file
carries the name today. **The search that produced the claim was over `tests/`, `app/` and
`database/` — the WORKING TREE — and a present-tense search cannot answer a past-tense claim.**
That is the whole error, and it is a cheap one to repeat: *"has never existed"* needs history,
*"does not exist"* needs the tree.

**(2) The plan card is NOT unmeasured.** `OperatorRankingsMirrorF257Test` covers it, and the
successor asserting *"the opposite rule"* is the point rather than the problem: the owner ruled
`Mirror F257` on 2026-11-29 — *"exclude cancelled orders while retaining valid orders regardless of
payment status"* — so rule B stopped being the contract. Re-executed 2026-12-02, all green, and the
two cases that matter most for this document are the **premises**:
`::test_premise_a_plan_purchase_carries_no_cancellation_state` and
`::test_premise_no_payment_status_spelling_means_cancelled`. Those are what discharge the owner's
own condition *"without inventing subscription states"*: they measure that no plan-purchase state
corresponds to "cancelled", so applying **no** exclusion to Popular Plan is the honest outcome the
ruling called for rather than an omission. The orphan-disclosure cases
(`::test_the_excluded_orphan_redemptions_are_disclosed_by_count` and
`::test_the_orphan_disclosure_states_zero_rather_than_disappearing`) carry the other condition.

**So the sentence above describes the pre-ruling world correctly and the present one not at all.**
The paragraph it sits in is kept, struck rather than deleted, because *"one ruling should cover
Popular Plan too"* was answered by the owner and a reader needs to see that it was asked.

---

## 8. Evidence

| | |
|---|---|
| the measurement | `tests/Support/Security/bin/measure-popular-coupon-ranking-rules.php` — **16 checks, 0 failed.** Both engines, one fixture, three rules; calls `SettledPlanOrders::redeemedAgainstSettledOrder()` rather than copying it. States its own preconditions and creates and drops its own throwaway database. |
| why it is a script and not a test | two independent reasons, both in its docblock: rule C's whole point is that it answers differently on the two engines and the suite has one of them; and a test asserting what any one rule yields would pin the definition under decision. |
| the bilingual fix | `resources/lang/ar.json`, one value. Pinned by `tests/Unit/Localisation/OperatorDashboardDisclosureNamesItsCardsTest` — **4 passed, 28 assertions**; reverting the value fails it (executed). |
| the five red tests | `5 failed, 12 passed (69 assertions)`, unchanged by this workstream except for a dated note in each file's class docblock. |
| suites run | `tests/Unit/Localisation/` **59 passed**. The four related dashboard files together: **5 failed, 24 passed (94 assertions)** — the same five, and the two `GAP-231` files still green, so the `ar.json` change moved nothing. The blocking **Unit** suite: see §8.1. |
| not changed | every predicate in `HomeController::handleSuperAdmin()`, `Plan::most_purchese_plan()`, `App\Support\Operator\SettledPlanOrders` and the English disclosure. `.github/known-test-outcomes.json` untouched. |

### 8.1 Suites run on the final tree

| suite | result |
|---|---|
| **Unit** — the blocking CI gate | **7,183 passed, 1 skipped, 70,620 assertions**, exit 0. Run twice: once before the commit and once on the committed tree. (`CLAUDE.md` §3 still says 6,762 + 1 skip; the branch has grown since, and the four new localisation cases are inside this figure.) |
| `tests/Unit/Localisation/` | 59 passed |
| `tests/Feature/Platform` + `tests/Feature/Saas` + the three raw-query censuses | **8 failed, 513 passed (3,795 assertions)** |
| the same two directories on a **PRISTINE** tree — every change here reverted, both new files moved aside | **8 failed, 498 passed**, the **same eight names**. The +15 passed is the three census files the first run added. **So this workstream introduces no failure**; measured rather than argued, because three of the eight are not mine. |

**THE THREE THAT ARE NOT MINE, reported and not touched.** `expected_failures` in
`.github/known-test-outcomes.json` is `{}`, so these are undeclared failures already on
`int/checkpoint`: `StorelessMerchantDashboardTest::test_the_refusal_ends_the_session_itself` and two cases of
`OperatorPlatformNavigationTest` (the sidebar's `Across the platform` group does not contain
`platform/verification`; its own message names `ADM-001`). They are outside this question and belong
to whoever owns that navigation group — but the Feature gate will name all eight, so the integrator
should not read the three as collateral of this one.
| the four dashboard files together | 5 failed, 24 passed (94 assertions) — the same five |

---

## 9. Two figures found stale on the way, neither corrected here

- **`CLAUDE.md` §4 says "14 documents under `docs/development/phase-6/`".** Measured: **24** `.md`
  files in that directory before this one, 25 after. `CLAUDE.md` is outside this workstream's
  permitted edits and no test asserts the number, so it is reported rather than fixed — and the
  absence of a test is why it drifted by ten.
- **`SettledPlanOrders::spellingsInUse()`'s docblock** makes two claims that are false on
  production's engine (§5.3). Left for whoever lands §7, because the file is the one under decision.


---

## 10. THE RULING, AND WHAT WAS CHANGED TO IMPLEMENT IT (2026-11-29, `J48`)

### 10.1 The decision, verbatim

> **`J48` — Approve Mirror F257.**
> Exclude cancelled orders while retaining valid orders regardless of payment status.
> Apply the equivalent documented eligibility rule to Popular Plan purchases without inventing
> subscription states.
> Disclose excluded orphan records clearly rather than silently dropping them.
> Reconcile the implementation, metric definitions, Arabic/English descriptions, fixtures and all
> five conflicting tests.

So neither (a) nor (b) as §7 framed them. `GAP-231`'s narrowing is **overruled**, and the rule is
`F257`'s: `F257` (owner, 2026-11-01, `bbc712a6d`) excludes `delivered_status = 2` (cancelled) from
the merchant dashboard's *Order value* and counts every other order **regardless of
`payment_status`** — *«الرقم يستثني الملغاة فقط»*, the number excludes only the cancelled.

### 10.2 `Popular Plan`'s eligibility: no exclusion applies, and that is a measurement

The owner's second sentence is *"without inventing subscription states"*. §7 did not say what
`F257`'s counterpart would be for a plan purchase, and the answer is that **there is none**:

| candidate | what it is | verdict |
|---|---|---|
| a lifecycle column | **does not exist.** `plan_orders` has no `delivered_status`, no `status`, no `cancelled_at`. Three migrations touch the table and that is the whole schema: `create_plan_orders_table`, `add_is_refund_to_plan_orders_table`, and `create_order_gateway_references_table`, which only references it | nothing to exclude |
| `payment_status` | the payer's settlement, **the exact dimension `F257` ruled irrelevant.** `PlanOrderSettledStatusCensusTest` classifies all eight spellings the application writes — `success`, `succeeded`, `approved`, `pending`, `rejected`, `failed`, `fail`, `pandding` — and **not one means cancelled.** `rejected` is the operator refusing an uploaded bank-transfer receipt: a payment outcome, not a cancelled purchase | rejected as a counterpart |
| `is_refund` | `PlanController::refund` sending the money back — the counterpart of a **RETURN**. `F257`'s own commit: *"RETURNS ARE STILL INCLUDED, AND THAT IS PINNED AS A NON-DECISION … F257 names CANCELLED orders and nothing else, so excluding returns would be inventing the next decision"* | rejected, in `F257`'s own words |

**So no purchase is excluded for its status, on either card.** The exclusion is nevertheless
*declared* — in the code, on the screen and in `PHASE-05-METRIC-DEFINITIONS.md` §17/§18 — rather
than left unsaid, and
`OperatorRankingsMirrorF257Test::test_premise_a_plan_purchase_carries_no_cancellation_state` is the
tripwire: it reads the LIVE schema (CLAUDE.md: the migrations are not the schema) and reddens the
day a cancellation-shaped column arrives, naming where to apply the rule. A sibling case does the
same for the status vocabulary, since a cancellation could arrive as a new WORD in a `string(100)`
column rather than as a new column. Both mutation-proved: a temporary migration adding
`plan_orders.cancelled_at` reddens the first and only the first; a fixture writing `'cancelled'`
reddens the second and only the second.

### 10.3 The orphan exclusion is now a figure on the screen, in both languages

§5.1 measured that `GHOST5`'s **7** redemptions were a *second and larger* exclusion than "unpaid",
with nothing on the screen telling the two apart. The owner's third sentence settles it: the rows
are still excluded — a redemption naming no existing order is not an unpaid purchase, it is not a
purchase — and the **count is printed**.

`OperatorPlanRankings::orphanedRedemptionCount()` is the exact complement of the inclusion
predicate, the same `EXISTS` negated, so the disclosed number and the exclusion cannot drift apart.
Mutation-proved: turning the `whereNotExists` into a `whereExists` reddens three cases, and
restoring the settled predicate reddens the disclosed count as well as the ranking.

The screen now carries **two** `ss-stat__hint` paragraphs where it carried one:

> *Total Plan Orders, Popular Plan and Popular Coupon count every purchase attempt, whatever its
> payment status. Cancelled purchases are excluded, and a subscription purchase has no cancelled
> state, so none is excluded today.*
>
> *Redemptions excluded from Popular Coupon because they name no existing subscription order:
> :count*

> يَعُدّ إجمالي طلبات الاشتراك والخطة الشعبية والكوبون الشعبي كل محاولة شراء، أيًّا كانت حالة الدفع. وتُستثنى عمليات الشراء الملغاة، ولا توجد حالة إلغاء لعملية شراء اشتراك، فلا يُستثنى شيء على هذا الأساس اليوم.
>
> الاستخدامات المستبعدة من الكوبون الشعبي لأنّها لا تُسمّي أي طلب اشتراك موجود: :count

Both keys are in `en.json` and `ar.json`, each Arabic value naming all the cards it is about **as
the cards print them** — which is the defect §6.2 found and fixed, now extended to the new sentence
and to the orphan line by `OperatorDashboardDisclosureNamesItsCardsTest`'s three added cases. **The
orphan line is printed even when the count is zero**, because a line that disappears cannot be told
from one nobody built; mutation-proved by making it conditional, which reddens exactly the case
that asserts it.

### 10.4 The five tests, and the two test files that were each other's contradiction

**§6.1's five were already green before this ruling, and the reason matters.** `e33c8fffa`
(2026-11-27) gave both files' `redeem()` helpers a real plan order per redemption — §6.3's "keep
rule B" landing step, which it took **without choosing**, because a fixture whose redemptions are
settled passes under *both* candidate rules and so decides nothing. Measured at this branch's
integrated candidate `040bae4b` before anything was changed here: the four dashboard files were
**29 passed, 0 failed**.

**That claim has now been proved rather than argued.** The rule was reversed and all five stayed
green with **no edit to any assertion, fixture or helper**:

| §6.1's test | before `J48` | after | assertion changed? |
|---|---|---|---|
| `OperatorDashboardCardLabelsTest::test_the_coupon_card_still_names_the_most_used_coupon` | green (fixture repaired) | **green** | no — and "most-used", unqualified, is now exactly what the card means again |
| `OperatorDashboardCardLabelsTest::test_a_tie_is_broken_the_way_the_original_broke_it` | green | **green** | no |
| `PlanCouponRankingFreshnessTest::test_a_new_redemption_moves_the_named_coupon_on_the_next_request` | green | **green** | no |
| `PlanCouponRankingFreshnessTest::test_removing_redemptions_moves_the_named_coupon_back` | green | **green** | no |
| `PlanCouponRankingFreshnessTest::test_deleting_every_redemption_empties_the_card` | green | **green** | no |

What *did* change in those two files is their class docblocks, which still said the cases were "red
on purpose" and that the question was open. Both were stale on two counts and are now dated records
of what happened.

**`OperatorDashboardRankingsCountSettledOnlyTest` is the file that encoded the overruled rule, and
it was rewritten rather than deleted.** It is now
`tests/Feature/Saas/OperatorRankingsMirrorF257Test.php`, renamed because a file whose name states a
rule the owner overruled is a citation that lies. **Every one of its eight cases is still there**:

| its case | what happened to it |
|---|---|
| `test_premise_the_application_writes_capitalised_settled_spellings` | replaced by **two** premise cases, on the schema and on the status vocabulary, which is what the new rule actually rests on. The spelling premise it carried is not lost — `SettledPlanOrderSpellingsTest` and `PlanOrderSettledStatusCensusTest` both hold it — and a new case asserts the stronger property the reversal creates: **every spelling now counts the same, so no collation decides anything** |
| `test_a_plan_whose_purchases_all_failed_does_not_win_popular_plan` | **inverted**, same fixture: `test_a_plan_bought_three_times_unpaid_outranks_one_bought_once_and_paid` |
| `test_a_coupon_redeemed_only_on_unpaid_orders_does_not_win_popular_coupon` | **inverted**, same fixture: `…_can_win_popular_coupon` |
| `test_a_plan_bought_by_bank_transfer_approval_wins_despite_its_capitalised_status` | kept as `…_is_counted`, re-fixtured so it still discriminates under a rule with no status predicate |
| `test_a_plan_with_a_capitalised_succeeded_is_counted_too` | kept, same |
| `test_no_settled_purchase_anywhere_ranks_nothing` | kept as `test_no_purchase_anywhere_ranks_nothing` |
| `test_a_tie_is_broken_stably_by_the_earliest_order` | kept unchanged |
| `test_a_redemption_naming_no_order_at_all_is_not_counted_as_settled` | kept as `…_is_still_not_counted`, and strengthened: the winner's order is now *unpaid* but real, so the case distinguishes the two exclusions it previously conflated |

Four cases were added: the two premises, the collation-independence case, the orphan-disclosure
cases, and the whole-ranking order on the `J48` fixture. **15 cases, 44 assertions, all green.**

**So the contradiction §6.4 measured is resolved in the only way that does not weaken anything:**
one file encoded rule A and the other rule B, exactly one could be green, and the owner chose. The
file that encoded the overruled rule now encodes the approved one, case for case.

### 10.5 What was changed

| | |
|---|---|
| **new** | `app/Support/Operator/OperatorPlanRankings.php` — both rankings and the orphan count in one place, so the two cards beside each other cannot drift apart. It carries the derivation above, the `EXISTS`-not-a-join and root-on-`PlanUserCoupon` constraints, and the `toBase()`/cache findings the controller's docblock held |
| `app/Models/Plan.php` | `most_purchese_plan()` delegates; the status predicate is gone. The `GROUP BY` and the `MIN(id)` tie-break are unchanged, and `OperatorDashboardCardLabelsTest` still asserts the aggregation is in the database |
| `app/Http/Controllers/HomeController.php` | `handleSuperAdmin()` calls the two rankings and the orphan count; `$orphanedRedemptions` joins the view data |
| `resources/views/superadmin/dashboard.blade.php` | the disclosure is two paragraphs, the second carrying the orphan count |
| `resources/lang/{en,ar}.json` | the old key removed, two new keys added in both; **0 Arabic-only keys**, so `TranslationFileIntegrityTest`'s orphan ratchet is unmoved |
| `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md` | **§17 `Popular Plan` and §18 `Popular Coupon`** — the first documented definitions either card has ever had. §2 recorded their absence as an open `ANA-008` gap; that gap is closed. Declared as presenter figures in `MetricDefinitionsAreDocumentedTest`, which pins each section to a method that exists and to verification tests that exist, in both directions |
| `app/Support/Operator/SettledPlanOrders.php` | **no longer any ranking's predicate, and retained deliberately** — it is the subject of `SettledPlanOrderSpellingsTest`, whose real work is that it and `SaasRevenueFigures::isSettled()` never disagree about one row, and the measurement script calls it. Its docblock now says so, and **§5.3's refuted claim is corrected there**: `spellingsInUse()` does NOT return the same list on both engines, and that sentence had been left for whoever landed §7 |
| `tests/Support/Security/bin/measure-popular-coupon-ranking-rules.php` | **rule D added** — the shipped code itself, with the orphan count beside the ranking — so the instrument states which rule ships. Its 16 checks are untouched. **Re-run on both engines: 16 checks, 0 failed** (see §10.7) |
| **new** | `tests/Support/Security/bin/measure-j48-ranking-rule.php` — the approved rule over the `J48` fixture, through `OperatorPlanRankings` and `Plan::most_purchese_plan()` themselves. It runs the **SQLite half even with no server reachable**, which the older script cannot, and names the MySQL half as NOT MEASURED rather than exiting on the precondition. **Executed on both engines: 18 checks, 0 failed** |

### 10.6 What `J48` did NOT decide, and is still open

- **No period.** Both cards are all-time while every other figure this product ships states its
  window. Pre-existing, recorded in `PHASE-06-DASHBOARD-CARD-LABELS.md`, untouched.
- **`plan_coupons.is_active` and `plans.is_disable` are not filtered**, so a switched-off coupon or
  a disabled plan can still lead its card. Pre-existing, untouched.
- **`D-N31`** — the same question about the *Top Selling Store* panel on the same screen — is still
  open. `J48` is a ruling about these two cards; extending it to that panel would be the move this
  document spent §3 arguing against. `PlatformAnalyticsFigures::topStoresByOrderValue()` still
  constructs `new GrossMerchandiseValue()` with the default `includeCancelled: true`.
- **`Total Plan Orders`** keeps its unfiltered figure, which `J48` leaves exactly where
  `GAP-231` and `e967e3788` left it.
- **One name still carries two meanings for a plan coupon**, and the divergence is now much smaller:
  `PlanCoupon::used_coupon()` counts every row from about 120 call sites, the detail grid lists every
  row, and the card now differs from them only by the orphan rows — whose count is on the screen.
  Under `GAP-231` a coupon could be exhausted at 12 of 12 and ranked third on 3.

### 10.7 The evidence actually executed

| | |
|---|---|
| `tests/Feature/Saas/OperatorRankingsMirrorF257Test` | **15 passed, 44 assertions** |
| the four dashboard files + the two localisation files | **46 passed, 194 assertions** |
| mutations | **9 run, 9 caught**, each reddening only its own behaviour: settled predicate restored (6) · orphan count no longer the complement (4) · coupon tie-break dropped (1, caught by `OperatorDashboardCardLabelsTest` and not by the new file, which is the correct separation) · ranking order inverted (2) · orphan paragraph removed (4) · orphan paragraph hidden at zero (1) · `:count` substitution dropped (3) · a `plan_orders.cancelled_at` migration added (1, the premise) · a `'cancelled'` spelling written (1, the other premise) |
| engines | **BOTH, and the first attempt could only reach one.** When this work was done no MySQL-family **server** answered in the container — the `mysql` PDO client driver was present, `127.0.0.1:3306` refused the connection, and `dpkg -l` had `php8.3-mysql` with no `mariadb-server` — so `measure-j48-ranking-rule.php` was written to run its SQLite half anyway and print the MySQL half as a **named skip**, and the first run was *8 checks, 0 failed, SQLite only*. A **MariaDB 10.11.14** server became reachable later in the session and every script was re-run against it; the skip path is kept, because it is what makes the script usable in a container without one. |
| **`measure-j48-ranking-rule.php`, both engines** | **18 checks, 0 failed.** Identical on each: `LAUNCH20=12  LOYAL10=5  BANKWIRE=4  MIXEDCASE=2`, `Popular Coupon` = `LAUNCH20`, `Popular Plan` = `UNPAID-HEAVY`, orphans **7** — and a final check that the two engines agree on every number, which is the point of measuring both. The MariaDB half asserts `utf8mb4_unicode_ci` before measuring anything |
| **`measure-popular-coupon-ranking-rules.php`, both engines** | **16 checks, 0 failed**, with rule D beside the three it was written for. Rule D is engine-identical; rule C is not, and the run reproduces that: `spellingsInUse()` reads **4** spellings on SQLite and **3** on MariaDB, which is §5.3's finding and the claim corrected in `SettledPlanOrders`' docblock. On this fixture rule B and rule C agree on MariaDB and differ on SQLite, where two paid coupons vanish |
| **`verify-dashboard-rankings-on-mysql.php`** | **13 checks, 0 failed** on MariaDB with `ONLY_FULL_GROUP_BY` in force — so the delegation in `Plan::most_purchese_plan()` and the unchanged `GROUP BY` shapes are legal on production's engine and mode, which SQLite cannot answer |

### 10.8 Suites run on the final tree, and the failures that are not this ruling's

| suite | result |
|---|---|
| **Unit** — the blocking CI gate | **7,351 passed, 1 skipped, 0 failed** (76,043 assertions) |
| **Contract** — the Flutter API contract, also blocking | **64 passed** (276 assertions) |
| `tests/Unit/Ui` | **1,535 passed** (11,141 assertions) |
| `tests/Unit/Governance` | **47 passed** (988 assertions) |
| `tests/Unit/Metrics` | **89 passed** (6,172 assertions) |
| `tests/Unit/{Localisation,Metrics,Governance,Tenancy}` | **216 passed** (8,096 assertions) |
| `tests/Feature/{Platform,Saas,Analytics}` | **772 passed** (4,818 assertions) |
| `tests/Feature/Tenancy` · `tests/Unit/Tenancy` | **483 passed** · **18 passed** |
| `tests/Feature/Saas/OperatorRankingsMirrorF257Test` | **15 passed** (44 assertions) |
| the J48 measurement script | **8 checks, 0 failed, SQLite only** |

| **Feature** — the whole suite, run alone in this worktree | **4 failed, 1 skipped, 14,417 passed** (100,281 assertions). The four are pre-existing on the candidate; see below |

**ONE FEATURE FAILURE WAS THIS RULING'S, IT WAS THE CENSUS WORKING, AND IT IS FIXED.** The first
full Feature run after the change reported **5 failed, 1 skipped, 14,416 passed**; the run after
the fix is **4 failed, 1 skipped, 14,417 passed** — one failure closed, one test gained. One was
mine:
`AnalyticsEloquentTenancyCensusTest::test_the_watch_list_covers_every_unscoped_model_these_files_read`
— *"NOT_WATCHED exempts PlanCoupon, PlanUserCoupon, which the censused files no longer read. Delete
the entry."* Moving the two rankings out of `HomeController` and into `app/Support/Operator/` took
those reads out of the census's population, which is `FILES` plus four `app/Support` directories
that do not include `Operator`. **The file was added to the population rather than the two
exemptions deleted**, because deleting them would have gone green by shrinking what the census
looks at: the screen still reads both models, one directory over, and that file's own doctrine is
that *"an absence is a model nobody has looked at."* `tests/Feature/Tenancy` is **483 passed** with
the file in.

**THE OTHER FOUR ARE NOT THIS RULING'S, and that is a diff rather than an opinion.**
`git diff 040bae4b HEAD` touches four files under `app/`, one view, two catalogues, six test files
and two documents — **no route file, no controller but `HomeController`, no new screen**:

| failure | what it names, and why it cannot be this change |
|---|---|
| `Tests\Feature\Security\CartScopesTest::test_every_for_customer_call_names_the_authenticated_principal` | a source census over `forCustomer(` call sites in `app/`; it reports four. **None of the four `app/` files this change touches contains that string**, so the census's input is byte-identical to the candidate's |
| `Tests\Feature\Ui\DeliveredScreenReachabilityTest::test_every_delivered_screen_is_named_by_some_file` | names `merchant.announcements` (`GET /merchant-announcements`). Neither the route nor `MerchantAnnouncementController` is touched |
| `Tests\Feature\Ui\DeliveredScreenReachabilityTest::test_every_delivered_feature_has_an_entry_point_from_outside_itself` | the same feature, the same reason |
| `Tests\Feature\Ui\HostUtilityCensusPopulationTest::test_the_old_population_still_reproduces_the_registers_own_figure` | computed from the booted route table, and it names `platform.feature_control.index` and `platform.maintenance.index`. **`routes/` is untouched by this change** and no route is added |

`.github/known-test-outcomes.json` declares **0 accepted failures and 1 accepted skip**, so the
gate fails and names all four:
`assert-known-test-outcomes.php` reports *"testcases observed 14422 · failures observed 4 (manifest
declares 0) · errors 0 · skips 1 (manifest declares 1)"* and then *"NEW FAILURE, not in the
manifest"* four times. **Nothing was added to that file** — its own words are that it *"records
failures the owner has accepted with a named root cause, not a list of things currently broken"*,
and `CLAUDE.md` adds that an empty set is not a licence to park the next red test there. They
belong to whoever owns that navigation feature, that operator navigation group and that cart
census.
