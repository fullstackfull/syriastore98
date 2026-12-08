# `J74` / `INV-004` — PREPARED, NOT APPLIED

One draft: make the legacy backorder choice explicit on `products` and `product_variants` rows that
have never carried one.

## What the owner authorised, and what this is

The ruling of 2026-12-02:

> Authorize the reader-side inventory guard in development and test. Overselling must require
> explicit permission. Measure legacy NULL behaviour and prepare a safe migration or compatibility
> policy. Do not silently reinterpret existing production records.

It asks for a migration **or** a compatibility policy. Both were produced, because they answer
different questions and only one of them is authorised to run:

| | where | state |
|---|---|---|
| the compatibility policy | `App\Support\Commerce\BackorderPolicy::permitsOversell()` | **shipped** — reads a row more strictly without rewriting it |
| the measurement | `tests/Feature/Commerce/J74LegacyBackorderNullMeasurementTest` | **shipped** — before/after figures for every stored shape |
| the migration | `0001_draft_make_legacy_backorder_choice_explicit.php.draft` | **not applied to any real database.** EXECUTED in dev/test against a throwaway MariaDB on 2026-12-04 under the owner's residual item 9, which is how the defect in §"What the dev/test execution found" was found |

## Why it is here and not in `database/migrations/`

It rewrites stored merchant choices, which is precisely what *"do not silently reinterpret existing
production records"* governs. A runnable file in the live migration path is one `php artisan migrate`
away from being applied — by a deploy step, by a CI job, by anyone catching up a database — and that
is a decision this lane may not take on the owner's behalf.

It relies on the same two independent properties `_sec13_pending/` and `_gate_f_pending/` rely on:

1. Laravel discovers migrations with a **non-recursive** `glob($path . '/*_*.php')`, and nothing in
   this codebase registers a migration path under `database/migrations/`. No `migrate`,
   `migrate:fresh` or `PackageMigrate` invocation reaches this directory.
2. The file is named `*.php.draft`, so it cannot match `*_*.php` **even if** this directory were
   later registered as a migration path.

`J74LegacyBackorderNullMeasurementTest::test_the_prepared_migration_is_not_runnable` asserts both,
and asserts the draft says `PREPARED, NOT APPLIED` on its face.

## What the dev/test execution found, and why the draft changed

**The sentence that used to stand here — "the behaviour it would change: none" — was FALSE, and it
was the whole basis on which this migration was safe to run.** It was written from reasoning and
held for nine days. The owner's residual item 9 authorised a dev/test backfill; running it is what
disproved it.

`tests/Support/Security/bin/verify-j74-legacy-backorder-backfill-on-mysql.php` drives every stored
shape through both predicates — the shipped reader and the migration — before and after a real
`up()` on a throwaway MariaDB 10.11. On the original draft, **three shapes flipped from PERMIT to
REFUSE**:

| stored value | reader before | the draft wrote | reader after |
|---|---|---|---|
| `' allow'` (leading space) | **permit** | `not_allow` | **refuse** |
| `' notify_customer'` | **permit** | `not_allow` | **refuse** |
| `' allow'` on a variant | **permit** | `not_allow` | **refuse** |

That is the platform **silently reversing a merchant's explicit decision to accept backorders** —
exactly what *"do not silently reinterpret existing production records"* forbids, and the opposite
of a tidy-up.

**Why it was invisible.** The rule was transcribed from PHP into SQL. `BackorderPolicy::recognised()`
trims and compares byte-exactly; `orWhereNotIn('stock_order_status', [...])` is resolved by the
server under the column's collation, which ignores *trailing* spaces on a PAD SPACE collation, never
ignores *leading* ones, and is case-insensitive on a `_ci` column. Two predicates that disagree
about whitespace cannot both be "the set of rows nobody chose". SQLite is byte-exact, so the test
suite could not express the difference, and `TestDatabaseGuard` aborts any PHPUnit run that is not
on SQLite — so no test could have caught this, which is why the harness is a script.

**The engine made it look smaller than it is.** On MariaDB's `utf8mb4_general_ci` (PAD SPACE) the
trailing-space row `'allow '` matched `IN ('allow')` and was spared. Under byte-exact comparison
**five** shapes flip, not three — measured, by mutating the draft to compare in PHP. A NO PAD
collation such as MySQL 8's `utf8mb4_0900_ai_ci` default would therefore flip the trailing-space
rows as well; that specific engine was not available here and the five-shape figure is the
byte-exact measurement, not a MySQL 8 run.

**The fix is not a better SQL predicate.** A cleverer `whereRaw` is still a second copy of the rule:
`TRIM()` strips spaces only, while PHP's `trim()` also strips tabs, newlines, carriage returns, NUL
and vertical tabs, so `"allow\t"` would flip for the same reason one leading space did. `up()` now
resolves each row with `BackorderPolicy::forUpdate(null, $current)` — the shipped public method the
product itself calls when a merchant saves a product. The migration and the reader cannot disagree,
because they are the same predicate rather than two spellings of one. The cost is a chunked walk
instead of one statement, keyed on `id > $lastId` so a concurrent insert cannot make it skip a row.

**With the fix, the claim is true for every shape and the merchant keeps their choice:** `' allow'`
is normalised to `'allow'` rather than overwritten with `not_allow`. 19 checks, 0 failures on
10.11.14-MariaDB. Reverting the fix reddens the harness with the five shapes named above, so the
negative cannot decay.

So the migration is now a tidiness and screen-consistency change, not a correctness one. It can wait
indefinitely without anything being unsafe.

## Preconditions, in order

1. An explicit owner decision to rewrite stored merchant choices. The ruling that authorised the
   reader did not authorise this.
2. The two row counts the draft's docblock gives as `SELECT` statements, taken on the live database.
   **No count is offered here**: this session has no production access, and a count against a
   development fixture would be a number about the fixture.
3. A backup of `products.stock_order_status` and `product_variants.stock_order_status`, because
   `down()` cannot restore them.
4. Read the collation note in the draft: the reader's comparison is byte-exact and case-sensitive
   while MySQL's default collation is not, so a differently-cased word (`Allow`) is refused by the
   reader and would be matched as recognised by a naive `IN (...)`. The draft and the reader agree
   about the rows that matter; the counts should be taken with `COLLATE utf8mb4_bin` to see the true
   scope.

## The two rows it deliberately does not touch

* **`products` with `track_stock = 0`.** Those products do not count units; their availability is
  `stock_status == 'out_of_stock'`, read that way by both of `Cart`'s cart builders, six sites in
  `Api\ApiController` and `StorefrontSeo::availabilityFor()`. Writing `not_allow` there would make the
  reader apply `WHERE product_stock >= ?` to a column they do not maintain, and **every sale of every
  untracked product would stop.** This is the same clause the shipped reader carries, and it is the
  measured reason the obvious one-line fix was wrong.
* **Any row already carrying one of the three recognised words**, in either direction.

`product_variants` has no `track_stock` column at all (measured in
`2024_01_01_104858_create_product_variants_table.php`), so the first exclusion has no analogue there.
That asymmetry is why the draft writes two statements rather than looping over a table list.
