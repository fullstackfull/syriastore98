<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Store;
use App\Models\User;
use App\Services\RefundRecordCorrection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J334`'s SECOND HALF — THE AUDITED CORRECTION PATH THAT REPLACES DELETION. Owner ruling, 2026-12-03.
 * =================================================================================================
 *
 * THE RULING, in the owner's own terms. Ordinary deletion of a financial refund record is
 * prohibited for merchants, staff and platform operators
 * (`Tests\Feature\Security\RefundRecordDeletionProhibitionTest`). In its place:
 *
 *   * *"Preserve the original financial record and settlement history."*
 *   * *"Provide a restricted, audited correction mechanism that annotates or corrects through
 *     explicit compensating events rather than deleting evidence."*
 *   * *"Preserve permanent idempotency and duplicate-refund protection."*
 *   * *"Do not introduce soft-delete or archive behaviour that removes records from the
 *     duplicate-payment check."*
 *
 * THE LAST ONE IS THE TRAP, AND IT IS WHY THIS FILE DRIVES THE DUPLICATE CHECK ITSELF RATHER THAN
 * REASONING ABOUT IT. The obvious implementation of "stop deleting" is a soft delete, and a soft
 * delete the duplicate-payment check cannot see re-opens the exact double-payment channel the
 * deletion was opening — with no row missing from any table, so nothing looks wrong. Four
 * independent readers of `order_refunds` are therefore asked, after a correction, whether they
 * still see the record:
 *
 *   1. the storefront creation guard's own raw `exists()` on `order_id`
 *      (`AccountProfileController::order_refund_request()`),
 *   2. `Order::refund()`, the `hasOne` the merchant screen, the shopper's return list and the
 *      storefront Blade branch all read,
 *   3. a scoped Eloquent read, which is what a `SoftDeletingScope` would silently filter,
 *   4. the storefront door END TO END, as the shopper who owns the order — the only reader whose
 *      answer is the product's behaviour rather than a query's.
 *
 * A structural case asserts the absence of the mechanism as well as its effect
 * (`test_the_refund_record_has_no_soft_delete_or_archive_mechanism`), because a soft delete added
 * later would pass the behavioural cases on the day it landed and fail them only once some reader
 * started honouring it.
 *
 * WHAT THE CORRECTION DOES AND DELIBERATELY DOES NOT DO. It appends a compensating event naming
 * the actor, the time and a stated reason, with the record's own money figures captured in it, and
 * it touches nothing on the record. It does NOT restore refund eligibility — that would be the
 * forbidden behaviour wearing a different name, since the one-row-per-order premise is what makes a
 * second payout unreachable while `store_order_financials.paid_amount` is preserved by design
 * (`P4-F124`). And it moves no money: a correction that paid or clawed back would be a new
 * financial operation, which is a material change to business rules and the owner's to authorise.
 *
 * `audit_logs` IS THE MECHANISM, SO THERE IS NO MIGRATION AND NO NEW MODEL. It is what this
 * application already uses for refund attribution (`OrderRefundController::recordRefundAction()`),
 * it is one of the models that is NOT `Cachable`, and `AuditAttribution::storeFor()` files a row
 * under the SUBJECT's own `store_id` rather than under the fabricated store 1 that
 * `getCurrentStore()` hands a platform operator.
 *
 * AUTHORIZATION IS OPERATOR-FIRST, which is not a style choice here: `permissions_as_gates` is
 * false and there is no super-admin bypass, so `isAbleTo()` alone REFUSES the platform operator —
 * and the operator having no correction path at all was one of the three reasons `J334` was the
 * owner's question rather than a lane's. Both limbs are driven, and the refusal limb is driven for
 * a staff member who holds nothing, so "admitted" and "refused" are both measured rather than one
 * being inferred from the other.
 *
 * THE GATES ARE TESTED BY CALLING THE HANDLER DIRECTLY. The route sits inside
 * `['auth', 'xss', 'setlocate', 'verified']`, and CLAUDE.md records that a handler-level check
 * behind an `abort()`ing middleware is invisible to an HTTP test — the route answers the
 * middleware's refusal whether or not the handler checks anything. One case drives the route over
 * HTTP, as a reachability premise only.
 *
 * @see \App\Services\RefundRecordCorrection
 * @see \App\Http\Controllers\OrderRefundController::recordCorrection()
 * @see \Tests\Feature\Security\RefundRecordDeletionProhibitionTest
 */
class RefundRecordCorrectionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const REASON = 'Recorded in error: the shopper withdrew before the goods were collected.';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['order_refunds', 'audit_logs'] as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "`{$table}` is absent from a database built by this repository's migrations, so "
                . 'every assertion in this file would be vacuous.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop',
            'last_name' => 'Per',
            'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    private function order(Store $store, Customer $owner): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'product_price' => 500,
            'delivery_price' => 20,
            'tax_price' => 20,
            'coupon_price' => 0,
            'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    /**
     * A SETTLED refund record, which is the state deletion was the only tool for.
     *
     * `Refunded` is terminal in `OrderRefundController::LEGAL_TRANSITIONS`, so the product's own
     * correction path — `Processing -> Cancel`, `Accept -> Cancel` — cannot reach it. That is the
     * gap the ruling fills, and it is why every case below uses a settled row rather than a
     * convenient `Processing` one.
     */
    private function settledRefund(Store $store, Order $order): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => 'Refunded',
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'goods returned',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => '100', 'quantity' => 1],
            ]),
            'product_refund_price' => '100',
            'refund_amount' => 100.00,
            'store_id' => $store->id,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
    }

    /** The record as the table holds it, which is the only reading that cannot be scoped away. */
    private function rawRecord(int $refundId): ?array
    {
        $row = DB::table('order_refunds')->where('id', $refundId)->first();

        return $row === null ? null : (array) $row;
    }

    /** @return list<array<string, mixed>> the compensating events, raw and in order */
    private function correctionRows(): array
    {
        return DB::table('audit_logs')
            ->where('action', RefundRecordCorrection::ACTION)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /** Call the door as this principal, with the refund id in the ROUTE, as the handler reads it. */
    private function correctAs(User $actor, int $refundId, string $reason = self::REASON)
    {
        $this->actingAs(User::find($actor->id), 'web');

        return (new OrderRefundController())->recordCorrection(
            Request::create('/', 'POST', ['reason' => $reason]),
            $refundId
        );
    }

    /*
    |--------------------------------------------------------------------------
    | AUTHORIZATION — restricted, and operator-first because isAbleTo() refuses the operator
    |--------------------------------------------------------------------------
    */

    public function test_a_staff_member_without_the_refund_permission_cannot_record_a_correction(): void
    {
        [$owner, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);

        $response = $this->correctAs(User::find($staff->id), $refundId);

        $this->assertSame(403, $response->status(), (string) $response->getContent());
        $this->assertSame(
            [],
            $this->correctionRows(),
            'a staff member holding no refund permission annotated a financial record. The ruling '
            . 'calls for a RESTRICTED mechanism; an unrestricted one would let anyone with a panel '
            . 'login write claims into the audit trail of a money record.'
        );
    }

    public function test_a_merchant_holding_the_refund_permission_can_record_a_correction(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $response = $this->correctAs(User::find($merchant->id), $refundId);

        $this->assertSame(200, $response->status(), (string) $response->getContent());

        $rows = $this->correctionRows();
        $this->assertCount(1, $rows, 'the correction recorded no compensating event');
        $this->assertSame((int) $merchant->id, (int) $rows[0]['user_id'],
            'the event does not name the actor, which is the whole point of an audited mechanism');
        $this->assertSame((int) $store->id, (int) $rows[0]['store_id'],
            'the event is not filed under the subject record\'s own store');
    }

    /**
     * THE PLATFORM OPERATOR HAS A CORRECTION PATH, which is one of the three reasons `J334` was
     * escalated: adding the prohibition without this would leave an erroneous record with no way
     * to correct it at all.
     *
     * `isAbleTo()` alone refuses the operator — `permissions_as_gates` is false and there is no
     * super-admin bypass — so this case fails on a permission-first ordering and is the reason the
     * operator limb comes first.
     */
    public function test_the_platform_operator_can_record_a_correction(): void
    {
        [, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        $response = $this->correctAs($operator, $refundId);

        $this->assertSame(200, $response->status(),
            'the platform operator was refused the correction path. `isAbleTo()` refuses the '
            . 'operator in this codebase, so the operator limb must be checked FIRST — reversing '
            . 'the two is a lockout, not a tightening. Answer was: ' . $response->getContent());

        $this->assertCount(1, $this->correctionRows());
    }

    /** A correction cannot reach another tenant's record, and says "not found" rather than "no". */
    public function test_a_correction_cannot_reach_another_tenants_refund_record(): void
    {
        [, $victimStore] = $this->tenant();
        $victimRefund = $this->settledRefund($victimStore, $this->order($victimStore, $this->shopper($victimStore)));

        [$attacker] = $this->tenant();
        $this->grantPermission($attacker, 'Manage Order Refund Request');

        $response = $this->correctAs(User::find($attacker->id), $victimRefund);

        $this->assertSame(404, $response->status(),
            'a merchant annotated another tenant\'s refund record. 404 rather than 403 so the '
            . 'answer does not confirm that the id exists in some other store.');

        $this->assertSame([], $this->correctionRows());
    }

    /** A correction with no stated reason is refused: an unexplained annotation is not evidence. */
    public function test_a_correction_requires_a_stated_reason(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        foreach (['', '   '] as $blank) {
            $response = $this->correctAs(User::find($merchant->id), $refundId, $blank);

            $this->assertSame(422, $response->status(),
                'a correction with no stated reason was accepted. Answer was: ' . $response->getContent());
        }

        $this->assertSame([], $this->correctionRows());
    }

    /*
    |--------------------------------------------------------------------------
    | PRESERVATION — the record and its settlement history are untouched
    |--------------------------------------------------------------------------
    */

    public function test_a_correction_leaves_the_record_and_its_settlement_history_untouched(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $before = $this->rawRecord($refundId);
        $this->assertNotNull($before, 'premise: the record must exist');

        $this->assertSame(200, $this->correctAs(User::find($merchant->id), $refundId)->status());

        $this->assertSame(
            $before,
            $this->rawRecord($refundId),
            'the correction changed the record. The ruling preserves the original financial record '
            . 'and its settlement history: a correction ANNOTATES. Every column, the status, the '
            . 'amount, the line breakdown and both timestamps must read exactly as before — a '
            . 'rewritten `updated_at` alone would make the record look re-settled.'
        );
    }

    /**
     * THE EVENT CARRIES THE FIGURES IT IS ABOUT.
     *
     * A correction that recorded only "corrected" would leave a reader unable to say what the
     * record said at the time, which is the same false reading `recordRefundAction()` was corrected
     * for when every row claimed the refund was already in the state the action had moved it to.
     */
    public function test_the_compensating_event_states_the_reason_and_preserves_the_figures(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->order($store, $this->shopper($store));
        $refundId = $this->settledRefund($store, $order);
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $this->assertSame(200, $this->correctAs(User::find($merchant->id), $refundId)->status());

        $rows = $this->correctionRows();
        $this->assertCount(1, $rows);

        $newValues = json_decode((string) $rows[0]['new_values'], true);
        $oldValues = json_decode((string) $rows[0]['old_values'], true);

        $this->assertIsArray($newValues);
        $this->assertIsArray($oldValues);

        $this->assertSame(self::REASON, $newValues['correction_reason'] ?? null,
            'the stated reason is not in the event');
        $this->assertSame($refundId, (int) ($newValues['refund_id'] ?? 0));
        $this->assertSame((int) $order->id, (int) ($newValues['order_id'] ?? 0));

        $this->assertSame('Refunded', $oldValues['refund_status'] ?? null,
            'the event does not record the status the record was in when it was corrected');
        $this->assertSame(100.0, (float) ($oldValues['refund_amount'] ?? -1),
            'the event does not preserve the settled amount, so a later reader cannot say what was '
            . 'recorded at the time of the correction');

        $this->assertSame((string) $rows[0]['subject_type'], OrderRefund::class);
        $this->assertSame($refundId, (int) $rows[0]['subject_id']);
    }

    /** Append-only: a second correction adds a second event and overwrites nothing. */
    public function test_corrections_are_append_only(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant = User::find($merchant->id);

        $this->assertSame(200, $this->correctAs($merchant, $refundId, 'first: wrong line')->status());
        $this->assertSame(200, $this->correctAs($merchant, $refundId, 'second: wrong amount')->status());

        $rows = $this->correctionRows();
        $this->assertCount(2, $rows, 'a second correction replaced the first rather than appending');

        $reasons = array_map(
            fn ($row) => json_decode((string) $row['new_values'], true)['correction_reason'] ?? null,
            $rows
        );
        $this->assertSame(['first: wrong line', 'second: wrong amount'], $reasons);

        /* And the service reads them back in order, which is what a screen would show. */
        $refund = OrderRefund::withoutGlobalScopes()->findOrFail($refundId);
        $this->assertSame(
            ['first: wrong line', 'second: wrong amount'],
            array_column((new RefundRecordCorrection())->corrections($refund, $merchant), 'reason')
        );
    }

    /**
     * THE READER REFUSES A PRINCIPAL WHO MAY NOT READ A REFUND TRAIL.
     *
     * The read-side counterpart of the three write-door cases above. `corrections()` gates itself
     * rather than borrowing a door's gate, for the reason point 3 of the service's docblock gives:
     * it has no caller in `app/`, so there is no door whose gate it could inherit. A gate with no
     * refusal assertion is a claim rather than a measurement, so all three principals are driven.
     *
     * THE OPERATOR IS CHECKED FIRST AND SEPARATELY, because `permissions_as_gates` is false and
     * `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR -- a check written in the other order
     * refuses the one principal who must never be refused, and no permission grant would fix it.
     * That is why the operator leg holds no `grantPermission()` call: it would hide the ordering.
     */
    public function test_the_correction_reader_refuses_a_principal_without_the_permission(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $refund = OrderRefund::withoutGlobalScopes()->findOrFail($refundId);
        $reader = new RefundRecordCorrection();

        /* REFUSED FIRST, before any grant, so the green leg below cannot be the default. */
        try {
            $reader->corrections($refund, $merchant);
            $this->fail('a principal with no refund permission read a refund correction trail');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->assertStringContainsString('Manage Order Refund Request', $e->getMessage());
        }

        /* PERMITTED once granted. The user is re-read because Laratrust caches the role relation
           on the instance that existed before the grant -- the same reason every case above does. */
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $this->assertSame([], $reader->corrections($refund, User::find($merchant->id)));

        /* THE OPERATOR IS ADMITTED WITH NO GRANT AT ALL, which `isAbleTo()` alone would refuse. */
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);
        $this->assertSame([], $reader->corrections($refund, $operator));
    }

    /**
     * A CORRECTION FILED UNDER ANOTHER STORE IS NOT READ BACK, which is the predicate earning its
     * place rather than merely being present.
     *
     * WHY THIS IS DRIVEN WITH A HAND-WRITTEN ROW AND NOT WITH TWO TENANTS. `audit_logs.subject_id`
     * is an `order_refunds` primary key, so two stores can never hold the same one and a
     * two-tenant test would pass with or without the `store_id` predicate -- it would assert the
     * uniqueness of an auto-increment column and call it isolation. The row this inserts is the
     * contamination the census names in its own failure message: an event for THIS subject filed
     * under a different store, which is the shape every pre-attribution row has (all under store
     * 1). Without the predicate it is returned as part of this refund's trail.
     */
    public function test_the_reader_excludes_a_correction_filed_under_another_store(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant = User::find($merchant->id);

        $this->assertSame(200, $this->correctAs($merchant, $refundId, 'the real one')->status());

        /* The same subject, a different store. `store_id` is the only cell that differs from a
           genuine row, so nothing but the predicate can tell them apart. */
        DB::table('audit_logs')->insert([
            'action' => RefundRecordCorrection::ACTION,
            'store_id' => $store->id + 7,
            'subject_type' => OrderRefund::class,
            'subject_id' => $refundId,
            'old_values' => json_encode(['refund_status' => 'Refunded']),
            'new_values' => json_encode(['correction_reason' => 'filed under another store']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /* Premise: the contaminating row really is in the table, or the exclusion below is
           asserting nothing at all. */
        $this->assertSame(2, DB::table('audit_logs')
            ->where('action', RefundRecordCorrection::ACTION)
            ->where('subject_id', $refundId)
            ->count(), 'premise: the second row was not inserted');

        $refund = OrderRefund::withoutGlobalScopes()->findOrFail($refundId);

        $this->assertSame(
            ['the real one'],
            array_column((new RefundRecordCorrection())->corrections($refund, $merchant), 'reason'),
            "a correction filed under another store was returned as part of this refund's trail"
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE TRAP — nothing may remove a record from the duplicate-payment check
    |--------------------------------------------------------------------------
    */

    /**
     * FOUR READERS, ASKED AFTER A CORRECTION. Each would be blinded by a different mistake: the
     * raw `exists()` by a hard delete, the `hasOne` and the scoped read by a `SoftDeletingScope`,
     * and the storefront door by any of them plus an eligibility rule rewritten to "no LIVE
     * refund".
     */
    public function test_a_correction_does_not_remove_the_record_from_the_duplicate_refund_check(): void
    {
        [$merchant, $store] = $this->tenant();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);
        $refundId = $this->settledRefund($store, $order);
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $this->assertSame(200, $this->correctAs(User::find($merchant->id), $refundId)->status());

        /* 1. The creation guard's own statement, copied from the handler that enforces it. */
        $this->assertTrue(
            DB::table('order_refunds')->where('order_id', $order->id)->exists(),
            'the storefront creation guard no longer sees a refund for this order. That is the '
            . 'double-payment channel the ruling forbids re-opening: a new Processing row can be '
            . 'approved and paid while store_order_financials.paid_amount is preserved by design, '
            . 'so the entitlement ceiling has not shrunk to stop it.'
        );

        /* 2. `Order::refund()`, the hasOne every screen and the storefront Blade branch read. */
        $this->assertNotNull(
            Order::withoutGlobalScopes()->findOrFail($order->id)->refund,
            'Order::refund() answers null after a correction, so the merchant screen, the '
            . 'shopper\'s return list and the storefront Blade branch would all offer a second '
            . 'refund on an order that already has one'
        );

        /* 3. A scoped Eloquent read — what a SoftDeletingScope would filter silently. */
        $this->actingAs(User::find($merchant->id), 'web');
        $this->assertSame(
            1,
            OrderRefund::where('order_id', $order->id)->count(),
            'a scoped Eloquent read no longer returns the corrected record, which is the signature '
            . 'of a soft delete or an archive scope'
        );

        /* 4. The product's own behaviour, as the shopper who owns the order. */
        $response = $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id,
                'product_refund_id' => [501],
                'quantity' => [1, 0],
                'return_price' => ['P', 'P'],
                'product_sub_total' => 100,
                'refund_reason' => 'Other',
                'custom_refund_reason' => 'after a correction',
            ]);

        $response->assertStatus(302);
        $response->assertSessionHas('error', __('A refund has already been requested for this order.'));

        $this->assertSame(
            1,
            DB::table('order_refunds')->where('order_id', $order->id)->count(),
            'a SECOND refund row was created on an order that already had one, after a correction'
        );
    }

    /**
     * THE STRUCTURAL HALF, because the behavioural cases above would pass on the day a soft delete
     * landed and fail only once some reader began honouring it.
     *
     * The ruling: *"Do not introduce soft-delete or archive behaviour that removes records from the
     * duplicate-payment check."* So the mechanism must be absent, not merely unused.
     */
    public function test_the_refund_record_has_no_soft_delete_or_archive_mechanism(): void
    {
        $this->assertNotContains(
            \Illuminate\Database\Eloquent\SoftDeletes::class,
            class_uses_recursive(OrderRefund::class),
            'OrderRefund now uses SoftDeletes. The owner ruled that no soft-delete or archive '
            . 'behaviour may remove a refund record from the duplicate-payment check, and a '
            . '`SoftDeletingScope` filters every Eloquent read including route-model binding and '
            . 'the `Order::refund()` hasOne the storefront eligibility branch reads.'
        );

        $this->assertFalse(
            Schema::hasColumn('order_refunds', 'deleted_at'),
            '`order_refunds.deleted_at` exists. Even unused by the model it is an invitation, and '
            . 'a migration adding it is the first half of the change the ruling forbids.'
        );

        $this->assertArrayNotHasKey(
            \Illuminate\Database\Eloquent\SoftDeletingScope::class,
            (new OrderRefund())->getGlobalScopes(),
            'a soft-deleting global scope is registered on OrderRefund'
        );
    }

    /**
     * AND THE CORRECTION IS NOT A DELETION BY ANOTHER ROUTE: the service writes to `audit_logs`
     * and to nothing else.
     *
     * A correction that quietly rewrote `refund_status` to a non-terminal value, or zeroed
     * `refund_amount`, would satisfy every preservation case that read only one column. This asks
     * the whole table instead: the row count and the row's bytes.
     */
    public function test_the_correction_writes_only_a_compensating_event(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $rowsBefore = DB::table('order_refunds')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->assertSame(200, $this->correctAs(User::find($merchant->id), $refundId)->status());

        $this->assertSame(
            $rowsBefore,
            DB::table('order_refunds')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'the correction changed the `order_refunds` table. It must write a compensating event '
            . 'and nothing else.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | REACHABILITY — the door exists, behind the panel's own middleware
    |--------------------------------------------------------------------------
    */

    /**
     * The route resolves to this handler and is not public.
     *
     * This is a premise, not a gate test: the gates are driven by calling the handler, because a
     * handler-level check behind an `abort()`ing middleware is invisible to an HTTP test.
     */
    public function test_premise_the_correction_route_resolves_to_the_handler_and_is_authenticated(): void
    {
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(
            fn ($r) => $r->getName() === 'refund.correction'
        );

        $this->assertNotNull($route, 'the correction route is not declared');
        $this->assertStringContainsString(
            'OrderRefundController@recordCorrection',
            (string) $route->getActionName()
        );

        /*
         * BOTH SPELLINGS, because keying on one of them is how a census here goes wrong. The
         * DECLARED list holds the group's aliases (`auth`, `xss`, `setlocate`, `verified`); the
         * RESOLVED list holds the classes those aliases expand to, and an assertion on `'auth'`
         * against the resolved list is satisfied by nothing at all — measured, as the first form of
         * this case, which read as "the correction door is reachable unauthenticated" against a
         * route sitting squarely inside the panel's own authenticated group.
         */
        $this->assertContains('auth', $route->middleware(),
            'the correction door is not declared inside the panel\'s authenticated group');

        $resolved = \Illuminate\Support\Facades\Route::gatherRouteMiddleware($route);

        foreach ([
            \Illuminate\Auth\Middleware\Authenticate::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \App\Http\Middleware\EmailIsVerified::class,
        ] as $class) {
            $this->assertContains($class, $resolved,
                "the correction door's resolved stack is missing {$class}, so it is looser than "
                . 'the five refund mutators beside it');
        }
    }

    /** And it is reachable end to end for a principal who holds the permission. */
    public function test_the_correction_route_is_reachable_over_http(): void
    {
        $this->satisfyUpdaterGate();

        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $this->grantPermission($merchant, 'Manage Order Refund Request');

        $this->actingAs(User::find($merchant->id), 'web')
            ->post('/refund-correction/' . $refundId, ['reason' => self::REASON]);

        $this->assertCount(
            1,
            $this->correctionRows(),
            'the correction door is not reachable over HTTP, so the mechanism the ruling asks for '
            . 'is not actually provided to anybody'
        );
    }
}
