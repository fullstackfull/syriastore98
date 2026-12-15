<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` / `INV-004` AT THE BASKET AND THE CHECKOUT — THE SHOPPER IS TOLD WHERE THEY PAY.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B:
 *
 *     INV-004  منع البيع فوق المتاح افتراضياً.          prevent selling above available BY DEFAULT
 *     INV-006  الطلب المسبق الاختياري والصريح.          optional and EXPLICIT pre-order
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PRODUCT PAGE WAS NOT ENOUGH
 * -------------------------------------------------------------------------------------------------
 *
 * «صريح» — explicit — is a property of the moment of sale, not of one screen. A shopper reaches
 * checkout from a basket saved last week, from a wishlist, from a price-drop email or from a shared
 * link, and the merchant may have granted the backorder permission (or sold the last unit) since the
 * line went in. With the note only on the product page, the one screen where money is committed was
 * the one screen that said nothing, and the shopper met `INV-004`'s refusal as `{status: 0}`.
 *
 * -------------------------------------------------------------------------------------------------
 * THERE ARE **TWO** BASKET READERS AND BOTH FEED THE SAME THREE VIEWS
 * -------------------------------------------------------------------------------------------------
 *
 * `CartController::cart_list_sidebar()` reads `Cart::cart_list_cookie()` for a guest and
 * `Api\ApiController::cart_list()` for a signed-in shopper, then renders `cart-list-sidebar`,
 * `cart-list` and `checkout-cart-list` from whichever payload it got. So a key added to one arm is
 * shown to HALF the shoppers and nothing says so — the measured shape of GAP-241's own first fix,
 * where the server published `unavailable_products` and no view rendered it. Every payload case
 * below is therefore driven on BOTH arms, and
 * {@see test_both_arms_agree_about_the_same_basket} compares them directly.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NOTE'S ABSENCE IS ASSERTED AS CAREFULLY AS ITS PRESENCE
 * -------------------------------------------------------------------------------------------------
 *
 * A healthy basket must draw NOTHING. A badge on every line would train shoppers to ignore the one
 * line that matters, and `SaleAvailability::note()` returns `''` for `IN_STOCK` precisely so the
 * view has nothing to draw. That is asserted in both the payload and the rendered HTML, because an
 * empty key and a hidden element are different failures.
 */
class CartTellsTheShopperAboutStockTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** A tenant whose store really counts stock — without this every case below reads IN_STOCK. */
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

    /**
     * A STOCK-COUNTING PRODUCT. `track_stock = 1` is the half that matters: with 0 the product's
     * availability is `stock_status` and no figure is consulted, which is a different case (and is
     * {@see test_a_product_that_does_not_count_its_units_is_unaffected}).
     */
    private function productIn($store, string $name, int $stock, string $backorder = 'not_allow'): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 100.00,
            'sale_price' => 100.00,
            'track_stock' => 1,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'low_stock_threshold' => 0,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => $backorder,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function shopperOf($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'Stock',
            'email' => 'inv006-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id,
            'status' => 1, 'register_type' => 'email',
        ]);
    }

    /**
     * The guest basket's payload.
     *
     * `request()->cookies->set()` AND NOT `$this->withCookie()`, which cost a red run here.
     * `Cart::cart_list_cookie()` reads `Cookie::get('cart')` off the CURRENT request and takes no
     * cookie argument, while `withCookie()` arms the NEXT HTTP request — so the method is called
     * with no basket at all and answers an EMPTY `product_list`. That reads exactly like "the
     * change did not work", and the HTTP cases further down passed throughout, which is the
     * misleading half. `CartDelistedProductSnapshotTest` records the same finding.
     *
     * The method is called directly rather than through `POST {slug}/cart-list-sidebar` because
     * that route renders VIEWS: `product_list` and these two keys never appear in its response.
     * The rendering is driven separately, through the route, below.
     */
    private function guestPayload($store, string $sid): array
    {
        request()->cookies->set('cart', $sid);

        $envelope = json_decode(json_encode(
            Cart::cart_list_cookie(['slug' => $store->slug], $store->id)
        ), true);

        $this->assertIsArray($envelope);
        $this->assertArrayHasKey(
            'data',
            $envelope,
            'premise: the guest arm did not answer with its usual {status, message, data} envelope'
        );

        return $envelope;
    }

    /** The signed-in basket's payload, over the storefront API the controller really calls. */
    private function signedInPayload($store, Customer $shopper): array
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status());
        $this->assertSame(
            1,
            (int) $response->json('status'),
            'the basket was refused outright, so no line can be inspected: '
            . (string) $response->json('message')
        );

        return $response->json() ?: [];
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

    /** The one line of a single-line basket, from either arm's payload. */
    private function onlyLine(array $payload): array
    {
        $lines = $payload['data']['product_list'] ?? [];

        $this->assertCount(1, $lines, 'the basket does not hold exactly one line');

        return array_values($lines)[0];
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE PREMISES

    /**
     * PREMISE: THE STORE REALLY COUNTS STOCK IN THIS RUN.
     *
     * Without the `stock_management` row every case below would read `IN_STOCK` for a legitimate
     * reason — `PaymentController::assertCartAvailable()` returns early for such a store, so
     * nothing refuses anything and the note would correctly be absent. The whole file would pass
     * while measuring nothing.
     */
    public function test_the_premise_that_the_fixture_store_counts_stock(): void
    {
        [, $store] = $this->tenant();

        $this->assertTrue(
            SaleAvailability::storeCountsStock($store),
            'PREMISE: the fixture store does not manage stock, so every case here is vacuous'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════════ THE PAYLOAD

    public function test_a_backorder_line_is_named_as_one_on_the_guest_arm(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-GUEST-BACKORDER', 0, 'allow');
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(
            SaleAvailability::BACKORDER,
            $line['availability'] ?? null,
            'a guest\'s basket does not say the line is a backorder, so the shopper reaches '
            . 'checkout believing the goods are on the shelf'
        );
        $this->assertNotSame('', (string) ($line['availability_note'] ?? ''));
    }

    public function test_a_backorder_line_is_named_as_one_on_the_signed_in_arm(): void
    {
        [, $store] = $this->tenant();
        $shopper = $this->shopperOf($store);

        $product = $this->productIn($store, 'INV006-SIGNED-BACKORDER', 0, 'allow');
        $this->customerLine($shopper, $store, $product);

        $line = $this->onlyLine($this->signedInPayload($store, $shopper));

        $this->assertSame(
            SaleAvailability::BACKORDER,
            $line['availability'] ?? null,
            'the signed-in arm was not changed, so half the shoppers are told nothing -- the '
            . 'measured shape of GAP-241\'s own first fix'
        );
        $this->assertNotSame('', (string) ($line['availability_note'] ?? ''));
    }

    /**
     * THE ARMS AGREE, LINE FOR LINE, ABOUT THE SAME THREE PRODUCTS.
     *
     * The case that fails if either arm is changed alone — and it is keyed on the STATE of each
     * named product rather than on list order, because the two readers key `product_list`
     * differently (one by `carts.id`, one by loop position) and an order-keyed comparison would be
     * measuring that instead.
     */
    public function test_both_arms_agree_about_the_same_basket(): void
    {
        [, $store] = $this->tenant();
        $shopper = $this->shopperOf($store);
        $sid = 'inv006-' . uniqid();

        $expected = [];

        foreach ([
            ['INV006-BOTH-ON-SHELF', 7, 'not_allow', SaleAvailability::IN_STOCK],
            ['INV006-BOTH-BACKORDER', 0, 'allow', SaleAvailability::BACKORDER],
            ['INV006-BOTH-GONE', 0, 'not_allow', SaleAvailability::OUT_OF_STOCK],
        ] as [$name, $stock, $backorder, $state]) {
            $product = $this->productIn($store, $name, $stock, $backorder);
            $this->guestLine($store, $sid, $product);
            $this->customerLine($shopper, $store, $product);
            $expected[(int) $product->id] = $state;
        }

        $read = function (array $payload): array {
            $states = [];

            foreach ($payload['data']['product_list'] ?? [] as $line) {
                $states[(int) $line['product_id']] = $line['availability'] ?? null;
            }

            return $states;
        };

        $signedIn = $read($this->signedInPayload($store, $shopper));
        $guest = $read($this->guestPayload($store, $sid));

        /*
         * SORTED BEFORE COMPARING, because `assertSame` on an array compares KEY ORDER and order is
         * not the claim — it cost a red run whose diff showed three identical pairs. The two readers
         * key `product_list` differently on purpose (one by `carts.id`, one by loop position) and
         * they build it in different orders; comparing order would be measuring that instead, and
         * `cart_id`'s meaning per arm is pinned by its own tests elsewhere.
         */
        ksort($expected);
        ksort($signedIn);
        ksort($guest);

        $this->assertSame($expected, $signedIn, 'the signed-in arm disagrees with the engine');
        $this->assertSame($expected, $guest, 'the guest arm disagrees with the engine');
        $this->assertSame($guest, $signedIn, 'the two basket readers disagree with EACH OTHER');
    }

    // ═════════════════════════════════════════════════ INV-006 (i): THE PROMISED DATE ON THE LINE

    /**
     * `INV-006` (i): A BACKORDER LINE CARRIES THE STORE'S PROMISED DATE ON THE GUEST ARM, so it
     * flows into `orders.product_json` verbatim when the guest checks out.
     */
    public function test_a_backorder_line_carries_the_promised_date_on_the_guest_arm(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-GUEST-PROMISE', 0, 'allow');
        $date = date('Y-m-d', strtotime('+21 days'));
        $this->assertSame('', BackorderPromises::rememberPromise($store->id, $product->id, $date, $store->created_by),
            'premise: the store promise was refused.');

        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::BACKORDER, $line['availability'] ?? null, 'premise: not a backorder');
        $this->assertSame(
            $date,
            $line[SaleAvailability::PROMISED_KEY] ?? null,
            'INV-006 (i): the guest basket line does not carry the promised date, so a guest order '
            . 'records no date and the merchant cannot tell the packer when it was promised.'
        );
    }

    /** `INV-006` (i): the same on the signed-in arm — both readers write the key or half carry it. */
    public function test_a_backorder_line_carries_the_promised_date_on_the_signed_in_arm(): void
    {
        [, $store] = $this->tenant();
        $shopper = $this->shopperOf($store);

        $product = $this->productIn($store, 'INV006-SIGNED-PROMISE', 0, 'notify_customer');
        $date = date('Y-m-d', strtotime('+45 days'));
        $this->assertSame('', BackorderPromises::rememberPromise($store->id, $product->id, $date, $store->created_by),
            'premise: the store promise was refused.');

        $this->customerLine($shopper, $store, $product);

        $line = $this->onlyLine($this->signedInPayload($store, $shopper));

        $this->assertSame(SaleAvailability::BACKORDER, $line['availability'] ?? null, 'premise: not a backorder');
        $this->assertSame($date, $line[SaleAvailability::PROMISED_KEY] ?? null,
            'INV-006 (i): the signed-in arm does not carry the promised date.');
    }

    /**
     * `INV-006` (iii): A BACKORDER WITH NO STORE PROMISE CARRIES NO KEY AT ALL — a backorder with no
     * date, never an error and never an empty key on every line.
     */
    public function test_a_backorder_line_with_no_promise_carries_no_promised_key(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $this->productIn($store, 'INV006-NO-PROMISE', 0, 'allow'));

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::BACKORDER, $line['availability'] ?? null, 'premise: not a backorder');
        $this->assertArrayNotHasKey(
            SaleAvailability::PROMISED_KEY,
            $line,
            'INV-006 (iii): a backorder with no promise added a key anyway, which an order would then '
            . 'carry as a null promise on every line.'
        );
    }

    /**
     * A STORE PROMISE DOES NOT PUT A DATE ON A LINE THAT IS IN STOCK. The promise is keyed on the
     * product, but the date is information about a BACKORDER, so a product that happens to be on the
     * shelf carries none — the invariant that the date is never a claim about an on-shelf line.
     */
    public function test_an_in_stock_line_never_carries_a_promised_key_even_with_a_store_promise(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-ON-SHELF-PROMISE', 9, 'allow');
        $this->assertSame('', BackorderPromises::rememberPromise($store->id, $product->id, date('Y-m-d', strtotime('+10 days')), $store->created_by));

        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::IN_STOCK, $line['availability'] ?? null, 'premise: not in stock');
        $this->assertArrayNotHasKey(SaleAvailability::PROMISED_KEY, $line,
            'an in-stock line carried a promised date, telling the shopper to wait for something on the shelf.');
    }

    public function test_a_healthy_line_carries_an_empty_note_so_nothing_is_drawn(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-HEALTHY', 12);
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::IN_STOCK, $line['availability'] ?? null);
        $this->assertSame(
            '',
            (string) ($line['availability_note'] ?? 'missing'),
            'a badge on every line trains a shopper to ignore the one line that matters'
        );
    }

    /**
     * `INV-009` — A NEGATIVE FIGURE IS NOT A QUANTITY AVAILABLE FOR IMMEDIATE SALE.
     *
     * The clamp lives in `InventoryQuantities::availableUnits()` and this asserts the basket reads
     * through it: a product at MINUS THREE with no permission must say out of stock, not print a
     * negative and not read as available.
     *
     * **AND WHAT THIS CASE DOES NOT GUARD, SAID HERE SO NOBODY ASSUMES IT DOES.** The bite test
     * measured the clamp's removal as a SURVIVOR here, correctly: the basket payload publishes the
     * STATE and the NOTE, never the figure, so -3 is still not `> 0` and every word the cart says
     * is unchanged. The clamp's guard belongs where the figure is published and it is there —
     * `ShopperIsToldWhatTheyAreBuyingTest::test_a_negative_column_is_not_available` CATCHES the
     * same mutation. Publishing `available` in this payload to give the roster a target would be
     * widening a storefront contract for a test's benefit.
     */
    public function test_a_negative_figure_reads_as_out_of_stock_and_never_as_available(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-NEGATIVE', -3);
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::OUT_OF_STOCK, $line['availability'] ?? null);
        $this->assertStringNotContainsString(
            '-3',
            (string) ($line['availability_note'] ?? ''),
            'the note printed the raw negative figure at the shopper'
        );
    }

    /**
     * A VARIANT LINE READS THE VARIANT'S OWN STOCK, AND THE PARENT'S FIGURE IS NOT ITS FIGURE.
     *
     * The parent of a variant product commonly reads 0 while its variants hold stock —
     * `ProductStockService` debits `product_variants.stock` — so keying the label on the parent
     * would print "Out of Stock" on a line the shop will happily sell. The fixture is built that
     * way round on purpose: parent 0, variant 5.
     */
    public function test_a_variant_line_reads_the_variants_stock_and_not_the_parents(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-VARIANT-PARENT', 0);
        $product->variant_product = 1;
        $product->save();

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'S-Red',
            'sku' => 'INV006-' . uniqid(),
            'price' => 100.00,
            'stock' => 5,
            'stock_order_status' => 'not_allow',
            'variation_option' => 'manage_stock',
            'store_id' => $store->id,
        ]);

        $this->guestLine($store, $sid, $product, (int) $variant->id);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(
            SaleAvailability::IN_STOCK,
            $line['availability'] ?? null,
            'the parent\'s zero decided the label, so every variant product whose parent reads 0 '
            . 'is presented as unsellable'
        );
    }

    /**
     * A PRODUCT THE MERCHANT ASKED NOT TO COUNT. `track_stock = 0` means *do not count this
     * product's units* — its availability is `stock_status`, never `product_stock`. Applying a
     * stock comparison would stop every sale of every service and digital product.
     */
    public function test_a_product_that_does_not_count_its_units_is_unaffected(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-UNTRACKED', 0);
        $product->track_stock = 0;
        $product->save();

        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::IN_STOCK, $line['availability'] ?? null);
    }

    /**
     * AND A STORE THAT DOES NOT MANAGE STOCK AT ALL. `assertCartAvailable()` returns early for
     * such a store, so nothing is refused and "In Stock" is the only truthful answer — getting
     * this wrong would stop every sale in every store that has not turned the setting on, which is
     * most of them.
     */
    public function test_a_store_that_does_not_manage_stock_sells_at_zero(): void
    {
        [, $store] = $this->makeTenant();   // deliberately NOT `tenant()`: no `stock_management` row

        $this->assertFalse(
            SaleAvailability::storeCountsStock($store),
            'premise: the setting is present, so this case is measuring the other branch'
        );

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-UNMANAGED', 0);
        $this->guestLine($store, $sid, $product);

        $line = $this->onlyLine($this->guestPayload($store, $sid));

        $this->assertSame(SaleAvailability::IN_STOCK, $line['availability'] ?? null);
        $this->assertSame('', (string) ($line['availability_note'] ?? 'missing'));
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE RENDERING

    /** The cart page and the checkout summary, as the AJAX route really renders them. */
    private function renderedViews($store, string $sid): array
    {
        $response = $this->withCookie('cart', $sid)
            ->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $body = json_decode($response->getContent(), true) ?: [];

        return [
            'basket sidebar' => (string) ($body['html'] ?? ''),
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ];
    }

    public function test_all_three_basket_screens_print_the_backorder_note(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $product = $this->productIn($store, 'INV006-RENDER-BACKORDER', 0, 'allow');
        $this->guestLine($store, $sid, $product);

        foreach ($this->renderedViews($store, $sid) as $where => $html) {
            $this->assertNotSame('', $html, $where . ' rendered nothing at all');

            /* THE SEAM CARRIES THE STATE, so this cannot be satisfied by any other panel on a page
               that also prints prices, a coupon box and a paginator. */
            $this->assertStringContainsString(
                'data-ss-cart-availability="' . SaleAvailability::BACKORDER . '"',
                $html,
                $where . ' does not mark the line as a backorder'
            );

            /* AND THE SENTENCE ITSELF, because a seam with no words in it tells a shopper nothing.
               Keyed on a distinctive clause rather than the whole sentence, so a wording change is
               a wording change and not a red test. */
            $this->assertStringContainsString(
                'not in stock right now',
                $html,
                $where . ' draws the marker but prints no explanation'
            );
        }
    }

    public function test_a_healthy_basket_draws_no_availability_marker_anywhere(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $this->productIn($store, 'INV006-RENDER-HEALTHY', 30));

        foreach ($this->renderedViews($store, $sid) as $where => $html) {
            $this->assertNotSame('', $html, $where . ' rendered nothing at all');
            $this->assertStringNotContainsString(
                'data-ss-cart-availability',
                $html,
                $where . ' draws a badge on a line that is simply in stock'
            );
        }
    }

    public function test_an_out_of_stock_line_is_marked_differently_from_a_backorder(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $this->productIn($store, 'INV006-RENDER-GONE', 0));

        $html = $this->renderedViews($store, $sid)['cart page'];

        $this->assertStringContainsString(
            'data-ss-cart-availability="' . SaleAvailability::OUT_OF_STOCK . '"',
            $html
        );

        /* THE TWO STATES ARE DIFFERENT FACTS AND MUST NOT SHARE A BADGE COLOUR: one is "you can buy
           this, it will take longer" and the other is "the shop will refuse this". */
        $this->assertStringContainsString('ss-badge--danger', $html);
        $this->assertStringNotContainsString('ss-badge--warning', $html);
    }

    /**
     * ARABIC, AND THE LOCALE COMES FROM THE REQUEST RATHER THAN FROM `setLocale()`.
     *
     * The first draft called `app()->setLocale('ar')` and then guarded the assertion on
     * `__('Available to order') !== 'Available to order'`, which SKIPPED: the `setlocate`
     * middleware re-decides the locale during the request, so by the time the guard ran the
     * application was back in English — and a skipped case is worse than a missing one here,
     * because `.github/known-test-outcomes.json` declares the Feature suite's accepted skips BY
     * NAME and an undeclared one fails the gate.
     *
     * So the locale is set the way a real Arabic visitor sets it — the `LANGUAGE` cookie, which is
     * what `CartStaleLineNoticeRendersTest` drives — and BOTH directions are asserted: the Arabic
     * present AND the English absent. The second half is the one that matters, because a missing
     * translation falls back to the key, so "contains the Arabic" alone would pass for a page
     * printing both.
     */
    public function test_the_note_renders_in_arabic_for_an_arabic_visitor(): void
    {
        [, $store] = $this->tenant();

        $sid = 'inv006-' . uniqid();
        $this->guestLine($store, $sid, $this->productIn($store, 'INV006-RENDER-AR', 0, 'allow'));

        $response = $this->withCookie('cart', $sid)
            ->withCookie('LANGUAGE', 'ar')
            ->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $this->assertSame(200, $response->status());

        $body = json_decode((string) $response->getContent(), true) ?: [];

        foreach ([
            'basket sidebar' => (string) ($body['html'] ?? ''),
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ] as $where => $html) {
            $this->assertStringContainsString(
                'data-ss-cart-availability',
                $html,
                'the ' . $where . ' drew no note at all, so the language is not what is measured'
            );

            /* A distinctive clause of the Arabic sentence rather than the whole of it, so a wording
               change is a wording change and not a red test. */
            $this->assertStringContainsString(
                'غير متوفر في المخزون حالياً',
                $html,
                'the ' . $where . ' printed the English note to an Arabic visitor'
            );
            $this->assertStringContainsString('متاح للطلب', $html);

            $this->assertStringNotContainsString(
                'not in stock right now',
                $html,
                'the ' . $where . ' printed BOTH languages, so the key resolves twice or the '
                . 'literal is hard-coded beside the translation'
            );
        }
    }

    /**
     * NO COLOUR UTILITY THE DARK LAYER CANNOT REACH, AND NO PHYSICAL-DIRECTION UTILITY.
     *
     * The storefront loads the Tailwind runtime JIT CDN, so a utility is injected after the theme
     * stylesheet and wins on source order; dark mode re-points a FIXED set of utilities in
     * `storefront-appearance.css`. An unmapped colour (`text-amber-700`) would therefore stay light
     * on a dark page while looking perfectly correct in every light-mode check — the exact shape
     * that let 18 contrast failures survive a stylesheet that had already been fixed. And a
     * physical-direction utility is wrong in Arabic only, which is the direction nobody checks
     * first.
     *
     * THE SOURCE IS COMMENT-STRIPPED, because this partial's own docblock discusses `text-amber-700`
     * by name while explaining why it is not used — CLAUDE.md records a census satisfied by prose
     * about the thing it measures eight times, once in exactly this syntax.
     */
    public function test_the_partial_uses_only_utilities_the_dark_layer_maps(): void
    {
        $path = base_path('resources/views/front_end/partials/cart-line-availability.blade.php');

        $this->assertFileExists($path);

        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

        $mapped = [];
        foreach (explode("\n", (string) file_get_contents(public_path('css/storefront-appearance.css'))) as $line) {
            if (preg_match_all('/\.(text|bg|border)-[a-z0-9-]+/', $line, $hits)) {
                foreach ($hits[0] as $hit) {
                    $mapped[] = ltrim($hit, '.');
                }
            }
        }
        $mapped = array_unique($mapped);

        $this->assertNotEmpty($mapped, 'premise: no mapped utility was read, so this is vacuous');

        preg_match_all('/\b(text|bg|border)-[a-z]+-[0-9]{2,3}\b/', $source, $used);

        foreach (array_unique($used[0]) as $utility) {
            $this->assertContains(
                $utility,
                $mapped,
                'the partial uses `' . $utility . '`, which `storefront-appearance.css` does not '
                . 're-point -- so it stays light on a dark page'
            );
        }

        foreach (['ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right', 'left-', 'right-'] as $physical) {
            $this->assertStringNotContainsString(
                ' ' . $physical,
                $source,
                'a physical-direction utility is wrong in Arabic only'
            );
        }
    }

    /** ALL THREE VIEWS INCLUDE THE ONE PARTIAL, so a wording change cannot reach two of them. */
    public function test_every_basket_view_includes_the_one_shared_partial(): void
    {
        foreach ([
            'resources/views/front_end/pages/cart-list.blade.php',
            'resources/views/front_end/pages/checkout-cart-list.blade.php',
            'resources/views/front_end/pages/cart-list-sidebar.blade.php',
        ] as $relative) {
            $this->assertStringContainsString(
                "@include('front_end.partials.cart-line-availability')",
                (string) file_get_contents(base_path($relative)),
                $relative . ' renders its own copy of the note, or none'
            );
        }
    }
}
