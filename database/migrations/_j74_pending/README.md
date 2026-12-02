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
| the migration | `0001_draft_make_legacy_backorder_choice_explicit.php.draft` | **not applied anywhere**, including development |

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

## The behaviour it would change: none

This is the part worth reading before deciding. The shipped reader **already** refuses an oversell on
every row this migration would rewrite, so running it changes no behaviour on the day it runs. What
it changes is the stored record — from *"nobody chose"* to *"the merchant chose to refuse"* — and
that is a statement about a merchant that nothing afterwards can distinguish from one they really
made. Hence `down()` is a documented no-op.

So the migration is a tidiness and screen-consistency change, not a correctness one. It can wait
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
