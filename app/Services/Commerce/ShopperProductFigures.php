<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Support\Collection;

/**
 * The price and stock the customer app shows for a product: what the basket will charge for one unit
 * (`Product::ProductPrice()`: sale price, flash sale, price list, tax), and whether it can be bought.
 */
final class ShopperProductFigures
{
    private bool $storeCounts;

    public function __construct(private readonly Store $store)
    {
        $this->storeCounts = SaleAvailability::storeCountsStock($store);
    }

    /**
     * @param Collection<int, ProductVariant>|null $variants the product's own, when already read
     * @return array{price: float, final_price: float, available: int|null, sellable: bool}
     */
    public function forProduct(Product $product, ?Collection $variants = null): array
    {
        if ((int) $product->variant_product === 1) {
            $rows = ($variants ?? ProductVariant::where('product_id', $product->id)->get())
                ->map(fn (ProductVariant $v) => $this->forVariant($product, $v));
            if ($rows->isNotEmpty()) {
                // "From" the cheapest one that can be bought; sold out only when all are.
                $open = $rows->where('sellable', true);

                return ($open->isNotEmpty() ? $open : $rows)->sortBy('final_price')->first();
            }
        }

        return $this->figures($product, 0, (float) $product->price, SaleAvailability::forRow($product, $this->storeCounts));
    }

    /** @return array{price: float, final_price: float, available: int|null, sellable: bool} */
    public function forVariant(Product $product, ProductVariant $variant): array
    {
        return $this->figures($product, (int) $variant->id, (float) $variant->price,
            SaleAvailability::forRow($variant, $this->storeCounts, true));
    }

    /** `available` is null when nothing limits the quantity: stock not counted, or sold ahead of stock. */
    private function figures(Product $product, int $variantId, float $listed, array $availability): array
    {
        $final = round((float) Product::ProductPrice($this->store->slug, $product->id, $variantId), 4);
        $before = $listed > 0
            ? round((float) Product::ProductPrice($this->store->slug, $product->id, $variantId, $listed), 4)
            : $final;

        return [
            'price' => max($final, $before),
            'final_price' => $final,
            'available' => $availability['counted'] && $availability['state'] === SaleAvailability::IN_STOCK
                ? (int) $availability['available'] : null,
            'sellable' => (bool) $availability['sellable'],
        ];
    }
}
