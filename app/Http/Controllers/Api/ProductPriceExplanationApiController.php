<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Commerce\PriceExplanation;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `PRICE-006` — "EXPLAIN HOW THIS PRICE WAS CALCULATED", ON A PHONE.
 * =================================================================================================
 *
 * The merchant web panel has had the price-explanation preview since `PRICE-006`
 * ({@see \App\Http\Controllers\ProductController::price_explanation()}) — the screen that shows the
 * list price, every discount that applies, every tax band by name and rate, and the figure the
 * pricing engine will actually charge, each component reconciled to that charge. The admin API had
 * NO door and the admin app NO screen, so a merchant away from a desk could not ask the product
 * *why does this cost what it costs?* This is that door, and it reuses the existing engine entirely
 * — {@see PriceExplanation::forProduct()} — inventing no business rule and writing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAME BREAKDOWN THE WEB TWIN RENDERS — AND THE MONEY IN IT IS THE FEATURE
 * -------------------------------------------------------------------------------------------------
 *
 * Unlike the return worklist, whose whole property is that NO money travels on it, a price
 * explanation legitimately carries money: that is what it explains. {@see PriceExplanation} asks
 * the shipped pricing engine for the price and then checks its own components sum to that answer,
 * reporting `reconciled => false` and a named residual rather than a breakdown that would be a lie.
 * This door hands that result back unchanged. It invents no figure; it does not even round one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR.
 *      {@see UserPolicy::isOperator()} decides the operator by the `users.type` string.
 *   2. **THEN `Manage Products`**, the SAME permission the web twin's gate requires. It is a seeded
 *      name, so no new row is introduced.
 *   3. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.**
 *      {@see AdminApiStore::forPrincipal()} resolves the merchant's own store (and, for an operator,
 *      only a store the operator has named — never store 1 by a hard-coded literal). The product
 *      must then belong to that store: `Product` and `ProductVariant` are in no `scoped_models` list
 *      and register no effective global scope, so `Product::find()` reaches EVERY tenant's catalogue
 *      and the hand-written `store_id` predicate below IS the whole isolation. A breakdown exposes a
 *      store's commercial configuration, so that predicate is load-bearing, not ceremonial.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * and a `Customer` token takes the SAFE branch of the shape that produced thirty-one measured
 * defects here, so all three kinds are driven by
 * {@see \Tests\Feature\Security\ProductPriceExplanationApiDoorTest}.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND EVERY REFUSAL IS HTTP 200 + `status: 0`
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing. **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its session
 * on one. Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, translated into the
 * MERCHANT's language through {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}
 * — `__()` here would answer `config('app.locale')` because `SetLocate` runs on the `web` group only.
 *
 * The id is RAW and coerced with `filter_var(..., FILTER_VALIDATE_INT)` (through
 * {@see AdminApiStore::integer()}), never `is_numeric`, which accepts `'5.9'` and rejects `'5abc'`
 * while MySQL coerces `'5abc'` to row 5. `qty` is CLAMPED rather than refused, because it is an
 * input to the price-list tier and a preview is a read: a nonsense quantity shows the quantity-1
 * price rather than an error, and a `qty=0` reaching the wholesale arm would divide by zero.
 *
 * @see \App\Http\Controllers\ProductController::price_explanation()  the web twin this mirrors
 * @see \App\Services\Commerce\PriceExplanation                       the one engine both doors call
 */
class ProductPriceExplanationApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's preview requires. No new name is introduced. */
    public const PERMISSION = 'Manage Products';

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has named no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /** A product id that is not a strict positive integer. */
    private const OUTCOME_INVALID_ID = 'invalid_id';

    /** A product that does not exist, or belongs to another store: the tenancy refusal. */
    private const OUTCOME_PRODUCT_NOT_FOUND = 'product_not_found';

    /** A variant id that is not a line of the authorised product. */
    private const OUTCOME_VARIANT_NOT_ON_PRODUCT = 'variant_not_on_product';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view this price breakdown.';
    private const REFUSED_NO_STORE = 'Choose a store first.';
    private const REFUSED_INVALID_ID = 'That product id is not valid.';
    private const REFUSED_PRODUCT_NOT_FOUND = 'No such product in this store.';
    private const REFUSED_VARIANT_NOT_ON_PRODUCT = 'That option is not on this product.';

    /**
     * `GET api/admin/product-price-explanation` — explain how a product's price is calculated.
     *
     *     id | product_id   required; the product, as a strict positive integer.
     *     variant_id        optional; a variant of that product, or absent/0 for a simple product.
     *     qty               optional; the line quantity — it selects the price-list tier, so it is an
     *                       INPUT to the price. Clamped to at least 1 rather than refused.
     *     store_id          optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang              optional; the language the refusal sentences come back in.
     *
     * READ ONLY.
     */
    public function show(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        /* A non-`User` principal (a shopper's or driver's token through `custom.auth`) learns
           nothing: refused before any product or store is resolved. */
        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        if (! UserPolicy::isOperator($principal) && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        $productId = AdminApiStore::integer($request->query('id') ?? $request->query('product_id'));

        if ($productId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_INVALID_ID, self::REFUSED_INVALID_ID);
        }

        $product = Product::find($productId);

        /* THE TENANCY CONTROL. `Product` carries no effective scope, so this predicate is the only
           thing between a merchant and another store's commercial configuration. A NULL `store_id`
           (nullable column, legacy rows) is invisible to every store predicate and must stay so. */
        if ($product === null || empty($product->store_id) || (int) $product->store_id !== (int) $storeId) {
            return $this->refuse($request, $principal, self::OUTCOME_PRODUCT_NOT_FOUND, self::REFUSED_PRODUCT_NOT_FOUND);
        }

        $store = Store::find($storeId);

        if (empty($store) || empty($store->slug)) {
            /* The engine's signature takes a SLUG and dereferences `getStore($slug)->id` unguarded,
               so a store that cannot be resolved to a slug is refused here rather than 500ing three
               frames down. */
            return $this->refuse($request, $principal, self::OUTCOME_PRODUCT_NOT_FOUND, self::REFUSED_PRODUCT_NOT_FOUND);
        }

        $variantId = AdminApiStore::integer($request->query('variant_id')) ?? 0;

        if ($variantId > 0) {
            /* THE VARIANT MUST BELONG TO THE AUTHORISED PRODUCT. `ProductVariant` carries no store
               scope either, and the id arrives from the query string — caller input, which this
               codebase has turned into four separate defects. Checked against the product this
               handler has already decided is the caller's, so a foreign variant id cannot price
               another store's row through an authorised product. */
            $owned = ProductVariant::where('id', $variantId)
                ->where('product_id', $product->id)->exists();

            if (! $owned) {
                return $this->refuse($request, $principal, self::OUTCOME_VARIANT_NOT_ON_PRODUCT, self::REFUSED_VARIANT_NOT_ON_PRODUCT);
            }
        }

        $qty = max(1, (int) (AdminApiStore::integer($request->query('qty')) ?? 1));

        $explanation = PriceExplanation::forProduct(
            (string) $store->slug, (int) $product->id, max(0, $variantId), $qty
        );

        $prose = PriceExplanation::noteText();

        return $this->success([
            'product' => ['id' => (int) $product->id, 'name' => (string) $product->name],
            'explanation' => $explanation,
            /* The note CODES stay in the payload for a test and a client to key on; the sentences
               travel with them so a surface never has to invent prose for a code it does not know. */
            'notes' => array_map(
                fn (string $code) => ['code' => $code, 'text' => $prose[$code] ?? $code],
                $explanation['notes']
            ),
        ], 'product_price_explanation');
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence.
     *
     * The `outcome` constant travels because a client must not branch on translated prose — a
     * `status: 0` for "you may not" and one for "no such product" are the same envelope and
     * different facts. The phrase is translated into the reader's locale. A non-`User` principal is
     * passed as null so no locale is read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
