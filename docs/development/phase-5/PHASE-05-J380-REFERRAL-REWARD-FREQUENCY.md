# `J380` / `J381` — HOW OFTEN DOES A REFERRAL PAY? AND WHAT DOES A PARTIAL REFUND TAKE BACK?

**Lane document, 2026-12-02. NOT lodged in `docs/development/OWNER-DECISION-PACKAGE.md` by this
lane**, because a new `### J<n>` heading there moves counters a CI gate asserts against another
document; the integrator lodges it and re-derives the figures once. `J380` and `J381` are the
reserved ids.

**Both questions are monetary policy with an unbounded cost difference, and `J37` says:** *"Do not
invent monetary reward policies."* So each is measured here and decided nowhere.

---

## 0. Why there are two questions and not one

`J37`'s referral build was reviewed independently after it merged. The review's largest money
finding was not a defect at all — it was a **policy** that had been changed while being argued as a
defect fix. A second, smaller one of the same family arrived with this lane's own fix for the refund
route. Both are about *how much*, and neither has an answer in the recovered plan.

| id | question | who created it |
|---|---|---|
| `J380` | How often does one referral pay — once per referred shopper, on every order they ever place, or something bounded? | `J37`'s build changed it from the first to the second |
| `J381` | A PARTIAL refund now reverses the WHOLE commission. Should it be pro-rata? | this lane's `MKT-006` refund-route fix created the case |

---

## 1. `J380` — the measurement

### 1.1 What the vendored writer did: **once per referred buyer, for ever**

`Utility::affiliateTransaction()` as it stood before `J37` (quoted from `git show 3d9fef1dc^`):

```php
$user = AffiliateTransaction::where('company_id', $objUser->id)->first();
...
if ($objUser->used_affiliate_code != 0 && $user == null && (isset($affiliateSetting) && $affiliateSetting->is_enable == 1)) {
```

`company_id` is the **buyer**. So the predicate was *"has this shopper ever produced an affiliate
transaction?"* — one reward per referred person, on their first referred order, and never again.

Two defects sat inside that predicate and are not in dispute: the question carried **no store
predicate** and `AffiliateTransaction` is in no `scoped_models` entry, so a `customers.id` reused in
another tenant blocked or admitted the reward depending on which tenant held the row. Those are
`GAP-960` and were correctly fixed.

### 1.2 What ships now: **every order that shopper ever places, without limit**

`ReferralRewards::grant()`'s predicate is `(store_id, order_id)`:

```php
$already = DB::table('affiliate_transactions')
    ->where('store_id', $storeId)
    ->where('order_id', $orderId)
    ->exists();
```

and `customers.used_affiliate_code` is **permanent**: it is written once at registration
(`CustomerLoginController::registerData()`) and no code path anywhere clears it. So the referrer is
paid a percentage of **every order that shopper places for the lifetime of the account**.

The change was argued as a defect fix — *"per-order is what the schema records, and it is also what
makes the reversal's arithmetic answerable"* — and the second half of that is true: a per-order log
row is what lets `reverse()` recompute one commission from one record. **But per-order LOGGING and
per-order PAYING are different decisions, and only the first follows from the schema.**

### 1.3 What the recovered plan says: nothing about frequency

The whole of the approved text on rewards, quoted verbatim from `docs/development/master-plan/`:

| id | recovered text | English |
|---|---|---|
| `MKT-005` | «نقاط ولاء وVIP وإحالات مع سجل حركات» | loyalty points, VIP and referrals, with a transaction log |
| `MKT-006` | «عكس المكافآت عند الإلغاء والاسترداد» | reverse rewards on cancellation and refund |
| `CUST-002` | «عزل العناوين والطلبات والمفضلة والولاء» | isolate addresses, orders, wishlists and loyalty |

plus the Phase 05 objective's «دون إنشاء نظام محاسبي موازٍ» — *without creating a parallel accounting
system*. **No percentage, threshold, tier, cap, duration or frequency appears anywhere.** The plan
names a mechanism and a log. It does not say how often the mechanism fires.

### 1.4 The cost shape, which is the whole reason this is an owner question

The percentage is the merchant's own (`affiliate_settings.percentage`), so the figures below are
multipliers rather than amounts. Take one referred shopper, a 10% rule, and a 250.00 average basket:

| policy | 1st order | after 5 orders | after 40 orders | bound |
|---|---|---|---|---|
| once per referred buyer (vendored) | 25.00 | 25.00 | 25.00 | **25.00, for ever** |
| every order for ever (**ships today**) | 25.00 | 125.00 | 1,000.00 | **none** |
| first N orders (say 3) | 25.00 | 75.00 | 75.00 | 75.00 |
| bounded window (say 90 days) | 25.00 | whatever is bought inside the window | same | time-bounded |

The difference between row 1 and row 2 is not a percentage — it is **unbounded versus a single
payment**. On a store with repeat customers it is the difference between a one-off acquisition cost
and a permanent revenue share on a customer the referrer introduced once. That is a commercial
decision about what the merchant is buying.

It is also worth saying plainly that row 2 is not absurd: a lifetime revenue share is a real
affiliate model, and a merchant who wanted it would set a smaller percentage. The objection is not
that it is wrong — it is that **nobody chose it**, and a merchant switching the programme on today
would get it without being told.

### 1.5 What this lane shipped, and why

**THE NARROWER POLICY: once per referred buyer, within the store, configurable and unset.** Said
explicitly because shipping the narrower one is also a choice and the owner must be told it was
made.

```php
// config/referrals.php
'rewarded_orders_per_referred_customer' => env('REFERRALS_REWARDED_ORDERS_PER_REFERRED_CUSTOMER'),
// unset => 1, the vendored frequency. An integer N => the first N. PHP_INT_MAX => for ever.
```

Read by `ReferralRewards::rewardedOrdersPerReferredCustomer()`, applied in `grant()` beside the
per-order idempotence predicate, and asserted by four cases: the shipped default, the unset
configuration, both of the owner's other answers reachable by configuration alone, and a zero or
unreadable value read as **one** rather than as zero (zero would write no log row and credit
nothing, which looks to a referrer exactly like the programme being broken).

Three reasons, in order of weight:

1. **It is the status quo ante, not an invention.** Restoring the frequency the product has always
   had — with `J37`'s tenancy and arithmetic fixes kept — invents no policy. Shipping the wider one
   while the question is open invents one, and invents the expensive one.
2. **The two errors are not symmetric.** Paying too rarely under-rewards a referrer who can be
   topped up by a decision; paying too often is money already gone, and `J310` exists precisely
   because the reversal often cannot get it back.
3. **It is a configuration read, so the owner's answer is a config change rather than a slice.**
   `null` is the shipped value and means 1; an integer means "the first N referred orders";
   `0` is refused rather than read as "never" (`rewardRule()`'s own precedent for a zero that would
   look like a broken programme).

**The per-order LOG is unchanged**, so `MKT-005`'s «سجل حركات» still records one row per rewarded
order and the reversal's arithmetic is still answerable from a record. Only the *payment* frequency
is narrowed.

### 1.6 Implementation cost from where the code now is

| option | cost | note |
|---|---|---|
| once per referred buyer | **shipped.** 0 | the config default |
| every order for ever | **one configuration value.** `REFERRALS_REWARDED_ORDERS_PER_REFERRED_CUSTOMER=` the largest integer, or the owner may prefer an explicit `'unlimited'` spelling — one line either way | this is what shipped before this lane; reverting is a config change and not a code change, which `ReferralRewardsTest::test_the_owners_other_answers_are_reachable_by_configuration` asserts rather than promises |
| the first N orders | **shipped.** 0 | set the integer; the predicate counts this buyer's own rewarded rows in this store |
| a bounded time window | **a slice, small.** The predicate needs a date floor and the rule needs a duration; `affiliate_transactions.created_at` already carries the date, and `affiliate_settings` has no column for a duration, so the duration would be host configuration or a `GAP-962`-class schema question | not shipped, not stubbed |
| per-merchant rather than per-platform | **a slice, and it is a schema question.** `affiliate_settings` is a VENDORED table with no column for a frequency, so a per-merchant setting means either a host column on a vendored table (the divergence `GAP-962` records) or a first-party settings row | not shipped |

### 1.7 What it blocks

**Nothing today.** `affiliate_settings.is_enable` defaults to `0`, so no commission has ever been
granted in this deployment. The question becomes live the first time a merchant switches a programme
on — and on that day the shipped posture pays once per referred shopper rather than for ever, which
is the cheaper of the two to correct afterwards.

---

## 2. `J381` — a partial refund reverses the whole commission

### 2.1 How the case arose

`MKT-006`'s reversal was wired only to `orders.delivered_status`, and neither route the product
refunds through touches that column — measured: `delivered_status` occurs **zero** times in
`OrderRefundController`, and `OrderController::order_return_request()` writes `return_status` and
`return_price` only. This lane wired both routes, which is what `MKT-006` asks for.

That makes a new case reachable. `OrderRefundController::RefundAmonut()` settles a refund of
**selected lines**, writing `$order->final_price = max(0.0, $grandTotal)` — so a shopper can be
refunded 40.00 of a 250.00 order. The referral log holds **one** commission for that order, so the
reversal takes back **all 25.00**.

### 2.2 The options

| policy | what the referrer loses on a 40.00 refund of a 250.00 order | invented? |
|---|---|---|
| reverse in full (**ships today**) | 25.00 | no — it is what the `delivered_status = 3` route has always done |
| pro-rata on the refunded value | 4.00 | **yes.** The plan contains no proportion |
| reverse nothing until the order is fully refunded | 0.00 | yes, and it keeps a commission on goods that came back |

### 2.3 What this lane shipped, and why

**Reverse in full, and record it.** `MKT-006` says *reverse rewards on cancellation and refund* with
no proportion anywhere in it; a pro-rata rule is arithmetic the plan does not give, so computing one
would be inventing a monetary policy. Full reversal is also what the existing order-level return
route already does, so this is the existing rule applied consistently rather than a new one — and it
asserts nothing against the platform.

**It is the direction that can over-recover from a referrer**, which is said plainly rather than
left to be discovered: a shopper who returns one line of a large order costs their referrer the
whole commission. The `audit_logs` reversal row carries `granted`, `recovered` and `reason`, so the
figure is answerable if the owner wants the other reading.

### 2.4 Implementation cost

| option | cost |
|---|---|
| reverse in full | **shipped.** 0 |
| pro-rata | **a slice, small-to-medium.** The ratio has to come from a figure the refund chain records — `order_refunds.refund_amount`, or the `orders.final_price` delta — and `OrderRefundController` is held by another workstream, so the read has to be made from the observer rather than the handler. It also needs a decision about a SECOND partial refund of the same order, which the per-order log row cannot express without a new column |
| nothing until fully refunded | **small**, and it needs a definition of "fully", which `max(0.0, $grandTotal)` does not supply |

### 2.5 What it blocks

Nothing today, for the same reason as `J380`.

---

## 3. Recommendation, in one line each

- **`J380`: keep the shipped narrow policy — once per referred buyer** — and if the owner wants a
  lifetime revenue share, set the configuration value rather than reverting code. Engineering
  recommends this on the asymmetry of the two errors, not on commercial grounds, which are not
  engineering's to judge.
- **`J381`: keep the shipped full reversal**, and treat pro-rata as a priced slice rather than a
  correction. The argument for full reversal is that it invents nothing; the argument against it is
  fairness to a referrer, which is a commercial judgement.

---

## 4. Provenance

| claim | how it was established |
|---|---|
| the vendored predicate was per-buyer | `git show 3d9fef1dc^:app/Models/Utility.php`, quoted in §1.1 |
| `used_affiliate_code` is never cleared | censused across `app/` and all 70 vendored modules; it is written at registration and read at grant |
| the plan contains no frequency | both recovered texts under `docs/development/master-plan/` plus `DECISION-ID-REGISTER.md` |
| `delivered_status` is absent from the refund chain | `ReferralReversalReachesTheRefundRoutesTest::test_the_premise_the_refund_controller_writes_no_delivered_status`, tokenizer-stripped, asserted in both directions |
| the programme is inert | `affiliate_settings.is_enable` default `0`; `ReferralRewardsTest::test_nothing_is_rewarded_until_a_merchant_configures_a_rule` |
