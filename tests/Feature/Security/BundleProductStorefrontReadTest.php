<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`), THIRD HALF — THE HISTORICAL BUNDLE **READ**.
 * ==============================================================================================
 *
 * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:258`, 04-A —
 * «باقات ثابتة ومرنة ومنتجات مكملة.»
 *
 * `BundleProductOwnershipTest` closed the ROW question (whose `bundle_products` row may I edit).
 * `BundleProductMemberOwnershipTest` closed the WRITE side of the REFERENCE question (no NEW row
 * may name a product the caller does not own). Both of those docblocks then say, in terms, that
 * the READ is still open: *"a `bundle_products` row written before this guard existed would still
 * render another tenant's products"*. **This file is that half**, and it is the one half an owner
 * decision is not needed for — `PRD-005`'s flexible-bundle and pricing halves are owner questions
 * and are not touched here.
 *
 * ----------------------------------------------------------------------------------------------
 * THE READ HAS **TWO** UNSCOPED PREDICATES IN ONE METHOD, NOT ONE, AND ONLY THE SECOND WAS ON
 * RECORD.
 *
 * `Workdo\BundleProduct\app\Providers\ViewComposer::boot()`, in full:
 *
 *     $product          = Product::where('slug',$product_slug)->where('store_id',$store->id)->first();
 *     $bundle_product   = BundleProduct::where('product_id',$product->id)->first();          // (1)
 *     $bundle_product_ids   = json_decode($bundle_product->bundle_products);
 *     $bundle_products_data = Product::whereIn('id', $bundle_product_ids)->get();            // (2)
 *
 *   **(2) IS A DISCLOSURE.** No store predicate, and `Product` is absent from
 *   `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 *   scope adds no predicate for ANY principal — `getGlobalScopes()` answering `[StoreScope]` is
 *   the wrong question. `null_tenant => 'open'` means an unresolved tenant adds nothing either,
 *   and a storefront page has no `web` principal at all. Each row is rendered by
 *   `<x-product-card>`, which prints a name, an image and a price, on a PUBLIC page.
 *
 *   **(1) IS AN INTEGRITY DEFECT AND WAS NOT RECORDED ANYWHERE.** `BundleProduct` carries no
 *   `BelongsToStore`, no `StoreScope` and no `scoped_models` entry, so the row itself is fetched
 *   by the parent product id alone. A historical row of store **B** whose `product_id` names store
 *   **A**'s product is therefore eligible on A's product page, and `first()` with no `orderBy`
 *   hands it over when it was inserted first — so B decides what A's page offers, and A's own
 *   bundle disappears. Found by reading the method for this slice rather than by a test.
 *
 * ----------------------------------------------------------------------------------------------
 * WHY A TEST CAN PASS HERE FOR THE WRONG REASON, AND WHAT THIS FILE DOES ABOUT IT.
 *
 *   * **The scope is not the check.** An "it is not visible" assertion through a plain
 *     `Product::find()` would answer against whichever tenant happens to be resolved. Every
 *     ownership fact below is read with `DB::table()` or with an explicit `store_id`.
 *   * **`Product` is `Cachable`.** The historical rows are written raw, on purpose — that is what
 *     "written before the guard existed" means — so they are read back raw too; the products
 *     themselves are created through Eloquent, which flushes.
 *   * **The foreign row must actually be handed over first.** Each case asserts that the
 *     module's own two reads DO produce the foreign member before the fix narrows it, so a case
 *     cannot pass because the fixture never reached the defect.
 */
class BundleProductStorefrontReadTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private const SLIDER_VIEW = 'bundle-product::pages.bundle_product_slider';

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableModule();
    }

    /** The production loader's own path, so the `bundle-product::` view namespace really resolves. */
    private function enableModule(): void
    {
        AddOnManager::create([
            'module' => 'BundleProduct',
            'name' => 'BundleProduct',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'bundle-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['BundleProduct']);

        foreach (glob(base_path('packages/workdo/BundleProduct/src/database/migrations/*.php')) ?: [] as $file) {
            (require $file)->up();
        }

        $this->assertTrue(Schema::hasTable('bundle_products'), 'premise: the module migrations ran');
        $this->assertTrue(view()->exists(self::SLIDER_VIEW),
            'premise: the vendored slider view does not resolve, so nothing below renders the '
            . 'members and every assertion would hold either way');
    }

    private function productIn(Store $store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . $this->uniqueFixtureRef(),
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
     * `$memberIds` is stored exactly as given — the controller's `json_encode($request->bundle_products)`
     * over a form's `bundle_products[]` yields STRINGS, and the column is a `string`, so a member
     * id arrives at the reader as `"7"` and not `7`.
     */
    private function historicalRow(int $storeId, int $createdBy, int $parentId, array $memberIds): int
    {
        return (int) DB::table('bundle_products')->insertGetId([
            'product_id' => $parentId,
            'bundle_products' => json_encode(array_map('strval', $memberIds)),
            'created_by' => $createdBy,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * THE MODULE'S OWN TWO READS, REPRODUCED — this is what the vendored composer hands the view.
     *
     * Reproduced rather than driven, because the vendored composer is bound to
     * `front_end.pages.product-detail` behind `module_is_active()`, which resolves its principal
     * from `Auth::check()` first and so answers false for the anonymous shopper this read is about.
     * `test_the_vendored_composer_still_reads_both_without_a_store_predicate` pins both expressions
     * against the vendored source, so an upstream change reddens this file instead of leaving it
     * measuring something the product no longer does.
     */
    private function asTheModuleHandsIt(Product $parent): Collection
    {
        $row = DB::table('bundle_products')->where('product_id', $parent->id)->first();

        if ($row === null) {
            return collect();
        }

        return Product::whereIn('id', (array) json_decode($row->bundle_products))->get();
    }

    /** The members the real view factory will actually render, after every registered composer. */
    private function rendered(Store $store, Collection $handed): Collection
    {
        $view = view(self::SLIDER_VIEW, [
            'slug' => $store->slug,
            'bundle_products_data' => $handed,
            'store' => $store,
        ]);

        /* The very call `Illuminate\View\View::renderContents()` makes immediately before
           `getContents()`, so what it leaves in the data is what the blade prints. */
        app('view')->callComposer($view);

        return collect($view->getData()['bundle_products_data'] ?? []);
    }

    private function ids(Collection $products): array
    {
        return $products->map(fn ($product) => (int) $product->id)->values()->all();
    }

    /**
     * Put the application on the real storefront product URL.
     *
     * Matched against the application's OWN route table rather than a hand-built route, so the
     * parameter name this depends on is the one the product uses.
     */
    private function onTheProductPage(Store $store, Product $product): void
    {
        $request = Request::create('/' . $store->slug . '/product/' . $product->slug, 'GET');

        $route = app('router')->getRoutes()->match($request);

        $this->assertSame('page.product', $route->getName(),
            'premise: the storefront product URL no longer resolves to `page.product`, so the '
            . 'parameter the fix reads may not be the one the product passes');

        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE PREMISES

    /** Both unscoped reads are still in the vendored file, spelled as this file reproduces them. */
    public function test_the_vendored_composer_still_reads_both_without_a_store_predicate(): void
    {
        $source = $this->sourceWithoutComments(
            'packages/workdo/BundleProduct/src/app/Providers/ViewComposer.php'
        );

        $this->assertStringContainsString("BundleProduct::where('product_id',\$product->id)->first()", $source,
            'read (1) — the vendored ROW lookup has changed. It had no `store_id` predicate, which '
            . 'is why another tenant\'s bundle row could be chosen for this store\'s product page.');

        $this->assertStringContainsString("Product::whereIn('id', \$bundle_product_ids)->get()", $source,
            'read (2) — the vendored MEMBER lookup has changed. It had no `store_id` predicate, '
            . 'which is why another tenant\'s products could be rendered on a public page.');
    }

    /**
     * THE SURFACE IS ANONYMOUSLY REACHABLE, which is what makes this a public disclosure rather
     * than a merchant-to-merchant one — AND THIS IS A SOURCE READING, NOT A DRIVEN REQUEST.
     *
     * The guard's docblock and `PRD-005`'s row both call the slider a PUBLIC page. That rests on
     * `module_is_active()`, and CLAUDE.md records a trap that points the other way: *"it resolves
     * its principal from `Auth::check()` first, so from a test body with nobody signed in it
     * returns false"*. If that applied here the slider would never render for a shopper and the
     * severity would be wrong. **It does not apply.** Read in this pass: the helper branches on
     * `request()->route('storeSlug') || request()->route('slug')` FIRST and, in that branch,
     * resolves the STORE OWNER's plan — `Auth::` appears only in the `else`, the no-slug branch.
     * Every storefront route carries `storeSlug`, so reachability depends on the store owner's
     * plan and on nothing about the visitor.
     *
     * Pinned by shape rather than driven: a driven case would need a `plans` fixture and would
     * then be measuring the module's gate, not this containment. If the helper is restructured,
     * this reddens and the severity claim gets re-read.
     */
    public function test_the_storefront_gate_does_not_depend_on_a_principal(): void
    {
        $helper = $this->sourceWithoutComments('app/Helper/helper.php');

        $start = strpos($helper, 'function module_is_active(');
        $this->assertNotFalse($start, 'premise: `module_is_active()` is no longer in the helper');

        /* BOUNDED TO THE FUNCTION, not to a character count: a window too short would fail in the
           safe direction but for the wrong reason, and one too long would read the NEXT helper's
           `Auth::` call as this one's. `helper.php` declares every helper inside
           `if (! function_exists('name'))`, so the next `function_exists(` after this declaration
           is where the next helper begins.

           NOT `strpos($helper, 'function ')`, WHICH WAS THE FIRST DRAFT AND WAS CAUGHT BY THE
           ASSERTION BELOW: `module_is_active()` contains a `function () use ($store)` CLOSURE (the
           `Cache::remember` around the owner lookup), so that bound cut the body off before the
           `Auth::check()` limb and the ordering would have been measured over the wrong text. The
           premise is here precisely because a bounded window can be bounded wrongly. */
        $next = strpos($helper, 'function_exists(', $start);
        $body = $next === false ? substr($helper, $start) : substr($helper, $start, $next - $start);

        $this->assertStringContainsString('ActivatedModule(', $body,
            'premise: the extracted body does not reach the end of `module_is_active()`, so the '
            . 'ordering measured below is over the wrong text');

        $slugBranch = strpos($body, "request()->route('storeSlug') || request()->route('slug')");
        $elseBranch = strpos($body, 'Auth::check()');

        $this->assertNotFalse($slugBranch,
            'the slug branch has changed shape; re-read whether a storefront page still reaches '
            . 'the module without a principal');
        $this->assertNotFalse($elseBranch, 'premise: the `Auth::check()` limb is gone');

        $this->assertLessThan($elseBranch, $slugBranch,
            '`Auth::check()` now precedes the storeSlug branch, so the storefront gate may depend '
            . 'on the visitor after all — re-measure the severity of this read before quoting '
            . '"public page" anywhere');
    }

    /** The blade prints the key the fix rewrites, so rewriting it is the whole of the control. */
    public function test_the_vendored_slider_prints_the_key_the_fix_rewrites(): void
    {
        $blade = (string) file_get_contents(base_path(
            'packages/workdo/BundleProduct/src/resources/views/pages/bundle_product_slider.blade.php'
        ));

        /* Blade comments, per CLAUDE.md: a census that reads them can be satisfied by prose. */
        $blade = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);

        $this->assertStringContainsString('@foreach ($bundle_products_data as $product)', $blade,
            'the slider no longer iterates `bundle_products_data`, so narrowing that key narrows '
            . 'nothing');
        $this->assertStringContainsString('@if (count($bundle_products_data) > 0)', $blade,
            'the slider no longer suppresses itself on an empty member list, so an all-foreign '
            . 'historical row would render an empty section rather than nothing');
    }

    // ═══════════════════════════════════════════════════════════════════════ THE DISCLOSURE — (2)

    /**
     * A HISTORICAL ROW'S FOREIGN MEMBER IS NOT RENDERED ON THIS STORE'S PUBLIC PRODUCT PAGE.
     *
     * The row is store A's own, so no row guard refuses it and the merchant list screen shows it;
     * it names one of A's products and one of B's, which is what a pre-guard write could do.
     */
    public function test_a_historical_members_foreign_product_is_not_rendered(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'Bundle Parent');
        $mine = $this->productIn($storeA, 'My Member');
        $theirs = $this->productIn($storeB, 'Their Member');

        $this->assertSame((int) $storeB->id,
            (int) DB::table('products')->where('id', $theirs->id)->value('store_id'),
            'premise: the decoy product is not store B\'s');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $mine->id, (int) $theirs->id]);

        $handed = $this->asTheModuleHandsIt($parent);

        $this->assertContains((int) $theirs->id, $this->ids($handed),
            'premise: the vendored read did not hand over the foreign product, so this case would '
            . 'pass whether or not the fix exists');

        $onPage = $this->ids($this->rendered($storeA, $handed));

        $this->assertNotContains((int) $theirs->id, $onPage,
            'another tenant\'s product is still rendered on this store\'s public product page');
        $this->assertContains((int) $mine->id, $onPage,
            'the store\'s own bundle member was dropped too, so the fix is a removal of the '
            . 'feature rather than a tenant predicate');
    }

    /** An all-foreign historical row renders NOTHING, not an empty section. */
    public function test_an_all_foreign_historical_row_renders_no_member_at_all(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'Bundle Parent');
        $theirsOne = $this->productIn($storeB, 'Their One');
        $theirsTwo = $this->productIn($storeB, 'Their Two');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $theirsOne->id, (int) $theirsTwo->id]);

        $handed = $this->asTheModuleHandsIt($parent);

        $this->assertCount(2, $handed, 'premise: the vendored read handed over neither product');

        $this->assertSame([], $this->ids($this->rendered($storeA, $handed)),
            'a historical row naming only another tenant\'s products still renders them');
    }

    /** A member id stored as a STRING is still recognised — the shipped form posts strings. */
    public function test_a_string_member_id_is_narrowed_the_same_way(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'Bundle Parent');
        $mine = $this->productIn($storeA, 'My Member');
        $theirs = $this->productIn($storeB, 'Their Member');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $mine->id, (int) $theirs->id]);

        $stored = (string) DB::table('bundle_products')
            ->where('product_id', $parent->id)->value('bundle_products');

        $this->assertStringContainsString('"' . $mine->id . '"', $stored,
            'premise: the fixture stored integer member ids, so the string case is untested');

        $onPage = $this->ids($this->rendered($storeA, $this->asTheModuleHandsIt($parent)));

        $this->assertSame([(int) $mine->id], $onPage,
            'a member id stored as a string was either dropped or admitted across the boundary');
    }

    /**
     * A MALFORMED STORED LIST DOES NOT 500 A PUBLIC PAGE, and does not render anything either.
     *
     * `bundle_products` is a nullable `string` with no shape constraint, and the module
     * `json_encode`s whatever the form posted — so `null`, `""`, a bare scalar and a list with
     * junk in it are all states the table reaches. The re-resolving arm reads the column itself,
     * so it is the arm that meets them; a throw here would be a 500 on a storefront product page.
     */
    public function test_a_malformed_stored_member_list_renders_nothing_and_does_not_throw(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'Bundle Parent');
        $mine = $this->productIn($store, 'My Member');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id, [(int) $mine->id]);
        $this->onTheProductPage($store, $parent);

        foreach ([null, '', 'not json', '"7"', '7', '[]', '["all",{"a":1},null,true]'] as $stored) {
            DB::table('bundle_products')
                ->where('product_id', $parent->id)
                ->update(['bundle_products' => $stored]);

            $this->assertSame([], $this->ids($this->rendered($store, collect())),
                'a stored member list of ' . var_export($stored, true) . ' produced members. Every '
                . 'one of these is a state the column can hold, and a junk id reaching the page '
                . 'would be a product nobody put in the bundle.');
        }

        /* AND A ZERO-PADDED ID IS NOT JUNK — the direction the first draft of `memberIds()` got
           wrong. It must still resolve, or a legitimate member vanishes. */
        DB::table('bundle_products')
            ->where('product_id', $parent->id)
            ->update(['bundle_products' => json_encode(['0' . $mine->id])]);

        $this->assertSame([(int) $mine->id], $this->ids($this->rendered($store, collect())),
            'a zero-padded member id was dropped, so a legitimate bundle lost a member');
    }

    // ══════════════════════════════════════════════════════════════════════ THE INTEGRITY — (1)

    /**
     * ANOTHER TENANT'S BUNDLE ROW DOES NOT DECIDE THIS STORE'S PRODUCT PAGE.
     *
     * Store B's historical row names store A's product as its parent and is inserted FIRST, so the
     * vendored `BundleProduct::where('product_id', …)->first()` hands B's row over and A's own row
     * — inserted second, with its own members — is never consulted.
     */
    public function test_another_tenants_bundle_row_does_not_decide_this_stores_page(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'Bundle Parent');
        $mine = $this->productIn($storeA, 'My Member');
        $theirs = $this->productIn($storeB, 'Their Member');

        $foreignRow = $this->historicalRow((int) $storeB->id, (int) $merchantB->id, (int) $parent->id,
            [(int) $theirs->id]);
        $ownRow = $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $mine->id]);

        $this->assertLessThan($ownRow, $foreignRow,
            'fixture: store B\'s row is not the earlier one, so `first()` would pick store A\'s '
            . 'anyway and this case would prove nothing');

        $handed = $this->asTheModuleHandsIt($parent);

        $this->assertSame([(int) $theirs->id], $this->ids($handed),
            'premise: the vendored row lookup did not pick store B\'s row, so the defect this '
            . 'case is about was not reached');

        $this->onTheProductPage($storeA, $parent);

        $onPage = $this->ids($this->rendered($storeA, $handed));

        $this->assertNotContains((int) $theirs->id, $onPage,
            'store B\'s product is on store A\'s public product page');
        $this->assertSame([(int) $mine->id], $onPage,
            'store A\'s OWN bundle row was not used, so another tenant\'s row still decides — or '
            . 'suppresses — what this store\'s product page offers');
    }

    // ═══════════════════════════════════════════════════════════════════ CONTROLS AND FAIL-CLOSED

    /** AN ORDINARY SINGLE-TENANT BUNDLE IS UNCHANGED, member for member and in the same order. */
    public function test_an_ordinary_bundle_is_left_exactly_as_it_was(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'Bundle Parent');
        $first = $this->productIn($store, 'Member One');
        $second = $this->productIn($store, 'Member Two');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $first->id, (int) $second->id]);

        $handed = $this->asTheModuleHandsIt($parent);

        $this->assertSame([(int) $first->id, (int) $second->id], $this->ids($handed),
            'premise: the vendored read did not hand over both own members');

        $this->assertSame($this->ids($handed), $this->ids($this->rendered($store, $handed)),
            'a bundle every member of which belongs to this store was changed, so the fix is '
            . 'visible to a merchant who has done nothing wrong');
    }

    /** The same control on the re-resolving arm: the store's own row, reached through the route. */
    public function test_an_ordinary_bundle_is_left_as_it_was_on_the_product_page_too(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'Bundle Parent');
        $first = $this->productIn($store, 'Member One');
        $second = $this->productIn($store, 'Member Two');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $first->id, (int) $second->id]);

        $handed = $this->asTheModuleHandsIt($parent);
        $this->onTheProductPage($store, $parent);

        $this->assertEqualsCanonicalizing(
            [(int) $first->id, (int) $second->id],
            $this->ids($this->rendered($store, $handed)),
            'an ordinary bundle lost or gained a member once the request was on the real product '
            . 'page, so the re-resolving arm is not equivalent to the narrowing one'
        );
    }

    /**
     * WITH NO STORE ESTABLISHED, NOTHING RENDERS — fail closed.
     *
     * `$store` is the row the storefront resolved from the route. If a future caller renders this
     * view without it, the alternative to rendering nothing is rendering an unfiltered list.
     */
    public function test_no_resolvable_store_renders_nothing(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $parent = $this->productIn($storeA, 'Bundle Parent');
        $theirs = $this->productIn($storeB, 'Their Member');

        $this->historicalRow((int) $storeA->id, (int) $merchantA->id, (int) $parent->id,
            [(int) $theirs->id]);

        $handed = $this->asTheModuleHandsIt($parent);
        $this->assertCount(1, $handed, 'premise: nothing was handed over');

        $view = view(self::SLIDER_VIEW, [
            'slug' => $storeA->slug,
            'bundle_products_data' => $handed,
            'store' => null,
        ]);

        app('view')->callComposer($view);

        $this->assertSame([], $this->ids(collect($view->getData()['bundle_products_data'] ?? [])),
            'with no store on the view the members were rendered unfiltered');
    }

    /** A store whose own product is NOT the page's product gets nothing from the fallback arm. */
    public function test_a_member_belonging_to_no_store_is_not_rendered(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $parent = $this->productIn($store, 'Bundle Parent');
        $mine = $this->productIn($store, 'My Member');
        $orphan = $this->productIn($store, 'Orphan Member');

        DB::table('products')->where('id', $orphan->id)->update(['store_id' => null]);
        (new Product())->flushCache();

        $this->assertNull(DB::table('products')->where('id', $orphan->id)->value('store_id'),
            'premise: the orphan still has a store');

        $this->historicalRow((int) $store->id, (int) $merchant->id, (int) $parent->id,
            [(int) $mine->id, (int) $orphan->id]);

        $this->assertSame([(int) $mine->id], $this->ids($this->rendered($store, $this->asTheModuleHandsIt($parent))),
            'a product belonging to NO store was rendered as a member of this store\'s bundle. '
            . 'The storefront cart writer tolerates a NULL `store_id` for a recorded reason; this '
            . 'read deliberately does not, exactly as the J62 definition writer does not.'
        );
    }

    /**
     * THE MERCHANT LIST SCREEN WAS A NAMED RESIDUAL AND IS NOW CLOSED — AND THIS CASE IS KEPT,
     * REWRITTEN TO ASSERT THE PROPERTY IN **BOTH** DIRECTIONS RATHER THAN DELETED.
     *
     * What it said when it was written, and it was true: `Workdo\BundleProduct\DataTables\BundleProductData::dataTable()`
     * renders BOTH columns of the merchant's own list with a bare `\App\Models\Product::find()`
     * per id and prints the name it finds. `query()` IS store-scoped, so only the caller's own
     * `bundle_products` rows are listed — but a historical row of the caller's own store may NAME
     * another tenant's product, and that product's name was then printed in a badge on their
     * screen. It named three routes and said the third was the real one:
     *
     *   1. a vendored edit — CLAUDE.md §2 forbids it;
     *   2. a data migration stripping foreign member ids from live rows — an owner decision,
     *      CLAUDE.md §2, and still the only route that would fix the DATA rather than a renderer.
     *      **It is still not taken**, and the ids are still in the table;
     *   3. **binding over the DataTable class**, which `BundleProductController::index()` takes by
     *      injection — not an edit of `packages/workdo/`, per the tenancy skill.
     *
     * **ROUTE 3 IS TAKEN (`App\DataTables\TenantScopedBundleProductData`, bound in
     * `AppServiceProvider`), AND THE TRAP IT CARRIED WAS REAL.** The skill's rule 2: a subclass
     * that calls `parent::dataTable()` and adds its own `editColumn()` **still runs every vendored
     * closure first** — yajra keeps them all — so a store-scoped replacement closure would be dead
     * code while the vendored one printed the foreign name. The method is REBUILT and the vendored
     * file pinned by hash in `tests/Unit/Packages/BundleProductRawSinksTest`. The behaviour is
     * driven in `BundleProductMerchantListReadTest`, which also found two more defects in the same
     * two lines: the PARENT cell was an unescaped raw column, and a malformed stored member list
     * was a 500 for the whole screen.
     *
     * **WHY THIS CASE STILL EXISTS.** CLAUDE.md §3 records the cheapest way to make a census pass
     * being to delete a correct, measured exemption. The vendored pins below are the direction
     * that cannot be got from the host: if upstream scopes those two `find()` calls, or renames
     * them, the host rebuild has to be re-diffed against the new file, and the only thing that can
     * say so is a pin on the vendored source. The host pins are the other direction — the
     * containment is registered and does not delegate. Neither half is a severity claim: the
     * reader is a signed-in merchant holding `Manage Bundle Product` in their own store, not the
     * anonymous visitor the storefront half was about.
     */
    public function test_the_merchant_list_screens_member_names_are_contained_in_both_directions(): void
    {
        $source = $this->sourceWithoutComments(
            'packages/workdo/BundleProduct/src/DataTables/BundleProductData.php'
        );

        // ── direction one: the vendored reads this containment was written against are still there

        $this->assertStringContainsString('$bundleProduct = \App\Models\Product::find($productId);', $source,
            'the vendored DataTable no longer resolves each MEMBER by a bare id. If upstream has '
            . 'scoped it, the host rebuild in App\DataTables\TenantScopedBundleProductData has to '
            . 'be re-diffed against the new method — re-read both before changing either.');

        $this->assertStringContainsString('$pro = \App\Models\Product::find($product->product_id);', $source,
            'the vendored DataTable no longer resolves the PARENT product by a bare id either; '
            . 'same disposition, and a historical row\'s parent can be another tenant\'s product '
            . 'exactly as a member can');

        $this->assertStringContainsString("->where('store_id',getCurrentStore())", $source,
            'premise: the DataTable\'s own `query()` is no longer store-scoped, which would make '
            . 'this a far wider finding than the cell-level one that was closed — re-measure it');

        // ── direction two: the host containment is registered, and it does not delegate

        $provider = $this->sourceWithoutComments('app/Providers/AppServiceProvider.php');

        $this->assertStringContainsString(
            'bind(\Workdo\BundleProduct\DataTables\BundleProductData::class, \App\DataTables\TenantScopedBundleProductData::class)',
            $provider,
            'nothing binds the host subclass over the module\'s DataTable, so the merchant list '
            . 'residual is open again and the vendored cells are what the controller is handed'
        );

        $host = $this->sourceWithoutComments('app/DataTables/TenantScopedBundleProductData.php');

        $this->assertStringNotContainsString('parent::dataTable(', $host,
            'the host subclass delegates to the vendored `dataTable()`, which is the measured trap: '
            . 'yajra keeps every registered closure, so the vendored unscoped cells would RUN -- '
            . 'querying for nothing, and turning a malformed stored member list into a 500 for the '
            . 'whole screen. The later closure does win the printed value, so delegating is a crash '
            . 'and a waste rather than a leak'
        );

        $this->assertStringContainsString("->where('store_id', \$storeId)", $host,
            'the host rebuild no longer puts a `store_id` predicate on a product lookup, so the '
            . 'cells are unscoped again'
        );
    }

    /** The composer is registered for the vendored view BY NAME, and asserted in both directions. */
    public function test_the_containment_is_registered_for_the_vendored_slider_view(): void
    {
        $this->assertContains(
            self::SLIDER_VIEW,
            \App\View\Composers\BundleProductStorefrontScope::VIEWS,
            'the containment no longer names the view the module actually pushes'
        );

        $provider = $this->sourceWithoutComments('app/Providers/ViewServiceProvider.php');

        $this->assertStringContainsString('BundleProductStorefrontScope::VIEWS', $provider,
            'the containment class exists but nothing registers it, so the vendored read is '
            . 'unguarded again and every case above would still pass by composing it by hand');
    }
}
