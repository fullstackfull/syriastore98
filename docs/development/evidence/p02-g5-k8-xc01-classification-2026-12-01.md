# `P02-G5`, `P02-K8`, `P02-XC-01` — classified by execution

**Date:** 2026-12-01 · **Branch:** `wk/store`

All three `Responsible` fields were stale, in the same direction as the five instances before them:
each names a later engineering slice, and in all three cases the engineering is done and the
residual belongs to the owner.

| row | `Responsible` says | measured residual |
|---|---|---|
| `P02-G5` | *"Phase 2.5 or a later preferences slice"* | **owner** — one sentence: a small table, or a statement that a rail is device-scoped |
| `P02-K8` | *"Next merchant-experience slice / Phase 2.5"* | **owner** — two additive API response keys |
| `P02-XC-01` | *"Phase 2.5 / whoever next touches merchant performance"* | **a second harness run** — and the field that decides whether it means anything was missing |

**Each row's own `Next action` was already more accurate than its `Responsible`** — `P02-G5`'s even
begins *"Owner, not engineering"*. The two fields are maintained by different passes and only one of
them gets revised.

---

## 1. `P02-G5` — the engineering half is closed and mutation-proved; the rest is one owner sentence

Driven: `tests/Feature/Merchant/WorkspaceRailPreferenceTest` **13 cases / 39 assertions**, and the
row records mutation **5 of 5 caught** (`mutate-p02g5-workspace-rail.py`).
`App\Services\WorkspacePreferences` keys the rail state by **employee id and store id together**, so
the shared-terminal complaint the `Gap` field still describes is closed.

**What is left is cross-device persistence, and it is the owner's for a reason the row establishes
rather than asserts:** the only owner decision in this area is scoped to favourites by its own
Arabic wording, quoted verbatim in the `merchant_favourite_pages` migration, and reusing that table
is refused on the merits — its `page` column holds a navigation NAME and `FavouritePages` rejects
anything outside the gated navigation. So it is a second small table on the same pattern, or an
explicit statement that a rail is device-scoped. **The row also refutes the usual argument for the
second option by measurement**, which is why it cannot be settled by repeating it.

**Nothing for engineering**, and the row says so. One correction beyond the `Responsible` field:
its `Evidence` cites **`public/js/store-syria-nav.js:29-37`** — a line citation, flagged rather than
re-pointed, for the sweep already under way.

---

## 2. `P02-K8` — two owner decisions, and its "UNASSERTED SERVER PREMISE" is asserted in a blocking gate

The residual is two **additive API response keys** — `order_source` on `/vieworder` (which closes
*two* surfaces, because `vieworder` and `customer/orders` both build rows from
`Order::order_detail()`) and a resolved author name per `notes` row. Both are public API
compatibility, which the standing rules reserve to the owner. The row's own reasoning for rejecting
the client-side workaround is sound and measured: `OrderDetailScreen` is reachable from four places
and only the order list holds `order_source`, so passing it through navigation would show a source
opened one way and none opened another, **for the same order**.

**The one engineering-shaped sentence in the row is stale.** It reads:

> **AND THE CLOSED SURFACE RESTS ON AN UNASSERTED SERVER PREMISE:** `order_source` reaches the client
> only because `OrderList` serialises whole models with no `select()`, while its sibling `Top_orders`
> in the same controller HAS one omitting exactly that column … if it were made every test in BOTH
> repositories would stay green while a merchant's screen changed in production.

**It is asserted, and I drove the exact change the sentence fears rather than reading for it.**
`tests/Contract/ShippedClientResponseKeysContractTest` — the **Contract** suite, a blocking CI job —
holds `test_every_response_key_the_shipped_client_reads_is_still_sent`. Mutation: `OrderList`'s
`Order::where('store_id', …)` given a `select('id', 'product_order_id', 'delivered_status')`:

```
⨯ every response key the shipped client reads is still sent
  `/api/admin/orderlist` no longer sends order_source, which the SHIPPED Flutter admin app
  reads and renders.
  +    0 => 'order_source',
```

1 failed, 3 passed. Restored byte-identical; 4 passed again. So *"every test in BOTH repositories
would stay green"* is **false today** — a required job refuses it by name. That matters for the
owner decision rather than against it: the premise under the **closed** surface is safe, so the two
open keys are the whole of what is owed.

---

## 3. `P02-XC-01` — the residual IS a performance measurement, the instrument runs here, and its result would not be trustworthy

All three clauses of the superseded next action are done and the row's body says so: the harness was
re-run (12 screens, 0 skipped), `README.md` is generated from `baseline.json` by
`render-performance-baseline-readme.cjs` so the two cannot disagree, and the comparison is stated as
a fact rather than a deferral. `tests/Unit/Ci/PerformanceBaselineReadmeIsGeneratedTest` → **4 cases
/ 10 assertions**, re-run today.

**So the residual is the comparison, i.e. a second run.** Asked directly: what instrument, and can
this container run it?

| | |
|---|---|
| instrument | `docs/development/phase-2/tools/measure-performance-baseline.cjs` (Playwright/Chromium), the documented preview fixture (`seed-p2dev.php`, `enable-p2dev-modules.php`), `php artisan serve` on a free port |
| node | **v22.23.5** — the committed baseline records `v22.23.5`, an exact match |
| php | **8.3.6** — matches |
| playwright | **present** (`require('playwright')` resolves) |
| cores | **4** — the baseline records `cpus: 4` |

**So yes, mechanically — and that is the trap.** Measured while writing this: `nproc` **4** against
`/proc/loadavg` **5.43 5.88 6.03**, i.e. the box oversubscribed by about half, with another lane's
suite running. **A run taken then would satisfy every one of the five fields the row's next action
says to check — `debugbarInPage`, `node`, `php`, `cpus`, `method` — and still be dominated by
contention**, because `cpus` counts cores that exist, not cores that are free.

**The row's own history is the proof that this dominates anything the code does here:** dashboard LTR
LCP read **4,224 ms** on 2026-11-01 and **360 ms** on 2026-12-01, and the row was right to refuse to
call that an improvement, attributing it to configuration rather than change.

### What was built, which is the part engineering can produce

**`loadavg` and `loadPerCpu` are now recorded in the harness's `environment` block, and
`loadPerCpu` joins `COMPARABILITY_KEYS`** in the renderer — so the next run states the load it was
taken under and a later comparison can say *"these two runs are not comparable"* with a number.

**Deliberately NOT a refusal threshold.** A load figure above which the harness declines to run
would be a number invented before a measurement, which is the exact thing this requirement
(*"do not invent pass thresholds as existing facts"* is its Phase 03 sibling's wording) exists to
stop. It records; it does not judge.

**And one sentence in the generated README was a typed claim about which fields are present** — it
read *"The 2026-11-01 run recorded none of the last two"*, which silently became a claim about a
different pair the moment a sixth key was added, and never said that **this** run is missing one. It
is now derived from the data file: the committed README correctly reads **"This run does not record
`loadPerCpu`"**, because the committed baseline predates the field.

Mutation-proved, 2 of 2 caught: dropping `loadPerCpu` from the comparability list, and replacing the
derived missing-field computation with a typed empty list. Both reddened
`PerformanceBaselineReadmeIsGeneratedTest`; both restored byte-identical.

### It is NOT the `P03-E-02` shape, and the difference is worth knowing

`P03-E-02` had **targets** written down with two of them failing. `P02-XC-01` has a **baseline** and
**no targets at all** — Phase 02 has never set an LCP, CLS or TTFB target, and the requirement it is
measured against asks only for a measured baseline and a comparison. So the two rows are
complementary rather than the same shape: **Phase 03 now has targets and Phase 02 has none**, and
nothing in this row asks for them. Recorded because *"are there targets nobody noticed are failing"*
is a reasonable worry and the answer here is no, there are no targets.

---

## 4. What was run

```
php artisan test tests/Contract/ShippedClientResponseKeysContractTest.php   -> 4 passed (38 assertions)
  + the OrderList select() mutation                                         -> 1 failed, named the key
  + restored byte-identical                                                 -> 4 passed
php artisan test tests/Unit/Ci/PerformanceBaselineReadmeIsGeneratedTest.php -> 4 passed (10 assertions)
  + 2 mutations on the renderer                                             -> 2 caught
node docs/development/phase-2/tools/render-performance-baseline-readme.cjs --check -> matches
nproc / /proc/loadavg / node -v / require('playwright')                     -> 4 · 5.43 5.88 6.03 · v22.23.5 · present
```

**Two rows are one owner sentence each. One row needed a field nobody had, which is now recorded,
and a second run whose honesty depends on it.**
