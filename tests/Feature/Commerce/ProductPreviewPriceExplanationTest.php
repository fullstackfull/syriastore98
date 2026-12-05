<?php

namespace Tests\Feature\Commerce;

use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-006` — THE MERCHANT CAN NOW SEE THE PRICE EXPLANATION. IT HAD NO SCREEN.
 * ==============================================================================
 *
 *   `PRICE-006`  معاينة السعر النهائي وشرح طريقة حسابه.
 *                — *Preview the final price and explain how it was calculated*
 *
 * WHAT WAS MEASURED, 2026-12-04. `App\Services\Commerce\PriceExplanation` existed and was
 * correct, and `ProductController::price_explanation()` returned it as JSON behind a gate with
 * eight authorization cases of its own. **Nothing in `resources/views/` or `public/` referenced
 * `route('product.price.explanation')` or its uri**, so no surface in the product called it: a
 * merchant had the data and no way to read it. An endpoint with no consumer does not deliver a
 * requirement that says *preview and explain*, so the breakdown now renders inside the quick
 * preview the product list already opens from every row.
 *
 * WHY THESE CASES AND NOT A VIEW-RENDER UNIT TEST. The figure is the whole point: a panel that
 * renders the markup but shows the LISTED price would look right and be wrong, which is exactly
 * the `shown versus charged` disagreement `PRICE-001` exists to prevent. So each case drives the
 * real route and asserts the real money:
 *
 *   1. a product at 100.00 with an 80.00 sale price and a live 10% campaign shows **72.00** — the
 *      charge, not 100.00 and not 80.00, both of which are also on the panel above it;
 *   2. a product with no discount at all shows its list price and claims no discount;
 *   3. a store whose slug cannot be resolved says so in one honest line, and the panel still
 *      renders — a breakdown that cannot be produced must cost the breakdown, not the screen;
 *   4. the panel and the JSON endpoint return the SAME figure, because they are one service. If a
 *      second arithmetic is ever added to either, this is the case that fails.
 */
class ProductPreviewPriceExplanationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;
    private const SALE_PRICE = 80.00;

    public function test_the_panel_shows_what_a_shopper_pays_and_why(): void
    {
        [$merchant, $store, $product] = $this->catalogue(self::SALE_PRICE);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $response = $this->actingAs($merchant)->get('/product-preview/' . $product->id);

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('How this price was reached', $html,
            'the breakdown section did not render at all, so PRICE-006 still has no screen.');

        $this->assertStringContainsString('72.00', $html, sprintf(
            'the panel does not show the charged price. 100.00 is the list price and 80.00 the '
            . 'sale price -- both already appear above this section, so showing either of them '
            . 'instead is the shown-versus-charged disagreement. Panel: %s',
            self::excerpt($html)
        ));

        $this->assertStringContainsString('Flash sale', $html,
            'the campaign that took the price from 80.00 to 72.00 is not named, so the breakdown '
            . 'shows a figure without its reason.');

        $this->assertStringNotContainsString('This breakdown is incomplete', $html,
            'the components did not account for the engine\'s own answer on a fixture where they '
            . 'must: list price, sale price and one percentage campaign.');
    }

    public function test_a_product_with_no_discount_explains_its_list_price(): void
    {
        [$merchant, , $product] = $this->catalogue(0.0);

        $response = $this->actingAs($merchant)->get('/product-preview/' . $product->id);

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('How this price was reached', $html);
        $this->assertStringContainsString('100.00', $html,
            'a product with no discount is charged its list price and the breakdown must say so.');
        $this->assertStringNotContainsString('Flash sale', $html,
            'a campaign was named for a product that carries none.');
        $this->assertStringNotContainsString('This breakdown is incomplete', $html);
    }

    public function test_the_panel_says_so_when_the_price_cannot_be_calculated(): void
    {
        [$merchant, $store, $product] = $this->catalogue(self::SALE_PRICE);

        /*
         * The engine's signature takes a SLUG and dereferences `getStore($slug)->id`, so a store
         * whose slug does not resolve is the reachable shape of "the price cannot be explained".
         * Written through the model so the `Cachable` read path sees it (`CLAUDE.md` §1).
         */
        $store->slug = '';
        $store->save();
        (new Store)->flushCache();
        Cache::flush();

        $response = $this->actingAs($merchant)->get('/product-preview/' . $product->id);

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString($product->name, $html,
            'the panel itself must still render: a breakdown that cannot be produced costs the '
            . 'breakdown, not the screen.');
        $this->assertStringContainsString('could not be calculated', $html,
            'the merchant is shown an empty heading instead of being told the price could not be '
            . 'calculated.');
    }

    public function test_the_panel_and_the_json_endpoint_report_the_same_figure(): void
    {
        [$merchant, $store, $product] = $this->catalogue(self::SALE_PRICE);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $json = $this->actingAs($merchant)
            ->get('/product-price-explanation/' . $product->id)
            ->assertOk()
            ->json();

        $unit = round((float) ($json['explanation']['unit_charged'] ?? 0), 2);

        $this->assertSame(72.00, $unit,
            'premise: the endpoint itself reports the charged unit price.');

        $html = (string) $this->actingAs($merchant)
            ->get('/product-preview/' . $product->id)->getContent();

        $this->assertStringContainsString(number_format($unit, 2), $html, sprintf(
            'the panel and the endpoint disagree about the price, which means one of them is '
            . 'doing its own arithmetic. Endpoint: %s. Panel: %s',
            (string) $unit, self::excerpt($html)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store, 2: Product} */
    private function catalogue(float $salePrice): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');
        Cache::forget('admin_details');

        $product = new Product();
        $product->forceFill([
            'name' => 'Panel Widget ' . uniqid(),
            'slug' => 'panel-widget-' . strtolower(substr(uniqid(), -8)),
            'description' => 'x',
            'price' => self::LIST_PRICE,
            /* 0.00, NOT null: `products.sale_price` is NOT NULL, and `SalePriceBase::present()`
               already reads a zero sale price as ABSENT (`J17`), so zero is this schema's way of
               saying "no sale price" and null is a constraint violation. */
            'sale_price' => $salePrice,
            'product_stock' => 50,
            'track_stock' => 0,
            'stock_status' => 'in_stock',
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ])->save();

        return [$merchant, $store, $product];
    }

    private function flashSale(Store $store, Product $product, string $type, float $amount): void
    {
        $sale = new FlashSale();
        $sale->forceFill([
            'name' => 'Campaign ' . uniqid(),
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '00:00:00',
            'end_time' => '23:59:00',
            'sale_product' => json_encode([$product->id]),
            'discount_type' => $type,
            'discount_amount' => $amount,
            'is_active' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ])->save();

        (new FlashSale)->flushCache();
    }

    /** Enough of the panel to diagnose a failure without printing a whole page into the output. */
    private static function excerpt(string $html): string
    {
        $at = strpos($html, 'How this price was reached');

        return $at === false
            ? substr(strip_tags($html), 0, 400)
            : preg_replace('/\s+/', ' ', strip_tags(substr($html, $at, 700)));
    }
}
