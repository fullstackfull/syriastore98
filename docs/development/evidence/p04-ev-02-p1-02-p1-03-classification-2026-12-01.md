# `P04-EV-02`, `P04-P1-02`, `P04-P1-03` — the maintained set tested, and the shared blocker closed

**Date:** 2026-12-01 · **Branch:** `wk/store` · None of the four contested money files edited.

## 0. Your hypothesis, answered on 3 of 3: the gate guards the discharge sentence and nothing else

All three rows are in the fourteen-row maintained set. **Their `Next action` fields are accurate.
Their `Gap` fields are all three stale.**

| row | `Next action` | `Gap` |
|---|---|---|
| `P04-EV-02` | *"None for §2.1 and §2.2…"* — **accurate** | *"No reproducible browser/integration evidence set; the §2.1 and §2.2 measurements cannot be re-run"* — **false** |
| `P04-P1-02` | *"None for the harness or the capture…"* — **accurate** | *"The bilingual cart/checkout harness, which is half of P4-1's stated acceptance"* — **false** |
| `P04-P1-03` | *"Promote this row with the rest of P4-1…"* — **accurate** | *"Guest basket identity, removal no-op and login-merge duplication are all untouched"* — **false**, and its own `Next action` says so two lines below (*"`P4-F004`/`P4-F005`/`P4-F011` … are closed and named above"*) |

Measured, not read: `docs/development/phase-4/evidence/journey-2026-12-01/` holds **6** files (5
captures + `run.txt`); `tests/Feature/Commerce/BilingualCartCheckoutHarnessTest` exists and runs
**54 passed / 507 assertions**.

**So the careful pass was scoped to the field the gate reads.** That is the mechanism behind the rule
from the last assignment: not "whichever field someone happens to open", but **whichever field
something forces them to open** — `DischargedNextActionsStayDischargedTest` reads the final `Next
action` bullet, so that bullet is maintained across fourteen rows and the `Gap` beside it is not.
A maintained set is maintained *in the dimension its gate measures*, which is a narrower and more
useful claim than "these fourteen are reliable".

**Each of the three is one `Gap` sentence away from being a clean row**, and none of them needs
engineering to get there.

---

## 1. The clustering hypothesis: a THIRD answer, not either of the two

The cheap story is "one defect wearing three numbers". The commerce lane's counter-example was
"three distinct causes sharing one handler, where one fix would have closed none of the others".
**These three are neither.**

**All three defer their promotion to the same sentence, in `P04-P1-04`:**

> The original fixture observation (a store with one variant product) is unchanged, so variant
> SELECTION is still not exercised end to end by a driven journey.

`P04-EV-02` routes its residual there; `P04-P1-02` says *"Promote this row only on the rest of P4-1 —
see `P04-P1-03` … and `P04-P1-04`'s note that variant SELECTION is still not exercised"*;
`P04-P1-03` says the same. So the shape is **three separately-discharged rows sharing ONE residual**
— the mirror image of the commerce lane's cluster. **One fix promotes all three, where one of theirs
would have closed none.**

**And the chain is already dispositioned rather than defective:** `P04-P1-04` is `VERIFIED
COMPLETE`, so three rows naming it as outstanding would normally be the `P04-P8-02` failure of
routing work into a closed row — but all three pairs are **declared** in
`RowsDoNotNameCompletedRequirementsTest` with the reason *"cites a residual that row's own Gap still
records"*, and the census is green. They cite a residual, not an open row. **Negative confirmed, and
the declaration was made on an earlier assignment rather than invented now.**

---

## 2. The shared residual's own condition was already met, and nobody had noticed

`P04-P1-04`'s `Next action`: *"Exercise variant selection in the P4-1 harness **when it is built**."*

**The harness is built** — `BilingualCartCheckoutHarnessTest`, 54 cases / 507 assertions. So the
condition on that sentence has been satisfied for as long as the harness has existed, and the
residual blocking three rows was reachable the whole time.

### 2.1 What the existing coverage does and does not prove

The harness drives the **refusal**: a `variant_product = 1` row added with `variant_id = 0` answers
`Please Select a variant in a product.` in the page's own language. **That proves the door refuses an
unchosen variant. It cannot tell "selection works" from "selection is impossible"** — a journey that
only ever refuses is satisfied by a product in which no variant can ever be bought.

### 2.2 So the discriminating question is WHICH variant's stock moves

`tests/Feature/Commerce/VariantSelectionJourneyTest` — **2 cases, 14 assertions**, green. Two
variants with **different** stock (7 and 3), one chosen, quantity 2, driven over HTTP through the
real storefront:

```
POST {slug}/product_cart   variant_id = the chosen variant     -> status 1, `cart` cookie minted
  basket line asserted to carry THAT variant_id                   (or the journey is a parent sale)
GET  {slug}/checkout                                            -> 200
POST {slug}/process-order  payment_type=cod                     -> LANDED PATH /order-complete
```

then the three assertions that make it evidence rather than an order-exists check:

| assertion | what it refuses |
|---|---|
| chosen variant 7 → **5** | a writer that reaches no variant at all |
| other variant still **3** | a writer that decrements every variant of the product |
| parent `product_stock` still **99** | a writer that takes a variant sale out of the parent, double-counting the goods |

**Mutation-proved 2 of 2 against `ProductStockService`** (not a barred file; the four money files are
driven over HTTP and never edited):

- `whereKey($variant->id)` → `where('product_id', …)` — i.e. decrement every variant —
  **CAUGHT**, by *"the OTHER variant's stock moved, so … a shopper buying Indigo consumed Saffron."*
- the decrement replaced by `$affected = 1` — **CAUGHT**, by *"the CHOSEN variant's stock did not
  fall by the quantity ordered."*

`ProductStockService.php` restored **byte-identical**; green again. A premise case also keeps the
refusal arm asserted, so the success case cannot pass against a door that accepts anything.

### 2.3 THE FIXTURE FACT THAT IS PROBABLY WHY NO SUCH JOURNEY EXISTED

The first run was **refused**, with the handler's own words:
`{"status":0,…"Product variant is not available."}`.

`ProductController` explodes `product_variants.variation_option` on commas and asks two questions of
the result: `in_array('enabled', …)` decides whether the variant may be sold **at all**, and
`in_array('manage_stock', …)` decides whose `stock_order_status` governs — the variant's own when
present, the parent's otherwise. **A NULL `variation_option` therefore makes a variant permanently
unavailable rather than merely unconfigured.**

So a variant journey written the obvious way — create a `ProductVariant` with stock and a price —
**is refused, and reads as a product defect rather than a missing fixture column.** That is a
plausible reason this residual survived every attempt: the first thing anyone writing it sees is a
refusal that looks like a bug. Recorded in the fixture itself, with the measurement.

---

## 3. What was run

```
BilingualCartCheckoutHarnessTest + RowsDoNotNameCompletedRequirementsTest -> 54 passed (507 assertions)
VariantSelectionJourneyTest (new)                                         ->  2 passed (14 assertions)
  + 2 mutations on ProductStockService                                    -> 2 caught, restored byte-identical
ls docs/development/phase-4/evidence/journey-2026-12-01/                  -> 6 files
```

**For the three rows: no engineering residual of their own, one shared residual now closed, and
three `Gap` sentences to correct.** `P04-P1-04` is `VERIFIED COMPLETE` already, so its `Gap`
sentence about unexercised variant selection is the one that should now name this journey — and once
it does, the three rows' deferral has nothing left to point at.
