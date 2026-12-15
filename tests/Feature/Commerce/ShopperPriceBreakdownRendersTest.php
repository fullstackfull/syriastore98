<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Store;
use App\Services\Commerce\ShopperPriceExplanation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-006` — THE BREAKDOWN REALLY REACHES THE THREE SHOPPER SURFACES, IN BOTH LANGUAGES.
 * =================================================================================================
 *
 * `ShopperPriceExplanationTest` proves the SERVICE: that the figures are the server's, that they
 * reconcile with the charge, and that the projection cannot emit a forbidden field. None of that
 * is worth anything if no shopper ever sees it, which is the completion standard this project
 * states: *"a feature is NOT complete because it has a model, a migration, a service, an endpoint,
 * a test or a hidden screen."*
 *
 * So this file renders the real views through the real handlers and asserts the panel is THERE —
 * on the product page, in the cart summary, in the cart sidebar and in the checkout summary — with
 * the right figures in it, in Arabic as well as English.
 *
 * -------------------------------------------------------------------------------------------------
 * IT ALSO PINS A LIVE DEFECT THIS SLICE CLOSED, AND THAT CASE IS THE MOST VALUABLE ONE HERE
 * -------------------------------------------------------------------------------------------------
 * `test_the_cart_total_is_the_amount_the_checkout_will_charge` is a `GAP-143` (a) regression. Both
 * cart views computed their Total as `sub_total + tax_price`, and under the owner's ruling of
 * 2026-12-03 §1 Q1 the band is ALREADY inside the cart's merchandise figure. Measured through the
 * real basket reader on two 80.00 units with a 10% exclusive band: the cart printed **192.00**
 * where the checkout printed 176.00 and `place_order` charged 176.00. A shopper was shown a total
 * 16.00 above the card charge on the page immediately before checkout.
 *
 * The case asserts the CART, the CHECKOUT and the SERVER'S PAYABLE are one figure, which is what
 * makes it a regression test for the defect rather than a snapshot of the fix: pinning only the
 * cart would pass again the day the checkout drifted.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ARABIC CASE ASSERTS THE ENGLISH WORDING IS ABSENT, NOT JUST THAT ARABIC IS PRESENT
 * -------------------------------------------------------------------------------------------------
 * `__()` falls back to its key, so an untranslated panel renders perfectly, in the right direction,
 * with HTTP 200 and no log line. Asserting "the Arabic string is somewhere in the page" passes on a
 * page that also still carries the English one. Both directions are asserted.
 *
 * @see \App\Services\Commerce\ShopperPriceExplanation
 * @see \Tests\Feature\Commerce\ShopperPriceExplanationTest  the service's own guarantees
 */
final class ShopperPriceBreakdownRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(string $shipping = 'off'): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'render006-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => $shipping, 'modules' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'render006', 'slug' => 'render006-' . uniqid(),
            'price' => 100.00, 'sale_price' => 80.00,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function taxBand($store, Product $product, float $rate): void
    {
        $taxId = DB::table('taxes')->insertGetId([
            'name' => 'render006-vat', 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('tax_methods')->insert([
            'name' => 'VAT', 'tax_rate' => (string) $rate, 'tax_id' => $taxId,
            'priority' => '1', 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $product->tax_id = $taxId;
        $product->save();
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Ren', 'last_name' => 'Der', 'email' => 'render006-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function basket($store, Customer $customer, Product $product, int $qty = 1): void
    {
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?? $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();
    }

    /**
     * The three cart/checkout views, rendered by the ONE handler that renders them in production.
     *
     * `CartController::cart_list_sidebar()` is the only render site of all three (grepped), and
     * the cart and checkout pages are both filled from it by `get_cartlist()`, so driving it is
     * driving the real surfaces rather than a view in isolation.
     *
     * @return array{html: string, checkout_html: string, checkout_html_2: string, json: array<string, mixed>}
     */
    private function cartSurfaces($store, Customer $shopper): array
    {
        $this->actingAs($shopper, 'customers');

        $response = $this->post('/' . $store->slug . '/cart-list-sidebar', []);

        $this->assertSame(200, $response->status(),
            'premise: the cart surfaces answered 200. Body: ' . substr($response->getContent(), 0, 400));

        $json = (array) $response->json();

        $this->assertSame(1, (int) ($json['status'] ?? 0),
            'premise: the basket read succeeded. Body: ' . json_encode(array_keys($json)));

        foreach (['html', 'checkout_html', 'checkout_html_2'] as $key) {
            $this->assertArrayHasKey($key, $json, sprintf('premise: the handler rendered %s.', $key));
        }

        return [
            'html' => (string) $json['html'],
            'checkout_html' => (string) $json['checkout_html'],
            'checkout_html_2' => (string) $json['checkout_html_2'],
            'json' => $json,
        ];
    }

    /**
     * THE AMOUNT THE SERVER WILL CHARGE, from the reader the order is priced from.
     *
     * `cart_list_sidebar()` publishes `sub_total` and does NOT republish `total_sub_price`, so
     * reading its JSON would compare the pages against a DIFFERENT figure than the one that reaches
     * the order. `ApiController::cart_list()` is where `total_sub_price` is assembled and where
     * `ApiController::place_order()` reads the payable from, and `CartController::cart_list_sidebar()`
     * calls it exactly this way — so calling it here asks the question the case is named after
     * rather than a cheaper one that happens to agree.
     */
    private function serverPayable($store, Customer $shopper): float
    {
        $this->actingAs($shopper, 'customers');

        $request = \Illuminate\Http\Request::create('/api/' . $store->slug . '/cart-list', 'POST');
        $data = (new \App\Http\Controllers\Api\ApiController)->cart_list($request, $store->slug);
        $payload = $data->getData();

        $this->assertSame(1, (int) ($payload->status ?? 0),
            'premise: the authoritative basket read succeeded.');

        return round((float) ($payload->data->total_sub_price ?? 0), 2);
    }

    /** Every currency figure in a rendered panel, as plain numbers. */
    private function panelAmounts(string $html): array
    {
        $found = [];

        if (preg_match('~<dl class="ss-pricebreak__rows">(.*?)</dl>~s', $html, $block) !== 1) {
            return $found;
        }

        preg_match_all('~<bdi>([^<]*)</bdi>~', $block[1], $matches);

        foreach ($matches[1] as $raw) {
            $found[] = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $found;
    }

    /*
    |--------------------------------------------------------------------------
    | (a) THE PANEL IS ON ALL THREE SURFACES
    |--------------------------------------------------------------------------
    */

    public function test_the_product_page_shows_how_the_price_is_made_up(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->status(),
            'premise: the product page answered 200.');

        $html = $response->getContent();

        $this->assertStringContainsString('ss-pricebreak', $html,
            'the shopper-facing breakdown is not on the product page at all. PRICE-006 asks for it '
            . 'on the storefront surfaces, and a service nobody renders is not the requirement.');
        $this->assertStringContainsString('How this price is made up', $html);

        $amounts = $this->panelAmounts($html);

        $this->assertNotSame([], $amounts, 'the panel rendered no figures. HTML around it: '
            . substr((string) strstr($html, 'ss-pricebreak'), 0, 600));

        // 100.00 list, 80.00 sale price: original, the 20.00 saving, and the 80.00 charged.
        $this->assertCount(3, $amounts, 'figures: ' . json_encode($amounts));
        $this->assertStringContainsString('100.00', $amounts[0]);
        $this->assertStringContainsString('20.00', $amounts[1]);
        $this->assertStringContainsString("\u{2212}", $amounts[1],
            'a saving must carry U+2212 MINUS SIGN, not a hyphen: in an RTL paragraph an '
            . 'unisolated hyphen can render at the wrong end of the run and invert a discount '
            . 'into a surcharge.');
        $this->assertStringContainsString('80.00', $amounts[2]);
    }

    public function test_a_variant_product_gets_no_panel_rather_than_one_about_its_parent(): void
    {
        [, $store] = $this->tenant();

        /*
         * `product_attribute => '[]'` is load-bearing and is NOT a convenience. `variant.blade.php`
         * opens with `json_decode($product->product_attribute)` and then `@foreach`es it, so a
         * `variant_product = 1` row whose attribute JSON is null answers HTTP 500 on the product
         * page — measured, and entirely independent of this slice (the same 500 is there on the
         * parent commit). An empty array is the state of a variant product with no attributes
         * configured yet, which renders, so the case tests THIS slice's decision rather than
         * photographing that unrelated 500 as a pass.
         */
        $product = $this->product($store, ['variant_product' => 1, 'product_attribute' => '[]']);

        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->status(),
            'premise: the variant product page rendered, so the absence below is this slice\'s '
            . 'decision and not a page that failed to render at all.');
        $this->assertStringNotContainsString('ss-pricebreak', $response->getContent(),
            'a variant product\'s price is on the chosen variant\'s row and the page rewrites it '
            . 'from the price endpoint, so a panel built from the PARENT would explain a figure '
            . 'the page is not showing.');
    }

    public function test_the_cart_and_checkout_summaries_both_show_the_breakdown(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);

        $surfaces = $this->cartSurfaces($store, $shopper);

        foreach (['html' => 'the cart sidebar', 'checkout_html' => 'the cart page',
            'checkout_html_2' => 'the checkout summary'] as $key => $label) {
            $this->assertStringContainsString('ss-pricebreak', $surfaces[$key], sprintf(
                '%s carries no breakdown. PRICE-006 names the cart and checkout surfaces '
                . 'explicitly.', $label
            ));

            $amounts = $this->panelAmounts($surfaces[$key]);

            $this->assertNotSame([], $amounts, sprintf('%s rendered an empty panel.', $label));

            // 2 x 100.00 original, 40.00 saved, 160.00 payable.
            $this->assertStringContainsString('200.00', $amounts[0], sprintf('%s: %s', $label, json_encode($amounts)));
            $this->assertStringContainsString('40.00', $amounts[1], sprintf('%s: %s', $label, json_encode($amounts)));
            $this->assertStringContainsString('160.00', $amounts[count($amounts) - 1], sprintf('%s: %s', $label, json_encode($amounts)));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | (b) GAP-143 (a) — THE CART TOTAL IS THE AMOUNT THE CHECKOUT WILL CHARGE
    |--------------------------------------------------------------------------
    */

    public function test_the_cart_total_is_the_amount_the_checkout_will_charge(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->taxBand($store, $product, 10.0);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);

        $surfaces = $this->cartSurfaces($store, $shopper);
        $payable = round((float) ($surfaces['json']['sub_total'] ?? 0), 2);

        // The engine charges 88.00 a unit with the band inside it, so the basket is 176.00.
        $this->assertSame(176.00, round((float) Product::ProductPrice($store->slug, $product->id) * 2, 2),
            'premise: the engine charges 176.00 for this basket.');

        /*
         * THE DEFECT, STATED AS THE ASSERTION. `sub_total + tax_price` is 192.00 on this fixture
         * and was what both cart views printed. 192.00 must not appear as a total on any of the
         * three surfaces, and 176.00 must.
         */
        foreach (['html' => 'the cart sidebar', 'checkout_html' => 'the cart page',
            'checkout_html_2' => 'the checkout summary'] as $key => $label) {
            $html = $surfaces[$key];

            $this->assertStringNotContainsString('192.00', $html, sprintf(
                'GAP-143 (a): %s prints 192.00, which is the basket with the tax band added a '
                . 'second time. The band is already inside the cart merchandise figure and '
                . 'place_order charges 176.00, so the shopper was shown a total 16.00 above the '
                . 'card charge on the screen before checkout.', $label
            ));

            $this->assertStringContainsString('176.00', $html, sprintf(
                '%s does not print the amount the checkout will actually charge.', $label
            ));
        }

        $this->assertSame(176.00, $this->serverPayable($store, $shopper),
            'and the figure `place_order` prices the order from is that same 176.00, so the three '
            . 'surfaces agree against the CHARGE rather than merely against each other.');

        // The breakdown's own total row, on every surface, is the same figure.
        foreach (['html', 'checkout_html', 'checkout_html_2'] as $key) {
            $amounts = $this->panelAmounts($surfaces[$key]);
            $this->assertNotSame([], $amounts);
            $this->assertStringContainsString('176.00', implode(' ', $amounts), sprintf(
                'the breakdown on %s does not reconcile to the charge. Figures: %s',
                $key, json_encode($amounts)
            ));
        }

        $this->assertGreaterThan(0.0, $payable, 'premise: the handler published a subtotal.');
    }

    /*
    |--------------------------------------------------------------------------
    | (c) BOTH DIRECTIONS
    |--------------------------------------------------------------------------
    */

    public function test_the_panel_renders_in_arabic_without_the_english_wording(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        /*
         * `App::setLocale('ar')` IN THE TEST BODY IS NOT ENOUGH, AND THE FAILURE IS SILENT.
         * `ThemeLanguage::handle()` re-resolves the locale on every storefront request and
         * `ViewServiceProvider`'s storefront composer resolves it a second time, both from the
         * visitor's LANGUAGE cookie then the STORE's `default_language` — so a locale set in the
         * test is overwritten before any view renders and the page comes back `lang="en"`. An
         * Arabic shop is the product state this case is about, so it is set where the product
         * keeps it. `Store` is Cachable; `save()` goes through Eloquent, which flushes.
         */
        $store->default_language = 'ar';
        $store->save();

        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);
        $this->assertSame(200, $response->status());

        $html = $response->getContent();

        $this->assertStringContainsString('ss-pricebreak', $html, 'the panel is absent in Arabic.');
        $this->assertStringContainsString('كيف يتكوّن هذا السعر', $html,
            'the Arabic disclosure label is missing, so the panel is rendering its English key.');
        $this->assertStringContainsString('السعر الأصلي', $html,
            'the Arabic row label for the original price is missing.');

        $this->assertStringNotContainsString('How this price is made up', $html,
            'THE HALF THAT MATTERS: __() falls back to its key, so an untranslated panel renders '
            . 'perfectly in the right direction with English words in it. Asserting only that the '
            . 'Arabic is present passes on a page that still carries the English too.');
        $this->assertStringNotContainsString('Original price', $html);
    }

    public function test_the_panel_carries_no_physical_direction_utility(): void
    {
        /*
         * A physical utility (`ml-`, `pr-`, `text-left`, `border-l`) is wrong in Arabic only —
         * the direction nobody checks first — and the panel's own CSS is entirely logical, so one
         * in the markup would silently defeat it. Asserted over the PARTIAL's source with its
         * Blade comments stripped, because the docblock above it names these classes while
         * explaining their absence: CLAUDE.md records eight occasions on which a census was
         * satisfied, or broken, by prose about the thing it measures.
         */
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/front_end/partials/price-breakdown.blade.php'
        );

        $stripped = preg_replace('~\{\{--.*?--\}\}~s', '', $source);

        $this->assertNotSame($source, $stripped,
            'premise: the partial really does carry Blade comments, so the strip is doing work '
            . 'and this case is not passing because the regex matched nothing.');

        foreach ([
            'ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right', 'border-l', 'border-r',
            'left-', 'right-', 'rounded-l', 'rounded-r',
        ] as $physical) {
            $this->assertStringNotContainsString($physical, (string) $stripped, sprintf(
                'the breakdown partial carries the physical-direction class "%s". The component is '
                . 'built on logical properties so it mirrors itself under dir="rtl"; a physical '
                . 'class defeats that in Arabic and in Arabic only.', $physical
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | (d) THE RENDERED HTML DISCLOSES NOTHING THE RULING FORBIDS
    |--------------------------------------------------------------------------
    */

    /**
     * The redaction, asserted where a shopper would actually read it.
     *
     * `ShopperPriceExplanationTest` asserts it on the service's payload, which is the enforcement
     * point. This asserts it on the BYTES the browser receives, with a fixture carrying a cost
     * price, a flash sale, a sale price, a tax band and a customer segment at once — because a
     * panel is not the only thing a view can print, and the requirement is about the page.
     */
    public function test_the_rendered_panel_discloses_no_cost_margin_rule_or_segment(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store, ['cost_price' => 42.50]);
        $this->taxBand($store, $product, 10.0);

        FlashSale::forceCreate([
            'name' => 'SECRET-CAMPAIGN', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => 'percentage', 'discount_amount' => 10, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $store->created_by, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();

        DB::table('customer_segments')->insert([
            'store_id' => $store->id, 'created_by' => $store->created_by,
            'name' => 'PLATINUM-TIER', 'kind' => 'static', 'definition' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);
        $this->assertSame(200, $response->status());

        $html = (string) $response->getContent();
        $this->assertStringContainsString('ss-pricebreak', $html,
            'premise: the panel rendered, so there is something to inspect.');

        // The panel's own markup, isolated: the rest of the page is not this slice's subject.
        $panel = '';
        if (preg_match('~<details class="ss-pricebreak[^"]*"[^>]*>(.*?)</details>~s', $html, $m) === 1) {
            $panel = $m[0];
        }

        $this->assertNotSame('', $panel, 'the panel markup could not be isolated.');

        foreach (['42.50', '42.5', 'cost', 'margin', 'profit', 'PLATINUM-TIER', 'segment',
            'SECRET-CAMPAIGN', 'flash', 'price list', 'price_list', 'wholesale', 'tier',
            'sale_price', 'engine'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $panel, sprintf(
                'the rendered breakdown discloses "%s". Owner ruling 2026-12-13 forbids merchant '
                . 'costs, profit margins, confidential pricing rules, customer-segment '
                . 'definitions and internal commercial configuration. Panel: %s',
                $forbidden, $panel
            ));
        }
    }

    public function test_the_panel_is_absent_when_the_breakdown_cannot_be_shown(): void
    {
        // The honest negative: the surface must degrade to "the price, with no explanation" and
        // never to a half-rendered panel or an empty disclosure a shopper can open onto nothing.
        $rendered = view('front_end.partials.price-breakdown', [
            'ssPriceBreakdown' => [
                'scope' => ShopperPriceExplanation::SCOPE_BASKET,
                'store_id' => 1, 'qty' => 0, 'rows' => [], 'payable' => null,
                'reconciled' => false, 'notes' => ['breakdown_unavailable'],
            ],
        ])->render();

        $this->assertSame('', trim($rendered),
            'an unreconciled breakdown must render NOTHING. Rendered: ' . $rendered);

        // And the control, so the assertion above is not satisfied by a partial that never renders.
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $live = view('front_end.partials.price-breakdown', [
            'ssPriceBreakdown' => ShopperPriceExplanation::forProductLine(
                Store::findOrFail($store->id), $product
            ),
        ])->render();

        $this->assertStringContainsString('ss-pricebreak', $live,
            'control: a reconciled breakdown DOES render, so the empty case above is the refusal '
            . 'and not a broken partial.');
    }

    /**
     * A FRACTIONAL DELIVERY CHARGE STILL GETS A PANEL -- the case the slice's own fixtures could
     * not see.
     *
     * `CartController::cart_list_sidebar()` carried `(float) (int) ($request['shipping_final_price']
     * ?? 0)` when PRICE-006 landed, on a comment claiming both basket readers take `(int)` and that
     * the cast was therefore mirrored rather than introduced. Both readers are `(float)`
     * (`ApiController::cart_list()` and `Cart::cart_list_cookie()`), because the `#137` audit
     * removed the `(int)` from them -- so the cast mirrored nothing. On a store charging 25.50 the
     * payable kept the 0.50 and the shipping row lost it, `settle()` found a >= 0.005 disagreement
     * and `unavailable()` fired: ALL THREE cart panels rendered NOTHING. A shopper on a
     * fractional-carriage store never saw the feature at all.
     *
     * WHY NOTHING CAUGHT IT, which is the part worth carrying. Every shipping fixture in this file
     * was a whole number, and the service-level cases call `forBasket()` directly with a float they
     * choose, so the `(int)` sat on a line no test executed. The defect is invisible to any test
     * that does not post a FRACTION through the HANDLER.
     *
     * The assertion is deliberately two-sided: the panel renders AND the carriage figure is
     * 25.50 rather than 25. Asserting only that something rendered would pass again the day the
     * row silently truncated while still reconciling against a truncated payable.
     */
    #[Test]
    public function test_a_fractional_delivery_charge_still_gets_a_panel(): void
    {
        [$merchant, $store] = $this->tenant('on');
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);

        $this->actingAs($shopper, 'customers');

        $response = $this->post('/' . $store->slug . '/cart-list-sidebar', [
            'shipping_price' => '25.50',
        ]);

        $this->assertSame(200, $response->status(),
            'premise: the cart surfaces answered 200. Body: ' . substr($response->getContent(), 0, 300));

        $json = (array) $response->json();

        $this->assertSame(1, (int) ($json['status'] ?? 0),
            'premise: the basket read succeeded.');

        foreach (['html', 'checkout_html', 'checkout_html_2'] as $key) {
            $html = (string) ($json[$key] ?? '');

            $this->assertStringContainsString('ss-pricebreak', $html, sprintf(
                'A fractional delivery charge withdrew the whole breakdown on %s. That is the '
                . '(float)(int) divergence: the payable keeps the fraction and the shipping row '
                . 'loses it, so settle() refuses its own figure.', $key));

            $this->assertStringContainsString('25.50', $html, sprintf(
                'The panel on %s rendered but the carriage figure was truncated. The row must '
                . 'carry the same fraction the payable was built from.', $key));

            $this->assertStringNotContainsString('breakdown_unavailable', $html, sprintf(
                'The withdrawal note reached a shopper on %s.', $key));
        }
    }
}
