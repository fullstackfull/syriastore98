<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Support\Channels\ChannelCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-CH-01` OBLIGATION 1 — THE CONTROL THAT ANSWERS THE OBJECTION TO BUILDING IT.
 * =================================================================================================
 *
 * `J55` recommended leaving obligation 1 («كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة») out
 * of this phase because per-channel pricing *"changes what a merchant is charged"*. **The owner
 * refused that reduction** (2026-12-02): *"Preserve ALL applicable original section 04-G channel
 * obligations. Do not reduce scope to only obligations 3 and 5."*
 *
 * The objection was still a real risk, so it is answered by DRIVING the storefront price path
 * rather than by asserting it in prose. `Product::ProductPrice()` is the storefront's own price
 * resolver — the function the product page, the cart and the API all reach — and this file calls it
 * on a real store before and after a per-channel override exists, with the SAME product.
 *
 * WHY A SOURCE CENSUS IS NOT ENOUGH ON ITS OWN. The sibling unit test asserts that `Product`,
 * `Cart`, `ApiController` and `PriceExplanation` do not name `ChannelCatalogue`, which is a
 * standing ratchet against a future edit. It cannot see an indirect route — a listener, an
 * observer, a global scope, a `resolving()` hook. Driving the real function can, and is the
 * instrument CLAUDE.md asks for: *"HTTP 200 is not evidence … every assertion must read the body or
 * the database"*, and here, the number.
 *
 * WHAT THE ASSERTION IS KEYED ON. The EQUALITY of two measured answers, not on a literal price.
 * `Product::ProductPrice()` folds tax options and flash sales in, so the absolute figure depends on
 * fixture settings this test deliberately does not control. A literal would make the test a
 * restatement of the tax engine; the equality is the property that matters — **a per-channel rule
 * does not move the shopper's price by a single unit** — and it holds whatever the tax engine does.
 */
final class ChannelCatalogueLeavesTheStorefrontPriceAloneTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    public function test_a_per_channel_override_does_not_move_the_storefront_price(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $product = Product::forceCreate([
            'name' => 'Channel control', 'slug' => 'chan-control-' . uniqid(),
            'price' => 100.00, 'sale_price' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'product_stock' => 5, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $before = Product::ProductPrice($store->slug, $product->id);

        $channel = $this->catalogue()->registerChannel((int) $store->id, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);
        $this->assertNotNull($channel, 'the channel fixture was not registered');

        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule((int) $store->id, (int) $channel, (int) $product->id, [
                'publication_state' => ChannelCatalogue::PUBLISHED,
                'price_override' => 12.34,
            ])
        );

        // The premise: the override really is in force for the channel. Without this the equality
        // below would hold because nothing was written, which is CLAUDE.md's vacuous-test trap.
        $this->assertSame(
            12.34,
            $this->catalogue()->priceFor((int) $store->id, (int) $channel, (int) $product->id),
            'the per-channel override was not stored, so the control below proves nothing'
        );

        (new Product)->flushCache();

        $after = Product::ProductPrice($store->slug, $product->id);

        $this->assertSame(
            $before,
            $after,
            'a per-channel price override moved the storefront price: that reaches a shopper'
        );
    }

    /**
     * AND THE OTHER DIRECTION: WITHHOLDING A PRODUCT FROM A CHANNEL DOES NOT HIDE IT FROM THE
     * STOREFRONT. «ظهور حسب القناة» is per-channel visibility, not a second product status — the
     * same asymmetry `publicationFor()` enforces, read from the storefront's side.
     */
    public function test_withholding_a_product_from_a_channel_leaves_the_central_catalogue_selling_it(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $product = Product::forceCreate([
            'name' => 'Channel visibility control', 'slug' => 'chan-vis-' . uniqid(),
            'price' => 50.00, 'sale_price' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'product_stock' => 5, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $channel = (int) $this->catalogue()->registerChannel((int) $store->id, [
            'code' => 'woocommerce', 'name' => 'WooCommerce', 'is_ready' => true,
        ]);

        $this->catalogue()->setRule((int) $store->id, $channel, (int) $product->id, [
            'publication_state' => ChannelCatalogue::WITHHELD,
            'is_visible' => false,
        ]);

        $this->assertSame(
            ChannelCatalogue::WITHHELD,
            $this->catalogue()->publicationFor((int) $store->id, $channel, (int) $product->id)
        );
        $this->assertFalse($this->catalogue()->isVisibleOn((int) $store->id, $channel, (int) $product->id));

        (new Product)->flushCache();

        $this->assertSame(
            1,
            (int) DB::table('products')->where('id', $product->id)->value('status'),
            'a channel rule changed the central catalogue status: that is a second catalogue'
        );
        $this->assertNotNull(Product::ProductPrice($store->slug, $product->id));
    }
}
