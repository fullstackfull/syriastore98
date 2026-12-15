<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J330` — THE COLLECTION CONTROL IS OFFERED ONLY TO A PRINCIPAL THE COLLECTION DOOR ADMITS.
 * =================================================================================================
 *
 * THE HIDDEN HALF OF `order-exchange-collection`'s CENSUS ROW.
 * `OrderActionPermissionCensusTest` requires both halves of every order route: that an
 * unauthorised principal is REFUSED at the door, and that the control is not OFFERED to them.
 * `J330ExchangeCollectionDoorTest` owns the first half. This file is the second, and it was
 * written because the second half was really missing: the request and withdraw forms in
 * `order/partials/exchange-record.blade.php` carried **no permission condition at all**.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO GATES ARE DIFFERENT ABILITIES, WHICH IS WHY THIS IS NOT THEATRE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The order detail screen is admitted by `OrderController::mayUseOrderScreen('Show Order')` (and,
 * over HTTP, by `OrderDocumentAccessGuard`, whose `PERMISSION` is the same name). The collection
 * door authorises `OrderPolicy::updateStatus`, which is **`Manage Order`**. So an order-desk staff
 * member who may read an order and may not change its commercial state was being handed a button
 * whose only possible answer is `AuthorizationException` — the same defect
 * `ExchangeControlRendersTest::test_staff_who_may_see_refunds_but_may_not_change_the_order_are_offered_no_exchange`
 * exists for at the exchange-RECORDING panel on the REFUND-DETAILS screen. That is a different
 * screen and a different control, which is the point: the lesson did not transfer, so the next
 * control on the next screen shipped without it.
 *
 * HIDING THE CONTROL DECIDES NOTHING. `OrderController::order_exchange_collection()` asks the same
 * gate again, so this is an affordance and never the check — which is the ordering CLAUDE.md asks
 * for, and the reason the door test and this file are both required rather than either being
 * sufficient.
 *
 * EVERY CASE CARRIES A SAME-FIXTURE POSITIVE CONTROL: the identical order, the identical exchange,
 * read by the owning merchant. Without it the absence of a button is satisfied by a fixture that
 * renders no exchange card at all, a 302, or the feature being absent — four facts a bare
 * `assertStringNotContainsString` cannot tell apart.
 */
class ExchangeCollectionControlVisibilityTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The markup hook on the form that asks the customer for the difference. */
    private const REQUEST_CONTROL = 'exchange-collection-request';

    /** And on the one that withdraws the ask. Both are gated; both are asserted. */
    private const WITHDRAW_CONTROL = 'exchange-collection-withdraw';

    /** The card itself, so an absent control is never satisfied by an absent card. */
    private const CARD = 'order-exchange-record';

    private User $merchant;
    private \App\Models\Store $store;
    private Order $order;
    private int $shopperId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        /* `XSS::handle()`'s updater gate would otherwise send a privileged principal to
           `LaravelUpdater::welcome` under `RefreshDatabase`, and every case below would
           photograph a 302 to /update instead of reaching the handler. */
        $this->satisfyUpdaterGate();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        foreach (['Show Order', 'Manage Order'] as $permission) {
            $this->grantPermission(User::withoutGlobalScopes()->find($this->merchant->id), $permission);
        }

        $this->merchant = User::withoutGlobalScopes()->find($this->merchant->id);

        /*
         * A REAL SHOPPER AND NOT A GUEST ORDER. `ExchangeDifferenceCollection::request()` refuses
         * `the_order_names_no_customer` for `customer_id = 0` -- correctly, since there is nobody
         * to ask -- so a guest fixture made the withdraw case unreachable and said so rather than
         * passing for the wrong reason. Inserted raw because `Customer` IS in
         * `config/tenancy.php`'s `scoped_models`.
         */
        $this->shopperId = (int) \Illuminate\Support\Facades\DB::table('customers')->insertGetId([
            'first_name' => 'Owing', 'last_name' => 'Shopper',
            'email' => 'owing-' . uniqid('', false) . '@example.test',
            'store_id' => $this->store->id,
            'password' => bcrypt('not-a-real-credential'), 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->order = $this->exchangeOwing();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    /**
     * THE PREMISE, STATED AS ITS OWN CASE: the owning merchant IS offered the ask.
     *
     * A separate case rather than only an inline control, because if this ever stops holding the
     * two refusals below become vacuous and nothing else in the suite would say so.
     */
    #[Test]
    public function test_the_owning_merchant_is_offered_the_ask(): void
    {
        $html = $this->screenAs($this->merchant);

        $this->assertStringContainsString(
            self::REQUEST_CONTROL,
            $html,
            'the merchant who may change the order must be offered the collection ask'
        );
    }

    /**
     * STAFF WHO MAY READ THE ORDER AND MAY NOT CHANGE IT ARE OFFERED NO ASK.
     *
     * `Show Order` is granted and `Manage Order` is withheld, and the gate is asserted to answer
     * false BEFORE the screen is read — otherwise a fixture that accidentally granted the ability
     * would make the assertion below pass for the wrong reason, which is the failure mode
     * `ExchangeControlRendersTest`'s own first draft hit.
     */
    #[Test]
    public function test_staff_who_may_read_the_order_but_not_change_it_are_offered_no_ask(): void
    {
        $staff = $this->makeStaff($this->merchant, ['current_store' => $this->store->id]);
        $this->grantPermission(User::withoutGlobalScopes()->find($staff->id), 'Show Order');
        $staff = User::withoutGlobalScopes()->find($staff->id);

        $this->assertTrue(
            $staff->isAbleTo('Show Order'),
            'premise: this principal must be able to open the order screen at all'
        );

        /*
         * THE ABILITY IS ASSERTED DIRECTLY, AND THE GATE READING IS TAKEN INSIDE A SESSION.
         *
         * The first draft of this premise was `Gate::forUser($staff)->allows('updateStatus', ...)`
         * with nobody logged in, and an independent review showed **it could not fail**:
         * `OrderPolicy::sameStore()` resolves the caller's store through `getCurrentStore()`, which
         * reads `auth()->user()` on the default guard -- and `Gate::forUser()` sets the GATE's user,
         * not `auth()`'s. With no session the store is null, `sameStore()` is false, and the gate
         * answers false whatever permissions the fixture granted. It would have passed with
         * `Manage Order` granted and with the policy's permission limb deleted: the exact
         * cannot-fail shape this file's docblock says it exists to avoid, arriving in the premise
         * written to avoid it.
         *
         * So the permission limb is asserted on its own (`isAbleTo`, which needs no session), and
         * the gate is then read with the principal really signed in -- which is the state the
         * screen renders in.
         */
        $this->assertFalse(
            $staff->isAbleTo('Manage Order'),
            'premise: and must NOT hold the ability the collection door authorises'
        );

        Auth::logout();
        Auth::login($staff);

        $this->assertFalse(
            Gate::allows('updateStatus', $this->order),
            'premise: and the door\'s own gate must refuse this principal in a real session'
        );

        Auth::logout();

        $staffHtml = $this->screenAs($staff);

        /* PREMISE: the card itself rendered for this reader. Without it the absence below is also
           satisfied by a screen that drew no exchange card at all, which is a different fact. */
        $this->assertStringContainsString(
            self::CARD,
            $staffHtml,
            'premise: the exchange card must render for this reader'
        );

        $this->assertStringNotContainsString(
            self::REQUEST_CONTROL,
            $staffHtml,
            'staff without `Manage Order` must not be offered a control the door answers 403 to'
        );

        /* THE POSITIVE CONTROL: the same order and the same exchange, read by the merchant. */
        $this->assertStringContainsString(
            self::REQUEST_CONTROL,
            $this->screenAs($this->merchant),
            'premise: the owning merchant must be offered it on this very fixture, or the '
                . 'refusal above proves nothing'
        );
    }

    /**
     * AND THE WITHDRAW CONTROL TOO, which is a second form on the same cell and was gated
     * separately. Driven after a real request has been recorded through the merchant door, because
     * the withdraw form renders only for a live `requested`/`accepted` row.
     */
    #[Test]
    public function test_staff_are_offered_no_withdrawal_of_a_live_request(): void
    {
        $exchangeId = (int) \Illuminate\Support\Facades\DB::table('order_exchanges')
            ->where('original_order_id', $this->order->id)
            ->value('id');

        $this->assertGreaterThan(0, $exchangeId, 'premise: the exchange row exists');

        Auth::logout();
        Auth::login($this->merchant);

        [$state] = app(\App\Services\ExchangeDifferenceCollection::class)
            ->request($this->order, $exchangeId, $this->merchant);

        $this->assertSame(
            \App\Services\ExchangeDifferenceCollection::REQUESTED,
            $state,
            'premise: a live request must exist, or the withdraw form renders for nobody'
        );

        $staff = $this->makeStaff($this->merchant, ['current_store' => $this->store->id]);
        $this->grantPermission(User::withoutGlobalScopes()->find($staff->id), 'Show Order');
        $staff = User::withoutGlobalScopes()->find($staff->id);

        $staffHtml = $this->screenAs($staff);

        /* PREMISE, and it is NOT covered by `test_staff_still_read_the_collection_state`: a live
           request exists here, so the cell renders its BADGE branch rather than the
           no-request sentence that case asserts. */
        $this->assertStringContainsString(
            self::CARD,
            $staffHtml,
            'premise: the exchange card must render for this reader'
        );
        $this->assertStringContainsString(
            __('Payment requested'),
            $staffHtml,
            'premise: and the live request\'s state must be on the staff screen, so the absent '
                . 'control below is the control and not the cell'
        );

        $this->assertStringNotContainsString(
            self::WITHDRAW_CONTROL,
            $staffHtml,
            'staff without `Manage Order` must not be offered the withdrawal either'
        );

        $this->assertStringContainsString(
            self::WITHDRAW_CONTROL,
            $this->screenAs($this->merchant),
            'premise: the owning merchant must be offered the withdrawal on this very fixture'
        );
    }

    /**
     * THE STATE ITSELF IS NOT HIDDEN, and that is a deliberate boundary rather than an oversight.
     * What is withheld is the ACTION; a principal who may read the order may still read what has
     * been asked of the customer. Asserted so that a later tightening of the gate cannot quietly
     * blank the cell and call it a permission fix.
     */
    #[Test]
    public function test_staff_still_read_the_collection_state(): void
    {
        $staff = $this->makeStaff($this->merchant, ['current_store' => $this->store->id]);
        $this->grantPermission(User::withoutGlobalScopes()->find($staff->id), 'Show Order');
        $staff = User::withoutGlobalScopes()->find($staff->id);

        $html = $this->screenAs($staff);

        $this->assertStringContainsString(
            __('No payment has been requested yet.'),
            $html,
            'the collection state is a read and stays readable'
        );
    }

    // ══════════════════════════════════════════════════════════════════════ FIXTURES

    private function screenAs(User $user): string
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($user->id));
        (new User())->flushCache();

        $response = $this->get('/order-view/' . Crypt::encrypt($this->order->id));

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'premise: the order detail screen must render -- every assertion is vacuous on a '
                . 'redirect. Landed: ' . $response->getStatusCode() . ' '
                . ($response->headers->get('Location') ?? '')
        );

        return (string) $response->getContent();
    }

    /**
     * A DELIVERED ORDER WHOSE RETURNED LINE WAS SWAPPED FOR A DEARER PRODUCT, so the recorded
     * exchange's direction is `collect_from_customer` — the only direction whose cell offers the
     * ask at all.
     */
    private function exchangeOwing(): Order
    {
        $returned = $this->makeExchangeProduct('Returned', 200);
        $replacement = $this->makeExchangeProduct('Replacement', 260);

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . strtoupper(uniqid('', false)),
            'order_date' => now(),
            'customer_id' => $this->shopperId,
            'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $returned->name, 'return' => 1,
            ]]),
            'product_id' => (string) $returned->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1,
            'store_id' => $this->store->id, 'delivery_date' => now(),
        ]);
        $order->save();

        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($this->merchant->id));

        [$state, , $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '260.00',
            'units' => 1,
        ], User::withoutGlobalScopes()->find($this->merchant->id));

        Auth::logout();

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded. Reason: ' . $reason
        );

        return $order;
    }

    private function makeExchangeProduct(string $label, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $label . uniqid('', false),
            'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id,
        ]);
        $product->save();

        return $product;
    }
}
