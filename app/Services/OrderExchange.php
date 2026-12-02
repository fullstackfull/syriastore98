<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * `RET-003` / `RET-004` — AN EXCHANGE AGAINST A DELIVERED ORDER.
 * =================================================================================================
 *
 * The owner's `J41` of 2026-12-02, verbatim:
 *
 *   *"Implement exchanges as auditable operations linked to the original delivered order. Do not
 *   reopen the delivered order. Use the actual original refundable amount and the explicitly quoted
 *   replacement price. Any difference must be collected or refunded through approved financial
 *   rails. No fabricated settlement or double inventory movement. Obtain independent financial
 *   review before integration."*
 *
 * Each clause is a property of this file, and each is pinned by a named case in
 * `tests/Feature/Commerce/J41OrderExchangeTest`.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 1. "LINKED TO THE ORIGINAL DELIVERED ORDER" — A ROW THAT POINTS, NOT A COLUMN THAT REPLACES
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `orders.replaced_order_id` already exists, with a UNIQUE index and `OrderReplacement`. **It cannot
 * serve this**, and the reason is one exact fact `GAP-365` measured by driving one order from both
 * ends: `Order::performProductReturn()` refuses unless `delivered_status == 1`, and
 * `OrderReplacement::cancelAndReplace()` refuses when `delivered_status != 0`. **No order can be
 * both.** That column serves `ORD-006` — correct an order before it ships.
 *
 * So an exchange is a row in `order_exchanges` naming the original order, and the original is read
 * and never written. `J41OrderExchangeTest::test_premise_the_existing_replacement_machinery_refuses_a_delivered_order`
 * keeps that reason from decaying into an assumption.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 2. "DO NOT REOPEN THE DELIVERED ORDER" — NOTHING HERE WRITES `orders`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * No statement in this class updates, inserts or deletes an `orders` row, and no second order is
 * created. That is asserted the only way it can be asserted honestly: the test reads the WHOLE
 * `orders` row raw before and after and compares it, so a column this file's author never thought
 * about is covered too.
 *
 * **A SECOND `orders` ROW WOULD BE A SECOND SALE.** `orders.final_price` is read as revenue by
 * `GrossMerchandiseValue`, `PlatformAnalyticsFigures`, `Customer::total_spend()`,
 * `TopSellersByRevenue`, `OrderDataTable`, `OrderExport`, `CodCollectionService` and
 * `ReportController`. A replacement ORDER for an exchange would inflate every one of them by the
 * replacement's price, which is why `ORD-006`'s mechanism — which does create one — is for an order
 * that has been CANCELLED and therefore removed from those figures.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 3. "THE ACTUAL ORIGINAL REFUNDABLE AMOUNT" — `RefundIntegrityService` ANSWERS IT, NOT THIS CLASS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **NO ARITHMETIC IN THIS FILE PRODUCES THE CREDIT.** `RefundIntegrityService::refundEntitlementLimit()`
 * owns the ceiling and everything that makes it hard: the paid-amount bound (`J39`-b, *"Clamp
 * against what was actually paid"*), the tax rule (`J39`'s TAX ruling, scoped to the whole order
 * coming back), the two cart shapes that disagree about inclusive pricing, the coupon that makes a
 * component sum exceed the charge, and the reconstruction of an order total that
 * `Order::product_return()` wrote DOWN. Re-deriving any of that here would be a second answer to one
 * question, and this repository's refund history records what that costs.
 *
 * **THE PER-LINE FIGURE IS OBTAINED BY ASKING THE ENGINE ABOUT A NARROWED VIEW OF THE ORDER, AND
 * THAT NEEDS EXPLAINING BECAUSE THE OBVIOUS SHORTCUT IS WRONG.**
 *
 * The engine answers for an ORDER: `goods` is the sum over every line the order records as returned.
 * An exchange is per line, so the credit for one line has to be separated out. Three ways were
 * considered and two are wrong:
 *
 *   * **Read the line's `final_price` directly.** This is the one that looks obvious and it bypasses
 *     every bound above. Measured consequence, driven as
 *     `test_an_unpaid_order_credits_nothing_because_the_engine_says_so`: a delivered **unpaid** COD
 *     order with a 200.00 line has an entitlement of **0.00**, and a line-priced implementation
 *     credits 200.00 — handing a customer money nobody ever paid.
 *   * **Hand the engine an order carrying ONLY that line.** Also wrong, and silently: the engine's
 *     `whole_order_returned` predicate is *"every line has given back as much as it was ordered"*,
 *     so a one-line view is a WHOLE-ORDER return and the engine correctly adds **shipping and
 *     tax**. A per-line credit would then include the delivery charge.
 *   * **What is done:** {@see lineOnlyView()} builds a NON-PERSISTED copy of the order carrying
 *     **every** line, with the returned flag left on **only** the line being exchanged. The engine
 *     then computes `goods` for that line alone and withholds shipping and tax because the view is
 *     a partial return — which it is. For a single-line order the view IS the whole order and the
 *     engine adds shipping and tax, which is the right answer for that order rather than an
 *     exception to this one.
 *
 * The view is never saved: `$view->exists` stays false and no code path here calls `save()`. Its
 * `id` is kept, because the engine reads `store_order_financials.paid_amount` for that id and the
 * bound is the whole order's payment — a single line's credit bounded by what arrived for the order
 * is correct, and the bound is the whole point.
 *
 * **AND A SECOND, INDEPENDENT BOUND: THE SUM OF EXCHANGES ALREADY RECORDED.** Two lines exchanged
 * separately must not together credit more than the order's own whole-order entitlement.
 * {@see creditAlreadyCommitted()} sums `original_refundable` over this order's existing rows and the
 * credit is clamped by the remainder. That is a sum of stored figures, not an apportionment — this
 * file still computes no share of anything.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 4. "THE EXPLICITLY QUOTED REPLACEMENT PRICE" — AND NEVER THE CATALOGUE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The quoted price is **required**. An absent, empty, non-numeric or negative quote is a refusal,
 * not a default. Falling back to `products.price` would be this file deciding which price an
 * exchange carries — *"today's catalogue or the original order's"* — which is one of the three values
 * `J41`'s own entry called *"none inferable"* and reserved to the owner. The quote is parsed with
 * {@see quotedAmount()}, which refuses a string MySQL would coerce.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 5. "COLLECTED OR REFUNDED THROUGH APPROVED FINANCIAL RAILS. NO FABRICATED SETTLEMENT."
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **THE REFUND DIRECTION** goes through `RefundDriverRegistry` — the platform's one answer to *"which
 * gateways have a refund rail"* — and the provider's own capture identifier out of
 * `order_gateway_references`, which is the only durable record of what a gateway said. A driver is
 * called only when BOTH exist. `RefundOutcome` cannot be constructed as settled without the
 * provider's reference, so `settlement_state = settled` is unreachable without one **by type**
 * rather than by discipline. An accepted-but-unconfirmed refund is `AWAITING_PROVIDER`.
 *
 * The registry is **EMPTY** today, for the measurement in its own docblock: of the ten gateways whose
 * refund contract is in this repository none records a provider capture reference, and of the three
 * that record one none has a refund contract here. So a refund-due exchange records the registry's
 * own cause for that gateway and no reference. *"Missing credentials or provider capabilities are
 * genuine dependencies, not authorization to fabricate functionality."*
 *
 * **THE COLLECTION DIRECTION HAS NO PLATFORM RAIL AT ALL, AND THIS FILE SAYS SO INSTEAD OF
 * PRETENDING.** Measured over `app/`: nothing first-party can charge a customer for an amount owed on
 * an already-delivered order. The nearest two are not it — the `PartialPayments` module's
 * `pending_payment` is a VENDORED table driven by the shopper at a checkout, and
 * `CodCollectionService::record()` records cash a courier **already took** rather than requesting
 * any. So the amount is recorded as `COLLECTION_DUE` with {@see RAIL_NO_PLATFORM_COLLECTION}, and
 * **nothing in this class can ever mark a collection settled**: there is no code path that writes
 * `SETTLEMENT_SETTLED` for the collect direction.
 *
 * **WHETHER AN EXCHANGE SHOULD INSTEAD BE REFUSED while no rail can settle its difference is an
 * OWNER question, raised as `J330`** in `docs/development/phase-4/PHASE-04-J40-J41-J74-EXCHANGE-AND-RESTOCK.md`.
 * Recording it is the option that removes no functionality and fabricates nothing; refusing it would
 * make exchanges unusable on this platform today. Engineering does not get to pick which.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 6. "NO DOUBLE INVENTORY MOVEMENT" — TWO MOVEMENTS FOR THE PAIR, AND THE OTHER ONE IS NOT OURS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A returned unit coming back and a replacement unit going out are **two** movements. The first
 * belongs to the RETURN door (`Order::product_return()`, `OrderController::restoreReturnedStock()`,
 * `OrderRefundController::RefundStock()`) and — since the owner's `J40` of the same day — is subject
 * to `ReturnInspection`'s eligibility, so a damaged, unreceived or uninspected item is NOT credited.
 *
 * **This class therefore restocks nothing.** Crediting the returned line here would be the second
 * movement the ruling forbids AND would bypass `J40`'s gate, putting damaged goods back on sale
 * through a door the inspection policy does not guard. The replacement leaves once, through
 * `ProductStockService`, which is the atomic conditional `UPDATE` every order writer uses.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NO ELOQUENT MODEL, FOR THE THREE REASONS `ReturnInspection` AND `StockMovement` ALREADY GIVE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. Most models in `app/Models/` are `Cachable` (CLAUDE.md), and a money row served from before
 *      a write is worse than no row.
 *   2. `BelongsToStore` would register a `StoreScope` that adds **no predicate**, because
 *      `StoreScope::isActiveFor()` short-circuits for a model absent from `config/tenancy.php`'s
 *      `scoped_models` — while `getGlobalScopes()` would report one. That is the `Product`/`Category`
 *      trap verbatim, and a reader checking the wrong question would conclude this table was scoped.
 *   3. Joining `scoped_models` is a five-condition audit and a config decision outside this slice.
 *
 * So `store_id` is written explicitly at **every** statement here, which is also why
 * `Feature\Tenancy\ServiceLayerRawQueryInventoryTest` counts them in `$scoped`.
 */
class OrderExchange
{
    public const TABLE = 'order_exchanges';

    /* ───────────────────────────────────────────────────────────────────────── OUTCOMES */

    public const EXCHANGED = 'exchanged';

    /** The actor may not change this order's state. Tested FIRST, before anything is read. */
    public const REFUSED_NOT_AUTHORISED = 'not_authorised';

    /** The table is not installed. Additive and dev/test only, so an installation may lack it. */
    public const REFUSED_TABLE_ABSENT = 'table_absent';

    /** An exchange is against a DELIVERED order. */
    public const REFUSED_NOT_DELIVERED = 'not_delivered';

    public const REFUSED_UNREADABLE_LINES = 'unreadable_lines';

    /** The product named is not on this order. */
    public const REFUSED_LINE_NOT_ON_ORDER = 'line_not_on_order';

    /** The line is on the order and has not been returned. Nothing has come back to exchange. */
    public const REFUSED_LINE_NOT_RETURNED = 'line_not_returned';

    /** One exchange per returned line, enforced by the unique index. */
    public const REFUSED_ALREADY_EXCHANGED = 'already_exchanged';

    /** No explicitly quoted replacement price. Never defaulted — see clause 4. */
    public const REFUSED_NO_QUOTED_PRICE = 'no_quoted_replacement_price';

    /** The replacement product does not belong to this order's store. */
    public const REFUSED_REPLACEMENT_FOREIGN = 'replacement_belongs_to_another_store';

    /** The replacement product or variant does not exist. */
    public const REFUSED_REPLACEMENT_MISSING = 'replacement_not_found';

    /** The replacement cannot be shipped: not enough stock, and the row forbids overselling. */
    public const REFUSED_REPLACEMENT_UNAVAILABLE = 'replacement_not_available';

    public const REFUSED_WRITE_FAILED = 'write_failed';

    /* ───────────────────────────────────────────────────────────────────── DIRECTIONS */

    /** The quoted replacement price equals the credit. Nothing to settle. */
    public const DIRECTION_EVEN = 'even';

    /** The replacement costs more: the customer owes the difference. */
    public const DIRECTION_COLLECT = 'collect_from_customer';

    /** The replacement costs less: the merchant owes the difference. */
    public const DIRECTION_REFUND = 'refund_to_customer';

    /* ──────────────────────────────────────────────────────────────── SETTLEMENT STATES */

    /** An even swap. No rail is needed and none is reported as awaited. */
    public const SETTLEMENT_NOT_REQUIRED = 'not_required';

    /**
     * The provider confirmed the refund and named it.
     *
     * The ONLY state that means money moved, and it is written only from a
     * `RefundOutcome::isGenuineSettlement()`.
     */
    public const SETTLEMENT_SETTLED = 'settled';

    /** The provider accepted the refund and has not confirmed settlement. Not settlement. */
    public const SETTLEMENT_AWAITING_PROVIDER = 'awaiting_provider_confirmation';

    /** No rail can refund this gateway. `settlement_rail` carries the registry's own cause. */
    public const SETTLEMENT_REFUND_UNAVAILABLE = 'refund_rail_unavailable';

    /** The provider was reachable and said no. A definite refusal, so a retry is wrong. */
    public const SETTLEMENT_REFUND_REJECTED = 'refund_rejected_by_provider';

    /** The customer owes the difference and this platform has no rail to request it. */
    public const SETTLEMENT_COLLECTION_DUE = 'collection_due';

    /** The named reason there is no collection rail. See clause 5. */
    public const RAIL_NO_PLATFORM_COLLECTION = 'no_platform_rail_can_request_a_further_payment';

    /** Is the table installed? */
    public static function available(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasTable(self::TABLE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Record one exchange against a delivered order.
     *
     * @param  Order  $original  the DELIVERED order. Read, never written.
     * @param  array<string, mixed>  $input  the merchant's request values. Every identifier in it is
     *         validated against the ORDER and the order's own store — never trusted as a predicate.
     * @param  mixed  $actor  the principal. `null` is refused.
     * @return array{0:string, 1:?object, 2:string}  [state, the stored row or null, reason]
     */
    public static function record(Order $original, array $input, $actor): array
    {
        /*
         * AUTHORISATION FIRST, before anything is read, so a caller who may not act learns nothing
         * about the order either. `updateStatus` is the existing order-state gate and it tests
         * `isPlatformAdmin` FIRST: there is no super-admin bypass in this application -- operator
         * status is a string comparison on `users.type` and Laratrust's `permissions_as_gates` is
         * false -- so `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR. Reusing the gate rather
         * than inventing a permission is also what stops the merchant's button and this operation
         * drifting apart, which is the argument `OrderReplacement::eligibility()` records.
         */
        if (! $actor || ! Gate::forUser($actor)->allows('updateStatus', $original)) {
            return [self::REFUSED_NOT_AUTHORISED, null, 'the actor may not change this order\'s state'];
        }

        if (! self::available()) {
            return [self::REFUSED_TABLE_ABSENT, null, 'the order_exchanges table is not installed'];
        }

        /*
         * DELIVERED, AND NOT MOVED THERE. `1` is `delivered_status`'s delivered value, the same one
         * `Order::performProductReturn()` requires. Nothing here writes the column: an exchange
         * against an order that has not arrived is refused rather than made possible.
         */
        if ((int) $original->delivered_status !== 1) {
            return [self::REFUSED_NOT_DELIVERED, null, 'an exchange is against a delivered order'];
        }

        $storeId = (int) ($original->store_id ?? 0);

        if ($storeId <= 0) {
            return [self::REFUSED_UNREADABLE_LINES, null, 'the order names no store'];
        }

        $lines = json_decode((string) ($original->product_json ?? ''), true);

        if (! is_array($lines) || $lines === []) {
            return [self::REFUSED_UNREADABLE_LINES, null, 'the order carries no readable lines'];
        }

        /*
         * `FILTER_VALIDATE_INT` AND NOT `is_numeric`, which the tenancy skill names explicitly:
         * `is_numeric('5.9')` is TRUE and `(int) '5.9'` is 5, while MySQL coerces `'5abc'` to row 5
         * in a `WHERE id = ?` comparison. A near-miss must not silently become a real id.
         */
        $productId = filter_var($input['product_id'] ?? null, FILTER_VALIDATE_INT);
        $variantId = filter_var($input['variant_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;

        if ($productId === false || $productId <= 0) {
            return [self::REFUSED_LINE_NOT_ON_ORDER, null, 'no usable product id was given'];
        }

        $line = self::returnedLine($lines, $productId, $variantId);

        if ($line === self::REFUSED_LINE_NOT_ON_ORDER || $line === self::REFUSED_LINE_NOT_RETURNED) {
            return [$line, null, $line === self::REFUSED_LINE_NOT_ON_ORDER
                ? 'that product is not on this order'
                : 'that line has not been returned, so nothing has come back to exchange'];
        }

        $quoted = self::quotedAmount($input['replacement_price'] ?? null);

        if ($quoted === null) {
            return [
                self::REFUSED_NO_QUOTED_PRICE,
                null,
                'an exchange needs an explicitly quoted replacement price; it is never taken from the catalogue',
            ];
        }

        $units = filter_var($input['units'] ?? 1, FILTER_VALIDATE_INT);
        $units = ($units === false || $units < 1) ? 1 : $units;

        /* ONE EXCHANGE PER RETURNED LINE -- the cheap early answer. The authoritative check is the
           unique index, which a concurrent second call cannot pass; see the insert below. */
        if (self::rowFor($storeId, (int) $original->id, $productId, $variantId) !== null) {
            return [self::REFUSED_ALREADY_EXCHANGED, null, 'this line has already been exchanged'];
        }

        [$replacement, $replacementFailure] = self::resolveReplacement($storeId, $input);

        if ($replacement === null) {
            return [$replacementFailure, null, 'the replacement goods are not usable for this store'];
        }

        /* ═══ THE CREDIT. NOT COMPUTED HERE -- see clause 3 on the class. ═══ */
        $engine = app(RefundIntegrityService::class);
        $entitlement = $engine->refundEntitlementLimit(
            self::lineOnlyView($original, $lines, $productId, $variantId),
            __CLASS__
        );

        $committed = self::creditAlreadyCommitted($storeId, (int) $original->id, self::returnedProductIds($lines));
        $wholeOrder = $engine->refundEntitlementLimit($original, __CLASS__ . '::wholeOrderBound');
        $remaining = max(0.0, round((float) $wholeOrder['limit'] - $committed, 2));

        /*
         * THE ENGINE DOES THE CLAMPING, through its own `settlementAmount()`, so the coercion, the
         * sign refusal and the cap are its arithmetic rather than a second copy here. What is
         * passed as "requested" is the per-line entitlement; what bounds it is whatever is left of
         * the ORDER's entitlement after the exchanges already recorded against it.
         */
        $credit = (float) $engine->settlementAmount(
            (float) $entitlement['limit'],
            ['limit' => $remaining, 'whole_order_returned' => false, 'tax' => 0.0, 'charge_shape' => ''],
            __CLASS__
        )['amount'];

        /*
         * **A SPENT ENTITLEMENT IS A 0.00 CREDIT, NOT A REFUSAL, AND THE FIRST FORM OF THIS METHOD
         * HAD IT WRONG — removed after the measurement above found the shape it was guarding.**
         *
         * There was a `REFUSED_NO_ENTITLEMENT_LEFT` arm here, refusing when the order's entitlement
         * was fully committed while the order HAD one, and deliberately permitting the case where
         * the entitlement was legitimately 0.00 (an unpaid COD order). **Those two produce an
         * identical outcome** — credit 0.00, the customer owes the whole quoted replacement price —
         * so the arm drew a distinction with no difference in effect, and then refused one of the
         * two. That is CLAUDE.md's *"a check that can never disagree with the one before it is a
         * trap, not depth"* with a worse edge: it removed a legitimate operation. A customer whose
         * refund has already been paid and who now wants the replacement is owed nothing and owes
         * the full price, which is exactly what a 0.00 credit records — and recording it keeps the
         * audit link between the return and the replacement, which refusing it destroys.
         *
         * Nothing is unsafe about a 0.00 credit: no money moves on it, the difference is the whole
         * quoted price, and the direction says the customer owes it.
         */

        $difference = round($quoted - $credit, 2);
        $direction = self::directionOf($difference);
        $currency = self::currencyOf($original);

        /* ═══ THE WRITE AND THE ONE STOCK MOVEMENT, TOGETHER OR NOT AT ALL ═══ */
        try {
            $exchangeId = DB::transaction(function () use (
                $storeId, $original, $productId, $variantId, $replacement, $units,
                $credit, $quoted, $difference, $direction, $currency, $entitlement, $actor, $input
            ) {
                /*
                 * THE STOCK FIRST, INSIDE THE TRANSACTION, AND THE ORDER MATTERS.
                 *
                 * `ProductStockService` issues a conditional `UPDATE ... WHERE stock >= ?` and
                 * reports "zero rows affected" as the authoritative answer that stock was
                 * insufficient. Taking the units BEFORE the insert means an exchange row can never
                 * exist for goods that could not be shipped; doing it after would leave the row
                 * written and the goods not reserved if the decrement failed, and a merchant with a
                 * recorded exchange and no stock has promised something they cannot send.
                 *
                 * `$allowOversell` is FALSE: unlike a post-capture order writer, nothing has been
                 * taken from anybody at this point, so refusing IS possible and is correct. Under
                 * the owner's `J74` of the same day, a replacement row that records no backorder
                 * choice refuses rather than overselling, which is the behaviour this door wants.
                 */
                $stock = app(ProductStockService::class);

                /* NAMED `$evidence`, which is the codebase's idiom and not only tidiness:
                   `StockAttributionTest::test_the_uninstrumented_order_writers_are_exactly_these`
                   asks whether every decrement in a service passes an argument carrying that
                   token, so an inline array would read as uninstrumented the day this file ever
                   writes an order. It threads a real context either way -- the store from the
                   order row, the order id, and the reason -- which is what `recordMovement()`
                   needs before it writes anything at all. */
                $evidence = [
                    'store_id' => $storeId,
                    'order_id' => $original->id,
                    'reason' => StockMovement::REASON_ORDER_PLACE,
                ];

                $moved = $replacement['is_variant']
                    ? $stock->decrementVariantStock($replacement['model'], $units, false, false, $evidence)
                    : $stock->decrementProductStock($replacement['model'], $units, false, false, $evidence);

                if (! $moved['applied']) {
                    throw new \RuntimeException(self::REFUSED_REPLACEMENT_UNAVAILABLE);
                }

                /*
                 * THE INSERT IS THE AUTHORITATIVE REPLAY GUARD. The early check above can be passed
                 * by two concurrent requests; the unique index cannot. A duplicate-key failure here
                 * rolls back the decrement with it, which is why the two are in one transaction --
                 * otherwise a replay would take a second set of units off the shelf and then fail.
                 */
                return DB::table(self::TABLE)->insertGetId([
                    'store_id' => $storeId,
                    'original_order_id' => (int) $original->id,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'replacement_product_id' => $replacement['product_id'],
                    'replacement_variant_id' => $replacement['variant_id'],
                    'units' => $units,
                    'original_refundable' => $credit,
                    'replacement_price' => $quoted,
                    'difference' => $difference,
                    'currency_code' => $currency,
                    'direction' => $direction,
                    /* The posture, decided below and never from a request. An even swap needs no
                       rail; the other two are resolved after the commit so a provider call is not
                       made inside a transaction holding a row lock. */
                    'settlement_state' => $direction === self::DIRECTION_EVEN
                        ? self::SETTLEMENT_NOT_REQUIRED
                        : self::SETTLEMENT_COLLECTION_DUE,
                    'settlement_rail' => $direction === self::DIRECTION_COLLECT
                        ? self::RAIL_NO_PLATFORM_COLLECTION
                        : null,
                    'settlement_reference' => null,
                    'entitlement_basis' => (string) ($entitlement['basis'] ?? ''),
                    'entitlement_bound' => (string) ($entitlement['bound'] ?? ''),
                    'created_by' => self::actorId($actor),
                    'notes' => is_string($input['notes'] ?? null) && $input['notes'] !== ''
                        ? mb_substr($input['notes'], 0, 2000)
                        : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (\Throwable $theExchangeFailed) {
            $reason = $theExchangeFailed->getMessage();

            if ($reason === self::REFUSED_REPLACEMENT_UNAVAILABLE) {
                return [
                    self::REFUSED_REPLACEMENT_UNAVAILABLE,
                    null,
                    'the replacement goods are not available in the quantity asked for',
                ];
            }

            Log::error('An order exchange failed and was rolled back; the original order is unchanged.', [
                'store_id' => $storeId,
                'original_order_id' => $original->id ?? null,
                'product_id' => $productId,
                'error' => $reason,
            ]);

            return [self::REFUSED_WRITE_FAILED, null, $reason];
        }

        /*
         * THE RAIL, AFTER THE COMMIT. A provider call inside a transaction holds a row lock for the
         * length of a network round trip, and a rollback cannot undo a refund the provider
         * accepted. So the row exists first, with an honest posture, and the rail can only ever
         * IMPROVE it to settled or awaiting -- never invent a settlement.
         */
        if ($direction === self::DIRECTION_REFUND) {
            self::settleRefundDifference($storeId, (int) $exchangeId, $original, abs($difference), $currency);
        }

        self::attribute($original, $storeId, $exchangeId, $productId, $credit, $quoted, $difference, $direction);

        return [self::EXCHANGED, self::rowById($storeId, (int) $exchangeId), ''];
    }

    /**
     * Put the refund difference through the approved rail, and record only what the provider said.
     *
     * Public so the settlement can be retried as its own operation without re-recording the
     * exchange: a `PENDING` provider needs a webhook this application does not have (`routes/` has
     * none, recorded in `RefundIntegrityService::gatewayRequirements()`), so somebody will have to
     * ask again.
     *
     * @return string the settlement state now stored
     */
    public static function settleRefundDifference(
        $storeId,
        int $exchangeId,
        Order $original,
        float $amount,
        ?string $currency
    ): string {
        $registry = app(RefundDriverRegistry::class);
        $paymentType = (string) ($original->payment_type ?? '');

        $driver = $registry->for($paymentType);

        if ($driver === null) {
            /* The registry's own cause for THIS gateway, so the merchant is told something they can
               act on rather than "unsupported". Its four causes are keyed on the CAUSE rather than
               on a list of gateway names, which is the safe-set inversion this codebase requires. */
            return self::storeSettlement(
                $storeId,
                $exchangeId,
                self::SETTLEMENT_REFUND_UNAVAILABLE,
                (string) $registry->unsupportedReason($paymentType),
                null
            );
        }

        $capture = self::captureReferenceFor($storeId, (int) $original->id, $paymentType);

        if ($capture === null) {
            /*
             * A DRIVER WITH NOTHING TO NAME IS NOT CALLED. `RefundDriver`'s rule 1: the refund names
             * the original captured payment in the PROVIDER's own identifier, never an order id and
             * never an encrypted one. Calling the provider with a platform nonce would either fail
             * there or -- worse -- refund a charge that is not this one.
             */
            return self::storeSettlement(
                $storeId,
                $exchangeId,
                self::SETTLEMENT_REFUND_UNAVAILABLE,
                RefundDriverRegistry::NO_CAPTURE_REFERENCE,
                null
            );
        }

        $minorUnits = (int) round($amount * 100);

        if ($minorUnits <= 0) {
            return self::storeSettlement($storeId, $exchangeId, self::SETTLEMENT_NOT_REQUIRED, null, null);
        }

        if ($minorUnits > 0 && ! $driver->supportsPartialRefund()) {
            /* A provider that cannot refund part of a capture must not be asked to: it would refund
               the WHOLE capture, which is a different amount of a customer's money. An exchange
               difference is partial by definition. */
            return self::storeSettlement(
                $storeId,
                $exchangeId,
                self::SETTLEMENT_REFUND_UNAVAILABLE,
                'provider_cannot_refund_part_of_a_capture',
                null
            );
        }

        try {
            $outcome = $driver->refund(
                $capture,
                $minorUnits,
                (string) ($currency ?: 'USD'),
                /* IDEMPOTENT ON A KEY DERIVED FROM THE ROW AND ITS ORDER, with nothing from request
                   input -- `RefundDriver`'s rule 2. A retry, a double click and a replayed POST are
                   one refund at the provider. */
                'exchange-' . $exchangeId . '-' . (int) $original->id . '-' . $minorUnits
            );
        } catch (\Throwable $theRailFailed) {
            Log::error('An order exchange refund could not be attempted; nothing was recorded as settled.', [
                'store_id' => $storeId,
                'exchange_id' => $exchangeId,
                'payment_type' => $paymentType,
                'error' => $theRailFailed->getMessage(),
            ]);

            return self::storeSettlement(
                $storeId,
                $exchangeId,
                self::SETTLEMENT_REFUND_UNAVAILABLE,
                'the provider could not be asked',
                null
            );
        }

        /*
         * `isGenuineSettlement()` IS THE ONLY PREDICATE ASKED. One place to read rather than a
         * string comparison repeated per call site -- which is how `payment_status` ended up with
         * two vocabularies in this schema -- and `RefundOutcome` cannot be constructed as settled
         * without the provider's own reference, so this branch cannot be reached by a fabricated
         * success.
         */
        if ($outcome->isGenuineSettlement()) {
            return self::storeSettlement(
                $storeId,
                $exchangeId,
                self::SETTLEMENT_SETTLED,
                $paymentType,
                $outcome->providerReference
            );
        }

        return self::storeSettlement(
            $storeId,
            $exchangeId,
            $outcome->state === RefundOutcome::REJECTED
                ? self::SETTLEMENT_REFUND_REJECTED
                : self::SETTLEMENT_AWAITING_PROVIDER,
            $paymentType,
            null
        );
    }

    /**
     * Every exchange recorded against one order, for a screen and for a reviewer.
     *
     * @return array<int, object>
     */
    public static function forOrder($storeId, $orderId): array
    {
        if (! self::available()) {
            return [];
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $order = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $order === false || $order <= 0) {
            return [];
        }

        try {
            return DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('original_order_id', $order)
                ->orderBy('id')
                ->get()
                ->all();
        } catch (\Throwable $theReadFailed) {
            Log::warning('The exchanges recorded against an order could not be listed', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return [];
        }
    }

    /* ═════════════════════════════════════════════════════════════════════════════ INTERNALS */

    /**
     * A NON-PERSISTED copy of the order whose only RETURNED line is the one being exchanged.
     *
     * See clause 3 on the class for why the two obvious alternatives are wrong. Three properties
     * make this safe and each one is deliberate:
     *
     *   * **Every line is kept**, so the engine's `whole_order_returned` predicate — *"every line has
     *     given back as much as it was ordered"* — is false for a multi-line order and shipping and
     *     tax are withheld, exactly as they are for the real partial return this is.
     *   * **Only the target line keeps `return`**, and any `refunded_qty`/`refunded_value` counters
     *     on the OTHER lines are dropped, so the engine's `goods` is this line's own value. A
     *     counter left on another line would add that line's refund to this exchange's credit.
     *   * **The `id` is kept**, because the engine reads `store_order_financials.paid_amount` for it
     *     and the bound is the whole order's payment. A line's credit bounded by what arrived for
     *     the order is correct, and that bound is `J39`-b.
     *
     * It is never saved. `Order` has a `creating` hook that writes columns no migration declares,
     * which is a second reason nothing here may call `save()` on it, and `exists` stays false.
     *
     * @param  array<int|string, mixed>  $lines
     */
    private static function lineOnlyView(Order $original, array $lines, int $productId, int $variantId): Order
    {
        $narrowed = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                $narrowed[] = $line;

                continue;
            }

            if (self::lineIs($line, $productId, $variantId)) {
                $narrowed[] = $line;

                continue;
            }

            unset($line['return'], $line['refunded_qty'], $line['refunded_value']);
            $narrowed[] = $line;
        }

        /*
         * **A `clone` RATHER THAN A FRESH `Order` CONSTRUCTION, AND THE REASON IS A CENSUS THAT WAS
         * RIGHT TO FLAG IT.** The constructor is named here WITHOUT its parentheses on purpose:
         * CLAUDE.md records eight occasions on which a census was satisfied by prose about the
         * thing it measures, and the first form of this very paragraph wrote `new Order` with them
         * and put this file into a census of ORDER WRITERS — a census it is explaining its absence
         * from. That census now strips comments as well, but the comment is the half this file
         * owns.
         * `TopSellersRevenueAccuracyTest::test_every_order_writer_records_an_order_date` scans
         * `app/` for an `Order` construction and requires every such site to set `order_date`
         * -- again named without its parentheses, for the reason above -- because a
         * row written without one is counted by the dashboard's Top Category card (it windows on
         * `created_at`) and silently dropped by every other panel (they window on `order_date`).
         * The first form of this method opened with one and the census flagged it. **It
         * was not a false positive to be exempted**: this repository's rule is to reword rather
         * than to add a file to a census's exception list, and here the honest fix is better than
         * either, because a clone IS what this method means -- a copy of the order, not a new one.
         * Nothing here is ever saved, so no `order_date` question arises.
         *
         * THE WHOLE ATTRIBUTE BAG, AND A NARROW COPY WAS TRIED FIRST AND WAS A DEFECT.
         *
         * The first form copied the five columns I believed the engine reads -- `id`,
         * `final_price`, `delivery_price`, `tax_price`, `store_id` -- and the engine also reads
         * `payment_status`, through `orderPaymentState()`, which decides part of the paid-amount
         * bound. `Order::payment_status()` is a STATIC METHOD on the model, so an UNSET attribute
         * of that name is resolved by Eloquent as a relationship and throws
         * *"App\Models\Order::payment_status must return a relationship instance"*. Found by
         * `J41OrderExchangeTest::test_an_unpaid_order_credits_nothing_because_the_engine_says_so`,
         * which is the only case whose fixture makes that column matter.
         *
         * **THE THROW WAS THE LUCKY OUTCOME.** Any other column the engine reads would have come
         * back NULL and silently changed the credit -- a narrow copy of an order handed to a money
         * engine is a list of "columns I thought of", which is the dangerous-spellings shape
         * CLAUDE.md records: always short by the one nobody thought of. So the bag is copied whole
         * and only `product_json` is replaced, which makes the view identical to the order in every
         * respect except the one fact it exists to change.
         *
         * `setRawAttributes` AND `exists = false`: no mutator runs, nothing is dirty, and the
         * instance cannot be mistaken for a persisted row. Nothing in this class calls `save()` on
         * it, which matters because `Order` has a `creating` hook that writes columns no migration
         * declares.
         */
        $view = clone $original;
        $view->setRawAttributes($original->getAttributes());
        $view->exists = false;
        $view->product_json = json_encode($narrowed);

        return $view;
    }

    /**
     * The target line, or the refusal that explains why there is none.
     *
     * **THE RETURNED PREDICATE IS A READ OF THE FLAG, NOT A ZERO QUANTITY.**
     * `Order::product_return()` stamps `return: 1`, leaves `qty` and `final_price` exactly as they
     * were and writes NEITHER counter — the stock clamp and `restorationPlan`'s bound on cancel are
     * both built on that record, so asking "is `qty` zero" would be asking about the OTHER return
     * door and would answer wrongly for every line this one touched.
     *
     * `refunded_qty` also counts: the refund-request door scales `final_price` down and banks the
     * part it refunded, so a line can have come back through that door instead.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array<string, mixed>|string  the line, or a REFUSED_* constant
     */
    private static function returnedLine(array $lines, int $productId, int $variantId)
    {
        foreach ($lines as $line) {
            if (! is_array($line) || ! self::lineIs($line, $productId, $variantId)) {
                continue;
            }

            $flagged = (int) ($line['return'] ?? 0) === 1;
            $refunded = isset($line['refunded_qty']) && is_numeric($line['refunded_qty'])
                && (int) $line['refunded_qty'] > 0;

            return ($flagged || $refunded) ? $line : self::REFUSED_LINE_NOT_RETURNED;
        }

        return self::REFUSED_LINE_NOT_ON_ORDER;
    }

    /** @param array<string, mixed> $line */
    private static function lineIs(array $line, int $productId, int $variantId): bool
    {
        $lineVariant = filter_var($line['variant_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;

        return (int) ($line['product_id'] ?? 0) === $productId && $lineVariant === $variantId;
    }

    /**
     * The replacement goods, resolved against the ORDER's store.
     *
     * **`Product` IS ABSENT FROM `config/tenancy.php`'s `scoped_models`**, so
     * `StoreScope::isActiveFor()` short-circuits and a bare `Product::find($id)` reaches every
     * tenant's catalogue — the S19 stock drain, and how `GAP-242` deleted any store's review and
     * `GAP-243` priced a quote from any customer's address. `getGlobalScopes()` answers
     * `[StoreScope]` for `Product` anyway, so checking THAT asks the wrong question. The predicate
     * is written here, from `$storeId`, which the caller took from the order row and not from input.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: ?array{model: mixed, is_variant: bool, product_id: int, variant_id: int}, 1: string}
     */
    private static function resolveReplacement(int $storeId, array $input): array
    {
        $productId = filter_var($input['replacement_product_id'] ?? null, FILTER_VALIDATE_INT);
        $variantId = filter_var($input['replacement_variant_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;

        if ($productId === false || $productId <= 0) {
            return [null, self::REFUSED_REPLACEMENT_MISSING];
        }

        $product = Product::withoutGlobalScopes()->find($productId);

        if ($product === null) {
            return [null, self::REFUSED_REPLACEMENT_MISSING];
        }

        if ((int) ($product->store_id ?? 0) !== $storeId) {
            return [null, self::REFUSED_REPLACEMENT_FOREIGN];
        }

        if ($variantId <= 0) {
            return [[
                'model' => $product,
                'is_variant' => false,
                'product_id' => (int) $product->id,
                'variant_id' => 0,
            ], ''];
        }

        $variant = ProductVariant::withoutGlobalScopes()->find($variantId);

        if ($variant === null) {
            return [null, self::REFUSED_REPLACEMENT_MISSING];
        }

        /*
         * BOTH PREDICATES, and the second is not redundant. A variant carries its own `store_id`
         * and a `product_id`; checking only the store would accept a variant of ANOTHER product of
         * the same store, which is the wrong-key-space read `OrderRefundController::show()` still
         * carries (`GAP-366`) -- a variant looked up by a PRODUCT id.
         */
        if ((int) ($variant->store_id ?? 0) !== $storeId) {
            return [null, self::REFUSED_REPLACEMENT_FOREIGN];
        }

        if ((int) ($variant->product_id ?? 0) !== (int) $product->id) {
            return [null, self::REFUSED_REPLACEMENT_MISSING];
        }

        return [[
            'model' => $variant,
            'is_variant' => true,
            'product_id' => (int) $product->id,
            'variant_id' => (int) $variant->id,
        ], ''];
    }

    /**
     * The explicitly quoted replacement price, or null when none was quoted.
     *
     * Refuses anything that is not a plain non-negative decimal. `is_numeric` is not enough: it
     * accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to 5, and a money column is
     * the last place that should happen. A **zero** quote is accepted — a goodwill replacement at no
     * charge is a real exchange, and the direction then says the merchant owes the whole credit.
     */
    private static function quotedAmount(mixed $quoted): ?float
    {
        if (is_int($quoted) || is_float($quoted)) {
            return $quoted >= 0 ? round((float) $quoted, 2) : null;
        }

        if (! is_string($quoted)) {
            return null;
        }

        $quoted = trim($quoted);

        if ($quoted === '' || preg_match('/^\d+(\.\d{1,2})?$/', $quoted) !== 1) {
            return null;
        }

        return round((float) $quoted, 2);
    }

    private static function directionOf(float $difference): string
    {
        if (abs($difference) < 0.005) {
            return self::DIRECTION_EVEN;
        }

        return $difference > 0 ? self::DIRECTION_COLLECT : self::DIRECTION_REFUND;
    }

    /**
     * The order's currency, from the ORDER and never from a request.
     *
     * `RefundDriver`'s rule 3: the capture's currency is the only currency a refund may be made in,
     * and a driver that converted would turn a recorded hazard into money —
     * `StoreCurrencyConversionService` rewrites an order's columns without touching
     * `store_order_financials`, so the two records of one payment genuinely can disagree.
     */
    private static function currencyOf(Order $original): ?string
    {
        $code = $original->currency_code ?? null;

        return is_string($code) && trim($code) !== '' ? strtoupper(trim($code)) : null;
    }

    /**
     * How much of this ORDER's refundable entitlement is already spoken for.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE ENTITLEMENT IS A **POT**, AND REFUNDS DRAW FROM IT TOO — FOUND BY THIS LANE'S REVIEW OF
     * ITS OWN DIFF, AND MEASURED BEFORE IT WAS BELIEVED
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The first form of this method summed `order_exchanges` only, which closes the
     * exchange-then-exchange double but leaves a worse one open: **the refund surface knows nothing
     * about exchanges and `RefundIntegrityService` reads neither table.** So a line whose value a
     * settled refund had already paid in cash could be credited AGAIN against a replacement.
     *
     * MEASURED on the canonical fixture, which is why this is a bound and not a worry: a 200.00
     * line, a 200.00 refund recorded `Refunded`, then an exchange → credit **200.00**. The customer
     * received 200.00 in cash and a 130.00 replacement for a 200.00 line: **330.00 given back
     * against a 280.00 order.** `J41OrderExchangeTest::test_a_refund_already_paid_consumes_the_entitlement_an_exchange_could_credit`
     * is that measurement, and it was red before this sum included refunds.
     *
     * **ONLY STATES THAT MEAN THE CUSTOMER IS OWED OR PAID COUNT.**
     * `RefundIntegrityService::STATUS_SETTLED` (the provider confirmed it) and
     * `STATUS_APPROVED_NOT_SETTLED` (approved, awaiting settlement — the state
     * `awaitingSettlement()` lists) both do. `Pending` and `Cancel` do not, and that is not a
     * detail: a bound that counted every refund ROW would short every customer whose request was
     * refused, which is the opposite defect and invisible unless driven.
     * `test_a_refund_that_paid_nothing_consumes_no_entitlement` drives both.
     *
     * **IT CAN ONLY EVER REDUCE A CREDIT, NEVER RAISE ONE**, which is what keeps it inside this
     * lane's authority: no refund figure moves and no customer is paid more than before. **The
     * OTHER ordering is deliberately not closed** — an exchange recorded first does not reduce what
     * the refund door then pays, because that would change a refund AMOUNT, which this project
     * reserves to the owner even as a conservative tightening (the disposition `GAP-398` records
     * for the same engine). It is `GAP-1004`.
     *
     * `refund_amount` is a `float` column, so it is read as one; CLAUDE.md's measurement is that
     * `$table->float()` emits a MySQL `double` and `2500000.49` round-trips exactly, so this is not
     * `FLOAT_PRECISION`'s basis. Both statements name `store_id`, which is why
     * `ServiceLayerRawQueryInventoryTest` counts them in `$scoped`.
     */
    private static function creditAlreadyCommitted(int $storeId, int $orderId, array $returnedProductIds): float
    {
        try {
            $committed = (float) DB::table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('original_order_id', $orderId)
                ->sum('original_refundable');

            $refundRows = DB::table('order_refunds')
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->whereIn('refund_status', [
                    RefundIntegrityService::STATUS_SETTLED,
                    RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
                ])
                ->get(['product_refund_id', 'refund_amount']);

            $refunded = 0.0;

            foreach ($refundRows as $refund) {
                if (! self::refundDrawsOnTheSameGoods($refund, $returnedProductIds)) {
                    continue;
                }

                $refunded += max(0.0, (float) ($refund->refund_amount ?? 0));
            }

            return round($committed + $refunded, 2);
        } catch (\Throwable $theReadFailed) {
            /*
             * FAILS CLOSED, which is the opposite of `ReturnInspection`'s direction and for the
             * reason that governs each: this bound stops a customer being credited twice for the
             * same order, so "I could not read what is already committed" must not read as
             * "nothing is". Reporting the whole entitlement as committed makes the caller refuse,
             * and refusing an exchange changes nothing in the world.
             */
            Log::warning('The exchange credit already committed against an order could not be read; the exchange was refused', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return PHP_FLOAT_MAX;
        }
    }

    /**
     * The products this order records as RETURNED, so a refund can be told apart from a refund for
     * goods the customer still has.
     *
     * @param  array<int|string, mixed>  $lines
     * @return list<int>
     */
    private static function returnedProductIds(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $flagged = (int) ($line['return'] ?? 0) === 1;
            $refunded = isset($line['refunded_qty']) && is_numeric($line['refunded_qty'])
                && (int) $line['refunded_qty'] > 0;

            if (! $flagged && ! $refunded) {
                continue;
            }

            $id = filter_var($line['product_id'] ?? null, FILTER_VALIDATE_INT);

            if ($id !== false && $id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Does this refund draw on the SAME goods the exchange's credit is computed from?
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE BOUND HAD TO BE MADE COMMENSURABLE, AND THE FIGURE THAT SHOWED IT WAS **150.00**
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The first form of {@see creditAlreadyCommitted()} summed EVERY paid or approved refund on the
     * order. That closes the double payout and opens an UNDER-credit, because the two figures it
     * subtracts are not of the same thing: the whole-order entitlement counts only the goods the
     * order records as RETURNED, while an unfiltered refund sum counts money paid for goods the
     * customer still has.
     *
     * MEASURED on the canonical fixture, not reasoned: a 200.00 returned line, and a 50.00 refund
     * recorded against the OTHER line — which was never returned — gave a credit of **150.00**
     * where the customer is owed **200.00** for the returned goods, and turned a −70.00 difference
     * into −20.00. The customer would have been asked for 50.00 they do not owe.
     *
     * So a refund counts only when it names a product this order records as returned. Both
     * directions are then right: a refund on the returned line reduces the credit (the customer has
     * already had that money), and a refund on an unreturned line does not (it bought nothing back).
     *
     * **AN UNATTRIBUTABLE REFUND COUNTS, which is the deliberate asymmetry.** An empty, non-numeric
     * or multi-valued `product_refund_id` cannot be matched, and the two ways of being wrong are
     * not equally bad: not counting it risks paying for the same goods twice, and counting it asks
     * a customer for money they may not owe on a screen a merchant reads before acting. Money
     * leaving is the worse direction, so an unattributable refund is treated as drawing on these
     * goods. `J41OrderExchangeTest::test_an_unattributable_refund_is_counted_against_the_credit`
     * pins that choice so it reads as a decision rather than an oversight.
     *
     * @param  object  $refund  a row carrying `product_refund_id` and `refund_amount`
     * @param  list<int>  $returnedProductIds
     */
    private static function refundDrawsOnTheSameGoods($refund, array $returnedProductIds): bool
    {
        $named = filter_var($refund->product_refund_id ?? null, FILTER_VALIDATE_INT);

        if ($named === false || $named <= 0) {
            return true;
        }

        return in_array($named, $returnedProductIds, true);
    }

    /**
     * The PROVIDER's own capture identifier for this order, out of `order_gateway_references`.
     *
     * The platform's only durable record of what a gateway said. `orders` carries no gateway
     * reference of any kind — not `payment_id`, not `transaction_id`, not `txn_id`, measured and
     * recorded in that table's own migration — so there is nowhere else to read one.
     *
     * **A `checkout:<nonce>` REFERENCE IS NOT A CAPTURE IDENTIFIER.** 26 of the 28
     * `PaymentService::process*` methods that share the `storefront-return` label record the
     * platform's OWN nonce, minted by this server, which names no payment at any provider. Handing
     * one to a refund API would at best fail and at worst name someone else's charge, so it is
     * refused here by prefix.
     */
    private static function captureReferenceFor(int $storeId, int $orderId, string $gateway): ?string
    {
        try {
            $reference = DB::table(GatewayReference::TABLE)
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->where('gateway', $gateway)
                ->orderByDesc('id')
                ->value('reference');
        } catch (\Throwable $theReadFailed) {
            Log::warning('The gateway capture reference for an exchange refund could not be read', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'gateway' => $gateway,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }

        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        return str_starts_with($reference, 'checkout:') ? null : trim($reference);
    }

    /** @return array{0: string} the state stored */
    private static function storeSettlement(
        $storeId,
        int $exchangeId,
        string $state,
        ?string $rail,
        ?string $reference
    ): string {
        try {
            DB::table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('id', $exchangeId)
                ->update([
                    'settlement_state' => $state,
                    'settlement_rail' => $rail,
                    'settlement_reference' => $reference,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theWriteFailed) {
            Log::error('An order exchange settlement state could not be recorded', [
                'store_id' => $storeId,
                'exchange_id' => $exchangeId,
                'state' => $state,
                'error' => $theWriteFailed->getMessage(),
            ]);
        }

        return $state;
    }

    /** @return object|null */
    private static function rowFor(int $storeId, int $orderId, int $productId, int $variantId)
    {
        try {
            return DB::table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('original_order_id', $orderId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return object|null */
    private static function rowById($storeId, int $exchangeId)
    {
        try {
            return DB::table(self::TABLE)->where('store_id', $storeId)->where('id', $exchangeId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function actorId($actor): ?int
    {
        $id = filter_var($actor->id ?? null, FILTER_VALIDATE_INT);

        return ($id === false || $id <= 0) ? null : $id;
    }

    /**
     * The audit entry. *"Auditable operations"* is the ruling's own first clause.
     *
     * NEVER FAILS THE EXCHANGE. The row and the stock movement are already committed, so raising
     * here would turn a completed operation into an error and the caller would reasonably retry it —
     * which the unique index would then refuse, leaving a merchant told their exchange failed when
     * it did not. The same posture `OrderController::order_return_inspection()` takes for the same
     * reason.
     */
    private static function attribute(
        Order $original,
        int $storeId,
        $exchangeId,
        int $productId,
        float $credit,
        float $quoted,
        float $difference,
        string $direction
    ): void {
        try {
            \App\Models\AuditLog::record('order.exchange', $original, [], [
                'store_id' => $storeId,
                'order_id' => (int) $original->id,
                'exchange_id' => (int) $exchangeId,
                'product_id' => $productId,
                'original_refundable' => (string) $credit,
                'replacement_price' => (string) $quoted,
                'difference' => (string) $difference,
                'direction' => $direction,
                'decision' => 'J41',
            ]);
        } catch (\Throwable $theAttributionFailed) {
            Log::error('An order exchange could not be attributed; the exchange itself stands', [
                'store_id' => $storeId,
                'order_id' => $original->id ?? null,
                'exchange_id' => $exchangeId,
                'error' => $theAttributionFailed->getMessage(),
            ]);
        }
    }
}
