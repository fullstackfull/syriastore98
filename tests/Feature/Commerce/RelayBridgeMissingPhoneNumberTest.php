<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1399` -- `POST {slug}/process-order` WITH `payment_type=whatsapp` WAS AN HTTP 500 WHENEVER THE
 * REQUEST DID NOT CARRY `wts_number`, AND THE REGISTER'S STATED CAUSE WAS WRONG.
 * =====================================================================================================
 *
 * THE ROW SAID *"for any store with no WhatsApp number configured"*. **The store's configuration is
 * not the variable, measured both ways** (`test_the_stores_configuration_is_not_the_variable`): with
 * `is_whatsapp_enabled = on` AND `whatsapp_number` set -- the relay number `PaymentSettingController`
 * REQUIRES before this method can be switched on, with the separate `whatsapp_contact_number` stored
 * beside it so that neither spelling is the excuse -- the page still prints no number, and with no
 * setting at all but a `wts_number` in the BODY it prints that one. The key the view reads is
 * `$data['wts_number']` out of `$request->all()`, and `wts_number` is **the shopper's own phone
 * number** -- `front_end/pages/checkout.blade.php` and `front_end/sections/payment_list.blade.php`
 * both render it as *"Enter Your Phone Number"*. So nothing a merchant can configure supplies it, and
 * the row's *"whether an unconfigured relay should refuse or fall through"* has nothing to configure.
 *
 * **IT DEFAULTS RATHER THAN REFUSING, AND THAT WAS DECIDED BY A TEST THAT ALREADY EXISTED, AFTER
 * THREE DRAFTS OF THIS FILE ASSERTED A REFUSAL.** The committed refusal -- of an ABSENT key only,
 * placed above `Session::put('request_data', ...)` so a refused checkout stored no checkout state --
 * turned NINE cases of `Feature\Commerce\RewardRedemptionCheckoutGateTest` red, every one on
 * *"Failed asserting that null is of type array"*. That file was added 2026-11-18 by `898fecdf0`, a
 * month before this slice, so it is evidence about the product and not another lane disagreeing. Its
 * two steps say why: the INITIATION posts `payment_type => 'whatsapp'` to `process-order` with no
 * `wts_number`, and the separate WRITE step posts `['wts_number' => '123456789']` to
 * `POST {slug}/whatsapp`. **The field belongs to the SECOND request of a two-step flow**, so
 * demanding it at the first was not "too strict about one caller" -- it demanded a field that is
 * collected later by design.
 *
 * WHY THREE NARROWING DRAFTS COULD NOT FIND THAT, which is the transferable part: each asked which
 * shape the CHECKOUT FORM posts (`trim() === ''`, then `is_string()`, then `array_key_exists()` once
 * `ConvertEmptyStringsToNull` was measured), and all three were asking about the wrong request.
 * **Enumerate what REACHES a door, not what the door's own form posts** -- the project's safe-set
 * rule one layer out. A census of callers would have found this; reading the form did not, and an
 * independent review of the diff did not either.
 *
 * SO THE FIX IS A DEFAULT IN TWO PLACES, AND NEITHER IS REDUNDANT:
 * `RelayChannel::printableRelayNumber()` in `PaymentService::processWhatsapp()` answers the non-string
 * shape (`wts_number[]=x`, which was `Array to string conversion` in the same place), and
 * `$data['wts_number'] ?? ''` at the crash site in `payment/whatsapp.blade.php` answers the absent key
 * for ANY handler that fills `$data` -- which matters because the key has **zero readers in `app/`**,
 * so no controller owns the invariant. Measured: the identifier occurs nowhere in `app/` outside that
 * method and its citations, `PaymentController::getWhatsappUrl()` builds the
 * `api.whatsapp.com/send?phone=` URL from the STORE's `whatsapp_number`, and the order message it
 * renders carries no shopper telephone number at all.
 *
 * WHAT IS **NOT** CHANGED, stated so the next reader does not read a wider control into it:
 *
 *   - THE CHANNEL FLAG IS STILL JUDGED ONLY ON THE WRITER DOOR. `POST {slug}/whatsapp` is gated by
 *     `App\Support\Commerce\RelayChannel`, whose own docblock says it is *"the gate UNDERNEATH"* the
 *     offered-methods list and is deliberately *"NOT A GENERAL `payment_type` ALLOWLIST"*. A caller
 *     who posts to a store with the channel switched OFF still gets the bridge page, and the order
 *     the page's AJAX then attempts is refused by that gate. No order is written either way --
 *     asserted here -- so widening the gate to this door is a separate change and not this defect.
 *   - THE TELEGRAM TWIN IS NOT AFFECTED and that was measured twice: `payment/telegram.blade.php`
 *     reads no `wts_number` at all, and a signed-in shopper reaches its `cartlist` arm, so
 *     `payment_type=telegram` renders 200 on this door today. A guest is refused before the dispatch
 *     (302) on both channels.
 */
class RelayBridgeMissingPhoneNumberTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: \App\Models\User, 1: \App\Models\Store, 2: int} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'relay-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant, $store, $shippingId];
    }

    private function shopperWithABasket($store): Customer
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Relay', 'last_name' => 'Shopper', 'email' => 'relay-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'relay-' . uniqid(), 'slug' => 'relay-' . uniqid(), 'product_stock' => 50,
            'track_stock' => 1, 'variant_product' => 0, 'price' => 10, 'sale_price' => 10,
            'stock_status' => 'in_stock', 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        DB::table('carts')->insert([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 20, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $shopper;
    }

    /** `billing_postecode` is the handler's own misspelling; the geo keys must be numeric ids on the WEB checkout. */
    private function billing(): array
    {
        return [
            'firstname' => 'Relay', 'lastname' => 'Shopper', 'email' => 'relay@example.test',
            'billing_user_telephone' => '555111222', 'billing_address' => 'Street', 'billing_postecode' => '11111',
            'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
            'delivery_address' => 'Street', 'delivery_postcode' => '11111',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }

    private function checkout($store, ?Customer $shopper, int $shippingId, array $extra = [])
    {
        $billing = $this->billing();
        $payload = array_merge([
            'payment_type' => 'whatsapp', 'delivery_id' => $shippingId, 'method_id' => $shippingId,
            'billing_info' => $billing,
        ] + $billing, $extra);

        $this->app['auth']->forgetGuards();

        $request = $shopper === null ? $this : $this->actingAs($shopper, 'customers');

        return $request->post('/' . $store->slug . '/process-order', $payload);
    }

    private function assertRenderedTheBridge($response, string $expectedNumber): void
    {
        $this->assertNotSame(500, $response->status(), 'The relay bridge still crashes on the value it prints.');
        $this->assertNotSame(404, $response->status(), 'The route is gone, so nothing here was measured.');
        $this->assertNotSame(401, $response->status(), 'A 401 is a forced logout in the shipped Flutter app.');
        $this->assertSame(200, $response->status(), 'The bridge page did not render; status ' . $response->status());

        // THE EXACT LINE THE VIEW PRINTS, not a substring search over the page: a bare
        // assertStringContainsString('555111222') would also pass on the billing telephone, which
        // this same checkout posts.
        $this->assertStringContainsString("var wts_number = '" . $expectedNumber . "';", (string) $response->getContent(),
            'The page did not print the value the request carried, so this case is not about the value the view prints.');
    }

    public function test_the_whatsapp_bridge_renders_instead_of_crashing_when_no_phone_number_is_posted(): void
    {
        [, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);
        $ordersBefore = (int) DB::table('orders')->count();

        $response = $this->checkout($store, $shopper, $shippingId);

        $this->assertRenderedTheBridge($response, '');
        $this->assertSame($ordersBefore, (int) DB::table('orders')->count(), 'The bridge page wrote an order; it is a hand-off, not a write.');

        /*
         * AND THE STORED CHECKOUT STATE IS STILL WRITTEN, which is the half a refusal got wrong.
         * `Feature\Commerce\RewardRedemptionCheckoutGateTest` (added 2026-11-18 by `898fecdf0`, a
         * month before this slice) drives this door with no `wts_number` through what its own helper
         * calls *the WhatsApp arm* and then reads `session('request_data')`; nine of its cases failed
         * with *"Failed asserting that null is of type array"* when an earlier draft of this fix
         * refused above `Session::put()`. This assertion is here so the next reader who reaches for a
         * refusal meets it in THIS file first.
         */
        $this->assertIsArray(session('request_data'),
            'The checkout state was not stored, which is what broke nine cases of RewardRedemptionCheckoutGateTest.');
    }

    public function test_the_stores_configuration_is_not_the_variable(): void
    {
        [$merchant, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);

        /*
         * BOTH NUMBER SETTINGS, because they are different settings and only one of them is this
         * journey's. `whatsapp_number` is what `PaymentSettingController` lists as a
         * `required_field` for enabling this payment method, and what
         * `PaymentController::getWhatsappUrl()` builds the `api.whatsapp.com/send?phone=` URL from;
         * `whatsapp_contact_number` is a separate support number with its own E.164 rule in
         * `SettingController`. An earlier draft of this case set only the second, which left a
         * reviewer the correct objection that the store had never been configured for the method.
         */
        foreach ([['is_whatsapp_enabled', 'on'], ['whatsapp_number', '963999888777'], ['whatsapp_contact_number', '+963999888777']] as [$name, $value]) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();
        Cache::flush();

        $this->assertSame('on', \App\Models\Utility::GetValueByName('is_whatsapp_enabled', $store->id), 'Premise: the channel fixture did not take.');
        $this->assertSame('963999888777', \App\Models\Utility::GetValueByName('whatsapp_number', $store->id),
            'Premise: the RELAY number fixture did not take, so this case would prove nothing about a configured store.');

        // THE CORRECTED CLAIM, which survives the retraction of the refusal intact: the channel
        // switched on and BOTH store numbers stored still leaves the PRINTED number empty, because
        // the key the view reads is the SHOPPER's, out of the request body.
        $rendered = $this->checkout($store, $shopper, $shippingId);
        $this->assertRenderedTheBridge($rendered, '');
        $this->assertStringNotContainsString("var wts_number = '963999888777';", (string) $rendered->getContent(),
            'A store setting reached the value the view prints, which would make this row a configuration defect after all.');
        $this->assertSame(0, (int) DB::table('orders')->count(), 'An order was written by the bridge page.');
    }

    public function test_a_posted_phone_number_still_reaches_the_bridge_page(): void
    {
        [, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);

        // POSITIVE CONTROL, and the only thing that stops every assertion above passing against a
        // page that prints nothing at all: the SAME shopper, store, basket and route, with a number.
        $this->assertRenderedTheBridge($this->checkout($store, $shopper, $shippingId, ['wts_number' => '555111222']), '555111222');
        $this->assertSame(0, (int) DB::table('orders')->count(), 'The bridge page itself wrote an order; it is supposed to be a bridge.');
    }

    /**
     * THE BLANK FIELD, WHICH IS WHAT THE STOREFRONT ACTUALLY POSTS, AND WHICH MUST BEHAVE AS BEFORE.
     *
     * `front_end/pages/checkout.blade.php` opens its form with
     * `{!! Form::open(['route' => ['payment.process', $store->slug], ...]) !!}` -- a Blade directive,
     * so a grep for `<form` finds only the WhatsApp option's own nested tag and concludes, wrongly,
     * that the page has no outer form. An HTML parser DROPS a `<form>` start tag while a form is
     * open, so that option's `wts_number` input belongs to the outer form and is posted to this door
     * by every WhatsApp checkout -- blank when the shopper types nothing, the field carrying no
     * `required`. Laravel's global `ConvertEmptyStringsToNull` then turns that blank into NULL, and a
     * null key has always printed as `''`; this case pins that nothing about it moved.
     */
    public function test_a_blank_field_prints_as_an_empty_string_exactly_as_it_did_before_this_change(): void
    {
        [, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);

        $this->assertRenderedTheBridge($this->checkout($store, $shopper, $shippingId, ['wts_number' => '']), '');
        $this->assertIsArray(session('request_data'), 'The blank-field checkout stored no state.');

        /*
         * THE PREMISE THAT MAKES THAT A NULL AND NOT AN EMPTY STRING, asserted rather than described,
         * because it is what made two drafts of this fix refuse the blank field.
         */
        $this->assertContains(
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
            app(\Illuminate\Contracts\Http\Kernel::class)->getGlobalMiddleware(),
            'PREMISE: the empty-string-to-null middleware is no longer global, so a blank field may now arrive as a string.'
        );
    }

    public function test_an_array_shaped_number_cannot_reach_the_view(): void
    {
        [, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);

        // `wts_number[]=555` was `Array to string conversion` in the same place the absent key was
        // `Undefined array key`, and it is the shape the view's own `?? ''` cannot answer -- which is
        // why the normalisation in the handler is not redundant with it.
        $this->assertRenderedTheBridge($this->checkout($store, $shopper, $shippingId, ['wts_number' => ['555']]), '');
    }

    public function test_the_telegram_twin_and_the_guest_door_are_unchanged(): void
    {
        [, $store, $shippingId] = $this->tenant();
        $shopper = $this->shopperWithABasket($store);

        $telegram = $this->checkout($store, $shopper, $shippingId, ['payment_type' => 'telegram']);
        $this->assertSame(200, $telegram->status(), 'The telegram bridge regressed; its view branches on the guard and needs no number.');

        // A guest reaches neither bridge: the checkout refuses before the dispatch. Measured, so that
        // "no order was written" above cannot be read as a property of the guest path.
        $guest = $this->checkout($store, null, $shippingId, ['wts_number' => '555111222']);
        $this->assertTrue($guest->isRedirect(), 'The guest relay checkout stopped being a redirect: ' . $guest->status());
        $this->assertSame(0, (int) DB::table('orders')->count(), 'A guest wrote a relay order through the bridge door.');
    }

    /**
     * THE VIEW'S OWN HALF OF THE FIX, WHICH NO HTTP CASE CAN REACH -- AND A MUTATION PROVED IT.
     *
     * With `processWhatsapp()`'s normalisation in place, `$data['wts_number']` is always a string by
     * the time the view runs, so deleting the view's `?? ''` left every HTTP case above GREEN. A
     * defence nothing can fail on is a defence nothing protects, so this case renders the view
     * directly with a `$data` array that has no such key -- the shape ANY other handler would hand it,
     * which is the reason the coalesce is there: the key has zero readers in `app/`, so no controller
     * owns the invariant and the next caller to reach this view by another path would crash again.
     */
    public function test_the_view_is_safe_for_any_handler_that_fills_the_data_array(): void
    {
        [, $store] = $this->tenant();

        $html = (string) view('payment.whatsapp', ['data' => [
            'slug' => $store->slug,
            'cartlist' => ['product_list' => []],
        ]])->render();

        $this->assertStringContainsString("var wts_number = '';", $html,
            'The view crashed or printed something else for a $data array with no wts_number key.');
    }

    /**
     * THE RULE ITSELF, at the one place that states it. The HTTP cases above cannot tell "the value
     * was normalised" from "something else answered 200 and printed nothing".
     */
    public function test_the_rule_answers_only_what_the_view_can_print(): void
    {
        $rule = \App\Support\Commerce\RelayChannel::class;

        $this->assertSame('963 999 888', $rule::printableRelayNumber('963 999 888'), 'A number is relayed as the shopper typed it.');
        $this->assertSame('', $rule::printableRelayNumber(''), 'An empty string is already printable and must not be rewritten.');
        $this->assertSame('   ', $rule::printableRelayNumber('   '), 'Whitespace is printable; this is not a format rule.');
        $this->assertSame('', $rule::printableRelayNumber(null), 'Null is what the blank field becomes and what an absent key reads as.');
        $this->assertSame('', $rule::printableRelayNumber(['555']), 'An array cannot be printed and must not reach the view.');
        $this->assertSame('', $rule::printableRelayNumber(5551112), 'An integer is not printed either; the view interpolates a string.');
    }
}
