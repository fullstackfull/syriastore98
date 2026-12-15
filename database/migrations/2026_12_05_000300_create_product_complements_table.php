<?php

use App\Support\Database\ProductComplementSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-005` — COMPLEMENTARY PRODUCTS («منتجات مكملة»), THE HALF OF THAT DECISION NOBODY OWNED.
 * =================================================================================================
 *
 * The decision, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md`
 * §04-A and `DECISION-ID-REGISTER.md`:
 *
 *     PRD-005  «باقات ثابتة ومرنة ومنتجات مكملة.»
 *              Fixed and flexible bundles, AND COMPLEMENTARY PRODUCTS.
 *
 * Three nouns, three dispositions, and only the third was unclaimed when this was written:
 *
 *   FIXED BUNDLES      `packages/workdo/BundleProduct` exists; its two cross-tenant defects were
 *                      closed host-side on 2026-12-02 and 2026-12-03.
 *   FLEXIBLE BUNDLES   RESERVED TO THE OWNER. `bundle_products` carries no per-member quantity and
 *                      no price, and what "flexible" means and how a bundle is priced are owner
 *                      decisions (`PRICE-003`). NOTHING HERE TOUCHES EITHER.
 *   COMPLEMENTARY      the matrix row says, in terms, *"Complementary products were not located."*
 *                      It is assigned to no owner decision and to no other workstream. This table
 *                      is it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE BEFORE, MEASURED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 *
 * A census of `app/`, `resources/views/`, `database/migrations/` for `complementary`, `cross_sell`,
 * `crossSell`, `upsell`, `up_sell`, `related_product` and `relatedProduct` returns **no product
 * surface at all** — the four host hits are a marketing route inventory, a support-access gate, the
 * bundle member guard and a documentation aside, none of them a catalogue relationship.
 *
 * **THE ONE "GOES TOGETHER" SURFACE THAT EXISTS GIVES THE MERCHANT NO SAY, AND THAT IS THE GAP.**
 * `packages/workdo/FrequentlyProduct`'s view composer renders a *"Frequently bought together"* strip
 * on the product page whose members are
 *
 *     Product::where('category_id', $product->category_id)->where('id','!=',$product->id)
 *            ->where('store_id',$store->id)->where('variant_product',0)->inRandomOrder()->limit($limit)
 *
 * — the same category, in RANDOM order, re-rolled on every page view. The only merchant control is
 * `frequently_product_limit`, a COUNT. So the heading asserts a relationship between the products
 * that nothing in the system records, and a merchant who sells phone cases cannot say that THIS
 * case goes with THAT phone. `منتجات مكملة` is a statement a merchant makes; this table is where it
 * is kept. The vendored strip is NOT removed, disabled or edited — `packages/workdo/` is vendored
 * and a merchant who likes it keeps it.
 *
 * -------------------------------------------------------------------------------------------------
 * NO PRICE COLUMN, AND NO QUANTITY COLUMN. BOTH ABSENCES ARE LOAD-BEARING
 * -------------------------------------------------------------------------------------------------
 *
 * A complementary product is a SUGGESTION: the shopper reaches it through the ordinary product card
 * and buys it as an ordinary line at its ordinary price. The moment this table carried a price or a
 * quantity it would be a bundle, and bundle pricing is `PRICE-003`, reserved to the owner. The
 * schema guard beside this migration REFUSES any table that has grown such a column, so the two
 * decisions cannot drift together silently.
 *
 * -------------------------------------------------------------------------------------------------
 * `store_id` ON THE ROW, AND WHY NO GLOBAL SCOPE IS BEING RELIED ON
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and **no predicate is added for any principal** — that
 * is the S19 cross-tenant stock drain, and `null_tenant => 'open'` adds nothing when no tenant
 * resolves either. So the row carries `store_id` and `App\Services\ProductComplements` writes the
 * predicate into every statement by hand, taking it from the PARENT PRODUCT'S OWN ROW or from
 * `getCurrentStore()` — never from `$request->store_id`, which is not a tenant check but a
 * comparison of the caller's own two values.
 *
 * `store_id` LEADS the composite index for the same reason it leads `order_fulfilment_stages`' and
 * `product_collections`': it is the predicate every statement names, so it is the prefix every
 * statement can use.
 *
 * -------------------------------------------------------------------------------------------------
 * NO FOREIGN KEYS, THE SAME REASON AS `order_fulfilment_stages` AND `product_collections`
 * -------------------------------------------------------------------------------------------------
 *
 * `products` is read and written by 70 vendored modules; a real FK changes what a `DELETE` does for
 * all of them and no owner decision authorises that. The integrity this table needs is *"both ends
 * belong to this store"*, which a foreign key cannot express anyway. A suggestion whose target has
 * been deleted simply stops rendering: the storefront read JOINS `products`, so a missing row drops
 * out, and the merchant's own screen shows the row as unresolvable rather than printing a name it
 * cannot verify.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY PREFIX OF THIS MIGRATION IS A SAFE STATE
 * -------------------------------------------------------------------------------------------------
 *
 * One `CREATE TABLE`, so the states a partial run can leave are "nothing" and "the table". Both are
 * safe: `ProductComplements::available()` answers false when the table is absent and every entry
 * point — merchant screen, storefront section, and the `HomeController` read — asks it first, so
 * the feature is simply absent rather than half-wired, exactly as `OrderFulfilment::available()`
 * leaves `ORD-008` absent in production until its own migration is authorised.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * ASSERT COMPATIBILITY RATHER THAN TRUST THE NAME. A bare `hasTable()` answers "is there
         * something by this name" when a migration needs "is it the table I would have created" —
         * so it records the migration as Ran against a structure nobody verified, and the wrong
         * schema becomes permanent AND invisible. This THROWS naming every disagreement and
         * changes nothing; it is quiet when the table is absent (nothing to compare) and when it
         * is already exactly this structure, which is what makes a re-run a true no-op.
         */
        ProductComplementSchema::assertCompatible();

        if (Schema::hasTable('product_complements')) {
            return;
        }

        Schema::create('product_complements', function (Blueprint $table) {
            $table->bigIncrements('id');

            /*
             * The tenancy predicate. Not inherited from a scope — see the header.
             *
             * NO SINGLE-COLUMN INDEX ON IT, deliberately: `product_complements_store_product_index`
             * below is `(store_id, product_id, position)` and a composite key serves every query
             * that filters on its own PREFIX, so a second key on `store_id` alone would be write
             * cost for no read.
             */
            $table->unsignedBigInteger('store_id');

            /* The product whose page the suggestion appears on. */
            $table->unsignedBigInteger('product_id');

            /*
             * The product being suggested. A SEPARATE COLUMN NAME rather than a self-referential
             * `related_id`, because the relationship has a direction a merchant can feel: a phone
             * suggests a case; a case does not have to suggest the phone. The service never writes
             * the mirror row, and `ProductComplementsTest` asserts that it does not — a merchant
             * who wants both directions says so twice, which is the behaviour they can predict.
             */
            $table->unsignedBigInteger('complement_product_id');

            /* The merchant's own order. Written by `ProductComplements::reorder()`. */
            $table->unsignedInteger('position')->default(0);

            $table->timestamps();

            /*
             * ONE SUGGESTION PER PAIR. Without this a double-submitted form writes a second row and
             * the same product appears twice in its own strip — the shape `order_fulfilment_stages`
             * records for an `upsert` with no conflict target, and `product_collection_products`
             * for a `sync()`.
             *
             * Keyed on (product_id, complement_product_id) and NOT on store_id first: a product id
             * already determines its store, so adding store_id would widen the key without
             * narrowing anything, and a row whose store disagreed with its product's must be
             * impossible rather than merely unique.
             */
            $table->unique(
                ['product_id', 'complement_product_id'],
                'product_complements_pair_unique'
            );

            /*
             * The read every surface makes: this store's suggestions for this product, in the
             * merchant's order. `position` is in the key so the storefront's ORDER BY is served by
             * it rather than by a filesort.
             */
            $table->index(['store_id', 'product_id', 'position'], 'product_complements_store_product_index');

            /*
             * The read the DELETE path makes: "is this product suggested anywhere in this store",
             * which is how a merchant retiring a product finds the pages still pointing at it.
             */
            $table->index(['store_id', 'complement_product_id'], 'pc_store_complement_index');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as `create_product_collection_tables`,
     * `create_order_fulfilment_stages_table` and every GATE F migration.
     *
     * These rows are A MERCHANT'S OWN STATEMENT about their catalogue — which of their products go
     * with which. Nothing reconstructs it: it exists in no other table, and the category-based
     * carousel it replaces is random rather than a record of anything. A `down()` that dropped this
     * table would silently destroy it.
     *
     * Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 real
     * `cost_price` values. Removing this table is a deliberate operator action, not a rollback.
     *
     * THE COST IS STATED RATHER THAN HIDDEN: a rollback leaves the table in place while
     * un-recording the migration, so the next `migrate` runs `up()` again — which is why `up()`
     * must be, and is, a verified no-op against the structure it already built.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
