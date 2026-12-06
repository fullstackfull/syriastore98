# Autonomous execution decisions — 2026-12-06

Decisions taken under the owner directive of 2026-12-06 §2, which grants autonomous
authority over product behaviour, business-workflow defaults, merchant configuration,
UX, terminology, API additions, dev/test schemas, pricing-rule implementation,
inventory and fulfilment rules, subscription behaviour, reporting definitions and
technical choices, with the tie-break order: Master Plan completeness, customer and
merchant interests, financial correctness, security and tenant isolation, backward
compatibility, maintainability, implementation speed.

**This file records decisions only.** Requirement status lives in
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and nothing here promotes a row.
No decision here is an owner approval, a human acceptance, or a release authorisation.

## Scope limits observed

§2 does not authorise fabricated legal facts, fabricated provider responses,
destructive production changes, bypassing security controls, or impersonating a
human reviewer. §13 keeps production separate: no production access, migration,
destructive backfill or credential rotation, and the database dump associated with
incident #120 is not opened. A recorded owner decision is not overturned here — see
D-10, which was withdrawn for exactly that reason.

## Decisions

| # | Subject | Decision | Basis |
|---|---|---|---|
| D-01 | Coupon scope predicate (F118) | A coupon applies to a product that is **named and not excluded**. The charge path's predicate was inverted and is corrected. | Financial correctness. The storefront preview and the charge disagreed; the charge was wrong. |
| D-02 | Coupon recording (F120) | The three existing money columns are left alone. `applied_discount_amount` is authoritative; `orders.coupon_price` is the line-level component, not a total. | Backward compatibility; no parallel accounting engine. |
| D-03 | Coupon amount divergence | The per-line charge is correct; the preview's `× quantity` is wrong. The preview overstated what the shopper receives. | Financial correctness, resolved toward the figure the shopper is actually charged. |
| D-04 | Reserved stock (INV-002) | Build it. An engineering report deferring a requirement is not an owner deferral. | §8 — do not leave an approved feature permanently unbuilt. |
| D-05 | Do reservations bind? | **Yes**, as a per-store policy. Default decided by holder type: a hold representing a real customer commitment binds; a speculative hold does not. Expiry-on-read, where a hold with no expiry reads as expired, is load-bearing for this decision and must not be weakened. | §2's instruction to prefer configurable policies where merchants legitimately differ. A ledger that never prevents a second sale of the same unit is a reporting feature, not a reservation. |
| D-06 | Operator decision queues (J35) | Build, and wider than the decision package recommended: surface all six record types, not one. Read-and-route only. Both exclusions disclosed on the screen, bilingually. | A queue that hides both KYC populations leaves merchants waiting on the platform invisible. |
| D-07 | Plan-request attribution | Both arms of the accept/refuse path route through the existing central audit trail. Found by measuring a ruling's own premise: `plan_requests` recorded nothing and both arms deleted the row, so a refused request left no trace anywhere. | Security and auditability. The only unattributable operator decision in the product, on the path that assigns a paid plan. |
| D-08 | Platform announcement targeting (J45) | Permitted. Uses the existing pilot-group mechanism — no second audience mechanism. Default is **all**. Audience disclosed bilingually before send. An announcement already sent is **not** retargetable. | §8. The setting governs admission, never retrospect. |
| D-09 | Support request subjects (SUPPORT-002) | Build. Deferral overruled. | §8. |
| D-10 | Flutter gateway editors (P06-07) | **Ruling issued and withdrawn.** The six files do not exist: deleted 2026-12-02 under recorded owner decision J50/I11, *"Payment gateway credential configuration remains web-only."* The row is closed, not unbuilt. | §2 does not overturn a recorded owner decision on a security-sensitive matter. The lane refused correctly and the integrator was ruling from a stale description. |
| D-11 | Focus indicator (J15 / GAP-300) | A **two-tone** focus indicator is authorised across the storefront. The guard that held this open is re-pointed deliberately to assert the two-tone contract, with the authority recorded in the test. | 104 weak-indicator findings. A single ring colour cannot reach 3:1 against three brand colours and a merchant's own configured colour — arithmetic, not taste. |
| D-12 | Two existing 401s | `getCustomerOrdersApi` and `Top_orders` answer **403**, not 401, to an authenticated non-`User` principal. | A 401 forces the shipped Flutter app to log out. This **removes** a 401; it introduces none. The principal passed `custom.auth`, so the refusal is authorization, not authentication. |
| D-13 | Gateway credential blanking | A gateway save must not blank a credential it was not given: absent and empty-string are different inputs. An explicit disable-and-clear may remain, made explicit. Store-wide currency comes out of the gateway write. | Financial correctness. A save carrying an enable flag and no secret silently overwrote live Stripe keys and stopped card payments. |
| D-14 | Subscription state in the admin API | `indexAllPlan` reads the existing authorities rather than recomputing them. No translation layer. | A merchant inside the grace period read `expired` in the app while their store was still selling — a seventh expiry spelling, which GAP-353 exists to prevent. |
| D-15 | `Product` in `scoped_models` (P01-E1) | **Not added.** The scope cannot distinguish a merchant in their own panel from the same merchant browsing a shop they do not own, so it would blank the catalogue silently while buying no confidentiality — an anonymous visitor resolves no tenant and `null_tenant => 'open'`. | Measured, not cautious. Ownership checks stay per-site. |
| D-16 | Order-document token lifetime (ORD-09) | 30 days, in config. HMAC under its **own** secret, never `APP_KEY`. | Bounded by the return window rather than the checkout. `APP_KEY` is in git history, so `Crypt` or a signed route would reproduce the hole the token closes. |
| D-17 | Log retention and level | The unbounded `single` channel is replaced by the rotating `daily` channel that already exists unused, with a stated retention. The effective log level is asserted by driving a warning and proving arrival, not by reading config. | `LOG_LEVEL=error` silences 410 documented warnings while every existing guard stays green, because each only compares documents. |
| D-18 | BOGO on variant products (MKT-003) | Build it. The free unit is the **lowest-priced** qualifying unit; variants are distinct units for qualification; expressed through the existing pricing path in the same column as other line discounts; BOGO resolves before a coupon applies to what remains payable. | §2 (pricing-rule implementation) and §8. Lowest-priced is the least exploitable rule — "first added" is gameable by reordering a cart. No second discount engine. |
| D-19 | What makes a consent record count (MKT-008) | `enforce` mode gates on an **affirmative, timestamped, sourced** consent event for that address in that store, not superseded by a withdrawal. A legacy or imported row with no affirmative event does **not** count. Exclusions must be visible to the merchant with counts and reasons, bilingually. | The marketing lane's own stricter automated-path rule, generalised. A product decision about our own records — **not** a legal determination, and no regulation is named as its basis. Tie-break puts the customer above the merchant and above backward compatibility. |

## Residuals deliberately left, with the reason

| Subject | State | Why |
|---|---|---|
| E1's 148 bare-key sites | Population and growth made visible by census; **not** per-site classified, and the row does not claim they are | A 148-site sweep is the audit expansion §7 forbids while programming is incomplete. The honest row is worth more than a rushed classification. |
| Unique index on `user_coupons` / `order_coupon_details` | Migration deliberately absent; a read-only reconciliation instrument is built instead | Both tables may already hold duplicates from the pre-fix writers, so the migration would fail on a real deployment rather than protect it. Reconciling is a production-data operation and outside what may be authorised here. |
| INP (J160 / P03-E-02) | External dependency | A field metric collected from real users' devices. Nothing here can measure it. |
| Human accessibility review (P03-D-07) | Human dependency | §2 does not authorise impersonating a reviewer. axe automates roughly a third of WCAG. |
| PLT-02 production NULL-store figure | Blocked | Needs operator read access; incident #120 forbids a copy here. |
| Browser, contrast and appearance captures | Held for consolidated verification | §6 — finish the code before executing the suites. |
| GAP-500 / J170 | Remains open as a row | What is in front of the owner there is broader than D-05. D-05 is noted in it; the row is not closed. |

## Engine facts measured today that constrain later work

1. **A row lock with a consistent read behind it is worse than no lock.** Measured on MariaDB 10.11.14, 8 concurrent processes, against a cap configured at 1: unguarded → 5; lock taken then a plain `SELECT COUNT(*)` → **8**; guard with no transaction → 3. InnoDB's default REPEATABLE READ answers a plain read from the snapshot pinned by the transaction's **first consistent read**, so every waiter on the lock wakes carrying a pre-queue snapshot, converting an intermittent overspend into a certain one. The lock belongs on the **counts**, and the snapshot is pinned by whatever the **caller** read first — so "put the lock first" is not the correction. Keep the half-locked version as a permanent control. **Refined by independent review the same day:** the hazard is defeated by making **every read the decision rests on** a locking read, not by reordering. Where the counts are all `lockForUpdate()` reads they see the latest committed version, so a plain first read that pins the snapshot is then harmless. The test to apply: if any count the decision compares against is a plain read inside that transaction, it is the bad shape; if they are all locking reads, it is safe whatever the caller read first. And the **limits** must come from the locked row too — a `Cachable` model can serve a cached threshold against freshly locked counts.
2. **MySQL permits unlimited NULLs in a unique index** (measured 5 of 5). Adding a tenant column to a dedup key whose existing rows carry a NULL tenant stops it deduplicating at all.
3. **MariaDB resolves a `HAVING` field by its bare name against the grouping list, discarding the qualifier**, so a qualified, genuinely-grouped column matches nothing there. `SQLSTATE 1463` under `ONLY_FULL_GROUP_BY`.
4. **Laravel's `'strict' => false` issues `set session sql_mode='NO_ENGINE_SUBSTITUTION'`** — it *removes* whatever the server had. A harness shipping it hides `ONLY_FULL_GROUP_BY` faults rather than needing to.
5. **A lang key added without a declaration reddens a required Unit gate that the adding slice's own suites never run.** Nothing in a slice reads the lang files unless it is about them.
6. **`Carbon::setTestNow()` cannot observe `apply_coupon`'s expiry**, which reads PHP's global `date()`. A time-travelling test reports an enforced expiry as *unenforced* — the dangerous direction.
7. **A minor-unit assertion must be `assertSame(round($x, 2), $x)`, never `$x * 100`**: `0.07 * 100 === 7.000000000000001`, so the obvious form fails against correct behaviour.
8. **A dropped SQLite column does not fail a query over it** — `hasColumn` answers false and `sum()` returns 0 — and a `Cachable` model still answers from the array cache after its table is dropped, until `Cache::flush()`.
9. **A refusal added inside a transaction cannot undo side effects that happened before it in autocommit, and `rollBack()` reads as though it does.** Measured by independent review: a cap guard placed correctly inside an order writer's transaction left stock decremented, the shopper's cart deleted and a 120-second duplicate-submission claim held, because the basket loop ran before `beginTransaction()`. The transaction held no writes at all, so the rollback was correct and undid nothing — 7 of 8 concurrent attempts. Two things made it survivable in review: the method's own convention already had a compensator on every *other* early return after that loop, and the new comment asserted *"nothing of this order exists yet"*, which is true of the order and false of the stock, the cart and the claim. Before writing a refusal, list in the code what has already happened at that point and in which transaction, and say for each whether the refusal gives it back. Related: a duplicate-submission fingerprint that omits the input a shopper would change to recover refuses their retry too.
10. **An exemption list only has to name a file that still holds the thing it exempts.** A census exemption reading *"dead view: no route renders it"* was wrong in both halves — a controller did render it, and the row it cited was about different files — and nothing in the suite could detect it. Verify an exemption's reason, not its target.
11. **The storefront API (`api/{slug}/...`) is called by no shipped client**; the admin app's base is the `api/admin/` group. An integrator premise that the shipped app calls a storefront route was wrong and was corrected by review.
