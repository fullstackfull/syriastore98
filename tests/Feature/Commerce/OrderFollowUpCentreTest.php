<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderFollowUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `ORD-009` — THE "NEEDS FOLLOW-UP" CENTRE.
 * =================================================================================================
 *
 *     ORD-009  مركز «يحتاج متابعة».
 *
 * `OrderController::orderAttentionCounts()` put three BADGE COUNTS on the order list and nothing
 * gathered them; `StoreFinanceController`'s `needs_follow_up` is a COD-capture count and
 * `recovery_queue` is Phase 05 marketing. So this is the first screen that answers *which* orders
 * are waiting on the merchant and *why*.
 *
 * THE FILE IS ORGANISED AROUND THE FOUR WAYS THIS COULD BE WRONG:
 *
 *   1. THE REASONS ARE WRONG      -> each of the five, in both directions, against a real row
 *   2. THE QUERY LOSES A ROW      -> the SQL is a SUPERSET of the engine's answer, asserted over
 *                                    every status value the column can hold. This is the one that
 *                                    would be invisible: a screen that silently omits the orders
 *                                    it exists for reads as "nothing needs following up".
 *   3. IT INVENTED A BUSINESS RULE -> no age threshold anywhere, and no second normalisation of the
 *                                    free-text `payment_status` column
 *   4. IT IS NOT REACHABLE OR NOT SAFE -> the real route as a merchant, the menu entry, the
 *                                    permission, the tenancy
 */
class OrderFollowUpCentreTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    // (1) THE FIVE REASONS, IN BOTH DIRECTIONS
    // =============================================================================================

    public function test_a_return_request_needs_follow_up_whatever_the_order_status(): void
    {
        /*
         * DELIVERED, WHICH IS THE WHOLE POINT. A return is requested on an order that has already
         * arrived, so a reason gated on the fulfilment column would have hidden EVERY return
         * request in the shop. The first draft of `reasonsFor()` asked this inside the
         * `if (! $closed)` block; this case is why it does not.
         */
        $delivered = (object) [
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'payment_status' => 'Paid',
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
        ];

        $this->assertSame(
            [OrderFollowUp::RETURN_REQUESTED],
            OrderFollowUp::reasonsFor($delivered),
            'a customer is waiting for an answer about a return on a DELIVERED order, which is the '
            . 'normal case. Excluding delivered orders would hide every return request there is.'
        );

        /* And an ANSWERED request is not waiting: 2 is approve, 3 is cancel. */
        foreach ([0, 2, 3] as $answered) {
            $this->assertSame(
                [],
                OrderFollowUp::reasonsFor((object) [
                    'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
                    'payment_status' => 'Paid',
                    'return_status' => $answered,
                ]),
                "return_status $answered is a recorded decision, not a request waiting for one."
            );
        }
    }

    public function test_a_pending_order_is_awaiting_confirmation_and_a_moving_one_is_not(): void
    {
        $this->assertSame(
            [OrderFollowUp::AWAITING_CONFIRMATION],
            OrderFollowUp::reasonsFor($this->row(FulfilmentStateMachine::PENDING))
        );

        /*
         * AND AN UNSET STATUS IS PENDING, NOT UNREADABLE. `stateOf(null)` returns PENDING by its
         * own first line and `orders.delivered_status` is declared `->default(0)`. A draft of
         * `reasonsFor()` guarded against an empty column out of a worry that a fresh order would
         * be reported as unreadable; the worry was unfounded and the guard also excluded an empty
         * STRING, which only an explicit writer can store and which is the same hazard as `-`.
         */
        $this->assertSame(
            [OrderFollowUp::AWAITING_CONFIRMATION],
            OrderFollowUp::reasonsFor($this->row(null)),
            'a brand-new order with no status recorded is awaiting confirmation, not unreadable.'
        );

        foreach ([
            FulfilmentStateMachine::STATE_CONFIRMED,
            FulfilmentStateMachine::STATE_PICKED_UP,
            FulfilmentStateMachine::STATE_SHIPPED,
            FulfilmentStateMachine::STATE_DELIVERED,
            FulfilmentStateMachine::STATE_PRE_ORDER,
        ] as $moving) {
            $this->assertSame(
                [],
                OrderFollowUp::reasonsFor($this->row($moving)),
                "status $moving is moving or finished, so nothing is waiting on the merchant. A "
                . 'centre that listed every order would be the order list with a worrying name.'
            );
        }
    }

    /**
     * A CLOSED ORDER NEEDS NOTHING — and this case is now the ONLY thing asserting it.
     *
     * `reasonsFor()` had an `if (! $closed)` guard wrapping its two state branches. The mutation
     * harness showed the guard was INERT — `TERMINAL` is `[2, 3]` and those branches match `0` and
     * `7`, disjoint sets — so it was removed rather than left as a comment that looks like a
     * control. The structure therefore no longer excludes terminal states for you: a NEW reason
     * whose predicate could match a cancelled or returned order must ask about closure itself, and
     * this case is what will say so.
     */
    public function test_a_closed_order_needs_nothing(): void
    {
        foreach (FulfilmentStateMachine::TERMINAL as $closed) {
            $this->assertSame(
                [],
                OrderFollowUp::reasonsFor($this->row($closed)),
                "status $closed is TERMINAL -- the order is over, so nothing is waiting."
            );
        }
    }

    public function test_partially_paid_needs_follow_up_and_a_contradiction_is_named_as_well(): void
    {
        $this->assertSame(
            [OrderFollowUp::PARTIALLY_PAID],
            OrderFollowUp::reasonsFor($this->row(FulfilmentStateMachine::STATE_PARTIALLY_PAID, 'Unpaid')),
            'the SCHEMA says the payment is incomplete -- value 7 in a column that also carries a '
            . 'fulfilment state and an order type (ORD-003). No reading of the free-text payment '
            . 'column is involved.'
        );

        /*
         * BOTH REASONS, NOT THE FIRST ONE. Collapsing to one would hide the contradiction behind
         * the ordinary case, and the contradiction is the one with money on the other side of it.
         */
        $this->assertSame(
            [OrderFollowUp::PAYMENT_CONTRADICTS, OrderFollowUp::PARTIALLY_PAID],
            OrderFollowUp::reasonsFor($this->row(FulfilmentStateMachine::STATE_PARTIALLY_PAID, 'paid')),
            'the order status says part of the payment is outstanding while the payment record '
            . 'says it is paid. One of the two is wrong and a merchant must look.'
        );

        /* Case-insensitively, through the one comparison `OrderStateDimensions` owns. */
        $this->assertContains(
            OrderFollowUp::PAYMENT_CONTRADICTS,
            OrderFollowUp::reasonsFor($this->row(FulfilmentStateMachine::STATE_PARTIALLY_PAID, 'PAID'))
        );
    }

    /**
     * AN UNREADABLE STATUS, WHICH IS THE REASON A MERCHANT COULD NOT HAVE FOUND ANY OTHER WAY.
     *
     * `Api\ApiController` writes the literal `-` into this column, and every state machine here
     * deliberately PERMITS such a row rather than stranding it — so no automatic step will ever
     * move it and nothing in the product said so.
     */
    public function test_a_status_no_machine_can_read_needs_a_human(): void
    {
        foreach (['-', 'shipped', '99', ''] as $unreadable) {
            $this->assertSame(
                [OrderFollowUp::STATE_UNREADABLE],
                OrderFollowUp::reasonsFor($this->row($unreadable)),
                "delivered_status `$unreadable` cannot be named by FulfilmentStateMachine::"
                . 'stateOf(), so no workflow will move this order. It needs a human by '
                . 'construction.'
            );
        }

        $this->assertNull(
            FulfilmentStateMachine::stateOf('-'),
            'THE PREMISE, re-measured rather than quoted: `-` really is unreadable to the machine.'
        );
    }

    /** The urgency order is the class's own, so the screen and the engine cannot disagree. */
    public function test_the_reasons_are_returned_in_the_declared_urgency_order(): void
    {
        $this->assertSame(
            [
                OrderFollowUp::STATE_UNREADABLE,
                OrderFollowUp::PAYMENT_CONTRADICTS,
                OrderFollowUp::RETURN_REQUESTED,
                OrderFollowUp::PARTIALLY_PAID,
                OrderFollowUp::AWAITING_CONFIRMATION,
                OrderFollowUp::AWAITING_PREPARATION,
            ],
            OrderFollowUp::REASONS
        );

        /* A row carrying three of them comes back in that order and not in discovery order. */
        $this->assertSame(
            [
                OrderFollowUp::PAYMENT_CONTRADICTS,
                OrderFollowUp::RETURN_REQUESTED,
                OrderFollowUp::PARTIALLY_PAID,
            ],
            OrderFollowUp::reasonsFor((object) [
                'delivered_status' => FulfilmentStateMachine::STATE_PARTIALLY_PAID,
                'payment_status' => 'Paid',
                'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            ])
        );
    }

    /** Every reason has a heading AND a next step. A reason with no action is a worry, not a task. */
    public function test_every_reason_is_named_and_says_what_to_do(): void
    {
        foreach (OrderFollowUp::REASONS as $reason) {
            $this->assertNotSame($reason, OrderFollowUp::label($reason),
                "the reason `$reason` falls through to its raw key, so the screen prints a "
                . 'programmer\'s identifier at a merchant.');
            $this->assertNotSame('', OrderFollowUp::guidance($reason),
                "the reason `$reason` tells a merchant something is wrong and not what to do, "
                . 'which is a worry rather than a task.');
        }
    }

    // =============================================================================================
    // (2) THE QUERY IS A SUPERSET OF THE ENGINE'S ANSWER
    // =============================================================================================

    /**
     * THE MOST IMPORTANT CASE IN THIS FILE, because its failure mode is silence.
     *
     * The screen's SQL predicate and its PHP authority are two expressions of the same idea, and
     * two definitions of "needs follow-up" can silently disagree. A row the SQL drops is a row the
     * merchant never sees — and the screen then reads *"nothing needs following up"*, which is the
     * exact opposite of the truth and gives no hint that anything is missing.
     *
     * So every value the column can hold is seeded as a real order and the two are compared: for
     * each one, if the authority says it needs follow-up then the query must have offered it.
     */
    public function test_the_query_offers_every_row_the_engine_would_keep(): void
    {
        /*
         * NO `null` IN THIS LIST, AND THE REASON IS A PREMISE WORTH STATING RATHER THAN A GAP.
         * `create_orders_table` declares `$table->integer('delivered_status')->default(0)` -- NOT
         * NULL -- so a NULL row cannot be inserted at all; the first version of this sweep tried
         * and the database refused it. The engine's handling of `null` is asserted directly in
         * `test_a_pending_order_is_awaiting_confirmation_and_a_moving_one_is_not()`, where no
         * insert is involved, and the query's `orWhereNull` clause is therefore DEFENSIVE rather
         * than reachable -- which `test_the_null_clause_is_defensive_and_says_so()` records so
         * that a reader does not take it for dead code and delete it.
         */
        $values = [
            0, 1, 2, 3, 4, 5, 6, 7, 8, '-', '', '99', 'shipped',
        ];

        $expected = [];

        foreach ($values as $index => $value) {
            $order = $this->makeOrder($this->store, [
                'delivered_status' => $value,
                'payment_status' => 'Unpaid',
                'product_order_id' => 'STATUS-' . $index,
                'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                    'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
            ]);

            if (OrderFollowUp::needsFollowUp($order->fresh())) {
                $expected[] = (int) $order->id;
            }
        }

        /* A return request on a DELIVERED order, which the status predicate alone excludes. */
        $returned = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'payment_status' => 'Paid',
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            'product_order_id' => 'RETURN-REQ',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);
        $expected[] = (int) $returned->id;

        $this->assertNotEmpty($expected, 'the premise: some of these rows must need follow-up, or '
            . 'this case would pass against a query that returns nothing.');

        $body = $this->openTheCentre();

        $missing = [];

        foreach ($expected as $id) {
            if (! str_contains($body, 'data-ss-followup-order="' . $id . '-')) {
                $missing[] = $id;
            }
        }

        $this->assertSame([], $missing,
            'the SQL predicate dropped an order the engine says needs follow-up. The screen then '
            . 'tells the merchant nothing is waiting, which is the opposite of the truth and the '
            . 'one failure here that is completely silent.');
    }

    /** And a healthy order is NOT listed, or the centre is just the order list. */
    public function test_a_healthy_order_is_not_listed(): void
    {
        $healthy = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::STATE_SHIPPED,
            'payment_status' => 'Paid',
            'product_order_id' => 'HEALTHY',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $body = $this->openTheCentre();

        $this->assertStringNotContainsString('data-ss-followup-order="' . $healthy->id . '-', $body);
        $this->assertStringContainsString('Nothing needs following up', $body,
            'with only a healthy order in the store the screen must say so rather than render '
            . 'five empty tables.');
    }

    /** A row appears under EVERY reason that applies, and the groups are the engine's order. */
    public function test_the_screen_groups_a_row_under_every_reason_it_carries(): void
    {
        $order = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            'payment_status' => 'Paid',
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            'product_order_id' => 'MULTI',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $body = $this->openTheCentre();

        foreach ([
            OrderFollowUp::PAYMENT_CONTRADICTS,
            OrderFollowUp::RETURN_REQUESTED,
            OrderFollowUp::PARTIALLY_PAID,
        ] as $reason) {
            $this->assertStringContainsString('data-ss-followup-group="' . $reason . '"', $body,
                "the group for `$reason` is absent");
            $this->assertStringContainsString(
                'data-ss-followup-order="' . $order->id . '-' . $reason . '"',
                $body,
                "the order is not listed under `$reason`. Showing it under only the first reason "
                . 'hides the contradiction behind the ordinary case.'
            );
        }

        $this->assertStringNotContainsString(
            'data-ss-followup-group="' . OrderFollowUp::AWAITING_CONFIRMATION . '"',
            $body,
            'a group with no rows must not be drawn as an empty table.'
        );

        /* The most urgent group is printed first. */
        $this->assertLessThan(
            strpos($body, 'data-ss-followup-group="' . OrderFollowUp::PARTIALLY_PAID . '"'),
            strpos($body, 'data-ss-followup-group="' . OrderFollowUp::PAYMENT_CONTRADICTS . '"'),
            'the groups must be printed in OrderFollowUp::REASONS order, most urgent first.'
        );
    }

    // =============================================================================================
    // (3) IT INVENTED NO BUSINESS RULE
    // =============================================================================================

    /**
     * NO AGE THRESHOLD ANYWHERE, AND NO SECOND READING OF THE FREE-TEXT PAYMENT COLUMN.
     *
     * Both are things `CLAUDE.md` §2 and `OrderStateDimensions` reserve to the owner, and both are
     * the obvious implementation — so the absence is asserted rather than left to discipline.
     * Comments are STRIPPED first: this class's own docblocks argue at length about thresholds and
     * about `'Unpaid'`, and a census that reads prose about the thing it measures is satisfied by
     * that prose. `CLAUDE.md` records that trap firing eight times.
     */
    public function test_no_age_threshold_and_no_payment_vocabulary_was_invented(): void
    {
        $engine = $this->sourceWithoutComments(base_path('app/Support/Orders/OrderFollowUp.php'));
        $door = $this->sourceWithoutComments(base_path('app/Http/Controllers/OrderFollowUpController.php'));

        foreach (['subDays', 'subHours', 'subWeeks', 'addDays', 'diffInDays', 'olderThan'] as $clock) {
            foreach (['OrderFollowUp' => $engine, 'OrderFollowUpController' => $door] as $name => $code) {
                $this->assertStringNotContainsString($clock, $code,
                    "$name uses `$clock`, so an order is being judged late by an age this project "
                    . 'never approved. A merchant selling made-to-order furniture and one selling '
                    . 'sandwiches do not share a threshold; CLAUDE.md puts business rules in the '
                    . 'escalate set. Every row carries its age and the merchant decides.');
            }
        }

        /*
         * AND THE PAYMENT COLUMN IS NOT RE-NORMALISED. `payment_status` is written in the tree as
         * `success`, `succeeded`, `Succeeded`, `paid`, `Paid`, `Unpaid`, `unpaid`, `pending`,
         * `Pending`, `Approved` and `cancelled` -- eleven spellings of four or five ideas -- and
         * `OrderStateDimensions::forStatus()` returns it VERBATIM because *"normalising a
         * free-text payment column is an owner decision, not a projection"*. A reason keyed on
         * `'Unpaid'` here would MISS `unpaid`, which the tree really writes, while reporting
         * confidently that nothing is awaiting payment.
         */
        foreach (["'Unpaid'", "'unpaid'", "'Paid'", "'success'", "'Pending'"] as $literal) {
            $this->assertStringNotContainsString($literal, $engine,
                "OrderFollowUp names the payment literal $literal, which is a second "
                . 'normalisation of a free-text column. The one case-insensitive comparison this '
                . 'project permits belongs to OrderStateDimensions, and PAYMENT_CONTRADICTS reads '
                . 'it from there.');
        }
    }

    /** THIS SCREEN WRITES NOTHING. A GET, and the class declares no other verb. */
    public function test_the_centre_is_read_only(): void
    {
        $door = $this->sourceWithoutComments(base_path('app/Http/Controllers/OrderFollowUpController.php'));

        foreach (['->update(', '->insert(', '->delete(', '->save(', '->increment(', '->decrement('] as $write) {
            $this->assertStringNotContainsString($write, $door,
                "the follow-up centre performs `$write`. It reports what is waiting; the controls "
                . 'live on the order, where FulfilmentStateMachine decides which moves are legal. '
                . 'A second set of status buttons here would be a second definition of that.');
        }

        $this->assertCount(
            1,
            collect(app('router')->getRoutes()->getRoutes())
                ->filter(static fn ($route) => $route->uri() === 'order-follow-up')
                ->all(),
            'declared more than once: a later declaration REPLACES an earlier one for the same '
            . 'method and URI, silently dropping the earlier middleware.'
        );

        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(static fn ($route) => $route->uri() === 'order-follow-up');

        $this->assertSame(['GET', 'HEAD'], $route->methods());
    }

    // =============================================================================================
    // (4) REACHABLE, PERMITTED, AND SCOPED
    // =============================================================================================

    /** THE MENU NAMES IT. A screen nothing links to is not delivered. */
    public function test_the_menu_offers_the_centre(): void
    {
        $listener = $this->sourceWithoutComments(base_path('app/Listeners/CompanyMenuListener.php'));

        $this->assertStringContainsString("'route' => 'order.followup'", $listener,
            'the screen is built, guarded and reachable by nobody. E13/D-32 records '
            . 'OrderReplacement shipping fully tested with no view rendering a trigger for any of '
            . 'it, which is the same failure.');
        $this->assertStringContainsString("'name' => 'order-follow-up'", $listener);
    }

    /** No `Manage Order`, no screen — and the refusal is a REASON, not a status code. */
    public function test_a_merchant_without_manage_order_is_refused(): void
    {
        $staff = $this->makeMerchant();
        $staffStore = $this->makeStore($staff, ['default_language' => 'en']);
        $staff->current_store = $staffStore->id;
        /* NOT the tenant root: `creatorId() === id` is a deliberate pass in this controller, so a
           principal whose own `created_by` points elsewhere is the only way to measure the
           permission clause. */
        $staff->type = 'staff';
        $staff->created_by = $this->merchant->id;
        $staff->save();
        $staff = User::find($staff->id);

        $this->assertFalse($staff->isAbleTo('Manage Order'), 'the premise: no Manage Order');
        $this->assertNotSame((int) $staff->id, (int) $staff->creatorId(),
            'the premise: this principal is not the root of their own tenant, or the owner clause '
            . 'would admit them and this case would measure nothing.');

        $this->actingAs($staff)->get(route('order.followup'))
            ->assertSessionHas('error', __('Permission denied.'));
    }

    /** ANOTHER STORE'S ORDERS ARE NOT LISTED. There is no global scope to fall back on. */
    public function test_the_centre_lists_only_this_stores_orders(): void
    {
        $foreignStore = $this->makeStore($this->makeMerchant());

        $foreign = $this->makeOrder($foreignStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'FOREIGN',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $mine = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'MINE',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $this->assertTrue(
            OrderFollowUp::needsFollowUp($foreign->fresh()),
            'the premise: the foreign order really does need follow-up, so its absence below is '
            . 'the tenancy predicate and not the reason engine.'
        );

        $body = $this->openTheCentre();

        $this->assertStringContainsString('data-ss-followup-order="' . $mine->id . '-', $body);
        $this->assertStringNotContainsString('data-ss-followup-order="' . $foreign->id . '-', $body,
            'another store\'s order is on this merchant\'s follow-up screen. `Order` is in neither '
            . 'config/tenancy.php\'s scoped_models nor under any global scope, so the '
            . 'where(store_id) in candidates() is the whole control.');
        $this->assertStringNotContainsString('FOREIGN', $body);
    }

    /**
     * AN OPERATOR WHO HAS CHOSEN NO STORE SEES NO SCREEN — rather than STORE 1's order book.
     *
     * THIS IS THE OPERATOR'S BRANCH AND NOT A MERCHANT'S, which the first version of this case got
     * wrong. For a merchant with `current_store` empty, `getCurrentStore()` falls back to
     * `Store::where('created_by', $user->id)->first()` and returns their OWN store — correct
     * behaviour, and no refusal. The refusal exists for the platform operator, for whom the same
     * helper `return 1;` — a LITERAL store id — so without
     * `OperatorStoreSelection::reportStoreId()`'s guard an operator who has selected nothing would
     * be shown whichever merchant happens to be store 1, presented as a selection they made.
     */
    public function test_an_operator_who_has_chosen_no_store_is_refused_rather_than_shown_store_one(): void
    {
        $operator = $this->makeMerchant();
        $operator->type = 'super admin';
        $operator->current_store = null;
        $operator->save();
        $operator = User::find($operator->id);

        $this->assertTrue(
            \App\Policies\UserPolicy::isOperator($operator),
            'the premise: this principal is the platform operator, or the guard under test is not '
            . 'the one being exercised.'
        );

        $this->actingAs($operator)->get(route('order.followup'))
            ->assertSessionHas('error', __('No store is selected.'));
    }

    /**
     * THE `orWhereNull` CLAUSE IS DEFENSIVE, AND SAYING SO IS THE POINT.
     *
     * `delivered_status` is NOT NULL today, so that clause can match nothing — which makes it look
     * exactly like dead code a tidy-up should remove. It must not be removed: SQL's `NOT IN` is
     * UNKNOWN for a NULL operand, so if the column were ever made nullable the predicate would
     * silently drop every NULL row while `stateOf(null)` answers PENDING, i.e. the authority says
     * "needs follow-up" and the query never offers it. That is the three-valued-logic hole, and it
     * would hide precisely the orders this screen exists for.
     *
     * So this asserts BOTH halves: the column is NOT NULL now, and the clause is present anyway.
     */
    public function test_the_null_clause_is_defensive_and_says_so(): void
    {
        /* Asked of the database rather than of the migration file, because the migrations are not
           the schema -- CLAUDE.md records a claim about `delivery_boys` that a dump refuted. */
        $failed = false;

        try {
            DB::table('orders')->insert([
                'product_order_id' => 'NULL-STATUS-PROBE',
                'store_id' => $this->store->id,
                'delivered_status' => null,
            ]);
        } catch (\Throwable) {
            $failed = true;
        }

        $this->assertTrue(
            $failed,
            'PREMISE: `orders.delivered_status` accepts NULL now. If that is a deliberate schema '
            . 'change, the sweep above should seed a NULL row and this case should be rewritten '
            . 'to assert the query really offers it.'
        );

        $this->assertStringContainsString(
            "orWhereNull('delivered_status')",
            $this->sourceWithoutComments(base_path('app/Http/Controllers/OrderFollowUpController.php')),
            'the defensive NULL clause was removed. It matches nothing today, which is exactly why '
            . 'it reads as dead code -- but SQL `NOT IN` is UNKNOWN for a NULL operand, so without '
            . 'it a nullable column would silently hide every unset-status order from the one '
            . 'screen that exists to surface them.'
        );
    }

    /** An order with no recorded date is shown as an absence, never as a guessed one. */
    public function test_an_order_with_no_date_is_listed_without_a_fabricated_one(): void
    {
        $order = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'order_date' => null,
            'product_order_id' => 'NODATE',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        /* The column really is empty, whatever a creating hook may do. */
        DB::table('orders')->where('id', $order->id)->update(['order_date' => null]);

        $body = $this->openTheCentre();

        $this->assertStringContainsString('data-ss-followup-order="' . $order->id . '-', $body,
            'an order with no recorded date still needs following up -- more so, not less.');
        $this->assertStringContainsString('Not recorded', $body,
            '`order_date` is nullable and an absent date is an absence. Guessing one from '
            . '`created_at` would be the fabrication Order::orderSourceLabel() refuses for a NULL '
            . 'source.');
    }

    // =============================================================================================
    // (7) AWAITING PREPARATION -- `ORD-003`'s fourth dimension, which this screen was blind to
    // =============================================================================================

    /**
     * A CONFIRMED ORDER NOBODY HAS STARTED PREPARING IS WORK WAITING ON THIS MERCHANT.
     *
     * Until `ORD-008` created `order_fulfilment_stages` (2026-11-29) there was no way to know, and
     * `STATE_CONFIRMED` sat in the controller's `NO_REASON_STATES` -- so a confirmed order was
     * excluded from the superset query and could never appear here however long it sat.
     *
     * The predicate asks about ONE non-terminal state, so the closure invariant the class docblock
     * demands of a new reason ("A NEW REASON MUST ASK ABOUT CLOSURE ITSELF") is satisfied by
     * construction: a cancelled, returned or delivered order is not `confirmed`.
     */
    public function test_a_confirmed_order_nobody_has_picked_is_awaiting_preparation(): void
    {
        $order = $this->row(FulfilmentStateMachine::STATE_CONFIRMED);
        $order->fulfilment_stage = FulfilmentStage::NOT_STARTED;

        $this->assertContains(
            OrderFollowUp::AWAITING_PREPARATION,
            OrderFollowUp::reasonsFor($order)
        );
    }

    /**
     * ... and an order already picked or packed is NOT, because somebody is working on it.
     */
    public function test_an_order_already_being_prepared_is_not_listed(): void
    {
        foreach ([FulfilmentStage::PICKED, FulfilmentStage::PACKED] as $stage) {
            $order = $this->row(FulfilmentStateMachine::STATE_CONFIRMED);
            $order->fulfilment_stage = $stage;

            $this->assertSame(
                [],
                OrderFollowUp::reasonsFor($order),
                'stage=' . $stage
            );
        }
    }

    /**
     * FAIL CLOSED WHEN THE STAGE IS NOT SUPPLIED, and this is the case that protects every other
     * caller.
     *
     * `reasonsFor()` is handed plain rows by callers that know nothing about `ORD-008`, and the
     * `order_fulfilment_stages` table does not exist in an environment where that migration has
     * not run. In both cases the projection answers `UNKNOWN`, which is not `not_started`, so no
     * reason fires and no screen fills up with every confirmed order in the shop.
     */
    public function test_a_confirmed_order_with_no_stage_supplied_raises_nothing(): void
    {
        $this->assertSame([], OrderFollowUp::reasonsFor($this->row(FulfilmentStateMachine::STATE_CONFIRMED)));

        $unreadable = $this->row(FulfilmentStateMachine::STATE_CONFIRMED);
        $unreadable->fulfilment_stage = 'rubbish';

        $this->assertSame([], OrderFollowUp::reasonsFor($unreadable));
    }

    /**
     * THE SCREEN ITSELF, end to end: the order is listed, under its own heading, and the stage is
     * read from the real table rather than from an attribute a test invented.
     */
    public function test_the_centre_lists_an_order_waiting_to_be_prepared(): void
    {
        $waiting = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'payment_status' => 'Paid',
            'return_status' => 0,
        ]);

        $underWay = $this->makeOrder($this->store, [
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'payment_status' => 'Paid',
            'return_status' => 0,
        ]);

        $this->assertTrue(
            (new OrderFulfilment)->record(
                $this->store->id,
                $underWay->id,
                FulfilmentStage::PICKED,
                $this->merchant->id
            ),
            'the ORD-008 stage was not recorded, so the negative half of this case would pass for '
            . 'the wrong reason.'
        );

        $body = $this->openTheCentre();

        $this->assertStringContainsString(
            'data-ss-followup-group="' . OrderFollowUp::AWAITING_PREPARATION . '"',
            $body,
            'A confirmed order nobody has started preparing must reach this screen. If this is the '
            . "only failure, check that STATE_CONFIRMED is no longer in the controller's "
            . 'NO_REASON_STATES -- the superset query would never offer the row.'
        );

        $this->assertStringContainsString(
            'data-ss-followup-order="' . $waiting->id . '-' . OrderFollowUp::AWAITING_PREPARATION . '"',
            $body
        );

        $this->assertStringNotContainsString(
            'data-ss-followup-order="' . $underWay->id . '-' . OrderFollowUp::AWAITING_PREPARATION . '"',
            $body,
            'An order already picked is being worked on and is not waiting on anybody.'
        );

        $this->assertStringContainsString(OrderFollowUp::label(OrderFollowUp::AWAITING_PREPARATION), $body);
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return object */
    private function row($deliveredStatus, string $paymentStatus = 'Unpaid')
    {
        return (object) [
            'delivered_status' => $deliveredStatus,
            'payment_status' => $paymentStatus,
            'return_status' => 0,
        ];
    }

    private function openTheCentre(): string
    {
        $response = $this->actingAs($this->merchant)->get(route('order.followup'));

        $this->assertSame(200, $response->getStatusCode(),
            'the follow-up screen did not render, so no assertion about its contents means '
            . 'anything. CLAUDE.md: a module gate answers redirect()->route(\'dashboard\'), which '
            . 'is HTTP 200 on a DIFFERENT screen -- so the landed path matters, not the code.');

        $this->assertStringContainsString('Needs follow-up', (string) $response->getContent(),
            'HTTP 200 on some other screen. Assert the LANDED PAGE.');

        return (string) $response->getContent();
    }
}
