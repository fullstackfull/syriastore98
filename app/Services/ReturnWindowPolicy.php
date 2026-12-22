<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * THE RETURN WINDOW.  OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.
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
 *   >  delivery date for historical orders where evidence is missing."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT EXISTED BEFORE, RE-MEASURED RATHER THAN INHERITED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Nothing. `14f514dcf` removed an `Order::getReturnDateAttribute()` that *expressed* a window and
 * could never have computed one, and left the window itself as an owner decision. Its premise was
 * re-measured against the booted schema here, in BOTH directions, as CLAUDE.md requires of any
 * document's claim about the schema:
 *
 *   `shippings`        id, name, description, slug, store_id, created_at, updated_at
 *   `shipping_methods` id, method_name, zone_id, cost, product_cost, calculation_type,
 *                      shipping_requires, store_id, created_at, updated_at
 *
 * `return_order_dutation` — that exact misspelling, which the removed accessor read — is **absent
 * from both**, and a scan of EVERY column in the schema for `/return|dutation|durat/i` answers
 * exactly five, none of them a duration: `orders.return_price`, `orders.return_status`,
 * `orders.return_date`, `plan_requests.duration`, `plans.duration`. So the window had no home, and
 * this class gives it one **beside** `orders.return_date` rather than over it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE AUTHORITATIVE DELIVERY TIMESTAMP IS `orders.delivery_date`, AND IT IS A `date`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Measured, not assumed. There is no `delivered_at` column, no delivery-boy confirmation timestamp,
 * and `order_fulfilment_stages` records `picked`/`packed` only — its own header states that
 * **nothing there writes `orders`**. Four sites stamp `delivery_date`, all on the transition to
 * delivered: `Order::order_status_change()`'s `delivered` arm (the writer five doors share),
 * `Api\DashboardController::updateStatus()` case 1 (the shipped Flutter admin app),
 * `Api\DeliverySyriaOrderController::updateStatus()` case 1 (the courier push), and
 * `OrderController`'s merchant quick action.
 *
 * **TWO MEASURED PROPERTIES OF THAT COLUMN SHAPE THIS READER, and neither is obvious.**
 *
 * 1. **IT IS A `date` AND ALL FOUR WRITERS ASSIGN A CARBON.** `pragma_table_info` reports `date`
 *    (against `datetime` for `order_date`), and `now()` binds as `'Y-m-d H:i:s'`. **MySQL truncates
 *    that silently; SQLite keeps it.** So the identical production assignment is stored as
 *    `2026-03-10` on one engine and `2026-03-10 23:45:12` on the other, and a boundary computed
 *    from the raw string would move by a day between them for a late-evening delivery. That decides
 *    whether a real customer keeps a return right, so {@see self::deliveredOn()} normalises to a
 *    CALENDAR DAY before anything is added to it. This is the same engine divergence `14f514dcf`
 *    corrected at the three `return_date` writers and recorded, by name, as still open here; the
 *    writers are deliberately not changed in this package (see RESIDUALS below).
 *
 * 2. **`Order::getDeliveryDateAttribute()` SHADOWS THE COLUMN.** It returns the real value
 *    suppressed unless `delivered_status == 1`, so a RETURNED order (status 3) reports **no**
 *    delivery date through the model — which is precisely the moment a window is being disputed.
 *    `14f514dcf` recorded that accessor and deliberately left it alone. So this reader takes the
 *    **stored** attribute (`getRawOriginal()` / the raw row), never `$order->delivery_date`.
 *    `ReturnWindowPolicyTest::test_a_returned_order_still_reports_the_window_it_had` pins both
 *    halves, the accessor's behaviour as a premise and this reader's answer as the contract.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TERMS ARE A STORED FACT ABOUT THE ORDER, NOT A LIVE READ OF TODAY'S SETTING
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `order_return_policies` holds one immutable row per order, written by
 * {@see self::captureForOrder()} from `OrderObserver::created()` — the one place every order write
 * passes through, which is the argument that observer's own docblock makes about the thirteen
 * writers: *"A control that must be remembered at every branch is a control that will be missed at
 * one."*
 *
 * A live read of `configuredDaysFor()` would satisfy every other case in the test file and fail
 * `test_a_later_setting_change_does_not_move_an_existing_orders_entitlement`, which is the ruling's
 * own clause: a merchant shortening their window must not shorten it for orders already placed.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * FIVE STATES, AND THREE OF THEM MUST NEVER REFUSE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `policy_not_recorded`         no snapshot -> the order predates this change. NOT ENFORCEABLE.
 *   `not_delivered`               `delivered_status != 1`. The window has not started.
 *   `delivery_date_not_recorded`  delivered, stamp missing or unreadable. NOT ENFORCEABLE.
 *   `open`                        within the window.
 *   `closed`                      past it. The only state a refusal can come from.
 *
 * The first and third are the owner's two explicit prohibitions:
 *
 *   - *"Do not invent a delivery date for historical orders where evidence is missing."* A delivered
 *     order with no readable stamp does **not** fall back to `order_date` — which is exactly what
 *     the removed accessor did, and why every *"Returned on"* surface printed the day the order was
 *     placed. A window with no start has no end.
 *   - *"No retrospective denial of existing legitimate return rights."* Before this change there was
 *     no window at all, so every delivered order was returnable indefinitely. The snapshot is
 *     written at CREATION only, so an order that existed before the feature has none and is never
 *     refused. **This is why `forOrder()` does not capture lazily**, which was the first shape
 *     drafted: a lazy capture would stamp today's setting onto a seven-year-old order and close a
 *     window that was never opened.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE STATUTORY CARVE-OUT IS THE PLATFORM'S OWN RETURN REASONS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `OrderRefund::RefundReason()` already offers six reasons on the shopper's refund form, and three
 * of them describe goods that are defective, incorrect or misdescribed. {@see self::PROTECTED_REASONS}
 * is those three, by their exact stored strings — the ruling says to hook into the existing notion
 * rather than invent a parallel one, and a `ReturnWindowPolicyTest` case asserts every entry is
 * still one of that method's keys, so a vocabulary change cannot leave the carve-out unreachable.
 *
 * `App\Services\ReturnInspection`'s verdicts are the MERCHANT's post-receipt judgement of a
 * returned item's condition, recorded after the goods are back. They cannot gate a request, because
 * at request time the goods have not moved. That is why the carve-out keys on the shopper's stated
 * reason and not on a verdict.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * FAILURE POSTURE: EVERY UNCERTAINTY FAVOURS THE SHOPPER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A missing table, an unreadable row, an unparseable date, a failed capture — every one of them
 * answers *"not enforceable"*, so the gate withholds nothing. That is the opposite direction from
 * `ReturnInspection::blocksRestock()`, which also fails open, and from `RefundPolicy::allows()`,
 * which fails closed, and the difference is deliberate: this gate REFUSES A CUSTOMER A RIGHT, so a
 * read it cannot complete must not be the reason a return is turned down. A write that cannot
 * happen is logged and the order still completes — an order that fails to save because its return
 * terms could not be recorded would be a far worse defect than an order with no recorded terms.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * RESIDUALS, NAMED RATHER THAN LEFT SILENT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 1. **The four `delivery_date = now()` writers still bind a Carbon into a `date` column.** This
 *    reader is immune (it normalises), but the stored bytes still differ between engines and any
 *    future reader that does `substr($row->delivery_date, 0, 10)` would inherit the divergence. It
 *    is a one-line in-place correction at each site, identical to the one `14f514dcf` made for
 *    `return_date`, and it is NOT made here because it changes the value SQLite stores and this
 *    package has no mandate over the four status doors' payloads. Reported, not taken.
 * 2. **The window is enforced at the shopper's own refund-request door only.** A merchant
 *    marking a return through `Order::order_status_change()` is not gated: accepting a late return
 *    is a merchant's prerogative and refusing it would be a new restriction on the merchant rather
 *    than a customer protection. Stated so that the absence is not read as an oversight.
 * 3. **No backfill.** Orders placed before the migration have no snapshot and are never enforced.
 *    A backfill would be a production data write and is not authorised.
 */
final class ReturnWindowPolicy
{
    public const TABLE = 'order_return_policies';

    /** The owner's proposed initial default, Decision 10. CALENDAR days, from confirmed delivery. */
    public const DEFAULT_WINDOW_DAYS = 14;

    /**
     * A ceiling on what a merchant may configure, so a typo cannot store a window the platform
     * cannot reason about (and `window_days` is an `unsignedInteger`). A year is longer than any
     * statutory period this platform's markets impose, so it bounds nothing a merchant would
     * legitimately want.
     */
    public const MAX_WINDOW_DAYS = 365;

    /** The per-store setting. A `settings` row, which is this platform's per-store config. */
    public const SETTING_NAME = 'return_window_days';

    /** The only basis today, and the one the ruling names. Stored, not assumed. */
    public const BASIS_CONFIRMED_DELIVERY = 'confirmed_delivery';

    /** Bumped if the SHAPE of the stored terms ever changes, so an old row stays readable. */
    public const TERMS_VERSION = 1;

    /* ── the five states ─────────────────────────────────────────────────────────────────────── */

    public const STATE_NOT_RECORDED = 'policy_not_recorded';
    public const STATE_NOT_DELIVERED = 'not_delivered';
    public const STATE_DELIVERY_DATE_NOT_RECORDED = 'delivery_date_not_recorded';
    public const STATE_OPEN = 'open';
    public const STATE_CLOSED = 'closed';

    /**
     * MANDATORY RIGHTS THE SETTING CANNOT REMOVE — defective, incorrect or misdescribed goods.
     *
     * These are three of the six keys of `App\Models\OrderRefund::RefundReason()` verbatim,
     * backtick and full stop included, because that is what the shopper's form posts and what
     * `order_refunds.refund_reason` stores. The other three — *"The Customer Bought the Wrong
     * Item."*, *"The Product is No Longer Needed."* and *"Other"* — are the discretionary
     * (buyer's-remorse) reasons the window exists to bound.
     *
     * @var list<string>
     */
    public const PROTECTED_REASONS = [
        'The Product Didn`t Match the Description.',
        'The Product Was Damaged Upon Arrival.',
        'The Merchant Shipped the Wrong Item.',
    ];

    /**
     * The refusal shown when a discretionary return is asked for after the window closed.
     *
     * A new sentence, so it goes through `__()` and is added to both language catalogues — the
     * reasoning `FulfilmentStateMachine`'s two new messages record: an ESTABLISHED string on a
     * shipped path is left byte-for-byte, a new one is localisable from the start.
     */
    public const MESSAGE_CLOSED = 'The return window for this order closed on :date.';

    /** Whether the snapshot table exists. Production until an owner runs the migration: false. */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The window a store has configured, in calendar days, or the authorised default.
     *
     * The store id is an ARGUMENT and the predicate is written here, never inherited:
     * `Setting` resolves through `Utility::GetValueByName()` elsewhere, which falls back to
     * `getCurrentStore() ?: getRouteStoreId()` when given no store — and for a shopper on a
     * storefront that is the wrong question. A store id that does not resolve answers the DEFAULT
     * rather than the first matching row in the table.
     *
     * AN UNUSABLE STORED VALUE FALLS BACK TO THE DEFAULT, NOT TO ZERO. `(int) 'abc'` is `0`, and
     * `0` is the shortest window the platform can express — so a typo in a settings field would
     * silently remove a shopper's entitlement. Parsed with `filter_var(..., FILTER_VALIDATE_INT)`
     * for the reason CLAUDE.md §4 gives about `is_numeric`: it accepts `'5.9'`.
     *
     * @param  mixed  $storeId
     */
    public static function configuredDaysFor($storeId): int
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0) {
            return self::DEFAULT_WINDOW_DAYS;
        }

        try {
            $raw = Setting::where('store_id', $store)
                ->where('name', self::SETTING_NAME)
                ->value('value');
        } catch (\Throwable $e) {
            return self::DEFAULT_WINDOW_DAYS;
        }

        $days = filter_var(is_string($raw) ? trim($raw) : $raw, FILTER_VALIDATE_INT);

        if ($days === false || $days < 0 || $days > self::MAX_WINDOW_DAYS) {
            return self::DEFAULT_WINDOW_DAYS;
        }

        return $days;
    }

    /**
     * Record the terms that apply to a newly created order. Idempotent; never rewrites.
     *
     * Called from `OrderObserver::created()`. Returns whether a row now exists for the order.
     *
     * EVERY FAILURE IS SWALLOWED AND LOGGED, deliberately, and for the reason the observer's own
     * financial limb records: a throw here would roll back the whole order write on the two
     * storefront writers (`P4-F026` gave them a transaction), so a store whose snapshot cannot be
     * written would stop selling. An order with no recorded terms is never enforced — the
     * shopper-favourable direction — which is exactly the outcome a failed write should produce.
     */
    public static function captureForOrder(Order $order): bool
    {
        if (! self::available()) {
            return false;
        }

        /*
         * `getAttributes()` AND NOT `$order->store_id`, the hazard `OrderObserver::created()`
         * records: Eloquent's `getAttribute()` falls through to the RELATIONSHIP resolver for a
         * name that is not a loaded column and throws `LogicException`, which `??` does not
         * suppress. A thin-schema Unit test is how that was found.
         */
        $attributes = $order->getAttributes();

        $orderId = filter_var($order->getKey(), FILTER_VALIDATE_INT);
        $storeId = filter_var($attributes['store_id'] ?? null, FILTER_VALIDATE_INT);

        if ($orderId === false || $orderId <= 0 || $storeId === false || $storeId <= 0) {
            return false;
        }

        try {
            /*
             * SCOPED, AND THE SCHEMA'S HEADER IS WHY: *"`store_id` is here as the tenancy
             * predicate -- `ReturnWindowPolicy` writes `where('store_id', ...)` itself on every
             * read."* It did not, and `ServiceLayerRawQueryInventoryTest` is what found the two
             * sites. A docblock asserting a property of a METHOD is prose; nothing checked it.
             *
             * The predicate changes the answer to the idempotency question from *"does anyone hold
             * terms for this order id"* to *"do WE"*. With `UNIQUE(order_id)` the insert below then
             * cannot succeed where another store already holds the id, so this store records
             * nothing and the order is never enforced -- the shopper-favourable outcome this
             * class's header requires of a failed write. The alternative, which is what the
             * unpredicated check did, is to ADOPT the foreign row and report success: one store's
             * order enforcing another store's window.
             * `ReturnWindowPolicyTest::test_the_write_once_check_does_not_answer_with_another_stores_row`
             * drives it.
             */
            if (DB::table(self::TABLE)
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)
                ->exists()) {
                return true;
            }

            $days = self::configuredDaysFor($storeId);

            /*
             * WHERE THE FIGURE CAME FROM, recorded so that a dispute can tell a merchant's own
             * choice from the platform's default. `configuredDaysFor()` answers the default both
             * when no setting exists AND when the stored one is unusable, so "the store has a row"
             * is not enough: the row must also be the figure that was used.
             */
            $stored = self::storedSettingFor($storeId);
            $source = ($stored !== null && $stored === $days) ? 'store_setting' : 'platform_default';

            DB::table(self::TABLE)->insert([
                'store_id' => $storeId,
                'order_id' => $orderId,
                'window_days' => $days,
                'basis' => self::BASIS_CONFIRMED_DELIVERY,
                'terms' => json_encode([
                    'version' => self::TERMS_VERSION,
                    'window_days' => $days,
                    'basis' => self::BASIS_CONFIRMED_DELIVERY,
                    'source' => $source,
                    'protected_reasons' => self::PROTECTED_REASONS,
                ], JSON_UNESCAPED_UNICODE),
                'captured_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (\Throwable $e) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
            /*
             * Registered in `docs/security/P01-OBSERVABILITY-INVENTORY.md`. An order with no
             * recorded terms is never enforced, so this line is the only trace that a shopper's
             * stated window was not written down.
             */
            Log::warning('return-policy terms were not recorded for an order', [
                'order_id' => $orderId,
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The store's own stored window, as a usable number, or null when it has none or it is not
     * usable. Only for the `source` field of the terms; the window itself comes from
     * {@see self::configuredDaysFor()}, which is the one place the fallback is decided.
     */
    private static function storedSettingFor($storeId): ?int
    {
        try {
            $raw = Setting::where('store_id', $storeId)
                ->where('name', self::SETTING_NAME)
                ->value('value');
        } catch (\Throwable $e) {
            return null;
        }

        if ($raw === null) {
            return null;
        }

        $days = filter_var(is_string($raw) ? trim($raw) : $raw, FILTER_VALIDATE_INT);

        if ($days === false || $days < 0 || $days > self::MAX_WINDOW_DAYS) {
            return null;
        }

        return $days;
    }

    /**
     * The return window as it stands for one order, right now.
     *
     * @param  Order|object  $order  an `Order`, or any object carrying the raw order columns.
     * @return array{state:string, window_days:?int, basis:?string, delivered_on:?string,
     *               closes_on:?string, days_left:?int, open:bool, enforceable:bool}
     */
    public static function forOrder($order): array
    {
        $empty = [
            'state' => self::STATE_NOT_RECORDED,
            'window_days' => null,
            'basis' => null,
            'delivered_on' => null,
            'closes_on' => null,
            'days_left' => null,
            'open' => false,
            'enforceable' => false,
        ];

        if ($order === null || ! self::available()) {
            return $empty;
        }

        $orderId = filter_var(self::column($order, 'id'), FILTER_VALIDATE_INT);

        if ($orderId === false || $orderId <= 0) {
            return $empty;
        }

        /*
         * THE TENANCY PREDICATE, DERIVED FROM THE ORDER AND NEVER FROM A RESOLVED TENANT.
         *
         * This table is not in `config/tenancy.php`'s `scoped_models`, and `null_tenant => 'open'`
         * means an unresolved tenant adds NO predicate rather than a narrow one -- so a read with
         * no `store_id` of its own is answered by whichever store's row carries the id. `Order`
         * itself carries no global scope at all, so a caller that resolved its order with a bare
         * `Order::find($id)` has already crossed the tenant boundary before reaching here.
         *
         * FAIL CLOSED. An order whose store cannot be named gets `$empty` -- the same answer an
         * order placed before this change gets, and one the product already handles everywhere:
         * no terms disclosed, nothing enforceable. Widening the query instead would disclose
         * another store's agreed terms to settle a dispute about this one.
         * `ReturnWindowPolicyTest::test_a_reader_that_cannot_name_a_store_is_refused_rather_than_served`
         * drives all four shapes.
         */
        $storeId = filter_var(self::column($order, 'store_id'), FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId <= 0) {
            return $empty;
        }

        try {
            $row = DB::table(self::TABLE)
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)
                ->first();
        } catch (\Throwable $e) {
            return $empty;
        }

        if ($row === null) {
            /* The order predates this change. Never enforced. See the class header. */
            return $empty;
        }

        $windowDays = (int) $row->window_days;
        $basis = (string) $row->basis;

        /*
         * ═══════════════════════════════════════════════════════════════════════════════════════
         * THE STAMP DECIDES, AND `delivered_status` ONLY BREAKS THE TIE. THIS ORDERING IS MEASURED
         * ═══════════════════════════════════════════════════════════════════════════════════════
         *
         * The obvious shape -- *"refuse unless `delivered_status == 1`, then read the stamp"* --
         * was written first and `test_a_returned_order_still_reports_the_window_it_had` caught it.
         * A RETURNED order carries `delivered_status = 3`, so that shape answered `not_delivered`
         * and no window AT ALL for the one order whose window is actually being disputed: the
         * merchant and the shopper looking at a return both lose the dates it turned on.
         *
         * `orders.delivery_date` is stamped by exactly four sites and all four are the transition
         * TO delivered (see the class header), so **a readable stamp is itself the evidence of
         * delivery**, whatever the status has since become. `delivered_status` is then only needed
         * to tell the two STAMPLESS cases apart:
         *
         *   stamp present              -> the window, computed. Status is irrelevant.
         *   no stamp, status == 1      -> delivered, evidence missing. NOT ENFORCEABLE.
         *   no stamp, any other status -> not delivered yet. The window has not started.
         *
         * The comparison stays LOOSE (`== 1`), which is what every existing reader uses
         * (`Order::getDeliveryDateAttribute()`, `Order::product_return()`, the storefront refund
         * gate): a strict `=== 1` would read the string `'1'` that `Api\DashboardController` and
         * `Api\DeliverySyriaOrderController` write as NOT delivered.
         */
        $deliveredOn = self::deliveredOn($order);
        $delivered = self::column($order, 'delivered_status');

        if ($deliveredOn === null) {
            return array_merge($empty, [
                'state' => ($delivered == 1)
                    /* "Do not invent a delivery date where evidence is missing." */
                    ? self::STATE_DELIVERY_DATE_NOT_RECORDED
                    : self::STATE_NOT_DELIVERED,
                'window_days' => $windowDays,
                'basis' => $basis,
            ]);
        }

        /*
         * THE BOUNDARY. `window_days` CALENDAR days added to the delivery day, and the resulting
         * day is INSIDE the window: a stated "14 days to return" that expired on day 14 would give
         * the shopper 13. A window of 0 is therefore the delivery day itself and nothing after it,
         * which is an expressible configuration rather than an accident.
         *
         * Both sides are `startOfDay()`, so the comparison is between CALENDAR DAYS and not
         * between instants — the same reason `CarrierPerformance` gives for its own day counts, and
         * the reason this answer is identical on MySQL and SQLite although the two store the
         * delivery stamp differently.
         */
        $closesOn = $deliveredOn->copy()->addDays($windowDays)->startOfDay();
        $today = Carbon::now()->startOfDay();

        $open = $today->lessThanOrEqualTo($closesOn);

        return [
            'state' => $open ? self::STATE_OPEN : self::STATE_CLOSED,
            'window_days' => $windowDays,
            'basis' => $basis,
            'delivered_on' => $deliveredOn->toDateString(),
            'closes_on' => $closesOn->toDateString(),
            'days_left' => (int) $today->diffInDays($closesOn, false),
            'open' => $open,
            'enforceable' => true,
        ];
    }

    /** Whether a stated return reason carries mandatory rights the window cannot bound. */
    public static function isStatutoryProtected($reason): bool
    {
        if (! is_string($reason)) {
            return false;
        }

        $needle = mb_strtolower(trim($reason));

        if ($needle === '') {
            return false;
        }

        /*
         * AN EXACT MATCH, case- and whitespace-insensitive, and NOT a prefix or substring match.
         * The stored value is one of six exact strings. A loose match would make `Other damaged`
         * protected, and `Other` is the discretionary catch-all — so the carve-out would be
         * selectable by anyone who typed the right word into the free-text field beside it.
         */
        foreach (self::PROTECTED_REASONS as $protected) {
            if (mb_strtolower($protected) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why a return must be refused on this order, or `null` when it may proceed.
     *
     * @param  Order|object  $order
     * @param  mixed  $reason  the shopper's stated return reason, as posted.
     */
    public static function refusalFor($order, $reason): ?string
    {
        if (self::isStatutoryProtected($reason)) {
            /* Mandatory rights. The setting cannot remove them — Decision 10. */
            return null;
        }

        $policy = self::forOrder($order);

        if (! $policy['enforceable'] || $policy['state'] !== self::STATE_CLOSED) {
            return null;
        }

        return (string) __(self::MESSAGE_CLOSED, ['date' => (string) $policy['closes_on']]);
    }

    /**
     * The delivery day as a calendar day, taken from the STORED column.
     *
     * Not `$order->delivery_date`: `Order::getDeliveryDateAttribute()` suppresses the column unless
     * `delivered_status == 1`, so a returned order — the one whose window is being disputed — would
     * answer null through the model. See the class header.
     */
    private static function deliveredOn($order): ?Carbon
    {
        $raw = self::column($order, 'delivery_date');

        if ($raw instanceof \DateTimeInterface) {
            return Carbon::instance($raw)->startOfDay();
        }

        if (! is_string($raw)) {
            return null;
        }

        $raw = trim($raw);

        /*
         * `0000-00-00` is MySQL's zero date, which a legacy row can hold and which `strtotime()`
         * reads as a real moment in the year -1. It is "no date", so it is refused here rather than
         * silently becoming a window that closed two thousand years ago.
         */
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return null;
        }

        /*
         * THE CALENDAR DAY, AND ONLY THE CALENDAR DAY. MySQL stores `2026-03-10` for the `now()`
         * all four writers assign; SQLite stores `2026-03-10 23:45:12`. Taking the first ten
         * characters makes the two identical before any arithmetic, which is what keeps the
         * boundary engine-independent.
         */
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m) !== 1) {
            return null;
        }

        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $m[1] . '-' . $m[2] . '-' . $m[3])->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** One column of an `Order` model or of a raw row, read without touching an accessor. */
    private static function column($order, string $name)
    {
        if ($order instanceof Order) {
            $attributes = $order->getAttributes();

            return $attributes[$name] ?? null;
        }

        if (is_object($order)) {
            return $order->{$name} ?? null;
        }

        if (is_array($order)) {
            return $order[$name] ?? null;
        }

        return null;
    }
}
