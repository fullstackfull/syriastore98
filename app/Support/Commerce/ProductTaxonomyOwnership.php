<?php

namespace App\Support\Commerce;

use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use Illuminate\Http\Request;

/**
 * The brand or label id a product writer may store, given the tenant that owns the product.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS EXISTS
 *
 * `products.brand_id` and `products.label_id` are plain nullable `unsignedBigInteger` columns with
 * NO foreign key (`2024_03_21_071117_add_brand_id_column_in_products_table`,
 * `2024_03_26_102706_add_label_id_column_in_products_table`), so the database refuses nothing. The
 * web twin validates them as `'brand_id' => 'nullable'` and `'label_id' => 'nullable'` and then
 * assigns `$request->brand_id` straight onto the row (`ProductController::store()`), so a merchant
 * who posts another tenant's brand id has it stored today. That is a pre-existing cross-tenant
 * REFERENCE -- the storefront then renders a foreign tenant's brand name and logo on the product --
 * and the admin API's `AddProduct()` must not reproduce it while it is being taught the two keys.
 *
 * NO GLOBAL SCOPE HELPS, AND CHECKING `getGlobalScopes()` ASKS THE WRONG QUESTION. Neither
 * `ProductBrand` nor `ProductLabel` is in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and adds NO predicate for ANY principal. A bare
 * `ProductBrand::find($id)` therefore reaches every tenant's brands, which is the same shape as the
 * `Product::find($id)` stock drain. Every predicate here is written out.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANT, NOT THE STORE, AND THAT IS DELIBERATE
 *
 * The caller passes the id SET of a tenant's stores -- `DashboardController::tenantStoreIdsOf()`,
 * the stores of the tenant that owns the store the product is being created in -- rather than one
 * store id, because this model family is the documented exception in this codebase:
 * `AddProductBrand()` and `AddProductLable()` stamp `store_id = getCurrentStore()`, the CALLER's
 * `users.current_store`, which is NOT required to equal the `store_id` the request names. A merchant
 * with two stores can therefore legitimately hold a brand whose `store_id` differs from the store
 * they are creating a product in, and the sibling writers (`UpdateProductBrand`,
 * `DeleteProductBrand`, and the label equivalents) all resolve their row with
 * `whereIn('store_id', $this->ownedStoreIds())` for exactly that reason -- a tighter per-store
 * predicate would have broken a real merchant flow, which `ownedStoreIds()`'s own docblock records
 * as a failure mode this phase has already hit twice.
 *
 * The security property is the CROSS-TENANT boundary, and that is what the id set closes. Crossing
 * between a merchant's own two stores is not a tenancy violation; it is the same merchant.
 *
 * An EMPTY id set means no tenant resolved, and then nothing can be vouched for, so a posted id is
 * refused rather than trusted -- `DashboardController::ownedStoreIds()` already returns `[]` for an
 * unauthenticated caller, and every `whereIn()` built on it matches nothing. Fail closed in the same
 * direction.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE ANSWERS, NOT TWO, AND WHY `false` IS NOT `null`
 *
 * `null`  -- nothing was posted: the writer stores nothing and the product has no brand.
 * `int`   -- a brand this tenant owns: the writer stores it.
 * `false` -- a value that cannot be used: the CALLER IS TOLD, and no product is created.
 *
 * `ShippingClassOwnership::keepOwned()` answers differently on purpose and the difference is not an
 * inconsistency: a shipping class drives what a shopper is CHARGED, so refusing an id that exists
 * nowhere would move a price, and that guard keeps what is stored instead. A brand is a label on a
 * screen. Nothing is priced from it, so the honest answer to "that brand is not yours" is to say so
 * rather than to create a product the merchant did not describe -- a silently dropped brand reads to
 * the merchant as a product that saved correctly.
 *
 * ONE MESSAGE FOR BOTH FAILURES, which is the caller's business but is the reason this returns a
 * single `false` rather than distinguishing them: "exists but is somebody else's" and "exists
 * nowhere" must be indistinguishable in the response, or the door becomes an existence oracle over
 * every tenant's brand ids.
 */
final class ProductTaxonomyOwnership
{
    /**
     * WAS THE KEY POSTED AT ALL -- the question an UPDATE has to ask and a CREATE does not.
     *
     * -------------------------------------------------------------------------------------------
     * WHY THE VALUE CANNOT ANSWER IT
     *
     * Laravel's global middleware runs `TrimStrings` and then `ConvertEmptyStringsToNull` before any
     * handler, so by the time a controller reads `$request->input('brand_id')` the three inputs
     * ABSENT, `''` and `' '` are the SAME value: `null`. Measured in
     * `tests/Feature/Security/ProductTaxonomyApiDoorTest` while the create door was written -- a
     * case that expected `' '` to be refused read as "no brand", which is why this rule is written
     * down rather than re-derived at each site.
     *
     * A value test therefore cannot tell "the merchant cleared the select" from "this client does
     * not know the field exists", and an update must answer those two differently. `Request::has()`
     * asks the KEY against the merged query+body input and is not `filled()`: it is true for a key
     * whose value is null. That is the whole reason this is `has()` and not `filled()` or a truth
     * test on the value.
     *
     * -------------------------------------------------------------------------------------------
     * THE RULE, AT ALL THREE UPDATE SITES
     *
     *   absent                      -> KEEP whatever is stored. The row is not touched.
     *   present and empty           -> CLEAR it (`null`). A cleared select is a real user action.
     *   present and owned           -> store the id.
     *   present and foreign/unparsed-> REFUSE the save; nothing is written.
     *
     * BOTH HALVES CLOSE A REAL DEFECT, IN OPPOSITE DIRECTIONS:
     *
     *   - `Api\DashboardController::UpdateProduct()` writes every column it knows unconditionally
     *     from the request, so teaching it these two keys WITHOUT this test would blank the brand of
     *     every product saved by every shipped client, none of which posts either key. This is the
     *     same hazard `BackorderPolicy::forUpdate()` exists for, and it is answered the same way.
     *
     *   - `ProductController::update()` guarded its two writes with `if ($request->brand_id)`, which
     *     is the opposite error: `product/edit.blade.php` renders the brand select inside
     *     `Form::model($product, ...)`, so the edit form ALWAYS posts `brand_id` -- with the stored
     *     value when one is set, and with the empty option's `''` when the merchant chooses
     *     *Select Brand* to remove it. That `''` arrives as `null`, the truth test is false, and the
     *     removal was silently dropped: the merchant saw "Product successfully updated" and the
     *     brand was still there. The presence test is what makes a clear possible, and the web form
     *     is also why "present and empty -> clear" cannot lose a brand by accident.
     */
    public static function wasPosted(Request $request, string $key): bool
    {
        return $request->has($key);
    }

    /**
     * Every store id of the tenant that owns this store -- the set a posted brand or label id is
     * vouched against.
     *
     * ONE COPY, THREE CALLERS. `Store` is not in `config/tenancy.php`'s `scoped_models`, so the
     * predicate is written out; `DashboardController::tenantStoreIdsOf()` delegates here rather than
     * holding a second copy, and the two web product writers call it directly. Why the set is a
     * TENANT's and not one store's is in this class's own docblock above.
     *
     * A null store -- `getStoreById()` answering nothing, a product whose `store_id` names no row --
     * vouches NOTHING rather than everything: the empty set makes `brandId()` refuse, which is the
     * same direction `ownedStoreIds()` fails in for an unauthenticated caller.
     */
    public static function tenantStoreIds(?Store $store): array
    {
        if ($store === null) {
            return [];
        }

        if (empty($store->created_by)) {
            return [$store->id];
        }

        return Store::where('created_by', $store->created_by)->pluck('id')->all();
    }

    /**
     * @param  mixed  $posted  the request value (`brand_id`)
     * @param  list<int|string>  $storeIds  the TENANT's store ids -- never a raw request value
     * @return int|false|null
     */
    public static function brandId($posted, array $storeIds)
    {
        return self::ownedId(ProductBrand::class, $posted, $storeIds);
    }

    /**
     * @param  mixed  $posted  the request value (`label_id`)
     * @param  list<int|string>  $storeIds  the TENANT's store ids -- never a raw request value
     * @return int|false|null
     */
    public static function labelId($posted, array $storeIds)
    {
        return self::ownedId(ProductLabel::class, $posted, $storeIds);
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     * @param  mixed  $posted
     * @param  list<int|string>  $storeIds
     * @return int|false|null
     */
    private static function ownedId(string $model, $posted, array $storeIds)
    {
        /*
         * NOT A CLAIM ON A BRAND: an absent key or a cleared select. The writer stores nothing, and
         * this is the branch that keeps the change additive -- every existing client posts neither
         * key, so every existing call takes it.
         *
         * THE LITERAL STRING `'null'` IS IN HERE DEFENSIVELY AND NOT FROM AN OBSERVATION. The
         * shipped client's `ProductRepository.addProduct()` takes `Map<String, String> fields` and
         * posts them as a multipart body, so a null id cannot travel as JSON null on this door: it
         * can only arrive as an absent key, as `''`, or -- if a caller interpolates a null Dart
         * `int?` -- as the four characters Dart's `toString()` produces. Reading that as the id 0
         * or refusing the whole product would both be wrong answers to "no brand".
         */
        if ($posted === null || $posted === '' || $posted === 'null') {
            return null;
        }

        /*
         * An array or object cannot be a select value, and `!empty()` would have let one through to
         * bind against a numeric column.
         */
        if (! is_scalar($posted)) {
            return false;
        }

        /*
         * STRICT PARSE, NOT `is_numeric`. `is_numeric` accepts `'5.9'` and rejects `'5abc'`, while
         * MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison -- so a value this guard
         * could not parse might still be an id by the time the database sees it.
         */
        $id = filter_var($posted, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return false;
        }

        /*
         * DEFAULT-DENY WITH NO TENANT -- AND IT IS AN EXPLICIT RESTATEMENT, NOT A LOAD-BEARING
         * CHECK, WHICH IS MEASURED RATHER THAN IMPLIED. Deleting these three lines changes no
         * behaviour: `whereIn('store_id', [])` compiles to `0 = 1`, so the `exists()` below is
         * already false for an empty set and the mutant survives every test (and should). It is
         * kept because the rule a reader needs -- nothing can be vouched for when no tenant is
         * known -- should be written where the decision is, not inferred from a query builder's
         * handling of an empty array, which a later `if (! empty($storeIds))` refactor could
         * silently invert. `tests/Unit/Commerce/ProductTaxonomyOwnershipTest` asserts the
         * behaviour either way.
         */
        if (empty($storeIds)) {
            return false;
        }

        $owned = $model::where('id', $id)
            ->whereIn('store_id', $storeIds)
            ->exists();

        return $owned ? $id : false;
    }
}
