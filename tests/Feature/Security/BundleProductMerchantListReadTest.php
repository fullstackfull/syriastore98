<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Security\EnablesWorkdoModules;
use Workdo\BundleProduct\DataTables\BundleProductData;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`), THE LAST OF THE HISTORICAL BUNDLE **READ** — THE MERCHANT'S
 * OWN LIST SCREEN.
 * ==============================================================================================
 *
 * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:258`, 04-A —
 * «باقات ثابتة ومرنة ومنتجات مكملة.»
 *
 * The slice ran in three parts and this is the third. `BundleProductOwnershipTest` closed the ROW
 * question (whose `bundle_products` row may I edit). `BundleProductMemberOwnershipTest` closed the
 * WRITE side of the REFERENCE question (no NEW row may name a product the caller does not own).
 * `BundleProductStorefrontReadTest` closed the PUBLIC read. Each of those left the same residual
 * in writing, and `BundleProductStorefrontReadTest::test_the_merchant_list_screens_member_names_are_contained_in_both_directions`
 * named its vehicle and the trap in it. **This file is that residual, measured and closed.**
 *
 * `PRD-005`'s flexible-bundle and pricing halves are owner questions and are not touched here.
 *
 * ----------------------------------------------------------------------------------------------
 * WHAT LEAKED, AND WHY `query()` BEING SCOPED WAS NOT ENOUGH
 *
 * `Workdo\BundleProduct\DataTables\BundleProductData::query()` IS store-scoped —
 * `$model->where('store_id', getCurrentStore())` — so a merchant lists only their OWN
 * `bundle_products` rows. That is the whole of the containment the vendored class has, and it
 * answers the wrong question: **a row of the caller's own store may NAME another tenant's
 * product**, which is exactly what a pre-guard write could do and what the rows written before
 * `BundleProductMemberOwnershipGuard` existed still do. Both of the class's `editColumn` closures
 * then resolve those names with a BARE id:
 *
 *     ->editColumn('product_id', function ($product) {
 *         $pro = \App\Models\Product::find($product->product_id);          // (1) THE PARENT
 *         return $pro ? $pro->name : '';
 *     })
 *     ->editColumn('bundle_products', function ($product) {
 *         foreach (json_decode($product->bundle_products) as $productId) {
 *             $bundleProduct = \App\Models\Product::find($productId);      // (2) EACH MEMBER
 *             ...htmlspecialchars($bundleProduct->name)...
 *         }
 *     })
 *
 * `Product` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and the scope adds NO predicate for any principal — `getGlobalScopes()` answering
 * `[StoreScope]` is the wrong question — and `null_tenant => 'open'` adds nothing either. So both
 * `find()` calls reach every tenant's catalogue and the foreign product's NAME is printed in the
 * caller's list.
 *
 * THE READER IS A SIGNED-IN MERCHANT, not the anonymous visitor the storefront half was about, so
 * this is a merchant-to-merchant disclosure of a catalogue entry's name and not a public one. It
 * is still a cross-tenant read of a row written before any guard existed, which is the half of
 * `PRD-005` that needs no owner decision.
 *
 * AND THE SAME TWO LINES ARE TWO MORE DEFECTS, both fixed by the same rebuild because the method
 * had to be rebuilt anyway:
 *
 *   * **THE PARENT CELL IS AN UNESCAPED RAW COLUMN.** `product_id` is named in
 *     `rawColumns(['action','product_id','bundle_products'])` and the closure returns
 *     `$pro->name` as stored. A yajra DataTable escapes every cell that is NOT raw, so this one
 *     prints a merchant-written product name as markup — the shape of P1-SEC-80. (The member cell
 *     already called `htmlspecialchars()`; the parent cell never did.)
 *   * **A MALFORMED STORED LIST IS A 500 FOR THE WHOLE SCREEN.** `bundle_products` is a nullable
 *     `string` with no shape constraint and the module `json_encode`s whatever the form posted, so
 *     `'not json'` and a bare `'7'` are states the column reaches. `foreach (json_decode(...))`
 *     over either is a `foreach` on a non-iterable, which Laravel's handler promotes to a 500 —
 *     and one such row takes the list down for everybody in that store, the row's owner included.
 *
 * ----------------------------------------------------------------------------------------------
 * WHY A TEST HERE CAN PASS FOR THE WRONG REASON, AND WHAT THIS FILE DOES ABOUT IT
 *
 *   * **No WorkDo module loads in a test run** unless an `add_on_managers` row is inserted, so a
 *     test that "drives the list" may never reach the module at all. `enable()` goes through the
 *     production loader and then asserts the module's routes really resolve.
 *   * **The scope is not the check.** Every ownership fact is read with `DB::table()` or with an
 *     explicit `store_id`, never with a plain `Product::find()`, which would answer against
 *     whichever tenant happens to be resolved.
 *   * **The historical rows are written RAW on purpose** — that is what "written before the guard
 *     existed" means — and `BundleProduct` is `Cachable`, so they are read back raw too. The
 *     products themselves are created through Eloquent, which flushes.
 *   * **The foreign name must actually be printable first.** Every disclosure case asserts that
 *     the vendored closure's own expression — `Product::find($id)->name` with no predicate — DOES
 *     resolve the foreign name before the fix narrows it, so a case cannot pass because the
 *     fixture never reached the defect.
 *   * **The Yajra trap is driven, not assumed.** A subclass that called `parent::dataTable()` and
 *     added its own `editColumn()` would still run every vendored closure (yajra keeps them all),
 *     so the vendored unscoped `Product::find()` would query for nothing and a malformed stored
 *     member list would still be a 500 for the whole screen. Corrected 2026-12-03 against vendor
 *     source: the scoped closure would NOT be dead code and the foreign name would NOT be printed,
 *     because `DataProcessor::editColumns()` runs every closure and the LATER one wins the value.
 *     `test_the_rebuilt_method_does_not_run_the_vendored_closures` asserts the rebuild in both
 *     directions.
 */
final class BundleProductMerchantListReadTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private const URI = '/bundle-product';

    /** A name that executes if it is printed raw and is harmless text if it is escaped. */
    private const HOSTILE = '<img src=x onerror=alert(1)>';

    private function enable(): void
    {
        $failed = $this->enableWorkdoModules(['BundleProduct']);

        $this->assertTrue(Schema::hasTable('bundle_products'),
            'premise: the module migrations did not run. Failed: ' . implode('; ', $failed));

        $this->assertNotEmpty(
            array_filter(Route::getRoutes()->getRoutes(),
                fn ($r) => str_starts_with(ltrim($r->getActionName(), '\\'), 'Workdo\\BundleProduct\\')),
            'premise: BundleProduct is not loaded, so this test would reach nothing. Failed migrations: '
            . implode('; ', $failed)
        );
    }

    /**
     * The plan entitlement `PlanModuleCheck:BundleProduct` demands, and the permission the
     * vendored `index()` demands. Without both, the route answers a redirect and a "the name is
     * not in the body" assertion would pass because the body is a redirect.
     */
    private function entitle(User $user): void
    {
        $planId = DB::table('plans')->insertGetId([
            'name' => 'bundle-plan-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'modules' => 'BundleProduct', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $user->plan_id = $planId;
        $user->save();

        foreach (array_unique(array_filter([(int) $user->id, (int) $user->created_by])) as $id) {
            if (! DB::table('user_active_modules')->where('user_id', $id)->where('module', 'BundleProduct')->exists()) {
                DB::table('user_active_modules')->insert([
                    'user_id' => $id, 'module' => 'BundleProduct',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            app()->forgetInstance("lynomia.activated_modules.owner.{$id}");
        }

        $this->grantPermission($user, 'Manage Bundle Product');
    }

    private function productIn(Store $store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug('p') . '-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 100.00,
            'track_stock' => 0,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /**
     * A `bundle_products` row as the pre-guard product wrote it: raw, so no host control sees it.
     *
     * `$memberIds` is stored exactly as the shipped form would: `json_encode($request->bundle_products)`
     * over a `bundle_products[]` field yields STRINGS, and the column is a `string`, so a member id
     * arrives at the reader as `"7"` and not `7`.
     */
    private function historicalRow(int $storeId, int $createdBy, int $parentId, array $memberIds): int
    {
        $id = (int) DB::table('bundle_products')->insertGetId([
            'product_id' => $parentId,
            'bundle_products' => json_encode(array_map('strval', $memberIds)),
            'created_by' => $createdBy,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->flushBundleCache();

        return $id;
    }

    /**
     * `Workdo\BundleProduct\app\Models\BundleProduct` is `Cachable`, and the vendored `query()`
     * reads it through Eloquent. CLAUDE.md: a raw `DB::table()->write()` leaves Eloquent reads
     * serving the pre-write row, and under `CACHE_STORE=array` it lives for the rest of the test --
     * three measured false readings. The rows here are written raw ON PURPOSE (that is what
     * "written before the guard existed" means), so every raw write is followed by this.
     */
    private function flushBundleCache(): void
    {
        (new \Workdo\BundleProduct\app\Models\BundleProduct())->flushCache();
    }

    /** The raw body of a draw, which is what the merchant's browser parses. */
    private function drawFor(User $user): string
    {
        $response = $this->actingAs($user)->get(self::URI . '?draw=1&start=0&length=100', [
            'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
        ]);

        $this->assertSame(200, $response->getStatusCode(),
            'premise: the list did not answer, so nothing below is measuring what it renders. Body: '
            . substr(strip_tags((string) $response->getContent()), 0, 300));

        $body = (string) $response->getContent();

        $this->assertStringContainsString('"recordsTotal"', $body,
            'premise: the body is not a DataTable draw, so a name missing from it means nothing. '
            . 'Body: ' . substr(strip_tags($body), 0, 300));

        return $body;
    }

    /**
     * The `bundle_products` row, read back against the TABLE.
     *
     * `withoutGlobalScopes()` AND A RAW CONFIRMATION, and neither is decoration. CLAUDE.md records
     * the false reading this exists to refuse: a plain `find()` in a test answers against
     * whichever tenant happens to be resolved rather than against the table, and a cart test
     * reported a store-B row deleted while the raw table still held it.
     * `Workdo\BundleProduct\app\Models\BundleProduct` registers no `StoreScope` and is in no
     * `scoped_models` entry TODAY, so the call is a no-op today — it is here so that adding one
     * upstream, or in this project's config, cannot quietly change what these cases measure.
     *
     * The raw confirmation is the half that is NOT a no-op: the model is `Cachable`, these rows are
     * written raw, and a cached pre-write row is the reading this project has actually been bitten
     * by three times.
     */
    private function rowFromTheTable(int $rowId): \Workdo\BundleProduct\app\Models\BundleProduct
    {
        $raw = DB::table('bundle_products')->where('id', $rowId)->first();

        $this->assertNotNull($raw, 'premise: the row is not in the table at all');

        $row = \Workdo\BundleProduct\app\Models\BundleProduct::query()
            ->withoutGlobalScopes()
            ->findOrFail($rowId);

        $this->assertSame((int) $raw->product_id, (int) $row->getAttribute('product_id'),
            'premise: the Eloquent read disagrees with the table about this row, so it is serving a '
            . 'cached pre-write copy and every assertion below is about the wrong row');
        $this->assertSame($raw->store_id === null ? null : (int) $raw->store_id,
            $row->getAttribute('store_id') === null ? null : (int) $row->getAttribute('store_id'),
            'premise: the Eloquent read disagrees with the table about this row\'s `store_id`');
        $this->assertSame($raw->bundle_products, $row->getAttribute('bundle_products'),
            'premise: the Eloquent read disagrees with the table about this row\'s member list');

        return $row;
    }

    /** The subclass the container hands the module's controller. */
    private function hostTable(): \App\DataTables\TenantScopedBundleProductData
    {
        $table = app(BundleProductData::class);

        $this->assertInstanceOf(\App\DataTables\TenantScopedBundleProductData::class, $table,
            'premise: the container did not hand over the host subclass, so the helpers driven '
            . 'below are not the ones the product uses');

        return $table;
    }

    /**
     * THE VENDORED EXPRESSION, REPRODUCED — proof the foreign name is printable before the fix.
     *
     * Character for character `\App\Models\Product::find($id)` from both vendored closures. If
     * this does not resolve the foreign product's name, the fixture never reached the defect and
     * the refusal assertions below would pass whether or not the fix exists.
     */
    private function asTheVendoredClosureResolvesIt(int $productId): string
    {
        return (string) (\App\Models\Product::find($productId)->name ?? '');
    }

    // ═══════════════════════════════════════════════════════════════════ THE DISCLOSURE, DRIVEN

    /**
     * A HISTORICAL ROW'S FOREIGN **MEMBER** NAME IS NOT IN THE MERCHANT'S OWN LIST.
     *
     * The row is store A's own, so `query()`'s `store_id` predicate lists it and no row guard
     * refuses it; it names one of A's products and one of B's, which is what a pre-guard write
     * could do.
     */
    public function test_a_historical_rows_foreign_member_name_is_not_in_the_merchants_list(): void
    {
        $this->enable();

        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'PARENT OF MINE');
        $mine = $this->productIn($storeA, 'MEMBER OF MINE');
        $theirs = $this->productIn($storeB, 'MEMBER OF THEIRS');

        $this->assertSame((int) $storeB->id,
            (int) DB::table('products')->where('id', $theirs->id)->value('store_id'),
            'premise: the decoy product is not store B\'s');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $mine->id, (int) $theirs->id]);

        $this->assertSame('MEMBER OF THEIRS', $this->asTheVendoredClosureResolvesIt((int) $theirs->id),
            'premise: the vendored closure\'s own expression did not resolve the foreign name, so '
            . 'this case would pass whether or not the fix exists');

        $this->entitle($merchantA);

        $body = $this->drawFor($merchantA->fresh());

        $this->assertStringNotContainsString('MEMBER OF THEIRS', $body,
            'another tenant\'s product NAME is still printed in this merchant\'s bundle list, out '
            . 'of a `bundle_products` row written before the member guard existed');

        $this->assertStringContainsString('MEMBER OF MINE', $body,
            'the store\'s OWN bundle member was dropped too, so the fix is a removal of the '
            . 'feature rather than a tenant predicate');
    }

    /**
     * A HISTORICAL ROW'S FOREIGN **PARENT** NAME IS NOT IN THE LIST EITHER.
     *
     * `product_id` comes off the request in exactly the same way as the member list, so a
     * pre-guard write could name another tenant's product as the bundle's PARENT while the row
     * itself landed in the caller's own store. `query()` lists it; the `product_id` closure then
     * printed the foreign name — unescaped, because that column is raw.
     */
    public function test_a_historical_rows_foreign_parent_name_is_not_in_the_merchants_list(): void
    {
        $this->enable();

        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $theirParent = $this->productIn($storeB, 'PARENT OF THEIRS');
        $mine = $this->productIn($storeA, 'MEMBER OF MINE');

        $rowId = $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $theirParent->id,
            [(int) $mine->id]);

        $this->assertSame((int) $storeA->id,
            (int) DB::table('bundle_products')->where('id', $rowId)->value('store_id'),
            'premise: the row is not store A\'s, so `query()` would not list it and this case '
            . 'would prove nothing');

        $this->assertSame('PARENT OF THEIRS', $this->asTheVendoredClosureResolvesIt((int) $theirParent->id),
            'premise: the vendored closure\'s own expression did not resolve the foreign parent');

        $this->entitle($merchantA);

        $body = $this->drawFor($merchantA->fresh());

        $this->assertStringNotContainsString('PARENT OF THEIRS', $body,
            'another tenant\'s product NAME is still printed as the parent of this merchant\'s '
            . 'bundle row');

        $this->assertStringContainsString('MEMBER OF MINE', $body,
            'POSITIVE CONTROL: the row is not in the draw at all, so the refusal above may only '
            . 'mean the whole bundle stopped being listed');
    }

    /**
     * THE SEARCH BOX IS A SUBSTRING ORACLE OVER THE FOREIGN NAME, AND THE CELL FIX DOES NOT CLOSE IT.
     *
     * Found by `tenant-authz-reviewer` on this very diff, which is the point: the printed name was
     * contained and the *question* was not. `filterColumn('product_id', …)` was kept verbatim from
     * the vendored class on the stated grounds that yajra attaches it with `addNestedWhereQuery`
     * and so "can only ever narrow the already-scoped `query()`". That is true ABOUT ROWS and
     * irrelevant to the leak: narrowing is itself the answer. The row either comes back or it does
     * not, so `recordsFiltered` answers *"does store B's product name contain <kw>"* for any
     * historical row of the caller's own store, and iterating keywords rebuilds exactly the name
     * `parentNameFor()` refuses to print.
     *
     * `whereHas('product', …)` reaches `Product`, which is ABSENT from `config/tenancy.php`'s
     * `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the subquery carries no
     * `store_id` for ANY principal — the same reason the cells needed a predicate.
     *
     * Driven through the GLOBAL search box, not a per-column one: `QueryDataTable::globalSearch()`
     * rejects a column only when it is blacklisted AND has no filterColumn, then calls
     * `applyFilterColumn()`, so the box a merchant actually types in reaches this closure.
     *
     * The positive control is load-bearing twice over: it proves the search channel still works at
     * all (otherwise a predicate that broke search entirely would read as a fix), and it proves the
     * fix is a TENANT predicate rather than a blanket refusal of parent-name search.
     */
    public function test_the_search_box_does_not_answer_questions_about_a_foreign_parents_name(): void
    {
        $this->enable();

        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $theirParent = $this->productIn($storeB, 'FOREIGNPARENTXYZ');
        $mine = $this->productIn($storeA, 'MEMBER OF MINE');

        $rowId = $this->historicalRow((int) $storeA->id, (int) $merchantA->id,
            (int) $theirParent->id, [(int) $mine->id]);

        $this->assertSame((int) $storeA->id,
            (int) DB::table('bundle_products')->where('id', $rowId)->value('store_id'),
            'premise: the row is not store A\'s, so `query()` would not list it and nothing '
            . 'below measures the search channel');

        $this->assertSame('FOREIGNPARENTXYZ',
            $this->asTheVendoredClosureResolvesIt((int) $theirParent->id),
            'premise: the vendored expression did not resolve the foreign parent, so there is no '
            . 'name for the search box to answer about');

        $this->entitle($merchantA);

        $this->assertSame(0, $this->filteredCountFor($merchantA->fresh(), 'FOREIGNPARENTXYZ'),
            'the search box answered a question about ANOTHER tenant\'s product name: the row came '
            . 'back for a keyword that appears only in store B\'s `products.name`, so the name is '
            . 'recoverable substring by substring even though the cell no longer prints it');
    }

    /**
     * THE POSITIVE CONTROL, AND IT IS A SEPARATE TEST FOR A MEASURED REASON.
     *
     * Without this case the one above passes just as well if the predicate breaks parent-name
     * search outright, which would be a different defect wearing the fix's clothes. The first
     * version of the predicate was validated against exactly that risk and the control caught it.
     *
     * IT CANNOT SHARE A TEST METHOD WITH THE REFUSAL. Yajra binds its request reader
     * (`Yajra\DataTables\Utilities\Request`) as a container SINGLETON, and the container is not
     * rebuilt between two `$this->get()` calls inside one test method -- so a second draw reuses
     * the FIRST draw's parsed `search[value]`. Measured: with `$keyword = 'OWNPARENTXYZ'` the
     * emitted SQL bound `%FOREIGNPARENTXYZ%`, and the control therefore failed against a CORRECT
     * predicate. That is the memoised-container pollution `systematic-debugging`'s
     * `root-cause-tracing.md` names for this codebase, and it reads exactly like a broken fix.
     * One draw per test.
     */
    public function test_the_search_box_still_finds_the_merchants_own_parent_name(): void
    {
        $this->enable();

        [$merchantA, $storeA] = $this->makeTenant();

        $ownParent = $this->productIn($storeA, 'OWNPARENTXYZ');
        $mine = $this->productIn($storeA, 'MEMBER OF MINE');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $ownParent->id,
            [(int) $mine->id]);

        $this->entitle($merchantA);

        $this->assertSame(1, $this->filteredCountFor($merchantA->fresh(), 'OWNPARENTXYZ'),
            'the tenant predicate on the parent-name filter refuses the merchant\'s OWN parent '
            . 'too, so searching the list by product name no longer works at all');
    }

    /**
     * `recordsFiltered` for one global-search draw.
     *
     * The column set is spelled out because `globalSearch()` iterates the REQUEST's columns, not
     * `getColumns()`: a draw that declares no searchable `product_id` never reaches the closure
     * under test and would make this case vacuous in the safe direction.
     */
    private function filteredCountFor(User $user, string $keyword): int
    {
        $query = http_build_query([
            'draw' => 1,
            'start' => 0,
            'length' => 100,
            'columns' => [
                ['data' => 'product_id', 'name' => 'product_id', 'searchable' => 'true',
                    'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
                ['data' => 'bundle_products', 'name' => 'bundle_products', 'searchable' => 'true',
                    'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
            ],
            'search' => ['value' => $keyword, 'regex' => 'false'],
        ]);

        $response = $this->actingAs($user)->get(self::URI . '?' . $query, [
            'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
        ]);

        $this->assertSame(200, $response->getStatusCode(),
            'premise: the search draw did not answer. Body: '
            . substr(strip_tags((string) $response->getContent()), 0, 300));

        $body = (string) $response->getContent();
        $decoded = json_decode($body, true);

        $this->assertIsArray($decoded, 'premise: the search draw is not JSON. Body: '
            . substr(strip_tags($body), 0, 300));
        $this->assertArrayHasKey('recordsFiltered', $decoded,
            'premise: the draw carries no `recordsFiltered`, so a count of 0 means nothing. Body: '
            . substr(strip_tags($body), 0, 300));

        return (int) $decoded['recordsFiltered'];
    }

    /** A member id stored as a STRING is narrowed the same way — the shipped form posts strings. */
    public function test_a_string_member_id_is_narrowed_the_same_way(): void
    {
        $this->enable();

        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'PARENT OF MINE');
        $mine = $this->productIn($storeA, 'MEMBER OF MINE');
        $theirs = $this->productIn($storeB, 'MEMBER OF THEIRS');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $mine->id, (int) $theirs->id]);

        $stored = (string) DB::table('bundle_products')
            ->where('product_id', $parent->id)->value('bundle_products');

        $this->assertStringContainsString('"' . $theirs->id . '"', $stored,
            'premise: the fixture stored integer member ids, so the string case is untested');

        $this->entitle($merchantA);

        $body = $this->drawFor($merchantA->fresh());

        $this->assertStringNotContainsString('MEMBER OF THEIRS', $body,
            'a member id stored as a STRING was admitted across the tenant boundary');
        $this->assertStringContainsString('MEMBER OF MINE', $body,
            'a member id stored as a STRING was dropped, so a legitimate bundle lost a member');
    }

    // ═══════════════════════════════════════════════════════════════ CONTROLS AND FAIL-CLOSED

    /** AN ORDINARY SINGLE-TENANT BUNDLE IS UNCHANGED — the parent name and both member names. */
    public function test_an_ordinary_bundle_is_left_exactly_as_it_was(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $first = $this->productIn($store, 'ORDINARY MEMBER ONE');
        $second = $this->productIn($store, 'ORDINARY MEMBER TWO');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $first->id, (int) $second->id]);

        $this->entitle($merchant);

        $body = $this->drawFor($merchant->fresh());

        $this->assertStringContainsString('ORDINARY PARENT', $body,
            'a bundle every part of which belongs to this store lost its parent name, so the fix '
            . 'is visible to a merchant who has done nothing wrong');
        $this->assertStringContainsString('ORDINARY MEMBER ONE', $body, 'the first own member was dropped');
        $this->assertStringContainsString('ORDINARY MEMBER TWO', $body, 'the second own member was dropped');

        $this->assertStringContainsString('badge rounded f-w-600 bg-light-success', $body,
            'the module\'s own badge markup is gone, so the rebuild escaped the module\'s HTML '
            . 'along with the data it interpolates');
    }

    /**
     * A MERCHANT-WRITTEN PARENT NAME DOES NOT REACH THE LIST AS MARKUP.
     *
     * `product_id` is a RAW column and the vendored closure returned the stored name as it was.
     * The member cell already called `htmlspecialchars()`; this one never did.
     */
    public function test_a_hostile_parent_name_is_escaped(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, self::HOSTILE);
        $member = $this->productIn($store, 'ORDINARY MEMBER ONE');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id, [(int) $member->id]);

        $this->entitle($merchant);

        $body = $this->drawFor($merchant->fresh());

        $this->assertStringNotContainsString('onerror=alert(1)>', $body,
            'a merchant-written product name reached the bundle list as executable markup: '
            . '`product_id` is declared raw and the vendored closure never escaped it');

        $this->assertStringContainsString('onerror=alert(1)&gt;', $body,
            'POSITIVE CONTROL: the escaped form of the name is not in the payload either, so the '
            . 'refusal above may only mean the row was not served at all');
    }

    /**
     * A MALFORMED STORED MEMBER LIST DOES NOT 500 THE SCREEN, and renders no member either.
     *
     * Every value below is a state the nullable `string` column reaches, because the module
     * `json_encode`s whatever the form posted. The vendored `foreach (json_decode(...))` is a
     * `foreach` on a non-iterable for four of them.
     */
    public function test_a_malformed_stored_member_list_does_not_break_the_list(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $member = $this->productIn($store, 'ORDINARY MEMBER ONE');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id, [(int) $member->id]);
        $this->entitle($merchant);

        foreach ([null, '', 'not json', '"7"', '7', '[]', '["all",{"a":1},null,true]'] as $stored) {
            DB::table('bundle_products')
                ->where('product_id', $parent->id)
                ->update(['bundle_products' => $stored]);

            $this->flushBundleCache();

            $body = $this->drawFor($merchant->fresh());

            $this->assertStringContainsString('ORDINARY PARENT', $body,
                'a stored member list of ' . var_export($stored, true) . ' took the whole list '
                . 'down — the parent row is not even listed any more. Every one of these is a '
                . 'state the column can hold.');

            $this->assertStringNotContainsString('ORDINARY MEMBER ONE', $body,
                'a stored member list of ' . var_export($stored, true) . ' produced a member '
                . 'nobody put in the bundle');
        }

        /* AND A ZERO-PADDED ID IS NOT JUNK — it must still resolve, or a legitimate member
           vanishes. `filter_var(..., FILTER_VALIDATE_INT)` rejects `"07"`; `ctype_digit` does not. */
        DB::table('bundle_products')
            ->where('product_id', $parent->id)
            ->update(['bundle_products' => json_encode(['0' . $member->id])]);

        $this->flushBundleCache();

        $this->assertStringContainsString('ORDINARY MEMBER ONE', $this->drawFor($merchant->fresh()),
            'a zero-padded member id was dropped, so a legitimate bundle lost a member');
    }

    /**
     * A ROW WHOSE `store_id` SAYS NOTHING PRINTS NO NAME AT ALL — fail closed.
     *
     * `query()`'s predicate means such a row is not normally listed, so this is driven through the
     * two cell helpers rather than the route: the route is exactly what cannot reach this state,
     * and the alternative to printing nothing, for a row that cannot say whose it is, is printing
     * an unfiltered name.
     */
    public function test_a_row_with_no_store_prints_no_name(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $theirs = $this->productIn($storeB, 'MEMBER OF THEIRS');

        $rowId = $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $theirs->id]);

        DB::table('bundle_products')->where('id', $rowId)->update(['store_id' => null]);
        $this->flushBundleCache();

        $this->assertNull(DB::table('bundle_products')->where('id', $rowId)->value('store_id'),
            'premise: the row still has a store, so neither assertion below is about the storeless case');

        $row = $this->rowFromTheTable($rowId);

        $table = $this->hostTable();

        $this->assertSame('', $table->parentNameFor($row),
            'a row with no `store_id` printed a parent name. The row cannot say whose it is, so '
            . 'the only safe answer is nothing.');
        $this->assertSame([], $table->memberNamesFor($row),
            'a row with no `store_id` printed a member name');
    }

    /**
     * A ROW WHOSE `store_id` IS **ZERO** PRINTS NO NAME EITHER — AND THIS CASE EXISTS BECAUSE A
     * MUTANT SURVIVED WITHOUT IT.
     *
     * `storeIdOf()` refuses twice: NULL at the first check, and a non-positive integer at the
     * second. Only the first was driven, so replacing the second refusal with a fallback —
     * `return $storeId > 0 ? $storeId : 1;` — **survived the whole of this file and the Unit
     * suite**, and that fallback is a cross-tenant read: it would print store 1's product names
     * for a row that belongs to nobody. `bundle_products.store_id` is an `unsignedBigInteger`, so
     * zero is a value the column can hold.
     *
     * THE PREMISE BELOW IS WHAT MAKES THE CASE ABLE TO FAIL. A refusal assertion on a row whose
     * products a fallback could not find anyway proves nothing: "refused" and "not there" look
     * the same. So the products this row names must be findable by the two fallbacks a wrong
     * implementation would reach for — a hard-coded `1`, or `getCurrentStore()` — and both land on
     * this merchant's own store, whose id is asserted rather than assumed.
     */
    public function test_a_row_whose_store_is_zero_prints_no_name(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $member = $this->productIn($store, 'ORDINARY MEMBER ONE');

        $rowId = $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $member->id]);

        $this->assertSame(1, (int) $store->id,
            'premise: this is no longer the first store of a fresh `RefreshDatabase` database, so '
            . 'a hard-coded `1` fallback would not find this row\'s products and the refusal '
            . 'below could not be told apart from "there was nothing to find"');
        $this->assertSame((int) $store->id, (int) $merchant->current_store,
            'premise: `getCurrentStore()` no longer answers with this store, so the OTHER fallback '
            . 'a wrong implementation would reach for is not covered either');

        DB::table('bundle_products')->where('id', $rowId)->update(['store_id' => 0]);
        $this->flushBundleCache();

        $this->assertSame(0, (int) DB::table('bundle_products')->where('id', $rowId)->value('store_id'),
            'premise: the row\'s `store_id` is not zero, so this is not the branch being measured');

        $row = $this->rowFromTheTable($rowId);

        $this->actingAs($merchant->fresh());

        $table = $this->hostTable();

        $this->assertSame('', $table->parentNameFor($row),
            'a row whose `store_id` is ZERO printed a parent name. Zero is not a store, so the '
            . 'only safe answer is nothing — a fallback here reads another tenant\'s catalogue.');
        $this->assertSame([], $table->memberNamesFor($row),
            'a row whose `store_id` is ZERO printed a member name');

        /* AND THE CONTROL: the same row, with its real store back, DOES print — so the two
           assertions above cannot be passing because the fixture was never findable. */
        DB::table('bundle_products')->where('id', $rowId)->update(['store_id' => (int) $store->id]);
        $this->flushBundleCache();

        $restored = $this->rowFromTheTable($rowId);

        $this->assertSame('ORDINARY PARENT', $table->parentNameFor($restored),
            'CONTROL: the row does not print its parent even with its own `store_id` back, so the '
            . 'refusals above say nothing about the zero branch');
        $this->assertSame(['ORDINARY MEMBER ONE'], $table->memberNamesFor($restored),
            'CONTROL: the row does not print its member even with its own `store_id` back');
    }

    /**
     * THE SAME TWO HELPERS, ON A ROW THAT **DOES** SAY WHOSE IT IS — so the case above cannot pass
     * because the helpers answer empty for everything.
     */
    public function test_the_cell_helpers_do_answer_for_a_row_that_names_its_store(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $mine = $this->productIn($store, 'MEMBER OF MINE');
        $theirs = $this->productIn($storeB, 'MEMBER OF THEIRS');

        $rowId = $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $mine->id, (int) $theirs->id]);

        $this->assertSame((int) $storeB->id,
            (int) DB::table('products')->where('id', $theirs->id)->value('store_id'),
            'premise: the decoy product is not store B\'s, so dropping it proves nothing');

        $row = $this->rowFromTheTable($rowId);

        $table = $this->hostTable();

        $this->assertSame('ORDINARY PARENT', $table->parentNameFor($row),
            'the store\'s own parent product name is not answered, so the fail-closed case above '
            . 'proves nothing');
        $this->assertSame(['MEMBER OF MINE'], $table->memberNamesFor($row),
            'the store\'s own member was dropped, or the foreign one was kept');
    }

    /** MEMBER ORDER IS THE ORDER THE ROW STORES, not the database's. */
    public function test_member_order_is_the_stored_order(): void
    {
        $this->enable();

        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'ORDINARY PARENT');
        $first = $this->productIn($store, 'ORDINARY MEMBER ONE');
        $second = $this->productIn($store, 'ORDINARY MEMBER TWO');

        /* STORED BACKWARDS on purpose: ascending by id would be the same list either way. */
        $rowId = $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $second->id, (int) $first->id]);

        $this->assertGreaterThan((int) $first->id, (int) $second->id,
            'premise: the fixture ids are not ascending, so stored order and id order may coincide');

        $row = $this->rowFromTheTable($rowId);

        $this->assertSame(
            ['ORDINARY MEMBER TWO', 'ORDINARY MEMBER ONE'],
            $this->hostTable()->memberNamesFor($row),
            'the badges were re-ordered, which is a visible change to a merchant who chose the order'
        );
    }

    // ══════════════════════════════════════════════════════════════════ THE VEHICLE AND THE TRAP

    /** The controller is handed the HOST subclass, which is the whole of the containment. */
    public function test_the_controller_is_handed_the_host_subclass(): void
    {
        $this->enable();

        $this->assertInstanceOf(
            \App\DataTables\TenantScopedBundleProductData::class,
            app(BundleProductData::class),
            'nothing binds the host subclass over the module\'s class, so the vendored cell '
            . 'builders are what the controller gets and every case above would pass only by '
            . 'constructing the subclass by hand'
        );

        $provider = $this->sourceWithoutComments('app/Providers/AppServiceProvider.php');

        $this->assertStringContainsString(
            'bind(\Workdo\BundleProduct\DataTables\BundleProductData::class, \App\DataTables\TenantScopedBundleProductData::class)',
            $provider,
            'the binding is no longer declared by NAME in AppServiceProvider. It must be by name: '
            . 'nothing in the host loads either class, so a `::class` on the module\'s own name '
            . 'would be a fatal error while the module is off.'
        );
    }

    /**
     * THE YAJRA TRAP, ASSERTED IN BOTH DIRECTIONS.
     *
     * A subclass that called `parent::dataTable()` and added its own `editColumn()` would still
     * run every vendored closure first — yajra keeps them all — so the scoped replacement would be
     * dead code while the vendored one printed the foreign name. The tenancy skill records that
     * exact mistake "took the operator's list down" next door in Helpdesk.
     *
     * Direction one: the host method does not delegate. Direction two: the vendored closures are
     * still there to have been inherited, so this is not a pin on a method that has gone away.
     */
    public function test_the_rebuilt_method_does_not_run_the_vendored_closures(): void
    {
        $host = $this->sourceWithoutComments('app/DataTables/TenantScopedBundleProductData.php');

        $this->assertStringNotContainsString('parent::dataTable(', $host,
            'the host subclass delegates to the vendored `dataTable()`. Yajra keeps every closure '
            . 'that is registered, so the vendored unscoped `Product::find()` cells would RUN: they '
            . 'query for nothing, and a malformed stored member list becomes a 500 for the whole '
            . 'screen. (The later closure wins the printed value, so this is a crash and a waste '
            . 'rather than a leak.) Rebuild the method.');

        $vendored = $this->sourceWithoutComments(
            'packages/workdo/BundleProduct/src/DataTables/BundleProductData.php'
        );

        $this->assertStringContainsString('$bundleProduct = \App\Models\Product::find($productId);', $vendored,
            'premise: the vendored MEMBER closure no longer resolves by a bare id, so there is '
            . 'nothing left to inherit and the pin above is measuring nothing. If upstream has '
            . 'scoped it, re-read this whole file before changing it.');

        $this->assertStringContainsString('$pro = \App\Models\Product::find($product->product_id);', $vendored,
            'premise: the vendored PARENT closure no longer resolves by a bare id either');
    }

    /** `query()` stays the vendored one: its `store_id` predicate is the row-level containment. */
    public function test_the_row_level_predicate_is_still_the_vendored_one(): void
    {
        $host = $this->sourceWithoutComments('app/DataTables/TenantScopedBundleProductData.php');

        $this->assertStringNotContainsString('function query(', $host,
            'the host subclass now replaces `query()` too. The vendored one carries the '
            . '`store_id` predicate that lists only the caller\'s own rows; if it is replaced, '
            . 'that predicate has to be re-measured here rather than inherited.');

        $vendored = $this->sourceWithoutComments(
            'packages/workdo/BundleProduct/src/DataTables/BundleProductData.php'
        );

        $this->assertStringContainsString("->where('store_id',getCurrentStore())", $vendored,
            'premise: the vendored `query()` is no longer store-scoped, which makes this a far '
            . 'wider finding than the cell-level one this file closes — re-measure it');
    }
}
