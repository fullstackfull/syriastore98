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
fires no Eloquent event.** Censused over `app/` with the tokenizer: every write of a
`payment_status` column is `$order->payment_status = …` on a model. No `Order::where(...)->update()`
and no `DB::table('orders')->update()` touches the column anywhere. That census is now a test, so a
future builder update cannot quietly take the grant off the path. **THE SITE COUNT THIS PARAGRAPH
CARRIED IS GONE** — see the second review's finding 15 and `GAP-1147`: it said *63*, nothing
asserted 63, and the same unchecked figure had reached FOUR docblocks on this surface (two in
`app/`, two in `tests/`) as well as this sentence -- five live copies, none of them checked.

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

---

# SECOND REVIEW, 2026-12-02 — THE THREE FINDINGS §9's OWN CLOSING PARAGRAPH ASKED FOR

§10's first row says *"a second pair of hands should still read this diff, because CLAUDE.md records
that a mutation group written by the hand that wrote the containment shares its blind spots."* One
did. It found **two more money-out-for-money-not-in defects of the same class this remediation was
remediating, neither covered by any test in that diff**, plus one asymmetry and two dead
instruments. All five are closed on `claude/w8-referralrev`.

| # | finding | judged | disposition |
|---|---|---|---|
| 11 | the LINE-level return reverses no commission, and it is the return that moves the money | **right, and reproduced over HTTP on the shopper's own door** | **FIXED.** `GAP-1144` |
| 12 | the grant hangs on the transition INTO settled; nothing reverses the transition OUT of it | **right** | **FIXED.** `GAP-1145`, with `J382` escalated |
| 13 | the reversal debits and then records, outside a transaction, while the grant is inside one | **right, and no likely throw could be named** | **FIXED.** `GAP-1146` |
| 14 | the refund premise greps the whole file, so the `Cancel` write satisfies it | **right** | **FIXED** — method-scoped, plus the absence detector |
| 15 | *"a census of every `payment_status` write returns 63 sites"* and nothing asserts 63 | **right** | **FIXED** — the figure dropped, the claim kept and still asserted |
| — | **the review's own `requestedAmount()` claim, re-raised from its wording** | **WRONG, for the second time** | **WITHDRAWN** with the evidence — see below |
| — | **seven of nineteen mutations guarding this path were proving nothing** | found by running the group before trusting it | **FIXED.** `GAP-1147` |

## 11 — The line-level return. `GAP-1144`

**CONFIRMED, and the asymmetry was written down in this very path's own source.** `grep -rn
'ReferralRewards::' app/` returned exactly three reversal call sites and every one keyed on a column
`Order::product_return()` does not write. With comments dropped by `token_get_all()`,
`performProductReturn()` holds `return_status` **zero** times and mentions `delivered_status` only as
its `!= 1` precondition; its final write is a transaction over `product_json`, `return_price`,
`final_price`. Meanwhile `grant()`'s settled-order guard says of `SettledOrderRule` that it *"covers
both readings of 'returned' for free: `delivered_status` in {2, 3} AND `return_price > 0`, the
LINE-level return that leaves `delivered_status` at 1 and is the one that moves the money."* **The
grant covered both readings; the reversal covered one.**

| | before | after |
|---|---|---|
| owning shopper POSTs `api/{slug}/product-return`, 250.00 order, 90.00 line, 10% rule | `return_price` 90.00, `final_price` 160.00, **25.00 still on the balance** | **0.00**, one `REVERSED` row, reason `returned`, `recovered` 25.00 |
| two lines returned | — | still ONE reversal (the trail, not just the balance — the clamp hides a second debit) |
| merchant REJECTS a return (`return_status` 3, and `return_price` IS written) | 25.00 | **25.00** — unchanged, which is the control |
| a later rewrite of `return_price` on that refused row | 25.00 | **25.00** — the transition, not the movement |

**THE OBVIOUS KEY IS THE WRONG ONE AND THIS PATH HAD ALREADY SAID SO IN THE OTHER DIRECTION.**
`order_return_request()` writes `return_price = final_price` on approve **AND** on reject, in ONE
save with `return_status` — measured here from the Eloquent event rather than quoted. So
`wasChanged('return_price')` alone resurrects exactly the defect §3's `return_status` hook was built
to avoid. The new limb refuses a save that also moved `return_status`, which keeps one answer to the
approve/reject question, and keys on the TRANSITION into a return so that a later rewrite of the
column on a refused row moves nothing. `StoreCurrencyConversionService` is the third writer of that
column and has that shape; **measured, it cannot reach the state today** (it selects
`payment_type = 'cod'` at `delivered_status = 0`, and a line return needs `delivered_status == 1`),
so it is named as the shape rather than claimed as live.

## 12 — Nothing reversed the transition out of settled. `GAP-1145`, and `J382`

**CONFIRMED.** `OrderFinancialService` has had BOTH arms all along — `markFinancialAsPaid()` and
`markFinancialAsUnpaid()` — so the merchant's own wallet credit is walked back when an order stops
being paid. §1 moved the referral earn onto that same `payment_status` transition and gave it only
the first arm, and `$already` means a re-`Paid` cannot re-grant: **granted once, never taken back.**
Two requests on `POST order-payment-status` by a `Manage Order` holder or the operator; the abusive
reading is the same two with a referrer account the actor controls, since registration is open,
`customers.email` is unique per store only, and the self-referral check compares the buyer ROW's own
code. **The merged behaviour was already photographed by a green test** —
`ReferralCheckoutPaymentPredicateTest::test_settling_the_order_twice_credits_the_commission_once`
drove `Paid → Pending → Paid` and asserted the balance stayed 25.00, correct for its own purpose and
a record of this gap as if it were the contract. Its assertion is rewritten with the reasoning kept.

**THE COURIER CASE IS NOT RE-RAISED.** The review read this as reachable by the assigned driver and
withdrew it on measurement: `Api\DashboardController::statusChange()` writes `delivered_status` only,
and `updateStatus()` requires `$actor instanceof User` plus `Gate::allows('updateStatus', $order)`.

**WHICH ORIGINAL THE OBSERVER READS WAS MEASURED, NOT REASONED, because two readings give opposite
answers.** `OrderRefundController::recordRefundAction()`'s docblock warns that
`getOriginal('refund_status')` *is the NEW value by the time this runs*, because `save()` →
`finishSave()` → `syncOriginal()`. That is true for a caller reading **after** `save()` returns. An
`updated` observer is not one: `performUpdate()` fires the event **before** `finishSave()`. Asserted
on the real event — both `getRawOriginal()` and `getOriginal()` answer `Paid` inside the observer.
The fix uses `getRawOriginal()` for a second, independent reason: `getOriginal()` runs
`(new static)->setRawAttributes(...)` through the cast and accessor pipeline, and
`OrderObserver::created()` records a `LogicException` thrown from inside its own catch block when
that pipeline fell through to the relationship resolver. The raw bag is `Arr::get`.

**WHAT THE FIX DECIDES IS ESCALATED AS `J382` RATHER THAN DECIDED.** `Paid → Unpaid → Paid` now
reverses once and does not re-grant, so a corrected mis-click costs the referrer their commission
permanently. The other reading — key `$already` on *a grant that has not been reversed* — **was
built and refused, and the reason is the whole point:** `SettledOrderRule` reads `delivered_status`
and `return_price`, a REFUNDED order moves neither, so a refunded order later marked `Paid` would
re-grant a commission on money that had gone back. That is this document's own defect class,
recreated inside the fix for it. The conservative direction is taken for `J380`'s asymmetry — paying
too rarely is correctable, paying too often is money gone.

## 13 — The reversal's own writes. `GAP-1146`

**CONFIRMED as an asymmetry with no named trigger, and closed on that basis.** §8(b) gave `grant()`
a transaction and argued it (*"ALL THREE WRITES OR NONE… the IDEMPOTENCE PREDICATE IS KEYED ON THE
FIRST OF THEM"*). `reverse()` had none — **and its predicate is the LAST write**, the `REVERSED`
trail row, so a throw inside `trail()` (swallowed by `reverseFor()`, which `report()`s and returns
`0.0`) left the debit applied with no record, and the next trigger debited again. There are now
**five** triggers for one order. Both write groups are now one transaction each; the missing-referrer
branch had the same shape and is wrapped too. Every caller is already inside a transaction, so the
boundary is always a savepoint in production and a throw rolls back only the reversal.

## 14 and 15 — the two instrument repairs

**(14) THE REFUND PREMISE WAS SATISFIABLE BY THE WRONG WRITE.**
`test_the_premise_the_refund_controller_writes_the_status_through_the_model` matched
`/\$order_refund->update\(\s*\[/` over the **whole** controller, and there are **two** such writes:
`RefundAmonut()`'s settlement, which the hook needs, and `CancelRefundStatus()`'s. Converting the
settlement alone to a builder update left the premise GREEN with the control silently dead. It is now
two assertions: the model write cut out of `RefundAmonut()` by the shared brace-matching scanner, and
**the ABSENCE of any builder write to `order_refunds.refund_status`** anywhere — reusing the
statement-based, table-keyed detector `ReferralCheckoutPaymentPredicateTest` already validated for
`orders.payment_status`, with its own both-ways case beside it. Mutation 28 drives it: converting the
settlement to `OrderRefund::query()->whereKey(...)->update([...])` is CAUGHT by the premise.

**(15) THE `63` WAS NOT ASSERTED.** `grantReferralRewardIfPaid()`'s docblock said *"a census of every
`payment_status` write under `app/` returns 63 sites"* and nothing checked 63. **AND IT WAS NOT ONE
COPY.** Sweeping it found FIVE live statements of the same unchecked number -- two `app/` docblocks,
two test docblocks and §1 of this document -- which is why `GAP-1147` records it as a figure problem
rather than a sentence. The number is gone from all five and
the CLAIM it was supporting — that no builder write reaches the column — is kept, because that half
*is* asserted, by `test_no_builder_update_writes_the_order_payment_status`.

## The `requestedAmount()` claim, WITHDRAWN A SECOND TIME — `GAP-1143`

The brief this lane worked from described the vendored `request-amount/{id}/{status}` and
`request-amount-cancel/{id}` routes as letting *"any logged-in `web` user write another store's
payout rows"*, and asked for a gap row and a docblock sentence saying the clamp is therefore not a
control. **The first half is wrong and §8(f) had already withdrawn it for the right reason**, which
this lane re-measured rather than taking on either authority: `ModuleRouteManifest` carries
`'GET request-amount/{id}/{status}' => 'store-row:transaction_orders:id'`, enforced by
`ModuleAdministrativeRouteGuard` appended to the `web` group, driven both ways by
`AnonymousAdministrativeModuleRoutesTest` including the route-versus-query-id trap. **A finding can
be re-raised from a withdrawal's own wording, and this is what that looks like from the inside.**

What is real, and was NOT previously recorded: `requestCancel()` takes `{id}` as `req_user_id` and
deletes with **no status predicate**, so a signed-in shopper can destroy the newest
`transaction_orders` row — an APPROVED payout included — of any shopper of their own store. That
reduces `paidOutTo()`, so a later reversal recovers more than the referrer still owes and writes no
shortfall. Within-tenant, Low, host-side fix, recorded as `GAP-1143` with the withdrawal beside it.
`paidOutTo()`'s docblock now names the guard as well as the handlers.

## Instruments added or repaired by the second review

| instrument | what it stops |
|---|---|
| `ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest` | the line-level return going unreversed; a REFUSED return being reversed; a later `return_price` rewrite debiting a referrer; an order that stops being paid keeping its commission; a settled-to-settled move reversing; a cancellation being mislabelled `unpaid` in the only ledger `J310` can be read from; the reversal's debit outliving its record |
| `ReferralReversalReachesTheRefundRoutesTest` (repaired) | the settlement write moving out of `RefundAmonut()`; **any** builder write to `order_refunds.refund_status`, with the detector driven both ways |
| `mutate-j37-referral-rewards.py` (repaired and extended) | 28 mutations, **26 caught / 2 declared survivors / 0 undeclared** — the first run of this group in which every mutation measured something. Six stale anchors, three dead filters and two can-never-disagree cases fixed; see `GAP-1147` |
