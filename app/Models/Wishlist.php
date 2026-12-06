<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Wishlist extends Model
{
    use HasFactory, Cachable;

    protected $fillable = [
        'customer_id', 'category_id', 'product_id', 'status'
    ];

    protected $appends = ["demo_field", 'product_name', 'product_image', 'variant_name', 'original_price', 'final_price'];

    public function getDemoFieldAttribute()
    {
        return 'demo_field';
    }

    public function getProductImageAttribute()
    {
        $cover_image_path = '';
        $product = Product::find($this->product_id);
        if(!empty($product)) {
            $cover_image_path = $product->cover_image_path;
        }
        return $cover_image_path;
    }

    public function getProductNameAttribute()
    {
        $name = '';
        $product = Product::find($this->product_id);
        if(!empty($product)) {
            $name = $product->name;
        }
        return $name;
    }

    public function getVariantIdAttribute()
    {
        $id = '';
        $product = Product::find($this->product_id);
        if(!empty($product)) {
            $id = $product->default_variant_id;
        }
        return $id;
    }

    public function getVariantNameAttribute()
    {
        $name = '';
        $product = Product::find($this->product_id);
        if(!empty($product->default_variant_id)) {
            $ProductStock = ProductVariant::find($product->default_variant_id);
            if(!empty($ProductStock)) {
                $name = $ProductStock->variant;
            }
        }
        return $name;
    }

    public function getOriginalPriceAttribute()
    {
        $price = 0;
        $product = Product::find($this->product_id);
        if(!empty($product))
        {
            $price = SetNumber($product->original_price);
        }
        return $price;
    }

    public function getFinalPriceAttribute()
    {
        $price = 0;
        $product = Product::find($this->product_id);
        if(!empty($product))
        {
            $price = SetNumber($product->final_price);
        }
        return $price;
    }

    public function UserData()
    {
        return $this->hasOne(Customer::class, 'id', 'customer_id');
    }

    public function CategoryData()
    {
        return $this->hasOne(Category::class, 'id', 'category_id');
    }

    public function ProductData()
    {
        return $this->hasOne(Product::class, 'id', 'product_id');
    }

    public function GetVariant()
    {
        return $this->hasone(ProductVariant::class,'id','variant_id');
    }

    /**
     * `CUST-005` / ITEM 14 — THE HEADER FAVOURITES BADGE, WITH THE STORE LIMB IT NEVER HAD.
     * =============================================================================================
     *
     * WHAT THIS COUNTED BEFORE: `where('customer_id', …)` and nothing else. A `customers` row
     * belongs to one store, so in the shipped product the number was usually right — but it is
     * right by ACCIDENT, and the accident has already failed elsewhere on this very surface:
     * `WishlistController::wishlist()` carried the same shape and showed a customer store A's
     * products inside store B's storefront, which is why that handler now has the predicate.
     *
     * WHY ADD IT ANYWAY. `Wishlist` is absent from `config/tenancy.php`'s `scoped_models` and has
     * no `StoreScope`, so there is NO predicate for any principal underneath this. A shopper can
     * hold rows at two stores whenever one `customers` identity is reused — the storefront's own
     * writer stamps `store_id` on every row precisely because the row is per store. The limb costs
     * one clause and removes the CLASS rather than the instance, which is the whole argument for
     * it; the number on a correctly-shipped store does not change.
     *
     * THE STORE COMES FROM THE REQUEST'S OWN ROUTE, via `getRouteStoreId()`. MEASURED: none of the
     * three theme headers has `$store` in scope — all three build their links from `$slug` — so an
     * argument-only design would have had each header run its own `getStore()` lookup. The
     * argument exists for a caller that already holds the id and for the tests, and the route is
     * the shipped path.
     *
     * IT IS `getRouteStoreId()` AND NOT `getCurrentStore()`, which answers from the `web` guard:
     * null for a shopper, and for a shopper who also holds a merchant login it answers for THAT
     * MERCHANT — the measured shape of `P1-SEC-71`. `getRouteStoreId()` is the same source
     * `getStore()` reads, is memoised per request keyed by the slug, and survives the
     * `setParameter()` re-pointing `HomeController` does for custom domains.
     *
     * IT RETURNS 0 WHEN NO STORE RESOLVES, deliberately: the alternative is the platform-wide
     * total, i.e. one store's badge reporting rows a shopper saved at another. A badge that reads
     * 0 is a wrong number; a badge that reads another store's rows is a disclosure, and this
     * method has no store to be right about off a storefront route.
     *
     * THAT EARLY RETURN IS NOT LOAD-BEARING TODAY, AND THE MEASUREMENT IS RECORDED SO NOBODY
     * TRUSTS IT MORE THAN IT DESERVES: with nothing to resolve, `$storeId` is 0 and the query is
     * `where('store_id', 0)`, which matches no row, so the count is already 0 without it -- the
     * mutation that removes it SURVIVES, declared in
     * `tests/Support/bin/mutate-item13-14-favourites-badge.py`. It stays because it states the
     * refusal, and because it fails closed if the `?? 0` above ever becomes a null:
     * `where('store_id', null)` compiles to `IS NULL`, which WOULD match rows.
     */
    public static function WishCount($storeId = null)
    {
        $return = 0;

        if (auth('customers')->check()) {
            $storeId = $storeId !== null ? (int) $storeId : (int) (getRouteStoreId() ?? 0);

            if ($storeId <= 0) {
                return 0;
            }

            $return = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->where('store_id', $storeId)
                ->count();
        }

        return $return;
    }
}
