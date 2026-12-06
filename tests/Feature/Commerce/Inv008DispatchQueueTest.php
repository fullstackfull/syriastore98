<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderShipmentController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderShipments;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `INV-008` — THE DISPATCH QUEUE: THE MERCHANT JOURNEY THAT HAD NO SURFACE.
 * =================================================================================================
 *
 * `INV-008` shipped the half a merchant does WITH AN ORDER OPEN — record a parcel, move its state,
 * see what remains — on the merchant web, the admin API and the shopper's storefront. The other
 * half had no surface anywhere: *which of my parcels are waiting to go out, and which are in
 * transit* is a question about no single order, so it had no home on the order detail screen, and a
 * merchant with forty open orders had to open each one to find the boxes.
 *
 * **THE REPOSITORY HAD ALREADY NAMED THE READER AND THEN NOT BUILT IT**, which is why the second
 * case below is a premise rather than decoration: `order_shipments` declares
 * `index(['store_id', 'state'])` with the comment *"THE DISPATCH BOARD'S QUERY [...] which the
 * merchant list screen pages"*, and until this slice `OrderShipments` held exactly one
 * `where('state', …)` — inside its conditional UPDATE — so nothing paged it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLER, AND THAT IS NOT A SHORTCUT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST.* The middleware answers 403 or redirects and the handler is never reached, so the route
 * refuses whether or not the handler checks anything — `PlanController::planDisable` ADMITTED a
 * `Customer` typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`), twice
 * independently. Every authorization case here calls `OrderShipmentController::index()` directly.
 * The screen is rendered over HTTP, in both languages, by
 * `Inv008DispatchQueueScreenTest` — which is where the route's own middleware is exercised.
 *
 * **AND EVERY REFUSAL IS KEYED ON ITS REASON.** The handler answers `redirect()->route('dashboard')`
 * for three different facts — not a `User`, no store selected, no permission — which are the same
 * HTTP 302 and opposite facts. Each case asserts the flashed sentence.
 *
 * **THE CROSS-TENANT CASE ASSERTS OPPOSITE OUTCOMES, NOT TWO SUCCESSES.** A pair in which both
 * sides see *something* proves nothing about isolation; the pair below asserts that store A's
 * parcel is PRESENT for A and ABSENT for B, in one case, so collapsing the predicate cannot pass.
 */
class Inv008DispatchQueueTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 81;
    private const STORE_B = 82;

    /** The tenant `getCurrentStore()` hands an operator who has chosen nothing (GAP-223(b)). */
    private const STORE_ONE = 1;

    private const MERCHANT_A = 801;
    private const MERCHANT_B = 802;
    private const OPERATOR = 803;
    private const UNPERMITTED_STAFF = 804;
    private const PERMITTED_STAFF = 805;
    private const OPERATOR_WITH_NO_STORE = 806;
    private const ROLELESS_MERCHANT = 807;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPrincipals();
    }

    /* ───────────────────────────────────────────────────────────── REACHABILITY AND PREMISES */

    public function test_the_queue_route_and_its_sidebar_entry_arrive_together(): void
    {
        /*
         * READ FROM THE BOOTED ROUTE TABLE AND KEYED ON THE ACTION, because CLAUDE.md records that
         * later declarations REPLACE earlier ones for the same method+URI and silently drop the
         * earlier middleware, so the route files and the dispatcher's table can disagree.
         */
        $route = RouteFacade::getRoutes()->getByName('order.shipment.queue');

        $this->assertNotNull($route, 'the dispatch queue has no named route, so nothing can link to it');
        $this->assertSame(OrderShipmentController::class . '@index', $route->getActionName());
        $this->assertContains('GET', $route->methods());

        foreach (['web', 'auth', 'themelanguage'] as $expected) {
            $this->assertContains(
                $expected,
                $route->gatherMiddleware(),
                'the queue route lost `' . $expected . '`, which its sibling order screens carry'
            );
        }

        /*
         * AND THE ENTRY POINT, IN THE SAME CASE. `DeliveredScreenReachabilityTest` refuses a
         * delivered screen that nothing outside itself names, after five operator screens were
         * built, gated and tested with no way in. The two halves are asserted together so a change
         * that keeps the route and drops the menu item cannot pass: the screen would be unreachable
         * and every other case in this file would still be green.
         */
        $listener = $this->sourceWithoutComments('app/Listeners/CompanyMenuListener.php');

        /*
         * SCOPED TO THE ENTRY'S OWN `$menu->add([...])` BLOCK, and that is not fastidiousness: the
         * first version asserted `'parent' => 'orders'` over the WHOLE listener, which passed
         * because four other entries carry that line — so the mutation that re-parented this one to
         * a section that does not exist SURVIVED. CLAUDE.md's rule, measured again here: *scope the
         * search to the block; an assertion over a whole file answers "does this string exist
         * anywhere", and a mutation dropping one component's rule survived because another
         * component had the same rule.*
         */
        $this->assertMatchesRegularExpression(
            '/\$menu->add\(\[(?:(?!\$menu->add\().)*?\'order-shipment-queue\'(?:(?!\$menu->add\().)*?\]\);/s',
            $listener,
            'the dispatch queue has no menu entry of its own'
        );

        $entry = $this->menuEntryFor($listener, 'order-shipment-queue');

        $this->assertStringContainsString("'route' => 'order.shipment.queue'", $entry);
        $this->assertStringContainsString("'parent' => 'orders'", $entry);
        $this->assertStringContainsString(
            "'permission' => 'Manage Order'",
            $entry,
            'the menu entry does not carry the permission the handler re-checks, so the sidebar '
            . 'could offer a screen the controller refuses'
        );
    }

    public function test_the_shipment_table_declares_the_index_this_reader_pages(): void
    {
        /*
         * THE PREMISE OF THE WHOLE SLICE. The migration was written with this reader in mind and the
         * reader did not exist; if the index is ever dropped, `queueFor()` becomes a table scan per
         * state on the merchant's most-visited queue and nothing else would say so.
         *
         * MEASURED OVER THE COMMENT-STRIPPED SOURCE, because that migration's own comment names the
         * dispatch board in prose — CLAUDE.md records eleven occasions on which a census was
         * satisfied or broken by prose about the thing it measures, and this is exactly that shape.
         */
        $migration = $this->sourceWithoutComments(
            'database/migrations/2026_12_05_000100_create_order_shipments_table.php'
        );

        $this->assertStringContainsString("index(['store_id', 'state']", $migration);
        $this->assertStringContainsString('order_shipments_store_state_index', $migration);
    }

    /* ───────────────────────────────────────────────────────────────────── WHO MAY WORK IT */

    public function test_the_owning_merchant_sees_their_own_parcels(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 2);

        $this->actAs(self::MERCHANT_A);
        $queue = $this->queue();

        $this->assertTrue($queue['available']);
        $this->assertTrue($queue['readable']);
        $this->assertSame(1, $queue['total']);
        $this->assertSame('SH-A-1', $queue['rows'][0]->reference);
        $this->assertSame(2, $queue['rows'][0]->units);
        $this->assertSame(1, $queue['rows'][0]->line_count);
        $this->assertSame($order->product_order_id, $queue['rows'][0]->order_reference);
    }

    public function test_one_stores_parcel_is_present_for_its_owner_and_absent_for_the_other(): void
    {
        $orderA = $this->makeOrder(self::STORE_A);
        $orderB = $this->makeOrder(self::STORE_B);

        $this->parcel(self::STORE_A, $orderA->id, 'SH-ALPHA', ShipmentState::DRAFT, 1);
        $this->parcel(self::STORE_B, $orderB->id, 'SH-BRAVO', ShipmentState::DRAFT, 1);

        /*
         * OPPOSITE OUTCOMES IN ONE CASE. Two separate "the merchant sees a parcel" assertions would
         * both pass against a handler with no store predicate at all; this one cannot.
         */
        $this->actAs(self::MERCHANT_A);
        $forA = $this->references($this->queue());

        $this->actAs(self::MERCHANT_B);
        $forB = $this->references($this->queue());

        $this->assertSame(['SH-ALPHA'], $forA);
        $this->assertSame(['SH-BRAVO'], $forB);
    }

    public function test_a_store_id_in_the_query_string_is_read_by_nothing(): void
    {
        $orderB = $this->makeOrder(self::STORE_B);
        $this->parcel(self::STORE_B, $orderB->id, 'SH-BRAVO', ShipmentState::DRAFT, 1);

        $this->actAs(self::MERCHANT_A);

        /* CLAUDE.md names a tenant predicate built from caller-supplied input as this codebase's
           most productive defect class. Three spellings, so a handler reading any of them fails. */
        $queue = $this->queue([
            'store_id' => self::STORE_B,
            'ss_store_id' => self::STORE_B,
            'store' => self::STORE_B,
        ]);

        $this->assertSame([], $this->references($queue));
        $this->assertSame(0, $queue['total']);
    }

    public function test_the_operator_who_has_chosen_a_store_sees_that_stores_parcels(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DISPATCHED, 1);

        /* Laratrust has no super-admin bypass here: the operator holds no merchant role, so a bare
           `isAbleTo()` would refuse the one principal who legitimately reads every store. */
        $this->actAs(self::OPERATOR);

        $this->assertSame(['SH-A-1'], $this->references($this->queue()));
    }

    public function test_the_operators_admission_comes_from_the_permission_service_and_is_asserted_here(): void
    {
        /*
         * THE PREMISE OF THE CASE ABOVE, AND IT EXISTS BECAUSE A MUTATION SURVIVED. `permits()`
         * opened with a local `UserPolicy::isOperator()` limb; disabling it changed nothing, because
         * `MerchantPermissions::names()` answers `[WILDCARD]` for an operator itself. CLAUDE.md:
         * *two guards that make each other untestable are not twice as safe — delete one and assert
         * the other.* The limb is gone, so THIS is the assertion that the operator is still
         * admitted, named at the service rather than inferred from a screen.
         */
        $operator = User::withoutGlobalScopes()->find(self::OPERATOR);

        $this->assertTrue(
            \App\Services\MerchantPermissions::allows($operator, 'Manage Order', self::STORE_A),
            'the permission service no longer admits the platform operator, so the dispatch queue '
            . 'locks out the one principal who may read every store — restore a limb or fix the '
            . 'service, do not relax this'
        );

        /* AND IT IS NOT A BLANKET YES: the same service refuses a staff member who holds nothing,
           so the assertion above is about the operator and not about the service saying true. */
        $this->assertFalse(
            \App\Services\MerchantPermissions::allows(
                User::withoutGlobalScopes()->find(self::UNPERMITTED_STAFF),
                'Manage Order',
                self::STORE_A
            )
        );
    }

    public function test_the_operator_who_has_chosen_nothing_is_refused_and_never_shown_store_ones_parcels(): void
    {
        $order = $this->makeOrder(self::STORE_ONE);
        $this->parcel(self::STORE_ONE, $order->id, 'SH-SOMEBODY-ELSES', ShipmentState::DRAFT, 1);

        $this->actAs(self::OPERATOR_WITH_NO_STORE);

        $response = $this->driveQueue();

        /* GAP-223(b): `getCurrentStore()` ends in a hard-coded literal 1 for a `super admin`, and
           store 1 belongs to an ordinary merchant. The refusal is keyed on its own sentence, which
           is what tells this case apart from the permission refusal below — both are a 302 to the
           dashboard and opposite facts. */
        $this->assertRefused($response, 'No store is selected.');
    }

    public function test_a_staff_member_holding_nothing_is_refused(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 1);

        $this->actAs(self::UNPERMITTED_STAFF);

        $this->assertRefused($this->driveQueue(), 'Permission denied.');
    }

    public function test_a_tenant_root_holding_no_role_is_refused_because_the_door_would_refuse_them(): void
    {
        /*
         * THE SCREEN'S GATE MUST NEVER BE WIDER THAN THE GATE OF THE DOOR WHOSE CONTROLS IT DRAWS,
         * and this case exists because the first version of `permits()` broke that rule. It carried
         * `WarehouseController::permits()`'s tenant-root limb — `creatorId() === id`, which admits a
         * merchant created before any permission name existed — and `OrderPolicy::allow()` has no
         * such limb: it is operator-first and then `isAbleTo($permission) && sameStore()`. So this
         * principal was shown "Mark as dispatched" on every parcel and every press answered
         * *"Permission denied."*, which is `P4-F033`'s shape. FOUND BY A RED TEST in this file
         * (`…dispatched_from_the_queue_through_the_existing_door`), not by reading.
         *
         * The order list takes the same posture, so this merchant is refused the order area
         * consistently rather than admitted to one screen of it.
         */
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 1);

        $this->actAs(self::ROLELESS_MERCHANT);

        $this->assertRefused($this->driveQueue(), 'Permission denied.');

        /* AND THE DOOR AGREES, which is the half that makes this a consistency assertion rather
           than a preference: a change that re-widened the screen would leave this pair contradictory
           and the queue would offer controls the door declines. */
        $this->assertFalse(
            Auth::guard('web')->user()->can('updateStatus', $order),
            'the transition door now admits this principal, so the screen may admit them too — '
            . 'change both gates together, never one'
        );
    }

    public function test_the_seeded_permission_admits_a_staff_member(): void
    {
        /*
         * THE SEEDING IS THE PREMISE AND IS ASSERTED, because a test that creates the permission row
         * on demand would be green for a name production refuses. `Manage Order` is in
         * `Utility::addNewData()`'s seeded set; a NEW name would be one no role can hold and the
         * screen would ship refused for every merchant.
         */
        $this->assertMatchesRegularExpression(
            '/["\']Manage Order["\']/',
            $this->sourceWithoutComments('app/Models/Utility.php'),
            'Manage Order is no longer seeded, so this screen is gated on a name nobody holds'
        );

        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 1);

        $this->actAs(self::PERMITTED_STAFF);

        $this->assertSame(['SH-A-1'], $this->references($this->queue()));
    }

    public function test_a_customer_session_does_not_reach_the_queue(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 1);

        /*
         * GAP-307's shape. The DEFAULT guard is whichever was last signed in, so a handler reading
         * `auth()->user()` would get this Customer and `isAbleTo()` on a non-Laratrust subject is a
         * FATAL. `index()` names `auth('web')` and tests `instanceof User`.
         */
        $customer = new Customer();
        $customer->forceFill([
            'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'queue-buyer@example.test', 'password' => bcrypt('secret'),
            'type' => 'super admin', 'store_id' => self::STORE_A,
        ]);
        $customer->save();

        Auth::guard('web')->logout();

        /*
         * `actingAs($customer, 'customers')` AND NOT `Auth::guard('customers')->login()`, AND THE
         * DIFFERENCE IS THE WHOLE CASE — found by a surviving mutation. `actingAs` calls
         * `shouldUse('customers')`, which makes it the DEFAULT guard; a bare `login()` on the named
         * guard leaves `web` the default, so `auth()->user()` answers null either way and the
         * mutation replacing `auth('web')` with `auth()` SURVIVED. CLAUDE.md records this exact
         * trap: *`actingAs($c, 'customers')` makes `customers` the default guard and hides it*.
         * Here it is the reverse — the fixture has to make it the default for the trap to be real.
         */
        $this->actingAs($customer, 'customers');

        $this->assertRefused($this->driveQueue(), 'Permission denied.');

        /*
         * WHICH HALF OF THE GUARD IS LOAD-BEARING, measured rather than assumed, because the roster
         * answered it. `auth('web')` -> `auth()` SURVIVES and is declared as a survivor there: in
         * production nothing calls `shouldUse()`, so the default guard IS `web` and the two spell
         * the same thing; the named guard is defence against a future change and house style every
         * sibling controller follows. What really refuses this principal is `instanceof User`, and
         * removing THAT is caught — by this case, on its sentence, because an unguarded Customer
         * carrying `type = 'super admin'` is then read as an operator who has chosen no store and
         * the refusal changes to "No store is selected.".
         */
        $this->assertStringContainsString(
            'instanceof User',
            $this->sourceWithoutComments('app/Http/Controllers/OrderShipmentController.php'),
            'the class check is gone, so a Customer reaches the permission service — and a Customer '
            . 'is not a Laratrust subject, which once turned 112 storefront tests into 500s'
        );
    }

    /* ─────────────────────────────────────────────────────────────── WHAT THE QUEUE ANSWERS */

    public function test_the_state_filter_narrows_and_an_unknown_state_is_ignored(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-DRAFT', ShipmentState::DRAFT, 1);
        $this->parcel(self::STORE_A, $order->id, 'SH-OUT', ShipmentState::DISPATCHED, 1);

        $this->actAs(self::MERCHANT_A);

        $this->assertSame(['SH-OUT'], $this->references($this->queue(['ss_shipment_state' => ShipmentState::DISPATCHED])));
        $this->assertSame(['SH-DRAFT'], $this->references($this->queue(['ss_shipment_state' => ShipmentState::DRAFT])));

        /*
         * AN EDITED URL IS NOT A REFUSAL. A stale bookmark or a link pasted between colleagues must
         * show the unfiltered queue rather than an error, and the service drops anything outside
         * `ShipmentState::RECORDED` instead of validating it away.
         */
        $unknown = $this->queue(['ss_shipment_state' => 'in-a-van-somewhere']);

        $this->assertSame([], $unknown['states']);
        $this->assertSame(['SH-OUT', 'SH-DRAFT'], $this->references($unknown));
    }

    public function test_the_counts_name_every_state_including_the_empty_ones(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-1', ShipmentState::DRAFT, 1);
        $this->parcel(self::STORE_A, $order->id, 'SH-2', ShipmentState::DRAFT, 1);
        $this->parcel(self::STORE_A, $order->id, 'SH-3', ShipmentState::DELIVERED, 1);

        /* Another store's parcels must not be counted either — the counts are a figure a merchant
           reads as "my work", so a leak here is a disclosure even without a row on the page. */
        $orderB = $this->makeOrder(self::STORE_B);
        $this->parcel(self::STORE_B, $orderB->id, 'SH-B', ShipmentState::DRAFT, 1);

        $this->actAs(self::MERCHANT_A);
        $counts = $this->queue()['counts'];

        $this->assertSame(ShipmentState::RECORDED, array_keys($counts), 'a state is missing from the counts');
        $this->assertSame(2, $counts[ShipmentState::DRAFT]);
        $this->assertSame(0, $counts[ShipmentState::DISPATCHED]);
        $this->assertSame(1, $counts[ShipmentState::DELIVERED]);
        $this->assertSame(0, $counts[ShipmentState::CANCELLED]);
    }

    public function test_the_screen_states_the_absence_when_the_tables_are_not_installed(): void
    {
        /*
         * No production migration is authorised for `INV-008`, so on a real installation both
         * tables are absent. `RefreshDatabase` creates them, which makes that branch unreachable
         * unless a test DROPS them — the instrument `WarehouseDimensionTest` uses on its service.
         *
         * `available => false` IS NOT `total => 0`. An empty queue with no explanation is a
         * confident lie — "you have nothing to ship" — which is the whole reason the flag exists.
         */
        Schema::drop(OrderShipments::LINES);
        Schema::drop(OrderShipments::TABLE);

        $this->actAs(self::MERCHANT_A);
        $queue = $this->queue();

        $this->assertFalse($queue['available']);
        $this->assertFalse($queue['readable']);
        $this->assertSame([], $queue['rows']);

        /*
         * THE PROMISED SHAPE SURVIVES THE ABSENCE, which a surviving mutation is what made this
         * assertion exist: `'counts' => array_fill_keys(ShipmentState::RECORDED, 0)` could be
         * replaced by `[]` and every other case stayed green, because the readable path repopulates
         * every key in a loop. This is the only path on which the initialiser is observable, and a
         * caller handed `[]` where a key per state was promised is how a screen starts guessing.
         */
        $this->assertSame(ShipmentState::RECORDED, array_keys($queue['counts']));
        $this->assertSame([0, 0, 0, 0], array_values($queue['counts']));

        /*
         * AND NOTHING IS LOGGED AS A FAULT, which is the second surviving mutation. Removing the
         * `available()` short-circuit left the behaviour identical — the query throws and the
         * `catch` answers the same empty value — so the check looked like dead weight. It is not:
         * without it every single page view on an installation where the feature is switched off
         * writes a warning, and a log full of a deliberate configuration is a log nobody reads. A
         * feature that is OFF is not an error.
         */
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->never();

        $this->driveQueue();
    }

    public function test_a_parcel_whose_order_belongs_to_another_store_gets_no_substituted_reference(): void
    {
        /*
         * A ROW THAT ONLY THE WORLD CAN PRODUCE — a hand-edited database, a half-finished migration,
         * a drifted `order_id` — and the fail-closed direction is to say so rather than to print a
         * number the screen cannot vouch for. The shopper leg's fourth mutation was exactly this
         * mistake pointing the other way (substituting the store id when the order row carried
         * none) and it SURVIVED the first version of that test file.
         */
        $orderB = $this->makeOrder(self::STORE_B);
        $this->parcel(self::STORE_A, $orderB->id, 'SH-DRIFTED', ShipmentState::DRAFT, 1);

        $this->actAs(self::MERCHANT_A);
        $row = $this->queue()['rows'][0];

        $this->assertSame('SH-DRIFTED', $row->reference);
        $this->assertNull($row->order_reference, 'the other store\'s invoice reference was presented');
        $this->assertNull($row->order_status);
    }

    public function test_the_second_page_carries_the_rest_and_the_filter_travels_with_it(): void
    {
        $order = $this->makeOrder(self::STORE_A);

        for ($i = 1; $i <= 26; $i++) {
            $this->parcel(self::STORE_A, $order->id, 'SH-P-' . $i, ShipmentState::DRAFT, 1);
        }

        /* One parcel in another state, so the filtered total differs from the unfiltered one and a
           pager that ignored the filter would be visible. */
        $this->parcel(self::STORE_A, $order->id, 'SH-OUT', ShipmentState::DISPATCHED, 1);

        $this->actAs(self::MERCHANT_A);

        $first = $this->queue(['ss_shipment_state' => ShipmentState::DRAFT]);
        $second = $this->queue(['ss_shipment_state' => ShipmentState::DRAFT, 'page' => 2]);

        $this->assertSame(26, $first['total']);
        $this->assertCount(25, $first['rows']);
        $this->assertCount(1, $second['rows']);
        $this->assertSame(2, $second['pages']);
        $this->assertSame(['SH-P-1'], $this->references($second), 'newest first, so the oldest is last');

        /* No parcel appears on both pages, which is the property a wrong offset breaks silently. */
        $this->assertSame(
            [],
            array_intersect($this->references($first), $this->references($second))
        );
    }

    public function test_the_rows_offer_only_the_moves_the_door_allows(): void
    {
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-DRAFT', ShipmentState::DRAFT, 1);
        $this->parcel(self::STORE_A, $order->id, 'SH-DONE', ShipmentState::DELIVERED, 1);
        $this->parcel(self::STORE_A, $order->id, 'SH-GONE', ShipmentState::CANCELLED, 1);

        $this->actAs(self::MERCHANT_A);

        $targets = [];

        foreach ($this->queue()['rows'] as $row) {
            $targets[$row->reference] = $row->targets;
        }

        /*
         * `P4-F033` was found on the order screen: five hand-written lists of status integers, four
         * of whose controls could only ever answer with a refusal. These come from
         * `ShipmentState::targetsFrom()`, which is derived from the door's own `refusalFor()`, so a
         * rule added to the door narrows this screen's buttons in the same change.
         */
        $this->assertSame(
            [ShipmentState::DISPATCHED, ShipmentState::CANCELLED],
            $targets['SH-DRAFT']
        );
        $this->assertSame([], $targets['SH-DONE'], 'a delivered parcel is terminal');
        $this->assertSame([], $targets['SH-GONE'], 'a cancelled parcel is terminal');
    }

    public function test_a_parcel_is_dispatched_from_the_queue_through_the_existing_door(): void
    {
        /*
         * THE JOURNEY END TO END, AND THE POINT IS THE ABSENCE OF A SECOND WRITER. The queue's
         * per-row control posts to `order.shipment.state` — the route that already existed, with the
         * order id and the shipment id as ROUTE SEGMENTS and `OrderPolicy::updateStatus` checked
         * inside the handler. If this slice had grown a writer of its own it would have had to
         * re-earn the tenancy check, the parcel-belongs-to-this-order check and the state machine.
         */
        $order = $this->makeOrder(self::STORE_A);
        $this->parcel(self::STORE_A, $order->id, 'SH-A-1', ShipmentState::DRAFT, 2);

        $this->actAs(self::MERCHANT_A);

        $row = $this->queue()['rows'][0];
        $this->assertContains(ShipmentState::DISPATCHED, $row->targets);

        $request = Request::create(
            '/order-shipment/' . $order->id . '/state/' . $row->id,
            'POST',
            ['state' => ShipmentState::DISPATCHED]
        );
        $request->setRouteResolver(function () use ($order, $row) {
            $route = new \Illuminate\Routing\Route('POST', 'order-shipment/{id}/state/{shipment}', []);
            $route->parameters = ['id' => $order->id, 'shipment' => $row->id];

            return $route;
        });

        $moved = app(OrderShipmentController::class)->transition($request);

        $this->assertTrue($moved->getSession()->has('success'), 'the move was refused: '
            . json_encode($moved->getSession()->get('error')));

        $this->assertSame(
            ShipmentState::DISPATCHED,
            DB::table(OrderShipments::TABLE)->where('id', $row->id)->value('state')
        );

        /* And the queue now shows it where the merchant will look for it. */
        $this->assertSame(
            ['SH-A-1'],
            $this->references($this->queue(['ss_shipment_state' => ShipmentState::DISPATCHED]))
        );
    }

    /* ──────────────────────────────────────────────────────────────────────────── FIXTURES */

    /**
     * ONE `$menu->add([...])` BLOCK, by the `name` it registers.
     *
     * The tempered-greedy guard `(?:(?!\$menu->add\().)*?` is what keeps the match inside a single
     * block: a plain `.*?` would span from an earlier `add(` through this entry and credit it with
     * a neighbour's lines, which is the defect this helper exists because of.
     */
    private function menuEntryFor(string $listener, string $name): string
    {
        $pattern = '/\$menu->add\(\[(?:(?!\$menu->add\().)*?\'' . preg_quote($name, '/')
            . '\'(?:(?!\$menu->add\().)*?\]\);/s';

        preg_match($pattern, $listener, $match);

        $this->assertNotEmpty($match, 'no menu entry registers the name ' . $name);

        return $match[0];
    }

    /** @param array<string, mixed> $query */
    private function driveQueue(array $query = [])
    {
        $request = Request::create('/order-shipments', 'GET', $query);

        return app(OrderShipmentController::class)->index($request);
    }

    /**
     * The handler's own answer about the queue.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function queue(array $query = []): array
    {
        $response = $this->driveQueue($query);

        $this->assertInstanceOf(
            \Illuminate\View\View::class,
            $response,
            'the handler refused instead of answering: '
            . json_encode(method_exists($response, 'getSession') ? $response->getSession()->get('error') : null)
        );

        return $response->getData()['ssQueue'];
    }

    /**
     * @param  array<string, mixed>  $queue
     * @return list<string>
     */
    private function references(array $queue): array
    {
        return array_values(array_map(static fn ($row) => (string) $row->reference, $queue['rows']));
    }

    private function assertRefused($response, string $sentence): void
    {
        $this->assertInstanceOf(
            \Illuminate\Http\RedirectResponse::class,
            $response,
            'the handler answered with a screen where it should have refused'
        );

        /* KEYED ON THE REASON. Three different facts answer with a 302 to the dashboard here, so the
           status says nothing: CLAUDE.md's rule, measured. */
        $this->assertSame($sentence, $response->getSession()->get('error'));
        $this->assertStringContainsString('dashboard', $response->getTargetUrl());
    }

    private function actAs(int $userId): void
    {
        Auth::guard('customers')->logout();
        Auth::guard('web')->logout();
        Auth::guard('web')->login(User::withoutGlobalScopes()->find($userId));
        (new User())->flushCache();
    }

    private function parcel(int $storeId, int $orderId, string $reference, string $state, int $units): int
    {
        $id = DB::table(OrderShipments::TABLE)->insertGetId([
            'store_id' => $storeId,
            'order_id' => $orderId,
            'reference' => $reference,
            'state' => $state,
            'carrier' => 'Syria Post',
            'tracking_number' => 'TRK-' . $reference,
            'recorded_by' => self::MERCHANT_A,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table(OrderShipments::LINES)->insert([
            'shipment_id' => $id,
            'store_id' => $storeId,
            'order_id' => $orderId,
            'line_key' => '0',
            'product_id' => 101,
            'variant_id' => 0,
            'quantity' => $units,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $id;
    }

    private function makeOrder(int $storeId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . $storeId . '-' . DB::table('orders')->count(),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 3, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
            ]),
            'product_id' => '101',
            'final_price' => 30, 'product_price' => 30, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'qa@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'qb@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'qop@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* An operator who has selected NOTHING. `getCurrentStore()` hands this principal the
                   literal 1, which is an ordinary merchant's tenant (GAP-223(b)). */
                'id' => self::OPERATOR_WITH_NO_STORE, 'name' => 'Operator two',
                'email' => 'qop2@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => null, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* A TENANT ROOT WHO HOLDS NO ROLE — the principal `WarehouseController::permits()`
                   deliberately admits and this screen deliberately does not. See the refusal case. */
                'id' => self::ROLELESS_MERCHANT, 'name' => 'Merchant C', 'email' => 'qc@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::UNPERMITTED_STAFF, 'name' => 'Packer', 'email' => 'qpk@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::PERMITTED_STAFF, 'name' => 'Dispatcher', 'email' => 'qds@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            /* The merchants' own role, GLOBAL (null store), which is the shape a real merchant gets
               and the shape `MerchantPermissions::names()` counts in every store. */
            [
                'id' => 22, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
                'store_id' => null, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            /* The dispatcher's role, STORE-SCOPED, so the store-aware limb is really exercised: a
               second null-store role would pass for any store and prove nothing. */
            [
                'id' => 23, 'name' => 'dispatcher', 'display_name' => 'dispatcher', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
        DB::table('permissions')->insert([
            'id' => 24, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert([
            ['permission_id' => 24, 'role_id' => 22],
            ['permission_id' => 24, 'role_id' => 23],
        ]);
        DB::table('role_user')->insert([
            ['role_id' => 22, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 22, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
            ['role_id' => 23, 'user_id' => self::PERMITTED_STAFF, 'user_type' => User::class],
        ]);

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Parcel', 'last_name' => 'Buyer',
            'email' => 'qbuyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
