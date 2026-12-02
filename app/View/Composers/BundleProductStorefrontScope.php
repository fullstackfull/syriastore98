<?php

namespace App\View\Composers;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`) — THE HISTORICAL BUNDLE **READ**, NARROWED TO THE STORE WHOSE
 * PUBLIC PAGE IS BEING RENDERED.
 * =================================================================================================
 *
 * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:258`, 04-A —
 * «باقات ثابتة ومرنة ومنتجات مكملة.»
 *
 * `App\Http\Middleware\BundleProductMemberOwnershipGuard` closed the WRITE side: no NEW
 * `bundle_products` row may name a product the caller does not own. Its own docblock then records
 * what it does not close — *"a `bundle_products` row written before this guard existed would still
 * render another tenant's products"* — and names the remaining step. This class is that step.
 *
 * -------------------------------------------------------------------------------------------------
 * THE READ HAS **TWO** UNSCOPED PREDICATES IN ONE METHOD, AND ONLY THE SECOND WAS ON RECORD.
 *
 * `Workdo\BundleProduct\app\Providers\ViewComposer::boot()`, composing
 * `front_end.pages.product-detail`:
 *
 *     $product              = Product::where('slug',$product_slug)->where('store_id',$store->id)->first();
 *     $bundle_product       = BundleProduct::where('product_id',$product->id)->first();      // (1)
 *     $bundle_product_ids   = json_decode($bundle_product->bundle_products);
 *     $bundle_products_data = Product::whereIn('id', $bundle_product_ids)->get();            // (2)
 *
 * **(2) IS THE DISCLOSURE.** No `store_id` predicate. `Product` is absent from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 * scope adds no predicate for ANY principal — `getGlobalScopes()` answering `[StoreScope]` asks
 * the wrong question — and `null_tenant => 'open'` means an unresolved tenant adds nothing either.
 * A storefront page has no `web` principal at all. Each row is then rendered by
 * `<x-product-card>`, which prints a name, an image and a price, on a page that needs no login.
 *
 * **(1) IS AN INTEGRITY DEFECT, FOUND BY READING THE METHOD FOR THIS SLICE AND MEASURED.**
 * `Workdo\BundleProduct\app\Models\BundleProduct` carries no `BelongsToStore`, no `StoreScope` and
 * no `scoped_models` entry, so the row is fetched by the parent product id alone. A historical row
 * of store **B** whose `product_id` names store **A**'s product is eligible on A's product page,
 * and `first()` with no `orderBy` hands it over when it was inserted first. Driven in
 * `BundleProductStorefrontReadTest::test_another_tenants_bundle_row_does_not_decide_this_stores_page`,
 * store B's row won and store A's own bundle was never consulted.
 *
 * =================================================================================================
 *  WHY A VIEW COMPOSER, AND NOT THE OVERRIDE VIEW THE GUARD'S DOCBLOCK NAMED
 * =================================================================================================
 *
 * `packages/workdo/` is vendored and is not edited. The guard's docblock named the other host
 * vehicle — a verbatim override at `resources/views/vendor/bundle-product/pages/bundle_product_slider.blade.php`,
 * which `ServiceProvider::loadViewsFrom()` resolves BEFORE the module's own copy (P1-SEC-75 does
 * that for two Helpdesk views). A composer is taken instead, for three reasons that are about this
 * surface and not about taste:
 *
 *   1. **An override fixes a renderer; this fixes the DATA.** The member list reaches the page
 *      through one key, so narrowing the key narrows every renderer of it — including a future
 *      theme copy of the slider, which an override of one file would not reach.
 *   2. **An override of 57 lines of swiper markup is a copy that drifts.** Its `<x-product-card>`
 *      calls and Swiper initialisation would have to be kept in step with upstream by hand, with
 *      an equality pin as the only alarm. `App\View\Composers\MarketingCardStoreText` records the
 *      same trade on a larger file and reaches the same answer.
 *   3. **An override cannot see read (1) at all.** It receives `$bundle_products_data` and nothing
 *      that says which row produced it, so the foreign-row half would have stayed open.
 *
 * A composer runs after the handler has handed its data to the view and before the view renders,
 * and `$view->with()` is the LAST writer of the key — the mechanism
 * `App\View\Composers\CampaignsTenantFilterScope` already uses in this application for the same
 * reason. Registered by NAME from `App\Providers\ViewServiceProvider`: the `bundle-product::`
 * namespace exists only while the module is loaded, and a composer for a view that never renders
 * costs nothing.
 *
 * =================================================================================================
 *  TWO ARMS, AND NEITHER OF THEM CAN WIDEN
 * =================================================================================================
 *
 * `membersFor()` answers in one of two ways and both are narrower than what the module handed over:
 *
 *   * **RE-RESOLVE** — when the request is on a storefront product URL and the store HAS its own
 *     `bundle_products` row for that product, that row is authoritative and its members are read
 *     with an explicit `store_id`. This is the arm that closes read (1).
 *   * **NARROW** — otherwise, the handed collection is filtered to the store's own products. This
 *     is the arm that closes read (2), and it is also the fallback, so a re-resolution that finds
 *     nothing CANNOT suppress a legitimate slider: it falls through to a filter of what the module
 *     already chose. A wrong re-derivation therefore costs nothing, which is why the arms are
 *     ordered this way round rather than trusting the re-derivation alone.
 *
 * **THE STORE COMES FROM THE PAGE, NEVER FROM A PRINCIPAL AND NEVER FROM REQUEST INPUT.** `$store`
 * is the row the storefront already resolved from the route (`getStore($slug)`), which is the only
 * correct answer for a storefront page: `getCurrentStore()` and `auth()->user()` read the DEFAULT
 * (`web`) guard, which is null for a shopper and — for a shopper who also holds a panel login —
 * answers for THAT MERCHANT, so either would have narrowed store A's page to store B's catalogue
 * for exactly one visitor. No principal is consulted and no permission is checked, because a
 * store's own product page shows that store's own bundle to everybody, the platform operator
 * included; there is no branch here for an operator to be refused by.
 *
 * **NOTHING IS WRITTEN AND NO HISTORICAL ROW IS CHANGED.** The foreign member ids stay in the
 * table. Removing them is a data migration over live rows, which is an owner decision, and the
 * merchant-facing residual that leaves is recorded in `BundleProductStorefrontReadTest`.
 */
final class BundleProductStorefrontScope
{
    /**
     * The one view the module pushes the member list into.
     *
     * `Workdo\BundleProduct\app\Providers\ViewComposer::boot()` renders it into the
     * `bundleproductslider` stack of `front_end.pages.product-detail`.
     */
    public const VIEWS = ['bundle-product::pages.bundle_product_slider'];

    /** The key the vendored blade iterates, pinned by test against the vendored source. */
    public const MEMBERS_KEY = 'bundle_products_data';

    public function compose(View $view): void
    {
        $view->with(self::MEMBERS_KEY, $this->membersFor($view->getData()));
    }

    /**
     * The members this store's page may show.
     *
     * SEPARATE FROM `compose()` ON PURPOSE, the same reason `CampaignsTenantFilterScope::listsFor()`
     * is: every branch can then be asserted without rendering a page whose product card needs the
     * whole storefront around it. The test drives it through the real view factory anyway
     * (`Factory::callComposer()`, the call `View::renderContents()` makes immediately before
     * `getContents()`), so the registration is measured and not assumed.
     *
     * @param  array<string, mixed>  $data  the view's own data
     */
    public function membersFor(array $data): Collection
    {
        $store = $data['store'] ?? null;

        /* FAIL CLOSED. The alternative to rendering nothing, when the page cannot say which store
           it is, is rendering an unfiltered list of every tenant's products. */
        if (! $store instanceof Store || (int) $store->getKey() <= 0) {
            return collect();
        }

        $storeId = (int) $store->getKey();

        return $this->ownRowMembers($storeId)
            ?? $this->onlyOwnedBy($storeId, $data[self::MEMBERS_KEY] ?? null);
    }

    /**
     * The store's OWN bundle row for the product this page is about, or NULL to leave the decision
     * to the narrowing arm.
     *
     * NULL — not an empty collection — whenever anything is not established: no route, no product
     * slug on it, no such product in THIS store, or no bundle row of this store for it. Each of
     * those is "I cannot improve on what the module chose", and the caller then filters what the
     * module chose, which is already safe.
     */
    private function ownRowMembers(int $storeId): ?Collection
    {
        $route = request()->route();

        if ($route === null) {
            return null;
        }

        /* The parameter the real route declares (`{storeSlug?}/product/{product_slug}`, named
           `page.product`), not `Request::segment(3)`: the module's own index is wrong for a store
           reached by a custom domain or a subdomain, where the slug is not the first segment. */
        $productSlug = $route->parameter('product_slug');

        if (! is_string($productSlug) || $productSlug === '') {
            return null;
        }

        if (! Schema::hasTable('bundle_products')) {
            return null;
        }

        /*
         * `products.slug` is not unique across tenants -- that is the whole reason the store
         * predicate belongs here and not on the slug alone.
         *
         * ELOQUENT, NOT `DB::table()`, AND THE REASON IS NOT STYLE. This is character for
         * character the module's own parent lookup (`Product::where('slug',$product_slug)
         * ->where('store_id',$store->id)`), so the re-resolution cannot disagree with the page
         * about which product it is -- which is the one way this arm could suppress a legitimate
         * slider. It also keeps the raw-entry-point inventory in `tests/Feature/Tenancy` at one
         * new site rather than two. `Product` carries no `SoftDeletes`, so the two spellings
         * select the same rows, and its `StoreScope` is inert -- the predicate above is the whole
         * tenant control, not the scope.
         */
        $parentId = (int) Product::query()
            ->where('slug', $productSlug)
            ->where('store_id', $storeId)
            ->value('id');

        if ($parentId <= 0) {
            return null;
        }

        /*
         * READ RAW, AND WITH BOTH PREDICATES.
         *
         * `store_id` is the predicate the vendored read is missing. `orderBy('id')` makes the
         * choice deterministic among this store's own rows, where the vendored `first()` was not.
         * The query builder rather than the model because `BundleProduct` is `Cachable` and these
         * rows are exactly the ones written before any host control existed.
         */
        $row = DB::table('bundle_products')
            ->where('store_id', $storeId)
            ->where('product_id', $parentId)
            ->orderBy('id')
            ->first();

        if ($row === null) {
            return null;
        }

        $ids = $this->memberIds($row->bundle_products ?? null);

        if ($ids === []) {
            return collect();
        }

        return Product::query()
            ->whereIn('id', $ids)
            ->where('store_id', $storeId)
            ->get();
    }

    /**
     * The handed collection, filtered to this store's own products.
     *
     * A member whose `store_id` is NULL is dropped. The storefront cart writer tolerates a NULL
     * `store_id` for a recorded reason; a read that decides what a PUBLIC page shows does not have
     * to inherit that, and `App\Services\Commerce\ProductBundleDefinitions` took the same decision
     * on the write side of the J62 definition.
     *
     * @param  mixed  $handed  whatever the module left under the key
     */
    private function onlyOwnedBy(int $storeId, $handed): Collection
    {
        if (! is_iterable($handed)) {
            return collect();
        }

        return collect($handed)
            ->filter(static function ($product) use ($storeId): bool {
                if (! $product instanceof Product) {
                    return false;
                }

                $owner = $product->getAttribute('store_id');

                return $owner !== null && (int) $owner === $storeId;
            })
            ->values();
    }

    /**
     * The member ids out of the stored JSON list.
     *
     * The column is a `string`, and the controller stores `json_encode($request->bundle_products)`
     * over a form's `bundle_products[]`, so the ids arrive as STRINGS. A value that is not a
     * whole positive number is dropped rather than coerced: `(int) 'all'` is 0 and `(int) '7abc'`
     * is 7, and neither is an id anybody stored.
     *
     * `ctype_digit` RATHER THAN `(string) (int) $value === $value`, which was the first draft and
     * is wrong in the direction that costs a merchant a member: it drops a zero-padded `"07"`,
     * which is a product id the module could store and which `ctype_digit` reads correctly as 7.
     * Dropping is the safe direction, so it would never have shown up as a security defect — only
     * as a member silently missing from a legitimate bundle.
     *
     * Nothing here is a tenant control: every id this returns is still put to a query carrying an
     * explicit `store_id`.
     *
     * @return array<int, int>
     */
    private function memberIds(?string $stored): array
    {
        if ($stored === null || trim($stored) === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        if (! is_array($decoded)) {
            return [];
        }

        $ids = [];

        foreach ($decoded as $value) {
            if (! is_int($value) && ! (is_string($value) && ctype_digit(trim($value)))) {
                continue;
            }

            $id = (int) trim((string) $value);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
