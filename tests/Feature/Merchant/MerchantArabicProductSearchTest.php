<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Search\ProductNameIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `GAP-374` / `CUST-003` — THE MERCHANT COULD NOT FIND THEIR OWN ARABIC CATALOGUE.
 * =================================================================================================
 *
 * `CUST-003` is a shopper requirement and `GAP-351` scoped its orthographic fold to the storefront
 * doors by design, so the fold stopped there. The register measured the consequence and named it a
 * PARITY gap rather than a defect in either half:
 *
 *   > **FOUR MERCHANT-SIDE PRODUCT SEARCHES GET NO ARABIC FOLD, AND ONE OF THEM IS THE SHIPPED
 *   > FLUTTER APP.** … So a merchant searching their own Arabic catalogue from the phone app gets
 *   > the unfolded behaviour a shopper no longer gets.
 *
 * The four it named, cited by method because a line citation rots (CLAUDE.md §3):
 *
 *   1. `Api\DashboardController::searchProductsByName()` — the admin API, therefore the shipped
 *      Flutter admin app. This is the one the register called out, and the reason this change
 *      needs a **Contract** run as well as this file.
 *   2. `ProductController::searchProducts()` — the till (POS / purchases), TWO sites: one per
 *      category branch.
 *   3. `MerchantSearchController::products()` — the global search palette.
 *   4. `ProductDataTable` — the product list's `name` column, which had no `filterColumn` at all
 *      and so fell through to yajra's generated `name LIKE %term%`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT A MERCHANT ACTUALLY LOST, AND WHY THE NEEDLE IS BUILT THE WAY IT IS
 * -------------------------------------------------------------------------------------------------
 *
 * Folding is NOT symmetric between the two sides — `ProductNameIndex::applyNameFilter()`'s own
 * docblock records a first draft that got this wrong in exactly the direction the slice exists for:
 *
 *     stored name   `شاشة`   (ta marbuta)   folds to `شاشه`
 *     typed term    `شاشه`   (ha)           folds to `شاشه`
 *     raw limb      `name LIKE '%شاشه%'`  ->  NO MATCH, the stored bytes differ
 *
 * So the merchant who types the bare, unadorned spelling — the common case — saw an empty result
 * for a product that is sitting in their own catalogue under a name they can read on the screen.
 * `test_premise_the_unfolded_predicate_cannot_reach_the_stored_spelling()` measures that premise
 * directly, so an empty-handed door below means something.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TENANT PREDICATE IS ASSERTED ON EVERY DOOR, AND THAT IS NOT DECORATION
 * -------------------------------------------------------------------------------------------------
 *
 * `applyNameFilter()` adds an `orWhere` for the folded column and one per synonym. An `orWhere`
 * applied WITHOUT a parenthesised group escapes every predicate the caller already applied —
 * `store_id` included — because AND binds tighter than OR. `GAP-341` is the measured precedent, in
 * one of these very handlers. The helper wraps its limbs in a `where(Closure)` for that reason, and
 * every case below drives a FOREIGN store holding a product with the identical name so the group is
 * measured rather than trusted. `Product` is in no `scoped_models` list, so no global scope would
 * have caught a leak here (CLAUDE.md §1): the group is the only control.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS CHANGE DELIBERATELY CARRIES WITH IT
 * -------------------------------------------------------------------------------------------------
 *
 * `applyNameFilter()` is the predicate the register named, and it also expands the curated SYNONYM
 * dictionary (owner decision `J38`). Widening the fold therefore widens synonyms onto the merchant
 * doors too. That is accepted rather than worked around: the registry answers `[]` for an unlisted
 * term and for an empty dictionary, so it ADDS matches and never removes one — a merchant's search
 * for a word with no synonyms is byte-for-byte the search they had yesterday. Splitting the helper
 * to give the merchant doors the fold without the synonyms would mean a second name predicate to
 * keep in step with the first, which is this project's duplicated-figure hazard in code.
 *
 * No money, price, stock or permission behaviour changes. Each door keeps its own gate, its own
 * tenant predicate and its own response shape; only the name limb moves.
 */
class MerchantArabicProductSearchTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    /** The stored spelling carries the ta marbuta; the typed one carries the ha. */
    private const STORED = 'شاشة 32';

    private const TYPED = 'شاشه 32';

    private User $merchant;

    private Store $store;

    private Product $needle;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * A PLATFORM ADMIN FIRST. `makeMerchant()` sets `created_by => 1`, so without a row
         * occupying id 1 the first merchant created IS user 1 and `creatorId()` collapses onto it —
         * the `created_by = 1` trap CLAUDE.md §1 records as an account takeover. The fixture starts
         * in the production shape so the foreign-store control below means what it says.
         */
        $this->makePlatformAdmin();
        \Cache::forget('admin_details');

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission($this->merchant, 'Manage Products');
        $this->merchant = User::find($this->merchant->id);

        $this->needle = $this->makeProduct($this->store, self::STORED);

        /* THE CONTROL: another tenant's product, same name, same stored spelling. */
        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $this->foreign = $this->makeProduct($otherStore, self::STORED);
    }

    private function makeProduct(Store $store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 0,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            /* NULL on purpose: `MerchantSearchController::products()` filters `whereNull`, and the
               till and the list do not, so one shape reaches all four doors. */
            'product_type' => null,
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by ?? 1,
        ]);
    }

    /* ==================================================================== 1 — the premises */

    /**
     * PREMISE: the two spellings really are different bytes that fold to one key. Without this the
     * cases below could pass on a needle that never needed folding at all.
     */
    public function test_premise_the_two_spellings_are_different_bytes_with_one_fold(): void
    {
        $this->assertNotSame(self::STORED, self::TYPED,
            'premise: the stored and typed spellings must differ, or no door needs a fold.');

        $this->assertSame(
            ProductNameIndex::normalise(self::STORED),
            ProductNameIndex::normalise(self::TYPED),
            'premise: the fold must unify the ta marbuta and the ha.'
        );

        $this->assertTrue(ProductNameIndex::isStored(),
            'premise: products.name_normalised exists in the test schema, so the folded limb is '
            . 'emitted. Without the column the helper degrades to the raw limb alone and every '
            . 'case below would be measuring the OLD behaviour while reporting success.');
    }

    /**
     * PREMISE, AND THE WHOLE REASON THE ROW EXISTS: the predicate the four doors used to carry
     * cannot reach the stored spelling. Measured against the table, not through a door.
     */
    public function test_premise_the_unfolded_predicate_cannot_reach_the_stored_spelling(): void
    {
        $unfolded = Product::query()
            ->where('store_id', $this->store->id)
            ->where('name', 'LIKE', '%' . self::TYPED . '%')
            ->pluck('id')
            ->all();

        $this->assertSame([], $unfolded,
            'premise: a bare `name LIKE` must MISS the stored spelling. If this finds the product '
            . 'the needle is not a needle and nothing below is evidence.');

        $folded = ProductNameIndex::applyNameFilter(
            Product::query()->where('store_id', $this->store->id),
            self::TYPED
        )->pluck('id')->all();

        $this->assertSame([(int) $this->needle->id], array_map('intval', $folded),
            'premise: the shared predicate reaches it, and reaches only this tenant\'s copy.');

        /*
         * AND THE FOREIGN ROW IS REACHABLE BY THE FOLDED LIMB TOO -- the premise every
         * `assertNotContains` below depends on and none of them states. If the observer ever
         * stopped writing `name_normalised` for that row, each of those controls would pass
         * VACUOUSLY while reporting that the parenthesised group holds. Measured unscoped, so the
         * only thing keeping the foreign row out of a door is that door's own predicate.
         */
        $unscoped = array_map('intval', ProductNameIndex::applyNameFilter(
            Product::query(),
            self::TYPED
        )->pluck('id')->all());

        sort($unscoped);
        $expected = [(int) $this->needle->id, (int) $this->foreign->id];
        sort($expected);

        $this->assertSame($expected, $unscoped,
            'premise: BOTH rows fold, so every foreign-store control in this file is capable of '
            . 'firing. A control that cannot fire reports that a group holds without measuring it.');
    }

    /* ==================================================================== 2 — the admin API */

    /**
     * THE SHIPPED FLUTTER APP'S DOOR. `store_id` is read from the QUERY STRING by this handler and
     * `name` from the body, which is why the request is built this way rather than as one payload.
     */
    public function test_the_admin_api_product_search_reaches_the_folded_name(): void
    {
        $ids = $this->apiSearchIds(self::TYPED);

        $this->assertContains((int) $this->needle->id, $ids,
            'a merchant searching their own Arabic catalogue from the phone app still cannot find '
            . 'their product. This is the half of GAP-374 that reaches a shipped client.');

        $this->assertNotContains((int) $this->foreign->id, $ids,
            'another store\'s product came back. The folded limb is an orWhere; without the '
            . 'parenthesised group it escapes the store_id predicate (GAP-341).');
    }

    /** The raw spelling must keep working — the change ADDS a limb, it replaces nothing. */
    public function test_the_admin_api_product_search_still_reaches_the_raw_spelling(): void
    {
        $ids = $this->apiSearchIds(self::STORED);

        $this->assertContains((int) $this->needle->id, $ids,
            'the raw limb is still the authority and must answer for the exact stored spelling.');
        $this->assertNotContains((int) $this->foreign->id, $ids, 'tenancy, on the raw limb too.');
    }

    /** @return array<int, int> the product ids the admin API returns for a term */
    private function apiSearchIds(string $term): array
    {
        $response = $this
            ->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('app')->plainTextToken)
            ->postJson(
                '/api/admin/searchProductsByName?' . http_build_query(['store_id' => $this->store->id]),
                ['name' => $term]
            );

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'the admin API door did not answer 200 for %s. Body: %s',
            $term, substr((string) $response->getContent(), 0, 300)
        ));

        return array_map('intval', array_column((array) $response->json('data.data'), 'id'));
    }

    /* ==================================================================== 3 — the till */

    /**
     * THE TILL, BOTH BRANCHES. `searchProducts()` carries two name predicates — one for "all
     * categories" and one for a chosen category — and the register counted them as two sites. A fix
     * to one only would leave a merchant who has filtered by category exactly where they were.
     */
    public function test_the_till_search_reaches_the_folded_name_in_both_category_branches(): void
    {
        $all = $this->tillHtml(self::TYPED, '0');

        $this->assertStringContainsString(self::STORED, $all,
            'the till\'s all-categories branch cannot reach the stored spelling.');

        $categorised = $this->tillHtml(self::TYPED, (string) $this->needle->category_id);

        $this->assertStringContainsString(self::STORED, $categorised,
            'the till\'s per-category branch cannot reach the stored spelling. Two sites, and this '
            . 'is the second.');
    }

    /**
     * The till is a per-store surface; a foreign product must never appear in it.
     *
     * THIS CASE'S FIRST VERSION COULD NOT FAIL, AND AN INDEPENDENT REVIEW CAUGHT IT. It asserted
     * the absence of `id="<foreign id>"`, and the till fragment emits NO `id=` ATTRIBUTE AT ALL --
     * measured by extracting every `id="` from `ProductController::searchProducts()`, which yields
     * none. The product id reaches the markup only inside
     * `data-url="/addToCart/<id>/<session_key>"`. So with the fold's `where(Closure)` group removed,
     * store B's row really would render and the assertion would still have passed, because the
     * string it looked for is absent either way. The sibling case could not catch it either: both
     * products carry the IDENTICAL name, so a `assertStringContainsString(self::STORED, ...)` is
     * satisfied by whichever row came back.
     *
     * It now keys on two strings the fragment genuinely carries and that are unique to the foreign
     * row -- its `data-url` and its `uniqid()`-suffixed slug -- and asserts the needle WAS served,
     * because an absence assertion over an empty payload is the other way this passes for nothing.
     */
    public function test_the_till_search_keeps_another_stores_product_out(): void
    {
        $html = $this->tillHtml(self::TYPED, '0');

        $this->assertStringContainsString('/addToCart/' . $this->needle->id . '/', $html,
            'premise: this tenant\'s own product is in the fragment. Without it the two absence '
            . 'assertions below are satisfied by an empty payload.');

        $this->assertStringNotContainsString(
            '/addToCart/' . $this->foreign->id . '/',
            $html,
            'another store\'s product reached the till. The group around the folded limb is what '
            . 'keeps the store_id predicate in force.'
        );

        $this->assertStringNotContainsString(
            $this->foreign->slug,
            $html,
            'another store\'s product reached the till, by slug. Asserted separately from the id '
            . 'because the variant branch builds a different url (`/pos/product-variant/<id>/`) and '
            . 'a fragment could carry one spelling without the other.'
        );
    }

    /** The rendered markup the till returns for a term, within one category selection. */
    private function tillHtml(string $term, string $categoryId): string
    {
        $response = $this->actingAs($this->merchant)
            ->withHeaders(self::AJAX)
            ->getJson('/search-products?' . http_build_query([
                'session_key' => 'pos_' . $this->store->id,
                'search' => $term,
                'cat_id' => $categoryId,
            ]));

        $this->assertSame(200, $response->getStatusCode(), 'the till door did not serve.');

        return (string) $response->json('html');
    }

    /* ==================================================================== 4 — the palette */

    public function test_the_merchant_search_palette_reaches_the_folded_name(): void
    {
        $payload = $this->actingAs($this->merchant)
            ->getJson('/merchant-search?' . http_build_query(['q' => self::TYPED]))
            ->assertOk()
            ->json();

        $ids = [];

        foreach ($payload['sections'] ?? [] as $section) {
            foreach ($section['items'] ?? [] as $item) {
                $ids[] = (int) $item['id'];
            }
        }

        $this->assertContains((int) $this->needle->id, $ids,
            'the global search palette cannot reach an Arabic product name.');
        $this->assertNotContains((int) $this->foreign->id, $ids,
            'the palette returned another store\'s product.');
    }

    /**
     * THE WILDCARD GATE MUST SURVIVE THE MOVE, and it is the one thing in this file that could
     * have been broken silently. `MerchantSearchController` strips `%` and `_` from the term BEFORE
     * its length check, because `%%` is two characters that pass the check and then match every row
     * the caller's predicate admits. `applyNameFilter()` builds its own `'%' . $term . '%'`, so the
     * stripped term — not the raw one — is what must reach it.
     *
     * WHICH STRIP IS THE CONTROL WAS MEASURED, NOT ASSUMED, AND THE ANSWER WITHDREW A MUTATION.
     * `search()` strips above its length gate and hands `products()` the already-stripped term, so
     * the `strip()` inside `products()` is DEFENSIVE, not load-bearing: removing it changes nothing
     * a caller can observe, because `%%` stripped to the empty string fails the length gate and
     * never reaches `products()` at all. The removal check's sixth mutation aimed there first and
     * SURVIVED — correctly. It is re-aimed at the strip above the gate, where removing it lets `%%`
     * through, `applyNameFilter('')` adds no name predicate whatsoever, and the merchant's entire
     * catalogue comes back from a search box. This case is what catches that one.
     */
    public function test_the_palette_still_refuses_a_bare_wildcard_term(): void
    {
        $payload = $this->actingAs($this->merchant)
            ->getJson('/merchant-search?' . http_build_query(['q' => '%%']))
            ->assertOk()
            ->json();

        $this->assertSame([], $payload['sections'],
            'a two-character wildcard term dumped the catalogue from the search box. The strip '
            . 'must still happen before the length gate and before the pattern is built.');
    }

    /* ==================================================================== 5 — the product list */

    public function test_the_product_list_filter_reaches_the_folded_name(): void
    {
        $names = $this->listNames(self::TYPED);

        $this->assertContains(self::STORED, $names,
            'the product list\'s search box cannot reach an Arabic product name. This is the door '
            . 'with no filterColumn at all, so it fell through to yajra\'s generated predicate.');
    }

    /** The same door through yajra's OTHER path: the per-column filter rather than the search box. */
    public function test_the_product_list_per_column_filter_reaches_the_folded_name(): void
    {
        $this->assertContains(self::STORED, $this->listNames(self::TYPED, true),
            'the product list\'s per-column name filter cannot reach an Arabic product name. '
            . 'yajra reaches the callback by two paths and this is the one the search box does '
            . 'not exercise.');
    }

    /**
     * WHAT THIS CASE ACTUALLY GUARDS, STATED HONESTLY AFTER A REVIEW SAID THE NAME OVERSOLD IT:
     * `ProductDataTable::query()`'s own `store_id` predicate. Delete that and the count becomes 2.
     * It does NOT measure `applyNameFilter()`'s parenthesised group, because yajra's
     * `applyFilterColumn()` nests the callback's wheres itself -- so removing the helper's group
     * would still leave the list correct, and this case would stay green. The group is measured on
     * the admin API and the palette, where nothing else nests it, and by the harness's own group
     * mutation.
     */
    public function test_the_product_list_is_confined_to_its_own_store(): void
    {
        $this->assertCount(1, $this->listNames(self::TYPED),
            'the list returned more than this tenant\'s single matching product.');
    }

    /**
     * @param  bool  $perColumn  drive the PER-COLUMN filter instead of the global search box.
     *                           yajra reaches `applyFilterColumn()` by two different paths and
     *                           nests the callback's group differently in each (`'and'` for the
     *                           column, `'or'` inside `globalSearch()`'s own group), so a test
     *                           that drives only one leaves the other unexercised.
     * @return array<int, string> the plain-text names the product list serves for a search term
     */
    private function listNames(string $term, bool $perColumn = false): array
    {
        $query = ['draw' => 1, 'start' => 0, 'length' => 100];

        /* Real columns from `ProductDataTable::getColumns()`. Index 0 is the ordered one, so it
           must be a genuine DB column: yajra v12 applies the requested ordering by name and errors
           on anything else. */
        foreach (['name', 'price'] as $i => $column) {
            $query["columns[{$i}][data]"] = $column;
            $query["columns[{$i}][name]"] = $column;
            $query["columns[{$i}][searchable]"] = 'true';
            $query["columns[{$i}][orderable]"] = 'true';
            $query["columns[{$i}][search][value]"] = $perColumn && $column === 'name' ? $term : '';
            $query["columns[{$i}][search][regex]"] = 'false';
        }

        $query['order[0][column]'] = 0;
        $query['order[0][dir]'] = 'asc';
        $query['search[value]'] = $perColumn ? '' : $term;
        $query['search[regex]'] = 'false';

        $response = $this->actingAs($this->merchant)
            ->withHeaders(self::AJAX)
            ->getJson('/product?' . http_build_query($query));

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'the product list did not serve its AJAX leg. Body: %s',
            substr((string) $response->getContent(), 0, 300)
        ));

        $payload = $response->json();

        $this->assertArrayHasKey('draw', $payload, 'premise: yajra served the AJAX leg.');

        $names = [];

        foreach ($payload['data'] ?? [] as $row) {
            /* The cell is rendered markup, not the raw column. */
            $names[] = trim((string) preg_replace('#\s+#u', ' ', strip_tags((string) ($row['name'] ?? ''))));
        }

        return $names;
    }

    /* ==================================================================== 6 — the recorded census */

    /**
     * THE SAFE SET, ENUMERATED — NOT A LIST OF DANGEROUS SPELLINGS.
     *
     * CLAUDE.md §3: a census that hunts for something dangerous is always short by the spelling
     * nobody thought of, so this asserts the POSITIVE property of every merchant name-search door —
     * it reaches the shared predicate — and treats anything else as a regression by default. A
     * fifth merchant door added later with its own `LIKE` is caught by the companion assertion
     * below rather than by this one, which is why both halves are here.
     *
     * Keyed on COMMENT-STRIPPED method bodies through `Tests\Support\ScansPhpMethods`, because this
     * very docblock names the predicate it searches for, and because a second copy of a brace walk
     * is itself a measured defect here (85 methods truncated by one).
     */
    public function test_every_merchant_name_search_door_reaches_the_shared_predicate(): void
    {
        $doors = [
            'app/Http/Controllers/Api/DashboardController.php' => 'searchProductsByName',
            'app/Http/Controllers/ProductController.php' => 'searchProducts',
            'app/Http/Controllers/MerchantSearchController.php' => 'products',
            'app/DataTables/ProductDataTable.php' => 'dataTable',
        ];

        foreach ($doors as $file => $method) {
            $body = $this->bodyOf($file, $method);

            $this->assertStringContainsString('applyNameFilter', $body, sprintf(
                '%s::%s() no longer reaches App\Support\Search\ProductNameIndex::applyNameFilter(). '
                . 'A merchant searching their own Arabic catalogue through this door gets the '
                . 'unfolded behaviour a shopper no longer gets (GAP-374).',
                $file, $method
            ));
        }
    }

    /**
     * The companion half: none of the four carries a bare name predicate beside the shared one. A
     * door that calls the helper AND keeps its old `LIKE` would pass the case above while serving
     * the old behaviour through the surviving limb.
     */
    public function test_no_merchant_name_search_door_keeps_a_bare_name_predicate(): void
    {
        /*
         * THREE DOORS, NOT FOUR, AND THE REASON IS STATED BECAUSE A REVIEW HAD TO INFER IT.
         * `ProductDataTable::dataTable()` is deliberately absent: its category, brand and label
         * filters each contain the literal `'name', 'like'` for the RELATED model, so including it
         * would fire on predicates that have nothing to do with the product's own name. The list
         * door therefore has the positive census above and no companion here -- which is a real
         * asymmetry rather than an oversight, and the harness's `filterColumn` mutation is what
         * covers it.
         */
        $doors = [
            'app/Http/Controllers/Api/DashboardController.php' => 'searchProductsByName',
            'app/Http/Controllers/ProductController.php' => 'searchProducts',
            'app/Http/Controllers/MerchantSearchController.php' => 'products',
        ];

        foreach ($doors as $file => $method) {
            $body = $this->bodyOf($file, $method);

            foreach (["'name', 'LIKE'", "'name', 'like'", '"name", "LIKE"', '"name", "like"'] as $spelling) {
                $this->assertStringNotContainsString($spelling, $body, sprintf(
                    '%s::%s() still carries a bare name predicate (%s). The folded limb is added '
                    . 'beside it, so the old one must go or the door answers twice — once with the '
                    . 'fold and once without it.',
                    $file, $method, $spelling
                ));
            }
        }
    }

    /**
     * ONE METHOD'S COMMENT-STRIPPED BODY, BY NAME.
     *
     * `ScansPhpMethods::methodsIn()` returns a LIST of `{name, body}`, not a map -- the first
     * version of this census read it as a map, so every lookup answered `null`, the premise
     * assertion fired and the two census cases were RED AGAINST A CORRECT FIX. That is the
     * harmless direction; the same mistake behind a `?? ''` and a `str_contains` would have been
     * a census that finds nothing and reports success. The count is asserted because a name that
     * resolves twice means the body being measured is whichever one came last.
     */
    private function bodyOf(string $file, string $method): string
    {
        $bodies = [];

        foreach ($this->methodsIn($file) as $entry) {
            if ($entry['name'] === $method) {
                $bodies[] = $entry['body'];
            }
        }

        $this->assertCount(1, $bodies, sprintf(
            'premise: %s::%s() resolves to exactly one body (found %d). A rename needs this '
            . 'census updated, not deleted.',
            $file, $method, count($bodies)
        ));

        return $bodies[0];
    }
}
