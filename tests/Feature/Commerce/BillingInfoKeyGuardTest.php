<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F020` — `processBillingInfo()` DEREFERENCED EIGHT BILLING KEYS BEFORE THE VALIDATOR THAT
 * EXISTS TO REFUSE THEM, SO AN INCOMPLETE CHECKOUT FORM ANSWERED 500 INSTEAD OF ITS OWN MESSAGE.
 * =================================================================================================
 *
 * `PaymentController::processOrder()` runs three steps in this order:
 *
 *     $customer = $isGuest ? $this->handleCustomerRegistration(...) : auth('customers')->user();
 *     $this->processBillingInfo($request, $customer->id, $store);     // <- eight bare reads
 *     $validationResult = $this->validateBillingInfo($request);        // <- the refusal
 *
 * `processBillingInfo()` copies the posted address into the request with `$billing['firstname']`,
 * `['lastname']`, `['email']`, `['billing_user_telephone']`, `['billing_address']`,
 * `['billing_country']`, `['billing_state']` and `['billing_city']` — **eight keys, no `??`**,
 * while `billing_postecode` on the very next line IS guarded. An absent key is
 * `Undefined array key`, which Laravel's handler raises as an `ErrorException`: **HTTP 500**.
 *
 * `validateBillingInfo()`, two statements later, already answers exactly this case —
 * `redirect()->back()->with('error', 'Billing telephone not found.')` — so the crash does not
 * prevent a bad order, it **preempts the refusal the shopper should have been given**. The fix is
 * therefore to let control reach the validator, not to add a second refusal.
 *
 * -------------------------------------------------------------------------------------------------
 * **WHICH PRINCIPAL REACHES WHICH KEY, measured, because the two arms differ and the register's
 * "before any validator runs" is only true of one of them.**
 *
 *  - **A SIGNED-IN shopper reaches all eight with no prior validation at all.** `$isGuest` is
 *    false, so `handleCustomerRegistration()` — which carries its own
 *    `firstname/lastname/billing_address/billing_country/email` validator — never runs.
 *  - **A GUEST is pre-validated on five of the eight** by that method, so the three it does not
 *    name still crash: `billing_user_telephone`, `billing_state` and `billing_city` (the last two
 *    are commented out of both validators, so nothing refuses them anywhere).
 *
 * Both arms are driven. `billing_user_telephone` is the key used for the headline cases because it
 * is the one that crashes for BOTH principals and is the one `validateBillingInfo()` does refuse —
 * so the assertion can be on the shopper's own message rather than merely "not 500", which is a
 * stronger claim and the one that proves the validator was reached.
 *
 * `asAShopper()` rather than `actingAs($c, 'customers')`: the latter makes `customers` the DEFAULT
 * guard, which `getCurrentStore()` and `StoreScope`'s resolver both read, so a storefront test run
 * that way is tighter than production.
 */
final class BillingInfoKeyGuardTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 120.00;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(): array
    {
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'f020-decoy-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'f020-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Billing Guard Runner',
            'slug' => 'f020-runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE, 'product_stock' => 50, 'track_stock' => 1,
            'variant_product' => 0, 'stock_order_status' => 'not_allow',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function shopperIn(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Signed', 'last_name' => 'In',
            'email' => 'f020-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** A basket for a SIGNED-IN shopper: `carts` rows keyed on the customer. */
    private function basketFor(Customer $customer, Store $store, Product $product): void
    {
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::PRICE, 'store_id' => $store->id,
        ]);
    }

    /** A guest basket the application itself minted. */
    private function guestBasket(Store $store, Product $product): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);
        $this->assertSame(200, $add->status(), 'premise: the cart endpoint answered ' . $add->status());

        $cookie = $add->getCookie('cart')?->getValue();
        $this->assertIsString($cookie);

        return $cookie;
    }

    /** The full address block, minus whichever keys the case drops. */
    private function billing(string $email, array $without = []): array
    {
        $fields = [
            'firstname' => 'Guest', 'lastname' => 'Buyer',
            'email' => $email,
            'billing_user_telephone' => '0100000000',
            'billing_address' => '12 Souq Street', 'billing_country' => '1',
            'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
            'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
            'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
        ];

        foreach ($without as $key) {
            unset($fields[$key]);
        }

        return ['billing_info' => $fields];
    }

    private function orders(Store $store): int
    {
        return (int) DB::table('orders')->where('store_id', $store->id)->count();
    }

    // ──────────────────────────────────────────── the signed-in arm: all eight, no prior validator

    #[Test]
    public function test_a_signed_in_shopper_with_no_telephone_gets_the_validators_message_not_a_500(): void
    {
        [, $store, $product] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $this->basketFor($shopper, $store, $product);
        $before = $this->orders($store);

        $response = $this->asAShopper($shopper)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->billing($shopper->email, ['billing_user_telephone'])
        );

        $this->assertNotSame(500, $response->status(),
            'processBillingInfo() read $billing["billing_user_telephone"] with no `??`, two '
            . 'statements before validateBillingInfo() would have refused it — so an incomplete '
            . 'checkout form answered HTTP 500 instead of "Billing telephone not found."');
        $this->assertSame($before, $this->orders($store),
            'the incomplete form produced an order, which is the opposite failure');

        /*
         * AND THE REFUSAL IS THE VALIDATOR'S OWN, not merely "something refused". `assertNotSame(500)`
         * alone would pass if the request were turned away earlier for an unrelated reason — the
         * `302` of a missing row and the `302` of a gate are the same status and opposite facts,
         * which CLAUDE.md §1 records as a real false reading. The message proves control reached
         * `validateBillingInfo()`.
         */
        $response->assertSessionHas('error', 'Billing telephone not found.');
    }

    /**
     * EVERY ONE OF THE EIGHT, one at a time, on the arm that has no prior validator. A fix that
     * guarded only the key the headline case drops would pass that case and leave seven crashes.
     */
    #[Test]
    public function test_none_of_the_eight_keys_crashes_the_signed_in_checkout_when_absent(): void
    {
        $keys = [
            'firstname', 'lastname', 'email', 'billing_user_telephone',
            'billing_address', 'billing_country', 'billing_state', 'billing_city',
        ];

        $crashed = [];

        foreach ($keys as $key) {
            [, $store, $product] = $this->tenant();
            $shopper = $this->shopperIn($store);
            $this->basketFor($shopper, $store, $product);

            $response = $this->asAShopper($shopper)->post(
                '/' . $store->slug . '/process-order',
                ['payment_type' => 'cod'] + $this->billing($shopper->email, [$key])
            );

            if ($response->status() === 500) {
                $crashed[] = $key;
            }
        }

        $this->assertSame([], $crashed,
            'these billing keys are still dereferenced unguarded in processBillingInfo(), so a '
            . 'checkout form missing any one of them answers HTTP 500: ' . implode(', ', $crashed));
    }

    /** And `billing_info` missing ENTIRELY is a null dereference rather than a missing key. */
    #[Test]
    public function test_a_signed_in_checkout_with_no_billing_info_at_all_does_not_crash(): void
    {
        [, $store, $product] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $this->basketFor($shopper, $store, $product);
        $before = $this->orders($store);

        $response = $this->asAShopper($shopper)
            ->post('/' . $store->slug . '/process-order', ['payment_type' => 'cod']);

        $this->assertNotSame(500, $response->status(),
            '$billing is null when the key is absent, and null["firstname"] is the same '
            . 'ErrorException one level up');
        $this->assertSame($before, $this->orders($store));
    }

    // ───────────────────────────── the guest arm: the three its own validator does not name

    /**
     * A GUEST IS PRE-VALIDATED ON FIVE OF THE EIGHT, so only three can still crash — and that
     * asymmetry is asserted rather than assumed, because it is why the register's "before any
     * validator runs" is true of one arm and not the other.
     */
    #[Test]
    public function test_the_three_keys_a_guests_own_validator_does_not_name_do_not_crash(): void
    {
        $crashed = [];

        foreach (['billing_user_telephone', 'billing_state', 'billing_city'] as $key) {
            [, $store, $product] = $this->tenant();
            $cookie = $this->guestBasket($store, $product);

            $response = $this->withCookie('cart', $cookie)->post(
                '/' . $store->slug . '/process-order',
                ['payment_type' => 'cod']
                    + $this->billing('f020-guest-' . $this->uniqueFixtureRef() . '@example.test', [$key])
            );

            if ($response->status() === 500) {
                $crashed[] = $key;
            }
        }

        $this->assertSame([], $crashed,
            'a GUEST checkout missing one of the three keys handleCustomerRegistration() does not '
            . 'validate still answers HTTP 500: ' . implode(', ', $crashed));
    }

    // ───────────────────────────────────────────────────────────────────────────────── controls

    /**
     * A COMPLETE FORM STILL PLACES THE ORDER, and the address still lands. A fix that refused
     * every checkout, or that silently blanked the address it was copying, would pass every case
     * above.
     */
    #[Test]
    public function test_a_complete_signed_in_checkout_still_orders_and_keeps_its_address(): void
    {
        [, $store, $product] = $this->tenant();
        $shopper = $this->shopperIn($store);
        $this->basketFor($shopper, $store, $product);
        $before = $this->orders($store);

        $response = $this->asAShopper($shopper)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->billing($shopper->email)
        );

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($store),
            'a complete signed-in COD checkout stopped producing an order');

        $orderId = (int) DB::table('orders')->where('store_id', $store->id)
            ->orderByDesc('id')->value('id');
        $details = DB::table('order_billing_details')->where('order_id', $orderId)->first();

        $this->assertNotNull($details, 'the order carries no billing details at all');
        /* The COLUMNS are `first_name`/`last_name`/`telephone`/`delivery_address` — the request
           keys and the table's names differ, and reading the request's spelling off the row was an
           Undefined property, i.e. this control would have failed for its own reason. */
        $this->assertSame('Guest', (string) $details->first_name,
            'the posted first name was blanked on its way into the order, which is what a careless '
            . '`?? \'\'` would do');
        $this->assertSame('0100000000', (string) $details->telephone,
            'the posted telephone was blanked on its way into the order');
        $this->assertSame('12 Souq Street', (string) $details->delivery_address,
            'the posted address was blanked on its way into the order');
    }

    /** And a complete GUEST checkout still orders. */
    #[Test]
    public function test_a_complete_guest_checkout_still_orders(): void
    {
        [, $store, $product] = $this->tenant();
        $cookie = $this->guestBasket($store, $product);
        $before = $this->orders($store);

        $response = $this->withCookie('cart', $cookie)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod']
                + $this->billing('f020-ok-' . $this->uniqueFixtureRef() . '@example.test')
        );

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($store));
    }
}
