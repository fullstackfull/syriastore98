# `J8` / `P04-P1-06` / `GAP-288` — the cart product-name snapshot

**Owner ruling, 2026-12-02, verbatim:**

> *"Authorize an appropriate cart product-name snapshot where necessary to identify delisted
> products. Preserve tenant isolation and authoritative checkout validation. **A snapshot is not
> permission to purchase an unavailable product.**"*

---

## 1. The half of `GAP-241` this closes

`GAP-241` / `GAP-281` replaced a checkout 500 with *"drop the stale line and tell the shopper WHICH
product went"*, on both the signed-in and the guest arm. `GAP-288` then recorded, in its own words,
why only half of that could be delivered:

> *"`carts` has no product-name column, so when the stale line is a **deleted product** rather than
> a deleted variant there is nothing left to name it with… **The nameless case is the COMMON one:**
> 'a merchant delisted a product' is precisely the scenario `GAP-241` exists for."*

A deleted **variant** could be named, because the product row survives. A deleted **product** could
not. This is that case.

---

## 2. Scope of the migration — read this before deploying anything

`database/migrations/2026_12_02_000100_add_product_name_snapshot_to_carts_table` adds
`carts.product_name_snapshot` (`VARCHAR(191)`, nullable, no default).

**It is promoted into the normal development and test sequence. PRODUCTION EXECUTION IS NOT
AUTHORISED BY THIS WORK** — the same posture `ORD-008`'s promotion carries, and the application is
built for it:

* `App\Support\Commerce\CartProductSnapshot::available()` asks the LIVE schema, and every writer and
  reader checks it first;
* with the column absent the writers set nothing (the result is spread, not assigned, so no `save()`
  can reference a missing column) and the readers answer `''`;
* so a production shopper gets exactly the nameless message `GAP-281` shipped.

`CartDelistedProductSnapshotTest::test_everything_still_works_with_the_column_absent` **drops the
column and re-drives both arms** rather than asserting that in prose.

`up()` does not trust `hasColumn()`: a column that already exists is checked against the one this
file would create and the migration **throws naming the disagreement** rather than recording itself
as Ran against a structure nobody verified. `down()` is a **documented no-op**, because a snapshot is
unreconstructable by construction — it is a copy of a name that may no longer exist anywhere else,
which is the failure two GATE F drafts produced on 45 `cost_price` values.
`CartSnapshotMigrationPromotionTest` drives `up()` and `down()` directly, including the
nullability refusal and the acceptance of an equivalent `TEXT` column.

**ONE HALF OF THE GUARD IS UNVERIFIED HERE AND THE TEST SAYS SO RATHER THAN ASSERTING IT.** Measured
2026-12-02: `Schema::getColumns()` on SQLite reports the bare string `'varchar'` for
`$table->string($name, 20)` — **no length at all** — so the guard's `(var)?char\((\d+)\)` branch
matches nothing and a short column is accepted. The first version of that case asserted the refusal
and went red, which was the right outcome for the wrong reason: the guard is not broken, the engine
does not report what it needs. The **length branch is MySQL-only and unverified in this container**
and belongs in a `verify-*-on-mysql.php` harness with the next real engine. The nullability branch
does fire here and is asserted. (A second defect in that case was my own: `fail()` sat inside a
`catch (RuntimeException)` broad enough to catch it, so "up() did not throw at all" was reported as
"it threw the wrong message". The exception is captured and judged afterwards now.)

**Residual, stated rather than implied:** no real MySQL was available in this container on
2026-12-02 (no `mysqld`/`mariadbd`/`mysql`/`mysqladmin` on `PATH` or in `/usr/sbin`, no
`/var/lib/mysql`), so the column's real-engine structure is **unverified**. What is verified is the
decision logic, which is engine-independent. A `verify-*-on-mysql.php` harness for it belongs with
the next real engine.

---

## 3. Where it is written, and where it is read

| | |
|---|---|
| written | `Api\ApiController::addtocart()` and `CartController::product_cartlist()` — the two LIVE cart writers, each after its own product resolution |
| read | the stale-line gate in `Api\ApiController::cart_list()` and in `Cart::cart_list_cookie()`, **and only when the product row is gone** |
| decided | `App\Support\Commerce\CartProductSnapshot` — the single place the write rule and the read rule live |

A deleted **variant** of a live product is still named from the **live** row, so the snapshot can
never contradict the catalogue on a line a shopper can see elsewhere. That precedence has its own
case, because the obvious implementation (`$snapshot ?: $liveName`) reads sensibly and is wrong.

---

## 4. Tenant isolation — four halves, each asserted

1. **The write rule is STRICTER than either writer's own admission rule.** The API writer uses a
   hard `store_id` match; the storefront writer refuses only a *provable* mismatch and so accepts a
   product whose own `store_id` is NULL. `CartProductSnapshot::forWrite()` requires **equality**, so
   a store-less product gets **no** snapshot and its stale line keeps the nameless message —
   identical to today's behaviour for that line, so the stricter rule costs nothing.
2. **The column is out of `Cart::$fillable`**, so `Cart::create($array)` cannot set it. That matters
   because of **`GAP-299`**: `Cart::addtocart_cookie()` is a dead writer that takes `product_id`
   from a client cookie with no gate and persists through `Cart::create()`. **This is not built on
   top of it.** If it were revived, a forged cookie would produce a row with no snapshot and the
   shopper would see the nameless message, so the snapshot adds nothing to that attack and reveals
   nothing through it.
3. **`Cart::cookie_to_cart()` is given no snapshot either.** It is dead (no caller measured in
   `app/`, `packages/`, `routes/` or `resources/` — only a comment mention) and it reads
   `product_id` out of a JSON cookie with an unscoped `Product::find()` and no store predicate on
   its own cart lookup. A snapshot written there could name any store's product.
4. **A vendored module writer leaves it NULL**, because none of them knows the column — the NULL
   fallback is asserted as the control in every naming case.

The **live** login merge (`CustomerLoginController`) *reassigns* the guest row rather than inserting
a new one, so the snapshot survives sign-in. Driven, with the reassignment asserted as the premise —
because "the column travels with the row" is true until somebody rewrites the merge as an insert.

---

## 5. "A snapshot is not permission to purchase an unavailable product"

The condition the ruling states in bold, and the one a careless implementation breaks, because
having a name makes a line look complete enough to keep. Asserted:

* the named stale line is still **dropped** from `product_list`;
* it contributes to **no** total — `total_final_price`, `cart_total_qty` and `cart_total_product` all
  exclude it;
* `place_order` writes **no order** for a basket whose only line is delisted;
* the snapshot name never appears as a product name on a priced line;
* and by census, **no pricing or stock decider reads the column or the class**.

---

## 6. Evidence

| | |
|---|---|
| `tests/Feature/Commerce/CartDelistedProductSnapshotTest` | 16 cases / 106 assertions |
| `tests/Feature/Commerce/CartSnapshotMigrationPromotionTest` | `up()`, `down()`, both refusals, idempotence, the equivalent-column acceptance |
| `tests/Support/bin/mutate-j8-cart-name-snapshot.py` | **13 mutations: 12 caught, 1 declared survivor with its equivalence argument** |
| Contract suite | 74 passed — `unavailable_products[].name` keeps its type, so no client contract moves |

**Two of my own tests were wrong and the mutants found them**, which is the argument for running
them: a control character placed PAST the 191-character cut (so the bound removed the thing the
assertion was about), and a census keyed on the column literal alone while every consumer names the
**constant** — the one-spelling defect CLAUDE.md §3 records, in a census written to avoid it.

The declared survivor is the `available()` guard in `nameOn()`: with the column dropped, an undefined
Eloquent attribute resolves to null through `getAttribute()` and a `stdClass` from `DB::table()`
answers the same, so the two behaviours cannot be made to disagree. It is kept as insurance and
because the **writer's** identical guard is load-bearing (that mutation is caught), so a reader
without one would read as an inconsistency.

---

## 7. Disposition

| | |
|---|---|
| a delisted product is named on both arms | **built**, with the nameless control in the same cases |
| tenant isolation | **built**, four halves, mutation-proved |
| authoritative checkout validation unchanged | **asserted**, including `place_order` |
| migration in development and test | **promoted**, absent-safe, guarded, `down()` a no-op |
| **production migration execution** | **NOT authorised by this work** — owner |
| real-engine structure verification | **DONE 2026-12-04 — 18 checks, 0 failures on 10.11.14-MariaDB** (`tests/Support/Security/bin/verify-cart-name-snapshot-migration-on-mysql.php`, on the roster). The *"no MySQL in this container"* basis is **withdrawn**: that `apt-get install` had been run without `apt-get update` first, and a stale index's "Unable to locate package" is indistinguishable from a package that is absent. Measured: the column emits **`varchar(191) NULL`**, length exactly 191, so `CartProductSnapshot::MAX_LENGTH`'s cut is the only thing that shortens a name; the production-shaped re-run (column present, migration row absent) issues no ALTER and the recorded basket name survives it; **and §D executed the GATE F guard's BOTH refusal branches for the first time** — a NOT NULL column of the right width and a 40-character column are each refused, by name, with *"nothing was changed"* — which matters because a guard that has never refused anything is indistinguishable from one that cannot. §E measures why the short-column branch is not theoretical: on production's non-strict engine a 60-character Arabic name written to a 40-character column is **silently cut**, with no error. §F confirms `down()` destroys nothing. |
| human acceptance | absent |

`GAP-288` can be closed on engineering once the production decision is taken; `GAP-241`'s remedy is
no longer half deliverable by construction. No global counter, per-phase figure or traceability
total is moved by this change.
