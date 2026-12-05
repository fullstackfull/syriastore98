<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\AccountProfileController;
use App\Http\Controllers\OrderController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ExchangeDifferenceCollection;
use App\Services\OrderExchange;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J330` — THE TWO DOORS OF THE COLLECTION RAIL, AND THE SHOPPER'S OWN SCREEN.
 * =================================================================================================
 *
 * `ExchangeDifferenceCollection` without production callers would be the **`F237` shape this
 * repository keeps re-finding** — a mechanism recorded as DONE whose callers never existed, so a
 * rail that read as working was inert for every real order. `J41OrderExchangeDoorTest` exists for
 * the same reason beside the same family, and this file is deliberately its twin.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLERS, NOT THE ROUTES, AND THAT IS NOT A SHORTCUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `CLAUDE.md`: *a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
 * test* — the middleware answers 403 and the handler is never reached, so the route returns 403
 * whether or not the handler checks anything. `PlanController::planDisable` ADMITTED a `Customer`
 * typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`). The authorisation on
 * the merchant door is `$this->authorize('updateStatus', $order)` **inside** the handler, so the
 * handler is what these cases call. The shopper's screen is driven through its real route, because
 * there the thing under test is what the SCREEN renders.
 *
 * **BOTH ANSWER SHAPES OF THE MERCHANT DOOR ARE DRIVEN.** It answers JSON to a JSON client and a
 * redirect to the HTML form the merchant's card posts, and `GatewayReference::available()`'s
 * docblock records what testing one branch costs: eleven tests drove `getJson()` while the HTML
 * branch was an unconditional HTTP 500 for every merchant who opened the page.
 */
class J330ExchangeCollectionDoorTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 31;
    private const STORE_B = 42;

    private const MERCHANT_A = 17;
    private const MERCHANT_B = 18;
    private const OPERATOR = 19;

    private const SHOPPER_A = 61;
    private const SHOPPER_B = 62;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    // ══════════════════════════════════════════════════════════════ THE MERCHANT'S DOOR

    /**
     * THE OWNING MERCHANT ASKS, AND IS TOLD WHAT WAS RECORDED — in both answer shapes.
     *
     * The JSON branch is asserted on its `state` rather than only on its status, because a 200
     * alone is satisfied by any success and the state is what a client branches on. The HTML branch
     * is asserted to be a redirect carrying a success flash, which is what the merchant's card
     * posts into.
     */
    #[Test]
    public function test_the_owning_merchant_asks_for_the_difference_in_both_answer_shapes(): void
    {
        $this->actAs(self::MERCHANT_A);
        $json = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $jsonAnswer = $this->merchantDoor($json['order'], ['action' => 'request', 'exchange_id' => $json['exchange']->id], true);

        $this->assertSame(200, $jsonAnswer->status());
        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $jsonAnswer->getData(true)['state']);

        /* THE HTML BRANCH, on a second exchange because one exchange takes one live request. */
        $html = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A, 'html');
        $htmlAnswer = $this->merchantDoor($html['order'], ['action' => 'request', 'exchange_id' => $html['exchange']->id], false);

        $this->assertSame(302, $htmlAnswer->getStatusCode());
        $this->assertSame(
            __('The customer has been asked to pay the difference.'),
            session('success'),
            'the HTML branch must carry a readable sentence, not a storage key'
        );

        $this->assertSame(
            2,
            DB::table(ExchangeDifferenceCollection::TABLE)->where('store_id', self::STORE_A)->count()
        );
    }

    /**
     * ANOTHER STORE'S MERCHANT IS REFUSED BY THE POLICY, AND THE REFUSAL IS KEYED ON ITS REASON.
     *
     * An `AuthorizationException` is a different FACT from a 404 or a 422: only the policy raises
     * it. Keying on a status would be satisfied by four other refusals, and the positive control is
     * the owning merchant succeeding on the same exchange.
     */
    #[Test]
    public function test_another_stores_merchant_is_refused_by_the_policy(): void
    {
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $this->actAs(self::MERCHANT_B);

        try {
            $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
            $this->fail('another store\'s merchant reached the collection door');
        } catch (AuthorizationException $refused) {
            $this->assertSame(0, DB::table(ExchangeDifferenceCollection::TABLE)->count());
        }

        /* THE POSITIVE CONTROL. */
        $this->actAs(self::MERCHANT_A);
        $allowed = $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);

        $this->assertSame(
            ExchangeDifferenceCollection::REQUESTED,
            $allowed->getData(true)['state'],
            'premise: the owning merchant must get through, or the refusal above proves nothing'
        );
    }

    /** AN UNRECOGNISED ACTION IS A REFUSAL AND NOT A GUESS, and it writes nothing. */
    #[Test]
    public function test_an_unrecognised_action_is_refused(): void
    {
        $this->actAs(self::MERCHANT_A);
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $answer = $this->merchantDoor($f['order'], ['action' => 'collect-it-somehow', 'exchange_id' => $f['exchange']->id], true);

        $this->assertSame(422, $answer->status());
        $this->assertSame('unknown_action', $answer->getData(true)['state']);
        $this->assertSame(0, DB::table(ExchangeDifferenceCollection::TABLE)->count());
    }

    /**
     * AN EXCHANGE ID FROM ANOTHER STORE IS REFUSED THOUGH THE ORDER IS THIS MERCHANT'S OWN.
     *
     * The caller is authorised for the order and supplies a FOREIGN exchange id, which is the only
     * combination that could slip past a door trusting either value alone — the shape `CLAUDE.md`
     * records four separate defects for.
     */
    #[Test]
    public function test_a_foreign_exchange_id_is_refused_at_the_door(): void
    {
        $mine = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);
        $foreign = $this->exchangeOwing(self::STORE_B, self::SHOPPER_B, 'fgn');

        $this->actAs(self::MERCHANT_A);

        $answer = $this->merchantDoor($mine['order'], ['action' => 'request', 'exchange_id' => $foreign['exchange']->id], true);

        $this->assertSame(422, $answer->status());
        $this->assertSame(
            ExchangeDifferenceCollection::REFUSED_EXCHANGE_NOT_ON_ORDER,
            $answer->getData(true)['state']
        );
        $this->assertSame(0, DB::table(ExchangeDifferenceCollection::TABLE)->count());
    }

    /** THE MERCHANT WITHDRAWS THROUGH THE SAME DOOR. */
    #[Test]
    public function test_the_merchant_withdraws_through_the_door(): void
    {
        $this->actAs(self::MERCHANT_A);
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $asked = $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $asked->getData(true)['state']);

        $requestId = (int) DB::table(ExchangeDifferenceCollection::TABLE)->value('id');

        $withdrawn = $this->merchantDoor($f['order'], ['action' => 'withdraw', 'request_id' => $requestId], true);

        $this->assertSame(200, $withdrawn->status());
        $this->assertSame(ExchangeDifferenceCollection::CANCELLED, $withdrawn->getData(true)['state']);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_CANCELLED,
            (string) DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('state')
        );
    }

    /** A MISSING ORDER IS A 404 AND NOT AN AUTHORISATION ANSWER. */
    #[Test]
    public function test_a_missing_order_is_a_404(): void
    {
        $this->actAs(self::MERCHANT_A);

        $request = Request::create('/order-exchange-collection', 'POST', [
            'id' => 99999, 'action' => 'request', 'exchange_id' => 1,
        ]);
        $request->headers->set('Accept', 'application/json');
        $request->setLaravelSession(app('session.store'));

        $answer = (new OrderController())->order_exchange_collection($request);

        $this->assertSame(404, $answer->status());
    }

    // ══════════════════════════════════════════════════════════════ THE SHOPPER'S DOOR

    /**
     * THE SHOPPER ACCEPTS THROUGH THEIR OWN DOOR, AND ANOTHER SHOPPER CANNOT.
     *
     * Three principals, which is the point: the customer who owes it, another customer of the same
     * store, and **a MERCHANT**. `app/Http/Middleware/CustomAuth.php` logs a Sanctum token's owner
     * into whichever guard matches the tokenable class, so a merchant's token reaches storefront
     * handlers while `auth('customers')` stays null — `CLAUDE.md`'s single most productive defect
     * pattern, thirty-one handlers across two sweeps. A case driving only a `Customer` proves
     * nothing about it.
     */
    #[Test]
    public function test_only_the_owing_shopper_can_accept_through_the_storefront_door(): void
    {
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        Auth::logout();

        $requestId = (int) DB::table(ExchangeDifferenceCollection::TABLE)->value('id');

        /* ANOTHER SHOPPER OF THE SAME STORE. */
        $this->shopperDoor(self::SHOPPER_B, 'store-a-j330d', ['action' => 'accept', 'request_id' => $requestId]);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_REQUESTED,
            (string) DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('state'),
            'another shopper must not be able to accept this obligation'
        );

        /* A MERCHANT PRINCIPAL IN THE `web` GUARD, which is what a merchant token produces. */
        $this->actAs(self::MERCHANT_A);
        $merchantAttempt = Request::create('/store-a-j330d/exchange-payment-response', 'POST', [
            'action' => 'accept', 'request_id' => $requestId,
        ]);
        $merchantAttempt->setLaravelSession(app('session.store'));

        try {
            (new AccountProfileController())->exchange_payment_response($merchantAttempt, 'store-a-j330d');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refused) {
            $this->assertSame(404, $refused->getStatusCode());
        }

        Auth::logout();

        $this->assertSame(
            ExchangeDifferenceCollection::STATE_REQUESTED,
            (string) DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('state'),
            'a merchant must not be able to accept their own customer\'s obligation'
        );

        /* AND THE ONE SHOPPER WHO MAY. */
        $accepted = $this->shopperDoor(self::SHOPPER_A, 'store-a-j330d', ['action' => 'accept', 'request_id' => $requestId]);

        $this->assertSame(302, $accepted->getStatusCode());
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_ACCEPTED,
            (string) DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('state')
        );

        /* AND ACCEPTING IS NOT PAYING. */
        $this->assertNull(
            DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('provider_reference')
        );
        $this->assertSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            (string) DB::table('order_exchanges')->where('id', $f['exchange']->id)->value('settlement_state')
        );
    }

    /** THE SHOPPER CAN REFUSE, AND THE EXCHANGE IS RELEASED FOR A FRESH QUOTE. */
    #[Test]
    public function test_the_shopper_can_decline_through_the_storefront_door(): void
    {
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        Auth::logout();

        $requestId = (int) DB::table(ExchangeDifferenceCollection::TABLE)->value('id');

        $this->shopperDoor(self::SHOPPER_A, 'store-a-j330d', ['action' => 'decline', 'request_id' => $requestId]);

        $row = DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->first();

        $this->assertSame(ExchangeDifferenceCollection::STATE_DECLINED, (string) $row->state);
        $this->assertNull($row->blocking_exchange_id);
        $this->assertSame(ExchangeDifferenceCollection::CLOSED_BY_CUSTOMER, (string) $row->closed_reason);
    }

    /** AN UNRECOGNISED ACTION ON THE SHOPPER'S DOOR CHANGES NOTHING. */
    #[Test]
    public function test_an_unrecognised_shopper_action_changes_nothing(): void
    {
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        Auth::logout();

        $requestId = (int) DB::table(ExchangeDifferenceCollection::TABLE)->value('id');

        $this->shopperDoor(self::SHOPPER_A, 'store-a-j330d', ['action' => 'pay-it-later', 'request_id' => $requestId]);

        $this->assertSame(
            ExchangeDifferenceCollection::STATE_REQUESTED,
            (string) DB::table(ExchangeDifferenceCollection::TABLE)->where('id', $requestId)->value('state')
        );
    }

    // ══════════════════════════════════════════════════════════ WHAT THE SHOPPER SEES

    /**
     * THE SHOPPER'S OWN SCREEN GIVES THEM A NEXT STEP, IN BOTH READING DIRECTIONS.
     *
     * *"Until the difference is genuinely settled, display an honest pending-payment state."* Before
     * this ruling the screen asserted **"You owe the difference."** with a figure and nothing after
     * it. The direction sentence is kept — it is true — and what is asserted here is that the
     * actionable state arrived beside it.
     *
     * The LOCALE is driven in both directions because every user-facing string on this platform has
     * to exist in `ar.json` as well as `en.json`, and a missing key renders the English text with
     * nothing anywhere saying so.
     */
    #[Test]
    public function test_the_shopper_screen_offers_the_payment_in_both_reading_directions(): void
    {
        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);
        $this->seedRefund($f['order'], self::STORE_A, (int) $f['returned']->id);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        Auth::logout();

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            $html = $this->returnsList(self::SHOPPER_A, 'store-a-j330d');

            $this->assertStringContainsString(
                __('The store has asked you to pay this difference.'),
                $html,
                'the shopper must be told there is a payment request, in ' . $locale
            );
            $this->assertStringContainsString(
                __('I will pay the difference'),
                $html,
                'and must have a control to accept it, in ' . $locale
            );
            $this->assertStringContainsString(
                'shopper-exchange-accept',
                $html,
                'premise: the acceptance form itself must be in the markup'
            );
        }
    }

    /**
     * ONCE ACCEPTED THE SCREEN SAYS "AWAITING YOUR PAYMENT" AND NEVER THAT IT IS SETTLED.
     *
     * English only, because the assertion that the word "Settled." is absent is a substring
     * assertion and the Arabic rendering would not contain it whatever happened — a case that
     * cannot fail is not a case. The same reasoning `ShopperSeesTheirExchangeTest` records for its
     * own single-locale case.
     */
    #[Test]
    public function test_an_accepted_difference_is_never_shown_to_the_shopper_as_settled(): void
    {
        app()->setLocale('en');

        $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A);
        $this->seedRefund($f['order'], self::STORE_A, (int) $f['returned']->id);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($f['order'], ['action' => 'request', 'exchange_id' => $f['exchange']->id], true);
        Auth::logout();

        $requestId = (int) DB::table(ExchangeDifferenceCollection::TABLE)->value('id');
        $this->shopperDoor(self::SHOPPER_A, 'store-a-j330d', ['action' => 'accept', 'request_id' => $requestId]);

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-j330d');

        $this->assertStringContainsString(
            'Awaiting your payment.',
            $html,
            'the honest pending-payment state the ruling asks for'
        );
        $this->assertStringContainsString('You owe the difference.', $html, 'premise: the exchange rendered');
        $this->assertStringNotContainsString(
            'Settled.',
            $html,
            'an accepted-but-unpaid difference must never be represented to the shopper as settled'
        );
        $this->assertStringNotContainsString(
            'You have paid the difference.',
            $html,
            'and must never be represented as paid'
        );
    }

    /**
     * ONE SHOPPER'S PAYMENT REQUEST IS NOT ON ANOTHER'S SCREEN.
     *
     * `P1-ORD-07` is the recorded defect where this very handler carried the store predicate and no
     * customer predicate, so one shopper read every other shopper's refunds. The positive control
     * is the other shopper seeing their OWN request in the same render, so an empty page cannot
     * satisfy the exclusion.
     */
    #[Test]
    public function test_one_shoppers_payment_request_is_not_on_another_shoppers_screen(): void
    {
        app()->setLocale('en');

        $ada = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A, 'ada');
        $this->seedRefund($ada['order'], self::STORE_A, (int) $ada['returned']->id);

        $bo = $this->exchangeOwing(self::STORE_A, self::SHOPPER_B, 'bo');
        $this->seedRefund($bo['order'], self::STORE_A, (int) $bo['returned']->id);

        $this->actAs(self::MERCHANT_A);
        $this->merchantDoor($ada['order'], ['action' => 'request', 'exchange_id' => $ada['exchange']->id], true);
        $this->merchantDoor($bo['order'], ['action' => 'request', 'exchange_id' => $bo['exchange']->id], true);
        Auth::logout();

        $html = $this->returnsList(self::SHOPPER_B, 'store-a-j330d');

        $this->assertStringContainsString(
            $bo['replacement']->name,
            $html,
            'premise: this shopper must see their own exchange, or the exclusion below proves nothing'
        );
        $this->assertStringNotContainsString(
            $ada['replacement']->name,
            $html,
            'one shopper must not see another shopper\'s exchange or its payment request'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════ FIXTURES

    /** @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse */
    private function merchantDoor(Order $order, array $payload, bool $asJson)
    {
        $request = Request::create('/order-exchange-collection', 'POST', $payload + ['id' => $order->id]);

        if ($asJson) {
            $request->headers->set('Accept', 'application/json');
        }

        $request->setLaravelSession(app('session.store'));

        $answer = (new OrderController())->order_exchange_collection($request);

        if (! $asJson) {
            /* The flash is written to the session the handler was handed, and `session()` reads the
               container's store -- which is the same object. Saving makes the read below see it. */
            $request->getSession()->save();
        }

        return $answer;
    }

    /**
     * The storefront door, driven with the shopper in the `customers` guard and the DEFAULT guard
     * left as `web` with nobody in it.
     *
     * `actingAs($customer, 'customers')` alone also makes `customers` the DEFAULT guard, which makes
     * `auth()->user()` the customer and `getCurrentStore()` answer for a customer id as if it were
     * a merchant's. In production a shopper has no `web` user, and that difference is exactly what
     * these handlers' store resolution depends on.
     */
    private function shopperDoor(int $customerId, string $slug, array $payload)
    {
        Auth::logout();
        Auth::guard('customers')->login(Customer::withoutGlobalScopes()->findOrFail($customerId));
        $this->app['auth']->shouldUse('web');

        $request = Request::create('/' . $slug . '/exchange-payment-response', 'POST', $payload);
        $request->setLaravelSession(app('session.store'));

        $answer = (new AccountProfileController())->exchange_payment_response($request, $slug);

        Auth::guard('customers')->logout();

        return $answer;
    }

    private function returnsList(int $customerId, string $slug): string
    {
        $shopper = Customer::withoutGlobalScopes()->findOrFail($customerId);

        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $response = $this->get('/' . $slug . '/order-return-list');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the shopper returns list must render. Landed: ' . $response->getStatusCode()
                . ' ' . ($response->headers->get('Location') ?? '')
        );

        $html = (string) $response->json('html');

        $this->assertNotSame('', $html, 'premise: the section view must have rendered');

        return $html;
    }

    /**
     * One exchange whose replacement costs MORE than the credit, written through the engine.
     *
     * @return array{order: Order, exchange: object, returned: Product, replacement: Product}
     */
    private function exchangeOwing(int $storeId, int $customerId, string $tag = 'owing'): array
    {
        $returned = $this->product($storeId, 'Returned' . $tag . uniqid('', false), 200);
        $replacement = $this->product($storeId, 'Replacement' . $tag . uniqid('', false), 260);
        $order = $this->deliveredReturnedOrder($returned, $customerId, $storeId);

        $operator = User::withoutGlobalScopes()->findOrFail(self::OPERATOR);

        $before = Auth::user();
        Auth::login($operator);

        [$state, $exchange, $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '260.00',
            'units' => 1,
        ], $operator);

        Auth::logout();

        if ($before !== null) {
            Auth::login($before);
        }

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded. Reason: ' . $reason
        );

        return [
            'order' => $order,
            'exchange' => $exchange,
            'returned' => $returned,
            'replacement' => $replacement,
        ];
    }

    private function actAs(int $userId): void
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($userId));
        (new User())->flushCache();
    }

    private function product(int $storeId, string $name, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $name, 'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => self::OPERATOR,
        ]);
        $product->save();

        return $product;
    }

    private function deliveredReturnedOrder(Product $product, int $customerId, int $storeId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . strtoupper(uniqid('', false)), 'order_date' => now(),
            'customer_id' => $customerId, 'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $product->name, 'return' => 1,
            ]]),
            'product_id' => (string) $product->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => $storeId,
            'delivery_date' => now(),
        ]);
        $order->save();

        return $order;
    }

    private function seedRefund(Order $order, int $storeId, int $productId): void
    {
        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'store_id' => $storeId,
            'refund_status' => 'Processing', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'did not fit',
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'return_price' => 200, 'quantity' => 1],
            ]),
            'product_refund_price' => 200,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Two merchants, one operator, two shoppers, two stores, and the shared global `admin` role
     * that really carries `Manage Order` — `J41OrderExchangeDoorTest::seedPrincipals()`'s own
     * argument, so the cross-store refusal above is the OWNERSHIP limb and not the permission limb.
     */
    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-j330d@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b-j330d@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-j330d@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        foreach ([self::STORE_A => 'store-a-j330d', self::STORE_B => 'store-b-j330d'] as $id => $slug) {
            DB::table('stores')->insert([
                'id' => $id, 'name' => 'Store ' . $id, 'email' => $slug . '@example.test',
                'theme_id' => '1', 'slug' => $slug,
                'created_by' => $id === self::STORE_A ? self::MERCHANT_A : self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            self::SHOPPER_A => ['Ada', self::STORE_A],
            self::SHOPPER_B => ['Bo', self::STORE_A],
        ] as $id => [$name, $storeId]) {
            DB::table('customers')->insert([
                'id' => $id, 'first_name' => $name, 'last_name' => 'Buyer',
                'email' => strtolower($name) . '-j330d@example.test', 'store_id' => $storeId,
                'password' => bcrypt('not-a-real-credential'), 'status' => 1,
                'billable_id' => self::OPERATOR, 'billable_type' => User::class,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
