<?php

use App\Support\Database\ProductCollectionSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-006` — MANUAL AND SMART PRODUCT COLLECTIONS, AND THE LINK TO A THEME.
 * =================================================================================================
 *
 * The decision, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * `tests/Unit/Commerce/PrdCustomisationAndCollectionsTest` measured the starting state and this
 * migration is the answer to it, piece by piece:
 *
 *   NO COLLECTION ENTITY   there was no `collections` or `product_collections` table of any kind.
 *   ONE CATEGORY ONLY      `products.category_id` is a single column, so a product belongs to
 *                          exactly one category. A curated list is many-to-many by definition — a
 *                          mug is in "Summer" AND in "Gifts under 50" — so the taxonomy cannot
 *                          stand in for it, however it is read.
 *   A RULE ENGINE THAT IS NOT REUSABLE
 *                          `flash_sale_conditions` IS a genuine rule-based product selector, and it
 *                          is bound to `flashsale_id`. Its rules can only select products for a
 *                          flash SALE. Re-pointing that column would change what every existing
 *                          flash sale selects, so the smart rules live here instead and
 *                          `flash_sale_conditions` is untouched.
 *   NOTHING TO LINK TO     `theme_customizes(store_id, theme_id, name, value)` is key/value, so
 *                          "ربطها بالثيمات" had no object to attach a collection to. See below.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE SHAPE GIVEN TO "ربطها بالثيمات" — A PLACEMENT ROW, NOT A `theme_customizes` KEY
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `product_collection_placements(store_id, theme_id, slot, collection_id, position, heading)`.
 * A theme asks *"which collections belong in slot X of this store's front page, and in what
 * order"*, and gets rows back. Three reasons it is a table rather than a key in the existing
 * key/value store, each measured rather than preferred:
 *
 *   1. **`theme_customizes` is a flat `name → value` map that is read with `pluck('value','name')`**
 *      (`app/Helper/helper.php`, the storefront's per-request settings read, which runs on every
 *      page view). A list of N collections per slot would have to be encoded into one string and
 *      parsed by every reader — and there is already a measured duplicate-row hazard on that table
 *      (`2026_11_13_000400_add_store_theme_index_to_theme_customizes_table`: the reader `pluck`s the
 *      group while the writers take `limit 1`, so a merchant's save can report success while the
 *      storefront renders a shadow row). Putting an ordered list in there would inherit that.
 *   2. **A placement needs its own ordering and its own on/off**, which is two more fields inside
 *      the same encoded string, and `position` has to be sortable by the database to render a slot
 *      without reading every row.
 *   3. **The theme must be able to join to the collection.** A `theme_customizes` value is text;
 *      a `collection_id` column is a key, and the resolver can fetch the slot's collections and
 *      their products in two queries instead of N.
 *
 * `theme_id` IS A STRING AND THAT IS NOT A SHORTCUT. It is the theme SLUG — `stylique`,
 * `techzonix`, `greentic` — because that is what `stores.theme_id` and `theme_customizes.theme_id`
 * already hold; there is no `themes` table in this repository and inventing a numeric id here would
 * make this the only place in the codebase where a theme is identified differently. It is `varchar
 * (191)` to match `theme_versions.theme_id`, whose own migration records why 191 and not 255: it is
 * the longest a `utf8mb4` column can be and still sit inside a composite unique key on a server with
 * the 767-byte index limit. Writes are validated against `App\Support\Theme\ThemeFieldCatalog::themes()`
 * — the existing authority for "a theme that really ships" — and never against request input alone.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `store_id` ON ALL THREE, AND WHY NO GLOBAL SCOPE IS BEING RELIED ON
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `Product` and `Category` register `StoreScope` and are NOT in `config/tenancy.php`'s
 * `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and **no predicate is added for any
 * principal** — that is the S19 cross-tenant stock drain and why `sub_category` needed one
 * (`GAP-234`). `null_tenant => 'open'` then means nothing is added when no tenant resolves either.
 * So every one of these tables carries `store_id` and `App\Services\ProductCollectionResolver`
 * writes the predicate into every statement by hand, taking it from the COLLECTION ROW or from
 * `getCurrentStore()` — never from `$request->store_id`, which is not a tenant check but a
 * comparison of the caller's own two values, and has produced four separate defects here.
 *
 * `store_id` LEADS every composite key for the same reason it leads `order_fulfilment_stages`':
 * it is the predicate every statement names, so it is the prefix every statement can use.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NO FOREIGN KEYS, AND THE SAME REASON AS `order_fulfilment_stages`
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `products` is read and written by 70 vendored modules; a real FK changes what a `DELETE` does for
 * all of them, and no owner decision authorises that. The integrity these tables need is *"the row
 * belongs to this store"*, which a foreign key cannot express anyway. A collection whose member
 * product has been deleted simply resolves to fewer products — the resolver joins `products` and a
 * missing row drops out, which is the behaviour a merchant expects when they delete a product.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * EVERY PREFIX OF THIS SEQUENCE IS A SAFE STATE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Schema grammars here inherit `$transactions = false`, so a lock-wait timeout or a dropped
 * connection halfway through leaves exactly what it left. The three statements are ordered
 * parent-then-children, and each creates a whole table rather than altering one, so the states a
 * partial run can leave are: nothing; the collections table alone; plus the membership pivot; plus
 * the placements. **Every one of those is safe**, because `ProductCollectionResolver::available()`
 * answers false unless ALL THREE are present and every entry point asks it first — so a half-run
 * leaves the feature simply absent rather than half-wired, and a re-run completes it.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NO PRICE COLUMN ANYWHERE IN THIS MIGRATION
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A collection does not price anything; it selects. `PRICE-003` and `PRD-004` own every price
 * question in this family and are being built elsewhere. No existing price column is read or
 * written here.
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
        ProductCollectionSchema::assertCompatible();

        if (! Schema::hasTable('product_collections')) {
            Schema::create('product_collections', function (Blueprint $table) {
                $table->bigIncrements('id');

                /*
                 * The tenancy predicate. Not inherited from a scope — see the header.
                 *
                 * NO SINGLE-COLUMN INDEX ON IT, deliberately: `product_collections_store_status_index`
                 * below is `(store_id, status)` and a composite key serves every query that filters
                 * on its own PREFIX, so a second key on `store_id` alone would be write cost for no
                 * read. Measured on MariaDB 10.11.14 — the first draft created both and
                 * `SHOW CREATE TABLE` showed the redundant pair.
                 */
                $table->unsignedBigInteger('store_id');

                $table->string('name', 191);

                /*
                 * The storefront's handle for this collection. Unique PER STORE, never globally:
                 * two merchants may both have a "summer" collection and neither may see the other's.
                 */
                $table->string('slug', 191);

                /*
                 * `manual` or `smart` — `App\Support\Catalogue\CollectionKind`. A plain string
                 * rather than a database enum, like `order_fulfilment_stages.stage` and for the
                 * same reason: an enum would need a migration to gain a value, and the vocabulary
                 * belongs to the application.
                 */
                $table->string('kind', 16);

                $table->text('description')->nullable();

                /* 1 published, 0 hidden. The storefront reads published only. */
                $table->tinyInteger('status')->default(1);

                /*
                 * `all` or `any` — how the smart rules combine. NOT NULL with a default so that a
                 * manual collection, which has no rules, still carries a defined value rather than
                 * a null that every reader has to decide about.
                 */
                $table->string('rule_match', 8)->default('all');

                /*
                 * The smart rule set: a JSON list of `{field, operator, value}`.
                 * `App\Support\Catalogue\CollectionRule` owns the vocabulary and validates every
                 * rule against the STORE's own categories, brands, labels and tags before it is
                 * written, so a crafted post cannot store a rule naming another tenant's row.
                 */
                $table->json('rules')->nullable();

                /* How the resolver orders the result — `App\Support\Catalogue\CollectionSort`. */
                $table->string('product_sort', 24)->default('manual');

                /* `users.id` of whoever created it; nullable because a future import would have none. */
                $table->unsignedBigInteger('created_by')->nullable();

                $table->timestamps();

                $table->unique(['store_id', 'slug'], 'product_collections_store_slug_unique');
                $table->index(['store_id', 'status'], 'product_collections_store_status_index');
            });
        }

        if (! Schema::hasTable('product_collection_products')) {
            Schema::create('product_collection_products', function (Blueprint $table) {
                $table->bigIncrements('id');

                /* `pcp_store_product_index` below is `(store_id, product_id)` — see the note on
                   `product_collections.store_id` for why there is no second key on `store_id`. */
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('collection_id');
                $table->unsignedBigInteger('product_id');

                /* The merchant's own order within a manual collection. */
                $table->unsignedInteger('position')->default(0);

                $table->timestamps();

                /*
                 * One membership row per product per collection. WITHOUT this, `sync()` and a
                 * double-submitted form both write a second row and the product appears twice in
                 * its own collection — the shape `order_fulfilment_stages` records for an `upsert`
                 * with no conflict target.
                 *
                 * Keyed on (collection_id, product_id) and NOT on store_id first, uniquely among
                 * these three tables: a collection id already determines its store, so adding
                 * store_id would widen the key without narrowing anything, and a membership row
                 * whose store disagreed with its collection's must be impossible rather than
                 * merely unique. `pcp_store_product_index` below is the one the store-keyed reads
                 * use ("which collections is this product in").
                 */
                $table->unique(['collection_id', 'product_id'], 'product_collection_products_unique');
                $table->index(['store_id', 'product_id'], 'pcp_store_product_index');
            });
        }

        if (! Schema::hasTable('product_collection_placements')) {
            Schema::create('product_collection_placements', function (Blueprint $table) {
                $table->bigIncrements('id');

                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('collection_id');

                /* The theme SLUG, as `stores.theme_id` holds it. 191 to match theme_versions. */
                $table->string('theme_id', 191);

                /* A named region of that theme — `App\Support\Catalogue\CollectionSlot`. */
                $table->string('slot', 64);

                $table->unsignedInteger('position')->default(0);
                $table->tinyInteger('status')->default(1);

                /*
                 * What the storefront prints above the row. NULLABLE and the resolver falls back to
                 * the collection's own name, so a merchant who wants "Our picks for summer" over a
                 * collection called "Summer" can say so without renaming the collection.
                 */
                $table->string('heading', 191)->nullable();

                $table->timestamps();

                $table->unique(
                    ['store_id', 'theme_id', 'slot', 'collection_id'],
                    'product_collection_placements_unique'
                );

                /*
                 * The storefront's read is `store_id + theme_id + slot`, which is a prefix of the
                 * unique key above, so no second index is added for it. `store_id` alone is NOT
                 * indexed separately for the same reason — it is that key's first column.
                 */
                $table->index(['store_id', 'collection_id'], 'pcpl_store_collection_index');
            });
        }
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as `create_order_fulfilment_stages_table` and every
     * GATE F migration.
     *
     * These rows are a MERCHANT'S OWN CURATION — which products they chose to group, in what order,
     * and where on their shop front each group appears. Nothing reconstructs that from anywhere
     * else: a manual collection's membership exists in no other table, and the rules of a smart one
     * are the merchant's own sentences. A `down()` that dropped these tables would silently destroy
     * it.
     *
     * Two GATE F drafts dropped a column *because* it existed, and a rollback destroyed 45 real
     * `cost_price` values. The lesson this repository took is that a reversible-looking `down()` on
     * a data table is a loaded gun. Removing these tables is a deliberate operator action, not a
     * rollback.
     *
     * THE COST IS STATED RATHER THAN HIDDEN: a rollback leaves the tables in place while
     * un-recording the migration, so the next `migrate` runs `up()` again — which is why `up()`
     * must be, and is, a verified no-op against the structure it already built.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
