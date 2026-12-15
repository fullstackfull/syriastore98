<?php

use App\Support\Database\StoreMarketSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRICE-002` — THE MARKETS A STORE SELLS INTO, which is the requirement's fourth axis.
 *
 * «قوائم أسعار للجملة والشرائح والأسواق والقنوات» — *price lists for wholesale, tiers, markets and
 * channels*. The first three landed on 2026-12-12; this is the fourth, and it is a table rather
 * than a column because a market has to be NAMED before a price can be set per market: a merchant
 * types "Gulf" once and then picks it, instead of retyping a magic string on every price row.
 * =================================================================================================
 *
 * WHAT A MARKET IS HERE, DECIDED AND RECORDED RATHER THAN ASSUMED. `GAP-186` left one sentence for
 * the owner: *"is a market a shopper's chosen region, their delivery country, or a separate
 * storefront?"* It is **a region the shopper chooses**, and the other two were refused by rules
 * already on record rather than by preference:
 *
 *   - A DELIVERY COUNTRY cannot be it. `J18` says *"the same basket must produce the same financial
 *     result across every supported checkout and payment path"*, and the catalogue page has no
 *     delivery address — the shopper would read one price and be charged another, and editing the
 *     address at checkout would silently re-price the basket.
 *   - A SEPARATE STOREFRONT cannot be it yet. It is already expressible (`price_lists` is keyed on
 *     `store_id`), but it prices a DIFFERENT product row per market, and there is no cross-store
 *     catalogue to keep them one product — `CHAN-001`'s central catalogue is recorded as nothing
 *     built.
 *
 * A chosen region satisfies `J18` BY CONSTRUCTION, because one server-side resolver
 * ({@see \App\Support\Commerce\ShopperMarket::current()}) answers the same thing on the catalogue
 * page and at checkout. That is the property `Price002MarketAxisTest` asserts, and it is the whole
 * reason this shape was chosen over the obvious one.
 *
 * ONE CURRENCY, STILL. `PRICE-002`'s row asks a second question — *"a price per country under one
 * currency, or multi-currency pricing"* — and answers that multi-currency *"is a different
 * programme and touches every money column"*. So a market selects WHICH RATE APPLIES inside the
 * store's single configured currency. No money column changes meaning, and `StoreCurrencyChange`
 * remains the only thing that moves a store's currency.
 *
 * ADDITIVE, AND THE SIBLING MIGRATION IS WHERE THAT MATTERS: a `price_lists.market_id` of NULL
 * means *every market*, so every row a merchant has already stored prices exactly as it did before
 * this feature existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        StoreMarketSchema::assertCompatible();

        if (Schema::hasTable('store_markets')) {
            return;
        }

        Schema::create('store_markets', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedBigInteger('store_id');

            /* The merchant's own words. Shown to the shopper in the market switcher, so it is their
               label and not a code this system invents. */
            $table->string('name', 120);

            /* A stable short handle for the same market, so a future import/export or a channel feed
               can name a market without depending on a display string a merchant may retitle. */
            $table->string('code', 40);

            /* The market a shopper is priced in before they choose anything -- a guest included.
               Exactly one row per store may carry it; `MarketDirectory` enforces that, because a
               partial unique index is not portable across the engines this project supports. */
            $table->boolean('is_default')->default(false);

            $table->boolean('is_active')->default(true);

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['store_id', 'code'], 'store_markets_store_code_unique');
            $table->index(['store_id', 'is_active'], 'store_markets_store_active_index');
        });
    }

    /**
     * A DOCUMENTED NO-OP, for the reason every `GateF` migration's `down()` is one: two drafts in
     * this repository dropped a column *because* it existed and a rollback destroyed 45 `cost_price`
     * values. A market a merchant has configured is a pricing decision, and dropping the table would
     * silently return every market-specific price row to the store-wide rate.
     */
    public function down(): void
    {
    }
};
