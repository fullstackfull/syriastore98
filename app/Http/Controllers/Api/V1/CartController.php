<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Commerce\ShopperProductFigures;
use Illuminate\Http\Request;

/** The shopper's basket. The figures are the storefront's own (`ApiController::cart_list()`). */
class CartController extends V1Controller
{
    /** Each line also says what the app needs to open it and to limit its quantity. */
    public function index(Request $request, $slug)
    {
        $answer = app(ApiController::class)->cart_list($request, $slug);
        $body = $answer->getData(true);
        $lines = $body['data']['product_list'] ?? [];
        if (($body['status'] ?? 0) !== 1 || $lines === []) {
            return $answer;
        }

        $store = $this->store($request);
        $figures = new ShopperProductFigures($store);
        $products = Product::where('store_id', $store->id)->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
        $variants = ProductVariant::whereIn('product_id', $products->keys())->get()->keyBy('id');

        foreach ($lines as $i => $line) {
            $product = $products->get($line['product_id'] ?? 0);
            $variantId = (int) ($line['variant_id'] ?? 0);
            $variant = $variants->get($variantId);
            $one = match (true) {
                $product === null, $variantId > 0 && (int) $variant?->product_id !== (int) $product->id => null,
                $variant !== null => $figures->forVariant($product, $variant),
                default => $figures->forProduct($product),
            };
            $body['data']['product_list'][$i] = $line + [
                'slug' => $product?->slug,
                'product_type' => $product?->product_type,
                'available' => $one['available'] ?? null,
                'sellable' => $one['sellable'] ?? false,
            ];
        }

        return $answer->setData($body);
    }
}
