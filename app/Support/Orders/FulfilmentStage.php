<?php

namespace App\Support\Orders;

/**
 * `ORD-008` — THE PICKED AND PACKED FULFILMENT STAGES. A SEPARATE DIMENSION, NOT A TENTH INTEGER.
 * =================================================================================================
 *
 * The owner's decision of 2026-11-29, verbatim:
 *
 *     ORD-008 — Approve Add stages, additively.
 *     Implement picked and packed fulfilment stages as required by the Master Product Plan.
 *     Coordinate this implementation with the multi-warehouse merchant workflow.
 *     Preserve every existing API status value and its meaning.
 *     Prove compatibility with existing Flutter clients. Do not assume unknown values are safely
 *     ignored.
 *     If extending the existing delivered_status column cannot preserve compatibility and clear
 *     state semantics, use a backward-compatible additive fulfilment representation consistent
 *     with the approved architecture.
 *     Complete the actual merchant workflow, permissions, navigation, Arabic/English interface and
 *     regression tests.
 *     Do not close ORD-008 merely because the new status values exist.
 *
 * The plan clause it serves is §04-C's «Picking وPacking والباركود والملصقات والفواتير»
 * (`MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:287`). Four of its five nouns were already
 * delivered — barcodes (`packages/workdo/ProductBarCode`), labels
 * (`OrderController::shippinglabel()`), invoices (`OrderController::order_receipt()`) and the
 * picking/packing DOCUMENT ({@see PackingSlip}). What was missing, and what this is, is the
 * fulfilment **stage** and its workflow.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY NOT `delivered_status = 9, 10`. BOTH HALVES OF THE OWNER'S CONDITION FAIL.
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **(a) COMPATIBILITY.** The shipped Flutter admin app does not ignore an unknown status; it
 * renders one. Read directly in `StoreSyria_app98`:
 *
 *     lib/view/new_widgets/order_status_badge.dart
 *       getOrderLabel(int)   default: -> 'status_unrecognised'.tr
 *       getOrderConfig(int)  default: -> a neutral grey Icons.info_outline badge
 *       getOrderName(int)    default: -> the literal 'Unknown'
 *       the status picker is `const statusIds = [0, 1, 2, 3, 4, 5, 6]` (payment_status_bottom_sheet)
 *
 * So a 9 does not crash the app and does not log anyone out — and a merchant whose order sat in the
 * new stage would read **"status unrecognised"** where they previously read a real label, on their
 * own order, in both languages. The app also reads the INTEGER and not `order_status_key`: a grep
 * of the whole client for `order_status_key` and `order_status_label` returns zero hits. That is
 * precisely why the owner refused the "safely ignored" assumption.
 *
 * **(b) CLEAR STATE SEMANTICS.** `orders.delivered_status` already conflates three dimensions plus
 * an order type in one integer — 7 is a PAYMENT state, 8 is an order TYPE, and both duplicate a
 * dedicated column ({@see OrderStateDimensions}, `ORD-003`). `OrderStatusContract`'s own docblock
 * calls it a schema problem and puts splitting the column in Phase 04. Adding two more values would
 * deepen exactly that, and `OrderStateDimensions::forStatus()` would then have to report one of
 * them as displacing whatever the column held — a picking record that ERASES the order's lifecycle
 * state, which is the `PartialPayments` defect that class exists to document.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * SO: A SEPARATE DIMENSION. AND IT IS THE ONE `ORD-003` SAID WAS MISSING.
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `OrderStateDimensions`'s docblock states the measurement in capitals: **"NOT ONE OF THE NINE IS A
 * FULFILMENT STATE. `ORD-003`'s fourth dimension, التجهيز, has no representation anywhere in the
 * schema — not a value, not a column."** This is that representation.
 *
 * **AND THAT CLASS STILL ANSWERS `UNKNOWN` FOR THE FULFILMENT DIMENSION, WHICH IS NOT AN
 * OVERSIGHT.** Its projection takes the RAW column values and nothing else, deliberately — its
 * own docblock gives the reason, that `Order` is `Cachable` and a projection needing a database
 * would serve stale rows — so it CANNOT read this table without either a new parameter or a query
 * it was built to avoid. Connecting the two is a design question rather than a line of wiring, and
 * `Ord003StateDimensionsTest` pins the current answer. Until somebody takes that decision the
 * schema has the dimension and that projection does not report it; saying so here is cheaper than
 * a reader inferring otherwise from the paragraph above.
 *
 * It is additive in the strongest available sense:
 *
 *   - **`orders.delivered_status` IS NEVER WRITTEN BY THIS WORKFLOW.** Not set, not normalised, not
 *     read-then-rewritten. An order in the `picked` or `packed` stage reports the value it already
 *     held, so an old client sees exactly what it would have seen had this feature never shipped.
 *   - **`OrderStatusContract::KEYS` IS NOT EXTENDED.** Nine values in, nine values out, pinned in
 *     both directions by `Tests\Unit\Commerce\Ord008FulfilmentStageTest`.
 *
 * **WHICH EXISTING VALUE A STAGED ORDER REPORTS, AND WHY THAT IS THE HONEST ANSWER.** In the
 * merchant's journey it is **4, `confirmed`** — the order is accepted and the parcel has not left
 * the premises. The column's own vocabulary makes that exact: `5 picked_up` is already defined as
 * *the courier collecting the parcel* (not warehouse picking — measured in {@see PackingSlip}, and
 * filed under SHIPPING by `OrderStateDimensions::DIMENSION_OF_STATUS`), and `6 shipped` is in
 * transit. Picking and packing happen **after confirmation and before collection**, so every
 * statement `delivered_status` makes about a staged order is still true; it is COARSER than the
 * merchant's own view, never wrong. A shipped client renders "Confirmed" / "مؤكد", which is what it
 * renders today for an order being prepared, because that is what it is.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MACHINE: SINGLE STEPS, IN BOTH DIRECTIONS, AND NOTHING OUT OF A SETTLED ORDER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     not_started  <->  picked  <->  packed
 *
 * Forward because that is the plan's sequence; backward because the owner's instruction says "and
 * back where that is legitimate" and a reopened parcel is legitimate. **Single steps only**, which
 * is the one judgement call here: `not_started -> packed` would record a packing that no picking
 * preceded, and a record that can skip a stage cannot say what was checked. The screen draws one
 * control per legitimate step, so a merchant who picks and packs in one motion presses two buttons
 * and nothing about the workflow is harder.
 *
 * **A SETTLED OR DELIVERED ORDER ACCEPTS NOTHING, and that set is not invented here**: it is
 * {@see FulfilmentStateMachine::FORWARD_ONLY} — DELIVERED, CANCELLED, RETURN — the three states
 * that machine already publishes as ones nothing goes back from, under owner decision H2. Reusing
 * it means the two cannot drift. Every other value, 7 and 8 and the literal `'-'` included, still
 * accepts a stage change, because an order carrying any of them is still a parcel somebody has to
 * pick, and a gate that refused everything would pass every hostile test and break the product.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * DEFAULT-DENY ON AN UNRECOGNISED STAGE — THE OPPOSITE OF `FulfilmentStateMachine`, DELIBERATELY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `FulfilmentStateMachine::stateOf()` leaves a `delivered_status` outside 0..8 as movable as it is
 * today, because SHIPPED CODE writes the literal `'-'` into that column and stranding such a row
 * would be a new defect in place of a fix. This dimension has no such history: the table is new,
 * {@see \App\Services\OrderFulfilment} is its only writer, and that writer refuses anything outside
 * the vocabulary below. A row holding something else was therefore written by hand, and guessing
 * which stage a human meant is how a workflow invents a state nobody declared. So it is refused by
 * name, and recovery is deleting the row — the same manual action that produced it.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS CLASS DOES NOT DO
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * It is a PREDICATE. It touches no database, no session and no translator: it is asked, and the
 * caller decides. In particular it answers nothing about **who** may act — that is
 * {@see OrderStateChangeAuthorization} on the API side and `OrderPolicy::updateStatus` on the web
 * side — and nothing about **whose order it is**, which is the policy's `sameStore()` limb. `Order`
 * is not in `config/tenancy.php`'s `scoped_models`, so no global scope supplies that predicate and
 * this class must never be read as one.
 */
final class FulfilmentStage
{
    /** No stage has been recorded. The absence of a row, and the default for every order. */
    public const NOT_STARTED = 'not_started';

    /** The items have been collected from the shelves against the picking list. */
    public const PICKED = 'picked';

    /** The parcel is packed and ready for the courier to collect. */
    public const PACKED = 'packed';

    /**
     * The whole sequence, in order. Position in this array IS the ordering.
     *
     * @var list<string>
     */
    public const SEQUENCE = [self::NOT_STARTED, self::PICKED, self::PACKED];

    /**
     * The two stages this workflow RECORDS — i.e. the ones that put a row in the table.
     *
     * Declared separately from {@see self::SEQUENCE} because `not_started` is an absence rather than
     * a stage, and a caller asking "what has this merchant recorded" must not be handed it.
     *
     * @var list<string>
     */
    public const RECORDED = [self::PICKED, self::PACKED];

    /**
     * The English phrase each stage is translated under.
     *
     * Kept apart from the keys for the reason `OrderStatusContract::PHRASES` gives: the key is a
     * contract and must never move, while the phrase is copy and may be reworded. Both phrases are
     * entries in `resources/lang/en.json` and `ar.json`, added by this change — and the KEYS are
     * NOT derived from those files, which is the owner's standing instruction after
     * `GuardsPlanActivation` derived a replay guard's lookup set by globbing `resources/lang/` and
     * removing 32 entries silently narrowed it.
     *
     * @var array<string, string>
     */
    private const PHRASES = [
        self::NOT_STARTED => 'Not started',
        self::PICKED => 'Picked',
        self::PACKED => 'Packed',
    ];

    /** The target is not one of the three. A translated key. */
    public const MESSAGE_UNKNOWN_STAGE = 'That fulfilment stage is not recognised.';

    /** More than one step, in either direction. A translated key. */
    public const MESSAGE_NOT_ADJACENT = 'Record each fulfilment stage in turn: an order is picked before it is packed.';

    /** The order is already there, so nothing would change. A translated key. */
    public const MESSAGE_ALREADY_AT_STAGE = 'This order is already at that fulfilment stage.';

    /** The order is delivered, cancelled or returned. A translated key. */
    public const MESSAGE_ORDER_SETTLED = 'This order is closed, so its fulfilment stage cannot be changed.';

    /**
     * The stage a stored value names: one of {@see self::SEQUENCE}, or `null` when it names none.
     *
     * An absent, empty or whitespace value reads as {@see self::NOT_STARTED}, because that is what
     * "no row" means and a merchant who has recorded nothing is at the start. Everything else is
     * compared STRICTLY — `'Picked'`, `'picked '` and `5` are all `null`, not coerced — for
     * {@see \App\Services\OrderFulfilment}'s own reason: the writer accepts only the three literals,
     * so a value that is not one of them was not written by this product.
     *
     * @param  mixed  $raw
     */
    public static function stageOf($raw): ?string
    {
        if ($raw === null) {
            return self::NOT_STARTED;
        }

        if (! is_string($raw)) {
            return null;
        }

        if (trim($raw) === '') {
            return self::NOT_STARTED;
        }

        return in_array($raw, self::SEQUENCE, true) ? $raw : null;
    }

    /** Whether a value is exactly one of the three stages. */
    public static function isStage($raw): bool
    {
        return is_string($raw) && in_array($raw, self::SEQUENCE, true);
    }

    /** The stage's position in {@see self::SEQUENCE}, or `null` for a value that is not one. */
    public static function positionOf($raw): ?int
    {
        $index = is_string($raw) ? array_search($raw, self::SEQUENCE, true) : false;

        return $index === false ? null : (int) $index;
    }

    /**
     * Why this stage change is refused, or `null` when it is permitted.
     *
     * THE ORDER OF THE CHECKS IS PART OF THE CONTRACT, because each refusal must be reachable for a
     * test to key on its reason (CLAUDE.md: *a refusal asserted without its reason* is satisfied by
     * a crash, by an earlier rule, or by a gate that refuses everything):
     *
     *   1. the target is one of the three            -> MESSAGE_UNKNOWN_STAGE
     *   2. the stored stage is one of the three      -> MESSAGE_UNKNOWN_STAGE  (default-deny)
     *   3. the ORDER is not settled                  -> MESSAGE_ORDER_SETTLED
     *   4. the move is a move                        -> MESSAGE_ALREADY_AT_STAGE
     *   5. the move is one step                      -> MESSAGE_NOT_ADJACENT
     *
     * The vocabulary checks come first because a value this machine cannot read makes every later
     * question meaningless; the ORDER's own state comes before the shape of the move because it is
     * a fact about the order rather than about what the caller asked for.
     *
     * @param  mixed  $from                 the stage as stored, exactly as read
     * @param  mixed  $to                   the stage the caller asked for, exactly as supplied
     * @param  mixed  $rawDeliveredStatus   `orders.delivered_status`, RAW and never `(int)` cast —
     *                                      see {@see FulfilmentStateMachine::stateOf()} for why the
     *                                      cast changes what a `'-'` row may do
     * @return string|null                  the sentence to show, through `__()`, or null
     */
    public static function refusalFor($from, $to, $rawDeliveredStatus): ?string
    {
        if (! self::isStage($to) || ! self::isStage($from)) {
            return (string) __(self::MESSAGE_UNKNOWN_STAGE);
        }

        $state = FulfilmentStateMachine::stateOf($rawDeliveredStatus);

        if ($state !== null && in_array($state, FulfilmentStateMachine::FORWARD_ONLY, true)) {
            return (string) __(self::MESSAGE_ORDER_SETTLED);
        }

        if ($from === $to) {
            return (string) __(self::MESSAGE_ALREADY_AT_STAGE);
        }

        if (abs(self::positionOf($to) - self::positionOf($from)) !== 1) {
            return (string) __(self::MESSAGE_NOT_ADJACENT);
        }

        return null;
    }

    /** Whether the change is allowed. The inverse of a refusal. */
    public static function permits($from, $to, $rawDeliveredStatus): bool
    {
        return self::refusalFor($from, $to, $rawDeliveredStatus) === null;
    }

    /**
     * THE STAGES A SCREEN MAY OFFER out of this one, in {@see self::SEQUENCE} order.
     *
     * Derived from {@see self::refusalFor()} rather than listed, so the screen cannot drift past the
     * door. That drift is not hypothetical on this very screen: `P4-F033` found the order detail
     * page drawing five hand-written lists of `delivered_status` integers, four of whose controls
     * could only ever answer with a refusal.
     *
     * @return list<string>
     */
    public static function targetsFrom($from, $rawDeliveredStatus): array
    {
        $targets = [];

        foreach (self::SEQUENCE as $candidate) {
            if (self::refusalFor($from, $candidate, $rawDeliveredStatus) === null) {
                $targets[] = $candidate;
            }
        }

        return $targets;
    }

    /** The untranslated English phrase for a stage, or `''` for a value that is not one. */
    public static function phraseOf($raw): string
    {
        return is_string($raw) ? (self::PHRASES[$raw] ?? '') : '';
    }

    /**
     * The display label for a stage, in the given locale or the application's.
     *
     * Resolved with `trans(..., $locale)` rather than by switching the application locale, for
     * {@see \App\Support\Api\OrderStatusContract::label()}'s reason: this runs inside response
     * builders, and `App::setLocale()` there leaks into every field assembled afterwards.
     */
    public static function label($raw, ?string $locale = null): string
    {
        $phrase = self::phraseOf($raw);

        if ($phrase === '') {
            return (string) trans('That fulfilment stage is not recognised.', [], $locale ?: app()->getLocale());
        }

        $translated = trans($phrase, [], $locale ?: app()->getLocale());

        return is_string($translated) ? $translated : $phrase;
    }
}
