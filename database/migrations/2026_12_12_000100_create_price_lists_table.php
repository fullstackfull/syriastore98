<?php

use App\Support\Database\PriceListSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRICE-002` / `GAP-186` / `GAP-187` — THE FIRST-PARTY PRICE-LIST STRUCTURE.
 * =================================================================================================
 *
 * A per-store, optionally per-customer-group, BASE PRICE for one product. It fills
 * `App\Support\Commerce\DiscountStackPolicy::LAYER_PRICE_LIST` (priority 1 — *"it REPLACES the
 * engine, it does not discount its output"*) as a LAYER of the ONE central engine, consulted by
 * `Product::ProductPrice()` and the `WholesaleLinePrice` quantity-tier seam through
 * `App\Support\Commerce\PriceListReader`. Owner lifted the J18/GAP-346 reservation on 2026-12-12
 * and authorised this vertical.
 *
 * **DEVELOPMENT AND TEST ONLY, prod-inert, following the GATE F / `ORD-008` pattern.** The owner
 * authorised *"additive dev/test schema + migrations"* and NOT production migration execution. This
 * file has not been run against production and may not be without that decision. `PriceListReader`
 * answers "no list" where the table is absent, so production behaviour is unchanged until the owner
 * runs this.
 *
 * `up()` asserts the structure rather than trusting the name ({@see PriceListSchema::assertCompatible()}):
 * `hasTable()` answers "is there something by this name"; a migration needs "is it the table I would
 * have created", and MySQL DDL is not transactional, so an interrupted `migrate` can leave a
 * half-built table a blind early return would record as DONE. `down()` is a DOCUMENTED NO-OP: this
 * table holds a merchant's configured prices, and a reversible-looking `down()` on a pricing table
 * is the loaded gun two GATE F drafts fired (a rollback destroyed 45 real `cost_price` values).
 *
 * TENANCY: `store_id` is denormalised and indexed because `Product` is NOT in
 * `config/tenancy.php`'s `scoped_models` and a `DB::table()` read is seen by no global scope — every
 * `PriceListReader` statement names it. `customer_group_id` is a NULLABLE segment id
 * (`customer_segments.id`, MKT-004): NULL = every customer of the store, a value = that segment.
 * `unit_price` is `decimal(14,4)` (merchant-typed money, not float). No FKs (match
 * `channel_product_rules` / GATE F): a cascade here would delete a merchant's pricing on an
 * unrelated delete.
 *
 * @see \App\Support\Database\PriceListSchema
 * @see \App\Support\Commerce\PriceListReader
 * @see \Tests\Feature\Commerce\Price002FirstPartyPriceListTest
 * @see \Tests\Support\Security\bin\verify-price002-migration-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        PriceListSchema::assertCompatible();

        if (Schema::hasTable('price_lists')) {
            return;
        }

        Schema::create('price_lists', function (Blueprint $table) {
            $table->bigIncrements('id');

            // The tenancy predicate — denormalised, named by every reader statement. See the header.
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('product_id');

            // 0 == "the product itself, not a variant", matching channel_product_rules / warehouse.
            $table->unsignedBigInteger('variant_id')->default(0);

            // NULL == "every customer of this store". A value names a customer_segments.id (MKT-004).
            $table->unsignedBigInteger('customer_group_id')->nullable();

            // A merchant-typed price that REPLACES the base. decimal, not float. See the header.
            $table->decimal('unit_price', 14, 4)->default(0);

            // A merchant switch, and the deterministic tie-break between two matching rows.
            $table->boolean('is_active')->default(true);
            $table->integer('priority')->default(0);

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(
                ['store_id', 'product_id', 'variant_id'],
                'price_lists_store_product_variant_index'
            );
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as `create_order_fulfilment_stages_table` and every GATE
     * F migration. The rows here are a merchant's configured prices; dropping the table on a
     * rollback would silently destroy them. Removing it is a deliberate operator action, not a
     * rollback. Under `RefreshDatabase` the whole database is dropped, not via this `down()`, so a
     * no-op here does not leak a table between tests.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
