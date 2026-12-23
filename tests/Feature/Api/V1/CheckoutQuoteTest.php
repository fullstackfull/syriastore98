<?php

namespace Tests\Feature\Api\V1;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * The customer app's checkout. What the shopper is told (`checkout/quote`) must be what the order
 * records (`checkout`), whatever the store's plan, taxes, coupon and delivery method.
 */
final class CheckoutQuoteTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;
    private Store $store;
    private Customer $shopper;
    private Product $product;
    private ShippingZone $zone;
    private ShippingMethod $method;
    private DeliveryAddress $address;
    private int $country;
    private int $state;
    private int $city;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->makeMerchant(); // the first merchant in the database is not this store's owner
        [$this->merchant, $this->store] = $this->makeTenant();
        $this->plan('on');
        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]', 'is_cod_enabled' => 'on'] as $name => $value) {
            $this->setting($name, $value);
        }

        $this->country = DB::table('countries')->insertGetId(['name' => 'Quoteland']);
        $this->state = DB::table('states')->insertGetId(['name' => 'North', 'country_id' => $this->country]);
        $this->city = DB::table('cities')->insertGetId(['name' => 'Port', 'country_id' => $this->country, 'state_id' => $this->state]);

        $this->shopper = $this->customer('quote@example.test');
        $this->product = $this->makeProduct('Lamp', 100, 50);
        $this->zone = $this->zoneFor($this->country, $this->state);
        $this->method = $this->methodIn($this->zone, 'Local pickup', 25);
        $this->address = $this->addressOf($this->shopper);
        $this->fill($this->product, 2);
        $this->withHeader('Authorization', 'Bearer ' . $this->shopper->createToken('auth_token')->plainTextToken);
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool, 3: ?string}> */
    public static function orders(): array
    {
        $cases = [];
        foreach (['on', 'off'] as $plan) {
            foreach (['no tax' => false, 'taxed' => true] as $tax => $taxed) {
                foreach (['no coupon' => null, 'percentage' => 'percentage', 'flat' => 'flat'] as $name => $coupon) {
                    $cases["plan $plan, $tax, $name"] = [$plan, $taxed, $coupon];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('orders')]
    public function test_the_order_records_the_figures_that_were_quoted(string $plan, bool $taxed, ?string $coupon): void
    {
        $this->plan($plan);
        if ($taxed) {
            $this->tax(10);
        }
        $body = ['address_id' => $this->address->id];
        if ($plan === 'on') {
            $body['method_id'] = $this->method->id;
        }
        if ($coupon !== null) {
            $this->coupon('SAVE', $coupon, 10);
            $body['coupon_code'] = 'SAVE';
        }

        $quote = $this->quote($body);
        $this->assertSame($plan === 'on' ? 25.0 : 0.0, (float) $quote['shipping']);
        $this->assertSame(match ($coupon) { null => 0.0, 'flat' => 10.0, default => $taxed ? 22.0 : 20.0 }, (float) $quote['discount']);
        $this->assertSame($taxed, $quote['tax'] > 0);
        $this->assertEqualsWithDelta($quote['total'],
            $quote['subtotal'] + $quote['shipping'] + $quote['tax'] - $quote['discount'], 0.011);

        $id = $this->place($body + ['expected_total' => $quote['total']])->assertJsonPath('status', 1)->json('data.order_id');
        $order = DB::table('orders')->find($id);
        foreach (['subtotal' => 'product_price', 'shipping' => 'delivery_price', 'tax' => 'tax_price',
                  'discount' => 'coupon_price', 'total' => 'final_price'] as $told => $recorded) {
            $this->assertEqualsWithDelta($quote[$told], (float) $order->{$recorded}, 0.0051, "$told was quoted");
        }
        $this->assertSame($coupon === null ? 0 : 1, DB::table('order_coupon_details')->where('order_id', $id)->count());
    }

    public function test_the_order_carries_the_saved_address_the_method_and_the_note(): void
    {
        $id = $this->place(['address_id' => $this->address->id, 'method_id' => $this->method->id, 'note' => 'Ring twice'])
            ->assertJsonPath('status', 1)->json('data.order_id');

        $order = DB::table('orders')->find($id);
        $this->assertSame('Ring twice', $order->additional_note);
        $this->assertSame((int) $this->method->id, (int) $order->delivery_id);
        $this->assertSame('cod', $order->payment_type);
        $this->assertSame('Unpaid', $order->payment_status);

        $to = (array) DB::table('order_billing_details')->where('order_id', $id)->first();
        foreach (['first_name' => 'Quinn', 'last_name' => 'Del Mar', 'email' => 'quote@example.test', 'telephone' => '0999',
                  'address' => '5 Harbour Road', 'postcode' => '1234', 'delivery_address' => '5 Harbour Road',
                  'delivery_postcode' => '1234', 'country' => $this->country, 'state' => $this->state, 'city' => $this->city,
                  'delivery_country' => $this->country, 'delivery_state' => $this->state, 'delivery_city' => $this->city] as $column => $value) {
            $this->assertEquals($value, $to[$column] ?? null, $column);
        }
    }

    public function test_a_delivery_method_must_be_chosen_while_the_store_offers_one(): void
    {
        $quote = $this->quote(['address_id' => $this->address->id]);
        $this->assertTrue($quote['shipping_required']);
        $this->assertSame([['id' => $this->method->id, 'title' => 'Local pickup', 'charge' => 25]], $quote['shipping_methods']);
        $this->assertNull($quote['shipping_method_id']);

        $this->refused('shipping_method_required', ['address_id' => $this->address->id]);

        // The older doors have the same rule: one was an HTTP 500, the other delivered free of charge.
        $this->olderDoorsRefuse('shipping_method_required', $this->rawBody());
        $this->assertNothingPlaced();
    }

    /** The order stores the place it can read; free delivery followed from one the zones could not. */
    public function test_a_place_written_another_way_is_still_charged_for_delivery(): void
    {
        $this->olderDoorsRefuse('shipping_method_required', $this->rawBody([], ['delivery_country' => 'Quoteland', 'delivery_state' => 'North']));
        $this->postJson($this->older('place-order'), $this->rawBody([], ['delivery_country' => null, 'delivery_state' => null]))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'address_not_found');
        $this->olderDoorsRefuse('address_not_found', $this->rawBody([], ['delivery_country' => 'Nowhere', 'delivery_state' => 'None']));
        $this->postJson($this->older('place-order'), $this->rawBody([], ['delivery_state' => null]))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'address_not_found');
        $this->olderDoorsRefuse('shipping_method_unavailable', $this->rawBody(['method_id' => [$this->method->id]]));
        $this->assertNothingPlaced();

        $id = $this->postJson($this->older('place-order'), $this->rawBody(['method_id' => $this->method->id], ['delivery_country' => 'Quoteland', 'delivery_state' => 'North']))
            ->assertOk()->assertJsonPath('status', 1)->json('data.order_id');
        $this->assertEquals(25, DB::table('orders')->find($id)->delivery_price);
    }

    /** The web checkout: a method is required, and has to be one of those of the place it is sent to. */
    public function test_the_web_checkout_has_the_same_rule(): void
    {
        $elsewhere = DB::table('countries')->insertGetId(['name' => 'Elsewhere']);
        $cheap = $this->methodIn($this->zoneFor($elsewhere, null), 'Local pickup', 1);
        $post = function (array $more) {
            $this->app['auth']->guard('customers')->login($this->shopper);

            return $this->flushHeaders()->from('/back')->post('/' . $this->store->slug . '/process-order', $more + [
                'payment_type' => 'cod', 'billing_info' => $this->rawBody()['billing_info'],
            ]);
        };
        $post([])->assertSessionHas('error', 'Please choose a shipping method.');
        $post(['method_id' => $cheap->id])->assertSessionHas('error', 'This shipping method is not available for your address.');
        $this->assertNothingPlaced();

        $post(['method_id' => $this->method->id])->assertSessionMissing('error');
        $this->assertEquals(25, DB::table('orders')->sole()->delivery_price);
    }

    public function test_a_method_of_another_place_or_another_store_is_refused(): void
    {
        $elsewhere = DB::table('countries')->insertGetId(['name' => 'Elsewhere']);
        $cheap = $this->methodIn($this->zoneFor($elsewhere, null), 'Local pickup', 1);
        [, $other] = $this->makeTenant();
        $foreign = $this->methodIn($this->zoneFor($this->country, $this->state, $other), 'Local pickup', 1, $other);

        foreach ([$cheap, $foreign] as $method) {
            $this->refused('shipping_method_unavailable', ['address_id' => $this->address->id, 'method_id' => $method->id]);
            $this->olderDoorsRefuse('shipping_method_unavailable', $this->rawBody(['method_id' => $method->id]));
        }
        $this->assertNothingPlaced();

        // The other store delivers to this very state, this one to the whole country: that zone is not ours.
        ShippingZone::where('store_id', $this->store->id)->where('country_id', $this->country)->get()->each->update(['state_id' => null]);
        // And a row of another store that points at our zone is not ours either.
        $this->methodIn(ShippingZone::find($this->method->zone_id), 'Local pickup', 1, $other);
        $quote = $this->quote(['address_id' => $this->address->id]);
        $this->assertSame([$this->method->id], array_column($quote['shipping_methods'], 'id'));
    }

    public function test_a_place_the_store_ships_to_free_of_methods_needs_none(): void
    {
        $this->method->delete();
        $quote = $this->quote(['address_id' => $this->address->id]);
        $this->assertFalse($quote['shipping_required']);
        $this->place(['address_id' => $this->address->id, 'expected_total' => $quote['total']])->assertJsonPath('status', 1);
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_a_basket_of_digital_goods_is_not_shipped_and_is_not_paid_for_on_delivery(): void
    {
        DB::table('products')->where('id', $this->product->id)->update(['product_type' => 'digital']);
        (new Product)->flushCache();

        $quote = $this->quote(['address_id' => $this->address->id]);
        $this->assertFalse($quote['shipping_required']);
        $this->assertFalse($quote['cash_on_delivery']);
        $this->refused('payment_method_unavailable', ['address_id' => $this->address->id]);
        $this->assertNothingPlaced();
    }

    /** The state's zone, else the country's, else the one for everywhere; the page and the app alike. */
    public function test_the_app_and_the_web_page_offer_the_methods_of_the_place(): void
    {
        $free = $this->methodIn($this->zone, 'Free shipping', 500, null, '3');
        $country = $this->methodIn($this->zoneFor($this->country, null), 'Flat rate', 7);
        $everywhere = $this->methodIn($this->zoneFor(null, null), 'Local pickup', 9);
        $otherState = DB::table('states')->insertGetId(['name' => 'South', 'country_id' => $this->country]);
        $otherCountry = DB::table('countries')->insertGetId(['name' => 'Far']);
        $far = DB::table('states')->insertGetId(['name' => 'Away', 'country_id' => $otherCountry]);

        foreach ([[$this->country, $this->state, $this->method], [$this->country, $otherState, $country], [$otherCountry, $far, $everywhere]] as [$c, $s, $expected]) {
            $address = $this->addressOf($this->shopper, ['country_id' => $c, 'state_id' => $s]);
            $this->assertSame([$expected->id], array_column($this->quote(['address_id' => $address->id])['shipping_methods'], 'id'));
            $this->assertSame([$expected->id], $this->webMethods(['address_id' => $address->id]));
            $this->assertSame([$expected->id], $this->webMethods(['countryId' => $c, 'stateId' => $s]));
            $this->assertSame([$expected->id], $this->webMethods(['countryId' => $c, 'stateId' => $s], guest: true));
        }

        // A number that is somebody else's address tells nothing about where they live.
        [, $other] = $this->makeTenant();
        $neighbour = $this->addressOf($this->customer('neighbour@example.test'), ['country_id' => $this->country, 'state_id' => $otherState]);
        $elsewhere = $this->addressOf($this->shopper, ['country_id' => $this->country, 'state_id' => $otherState, 'store_id' => $other->id]);
        foreach ([$neighbour, $elsewhere] as $address) {
            $this->assertNotContains($country->id, $this->webMethods(['address_id' => $address->id]));
        }

        // Named by the merchant in their own language, it is still the free delivery with their minimum.
        $free->update(['method_name' => 'توصيل مجاني', 'method_type' => 'free_shipping']);
        $this->assertSame([$this->method->id], $this->webMethods(['address_id' => $this->address->id]));
        $free->update(['cost' => 100]);
        $this->assertSame([$free->id], $this->webMethods(['address_id' => $this->address->id]));
        $this->assertSame([$free->id], array_column($this->quote(['address_id' => $this->address->id])['shipping_methods'], 'id'));
    }

    /** The order takes only a coupon that is still good, so the page may not offer the delivery it opens before. */
    public function test_only_a_coupon_that_works_opens_the_free_delivery(): void
    {
        $free = $this->methodIn($this->zone, 'Free shipping', 0, null, '2');
        $this->coupon('SHIPFREE', 'flat', 5);
        $listed = fn (string $code) => $this->webMethods(['address_id' => $this->address->id, 'coupon_code' => $code]);
        session(['shipping_method' => '1']); // a delivery charge was read earlier on the page

        $this->assertSame([$free->id], $listed('SHIPFREE'));
        $this->assertSame('1', session('shipping_method'), 'asking for the list changes nothing');
        $this->assertSame([$this->method->id], $listed('NOPE'));
        DB::table('coupons')->update(['coupon_expiry_date' => now()->subDay()->toDateString()]);
        (new Coupon)->flushCache();
        $this->assertSame([$this->method->id], $listed('SHIPFREE'));
    }

    /** A coupon with free delivery, on a page that has read a delivery charge, where the store has no method. */
    public function test_a_free_delivery_coupon_is_answered_where_the_store_does_not_ship(): void
    {
        $this->coupon('SHIPFREE', 'flat', 5);
        DB::table('coupons')->update(['free_shipping_coupon' => 1]);
        (new Coupon)->flushCache();
        $this->method->delete();
        $this->app['auth']->guard('customers')->login($this->shopper);

        $this->flushHeaders()->withSession(['shipping_method' => '1'])
            ->post('/' . $this->store->slug . '/applycoupon', ['coupon_code' => 'SHIPFREE', 'sub_total' => 200])
            ->assertOk()->assertJsonPath('status', 1);
    }

    public function test_a_guest_cannot_skip_the_rule_by_saying_the_order_is_an_old_one(): void
    {
        DB::table('add_on_managers')->insertOrIgnore(['module' => 'PartialPayments', 'name' => 'PartialPayments', 'monthly_price' => 0,
            'yearly_price' => 0, 'is_enable' => 1]);
        Cache::flush();
        DB::table('plans')->update(['modules' => 'PartialPayments']);
        (new Plan)->flushCache();
        $body = ['payment_type' => 'cod', 'partial_payment_type' => 'pending_payment', 'billing_info' => $this->rawBody()['billing_info']];
        $door = '/' . $this->store->slug . '/process-order';

        $sid = 'guest-' . uniqid();
        Cart::forceCreate(['customer_id' => 0, 'product_id' => $this->product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 100,
            'store_id' => $this->store->id, 'cookie_session_id' => $sid]);
        $this->flushHeaders()->withCookie('cart', $sid)->from('/back')->post($door, $body)
            ->assertSessionHas('error', 'Please choose a shipping method.');

        // The control: a signed-in shopper may have such an order, so the rule leaves them alone.
        $this->app['auth']->guard('customers')->login($this->shopper);
        $this->from('/back')->post($door, $body);
        $this->assertNotSame('Please choose a shipping method.', session('error'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    /** An order sent through WhatsApp or Telegram is delivered like any other. */
    public function test_a_message_order_is_charged_for_its_delivery(): void
    {
        $this->setting('is_whatsapp_enabled', 'on');
        $this->tax(10); // by address, which the sending page does not post either
        $sid = 'guest-' . uniqid();
        Cart::forceCreate(['customer_id' => 0, 'product_id' => $this->product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 100,
            'store_id' => $this->store->id, 'cookie_session_id' => $sid]);
        $body = ['payment_type' => 'whatsapp', 'billing_info' => $this->rawBody()['billing_info']];
        $door = '/' . $this->store->slug . '/whatsapp';
        $this->flushHeaders()->withCookie('cart', $sid);

        $this->post($door, $body)->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.message', 'Please choose a shipping method.');
        $this->assertSame(0, DB::table('orders')->count());

        // The page that sends it posts nothing of the checkout; the session holds it.
        $this->post('/' . $this->store->slug . '/process-order', $body + ['method_id' => $this->method->id])->assertSessionMissing('error');
        $this->post($door, ['type' => 'whatsapp'])->assertOk()->assertJsonPath('status', 'success');
        $order = DB::table('orders')->sole();
        $this->assertEquals([25, 10, 135], [$order->delivery_price, $order->tax_price, $order->final_price]);
    }

    public function test_a_state_of_another_country_is_no_state(): void
    {
        $far = DB::table('states')->insertGetId(['name' => 'Away', 'country_id' => DB::table('countries')->insertGetId(['name' => 'Far'])]);
        $this->methodIn($this->zoneFor($this->country, null), 'Local pickup', 1);
        $this->olderDoorsRefuse('address_not_found', $this->rawBody(['method_id' => $this->method->id], ['delivery_state' => $far]));
        $this->assertNothingPlaced();
    }

    public function test_the_quote_of_a_refused_coupon_has_the_tax_of_the_full_basket(): void
    {
        $this->tax(10);
        $this->coupon('SAVE', 'percentage', 50, 1);
        $this->useUp('SAVE');
        $body = ['address_id' => $this->address->id, 'method_id' => $this->method->id];
        $quote = $this->quote($body + ['coupon_code' => 'SAVE']);
        $this->assertFalse($quote['coupon']['accepted']);
        $plain = $this->quote($body);
        $this->assertSame([$plain['tax'], $plain['total']], [$quote['tax'], $quote['total']]);
    }

    /** @return list<int> the methods the web checkout page lists */
    private function webMethods(array $posted, bool $guest = false): array
    {
        $guest ? auth('customers')->logout() : auth('customers')->login($this->shopper);

        return array_column(app(\App\Http\Controllers\CartController::class)->get_shipping_data(
            \Illuminate\Http\Request::create('/', 'POST', $posted), $this->store->slug
        )->getData(true)['shipping_method'], 'id');
    }

    public function test_a_coupon_that_does_not_apply_stops_the_order(): void
    {
        $body = ['address_id' => $this->address->id, 'method_id' => $this->method->id, 'coupon_code' => 'NOPE'];
        $quote = $this->quote($body);
        $this->assertFalse($quote['coupon']['accepted']);
        $this->assertNotEmpty($quote['coupon']['message']);
        $this->assertEquals(225, $quote['total']);
        $this->refused('coupon_refused', $body);
        $this->assertNothingPlaced();
    }

    /** A bare `coupon_code` took the discount with nothing recorded, so one use never ended. */
    public function test_a_single_use_coupon_works_once_however_it_is_sent(): void
    {
        $this->coupon('SAVE', 'percentage', 10, 1);
        $loose = $this->rawBody(['method_id' => $this->method->id, 'coupon_code' => 'SAVE']);
        $asCoupon = $loose + ['coupon_info' => ['coupon_code' => 'SAVE']];

        $charged = [];
        foreach ([$loose, $asCoupon, $asCoupon, $loose] as $i => $body) {
            if ($i > 0) {
                $this->fill($this->product, 2 + $i);
            }
            $id = $this->postJson($this->older('place-order'), $body)->assertOk()->assertJsonPath('status', 1)->json('data.order_id');
            $order = DB::table('orders')->find($id);
            $charged[] = [(float) $order->coupon_price, (float) $order->final_price];
        }
        $this->assertSame([[0.0, 225.0], [30.0, 295.0], [0.0, 425.0], [0.0, 525.0]], $charged);
        $this->assertSame(1, DB::table('order_coupon_details')->count());
    }

    /** Worth nothing itself, it opens free delivery, so its uses run out like any other's. */
    public function test_a_coupon_that_only_opens_free_delivery_is_counted(): void
    {
        $this->coupon('SHIPFREE', 'flat', 0, 1);
        $free = $this->methodIn($this->zone, 'Free shipping', 0, null, '2');
        $body = ['address_id' => $this->address->id, 'method_id' => $free->id, 'coupon_code' => 'SHIPFREE'];

        $this->place($body)->assertJsonPath('status', 1);
        $this->assertSame(1, DB::table('order_coupon_details')->count());
        $this->fill($this->product, 1);
        $this->refused('coupon_refused', $body);
        $this->refused('shipping_method_unavailable', ['coupon_code' => null] + $body);
        $this->postJson($this->older('place-order'), $this->rawBody(['method_id' => $free->id, 'coupon_info' => ['coupon_code' => 'SHIPFREE']]))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'shipping_method_unavailable');
        $this->assertSame(1, DB::table('orders')->count());
    }

    /** The coupon's last use may go between the quote and the order: no order at a price nobody agreed to. */
    public function test_a_coupon_lost_after_the_quote_stops_the_order(): void
    {
        auth('customers')->login($this->shopper);
        $request = \Illuminate\Http\Request::create('/', 'POST', $this->rawBody(['method_id' => $this->method->id, 'coupon_info' => ['coupon_code' => 'GONE']]));
        $request->attributes->set('quoted', true); // what `checkout` sets once the shopper has agreed to a total
        $answer = app(\App\Http\Controllers\Api\ApiController::class)->place_order($request, $this->store->slug)->getData(true);
        $this->assertSame([0, 'coupon_refused'], [$answer['status'], $answer['data']['code'] ?? null]);
        $this->assertNothingPlaced();
    }

    public function test_a_refused_coupon_leaves_the_tax_of_the_full_basket(): void
    {
        $this->tax(10);
        $this->coupon('SAVE', 'percentage', 10, 1);
        $this->useUp('SAVE');
        $plain = $this->quote(['address_id' => $this->address->id, 'method_id' => $this->method->id]);

        $id = $this->postJson($this->older('place-order'), $this->rawBody(['method_id' => $this->method->id, 'coupon_info' => ['coupon_code' => 'SAVE']]))
            ->assertOk()->assertJsonPath('status', 1)->json('data.order_id');
        $order = DB::table('orders')->find($id);
        $this->assertEqualsWithDelta($plain['tax'], (float) $order->tax_price, 0.0051);
        $this->assertEqualsWithDelta($plain['total'], (float) $order->final_price, 0.0051);
    }

    /** `place_order()` reads more than the app sends; the address bar is not a way to send it. */
    public function test_the_address_bar_adds_nothing_to_an_order(): void
    {
        $id = $this->postJson($this->url('checkout') . '?payment_comment=x&delivery_comment=y&order_type=pre&billing_address_id=7',
            ['address_id' => $this->address->id, 'method_id' => $this->method->id])->assertOk()->assertJsonPath('status', 1)->json('data.order_id');
        $order = DB::table('orders')->find($id);
        $this->assertSame(['', ''], [(string) $order->payment_comment, (string) $order->delivery_comment]);
        $this->assertEquals(225, $order->final_price);
    }

    public function test_an_order_is_not_placed_at_a_total_the_shopper_was_not_shown(): void
    {
        $body = ['address_id' => $this->address->id, 'method_id' => $this->method->id];
        $shown = $this->quote($body)['total'];
        $this->method->update(['cost' => 40]);

        $answer = $this->refused('total_changed', $body + ['expected_total' => $shown]);
        $this->assertEquals(240, $answer->json('data.quote.total'));
        $this->assertNothingPlaced();
        $this->place($body + ['expected_total' => 240])->assertJsonPath('status', 1);
    }

    public function test_cash_on_delivery_has_to_be_on(): void
    {
        $this->setting('is_cod_enabled', 'off');
        $body = ['address_id' => $this->address->id, 'method_id' => $this->method->id];
        $this->assertFalse($this->quote($body)['cash_on_delivery']);
        $this->refused('payment_method_unavailable', $body);
        $this->refused('validation', $body + ['payment_type' => 'stripe']);
        // The older body cannot go round the rule on this door.
        $this->refused('validation', $this->rawBody(['method_id' => $this->method->id]));
        $this->assertNothingPlaced();
    }

    public function test_only_the_shoppers_own_address_is_read(): void
    {
        $bobs = $this->addressOf($this->customer('bob-quote@example.test'), ['address' => '9 Secret Lane']);
        [, $elsewhere] = $this->makeTenant();
        $oldStore = $this->addressOf($this->shopper, ['store_id' => $elsewhere->id]);
        foreach ([$bobs->id, $oldStore->id, 999999] as $id) {
            $body = ['address_id' => $id, 'method_id' => $this->method->id];
            foreach (['checkout/quote', 'checkout'] as $door) {
                $answer = $this->postJson($this->url($door), $body)->assertOk()
                    ->assertJsonPath('status', 0)->assertJsonPath('data.code', 'address_not_found');
                $this->assertStringNotContainsString('Secret', $answer->getContent());
            }
        }
        foreach ([[$bobs->id], ['x' => 1], '1 or 1', '', null] as $odd) {
            $this->refused('validation', ['address_id' => $odd]);
        }
        $this->assertNothingPlaced();
    }

    /** `custom.auth` lets a merchant's token through; the shopper named in the body is not one. */
    public function test_a_merchant_cannot_quote_or_buy_for_a_shopper(): void
    {
        $driver = \App\Models\DeliveryBoy::forceCreate(['name' => 'D', 'email' => 'd@example.test', 'password' => bcrypt('x'),
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id]);
        foreach ([$this->merchant, $driver] as $other) {
            $this->withHeader('Authorization', 'Bearer ' . $other->createToken('t')->plainTextToken);
            foreach (['checkout/quote', 'checkout'] as $door) {
                $this->postJson($this->url($door), ['customer_id' => $this->shopper->id, 'address_id' => $this->address->id])
                    ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
            }
        }
        $this->assertNothingPlaced();
    }

    public function test_a_quote_writes_nothing(): void
    {
        $this->coupon('SAVE', 'percentage', 10, 1);
        foreach ([1, 2] as $_) {
            $this->assertTrue($this->quote(['address_id' => $this->address->id, 'method_id' => $this->method->id, 'coupon_code' => 'SAVE'])['coupon']['accepted']);
        }
        $this->assertNothingPlaced();
        $this->assertSame(0, DB::table('order_coupon_details')->count());
    }

    public function test_the_store_answers_in_the_language_of_the_app(): void
    {
        $said = function (?string $language): string {
            $this->withHeader('Accept-Language', (string) $language);

            return $this->refused('shipping_method_required', ['address_id' => $this->address->id])->json('message');
        };
        $arabic = __('Please choose a shipping method.', [], 'ar');
        $english = __('Please choose a shipping method.', [], 'en');
        $this->assertNotSame($arabic, $english);

        $this->assertSame($arabic, $said('ar'));
        $this->assertSame($english, $said('en'));
        $this->assertSame($arabic, $said('AR-SY,en;q=0.5'));

        // No language, or one the apps do not have: the store's own, whatever that column holds.
        foreach (['ar' => $arabic, 'en' => $english, '' => $english, '../ar' => $english] as $own => $expected) {
            Store::whereKey($this->store->id)->first()->update(['default_language' => $own]);
            $this->assertSame($expected, $said(null), "store language '$own'");
            $this->assertSame($expected, $said('../../etc'), "store language '$own'");
        }
    }

    public function test_an_order_placed_in_arabic_is_the_same_order(): void
    {
        $this->withHeader('Accept-Language', 'ar');
        $choices = ['address_id' => $this->address->id, 'method_id' => $this->method->id];
        $quote = $this->quote($choices);
        $this->place($choices + ['expected_total' => $quote['total']])->assertJsonPath('status', 1);

        $order = DB::table('orders')->sole();
        $this->assertEqualsWithDelta((float) $quote['total'], (float) $order->final_price, 0.001);
        $this->assertSame('cod', $order->payment_type);
        $this->assertSame(0, (int) $order->delivered_status);
    }

    public function test_an_empty_basket_is_said_to_be_empty(): void
    {
        DB::table('carts')->delete();
        (new Cart)->flushCache();
        $this->postJson($this->url('checkout/quote'), [])->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'cart_empty');
        $this->place(['address_id' => $this->address->id])->assertJsonPath('status', 0);
    }

    public function test_a_variant_is_shown_and_sold_at_its_own_price_and_stock(): void
    {
        $shirt = $this->makeProduct('Shirt', 0, 0, ['variant_product' => 1, 'track_stock' => 1]);
        $small = $this->variant($shirt, 'Small', 30, 4);
        $gone = $this->variant($shirt, 'Large', 20, 0);

        $shown = $this->getJson($this->url('products/' . $shirt->id))->assertOk()->json('data.product');
        $byId = array_column($shown['variants'], null, 'id');
        $this->assertSame([4, 4, true], [$byId[$small->id]['product_stock'], $byId[$small->id]['available'], $byId[$small->id]['sellable']]);
        $this->assertFalse($byId[$gone->id]['sellable']);
        $this->assertEquals([30, 30, true], [$byId[$small->id]['final_price'], $shown['final_price'], $shown['sellable']]);

        DB::table('carts')->delete();
        (new Cart)->flushCache();
        $this->postJson($this->url('cart'), ['product_id' => $shirt->id, 'variant_id' => $small->id, 'qty' => 3])->assertOk()->assertJsonPath('status', 1);
        $this->assertEquals(30, $this->getJson($this->url('cart'))->json('data.product_list.0.orignal_price'));
        $small->forceFill(['price' => 55.5, 'variation_price' => 55.5])->save();
        $this->assertEquals(55.5, $this->getJson($this->url('cart'))->json('data.product_list.0.orignal_price'), 'the cents are kept');
        $small->forceFill(['price' => 30, 'variation_price' => 30])->save();
        $body = ['address_id' => $this->address->id, 'method_id' => $this->method->id];
        $quote = $this->quote($body);
        $this->assertEquals([90, 115], [$quote['subtotal'], $quote['total']]);
        $this->place($body + ['expected_total' => 115])->assertJsonPath('status', 1);
        $this->assertSame(1, (int) DB::table('product_variants')->where('id', $small->id)->value('stock'));

        $this->setting('stock_management', 'off');
        $after = $this->getJson($this->url('products/' . $shirt->id))->json('data.product');
        $this->assertSame([null, true], [$after['available'], $after['sellable']], 'a store that does not count stock limits nothing');
    }

    public function test_a_taxed_product_is_listed_at_what_the_basket_charges(): void
    {
        $this->tax(10);
        $listed = $this->getJson($this->url('products'))->assertOk()->json('data.products.0');
        $line = $this->getJson($this->url('cart'))->assertOk()->json('data.product_list.0');
        $this->assertEquals(110, $listed['final_price']);
        $this->assertEquals($line['final_price'], $listed['final_price'] * 2);
    }

    public function test_a_basket_line_says_how_to_open_it_and_how_many_there_are(): void
    {
        $line = $this->getJson($this->url('cart'))->assertOk()->json('data.product_list.0');
        $this->assertSame(['lamp', 50, true], [$line['slug'], $line['available'], $line['sellable']]);
        $this->assertArrayHasKey('product_type', $line);
        DB::table('products')->update(['product_stock' => 0]);
        (new Product)->flushCache();
        $this->assertFalse($this->getJson($this->url('cart'))->json('data.product_list.0.sellable'));
    }

    public function test_an_address_has_to_hold_together(): void
    {
        $body = ['title' => 'Home', 'address' => '1 Road', 'postcode' => '1234', 'country' => $this->country, 'state' => $this->state, 'city' => $this->city];
        $abroad = DB::table('countries')->insertGetId(['name' => 'Far']);
        $away = DB::table('states')->insertGetId(['name' => 'Away', 'country_id' => $abroad]);
        foreach ([['country' => $abroad], ['state' => $away], ['country' => [$this->country]], ['postcode' => 'SW1A']] as $wrong) {
            $this->postJson($this->url('addresses'), $wrong + $body)->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'validation');
        }
        $this->postJson($this->url('addresses'), $body)->assertOk()->assertJsonPath('status', 1);
    }

    public function test_an_address_comes_with_the_names_of_its_places(): void
    {
        $this->getJson($this->url('addresses'))->assertOk()
            ->assertJsonPath('data.addresses.0.country', 'Quoteland')
            ->assertJsonPath('data.addresses.0.state', 'North')
            ->assertJsonPath('data.addresses.0.city', 'Port');
    }

    private function quote(array $body): array
    {
        return $this->postJson($this->url('checkout/quote'), $body)->assertOk()->assertJsonPath('status', 1)->json('data.quote');
    }

    private function place(array $body): TestResponse
    {
        return $this->postJson($this->url('checkout'), $body)->assertOk();
    }

    private function refused(string $code, array $body): TestResponse
    {
        return $this->place($body)->assertJsonPath('status', 0)->assertJsonPath('data.code', $code);
    }

    private function assertNothingPlaced(): void
    {
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(1, DB::table('carts')->count(), 'the basket is untouched');
        $this->assertSame(50, (int) DB::table('products')->where('id', $this->product->id)->value('product_stock'));
    }

    private function older(string $door): string
    {
        return '/api/' . $this->store->slug . '/' . $door;
    }

    private function olderDoorsRefuse(string $code, array $body): void
    {
        foreach (['place-order', 'order-save'] as $door) {
            $this->postJson($this->older($door), $body)->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', $code);
        }
    }

    private function rawBody(array $more = [], array $billing = []): array
    {
        return $more + ['customer_id' => $this->shopper->id, 'payment_type' => 'cod', 'delivery_id' => 1, 'billing_info' => $billing + [
            'firstname' => 'Quinn', 'lastname' => 'Del Mar', 'email' => 'quote@example.test', 'billing_user_telephone' => '0999',
            'billing_address' => '5 Harbour Road', 'billing_postecode' => '1234', 'delivery_address' => '5 Harbour Road', 'delivery_postcode' => '1234',
            'delivery_country' => $this->country, 'delivery_state' => $this->state, 'delivery_city' => $this->city,
            'billing_country' => $this->country, 'billing_state' => $this->state, 'billing_city' => $this->city,
        ]];
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->store->slug . '/' . $path;
    }

    private function plan(string $shipping): void
    {
        $this->merchant->plan_id = DB::table('plans')->insertGetId(['name' => 'Quote plan ' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => $shipping, 'created_at' => now(), 'updated_at' => now()]);
        $this->merchant->save();
        Cache::forget('admin_details');
    }

    private function setting(string $name, string $value): void
    {
        DB::table('settings')->updateOrInsert(['name' => $name, 'store_id' => $this->store->id],
            ['value' => $value, 'created_by' => $this->merchant->id, 'created_at' => now(), 'updated_at' => now()]);
        (new Setting)->flushCache();
    }

    private function customer(string $email): Customer
    {
        return Customer::forceCreate(['first_name' => 'Quinn', 'last_name' => 'Shopper', 'email' => $email, 'mobile' => '0111',
            'password' => bcrypt('x'), 'store_id' => $this->store->id, 'status' => 1]);
    }

    private function makeProduct(string $name, float $price, int $stock, array $more = []): Product
    {
        return Product::forceCreate($more + ['name' => $name, 'slug' => strtolower($name), 'price' => $price, 'sale_price' => $price,
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id]);
    }

    private function variant(Product $product, string $name, float $price, int $stock): ProductVariant
    {
        return ProductVariant::forceCreate(['product_id' => $product->id, 'variant' => $name, 'sku' => $name, 'price' => $price,
            'variation_price' => $price, 'stock' => $stock, 'stock_order_status' => 'not_allow', 'stock_status' => 'in_stock',
            'variation_option' => 'manage_stock', 'store_id' => $this->store->id]);
    }

    private function zoneFor(?int $country, ?int $state, ?Store $store = null): ShippingZone
    {
        return ShippingZone::create(['zone_name' => 'Zone', 'country_id' => $country, 'state_id' => $state,
            'shipping_method' => '1', 'store_id' => ($store ?? $this->store)->id]);
    }

    private function methodIn(ShippingZone $zone, string $name, float $cost, ?Store $store = null, string $requires = '1'): ShippingMethod
    {
        return ShippingMethod::create(['method_name' => $name, 'zone_id' => $zone->id, 'cost' => $cost, 'calculation_type' => 'fixed',
            'shipping_requires' => $requires, 'store_id' => ($store ?? $this->store)->id]);
    }

    private function addressOf(Customer $customer, array $more = []): DeliveryAddress
    {
        return DeliveryAddress::forceCreate($more + ['customer_id' => $customer->id, 'store_id' => $this->store->id,
            'full_name' => 'Quinn Del Mar', 'phone' => '0999', 'title' => 'Home', 'address' => '5 Harbour Road', 'postcode' => 1234,
            'default_address' => 1, 'type' => 0, 'country_id' => $this->country, 'state_id' => $this->state, 'city_id' => $this->city]);
    }

    private function fill(Product $product, int $qty): void
    {
        Cart::forceCreate(['customer_id' => $this->shopper->id, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty,
            'price' => $product->price, 'store_id' => $this->store->id]);
        (new Cart)->flushCache();
    }

    private function tax(float $rate): void
    {
        $tax = Tax::forceCreate(['name' => 'VAT', 'store_id' => $this->store->id]);
        TaxMethod::forceCreate(['name' => 'VAT band', 'tax_rate' => (string) $rate, 'tax_id' => $tax->id, 'country_id' => $this->country,
            'state_id' => $this->state, 'city_id' => $this->city, 'priority' => '1', 'store_id' => $this->store->id]);
        $this->product->tax_id = (string) $tax->id;
        $this->product->save();
    }

    /** Used up, not expired: the basket itself still counts such a coupon. */
    private function useUp(string $code): void
    {
        $this->postJson($this->url('checkout'), ['address_id' => $this->address->id, 'method_id' => $this->method->id, 'coupon_code' => $code])
            ->assertOk()->assertJsonPath('status', 1);
        $this->assertSame(1, DB::table('user_coupons')->count(), $code);
        $this->fill($this->product, 2);
    }

    private function coupon(string $code, string $type, float $amount, int $limit = 100): void
    {
        Coupon::forceCreate(['coupon_name' => $code, 'coupon_code' => $code, 'coupon_type' => $type, 'discount_amount' => $amount,
            'coupon_limit' => $limit, 'coupon_limit_user' => $limit, 'coupon_expiry_date' => now()->addDays(5)->toDateString(),
            'status' => 1, 'free_shipping_coupon' => 0, 'store_id' => $this->store->id]);
    }
}
