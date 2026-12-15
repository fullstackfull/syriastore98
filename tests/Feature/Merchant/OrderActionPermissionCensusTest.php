<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P2-04-10 / WS E7 — every order action is HIDDEN and REFUSED. Hiding alone is not the requirement.
 * =================================================================================================
 *
 * The ledger's own note on this row is why it exists: the enforcement is *already* in the code, via
 * `OrderPolicy` and `OrderController::mayUseOrderScreen()` — and **no test asserted it**. An
 * unasserted control is one refactor away from being an absent one, and this file is the assertion.
 *
 * THE CENSUS IS EXHAUSTIVE, which is the only version of this test worth having. A list of the
 * actions someone remembered is how `order_grid_view` ended up gated on the wrong permission for
 * two years. `ACTIONS` below is built from `routes/web.php`, and
 * `test_the_census_covers_every_order_route` fails when a route is added to the application and not
 * to this list — so a new order action cannot land ungated and unnoticed.
 *
 * WHAT THE CENSUS FOUND — three defects, and the two worst were not the one it was looking for.
 *
 * 1. `order_grid_view`, a view whose only content is ORDERS, was gated on
 *    `isAbleTo('Manage Products')`. A staff member holding `Manage Products` and no order
 *    permission saw every order in the store — while being REFUSED the order list itself, so the
 *    same principal could not open the list and could open a grid of the same rows. A staff member
 *    holding `Manage Order` was refused the Grid View button that `order/index.blade.php:18`
 *    renders for them. And `isAbleTo()` alone refuses the platform operator. Intra-tenant: the
 *    store predicate is real, so what breaks is privilege separation inside one store.
 *
 * 2. `create()` had NO gate at all, and the gate being ABSENT rather than mis-named is the point:
 *    a staff user with no role and no permission whatsoever got 200. The form it renders lists
 *    every active customer with their EMAIL ADDRESS and every product with its PRICE.
 *
 * 3. `store()` — the same, on a WRITE. It inserts an order carrying `final_price` and
 *    `payment_status`. Measured on the database: 0 rows to 1, driven by a principal with no role.
 *
 * All three survived an independent attempt to refute them: four reviewers, 0 of 4 refuted, two
 * reproducing the write in isolated checkouts. The corrections they returned made the claims worse
 * rather than weaker, and are folded in above.
 *
 * TWO HALVES, BOTH ASSERTED, because the acceptance says so explicitly:
 *
 *   * REFUSED — the handler denies an unpermitted principal, and does not merely render less.
 *   * HIDDEN — the surface that links to it does not offer it. On this screen that follows from
 *     the first: every link lives inside `order.index`, which itself requires `Manage Order`, so
 *     once each action agrees with `index()` about the permission the link cannot be offered to
 *     someone the action would refuse. `test_the_grid_link_is_only_offered_to_someone_who_may_open_it`
 *     is that chain, driven rather than argued.
 */
class OrderActionPermissionCensusTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Every order action a merchant can reach, with the permission that opens it.
     *
     * `method`, `uri` (with `{id}` substituted), `permission`, and `wrong` — a permission that
     * must NOT open it, which is what catches a gate wired to the wrong name rather than to no
     * name at all.
     */
    private const ACTIONS = [
        // method, uri, required permission, a permission that must NOT open it, id encoding.
        //
        // THE ENCODING IS NOT A DETAIL. `order_view` calls `Crypt::decrypt($id)` while
        // `order_preview` calls `filter_var($id, FILTER_VALIDATE_INT)` and 404s on anything else
        // -- BEFORE its permission check runs. The first draft of this census passed a Crypt
        // string to both, so every `order-preview` case 404'd for every principal and asserted
        // NOTHING: refused, served and operator-locked-out all looked identical. Caught by
        // probing the statuses rather than by the suite going red, which is exactly how the other
        // false readings in this phase were caught.
        ['get',  'order',                  'Manage Order',  'Manage Products',         'none'],
        ['get',  'order-grid',             'Manage Order',  'Manage Products',         'none'],
        // P2-04-7. The board is a READ of the same orders behind the same permission; every
        // status control on it posts to `order.status.change`, which this census already covers
        // through the detail page, so the board adds a surface and not a writer.
        ['get',  'order-kanban',           'Manage Order',  'Manage Products',         'none'],
        ['get',  'order/export',           'Manage Order',  'Manage Products',         'none'],
        ['get',  'order-view/{id}',        'Show Order',    'Manage Products',         'crypt'],
        ['get',  'order-preview/{id}',     'Show Order',    'Manage Products',         'raw'],
        // Manual order entry. A write-intent form, so it takes `index()`'s own permission rather
        // than the read-only `Show Order`.
        ['get',  'order/create',           'Manage Order',  'Manage Product Category', 'none'],
    ];

    private User $merchant;
    private Store $store;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->merchant = User::find($this->merchant->id);

        $this->order = $this->makeOrder($this->store);
    }

    private function uriFor(string $uri, string $encoding): string
    {
        $id = match ($encoding) {
            'crypt' => \Illuminate\Support\Facades\Crypt::encrypt($this->order->id),
            'raw' => (string) $this->order->id,
            default => '',
        };

        return str_replace('{id}', $id, $uri);
    }

    /**
     * PREMISE FOR EVERY CASE BELOW: each censused URI must reach its handler's PERMISSION check
     * for a permitted principal, rather than 404ing on a malformed id first. Without this the
     * refuse/serve/operator cases can all pass while measuring nothing -- which is what the first
     * draft did for both `{id}` rows.
     */
    public function test_every_censused_uri_reaches_its_handler(): void
    {
        foreach (self::ACTIONS as [$method, $uri, $permission, , $encoding]) {
            $staff = $this->staffWith($permission);

            $status = $this->actingAs($staff)->{$method}($this->uriFor($uri, $encoding))->getStatusCode();

            $this->assertNotSame(404, $status,
                strtoupper($method) . ' ' . $uri . ' answered 404 for a holder of `' . $permission
                . '`, so every permission case on this row is vacuous -- check the id encoding '
                . 'against what the handler actually parses');
        }
    }

    private function staffWith(?string $permission): User
    {
        $staff = $this->makeStaff($this->merchant);
        $staff->current_store = $this->store->id;
        $staff->save();

        if ($permission !== null) {
            $this->grantPermission(User::find($staff->id), $permission);
        }

        return User::find($staff->id);
    }

    /** PREMISE: the census names routes that really exist. Otherwise every case below is vacuous. */
    public function test_every_censused_route_exists(): void
    {
        foreach (self::ACTIONS as [$method, $uri, , , $encoding]) {
            $this->assertTrue(
                collect(\Illuminate\Support\Facades\Route::getRoutes())
                    ->contains(fn ($r) => $r->uri() === $uri && in_array(strtoupper($method), $r->methods(), true)),
                strtoupper($method) . ' ' . $uri . ' is censused and does not exist'
            );
        }
    }

    /** REFUSED: a staff member with no order permission is denied every one of them. */
    public function test_every_order_action_refuses_a_principal_without_its_permission(): void
    {
        $staff = $this->staffWith('Manage Product Category');

        foreach (self::ACTIONS as [$method, $uri, $permission, , $encoding]) {
            $response = $this->actingAs($staff)->{$method}($this->uriFor($uri, $encoding));

            $this->assertTrue(
                in_array($response->getStatusCode(), [302, 403], true),
                strtoupper($method) . ' ' . $uri . ' served a principal who does not hold `'
                . $permission . '` (status ' . $response->getStatusCode() . ')'
            );
        }
    }

    /**
     * AND NOT BY THE WRONG PERMISSION, which is what found the real defect: a gate wired to a name
     * from another domain refuses nobody who happens to hold that name.
     */
    public function test_no_order_action_is_opened_by_an_unrelated_permission(): void
    {
        foreach (self::ACTIONS as [$method, $uri, $permission, $wrong, $encoding]) {
            $staff = $this->staffWith($wrong);

            $response = $this->actingAs($staff)->{$method}($this->uriFor($uri, $encoding));

            $this->assertTrue(
                in_array($response->getStatusCode(), [302, 403], true),
                strtoupper($method) . ' ' . $uri . ' was opened by `' . $wrong . '`, which is not '
                . 'an order permission -- it should require `' . $permission . '` '
                . '(status ' . $response->getStatusCode() . ')'
            );
        }
    }

    /** THE COUNTERPART: a principal who holds the permission is served. */
    public function test_every_order_action_serves_a_principal_who_holds_its_permission(): void
    {
        foreach (self::ACTIONS as [$method, $uri, $permission, , $encoding]) {
            $staff = $this->staffWith($permission);

            $response = $this->actingAs($staff)->{$method}($this->uriFor($uri, $encoding));

            $this->assertNotSame(403, $response->getStatusCode(),
                strtoupper($method) . ' ' . $uri . ' refused a principal holding `' . $permission . '`');

            if ($response->getStatusCode() === 302) {
                $this->assertStringNotContainsString('Permission denied',
                    (string) session('error'),
                    strtoupper($method) . ' ' . $uri . ' redirected a holder of `' . $permission
                    . '` with a permission error');
            }
        }
    }

    /**
     * THE PLATFORM OPERATOR, because `isAbleTo()` REFUSES them. A gate written as a bare
     * `isAbleTo()` locks the operator out of their own platform, and this codebase records that
     * rule in three places. `order_grid_view` was exactly that shape.
     */
    public function test_no_order_action_locks_out_the_platform_operator(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();
        $operator = User::find($operator->id);

        foreach (self::ACTIONS as [$method, $uri, , , $encoding]) {
            $response = $this->actingAs($operator)->{$method}($this->uriFor($uri, $encoding));

            $this->assertNotSame(403, $response->getStatusCode(),
                strtoupper($method) . ' ' . $uri . ' refused the platform operator');

            if ($response->getStatusCode() === 302) {
                $this->assertStringNotContainsString('Permission denied', (string) session('error'),
                    strtoupper($method) . ' ' . $uri . ' locked out the platform operator -- a bare '
                    . 'isAbleTo() without the operator-first check');
            }
        }
    }

    /**
     * HIDDEN, and it is a CHAIN rather than a separate gate: every order action is linked from
     * `order.index`, which itself requires `Manage Order`. So an action that agrees with `index()`
     * cannot be offered to someone it would refuse. Driven rather than argued.
     */
    public function test_the_grid_link_is_only_offered_to_someone_who_may_open_it(): void
    {
        $withOrders = $this->staffWith('Manage Order');

        $index = $this->actingAs($withOrders)->get('order');

        $this->assertSame(200, $index->getStatusCode(),
            'premise: a holder of Manage Order reaches the order list');
        $this->assertStringContainsString('order-grid', (string) $index->getContent(),
            'the Grid View link is not offered to someone who may use it');

        // And the same principal may actually open it -- the half that was broken.
        $this->assertNotSame(403,
            $this->actingAs($withOrders)->get('order-grid')->getStatusCode());

        // While a principal who cannot reach the list is never shown the link at all.
        $withoutOrders = $this->staffWith('Manage Product Category');

        $refusedIndex = $this->actingAs($withoutOrders)->get('order');

        $this->assertNotSame(200, $refusedIndex->getStatusCode(),
            'a principal without the order permission reached the order list');
    }

    // ---------------------------------------------------------------------------------------
    //  THE WRITE. Measured on the DATABASE, not on a status code.
    // ---------------------------------------------------------------------------------------

    /**
     * MANUAL ORDER ENTRY HAD NO PERMISSION GATE, and this is the worst of the three defects this
     * census found: `OrderController::store()` validates its input, opens a transaction and
     * INSERTS AN ORDER, with nothing asking whether the principal may.
     *
     * DEMONSTRATED RATHER THAN INFERRED: driven with a staff member holding only
     * `Manage Product Category`, the orders table went from 0 rows to 1. A status code would not
     * have shown it — the handler redirects either way, so `assertStatus` could not tell an
     * accepted write from a rejected one. The row count can.
     */
    public function test_an_order_write_is_refused_and_does_not_land(): void
    {
        $staff = $this->staffWith('Manage Product Category');

        $before = Order::withoutGlobalScopes()->count();

        $this->actingAs($staff)->post('order', $this->validOrderPayload());

        $this->assertSame($before, Order::withoutGlobalScopes()->count(),
            'a principal with no order permission CREATED an order. Counted through '
            . 'withoutGlobalScopes() because Order is not in config/tenancy.php\'s scoped_models, '
            . 'so a plain count() would answer against whichever tenant happens to be resolved.');
    }

    /** THE COUNTERPART: a principal who may create orders still can. */
    public function test_a_permitted_principal_can_still_create_an_order(): void
    {
        $staff = $this->staffWith('Manage Order');

        $before = Order::withoutGlobalScopes()->count();

        $this->actingAs($staff)->post('order', $this->validOrderPayload());

        $this->assertSame($before + 1, Order::withoutGlobalScopes()->count(),
            'the gate refused a principal who holds Manage Order, which breaks manual order entry');
    }

    /** And the platform operator, who holds no merchant role at all. */
    public function test_the_operator_can_still_create_an_order(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();

        $before = Order::withoutGlobalScopes()->count();

        $this->actingAs(User::find($operator->id))->post('order', $this->validOrderPayload());

        $this->assertSame($before + 1, Order::withoutGlobalScopes()->count(),
            'the platform operator was locked out of manual order entry -- a bare isAbleTo()');
    }

    /** @return array<string, mixed> */
    private function validOrderPayload(): array
    {
        $product = \App\Models\Product::forceCreate([
            'name' => 'census', 'slug' => 'census-' . uniqid(),
            'price' => 10, 'sale_price' => 10, 'cost_price' => 4,
            'product_stock' => 9, 'track_stock' => 1, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);

        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Census', 'last_name' => 'Buyer',
            'email' => 'census' . uniqid() . '@example.test',
            'password' => bcrypt('x'), 'store_id' => $this->store->id,
        ]);

        return [
            'customer_id' => $customer->id,
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 10]],
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'final_price' => 10,
            'first_name' => 'Census', 'last_name' => 'Buyer',
            'email' => 'census@example.test', 'telephone' => '1',
            'address' => 'x', 'city' => 'y', 'state' => 'z', 'country' => 'q',
        ];
    }

    /**
     * THE RATCHET. A new order route must be censused, or this fails. Without it the file is a
     * snapshot of what someone remembered rather than a statement about the application.
     */
    public function test_the_census_covers_every_order_route(): void
    {
        $censused = array_map(fn ($a) => strtoupper($a[0]) . ' ' . $a[1], self::ACTIONS);

        // The write is censused by its own three tests above rather than by the ACTIONS table,
        // because a status code cannot tell an accepted write from a rejected one here -- the
        // handler redirects either way -- so those tests count rows instead.
        $censused[] = 'POST order';

        /*
         * `ORD-008`'s FULFILMENT-STAGE WRITER, declared 2026-11-30 — and the integration is what
         * found it. Its workstream ran Commerce, Security, Tenancy, Ui, Contract, Governance and
         * ApiContract and never ran `tests/Feature/Merchant`, so this ratchet fired for the first
         * time on the consolidated gates against the integrated candidate. That is the ratchet
         * doing precisely its job: *"a new order route must be censused, or this fails."*
         *
         * CENSUSED HERE RATHER THAN IN THE `ACTIONS` TABLE because that table is for GET reads and
         * keys each row on an id ENCODING; this is a POST writer with four refusal rules, and a
         * status code cannot tell its refusals apart — the same reason `POST order` is listed
         * above rather than tabulated.
         *
         * BOTH HALVES ARE ASSERTED, and I checked the two files rather than taking the branch's
         * word for it:
         *   REFUSED — `Ord008FulfilmentStageDoorTest::test_a_staff_member_holding_no_permission_is_refused`,
         *     with `::test_another_stores_merchant_is_refused_by_the_policy_and_writes_nothing`
         *     for the cross-tenant arm and `::test_the_platform_operator_is_admitted` for the
         *     operator ordering this codebase gets wrong in the other direction. Seventeen cases,
         *     each keyed on the refusal SENTENCE rather than the status, because a 422 from a
         *     sequence rule and a 422 from a settled order are the same code and opposite facts.
         *   HIDDEN — `Ord008FulfilmentStageScreenTest::test_a_merchant_who_may_not_change_the_order_is_shown_the_stage_and_no_control`,
         *     plus `::test_a_settled_order_draws_the_card_with_no_controls`. The card is readable
         *     without `Manage Order`; the controls are not, and the controls come only from
         *     `FulfilmentStage::targetsFrom()`, so the screen cannot offer what the door refuses.
         *
         * It invents no permission: the door is `OrderPolicy::updateStatus`, which four sibling
         * web order doors already share. A new permission name would be a row no role holds.
         */
        $censused[] = 'POST order-fulfilment-stage';

        /*
         * `RET-003`/`RET-004`'s EXCHANGE WRITER, declared 2026-12-02 under the owner's `J41`.
         *
         * CENSUSED HERE RATHER THAN IN THE `ACTIONS` TABLE for the same two reasons as its two
         * neighbours above: that table is for GET reads and keys each row on an id ENCODING, and
         * this is a POST writer whose refusals a status code cannot tell apart -- it answers 422
         * for twelve named states and 403 for exactly one, the authorisation refusal.
         *
         * BOTH HALVES ARE ASSERTED:
         *   REFUSED -- `J41OrderExchangeDoorTest::test_another_stores_merchant_is_refused_by_the_policy`
         *     catches `AuthorizationException` SPECIFICALLY, which `$this->authorize()` raises and
         *     nothing else in the handler does, with a premise asserting the other merchant HOLDS
         *     `Manage Order` so the refusal is the ownership limb and not the permission limb;
         *     `::test_the_platform_operator_is_admitted` drives the operator ordering this codebase
         *     gets wrong in the other direction; `::test_a_missing_order_is_not_found_rather_than_forbidden`
         *     keeps the 404 and the 403 from collapsing into one status with opposite meanings; and
         *     `::test_each_refusal_names_its_state_and_carries_a_worded_message` keys each 422 on
         *     the STATE rather than the code. The service asks the same gate AGAIN
         *     (`J41OrderExchangeTest::test_a_stranger_cannot_record_an_exchange_and_the_operator_can`),
         *     because it is a public static method the whole application can reach.
         *   HIDDEN -- **the control landed on 2026-12-05 and this half is no longer vacuous.**
         *     Until then `GAP-1003` was open: the operation had a door and no merchant control,
         *     so there was no screen to hide and that was recorded rather than implied. The
         *     replacement-product picker and quoted-price field now exist on the refund-details
         *     screen, and the screen test this comment asked for is
         *     `Tests\Feature\Merchant\ExchangeControlRendersTest` -- which drives the picker's
         *     store scoping, its exclusion of variant products, and a staff member without
         *     `Manage Order` seeing no control, each with a same-fixture positive control.
         *     NOTE FOR THE NEXT READER: this paragraph was false for as long as it took somebody
         *     to notice, because it is prose in a census and prose goes stale silently. It was
         *     found by an independent review of the slice that closed it, not by anything red.
         *
         * It invents no permission: the door is `OrderPolicy::updateStatus`, which five sibling web
         * order doors now share. A new permission name would be a row no role holds, which the
         * tenancy skill records as a permanent 403.
         */
        $censused[] = 'POST order-exchange';

        /*
         * `J330`'s EXCHANGE-DIFFERENCE COLLECTION RAIL, declared 2026-12-05.
         *
         * CENSUSED HERE RATHER THAN IN THE `ACTIONS` TABLE for the same reason as its three
         * neighbours above: that table is for GET reads keyed on an id ENCODING, and this is a POST
         * writer whose refusals a status code cannot tell apart -- it answers 404 for a missing
         * order, 422 for an unrecognised action and for an exchange that is not on the order, and
         * `AuthorizationException` for exactly one thing, the authorisation refusal.
         *
         * BOTH HALVES ARE ASSERTED:
         *   REFUSED -- `J330ExchangeCollectionDoorTest::test_another_stores_merchant_is_refused_by_the_policy`
         *     catches `AuthorizationException` SPECIFICALLY, which `$this->authorize()` raises and
         *     nothing else in this handler does, with a premise granting the other merchant
         *     `Manage Order` through the shared global `admin` role so the refusal is the OWNERSHIP
         *     limb and not the permission limb, and a positive control in which the owning merchant
         *     gets through on the same exchange; `::test_a_foreign_exchange_id_is_refused_at_the_door`
         *     keeps a cross-store exchange id from being accepted by an admitted merchant;
         *     `::test_a_missing_order_is_a_404` keeps the 404 and the authorisation answer from
         *     collapsing into one status with opposite meanings; and
         *     `::test_an_unrecognised_action_is_refused` covers the safe-set default. The shopper's
         *     half of the rail has its own three-principal case
         *     (`::test_only_the_owing_shopper_can_accept_through_the_storefront_door`), which drives
         *     a MERCHANT token as well as a second shopper, because `custom.auth` logs a merchant
         *     into the `web` guard while `auth('customers')` stays null.
         *   HIDDEN -- `Tests\Feature\Merchant\ExchangeCollectionControlVisibilityTest`, written
         *     2026-12-05 **because this half was really missing**: the request and withdraw forms
         *     in `order/partials/exchange-record.blade.php` carried no permission condition at all,
         *     so order-desk staff holding `Show Order` and not `Manage Order` were offered a button
         *     whose only possible answer was a 403. The screen's gate and the door's gate are
         *     different abilities, which is exactly the divergence
         *     `ExchangeControlRendersTest::test_staff_who_may_see_refunds_but_may_not_change_the_order_are_offered_no_exchange`
         *     records for the card above it. Both forms are now gated on
         *     `$ssExchangeMayCollect` -- `Gate::allows('updateStatus', $order)`, the door's own
         *     ability -- and the test asserts the refusal, a same-fixture positive control for the
         *     owning merchant, and that the collection STATE stays readable, because what is
         *     withheld is the action and not the record.
         *
         * It invents no permission: the door is `OrderPolicy::updateStatus`, shared with six
         * sibling web order doors. A new permission name would be a row no role holds, which the
         * tenancy skill records as a permanent 403.
         */
        $censused[] = 'POST order-exchange-collection';

        // Routes whose guard is elsewhere, each with the reason. Not a list of exceptions to the
        // requirement -- a list of where the requirement is met by a different mechanism.
        $guardedElsewhere = [
            // OrderDocumentAccessGuard (bootstrap/app.php:101) owns the order documents, by
            // route-uri table: :185, :231, :232, :243, :280. It enforces BOTH halves, not only
            // row ownership: `PERMISSION = 'Show Order'` (:159), and its own docblock records
            // closing exactly this bypass -- "a staff role holding 'Manage Order' but NOT
            // 'Show Order' can today still read an order through `orders/order_view/{id}`,
            // because OrderController::show() checks no permission at all".
            //
            // SO THE IN-HANDLER ABSENCE IN `show()`, `shippinglabel()` AND `order_receipt()` IS
            // NOT A GAP. An independent sweep filed all three as missing-permission findings --
            // correctly observing that the handlers check nothing, and correctly noting the
            // middleware covers them -- and reading the middleware is what settles it. Recorded
            // here so the next reader does not re-raise them.
            'GET shippinglabel/pdf/{id}',
            'GET order-receipt/{id}',
            // The THIRD order document, added with the picking and packing list (ORD-008 /
            // GAP-185) and guarded by the same middleware entry for the same reason: its
            // `OrderDocumentAccessGuard::TARGETS` row is `order-packing-list/{id}`, and the
            // handler `order_packing_list()` is `order_receipt()`'s shape line for line,
            // asking no ownership question of its own because the guard owns that for every
            // order document.
            //
            // IT IS LISTED HERE RATHER THAN CENSUSED ABOVE for the same reason as its two
            // siblings, and it is not an exemption: removing the TARGETS entry reddens SEVEN
            // cases across those three files -- measured here on the integrated tree, not taken
            // from the branch's own report, which said six. Its cross-tenant refusal and its
            // owner's admission
            // are driven by `OrderDocumentAccessTest` and `OrderDocumentRouteResolutionTest`
            // through the SHARED provider both siblings use -- so the same two tests measure
            // all three documents rather than each having only its own file.
            //
            // This gap was found by the integration, not by the branch that added the route:
            // that branch extended both order-document censuses in the same commit, and this
            // census lives in a different file it had no reason to read.
            'GET order-packing-list/{id}',
            // A MERCHANT route, not a storefront one: it sits in the ['auth','xss','setlocate',
            // 'verified'] group at routes/web.php:400 and renders the admin blade
            // `order.order_show`. An earlier version of this list filed it under the storefront
            // heading below, which was wrong -- caught by an independent sweep of this file.
            'GET orders/order_view/{id}',
            // Writes, each carrying authorize() on an OrderPolicy ability.
            'POST order-assign',
            'POST order-status-change/{id}',
            // E13 requirement D, reachable as of D-32. Listed here beside its sibling because it
            // is authorised by the SAME gate -- the service calls `OrderPolicy::updateStatus`, and
            // D-15 condition 5 forbids inventing a permission for it. The handler performs no
            // authorisation of its own precisely so the two cannot drift; `OrderReplacementTest`
            // drives the route for the cross-tenant refusal, the anonymous redirect, and the
            // posted-id-cannot-override-the-URL case the sibling route was once vulnerable to.
            'POST order-replace/{id}',
            'POST order-payment-status',
            'POST update-order-status/{id}',
            'POST order-return',
            'POST order-return-request',
            // RET-002's returned-item inspection writer, authorised exactly like the writers
            // above it: `OrderController::order_return_inspection()` calls
            // `$this->authorize('updateStatus', $order)`, which is `OrderPolicy::updateStatus()` ->
            // `OrderPolicy::allow($actor, $order, 'Manage Order')` -- and that helper tests
            // `isPlatformAdmin()` FIRST, so `isAbleTo()` alone cannot lock the platform operator
            // out of it. CLAUDE.md's operator-first ordering, already satisfied.
            //
            // LISTED HERE RATHER THAN CENSUSED IN `ACTIONS` for the reason `POST order` is also
            // excluded from that table: the handler answers JSON and a status code cannot tell an
            // accepted inspection from a refused one -- it 404s a missing order, 422s an
            // unrecognised verdict and 422s a line that is not on the order, so "did the gate
            // refuse" is not readable from the status alone.
            //
            // NOT AN EXEMPTION. `tests/Feature/Commerce/ReturnConditionInspectionDoorTest` drives
            // this route in eight cases, including the owning merchant, the platform operator,
            // ANOTHER STORE'S merchant (refused by the policy) and a missing order -- so both
            // halves this file asks for are driven, by the file that owns the door.
            //
            // FOUND BY THE INTEGRATION AND NOT BY THE BRANCH THAT ADDED THE ROUTE, which is the
            // same way `GET order-packing-list/{id}` above was missed: that branch extended its own
            // door test, and this census lives in a file it had no reason to read.
            'POST order-return-inspection',
            // Storefront/customer surfaces, not merchant order actions. These are the SHOPPER's
            // checkout and order-tracking pages, reached under the store slug by a customer or a
            // guest -- a different principal, a different guard family (the `customers` session
            // guard and ApiController::resolveStoreCustomer), and Phase 03's subject rather than
            // this row's. Listed rather than filtered by pattern so that a NEW storefront route
            // still has to be looked at once by a person.
            'POST {storeSlug?}/place-order',
            'POST {storeSlug?}/applycoupon',
            'GET {storeSlug?}/paymentlist',
            'GET {storeSlug?}/additionalnote',
            'POST {storeSlug?}/status-cancel',
            'GET {storeSlug?}/order/{id}',
            'GET {storeSlug?}/order-complete',
            // NO CONTROLLER METHOD, so the route answers with a framework error rather than
            // reaching any code -- there is nothing to gate. Also a MERCHANT route (same group as
            // the rest), which an earlier version of this list wrongly filed as storefront.
            'GET order/all',
            // `Route::resource('order')` declares the full seven. `edit` and `update` have NO
            // METHOD on the controller, so they answer with a framework error rather than
            // reaching any code -- there is nothing to gate. `store` DOES exist (line 68) and is
            // censused above by `test_an_order_write_is_refused_and_does_not_land`; a first pass
            // of this census reported it absent because the grep pattern assumed four-space
            // indentation and `store()` is declared at column 1.
            'GET order/{order}/edit',
            'PUT order/{order}',
            'PATCH order/{order}',
            // `destroy` carries authorize('delete') on an OrderPolicy ability.
            'DELETE order/{order}',
            // `show` is a SECOND URI on an already-guarded handler: OrderDocumentAccessGuard's URI
            // table carries `order/{order}` explicitly (:280, param 'order'), so row ownership is
            // enforced in middleware. Measured: an unpermitted staff member gets 403.
            'GET order/{order}',
        ];

        $found = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $action = $route->getActionName();

            // EXACT CLASS, not a substring. `str_contains($action, 'OrderController@')` also matched
            // `DeliverySyriaOrderController@updateStatus` -- a delivery-provider webhook in another
            // controller entirely -- so the first run of this census reported a route that is not
            // this controller's at all. A census whose matcher is loose reports work that does not
            // exist, which costs exactly as much attention as missing work that does.
            if (! str_starts_with($action, \App\Http\Controllers\OrderController::class . '@')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $found[] = $method . ' ' . $route->uri();
            }
        }

        $missing = array_values(array_diff(array_unique($found), $censused, $guardedElsewhere));

        $this->assertSame([], $missing,
            "These OrderController routes are neither censused above nor listed as guarded "
            . "elsewhere, so nothing asserts they are hidden AND refused:\n - "
            . implode("\n - ", $missing));
    }
}
