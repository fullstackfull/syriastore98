<?php

namespace App\Support\Orders;

/**
 * `ORD-009` — THE ORDERS THAT NEED A HUMAN, AND THE REASON EACH ONE DOES.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-C:
 *
 *     ORD-009  مركز «يحتاج متابعة».            a "needs follow-up" centre
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT EXISTED BEFORE THIS, MEASURED
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderController::orderAttentionCounts()` puts THREE BADGE COUNTS at the top of the order list —
 * pending, returns requested, and `payment_status = 'Unpaid'`. Counts, on the list screen, with no
 * reason attached to any row and nothing that gathers them. Two other things in the tree carry the
 * phrase and are not this: `StoreFinanceController`'s `needs_follow_up` key is a count of
 * unreconciled COD captures, and `recovery_queue` is abandoned-basket marketing (Phase 05).
 *
 * So there was no screen a merchant could open to see *which* orders are waiting on them and
 * *why*. That is what this builds.
 *
 * -------------------------------------------------------------------------------------------------
 * THE HARD PART IS NOT THE SCREEN. IT IS REFUSING TO INVENT THE RULES.
 * -------------------------------------------------------------------------------------------------
 *
 * "Needs follow-up" invites two kinds of fabrication, and this class is built to commit neither.
 *
 * **(1) AN AGE THRESHOLD IS A BUSINESS RULE AND NOBODY APPROVED ONE.** "Pending for more than
 * three days" is the obvious implementation and it is an invented number — a merchant selling
 * made-to-order furniture and one selling sandwiches do not share it. `CLAUDE.md` §2 puts
 * *"material changes to prices/payments/stock/business rules"* in the escalate set. So **no reason
 * below has a threshold.** Every row carries its AGE, the list is oldest first, and the screen says
 * in words that no age filter is applied. The merchant reads the age and decides.
 *
 * **(2) THE PAYMENT COLUMN IS FREE TEXT AND NORMALISING IT IS AN OWNER DECISION.** Measured across
 * `app/`: `payment_status` is written as `success`, `succeeded`, `Succeeded`, `paid`, `Paid`,
 * `Unpaid`, `unpaid`, `pending`, `Pending`, `Approved`, `cancelled` — at least eleven spellings of
 * four or five ideas. `OrderStateDimensions::forStatus()` returns that column **VERBATIM** and its
 * own comment says why: *"normalising a free-text payment column is an owner decision, not a
 * projection."* A follow-up reason of "awaiting payment" keyed on `payment_status = 'Unpaid'` would
 * therefore be a new normalisation written in a screen — and it would MISS `unpaid`, which is a
 * spelling the tree really writes, while reporting confidently that nothing is awaiting payment.
 *
 * **So "awaiting payment" IS NOT A REASON HERE**, and the existing `ssAttentionUnpaid` badge is
 * left exactly as it is rather than being extended. What replaces it is `PAYMENT_CONTRADICTS`
 * below, which needs no vocabulary at all.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE REASONS, EACH A KNOWABLE FACT ABOUT THE ROW
 * -------------------------------------------------------------------------------------------------
 *
 * Each is decided from `orders.delivered_status` and `orders.return_status` — two columns with a
 * declared integer vocabulary (`create_orders_table`'s own comments) — and never from free text.
 *
 *   `RETURN_REQUESTED`     `return_status = 1`. The migration's comment is
 *                          `0 => none, 1 => request, 2 => approve, 3 => cancel`, so 1 is a request
 *                          with no decision recorded. A customer is waiting for an answer.
 *   `AWAITING_CONFIRMATION` `delivered_status = 0` (Pending) and the order is not closed. Nothing
 *                          has been confirmed, picked, shipped or cancelled.
 *   `PARTIALLY_PAID`       `delivered_status = 7`. The SCHEMA says the payment is incomplete — this
 *                          is `ORD-003`'s conflation (one column holding a fulfilment state, a
 *                          payment state and an order type), and the value itself is the fact. No
 *                          reading of `payment_status` is involved.
 *   `PAYMENT_CONTRADICTS`  `delivered_status = 7` AND `payment_status` is case-insensitively
 *                          `paid`. The two columns disagree about the same order.
 *                          `OrderStateDimensions` ALREADY computes this as
 *                          `payment_contradicts_status` — so it is read from there rather than
 *                          re-derived, and the only string comparison involved is the one that
 *                          class already owns. A merchant must look at this: one of the two is
 *                          wrong and money is on the other side of it.
 *   `STATE_UNREADABLE`     `delivered_status` holds a value `FulfilmentStateMachine::stateOf()`
 *                          cannot name — the literal `-` that `Api\ApiController` writes, or
 *                          anything outside the nine. Every state machine in the application
 *                          deliberately PERMITS such a row rather than stranding it, which means
 *                          no automatic workflow will ever move it. It needs a human by
 *                          construction, and nothing in the product said so.
 *
 * `STATE_UNREADABLE` is the one a merchant could not have found by any other means, and it is the
 * reason this class reads the raw column through `stateOf()` instead of `(int)`-casting.
 *
 * -------------------------------------------------------------------------------------------------
 * A CLOSED ORDER IS NOT FOLLOW-UP, WITH ONE EXCEPTION
 * -------------------------------------------------------------------------------------------------
 *
 * Cancelled (2) and returned (3) are `FulfilmentStateMachine::TERMINAL` — over, so nothing is
 * waiting. Delivered (1) is likewise not awaiting confirmation. **The exception is
 * `RETURN_REQUESTED`**, which is asked of `return_status` and is independent of the fulfilment
 * column: a DELIVERED order with a return request is precisely the normal case, and excluding
 * delivered orders wholesale would have hidden every return request in the shop. That inversion is
 * asserted in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS CLASS PERFORMS NO QUERY AND MAKES NO TENANCY DECISION
 * -------------------------------------------------------------------------------------------------
 *
 * It answers *"why does THIS ROW need follow-up"* for a row the caller already read. The
 * store predicate belongs to the caller, derived from the authenticated principal —
 * `Order` is in neither `config/tenancy.php`'s `scoped_models` nor under any global scope, so a
 * reader that relied on a scope here would be unprotected for every principal.
 */
final class OrderFollowUp
{
    public const RETURN_REQUESTED = 'return_requested';
    public const AWAITING_CONFIRMATION = 'awaiting_confirmation';
    public const PARTIALLY_PAID = 'partially_paid';
    public const PAYMENT_CONTRADICTS = 'payment_contradicts';
    public const STATE_UNREADABLE = 'state_unreadable';

    /**
     * Confirmed, and nobody has started preparing it.
     *
     * Added 2026-12-05. Before `ORD-008` created `order_fulfilment_stages` on 2026-11-29 this
     * could not be known: {@see OrderStateDimensions} reported the fulfilment dimension as having
     * no representation in the schema, so a confirmed order was invisible to this screen however
     * long it sat.
     */
    public const AWAITING_PREPARATION = 'awaiting_preparation';

    /**
     * The complete vocabulary, MOST URGENT FIRST.
     *
     * The order is the screen's grouping order and is a judgement about who is waiting: a customer
     * waiting for an answer about their money outranks a merchant's own backlog, and a row whose
     * state no workflow can read outranks both because nothing else will ever touch it.
     *
     * @var list<string>
     */
    public const REASONS = [
        self::STATE_UNREADABLE,
        self::PAYMENT_CONTRADICTS,
        self::RETURN_REQUESTED,
        self::PARTIALLY_PAID,
        self::AWAITING_CONFIRMATION,

        /* LAST, and the judgement is explicit: an unconfirmed order has not been acknowledged to
           the customer at all, while a confirmed one is already promised and merely queued. Both
           are the merchant's own backlog, and the unacknowledged one outranks the queued one. */
        self::AWAITING_PREPARATION,
    ];

    /** `create_orders_table`: `0 => none, 1 => request, 2 => approve, 3 => cancel`. */
    public const RETURN_REQUEST_PENDING = 1;

    /**
     * EVERY REASON THIS ROW NEEDS FOLLOW-UP, in {@see REASONS} order. Empty when it needs none.
     *
     * A row can carry more than one — a partially-paid order whose payment column says `paid` is
     * both `PARTIALLY_PAID` and `PAYMENT_CONTRADICTS` — and the screen shows all of them, because
     * collapsing to the first would hide the contradiction behind the ordinary case.
     *
     * @param  object  $order  anything carrying `delivered_status`, `payment_status`, `return_status`
     *                         and OPTIONALLY `fulfilment_stage`, which only the follow-up
     *                         controller attaches -- see `AWAITING_PREPARATION` below
     * @return list<string>
     */
    public static function reasonsFor(object $order): array
    {
        $raw = $order->delivered_status ?? null;
        $state = FulfilmentStateMachine::stateOf($raw);

        $reasons = [];

        /*
         * ASKED OF `return_status` ALONE AND BEFORE THE CLOSED TEST, deliberately. A return is
         * requested on an order that has been DELIVERED, which is the normal case, so gating this
         * on the fulfilment column would hide every return request in the shop. A request on a
         * CANCELLED order is still a request somebody must answer.
         */
        if ((int) ($order->return_status ?? 0) === self::RETURN_REQUEST_PENDING) {
            $reasons[] = self::RETURN_REQUESTED;
        }

        /*
         * AN UNREADABLE STATE. `stateOf()` answers null for the literal `-` that
         * `Api\ApiController` writes and for anything outside the nine declared values. Every
         * state machine here PERMITS such a row rather than stranding it, so no automatic
         * workflow will move it: it needs a human by construction.
         *
         * A FRESH ORDER IS NOT THIS, AND THE REASON IS WORTH READING BEFORE ADDING A GUARD HERE.
         * A draft of this method also tested `$raw !== null && trim((string) $raw) !== ''`, out of
         * a worry that a brand-new row would fill the screen under a frightening heading. The
         * worry is unfounded and the guard was wrong: `stateOf(null)` returns PENDING by its own
         * first line, and `orders.delivered_status` is declared `->default(0)`, so an unset status
         * is Pending and lands in `AWAITING_CONFIRMATION` below. What the guard actually excluded
         * was an EMPTY STRING — which no default produces, which only an explicit writer can
         * store, and which `stateOf()` cannot read either. That is the same hazard as `-`, so it
         * belongs here rather than in a silent exemption.
         */
        if ($state === null) {
            $reasons[] = self::STATE_UNREADABLE;
        }

        /*
         * A CLOSED ORDER NEEDS NOTHING, AND THERE IS NO `if (! $closed)` HERE ON PURPOSE.
         *
         * A draft had one, wrapping the two branches below. The mutation harness showed it was
         * INERT: `FulfilmentStateMachine::TERMINAL` is `[2, 3]`, and the only states these
         * branches match are `0` and `7` — disjoint sets — so deleting the guard changed no
         * answer for any input, and `test_a_closed_order_needs_nothing()` passed with it gone.
         *
         * Inert code with a confident comment beside it is worse than no code: the next reader
         * trusts it to be doing something. So it was removed rather than kept as "defence", which
         * is the OPPOSITE of the decision taken for the controller's `orWhereNull` clause — that
         * one is also unreachable today but guards a REAL hole (SQL `NOT IN` is UNKNOWN for a NULL
         * operand) that opens the moment the column becomes nullable. The difference is whether
         * there is a mechanism the guard would catch, not whether it currently fires.
         *
         * WHAT PROTECTS THE INVARIANT INSTEAD is that each branch names its own state, plus
         * `test_a_closed_order_needs_nothing()`, which asserts the behaviour over every terminal
         * value. **A NEW REASON MUST ASK ABOUT CLOSURE ITSELF** if its predicate could match a
         * cancelled or returned order — the structure here no longer does it for you.
         */
        if ($state === FulfilmentStateMachine::PENDING) {
            $reasons[] = self::AWAITING_CONFIRMATION;
        }

        /*
         * CONFIRMED AND NOT YET PICKED. Read through `OrderStateDimensions` for the same reason
         * the contradiction below is: that class owns the four dimensions, and a second reading
         * of the stage here would be a second place for the vocabulary to drift.
         *
         * FAIL CLOSED. The projection answers `UNKNOWN` when the caller attached no stage — which
         * every caller outside the follow-up controller does, and which is also what happens in an
         * environment where the `ORD-008` migration has not run. `UNKNOWN` is not `not_started`,
         * so nothing fires and no screen fills with every confirmed order in the shop.
         *
         * CLOSURE: the predicate names ONE non-terminal state, so a cancelled, returned or
         * delivered order cannot match it. That is the invariant the docblock above demands of a
         * new reason, satisfied by construction rather than by a second check.
         */
        if ($state === FulfilmentStateMachine::STATE_CONFIRMED) {
            $fulfilment = OrderStateDimensions::forStatus(
                $raw,
                $order->payment_status ?? null,
                $order->fulfilment_stage ?? null
            )[OrderStateDimensions::FULFILMENT] ?? null;

            if ($fulfilment === FulfilmentStage::NOT_STARTED) {
                $reasons[] = self::AWAITING_PREPARATION;
            }
        }

        if ($state === FulfilmentStateMachine::STATE_PARTIALLY_PAID) {
            $reasons[] = self::PARTIALLY_PAID;

            /*
             * READ FROM `OrderStateDimensions`, not re-derived. That class already owns the one
             * case-insensitive comparison against the payment column that this project permits,
             * and a second copy of it here would be a second normalisation of a free-text column —
             * which its own docblock calls an owner decision.
             */
            $projection = OrderStateDimensions::forStatus($raw, $order->payment_status ?? null);

            if (! empty($projection['payment_contradicts_status'])) {
                $reasons[] = self::PAYMENT_CONTRADICTS;
            }
        }

        /* Returned in the declared urgency order, so the screen's grouping and this answer cannot
           disagree about which reason comes first. */
        return array_values(array_intersect(self::REASONS, $reasons));
    }

    /** Does this row need follow-up at all? */
    public static function needsFollowUp(object $order): bool
    {
        return self::reasonsFor($order) !== [];
    }

    /**
     * The merchant-facing heading for a reason.
     *
     * `__()` here so the five headings have one wording wherever they are printed and the Arabic
     * keys are in one place.
     */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::RETURN_REQUESTED => __('A return is waiting for your decision'),
            self::AWAITING_CONFIRMATION => __('Not confirmed yet'),
            self::PARTIALLY_PAID => __('Part of the payment is still outstanding'),
            self::PAYMENT_CONTRADICTS => __('The order and the payment disagree'),
            self::STATE_UNREADABLE => __('The order status cannot be read'),
            self::AWAITING_PREPARATION => __('Waiting to be prepared'),
            default => $reason,
        };
    }

    /**
     * What a merchant should DO about it, in one sentence.
     *
     * A reason with no action is a worry, not a task — the screen's whole purpose is that each row
     * can be acted on, so each heading carries the next step.
     */
    public static function guidance(string $reason): string
    {
        return match ($reason) {
            self::RETURN_REQUESTED => __('Open the order and approve or decline the return.'),
            self::AWAITING_CONFIRMATION => __('Open the order and confirm it, or cancel it if it is not going ahead.'),
            self::PARTIALLY_PAID => __('Collect the rest of the payment, then record it on the order.'),
            self::PAYMENT_CONTRADICTS => __('The order status says part of the payment is outstanding while the payment record says it is paid. Check which is right before you ship or refund anything.'),
            self::STATE_UNREADABLE => __('This order holds a status the system does not recognise, so no automatic step will move it. Set its status by hand.'),
            self::AWAITING_PREPARATION => __('This order is confirmed and nobody has started picking it. Pick the goods, then record the stage on the order.'),
            default => '',
        };
    }
}
