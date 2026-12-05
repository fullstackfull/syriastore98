<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW — OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.
 * =================================================================================================
 *
 * The ruling, verbatim:
 *
 *   > *"Authorize a configurable return window. The proposed initial default is 14 calendar days
 *   >  from confirmed delivery, not from order creation. Allow merchant configuration subject to
 *   >  applicable statutory customer rights and approved product policy. Do not use the setting to
 *   >  remove mandatory rights relating to defective, incorrect or otherwise protected goods.
 *   >  Persist the approved return-policy terms applicable to the order so a later merchant setting
 *   >  change does not silently alter existing customer entitlements. Preserve the true recorded
 *   >  `return_date`. Expose the policy consistently through the storefront, merchant interface and
 *   >  Flutter where applicable. Use the actual authoritative delivery timestamp. Do not invent a
 *   >  delivery date for historical orders where evidence is missing. Authorize the necessary
 *   >  development/test schema and settings changes."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE STARTING FACT, RE-MEASURED RATHER THAN INHERITED
 * -------------------------------------------------------------------------------------------------
 *
 * `14f514dcf` removed a `getReturnDateAttribute()` that *expressed* a return window and could never
 * have computed one, and left the window itself as an owner decision. Its premise — that no table
 * configures a return duration — was re-measured here against the booted schema rather than read
 * off a document, **in both directions** (CLAUDE.md's standing rule), by
 * `test_the_premise_no_table_carried_a_return_duration_before_this_change`:
 *
 *   - `shippings` holds exactly `id, name, description, slug, store_id, created_at, updated_at`;
 *   - `shipping_methods` holds `id, method_name, zone_id, cost, product_cost, calculation_type,
 *     shipping_requires, store_id, created_at, updated_at`;
 *   - `return_order_dutation` (that exact misspelling) is **ABSENT from both**, and from every
 *     other table: a scan of every column in the schema for `/return|dutation|durat/i` answers
 *     exactly five, none of them a duration — `orders.return_price`, `orders.return_status`,
 *     `orders.return_date`, `plan_requests.duration`, `plans.duration`.
 *
 * So the window was never built, and this change builds it **beside** `orders.return_date` rather
 * than over it. `ReturnDateIsTheStampedColumnTest` still passes unchanged, and its own
 * `test_no_table_carries_a_return_duration_column` still passes, because nothing here adds a column
 * to either shipping table.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORITATIVE DELIVERY TIMESTAMP, AND WHY IT IS A `date`
 * -------------------------------------------------------------------------------------------------
 *
 * Measured: `orders.delivery_date` is the platform's only record of when an order was delivered.
 * There is no `delivered_at`, no delivery-boy confirmation timestamp, and
 * `order_fulfilment_stages` records `picked`/`packed` only — its own header states that **nothing
 * there writes `orders`**. Four sites stamp it, all on the transition to delivered:
 *
 *   `Order::order_status_change()`'s `delivered` arm (the writer five doors share),
 *   `Api\DashboardController::updateStatus()` case 1 (the shipped Flutter admin app),
 *   `Api\DeliverySyriaOrderController::updateStatus()` case 1 (the courier push),
 *   `OrderController`'s merchant quick action.
 *
 * It is a **`date`** column (measured: `pragma_table_info` says `date`, while `order_date` is
 * `datetime`), and all four writers assign `now()` — a Carbon, which the query builder binds as
 * `'Y-m-d H:i:s'`. **MySQL truncates that and SQLite keeps it**, which is the exact engine
 * divergence `14f514dcf` corrected for `return_date` and left recorded for this column. The window
 * reader therefore normalises to a calendar day before it computes anything, so the boundary is the
 * same on both engines; `test_the_boundary_is_the_same_whether_the_stamp_carries_a_time_or_not`
 * drives both spellings, and `verify-return-window-on-mysql.php` drives the arithmetic on a real
 * MariaDB.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE STATES, AND THE TWO THAT MUST NEVER REFUSE
 * -------------------------------------------------------------------------------------------------
 *
 *   `policy_not_recorded`         no snapshot exists -> the order predates this change.
 *   `not_delivered`               `delivered_status != 1` -> the window has not started.
 *   `delivery_date_not_recorded`  delivered, but the stamp is missing or unreadable.
 *   `open`                        within the window.
 *   `closed`                      past it.
 *
 * The first and third are the owner's two explicit prohibitions, and each has a case of its own:
 *
 *   - **"Do not invent a delivery date for historical orders where evidence is missing."** A
 *     delivered order with no readable stamp answers `delivery_date_not_recorded` and is **not
 *     enforceable**. It does not fall back to `order_date` — which is what the removed accessor did
 *     — and it does not guess.
 *   - **"No retrospective denial of existing legitimate return rights."** Before this change there
 *     was no window at all, so every delivered order was returnable indefinitely. The snapshot is
 *     written at order CREATION only, so an order that existed before the feature has none, reads
 *     `policy_not_recorded`, and is never refused.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE TERMS ARE STORED AND NOT RECOMPUTED
 * -------------------------------------------------------------------------------------------------
 *
 * `test_a_later_setting_change_does_not_move_an_existing_orders_entitlement` is the requirement with
 * the most product weight in the ruling. It places an order under a 14-day setting, then sets the
 * store's setting to 1 day, and asserts the order's window, its closing date and its openness are
 * all unmoved. A live read of today's setting would pass every other case in this file and fail
 * this one.
 */
final class ReturnWindowPolicyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();
    }

    private function setWindowSetting(int $days): void
    {
        DB::table('settings')->updateOrInsert(
            ['name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => $this->store->id],
            ['value' => (string) $days, 'created_by' => $this->merchant->id,
             'created_at' => now(), 'updated_at' => now()]
        );
        (new \App\Models\Setting)->flushCache();
    }

    /** A delivered order whose stamp is written exactly as the four production writers write it. */
    private function deliveredOrder(string $deliveredOn, array $extra = []): Order
    {
        $order = $this->makeOrder($this->store, array_merge([
            'order_date' => '2026-01-01 09:00:00',
            'delivered_status' => 1,
            'delivery_date' => $deliveredOn,
        ], $extra));

        return $order;
    }

    private function policyRowFor(Order $order): ?object
    {
        return DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->first();
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE RE-MEASUREMENT, IN BOTH DIRECTIONS. If this ever fails, somebody has added a
     * return-duration column to a shipping table and this file's whole premise needs re-reading.
     */
    #[Test]
    public function test_the_premise_no_table_carried_a_return_duration_before_this_change(): void
    {
        foreach (['shippings', 'shipping_methods'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "premise: {$table} must exist.");
            $this->assertFalse(Schema::hasColumn($table, 'return_order_dutation'), sprintf(
                '%s now carries `return_order_dutation`. The return window is configured by a '
                . 'per-store SETTING and snapshotted on `%s`, deliberately not by a column on a '
                . 'shipping table -- the table the removed accessor read was the wrong one anyway '
                . '(`shippings` by a `shipping_methods` id).', $table, ReturnWindowPolicy::TABLE
            ));
        }

        $this->assertSame(
            ['id', 'name', 'description', 'slug', 'store_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('shippings'),
            '`shippings` is not the seven columns this file measured. Re-read the premise.'
        );
    }

    /** The authoritative stamp is a `date` column, which is why the reader normalises. */
    #[Test]
    public function test_the_premise_the_delivery_stamp_is_a_date_column(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'delivery_date'));
        $this->assertTrue(Schema::hasColumn('orders', 'delivered_status'));
        $this->assertFalse(Schema::hasColumn('orders', 'delivered_at'), sprintf(
            '`orders.delivered_at` now exists. This file reads `delivery_date` as the authoritative '
            . 'delivery timestamp because it was the only one; if a real datetime column has been '
            . 'added, %s should read it instead.', ReturnWindowPolicy::class
        ));
    }

    /** The table this change adds, and that the whole policy depends on. */
    #[Test]
    public function test_the_premise_the_policy_table_exists_and_is_available(): void
    {
        $this->assertTrue(Schema::hasTable(ReturnWindowPolicy::TABLE),
            'the snapshot table is missing, so every "not enforced" assertion below would hold for '
            . 'the wrong reason.');
        $this->assertTrue(ReturnWindowPolicy::available());

        foreach (['store_id', 'order_id', 'window_days', 'basis', 'terms', 'captured_at'] as $column) {
            $this->assertTrue(Schema::hasColumn(ReturnWindowPolicy::TABLE, $column),
                ReturnWindowPolicy::TABLE . " has no `{$column}` column.");
        }
    }

    // =============================================================================================
    //  THE DEFAULT AND THE CONFIGURATION
    // =============================================================================================

    /** 14 calendar days, the owner's proposed initial default, when the store has set nothing. */
    #[Test]
    public function test_the_default_window_is_fourteen_calendar_days(): void
    {
        $this->assertSame(14, ReturnWindowPolicy::DEFAULT_WINDOW_DAYS,
            'Owner Decision 10 names 14 calendar days as the initial default.');
        $this->assertSame(14, ReturnWindowPolicy::configuredDaysFor($this->store->id),
            'a store that has configured nothing must get the authorised default.');
    }

    /** And a merchant may configure it. */
    #[Test]
    public function test_a_merchant_setting_changes_the_window_for_new_orders(): void
    {
        $this->setWindowSetting(30);

        $this->assertSame(30, ReturnWindowPolicy::configuredDaysFor($this->store->id));

        $order = $this->deliveredOrder('2026-03-01');

        $this->assertSame(30, (int) $this->policyRowFor($order)->window_days,
            'the order placed under a 30-day setting did not snapshot 30 days.');
    }

    /**
     * A SETTING THAT IS NOT A USABLE NUMBER FALLS BACK TO THE AUTHORISED DEFAULT rather than to
     * zero. `(int) 'abc'` is 0, and 0 would be the shortest possible window -- a typo in a settings
     * field must not silently remove a shopper's entitlement.
     */
    #[Test]
    public function test_an_unusable_setting_falls_back_to_the_default_and_not_to_zero(): void
    {
        foreach (['', 'abc', '-5', '14.9', 'null'] as $value) {
            DB::table('settings')->updateOrInsert(
                ['name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => $this->store->id],
                ['value' => $value, 'created_by' => $this->merchant->id,
                 'created_at' => now(), 'updated_at' => now()]
            );
            (new \App\Models\Setting)->flushCache();

            $this->assertSame(ReturnWindowPolicy::DEFAULT_WINDOW_DAYS,
                ReturnWindowPolicy::configuredDaysFor($this->store->id), sprintf(
                    'a stored setting of %s answered %d days. An unreadable setting must fall back '
                    . 'to the authorised default, never to 0 -- which would be the shortest window '
                    . 'the platform can express.',
                    var_export($value, true), ReturnWindowPolicy::configuredDaysFor($this->store->id)
                ));
        }
    }

    /** A store id that does not resolve must not read another store's setting. */
    #[Test]
    public function test_the_setting_is_read_for_the_named_store_only(): void
    {
        $this->setWindowSetting(45);

        [, $otherStore] = $this->makeTenant();

        $this->assertSame(ReturnWindowPolicy::DEFAULT_WINDOW_DAYS,
            ReturnWindowPolicy::configuredDaysFor($otherStore->id),
            'another store\'s 45-day setting leaked into this store\'s window. `settings` is '
            . 'per-store and the predicate must be the order\'s own store, never a resolved tenant '
            . '-- `null_tenant => open` means an unresolved tenant adds no predicate at all.');

        $this->assertSame(ReturnWindowPolicy::DEFAULT_WINDOW_DAYS,
            ReturnWindowPolicy::configuredDaysFor(0),
            'a store id of 0 must answer the default, not the first matching row in the table.');
    }

    // =============================================================================================
    //  THE BOUNDARY — 14 CALENDAR DAYS FROM CONFIRMED DELIVERY, NOT FROM ORDER CREATION
    // =============================================================================================

    #[Test]
    public function test_the_window_runs_from_confirmed_delivery_and_not_from_order_creation(): void
    {
        $order = $this->deliveredOrder('2026-03-10', ['order_date' => '2026-01-01 09:00:00']);

        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        $this->assertSame('2026-03-10', $policy['delivered_on']);
        $this->assertSame('2026-03-24', $policy['closes_on'], sprintf(
            'the window closes on %s. 14 calendar days from the CONFIRMED DELIVERY of 2026-03-10 '
            . 'is 2026-03-24; 14 days from the order date of 2026-01-01 would be 2026-01-15, which '
            . 'is what Decision 10 explicitly forbids.',
            var_export($policy['closes_on'], true)
        ));
        $this->assertSame(ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY, $policy['basis']);
    }

    /** The last day is INSIDE the window; the next day is outside it. */
    #[Test]
    public function test_the_last_day_of_the_window_is_inside_it(): void
    {
        $order = $this->deliveredOrder('2026-03-10');

        Carbon::setTestNow('2026-03-24 23:59:59');
        $onTheDay = ReturnWindowPolicy::forOrder($order->fresh());

        Carbon::setTestNow('2026-03-25 00:00:01');
        $dayAfter = ReturnWindowPolicy::forOrder($order->fresh());
        Carbon::setTestNow();

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN, $onTheDay['state'],
            'the closing day itself must be inside the window: "14 days to return" that expires on '
            . 'day 14 gives the shopper 13.');
        $this->assertTrue($onTheDay['open']);
        $this->assertSame(0, $onTheDay['days_left']);

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED, $dayAfter['state'],
            'the day after the closing date must be outside the window.');
        $this->assertFalse($dayAfter['open']);
    }

    /**
     * THE SAME ANSWER WHETHER THE STAMP CARRIES A TIME OR NOT.
     *
     * All four production writers assign `now()` to a `date` column: MySQL truncates, SQLite keeps
     * the time. A boundary computed from the raw string would move by a day between the two engines
     * for a late-evening delivery, and that decides whether a real customer keeps a return right.
     */
    #[Test]
    public function test_the_boundary_is_the_same_whether_the_stamp_carries_a_time_or_not(): void
    {
        $plain = $this->deliveredOrder('2026-03-10');
        $withTime = $this->deliveredOrder('2026-03-10 23:45:12');

        $a = ReturnWindowPolicy::forOrder($plain->fresh());
        $b = ReturnWindowPolicy::forOrder($withTime->fresh());

        $this->assertSame($a['closes_on'], $b['closes_on'], sprintf(
            'the same delivery day answered %s with a bare date and %s with a time attached. '
            . 'MySQL stores the first spelling and SQLite the second for the identical `now()` '
            . 'assignment, so this difference would be an engine-dependent entitlement.',
            var_export($a['closes_on'], true), var_export($b['closes_on'], true)
        ));
        $this->assertSame('2026-03-24', $b['closes_on']);
        $this->assertSame('2026-03-10', $b['delivered_on']);
    }

    /** A window of 0 days is expressible: the delivery day itself, and nothing after it. */
    #[Test]
    public function test_a_zero_day_window_is_the_delivery_day_itself(): void
    {
        $this->setWindowSetting(0);
        $order = $this->deliveredOrder('2026-03-10');

        $this->assertSame(0, (int) $this->policyRowFor($order)->window_days);

        Carbon::setTestNow('2026-03-10 12:00:00');
        $this->assertSame(ReturnWindowPolicy::STATE_OPEN, ReturnWindowPolicy::forOrder($order->fresh())['state']);
        Carbon::setTestNow('2026-03-11 12:00:00');
        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED, ReturnWindowPolicy::forOrder($order->fresh())['state']);
        Carbon::setTestNow();
    }

    // =============================================================================================
    //  THE TERMS ARE A STORED FACT ABOUT THE ORDER
    // =============================================================================================

    /** THE REQUIREMENT WITH THE MOST PRODUCT WEIGHT IN THE RULING. */
    #[Test]
    public function test_a_later_setting_change_does_not_move_an_existing_orders_entitlement(): void
    {
        $this->setWindowSetting(14);
        $order = $this->deliveredOrder('2026-03-10');

        Carbon::setTestNow('2026-03-20 10:00:00');
        $before = ReturnWindowPolicy::forOrder($order->fresh());

        /* The merchant now shortens the window to a single day. */
        $this->setWindowSetting(1);
        $after = ReturnWindowPolicy::forOrder($order->fresh());
        Carbon::setTestNow();

        $this->assertSame(1, ReturnWindowPolicy::configuredDaysFor($this->store->id),
            'premise: the store\'s setting really did change.');

        $this->assertSame(14, $after['window_days'], sprintf(
            'the existing order\'s window became %s days after the merchant changed the setting. '
            . 'Decision 10: "Persist the approved return-policy terms applicable to the order so a '
            . 'later merchant setting change does not silently alter existing customer '
            . 'entitlements."', var_export($after['window_days'], true)
        ));
        $this->assertSame($before['closes_on'], $after['closes_on'],
            'the closing date moved when the setting changed.');
        $this->assertSame('2026-03-24', $after['closes_on']);
        $this->assertSame(ReturnWindowPolicy::STATE_OPEN, $after['state'],
            'an order that was open became closed because the merchant shortened the window. That '
            . 'is the silent alteration of an existing entitlement the ruling forbids.');
    }

    /** The snapshot carries the terms, readable, so a dispute can be settled from the record. */
    #[Test]
    public function test_the_snapshot_records_the_terms_that_applied(): void
    {
        $this->setWindowSetting(21);
        $order = $this->deliveredOrder('2026-03-10');

        $row = $this->policyRowFor($order);

        $this->assertNotNull($row, 'no snapshot was written for a newly created order.');
        $this->assertSame((int) $this->store->id, (int) $row->store_id,
            'the snapshot must carry the order\'s own store: nothing here inherits a tenant scope.');
        $this->assertSame(ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY, $row->basis);
        $this->assertNotNull($row->captured_at);

        $terms = json_decode((string) $row->terms, true);

        $this->assertIsArray($terms, 'the stored terms are not readable JSON.');
        $this->assertSame(21, $terms['window_days'] ?? null);
        $this->assertSame(ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY, $terms['basis'] ?? null);
        $this->assertSame(ReturnWindowPolicy::PROTECTED_REASONS, $terms['protected_reasons'] ?? null,
            'the statutory carve-out that applied must be part of the stored terms, so that '
            . 'widening or narrowing the list later cannot be claimed retroactively in either '
            . 'direction.');
    }

    /** One snapshot per order, and it is never rewritten. */
    #[Test]
    public function test_the_snapshot_is_written_once_and_not_rewritten(): void
    {
        $this->setWindowSetting(14);
        $order = $this->deliveredOrder('2026-03-10');
        $first = $this->policyRowFor($order);

        $this->setWindowSetting(99);
        ReturnWindowPolicy::captureForOrder($order->fresh());
        ReturnWindowPolicy::captureForOrder($order->fresh());

        $rows = DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->get();

        $this->assertCount(1, $rows, 'a second snapshot row was written for one order.');
        $this->assertSame(14, (int) $rows->first()->window_days,
            'a repeat capture overwrote the terms that applied when the order was placed.');
        $this->assertSame((int) $first->id, (int) $rows->first()->id);
    }

    // =============================================================================================
    //  THE TWO STATES THAT MUST NEVER REFUSE
    // =============================================================================================

    /**
     * "DO NOT INVENT A DELIVERY DATE FOR HISTORICAL ORDERS WHERE EVIDENCE IS MISSING."
     */
    #[Test]
    public function test_a_delivered_order_with_no_recorded_delivery_date_is_not_enforceable(): void
    {
        foreach ([null, '', '0000-00-00'] as $missing) {
            $order = $this->makeOrder($this->store, [
                'order_date' => '2020-01-01 09:00:00',
                'delivered_status' => 1,
                'delivery_date' => $missing,
            ]);

            $policy = ReturnWindowPolicy::forOrder($order->fresh());

            $this->assertSame(ReturnWindowPolicy::STATE_DELIVERY_DATE_NOT_RECORDED, $policy['state'],
                'a delivered order whose stamp is ' . var_export($missing, true) . ' answered '
                . var_export($policy['state'], true) . '.');
            $this->assertNull($policy['delivered_on'],
                'a delivery date was INVENTED for an order that has none. The accessor removed at '
                . '14f514dcf fell back to `order_date` for exactly this case, which is what made '
                . 'every "Returned on" surface print the day the order was placed.');
            $this->assertNull($policy['closes_on']);
            $this->assertFalse($policy['enforceable'],
                'a return was refusable on an order whose delivery date is not recorded. Decision '
                . '10 forbids inventing one, and a window with no start cannot have an end.');
            $this->assertNull(ReturnWindowPolicy::refusalFor($order->fresh(), 'The Product is No Longer Needed.'),
                'the order was refused a return although its window could not be computed.');
        }
    }

    /** "NO RETROSPECTIVE DENIAL OF EXISTING LEGITIMATE RETURN RIGHTS." */
    #[Test]
    public function test_an_order_with_no_snapshot_is_never_refused_however_old(): void
    {
        $order = $this->deliveredOrder('2019-01-01');

        /* The shape of every order placed before this change: delivered, stamped, no snapshot. */
        DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->delete();

        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED, $policy['state']);
        $this->assertFalse($policy['enforceable'], sprintf(
            'an order delivered in 2019 with no recorded policy was enforceable. Before this '
            . 'change there was NO window, so every delivered order was returnable indefinitely; '
            . 'enforcing one retroactively withdraws a right the shopper already had. State was %s.',
            var_export($policy['state'], true)
        ));
        $this->assertNull(ReturnWindowPolicy::refusalFor($order->fresh(), 'Other'),
            'a seven-year-old order with no recorded policy was refused a return.');
        $this->assertNull($policy['closes_on'],
            'a closing date was published for an order whose policy was never recorded.');
    }

    /** An order that has not been delivered has not started its window. */
    #[Test]
    public function test_an_undelivered_order_has_not_started_its_window(): void
    {
        $order = $this->makeOrder($this->store, [
            'order_date' => '2026-03-01 09:00:00',
            'delivered_status' => 0,
            'delivery_date' => null,
        ]);

        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_DELIVERED, $policy['state']);
        $this->assertFalse($policy['open']);
        $this->assertFalse($policy['enforceable']);
        $this->assertNull($policy['closes_on']);
    }

    /**
     * A RETURNED ORDER STILL REPORTS ITS DELIVERY DAY. `Order::getDeliveryDateAttribute()`
     * suppresses the column unless `delivered_status == 1`, so a returned order (status 3) reports
     * NO delivery date through the model -- `14f514dcf` recorded that accessor and left it alone.
     * The policy reader must read the stored column, or the window would vanish the moment a return
     * was recorded, which is precisely when it is being disputed.
     */
    #[Test]
    public function test_a_returned_order_still_reports_the_window_it_had(): void
    {
        $order = $this->deliveredOrder('2026-03-10');

        $order->delivered_status = 3;
        $order->return_status = 1;
        $order->return_date = '2026-03-15';
        $order->save();

        $this->assertNull($order->fresh()->delivery_date,
            'premise: the accessor really does suppress the column for a non-delivered status. If '
            . 'this fails, `getDeliveryDateAttribute()` has changed and the note below is stale.');

        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        $this->assertSame('2026-03-10', $policy['delivered_on'], sprintf(
            'the policy reported %s as the delivery day of an order the merchant has marked '
            . 'returned. The reader must take the STORED column, not the accessor, which answers '
            . 'null for any status other than 1.', var_export($policy['delivered_on'], true)
        ));
        $this->assertSame('2026-03-24', $policy['closes_on']);

        $this->assertSame('2026-03-15', (string) DB::table('orders')->where('id', $order->id)->value('return_date'),
            'THE TRUE RECORDED RETURN DATE IS PRESERVED. Decision 10 says so in its own clause, '
            . 'and 14f514dcf is the defect it is guarding against: nothing in the window may write '
            . 'or shadow `orders.return_date`.');
    }

    // =============================================================================================
    //  THE STATUTORY CARVE-OUT — ONE CASE PER PROTECTED CLASS
    // =============================================================================================

    /**
     * The three protected classes are the platform's OWN return reasons
     * (`OrderRefund::RefundReason()`), not a parallel vocabulary invented here.
     */
    #[Test]
    public function test_the_protected_reasons_are_the_platforms_own_return_reasons(): void
    {
        $vocabulary = array_keys(\App\Models\OrderRefund::RefundReason());

        foreach (ReturnWindowPolicy::PROTECTED_REASONS as $reason) {
            $this->assertContains($reason, $vocabulary, sprintf(
                '%s is not one of `OrderRefund::RefundReason()`\'s keys, so no shopper can ever '
                . 'select it and the carve-out is unreachable. The ruling says to hook into the '
                . 'existing notion of a defective or incorrect item, not to invent a parallel one.',
                var_export($reason, true)
            ));
        }

        $this->assertCount(3, ReturnWindowPolicy::PROTECTED_REASONS);
    }

    /** DEFECTIVE GOODS keep their rights after the window closes. */
    #[Test]
    public function test_defective_goods_keep_their_rights_after_the_window_closes(): void
    {
        $order = $this->closedWindowOrder();

        $this->assertNull(
            ReturnWindowPolicy::refusalFor($order, 'The Product Was Damaged Upon Arrival.'),
            'a return for goods damaged on arrival was refused because the configured window had '
            . 'closed. Decision 10: "Do not use the setting to remove mandatory rights relating to '
            . 'defective, incorrect or otherwise protected goods."'
        );
    }

    /** INCORRECT GOODS — the merchant shipped the wrong item. */
    #[Test]
    public function test_an_incorrectly_shipped_item_keeps_its_rights_after_the_window_closes(): void
    {
        $order = $this->closedWindowOrder();

        $this->assertNull(
            ReturnWindowPolicy::refusalFor($order, 'The Merchant Shipped the Wrong Item.'),
            'a return for an item the MERCHANT shipped wrongly was refused on the window. The '
            . 'window is the shopper\'s discretionary period; it cannot bound the merchant\'s own '
            . 'error.'
        );
    }

    /** MISDESCRIBED GOODS — the item did not match the description. */
    #[Test]
    public function test_a_misdescribed_item_keeps_its_rights_after_the_window_closes(): void
    {
        $order = $this->closedWindowOrder();

        $this->assertNull(
            ReturnWindowPolicy::refusalFor($order, 'The Product Didn`t Match the Description.'),
            'a return for an item that did not match its description was refused on the window.'
        );
    }

    /**
     * AND THE WINDOW REALLY DOES BIND THE DISCRETIONARY REASONS, or the three cases above would
     * pass with the whole gate deleted.
     */
    #[Test]
    public function test_a_discretionary_reason_is_refused_once_the_window_has_closed(): void
    {
        $order = $this->closedWindowOrder();

        foreach ([
            'The Customer Bought the Wrong Item.',
            'The Product is No Longer Needed.',
            'Other',
            null,
            '',
        ] as $reason) {
            $refusal = ReturnWindowPolicy::refusalFor($order, $reason);

            $this->assertNotNull($refusal, sprintf(
                'the reason %s was NOT refused on an order whose window closed. If every reason is '
                . 'permitted the carve-out cases above prove nothing.', var_export($reason, true)
            ));
            $this->assertStringContainsString('return', strtolower($refusal),
                'the refusal must say what it is about.');
        }
    }

    /** A discretionary reason INSIDE the window is of course permitted. */
    #[Test]
    public function test_a_discretionary_reason_inside_the_window_is_permitted(): void
    {
        $order = $this->deliveredOrder('2026-03-10');

        Carbon::setTestNow('2026-03-20 10:00:00');
        $refusal = ReturnWindowPolicy::refusalFor($order->fresh(), 'The Product is No Longer Needed.');
        Carbon::setTestNow();

        $this->assertNull($refusal,
            'a discretionary return ten days after delivery, inside a fourteen-day window, was '
            . 'refused. The positive control for the whole gate.');
    }

    /** The protected-reason test is on the REASON, not on the letter case or the whitespace. */
    #[Test]
    public function test_a_protected_reason_is_recognised_despite_surrounding_whitespace(): void
    {
        $this->assertTrue(ReturnWindowPolicy::isStatutoryProtected('  The Product Was Damaged Upon Arrival.  '));
        $this->assertTrue(ReturnWindowPolicy::isStatutoryProtected('the product was damaged upon arrival.'));
        $this->assertFalse(ReturnWindowPolicy::isStatutoryProtected('Other'));
        $this->assertFalse(ReturnWindowPolicy::isStatutoryProtected(null));
        $this->assertFalse(ReturnWindowPolicy::isStatutoryProtected('The Product Was Damaged'),
            'a PREFIX of a protected reason must not be protected: the stored value is one of six '
            . 'exact strings, and a loose match would make `Other` protected if somebody ever '
            . 'spelled it `Other damaged`.');
    }

    // =============================================================================================
    //  TENANCY — THE ROW IS READ FOR THE STORE THAT OWNS THE ORDER, AND FOR NO OTHER
    // =============================================================================================

    /**
     * WHY THESE THREE EXIST, AND WHY THEY ARRIVED AFTER THE FEATURE DID.
     *
     * `create_order_return_policies_table`'s header states the contract in its own words:
     *
     *   > *"`store_id` is here as the **tenancy predicate** -- `ReturnWindowPolicy` writes
     *   >  `where('store_id', ...)` itself on every read, because this table is not in
     *   >  `config/tenancy.php`'s `scoped_models` and `null_tenant => 'open'` means an unresolved
     *   >  tenant adds no predicate at all."*
     *
     * It did not. Both reads were keyed on `order_id` alone, and
     * `ServiceLayerRawQueryInventoryTest` found them on the integrated tree -- the two sites
     * arriving as `app/Services/ReturnWindowPolicy.php:301` and `:409` in an assertion whose whole
     * subject is a raw statement that names `store_id` nowhere. **The schema's docblock asserted a
     * property of the service, which is prose, so nothing checked it.** These three cases are that
     * check, and they are behavioural rather than a grep, because the grep already passes the
     * moment the string `store_id` appears anywhere in the method.
     *
     * THE HONEST SIZE OF THE DEFECT, so the fix is not oversold. `orders.id` is a global
     * auto-increment and this table is `UNIQUE(order_id)`, so an order id already names one store
     * and no *shipped* door could hand a mismatched pair -- both callers pass the `Order` model
     * they already resolved. What the predicate buys is that the service no longer depends on that
     * being true of every future caller, in a codebase where `Order` carries **no global scope at
     * all** (CLAUDE.md's scoped-model table) and a bare `Order::find($id)` therefore reaches every
     * tenant's orders. The defect was the gap between a stated contract and the code; the remedy is
     * to make the statement true.
     */
    #[Test]
    public function test_the_policy_row_is_read_for_the_store_that_owns_the_order_only(): void
    {
        $order = $this->deliveredOrder('2026-03-10');
        $this->assertNotNull($this->policyRowFor($order),
            'premise: the observer must have captured a row, or the mismatch below is satisfied by '
            . 'there being no row to read in the first place.');

        [, $otherStore] = $this->makeTenant();

        /*
         * The same order id, handed to the reader as though it belonged to the other store. An
         * object rather than a model, because that is the shape `forOrder()` accepts from a theme
         * partial and it is the shape a future caller is most likely to build from a payload.
         */
        $foreign = (object) [
            'id' => $order->id,
            'store_id' => $otherStore->id,
            'delivered_status' => 1,
            'delivery_date' => '2026-03-10',
        ];

        $policy = ReturnWindowPolicy::forOrder($foreign);

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED, $policy['state'], sprintf(
            'store %d read the return-policy terms of an order belonging to store %d. The row '
            . 'states a customer entitlement and it is keyed on `order_id`, which is globally '
            . 'unique -- so without an explicit `store_id` predicate the read is answered by '
            . 'whichever store\'s row happens to carry that id. State was %s, window %s.',
            $otherStore->id, $this->store->id,
            var_export($policy['state'], true), var_export($policy['window_days'], true)
        ));
        $this->assertNull($policy['window_days'],
            'the foreign read must disclose no term of the other store\'s agreement, not even the '
            . 'number of days.');
        $this->assertNull($policy['closes_on']);
        $this->assertFalse($policy['enforceable'],
            'and it must not be ENFORCEABLE against the other store\'s shopper: an unrecorded '
            . 'policy is never enforced, which is the shopper-favourable direction Decision 10 '
            . 'requires for an order with no recorded terms.');
    }

    /**
     * FAIL CLOSED, NOT OPEN. A caller that cannot name a store gets the unrecorded answer -- never
     * an unpredicated read. `$empty` is the same answer an order placed before this change gets, so
     * the degraded path is one the product already handles: never enforced, nothing disclosed.
     */
    #[Test]
    public function test_a_reader_that_cannot_name_a_store_is_refused_rather_than_served(): void
    {
        $order = $this->deliveredOrder('2026-03-10');
        $this->assertNotNull($this->policyRowFor($order), 'premise: a row must exist.');

        foreach ([
            'no store_id key at all' => (object) ['id' => $order->id],
            'a null store_id' => (object) ['id' => $order->id, 'store_id' => null],
            'a zero store_id' => (object) ['id' => $order->id, 'store_id' => 0],
            'a non-numeric store_id' => (object) ['id' => $order->id, 'store_id' => 'all'],
        ] as $label => $shape) {
            $policy = ReturnWindowPolicy::forOrder($shape);

            $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED, $policy['state'],
                "a reader with {$label} was served the stored terms. With `null_tenant => 'open'` "
                . 'an absent predicate is not a narrower query, it is NO query predicate -- so a '
                . 'missing store id must refuse, not widen.');
            $this->assertNull($policy['window_days']);
        }
    }

    /**
     * THE WRITE SIDE OF THE SAME PREDICATE. `captureForOrder()`'s "already written?" check is what
     * makes the capture idempotent across the thirteen writers that reach `OrderObserver::created()`
     * and across a replayed gateway return. Scoped, it can no longer answer that question with
     * ANOTHER store's row -- so a store never adopts terms it did not write, and never silently
     * skips capturing its own.
     *
     * The schema's `UNIQUE(order_id)` means the insert that follows cannot succeed here, and that
     * is the designed outcome: `captureForOrder()` swallows and returns false, the foreign row is
     * left byte-for-byte as it was, and the order has no recorded terms -- never enforced. A
     * silently ADOPTED row would be the opposite: one store's order enforcing another store's
     * window, which is the state this asserts cannot arise.
     */
    #[Test]
    public function test_the_write_once_check_does_not_answer_with_another_stores_row(): void
    {
        $order = $this->deliveredOrder('2026-03-10');
        $row = $this->policyRowFor($order);
        $this->assertNotNull($row, 'premise: a row must exist for the owning store.');
        $this->assertSame((int) $this->store->id, (int) $row->store_id);

        [, $otherStore] = $this->makeTenant();

        $foreign = new Order;
        $foreign->setRawAttributes(['id' => $order->id, 'store_id' => $otherStore->id], true);

        $this->assertFalse(ReturnWindowPolicy::captureForOrder($foreign), sprintf(
            'store %d\'s capture reported SUCCESS for an order id whose only recorded terms belong '
            . 'to store %d. `true` here means one of two things, and both are wrong: it adopted the '
            . 'foreign row as its own, or it believes it wrote terms it did not write.',
            $otherStore->id, $this->store->id
        ));

        $after = $this->policyRowFor($order);
        $this->assertNotNull($after, 'the owning store\'s row must still be there.');
        $this->assertSame((int) $this->store->id, (int) $after->store_id,
            'the owning store\'s row was re-pointed at another store. These rows ARE a customer\'s '
            . 'entitlement and nothing may rewrite one.');
        $this->assertSame((int) $row->window_days, (int) $after->window_days);
        $this->assertSame($row->terms, $after->terms,
            'and the recorded TERMS must be unchanged, byte for byte.');

        $this->assertSame(1, DB::table(ReturnWindowPolicy::TABLE)
            ->where('order_id', $order->id)->count(),
            'exactly one set of terms per order, ever -- a second row is not a re-statement, it is '
            . 'an ambiguity about what a customer is entitled to.');
    }

    /** An order delivered long enough ago that the default window has closed. */
    private function closedWindowOrder(): Order
    {
        $order = $this->deliveredOrder(now()->subDays(60)->toDateString());

        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED, $policy['state'],
            'premise: this fixture must have a CLOSED window, or the carve-out cases below are '
            . 'satisfied by the window still being open. State was ' . var_export($policy['state'], true));
        $this->assertTrue($policy['enforceable'], 'premise: the fixture must be enforceable.');

        return $order->fresh();
    }
}
