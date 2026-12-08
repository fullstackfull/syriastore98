# Backend contract requests — questions one lane must have another lane measure

A queue, not a design document. Each row is a question a backend lane cannot answer by reading the
backend, because the answer lives in a **client**: the shipped Flutter admin app
(`/home/user/StoreSyria_app98`), the Lynomia chat surface, or the storefront themes. The rule this
file exists to serve is the one in `CLAUDE.md`: *measure the client before changing a value a client
decodes*, and the standing constraint on every answer below is the same pair —

- **no response key is removed or renamed**, because the shipped app decodes the payload and an
  absent key is a null at the call site, not an error the client reports; and
- **no path gains a 401**, because the shipped app forces a logout on any 401
  (`ApiResponser::error()` answers HTTP **200** with `{status: 0}`, so a refusal and an acceptance
  are the same status — which is exactly why a key's MEANING cannot be probed from the status code).

Opened 2026-12-06 by the fulfilment lane (`P04-P2-03`). **Open rows: none.** `CR-01` was ruled the
same day it was raised, and its closure records the general point: a row here can be settled by what
is NOT known about a client, provided the decision does not depend on it. A row is answered by the lane that owns the
client, in place, with the evidence it measured; the asking lane then implements whichever candidate
the answer selects, or escalates if the answer selects neither.

---

## CR-01 — CLOSED 2026-12-06 by owner ruling `D-28`, candidate (B) — `coupon_discount_amount` on `POST api/{slug}/apply-coupon`

> **RULING (`D-28`), verbatim:** *"add `coupon_applied_amount` carrying the money. Do not change what
> `coupon_discount_amount` returns."*
>
> **Why the client measurement did not have to be completed, which is the part worth carrying.** The
> asking lane measured that the shipped admin app reads neither key (both zero in its `lib/`), but
> the storefront themes and the Lynomia chat surface are separate clients and were **not** measured
> — so candidate (A) *"would silently re-price every client that reads that key today and we would
> learn which ones from a merchant."* **No money is wrong on the wire; only the NAME is**, so
> backward compatibility decides it without the remaining measurement. A row can therefore be
> settled by what is NOT known about a client, provided the decision does not depend on it.
>
> **IMPLEMENTED in the same change, in full** (`D-28` is not a conservative no-op): the money is
> published as `coupon_applied_amount`, at the top level and inside the `coupon_info` a client
> round-trips to `order-save`, derived once from `$coupon_array['amount']` immediately before
> `apply_coupon()`'s single return rather than copied onto each of the six arms — the same rule that
> `P4-F118`'s three copies with two signs and `P4-F152`'s four copies with three missing guards were
> fixed under. The payload's docblock now states, where a reader meets the key, that
> `coupon_discount_amount` is the configured **RATE** for `percentage` while
> `order_coupon_details.coupon_discount_amount`, the column of the same name, holds **money**.
> Pinned by `PreviewAndChargeAgreePerCouponTypeTest::test_the_preview_publishes_the_rate_and_the_money_in_one_response_for_a_percentage_coupon`,
> which asserts 10.00 against 22.00 on one basket and that **the two keys are different numbers**, so
> they cannot be "simplified" into one. Mutation-proved both ways: wiring the new key to the
> configured value fails with *"10.0 is identical to 22.0"*, and removing the keys fails with
> *"`coupon_applied_amount` is missing"*. No key removed, no key renamed, no status code moved.
>
> **What is still unmeasured, recorded rather than closed with the row:** whether any storefront
> theme or the Lynomia surface reads `coupon_discount_amount` today. If one does, it is reading a
> rate as money for every `percentage` coupon and `coupon_applied_amount` is the key it should move
> to. That is a display defect in a client, not a contract question about this payload, and it does
> not block anything here.

### The original question, kept because it is the evidence the ruling rests on

**Asked by:** fulfilment lane, from finding `P4-F150` in
`docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md`. **Owner ruling of 2026-12-06:** *"measure
the client before changing the value … do not change it blind … If it renders money, the value
becomes the component … If it renders a rate, the key keeps its value and the component arrives
under an unambiguous new name."*

### The defect, measured

One `apply-coupon` response carries **two different numbers for one discount**. On the standing
basket (two 100.00 lines, 10% tax exclusive, 220.00 pre-coupon) with a **10% coupon**:

| key | value | what it is |
|---|---|---|
| `data.amount` | **22.00** | money, and it agrees with the charge (`cart-list`'s `total_coupon_price`) |
| `data.coupon_discount_amount` | **10.00** | the configured **percent**, straight from `coupons.discount_amount` |

Both are true to their own source: `Api\ApiController::apply_coupon()` assigns
`coupon_discount_amount` from the coupon row on its non-fixed arm, and `amount` after the percentage
has been resolved to money. On a `flat` or `fixed product discount` coupon the two coincide, so the
divergence is invisible on two of the three types the product supports.

### What the backend already knows, so the client lane does not re-measure it

1. **The name is used for MONEY one layer down.** `order_coupon_details` has **both** columns:
   `coupon_discount_number` is the coupon's CONFIGURED value (a rate for `percentage`) and
   `coupon_discount_amount` is the money — stated in
   `database/migrations/2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details.php`
   and relied on by `App\Support\Commerce\PrintedCouponFigures`, which exists because printing the
   wrong one of those two produced *"-22%"* for a 10% coupon. So the payload key and the
   identically-named column currently disagree about what the name means.
2. **The posted-back copy is already inert for the charge.** A client echoes the key inside
   `coupon_info`, and `AppliedCouponDiscount` explains why the figure written to the order **cannot**
   be the posted one (`P01-SEC-14` D1: the server writes its own verdict). So changing the published
   value cannot move money, and leaving it cannot corrupt an order total.
3. **The shipped ADMIN app is not a consumer — measured, both halves.** In
   `/home/user/StoreSyria_app98/lib`, `coupon_discount_amount` occurs **zero** times and
   `apply-coupon`/`applyCoupon` occurs **zero** times; `lib/config/repository/coupon_repository.dart`
   only CRUDs coupons against `api/admin`. That is consistent with `CLAUDE.md`'s note that the
   storefront API `api/{slug}/…` has no first-party client — **but it does not settle the row**,
   because the storefront themes and the Lynomia chat surface are separate clients and a 0 in one
   repository is not a 0 in all of them.

### What the answering lane must report

- Every client read of `data.coupon_discount_amount` or `coupon_info.coupon_discount_amount` — file
  and symbol, not a line number.
- For each, whether the value reaches a currency formatter, a `%` suffix, or neither (stored and
  posted back only).
- Whether any client reads `data.amount` today. If a client renders `coupon_discount_amount` and
  ignores `amount`, every percentage coupon in that surface is showing the shopper a percent where
  it means to show money, and the row is a live display defect rather than a tidy-up.

### The two candidate fixes, both of which keep every key

**(A) `coupon_discount_amount` becomes the money** — one expression in `apply_coupon()`'s non-fixed
arm, assigning the resolved figure instead of `$coupon->discount_amount`, so the key agrees with
`data.amount`, with the column of the same name, and with the charge. The configured rate then
arrives under a new key (`coupon_discount_number`, matching the column that already means that) so
nothing that needs the rate loses it. Cost: a client that renders this value with a `%` suffix would
print *"-22%"* for a 10% coupon — the exact defect `PrintedCouponFigures` was written to stop, which
is why (A) is not safe to pick without the measurement.

**(B) `coupon_discount_amount` keeps the configured value** and the money arrives under an
unambiguous new key (`coupon_applied_amount`), with the ambiguity recorded in the payload's docblock
and in the register rather than removed. Cost: the payload keeps a money-named field holding a rate,
and the name continues to contradict the column.

Neither candidate removes or renames a key, and neither touches a status code, so neither can
introduce a 401 on a path the app calls.
