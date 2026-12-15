<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRICE-002` — THE MARKET DIMENSION ON THE PRICE LIST ITSELF.
 *
 * `NULL` MEANS *EVERY MARKET*, AND THAT IS THE WHOLE SAFETY ARGUMENT. Every row a merchant stored
 * before this migration keeps `market_id IS NULL` and therefore keeps applying everywhere, so no
 * configured price changes what it charges. `GAP-186` put it in those words -- *"a nullable market
 * column on `price_lists`, NULL meaning every market, so every stored row prices exactly as it does
 * today"* -- and
 * `Price002MarketAxisTest::test_an_existing_store_wide_row_prices_exactly_as_before_the_market_axis`
 * is what proves it rather than this sentence.
 * =================================================================================================
 *
 * NO FOREIGN KEY, DELIBERATELY, and the reason is this table's own history rather than taste.
 * `price_lists.customer_group_id` carries none either: a hard FK would make deleting a market fail
 * instead of falling back, and the fallback is the behaviour that protects a merchant -- a price row
 * whose market has gone resolves to no market and is simply not matched, rather than blocking the
 * delete or cascading a price away. `MarketDirectory::delete()` clears the reference explicitly so
 * the rows return to the store-wide rate, which is a decision made in code where it can be read and
 * tested, not one hidden in a constraint.
 *
 * THE INDEX IS EXTENDED, NOT REPLACED. `price_lists_store_product_variant_index` stays exactly as it
 * is -- the reader's lookup still filters on those three columns first and resolves specificity in
 * PHP, so the existing index is still the one that serves it. The market is a tie-break inside an
 * already-narrow row set, not a new search key, so a second index would cost writes and buy nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('price_lists')) {
            return;
        }

        if (Schema::hasColumn('price_lists', 'market_id')) {
            return;
        }

        Schema::table('price_lists', function (Blueprint $table) {
            $table->unsignedBigInteger('market_id')->nullable()->after('customer_group_id');
        });
    }

    /**
     * A DOCUMENTED NO-OP. Dropping this column would return every market-specific price row to the
     * store-wide rate silently -- it would not error, it would just quietly change what those lines
     * charge, which is the exact failure the `cost_price` rollback in this repository's history
     * produced.
     */
    public function down(): void
    {
    }
};
