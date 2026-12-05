<?php

namespace Tests\Feature\Saas;

use App\Http\Middleware\LapsedSubscriptionSellingGuard;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderExchange;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SAAS-004`'s EXCHANGE LIMB -- AN EXISTING OBLIGATION IS NOT A NEW SALE.
 * ======================================================================
 *
 * The approved decision, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     SAAS-004  تقييد البيع الجديد بعد انتهاء فترة السماح.
 *               Restrict new selling after the grace period ends
 *
 * And the limb this file is about, from the owner's framing of the question in
 * `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`: a lapsed merchant must
 * not make a NEW COMMERCIAL SALE, but EXISTING CUSTOMER OBLIGATIONS must remain serviceable -- and
 * *"for an exchange involving a new payable amount, distinguish the existing customer obligation
 * from a genuinely new commercial sale."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE DISTINCTION IS ALREADY STRUCTURAL, AND NOTHING ASSERTED IT.
 *
 * `App\Services\OrderExchange` creates NO `orders` row -- owner ruling `J41` forbids reopening the
 * delivered order and the service's own docblock records that a second order row would be a second
 * sale in `GrossMerchandiseValue`, `Customer::total_spend()`, `OrderExport`, `ReportController` and
 * six more revenue readers. So an exchange is invisible to `LapsedSubscriptionSellingGuardTest`'s
 * order-writer census BY CONSTRUCTION: it writes no order, therefore it is no sale, therefore the
 * guard has nothing to gate.
 *
 * That is the right answer and it was reached by accident. Measured before this file existed:
 *
 *   - `POST order-exchange` (`routes/web.php`, `order.exchange`) carries
 *     `['auth', 'xss', 'setlocate', 'verified']` and `themelanguage`, and NOT
 *     `LapsedSubscriptionSellingGuard` -- so a lapsed merchant can serve the obligation today;
 *   - `LapsedSubscriptionSellingGuardTest::test_no_preserved_surface_carries_the_guard()` names six
 *     preserved URIs and this is not one of them, and its panel census filters on
 *     `GET order...`, which a POST route cannot match;
 *   - no test in the tree named both a lapsed subscription and the exchange door. Searched for
 *     `OrderExchange` across `tests/`: eight files, none of them under `tests/Feature/Saas`.
 *
 * So the behaviour the owner asked for was correct and undefended. A later sweep that wires the
 * selling guard onto every order-shaped route -- which is exactly how the three doors found on
 * 2026-12-04 were closed -- would silently take a serviceable customer obligation away, and every
 * existing test would stay green. This file is what fails instead.
 *
 * -------------------------------------------------------------------------------------------------
 * NO NEW RESTRICTION IS INVENTED HERE, which is a standing instruction on this work. Every case
 * asserts either an existing permission (the exchange is served) or an existing refusal (the
 * selling door is shut, the exchange door's own bounds hold). Nothing is gated that was not gated,
 * and the 14-day grace period of owner decision `J27` is read from config, never redefined.
 */
class LapsedMerchantCanStillServeAnExchangeTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');

        /* `XSS::handle()`'s updater gate would otherwise send a `super admin` to
           `LaravelUpdater::welcome` under `RefreshDatabase`. */
        $this->satisfyUpdaterGate();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    // =============================================================================================
    //  THE OBLIGATION IS STILL SERVICEABLE
    // =============================================================================================

    /**
     * A STORE WHOSE SUBSCRIPTION LAPSED PAST THE GRACE PERIOD CAN STILL HAVE AN EXCHANGE RECORDED
     * AGAINST A DELIVERED ORDER.
     *
     * THE ACTOR IS THE PLATFORM OPERATOR AND THAT IS DELIBERATE: this case varies the SUBSCRIPTION
     * and holds AUTHORISATION constant. Mixing the two would mean a red could come from either, and
     * the authorisation dimension of this door is already pinned by `J41OrderExchangeDoorTest` and
     * `Merchant\ExchangeControlRendersTest`. The case below then does the opposite -- the lapsed
     * merchant acting for themselves -- so both readings are covered rather than argued about.
     */
    #[Test]
    public function test_a_store_past_the_grace_period_can_still_have_an_exchange_recorded(): void
    {
        config(['saas.grace_period_days' => 7]);

        [$merchant, $store] = $this->lapsedTenant(30);

        $this->assertTrue(
            SubscriptionLifecycle::restrictsNewSellingForStore($store->fresh()),
            'premise: this store must really be past its grace period, or the case asserts nothing'
        );

        [$state, $row, $reason] = $this->recordAnExchange($store, $this->platformOperator());

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'SAAS-004: an existing customer obligation must remain serviceable after the grace '
                . 'period. Refused with: ' . $reason
        );
        $this->assertNotNull($row, 'and the exchange record must exist');
    }

    /**
     * AND THE LAPSED MERCHANT THEMSELVES CAN DO IT -- not only the platform operator.
     *
     * The merchant holds `Manage Order`, which is what `OrderPolicy::updateStatus()` requires, and
     * owns the store the order belongs to. `OrderPolicy::allow()` tests `isPlatformAdmin` FIRST
     * because Laratrust's `permissions_as_gates` is false and `isAbleTo()` alone refuses the
     * operator; this actor goes down the other branch, so the two cases really do exercise
     * different code.
     *
     * AND THE MERCHANT HAS TO BE SIGNED IN, WHICH IS NOT OBVIOUS FROM THE SIGNATURE. The policy's
     * tenant leg is `OrderPolicy::sameStore()`, and it reads `getCurrentStore()` -- the SESSION's
     * default `web` guard -- rather than the `$actor` it was handed. So passing the right user as
     * the policy argument is not enough: with nobody logged in, `getCurrentStore()` is empty,
     * `sameStore()` returns false and this case refuses with `not_authorised` against a merchant
     * who may in fact act. Measured while writing this file. It is also why a shopper surface in
     * this codebase must never call `getCurrentStore()`: for a shopper it is null, and for a
     * shopper who also holds a panel login it answers for THAT MERCHANT.
     */
    #[Test]
    public function test_the_lapsed_merchant_themselves_can_still_record_the_exchange(): void
    {
        config(['saas.grace_period_days' => 7]);

        [$merchant, $store] = $this->lapsedTenant(30);
        $this->grantPermission($merchant, 'Manage Order');

        $this->assertTrue(
            SubscriptionLifecycle::restrictsNewSellingForStore($store->fresh()),
            'premise: the store is past its grace period'
        );

        $merchant = $merchant->fresh();
        Auth::login($merchant);

        $this->assertSame(
            (int) $store->id,
            (int) getCurrentStore(),
            'premise: the policy\'s tenant leg reads the SESSION, so this merchant must be signed '
                . 'in on their own store or the refusal below says nothing about subscriptions'
        );

        [$state, , $reason] = $this->recordAnExchange($store, $merchant);

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'a merchant whose subscription lapsed must still be able to settle what they already '
                . 'owe a customer. Refused with: ' . $reason
        );
    }

    /**
     * THE SAME STORE IS SHUT AT A NEW-SALE DOOR, MEASURED ON THE SAME FIXTURE.
     *
     * This is the half that makes the two cases above a DISTINCTION rather than a hole. Without it,
     * "the exchange was recorded" is equally consistent with the selling restriction not working at
     * all.
     *
     * The guard is driven directly rather than through a route, for the reason
     * `LapsedSubscriptionSellingGuardTest::drive()` records: the checkout door sits behind
     * `ActiveTheme` and `themelanguage` and renders a theme view, so an HTTP status there says as
     * much about theme resolution as about this guard. A `$next` that records whether it ran is the
     * only instrument that distinguishes "refused" from "failed for another reason".
     */
    #[Test]
    public function test_the_same_lapsed_store_is_refused_at_a_new_sale_door(): void
    {
        config(['saas.grace_period_days' => 7]);

        [$merchant, $store] = $this->lapsedTenant(30);

        [$state, , $reason] = $this->recordAnExchange($store, $this->platformOperator());

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the obligation is serviceable on this very fixture. Refused with: ' . $reason
        );

        $reached = false;
        $response = (new LapsedSubscriptionSellingGuard())->handle(
            \Illuminate\Http\Request::create('/' . $store->slug . '/process-order', 'POST'),
            function () use (&$reached) {
                $reached = true;

                return response('reached the checkout handler');
            },
            $store->slug
        );

        $this->assertFalse(
            $reached,
            'SAAS-004: the same lapsed store must NOT be able to open a new sale. An exchange that '
                . 'is serviceable while new selling is also open proves nothing about the '
                . 'distinction the owner asked for'
        );
        $this->assertSame(302, $response->getStatusCode());
    }

    // =============================================================================================
    //  WHY IT IS NOT A NEW SALE
    // =============================================================================================

    /**
     * RECORDING AN EXCHANGE CREATES NO `orders` ROW -- stated as a product rule here, rather than
     * inferred from the absence of this service from an order-writer census.
     *
     * A second order row is what would make an exchange a second sale, and it is also what would
     * put this door inside `SAAS-004`'s restriction. The whole `orders` table is counted, not the
     * store's rows, so a row written against any store fails this.
     *
     * THE SNAPSHOT IS TAKEN AFTER THE FIXTURE ORDER EXISTS, AND THE FIRST DRAFT GOT THAT WRONG --
     * recorded because the failure read exactly like the product defect this case hunts for.
     * `recordAnExchange()` builds the delivered order it then exchanges against, so a count taken
     * before it rises by one from the FIXTURE and the case failed *"Failed asserting that 1 is
     * identical to 0"* against entirely correct behaviour. The arrangement is written out here
     * rather than borrowed, so that the only thing between the two counts is the `record()` call.
     */
    #[Test]
    public function test_recording_an_exchange_creates_no_new_order_row(): void
    {
        config(['saas.grace_period_days' => 7]);

        [$merchant, $store] = $this->lapsedTenant(30);

        $returned = $this->makeProductIn($store, 'CountedReturned', 200);
        $replacement = $this->makeProductIn($store, 'CountedReplacement', 130);
        $order = $this->deliveredReturnedOrder($store, $returned);

        $ordersBefore = (int) DB::table('orders')->count();

        $this->assertGreaterThan(
            0,
            $ordersBefore,
            'premise: the delivered order being exchanged against must already exist, or this '
                . 'case measures the fixture rather than the exchange'
        );

        [$state, , $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id, 'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130', 'units' => 1,
        ], $this->platformOperator());

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded. Refused with: ' . $reason
        );
        $this->assertSame(
            1,
            (int) DB::table('order_exchanges')->count(),
            'premise: exactly one exchange record was written'
        );

        $this->assertSame(
            $ordersBefore,
            (int) DB::table('orders')->count(),
            'an exchange that wrote an `orders` row would be a second SALE -- in '
                . 'GrossMerchandiseValue, Customer::total_spend(), OrderExport and ReportController '
                . '-- and would therefore belong inside SAAS-004\'s restriction rather than outside '
                . 'it. The whole distinction rests on this count not moving'
        );
    }

    /**
     * THE EXCHANGE DOOR IS NOT GATED BY THE SELLING GUARD, AND A SELLING DOOR IS -- both read from
     * the real router in one pass.
     *
     * The positive control is the point: *"no route carries this middleware"* is also what an empty
     * or mis-keyed middleware read looks like, and a route census keyed on one spelling of a path
     * has already reported thirteen undriven routes where there were zero in this repository. So
     * this case asserts the guard's PRESENCE somewhere before asserting its absence here.
     */
    #[Test]
    public function test_the_exchange_door_carries_no_selling_guard_while_a_selling_door_does(): void
    {
        $byUri = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $byUri[$method . ' ' . $route->uri()] = $route->gatherMiddleware();
            }
        }

        $gated = array_filter(
            $byUri,
            fn (array $middleware) => in_array(LapsedSubscriptionSellingGuard::class, $middleware, true)
        );

        $this->assertNotEmpty(
            $gated,
            'premise: the selling guard must be wired to at least one route, or the absence '
                . 'asserted below is a property of this read rather than of the exchange door'
        );

        $this->assertArrayHasKey(
            'POST order-exchange',
            $byUri,
            'premise: the exchange door must exist under the name this case reads'
        );

        $this->assertNotContains(
            LapsedSubscriptionSellingGuard::class,
            $byUri['POST order-exchange'],
            'SAAS-004 restricts new SELLING. An exchange settles an obligation the shopper is '
                . 'already owed against an order that was already paid and delivered, so gating it '
                . 'would take away the servicing the owner required be preserved. If a later sweep '
                . 'wires the guard onto every order-shaped route, this is the assertion that says '
                . 'what was lost'
        );
    }

    /**
     * THE DOOR CANNOT BE TURNED INTO A SALES CHANNEL, which is the other direction of the owner's
     * question and the reason "it is not gated" is safe.
     *
     * Three refusals, each one a bound that a new-sale door would not have: the line must have been
     * RETURNED, the order must have been DELIVERED, and one returned line may be exchanged ONCE.
     * Together they mean the door can only ever discharge an obligation that already exists.
     */
    #[Test]
    public function test_the_exchange_door_cannot_serve_an_unrelated_new_sale(): void
    {
        config(['saas.grace_period_days' => 7]);

        [$merchant, $store] = $this->lapsedTenant(30);
        $operator = $this->platformOperator();

        $returned = $this->makeProductIn($store, 'ObligationGoods', 200);
        $replacement = $this->makeProductIn($store, 'ReplacementGoods', 130);
        $neverOrdered = $this->makeProductIn($store, 'SomethingElseEntirely', 500);

        $delivered = $this->deliveredReturnedOrder($store, $returned);

        /* (1) A PRODUCT THAT IS NOT A RETURNED LINE OF THIS ORDER. This is the "sell me anything"
               attempt, and it is what separates an obligation door from a shop counter. */
        [$state, , ] = OrderExchange::record($delivered, [
            'product_id' => $neverOrdered->id, 'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130', 'units' => 1,
        ], $operator);

        $this->assertSame(
            OrderExchange::REFUSED_LINE_NOT_ON_ORDER,
            $state,
            'a product the customer never ordered cannot be exchanged, so the door cannot be used '
                . 'to move unrelated stock'
        );

        /* (2) AN ORDER THAT WAS NEVER DELIVERED. Nothing is owed yet, so there is no obligation to
               service and the door must not open. */
        $pending = $this->deliveredReturnedOrder($store, $returned, ['delivered_status' => 0]);

        [$state, , ] = OrderExchange::record($pending, [
            'product_id' => $returned->id, 'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130', 'units' => 1,
        ], $operator);

        $this->assertSame(
            OrderExchange::REFUSED_NOT_DELIVERED,
            $state,
            'an undelivered order carries no obligation to discharge'
        );

        /* (3) ONCE PER RETURNED LINE. A door that could be driven repeatedly against one return
               would hand out goods without limit, which is a sale by another name. */
        $first = OrderExchange::record($delivered, [
            'product_id' => $returned->id, 'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130', 'units' => 1,
        ], $operator);

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $first[0],
            'premise: the legitimate exchange must succeed, or the repeat below is not a repeat. '
                . 'Refused with: ' . $first[2]
        );

        [$state, , ] = OrderExchange::record($delivered, [
            'product_id' => $returned->id, 'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130', 'units' => 1,
        ], $operator);

        $this->assertSame(
            OrderExchange::REFUSED_ALREADY_EXCHANGED,
            $state,
            'one returned line may be exchanged once; a repeatable door would be a way of issuing '
                . 'goods without a sale being recorded anywhere'
        );

        $this->assertSame(
            1,
            (int) DB::table('order_exchanges')->count(),
            'and only the one legitimate exchange may have been written'
        );
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

    /** @return array{0: User, 1: Store} a tenant whose owner's subscription expired `$daysAgo` days ago */
    private function lapsedTenant(int $daysAgo): array
    {
        $plan = Plan::create([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 100, 'duration' => 'Month', 'max_stores' => 3, 'max_products' => 50,
            'max_users' => 3, 'storage_limit' => 100, 'themes' => 'stylique',
            'trial' => 0, 'trial_days' => 0,
        ]);

        [$merchant, $store] = $this->makeTenant();

        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    /**
     * The platform operator. `type` is a STRING COMPARISON in this application -- there is no
     * super-admin bypass and Laratrust's `permissions_as_gates` is false -- so the constant is used
     * rather than the literal, and `OrderPolicy::allow()` short-circuits on it before `isAbleTo()`,
     * which would otherwise refuse the operator outright.
     */
    private function platformOperator(): User
    {
        return $this->makeMerchant(['type' => \App\Policies\UserPolicy::PLATFORM_ADMIN]);
    }

    private function makeProductIn(Store $store, string $name, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $name, 'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
        $product->save();

        return $product;
    }

    /**
     * A delivered order of this store whose single line is flagged returned -- the only shape an
     * exchange can be recorded against. `return => 1` is what `Order::product_return()` stamps and
     * what `OrderExchange::returnedLine()` reads.
     *
     * @param array<string, mixed> $overrides
     */
    private function deliveredReturnedOrder(Store $store, Product $line, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . $this->uniqueFixtureRef(),
            'customer_id' => 1, 'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $line->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $line->name, 'return' => 1,
            ]]),
            'product_id' => (string) $line->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1,
        ], $overrides));
    }

    /**
     * One legitimate exchange on a fresh delivered order of this store.
     *
     * Through the ENGINE rather than an inserted row, so no case here can pass against a record the
     * service would refuse to write.
     *
     * @return array{0: string, 1: mixed, 2: string}
     */
    private function recordAnExchange(Store $store, User $actor): array
    {
        $returned = $this->makeProductIn($store, 'Returned' . $this->uniqueFixtureRef(), 200);
        $replacement = $this->makeProductIn($store, 'Replacement' . $this->uniqueFixtureRef(), 130);
        $order = $this->deliveredReturnedOrder($store, $returned);

        return OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '130',
            'units' => 1,
        ], $actor);
    }
}
