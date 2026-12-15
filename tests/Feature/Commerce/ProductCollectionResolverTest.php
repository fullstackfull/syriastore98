<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductCollectionPlacement;
use App\Services\ProductCollectionResolver;
use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionSlot;
use App\Support\Catalogue\CollectionSort;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `PRD-006` — WHAT A COLLECTION RESOLVES TO, AND THE TENANT IT CANNOT REACH.
 * =================================================================================================
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE TENANCY CASES ARE THE CENTRE OF THIS FILE RATHER THAN AN APPENDIX
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is **NOT** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds **no predicate for any principal**.
 * `getGlobalScopes()` answers `[StoreScope]` for it all the same, which is why checking THAT asks
 * the wrong question. `Product::find($id)` therefore reaches every tenant's catalogue — that is the
 * S19 cross-tenant stock drain, and `Category` being in the same position is `GAP-234`.
 *
 * A collection is a PRODUCT SELECTOR that a merchant writes and a storefront renders anonymously,
 * so if its resolver leaned on the scope it would leak catalogue across tenants on a public page.
 * Every assertion below that says "store A does not see store B's product" is therefore about the
 * resolver's OWN predicate and nothing else, and each is driven through a path that would succeed
 * if that predicate were removed:
 *
 *   - a MEMBERSHIP ROW planted directly in the pivot, naming a foreign product (a crafted post, a
 *     stale row, an import);
 *   - a SMART RULE whose category id belongs to the other store;
 *   - a smart rule with NO clauses at all, which without a store predicate selects every product
 *     on the platform.
 *
 * -------------------------------------------------------------------------------------------------
 * `assertThroughTheTable()` — WHY THE NEGATIVES ARE READ RAW
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` is `Cachable`. CLAUDE.md records three measured false readings from an Eloquent read
 * after a raw write, and the converse bites here: a fixture written with `DB::table()` is invisible
 * to an Eloquent read for the rest of the test under `CACHE_STORE=array`. Every fixture below is
 * therefore written through Eloquent (which flushes) and the raw table is used only to PROVE a row
 * exists that the resolver nevertheless refuses to return — so "store B's product is not in the
 * answer" cannot pass because the product was never created.
 */
class ProductCollectionResolverTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 101;

    private const STORE_B = 202;

    private function product(int $storeId, string $name, array $attributes = []): Product
    {
        return Product::forceCreate(array_merge([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId . '-' . mt_rand(1000, 9999),
            'store_id' => $storeId,
            'created_by' => 1,
            'price' => 10,
            'product_stock' => 5,
            'track_stock' => 1,
            'status' => 1,
        ], $attributes));
    }

    /** A real `categories` row — `products.category_id` has a foreign key SQLite enforces. */
    private function category(int $storeId, string $name): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId,
            'store_id' => $storeId,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function collection(int $storeId, string $name, array $attributes = []): ProductCollection
    {
        return ProductCollection::forceCreate(array_merge([
            'store_id' => $storeId,
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId,
            'kind' => CollectionKind::MANUAL,
            'status' => 1,
            'rule_match' => 'all',
            'product_sort' => CollectionSort::MANUAL,
        ], $attributes));
    }

    /** Plant a membership row the way a crafted post or a stale import would — no service in between. */
    private function plantMembership(int $storeId, int $collectionId, int $productId, int $position = 0): void
    {
        DB::table('product_collection_products')->insert([
            'store_id' => $storeId,
            'collection_id' => $collectionId,
            'product_id' => $productId,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return list<string> the names the resolver answered with */
    private function resolvedNames(ProductCollection $collection): array
    {
        return ProductCollectionResolver::products($collection)->pluck('name')->all();
    }

    // -------------------------------------------------------------------------------------
    //  THE PREMISE
    // -------------------------------------------------------------------------------------

    public function test_the_tables_exist_and_the_resolver_knows_it(): void
    {
        $this->assertTrue(
            ProductCollectionResolver::available(),
            'PREMISE: every assertion below is vacuous if the migration did not run.'
        );
    }

    public function test_the_scope_really_adds_no_predicate_for_products(): void
    {
        /*
         * THE PREMISE THIS WHOLE FILE RESTS ON, asserted rather than quoted. If `Product` is ever
         * allowlisted in `config/tenancy.php`, the negatives below could start passing for the
         * scope's reason instead of the resolver's — which is a test passing for the wrong reason,
         * and the one shape this project treats as a defect in itself.
         */
        $this->assertNotContains(
            Product::class,
            (array) config('tenancy.scoped_models'),
            'Product has been allowlisted. The resolver predicate is still the control of record, '
            . 'but this file no longer proves it alone: add a `withoutGlobalScopes()` leg.'
        );
    }

    // -------------------------------------------------------------------------------------
    //  MANUAL COLLECTIONS
    // -------------------------------------------------------------------------------------

    public function test_a_manual_collection_returns_its_members_in_the_merchants_order(): void
    {
        $collection = $this->collection(self::STORE_A, 'Summer');

        $third = $this->product(self::STORE_A, 'Sun hat');
        $first = $this->product(self::STORE_A, 'Beach towel');
        $second = $this->product(self::STORE_A, 'Flip flops');

        $this->plantMembership(self::STORE_A, $collection->id, $first->id, 0);
        $this->plantMembership(self::STORE_A, $collection->id, $second->id, 1);
        $this->plantMembership(self::STORE_A, $collection->id, $third->id, 2);

        $this->assertSame(
            ['Beach towel', 'Flip flops', 'Sun hat'],
            $this->resolvedNames($collection),
            'a manual collection is the merchant\'s own list, in the merchant\'s own order'
        );
    }

    /**
     * THE CROSS-TENANT CASE FOR A MANUAL COLLECTION.
     *
     * A membership row naming store B's product is planted directly, which is what a crafted post
     * or an import would leave. Without the resolver's `products.store_id` predicate the join
     * returns it, because nothing else would.
     */
    public function test_a_planted_membership_row_cannot_pull_in_another_tenants_product(): void
    {
        $collection = $this->collection(self::STORE_A, 'Gifts');

        $mine = $this->product(self::STORE_A, 'My mug');
        $theirs = $this->product(self::STORE_B, 'Their mug');

        $this->plantMembership(self::STORE_A, $collection->id, $mine->id, 0);
        $this->plantMembership(self::STORE_A, $collection->id, $theirs->id, 1);

        // PREMISE: the planted row really is there, and the victim product really exists.
        $this->assertSame(
            2,
            DB::table('product_collection_products')->where('collection_id', $collection->id)->count(),
            'PREMISE: both membership rows were planted, so the refusal below is about the '
            . 'resolver and not about a fixture that did not write.'
        );
        $this->assertSame(
            'Their mug',
            DB::table('products')->where('id', $theirs->id)->value('name'),
            'PREMISE: store B\'s product exists in the table.'
        );

        $this->assertSame(
            ['My mug'],
            $this->resolvedNames($collection),
            'the resolver must filter products by the COLLECTION ROW\'S store. Product is not in '
            . 'scoped_models, so nothing else will.'
        );
    }

    // -------------------------------------------------------------------------------------
    //  SMART COLLECTIONS
    // -------------------------------------------------------------------------------------

    public function test_a_smart_collection_selects_by_its_rules(): void
    {
        $collection = $this->collection(self::STORE_A, 'Under twenty', [
            'kind' => CollectionKind::SMART,
            'product_sort' => CollectionSort::NAME,
            'rules' => [['field' => 'price', 'operator' => 'less_than', 'value' => '20']],
        ]);

        $this->product(self::STORE_A, 'Cheap thing', ['price' => 5]);
        $this->product(self::STORE_A, 'Dear thing', ['price' => 500]);

        $this->assertSame(['Cheap thing'], $this->resolvedNames($collection));
    }

    public function test_all_and_any_really_differ(): void
    {
        $this->product(self::STORE_A, 'Red kite', ['price' => 5]);
        $this->product(self::STORE_A, 'Blue whale', ['price' => 500]);

        $rules = [
            ['field' => 'price', 'operator' => 'less_than', 'value' => '20'],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'whale'],
        ];

        $all = $this->collection(self::STORE_A, 'All', [
            'kind' => CollectionKind::SMART, 'rule_match' => 'all', 'rules' => $rules,
            'product_sort' => CollectionSort::NAME,
        ]);
        $any = $this->collection(self::STORE_A, 'Any', [
            'kind' => CollectionKind::SMART, 'rule_match' => 'any', 'rules' => $rules,
            'product_sort' => CollectionSort::NAME,
        ]);

        $this->assertSame([], $this->resolvedNames($all), 'no product is both cheap and a whale');
        $this->assertSame(['Blue whale', 'Red kite'], $this->resolvedNames($any));
    }

    /**
     * THE CROSS-TENANT CASE FOR A SMART COLLECTION, IN ITS SHARPEST FORM.
     *
     * A smart collection with NO usable rules. Without a store predicate, `products` with no
     * `WHERE` is every product on the platform — so this is the case where a missing predicate is
     * not a narrow leak but the whole catalogue.
     */
    public function test_a_ruleless_smart_collection_still_cannot_leave_its_store(): void
    {
        $collection = $this->collection(self::STORE_A, 'Everything', [
            'kind' => CollectionKind::SMART,
            'rules' => [],
            'product_sort' => CollectionSort::NAME,
        ]);

        $this->product(self::STORE_A, 'Mine one');
        $this->product(self::STORE_A, 'Mine two');
        $this->product(self::STORE_B, 'Theirs one');

        $this->assertSame(
            3,
            DB::table('products')->count(),
            'PREMISE: three products exist, so "two came back" is a filter and not an empty table.'
        );

        $this->assertSame(['Mine one', 'Mine two'], $this->resolvedNames($collection));
    }

    /**
     * A rule naming ANOTHER STORE'S category selects nothing, rather than that store's products.
     *
     * The rule itself is legal — `category_id equals 55` is well-formed — so this is the case the
     * vocabulary's safe set cannot cover and only the resolver's predicate can.
     */
    public function test_a_rule_naming_another_stores_category_selects_nothing(): void
    {
        /*
         * REAL CATEGORY ROWS, because `products.category_id` carries a real foreign key
         * (`2023_12_26_092822_create_products_table`:55, `ON DELETE CASCADE`) and SQLite enforces
         * it here. A fixture that planted an invented id would fail the INSERT rather than the
         * assertion, which is the "a precondition was never met" trap — the handler would never be
         * reached and the refusal below would prove nothing.
         */
        $foreignCategory = $this->category(self::STORE_B, 'Their boots');
        $mine = $this->category(self::STORE_A, 'My boots');

        $this->product(self::STORE_B, 'Their boot', ['category_id' => $foreignCategory]);
        $this->product(self::STORE_A, 'My boot', ['category_id' => $mine]);

        $collection = $this->collection(self::STORE_A, 'Foreign', [
            'kind' => CollectionKind::SMART,
            'rules' => [['field' => 'category_id', 'operator' => 'equals', 'value' => (string) $foreignCategory]],
        ]);

        $this->assertSame([], $this->resolvedNames($collection));
    }

    public function test_a_tag_rule_matches_on_a_comma_boundary_and_not_a_substring(): void
    {
        /*
         * `products.tag_id` is a COMMA-JOINED STRING (`explode(',', $product->tag_id)` is how the
         * product editor reads it), so a naive `LIKE '%1%'` would match tags 1, 11, 21 and 100.
         * This is the case that separates a boundary match from a substring one.
         */
        $this->product(self::STORE_A, 'Tagged one', ['tag_id' => '1']);
        $this->product(self::STORE_A, 'Tagged one and two', ['tag_id' => '1,2']);
        $this->product(self::STORE_A, 'Tagged two and one', ['tag_id' => '2,1']);
        $this->product(self::STORE_A, 'Tagged middle', ['tag_id' => '2,1,3']);
        $this->product(self::STORE_A, 'Tagged eleven', ['tag_id' => '11']);
        $this->product(self::STORE_A, 'Tagged twenty one', ['tag_id' => '21,31']);

        $collection = $this->collection(self::STORE_A, 'Tag one', [
            'kind' => CollectionKind::SMART,
            'product_sort' => CollectionSort::NAME,
            'rules' => [['field' => 'tag_id', 'operator' => 'has_tag', 'value' => '1']],
        ]);

        $this->assertSame(
            ['Tagged middle', 'Tagged one', 'Tagged one and two', 'Tagged two and one'],
            $this->resolvedNames($collection),
            'tag 1 must not match 11 or 21'
        );
    }

    public function test_a_like_wildcard_in_a_rule_is_a_literal(): void
    {
        $this->product(self::STORE_A, 'Save 50% today');
        $this->product(self::STORE_A, 'Ordinary thing');

        $collection = $this->collection(self::STORE_A, 'Percent', [
            'kind' => CollectionKind::SMART,
            'product_sort' => CollectionSort::NAME,
            'rules' => [['field' => 'name', 'operator' => 'contains', 'value' => '50%']],
        ]);

        $this->assertSame(
            ['Save 50% today'],
            $this->resolvedNames($collection),
            'an unescaped `%` would match both, so this case fails if the wildcard leaks'
        );
    }

    // -------------------------------------------------------------------------------------
    //  THE THEME LINK
    // -------------------------------------------------------------------------------------

    public function test_a_slot_returns_only_this_stores_placements_for_this_theme(): void
    {
        $mine = $this->collection(self::STORE_A, 'Mine');
        $theirs = $this->collection(self::STORE_B, 'Theirs');

        ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_A, 'collection_id' => $mine->id,
            'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 1,
        ]);
        ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_B, 'collection_id' => $theirs->id,
            'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 1,
        ]);
        ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_A, 'collection_id' => $mine->id,
            'theme_id' => 'greentic', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 1,
        ]);

        $placements = ProductCollectionResolver::placements(
            self::STORE_A,
            'stylique',
            CollectionSlot::HOME_FEATURED
        );

        $this->assertCount(1, $placements);
        $this->assertSame($mine->id, (int) $placements->first()->collection_id);
    }

    public function test_a_placement_of_an_unpublished_collection_is_not_rendered(): void
    {
        $hidden = $this->collection(self::STORE_A, 'Draft', ['status' => 0]);

        ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_A, 'collection_id' => $hidden->id,
            'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 1,
        ]);

        $this->assertCount(
            0,
            ProductCollectionResolver::placements(self::STORE_A, 'stylique', CollectionSlot::HOME_FEATURED),
            'an unpublished collection must not reach a shop front because its PLACEMENT is on. '
            . 'Two switches, and the stricter one wins.'
        );
    }

    public function test_a_switched_off_placement_is_not_rendered(): void
    {
        $live = $this->collection(self::STORE_A, 'Live');

        ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_A, 'collection_id' => $live->id,
            'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 0,
        ]);

        $this->assertCount(
            0,
            ProductCollectionResolver::placements(self::STORE_A, 'stylique', CollectionSlot::HOME_FEATURED)
        );
    }

    public function test_placements_come_back_in_the_merchants_order(): void
    {
        $a = $this->collection(self::STORE_A, 'Alpha');
        $b = $this->collection(self::STORE_A, 'Beta');

        foreach ([[$b->id, 0], [$a->id, 1]] as [$id, $position]) {
            ProductCollectionPlacement::forceCreate([
                'store_id' => self::STORE_A, 'collection_id' => $id,
                'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
                'position' => $position, 'status' => 1,
            ]);
        }

        $this->assertSame(
            [$b->id, $a->id],
            ProductCollectionResolver::placements(self::STORE_A, 'stylique', CollectionSlot::HOME_FEATURED)
                ->pluck('collection_id')->map('intval')->all()
        );
    }

    /** The heading falls back to the collection's own name — asserted because an empty `<h2>` is silent. */
    public function test_a_placement_with_no_heading_prints_the_collections_name(): void
    {
        $collection = $this->collection(self::STORE_A, 'Summer picks');

        $placement = ProductCollectionPlacement::forceCreate([
            'store_id' => self::STORE_A, 'collection_id' => $collection->id,
            'theme_id' => 'stylique', 'slot' => CollectionSlot::HOME_FEATURED,
            'position' => 0, 'status' => 1, 'heading' => null,
        ]);

        $this->assertSame('Summer picks', $placement->fresh()->headingText());

        $placement->update(['heading' => 'Our picks for summer']);
        $this->assertSame('Our picks for summer', $placement->fresh()->headingText());
    }

    // -------------------------------------------------------------------------------------
    //  LISTING
    // -------------------------------------------------------------------------------------

    public function test_the_store_listing_never_returns_another_stores_collection(): void
    {
        $this->collection(self::STORE_A, 'Mine');
        $this->collection(self::STORE_B, 'Theirs');

        $this->assertSame(
            ['Mine'],
            ProductCollectionResolver::forStore(self::STORE_A)->pluck('name')->all()
        );

        $this->assertSame(
            2,
            DB::table('product_collections')->count(),
            'PREMISE: both rows exist, so the single answer above is a filter.'
        );
    }

    public function test_find_refuses_another_stores_collection_by_id(): void
    {
        $theirs = $this->collection(self::STORE_B, 'Theirs');

        $this->assertNull(
            ProductCollectionResolver::find(self::STORE_A, $theirs->id),
            'a bare find() by id would return it — ProductCollection is not in scoped_models'
        );

        $this->assertNotNull(
            ProductCollectionResolver::find(self::STORE_B, $theirs->id),
            'PREMISE: the row is findable by its OWN store, so the refusal above is the predicate '
            . 'and not a missing row.'
        );
    }

    public function test_a_null_or_unparseable_store_resolves_nothing_rather_than_everything(): void
    {
        $this->collection(self::STORE_A, 'Mine');

        /*
         * `'101abc'` AND `'1e2'` ARE THE TWO THAT MATTER, AND THEY WERE MISSING UNTIL THE MUTATION
         * HARNESS SAID SO.
         *
         * The first four inputs all coerce to 0 — `(int) null`, `(int) ''` and `(int) 'abc'` are
         * all 0 — so `where('store_id', 0)` matches nothing, and this case PASSED with
         * `forStore()`'s refusal limb deleted. That is a test passing for the wrong reason: it was
         * measuring PHP's integer coercion, not the guard it is named after.
         *
         * TWO INPUTS SEPARATE THEM, both measured rather than reasoned:
         *     `(int) '101abc'` === 101   `filter_var(..., FILTER_VALIDATE_INT)` === false
         *     `(int) '1e2'`    === 100   `filter_var(..., FILTER_VALIDATE_INT)` === false
         * So without the guard, a caller naming no tenant gets store 101's — or store 100's —
         * whole collection list, and MySQL coerces the same way in `WHERE store_id = '101abc'`.
         * That is why `isResolvableStore()` uses `filter_var` and not `is_numeric`, which accepts
         * `'5.9'` and refuses `'5abc'` — wrong on both counts for a row id.
         *
         * WHAT IS *NOT* HERE, AND WAS, FOR ONE RED RUN: `' 101'` and `'101 '`. `FILTER_VALIDATE_INT`
         * TOLERATES SURROUNDING WHITESPACE and a trailing newline, so all three resolve to 101 —
         * and 101 is the caller's OWN store, so serving its collections is correct rather than a
         * leak. The first draft of this list asserted they resolve to nothing; the test was wrong,
         * not the code. It is recorded because a reader meeting `filter_var` here would otherwise
         * have to re-measure it, and because the distinction is the whole point of the method: the
         * question is "does this name a store", not "is this string tidy".
         *
         * `mutate-prd003-prd006-catalogue.py` carries the mutation that found the gap.
         */
        foreach ([null, '', 'abc', 0, '101abc', '1e2', '0x65'] as $noStore) {
            $this->assertSame(
                [],
                ProductCollectionResolver::forStore($noStore)->pluck('name')->all(),
                'an unresolvable tenant must deny, not disclose: `null_tenant => open` is the '
                . 'global scope\'s posture and the opposite of what an explicit predicate owes. '
                . 'Input: ' . var_export($noStore, true)
            );
        }
    }

    /**
     * THE PIVOT'S OWN `store_id` IS LOAD-BEARING, AND THIS CASE IS WHY IT IS NOT MERELY
     * DEFENCE IN DEPTH.
     *
     * `product_collection_products` carries `store_id` DENORMALISED beside its two foreign keys,
     * and `applyManualMembership()` puts it in the join condition. A mutation removing that
     * predicate SURVIVED the planted-foreign-product case above, because that case is already
     * caught by the `products.store_id` predicate on the outer query — so without this case the
     * pivot's column had no test of its own and a future reader would delete it as noise.
     *
     * What it really guards is a pivot row whose THREE columns DISAGREE: the caller's collection,
     * the caller's product, and somebody else's `store_id`. Such a row is corrupt however it
     * arrived, and the join must refuse it rather than serve it — fail closed. It is the same
     * reasoning as `customer_segment_members` carrying the column: a join whose tenant predicate
     * sits only on the far table is the shape this codebase keeps getting wrong.
     */
    public function test_a_membership_row_whose_own_store_id_disagrees_is_not_served(): void
    {
        $collection = $this->collection(self::STORE_A, 'Picks', ['product_sort' => 'manual']);
        $mine = $this->product(self::STORE_A, 'My lamp');

        DB::table('product_collection_products')->insert([
            'store_id' => self::STORE_A,
            'collection_id' => $collection->id,
            'product_id' => $mine->id,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            ['My lamp'],
            ProductCollectionResolver::products($collection)->pluck('name')->all(),
            'PREMISE: a well-formed membership row is served, so the refusal below is about the '
            . 'disagreement and not about the fixture'
        );

        DB::table('product_collection_products')
            ->where('collection_id', $collection->id)
            ->update(['store_id' => self::STORE_B]);

        $this->assertSame(
            [],
            ProductCollectionResolver::products($collection)->pluck('name')->all(),
            'the pivot row now claims to belong to store B while naming store A\'s collection and '
            . 'store A\'s product. Every such row is corrupt, and the join must refuse it rather '
            . 'than decide which of its three columns to believe.'
        );
    }

    /**
     * EVERY TABLE A RULE CAN NAME A ROW IN CARRIES `store_id`, both directions.
     *
     * `rulesNamingOwnRows()` builds `DB::table($table)->where('store_id', …)` from
     * `CollectionRule::tables()`, which is a closed literal map -- the only dynamic raw fragment
     * this slice adds, and the reason it is declared in `BuilderRawQueryVisibilityTest`'s
     * `DYNAMIC_RAW_FRAGMENTS`. A future map entry naming a table WITHOUT that column would turn
     * that predicate into an SQL error on a merchant's save, and -- worse -- there would be no
     * tenant column to filter on, so the only honest shapes are "the column exists" or "the field
     * does not belong in the map".
     *
     * Checked against the real schema rather than against a second hand-written list, which would
     * be the same duplicated-figure hazard one level down. The map is also asserted non-empty, or
     * this walks over nothing and passes: CLAUDE.md records a set comparison satisfied by two
     * empty arrays.
     */
    public function test_every_table_a_rule_can_reference_carries_a_store_id_column(): void
    {
        $tables = \App\Support\Catalogue\CollectionRule::tables();

        $this->assertNotEmpty(
            $tables,
            'the reference map is empty, so the assertion below checks nothing'
        );

        $without = [];

        foreach ($tables as $field => $table) {
            $this->assertTrue(
                \Illuminate\Support\Facades\Schema::hasTable($table),
                "`{$field}` names the table `{$table}`, which no migration creates"
            );

            if (! \Illuminate\Support\Facades\Schema::hasColumn($table, 'store_id')) {
                $without[] = $field . ' => ' . $table;
            }
        }

        $this->assertSame(
            [],
            $without,
            "These rule fields name a row in a table with no `store_id`, so the ownership check "
            . "in `rulesNamingOwnRows()` cannot be written and would raise an SQL error on save. "
            . "Either the table is tenant-scoped under another column -- in which case the check "
            . "needs that column -- or the field does not belong in the map:\n  "
            . implode("\n  ", $without)
        );
    }
}
