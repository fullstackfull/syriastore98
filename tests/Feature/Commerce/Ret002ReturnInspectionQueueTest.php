<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderReturnQueueController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\RefundPolicy;
use App\Services\ReturnInspection;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ReturnInspectionQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `RET-002` — THE RETURNS WORKLIST: THE MERCHANT JOURNEY THAT HAD NO SURFACE.
 * =================================================================================================
 *
 * `RET-002` shipped the door that records one returned line's condition and the gate that all three
 * restock doors consult. The worklist had no surface anywhere.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE THREE MEASUREMENTS, AND WHY A FILTER ON THE ORDER LIST IS NOT THE SAME FEATURE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The question put to this slice was whether the order list's existing return filter already
 * delivers the journey. It does not, and the reason is in
 * `test_the_journey_gap_this_screen_closes_is_measured_and_not_asserted_from_prose` rather than in a
 * paragraph, so it cannot decay:
 *
 *   1. The only control that posts to `order.return.inspection` lives on
 *      `resources/views/order/refund_details.blade.php`, so examining returned goods was reachable
 *      only through a refund REQUEST — and a shopper can return goods without asking for money
 *      (`orders.return_status = 1` is written by `order_return_request`, which creates no refund).
 *   2. `OrderDataTable::applyFilters()` narrows the return dimension on `return_status = 1` ALONE,
 *      by its own documented decision, so an APPROVED return (`2`) cannot be reached from the order
 *      list at all.
 *   3. `ReturnInspection::restockEligibility()` answers `INELIGIBLE_INSPECTION_REQUIRED` for an
 *      uninspected line on a store with `RefundPolicy::REQUIRE_INSPECTION` on. So the rows on this
 *      screen are not a record: they are stock the merchant is holding and cannot sell.
 *
 * **AND THE CARDINALITIES REALLY DIFFER**, which is the half that makes a filter insufficient rather
 * than merely inconvenient: `test_two_returned_lines_on_one_order_are_two_items_of_work` holds one
 * order whose `return_status` is 1 and whose `product_json` carries two returned lines. An order
 * filter answers "1"; the work waiting is 2, and recording one verdict leaves the other waiting
 * while the order stays in the filtered list looking identical.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * DRIVEN THROUGH THE HANDLER, AND THAT IS NOT A SHORTCUT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST.* The middleware answers 403 or redirects and the handler is never reached, so the route
 * refuses whether or not the handler checks anything — `PlanController::planDisable` ADMITTED a
 * `Customer` typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`), twice
 * independently. Every authorization case here calls `OrderReturnQueueController::index()` directly.
 * The screen is rendered over HTTP, in both languages, by `Ret002ReturnQueueScreenTest`.
 *
 * **AND EVERY REFUSAL IS KEYED ON ITS REASON.** The handler answers `redirect()->route('dashboard')`
 * for three different facts — not a `User`, no store selected, no permission — which are the same
 * HTTP 302 and opposite facts.
 *
 * **THE CROSS-TENANT CASE ASSERTS OPPOSITE OUTCOMES, NOT TWO SUCCESSES.** A pair in which both
 * sides see *something* proves nothing about isolation.
 */
class Ret002ReturnInspectionQueueTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 91;
    private const STORE_B = 92;

    /** The tenant `getCurrentStore()` hands an operator who has chosen nothing (GAP-223(b)). */
    private const STORE_ONE = 1;

    private const MERCHANT_A = 901;
    private const MERCHANT_B = 902;
    private const OPERATOR = 903;
    private const UNPERMITTED_STAFF = 904;
    private const PERMITTED_STAFF = 905;
    private const OPERATOR_WITH_NO_STORE = 906;
    private const ROLELESS_MERCHANT = 907;

    /**
     * A STAFF MEMBER GRANTED `Manage Order` IN STORE B WHOSE `current_store` IS STORE A.
     *
     * The shape that makes `isAbleTo()` dangerous here, and the suite had no principal of this shape
     * until a mutation survived: `isAbleTo()` unions every role the user holds with NO store
     * predicate, so this staff member passes it for a store their grant says nothing about. A real
     * multi-store merchant produces this principal by granting a colleague one branch and letting
     * them switch stores.
     */
    private const STAFF_GRANTED_IN_B = 908;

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
        $route = RouteFacade::getRoutes()->getByName('order.return.queue');

        $this->assertNotNull($route, 'the returns worklist has no named route, so nothing can link to it');
        $this->assertSame(OrderReturnQueueController::class . '@index', $route->getActionName());
        $this->assertContains('GET', $route->methods());

        foreach (['web', 'auth', 'themelanguage'] as $expected) {
            $this->assertContains(
                $expected,
                $route->gatherMiddleware(),
                'the worklist route lost `' . $expected . '`, which its sibling order screens carry'
            );
        }

        /*
         * AND THE ENTRY POINT, IN THE SAME CASE. `DeliveredScreenReachabilityTest` refuses a
         * delivered screen that nothing outside itself names, after five operator screens were
         * built, gated and tested with no way in. The two halves are asserted together so a change
         * that keeps the route and drops the menu item cannot pass.
         *
         * SCOPED TO THE ENTRY'S OWN `$menu->add([...])` BLOCK: the dispatch queue's first version
         * asserted `'parent' => 'orders'` over the WHOLE listener, which passed because four other
         * entries carry that line — so the mutation that re-parented it SURVIVED. CLAUDE.md's rule:
         * *scope the search to the block*.
         */
        $entry = $this->menuEntryFor(
            $this->sourceWithoutComments('app/Listeners/CompanyMenuListener.php'),
            'order-return-queue'
        );

        $this->assertStringContainsString("'route' => 'order.return.queue'", $entry);
        $this->assertStringContainsString("'parent' => 'orders'", $entry);

        /*
         * THE PERMISSION IN THE MENU IS THE ONE THE HANDLER RE-CHECKS, AND IT IS `Manage Order`
         * RATHER THAN THE REFUND PERMISSION ITS SIBLING CARRIES. The screen's controls post to
         * `order.return.inspection`, whose handler checks `OrderPolicy::updateStatus`, i.e.
         * `Manage Order`. A menu entry keyed on `Manage Order Refund Request` would offer the
         * screen to a holder of that permission alone and every press would be refused — a screen
         * wider than its door, which is `P4-F033`'s shape.
         */
        $this->assertStringContainsString("'permission' => 'Manage Order'", $entry);
        $this->assertStringNotContainsString('Manage Order Refund Request', $entry);
    }

    public function test_the_journey_gap_this_screen_closes_is_measured_and_not_asserted_from_prose(): void
    {
        /*
         * THE PREMISE OF THE WHOLE SLICE, and it is three measurements rather than an argument.
         * MEASURED OVER COMMENT-STRIPPED SOURCE in both files, because each one's own comments
         * discuss the thing being measured at length — CLAUDE.md records eight occasions on which a
         * census was satisfied or broken by prose about its own subject, and this is that shape
         * twice over.
         */

        /* (1) ONE VIEW IN THE WHOLE PRODUCT POSTS TO THE DOOR. If a second surface appears, this
               case fails and whoever added it should decide whether this screen is still needed —
               which is the useful failure, not a nuisance one. */
        $viewsNamingTheDoor = [];

        foreach (glob(base_path('resources/views/order/*.blade.php')) as $path) {
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

            if (str_contains($source, "route('order.return.inspection')")) {
                $viewsNamingTheDoor[] = basename($path);
            }
        }

        $this->assertSame(
            ['refund_details.blade.php', 'return-queue.blade.php'],
            $viewsNamingTheDoor,
            'the set of screens that can record a return condition changed; before this slice it '
            . 'was the refund-request detail screen alone, which is why this worklist exists'
        );

        /* (2) THE ORDER LIST CANNOT REACH AN APPROVED RETURN. Its filter narrows on 1 alone, by its
               own documented decision, so `return_status = 2` is unreachable from it. */
        $dataTable = $this->sourceWithoutComments('app/DataTables/OrderDataTable.php');

        $this->assertStringContainsString("\$request->query('ss_return') === '1'", $dataTable);
        $this->assertStringContainsString("where('return_status', 1)", $dataTable);
        $this->assertStringNotContainsString("where('return_status', 2)", $dataTable);
        $this->assertStringNotContainsString("whereIn('return_status'", $dataTable);

        /* (3) AND THE WORKLIST COVERS BOTH STATES, so what the filter cannot reach this screen can.
               Asserted against the service's own vocabulary rather than written out again. */
        $this->assertSame(
            [ReturnInspectionQueue::RETURN_REQUESTED, ReturnInspectionQueue::RETURN_APPROVED],
            ReturnInspectionQueue::STATES
        );
    }

    public function test_an_uninspected_line_is_really_held_out_of_stock_when_the_store_requires_inspection(): void
    {
        /*
         * THE THIRD MEASUREMENT, DRIVEN RATHER THAN READ: the rows on this screen are stock, not a
         * record. Asserted through the gate the three restock doors actually consult, so if that
         * gate's answer ever changes this screen's premise fails loudly instead of the sentence in
         * its header quietly becoming false.
         */
        $this->requireInspection(self::STORE_A);

        $eligibility = app(ReturnInspection::class)
            ->restockEligibility(self::STORE_A, 55_001, 101, 0);

        /* `restockEligibility()` answers a THREE-KEY ARRAY and not a bare state — `eligible`,
           `state`, `verdict` — which this case asserted wrongly on its first run. Both the state
           and the boolean are asserted, because the doors act on the boolean and the screen prints
           the state, and `ELIGIBILITY` is the one map that must keep them in step. */
        $this->assertSame(ReturnInspection::INELIGIBLE_INSPECTION_REQUIRED, $eligibility['state']);
        $this->assertFalse($eligibility['eligible']);
        $this->assertFalse(ReturnInspection::ELIGIBILITY[$eligibility['state']]);
        $this->assertNull($eligibility['verdict'], 'nothing was recorded, so there is no verdict to name');

        /* AND THE CONTROL: with the policy off, silence is eligible. Without this half the
           assertion above would pass against a gate that refuses everything. */
        DB::table('order_refund_settings')->where('store_id', self::STORE_A)->delete();

        $permitted = app(ReturnInspection::class)->restockEligibility(self::STORE_A, 55_001, 101, 0);

        $this->assertSame(ReturnInspection::ELIGIBLE_NOT_INSPECTED, $permitted['state']);
        $this->assertTrue($permitted['eligible']);
    }

    /* ───────────────────────────────────────────────────────────────────── WHO MAY WORK IT */

    public function test_the_owning_merchant_sees_their_own_returns(): void
    {
        $order = $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        $this->actAs(self::MERCHANT_A);
        $queue = $this->queue();

        $this->assertTrue($queue['available']);
        $this->assertTrue($queue['readable']);
        $this->assertSame(1, $queue['total_orders']);
        $this->assertSame($order->product_order_id, $queue['orders'][0]['order_reference']);
        $this->assertTrue($queue['orders'][0]['readable']);
        $this->assertSame(1, $queue['orders'][0]['awaiting']);
        $this->assertSame(1, $queue['awaiting_on_this_page']);
    }

    public function test_one_stores_return_is_present_for_its_owner_and_absent_for_the_other(): void
    {
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-ALPHA');
        $this->returnedOrder(self::STORE_B, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-BRAVO');

        /*
         * OPPOSITE OUTCOMES IN ONE CASE. Two separate "the merchant sees a return" assertions would
         * both pass against a handler with no store predicate at all; this one cannot. `Order`
         * carries no `StoreScope` and is in no `scoped_models` list, so the `where('store_id', …)`
         * in `forStore()` is the WHOLE tenancy control here.
         */
        $this->actAs(self::MERCHANT_A);
        $forA = $this->references($this->queue());

        $this->actAs(self::MERCHANT_B);
        $forB = $this->references($this->queue());

        $this->assertSame(['RET-ALPHA'], $forA);
        $this->assertSame(['RET-BRAVO'], $forB);
    }

    public function test_a_store_id_in_the_query_string_is_read_by_nothing(): void
    {
        $this->returnedOrder(self::STORE_B, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-BRAVO');

        $this->actAs(self::MERCHANT_A);

        /* CLAUDE.md names a tenant predicate built from caller-supplied input as this codebase's
           most productive defect class. Three spellings, so a handler reading any of them fails. */
        $queue = $this->queue([
            'store_id' => self::STORE_B,
            'ss_store_id' => self::STORE_B,
            'store' => self::STORE_B,
        ]);

        $this->assertSame([], $this->references($queue));
        $this->assertSame(0, $queue['total_orders']);
    }

    public function test_the_operator_who_has_chosen_a_store_sees_that_stores_returns(): void
    {
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_APPROVED, 'RET-OPS');

        /* Laratrust has no super-admin bypass here: the operator holds no merchant role, so a bare
           `isAbleTo()` would refuse the one principal who legitimately reads every store. */
        $this->actAs(self::OPERATOR);

        $this->assertSame(['RET-OPS'], $this->references($this->queue()));
    }

    public function test_the_operators_admission_comes_from_the_permission_service_and_is_asserted_here(): void
    {
        /*
         * THE PREMISE OF THE CASE ABOVE, AND IT EXISTS BECAUSE A MUTATION SURVIVED ON THE DISPATCH
         * QUEUE. `permits()` there opened with a local `UserPolicy::isOperator()` limb; disabling it
         * changed nothing, because `MerchantPermissions::names()` answers `[WILDCARD]` for an
         * operator itself. CLAUDE.md: *two guards that make each other untestable are not twice as
         * safe — delete one and assert the other.* This screen was built with one gate from the
         * start, so THIS is the assertion that the operator is admitted.
         */
        $this->assertTrue(
            \App\Services\MerchantPermissions::allows(
                User::withoutGlobalScopes()->find(self::OPERATOR),
                'Manage Order',
                self::STORE_A
            ),
            'the permission service no longer admits the platform operator, so the returns worklist '
            . 'locks out the one principal who may read every store — fix the service, do not add a '
            . 'second limb here'
        );

        /* AND IT IS NOT A BLANKET YES: the same service refuses a staff member who holds nothing. */
        $this->assertFalse(
            \App\Services\MerchantPermissions::allows(
                User::withoutGlobalScopes()->find(self::UNPERMITTED_STAFF),
                'Manage Order',
                self::STORE_A
            )
        );
    }

    public function test_the_operator_who_has_chosen_nothing_is_refused_and_never_shown_store_ones_returns(): void
    {
        $this->returnedOrder(self::STORE_ONE, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-SOMEBODY-ELSES');

        $this->actAs(self::OPERATOR_WITH_NO_STORE);

        /* GAP-223(b): `getCurrentStore()` ends in a hard-coded literal 1 for a `super admin`, and
           store 1 belongs to an ordinary merchant. Keyed on its own sentence, which is what tells
           this case apart from the permission refusal — both are a 302 to the dashboard. */
        $this->assertRefused($this->driveQueue(), 'No store is selected.');
    }

    public function test_a_staff_member_holding_nothing_is_refused(): void
    {
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        $this->actAs(self::UNPERMITTED_STAFF);

        $this->assertRefused($this->driveQueue(), 'Permission denied.');
    }

    public function test_a_tenant_root_holding_no_role_is_refused_because_the_door_would_refuse_them(): void
    {
        /*
         * THE SCREEN'S GATE MUST NEVER BE WIDER THAN THE GATE OF THE DOOR WHOSE CONTROLS IT DRAWS.
         * The dispatch queue's first `permits()` carried `WarehouseController::permits()`'s
         * tenant-root limb — `creatorId() === id`, which admits a merchant created before any
         * permission name existed — while `OrderPolicy::allow()` has no such limb: it is
         * operator-first and then `isAbleTo($permission) && sameStore()`. That principal was shown
         * a control on every row and every press answered *"Permission denied."*, which is
         * `P4-F033`'s shape. This screen has no such limb, and this case is what holds it there.
         */
        $order = $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        $this->actAs(self::ROLELESS_MERCHANT);

        $this->assertRefused($this->driveQueue(), 'Permission denied.');

        /* AND THE DOOR AGREES, which is the half that makes this a consistency assertion rather
           than a preference: a change that re-widened the screen would leave this pair
           contradictory and the worklist would offer controls the door declines. */
        $this->assertFalse(
            Auth::guard('web')->user()->can('updateStatus', $order),
            'the inspection door now admits this principal, so the screen may admit them too — '
            . 'change both gates together, never one'
        );
    }

    public function test_a_grant_in_another_store_does_not_work_this_stores_returns(): void
    {
        /*
         * `isAbleTo()` IS STORE-BLIND AND THIS IS THE CASE THAT SAYS SO — written because a mutation
         * replacing `MerchantPermissions::allows($user, …, $storeId)` with
         * `$user->isAbleTo(self::PERMISSION)` SURVIVED the whole roster. Every other authorization
         * case here drives a principal who holds NOTHING, and for one of those the two spellings
         * agree, so the suite had no principal of the one shape that tells them apart.
         *
         * `allPermissions()` unions every role the user holds with no store predicate, so this
         * staff member — granted `Manage Order` in store B, sitting in store A — passes `isAbleTo()`
         * and must not pass this screen. A real multi-store merchant produces exactly this
         * principal.
         */
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-OTHER-BRANCH');

        $this->actAs(self::STAFF_GRANTED_IN_B);

        $this->assertRefused($this->driveQueue(), 'Permission denied.');

        /*
         * AND THE TWO SPELLINGS REALLY DISAGREE FOR THIS PRINCIPAL, which is the premise that makes
         * the refusal above meaningful rather than incidental: without it, a change that made every
         * staff member fail both checks would leave this case green and measuring nothing.
         */
        $principal = User::withoutGlobalScopes()->find(self::STAFF_GRANTED_IN_B);

        $this->assertTrue(
            $principal->isAbleTo('Manage Order'),
            'the store-blind check no longer admits this principal, so this case no longer '
            . 'distinguishes the two gates — find a principal that does, do not delete the case'
        );
        $this->assertFalse(
            \App\Services\MerchantPermissions::allows($principal, 'Manage Order', self::STORE_A),
            'the store-aware check now admits a grant from another store'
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

        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-STAFF');

        $this->actAs(self::PERMITTED_STAFF);

        $this->assertSame(['RET-STAFF'], $this->references($this->queue()));
    }

    public function test_a_customer_session_does_not_reach_the_queue(): void
    {
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        /*
         * GAP-307's shape. The DEFAULT guard is whichever was last signed in, so a handler reading
         * `auth()->user()` would get this Customer — and `isAbleTo()` on a non-Laratrust subject is
         * a FATAL, which once turned 112 storefront tests into 500s.
         */
        $customer = new Customer();
        $customer->forceFill([
            'first_name' => 'Return', 'last_name' => 'Buyer',
            'email' => 'return-queue-buyer@example.test', 'password' => bcrypt('secret'),
            'type' => 'super admin', 'store_id' => self::STORE_A,
        ]);
        $customer->save();

        Auth::guard('web')->logout();

        /*
         * `actingAs($customer, 'customers')` AND NOT `Auth::guard('customers')->login()`, AND THE
         * DIFFERENCE IS THE WHOLE CASE — established by a surviving mutation on the dispatch queue.
         * `actingAs` calls `shouldUse('customers')`, which makes it the DEFAULT guard; a bare
         * `login()` on the named guard leaves `web` the default, so `auth()->user()` answers null
         * either way and a mutation replacing `auth('web')` with `auth()` survives. The fixture has
         * to make it the default for the trap to be real.
         */
        $this->actingAs($customer, 'customers');

        $this->assertRefused($this->driveQueue(), 'Permission denied.');

        /*
         * WHICH HALF OF THE GUARD IS LOAD-BEARING, measured on the dispatch queue's roster rather
         * than assumed: `auth('web')` -> `auth()` SURVIVES, because in production nothing calls
         * `shouldUse()` and the two spell the same thing. What really refuses this principal is
         * `instanceof User`, and removing THAT is caught by the case above — an unguarded Customer
         * carrying `type = 'super admin'` is read as an operator who has chosen no store and the
         * refusal changes to "No store is selected.".
         */
        $this->assertStringContainsString(
            'instanceof User',
            $this->sourceWithoutComments('app/Http/Controllers/OrderReturnQueueController.php'),
            'the class check is gone, so a Customer reaches the permission service'
        );
    }

    /* ─────────────────────────────────────────────────────────────── WHAT THE QUEUE ANSWERS */

    public function test_two_returned_lines_on_one_order_are_two_items_of_work(): void
    {
        /*
         * THE CARDINALITY ARGUMENT, MEASURED. This is the case that decides whether the order list's
         * filter could have stood in for this screen: an order filter counts ORDERS and the work is
         * LINES, and they diverge the moment one order has two returned lines. Recording a verdict
         * for one leaves the other waiting while the order's own row looks identical.
         */
        $order = $this->returnedOrder(
            self::STORE_A,
            ReturnInspectionQueue::RETURN_REQUESTED,
            'RET-TWO',
            [
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 1, 'name' => 'Line A'],
                ['product_id' => 102, 'variant_id' => 7, 'qty' => 2, 'name' => 'Line B'],
            ]
        );

        $this->actAs(self::MERCHANT_A);

        $queue = $this->queue();

        $this->assertSame(1, $queue['total_orders'], 'one order — which is all an order filter can say');
        $this->assertCount(2, $queue['orders'][0]['lines']);
        $this->assertSame(2, $queue['orders'][0]['awaiting'], 'two parcels of goods are two items of work');
        $this->assertSame(2, $queue['awaiting_on_this_page']);

        /* Record ONE of the two. The order stays in the list and its own `return_status` does not
           move, so a filter on that column still answers "1 order" — while the work left is 1. */
        app(ReturnInspection::class)->record(
            self::STORE_A,
            $order->id,
            101,
            0,
            ReturnInspection::VERDICT_RESELLABLE,
            self::MERCHANT_A,
            null,
            null
        );

        $after = $this->queue();

        $this->assertSame(1, $after['total_orders']);
        $this->assertSame(1, $after['orders'][0]['awaiting']);
        $this->assertSame(1, $after['awaiting_on_this_page']);
    }

    public function test_each_line_carries_the_condition_recorded_for_it_and_the_variant_is_not_collapsed(): void
    {
        $order = $this->returnedOrder(
            self::STORE_A,
            ReturnInspectionQueue::RETURN_REQUESTED,
            'RET-COND',
            [
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 1, 'name' => 'Plain'],
                ['product_id' => 101, 'variant_id' => 7, 'qty' => 1, 'name' => 'Plain', 'variant_name' => 'Large'],
            ]
        );

        $inspection = app(ReturnInspection::class);

        /* TWO LINES OF THE SAME PRODUCT, DIFFERENT VARIANTS, OPPOSITE VERDICTS. The gate keys on
           (store, order, product, variant), so a reader that collapsed the variant would show one
           verdict for both — and a merchant would read "damaged" while the goods went back on
           sale. This is the assertion that the queue keys the same way the gate does. */
        $inspection->record(self::STORE_A, $order->id, 101, 0, ReturnInspection::VERDICT_RESELLABLE, self::MERCHANT_A, null, null);
        $inspection->record(self::STORE_A, $order->id, 101, 7, ReturnInspection::VERDICT_DAMAGED, self::MERCHANT_A, null, null);

        $this->actAs(self::MERCHANT_A);

        $lines = $this->queue()['orders'][0]['lines'];

        $this->assertSame(0, $lines[0]['variant_id']);
        $this->assertSame(ReturnInspection::VERDICT_RESELLABLE, $lines[0]['verdict']);
        $this->assertSame(ReturnInspectionQueue::LINE_RESELLABLE, $lines[0]['condition']);

        $this->assertSame(7, $lines[1]['variant_id']);
        $this->assertSame(ReturnInspection::VERDICT_DAMAGED, $lines[1]['verdict']);
        $this->assertSame(ReturnInspectionQueue::LINE_WITHHELD, $lines[1]['condition']);

        $this->assertSame(0, $this->queue()['orders'][0]['awaiting']);
    }

    public function test_a_verdict_filed_under_another_store_is_not_read_onto_this_stores_line(): void
    {
        /*
         * `forOrders()` IS STORE-SCOPED AND THIS IS THE ASSERTION THAT SAYS SO. The batch reader
         * takes a list of order ids, and an id is a number: without the store predicate a row
         * belonging to store B — a drifted `order_id`, a hand-edited database — would be read as
         * this store's verdict and the line would show as inspected when nobody inspected it. The
         * fail direction matters: goods would go back on sale on somebody else's say-so.
         */
        $order = $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-SCOPE');

        DB::table(ReturnInspection::TABLE)->insert([
            'store_id' => self::STORE_B,
            'order_id' => $order->id,
            'product_id' => 101,
            'variant_id' => 0,
            'verdict' => ReturnInspection::VERDICT_RESELLABLE,
            'resellable' => 1,
            'inspected_by' => self::MERCHANT_B,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actAs(self::MERCHANT_A);

        $line = $this->queue()['orders'][0]['lines'][0];

        $this->assertNull($line['verdict'], "another store's verdict was read onto this store's line");
        $this->assertSame(ReturnInspectionQueue::LINE_AWAITING, $line['condition']);
    }

    public function test_the_state_filter_narrows_a_cancelled_return_is_never_listed_and_an_unknown_state_is_ignored(): void
    {
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-ASKED');
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_APPROVED, 'RET-OKAYED');

        /* 3 IS CANCELLED AND IS DELIBERATELY NOT IN `STATES`: a withdrawn return has nothing coming
           back to look at, so listing it would put work in front of a merchant that does not
           exist. Asserted rather than left to the constant, because the constant is what a
           careless edit would widen. */
        $this->returnedOrder(self::STORE_A, 3, 'RET-WITHDRAWN');

        /* And `0` — no return at all — is the overwhelming majority of the table. */
        $this->returnedOrder(self::STORE_A, 0, 'RET-NONE');

        $this->actAs(self::MERCHANT_A);

        $this->assertSame(['RET-OKAYED', 'RET-ASKED'], $this->references($this->queue()));

        $this->assertSame(
            ['RET-ASKED'],
            $this->references($this->queue(['ss_return_state' => ReturnInspectionQueue::RETURN_REQUESTED]))
        );
        $this->assertSame(
            ['RET-OKAYED'],
            $this->references($this->queue(['ss_return_state' => ReturnInspectionQueue::RETURN_APPROVED]))
        );

        /* A CANCELLED RETURN CANNOT BE ASKED FOR EITHER: the asked state is narrowed to `STATES`,
           so `?ss_return_state=3` shows the unfiltered worklist rather than the withdrawn one. */
        $cancelled = $this->queue(['ss_return_state' => 3]);

        $this->assertNull($cancelled['state']);
        $this->assertSame(['RET-OKAYED', 'RET-ASKED'], $this->references($cancelled));

        /*
         * AN EDITED URL IS NOT A REFUSAL. A stale bookmark or a link pasted between colleagues must
         * show the unfiltered worklist rather than an error.
         */
        $unknown = $this->queue(['ss_return_state' => 'somewhere-in-a-van']);

        $this->assertNull($unknown['state']);
        $this->assertSame(['RET-OKAYED', 'RET-ASKED'], $this->references($unknown));
    }

    public function test_the_screen_states_whether_this_store_holds_an_uninspected_line_out_of_stock(): void
    {
        /*
         * THE SAME TABLE MEANS TWO DIFFERENT THINGS DEPENDING ON ONE SETTING, and the screen must
         * say which. With `REQUIRE_INSPECTION` on, every awaiting row is stock the merchant cannot
         * sell; with it off, the rows are a record and nothing is blocked. A worklist that did not
         * say would be read as the stricter one by a cautious merchant and the looser one by a
         * hurried one.
         */
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        $this->actAs(self::MERCHANT_A);

        $this->assertFalse($this->queue()['inspection_required']);

        $this->requireInspection(self::STORE_A);

        $this->assertTrue($this->queue()['inspection_required']);
    }

    public function test_an_order_whose_lines_cannot_be_read_is_not_reported_as_nothing_to_inspect(): void
    {
        /*
         * A READ FAILURE IS NOT AN EMPTY LINE SET. The restock gate will still be asked about this
         * order's lines, so answering "nothing to inspect" would be a positive answer to a question
         * that could not be asked — which is the mistake `ShipmentState::ORDER_UNREADABLE` exists
         * to prevent one surface further out.
         */
        $order = $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-BROKEN');

        $order->product_json = 'not json at all';
        $order->save();

        $this->actAs(self::MERCHANT_A);

        $row = $this->queue()['orders'][0];

        $this->assertFalse($row['readable'], 'an unreadable line set was reported as an empty one');
        $this->assertSame([], $row['lines']);
        $this->assertSame(0, $row['awaiting']);

        /* AND AN ORDER WITH NO LINES AT ALL IS READABLE AND EMPTY, which is the other fact and must
           not collapse into the one above. Without this half, `readable` could be hard-coded false
           and the case would still pass. */
        $order->product_json = json_encode([]);
        $order->save();
        (new Order())->flushCache();

        $empty = $this->queue()['orders'][0];

        $this->assertTrue($empty['readable']);
        $this->assertSame([], $empty['lines']);
    }

    public function test_the_screen_states_the_absence_when_the_table_is_not_installed(): void
    {
        /*
         * No production migration is authorised for `RET-002`, so on a real installation
         * `order_return_inspections` is absent. `RefreshDatabase` creates it, which makes that
         * branch unreachable unless a test DROPS it.
         *
         * `available => false` IS NOT "no returns". An empty worklist with no explanation is a
         * confident lie, which is the whole reason the flag exists.
         */
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED);

        Schema::drop(ReturnInspection::TABLE);

        $this->actAs(self::MERCHANT_A);
        $queue = $this->queue();

        $this->assertFalse($queue['available']);
        $this->assertFalse($queue['readable']);
        $this->assertSame([], $queue['orders']);

        /*
         * THE PROMISED SHAPE SURVIVES THE ABSENCE. A caller handed a value missing the keys it was
         * promised is how a screen starts guessing; the dispatch queue's roster proved this is the
         * only path on which the initialiser is observable, because the readable path repopulates
         * every key.
         */
        $this->assertSame(0, $queue['total_orders']);
        $this->assertSame(0, $queue['awaiting_on_this_page']);
        $this->assertSame(0, $queue['pages']);
        $this->assertFalse($queue['inspection_required']);

        /*
         * AND NOTHING IS LOGGED AS A FAULT. Removing the `available()` short-circuit leaves the
         * behaviour identical — the query throws and the `catch` answers the same empty value — so
         * the check looks like dead weight. It is not: without it every page view on an
         * installation where the feature is off writes a warning, and a log full of a deliberate
         * configuration is a log nobody reads. A feature that is OFF is not an error.
         */
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->never();

        $this->driveQueue();
    }

    public function test_the_second_page_carries_the_rest_and_the_filter_travels_with_it(): void
    {
        for ($i = 1; $i <= 26; $i++) {
            $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-P-' . $i);
        }

        /* One order in the other state, so the filtered total differs from the unfiltered one and a
           pager that ignored the filter would be visible. */
        $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_APPROVED, 'RET-OKAYED');

        $this->actAs(self::MERCHANT_A);

        $filter = ['ss_return_state' => ReturnInspectionQueue::RETURN_REQUESTED];

        $first = $this->queue($filter);
        $second = $this->queue($filter + ['page' => 2]);

        $this->assertSame(26, $first['total_orders']);
        $this->assertCount(25, $first['orders']);
        $this->assertCount(1, $second['orders']);
        $this->assertSame(2, $second['pages']);
        $this->assertSame(['RET-P-1'], $this->references($second), 'newest first, so the oldest is last');

        /* No order appears on both pages, which is the property a wrong offset breaks silently. */
        $this->assertSame(
            [],
            array_intersect($this->references($first), $this->references($second))
        );
    }

    public function test_a_condition_is_recorded_from_the_worklist_through_the_existing_door(): void
    {
        /*
         * THE JOURNEY END TO END, AND THE POINT IS THE ABSENCE OF A SECOND WRITER. The worklist's
         * per-line control posts to `order.return.inspection` — the route that already existed, with
         * `OrderPolicy::updateStatus` checked inside the handler, the verdict vocabulary read from
         * `ReturnInspection::VERDICTS`, the "that item is not on this order" refusal, the upsert and
         * the audit entry all unchanged. If this slice had grown a writer of its own it would have
         * had to re-earn every one of those.
         */
        $order = $this->returnedOrder(self::STORE_A, ReturnInspectionQueue::RETURN_REQUESTED, 'RET-JOURNEY');

        $this->actAs(self::MERCHANT_A);

        $line = $this->queue()['orders'][0]['lines'][0];

        $this->assertSame(ReturnInspectionQueue::LINE_AWAITING, $line['condition']);

        $recorded = app(\App\Http\Controllers\OrderController::class)->order_return_inspection(
            Request::create('/order-return-inspection', 'POST', [
                'id' => $order->id,
                'product_id' => $line['product_id'],
                'variant_id' => $line['variant_id'],
                'verdict' => ReturnInspection::VERDICT_DAMAGED,
            ])
        );

        $this->assertSame(200, $recorded->getStatusCode(), 'the door refused: ' . $recorded->getContent());

        /* AND THE WORKLIST AGREES IMMEDIATELY, which is the half that makes the two one journey
           rather than two features: the line leaves the awaiting set and says why. */
        $after = $this->queue()['orders'][0];

        $this->assertSame(0, $after['awaiting']);
        $this->assertSame(ReturnInspectionQueue::LINE_WITHHELD, $after['lines'][0]['condition']);
        $this->assertSame(ReturnInspection::VERDICT_DAMAGED, $after['lines'][0]['verdict']);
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

    /**
     * @param  array<string, mixed>  $query
     */
    private function driveQueue(array $query = [])
    {
        $request = Request::create('/order-return-queue', 'GET', $query);

        /*
         * THE REQUEST IS BOUND INTO THE CONTAINER AS WELL AS PASSED, AND A SURVIVING MUTATION IS
         * WHY. Driving the handler directly means `$request` is a local object while the `request()`
         * helper and the `Request` facade still answer with the container's — an empty one here. So
         * a handler that read its store from `request()->query('store_id')` instead of from the
         * operator selection was INVISIBLE to the case that exists to forbid exactly that: the
         * mutation passed, because the global request carried no `store_id` to read.
         *
         * Binding it closes the hole for every spelling at once rather than for the one that was
         * mutated, which is this project's rule about enumerating the safe set: the handler is now
         * driven with ONE request, whichever way it asks for it.
         */
        app()->instance('request', $request);

        return app(OrderReturnQueueController::class)->index($request);
    }

    /**
     * The handler's own answer about the worklist.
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
        return array_values(array_map(
            static fn ($row) => (string) $row['order_reference'],
            $queue['orders']
        ));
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

    private function requireInspection(int $storeId): void
    {
        DB::table('order_refund_settings')->insert([
            'store_id' => $storeId,
            'name' => RefundPolicy::REQUIRE_INSPECTION,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * An order with goods coming back.
     *
     * @param  list<array<string, mixed>>|null  $lines
     */
    private function returnedOrder(
        int $storeId,
        int $returnStatus,
        ?string $reference = null,
        ?array $lines = null
    ): Order {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => $reference ?? ('RET-' . $storeId . '-' . DB::table('orders')->count()),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode($lines ?? [
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 1, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
            ]),
            'product_id' => '101',
            'final_price' => 10, 'product_price' => 10, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'return_status' => $returnStatus,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'ra@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'rb@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'rop@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => self::STORE_A, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* An operator who has selected NOTHING. `getCurrentStore()` hands this principal the
                   literal 1, which is an ordinary merchant's tenant (GAP-223(b)). */
                'id' => self::OPERATOR_WITH_NO_STORE, 'name' => 'Operator two',
                'email' => 'rop2@example.test',
                'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
                'current_store' => null, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* A TENANT ROOT WHO HOLDS NO ROLE — the principal `WarehouseController::permits()`
                   deliberately admits and this screen deliberately does not. */
                'id' => self::ROLELESS_MERCHANT, 'name' => 'Merchant C', 'email' => 'rc@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::UNPERMITTED_STAFF, 'name' => 'Packer', 'email' => 'rpk@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::PERMITTED_STAFF, 'name' => 'Inspector', 'email' => 'rin@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* GRANTED IN STORE B, SITTING IN STORE A. See the constant's own note. */
                'id' => self::STAFF_GRANTED_IN_B, 'name' => 'Branch inspector',
                'email' => 'rbi@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_B, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            /* The merchants' own role, GLOBAL (null store), which is the shape a real merchant gets
               and the shape `MerchantPermissions::names()` counts in every store. */
            [
                'id' => 32, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
                'store_id' => null, 'created_by' => null,
                'created_at' => now(), 'updated_at' => now(),
            ],
            /* The inspector's role, STORE-SCOPED, so the store-aware limb is really exercised: a
               second null-store role would pass for any store and prove nothing. */
            [
                'id' => 33, 'name' => 'inspector', 'display_name' => 'inspector', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            /* THE SAME PERMISSION, SCOPED TO THE OTHER STORE. This is the row that makes
               `isAbleTo()` and `MerchantPermissions::allows()` give different answers. */
            [
                'id' => 35, 'name' => 'branch-inspector', 'display_name' => 'branch-inspector',
                'guard_name' => 'web', 'store_id' => self::STORE_B, 'created_by' => self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
        DB::table('permissions')->insert([
            'id' => 34, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert([
            ['permission_id' => 34, 'role_id' => 32],
            ['permission_id' => 34, 'role_id' => 33],
            ['permission_id' => 34, 'role_id' => 35],
        ]);
        DB::table('role_user')->insert([
            ['role_id' => 32, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 32, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
            ['role_id' => 33, 'user_id' => self::PERMITTED_STAFF, 'user_type' => User::class],
            ['role_id' => 35, 'user_id' => self::STAFF_GRANTED_IN_B, 'user_type' => User::class],
        ]);

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Return', 'last_name' => 'Shopper',
            'email' => 'rshopper@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
