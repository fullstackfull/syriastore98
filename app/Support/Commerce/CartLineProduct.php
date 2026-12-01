<?php

namespace App\Support\Commerce;

use App\Models\Product;
use Illuminate\Support\Facades\Log;

/**
 * The ONE decision about whether a basket line's product belongs to the basket's store.
 *
 * WHY THIS IS A CLASS AND NOT A PREDICATE REPEATED AT EACH SITE. `Api\ApiController::delivery_charge`
 * already took this decision for the API shipping quote (its `productOfCartLineStore()`), and
 * `CartController::get_shipping_method` — the WEB quote of the same basket — took it nowhere at all,
 * which is `P4-F077`. Two copies of one decision drift; that is the lesson `F263`'s two
 * mutually-redundant predicates recorded, so the decision lives here and both quotes ask it.
 *
 * WHY THE PREDICATE IS NEEDED AT ALL. `Product` carries `StoreScope` and is **absent from
 * `config/tenancy.php`'s `scoped_models`**, so `StoreScope::isActiveFor()` short-circuits and adds
 * no predicate for any principal — not a shopper, not a merchant, not the operator. A bare
 * `Product::find($id)` reaches every tenant's catalogue. And a basket CAN name a foreign product:
 * `ForeignProductCartChainTest` records that the poisoned `carts` row survives the refusal that
 * stops it being ordered, and both cart readers keep such a line in the priced basket
 * (`ApiController::cart_list()` and `Cart::cart_list_cookie()` drop only DELETED products and
 * variants — `GAP-241` / `GAP-245`).
 *
 * THE NULL ALLOWANCE IS DELIBERATE AND IS THE SAME ONE EVERY SIBLING RECORDS. `products.store_id`
 * is nullable (`create_products_table`), legacy rows may not carry it, and this project has
 * MEASURED the column drifting on a save. So the test is a **provable mismatch**: a product whose
 * `store_id` is empty is accepted, and only one that provably belongs to a different store is
 * refused. Refusing a NULL would hide a merchant's own product from their own shipping quote, which
 * is a broken storefront rather than a fix.
 *
 * A MISSING PRODUCT ANSWERS NULL RATHER THAN THROWING, for the same reason the two cart readers
 * drop a deleted line: `carts` carries no foreign key onto `products` and `Product` does not use
 * `SoftDeletes`, so a live basket can point at a row that is gone, and the callers' own
 * dereferences (`->product_type`, `->product_weight`) were unguarded.
 *
 * REFUSAL IS AN EVENT, not a silent skip: a foreign line in a priced basket means a write door let
 * one through, and the quote is not the place to find that out. One log line per refusal, the shape
 * the API twin already uses.
 */
class CartLineProduct
{
    /**
     * The product a basket line names, but only within the basket's own store.
     *
     * @param  int|string|null  $productId  the line's `product_id`, as the basket carries it
     * @param  int|string|null  $storeId    the store the basket belongs to
     */
    public static function ofStore($productId, $storeId): ?Product
    {
        if (empty($productId)) {
            return null;
        }

        $product = Product::find($productId);

        if ($product === null) {
            return null;
        }

        if (! empty($product->store_id) && ! empty($storeId)
            && (int) $product->store_id !== (int) $storeId) {
            Log::warning('shipping quote refused a basket line naming another store\'s product', [
                'basket_store_id' => $storeId,
                'product_store_id' => $product->store_id,
                'product_id' => $productId,
            ]);

            return null;
        }

        return $product;
    }
}
