<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FlashSale extends Model
{
    use HasFactory, Cachable;

    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'sale_product',
        'discount_amount',
        'discount_type',
        'is_active',
        'created_by',
        
        'store_id'
    ];

    public static $options =[
        'Shop', //0
        'Product', //1
        'Category', //2
        'Product price', //3
    ];

    public static $condition =[
        'is',   //0
        'is not', //1
    ];

    public static $price_condition =[
        'is equal to',  //0
        'is not equal to',  //1
        'is greater than',  //2
        'is less than',     //3
        'is greater or equal to',   //4
        'is less or equal to',      //5
    ];

    public static function saleDiscount($store, $product, $product_id, $variantId = 0, $price = 0)
    {
        /*
         * `PRICE-001` / `PRICE-004` / owner ruling `J18` — ONE WINDOW PREDICATE, SHARED WITH THE
         * CHARGE PATH.
         *
         * This block held the same flash-sale loop TWICE, in the two arms of a
         * `module_is_active('PreOrder')` branch whose `else` was a byte-for-byte copy of its `if`
         * -- and `Product::ProductPrice()` held two more of the same. Four copies of one window
         * comparison, which `PRICE-001` ("one central pricing engine") names.
         *
         * WHY IT MATTERS HERE AND NOT ONLY AS TIDINESS: this method answers
         * `ProductController::product_price()`, the storefront's product-detail price endpoint.
         * The charge comes from `ProductPrice()`. If the two predicates ever disagree about
         * whether a campaign is live, the shopper is shown one price and charged another.
         */
        $latestSales = [];
        $ssActiveFlashSale = \App\Models\Product::activeFlashSaleFor($store->id, $product_id, $product);

        if ($ssActiveFlashSale !== null) {
            $latestSales[$product_id] = $ssActiveFlashSale;
        }

        if ($latestSales == null) {
            $latestSales[$product_id] = [
                'discount_type' => null,
                'discount_amount' => 0,
            ];
        }
        foreach ($latestSales as $productId => $saleData) {

            if ($product->variant_product == 0) {
                // J17 (owner decision, 2026-11-29): a stored `0` in `sale_price` means "no sale
                // price". The expression here was
                // `$product->sale_price ?? $product->final_price ?? 0`, whose `??` fires on NULL
                // ALONE while `products.sale_price` is `float NOT NULL DEFAULT 0` — so the second
                // and third operands were DEAD and a blank sale price put `0` in as the base. The
                // same dead fall-through `StoreInventoryValuation` records for the finance figure.
                //
                // The live caller is `ProductController::product_price()`, the storefront
                // product-detail price endpoint, which answered `final_price 0.00` for a priced
                // product with NO flash sale at all, because the `0` it passes in is returned
                // unchanged when no sale matches. That is `J17`'s third route, found while
                // implementing the decision and not named in it.
                //
                // `price` and not `final_price` is the faithful lift: `final_price` is an accessor
                // that has ALREADY applied the flash sale off `price`, so using it would apply the
                // same flash sale twice — a stacking position, which is `J18`.
                //
                // AND THE BASE IS THE STORE'S, under owner ruling `J18` (2026-12-03).
                // `DiscountStackPolicy::flashSaleBaseFor()` returns exactly
                // `SalePriceBase::baseFor()` for a store that stacks -- every store until a
                // merchant configures otherwise, so this displayed figure does not move for
                // anybody -- and the LIST price where the rule suppresses the sale price.
                // `Product::ProductPrice()` consults the identical call, so the price shown on
                // the product detail cannot drift from the price charged.
                $product_price = \App\Support\Commerce\DiscountStackPolicy::flashSaleBaseFor($product, $store->id);

                if ($saleData['discount_type'] == 'flat') {
                    $price = $product_price - $saleData['discount_amount'];
                }
                if ($saleData['discount_type'] == 'percentage') {
                    $discount_price =  $product_price * $saleData['discount_amount'] / 100;
                    $price = $product_price - $discount_price;
                }
            } else {
                $product_variant_data = ProductVariant::where('product_id', $product->id)->where('id', $variantId)->first();
                
                if ($product_variant_data) {
                    $product_variant_price = $product_variant_data->price ?? $product_variant_data->variation_price ?? 0;
                    if ($saleData['discount_type'] == 'flat') {
                        $price = $product_variant_price - $saleData['discount_amount'];
                    } elseif ($saleData['discount_type'] == 'percentage') {
                        $discount_price = $product_variant_price * $saleData['discount_amount'] / 100;
                        $price = $product_variant_price - $discount_price;
                    }else{
                        $price = $product_variant_price;
                    }
                }
            }
        }
        return $price = max($price, 0);
    }

}
