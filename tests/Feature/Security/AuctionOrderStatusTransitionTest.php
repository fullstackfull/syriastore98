<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Store;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * GAP-322 — THE VENDORED AUCTION STATUS WRITER IS `GAP-321` HAND-COPIED, AND IT ASKS THE MACHINE
 * NOTHING AT ALL.
 * =================================================================================================
 *
 * `packages/workdo/AuctionProduct/src/app/Models/AuctionProductOrder::order_status_change()`
 * duplicates the whole branch chain of the first-party writer over `auction_product_orders`:
 *
 *     if ($order_status == 'cancel')    { ... $order->delivered_status = 2; }
 *     if ($order_status == 'confirmed') { ... $order->delivered_status = 4; }
 *     if ($order_status == 'pickedup')  { ... $order->delivered_status = 5; }
 *     if ($order_status == 'shipped')   { ... $order->delivered_status = 6; }
 *     if ($order_status == 'return')    { ... $order->delivered_status = 3; }
 *     if ($order_status == 'delivered') { ... $order->delivered_status = 1; }
 *
 * Every comparison is LOOSE, and `FulfilmentStateMachine` is consulted **not at all** — so this copy
 * carries both halves of `GAP-321` and one the first-party writer never had:
 *
 *   (a) `{"delivered": true}` runs the cancel arm, because under PHP 8 `true == 'cancel'` is TRUE.
 *       `GAP-321` measured the same shape on the host writer and the fix there was `is_string()`
 *       rather than a `(string)` cast, for the reason that row records.
 *
 *   (b) THERE ARE NO FROM-STATE RULES. The vendored copy has exactly two ad-hoc checks -- cancel is
 *       refused when `delivered_status != 0`, and return when it IS 0 -- and nothing else. So a
 *       CANCELLED auction order (2) can be moved to `shipped`, a RETURNED one (3) to `confirmed`,
 *       and a DELIVERED one (1) back to `pickedup`. The first-party writer refuses all three
 *       through `FulfilmentStateMachine::refusalFor()`; this one has never been asked.
 *
 * **THE PREMISE THAT MAKES THE MACHINE APPLICABLE IS A MEASUREMENT AND IS ASSERTED BELOW.** The
 * machine is written for `orders.delivered_status`. It governs this table only because the two
 * vocabularies are IDENTICAL -- 0 pending, 1 delivered, 2 cancelled, 3 returned, 4 confirmed,
 * 5 picked up, 6 shipped -- which is read off the vendored arms above rather than assumed, and
 * driven through the live door in `test_premise_...` so that an upstream renumbering fails this
 * file instead of silently re-pointing the guard's rules at the wrong states.
 *
 * ------------------------------------------------------------------------------------------------
 * WHY THE FIX IS AT THE DOOR AND WHAT SHAPE IT ANSWERS IN.
 *
 * The module is vendored, so the writer may not be edited (CLAUDE.md §2: `packages/workdo/` is not
 * touched, first-party `LynomiaChat` excepted). The control is therefore a host middleware on the
 * one uri, which is the shape `AuctionReturnProductOwnershipGuard` and `AuctionBidIdentityGuard`
 * already use for this same module.
 *
 * **IT ANSWERS 200 WITH `{status: error, message: ...}`, NOT 403, AND THAT IS DELIBERATE.** The two
 * sibling guards answer a JSON 403 because their question is AUTHORIZATION -- *is this row yours*.
 * This guard's question is a BUSINESS RULE, and the product already has an established shape for
 * it: both the vendored handler's own two refusals and the first-party writer's
 * `refuseIllegalTransition()` return `['status' => 'error', 'message' => $sentence]` at HTTP 200.
 * Answering in that shape keeps every existing caller working -- CLAUDE.md records that a new
 * refusal status on a path a client calls is a user-visible regression -- and for `cancel` and
 * `return` the sentence is byte-identical to the one the handler itself would have produced.
 *
 * ------------------------------------------------------------------------------------------------
 * LATENT TODAY, BY AN OWNER DECISION AND NOT BY A CONTROL.
 *
 * `auction_product_orders` has exactly one writer, the `auction:order` command, which is kept
 * UNSCHEDULED by owner decision D-03; `AuctionOrderDormancyTest` is the premise that pins that
 * dormancy. GAP-322's disposition is "MUST CLOSE BEFORE D-03 IS REVISITED". This file closes it
 * now rather than leaving a release blocker attached to a decision somebody may change without
 * reading the register.
 */
class AuctionOrderStatusTransitionTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // CLAUDE.md §1: XSS::handle()'s updater gate sends a `super admin` to LaravelUpdater under
        // RefreshDatabase. Called before the module fixture because that helper's own allModules()
        // call warms a rememberForever cache.
        $this->satisfyUpdaterGate();

        // `Utility::webhook()` composes `reference_url` from the $_SERVER superglobal, which
        // PHPUnit does not populate. The sibling file records the same harness detail.
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/auction-order-status-change';

        $this->enableAuctionModule();
        $this->migrateAuctionTables();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------- premises

    /**
     * THE VOCABULARY. Driven through the live door, one word per state, on a fresh Pending row.
     *
     * This is the premise the whole guard rests on: `FulfilmentStateMachine` is written for
     * `orders.delivered_status` and governs this table only while the two numberings agree. Reading
     * the arms is not enough -- an arm the door never reaches would still read correctly in source
     * -- so each word is POSTed and the column read raw.
     */
    #[Test]
    public function test_premise_the_auction_delivered_status_vocabulary_is_the_machines(): void
    {
        $expected = [
            FulfilmentStateMachine::CONFIRMED => FulfilmentStateMachine::STATE_CONFIRMED,
            FulfilmentStateMachine::PICKED_UP => FulfilmentStateMachine::STATE_PICKED_UP,
            FulfilmentStateMachine::SHIPPED => FulfilmentStateMachine::STATE_SHIPPED,
            FulfilmentStateMachine::DELIVERED => FulfilmentStateMachine::STATE_DELIVERED,
            FulfilmentStateMachine::CANCEL => FulfilmentStateMachine::STATE_CANCELLED,
        ];

        foreach ($expected as $word => $state) {
            [$caller, $store] = $this->makeTenant();
            $this->grantPermission($caller, 'Manage Auction Product Order');
            $id = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);

            $this->actingAs($caller)
                ->postJson('/auction-order-status-change/' . $id, ['delivered' => $word]);

            $this->assertSame($state, $this->statusOf($id),
                'The vendored arm for `' . $word . '` does not write the state '
                . '`FulfilmentStateMachine` names for it. The machine cannot govern this table '
                . 'while the two vocabularies disagree, and every rule this guard applies would be '
                . 'pointed at the wrong state. Re-read the vendored arms before changing the guard.');
        }
    }

    /**
     * AND THE SIXTH ARM IS STRUCTURALLY DEAD, WHICH IS A MEASUREMENT AND NOT A GUESS -- it was
     * written here as the sixth half of the vocabulary premise and the premise FAILED, which is how
     * it was found.
     *
     * `auction_product_orders` carries `confirmed_date`, `delivery_date`, `picked_date`,
     * `shipped_date` and `cancel_date` and **neither `return_date` nor `return_status`**; the
     * vendored `return` arm writes both. So from a DELIVERED row -- the only state its own rule
     * admits -- the door answers **HTTP 500**, measured:
     *
     *     SQLSTATE[HY000]: General error: 1 no such column: return_date
     *
     * Two things follow, and the second is the reason this is a case rather than a comment.
     *
     *   1. `STATE_RETURN` is NOT REACHABLE THROUGH THIS DOOR, so the sibling case below that
     *      refuses `confirmed` out of state 3 guards a state no first-party path can currently
     *      write. It is kept because the machine's table says 3 is terminal and the column's own
     *      migration comment documents `3=>return` as a value this table holds -- a data import or
     *      the dormant `auction:order` command could put one there -- but it is defence, not a
     *      closed live path, and this paragraph is what stops the next reader claiming otherwise.
     *
     *   2. THE 500 IS A SEPARATE DEFECT FROM `GAP-322` AND IS NOT FIXED HERE. The machine PERMITS
     *      `return` out of `STATE_DELIVERED`, so this guard passes it and the vendored write then
     *      faults. Refusing a transition the machine permits, on the grounds that the vendored
     *      writer is broken, would be a different control with a different justification -- and it
     *      would MASK the broken write rather than record it. It is registered with `GAP-322`'s row
     *      instead, with its own next action.
     *
     * If upstream ever adds the two columns this case goes RED, which is the good outcome: whoever
     * does that has to re-read both paragraphs above.
     */
    #[Test]
    public function test_premise_the_return_arm_is_structurally_dead_on_this_table(): void
    {
        $this->assertFalse(Schema::hasColumn('auction_product_orders', 'return_date'),
            'A `return_date` column now exists, so the vendored `return` arm may complete and '
            . '`STATE_RETURN` may be reachable. Re-read this method\'s docblock: the sibling case '
            . 'for state 3 was documented as DEFENCE on the strength of this column being absent.');
        $this->assertFalse(Schema::hasColumn('auction_product_orders', 'return_status'),
            'And `return_status` -- the arm writes both.');

        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_DELIVERED);

        $response = $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::RETURNED]);

        $this->assertSame(500, $response->getStatusCode(),
            'The `return` arm no longer faults. Either the columns arrived or the guard is now '
            . 'refusing a transition the machine permits -- both change what the cases below mean.');
        $this->assertSame(FulfilmentStateMachine::STATE_DELIVERED, $this->statusOf($id),
            'The row moved anyway, so the fault is PARTWAY through the write rather than before '
            . 'it -- which would be a worse defect than the one measured here.');
    }

    // ---------------------------------------------------------------------- the findings

    /**
     * (a) THE `GAP-321` SHAPE, IN THE COPY. A boolean runs the cancel arm.
     */
    #[Test]
    public function test_a_boolean_does_not_run_the_cancel_arm(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $id, ['delivered' => true]);

        $this->assertSame(FulfilmentStateMachine::PENDING, $this->statusOf($id),
            '`{"delivered": true}` CANCELLED AN AUCTION ORDER. Under PHP 8 `true == \'cancel\'` is '
            . 'TRUE and the vendored arms compare loosely, so a boolean reached a branch no '
            . 'transition rule had governed -- the GAP-321 defect, hand-copied into a writer that '
            . 'consults no state machine at all.');
        $this->assertNull($this->columnOf($id, 'cancel_date'),
            'And `cancel_date` was stamped, which is what a reader of the row would believe.');

        /*
         * AND THE REFUSAL IS WHAT KEPT IT THERE, which the two assertions above do not establish on
         * their own: a 404 or a 500 also leaves `delivered_status` at PENDING with `cancel_date`
         * null, so either would satisfy them while proving nothing about this guard. Without the
         * guard the door answers `{status: success}` on this payload -- measured in the fail-first
         * run -- so the path discriminates. The three sibling finding cases already carry it;
         * this one did not, and an independent review of the change asked for the parity.
         */
        $this->postJson('/auction-order-status-change/' . $id, ['delivered' => true])
            ->assertStatus(200)
            ->assertJsonPath('status', 'error');
    }

    /**
     * (b1) A CANCELLED ORDER MAY NOT BE SHIPPED. `STATE_CANCELLED` is terminal in the machine's
     * `PERMITTED` table and the vendored copy has no rule for it in either direction.
     */
    #[Test]
    public function test_a_cancelled_auction_order_cannot_be_shipped(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_CANCELLED);

        $response = $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::SHIPPED]);

        $this->assertSame(FulfilmentStateMachine::STATE_CANCELLED, $this->statusOf($id),
            'A CANCELLED auction order was moved to `shipped`. `STATE_CANCELLED` is terminal: the '
            . 'machine permits nothing out of it, and the vendored writer asks it nothing.');
        $response->assertJsonPath('status', 'error');
    }

    /**
     * (b2) A RETURNED ORDER MAY NOT BE CONFIRMED.
     */
    #[Test]
    public function test_a_returned_auction_order_cannot_be_confirmed(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_RETURN);

        $response = $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::CONFIRMED]);

        $this->assertSame(FulfilmentStateMachine::STATE_RETURN, $this->statusOf($id),
            'A RETURNED auction order was moved back to `confirmed`. The return workflow had '
            . 'already credited the merchant\'s side of the row.');
        $response->assertJsonPath('status', 'error');
    }

    /**
     * (b3) AND A DELIVERED ORDER MAY NOT GO BACKWARDS. `STATE_DELIVERED` permits only `delivered`
     * and `return`.
     */
    #[Test]
    public function test_a_delivered_auction_order_cannot_be_moved_back_to_picked_up(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_DELIVERED);

        $response = $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::PICKED_UP]);

        $this->assertSame(FulfilmentStateMachine::STATE_DELIVERED, $this->statusOf($id),
            'A DELIVERED auction order was moved back to `pickedup`.');
        $response->assertJsonPath('status', 'error');
    }

    // ---------------------------------------------------------------------- the controls

    /**
     * THE CONTROL THAT MATTERS MOST: a guard that refused everything would pass every case above.
     */
    #[Test]
    public function test_a_permitted_forward_transition_still_succeeds(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);

        $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::CONFIRMED]);

        $this->assertSame(FulfilmentStateMachine::STATE_CONFIRMED, $this->statusOf($id),
            'The guard refused a PERMITTED transition. Pending -> confirmed is the ordinary '
            . 'merchant action on this screen.');
    }

    /**
     * AND THE TWO RULES THE VENDORED WRITER DOES HAVE STILL ANSWER IN THEIR OWN WORDS. The guard
     * reaches them first, so the sentence on the wire must be the one the handler would have sent
     * -- byte for byte, which is why `FulfilmentStateMachine` keeps those two as raw literals.
     */
    #[Test]
    public function test_the_two_established_sentences_are_unchanged_on_the_wire(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');

        $delivered = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_DELIVERED);
        $this->actingAs($caller)->postJson('/auction-order-status-change/' . $delivered,
            ['delivered' => FulfilmentStateMachine::CANCEL])
            ->assertJsonPath('message', FulfilmentStateMachine::MESSAGE_CANCEL_REFUSED);

        $pending = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);
        $this->actingAs($caller)->postJson('/auction-order-status-change/' . $pending,
            ['delivered' => FulfilmentStateMachine::RETURNED])
            ->assertJsonPath('message', FulfilmentStateMachine::MESSAGE_RETURN_REFUSED);
    }

    /**
     * AN UNGOVERNED WORD IS LEFT EXACTLY AS IT IS TODAY, and that is a decision rather than an
     * omission. `delivered=banana` matches no arm, so the handler writes nothing and answers in
     * its own way; refusing it here would be a behaviour change with no defect behind it. The
     * boolean case above is different because the LOOSE comparison really does reach an arm.
     */
    #[Test]
    public function test_an_unrecognised_word_is_not_newly_refused(): void
    {
        [$caller, $store] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');
        $id = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);

        $response = $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => 'banana']);

        $this->assertSame(FulfilmentStateMachine::PENDING, $this->statusOf($id),
            'An unrecognised word wrote a state.');
        $this->assertNotSame(403, $response->getStatusCode(),
            'The guard newly REFUSED a word the handler has always ignored harmlessly. That is a '
            . 'behaviour change dressed as a control.');
    }

    /**
     * AND THE ORDER GUARD STILL ANSWERS FIRST. `ModuleOrderMutationGuard` owns the question *whose
     * row is this*; this guard must not displace it, or a cross-tenant call would be answered with
     * a business-rule sentence instead of a 403 -- the same status, opposite facts.
     */
    #[Test]
    public function test_another_tenants_auction_order_is_still_refused_by_the_order_guard(): void
    {
        [$caller] = $this->makeTenant();
        [, $victimStore] = $this->makeTenant();
        $this->grantPermission($caller, 'Manage Auction Product Order');

        /*
         * THE STATE AND THE WORD ARE CHOSEN SO THE CASE CAN TELL THE TWO ORDERS APART, AND THE FIRST
         * VERSION COULD NOT.
         *
         * It seeded the victim at PENDING and posted `confirmed` -- a PERMITTED transition. Run in
         * either order the observable result is identical: this guard would read
         * `refusalFor(PENDING, 'confirmed') === null`, pass through, and `ModuleOrderMutationGuard`
         * would answer 403 anyway. So the assertion below was satisfied by the wrong guard and the
         * docblock sentence it is named by -- *"the ordering is asserted by this case"* -- was not
         * true. Found by the independent review of this change.
         *
         * A TERMINAL STATE AND A FORWARD WORD DISCRIMINATE: if this guard ran FIRST it would answer
         * its own 200 `{status: error}` with `MESSAGE_NOT_PERMITTED`, and the `assertStatus(403)`
         * below would red -- a cross-tenant caller learning a business rule about a row that is
         * none of theirs, which is the whole reason the order matters.
         */
        $id = $this->auctionOrderIn($victimStore, FulfilmentStateMachine::STATE_CANCELLED);

        $this->actingAs($caller)->postJson('/auction-order-status-change/' . $id,
            ['delivered' => FulfilmentStateMachine::SHIPPED])
            ->assertStatus(403);

        $this->assertSame(FulfilmentStateMachine::STATE_CANCELLED, $this->statusOf($id),
            'Another tenant\'s auction order moved.');
    }

    /**
     * AND THE PLATFORM OPERATOR CANNOT COERCE AN ID PAST THIS GUARD -- the hole the first draft of
     * the `$id === null` limb left open, and the only one of these cases whose principal is not a
     * merchant.
     *
     * `ModuleOrderMutationGuard` exempts `type = 'super admin'` ABOVE its own `no id` limb, so for
     * this principal alone nothing had refused an unusable id before this guard ran. The guard's
     * draft then passed it through, and `$request->id` of `'0N'` reaches auction order N by INTEGER
     * affinity -- a row whose state this guard never read.
     *
     * THE ROUTE SEGMENT IS A DIFFERENT ROW, ON PURPOSE, so the case also pins the precedence: the
     * body key decides for the guard exactly as it decides for the handler. A guard that preferred
     * the route segment would read a PENDING row, find `shipped` PERMITTED out of it, pass through,
     * and the handler would still move the CANCELLED row -- so that mistake fails here too.
     */
    #[Test]
    public function test_an_operator_cannot_coerce_an_unusable_id_past_this_guard(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->makeTenant();

        $cancelled = $this->auctionOrderIn($store, FulfilmentStateMachine::STATE_CANCELLED);
        $shippable = $this->auctionOrderIn($store, FulfilmentStateMachine::PENDING);

        /*
         * THE ROW IS ASSERTED BEFORE THE ENVELOPE, which is this class's own stated rule arriving in
         * the one case written after it: a refusal and the handler's own answers share a status, so
         * "the assertion that must fail first is the one about the row". Checked -- with the limb
         * reverted to a pass-through the envelope assertion fired first and reported
         * `-'error' / +'success'`, which says the handler RAN but not that anything moved. In this
         * order the same revert reports the terminal row at SHIPPED, which is the finding itself.
         */
        $response = $this->actingAs($operator)->postJson('/auction-order-status-change/' . $shippable, [
            'id' => '0' . $cancelled,
            'delivered' => FulfilmentStateMachine::SHIPPED,
        ]);

        $this->assertSame(FulfilmentStateMachine::STATE_CANCELLED, $this->statusOf($cancelled),
            'A TERMINAL AUCTION ORDER WAS SHIPPED BY AN ID THE GUARD COULD NOT READ. `usableId()` '
            . 'refuses `\'0N\'` (FILTER_VALIDATE_INT rejects a leading zero) and the column has '
            . 'INTEGER affinity, so the handler\'s `find()` reaches the row the guard declined to '
            . 'judge. The limb must refuse a present-but-unusable id, not pass it through.');

        $this->assertSame(FulfilmentStateMachine::PENDING, $this->statusOf($shippable),
            'The row named in the URL moved, so the refusal came after a write rather than before '
            . 'one -- or the guard judged the route segment while the handler judged the body.');

        $response->assertStatus(200)->assertJsonPath('status', 'error');
    }

    // ---------------------------------------------------------------------- fixture

    private function statusOf(int $id): ?int
    {
        $value = $this->columnOf($id, 'delivered_status');

        return $value === null ? null : (int) $value;
    }

    private function columnOf(int $id, string $column)
    {
        $row = DB::table('auction_product_orders')->where('id', $id)->first([$column]);

        $this->assertNotNull($row, 'The auction order row is gone; the case measures nothing.');

        return $row->{$column};
    }

    private function auctionOrderIn(Store $store, int $status): int
    {
        return (int) DB::table('auction_product_orders')->insertGetId([
            'store_id' => $store->id,
            'product_json' => '[]',
            'delivered_status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function enableAuctionModule(): void
    {
        AddOnManager::updateOrCreate(['module' => 'AuctionProduct'], [
            'name' => 'Auction Product',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'auction-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AuctionProduct']);
    }

    /**
     * The module tables, which RefreshDatabase does not create. `Artisan::call('migrate')` does
     * NOT work here -- `satisfyUpdaterGate()` inserts every on-disk migration name into the
     * `migrations` table, so the migrator reads the module's as already run and creates nothing,
     * with exit code 0. Two sibling fixtures record the same trap; each asserts the schema it
     * depends on so the copies cannot silently drift apart about it.
     */
    private function migrateAuctionTables(): void
    {
        $files = glob(base_path('packages/workdo/AuctionProduct/src/database/migrations/*.php')) ?: [];

        $this->assertNotEmpty($files,
            'No AuctionProduct migrations on disk; this fixture would build nothing while '
            . 'reporting success.');

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('auction_product_orders'),
            'The auction order table was not built, so every case here would answer from a '
            . 'fail-closed limb rather than from the writer.');
        $this->assertTrue(Schema::hasColumn('auction_product_orders', 'delivered_status'),
            '`auction_product_orders` has no delivered_status column -- every rule here reads it.');
    }
}
