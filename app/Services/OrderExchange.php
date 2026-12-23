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
 * {@see creditAlreadyCommitted()} sums BOTH original-side components — `original_refundable` and,
 * since `J332`, `original_shipping_refundable` — over this order's existing rows, and the credit is
 * clamped by the remainder. That is a sum of stored figures, not an apportionment — this file still
 * computes no share of anything.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * 3b. `J332` — FOUR COMPONENTS, AND THE ORIGINAL DELIVERY CHARGE EXACTLY ONCE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The owner's `J332` of 2026-12-03 (option B approved) found that the refund door and this door
 * computed the same obligation differently, and the divergence was the delivery charge. MEASURED on
 * the canonical `J41` order with every line returned and a store whose disclosed policy refunds
 * shipping: refund door **280.00** (goods 250.00 + shipping **20.00** + tax 10.00), exchange door
 * 200.00 + 50.00 = **250.00**. The ruling, verbatim on the two points this file owns: *"Keep these
 * components separate: Original merchandise credit. Original shipping refund entitlement.
 * Replacement merchandise price. Replacement shipping charge. ... Do not count the original delivery
 * charge twice."*
 *
 * Each is its own stored value now, `difference` nets all four, and
 * {@see originalShippingEntitlement()} holds the whole of the once-per-order argument — including why
 * the figure is still the ENGINE's and not this file's. `PHASE-04-J332-EXCHANGE-REFUND-CONSISTENCY.md`
 * carries the measurements and the three mutations that proved the controls.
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
 * **THE COLLECTION DIRECTION NOW HAS A RAIL. `J330` WAS ANSWERED ON 2026-12-05 AND THE TWO
 * PARAGRAPHS THAT USED TO BE HERE SAID THE OPPOSITE** — *"THE COLLECTION DIRECTION HAS NO PLATFORM
 * RAIL AT ALL"* and *"nothing in this class can ever mark a collection settled"*. Both were true
 * when written, both are now false, and leaving them would have been the document-contradicts-the-
 * code hazard rather than a stale aside: a reader would have concluded that
 * {@see settleCollectionFrom()} was dead code.
 *
 * **WHAT WAS MEASURED, AND IT STILL HOLDS AS THE REASON THE QUESTION WAS RAISED.** Over `app/`:
 * nothing first-party could charge a customer for an amount owed on an already-delivered order. The
 * nearest two were not it — the `PartialPayments` module's `pending_payment` is a VENDORED table
 * driven by the shopper at a checkout, and `CodCollectionService::record()` records cash a courier
 * **already took** rather than requesting any. The owner's answer was to BUILD the rail
 * (option C) rather than refuse the exchange (option B) or leave it uncollectable (option A).
 *
 * So:
 *
 *   * **{@see ExchangeDifferenceCollection} is the rail** — request, customer acceptance, provider
 *     confirmation — and {@see settleCollectionFrom()} is the ONE door from `COLLECTION_DUE` to
 *     `SETTLEMENT_SETTLED` in the collect direction. It is unreachable without a provider reference
 *     by TYPE, not by discipline: `ExchangeCollectionOutcome::settled()` throws without one.
 *   * **NAMING A RAIL IS NOT COLLECTING.** Birth still writes `COLLECTION_DUE`; what changed is
 *     which rail is named — {@see RAIL_PLATFORM_COLLECTION_REQUEST} where the mechanism's table
 *     exists, {@see RAIL_NO_PLATFORM_COLLECTION} where it does not. **Production execution of that
 *     migration is NOT authorised**, so every live environment still reports the absent rail, and
 *     `J41OrderExchangeTest` drives BOTH worlds rather than whichever one the test tree happens to
 *     be in.
 *   * **NO SHIPPED GATEWAY RETURN CALLS `confirm()` YET**, which is a genuine dependency and is
 *     stated as one here as well as in the service: this platform has no first-party endpoint that
 *     charges a card for an amount owed on an already-delivered order, and inventing one is a
 *     gateway integration with credentials. Until one exists the rail reaches `accepted` and stops,
 *     which is an honest pending state and not a settlement.
 *
 * The full resolution, including what each of the ruling's six obligations is satisfied by, is the
 * dated `J330` subsection of
 * `docs/development/phase-4/PHASE-04-J40-J41-J74-EXCHANGE-AND-RESTOCK.md`.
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

    /**
     * What is already committed against this order could not be read, so no credit can be computed.
     *
     * **ADDED AFTER AN INDEPENDENT REVIEW FOUND THAT REMOVING `REFUSED_NO_ENTITLEMENT_LEFT` HAD
     * TURNED A FAIL-CLOSED PATH INTO ITS OPPOSITE.** {@see creditAlreadyCommitted()} returned
     * `PHP_FLOAT_MAX` on a read failure, and its docblock said that *"reporting the whole
     * entitlement as committed makes the caller refuse"* — which was true only while that arm
     * existed. Without it the sentinel drove `$remaining` to 0.00, so a transient read failure
     * **recorded an exchange crediting nothing and billing the customer the entire replacement
     * price**, permanently: the row is immutable, the unique index blocks re-recording the line,
     * and the only trace is one `warning`. That was worse than the defect the removal fixed.
     *
     * So the failure now has its OWN state rather than sharing a number with a real figure. The
     * removal's reasoning was right about the two shapes it named — a spent entitlement and an
     * unpaid order genuinely do produce an identical, safe 0.00 credit — and wrong that those were
     * the only shapes reading that variable.
     */
    public const REFUSED_ENTITLEMENT_UNREADABLE = 'entitlement_unreadable';

    /**
     * A refund on this order is APPROVED and not yet settled, so what the customer is owed is
     * still moving.
     *
     * **ADDED AFTER AN INDEPENDENT REVIEW.** `OrderRefundController::LEGAL_TRANSITIONS` permits
     * `Accept -> Cancel`, so an approved refund can be withdrawn with nothing ever paid. Counting
     * it against the credit — which the first form of the bound did — froze a reduction into
     * `original_refundable` that nothing afterwards can correct: there is no update door for an
     * exchange row, `storeSettlement()` writes only the settlement columns, and the unique index
     * stops the line being recorded again. The customer lost the credit permanently because of a
     * refund that never paid them.
     *
     * Refusing is the only option that neither freezes a loss nor risks a double payment, and it is
     * actionable: settle or cancel the refund, then record the exchange. The bound then counts only
     * `Refunded`, which is unambiguous.
     */
    public const REFUSED_REFUND_IN_FLIGHT = 'refund_approved_and_unsettled';

    /** A line of the order is not a readable record, so no per-line figure can be derived from it. */
    public const REFUSED_UNREADABLE_LINE_SHAPE = 'a_line_is_not_a_readable_record';

    /** More units were asked for than the line records as returned. See the note at `$units`. */
    public const REFUSED_UNITS_EXCEED_RETURN = 'units_exceed_the_returned_quantity';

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

    /**
     * A replacement SHIPPING charge was supplied and is not a usable figure. `J332`.
     *
     * **ABSENT IS 0.00 AND UNUSABLE IS A REFUSAL, and the two are different on purpose.** Most
     * exchanges carry no carriage charge, so an absent key must not refuse — that would make the
     * operation unusable for every caller that has never sent one, which is the non-breaking
     * posture `J40` asks for elsewhere. But a merchant who typed `9abc` has not quoted nothing:
     * MySQL would coerce it to 9 in a money column, and silently storing 0.00 would record a
     * carriage charge the merchant did not agree to as one they declined. Clause 4's reasoning for
     * `replacement_price`, applied to the component beside it.
     */
    public const REFUSED_NO_QUOTED_SHIPPING = 'no_usable_replacement_shipping_charge';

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

    /**
     * The merchant owes the difference and the rail has not been asked yet.
     *
     * The initial state for a `refund_to_customer` exchange, written inside the transaction and
     * corrected by {@see settleRefundDifference()} after the commit. **It exists because the row
     * used to be born saying `collection_due` in this direction** — the opposite obligation — and
     * the post-commit update that fixed it can fail silently. A row stuck in this state says
     * truthfully that nobody has asked a rail yet.
     */
    public const SETTLEMENT_REFUND_PENDING_RAIL = 'refund_rail_not_yet_asked';

    /**
     * The named reason there is no collection rail. See clause 5.
     *
     * **STILL WRITTEN, AND NOW ONLY WHERE IT IS TRUE.** Since the owner's `J330` of 2026-12-05
     * there IS a platform rail — `App\Services\ExchangeDifferenceCollection` — but it is gated on
     * its own table, and that migration is development-and-test only. So this string is written on
     * an installation that has not run it, where the sentence remains exactly as true as it was,
     * and {@see RAIL_PLATFORM_COLLECTION_REQUEST} is written where it does not.
     */
    public const RAIL_NO_PLATFORM_COLLECTION = 'no_platform_rail_can_request_a_further_payment';

    /**
     * The rail a collection-due exchange will be settled through, where one is installed.
     *
     * `J330`, owner ruling of 2026-12-05: *"Build the actual collection rail for legitimate
     * exchanges where the customer owes a difference."* `settlement_rail` is documented as *"the
     * rail that settled it or the reason there is none"*, and once
     * `App\Services\ExchangeDifferenceCollection::mechanismIsAvailable()` answers true the second
     * half of that sentence is **false** — so continuing to write
     * {@see RAIL_NO_PLATFORM_COLLECTION} would put a statement in a money row that the platform's
     * own code contradicts, on an operation whose ruling's first word is *"auditable"*.
     *
     * **IT DOES NOT MEAN ANYTHING IS COLLECTED.** `settlement_state` stays
     * {@see SETTLEMENT_COLLECTION_DUE} at birth and moves only through
     * {@see settleCollectionFrom()}, which requires a provider's own reference. This column names
     * the rail; the state says whether the money arrived.
     */
    public const RAIL_PLATFORM_COLLECTION_REQUEST = 'platform_exchange_payment_request';

    /** The stored credit is the per-line entitlement, unclamped. */
    public const CLAMP_NONE = 'not_clamped';

    /** The stored credit was clamped by what is left of the ORDER's entitlement. */
    public const CLAMP_ORDER_REMAINDER = 'order_entitlement_remainder';

    /** The stored credit was clamped by the value the order's own line record carries. */
    public const CLAMP_LINE_VALUE = 'recorded_line_value';

    /**
     * The stored credit was narrowed to the MERCHANDISE component of the per-line entitlement.
     * `J332`.
     *
     * The ruling keeps the original merchandise credit and the original shipping refund entitlement
     * separate, so `original_refundable` may never contain a delivery charge or a tax. The engine's
     * per-line entitlement CAN: {@see lineOnlyView()} reads as a whole-order return whenever every
     * other line sits at `qty 0`, and the engine then correctly adds the recorded shipping and tax
     * for that view. This clamp is what keeps those out of the merchandise column, and it fires
     * where the line-value ceiling cannot — on a line whose `final_price` is unreadable, so
     * {@see recordedLineValue()} declines to answer.
     */
    public const CLAMP_MERCHANDISE_COMPONENT = 'merchandise_component_only';

    /* ─────────────────────────────────────── `J332` — THE ORIGINAL SHIPPING ENTITLEMENT */

    /**
     * This exchange carries the original order's shipping refund entitlement.
     *
     * The FIGURE is `RefundIntegrityService::refundEntitlementLimit()`'s own `shipping` for the
     * WHOLE order — the same arm, the same policy read and the same whole-order predicate the
     * refund door uses. Nothing here computes it.
     */
    public const SHIPPING_GRANTED = 'original_shipping_entitlement';

    /**
     * Another exchange on this order already carries the original delivery charge, so this one does
     * not. **`J332`: *"Do not count the original delivery charge twice."***
     *
     * It is one charge on one order. Which exchange carries it is whichever was recorded first, and
     * that is a record rather than an apportionment — a share of a delivery charge written into a
     * money column would be the guess this class refuses to make about every other figure.
     */
    public const SHIPPING_ALREADY_GRANTED = 'original_shipping_already_granted_on_this_order';

    /**
     * The order's remaining entitlement cannot carry the shipping component as well.
     *
     * The sum of everything credited against one order — this door's exchanges and the refund
     * door's settled refunds — is bounded by that order's own whole-order entitlement, which
     * contains the delivery charge ONCE. So a shipping component that would push the total past it
     * is withheld rather than clamped to a part of itself.
     */
    public const SHIPPING_NO_HEADROOM = 'order_entitlement_remainder_cannot_carry_it';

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

        /*
         * ═════════════════════════════════════════════════════════════════════════════════════════
         * `J332` — COMPONENT 4: THE REPLACEMENT SHIPPING CHARGE, QUOTED AND NEVER INFERRED
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * The owner's `J332` of 2026-12-03 requires four components kept separate, and this is the
         * one that did not exist: the carriage charge for sending the replacement out. Before it,
         * a merchant who charged for redelivery had nowhere to record it, so the figure either went
         * into `replacement_price` — merging two of the four components the ruling separates — or
         * went unrecorded and the difference the customer was asked for did not match what they
         * were charged.
         *
         * **NOT RESOLVED FROM A SHIPPING TABLE, A ZONE OR THE ORIGINAL ORDER'S `delivery_price`**,
         * for clause 4's reason: `J41` reserved *"which price an exchange carries"* to the owner,
         * and a carriage charge computed here would be this class deciding a second one. It is also
         * why this is not symmetric with the ORIGINAL shipping entitlement below — that figure is a
         * REFUND of something already charged and recorded, which the entitlement engine owns,
         * while this is a NEW charge nobody has agreed to except the merchant quoting it.
         *
         * ABSENT MEANS 0.00 — see {@see REFUSED_NO_QUOTED_SHIPPING} for why absent and unusable are
         * different answers.
         */
        $replacementShipping = 0.0;

        if (array_key_exists('replacement_shipping_charge', $input)
            && $input['replacement_shipping_charge'] !== null
            && $input['replacement_shipping_charge'] !== '') {
            $replacementShipping = self::quotedAmount($input['replacement_shipping_charge']);

            if ($replacementShipping === null) {
                return [
                    self::REFUSED_NO_QUOTED_SHIPPING,
                    null,
                    'the replacement shipping charge is not a usable amount; leave it out for an '
                    . 'exchange that carries no carriage charge',
                ];
            }
        }

        /*
         * **`units` MOVED STOCK AND TOUCHED NO MONEY, AND IT WAS UNBOUNDED. An independent
         * financial review drove it:** the same quote with `units` 1 / 2 / 5 gave credit 200.00,
         * quoted 130.00 and difference −70.00 every time, while replacement stock went 50 → 49 /
         * 48 / 45. Five units could leave the shelf against a two-unit returned line for a
         * one-unit quote.
         *
         * **BOUNDED BY WHAT THE LINE RECORDS AS RETURNED**, which is the only figure in the order
         * that says how many units came back. A request for more is refused rather than silently
         * clamped: a merchant who typed 5 against a 2-unit return has made a mistake about the
         * goods, and shipping them 2 without saying so is the kind of quiet correction that leaves
         * nobody able to explain the stock.
         *
         * **AND `replacement_price` IS A TOTAL, NOT A PER-UNIT PRICE.** Neither the service nor the
         * migration said which, and `$difference` has always treated it as a total — so that is
         * what it is, stated here, in the migration's column note, and in the merchant-facing
         * sentence for this refusal. A per-unit reading would have made every multi-unit exchange
         * wrong by a factor of the quantity.
         */
        $units = filter_var($input['units'] ?? 1, FILTER_VALIDATE_INT);
        $units = ($units === false || $units < 1) ? 1 : $units;

        $returnedUnits = self::returnedUnitsOnLine($lines, $productId, $variantId);

        if ($returnedUnits !== null && $units > $returnedUnits) {
            return [
                self::REFUSED_UNITS_EXCEED_RETURN,
                null,
                'the exchange asks for more units than this line records as returned',
            ];
        }

        /* ONE EXCHANGE PER RETURNED LINE -- the cheap early answer. The authoritative check is the
           unique index, which a concurrent second call cannot pass; see the insert below. */
        if (self::rowFor($storeId, (int) $original->id, $productId, $variantId) !== null) {
            return [self::REFUSED_ALREADY_EXCHANGED, null, 'this line has already been exchanged'];
        }

        [$replacement, $replacementFailure] = self::resolveReplacement($storeId, $input);

        if ($replacement === null) {
            return [$replacementFailure, null, 'the replacement goods are not usable for this store'];
        }

        /*
         * **EVERY LINE MUST BE A READABLE RECORD, AND THIS GUARD CAME FROM AN INDEPENDENT REVIEW.**
         *
         * {@see lineOnlyView()} passes a non-array line through untouched, and the entitlement
         * engine's own loop answers a non-array line by returning its **whole-order fallback** —
         * `$fallback['limit']` is the ORDER's total bounded by what was paid. So a delivered order
         * whose `product_json` held any scalar beside a valid returned line would hand ONE line the
         * whole order's entitlement. The review could not name a first-party writer that stores
         * such a row, so it is latent — but the engine's authors guarded the shape, and
         * `OrderReplacement` carries a `REFUSED_UNREADABLE_LINES` state for the same family.
         *
         * Refused here rather than defended in `lineOnlyView()`, because a view that silently
         * dropped the bad line would change which lines the engine counts and so change the figure
         * by a different route.
         */
        foreach ($lines as $line) {
            if (! is_array($line)) {
                return [
                    self::REFUSED_UNREADABLE_LINE_SHAPE,
                    null,
                    'a line of this order is not a readable record, so no per-line figure can be derived',
                ];
            }
        }

        /*
         * ═════════════════════════════════════════════════════════════════════════════════════════
         * THE CREDIT, COMPUTED INSIDE THE TRANSACTION THAT WRITES IT — AND IT WAS OUTSIDE UNTIL AN
         * INDEPENDENT REVIEW FOUND THE WINDOW
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * The committed-credit read and the two entitlement reads used to run here, before
         * `DB::transaction()`, with no lock. The unique index serialises two requests for the SAME
         * line and does nothing for two requests on DIFFERENT lines of one order: both read
         * `committed = 0`, both pass, and the order's entitlement is credited twice. Measured shape
         * from the review: lines A and B each worth 100.00 on an order with `paid_amount` 100.00 —
         * **200.00 credited against a 100.00 payment.**
         *
         * That is the same defect this method already guarded against two statements above, in the
         * author's own words: *"The early check above can be passed by two concurrent requests; the
         * unique index cannot."* The money bound had been left behind by that reasoning.
         *
         * So the whole computation moves inside the transaction and opens with a `lockForUpdate()`
         * over this order's exchange rows. Two concurrent creates on one order now serialise on
         * that lock, and the second reads the first's committed credit.
         */
        $engine = app(RefundIntegrityService::class);

        try {
            $exchangeId = \App\Support\Database\RetriedTransaction::run(function () use (
                $storeId, $original, $lines, $productId, $variantId, $replacement, $units,
                $quoted, $replacementShipping, $engine, $actor, $input
            ) {
                /*
                 * THE ORDER ROW FIRST, as at every other order door. A refund of the same line that
                 * is being accepted or rejected at this moment waits for the same lock, so one of
                 * the two sees the other. If the order moved, or its lines were rewritten, since
                 * they were read above, then what came back was judged on old lines: record nothing.
                 */
                $judgedOn = [(int) $original->delivered_status, (string) $original->product_json];

                if (! $original->reloadForUpdate()
                    || [(int) $original->delivered_status, (string) $original->product_json] !== $judgedOn
                ) {
                    $original->flushCache(); // the copy it was judged on may have come from there
                    throw new \RuntimeException(self::REFUSED_WRITE_FAILED);
                }

                /*
                 * THE SECOND LOCK. `order_exchanges` rows for this order, so the credit is
                 * computed against a set no concurrent create can extend underneath it. On SQLite
                 * `lockForUpdate()` is a no-op and the whole transaction is serialised anyway,
                 * which is why this is reasoned from the engine rather than asserted by a test --
                 * stated here rather than left to be assumed.
                 */
                DB::table(self::TABLE)
                    ->where('store_id', $storeId)
                    ->where('original_order_id', (int) $original->id)
                    ->lockForUpdate()
                    ->get(['id']);

                /* ONE EXCHANGE PER RETURNED LINE, re-asked under the lock. The index is still the
                   authority; this is what turns a duplicate into a NAMED refusal rather than a
                   query exception. */
                if (self::rowFor($storeId, (int) $original->id, $productId, $variantId) !== null) {
                    throw new \RuntimeException(self::REFUSED_ALREADY_EXCHANGED);
                }

                /*
                 * **AN APPROVED-AND-UNSETTLED REFUND IS A REFUSAL, NOT A DEDUCTION** — see
                 * {@see REFUSED_REFUND_IN_FLIGHT}. Asked INSIDE the transaction, under the same
                 * lock as the credit, because a check read outside it can be stale by the time the
                 * figure it protects is written.
                 *
                 * ─────────────────────────────────────────────────────────────────────────────
                 * **THIS IS ALSO WHAT MAKES THE STORED CREDIT A STABLE SNAPSHOT RATHER THAN A
                 * FROZEN GUESS, and that is the answer to a finding an independent review raised
                 * as an owner decision.**
                 * ─────────────────────────────────────────────────────────────────────────────
                 *
                 * The review measured that a refund in `Accept` makes the credit 0.00, and that
                 * CANCELLING that refund afterwards leaves the exchange row still reading 0.00 —
                 * the customer charged for the replacement and owed nothing for the returned goods,
                 * with no door able to recompute it. It framed the remedy as a choice between two
                 * wrong answers (recompute on cancellation, or count only `Refunded` and re-open a
                 * smaller double) and asked for an owner ruling.
                 *
                 * **There is a third option and it is a refusal, so it is a lane's to take.** With
                 * this check, no exchange can be recorded while any refund on the order is in
                 * `Accept`. MEASURED from `OrderRefundController::LEGAL_TRANSITIONS`:
                 * `Refunded => []` and `Cancel => []` are **terminal**, and `Accept` is the only
                 * non-terminal state that counts toward the credit. So at the only moment the sum
                 * is read, every refund it can see is in a state it can never leave — the snapshot
                 * cannot go stale, by construction rather than by luck. `Accept` is still counted
                 * as well, which is unreachable here and kept as defence in depth: if this check
                 * ever fails open, the sum is the second thing standing between a cancelled refund
                 * and a double credit.
                 *
                 * `J41ExchangeFinancialReviewTest::test_an_approved_refund_blocks_the_exchange_until_it_is_resolved`
                 * drives the whole sequence — approve, refused, cancel, correct credit — so the
                 * argument is executed and not merely written.
                 */
                if (self::aRefundIsAwaitingSettlement($storeId, (int) $original->id)) {
                    throw new \RuntimeException(self::REFUSED_REFUND_IN_FLIGHT);
                }

                $commitments = self::creditAlreadyCommitted(
                    $storeId,
                    (int) $original->id,
                    self::returnedProductIds($lines)
                );

                if ($commitments === null) {
                    throw new \RuntimeException(self::REFUSED_ENTITLEMENT_UNREADABLE);
                }

                $committed = (float) $commitments['committed'];

                /* NOT COMPUTED HERE -- see clause 3 on the class. */
                $entitlement = $engine->refundEntitlementLimit(
                    self::lineOnlyView($original, $lines, $productId, $variantId),
                    __CLASS__
                );

                $wholeOrder = $engine->refundEntitlementLimit($original, __CLASS__ . '::wholeOrderBound');
                $remaining = max(0.0, round((float) $wholeOrder['limit'] - $committed, 2));

                /*
                 * THE ENGINE DOES THE CLAMPING, through its own `settlementAmount()`, so the
                 * coercion, the sign refusal and the cap are its arithmetic rather than a second
                 * copy here. What is passed as "requested" is the per-line entitlement; what bounds
                 * it is whatever is left of the ORDER's entitlement.
                 */
                $settlement = $engine->settlementAmount(
                    (float) $entitlement['limit'],
                    ['limit' => $remaining, 'whole_order_returned' => false, 'tax' => 0.0, 'charge_shape' => ''],
                    __CLASS__
                );

                $credit = (float) $settlement['amount'];
                $clampedBy = $settlement['capped'] ? self::CLAMP_ORDER_REMAINDER : self::CLAMP_NONE;

                /*
                 * ═════════════════════════════════════════════════════════════════════════════════
                 * A THIRD BOUND: THE LINE'S OWN RECORDED VALUE. ADDED AFTER AN INDEPENDENT
                 * FINANCIAL REVIEW, AND IT IS THE ROOT OF THREE OF ITS FINDINGS
                 * ═════════════════════════════════════════════════════════════════════════════════
                 *
                 * **The review's structural point, which is correct and uncomfortable:** every other
                 * payer in this codebase passes a MERCHANT-TYPED figure and lets the engine's
                 * ceiling cap it, whereas this caller passes the ceiling itself AS the requested
                 * amount — so every loose ceiling in the engine becomes an automatic payout rather
                 * than an upper limit on one somebody asked for. Two measured consequences:
                 *
                 *   * An order with one unreadable line takes the engine's ORDER-TOTAL fallback, so
                 *     a 100.00 line was credited **280.00** — over-credit 180.00. (That shape is
                 *     also refused outright now, above; this bound is the one that holds when a
                 *     future fallback arm nobody has thought of is reached.)
                 *   * `lineOnlyView()` reads as a WHOLE-ORDER return whenever every OTHER line sits
                 *     at `qty 0`, because the view strips their counters and the engine's
                 *     `everyLineEmpty` test is satisfied by a zero remaining quantity. Measured: a
                 *     200.00 line credited **230.00**, picking up delivery and tax. **The docblock
                 *     on `lineOnlyView()` claimed the opposite and is corrected there.**
                 *
                 * So the credit is additionally capped at what the ORDER'S OWN RECORD says this line
                 * was worth: `refunded_value + final_price`, which for a flagged line is the exact
                 * expression the engine itself sums. **It is a CEILING and not a computation** — it
                 * can only ever reduce, never raise, so it cannot invent a payout, and that is what
                 * keeps it inside this lane's authority. Whether a per-line credit SHOULD be capped
                 * at the line's own value is the review's open question; capping is the direction
                 * that cannot pay more, and the alternative is raised with the owner rather than
                 * chosen here.
                 */
                $lineCeiling = self::recordedLineValue($lines, $productId, $variantId);

                if ($lineCeiling !== null && $credit > $lineCeiling) {
                    Log::warning('An exchange credit was capped at the line value the order records', [
                        'store_id' => $storeId,
                        'order_id' => $original->id ?? null,
                        'product_id' => $productId,
                        'engine_figure' => (string) $credit,
                        'line_value' => (string) $lineCeiling,
                        'entitlement_basis' => (string) ($entitlement['basis'] ?? ''),
                    ]);

                    $credit = $lineCeiling;
                    $clampedBy = self::CLAMP_LINE_VALUE;
                }

                /*
                 * ═════════════════════════════════════════════════════════════════════════════════
                 * `J332` — COMPONENT 1 IS **MERCHANDISE ONLY**, AND THE THREE BOUNDS ABOVE DO NOT
                 * GUARANTEE THAT
                 * ═════════════════════════════════════════════════════════════════════════════════
                 *
                 * The ruling keeps the original merchandise credit and the original shipping refund
                 * entitlement separate, so this column may never contain a delivery charge or a
                 * recorded tax. The engine's per-line entitlement CAN contain both:
                 * {@see lineOnlyView()} reads as a whole-order return whenever every OTHER line
                 * sits at `qty 0` — the refund-request door's shape — and the engine then correctly
                 * adds the recorded shipping and tax FOR THAT VIEW. Measured at the parent commit
                 * on the canonical fixture, both lines back through that door: the per-line limit
                 * was 230.00 against a 200.00 line, i.e. the 20.00 carriage and the 10.00 tax
                 * arrived inside the merchandise figure — **once per exchange**, so twice on a
                 * two-line order. The line-value ceiling clamped it away, which is why it was
                 * latent rather than paid; a component is not kept separate by a bound that happens
                 * to coincide with it.
                 *
                 * `goods` IS THE ENGINE'S OWN FIGURE for that view and is therefore the merchandise
                 * component by construction — only the exchanged line carries a counter or a flag in
                 * the narrowed view, so the engine's `goods` is that line's value and nothing else.
                 * This can only ever REDUCE, never raise, so it cannot invent a payout.
                 *
                 * AFTER the line-value ceiling, deliberately: on the shapes where both apply the
                 * ceiling is the figure a reviewer reads in the audit row, and it is the bound an
                 * independent financial review asked for. This arm is what holds when
                 * {@see recordedLineValue()} cannot answer — an unreadable `final_price` — which is
                 * exactly where the ceiling is absent.
                 */
                $merchandise = max(0.0, (float) ($entitlement['goods'] ?? 0.0));

                if ($credit > $merchandise) {
                    Log::info('An exchange credit was narrowed to the merchandise component of the entitlement', [
                        'store_id' => $storeId,
                        'order_id' => $original->id ?? null,
                        'product_id' => $productId,
                        'entitlement_figure' => (string) $credit,
                        'merchandise_component' => (string) $merchandise,
                        'reason' => 'J332. The original merchandise credit and the original '
                            . 'shipping refund entitlement are separate components and the first '
                            . 'may not contain the second.',
                    ]);

                    $credit = $merchandise;
                    $clampedBy = self::CLAMP_MERCHANDISE_COMPONENT;
                }

                /*
                 * ═════════════════════════════════════════════════════════════════════════════════
                 * `J332` — COMPONENT 2: THE ORIGINAL SHIPPING REFUND ENTITLEMENT, ONCE
                 * ═════════════════════════════════════════════════════════════════════════════════
                 *
                 * The figure is `$wholeOrder['shipping']` — the refund door's own answer, computed
                 * by the one entitlement calculation, for the WHOLE order. What is decided here is
                 * only WHICH exchange on the order carries it, so the delivery charge is credited
                 * once or not at all.
                 */
                [$shippingCredit, $shippingSource] = self::originalShippingEntitlement(
                    $wholeOrder,
                    (float) $commitments['shipping_granted'],
                    max(0.0, round($remaining - $credit, 2)),
                    $storeId,
                    (int) $original->id
                );

                /*
                 * THE DIFFERENCE NETS ALL FOUR COMPONENTS, and it netted two.
                 *
                 * `(replacement merchandise + replacement carriage) - (original merchandise credit
                 * + original shipping entitlement)`. SIGNED, unchanged: positive means the customer
                 * owes, negative means the merchant does. For a row that carries neither new
                 * component — no quoted carriage charge, no original shipping entitlement, which is
                 * every partially-returned order and every store whose disclosed policy deducts
                 * shipping — this is `$quoted - $credit` exactly as it was, so nothing that was
                 * already recordable changes shape.
                 */
                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);
                $direction = self::directionOf($difference);
                $currency = self::currencyOf($original);

                /*
                 * THE STOCK, AND THE ORDER MATTERS.
                 *
                 * `ProductStockService` issues a conditional `UPDATE ... WHERE stock >= ?` and
                 * reports "zero rows affected" as the authoritative answer that stock was
                 * insufficient. Taking the units BEFORE the insert means an exchange row can never
                 * exist for goods that could not be shipped; doing it after would leave the row
                 * written and the goods not reserved, and a merchant with a recorded exchange and
                 * no stock has promised something they cannot send.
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
                 * THE INSERT IS THE AUTHORITATIVE REPLAY GUARD. The checks above can be passed by
                 * two concurrent requests on a database whose `lockForUpdate()` is a no-op; the
                 * unique index cannot. A duplicate-key failure here rolls the decrement back with
                 * it, which is why the two are in one transaction -- otherwise a replay would take
                 * a second set of units off the shelf and then fail.
                 */
                return DB::table(self::TABLE)->insertGetId([
                    'store_id' => $storeId,
                    'original_order_id' => (int) $original->id,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'replacement_product_id' => $replacement['product_id'],
                    'replacement_variant_id' => $replacement['variant_id'],
                    'units' => $units,
                    /* `J332`, THE FOUR COMPONENTS, EACH ITS OWN VALUE so that no caller can merge
                       or double-count them: the original merchandise credit, the original shipping
                       refund entitlement, the replacement merchandise price and the replacement
                       carriage charge. `difference` is their netting and not a substitute for
                       them. */
                    'original_refundable' => $credit,
                    'original_shipping_refundable' => $shippingCredit,
                    'original_shipping_source' => $shippingSource,
                    'replacement_price' => $quoted,
                    'replacement_shipping_charge' => $replacementShipping,
                    /* `J371`: whether the merchant had CONFIRMED the shipping-refund preference
                       this row's shipping component rests on. A figure resting on an unconfirmed
                       preference is a different fact from one resting on a confirmed one, and the
                       ruling asks for the confirmation rather than for a guess. */
                    'shipping_policy_confirmed' => ($wholeOrder['shipping_policy_disclosure'] ?? '')
                        === \App\Services\RefundPolicy::DISCLOSURE_CONFIRMED,
                    'difference' => $difference,
                    'currency_code' => $currency,
                    'direction' => $direction,
                    /* The posture, decided here and never from a request. An even swap needs no
                       rail; the other two are resolved after the commit so a provider call is not
                       made inside a transaction holding a row lock. */
                    /*
                     * **A DIRECTION-APPROPRIATE INITIAL STATE. THIS WROTE `collection_due` FOR BOTH
                     * NON-EVEN DIRECTIONS AND AN INDEPENDENT REVIEW CAPTURED THE INSERT BINDINGS TO
                     * PROVE IT:** a row saying `direction = refund_to_customer` also said
                     * `settlement_state = collection_due` — the merchant owes and the customer owes,
                     * at once. It was meant to be a placeholder corrected by the post-commit rail,
                     * and `storeSettlement()` swallows its own write failure, so a failed UPDATE or
                     * a process death in that window left the OPPOSITE OBLIGATION stored for good.
                     * `difference`'s sign disambiguates it for a human; the state column is what a
                     * screen or a reconciler reads.
                     */
                    'settlement_state' => match ($direction) {
                        self::DIRECTION_EVEN => self::SETTLEMENT_NOT_REQUIRED,
                        self::DIRECTION_COLLECT => self::SETTLEMENT_COLLECTION_DUE,
                        default => self::SETTLEMENT_REFUND_PENDING_RAIL,
                    },
                    /*
                     * **WHICH RAIL, OR THE NAMED REASON THERE IS NONE — AND SINCE `J330` THAT
                     * DEPENDS ON WHETHER THE COLLECTION RAIL IS INSTALLED.** This wrote
                     * `RAIL_NO_PLATFORM_COLLECTION` unconditionally, which was a measured fact
                     * until 2026-12-05 and is now false wherever
                     * `exchange_payment_requests` exists: a merchant can ask, a shopper can accept
                     * and a provider can confirm. Leaving the old string would have made every
                     * collect-direction row assert, in a money column, that the platform cannot do
                     * something it can — and `settlement_rail`'s documented meaning is *"the rail
                     * that settled it or the reason there is none"*.
                     *
                     * `settlement_state` is untouched by this: it stays `COLLECTION_DUE`, because
                     * naming a rail is not collecting anything.
                     */
                    'settlement_rail' => $direction === self::DIRECTION_COLLECT
                        ? (app(ExchangeDifferenceCollection::class)->mechanismIsAvailable()
                            ? self::RAIL_PLATFORM_COLLECTION_REQUEST
                            : self::RAIL_NO_PLATFORM_COLLECTION)
                        : null,
                    'settlement_reference' => null,
                    'entitlement_basis' => (string) ($entitlement['basis'] ?? ''),
                    'entitlement_bound' => (string) ($entitlement['bound'] ?? ''),
                    /*
                     * **WHICH BOUND PRODUCED THE STORED FIGURE, which the row did not say.** An
                     * independent review's point and it lands on the ruling's first word: the two
                     * provenance columns above are the per-line ENTITLEMENT's provenance, not the
                     * clamp's, `settlementAmount()` returns `capped` and this discarded it — so a
                     * clamped credit was byte-identical to an unclamped one on an operation whose
                     * first ruling clause is *"auditable"*. Measured there: with a flat coupon and
                     * both lines returned, A-then-B stores 200.00 then 30.00 while B's own
                     * entitlement is 50.00, and B-then-A stores 50.00 then 180.00 — aggregate
                     * right, apportionment dependent on the order the merchant happened to use, and
                     * nothing on either row said so. Now it does.
                     */
                    'credit_clamped_by' => $clampedBy,
                    'created_by' => self::actorId($actor),
                    'notes' => is_string($input['notes'] ?? null) && $input['notes'] !== ''
                        ? mb_substr($input['notes'], 0, 2000)
                        : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }, $original);
        } catch (\Throwable $theExchangeFailed) {
            return self::refusalFor($theExchangeFailed, $storeId, $original, $productId);
        }

        $stored = self::rowById($storeId, (int) $exchangeId);
        $direction = (string) ($stored->direction ?? '');
        $difference = (float) ($stored->difference ?? 0);
        $credit = (float) ($stored->original_refundable ?? 0);
        $currency = $stored->currency_code ?? null;

        /*
         * THE RAIL, AFTER THE COMMIT. A provider call inside a transaction holds a row lock for the
         * length of a network round trip, and a rollback cannot undo a refund the provider
         * accepted. So the row exists first, with an honest posture, and the rail can only ever
         * IMPROVE it to settled or awaiting -- never invent a settlement.
         */
        if ($direction === self::DIRECTION_REFUND) {
            self::settleRefundDifference($storeId, (int) $exchangeId, $original, abs($difference), $currency);
        }

        /*
         * `J332`: THE AUDIT ROW CARRIES ALL FOUR COMPONENTS, read from the STORED row for the two
         * original-side ones so the entry cannot disagree with the record. `J41`'s first clause is
         * *"auditable"*, and an audit entry that named the merchandise credit and the replacement
         * price alone would leave a reader to infer the delivery charges from the difference — the
         * reconstruction the ruling's "keep these components separate" forbids.
         */
        self::attribute(
            $original,
            $storeId,
            $exchangeId,
            $productId,
            $credit,
            (float) ($stored->original_shipping_refundable ?? 0),
            (string) ($stored->original_shipping_source ?? ''),
            $quoted,
            (float) ($stored->replacement_shipping_charge ?? 0),
            $difference,
            $direction
        );

        return [self::EXCHANGED, self::rowById($storeId, (int) $exchangeId), ''];
    }

    /**
     * Put the refund difference through the approved rail, and record only what the provider said.
     *
     * **`private` SINCE AN INDEPENDENT REVIEW, AND IT WAS `public static` WITH AN UNVALIDATED
     * `$storeId`.** It reaches {@see storeSettlement()}, which writes `settlement_state`,
     * `settlement_rail` and `settlement_reference` on `where('store_id', $storeId)->where('id',
     * $exchangeId)` — so a caller passing another store's pair would write that store's settlement
     * columns, and the untyped parameter was the `is_numeric` trap as well (MySQL coerces
     * `'1 OR 1=1'` to 1). No caller outside this class existed; the review's point was that the
     * old docblock *invited* one, who would have inherited no gate and no validation — while
     * {@see forOrder()} four methods away validates both ids, so the file disagreed with itself.
     *
     * The retry story the old docblock told is still real and is now a stated gap rather than an
     * open method: a `PENDING` provider needs a webhook this application does not have (`routes/`
     * has none, recorded in `RefundIntegrityService::gatewayRequirements()`), so somebody will have
     * to ask again — through a door with its own gate, not through this.
     *
     * @return string the settlement state now stored
     */
    private static function settleRefundDifference(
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
            /*
             * `GAP-964` -- THE LOYALTY POINTS THAT ANSWER TO THIS DIFFERENCE GO BACK WITH IT.
             *
             * THIS ARM, AND NOT `storeSettlement()`, IS THE ONLY PLACE THAT MEANS "REFUND
             * DIRECTION, GENUINELY SETTLED, AND NOTHING ELSE": that writer is shared with
             * `SETTLEMENT_NOT_REQUIRED`, `SETTLEMENT_AWAITING_PROVIDER` and
             * `SETTLEMENT_REFUND_REJECTED`, so a limb there would over-fire on the states where no
             * money moved -- and it would under-fire too, because {@see settleCollectionFrom()}
             * writes its own settled row without going through it. Here `$amount` is already the
             * caller's `abs($difference)`, `$original->id` is the order and `$storeId` is the
             * exchange row's own store, so nothing has to be re-read or re-signed.
             *
             * IT RUNS BEFORE THE COLUMN IS WRITTEN AND THAT IS THE RIGHT ORDER. The fact the
             * reversal answers to is the provider's genuine settlement, which has already happened;
             * `storeSettlement()` swallows its own write failure, so making the points conditional
             * on that write would make them conditional on a column rather than on the money.
             *
             * IT CANNOT FAIL THIS SETTLEMENT. Everything inside it is caught and reported --
             * `LoyaltyProgramme`'s standing posture, because points bookkeeping must never roll
             * back a refund a customer has been paid.
             */
            \App\Support\Loyalty\LoyaltyProgramme::reverseForExchangeDifference(
                (int) $original->id,
                $exchangeId,
                $amount,
                (int) $storeId
            );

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
     * `J330` — RECORD THAT A PROVIDER COLLECTED THE DIFFERENCE THE CUSTOMER OWED.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE ONLY DOOR TO `SETTLEMENT_SETTLED` IN THE COLLECT DIRECTION, AND IT CANNOT BE WALKED
     * THROUGH WITHOUT A PROVIDER'S OWN REFERENCE
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * This class's own docblock said, truthfully, that *"nothing in this class can ever mark a
     * collection settled: there is no code path that writes `SETTLEMENT_SETTLED` for the collect
     * direction"*. The owner's ruling of 2026-12-05 approved building the collection rail, so there
     * is now exactly one such path and it is this method — and the property the old sentence was
     * protecting is preserved by **construction rather than by absence**:
     *
     *   * the amount, the currency, the provider and the provider's own reference arrive as an
     *     {@see ExchangeCollectionOutcome}, whose constructor is private and whose `settled()`
     *     factory THROWS on an empty reference, an unnamed provider, a non-positive amount or an
     *     unnamed currency. There is no way to build a settled outcome without the evidence, so
     *     there is no sequence of calls that reaches the write below without it — the same
     *     guarantee `RefundOutcome` gives the refund direction, which this file already relies on;
     *   * `isGenuineSettlement()` is re-asked here anyway, because a door on a money column should
     *     not depend on a caller having asked the right question;
     *   * the write is **conditional on the row still being a collection that is still due**, so it
     *     cannot overwrite a settled row (that would be a second collection), cannot touch a
     *     refund-direction row (that would be the merchant's obligation closed by the customer's
     *     payment), and cannot touch an even swap.
     *
     * **IT WRITES NO MONEY FIGURE.** `original_refundable`, `replacement_price` and `difference`
     * are untouched: what changed is that the difference was paid, not what it was. The caller's
     * own `exchange_payment_requests` row holds what the provider settled and in which currency,
     * and `ExchangeDifferenceCollection::confirm()` has already refused a disagreement with these
     * figures before calling here.
     *
     * **`settlement_rail` BECOMES THE PROVIDER'S NAME**, which is what the refund arm already does
     * (`storeSettlement($storeId, $id, SETTLEMENT_SETTLED, $paymentType, $reference)`) and what the
     * column's own note asks for: *"the rail that settled it, or the reason there is none"*.
     *
     * @param  mixed  $storeId  the EXCHANGE row's store, taken from the request row by the caller
     *         and never from caller input — the reason {@see settleRefundDifference()} was made
     *         private after an independent review found its `$storeId` unvalidated.
     * @return string the settlement state now stored
     */
    public static function settleCollectionFrom(
        $storeId,
        $exchangeId,
        \App\Services\Payments\Collections\ExchangeCollectionOutcome $outcome
    ): string {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $exchange = filter_var($exchangeId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $exchange === false || $exchange <= 0) {
            /* `FILTER_VALIDATE_INT` and not `is_numeric`, for the reason `record()` states: MySQL
               coerces `'1 OR 1=1'` to 1 in a `WHERE id = ?` comparison. */
            return self::SETTLEMENT_COLLECTION_DUE;
        }

        if (! $outcome->isGenuineSettlement()) {
            /*
             * NOT A SETTLEMENT, SO NOTHING IS WRITTEN AT ALL -- not even a weaker state. The
             * exchange row's posture is the obligation's, and the moment-by-moment progress of a
             * payment request belongs to `exchange_payment_requests`; writing an intermediate
             * state here would put two vocabularies on one question, which is how
             * `payment_status` ended up with two in this schema.
             */
            Log::warning('An exchange collection was reported without authoritative confirmation; nothing was settled', [
                'store_id' => $store,
                'exchange_id' => $exchange,
                'outcome' => $outcome->context(),
            ]);

            return self::SETTLEMENT_COLLECTION_DUE;
        }

        try {
            $settled = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('id', $exchange)
                ->where('direction', self::DIRECTION_COLLECT)
                ->where('settlement_state', self::SETTLEMENT_COLLECTION_DUE)
                ->update([
                    'settlement_state' => self::SETTLEMENT_SETTLED,
                    'settlement_rail' => $outcome->provider,
                    'settlement_reference' => $outcome->providerReference,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theWriteFailed) {
            Log::critical('A collected exchange difference could not be recorded on the exchange', [
                'store_id' => $store,
                'exchange_id' => $exchange,
                'provider' => $outcome->provider,
                'error' => $theWriteFailed->getMessage(),
                'remedy' => 'the payment request carries the provider reference; the exchange row '
                    . 'still reads as due, so the replacement must be withheld until this is '
                    . 'reconciled',
            ]);

            return self::SETTLEMENT_COLLECTION_DUE;
        }

        if ($settled === 0) {
            Log::warning('A collected exchange difference matched no collection that was still due', [
                'store_id' => $store,
                'exchange_id' => $exchange,
                'provider' => $outcome->provider,
            ]);

            return self::SETTLEMENT_COLLECTION_DUE;
        }

        return self::SETTLEMENT_SETTLED;
    }

    /**
     * `GAP-1003` — MAY THIS LINE BE EXCHANGED, AND IF NOT, WHICH REFUSAL WOULD IT MEET?
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS EXISTS, AND WHY IT IS HERE RATHER THAN IN THE CONTROLLER
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The merchant screen has to decide whether to OFFER the exchange control for a line. A screen
     * that offers it where {@see record()} would refuse is a button that always fails, and the
     * refusals here are not cosmetic — `REFUSED_REFUND_IN_FLIGHT` is the state the refund-details
     * screen is most often looked at in, because that is the screen a refund is approved on.
     *
     * **IT ASKS THIS CLASS'S OWN PREDICATES AND DERIVES NOTHING OF ITS OWN.** `returnedLine()`,
     * `rowFor()`, `aRefundIsAwaitingSettlement()` and `returnedUnitsOnLine()` are the same private
     * methods `record()` consults, in the same order. A controller re-deriving *"is this line
     * returned"* would be a second answer to one question, which is the mistake this file's own
     * §3 docblock records about the credit — and it would drift the day the predicate changes, in
     * the direction that shows a merchant a control the door then refuses.
     *
     * **IT WRITES NOTHING AND IT DECIDES NO MONEY.** No `original_refundable` is computed here: the
     * credit is `RefundIntegrityService`'s and is produced once, by `record()`, at the moment the
     * exchange is committed. Previewing it would mean either a second computation or a read that
     * goes stale between render and submit, and a merchant shown 200.00 and charged against 180.00
     * is worse served than one shown the figures the recorded row actually carries.
     *
     * **THE INPUTS THE MERCHANT HAS NOT SUPPLIED YET ARE NOT JUDGED.** The quoted price, the unit
     * count and the replacement product are the form's content, so `REFUSED_NO_QUOTED_PRICE`,
     * `REFUSED_UNITS_EXCEED_RETURN` and the three `REFUSED_REPLACEMENT_*` states cannot be answered
     * before submission and are deliberately absent from this ladder. `returned_units` is returned
     * so the form can bound its own number input, which turns one of them into a client-side
     * limit — but the door still enforces it, because a client-side limit is not a control.
     *
     * @param  Order  $original  read, never written
     * @param  mixed  $actor  the principal whose button this would be; `null` is refused
     * @return array{offered: bool, reason: ?string, returned_units: ?int}
     */
    public static function eligibilityFor(Order $original, $productId, $variantId, $actor): array
    {
        $no = static fn (string $reason, ?int $units = null): array => [
            'offered' => false, 'reason' => $reason, 'returned_units' => $units,
        ];

        /* AUTHORISATION FIRST, the same gate and the same ordering `record()` uses: `updateStatus`
           is operator-first, because `isAbleTo()` alone refuses the platform operator. */
        if (! $actor || ! Gate::forUser($actor)->allows('updateStatus', $original)) {
            return $no(self::REFUSED_NOT_AUTHORISED);
        }

        if (! self::available()) {
            return $no(self::REFUSED_TABLE_ABSENT);
        }

        if ((int) $original->delivered_status !== 1) {
            return $no(self::REFUSED_NOT_DELIVERED);
        }

        $storeId = (int) ($original->store_id ?? 0);

        if ($storeId <= 0) {
            return $no(self::REFUSED_UNREADABLE_LINES);
        }

        $lines = json_decode((string) ($original->product_json ?? ''), true);

        if (! is_array($lines) || $lines === []) {
            return $no(self::REFUSED_UNREADABLE_LINES);
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                return $no(self::REFUSED_UNREADABLE_LINE_SHAPE);
            }
        }

        /* `FILTER_VALIDATE_INT` and not `is_numeric`, for the reason `record()` states: `(int)
           '5.9'` is 5 and MySQL coerces `'5abc'` to row 5, so a near-miss must not become an id. */
        $product = filter_var($productId, FILTER_VALIDATE_INT);
        $variant = filter_var($variantId ?? 0, FILTER_VALIDATE_INT) ?: 0;

        if ($product === false || $product <= 0) {
            return $no(self::REFUSED_LINE_NOT_ON_ORDER);
        }

        $line = self::returnedLine($lines, $product, $variant);

        if (! is_array($line)) {
            return $no($line);
        }

        $units = self::returnedUnitsOnLine($lines, $product, $variant);

        if (self::rowFor($storeId, (int) $original->id, $product, $variant) !== null) {
            return $no(self::REFUSED_ALREADY_EXCHANGED, $units);
        }

        if (self::aRefundIsAwaitingSettlement($storeId, (int) $original->id)) {
            return $no(self::REFUSED_REFUND_IN_FLIGHT, $units);
        }

        return ['offered' => true, 'reason' => null, 'returned_units' => $units];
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

    /**
     * The products of this order that an exchange has already been credited for.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE OTHER HALF OF THE DOUBLE-PAYMENT CHANNEL, AND THE READING THAT MADE IT LOOK UNFIXABLE WAS
     * MINE AND WRONG
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `GAP-1004`'s first form closed the refund-then-exchange ordering and recorded
     * exchange-then-refund as an owner-reserved residual, on the grounds that closing it meant
     * teaching `RefundIntegrityService` to subtract exchange credits — **a change to a refund
     * AMOUNT**, which this project reserves to the owner even as a tightening.
     *
     * **An independent financial review drove the open ordering end to end and the figure settles
     * it:** exchange credits 200.00 against a 130.00 replacement, then
     * `OrderRefundController::RefundAmonut()` answers HTTP 200 `{"status":"Refunded","amount":200}`
     * and stores 200.00, with the exchange row untouched. For one returned line worth 200.00 on an
     * order paid 280.00: **270.00 in cash plus goods quoted at 130.00 — 400.00 of value out, a net
     * loss of 200.00.** The `paid_amount` bound cannot catch it, because `OrderEntitlementReversal`
     * deliberately preserves that column (`P4-F124`), so a settled refund does not reduce the
     * exchange's headroom either.
     *
     * **AND THE REMEDY IS NOT AN AMOUNT CHANGE.** It is a REFUSAL — the refund door declines a line
     * an exchange has already paid for in goods — and a refusal changes nothing in the world, which
     * is the test this project applies to exactly this question. My deferral reasoned about the
     * wrong remedy and therefore deferred something that was mine to do. The review's phrase is the
     * correct one: *"a refusal changes nothing in the world and is the cheap direction."*
     *
     * **FAILS CLOSED.** An unreadable `order_exchanges` answers *"every product of this order"*
     * rather than *"none"*, because the reading under which money leaves twice is the one that must
     * not be reachable by a dropped connection. The caller then refuses the refund, which is safe.
     *
     * **AND AN UNREADABLE IDENTIFIER NOW FAILS CLOSED TOO, WHICH IT DID NOT.** An id that failed
     * `FILTER_VALIDATE_INT` returned `[]` — *"no product of this order has been exchanged"* — which
     * is a positive answer to a question this method had just established it could not ask. That is
     * the open direction, and it sat four lines below the paragraph above declaring the opposite
     * posture. It returns `null` instead, so the caller refuses. Found by an independent review of
     * `OrderRefundController::exchangeAlreadyPaidForALine()`, whose own per-entry skip had the same
     * shape; neither is reachable from the shipped writers, so both are class removals.
     *
     * **THE MISSING TABLE STAYS `[]`, AND THE DISTINCTION IS THE WHOLE POINT.** *"There is no
     * `order_exchanges` table"* is not a failure to read — it is a complete answer, and the only
     * one consistent with the facts: with no table no exchange can ever have been recorded, so no
     * line of any order has been paid for in goods and there is nothing to double-pay. Failing
     * closed on it would refuse every refund on every installation that has not run the exchange
     * migration, which is a lockout dressed as caution — the direction
     * `App\Http\Middleware\FinancePermission` is on record for getting wrong.
     *
     * @return list<int>|null  the product ids, or null when the question could not be answered
     */
    public static function productsAlreadyExchanged($storeId, $orderId): ?array
    {
        if (! self::available()) {
            return [];
        }

        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $order = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($store === false || $store <= 0 || $order === false || $order <= 0) {
            Log::warning('An exchange check was asked about an identifier it could not read; the refund was refused', [
                'store_id' => $storeId,
                'order_id' => $orderId,
            ]);

            return null;
        }

        try {
            return array_values(array_unique(array_map(
                'intval',
                DB::table(self::TABLE)
                    ->where('store_id', $store)
                    ->where('original_order_id', $order)
                    ->pluck('product_id')
                    ->all()
            )));
        } catch (\Throwable $theReadFailed) {
            Log::warning('Whether an exchange already paid for a line could not be read; the refund was refused', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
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
     *     given back as much as it was ordered"* — is false **for a multi-line order whose other
     *     lines still carry units**, and shipping and tax are withheld, exactly as they are for the
     *     real partial return this is.
     *
     *     **THAT SENTENCE USED TO END AT "for a multi-line order" AND WAS WRONG IN THE DIRECTION
     *     THAT GAINS MONEY.** An independent financial review measured it: the view reads as a
     *     WHOLE-order return whenever every OTHER line sits at `qty 0`, because this method strips
     *     their `return`/`refunded_qty`/`refunded_value` and leaves the zero quantity, which
     *     satisfies `everyLineEmpty` on its own. Two lines, the other one request-refunded to
     *     `qty 0`, paid 280.00 → the per-line limit came back **230.00** instead of 200.00, picking
     *     up delivery and tax. The money consequence is now bounded by the recorded-line-value
     *     ceiling at the call site; the claim is corrected here because a docblock that overstates
     *     a guard is worse than no docblock.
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
    private static function creditAlreadyCommitted(int $storeId, int $orderId, array $returnedProductIds): ?array
    {
        try {
            /*
             * `J332` — BOTH ORIGINAL-SIDE COMPONENTS, FROM ONE READ.
             * =====================================================================================
             *
             * This was `->sum('original_refundable')`, and the figure it feeds is the remainder the
             * NEXT exchange may credit. Once an exchange can also carry the original shipping
             * refund entitlement, a sum of one column understates what has been committed by the
             * delivery charge — which is the back door through which that charge gets paid twice,
             * the thing the ruling forbids in terms.
             *
             * ONE `get()` RATHER THAN TWO `sum()`S, and the reason is not only tidiness. The
             * shipping component's own gate needs to know whether ANY exchange on this order
             * already carries it, and reading that separately would be a second snapshot of one set
             * — inside the same transaction and the same `lockForUpdate()`, so consistent today,
             * and a second thing to keep that way. Both answers now come from the rows this method
             * already had to read. It is also one fewer raw entry point in
             * `Feature\Tenancy\ServiceLayerRawQueryInventoryTest`'s census, which counts them.
             *
             * A LEGACY ROW IS COUNTED, NOT RECOMPUTED. `original_shipping_refundable` is 0.00 on
             * every row written before `J332`, which is the honest reading of it: whatever such a
             * row credited, it credited in one figure, and that figure is still counted here in
             * full. `J332`: *"No retrospective financial adjustments."*
             */
            $exchangeRows = DB::table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('original_order_id', $orderId)
                ->get(['original_refundable', 'original_shipping_refundable']);

            $committed = 0.0;
            $shippingGranted = 0.0;

            foreach ($exchangeRows as $exchangeRow) {
                $committed += (float) ($exchangeRow->original_refundable ?? 0);
                $shippingGranted += (float) ($exchangeRow->original_shipping_refundable ?? 0);
            }

            $committed += $shippingGranted;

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

            /*
             * `J332`: TWO ANSWERS FROM ONE SNAPSHOT. `committed` is what the next exchange must
             * stay inside; `shipping_granted` is whether the original delivery charge has already
             * been credited on this order, which decides whether THIS exchange may carry it. They
             * are returned together because they are derived from one read of one set, inside one
             * transaction, under one lock.
             */
            return [
                'committed' => round($committed + $refunded, 2),
                'shipping_granted' => round($shippingGranted, 2),
            ];
        } catch (\Throwable $theReadFailed) {
            /*
             * **FAILS CLOSED, AND IT RETURNS `null` RATHER THAN A SENTINEL AMOUNT.** This returned
             * `PHP_FLOAT_MAX`, and the paragraph here said that *"reporting the whole entitlement
             * as committed makes the caller refuse"* — which was true only while a
             * `REFUSED_NO_ENTITLEMENT_LEFT` arm existed in `record()`. When that arm was removed
             * (correctly: it refused one of two shapes with identical outcomes) the sentinel
             * silently became a FIGURE, driving `$remaining` to 0.00 so that a transient read
             * failure **recorded an exchange crediting nothing and billing the customer the whole
             * replacement price**, permanently. Found by an independent review.
             *
             * A sentinel that shares a type with a real value is what made that possible, so the
             * failure now has its own type and `record()` has an arm that can only mean this.
             *
             * The DIRECTION is unchanged and is the opposite of `ReturnInspection`'s, for the reason
             * that governs each: this bound stops a customer being credited twice, so "I could not
             * read what is already committed" must not read as "nothing is" — and refusing an
             * exchange changes nothing in the world.
             */
            Log::warning('The exchange credit already committed against an order could not be read; the exchange was refused', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * `J332` — THE ORIGINAL ORDER'S SHIPPING REFUND ENTITLEMENT FOR **THIS** EXCHANGE.
     * =============================================================================================
     *
     * The owner's `J332` of 2026-12-03, verbatim on this point: *"Use the merchant's actual approved
     * and disclosed shipping-refund policy, subject to applicable customer rights. ... Do not
     * automatically grant or withhold the original delivery charge merely because the operation is
     * called an exchange. Do not count the original delivery charge twice. Implement both doors
     * using the same approved entitlement calculation."*
     *
     * **NO ARITHMETIC HERE PRODUCES THE FIGURE, exactly as clause 3 on the class says of the
     * credit.** `$wholeOrder` is `RefundIntegrityService::refundEntitlementLimit()`'s answer for the
     * WHOLE original order — the same method, the same shipping arm, the same single read of the
     * merchant's disclosed `shiping_deduct` policy, the same whole-order-return predicate and the
     * same paid-amount bound that the refund door takes its own shipping figure from. This method
     * decides only WHICH of an order's exchanges carries it.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT WAS MEASURED BEFORE THIS EXISTED, IN BOTH DIRECTIONS — WHICH IS WHY THE RULING SAYS
     * "GRANT **OR** WITHHOLD"
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * On the canonical `J41` order (goods 200.00 + 50.00, delivery 20.00, tax 10.00, paid 280.00),
     * every line returned, store offering a shipping refund:
     *
     *   LINE-RETURN DOOR (`return: 1`, `qty` left alone). {@see lineOnlyView()} leaves the OTHER
     *   line with `qty 1`, so the engine reads a PARTIAL return and withholds the shipping — for
     *   every line, so the 20.00 the refund door grants was granted by the exchange door **nowhere**.
     *   Refund door 280.00; exchanges 200.00 + 50.00 = **250.00**, a 20.00 shortfall to a customer
     *   who had returned everything.
     *
     *   REFUND-REQUEST DOOR (`qty` driven to 0, value banked). The narrowed view satisfies the
     *   engine's `everyLineEmpty` test, so EVERY per-line view reads as a whole-order return and
     *   picked up the delivery charge — **once per exchange**. The line-value ceiling clamped it
     *   away, so the double was latent rather than paid.
     *
     * Same order, same obligation, same disclosed policy, and the answer followed which return door
     * the merchant had happened to use. That is the *"automatically grant or withhold merely because
     * the operation is called an exchange"* the ruling forbids.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * "DO NOT COUNT THE ORIGINAL DELIVERY CHARGE TWICE" — TWO INDEPENDENT CONTROLS
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     *   1. **AT MOST ONE EXCHANGE ON AN ORDER CARRIES IT.** `$alreadyGranted` comes from the SAME
     *      read as the committed credit — {@see creditAlreadyCommitted()}, inside the transaction
     *      and under its `lockForUpdate()` — so two concurrent creates on one order serialise and
     *      the second sees the first's component, and the two answers cannot come from two
     *      snapshots of one set. Whichever exchange was recorded first carries it; the other records
     *      {@see SHIPPING_ALREADY_GRANTED} so a 0.00 can be told from *"this order has no shipping
     *      entitlement"*.
     *   2. **THE ORDER'S OWN REMAINING ENTITLEMENT.** `$headroom` is what is left of the whole-order
     *      entitlement after everything already committed and after this exchange's merchandise
     *      credit — and that entitlement contains the delivery charge exactly ONCE. So even a
     *      legacy row that folded a carriage charge into its single credit column cannot be joined
     *      by a second grant of the same charge: the remainder has already absorbed it.
     *
     * A share is never written. If the headroom cannot carry the whole recorded charge the component
     * is WITHHELD with {@see SHIPPING_NO_HEADROOM}, because a fraction of a delivery charge in a
     * money column is the guess this class refuses to make about every other figure, and withholding
     * is the direction that cannot overpay.
     *
     * @param  array<string, mixed>  $wholeOrder  the engine's entitlement for the whole original order
     * @param  float  $alreadyGranted  what this order's existing exchanges already carry
     * @param  float  $headroom  what is left of that entitlement for this exchange
     * @return array{0: float, 1: string}  [the component, the reason it is what it is]
     */
    private static function originalShippingEntitlement(
        array $wholeOrder,
        float $alreadyGranted,
        float $headroom,
        int $storeId,
        int $orderId
    ): array {
        $entitled = max(0.0, round((float) ($wholeOrder['shipping'] ?? 0.0), 2));

        /*
         * THE ENGINE'S OWN REASON IS CARRIED THROUGH, never restated. `SHIPPING_WITHHELD_POLICY`,
         * `SHIPPING_WITHHELD_PARTIAL_RETURN` and `SHIPPING_WITHHELD_ORDER_TOTAL_FALLBACK` are the
         * refund door's three answers, and an exchange that reported a fourth wording for one of
         * them would be a second opinion about one merchant's disclosed terms — the defect
         * `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`
         * exists to prevent.
         */
        if ($entitled <= 0.0) {
            return [0.0, (string) ($wholeOrder['shipping_source']
                ?? RefundIntegrityService::SHIPPING_WITHHELD_PARTIAL_RETURN)];
        }

        /*
         * **THE READ THAT PRODUCED `$alreadyGranted` FAILS CLOSED, AND IT IS
         * {@see creditAlreadyCommitted()}'s OWN**: *"I could not read whether another exchange
         * already took the delivery charge"* must not read as *"none did"*, because that is the
         * reading under which one charge is credited twice. That method answers `null` on an
         * unreadable table and `record()` refuses the whole exchange before reaching here, so this
         * method is never handed a guess — which is why it has no `catch` of its own and no second
         * query to put one around.
         */
        if (round($alreadyGranted, 2) > 0.0) {
            return [0.0, self::SHIPPING_ALREADY_GRANTED];
        }

        if ($headroom + 0.005 < $entitled) {
            Log::info('An exchange withheld the original shipping entitlement: the order\'s remaining entitlement cannot carry it', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'entitled' => (string) $entitled,
                'headroom' => (string) $headroom,
                'reason' => 'J332. The sum of everything credited against one order is bounded by '
                    . 'that order\'s own whole-order entitlement, which contains the delivery '
                    . 'charge once. A share of it is never written.',
            ]);

            return [0.0, self::SHIPPING_NO_HEADROOM];
        }

        return [$entitled, self::SHIPPING_GRANTED];
    }

    /**
     * Is a refund on this order APPROVED and not yet settled?
     *
     * See {@see REFUSED_REFUND_IN_FLIGHT}. `Accept` is the state `awaitingSettlement()` lists, and
     * `OrderRefundController::LEGAL_TRANSITIONS` permits `Accept -> Cancel`, so it is not a figure
     * that can be relied on to stay.
     *
     * **FAILS CLOSED**, like the bound beside it: an unreadable refund table must not read as "no
     * refund is in flight", because that is the reading under which a credit can be paid twice.
     */
    private static function aRefundIsAwaitingSettlement(int $storeId, int $orderId): bool
    {
        try {
            return DB::table('order_refunds')
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->where('refund_status', RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED)
                ->exists();
        } catch (\Throwable $theReadFailed) {
            Log::warning('Whether a refund on an order is awaiting settlement could not be read; the exchange was refused', [
                'store_id' => $storeId,
                'order_id' => $orderId,
                'error' => $theReadFailed->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * The named refusal for a throw out of the transaction — and no provider or engine text ever
     * reaches the caller.
     *
     * **A DUPLICATE KEY WAS REPORTED AS `write_failed` WITH THE FULL SQL AND ITS BINDINGS**, which
     * `OrderController::order_exchange()` put straight into a 422 as `reason`. An independent review
     * found both halves: the merchant was told *"could not be recorded"* when the right answer —
     * already a constant with a sentence — is *"already exchanged"*, and Laravel's
     * `QueryException` message carries the INSERT statement and every bound value out to the client.
     *
     * @return array{0:string, 1:null, 2:string}
     */
    private static function refusalFor(\Throwable $failure, int $storeId, Order $original, int $productId): array
    {
        $reason = $failure->getMessage();

        if ($failure instanceof \Illuminate\Database\UniqueConstraintViolationException) {
            return [self::REFUSED_ALREADY_EXCHANGED, null, 'this line has already been exchanged'];
        }

        foreach ([
            self::REFUSED_ALREADY_EXCHANGED => 'this line has already been exchanged',
            self::REFUSED_ENTITLEMENT_UNREADABLE => 'what is already committed against this order could not be read',
            self::REFUSED_REFUND_IN_FLIGHT => 'a refund on this order is approved and not yet settled; settle or cancel it first',
            self::REFUSED_REPLACEMENT_UNAVAILABLE => 'the replacement goods are not available in the quantity asked for',
            self::REFUSED_WRITE_FAILED => 'the order was changed while the exchange was being recorded',
        ] as $state => $sentence) {
            if ($reason === $state) {
                return [$state, null, $sentence];
            }
        }

        Log::error('An order exchange failed and was rolled back; the original order is unchanged.', [
            'store_id' => $storeId,
            'original_order_id' => $original->id ?? null,
            'product_id' => $productId,
            'error' => $reason,
        ]);

        /* THE REASON RETURNED IS THIS CLASS'S OWN SENTENCE, never the engine's message. A
           `QueryException` carries the statement and its bindings, and the caller puts the reason
           in an HTTP response. */
        return [self::REFUSED_WRITE_FAILED, null, 'the exchange could not be recorded'];
    }

    /**
     * What the ORDER'S OWN RECORD says this line was worth, or null when it cannot be read.
     *
     * `refunded_value + final_price` — for a line the return door flagged, exactly the expression
     * the entitlement engine sums for it; for a line the refund-request door scaled down,
     * `refunded_value` holds the part already banked and `final_price` the remainder, so the sum is
     * the line's original value either way. Used only as a CEILING: see the note at its call site.
     *
     * @param  array<int|string, mixed>  $lines
     */
    private static function recordedLineValue(array $lines, int $productId, int $variantId): ?float
    {
        foreach ($lines as $line) {
            if (! is_array($line) || ! self::lineIs($line, $productId, $variantId)) {
                continue;
            }

            $banked = isset($line['refunded_value']) && is_numeric($line['refunded_value'])
                ? (float) $line['refunded_value']
                : 0.0;

            $remaining = isset($line['final_price']) && is_numeric($line['final_price'])
                ? (float) $line['final_price']
                : null;

            if ($remaining === null) {
                /* No readable figure, so no ceiling. The engine's bounds still apply; inventing a
                   number here would be the one thing this class must not do on a money column. */
                return null;
            }

            return round(max(0.0, $banked) + max(0.0, $remaining), 2);
        }

        return null;
    }

    /**
     * How many units this line records as having come back, or null when it cannot be told.
     *
     * The two return doors record it differently and both are read: the refund-request door banks
     * `refunded_qty`, and `Order::product_return()` flags the whole line and leaves `qty` alone — so
     * for a flagged line the returned quantity IS `qty`, plus anything already banked.
     *
     * @param  array<int|string, mixed>  $lines
     */
    private static function returnedUnitsOnLine(array $lines, int $productId, int $variantId): ?int
    {
        foreach ($lines as $line) {
            if (! is_array($line) || ! self::lineIs($line, $productId, $variantId)) {
                continue;
            }

            $banked = isset($line['refunded_qty']) && is_numeric($line['refunded_qty'])
                ? max(0, (int) $line['refunded_qty'])
                : 0;

            $flagged = (int) ($line['return'] ?? 0) === 1;

            $onLine = isset($line['qty']) && is_numeric($line['qty']) ? max(0, (int) $line['qty']) : null;

            if ($flagged) {
                return $onLine === null ? null : $banked + $onLine;
            }

            return $banked > 0 ? $banked : null;
        }

        return null;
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
        /*
         * **THE COLUMN HOLDS JSON, NOT AN ID, AND THE FIRST FORM OF THIS METHOD WAS THEREFORE DEAD
         * CODE IN PRODUCTION. Found by an independent review; this is the correction.**
         *
         * It read `filter_var($refund->product_refund_id, FILTER_VALIDATE_INT)` and treated a
         * failure as unattributable. MEASURED by reading the only writer:
         * `AccountProfileController::order_refund_request()` sets the column to
         * `json_encode($product_refund_data)`, each entry being
         * `{product_refund_id, return_price, quantity}` — a VARCHAR holding JSON, which that
         * method's own comment says. And `OrderRefundController::updateRefundStatus()` REFUSES a
         * refund outright unless `json_decode` of this column yields an array, so a refund can only
         * reach `Accept` or `Refunded` — the states this bound reads — by holding JSON.
         * `filter_var` on a JSON array is `false`, so **every row this bound could ever see took
         * the "unattributable, count it" branch** and the filter excluded nothing: the 150.00
         * under-credit it was written to fix was still live.
         *
         * **AND THE REGRESSION TEST PASSED BECAUSE ITS FIXTURE WAS NOT PRODUCTION-SHAPED** — it
         * seeded a bare numeric string, a value the approval path would reject. That is this
         * project's own trap class, and the fixtures moved to the JSON shape with this fix.
         *
         * **`variant_id` IS NOT PART OF THE COMPARISON, and that is a limit of the RECORD rather
         * than a shortcut.** The refund's JSON entries carry a product id, a price and a quantity
         * and no variant — the refund writer's own comment records that it relies on line POSITION
         * for that reason. So on an order with two variant lines of one product, both returned, a
         * refund naming that product reduces the credit for an exchange of either. Conservative
         * (it can only under-credit, never over-credit) and recorded on `GAP-1004`.
         */
        $named = $refund->product_refund_id ?? null;

        if (! is_string($named) || trim($named) === '') {
            return true;
        }

        $decoded = json_decode($named, true);

        if (! is_array($decoded)) {
            /* Not the shape the writer produces. Count it: see the asymmetry note below. */
            return true;
        }

        $ids = [];

        foreach ($decoded as $entry) {
            $id = filter_var(
                is_array($entry) ? ($entry['product_refund_id'] ?? null) : $entry,
                FILTER_VALIDATE_INT
            );

            if ($id !== false && $id > 0) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            return true;
        }

        /*
         * ANY of the refund's products being a returned line is enough. A refund row covers several
         * lines at once, so asking for ALL of them would ignore a refund that paid for the exchanged
         * goods and something else -- the double-payment direction.
         */
        return array_intersect($ids, $returnedProductIds) !== [];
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
            /*
             * **`capture_state` IS PART OF THE QUESTION, AND IT WAS MISSING.** An independent
             * financial review drove it through this class's own registry seam: a reference whose
             * `capture_state` is `rejected` — or `unknown` — was handed to the driver and the row
             * was written **settled**. The suite could not see it because the fixture writes
             * `CONFIRMED`.
             *
             * `CONFIRMED` only, and `unknown` is excluded DELIBERATELY rather than by omission:
             * `GatewayReference::UNKNOWN` means nothing authoritative was learned about the capture,
             * so naming it in a refund asks a provider to reverse a payment this platform cannot
             * show it took. That is the same posture `RefundOutcome::UNAVAILABLE` takes for the
             * mirror question, and the caller reports it as a missing capture reference, which is
             * what it is.
             */
            $reference = DB::table(GatewayReference::TABLE)
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->where('gateway', $gateway)
                ->where('capture_state', GatewayReference::CONFIRMED)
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
        float $originalShipping,
        string $originalShippingSource,
        float $quoted,
        float $replacementShipping,
        float $difference,
        string $direction
    ): void {
        try {
            \App\Models\AuditLog::record('order.exchange', $original, [], [
                'store_id' => $storeId,
                'order_id' => (int) $original->id,
                'exchange_id' => (int) $exchangeId,
                'product_id' => $productId,
                /* `J332`'s four components, each named. `original_shipping_source` is why the
                   second one is what it is -- a 0.00 with no reason cannot be told from "another
                   exchange on this order already carries the delivery charge". */
                'original_refundable' => (string) $credit,
                'original_shipping_refundable' => (string) $originalShipping,
                'original_shipping_source' => $originalShippingSource,
                'replacement_price' => (string) $quoted,
                'replacement_shipping_charge' => (string) $replacementShipping,
                'difference' => (string) $difference,
                'direction' => $direction,
                'decision' => 'J41, J332',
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
