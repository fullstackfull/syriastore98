<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Utility;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` — THE PROMISED PRE-ORDER DATE REACHES THE SHOPPER. «الطلب المسبق الاختياري والصريح.»
 * =================================================================================================
 *
 * Plan text, §04-B: `INV-006` is *optional and EXPLICIT pre-order*. The merchant half was built
 * first — a store-level default and a per-product promised date stored in one `settings` document
 * per store ({@see BackorderPromises}) — and that class's own docblock reserved the SHOPPER half for
 * the storefront tree: *"reaching the shopper means the product page, the basket and checkout."*
 * This is that half, and nothing else.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS BEING TESTED, AND THE ONE INVARIANT THAT MATTERS MOST
 * -------------------------------------------------------------------------------------------------
 *
 * Pure informational DISPLAY of data a merchant has already decided. No new field, no write, no
 * change to whether a sale is permitted. The invariant the file exists to defend:
 *
 *   A PROMISED DATE APPEARS ONLY ON A PERMITTED BACKORDER LINE — never on an in-stock line, never
 *   on an out-of-stock line the shop will refuse, EVEN WHEN A DATE IS STORED FOR THAT PRODUCT.
 *
 * A date is information about an already-permitted sale, never a permission; the whole decision
 * about whether a shop may oversell stays `BackorderPolicy::permitsOversell()`. The negative cases
 * below each store a real promise and assert the shopper is NOT shown it, because that is the way a
 * display edit would leak a sale the shop does not offer.
 *
 * -------------------------------------------------------------------------------------------------
 * DRIVEN OVER HTTP, ON THE SURFACES THE SHOPPER SEES, IN BOTH LANGUAGES
 * -------------------------------------------------------------------------------------------------
 *
 *   * the product-detail page (`GET {slug}/product/{slug}`), where the date renders inline;
 *   * the cart page, the checkout summary and the basket sidebar (`POST {slug}/cart-list-sidebar`,
 *     which renders all three from the shared `cart-line-availability` partial).
 *
 * The cart arm is also asserted at the PAYLOAD level, on BOTH basket readers
 * (`Cart::cart_list_cookie()` for a guest and `Api\ApiController::cart_list()` for a signed-in
 * shopper), because a key added to one arm only is shown to half the shoppers — the measured shape
 * of `GAP-241`'s own first fix, which both the existing availability suites guard.
 *
 * `APP_DEBUG` IS OFF, per CLAUDE.md §6: the debug bar injects its own badges and would add findings
 * a shopper never sees.
 */
final class Inv006PromisedDateReachesTheShopperTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    // ═══════════════════════════════════════════════════════════════ THE GATE, WITH NO VIEW IN THE WAY

    /**
     * THE ONE INVARIANT, AT THE SOURCE: the sentence is produced for a backorder and for nothing
     * else, whatever date it is handed.
     */
    public function test_the_date_is_shown_only_for_a_permitted_backorder(): void
    {
        $date = $this->futureDate();

        $this->assertNotSame(
            '',
            SaleAvailability::promisedArrivalNote(SaleAvailability::BACKORDER, $date),
            'a permitted backorder with a stored date must tell the shopper when to expect it'
        );

        foreach ([
            SaleAvailability::IN_STOCK,
            SaleAvailability::OUT_OF_STOCK,
            SaleAvailability::HELD_FOR_OTHERS,
        ] as $state) {
            $this->assertSame(
                '',
                SaleAvailability::promisedArrivalNote($state, $date),
                'a promised date must never appear on a `' . $state . '` line — a date is '
                . 'information about an already-permitted sale, never a permission, so it may not '
                . 'reach a shopper on a line the shop will not sell beyond stock.'
            );
        }

        $this->assertSame('', SaleAvailability::promisedArrivalNote(SaleAvailability::BACKORDER, null));
        $this->assertSame('', SaleAvailability::promisedArrivalNote(SaleAvailability::BACKORDER, ''));
    }

    // ═══════════════════════════════════════════════════════════════════════════ THE PRODUCT PAGE

    public function test_the_product_page_shows_the_promised_date_for_a_backorder(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'Promised kettle', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $body = $this->pageFor($store, $product, 'en');

        $this->assertStringContainsString(
            'data-ss-availability="' . SaleAvailability::BACKORDER . '"',
            $body,
            'premise: the fixture must render as a backorder, or the date case is vacuous'
        );

        $this->assertStringContainsString('data-ss-promised-date="' . $date . '"', $body,
            'the promised date is not carried to the shopper at all');
        $this->assertStringContainsString('Expected to arrive by', $body);
        $this->assertStringContainsString($this->humanDate($date, 'en'), $body,
            'the formatted promised-date string itself must appear to the shopper');
    }

    /**
     * THE GUARD, OVER HTTP: a date is STORED, the product is in stock, the shopper is told nothing.
     *
     * The promise is written deliberately — `rememberPromise()` does not care about stock — so the
     * only thing keeping the date off this page is the display gate, which is exactly what the bite
     * test removes.
     */
    public function test_a_product_in_stock_shows_no_promised_date_even_when_one_is_stored(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'Stocked kettle', 8, 'not_allow');
        $this->promise($store, $product, $this->futureDate(), $merchant);

        $body = $this->pageFor($store, $product, 'en');

        $this->assertStringContainsString('In Stock', $body, 'premise: the product is in stock');
        $this->assertStringNotContainsString('data-ss-promised-date', $body,
            'a date leaked onto an in-stock line');
        $this->assertStringNotContainsString('Expected to arrive by', $body);
    }

    /**
     * THE SHARPEST GUARD: a date is STORED, the shop will REFUSE the sale, the shopper is told
     * nothing — a promised arrival on a line the checkout refuses would read as a sale the shop
     * does not offer.
     */
    public function test_an_out_of_stock_product_shows_no_promised_date_even_when_one_is_stored(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'Sold out kettle', 0, 'not_allow');
        $this->promise($store, $product, $this->futureDate(), $merchant);

        $body = $this->pageFor($store, $product, 'en');

        $this->assertStringContainsString('Out of Stock', $body, 'premise: the product is out of stock');
        $this->assertStringNotContainsString('data-ss-promised-date', $body,
            'a promised date on a refused line tells the shopper a sale the shop will not make');
        $this->assertStringNotContainsString('Expected to arrive by', $body);
    }

    /** A backorder with NO stored date still says "available to order" and "as soon as it arrives" — just no date. */
    public function test_a_backorder_without_a_promise_shows_the_note_but_no_date(): void
    {
        [, $store] = $this->tenant();
        $product = $this->productIn($store, 'Undated backorder', 0, 'allow');

        $body = $this->pageFor($store, $product, 'en');

        $this->assertStringContainsString('Available to order', $body);
        $this->assertStringContainsString('we will send it as soon as it arrives', $body);
        $this->assertStringNotContainsString('data-ss-promised-date', $body,
            'nothing is promised, so no date must be invented');
    }

    /** A variant product's parent column is not its figure, so it carries no server-rendered promise. */
    public function test_a_variant_product_shows_no_promised_date(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'Variant kettle', 0, 'allow');
        $product->variant_product = 1;
        $product->product_attribute = json_encode([]);
        $product->save();
        $this->promise($store, $product->fresh(), $this->futureDate(), $merchant);

        $body = $this->pageFor($store, $product->fresh(), 'en');

        $this->assertStringNotContainsString('data-ss-promised-date', $body,
            'a variant product\'s availability is decided per variant by the price endpoint\'s JS; '
            . 'a product-level promised date here would be ambiguous');
    }

    public function test_the_product_page_shows_the_promised_date_in_arabic(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'Arabic promised kettle', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $body = $this->pageFor($store, $product, 'ar');

        $this->assertStringContainsString('data-ss-promised-date="' . $date . '"', $body,
            'premise: the date block did not render, so the language is not what is measured');
        $this->assertStringContainsString('من المتوقع وصوله', $body,
            'the Arabic visitor was shown the English promise sentence');
        $this->assertStringContainsString($this->humanDate($date, 'ar'), $body,
            'the Arabic-formatted date (Levantine month, Latin digits) must appear');
        $this->assertStringNotContainsString('Expected to arrive by', $body,
            'the page printed BOTH languages, so the key resolves twice or a literal is hard-coded');
    }

    // ═══════════════════════════════════════════════════════════════════ THE BASKET AND CHECKOUT

    public function test_all_three_basket_screens_show_the_promised_date_for_a_backorder(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-DATE-BACKORDER', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        foreach ($this->renderedViews($store, $sid, 'en') as $where => $html) {
            $this->assertNotSame('', $html, $where . ' rendered nothing at all');

            $this->assertStringContainsString(
                'data-ss-cart-availability="' . SaleAvailability::BACKORDER . '"',
                $html,
                $where . ' did not even mark the line a backorder (premise)'
            );
            $this->assertStringContainsString(
                'data-ss-cart-promised-date="' . $date . '"',
                $html,
                $where . ' does not carry the promised date'
            );
            $this->assertStringContainsString('Expected to arrive by', $html,
                $where . ' drew the marker but printed no promise sentence');
            $this->assertStringContainsString($this->humanDate($date, 'en'), $html,
                $where . ' printed no formatted date');
        }
    }

    public function test_a_backorder_basket_line_without_a_promise_shows_no_date(): void
    {
        [, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-DATE-NONE', 0, 'allow');

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        foreach ($this->renderedViews($store, $sid, 'en') as $where => $html) {
            $this->assertStringContainsString(
                'data-ss-cart-availability="' . SaleAvailability::BACKORDER . '"',
                $html,
                $where . ' did not mark the line a backorder (premise)'
            );
            $this->assertStringNotContainsString('data-ss-cart-promised-date', $html,
                $where . ' invented a date for a line the merchant promised nothing for');
        }
    }

    public function test_an_out_of_stock_basket_line_shows_no_promised_date_even_when_one_is_stored(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-DATE-GONE', 0, 'not_allow');
        $this->promise($store, $product, $this->futureDate(), $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        $html = $this->renderedViews($store, $sid, 'en')['cart page'];

        $this->assertStringContainsString(
            'data-ss-cart-availability="' . SaleAvailability::OUT_OF_STOCK . '"',
            $html,
            'premise: the line is out of stock'
        );
        $this->assertStringNotContainsString('data-ss-cart-promised-date', $html,
            'a promised date reached the basket on a line the shop will refuse');
    }

    public function test_a_healthy_basket_line_shows_no_promised_date(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-DATE-HEALTHY', 20, 'not_allow');
        $this->promise($store, $product, $this->futureDate(), $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        foreach ($this->renderedViews($store, $sid, 'en') as $where => $html) {
            $this->assertStringNotContainsString('data-ss-cart-promised-date', $html,
                $where . ' drew a date on a line that is simply in stock');
        }
    }

    public function test_the_basket_shows_the_promised_date_in_arabic(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-DATE-AR', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        foreach ($this->renderedViews($store, $sid, 'ar') as $where => $html) {
            $this->assertStringContainsString(
                'data-ss-cart-promised-date="' . $date . '"',
                $html,
                $where . ' drew no date block, so the language is not what is measured'
            );
            $this->assertStringContainsString('من المتوقع وصوله', $html,
                $where . ' printed the English promise sentence to an Arabic visitor');
            $this->assertStringContainsString($this->humanDate($date, 'ar'), $html,
                $where . ' printed no Arabic-formatted date');
            $this->assertStringNotContainsString('Expected to arrive by', $html,
                $where . ' printed BOTH languages');
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════ THE PAYLOAD, BOTH ARMS

    public function test_the_promised_date_key_is_written_by_the_guest_arm(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-PAYLOAD-GUEST', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::BACKORDER, $line['availability'] ?? null, 'premise');
        $this->assertSame($date, (string) ($line['availability_promised_date'] ?? ''),
            'the guest basket payload does not carry the promised date');
    }

    public function test_the_promised_date_key_is_written_by_the_signed_in_arm(): void
    {
        [$merchant, $store] = $this->tenant();
        $shopper = $this->shopperOf($store);
        $product = $this->productIn($store, 'INV006-PAYLOAD-SIGNED', 0, 'allow');
        $date = $this->futureDate();
        $this->promise($store, $product, $date, $merchant);

        $this->customerLine($shopper, $store, $product);

        $line = $this->onlyLine($this->signedInPayload($store, $shopper));

        $this->assertSame(SaleAvailability::BACKORDER, $line['availability'] ?? null, 'premise');
        $this->assertSame($date, (string) ($line['availability_promised_date'] ?? ''),
            'the signed-in basket payload does not carry the promised date — half the shoppers '
            . 'are told nothing, the shape of GAP-241\'s own first fix');
    }

    public function test_a_non_backorder_line_carries_an_empty_promised_date_key(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 'INV006-PAYLOAD-INSTOCK', 15, 'not_allow');
        $this->promise($store, $product, $this->futureDate(), $merchant);

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::IN_STOCK, $line['availability'] ?? null, 'premise');
        $this->assertSame('', (string) ($line['availability_promised_date'] ?? 'missing'),
            'an in-stock line must carry no promised date into orders.product_json');
    }

    // ═══════════════════════════════════════════════════════════════════════════════════ FIXTURES

    /** A tenant whose store really counts stock — otherwise every case reads IN_STOCK for free. */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function productIn($store, string $name, int $stock, string $backorder = 'not_allow'): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'detail' => 'x',
            'price' => 100.00,
            'sale_price' => 100.00,
            'track_stock' => 1,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'low_stock_threshold' => 0,
            'status' => 1,
            'variant_product' => 0,
            'trending' => 0,
            'stock_order_status' => $backorder,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** Record a merchant's promised date through the real writer. Asserts it stored. */
    private function promise($store, Product $product, string $date, $merchant): void
    {
        $reason = BackorderPromises::rememberPromise($store->id, $product->id, $date, $merchant->id);

        $this->assertSame('', $reason,
            'premise: the promise fixture was refused (' . $reason . '), so the case is vacuous');
        $this->assertSame($date, BackorderPromises::promisedDateFor($store->id, $product->id),
            'premise: the promised date did not round-trip through BackorderPromises');
    }

    private function shopperOf($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'Date',
            'email' => 'inv006-date-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id,
            'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function guestLine($store, string $sid, Product $product, int $variantId = 0): Cart
    {
        return Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => $variantId,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id, 'cookie_session_id' => $sid,
        ]);
    }

    private function customerLine(Customer $shopper, $store, Product $product, int $variantId = 0): Cart
    {
        return Cart::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => $variantId,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
        ]);
    }

    private function pageFor($store, Product $product, string $lang): string
    {
        $response = $this->withCookie('LANGUAGE', $lang)
            ->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->status(),
            'premise: the storefront product page must render, or every assertion is satisfied by '
            . 'an error page. Got ' . $response->status() . '.');

        return (string) $response->getContent();
    }

    /** The cart page, checkout summary and basket sidebar, as the AJAX route renders them. */
    private function renderedViews($store, string $sid, string $lang): array
    {
        $response = $this->withCookie('cart', $sid)
            ->withCookie('LANGUAGE', $lang)
            ->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $this->assertSame(200, $response->status(), 'premise: the basket route must answer 200');

        $body = json_decode((string) $response->getContent(), true) ?: [];

        return [
            'basket sidebar' => (string) ($body['html'] ?? ''),
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ];
    }

    /** The guest basket payload, called directly (the route renders views, not the keys). */
    private function guestPayload($store, string $sid): array
    {
        request()->cookies->set('cart', $sid);

        $envelope = json_decode(json_encode(
            Cart::cart_list_cookie(['slug' => $store->slug], $store->id)
        ), true);

        $this->assertIsArray($envelope);
        $this->assertArrayHasKey('data', $envelope, 'premise: unexpected guest envelope shape');

        return $envelope;
    }

    private function signedInPayload($store, Customer $shopper): array
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status());
        $this->assertSame(1, (int) $response->json('status'),
            'the basket was refused: ' . (string) $response->json('message'));

        return $response->json() ?: [];
    }

    private function onlyLine(array $payload): array
    {
        $lines = $payload['data']['product_list'] ?? [];

        $this->assertCount(1, $lines, 'the basket does not hold exactly one line');

        return array_values($lines)[0];
    }

    /** A date safely inside `BackorderPromises::HORIZON_DAYS` and in the future. */
    private function futureDate(): string
    {
        return now()->addDays(45)->format('Y-m-d');
    }

    /** The promised date formatted exactly as the view will, for a given locale. */
    private function humanDate(string $raw, string $locale): string
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);

        try {
            return Utility::formatMomentForLocale($raw, 'j F Y');
        } finally {
            app()->setLocale($previous);
        }
    }
}
