<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\InventoryController;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-002` / `INV-009` — THE MERCHANT'S DOOR ONTO THE THREE QUANTITIES.
 * =================================================================================================
 *
 * `InventoryQuantityTripleTest` drives the arithmetic. This file drives the ROUTE, the handler's
 * authorization and the rendered screen, and nothing below them — no assertion here is about a
 * figure the service's own suite already pins.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR PRINCIPALS, BECAUSE ONE WOULD PROVE NOTHING HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false in this codebase;
 * Laratrust has no super-admin bypass, so `isAbleTo()` ALONE REFUSES the platform operator; and a
 * merchant created before a permission name existed holds no role at all, so a permission-only check
 * locks them out of their own stock figures — the exact lockout this repository paid for once when
 * six finance names were gated on while none was seeded. So the ordering is operator, then tenant
 * owner, then the named permission, and all four principals are driven.
 *
 * `Manage Products` IS THE GATE AND IT IS SEEDED, asserted as a premise rather than claimed:
 * `SecurityTestCase::grantPermission()` does `Permission::firstOrCreate()`, so a permission-admits
 * case would pass for a name that exists nowhere in `Utility::addNewData()` while production refused
 * everybody.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HANDLER IS ALSO CALLED DIRECTLY, AND THAT IS NOT BELT-AND-BRACES
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §1: a handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP test
 * — the middleware answers 403 and the handler never runs, so the route refuses whether or not the
 * handler checks anything, and `PlanController::planDisable` ADMITTED a `Customer` typed
 * `super admin` behind a gate whose HTTP tests were green (`GAP-307`). This route carries no
 * permission middleware *today*, so the handler's own check is the whole control — which is exactly
 * the state in which somebody later adds middleware and the HTTP cases stop measuring anything.
 *
 * AND EVERY REFUSAL IS KEYED ON ITS REASON. A gateless handler's own "no store" branch is also a
 * 302, so a 302 from a missing selection and a 302 from a gate are the same status and opposite
 * facts.
 */
final class InventoryDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const URI = '/inventory';

    private const PERMISSION = 'Manage Products';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * PREMISE: THE ROUTE IS DECLARED ONCE AND CARRIES THE GROUP'S MIDDLEWARE.
     *
     * Two documented traps in one assertion, neither visible in a diff: a later declaration REPLACES
     * an earlier one for the same method+URI (silently dropping the earlier middleware, and module
     * route files load from `app->booted()` i.e. AFTER `routes/web.php`), and a route's protection is
     * a property of the GROUP it sits in, so the signed-out case below depends on it.
     *
     * Keyed on `getActionName()` rather than on the uri, because keying a completeness claim on one
     * spelling of a path is how a route-coverage gate reported 13 undriven routes where there were
     * zero.
     */
    public function test_the_premise_that_the_route_is_declared_once_and_guarded(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getActionName(), InventoryController::class)) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $key = $method . ' ' . $route->uri();

                $this->assertArrayNotHasKey($key, $seen,
                    $key . ' is declared more than once. The LAST declaration wins and the '
                    . 'earlier one\'s middleware is dropped silently.');

                $seen[$key] = $route->gatherMiddleware();
            }
        }

        /*
         * ONE GET -> TWO ON 2026-12-06 [`INV-003`, the stock-history read], AND THE CLAIM THIS CASE
         * PROTECTS IS UNCHANGED RATHER THAN RELAXED.
         *
         * The sentence below is *"exactly one GET and no mutating verb"*, and the half that carries
         * the weight is the SECOND one: the controller is a projection, and the claim that it
         * changes no stock figure rests on there being nothing to post to. `inventory.history`
         * answers the merchant's *"why is this 7 and not 9"* from `stock_movements` and
         * `stock_corrections`, reads nothing else and writes nothing at all -- so the list grows by
         * one GET and the verb set is still GET alone. **Both halves are asserted separately
         * below**, because a single list comparison cannot say which of the two properties moved,
         * and only one of them was ever the control.
         *
         * `Inv003StockHistoryScreenTest::test_opening_the_screen_changes_nothing` drives
         * the write-nothing half against the real handler; this case is the route-level premise.
         */
        $this->assertSame(['GET inventory', 'GET inventory/{product}/history'], array_keys($seen),
            'the controller must expose exactly these projections and no mutating verb: the claim '
            . 'that it changes no stock figure rests on there being nothing to post to. Found: '
            . json_encode(array_keys($seen)));

        /* THE VERB SET, ASSERTED AS A VERB SET. This is the property the sentence above is really
           about, and it does not move when a GET is added. A POST, PUT, PATCH or DELETE on this
           controller fails HERE, with a message that says why, rather than only disturbing a list
           of paths that a reader might re-point by habit. */
        $verbs = array_values(array_unique(array_map(
            fn (string $key): string => strtok($key, ' '),
            array_keys($seen)
        )));

        $this->assertSame(['GET'], $verbs,
            'the inventory controller acquired a mutating verb. Everything this screen and its '
            . 'history claim -- that they are projections, that opening them changes no figure, '
            . 'that `products.product_stock` is written only by `ProductStockService` and the four '
            . 'declared absolute writers -- rests on there being nothing here to post to. '
            . 'Found: ' . json_encode($verbs));

        foreach ($seen as $key => $middleware) {
            $this->assertContains('auth', $middleware,
                "{$key} reads one tenant's stock figures and must sit in the authenticated group.");
        }
    }

    /**
     * PREMISE: the permission really is seeded, or the admits-case below is vacuous.
     *
     * READ OFF `Utility::addNewData()`'s SOURCE AND NOT OFF THE `permissions` TABLE. Under
     * `RefreshDatabase` that table is empty until something writes to it, and
     * `SecurityTestCase::grantPermission()` does `Permission::firstOrCreate()` — so a table-level
     * assertion would be red here for a name production really does seed, and the staff case would
     * still be green for a name it does not. The question is whether the application seeds it.
     */
    public function test_the_premise_that_the_permission_is_seeded(): void
    {
        $seed = $this->sourceWithoutComments(app_path('Models/Utility.php'));

        $this->assertTrue(
            str_contains($seed, '"' . self::PERMISSION . '",')
            || str_contains($seed, "'" . self::PERMISSION . "',"),
            'PREMISE: `' . self::PERMISSION . '` must be in the application\'s seeded permission '
            . 'list. If it is not, the staff case below still passes (grantPermission creates the '
            . 'row on demand) while production locks everybody out of the screen, the tenant owner '
            . 'included.'
        );
    }

    public function test_a_signed_out_visitor_cannot_open_it(): void
    {
        $this->get(self::URI)->assertRedirect(route('login'));
    }

    /** THE TENANT OWNER, who may hold no Laratrust role at all. */
    public function test_the_tenant_owner_sees_their_own_figures(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Owner kettle', 9);

        $response = $this->actingAs($merchant)->get(self::URI);

        $response->assertOk();
        $response->assertSee('Owner kettle');
        $this->assertFigure($response->getContent(), (int) $product->id, 0, 'recorded', 9);
    }

    /** THE PLATFORM OPERATOR, whom `isAbleTo()` alone refuses. */
    public function test_the_platform_operator_sees_the_selected_stores_figures(): void
    {
        [, $store] = $this->makeTenant();
        $this->product($store, 'Operator kettle', 4);

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $store->id;
        $operator->save();

        $this->actingAs($operator->fresh())->get(self::URI)
            ->assertOk()
            ->assertSee('Operator kettle');
    }

    /** A STAFF MEMBER WITH THE SEEDED PERMISSION. */
    public function test_a_staff_member_with_the_permission_is_admitted(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->product($store, 'Staff kettle', 2);

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();
        $this->grantPermission($staff->fresh(), self::PERMISSION);

        $this->actingAs($staff->fresh())->get(self::URI)
            ->assertOk()
            ->assertSee('Staff kettle');
    }

    /**
     * A STAFF MEMBER WITHOUT IT IS REFUSED, AND THE REFUSAL IS KEYED ON ITS REASON.
     *
     * A 302 to the dashboard is also what the no-store branch produces, so the flash message is what
     * separates "the gate refused you" from "you have no store selected".
     */
    public function test_a_staff_member_without_the_permission_is_refused_by_the_gate(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->product($store, 'Hidden kettle', 2);

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $response = $this->actingAs($staff->fresh())->get(self::URI);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', __('Permission denied.'));
    }

    /**
     * ANOTHER TENANT'S PRODUCT IS NOT ON THE SCREEN.
     *
     * `Product` carries a `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
     * scope adds NO predicate for any principal and the controller's `where('store_id', …)` is the
     * whole control. The absence is asserted against the raw table too, so "it is not shown" cannot
     * be satisfied by a row that does not exist.
     */
    public function test_another_tenants_product_is_not_on_the_screen(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $this->product($mine, 'My kettle', 3);
        $foreign = $this->product($theirs, 'Their kettle', 77);

        $this->assertSame(
            77,
            (int) DB::table('products')->where('id', $foreign->id)->value('product_stock'),
            'PREMISE: the foreign product must really exist with that figure, or its absence from '
            . 'the screen below proves nothing.'
        );

        $response = $this->actingAs($merchant)->get(self::URI);

        $response->assertOk();
        $response->assertSee('My kettle');
        $response->assertDontSee('Their kettle');
    }

    /** A CALLER WITH NO STORE SELECTED GETS THE OTHER REFUSAL, not store 1's figures. */
    public function test_a_caller_with_no_store_selected_is_refused_for_that_reason(): void
    {
        $merchant = $this->makeMerchant();
        $merchant->current_store = null;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get(self::URI);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', __('No store is selected.'));
    }

    /**
     * THE HANDLER'S OWN CHECK, CALLED DIRECTLY — see the class docblock.
     *
     * A `Customer` is not a Laratrust subject and `isAbleTo()` on one is a FATAL, which is why the
     * handler tests `instanceof User` on top of the named guard. Driven through the handler rather
     * than over HTTP because the route's `auth` middleware would answer first and this case would
     * then measure the middleware.
     */
    public function test_the_handler_refuses_a_non_user_principal_when_called_directly(): void
    {
        [, $store] = $this->makeTenant();
        $this->product($store, 'Direct kettle', 5);

        $customer = \App\Models\Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
        ]);

        auth('customers')->setUser($customer);

        $response = app(InventoryController::class)->index(request());

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response,
            'the handler admitted a principal that is not a User. `auth()` reads the DEFAULT guard '
            . 'and a visitor holds a `web` and a `customers` session at once, which is GAP-307.');
        $this->assertSame(route('dashboard'), $response->getTargetUrl());
    }

    /**
     * THE SCREEN AND THE SERVICE AGREE, READ OFF THE RENDERED MARKUP.
     *
     * The whole value of the screen is that a merchant can act on the figures, so the four are read
     * out of the DOM by their own seam rather than asserted as substrings: a page with a paginator,
     * several figures per row and a product name has the same small integers all over it.
     */
    public function test_the_four_figures_render_and_match_the_service(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Measured kettle', 7);

        /* Two live orders and one that has shipped. */
        foreach ([[3, 0], [2, 4], [4, 6]] as [$qty, $status]) {
            $this->makeOrder($store, [
                'delivered_status' => $status,
                'product_json' => json_encode([[
                    'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty,
                ]]),
            ]);
        }

        $body = $this->actingAs($merchant)->get(self::URI)->assertOk()->getContent();
        $id = (int) $product->id;

        $this->assertFigure($body, $id, 0, 'recorded', 7);
        $this->assertFigure($body, $id, 0, 'available', 7);
        $this->assertFigure($body, $id, 0, 'reserved', 5);
        $this->assertFigure($body, $id, 0, 'on_hand', 12);
    }

    /**
     * `INV-009` ON THE SCREEN: A NEGATIVE COLUMN SHOWS ZERO AVAILABLE AND SAYS WHY.
     *
     * Both halves, because they pull apart: the available figure must be 0, and the recorded figure
     * must still read −3, because that is the merchant's only signal that the shop oversold. The
     * sentence beside it is what stops the zero reading as "I have none and that is normal".
     */
    public function test_a_negative_column_shows_zero_available_with_the_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Oversold kettle', -3);

        $body = $this->actingAs($merchant)->get(self::URI)->assertOk()->getContent();
        $id = (int) $product->id;

        $this->assertFigure($body, $id, 0, 'available', 0);
        $this->assertFigure($body, $id, 0, 'recorded', -3);

        $this->assertStringContainsString(
            'Your recorded stock is below zero',
            preg_replace('/\s+/', ' ', $body),
            'INV-009: the zero was printed with no explanation, so a merchant cannot tell an '
            . 'oversold product from an empty one.'
        );
    }

    /** AN UNTRACKED PRODUCT SAYS SO rather than printing a figure it does not maintain. */
    public function test_an_untracked_product_says_so(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $product = $this->product($store, 'Uncounted service', 0);
        $product->track_stock = 0;
        $product->save();

        $body = $this->actingAs($merchant)->get(self::URI)->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/data-ss-inventory-figure="' . (int) $product->id . '-0-untracked"/',
            $body,
            'a product the merchant chose not to count was given a stock figure anyway.'
        );
    }

    /** THE SCREEN IS A GET AND IT MOVES NOTHING. */
    public function test_opening_the_screen_moves_no_stock_column(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Untouched kettle', 6);

        $this->makeOrder($store, [
            'delivered_status' => 0,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 2,
            ]]),
        ]);

        $this->actingAs($merchant)->get(self::URI)->assertOk();

        $this->assertSame(6,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'opening the stock-levels screen changed products.product_stock, which is the only '
            . 'column the oversell predicate names.');
    }

    /** The nav entry exists on the same permission as the screen, or nobody can find it. */
    public function test_the_navigation_offers_the_screen_on_the_same_permission(): void
    {
        $source = file_get_contents(base_path('app/Listeners/CompanyMenuListener.php'));

        $this->assertStringContainsString("'route' => 'inventory.index'", $source,
            'a screen with no menu entry is reachable only by typing the uri.');

        $entry = substr($source, strpos($source, "'name' => 'inventory'"));
        $entry = substr($entry, 0, strpos($entry, ']);') + 3);

        $this->assertStringContainsString("'permission' => '" . self::PERMISSION . "'", $entry,
            'the menu entry must ask for the same permission the handler does, or it is shown to '
            . 'people the screen then refuses (or hidden from people it would admit).');
    }

    // ---------------------------------------------------------------------------------------------

    /** Read one figure out of the rendered markup by its own seam. */
    private function assertFigure(string $body, int $productId, int $variantId, string $name, int $expected): void
    {
        $seam = $productId . '-' . $variantId . '-' . $name;

        $this->assertSame(
            1,
            preg_match(
                '/data-ss-inventory-figure="' . preg_quote($seam, '/') . '">(-?\d+)</',
                $body,
                $m
            ),
            'the screen does not carry a `' . $seam . '` figure at all.'
        );

        $this->assertSame($expected, (int) $m[1],
            'the screen printed ' . $m[1] . ' for `' . $name . '` where the service answers '
            . $expected . '. One of them is a second source of truth for a figure a merchant '
            . 'reorders against.');
    }

    /** A SIMPLE PRODUCT, written through Eloquent because `Product` is `Cachable`. */
    private function product($store, string $name, int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product->fresh();
    }
}
