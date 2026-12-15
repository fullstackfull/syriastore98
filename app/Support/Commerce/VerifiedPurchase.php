<?php

namespace App\Support\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * DID THIS STORE'S CUSTOMER ACTUALLY BUY THIS PRODUCT? ONE DEFINITION, ONE PLACE.
 * =================================================================================================
 * `CUST-005` — «التقييمات الموثقة والأسئلة والمفضلة» / *verified reviews, questions and wishlists*
 * (`docs/development/master-plan/DECISION-ID-REGISTER.md`, section 03-B). The register records this
 * requirement as **half-tracked**: product questions appear once in the traceability matrix and
 * **verified reviews appear zero times**. This class is the measurable half of the missing half.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS IS, AND — IMPORTANTLY — WHAT IT IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * It is a READER. It answers a question of FACT about the `orders` table and writes nothing, gates
 * nothing and refuses nothing.
 *
 * **It is not the purchase GATE, and must not be turned into one here.** Whether a review *requires*
 * a completed purchase, and what becomes of the reviews already published without one, is
 * `GAP-312` / owner decision `J19` — a product rule, on a phase that is declared
 * engineering-complete. `Gap193ReviewPurchaseGateAndTenancyTest` pins the gate's absence on purpose.
 * So the storefront writers call this to RECORD what they found and still accept the review; the
 * day the owner answers `J19`, the gate is a single `if` in front of the same call.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PREDICATE, CLAUSE BY CLAUSE, AND WHY EACH ONE IS EVIDENCE RATHER THAN TASTE
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **`store_id` IS EXPLICIT AND IS THE WHOLE CONTROL.** `Order` carries **no** `StoreScope` and is
 *    absent from `config/tenancy.php`'s `scoped_models` (`CLAUDE.md` §1's table), so no global scope
 *    adds a predicate for any principal and `null_tenant => 'open'` never comes into it. An
 *    unpredicated read here would answer "has this id bought this product *anywhere on the
 *    platform*", which is a cross-tenant read of another store's order book.
 *
 * 2. **`is_guest = 0` IS REQUIRED, and this is a SECURITY clause, not a policy one.** A guest
 *    checkout's `orders.customer_id` is the id of the `Customer` the checkout *found or created from
 *    the billing e-mail the buyer typed* — `GAP-214` records that a guest who types a victim's
 *    address has that id adopted "with no proof of ownership". So a guest order's `customer_id` is
 *    an unproven claim and cannot verify anybody. `is_guest = 0` is set at exactly one condition in
 *    each checkout writer — `if (auth('customers')->check())` in
 *    `PaymentController::getProductStatus()` and `PaymentController::whatsapp()` — so it means
 *    *the account holder was signed in*, which is the thing "verified" needs.
 *
 *    THE METHOD, NOT THE LINE, and that is this project's convention rather than a preference:
 *    `CLAUDE.md` §3 records four of five `place_order:<n>` citations being stale, each by a
 *    different amount, and one workstream's citations going stale twice by the change that was
 *    citing them. A method name cannot drift and a grep finds it.
 *
 *    Consequence, recorded rather than hidden: a **POS** counter sale attributed to a customer by
 *    the merchant does not verify them either, because the merchant typed the attribution. That is
 *    the same unproven-claim class and the same answer.
 *
 * 3. **CANCELLED AND RETURNED ORDERS DO NOT VERIFY.** `orders.delivered_status` 2 is `cancelled` and
 *    3 is `return` (`App\Support\Api\OrderStatusContract::KEYS`, derived from the integer and never
 *    from a language file). A purchase that was undone is not a purchase.
 *
 * 3b. **NEITHER DOES A REFUNDED ONE, AND THAT CLAUSE ARRIVED LATE** — with the withdrawal half of
 *    `CUST-005`, 2026-12-05. `OrderRefundController` writes `order_refunds.refund_status` and
 *    **never touches `delivered_status`**: `OrderRefundObserver`'s docblock records that the column
 *    occurs **zero** times in that controller, measured with the tokeniser. So a refunded order
 *    satisfied clause 3 in full and went on verifying a purchase whose money had gone back.
 *
 *    `STATE_REFUNDED` IS THE ONLY STATE THAT MOVES MONEY and therefore the only one in the clause:
 *    `Accept` means the merchant agreed and has not paid, `Cancel` means they refused, `Processing`
 *    is the request as raised. The constant is read FROM that controller rather than restated, for
 *    the same reason `OrderRefundObserver` reads it: two spellings of one state drift.
 *
 *    THE STORE CROSS-CHECK IS NOT DECORATION. `order_refunds.order_id` carries **no foreign key**,
 *    so a refund row filed under store B may name store A's order; without the check, one tenant
 *    would hold a lever over another tenant's review badges. A row whose own `store_id` is NULL
 *    still counts, which is `OrderRefundObserver`'s documented degradation policy verbatim: the
 *    column is `nullable()` and such rows predate the one writer that fills it, and refusing them
 *    would leave a refunded purchase verified for ever — a worse answer than one fewer check.
 *
 *    AND IT IS ON THE SHARED PREDICATE RATHER THAN ON THE WITHDRAWAL, deliberately. If only the
 *    withdrawal knew about refunds, a shopper could delete the review and post it again and the
 *    badge would come back. {@see \App\Support\Commerce\VerifiedPurchaseReversal} re-asks THIS
 *    method, so creation and withdrawal cannot give different answers.
 *
 *    AND IT IS A SECOND QUERY, WHICH IS NOT A STYLE CHOICE. The obvious one-query form — a
 *    `whereNotExists` subquery on the `Order::query()` read — was written first and measured STALE
 *    in both directions: `Order` is `Cachable`, so that read is the caching package's
 *    `CachedBuilder` and a write to `order_refunds` can never invalidate an `orders` entry.
 *    {@see self::settledRefundOrderIds()} carries the measurement and the reason it is not
 *    memoised either, and `mutate-cust005-verified-purchase-withdrawal.py` restores both rejected
 *    shapes so a later reader cannot "simplify" them back in silence.
 *
 * 4. **`payment_status` IS DELIBERATELY *NOT* IN THE PREDICATE, and the reason is measured in this
 *    repository.** Requiring `Paid` would mark every COD buyer unverified for good: the traceability
 *    matrix's `P04-COD-01` row records that `App\Services\CodCollectionService` writes to
 *    `cod_collection_events`. **THAT TABLE NOW HAS A MIGRATION** --
 *    `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`, `P04-COD-01`,
 *    2026-12-04 -- and this clause said it had **none** until then, concluding that "no COD order
 *    can ever be settled through the approved mechanism". **THE CONCLUSION BELOW IS UNCHANGED AND
 *    THE PREMISE IS NOW STRONGER, WHICH IS WHY THE CORRECTION IS WORTH MAKING RATHER THAN DELETING
 *    THE CLAUSE:** a COD order can now settle, but ONLY against an authoritative collection event,
 *    so a COD order is `Unpaid` for its whole delivery life and `Paid` only once cash is recorded
 *    and evidenced. Requiring `Paid` here would therefore still mark every COD buyer unverified for
 *    the entire period they are a real customer, and would mark them unverified for good in any
 *    environment where the migration has not been run -- which is production until the owner runs
 *    it. And `P04-COD-02` records that asserting `Paid` on a COD order at creation is refused
 *    outright by owner decision `D-06`. COD is a named
 *    Phase 04 scope element and a first-class Syrian payment method. A clause that silently excluded
 *    it would be a product decision disguised as a technicality.
 *
 *    It follows that an **unpaid, uncancelled, not-yet-delivered** online order verifies a purchase
 *    under this definition. That is the one clause of this predicate a reasonable owner might want
 *    tightened, it is named in the report as such, and {@see self::WITHDRAWN_FULFILMENT_STATUSES}
 *    plus {@see self::qualifyingOrders()} are the only two places a tightening would touch.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE LINE MATCH IS DONE IN PHP AND NOT IN SQL
 * -------------------------------------------------------------------------------------------------
 *
 * `orders` records its lines twice and neither is queryable portably. `orders.product_id` is a
 * **comma-joined string** of the distinct ids (`PaymentController::getProductStatus()` builds it
 * with `array_unique(...)` then `implode(',', ...)`), which needs `FIND_IN_SET` — absent from SQLite, and
 * `CLAUDE.md` §1 records that MySQL-only SQL in `selectRaw` is how 3,660 lines of `ReportController`
 * became structurally untestable. `orders.product_json` is a `text` blob. So the candidate set is
 * narrowed in SQL by the three indexed/cheap columns and the line match runs in PHP, which keeps the
 * whole thing reachable by the Feature suite.
 *
 * The decode mirrors `App\Models\Order::orderData()`'s own reader exactly — `$line['product_id'] ??
 * $line['id']`, and the single-line-not-a-list shape that reader also unwraps — because a second
 * spelling of "which key holds the product id" is how this codebase's writer families have
 * repeatedly drifted (`ReviewTargetOwnership`'s docblock is the worked example).
 *
 * @see \App\Support\Commerce\ReviewTargetOwnership  the sibling predicate on the same table
 * @see \Tests\Feature\Security\Gap193ReviewPurchaseGateAndTenancyTest  pins the GATE's absence
 * @see \Tests\Feature\Commerce\VerifiedPurchaseReviewTest  this class and its two writers
 */
final class VerifiedPurchase
{
    /**
     * `orders.delivered_status` values that withdraw the purchase: 2 `cancelled`, 3 `return`.
     *
     * Integers, matching `OrderStatusContract::KEYS`, because the column is an integer and the key
     * is derived from it. Not a translated label, and not a string: `delivered_status` is written as
     * an int by every checkout writer.
     */
    public const WITHDRAWN_FULFILMENT_STATUSES = [2, 3];

    /**
     * The id of the earliest order in which this store's customer bought this product, or null.
     *
     * Earliest rather than latest so the recorded value is STABLE: a later order for the same
     * product must not change what an already-published review says it was verified by.
     *
     * @param  mixed  $customerId  the reviewer's `customers.id`, derived from the authenticated
     *                             principal — NEVER from request input (`CLAUDE.md` §1)
     * @param  mixed  $productId   the product being reviewed, already store-verified by the caller
     * @param  mixed  $storeId     the store, from the route or the principal
     */
    public static function orderIdFor($customerId, $productId, $storeId): ?int
    {
        $customerId = self::positiveInt($customerId);
        $productId = self::positiveInt($productId);
        $storeId = self::positiveInt($storeId);

        if ($customerId === null || $productId === null || $storeId === null) {
            return null;
        }

        foreach (self::qualifyingOrders($customerId, $storeId) as $order) {
            if (self::orderContains($order, $productId)) {
                return (int) $order->id;
            }
        }

        return null;
    }

    /** Did this store's customer buy this product? The boolean form of {@see self::orderIdFor()}. */
    public static function isVerified($customerId, $productId, $storeId): bool
    {
        return self::orderIdFor($customerId, $productId, $storeId) !== null;
    }

    /**
     * The candidate orders: this store, this signed-in customer, not cancelled, not returned.
     *
     * `orderBy('id')` is the stability guarantee above. Only the three columns the line match needs
     * are selected — `product_json` is a `text` column and an order's blob is unbounded.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Order>
     */
    private static function qualifyingOrders(int $customerId, int $storeId)
    {
        $candidates = Order::query()
            ->where('store_id', $storeId)
            ->where('customer_id', $customerId)
            // Clause 2 of the docblock. `is_guest` is `integer` with default 0 and is written as
            // 0 or 1 by both checkout writers, so a loose comparison cannot admit a guest row.
            ->where('is_guest', 0)
            ->whereNotIn('delivered_status', self::WITHDRAWN_FULFILMENT_STATUSES)
            ->orderBy('id')
            ->get(['id', 'product_json', 'product_id']);

        $settled = self::settledRefundOrderIds($candidates, $storeId);

        if ($settled === []) {
            return $candidates;
        }

        return $candidates->reject(
            fn ($order) => in_array((int) $order->id, $settled, true)
        )->values();
    }

    /**
     * Which of these orders carry a SETTLED refund. Clause 3b, as a SECOND query, deliberately.
     *
     * THE OBVIOUS FORM WAS A `whereNotExists` SUBQUERY ON THE READ ABOVE, AND IT WAS MEASURABLY
     * WRONG. `Order` is `Cachable`, so `Order::query()` is the caching package's `CachedBuilder`
     * and the result is keyed on the query and its bindings. That cache is invalidated by writes to
     * the **`orders`** model and by nothing else — a write to `order_refunds` cannot reach it. So a
     * caller that had asked this question before a refund settled went on getting the pre-refund
     * answer, for as long as the entry lived: measured 2026-12-05, both directions, on SQLite with
     * `CACHE_STORE=array` — with no warming read the subquery answered `null` correctly, and with
     * one taken before the refund it answered the order id after it. Production is
     * `CACHE_STORE=database`, where such an entry outlives the request.
     *
     * Splitting it keeps each half honest: the `orders` read stays cached and IS correctly
     * invalidated (every fulfilment write goes through the model), while this read never reaches
     * the model layer at all, so it cannot be stale. It is the same reasoning `CLAUDE.md` §1
     * records for the two spellings of a builder decrement — one through the model, one straight
     * at the table — used in the
     * direction that happens to be useful here rather than hazardous.
     *
     * `order_refunds` is a core table — its migration is `2024_02_07_071800` and
     * `OrderRefundController` depends on it unconditionally — so there is no `hasTable()` guard.
     *
     * WHY NOT `OrderRefund::query()->withoutGlobalScopes()`, which is the obvious alternative and
     * would have left both raw-query censuses untouched. `OrderRefund` is `Cachable` AND in
     * `config/tenancy.php`'s `scoped_models`, so that form needs the scope hatch — because
     * `StoreScope::resolveTenant()` reads the DEFAULT guard, and on a console path or a storefront
     * request no tenant resolves while on a merchant panel request the wrong one might — and it is
     * cached. Today every writer of `refund_status` uses a MODEL update, so the entry would in fact
     * be flushed; `OrderRefundObserver`'s docblock asserts that premise, which is why the observers
     * work at all. But that is a property of the CURRENT writers, and this predicate is the one
     * thing standing between a refunded purchase and a badge still advertising it: a single future
     * builder update on that table anywhere would make it answer from before the refund,
     * silently, for the life of the cache entry. A read that never reaches the model layer cannot
     * be stale, so the trade is deliberate. The cost is one more raw entry point in `app/`,
     * declared in `RawQueryTenancyInventoryTest` and `BuilderRawQueryVisibilityTest` with this
     * reasoning.
     *
     * AND THE SECOND HALF OF THAT COST WAS PREDICTED WRONGLY HERE, so the correction is kept
     * rather than overwritten: this paragraph read *“the statement NAMES `store_id`, so the
     * unscoped half of neither census moves”*. It moved — `order_refunds` 2 -> 3 — and the
     * reason is the INSTRUMENT, not this statement. `RawQueryTenancyInventoryTest::statementAt()`
     * bounds its line walk by `min($index + 25, count($lines))` over the SPARSE array
     * `codeLines()` returns, so for any site whose line number exceeds the file's code-line
     * COUNT the walk never runs and only the first line is classified. This file is 353 lines
     * of which 96 are code, with the statement at 272, and the `store_id` predicate is on a
     * continuation line inside a closure. Measured repo-wide while declaring it: **190 of 408**
     * raw sites are truncated the same way, so that column is systematically over-reported.
     * Reported with the measurement in the census rather than fixed in this slice, because a
     * one-line change to that bound re-classifies sites across a map every lane touches. The
     * predicate itself is proved behaviourally, not by a grep, in
     * `VerifiedPurchaseWithdrawalTest::test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order`.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Order>  $candidates
     * @return array<int, int>
     */
    private static function settledRefundOrderIds($candidates, int $storeId): array
    {
        $ids = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        /*
         * NOT MEMOISED, DELIBERATELY, and the obvious `static $memo` was written here first and
         * taken out again. A static cache on a class method lives for the whole PHP process, so it
         * would reproduce exactly the staleness this split exists to remove -- the refund observer
         * asks this question immediately AFTER the write that a cached answer predates. Called once
         * per `orderIdFor()`, which is once per review re-assessed, so there is nothing to save.
         */
        return DB::table('order_refunds')
            ->whereIn('order_id', $ids)
            ->where('refund_status', OrderRefundController::STATE_REFUNDED)
            /*
             * The store cross-check. `order_refunds.order_id` carries NO foreign key, so a row
             * filed under store B may name store A's order; without this, one tenant holds a lever
             * over another tenant's review badges. A NULL `store_id` still counts — the column is
             * `nullable()` and such rows predate the one writer in `app/` that fills it — which is
             * `OrderRefundObserver`'s documented degradation policy verbatim.
             */
            ->where(static function ($sameStore) use ($storeId) {
                $sameStore->whereNull('store_id')->orWhere('store_id', $storeId);
            })
            ->pluck('order_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Does this order's line list name the product?
     *
     * `product_json` first, because it is the authoritative per-line record; the comma-joined
     * `orders.product_id` is the fallback for rows whose json is absent, empty or unreadable (a NULL
     * `product_json` is a real shape — `Order::return()`'s own null guard records it).
     */
    private static function orderContains(Order $order, int $productId): bool
    {
        $lines = json_decode((string) $order->product_json, true);

        if (is_array($lines) && $lines !== []) {
            // `Order::orderData()` unwraps exactly this shape: a SINGLE line stored as an object
            // rather than a list of one. Same spelling, so the two cannot disagree.
            if (isset($lines['id']) || isset($lines['product_id'])) {
                $lines = [$lines];
            }

            foreach ($lines as $line) {
                if (! is_array($line)) {
                    continue;
                }

                $lineProductId = self::positiveInt($line['product_id'] ?? ($line['id'] ?? null));

                if ($lineProductId === $productId) {
                    return true;
                }
            }
        }

        // The CSV fallback. Split and compare as integers rather than with `in_array` on strings:
        // `'12'` and `'12 '` are the same product and `str_contains('112', '12')` is not a match.
        foreach (explode(',', (string) $order->product_id) as $candidate) {
            if (self::positiveInt($candidate) === $productId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A strictly-validated positive integer, or null.
     *
     * `filter_var` rather than `is_numeric` or a cast, for the reason `ReviewTargetOwnership`
     * records: MySQL coerces `'5abc'` to 5 in a `WHERE`, and a cast turns junk into 0 — and 0 is a
     * `customers.id` nobody has and an `orders.customer_id` every guest row carries by default.
     */
    private static function positiveInt($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) && ! is_float($value)) {
            return null;
        }

        $int = filter_var(is_float($value) ? (string) $value : trim($value), FILTER_VALIDATE_INT);

        return ($int === false || $int <= 0) ? null : $int;
    }
}
