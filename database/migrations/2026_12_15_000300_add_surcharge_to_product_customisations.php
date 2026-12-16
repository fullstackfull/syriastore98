<?php

use App\Support\Database\ProductCustomisationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRICE-003` / `PRD-004` — WHAT A CUSTOMISATION COSTS, AND WHAT IT COST.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * The CHOICE half shipped on 2026-12-05 (`2026_12_05_000200_create_product_customisation_tables`).
 * This is the PRICE half, and the shape is the one THAT MIGRATION'S OWN HEADER PRESCRIBED rather
 * than a new design:
 *
 *     "1. The offer. A per-OPTION surcharge is a third key inside the existing `options` JSON
 *         (`{value, label}` -> `{value, label, surcharge}`): no migration at all. A per-FIELD
 *         surcharge that does not vary by option is one nullable decimal column on
 *         `product_customisations`.
 *      2. The record. One nullable decimal column on `product_customisation_values`, written by
 *         the same code that already writes `label_snapshot` and `type_snapshot` beside it."
 *
 * Both columns are created here. The per-option key needs no migration and is normalised by
 * {@see \App\Support\Catalogue\CustomisationFieldType::cleanOptions()}, which OMITS it when it is
 * absent or zero so every option list written before today serialises byte-identically.
 *
 * **THE TWO PRESCRIPTIONS DISAGREED ON THE KEY'S NAME AND THIS IS THE CORRECTION.** The migration
 * header says `surcharge`; `ProductCustomisationController`'s docblock said `price`. `surcharge` is
 * the word used, in the column and in the JSON key, for a reason beyond consistency: `price` is
 * what a line COSTS and this is what is ADDED to it, and the one thing this feature must never
 * become is a second answer to "what does this line cost".
 *
 * -------------------------------------------------------------------------------------------------
 * NULL MEANS "NOTHING EXTRA", WHICH IS WHY NO CONFIGURED PRODUCT CHANGES PRICE
 * -------------------------------------------------------------------------------------------------
 *
 * Every field a merchant declared before this migration keeps `surcharge IS NULL`, every option
 * keeps no `surcharge` key, and {@see \App\Support\Catalogue\CustomisationSurcharge} answers
 * `'0.00'` for both — so a basket containing a personalised line charges exactly what it charged
 * yesterday. `PersonalisedPurchaseJourneyTest::test_a_field_with_no_surcharge_prices_exactly_as_before`
 * is what proves that rather than this sentence -- on the journey test rather than in a class of
 * its own, because the money and the choice are one journey and that file already drives it end
 * to end. `CitedTestMethodsExistTest` refused the name this line carried first, which is the
 * convention working: a citation is checked, so an invented one cannot ship.
 *
 * -------------------------------------------------------------------------------------------------
 * `decimal(15,2)` AND NOT `float`, ON A TABLE WHOSE NEIGHBOURS ARE FLOATS
 * -------------------------------------------------------------------------------------------------
 *
 * `products.price` and `products.sale_price` are `$table->float()`, which MySQL emits as `double`.
 * This column is not: a surcharge is an amount a merchant TYPES, `decimal(15,2)` is the convention
 * 30 other money columns in `app/Support/Database/` already follow, and the arithmetic that adds it
 * to a line runs in PHP against values the storefront formats with `currency_format_with_sym()`.
 * Two places, not three: the scale is declared here and read nowhere else.
 *
 * -------------------------------------------------------------------------------------------------
 * `product_customisation_values.surcharge` IS THE SNAPSHOT, AND IT IS THE ARITHMETIC'S ONLY INPUT
 * -------------------------------------------------------------------------------------------------
 *
 * The answer row already snapshots `label_snapshot` and `type_snapshot` so that renaming a field
 * does not rewrite a past receipt. The surcharge is the THIRD snapshot and is written by the same
 * method (`ProductCustomisations::put()`), resolved from the live offer at the moment the shopper
 * answers.
 *
 * THE BASKET THEN READS THE ROW AND NEVER THE OFFER. That is a deliberate choice with a measurable
 * consequence in both directions, so it is stated rather than implied:
 *
 *   * WHAT IT BUYS: the amount shown to the shopper and the amount charged are THE SAME NUMBER, by
 *     construction, because there is only one number. A basket cannot display one surcharge and
 *     bill another, which is the shape of defect this repository has produced on a money path more
 *     than once (`PRICE-007`'s recorded columns, `GAP-1417`'s `coupon_price`).
 *   * WHAT IT COSTS: a merchant who raises an engraving from 5.00 to 10.00 does not re-price an
 *     open basket. The shopper pays what they were quoted when they answered. That is the correct
 *     side to err on for a quoted extra, it is what `carts.product_name_snapshot` already does for
 *     the product's own name, and re-answering the line picks the new amount up.
 *
 * The BASE price is still read live on every basket read, by `Product::ProductPrice()`, exactly as
 * before. This migration changes nothing about it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GUARD HAD TO LEARN TWO SHAPES, AND REFUSING TO TEACH IT WAS NOT AN OPTION
 * -------------------------------------------------------------------------------------------------
 *
 * {@see ProductCustomisationSchema} carried ONE measured `SHOW CREATE TABLE` per table and its own
 * header said it would REFUSE a migration that added a price column without re-measuring. It does,
 * and that is the outcome that was wanted. The heredocs are re-measured on MariaDB 10.11.14 by
 * `tests/Support/Security/bin/verify-price003-surcharge-on-mysql.php`, and the guard now accepts
 * EITHER shape — with the column and without it — for the reason the price-list guard needed the
 * same thing hours earlier: the CREATE migration calls `assertCompatible()` before its own
 * `hasTable()` early return, so a single forward-only template would make the create migration
 * throw on a database that holds the pre-surcharge tables and has not recorded it.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Re-assert BEFORE altering, for `GateFSchemaGuard`'s reason: the live table must be the
         * one this repository's migrations create, or an `ALTER` lands on something else. The
         * guard accepts the pre-surcharge shape as well as the post-surcharge one, so this passes
         * whether or not the columns below have already been added.
         */
        ProductCustomisationSchema::assertCompatible();

        if (Schema::hasTable('product_customisations')
            && ! Schema::hasColumn('product_customisations', 'surcharge')
        ) {
            Schema::table('product_customisations', function (Blueprint $table) {
                /*
                 * THE OFFER, for a field whose cost does not vary by option — an engraving, a gift
                 * message, an uploaded print. NULL is "nothing extra". A `select` or `colour` field
                 * whose options cost different amounts carries them in the `options` JSON instead,
                 * and `CustomisationSurcharge` resolves the per-option amount FIRST so a field can
                 * carry both: a base charge for the field, overridden by a priced option.
                 */
                $table->decimal('surcharge', 15, 2)->nullable()->after('max_length');
            });
        }

        if (Schema::hasTable('product_customisation_values')
            && ! Schema::hasColumn('product_customisation_values', 'surcharge')
        ) {
            Schema::table('product_customisation_values', function (Blueprint $table) {
                /*
                 * THE RECORD, and the arithmetic's only input. Written beside `label_snapshot` and
                 * `type_snapshot` by `ProductCustomisations::put()`, per UNIT: the basket multiplies
                 * by the line's quantity, so one column answers a line of any size.
                 */
                $table->decimal('surcharge', 15, 2)->nullable()->after('type_snapshot');
            });
        }

        /* No index. The surcharge is read off rows a `(store_id, cart_id)` lookup has already
           narrowed to one basket line; it is never a search key. Same argument as `market_id`. */
    }

    /**
     * A DOCUMENTED NO-OP, and here the reason is sharper than "data loss".
     *
     * `product_customisation_values.surcharge` is WHAT A SHOPPER WAS CHARGED for the name engraved
     * on a gift they have already paid for. Dropping it would not error: every historical order
     * would silently re-read as having cost nothing extra, and a merchant reconciling a month of
     * takings would find the difference and have nothing to reconcile it against.
     *
     * Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
     * `cost_price` values. Removing these columns is a deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
