<?php

namespace Tests\Feature\Journeys;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
use App\Support\Catalogue\CustomisationOrderLine;
use App\Support\Commerce\GuestBasketIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRD-003` / `PRD-004` — THE PERSONALISED PURCHASE, FROM THE PRODUCT PAGE TO BOTH ORDER SCREENS.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * WHAT THIS ADDS TO A FEATURE THAT ALREADY HAS TESTS, said first because it is the reason the file
 * exists. `ShopperPersonalisationFormTest` drives the form and the basket row; it stops at the
 * BASKET. `PrdCustomisationAndCollectionsTest` and `CustomisationFieldTypeTest` are pure. **No
 * test in the repository had ever carried a personalisation through a checkout** — measured, and
 * the measurement found the defect this slice closes:
 * `ProductCustomisations::attachCartToOrder()` shipped with `PRD-003` and had **no caller in
 * `app/`**, so the engraving a shopper typed was recorded against a basket line that
 * `clearCartLines()` deleted one statement later, with no foreign key to cascade and nothing ever
 * telling the merchant what to make.
 *
 * `PRD-004`'s PRICE HALF IS NOT HERE AND IS NOT CLAIMED. It is `PRICE-003`'s, owned by the pricing
 * lane: no table in this feature carries a price column and nothing in the slice computes an
 * amount. This file asserts the CHOICE reaches the order record, and asserts separately that the
 * money did not move because of it.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE JOURNEYS AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **BOTH CART READERS ARE DRIVEN, BECAUSE THERE ARE TWO.**
 *    `CartController::cart_list_sidebar()` branches on the guard — `Cart::cart_list_cookie()` for a
 *    guest, `Api\ApiController::cart_list()` for a signed-in shopper — and both build the slice a
 *    checkout copies into `orders.product_json`. A key written on one arm only reaches half the
 *    shoppers, which `CLAUDE.md` records as the measured shape of `GAP-241`'s own first fix. The
 *    guest journey and the signed-in journey below are the two arms.
 *
 * 2. **EVERY ROW ASSERTION IS RAW.** `Cart` IS in `config/tenancy.php`'s `scoped_models`, so a
 *    `Cart::where(...)` from a test body answers against whichever tenant is resolved rather than
 *    against the table. Everything here reads `DB::table()`.
 *
 * 3. **THE ORDER SCREENS ARE READ THROUGH THE DOM, AND BOTH OF THEM.** A `assertSee` on an
 *    engraving would pass on a page that printed it in a debug dump or in a hidden input. The
 *    merchant screen prints the label/value PAIRS and the shopper's prints the one-line sentence,
 *    so the two oracles are different and each is keyed on its own marker.
 *
 * 4. **A GUEST CANNOT OPEN THEIR OWN ORDER SCREEN AT ALL** — `OrderDocumentAccessGuard` refuses an
 *    anonymous caller on `orders.is_guest` (`P1-ORD-09`), which
 *    `BundleAndComplementPurchaseJourneyTest` measured at HTTP 403. So the guest journey asserts
 *    the merchant's screen and the signed-in journey asserts the shopper's. That is the product's
 *    rule, not a gap in this file.
 *
 * 5. **THE CONTROL IS A PLAIN PRODUCT IN THE SAME BASKET.** A journey in which nothing rendered
 *    would satisfy "the plain line is unmarked" as happily as it satisfies nothing else, so the
 *    personalised line's marker is asserted PRESENT in the same assertion pass.
 *
 * 6. **NEITHER STORE IS STORE 1 AND NEITHER STORE'S ID IS ITS OWNER'S** — decoy tenants first, so
 *    "the route's store", "store 1" and "its owner's id" are three different numbers.
 */
class PersonalisedPurchaseJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MUG_PRICE = 40.00;

    private const PLAIN_PRICE = 12.00;

    /** The one tax band `taxTheMug()` installs, as a percentage. */
    private const BAND_RATE = 10.0;

    private Store $store;

    private User $merchant;

    private Product $mug;

    private Product $plain;

    private ProductCustomisation $engraving;

    private ProductCustomisation $glaze;

    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /* Decoys first — see trap 6. Two, so the store id and the owner's user id do not advance
           together and leave the tenant under test with store id == owner id. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy, ['slug' => 'pp-decoy-a-' . $this->uniqueFixtureRef()]);
        $this->makeStore($decoy, ['slug' => 'pp-decoy-b-' . $this->uniqueFixtureRef()]);

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, [
            'slug' => 'personalise-journey-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->assertNotSame(1, (int) $this->store->id, 'premise: the store under test is store 1');
        $this->assertNotSame((int) $this->merchant->id, (int) $this->store->id,
            'premise: the store id equals its owner\'s user id, so two wrong answers are one number');

        $this->mug = $this->product('Blue mug', self::MUG_PRICE);
        $this->plain = $this->product('Linen napkin', self::PLAIN_PRICE);

        $this->engraving = $this->field('Engraving', CustomisationFieldType::TEXT, ['required' => 1]);
        $this->glaze = $this->field('Glaze', CustomisationFieldType::SELECT, [
            'required' => 0,
            'position' => 2,
            'options' => ['Red', 'Blue'],
        ]);

        $this->guestCookie = 'personalisejourney' . bin2hex(random_bytes(10));

        $this->assertTrue(GuestBasketIdentity::isUsable($this->guestCookie),
            'premise: the test\'s own basket identifier is of a shape the basket refuses, which '
            . 'reads exactly like an empty basket');

        ProductCustomisations::forget();

        $this->assertTrue(ProductCustomisations::available(),
            'premise: the customisation tables are absent, so this journey would measure the '
            . 'production-shaped arm rather than the feature');

        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    private function product(string $name, float $price): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'pp-cat-' . $this->store->slug, 'store_id' => $this->store->id],
            ['name' => 'Kitchen', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->store->id,
            'price' => $price,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
    }

    /**
     * A tax class on the mug, with ONE universal band.
     *
     * Three rows, because a `Tax` row and a matching `TaxMethod` are not enough on their own:
     * `Cart::getProductTaxAmount()` is called with the PRODUCT's tax class, so `products.tax_id` is
     * the third seeded thing. The rate lives on `tax_methods`, not on `taxes`, which carries only a
     * name and a store -- read off the migrations rather than guessed.
     */
    private function taxTheMug(float $rate): void
    {
        $tax = \App\Models\Tax::forceCreate([
            'name' => 'PP band ' . $this->uniqueFixtureRef(),
            'store_id' => $this->store->id,
        ]);

        \App\Models\TaxMethod::forceCreate([
            'name' => 'PP universal band',
            'tax_rate' => (string) $rate,
            'tax_id' => $tax->id,
            'country_id' => null,
            'state_id' => null,
            'city_id' => null,
            'priority' => '1',
            'store_id' => $this->store->id,
        ]);

        (new \App\Models\Tax)->flushCache();
        (new \App\Models\TaxMethod)->flushCache();

        $this->mug->tax_id = (string) $tax->id;
        $this->mug->save();
        (new Product)->flushCache();

        $this->assertSame(
            (string) $tax->id,
            (string) Product::withoutGlobalScopes()->findOrFail($this->mug->id)->tax_id,
            'premise: the product under test carries no tax class, so the band decomposition is '
            . 'never reached and this case measures the early return instead of the arithmetic'
        );
    }

    private function field(string $label, string $type, array $overrides = []): ProductCustomisation
    {
        return ProductCustomisation::forceCreate(array_merge([
            'store_id' => $this->store->id,
            'product_id' => $this->mug->id,
            'type' => $type,
            'label' => $label,
            'required' => 0,
            'position' => 1,
            'status' => 1,
            'max_length' => 40,
        ], $overrides));
    }

    // ---------------------------------------------------------------------------------------------
    // the shopper's requests
    // ---------------------------------------------------------------------------------------------

    private function browser(): self
    {
        return $this->withCookie(GuestBasketIdentity::COOKIE, $this->guestCookie);
    }

    /** The personalisation door, posted exactly as the rendered form posts it. */
    private function personalise(array $answers, int $qty = 1, bool $asGuest = true): \Illuminate\Testing\TestResponse
    {
        $request = $asGuest ? $this->browser() : $this;

        return $request
            ->from('/' . $this->store->slug . '/product/' . $this->mug->slug)
            ->post('/' . $this->store->slug . '/personalise/' . $this->mug->id . '/add', [
                'customisation' => $answers,
                'qty' => $qty,
            ]);
    }

    /** The plain product, added by the ordinary basket door — the control line. */
    private function addThePlainProduct(bool $asGuest = true): void
    {
        $request = $asGuest ? $this->browser() : $this;

        $response = $request->post('/' . $this->store->slug . '/product_cart', [
            'product_id' => $this->plain->id,
            'variant_id' => 0,
            'qty' => 1,
            'slug' => $this->store->slug,
        ]);

        /*
         * `Utility::success()` / `error()` are HTTP 200 WHATEVER HAPPENS, so the status says
         * nothing: the outcome is in the envelope's own `status` field. CLAUDE.md records this as
         * the reason a status assertion on a storefront cart handler proves nothing.
         */
        $this->assertSame(200, $response->getStatusCode(),
            'premise: the ordinary basket door did not answer at all, so there is no control line');

        $this->assertSame(1, (int) (json_decode((string) $response->getContent(), true)['status'] ?? 0),
            'premise: the ordinary basket door refused the control line ('
            . (string) $response->getContent() . ')');
    }

    private function theCheckoutFormsOwnFields(): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => 'guest-' . $this->uniqueFixtureRef() . '@example.test',
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    /**
     * The order POST, asserted on its LANDED PATH rather than its status.
     *
     * `$extra` is merged into the posted body, which is how a coupon reaches this journey:
     * `PaymentController::processOrder()` reads `coupon_code` from the request and hands it both to
     * the cart reader it prices with and to its own `processCoupon()`.
     */
    private function theShopperPlacesTheOrder(bool $asGuest = true, array $extra = []): void
    {
        $request = $asGuest ? $this->browser() : $this;

        $response = $request->post(
            '/' . $this->store->slug . '/process-order',
            $extra + ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertSame(
            url('/' . $this->store->slug . '/order-complete'),
            (string) $response->headers->get('Location'),
            'the order POST did not land on order-complete. Location was '
            . (string) $response->headers->get('Location')
            . ', session error: ' . json_encode(session()->get('error'))
        );
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /**
     * THE BASKET AS THE SHOPPER SEES IT — from the only handler that renders it.
     *
     * `CartController::cart_list_sidebar()` is the one site that renders the cart page, the
     * checkout summary and the drawer, as fragments inside a JSON envelope, and it is also where
     * the two cart readers are chosen between. A test that read `/{slug}/cart` would find none of
     * the basket's own markup.
     *
     * @return array<string, string>
     */
    private function basketSurfaces(bool $asGuest = true): array
    {
        $request = $asGuest ? $this->browser() : $this;

        $response = $request->post('/' . $this->store->slug . '/cart-list-sidebar',
            ['slug' => $this->store->slug]);

        $this->assertSame(200, $response->getStatusCode(), 'the basket handler did not answer');

        $body = json_decode((string) $response->getContent(), true) ?: [];

        $this->assertSame(1, (int) ($body['status'] ?? 0), sprintf(
            'premise: the basket handler reports no lines (%s), so every fragment is empty',
            (string) ($body['message'] ?? '')
        ));

        return [
            'cart page' => (string) ($body['checkout_html'] ?? ''),
            'checkout summary' => (string) ($body['checkout_html_2'] ?? ''),
        ];
    }

    /** @return list<string> every personalisation note a BASKET surface prints, in document order */
    private function basketNotes(string $html): array
    {
        $xpath = $this->document($html);
        $out = [];

        foreach ($xpath->query('//*[@data-ss-cart-customisation]') as $node) {
            $out[] = trim(preg_replace('/\s+/', ' ', (string) $node->textContent));
        }

        return $out;
    }

    /** @return list<string> every personalisation note an ORDER screen prints, in document order */
    private function orderScreenNotes(string $html): array
    {
        $xpath = $this->document($html);
        $out = [];

        foreach ($xpath->query('//*[@data-ss-line-customisation]') as $node) {
            $out[] = trim(preg_replace('/\s+/', ' ', (string) $node->textContent));
        }

        return $out;
    }

    private function theOrder(): object
    {
        $orders = DB::table('orders')->get();

        $this->assertCount(1, $orders, 'the journey completed and wrote ' . $orders->count()
            . ' order rows rather than one.');

        return $orders->first();
    }

    /** @return array<int, array<string, mixed>> the order's own lines, decoded */
    private function orderLines(object $order): array
    {
        $lines = json_decode((string) $order->product_json, true);

        $this->assertIsArray($lines, 'the order recorded no readable line list');

        return $lines;
    }

    /** @return array<int, array<string, mixed>> */
    private function cartRows(): array
    {
        return array_map(fn ($row) => (array) $row,
            DB::table('carts')->orderBy('id')->get()->all());
    }

    /** The answer rows as they really are, raw. @return list<array{cart_id: ?int, order_id: ?int, value: ?string}> */
    private function answerRows(): array
    {
        return DB::table('product_customisation_values')
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [
                'cart_id' => $row->cart_id === null ? null : (int) $row->cart_id,
                'order_id' => $row->order_id === null ? null : (int) $row->order_id,
                'value' => $row->value,
            ])
            ->all();
    }

    private function merchantOrderScreen(object $order): string
    {
        $merchant = User::find($this->merchant->id);
        $this->grantPermission($merchant, 'Show Order');
        $merchant = User::find($this->merchant->id);

        $this->assertTrue($merchant->isAbleTo('Show Order'),
            'premise: the merchant does not hold Show Order, so the screen answers 403 and an '
            . 'absent personalisation note would be about the permission');

        $response = $this->actingAs($merchant)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(),
            'the merchant cannot open the order detail (HTTP ' . $response->getStatusCode() . ').');

        $html = (string) $response->getContent();

        $this->assertStringContainsString((string) $order->product_order_id,
            preg_replace('/\s+/', ' ', $html),
            'premise: the merchant order screen did not print the order reference, so it rendered '
            . 'some other page and nothing read off it means anything');

        return $html;
    }

    private function shopperOrderScreen(object $order): string
    {
        $response = $this->get(route('order.details', [$this->store->slug, Crypt::encrypt($order->id)]));

        $this->assertSame(200, $response->getStatusCode(),
            'the shopper cannot open their own order screen (HTTP ' . $response->getStatusCode() . ').');

        $html = (string) $response->getContent();

        $this->assertStringContainsString((string) $order->product_order_id, $html,
            'premise: the order screen did not print the order reference');

        return $html;
    }

    // =============================================================================================
    // THE JOURNEYS
    // =============================================================================================

    /**
     * A GUEST PERSONALISES AN ITEM, BUYS IT, AND THE MERCHANT IS TOLD WHAT TO MAKE.
     *
     * Every step is an HTTP request to a registered route in the order a shopper makes them, and
     * the last four assertions are database state and a rendered screen — never a status code.
     */
    #[Test]
    public function test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for(): void
    {
        /* --- step 1: the product page offers the form. --- */
        $page = (string) $this->browser()
            ->get('/' . $this->store->slug . '/product/' . $this->mug->slug)
            ->getContent();

        $this->assertStringContainsString('data-ss-section="product-personalisation"', $page,
            'premise: the product page offers no personalisation form, so the post below is not '
            . 'something a shopper could have made');

        /* --- step 2: the shopper answers and the basket takes the line. --- */
        $this->personalise([$this->engraving->id => 'For Dad', $this->glaze->id => 'Red'])
            ->assertSessionHas('success');

        $this->addThePlainProduct();

        $rows = $this->cartRows();

        $this->assertCount(2, $rows, 'the basket does not hold the personalised line and the '
            . 'control line.');

        /* --- step 3: both basket surfaces say what was asked for, and only on that line. --- */
        foreach ($this->basketSurfaces() as $surface => $html) {
            $notes = $this->basketNotes($html);

            $this->assertCount(1, $notes, 'the ' . $surface . ' marks ' . count($notes)
                . ' lines as personalised rather than one. Two identical-looking lines are exactly '
                . 'what this surface exists to tell apart.');

            $this->assertStringContainsString('Engraving: For Dad', $notes[0], $surface);
            $this->assertStringContainsString('Glaze: Red', $notes[0], $surface);
        }

        /* --- step 4: the order. --- */
        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        $this->assertSame((int) $this->store->id, (int) $order->store_id,
            'the order was written against another tenant.');
        $this->assertSame(1, (int) $order->is_guest);

        /* --- the money did not move. `PRD-004`'s price half is `PRICE-003`'s, not this slice's. --- */
        $this->assertEqualsWithDelta(self::MUG_PRICE + self::PLAIN_PRICE, (float) $order->final_price, 0.001,
            'the order total is not the catalogue price of the two lines. Personalisation must not '
            . 'price anything — the price half of PRD-004 is PRICE-003\'s and no table in this '
            . 'feature carries a price column.');

        /* --- step 5: the order RECORD carries the answers, on the right line. --- */
        $lines = $this->orderLines($order);

        $this->assertCount(2, $lines);

        $personalised = array_values(array_filter($lines,
            fn ($line) => (int) $line['product_id'] === (int) $this->mug->id));
        $control = array_values(array_filter($lines,
            fn ($line) => (int) $line['product_id'] === (int) $this->plain->id));

        $this->assertCount(1, $personalised);
        $this->assertCount(1, $control);

        $this->assertSame(
            ['Engraving' => 'For Dad', 'Glaze' => 'Red'],
            array_column(CustomisationOrderLine::on($personalised[0]), 'value', 'label'),
            'the order record does not carry what the shopper asked for. `product_json` is '
            . 'json_encode() of the cart slice, so the two cart readers are the only writers and '
            . 'one of them did not write the key.'
        );

        $this->assertSame([], CustomisationOrderLine::on($control[0]),
            'an ordinary line was recorded as personalised, so the merchant would be told to '
            . 'engrave a napkin.');

        /* --- step 6: the answer ROWS moved to the order, and the basket is gone. --- */
        $this->assertSame(0, DB::table('carts')->count(),
            'the basket survived the order, so reloading checkout would place it again.');

        $moved = $this->answerRows();

        $this->assertCount(2, $moved, 'the answer rows were destroyed by the basket delete. '
            . '`product_customisation_values` has no foreign key, so they orphan rather than '
            . 'cascade — which is why the handover runs before the delete.');

        foreach ($moved as $row) {
            $this->assertSame((int) $order->id, $row['order_id'],
                'an answer still names a basket line that no longer exists, so '
                . 'ProductCustomisations::forOrder() shows the merchant nothing to make.');
            $this->assertNull($row['cart_id'],
                'an answer answers to both a basket line and an order.');
        }

        /* --- step 7: the merchant's screen names the field and the answer. --- */
        $notes = $this->orderScreenNotes($this->merchantOrderScreen($order));

        $this->assertCount(1, $notes, 'the merchant order screen marks ' . count($notes)
            . ' lines as personalised rather than one.');

        foreach (['Engraving', 'For Dad', 'Glaze', 'Red'] as $expected) {
            $this->assertStringContainsString($expected, $notes[0],
                'the merchant order screen does not say what to make: ' . $notes[0]);
        }
    }

    /**
     * A SIGNED-IN SHOPPER'S PERSONALISATION REACHES THEIR OWN ORDER SCREEN.
     *
     * THE OTHER CART READER. `Api\ApiController::cart_list()` builds the slice for a signed-in
     * shopper and `Cart::cart_list_cookie()` for a guest, and both feed the same views and the same
     * checkout — so this is not a repetition of the journey above, it is the second writer.
     *
     * And it is the only arm on which the SHOPPER's own order screen can be asserted at all: a
     * guest order is refused outright by `OrderDocumentAccessGuard` (`P1-ORD-09`), measured at 403
     * by `BundleAndComplementPurchaseJourneyTest`.
     */
    #[Test]
    public function test_a_signed_in_shopper_sees_their_personalisation_in_the_basket_and_on_their_own_order_screen(): void
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Signed', 'last_name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
            'status' => 1,
        ]);

        /*
         * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which makes the customer
         * the DEFAULT guard's principal — something no production request does, and it resolves a
         * tenant that would hide a missing predicate. Put back, and asserted.
         */
        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame((int) $shopper->id, (int) auth('customers')->id());

        $this->personalise([$this->engraving->id => 'For Mum'], 1, false)
            ->assertSessionHas('success');

        $rows = $this->cartRows();

        $this->assertCount(1, $rows);
        $this->assertSame((int) $shopper->id, (int) $rows[0]['customer_id'],
            'a signed-in personalised line is not keyed on the shopper.');
        $this->assertNull($rows[0]['cookie_session_id'],
            'a signed-in line names a guest basket as well, so two readers would disagree about '
            . 'whose basket it is.');

        /* The SIGNED-IN basket reader — the other arm. */
        foreach ($this->basketSurfaces(false) as $surface => $html) {
            $notes = $this->basketNotes($html);

            $this->assertCount(1, $notes, 'the signed-in ' . $surface . ' does not say what the '
                . 'shopper asked for. `Api\ApiController::cart_list()` is the reader on this arm '
                . 'and a key written on the guest arm only reaches half the shoppers.');
            $this->assertStringContainsString('Engraving: For Mum', $notes[0], $surface);
        }

        $this->theShopperPlacesTheOrder(false);

        $order = $this->theOrder();

        $this->assertSame(0, (int) $order->is_guest,
            'a signed-in purchase was recorded as a guest order.');
        $this->assertSame((int) $shopper->id, (int) $order->customer_id);

        $lines = $this->orderLines($order);

        $this->assertSame(
            ['Engraving' => 'For Mum'],
            array_column(CustomisationOrderLine::on($lines[0]), 'value', 'label'),
            'the signed-in arm did not record the answer on the order line.'
        );

        /* --- the shopper's own screen, which only exists on this arm. --- */
        $notes = $this->orderScreenNotes($this->shopperOrderScreen($order));

        $this->assertCount(1, $notes,
            'the shopper\'s own order screen does not confirm what they asked for.');
        $this->assertStringContainsString('Engraving: For Mum', $notes[0], $notes[0]);

        /* --- and the merchant's screen agrees with it, because they read one record. --- */
        $merchantNotes = $this->orderScreenNotes($this->merchantOrderScreen($order));

        $this->assertCount(1, $merchantNotes);
        $this->assertStringContainsString('For Mum', $merchantNotes[0]);
    }

    /**
     * TWO DIFFERENTLY-ENGRAVED COPIES OF ONE PRODUCT STAY TWO LINES ALL THE WAY TO THE ORDER.
     *
     * The hazard this feature created and `ProductCustomisations::lineCarries()` closes: the basket
     * writer merges a repeat add of the same product and variant into one line with a higher
     * quantity, which for a personalised item silently overwrites one shopper's engraving with
     * another and charges for two. The basket half is asserted by
     * `ShopperPersonalisationFormTest`; what is asserted HERE is that the distinction survives
     * `product_json` and the handover — the order is what the merchant actually makes from.
     */
    #[Test]
    public function test_two_differently_engraved_copies_reach_the_order_as_two_lines(): void
    {
        $this->personalise([$this->engraving->id => 'For Dad'])->assertSessionHas('success');
        $this->personalise([$this->engraving->id => 'For Mum'])->assertSessionHas('success');

        $rows = $this->cartRows();

        $this->assertCount(2, $rows, 'the two engravings were merged into one basket line, so one '
            . 'shopper\'s answer overwrote the other and they are charged for two of one.');

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();
        $lines = $this->orderLines($order);

        $this->assertCount(2, $lines);

        $engraved = [];

        foreach ($lines as $line) {
            $entries = CustomisationOrderLine::on($line);

            $this->assertCount(1, $entries, 'an order line carries ' . count($entries)
                . ' answers rather than its own one. A per-line read from the pivot table would '
                . 'print both engravings under both lines, which is why the line carries its own '
                . 'snapshot.');

            $engraved[] = $entries[0]['value'];
        }

        sort($engraved);

        $this->assertSame(['For Dad', 'For Mum'], $engraved,
            'the order does not record both engravings, so the merchant makes the wrong thing.');

        /* Both answers reached the order, and neither is still pointing at a deleted basket row. */
        $moved = $this->answerRows();

        $this->assertCount(2, $moved);
        $this->assertSame([(int) $order->id, (int) $order->id], array_column($moved, 'order_id'));
        $this->assertSame([null, null], array_column($moved, 'cart_id'));
    }

    /**
     * A STORE THAT PERSONALISES NOTHING SELLS EXACTLY AS IT DID BEFORE THIS SLICE.
     *
     * The additive key is `[]` for an ordinary line, so no basket surface and neither order screen
     * gains a marker. A regression here is not cosmetic: every store in the product is this store.
     */
    #[Test]
    public function test_an_unpersonalised_purchase_is_unchanged_and_unmarked(): void
    {
        $this->addThePlainProduct();

        foreach ($this->basketSurfaces() as $surface => $html) {
            $this->assertSame([], $this->basketNotes($html),
                'the ' . $surface . ' marked an ordinary line as personalised.');
        }

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();
        $lines = $this->orderLines($order);

        $this->assertCount(1, $lines);
        $this->assertSame([], CustomisationOrderLine::on($lines[0]));
        $this->assertFalse(CustomisationOrderLine::has($lines[0]));

        $this->assertArrayHasKey(CustomisationOrderLine::KEY, $lines[0],
            'PREMISE: the key is absent altogether, so the assertions above would pass against a '
            . 'reader that was never wired in at all');

        $this->assertSame([], $this->orderScreenNotes($this->merchantOrderScreen($order)),
            'the merchant order screen marked an ordinary line as personalised.');

        $this->assertSame([], $this->answerRows(),
            'an unpersonalised purchase wrote an answer row.');
    }

    /**
     * THE BASKET NOTE IS ANNOUNCED WHEN THE BASKET IS RE-RENDERED.
     *
     * `get_cartlist()` in `front-theme.js` replaces these fragments in the page by AJAX, so a
     * shopper using a screen reader is never told that a line's personalisation changed unless the
     * note is a live region. `polite` — information, not an interruption. The availability note
     * beside it is built the same way and for the same reason.
     *
     * READ OFF THE RENDERED DOM AND NOT THE PARTIAL'S SOURCE: a grep for `aria-live` in the Blade
     * file would pass against an attribute inside a `{{-- --}}` comment, which `CLAUDE.md` records
     * as a census satisfied by prose about the thing it measures.
     */
    #[Test]
    public function test_the_basket_note_is_announced_when_the_basket_is_re_rendered(): void
    {
        $this->personalise([$this->engraving->id => 'For Dad'])->assertSessionHas('success');

        foreach ($this->basketSurfaces() as $surface => $html) {
            $xpath = $this->document($html);
            $notes = $xpath->query('//*[@data-ss-cart-customisation]');

            $this->assertSame(1, $notes->length, 'premise: the ' . $surface . ' prints no '
                . 'personalisation note at all, so its announcement cannot be asserted');

            $node = $notes->item(0);

            $this->assertSame('status', $node->getAttribute('role'), $surface
                . ': the personalisation note is not a live region, so an AJAX re-render of the '
                . 'basket is silent to a screen reader.');
            $this->assertSame('polite', $node->getAttribute('aria-live'), $surface
                . ': the note interrupts rather than informs.');
        }
    }

    /**
     * `INV-006` REGRESSION — A BACKORDERED LINE IS MARKED ON THE MERCHANT'S ORDER SCREEN.
     *
     * NOT THIS SLICE'S FEATURE, AND FOUND BY THIS SLICE'S JOURNEY. `Order::order_detail()` rebuilds
     * every line into a fixed list of keys, and `availability` was not on it — so the badge
     * `order/view.blade.php` renders through `SaleAvailability::lineWasBackorder($item)`, and the
     * `backorder` flag `App\Support\Orders\PackingSlip::forLines($order['product'], …)` puts on
     * the packing slip and the packing list, were **dead for every order ever placed** since
     * `INV-006` shipped. A merchant packing a box was never told that a unit was sold beyond
     * available stock and is not on the shelf.
     *
     * WHY NOTHING CAUGHT IT. The failure is silent in both directions — a line that is not a
     * backorder is also unmarked — and the view can only be wrong when rendered from an array that
     * has been through `order_detail()`. A test that hands the view a hand-built line, which is
     * what every test of that badge did, passes. Only a purchase can see it, which is the same
     * argument the bundle key's own note in that method makes about the same rebuild.
     *
     * THE FIXTURE IS A REAL OVERSELL, not a planted key: nothing here writes `availability`, the
     * cart readers decide it from `SaleAvailability::forCartLine()`, and the store's
     * `stock_management` setting and the product's own `stock_order_status` are what make the sale
     * possible at all.
     */
    #[Test]
    public function test_a_backordered_line_is_marked_on_the_merchants_order_screen(): void
    {
        /* The store counts stock — a `settings` row, which is where `SaleAvailability` reads it. */
        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $this->merchant->id, 'store_id' => $this->store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue(\App\Support\Commerce\SaleAvailability::storeCountsStock($this->store),
            'premise: the store still does not count stock, so every line is simply in stock and '
            . 'there is no backorder to mark');

        /* Nothing on the shelf, and the merchant has given explicit permission to order it. */
        DB::table('products')->where('id', $this->plain->id)->update([
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_order_status' => 'allow',
        ]);

        // Raw write, so the model cache must be flushed or Eloquent serves the pre-write row for
        // the rest of this test — CLAUDE.md's three measured false readings.
        (new Product)->flushCache();

        $this->assertTrue(
            \App\Support\Commerce\BackorderPolicy::permitsOversell(Product::find($this->plain->id)),
            'premise: the product does not permit overselling, so the add below is refused and '
            . 'the absence of a badge would be about the basket rather than about the screen'
        );

        $this->addThePlainProduct();

        /* The cart reader's own decision, before any order writer sees it. */
        foreach ($this->basketSurfaces() as $surface => $html) {
            $this->assertStringContainsString(
                \App\Support\Commerce\SaleAvailability::note(\App\Support\Commerce\SaleAvailability::BACKORDER),
                $html,
                'premise: the ' . $surface . ' does not report the line as a backorder, so the '
                . 'order record cannot carry it either'
            );
        }

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();
        $lines = $this->orderLines($order);

        $this->assertCount(1, $lines);
        $this->assertTrue(\App\Support\Commerce\SaleAvailability::lineWasBackorder($lines[0]),
            'premise: `orders.product_json` does not record the line as a backorder, so this case '
            . 'is about the cart readers rather than about `order_detail()`');

        $html = $this->merchantOrderScreen($order);

        $this->assertStringContainsString('data-ss-line-backorder="1"', $html,
            'the merchant order screen does not mark a line that was sold beyond available stock. '
            . '`Order::order_detail()` rebuilds each line into a fixed key list and `availability` '
            . 'has to be carried through it, or INV-006\'s badge can never render.');

        $this->assertStringContainsString(
            \App\Support\Commerce\SaleAvailability::backorderLineNote(),
            preg_replace('/\s+/', ' ', $html),
            'the merchant order screen marks the line but does not say what the mark means.'
        );

        /* THE CONTROL: the packing slip's own reader is fed from the same rebuilt array. */
        $slip = \App\Support\Orders\PackingSlip::forLines(
            \App\Models\Order::order_detail($order->id)['product'],
            (int) $this->store->id
        );

        $this->assertSame([true], array_column($slip['lines'] ?? [], 'backorder'),
            'the packing slip does not flag the backordered line, so the person packing the box is '
            . 'not told the unit is not on the shelf.');
    }

    // =============================================================================================
    // `PRICE-003` / `PRD-004`, THE PRICE HALF — WHAT A PERSONALISATION COSTS, THROUGH THE REAL DOORS
    // =============================================================================================
    //
    // `PRD-004` asked for the customisation's choice AND ITS PRICE in the order record. The choice
    // half was built on 2026-12-05 and the cases above measure it. These measure the price, and they
    // drive the same doors the cases above do rather than calling the arithmetic: a surcharge that is
    // correct in `CustomisationSurcharge` and never reaches `orders.final_price` is a feature the
    // merchant can configure and nobody is charged for, which is the exact shape of this
    // repository's PRICE-007 and GAP-1417 findings.
    //
    // `CustomisationSurchargeTest` owns the arithmetic, including the precedence pair in both
    // directions. What is here is the WIRING: the basket total, the answer row, the order record,
    // and the two surfaces a shopper reads it on.

    /**
     * THE FLAT CHARGE IS ADDED TO THE LINE, RECORDED ON THE ANSWER, AND BILLED ON THE ORDER.
     *
     * Four oracles, because each one has been wrong on its own in this codebase: the answer row (the
     * snapshot the basket reads), the basket's own line, `orders.product_json` (what the merchant
     * will make), and `orders.final_price` (what the shopper paid). A surcharge in three of the four
     * is a display that disagrees with a bill.
     */
    #[Test]
    public function test_a_flat_charge_is_recorded_added_to_the_line_and_billed_on_the_order(): void
    {
        $this->engraving->surcharge = '5.00';
        $this->engraving->save();

        $this->personalise(['' . $this->engraving->id => 'For Rashid'])
            ->assertRedirect('/' . $this->store->slug . '/product/' . $this->mug->slug);

        /* THE SNAPSHOT, which is the only input the basket's arithmetic has. */
        $recorded = DB::table('product_customisation_values')
            ->where('customisation_id', $this->engraving->id)
            ->value('surcharge');

        $this->assertNotNull($recorded, 'the answer row recorded no amount, so the basket has '
            . 'nothing to charge: ProductCustomisations::put() did not resolve the live offer.');
        $this->assertEqualsWithDelta(5.00, (float) $recorded, 0.001,
            'the recorded amount is not the amount the merchant offered.');

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();
        $lines = $this->orderLines($order);

        $this->assertCount(1, $lines, 'the journey wrote ' . count($lines) . ' lines rather than one');

        $this->assertEqualsWithDelta(
            self::MUG_PRICE + 5.00,
            (float) $lines[0]['final_price'],
            0.001,
            "the order's own line does not carry the surcharge. The line was: "
            . json_encode($lines[0])
        );

        $this->assertEqualsWithDelta(
            self::MUG_PRICE + 5.00,
            (float) $order->final_price,
            0.001,
            'the shopper was not billed the surcharge. A charge that reaches the line and not the '
            . 'order total is the PRICE-007 shape: a display that disagrees with a bill.'
        );
    }

    /**
     * PER ITEM, NOT PER LINE — the sentence the merchant's own form promises.
     *
     * Two engraved mugs are two engravings. The form says *"Charged once for each item in the
     * basket"*, so a quantity of two that charged one surcharge would make that text false, and it
     * is the reading a merchant prices against.
     */
    #[Test]
    public function test_the_charge_is_per_item_so_two_copies_are_charged_twice(): void
    {
        $this->engraving->surcharge = '5.00';
        $this->engraving->save();

        $this->personalise(['' . $this->engraving->id => 'For Rashid'], 2);

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        $this->assertEqualsWithDelta(
            (self::MUG_PRICE * 2) + 10.00,
            (float) $order->final_price,
            0.001,
            'a line of two was charged ' . $order->final_price . ' against an expected '
            . ((self::MUG_PRICE * 2) + 10.00) . '. One surcharge on a line of two means the '
            . "merchant's own \"per item\" wording is false."
        );

        /* AND THE RECORD IS STILL PER UNIT. One row, one unit amount: the multiplication belongs to
           the basket, not to the snapshot, or a later quantity change would re-multiply it. */
        $this->assertSame(
            ['5.00'],
            DB::table('product_customisation_values')->pluck('surcharge')->map(
                fn ($amount) => number_format((float) $amount, 2, '.', '')
            )->all(),
            'the recorded amount was multiplied by the quantity. It must stay per UNIT.'
        );
    }

    /**
     * THE EXTRA MUST NOT TURN AN EMBEDDED TAX BAND INTO AN ADDED ONE.
     *
     * THE CASE THE REST OF THIS FILE COULD NOT FAIL ON, and the independent review of this slice
     * said so: `product()` creates products with NO `tax_id`, so every money case above takes
     * `SingleTaxApplication::lineComponents()`'s `empty($taxId)` early return and the band
     * decomposition never runs at all. `MUG_PRICE + 5.00` was green *because* nothing was measured.
     *
     * `lineComponents()` decides whether a line already contains the merchant's band by ASKING
     * `Product::ProductPrice()` what IT answers for the line and comparing that with the
     * `pre_discount` the cart handed it. A surcharge inside that figure makes the comparison fail by
     * exactly the surcharge, the line is reported as carrying no band, and the applicable tax is
     * ADDED on top of a base that already includes the extra.
     *
     * THE FIGURES ARE MEASURED AND NOT DERIVED FROM THE TYPED PRICE, because `ProductPrice()`
     * ANSWERS WITH THE BAND ALREADY ADDED on an exclusive store -- 44.00 for this 40.00 mug at 10%,
     * which is the whole reason `SingleTaxApplication` extracts rather than adds. So the correct
     * bill is 44.00 + 5.00 = 49.00 with 4.00 of tax inside it, and the defect's signature is
     * 53.90 with 4.90: the cart hands 49.00, the engine answers 44.00, and 10% of 49.00 is added on
     * top. A 5.00 extra raising the bill by 9.90. GAP-143 (a) through a new door.
     *
     * The first draft of this case expected 45.00 and 3.64 -- the typed price plus the extra -- and
     * was red against CORRECT behaviour as well as against the defect. The numbers here come from
     * driving the journey, which is also why both of them are stated rather than one.
     *
     * BOTH FIGURES ARE ASSERTED, because either one alone is satisfied by a wrong reading: a
     * correct total with the wrong tax recorded is what `orders.tax_price` carries into every
     * report, and a correct tax with the wrong total is what the shopper pays.
     *
     * THE BAND IS UNIVERSAL ON PURPOSE -- `country_id`, `state_id` and `city_id` are all null, which
     * is `Cart::getProductTaxAmount()`'s fourth branch -- so this case cannot pass or fail on
     * whether the checkout's posted jurisdiction happens to match a seeded one.
     */
    #[Test]
    public function test_the_surcharge_does_not_turn_an_embedded_band_into_an_added_one(): void
    {
        $this->taxTheMug(self::BAND_RATE);

        $this->engraving->surcharge = '5.00';
        $this->engraving->save();
        ProductCustomisations::forget();

        $this->personalise(['' . $this->engraving->id => 'For Rashid']);
        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        /* The engine's own answer for one mug (the typed price with the band on it), plus the
           extra. Written from `BAND_RATE` rather than as a literal so the two assertions cannot
           drift apart, and asserted against a tight delta because the defect's signature is only
           4.90 away. */
        $ssEngineLine = self::MUG_PRICE * (1 + self::BAND_RATE / 100);

        $this->assertEqualsWithDelta(
            $ssEngineLine + 5.00,
            (float) $order->final_price,
            0.01,
            'a taxed product with a 5.00 extra billed ' . $order->final_price . ' against an '
            . 'expected ' . ($ssEngineLine + 5.00) . '. 53.90 is the measured signature of the '
            . 'extra sitting inside the figure the band decomposition compares with the engine.'
        );

        /* The band EXTRACTED from the merchandise: `engineLine / (1 + r/100) * r/100`, which is the
           typed price times the rate. The broken reading is `r/100 * (engineLine + extra)` = 4.90. */
        $this->assertEqualsWithDelta(
            self::MUG_PRICE * (self::BAND_RATE / 100),
            (float) $order->tax_price,
            0.01,
            'the order recorded ' . $order->tax_price . ' of tax. The band is contained in the '
            . 'price the engine answers, so it is EXTRACTED from the merchandise and the extra is '
            . 'not taxed at all; 4.90 is the additive reading of a 49.00 base.'
        );
    }

    /**
     * A COUPON LARGER THAN THE MERCHANDISE STILL CHARGES WHAT THE SHOPPER WAS SHOWN.
     *
     * This one guards the FIX rather than the defect, and it is here because the obvious
     * simplification of that fix is wrong on exactly this input. The tax pass takes the extra out of
     * the figure it hands the decomposition; the discount then has to be APPORTIONED between the two
     * parts rather than taken off the merchandise alone, because `grossAfterDiscount` is clamped at
     * zero. 40.00 of mug, 5.00 of engraving, a flat 42.00 coupon: the shopper is charged 3.00, and
     * taking the whole 42.00 off the 40.00 of merchandise charges `max(0, -2) + 5.00` = 5.00.
     *
     * NO TAX CLASS HERE, DELIBERATELY, so that this case and the one above fail for different
     * reasons: with a band the clamp and the decomposition would both be in play and a single wrong
     * total could be either.
     *
     * The coupon travels on the order POST because that is how the storefront applies one --
     * `PaymentController::processOrder()` reads `coupon_code` and hands it to the cart reader it
     * prices with. Measured on this journey before the assertion was written: the order path applies
     * it ONCE, `orders.coupon_price` is 42.00, and there is no second subtraction.
     */
    #[Test]
    public function test_a_flat_coupon_larger_than_the_merchandise_still_charges_the_shown_total(): void
    {
        $code = 'PPFLAT' . $this->uniqueFixtureRef();

        \App\Models\Coupon::forceCreate([
            'coupon_name' => $code,
            'coupon_code' => $code,
            'coupon_type' => 'flat',
            'discount_amount' => 42.00,
            'coupon_limit' => 1000,
            'coupon_limit_user' => 1000,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0,
            'status' => 1,
            'store_id' => $this->store->id,
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->engraving->surcharge = '5.00';
        $this->engraving->save();
        ProductCustomisations::forget();

        $this->personalise(['' . $this->engraving->id => 'For Rashid']);
        $this->theShopperPlacesTheOrder(true, ['coupon_code' => $code]);

        $order = $this->theOrder();

        $this->assertEqualsWithDelta(42.00, (float) $order->coupon_price, 0.01,
            'the coupon did not apply, so this case measures nothing. Recorded: '
            . json_encode($order->coupon_price));

        $this->assertEqualsWithDelta(
            (self::MUG_PRICE + 5.00) - 42.00,
            (float) $order->final_price,
            0.01,
            'the shopper was billed ' . $order->final_price . ' against the 3.00 that 45.00 less a '
            . '42.00 coupon comes to. 5.00 is the signature of the discount being taken off the '
            . 'merchandise alone and clamped at zero, leaving the extra uncovered.'
        );
    }

    /**
     * A PRICED OPTION OVERRIDES THE FIELD'S OWN CHARGE, THROUGH THE REAL DOOR, AND IT IS THE SMALLER
     * AMOUNT SO "THE LARGER WINS" CANNOT EXPLAIN A PASS.
     *
     * `PRICE-002` left this warning behind, measured: inverting the price-list specificity weights so
     * that market outranked segment left ALL EIGHT of its cases green, because a ladder containing a
     * row specific on both axes has a unique maximum under any weighting. So the competing rows have
     * to be the only rows, and the expected winner has to be the one a wrong rule would NOT pick.
     * Here the field charges 12.00, the chosen glaze charges 3.00, and 3.00 is the answer.
     */
    #[Test]
    public function test_a_priced_option_replaces_the_fields_own_charge_even_when_it_is_smaller(): void
    {
        $this->glaze->surcharge = '12.00';
        $this->glaze->options = [
            ['value' => 'Red', 'label' => 'Red', 'surcharge' => '3.00'],
            ['value' => 'Blue', 'label' => 'Blue'],
        ];
        $this->glaze->save();

        ProductCustomisations::forget();

        $this->personalise([
            '' . $this->engraving->id => 'For Rashid',
            '' . $this->glaze->id => 'Red',
        ]);

        $this->theShopperPlacesTheOrder();

        $this->assertEqualsWithDelta(
            self::MUG_PRICE + 3.00,
            (float) $this->theOrder()->final_price,
            0.001,
            'the chosen option\'s own 3.00 did not replace the field\'s 12.00. 52.00 means the '
            . 'field\'s amount won; 55.00 means the two were ADDED, which is the other wrong rule.'
        );
    }

    /** And the unchosen option falls back to the field's own charge, which is the other arm. */
    #[Test]
    public function test_an_option_with_no_amount_of_its_own_is_charged_the_fields_amount(): void
    {
        $this->glaze->surcharge = '12.00';
        $this->glaze->options = [
            ['value' => 'Red', 'label' => 'Red', 'surcharge' => '3.00'],
            ['value' => 'Blue', 'label' => 'Blue'],
        ];
        $this->glaze->save();

        ProductCustomisations::forget();

        $this->personalise([
            '' . $this->engraving->id => 'For Rashid',
            '' . $this->glaze->id => 'Blue',
        ]);

        $this->theShopperPlacesTheOrder();

        $this->assertEqualsWithDelta(
            self::MUG_PRICE + 12.00,
            (float) $this->theOrder()->final_price,
            0.001,
            'a chosen option carrying no amount of its own must be charged the field\'s own 12.00.'
        );
    }

    /**
     * THE GUARANTEE THE MIGRATION'S HEADER MAKES, ASSERTED RATHER THAN ASSERTED IN PROSE.
     *
     * Every field declared before `2026_12_15_000300` keeps `surcharge IS NULL` and every option
     * keeps no `surcharge` key, so a basket holding a personalised line charges exactly what it
     * charged the day before. This is the case that migration's docblock names.
     */
    #[Test]
    public function test_a_field_with_no_surcharge_prices_exactly_as_before(): void
    {
        $this->assertNull($this->engraving->surcharge,
            'premise: the fixture field already carries an amount, so this case measures nothing.');

        $this->personalise(['' . $this->engraving->id => 'For Rashid'], 2);

        $this->theShopperPlacesTheOrder();

        $order = $this->theOrder();

        $this->assertEqualsWithDelta(self::MUG_PRICE * 2, (float) $order->final_price, 0.001,
            'an unpriced personalisation changed the price of the line it is on.');

        /* AND THE RECORDED COLUMN IS NULL RATHER THAN `0.00`: a zero would be indistinguishable
           from "the merchant priced this at nothing", and the two are different facts for anyone
           reconciling a month of takings. */
        $this->assertSame(
            [null],
            DB::table('product_customisation_values')->pluck('surcharge')->all(),
            'an unpriced answer wrote a zero rather than nothing.'
        );
    }

    /**
     * THE BASKET CHARGES THE RECORDED AMOUNT, NOT THE LIVE OFFER — THE SNAPSHOT, MEASURED.
     *
     * A merchant who raises an engraving from 5.00 to 50.00 does not re-price a basket that is
     * already open. The shopper pays what they were quoted when they answered, which is the correct
     * side to err on for a quoted extra and is what `label_snapshot` already does for the field's
     * name. Stated in the migration's header as a cost as well as a benefit; this is the half that
     * could silently stop being true, because reading the offer live would look identical on a
     * single-request test.
     */
    #[Test]
    public function test_the_basket_charges_what_was_quoted_and_not_what_the_merchant_later_asks(): void
    {
        $this->engraving->surcharge = '5.00';
        $this->engraving->save();

        $this->personalise(['' . $this->engraving->id => 'For Rashid']);

        /* The merchant changes their mind AFTER the shopper has answered. */
        $this->engraving->surcharge = '50.00';
        $this->engraving->save();
        ProductCustomisations::forget();

        $this->theShopperPlacesTheOrder();

        $this->assertEqualsWithDelta(
            self::MUG_PRICE + 5.00,
            (float) $this->theOrder()->final_price,
            0.001,
            'the basket re-read the live offer and billed 90.00. The recorded amount is the only '
            . 'input the arithmetic may have, or the figure a shopper was shown and the figure they '
            . 'are charged are two numbers.'
        );
    }

    /**
     * THE SHOPPER IS TOLD, ON THE FORM AND ON THE BASKET LINE.
     *
     * A charge that is billed correctly and never shown is still a defect: it is a surprise at the
     * payment step. Both surfaces, because they are different code — the form reads the live offer
     * (`PersonalisationOffer`) and the basket reads the recorded snapshot
     * (`CustomisationOrderLine::sentence()`), so one can be right while the other is silent.
     */
    #[Test]
    public function test_the_charge_is_shown_on_the_form_and_on_the_basket_line(): void
    {
        $this->engraving->surcharge = '5.00';
        $this->engraving->save();
        ProductCustomisations::forget();

        $form = $this->browser()->get('/' . $this->store->slug . '/product/' . $this->mug->slug);
        $form->assertOk();

        $this->assertStringContainsString(
            '5.00',
            $this->theFormsOwnMarkup((string) $form->getContent()),
            'the personalisation form does not print the charge, so a shopper meets it first at '
            . 'the payment step.'
        );

        $this->personalise(['' . $this->engraving->id => 'For Rashid']);

        $notes = [];

        foreach ($this->basketSurfaces() as $where => $html) {
            foreach ($this->basketNotes($html) as $note) {
                $notes[$where][] = $note;
            }
        }

        $this->assertNotSame([], $notes, 'no basket surface rendered a personalisation note at all');

        foreach ($notes as $where => $lines) {
            $this->assertStringContainsString(
                '5.00',
                implode(' | ', $lines),
                "the basket's {$where} names the personalisation without its charge, so the line "
                . 'total and the note disagree about why.'
            );
        }
    }

    /**
     * The personalisation form's own markup, isolated from the rest of the product page.
     *
     * SCOPED, for the reason CLAUDE.md records about a 7,000-line stylesheet: an assertion that the
     * string `5.00` appears SOMEWHERE on a product page is satisfied by the product's own price, a
     * related product, or a review count. The form is the subject.
     */
    private function theFormsOwnMarkup(string $html): string
    {
        $xpath = $this->document($html);
        $forms = $xpath->query("//form[contains(@action, '/personalise/')]");

        $this->assertNotFalse($forms);
        $this->assertGreaterThan(0, $forms->length,
            'the product page rendered no personalisation form, so this case would pass on the '
            . "product's own price.");

        $markup = '';

        foreach ($forms as $form) {
            $markup .= $form->ownerDocument->saveHTML($form);
        }

        return $markup;
    }
}
