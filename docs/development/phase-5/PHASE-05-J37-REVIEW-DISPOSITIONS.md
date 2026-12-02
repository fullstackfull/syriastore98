# `J37` REFERRAL PATH — DISPOSITION OF THE INDEPENDENT REVIEW, 2026-12-02

The referral commission path built under `J37` was merged and then reviewed independently. The
review raised eight findings. This is the disposition of each, with the measurement that settles it
— including **two claims that were wrong, withdrawn here with the evidence that refutes them**,
because a quietly dropped finding is worse than a wrong one.

**The programme is INERT today.** `affiliate_settings.is_enable` defaults to `0`, so no commission
has ever been granted anywhere in this deployment. That is why none of this is a live payout, and it
is also why *"no money moves today"* passes nothing: the first merchant who switches it on is the
test, and two of these findings paid out wrongly on day one of enablement.

---

## Summary

| # | finding | judged | disposition |
|---|---|---|---|
| 1 | the earn path has no payment predicate, so an unpaid COD order pays at once | **right, and it reproduced on the real door** | **FIXED.** `GAP-1140` |
| 2 | the clamp and the `J310` ledger measure a gross counter payouts never reduce | **right** | **FIXED.** `GAP-1141` |
| 3 | the refund half of `MKT-006` is not on the path the product uses | **right, both halves — including the one the review could not finish** | **FIXED** |
| 4 | `withoutGlobalScopes()` also drops `SoftDeletingScope` | **right** | **FIXED**, one token |
| 5 | `reverseFor()`'s only authorization is "this order id exists"; `grantFor()` re-reads nothing | **right, and the test's name claimed the opposite of what it asserted** | **FIXED** — the claim made true, the test rewritten, symmetry restored |
| 6 | an `integer` balance makes every fractional reversal record a false shortfall | **right on the declared type; UNEXECUTED here for want of an engine** | **RECORDED** + a real-engine harness. `GAP-1142` |
| 7 | "one reward per referred ORDER, for ever" is a monetary policy the plan does not authorise | **right** | **ESCALATED** as `J380`; the narrower posture shipped meanwhile |
| 8a | the no-referrer branch is not idempotent; the credited referrer's identity is not on the log row | **right, both halves** | **FIXED** |
| 8b | grant is not atomic across its three writes | **right** | **FIXED** (a transaction). The mutant is a declared survivor — see §8 |
| 8c | idempotence is a predicate, not a constraint (`GAP-961`) | right, and already an open row with no caller | **no change**, by `GAP-961`'s own reasoning |
| 8d | `used_affiliate_code` is stored unvalidated from request input | right, and Low | **RECORDED, not changed** — see §8 for both measurements |
| 8e | `rewardRule()`'s `minimum_payout` is dead | right — an unused return value, not a missing control | **RECORDED** |
| 8f | `requestedAmount()` has no tenant predicate; `tabs_view.blade.php` has no store predicate | **FIRST HALF WRONG** — the host already guards it, and drives the guard | **WITHDRAWN** (first half) / **RECORDED** (second) |
| — | **two defects the review did NOT raise, found by applying its checklist by hand to my own fix** | — | **FIXED.** See §9 |

And one claim inside finding 2, **withdrawn**: that the `transaction_orders` migration should
*"either build the reader or correct the docblock"*. Both were done — the reader was built, which
made the docblock true — but the docblock's own description of what that reader should do (*"treats
ANY row as money that may already have left, which is the conservative direction"*) was itself
wrong, and is corrected rather than implemented. See §2.

---

## 1 — The payment predicate. `GAP-1140`

**CONFIRMED, and it reproduced over HTTP on the door the review named.** `ReferralRewards::grant()`
read `final_price` and nothing else; `payment_status` appeared nowhere in the class or at any of the
seven call sites, which fire immediately after the order is written behind
`auth('customers')->user() && module_is_active('ProductAffiliate')`.

| | before | after |
|---|---|---|
| COD checkout, 250.00 basket, 10% rule | order `Pending`, **25.00 credited** | order `Pending`, **0.00 credited** |
| the same order then settled to `Paid` | — (already paid) | **25.00 credited**, once |
| settled twice | — | 25.00, once |
| never collected, then cancelled | 25.00 credited then reversed | never credited |
| verified gateway capture (control) | 25.00 | **25.00** — unchanged |

**THE FIX IS TWO HALVES AND THE SECOND ONE IS THE POINT.** A refusal alone would have closed the
defect by deleting the referral reward for every cash-on-delivery shopper, which the owner's
standing frame forbids. So the reward moves to the event that means the money arrived — the
`payment_status` transition `OrderObserver::updated()` already watches, which is exactly where
`D-06` put the merchant's own wallet credit.

**THE REVIEW ASKED THAT THE OBSERVER BE VERIFIED FOR EVERY WRITER, and it was, because a mass update
fires no Eloquent event.** Censused over `app/` with the tokenizer: **63 writes of a
`payment_status` column and every one is `$order->payment_status = …` on a model.** No
`Order::where(...)->update()` and no `DB::table('orders')->update()` touches the column anywhere.
That census is now a test, so a future builder update cannot quietly take the grant off the path.

**ONE THING THE FIX DELIBERATELY DOES NOT DO.** Some gateway arms create an order already `Paid` and
never call `Utility::affiliateTransaction()` at all — a `created` event, not an `updated` one. Those
orders earned no commission before this change and earn none after it. Granting on `created` would
EXTEND the referral programme to gateways that never ran it, which is new behaviour on a money path
rather than a defect fix, so it is recorded here rather than taken.

**THE TEST THAT FOUND IT ALSO CAUGHT A FIXTURE READING ITSELF**, which is worth recording because it
is the failure mode this project keeps meeting. The first version of the checkout fixture used
`DB::table('add_on_managers')->updateOrInsert()`, and **the whole file read GREEN against the
unfixed code**: `AddOnManager` is `Cachable`, so `Module::find()`'s own query served the pre-write
answer and `Cache::rememberForever` froze a Module object whose `addon` is null — `isEnabled()`
false, `module_is_active()` false, commission 0.00, which is indistinguishable from a working
payment predicate. The premise case
(`test_the_premise_a_settled_checkout_reaches_the_referral_writer`) is what refused it.

---

## 2 — The clamp measures a gross counter. `GAP-1141`

**CONFIRMED, and the census is the evidence.** `customers.commission_amount` is written by **exactly
two statements in the whole repository**, both in `ReferralRewards::credit()`. The vendored payout
approval sets `transaction_orders.status = 2` and nothing else; it, `requestedAmountSent()` and the
module's payout screen all compute the entitlement as `commission_amount − Σ(req_amount WHERE
status = 2)` at display time.

| scenario | before | after |
|---|---|---|
| 25.00 granted, 20.00 paid out, order refunded | recovered **25.00**, gross balance 0.00, **no shortfall row** | recovered **5.00**, gross balance 20.00, **shortfall 20.00** |
| 25.00 granted, **25.00 paid out** (the `J310` case) | recovered **25.00**, gross balance 0.00, **no shortfall row** | recovered **0.00**, gross balance 25.00, **shortfall 25.00** |
| payout only *requested* (status 1) or *rejected* (status 0) | recovered 25.00 | recovered **25.00** — unchanged, deliberately |
| another tenant's payout row, same `req_user_id` | recovered 25.00 | recovered **25.00** — unchanged, deliberately |

So the clamp could not fire in production for the case it was written for, and `J310`'s ledger would
have read **zero shortfall while the money was gone**.

**THE FIXTURE PREMISE WAS REVISED, NOT PATCHED.** The old case simulated the payout with
`Customer::...->update(['commission_amount' => 5.0])`, a write no code performs; the old reasoning
is kept verbatim in the test beside the correction, and the payout is now written the way
`ProductAffiliateController::requestedAmountStore()`/`requestedAmount()` write one.

**AND THE REVIEW'S OWN SUGGESTION FOR THE MIGRATION DOCBLOCK IS PARTLY WITHDRAWN.** It said: build
the reader or correct the docblock. The reader is built — so the sentence *"the first-party reversal
only reads it"* is now true. But the comment one paragraph down said the reader *"treats ANY row as
money that may already have left, which is the conservative direction"*, and **that is wrong in both
senses**: no such reader existed, and the reading is not conservative. A merely *requested* payout
has not left, so counting it would clamp a legitimate reversal and write off recoverable money as a
shortfall — the opposite error, and equally a money defect. The reader counts `status = 2` alone,
which is what all three vendored readers do, and the comment is corrected to the measured
vocabulary (`1` requested, `2` accepted, `0` rejected on either arm, cancellation deletes the row).

---

## 3 — The refund routes. Both halves confirmed

**CERTAIN for the merchant's return approval, as the review said**, and the review's *probable, not
exhaustively verified* half is now **certain too**:

| route | writes | `delivered_status`? |
|---|---|---|
| `Order::order_status_change()`'s `return` arm | `delivered_status = 3`, `return_status = 1` | yes — the only route the old hook saw |
| `OrderController::order_return_request()` (the merchant's approval) | `return_status`, `return_price` | **no** |
| `OrderRefundController` (the whole refund chain) | `order_refunds.refund_status`, `orders.final_price` | **no — zero occurrences in the file**, tokenizer-stripped |

Both are now hooked, and **both premises are asserted in the suite rather than quoted**, so the
claims cannot decay into prose.

**`return_status`, NOT `return_price`, and the difference is a wrong reversal.**
`Order::performProductReturn()`'s own docblock records that `order_return_request()` writes
`return_price = final_price` **on approve AND on reject** without reducing `final_price` — driven
here as a premise case — so keying on the money column would take a commission back for a return the
merchant *refused*, while the shopper keeps the goods and the merchant keeps the money.
`return_status = 2` is the approval; `3` is "Return cancelled".

**NO FILE OF THE REFUND LANE IS TOUCHED.** The refund chain's hook is
`App\Observers\OrderRefundObserver` on a first-party model, registered in `AppServiceProvider`.
`OrderRefundController` and `RefundIntegrityService` are read here and changed nowhere.

**A NEW CASE THIS FIX MAKES REACHABLE IS ESCALATED RATHER THAN DECIDED:** a PARTIAL refund now
reverses the commission in full. See `J381` in
`PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`.

---

## 4 — Soft delete. One token

**CONFIRMED.** `Customer` carries `StoreScope` *and* `SoftDeletingScope`;
`CustomerController::destroy()` is `$customer->delete()`, flashed as *"Customer archived
successfully."* The docblock argued only for dropping the store scope — soft-delete was collateral.

Fixed by naming the scope: `withoutGlobalScope(StoreScope::class)`, at all four sites. Measured:
an archived referrer earned 25.00 before and 0.00 after; a reversal debited the archived row before
and records a shortfall after; and the secondary half — an archived holder's code re-issued to a
live shopper, where `orderBy('id')` preferred the archived row — now credits the live holder (0.00
→ 25.00 to the right person).

**The test's premise was revised too.** `test_a_missing_referrer_records_the_whole_amount_as_a_shortfall`
used a raw `DB::table(...)->delete()` — a HARD delete the product never performs — so the realistic
case took the money branch unmeasured. The hard-delete case is kept (a row can go missing) and the
archive is driven separately, through the merchant's own verb.

---

## 5 — The asymmetry, and a test whose name claimed the opposite

**CONFIRMED on both counts.**

`grantFor()` re-read nothing: store, order id, `final_price`, `product_order_id` and the buyer's
stored code all came from the two objects handed in, while `reverse()` re-read the store from the
`orders` row on a stated principle. `grant()` now takes store, final price, order reference **and
`payment_status`** from the stored row.

And `test_a_forged_store_on_the_passed_order_cannot_reverse_another_tenants_commission` asserted
25.00 recovered and the foreign referrer's balance at 0.00 — i.e. that the foreign tenant's
commission **was** reversed. Its own third assertion message admitted it. The case killed its mutant,
so it was not vacuous; the defect was the claim in its name.

**MADE TRUE rather than renamed.** A `store_id` on the passed object that DISAGREES with the order
row's is now refused outright, in both entry points, with a control proving a truthful store still
reverses and a case proving that claiming NO store is not refused for it. The honest limit is stated
in the code: this is an internal service with no principal, so it is a **consistency refusal and not
an authorization check**, and it does not pretend otherwise.

---

## 6 — The integer balance. `GAP-1142`, recorded and unexecuted here

**CONFIRMED as a property of the declared type, and that is exactly how it is stated.** The host
migration declares `integer()`, matching the vendored one, so MySQL cannot hold cents; `reverse()`
recomputes the granted amount at full precision from a real decimal column and clamps against the
rounded balance, so a fractional commission writes a `SHORTFALL` row for an order that was in
substance fully recovered — salting the one ledger `J310` is to be decided on.

**NOT CLOSED WITH A TEST THAT CANNOT FAIL.** SQLite's affinity stores `12.35` in an INTEGER column
unchanged (measured), so no suite test can see it in either direction. Evidence lives in
`tests/Support/Security/bin/verify-referral-integer-balance-on-mysql.php`, which states its own
preconditions, creates and drops its own database, **measures what the engine does rather than
predicting it**, asserts the false shortfall AND the whole-unit control, and shows the SQLite answer
that makes the suite blind.

**IT IS UNEXECUTED IN THIS CONTAINER AND THE REASON IS MEASURED, NOT ASSUMED.** CLAUDE.md §3 records
that this is a fact about the container and has been wrong in both directions, so it was
re-measured: no `mysqld`, `mariadbd`, `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`; no
`/var/lib/mysql`; no `/etc/mysql`; `service mariadb start` → *"mariadb: unrecognized service"*;
`service mysql start` → likewise. Only `php8.3-mysql`, the client extension.

---

## 7 — Reward frequency. Escalated as `J380`

Written out in full in `PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`: the vendored behaviour, what
shipped, what the plan does and does not say, four options with their cost shapes, a recommendation
with reasoning, and the implementation cost of each from where the code now is.

**THE POSTURE SHIPPED IS THE NARROWER ONE — once per referred buyer, within the store, as a
configuration value that ships unset** — and that is a choice, made and stated rather than defaulted
into. The reasoning is in §1.5 of that document; the short form is that the two errors are not
symmetric (paying too rarely is correctable, paying too often is money already gone and `J310`
exists because the reversal often cannot retrieve it), and that restoring the frequency the product
has always had invents nothing while shipping the wider one invents the expensive policy.

---

## 8 — The smaller items, one at a time

**(a) The no-referrer branch, and the referrer's identity. CONFIRMED, both halves, both fixed.**
That branch wrote `SHORTFALL` and returned without a `REVERSED` row, while the idempotence check
reads the `REVERSED` trail — so a cancellation followed by a refund of the same order wrote a second
shortfall for one commission (measured: 2 rows, now 1). The sharper half: `affiliate_transactions`
names the BUYER and the CODE and nothing on it names the credited referrer, so the referrer was
re-resolved from the code at reversal time and a code that had changed hands debited **someone who
was never paid** (measured: a 40.00 balance went to 15.00, and the person who was paid kept the
25.00). Fixed by reading the identity back from the `GRANTED` trail, with a fallback to the code for
a row granted before the trail existed — the old behaviour, so the change is strictly an
improvement. A new column on `affiliate_transactions` was the other fix and is the wrong one here,
by `GAP-962`'s reasoning one column along.

**(b) Grant atomicity. CONFIRMED and fixed, and its mutant is a DECLARED SURVIVOR.** The three
writes are now in a transaction. **The mutation that removes it survives the suite, and that is
reported rather than hidden**: a single-process PHPUnit test cannot interrupt a sequence between its
second and third statement, so no test in this repository can distinguish the two forms. The
reasoning is the same one `J37`'s own mutation plan recorded for the lost-update defect, and it is
stated here so nobody reads the survival as evidence that the transaction is unnecessary. What it
buys is stated instead: a failure after the log insert would otherwise leave a row with no money
behind it, permanently block the retry (the idempotence predicate keys on that row), and make a
later reversal record a shortfall for a commission that was never paid — with `grantFor()`
swallowing and reporting, so nobody would see it.

**(c) Idempotence is a predicate, not a constraint. No change**, by `GAP-961`'s own reasoning: the
table is vendored, a host unique key would diverge from the module's schema, and the review itself
found no reachable interleaving (all seven call sites create the order in the same request; a
gateway replay produces a new order id).

**(d) `used_affiliate_code` is unvalidated. RECORDED, not changed — and both halves were measured
first.** `registerData()` writes `$request->ref_code ?? ''` into an integer column and `register()`
resolves the URL's `$ref` with no store predicate. Nothing is paid cross-tenant, because the control
that holds is the grant-time predicate, which states the store; the residual is that **attribution**
is cross-tenant and permanent. And the empty string is harmless **only** because
`config('database.connections.mysql.strict')` is `false`, so MySQL coerces `''` to `0`, which
happens to be this class's `NO_CODE` — a latent dependency worth writing down, since switching that
connection to strict mode would turn every referral-less registration into error 1366. Changing a
registration writer for a Low finding with no payable consequence is the wrong trade on the path
`GAP-014` records.

**(e) `minimum_payout` is dead. CONFIRMED; recorded.** Read, returned, used nowhere — an unused
return value and not a missing control: the merchant's threshold IS enforced, by
`requestedAmount()`'s `$transaction->req_amount <= $minAmount` arm. Kept, because the reversal's
clamp is the natural place for a future reading of it and because removing a key changes a shape a
test pins; recorded so nobody reads its presence as a first-party threshold control.

**(f) The vendored items. THE FIRST CLAIM IS WITHDRAWN.**

> *"`ProductAffiliateController::requestedAmount()` resolves the payout with
> `TransactionOrder::find($id)` and no tenant predicate while computing figures from
> `getCurrentStore()`."*

The handler's own source is as described — **and the host already guards the route.**
`App\Support\ModuleRouteManifest` carries
`'GET request-amount/{id}/{status}' => 'store-row:transaction_orders:id'`, enforced by
`App\Http\Middleware\ModuleAdministrativeRouteGuard`, which `bootstrap/app.php` appends to the `web`
group — so it survives `route:cache` and a module route re-declaration. It is also **driven**, in
both directions, by `tests/Feature/Security/AnonymousAdministrativeModuleRoutesTest`, including the
route-versus-query id trap (a stranger presenting their own row in the query string while the route
names the victim's). Nothing to fix.

**The second claim stands and is recorded rather than built.**
`packages/workdo/ProductAffiliate/src/resources/views/pages/tabs_view.blade.php` opens with an
inline PHP block that runs
`AffiliateTransaction::where('affiliate_code', auth()->guard('customers')->user()->affiliate_code)->get()`
with no store predicate, on a model in no `scoped_models` entry — so a shopper whose six digits
collide with another store's shopper sees that store's commission rows. The host writer now stamps
`store_id`, which is what would make it fixable from the host, and the mechanism exists: Laravel
resolves `resources/views/vendor/product-affiliate/pages/tabs_view.blade.php` before the module's
own view.

**IT IS NOT BUILT, and the reason is that it could not be verified here.** The view resolves only
through the module's own view namespace, which is registered by the module's service provider — and
no WorkDo module's provider loads in a test run. So a host override of that view would be a
security control **no test in this repository could reach**, which is precisely the shape CLAUDE.md
names as a test passing for the wrong reason. An unverifiable override of a vendored view is worse
than a recorded finding, so it is recorded: the shopper-facing cross-store disclosure of commission
rows is real, pre-existing, reachable only once a merchant enables the module, and the host-side fix
is a view override plus a hash pin of the vendored file.

---

## 9 — TWO DEFECTS THE REVIEW DID NOT RAISE, FOUND IN MY OWN FIX

The project's `tenant-authz-reviewer` subagent **could not be spawned from this lane** — no Agent
or Task tool exists in its toolset, which is the same limitation the lane that wrote this path had.
Its eight-shape checklist was therefore applied by hand to the diff, and it found two defects in
the remediation itself. Both are recorded here rather than quietly fixed, because *"expect yours to
find something"* was the instruction and it did.

**(i) THE PAYMENT-PREDICATE FIX CREATED A WAY TO PAY A COMMISSION ON A CANCELLED ORDER.** Checklist
shape 6, *"a status change that drives a refund observer is a money write even if it looks like a
status update."* Moving the grant onto the `payment_status` transition means ONE save can move both
columns, and `OrderObserver::updated()` reverses before it grants — so a save writing
`payment_status = Paid` together with `delivered_status = 2` reversed nothing (nothing had been
granted yet) and then **credited a commission on a cancelled order**. Measured in all three settled
readings. The old code could not do this, because it granted at creation; the fix introduced it.

Closed with the project's own shared predicate rather than a new rule: `SettledOrderRule::isSettled()`
is the single copy of *"have this order's goods been cancelled or returned?"*, and
`OrderFinancialService::markFinancialAsPaid()` already refuses the MERCHANT's wallet credit on
exactly that answer. It covers both readings of "returned" for free — `delivered_status` in {2, 3}
AND `return_price > 0`, the line-level return that leaves `delivered_status` at 1 and is the one
that moves the money. Reverted and red in all three readings, with a control proving an unsettled
paid order still earns.

**(ii) MY OWN CENSUS WAS LINE-KEYED AND BLIND TO THE SHAPE IT HUNTED.** Checklist shape 8, *"if the
fix were reverted, would this fail?"* The premise case for *"no builder update writes
`orders.payment_status`"* asked whether ONE LINE held both `->update(` and the column — and a
builder update is written with the receiver on one line and the payload keys on the next, so
`DB::table('orders')->where(...)->update([` / `'payment_status' => 'Paid',` / `])` matched nothing
at all. **It was caught by a positive control added for exactly this purpose**, which noticed that
the safe-shape exemption never fired once in `app/`: an exemption that never matches cannot be told
from one that matches everything. That is CLAUDE.md's *"a dangerous-spellings list wearing a
safe-set costume"*, one layer in from where it is usually met.

Rebuilt statement-based (split on `;`, so a multi-line payload cannot hide) and table-keyed, and
**the detector is now itself driven against four builder shapes it must catch and four it must not**
— because an absence census over a population of zero is satisfied by an instrument that sees
nothing, and this one already was. The census's answer is unchanged — zero builder writes — but it
is now an answer rather than a silence.

---

## 10 — What was NOT done, and why

| not done | reason |
|---|---|
| spawn `tenant-authz-reviewer` | **no Agent or Task tool exists in this lane's toolset.** The checklist was applied by hand (§9) and found two defects; a second pair of hands should still read this diff, because CLAUDE.md records that a mutation group written by the hand that wrote the containment shares its blind spots |
| run `verify-referral-integer-balance-on-mysql.php` | no MySQL or MariaDB in this container, re-measured (§6) |
| a host override of `tabs_view.blade.php` | the override could not be reached by any test, because no WorkDo module's provider loads in a test run (§8f) |
| validate `ref_code` at registration | Low, no payable consequence, and the path `GAP-014` records (§8d) |
| a unique key on `(store_id, order_id)` | `GAP-961`'s own reasoning: vendored table, no reachable caller (§8c) |
| widen `commission_amount` to a decimal | `GAP-962`: an owner decision, not a lane's (§6) |
| pro-rata reversal on a partial refund | `J381`, escalated (§3) |
| touch `OrderRefundController` or `RefundIntegrityService` | held by another workstream; the fix needed neither (§3) |

---

## Instruments added, so none of this can decay quietly

| instrument | what it stops |
|---|---|
| `ReferralCheckoutPaymentPredicateTest` | a COD checkout paying a commission; the reward being deleted instead of deferred; a builder update taking the grant off the observer path; a fixture that never reaches the referral writer |
| `ReferralReversalReachesTheRefundRoutesTest` | either refund route drifting off the reversal; the `return_price`-versus-`return_status` confusion; a rejected return reversing; a refund row from another tenant reaching this store's referrer |
| `ReferralPaymentPredicateAgreesWithTheFinancialNormaliserTest` | the referral's "settled" vocabulary drifting from the merchant wallet's, in either direction |
| `ReferralRewardsTest` (revised premises) | the clamp measured against a gross counter; an archived shopper earning; the debit landing on the wrong referrer; a duplicated shortfall |
| `verify-referral-integer-balance-on-mysql.php` | the integer column's effect on the `J310` ledger going unmeasured wherever a server exists |
