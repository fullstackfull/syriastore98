<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\DeliveryDataEdit;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-005` — A MERCHANT MAY CORRECT AN ORDER'S DELIVERY DATA. `ORD-004` — AND NOTHING ELSE.
 * =================================================================================================
 *
 *     ORD-004  منع تعديل منتجات وكميات الطلب بعد إنشائه.
 *     ORD-005  السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة.
 *
 * WHAT WAS MEASURED BEFORE THIS EXISTED. Every write to `orders.delivery_comment` in `app/` was at
 * ORDER CREATION — fifteen payment-gateway callbacks — with two exceptions, both outside the web
 * panel: the admin Flutter app's `updateStatus` and the courier's `DeliverySyriaOrderController`.
 * Every write to `delivery_date` was `now()` at a status transition. So a merchant who mistyped a
 * delivery instruction could not correct it from the order screen at all, and `ORD-006`'s
 * cancel-and-replace — a new order number, a refund and a re-charge — was the only recourse.
 *
 * THE FILE IS ORGANISED AROUND THE FOUR WAYS THIS COULD BE WRONG, not around the methods:
 *
 *   1. it does not work           -> the journey, over the real routes, screen to screen
 *   2. it works TOO WELL          -> `ORD-004`: a hand-crafted POST naming a line, a quantity, a
 *                                    price, a status or an identity column reaches nothing
 *   3. it ignores the STATUS      -> delivered, cancelled and returned orders refuse, by reason
 *   4. it ignores the PERMISSIONS -> no `Manage Order`, and another store's merchant
 *
 * `(3)` and `(4)` are asserted on the REASON and not on the status code, because a missing row and
 * a refused caller are both a 302 back — a status-code assertion would make two opposite facts
 * indistinguishable, which is the trap `CLAUDE.md` records for a gateless handler's own "not
 * found" branch.
 */
class Ord005DeliveryDataEditTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        /*
         * BOTH PERMISSIONS, FOR THE REASON THE `ORD-008` REACHABILITY TEST RECORDS: `order_view()`
         * gates the SCREEN on `Show Order` through `mayUseOrderScreen()`, so without it the page is
         * a 302 and every "the control is absent" assertion below would pass for free; the FORM is
         * gated on `Manage Order` through `OrderPolicy::editDeliveryData`. The permission case
         * removes the second one on purpose, which is the only way to tell "the view asks" from
         * "the view does not draw it anyway".
         */
        $this->grantPermission(User::find($this->merchant->id), 'Show Order');
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    // (1) IT WORKS, OVER THE REAL ROUTES, SCREEN TO SCREEN
    // =============================================================================================

    /**
     * THE WHOLE JOURNEY. A merchant opens the order, changes all three fields and sees them back.
     *
     * Rendered through the REAL route and posted through the REAL route, because a markup test
     * could pass against a partial no screen includes and a handler test against a route no button
     * posts to — the `F237` shape this repository keeps re-finding. The owner's standard is blunt:
     * *"Backend code, an unreachable screen, or a passing isolated test is not complete product
     * delivery."*
     */
    public function test_a_merchant_corrects_the_delivery_data_and_the_screen_shows_it_back(): void
    {
        $order = $this->order(FulfilmentStateMachine::STATE_CONFIRMED, [
            'delivery_comment' => 'Leave with the doorman',
            'additional_note' => 'Fragile',
        ]);

        $before = $this->openOrderScreen($order);

        $this->assertStringContainsString('ss-delivery-comment', $before,
            'the correction form is not on the order screen at all, so the capability is '
            . 'unreachable however well the handler works.');
        $this->assertStringContainsString('Leave with the doorman', $before,
            'the form must render what is stored, or a merchant correcting one field blanks the '
            . 'others.');

        $response = $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            [
                'delivery_comment' => 'Ring the top bell, not the doorman',
                'additional_note' => 'Fragile - glass',
                /*
                 * POSTED AND EXPECTED TO BE IGNORED. A draft of this door had `delivery_date` in
                 * the whitelist; it is out, because that column is a RECORD of delivery and not a
                 * plan -- see the assertion below and `DeliveryDataEdit::EDITABLE`'s docblock.
                 */
                'delivery_date' => '2027-03-04',
            ]
        );

        $response->assertSessionHas('success');

        /*
         * READ FROM THE RAW TABLE. `Order` is `Cachable` and the suite runs under
         * `CACHE_STORE=array`, so an Eloquent read here could serve a pre-write row for the rest
         * of the test — three measured false readings in this repository.
         */
        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            ['Ring the top bell, not the doorman', 'Fragile - glass'],
            [(string) $row->delivery_comment, (string) $row->additional_note],
            'ORD-005: the merchant could not correct the delivery data.'
        );
        $this->assertNull(
            $row->delivery_date,
            'ORD-005 does NOT permit writing `delivery_date`, and the reason is measured rather '
            . 'than stylistic: every writer in the application stamps that column with `now()` at '
            . 'a status transition, and `Order::getDeliveryDateAttribute()` answers null unless '
            . '`delivered_status == 1`. It records WHEN THE ORDER WAS DELIVERED. Writing a future '
            . 'date onto an in-flight order would store a delivered-on date for a delivery that '
            . 'has not happened, and the accessor would then hide it from the merchant who typed '
            . 'it -- which is how this was found.'
        );

        /* And the loop is closed: the screen shows the correction. */
        $after = $this->openOrderScreen($order);

        $this->assertStringContainsString('Ring the top bell, not the doorman', $after);
        $this->assertStringContainsString('Fragile - glass', $after);
    }

    /**
     * A FIELD THE FORM DID NOT SEND IS LEFT ALONE; ONE SENT EMPTY IS CLEARED.
     *
     * Both halves in one case because they are the same decision read in two directions, and
     * `changesFrom()` uses `array_key_exists` rather than `filled` for exactly this. Getting it
     * wrong the first way blanks two columns whenever a merchant corrects one; getting it wrong
     * the second way makes a wrong instruction impossible to remove.
     */
    public function test_an_unsent_field_is_untouched_and_an_empty_one_is_cleared(): void
    {
        $order = $this->order(FulfilmentStateMachine::PENDING, [
            'delivery_comment' => 'Wrong instruction',
            'additional_note' => 'Keep me',
        ]);

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => '']
        )->assertSessionHas('success');

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertNull($row->delivery_comment, 'an empty field must CLEAR, since clearing a '
            . 'wrong instruction is itself a correction.');
        $this->assertSame('Keep me', (string) $row->additional_note,
            'a field the form did not send must be left alone, or correcting one field blanks '
            . 'the rest.');
    }

    /** THE CORRECTION IS RECORDED, naming the fields and NOT their old values. */
    public function test_the_correction_is_recorded_as_a_note_that_does_not_repeat_the_old_value(): void
    {
        $order = $this->order(FulfilmentStateMachine::PENDING, [
            'delivery_comment' => 'Mr Ahmad, 0555 123 456, third floor',
        ]);

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => 'Mr Ahmad, 0555 123 999, third floor']
        )->assertSessionHas('success');

        /* `withoutGlobalScopes()`: an `OrderNote::where()` in a test answers against whichever
           tenant happens to be resolved, so an "it is there" assertion could pass either way. */
        $notes = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->get();

        $this->assertCount(1, $notes, 'an edit nobody can see is worse than no edit: the change '
            . 'must leave a trail on the order.');
        $this->assertSame((int) $order->store_id, (int) $notes[0]->store_id,
            'stamped with the ORDER\'s store and not getCurrentStore(): for a platform operator '
            . 'using the cross-store escape hatch the latter orphans the note from the order, and '
            . 'order_view() lists notes with where(store_id, getCurrentStore()).');
        $this->assertStringContainsString('Delivery instructions', (string) $notes[0]->notes);

        $this->assertStringNotContainsString('0555 123 456', (string) $notes[0]->notes,
            'the note must not repeat the OLD value: a delivery instruction can carry a '
            . 'shopper\'s personal details, and repeating a corrected value persists the mistake '
            . 'in a second place that no correction reaches.');

        $this->assertSame('private_note', (string) $notes[0]->note_type,
            'to_customer would e-mail the shopper a list of column names.');
    }

    /** Nothing changed is not an error, and writes no note. */
    public function test_a_submission_that_changes_nothing_writes_no_note(): void
    {
        $order = $this->order(FulfilmentStateMachine::PENDING, ['delivery_comment' => 'Same']);

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => 'Same']
        )->assertSessionHas('success');

        $this->assertSame(0, OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->count());
    }

    // =============================================================================================
    // (2) `ORD-004` — IT DOES NOT WORK TOO WELL
    // =============================================================================================

    /**
     * A POST NAMING A LINE, A QUANTITY, A PRICE, A STATUS OR AN IDENTITY COLUMN REACHES NOTHING.
     *
     * THE CASE THAT MATTERS MOST IN THIS FILE. `ORD-005` is an exception to `ORD-004`, so a door
     * built for it that can reach a line has not implemented `ORD-005` — it has repealed `ORD-004`,
     * and `EX-006` with it. Enforcement is by whitelist (`DeliveryDataEdit::changesFrom()` reads
     * the input through `EDITABLE`, never through the request's key set), so this drives the
     * hostile POST rather than trusting the validator.
     */
    public function test_a_post_naming_a_forbidden_column_changes_nothing_but_the_whitelist(): void
    {
        $order = $this->order(FulfilmentStateMachine::PENDING, [
            'delivery_comment' => 'Original',
            'final_price' => 100,
            'payment_status' => 'Paid',
        ]);

        $otherStore = $this->makeStore($this->makeMerchant());

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            [
                /* The permitted one, so the handler really does reach the write. */
                'delivery_comment' => 'Corrected',
                /* ORD-004's prohibition, in every spelling the column list offers. */
                'product_json' => json_encode([['product_id' => 99, 'qty' => 500]]),
                'product_id' => 99,
                'qty' => 500,
                'product_price' => 1,
                'final_price' => 1,
                'coupon_price' => 1,
                'delivery_price' => 1,
                'tax_price' => 1,
                'return_price' => 1,
                'reward_points' => 999,
                'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
                'payment_status' => 'Unpaid',
                'payment_type' => 'cod',
                'return_status' => 1,
                /* And the tenancy and identity columns. */
                'store_id' => $otherStore->id,
                'customer_id' => 4242,
                'delivery_id' => 4242,
                'order_source' => Order::SOURCE_STOREFRONT,
            ]
        )->assertSessionHas('success');

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame('Corrected', (string) $row->delivery_comment,
            'the premise: the handler really did write, so the assertions below are about the '
            . 'whitelist and not about a refused request.');

        $this->assertSame(
            [
                'product_json' => json_encode([[
                    'product_id' => 1,
                    'name' => 'Lamp as recorded at checkout',
                    'qty' => 1,
                    'quantity' => 1,
                    'price' => 10,
                    'orignal_price' => 10,
                    'final_price' => 10,
                ]]),
                'product_id' => '1',
                'final_price' => 100.0,
                'payment_status' => 'Paid',
                'delivered_status' => FulfilmentStateMachine::PENDING,
                'store_id' => (int) $this->store->id,
            ],
            [
                'product_json' => (string) $row->product_json,
                'product_id' => (string) $row->product_id,
                'final_price' => (float) $row->final_price,
                'payment_status' => (string) $row->payment_status,
                'delivered_status' => (int) $row->delivered_status,
                'store_id' => (int) $row->store_id,
            ],
            'ORD-004 / EX-006: a delivery-data door reached a line, a price, a status or the '
            . 'tenancy column. That is not an ORD-005 door, it is an order edit endpoint.'
        );
    }

    /**
     * THE WHITELIST IS LOAD-BEARING ON ITS OWN, ASKED WITHOUT HTTP IN THE WAY.
     *
     * THE HOSTILE POST ABOVE DOES NOT PROVE THIS, AND THE BITE TEST IS HOW I KNOW. Replacing
     * `changesFrom()`'s `foreach (self::EDITABLE …)` with `foreach (array_keys($input) …)`
     * SURVIVED that case — because the handler passes `$validator->validated()`, and
     * `DeliveryDataEdit::rules()` names only the editable fields, so the validator had already
     * stripped every forbidden key before the whitelist was reached. The same for `apply()`.
     *
     * So over HTTP the VALIDATOR is the first line and the whitelist is the second, and a test
     * that only drives HTTP measures the first one twice. That matters because the class docblock
     * makes a claim about the second — *"no request key outside the set can reach the row even if
     * the validator were loosened"* — and defence in depth that nothing tests is not depth.
     *
     * The empty-string clause is the same shape in the other direction: Laravel's
     * `ConvertEmptyStringsToNull` turns `''` into `null` before validation, so `changesFrom()`'s
     * `=== ''` arm is unreachable over HTTP and a direct call is the only way to assert it.
     */
    public function test_the_whitelist_and_the_clearing_rule_hold_without_the_validator(): void
    {
        $hostile = [
            'delivery_comment' => 'Permitted',
            'product_json' => '[{"product_id":99,"qty":500}]',
            'qty' => 500,
            'final_price' => 1,
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'payment_status' => 'Unpaid',
            'store_id' => 999,
            'delivery_date' => '2027-03-04',
        ];

        $this->assertSame(
            ['delivery_comment' => 'Permitted'],
            DeliveryDataEdit::changesFrom($hostile),
            'changesFrom() must read the input THROUGH the whitelist and never through the '
            . 'request\'s own key set -- a loosened validator would otherwise hand a line, a '
            . 'quantity, a price, a status and the tenancy column straight to the row.'
        );

        /* `''` really does clear, which no HTTP case can show. */
        $this->assertSame(
            ['delivery_comment' => null, 'additional_note' => null],
            DeliveryDataEdit::changesFrom(['delivery_comment' => '  ', 'additional_note' => '']),
            'an empty or whitespace-only field must clear the column: clearing a wrong '
            . 'instruction is itself a correction.'
        );

        /* And `apply()` filters a second time, so a caller that built the array by hand cannot
           write a column either. Driven on a real row, with the raw table as the witness. */
        $order = $this->order(FulfilmentStateMachine::PENDING, [
            'delivery_comment' => 'Before',
            'final_price' => 100,
        ]);

        $moved = DeliveryDataEdit::apply($order, $hostile);

        $this->assertSame(['delivery_comment'], $moved);

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            ['Permitted', 100.0, FulfilmentStateMachine::PENDING, (int) $this->store->id],
            [
                (string) $row->delivery_comment,
                (float) $row->final_price,
                (int) $row->delivered_status,
                (int) $row->store_id,
            ],
            'apply() wrote a column outside DeliveryDataEdit::EDITABLE. ORD-004 is enforced by '
            . 'that set and by nothing else once the validator is out of the way.'
        );
    }

    /**
     * THE WHITELIST ITSELF NAMES NO FORBIDDEN COLUMN — asked of the SET, not of one request.
     *
     * The hostile POST above proves today's set is safe. This proves tomorrow's is: a field added
     * to `EDITABLE` that named a money, line, stock, status or identity column would pass every
     * other case in this file and fail here.
     *
     * THE SAFE SET IS ENUMERATED, not the dangerous one. A list of forbidden column names is
     * always short by the one nobody thought of — the lesson `CLAUDE.md` draws from a
     * concatenation census that reported one dynamic raw-SQL site where there were fifteen.
     */
    public function test_the_editable_set_is_exactly_the_delivery_note_fields_and_its_rules_agree(): void
    {
        $this->assertSame(
            ['delivery_comment', 'additional_note'],
            DeliveryDataEdit::EDITABLE,
            'ORD-005 permits DELIVERY DATA and NOTES. Any other column added here needs an owner '
            . 'decision, because ORD-004 forbids the rest of the row by default.'
        );

        /*
         * AND `delivery_date` IS EXCLUDED BY NAME, with its reason, so a later reader who thinks
         * it was simply forgotten has to read the measurement before adding it back.
         */
        $this->assertNotContains(
            'delivery_date',
            DeliveryDataEdit::EDITABLE,
            'that column RECORDS a delivery: every writer stamps it with `now()` at a status '
            . 'transition, and `Order::getDeliveryDateAttribute()` returns null unless '
            . '`delivered_status == 1`. A requested-delivery-date needs a NEW column, which is a '
            . 'persistent schema change and the owner\'s to authorise.'
        );

        $this->assertNull(
            $this->order(FulfilmentStateMachine::PENDING, ['delivery_date' => '2027-03-04'])
                ->delivery_date,
            'THE PREMISE, re-measured rather than quoted: the model really does answer null for a '
            . 'stored date on an order that has not been delivered. If this ever changes, the '
            . 'exclusion above should be re-argued rather than kept out of habit.'
        );

        $this->assertSame(
            DeliveryDataEdit::EDITABLE,
            array_keys(DeliveryDataEdit::rules()),
            'a field in one and not the other is either unvalidated or unwritable, and both read '
            . 'as working code.'
        );

        foreach (DeliveryDataEdit::EDITABLE as $field) {
            $this->assertTrue(
                Schema::hasColumn('orders', $field),
                "EDITABLE names `$field`, which is not a column of `orders`."
            );
        }
    }

    // =============================================================================================
    // (3) «والحالة» — THE STATUS CLAUSE, BY REASON
    // =============================================================================================

    /**
     * @dataProvider settledStates
     */
    public function test_a_finished_order_refuses_the_correction_and_is_not_offered_the_form(
        int $state,
        string $expectedReason
    ): void {
        $order = $this->order($state, ['delivery_comment' => 'As delivered']);

        $response = $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => 'Rewritten after the fact']
        );

        /*
         * KEYED ON THE REASON. A refused caller, a missing row and a settled order are all a 302
         * back, so the status code cannot tell them apart — and the sentence is what proves this
         * refusal came from the status clause rather than from the policy or from a missing row.
         */
        $response->assertSessionHas('error', __($expectedReason));

        $this->assertSame(
            'As delivered',
            (string) DB::table('orders')->where('id', $order->id)->value('delivery_comment'),
            'the delivery data of a finished order was rewritten. For a DELIVERED order that is a '
            . 'rewrite of the record of how it was delivered; for a cancelled or returned one it '
            . 'is an edit to an order that is over.'
        );

        $this->assertStringNotContainsString(
            'ss-delivery-comment',
            $this->openOrderScreen($order),
            'the form must not be drawn for an order the handler will refuse: the affordance and '
            . 'the control have to agree, or the merchant is invited to fail.'
        );
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function settledStates(): array
    {
        return [
            'delivered' => [
                FulfilmentStateMachine::STATE_DELIVERED,
                DeliveryDataEdit::MESSAGE_DELIVERED,
            ],
            'cancelled' => [
                FulfilmentStateMachine::STATE_CANCELLED,
                DeliveryDataEdit::MESSAGE_SETTLED,
            ],
            'returned' => [
                FulfilmentStateMachine::STATE_RETURN,
                DeliveryDataEdit::MESSAGE_SETTLED,
            ],
        ];
    }

    /**
     * AN IN-FLIGHT ORDER IS EDITABLE IN EVERY STATE THAT IS NOT ONE OF THOSE THREE — including the
     * two values that are not fulfilment states at all.
     *
     * `delivered_status` holds a fulfilment state, a payment state (`7` Partially Paid) and an
     * order type (`8` Pre Order) in one column — `ORD-003`, which `OrderStateDimensions` exists to
     * project. Neither 7 nor 8 says the goods arrived, so refusing them would strand a merchant's
     * own order on a schema problem.
     *
     * AND AN UNRECOGNISED VALUE IS PERMITTED, consistently with
     * `FulfilmentStateMachine::refusalForLeaving()`: `Api\ApiController` writes the literal `-`
     * into this column, and stranding rows that shipped code creates would be a new defect in
     * place of a fix.
     */
    public function test_every_in_flight_state_and_an_unrecognised_one_still_permit_the_correction(): void
    {
        $permitted = [
            'pending' => FulfilmentStateMachine::PENDING,
            'confirmed' => FulfilmentStateMachine::STATE_CONFIRMED,
            'picked up' => FulfilmentStateMachine::STATE_PICKED_UP,
            'shipped' => FulfilmentStateMachine::STATE_SHIPPED,
            'partially paid' => FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            'pre order' => FulfilmentStateMachine::STATE_PRE_ORDER,
        ];

        foreach ($permitted as $name => $state) {
            $this->assertTrue(
                DeliveryDataEdit::permits($state),
                "an order that is $name has not been delivered, so its delivery data is still a "
                . 'plan and not a record.'
            );
        }

        $this->assertTrue(
            DeliveryDataEdit::permits('-'),
            'the literal `-` that Api\\ApiController writes into this column must not strand the '
            . 'order: stateOf() answers null and an unrecognised state is permitted, exactly as '
            . 'FulfilmentStateMachine::refusalForLeaving() treats it.'
        );

        $this->assertTrue(DeliveryDataEdit::permits(null));
    }

    // =============================================================================================
    // (4) «ضمن الصلاحيات» — THE PERMISSION CLAUSE
    // =============================================================================================

    /** A merchant holding `Show Order` and not `Manage Order` sees no form and is refused. */
    public function test_without_manage_order_the_form_is_absent_and_the_door_refuses(): void
    {
        $packer = $this->makeMerchant();
        $packerStore = $this->makeStore($packer, ['default_language' => 'en']);
        $packer->current_store = $packerStore->id;
        $packer->save();
        $this->grantPermission(User::find($packer->id), 'Show Order');
        $packer = User::find($packer->id);

        $this->assertFalse($packer->isAbleTo('Manage Order'), 'the premise: no Manage Order');

        $order = $this->makeOrder($packerStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'delivery_comment' => 'Untouched',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $screen = $this->actingAs($packer)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $screen->getStatusCode(),
            'the premise: the order screen itself must render for this principal, or "the form is '
            . 'absent" would pass for free on a 302.');
        $this->assertStringNotContainsString('ss-delivery-comment', (string) $screen->getContent());

        $this->actingAs($packer)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => 'Changed by someone without Manage Order']
        )->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'Untouched',
            (string) DB::table('orders')->where('id', $order->id)->value('delivery_comment')
        );
    }

    /** ANOTHER STORE'S ORDER. `Order` is in no `scoped_models` entry and under no global scope. */
    public function test_a_merchant_cannot_correct_another_stores_order(): void
    {
        $victimStore = $this->makeStore($this->makeMerchant());

        $order = $this->makeOrder($victimStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'delivery_comment' => 'The victim\'s instruction',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $order->id]),
            ['delivery_comment' => 'Rewritten across the tenant boundary']
        )->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'The victim\'s instruction',
            (string) DB::table('orders')->where('id', $order->id)->value('delivery_comment'),
            'a merchant corrected another store\'s order over HTTP. Order is in neither '
            . 'config/tenancy.php\'s scoped_models nor under any global scope, so the policy is '
            . 'the only thing standing between this request and the row.'
        );

        $this->assertSame(0, OrderNote::withoutGlobalScopes()->count(), 'and nothing was recorded');
    }

    /**
     * THE ID COMES FROM THE ROUTE SEGMENT AND A POSTED `id` DOES NOT WIN.
     *
     * `Request::__get` reads `all()` BEFORE the route parameters, so a posted `id` used to beat the
     * URL segment — measured on the sibling route, where *"a POST to
     * /order-status-change/<own id> carrying `id=<victim id>` acted on the victim"* (`P1-ORD-04`).
     * This case drives that exact shape: the segment names the caller's own order and the body
     * names another store's.
     */
    public function test_a_posted_id_cannot_redirect_the_write_to_another_order(): void
    {
        $mine = $this->order(FulfilmentStateMachine::PENDING, ['delivery_comment' => 'Mine']);

        $victimStore = $this->makeStore($this->makeMerchant());
        $victim = $this->makeOrder($victimStore, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'delivery_comment' => 'The victim\'s instruction',
            'product_json' => json_encode([['product_id' => 1, 'name' => 'L', 'qty' => 1,
                'price' => 10, 'orignal_price' => 10, 'final_price' => 10]]),
        ]);

        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => $mine->id]),
            ['id' => $victim->id, 'delivery_comment' => 'Redirected by a posted id']
        )->assertSessionHas('success');

        $this->assertSame(
            ['Redirected by a posted id', 'The victim\'s instruction'],
            [
                (string) DB::table('orders')->where('id', $mine->id)->value('delivery_comment'),
                (string) DB::table('orders')->where('id', $victim->id)->value('delivery_comment'),
            ],
            'a posted `id` beat the route segment, so the write landed on the order named in the '
            . 'BODY. That is P1-ORD-04 all over again.'
        );
    }

    /** A missing order is a refusal with its OWN reason, distinguishable from the others. */
    public function test_an_order_that_does_not_exist_answers_order_not_found(): void
    {
        $this->actingAs($this->merchant)->post(
            route('order.delivery.detail.update', ['id' => 99999]),
            ['delivery_comment' => 'x']
        )->assertSessionHas('error', __('Order Not Found.'));
    }

    /** `ORD-004` STAYS CLOSED: the `order` resource must not have gained `edit` or `update`. */
    public function test_this_door_did_not_reopen_the_order_resource(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->map(static fn ($route) => implode('|', $route->methods()) . ' ' . $route->uri())
            ->values()
            ->all();

        foreach (['PUT PATCH order/{order}', 'GET|HEAD order/{order}/edit'] as $forbidden) {
            $this->assertTrue(
                collect($routes)->filter(
                    static fn (string $spelling) => str_contains($spelling, 'order/{order}/edit')
                        || str_starts_with($spelling, 'PUT|PATCH order/{order}')
                )->isEmpty(),
                'ORD-004 / EX-006: an order edit or update route is registered. This slice must '
                . 'not have reopened it, which is why the delivery door is its own controller.'
            );
        }

        $this->assertCount(
            1,
            collect(app('router')->getRoutes()->getRoutes())
                ->filter(static fn ($route) => $route->uri() === 'order-delivery-detail/{id}')
                ->all(),
            'declared more than once: a later declaration REPLACES an earlier one for the same '
            . 'method and URI, silently dropping the earlier middleware.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    private function order($deliveredStatus, array $extra = []): Order
    {
        return $this->makeOrder($this->store, array_merge([
            'delivered_status' => $deliveredStatus,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => 1,
                'name' => 'Lamp as recorded at checkout',
                'qty' => 1,
                'quantity' => 1,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
            ]]),
            'product_id' => 1,
        ], $extra));
    }

    private function openOrderScreen(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(),
            'the order screen did not render, so no assertion about its contents means anything.');

        return (string) $response->getContent();
    }
}
