<?php

namespace App\Support\Orders;

/**
 * THE FULFILMENT STATE MACHINE, DEFINED ONCE. GAP-135 / `P04-P4-03`.
 *
 * =================================================================================================
 * WHAT WAS WRONG
 * =================================================================================================
 *
 * `Order::order_status_change()` is the writer five doors share -- the merchant web screen and the
 * order board, the storefront customer's own order (`Api\ApiController::order_status_change`),
 * `OrderReplacement::cancelAndReplace()`, the vendored `LotteryPrizes` order screen, and the
 * `PartialPayments` / `PreOrder` module arms inside the method itself. It carried exactly TWO
 * transition rules, each about one arm:
 *
 *     cancel  refused when `delivered_status != 0`
 *     return  refused when `delivered_status == 0`
 *
 * The other four arms -- `confirmed`, `pickedup`, `shipped`, `delivered` -- asked nothing at all
 * about where the order already was. They assigned the integer and saved. So the two states that
 * have to be terminal were not, and the consequences are money, not cosmetics:
 *
 *   - CANCELLED (2) -> DELIVERED (1).  `Order::product_return()` refuses unless
 *     `delivered_status == 1`, and it REDUCES `final_price`; the storefront refund request is
 *     gated on delivery the same way. So a cancelled order -- one whose merchant entitlement
 *     `OrderEntitlementReversal` has already walked back -- could be marched back into the return
 *     and refund workflow. This is the leg P4-F036 names from the shopper's end.
 *   - RETURN (3) -> DELIVERED (1).  A second pass at the return workflow on the same goods.
 *   - CANCELLED (2) -> RETURN (3).  Straight into the return workflow, skipping delivery
 *     altogether, because the only rule on that arm was "not from Pending".
 *   - DELIVERED (1) -> CONFIRMED / PICKED UP / SHIPPED.  Delivery un-happens while
 *     `delivery_date` stays stamped.
 *
 * =================================================================================================
 * WHAT THIS DELIBERATELY DOES **NOT** DO, AND WHY
 * =================================================================================================
 *
 * It is NOT a full workflow restriction. Backwards moves AMONG the in-flight states -- Shipped
 * back to Confirmed, say -- stay permitted, because a merchant correcting a mis-click is a
 * business-rule question and CLAUDE.md §2 puts a material business-rule change in the
 * escalate-to-owner set. Only the transitions that RE-OPEN A SETTLED ORDER are refused, which is
 * a defect fix. A narrower matrix is a one-line edit to {@see self::PERMITTED} when an owner asks
 * for one.
 *
 * It also does not touch the statuses this machine does not govern. `pre_order` and the
 * `PartialPayments` vocabulary are handled by module arms further down the writer, and
 * {@see self::governs()} answers false for every word outside the six literals the writer's own
 * branch chain matches -- so an unrecognised value still falls through to the writer's "that order
 * status is not recognised" arm exactly as before (F81, `OrderStatusUnknownValueTest`).
 *
 * =================================================================================================
 * THE TWO ESTABLISHED MESSAGES ARE REPRODUCED BYTE FOR BYTE
 * =================================================================================================
 *
 * The cancel and return rules move here so there is ONE definition, not two that can drift -- but
 * they answer with the exact strings the writer has always answered with, both of which are keys
 * in `resources/lang/en.json` and `ar.json`. A new string on those two paths would have gone out
 * untranslated to every Arabic merchant and shopper, and would have broken any client matching on
 * the text.
 *
 * =================================================================================================
 * THE COLUMN DOES NOT ONLY HOLD 0..8, AND THE RULES PRESERVE THAT
 * =================================================================================================
 *
 * `orders.delivered_status` is written as the literal `'-'` by one shipped handler
 * (`Api\ApiController::ordersave()`), and `OrderDataTable:334` already branches on `null` and `''`, so
 * rows outside the vocabulary exist. {@see self::stateOf()} therefore answers `null` for a value
 * that is not one of the nine, and an unrecognised state is NOT GOVERNED for the four progression
 * arms -- it stays as movable as it is today, because making such a row unmovable would be a new
 * defect rather than a fix.
 *
 * The cancel and return rules keep the writer's LOOSE comparisons (`== 0`, `!= 0`) rather than
 * casting, because `(int) '-'` is `0` while `'-' == 0` is false under PHP 8: casting would have
 * silently made a `'-'` order cancellable, which it is not today.
 */
final class FulfilmentStateMachine
{
    /** The six status words `Order::order_status_change()`'s own branch chain matches. */
    public const CANCEL = 'cancel';
    public const CONFIRMED = 'confirmed';
    public const PICKED_UP = 'pickedup';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const RETURNED = 'return';

    /**
     * `delivered_status` integers. Named here rather than imported from `HomeController` so that a
     * model-layer rule does not depend on a controller, and kept identical to it and to
     * `App\Support\Api\OrderStatusContract::allKeys()` -- a unit test pins all three together.
     */
    public const PENDING = 0;
    public const STATE_DELIVERED = 1;
    public const STATE_CANCELLED = 2;
    public const STATE_RETURN = 3;
    public const STATE_CONFIRMED = 4;
    public const STATE_PICKED_UP = 5;
    public const STATE_SHIPPED = 6;
    public const STATE_PARTIALLY_PAID = 7;
    public const STATE_PRE_ORDER = 8;

    /**
     * Settled states. Nothing leaves them through the shared writer.
     *
     * A RETURN is settled for the purposes of THIS writer only: `return_status` still moves 1 -> 2
     * (approved) or 1 -> 3 (rejected) through `OrderController::order_return_request()`, which
     * does not come through here and is not affected.
     */
    public const TERMINAL = [self::STATE_CANCELLED, self::STATE_RETURN];

    /**
     * STATES NOTHING GOES BACK FROM. OWNER DECISION H2, option A, 2026-11-25.
     *
     * Each of these three already PUBLISHES that rule in this file and could not ENFORCE it, which
     * is the gap H2 closes. `TERMINAL`'s docblock says "Nothing leaves them through the shared
     * writer" and `PERMITTED` carries no row for either, so `matrix()[2]` is `[]`. The
     * `PERMITTED[STATE_DELIVERED]` row's comment says "forward into the return workflow, or
     * re-stamped. **Never backwards**".
     *
     * WHY THE RULE NEEDED A HOME AT ALL, measured through both live doors before it existed: the
     * two handlers that assign `orders.delivered_status` themselves take an INTEGER off the wire and
     * map it onto one of the six governed words. Three of the nine values the column holds map to no
     * word -- `0` Pending, `7` Partially Paid, `8` Pre Order -- so `refusalFor()` was asked nothing
     * and answered null, and `PERMITTED[PENDING]` then admits five of the six words. The result was
     * that every refusal was one extra request away from irrelevant:
     *
     *   `2 (CANCELLED) -> 0 -> 1 (DELIVERED)`  answered 200 then 200, reaching the state
     *                                          `Order::product_return()` gates on before it REDUCES
     *                                          `final_price`;
     *   `1 (DELIVERED) -> 0 -> 2 (CANCELLED)`  reached a cancel that RESTORES STOCK for goods the
     *                                          courier had already delivered;
     *   `1 -> 7|8 -> 4|5|6`                    un-did a delivery through an ungoverned waypoint.
     *
     * AND THE SHARED WRITER INHERITS THIS TOO, which "no door was edited" obscures. The two integer
     * doors compose `refusalForLeaving() ?? refusalFor()`, but `Order::refuseIllegalTransition()`
     * calls `refusalFor()` ALONE, from the top of `Order::order_status_change()` -- the writer five
     * surfaces share -- with the status word taken straight off the request. So for a from-state in
     * this set: (a) an unrecognised word now answers `MESSAGE_NOT_PERMITTED` where F81's "That order
     * status is not recognised." used to, and no test sees it because every fixture in
     * `OrderStatusUnknownValueTest` sits at Pending; and (b) the `partial_paid` and `pre_order`
     * module arms below that refusal become unreachable out of DELIVERED, CANCELLED and RETURN --
     * which is probably correct, since it closes `2 -> 7 -> 1` at the writer itself, but no WorkDo
     * module loads in any test run, so it is structurally invisible to the suite and belongs in
     * writing rather than in a later surprise.
     *
     * THE SET IS EXPLICIT AND PER-STATE ON PURPOSE, because the obvious generalisation is wrong and
     * was tried: a draft refused EVERY untranslatable target from EVERY state, which also refused 7
     * and 8 out of a PENDING row -- values `P2-07-12` deliberately widened the admin endpoint to
     * accept, with `ApiOrderFilterStatusCoverageTest` existing for them. "No `PERMITTED` row holds a
     * word targeting Pending" is equally true of 7 and 8, so that argument never singled Pending
     * out. It was withdrawn. What distinguishes these three states is not that nothing TARGETS them;
     * it is that each one has a published rule saying nothing LEAVES them except forward.
     *
     * THE DEFECT *CLASS* IS NOT CLOSED, AND THE PARAGRAPHS ABOVE WOULD READ AS IF IT WERE. An
     * independent review of this change measured the rest, so it is written here rather than
     * discovered later. "Every refusal was one extra request away from irrelevant" is equally true
     * of the five IN-FLIGHT states, which are NOT in this set:
     *
     *   `6 (SHIPPED) -> 0 -> 2 (CANCELLED)` LANDS. Hop 1 is permitted -- 6 is not forward-only and
     *   `cancel` is not the word asked about -- and hop 2 is permitted because `PERMITTED[PENDING]`
     *   holds `cancel`. So a cancel is reachable out of every in-flight state, restoring stock for
     *   goods IN TRANSIT and reversing the merchant's wallet entitlement, while the one-step
     *   `6 -> 2` is refused by `MESSAGE_CANCEL_REFUSED`. On the courier webhook that principal is a
     *   THIRD PARTY: whoever holds the merchant's `deliverysyria_secret`.
     *
     * IT IS OUTSIDE H2's SCOPE -- the owner's decision is about a DELIVERED order -- so it is not
     * open by oversight; and widening this set to 4..8 is NOT the fix, because that would refuse 7
     * and 8 out of in-flight rows, a bigger compatibility change than the one H2 authorised. The
     * shape of a fix is to make PENDING a target the two integer doors may not write, which is a
     * contract change on both and therefore an owner question. Recorded as one rather than taken.
     * This constant closes three states; the register names the five it does not.
     *
     * WHAT IS DELIBERATELY STILL PERMITTED, so the owner's "preserve legitimate return and refund
     * workflows" is enforced rather than asserted: `DELIVERED -> returned` and `DELIVERED ->
     * delivered` are both in `PERMITTED[STATE_DELIVERED]` and both still pass, because they are
     * GOVERNED words and this invariant only speaks about untranslatable ones. `return_status`
     * 1 -> 2/3 does not come through this machine at all. Idempotency is untouched: both doors
     * short-circuit an unchanged status BEFORE consulting the machine, so a courier's retry still
     * answers 200. And an unrecognised `delivered_status` -- the literal `'-'` one shipped handler
     * writes -- is still as movable as it was, because `stateOf()` answers null for it and null is
     * in no set.
     *
     * @var list<int>
     */
    public const FORWARD_ONLY = [self::STATE_DELIVERED, self::STATE_CANCELLED, self::STATE_RETURN];

    /**
     * STATES NOTHING MAY BE MOVED *INTO*. OWNER DECISION `H4`, 2026-12-02.
     *
     *     "Refuse invalid status targets and preserve backward-compatible legitimate integrations.
     *      Verify state-transition integrity and independent financial/security review."
     *
     * ONE STATE, AND IT IS THE WAYPOINT `FORWARD_ONLY`'s DOCBLOCK NAMES AS STILL OPEN. That
     * paragraph records the measurement verbatim: *"`6 (SHIPPED) -> 0 -> 2 (CANCELLED)` LANDS. Hop
     * 1 is permitted -- 6 is not forward-only and `cancel` is not the word asked about -- and hop 2
     * is permitted because `PERMITTED[PENDING]` holds `cancel`. So a cancel is reachable out of
     * every in-flight state, restoring stock for goods IN TRANSIT and reversing the merchant's
     * wallet entitlement, while the one-step `6 -> 2` is refused by `MESSAGE_CANCEL_REFUSED`."*
     *
     * WHY `cancel` IS THE WHOLE OF IT, which is what makes one state enough. The established cancel
     * rule is total and reads `$rawFrom != 0`, so `cancel` is permitted out of EXACTLY the Pending
     * state and nowhere else -- and `PERMITTED` carries `cancel` in exactly one row, `PENDING`'s.
     * So the only route from an in-flight row to a cancellation is through Pending, and closing
     * Pending as a TARGET closes it. The five from-states measured are 4, 5, 6, 7 and 8; `1` was
     * already closed by `FORWARD_ONLY` and `2`/`3` by `refusalForLeaving()`.
     *
     * AND THE HARM IS NOT ONLY THE STATUS. Both integer doors run `restoreCancelledOrderStock()`
     * and `OrderEntitlementReversal::reverseOrLog()` in their `case 2` arms, each guarded on the
     * OLD status being Pending -- and the admin door's own comment says *"The guard above means
     * this only ever runs from Pending"*, which the waypoint defeats by making the old status
     * genuinely Pending. On the COURIER WEBHOOK the principal is a THIRD PARTY: whoever holds that
     * merchant's `deliverysyria_secret` could credit stock for goods its own company was carrying.
     *
     * THIS IS NOT `FORWARD_ONLY` WIDENED TO 4..8, AND THAT MATTERS BECAUSE IT WAS THE OBVIOUS
     * SHAPE AND IS WRONG. Adding the in-flight states to `FORWARD_ONLY` would refuse
     * `delivered_status` **7** and **8** out of an in-flight row -- values `P2-07-12` deliberately
     * widened the admin endpoint to accept, with
     * `ApiOrderFilterStatusCoverageTest::test_the_status_write_accepts_every_value_the_column_holds`
     * existing for them. `FORWARD_ONLY`'s own docblock records that over-reach being drafted and
     * withdrawn once already. This set speaks about the TARGET instead, and `0` is the only target
     * in it, so 7 and 8 stay writable from everywhere they were.
     *
     * NOR IS IT A VALIDATOR CHANGE, WHICH WAS THE OTHER CANDIDATE. Both doors advertise `0` in
     * their `in:` rules, and dropping it there would ALSO refuse an ECHO -- the shipped Flutter app
     * fills `delivered_status` with the order's own stored value on a payment-only change
     * (`payment_status_bottom_sheet.dart` -> `order_screen.dart`), so every payment edit on a
     * PENDING order, the commonest row there is, would answer HTTP 422 with an `errors` bag. A
     * validator cannot tell an echo from a transition because it does not know the stored value;
     * that is exactly why `P4-F145` moved the `payment_status` vocabulary out of the rule array.
     * Both doors already drop an echo before they consult this machine, so asking here refuses the
     * transition and leaves the echo alone.
     *
     * WHAT IS DELIBERATELY STILL PERMITTED, so "preserve backward-compatible legitimate
     * integrations" is enforced rather than asserted:
     *
     *   - a PENDING row receiving `0`: an echo, which both doors answer before reaching here, and
     *     which this predicate would admit anyway (`$from === $to`);
     *   - every other target out of every in-flight state -- 4, 5, 6, 7, 8 and `1` are untouched,
     *     so a courier's normal progression and the app's own six write targets all still land;
     *   - an UNRECOGNISED from-state, which stays as movable as it is today. `Api\ApiController`
     *     writes the literal `-` into this column and stranding rows that shipped code creates
     *     would be a new defect in place of a fix -- the same rule `refusalFor()` and
     *     `refusalForLeaving()` already follow. Such a row casts to `0` at both doors, so a push of
     *     `0` to one is an echo there and never reaches this predicate in any case.
     *
     * NO NEW SENTENCE AND NO NEW STATUS CODE. The refusal is `MESSAGE_NOT_PERMITTED`, which `H2`
     * already put on both of these paths, so no client sees a string it has not seen since. The
     * webhook keeps 409 and the admin door keeps HTTP 200 with `success: false`, each matching its
     * own client -- decision `H3`, until a coordinated Flutter release.
     *
     * @var list<int>
     */
    public const UNWRITABLE_TARGETS = [self::PENDING];

    /**
     * from `delivered_status` => the status words permitted out of it.
     *
     * The three in-flight states (4, 5, 6) and the two non-fulfilment values that share this
     * column (7 Partially Paid, 8 Pre Order) carry the same row on purpose: they are all "in
     * progress", and 7 and 8 are a schema problem (one column holding a fulfilment state, a
     * payment state and an order type) that this machine must not pretend to have solved.
     *
     * @var array<int, list<string>>
     */
    private const PERMITTED = [
        self::PENDING => [
            self::CANCEL, self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED,
        ],
        self::STATE_CONFIRMED => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],
        self::STATE_PICKED_UP => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],
        self::STATE_SHIPPED => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],
        self::STATE_PARTIALLY_PAID => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],
        self::STATE_PRE_ORDER => [
            self::CONFIRMED, self::PICKED_UP, self::SHIPPED, self::DELIVERED, self::RETURNED,
        ],

        /* Delivered: forward into the return workflow, or re-stamped. Never backwards. */
        self::STATE_DELIVERED => [self::DELIVERED, self::RETURNED],

        /* Terminal. */
        self::STATE_CANCELLED => [],
        self::STATE_RETURN => [],
    ];

    /** The established refusal for `cancel` from anywhere but Pending. A translated key. */
    public const MESSAGE_CANCEL_REFUSED = 'The order has been delivered. So you cannot cancel the order.';

    /** The established refusal for `return` from Pending. A translated key. */
    public const MESSAGE_RETURN_REFUSED = 'Your order has not been delivered. You can return the order after delivery.';

    /**
     * THE TWO NEW SENTENCES, AND THEY GO THROUGH `__()` WHILE THE TWO ABOVE DO NOT.
     *
     * The established pair are returned as RAW literals, byte for byte, because that is what the
     * writer has always put on the wire -- to the merchant screen, to the order board and to the
     * storefront API that the Flutter app and the web storefront both read. `ar.json` carries the
     * cancel one as a key while nothing on this path translates it, so passing it through `__()`
     * would start answering a shipped path in Arabic where it has always answered in English:
     * an improvement, but a user-visible string change on a client contract, which CLAUDE.md puts
     * in the escalate set. It is left exactly as it was.
     *
     * These two are new, so there is no contract to keep and they are localisable from the start.
     * `__()` answers with the key itself while no catalogue entry exists, so they read as English
     * today and in Arabic the moment somebody adds them to `resources/lang/en.json` and `ar.json`
     * -- which this change does NOT do, because those files are shared and the entries are
     * reported for the owner to word rather than guessed at here.
     */
    public const MESSAGE_SETTLED = 'This order is closed, so its status cannot be changed.';
    public const MESSAGE_NOT_PERMITTED = 'This order cannot be moved to that status.';

    /** Whether this machine has anything to say about a status word. */
    public static function governs($word): bool
    {
        return in_array($word, [
            self::CANCEL, self::CONFIRMED, self::PICKED_UP,
            self::SHIPPED, self::DELIVERED, self::RETURNED,
        ], true);
    }

    /**
     * The state an `orders.delivered_status` value names, or `null` when it names none.
     *
     * `null` reads as Pending, which is what every existing comparison in the codebase already
     * makes it (`$status == 0` in `getDeliveredStatusStringAttribute`, `null != 0` is false in the
     * writer's cancel rule).
     *
     * `''` DOES NOT, and that is measured rather than chosen. Under PHP 8 `'' == 0` is FALSE, so
     * the writer's two rules have always treated an empty `delivered_status` as neither Pending
     * nor any other known state: `cancel` was refused on it (`'' != 0` is true) and `return` was
     * permitted on it. Reading it as Pending here would have refused that return -- a behaviour
     * change dressed as a tidy-up. So `''` answers `null`, unrecognised, exactly like the `'-'`
     * one shipped handler writes (`Api\ApiController::ordersave()`) and anything else outside 0..8.
     */
    public static function stateOf($raw): ?int
    {
        if ($raw === null) {
            return self::PENDING;
        }

        if (is_bool($raw)) {
            return null;
        }

        if (! is_int($raw) && ! (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1)
            && ! is_float($raw)) {
            return null;
        }

        $state = (int) $raw;

        return array_key_exists($state, self::PERMITTED) ? $state : null;
    }

    /**
     * Why this transition is refused, or `null` when it is permitted or not governed.
     *
     * The caller passes the order's RAW `delivered_status` and the RAW status word, both exactly as
     * the writer has them, so that nothing is normalised here that the writer's own branch chain
     * does not normalise.
     *
     * THE TWO ESTABLISHED RULES ARE TOTAL, so `cancel` and `return` never reach the matrix: the
     * `cancel` arm answers for every state from its own comparison, and `return` answers for
     * Pending. Their rows in {@see self::PERMITTED} agree with those answers and are documentation
     * of the whole picture rather than a second mechanism -- the unit test drives every pair
     * through `permits()`, so the two cannot disagree without failing.
     *
     * @return string|null the sentence to show, or null when the transition is permitted or the
     *                     word is not governed. The two ESTABLISHED sentences come back as raw
     *                     literals, byte for byte, because that is what the writer has always put
     *                     on the wire; the two NEW ones come back through `__()`. See the message
     *                     constants for why the pair are treated differently.
     */
    public static function refusalFor($rawFrom, $word): ?string
    {
        if (! self::governs($word)) {
            /*
             * A WORD THIS MACHINE DOES NOT GOVERN IS NOT THEREFORE PERMITTED. `null` here used to
             * mean "I was not asked about a word I govern", which every caller read as "go ahead" --
             * see `FORWARD_ONLY` for what that cost. Out of a forward-only state it is a refusal;
             * everywhere else the machine genuinely has nothing to say and still says nothing.
             */
            $from = self::stateOf($rawFrom);

            return $from !== null && in_array($from, self::FORWARD_ONLY, true)
                ? (string) __(self::MESSAGE_NOT_PERMITTED)
                : null;
        }

        /*
         * THE TWO ESTABLISHED RULES FIRST, ON THE WRITER'S OWN LOOSE COMPARISONS. See the class
         * docblock: casting would change what a `'-'` row may do.
         */
        if ($word === self::CANCEL) {
            return $rawFrom != 0 ? self::MESSAGE_CANCEL_REFUSED : null;
        }

        if ($word === self::RETURNED && $rawFrom == 0) {
            return self::MESSAGE_RETURN_REFUSED;
        }

        $from = self::stateOf($rawFrom);

        /*
         * AN UNRECOGNISED STATE IS LEFT AS MOVABLE AS IT IS TODAY. Refusing here would strand
         * every row carrying a value outside the vocabulary, and such rows are written by shipped
         * code -- a new defect in place of a fix.
         */
        if ($from === null) {
            return null;
        }

        if (in_array($word, self::PERMITTED[$from], true)) {
            return null;
        }

        return in_array($from, self::TERMINAL, true)
            ? (string) __(self::MESSAGE_SETTLED)
            : (string) __(self::MESSAGE_NOT_PERMITTED);
    }

    /**
     * WHETHER THIS ROW MAY MOVE AT ALL, asked without reference to any target.
     *
     * TWO QUESTIONS, NOT ONE, AND CONFLATING THEM WAS A MEASURED MISTAKE OF MINE. `refusalFor()`
     * answers "is this TARGET permitted out of this state", and answers null for a word it does not
     * govern — correct for its own question, and a hole in any caller that asks only that one. A
     * door whose wire format is an integer must map the integer onto one of the six words, and when
     * its map has no entry it holds `null`, which `refusalFor()` says nothing about.
     *
     * MEASURED ON THE DELIVERY SYRIA WEBHOOK (2026-11-25, found by independent review): `governs()`
     * lists no pending word, so `status = 0` mapped to nothing and fell through from every state,
     * and `PERMITTED[PENDING]` holds FIVE of the six governed words — so `2 (CANCELLED) -> 0 -> 1`
     * answered 200 then 200 and reached the state `Order::product_return()` gates on before it
     * REDUCES `final_price`. This predicate closes that, because 2 is `TERMINAL` and the FIRST hop
     * is refused.
     *
     * IT IS THE MACHINE'S OWN PUBLISHED INVARIANT AND NOTHING WIDER. `TERMINAL`'s docblock says
     * "Nothing leaves them through the shared writer" and `PERMITTED` carries no row for either
     * terminal state, so `matrix()[2]` is `[]`. Applying it is honouring the single definition.
     *
     * WHAT THIS DELIBERATELY DOES **NOT** DO, because a first draft did and it was an over-reach:
     * it does not refuse every target the caller cannot translate. That draft returned
     * `MESSAGE_NOT_PERMITTED` for **27 of 27** untranslated (from-state x target) pairs — measured
     * by the agent that wired it into `Api\DashboardController` — which included `delivered_status`
     * **7 (Partially Paid)** and **8 (Pre Order)** out of a Pending row. `P2-07-12` deliberately
     * widened that endpoint from `in:0,1,2,3,4,5,6` to all nine values, and
     * `ApiOrderFilterStatusCoverageTest::test_the_status_write_accepts_every_value_the_column_holds`
     * exists for it. The draft's justification was "no `PERMITTED` row holds a word targeting
     * Pending, so writing Pending is outside the authorisation" — but that is equally true of 7 and
     * 8, and `P2-07-12` shows the reading is wrong for them. So the argument never singled Pending
     * out, and it is withdrawn. Which targets a door accepts is a DOOR-level decision; what a row
     * may do is this machine's.
     *
     * AN UNRECOGNISED FROM-STATE STAYS AS MOVABLE AS IT IS TODAY, for `refusalFor()`'s own reason:
     * `stateOf()` answers null for the literal `'-'` that `Api\ApiController` writes, and stranding
     * rows that shipped code creates would be a new defect in place of a fix.
     *
     * COMPOSE THE TWO AT EVERY DOOR THAT ASSIGNS `delivered_status` ITSELF:
     *
     *     FulfilmentStateMachine::refusalForLeaving($order->delivered_status)
     *         ?? FulfilmentStateMachine::refusalFor($order->delivered_status, $word)
     *
     * passing the RAW column value to both, never the `(int)` cast.
     *
     * STILL OPEN AND NOT CLOSABLE HERE: a DELIVERED row is not `TERMINAL`, and no word targets
     * Pending, 7 or 8 — so `1 -> 0 -> 2` and `1 -> 7 -> 4` walk delivery backwards in two requests
     * while the one-step moves are refused. The `PERMITTED[STATE_DELIVERED]` row's own comment says
     * "Never backwards", so the INTENT is stated here and the MECHANISM cannot express it: closing it
     * needs either an ordering over the states, which these integers do not carry (2 is cancel, 3 is
     * return, 4 is confirmed), or a word for each non-fulfilment value. Both are business rules.
     * `OWNER-DECISION-PACKAGE.md` H2 carries the question.
     */
    public static function refusalForLeaving($rawFrom): ?string
    {
        $from = self::stateOf($rawFrom);

        return $from !== null && in_array($from, self::TERMINAL, true)
            ? (string) __(self::MESSAGE_SETTLED)
            : null;
    }

    /** Whether the transition is allowed. The inverse of a refusal. */
    public static function permits($rawFrom, $word): bool
    {
        return self::refusalFor($rawFrom, $word) === null;
    }

    /**
     * WHY THIS ROW MAY NOT BE MOVED INTO THIS *TARGET STATE*, or null when it may. `H4`.
     *
     * THE THIRD QUESTION, AND THE TWO THAT EXISTED COULD NOT ASK IT. `refusalFor()` asks about a
     * target WORD and `governs()` lists no `pending` word, so `0` maps to nothing and answers null
     * from every state; `refusalForLeaving()` asks whether the ROW may move at all and says yes for
     * every non-terminal state. Both are right about their own questions, and between them sits the
     * waypoint `UNWRITABLE_TARGETS` documents: a target this machine has no word for and no rule
     * against.
     *
     * ASKED WITH THE RAW VALUES, BOTH OF THEM, for `refusalFor()`'s own reason: `(int) '-'` is `0`
     * while `'-' == 0` is false, so a cast would change which rows this governs. `stateOf()` does
     * the one normalisation the writer does.
     *
     * AN ECHO IS ADMITTED (`$from === $to`). Both doors drop an echo before they reach here -- the
     * webhook by its `$oldStatus === $newStatus` early return, the admin door by
     * `$deliveredStatusChanges` -- so this cannot be observed through either today. It is written
     * anyway, because a THIRD door composing these predicates without its own echo check would
     * otherwise start refusing the shipped app's commonest request, and a predicate that is only
     * safe because of what its callers happen to do first is a trap rather than a rule.
     *
     * COMPOSE ALL THREE AT EVERY DOOR THAT ASSIGNS `delivered_status` ITSELF:
     *
     *     FulfilmentStateMachine::refusalForLeaving($order->delivered_status)
     *         ?? FulfilmentStateMachine::refusalForTargetState($order->delivered_status, $raw)
     *         ?? FulfilmentStateMachine::refusalFor($order->delivered_status, $word)
     *
     * @param  mixed  $rawFrom  the order's `delivered_status`, exactly as stored
     * @param  mixed  $rawTo    the target, exactly as the request supplied it
     */
    public static function refusalForTargetState($rawFrom, $rawTo): ?string
    {
        $to = self::stateOf($rawTo);

        if ($to === null || ! in_array($to, self::UNWRITABLE_TARGETS, true)) {
            return null;
        }

        $from = self::stateOf($rawFrom);

        if ($from === null || $from === $to) {
            return null;
        }

        return (string) __(self::MESSAGE_NOT_PERMITTED);
    }

    /**
     * The whole matrix, for a test that wants to assert it rather than re-derive it.
     *
     * @return array<int, list<string>>
     */
    public static function matrix(): array
    {
        return self::PERMITTED;
    }

    /*
     * ============================================================================================
     * WHICH STATUSES A SHOPPER MAY SET. GAP-135 / `P04-P4-03`, finding `P4-F036`.
     * ============================================================================================
     *
     * EVERYTHING BELOW THIS LINE IS APPENDED RATHER THAN FILED WITH ITS RELATIVES, and that is
     * deliberate: four prose citations elsewhere name lines `:26-32`, `:68` and `:273` of THIS file
     * (`Api\ApiController::ordersave()`, `StorefrontOrderFulfilmentStateNotCallerChosenTest:78`,
     * `DeliverySyriaOrderTransitionTest:34` and the GAP-258 register row), and CLAUDE.md records
     * that an absolute line citation goes stale on any insertion above it while only the ones a
     * test covers say so. A constant block at the top would have moved all four.
     *
     * WHAT WAS WRONG. The rules above answer "may this ORDER move there". Nothing answered "may
     * this PRINCIPAL say so". `Api\ApiController::order_status_change` -- the storefront door, which
     * a store's own customer reaches with the Sanctum token self-registration mints -- resolved
     * ownership through `resolveMutableOrder()` and then took the word itself from the request:
     *
     *     $data['order_status'] = $request->order_status;
     *
     * Measured through the real route before this existed: a shopper POSTing `delivered` against
     * their own Pending order answered `{status: 1}` and the row read `delivered_status = 1`;
     * `confirmed`, `pickedup`, `shipped` and `return` likewise. That is the state
     * `Order::product_return()` requires before it CREDITS MERCHANT STOCK and REDUCES
     * `final_price`, and the same token reaches `api/{slug}/product-return`, so the pair composes
     * into a self-service refund for goods that never moved. The AUTHZ-3 fix said so in its own
     * docblock -- *"WHICH status each principal may set is not constrained"* -- and owner decision
     * H2's cost note says closing `P4-F036` "is what removes the sharp edge", because `FORWARD_ONLY`
     * made a shopper-declared DELIVERED unrecoverable from any product surface.
     *
     * CANCEL, AND NOTHING ELSE, AND THAT IS A PRECEDENT RATHER THAN A NEW RULE. The sibling SHOPPER
     * door -- `OrderController::status_cancel`, the web storefront's own cancellation route -- was
     * given exactly this rule under `P4-F235`: it trims the posted word, requires `cancel`, and
     * answers `This action is not available.` to everything else. Its reasoning is quoted because it
     * is the reasoning here: *"What is wrong is that a CUSTOMER self-service cancellation endpoint
     * accepts any lifecycle transition at all"*, and the refusal belongs in the door, *"NOT in
     * `order_status_change()` ... shared with the merchant admin and the two API doors, which
     * legitimately set `confirmed`, `pickedup`, `shipped` and `delivered`"*.
     *
     * SO THE RULE LIVES HERE AND IS ASKED AT THE DOOR. One definition, because that is what this
     * class is for; applied where the principal is known, because a model-layer rule that read
     * `auth()` would be reading the DEFAULT guard -- `web` -- which is null for a shopper and, for a
     * shopper who also holds a panel login, answers for that merchant instead (CLAUDE.md §1).
     *
     * DEFAULT-DENY, AND THE LIST IS NOT THE POINT -- the direction is. A word this machine does not
     * govern is refused for a shopper too: `pre_order` and the `PartialPayments` vocabulary are
     * handled by module arms below the writer's six and write `delivered_status` 8 and 7, a payment
     * state and an order type. Neither is a shopper's to name, and `refusalFor()`'s own history is
     * the argument -- it answered `null` for an ungoverned word, every caller read that as "go
     * ahead", and `FORWARD_ONLY` exists because of what that cost. One consequence is disclosed
     * rather than discovered: on THIS door, for a CUSTOMER only, a word outside the six now answers
     * the sentence below instead of the writer's "That order status is not recognised." No client
     * calls the storefront API (CLAUDE.md), no test asserted that string for this principal, and
     * the merchant, driver and operator paths are untouched.
     *
     * `return` IS NARROWED, AND IT IS THE ONE JUDGEMENT CALL IN THIS BLOCK. A shopper could push any
     * order that had left Pending into `delivered_status = 3` / `return_status = 1` -- out of SHIPPED,
     * that is a buyer declaring goods returned while the courier is still carrying them, and
     * approving such a request credits the stock. The shopper's own return journey is NOT this word
     * and is untouched: `api/{slug}/product-return` is the per-line door and is gated on
     * `delivered_status == 1`, and the web refund request is gated on delivery the same way. Both
     * still work for a genuinely delivered order with the same token. If an owner wants a shopper to
     * be able to REQUEST a return through this door, adding `self::RETURNED` to the list below is the
     * whole change and
     * `Gap135ShopperFulfilmentTransitionTest::test_a_shopper_cannot_push_their_own_order_into_the_return_workflow`
     * is the case to invert.
     *
     * WHAT THIS DOES NOT DO. It does not touch the merchant web screen, the order board, the Flutter
     * admin door (`Api\DashboardController`), the courier webhook (`Api\DeliverySyriaOrderController`)
     * or `OrderReplacement`: none of them is reached by a shopper, and all of them legitimately set
     * the four progression words. It does not change any money field, any stock path, or what any
     * status MEANS. It adds a refusal for one principal on one door.
     */

    /**
     * The status words a SHOPPER -- a `Customer` acting on their own order -- may set.
     *
     * @var list<string>
     */
    public const SHOPPER_PERMITTED = [self::CANCEL];

    /**
     * THE REFUSAL, AND IT IS NOT A NEW STRING ON PURPOSE.
     *
     * `resources/lang/en.json:4413` and `ar.json:4409` already carry it (`هذا الإجراء غير متاح.`),
     * put there by the sibling shopper door's own fix. A new sentence would have gone out
     * untranslated to every Arabic shopper, which CLAUDE.md puts in the escalate set; this one is
     * the same answer the other shopper door already gives for the same refusal, in the shopper's
     * own language.
     */
    public const MESSAGE_SHOPPER_NOT_PERMITTED = 'This action is not available.';

    /**
     * Why a SHOPPER may not set this status, or `null` when they may.
     *
     * Asked with the RAW posted value and compared strictly: a non-string -- an array, an integer,
     * `null` -- is refused rather than coerced, because the writer's own branch chain matches
     * `'cancel'` and nothing else that could coerce to it. Whitespace is not trimmed either, so
     * `' cancel '` is refused here; the writer would have answered "not recognised" for it anyway,
     * and trimming would mean admitting a word the writer then refuses, with a worse message.
     *
     * It says nothing about the ORDER's own state. The caller composes it with {@see self::refusalFor()}
     * -- which the shared writer asks for every door -- so a shopper's `cancel` out of a
     * non-Pending order is still refused by `MESSAGE_CANCEL_REFUSED`, exactly as before.
     *
     * @param  mixed  $word  the status word, exactly as the request supplied it
     */
    public static function refusalForShopper($word): ?string
    {
        if (is_string($word) && in_array($word, self::SHOPPER_PERMITTED, true)) {
            return null;
        }

        return (string) __(self::MESSAGE_SHOPPER_NOT_PERMITTED);
    }

    /**
     * The `delivered_status` values an order may be CREATED with. See {@see self::refusalForBirth()}.
     *
     * @var list<int>
     */
    public const BIRTH_PERMITTED = [self::PENDING, self::STATE_PRE_ORDER];

    /**
     * WHETHER AN ORDER MAY BE BORN IN THIS STATE. GAP-135 / `P04-P4-03`, finding `P4-F043`.
     *
     * A CREATION IS NOT A TRANSITION, so none of the rules above spoke about it: `refusalFor()`
     * needs a from-state, and a new order has none. `P4-F043` is what that cost --
     * `Api\ApiController::ordersave` assigned `delivered_status` straight from request input, so a
     * store's own shopper could have their order BORN DELIVERED, arriving in the state
     * `Order::product_return()` requires before it REDUCES `final_price`. That door was closed under
     * `GAP-258` by not reading the request at all; this is the RULE it was closed against, named
     * once so that the next writer has something to ask instead of a convention to guess at.
     *
     * THE TWO LEGAL BIRTH STATES ARE MEASURED, NOT CHOSEN. Every order writer in `app/` was read:
     * `PaymentService` and the gateway controllers assign `0` or `8` (`8` = Pre-Order, for a basket
     * holding a pre-order product, and `PreOrder`'s own module arm writes the same), the merchant web
     * form, the Flutter admin order form, `PosController`, `place_order` and
     * `OrderReplacement::cancelAndReplace()` all assign `0` or leave the column's own default, and
     * `ordersave` assigns the literal `'-'`. So `{0, 8}` plus "unrecognised" is exactly what ships.
     *
     * AN UNRECOGNISED VALUE IS PERMITTED AT BIRTH, for `stateOf()`'s own reason: the literal `'-'`
     * is written by a shipped handler on purpose, `GAP-254` settled that such a row keeps its own
     * board bucket, and refusing it here would turn a documented default into a defect.
     *
     * IT IS A PREDICATE, NOT A REWRITE. Nothing in this class may silently change a value a writer
     * chose -- a normalisation at creation would rewrite the fulfilment state of every order the
     * fixtures and the gateways create, which is a behaviour change dressed as a guard. It answers a
     * question; the caller decides. `Gap135OrderBirthStateTest` asks it of every creation site in
     * `app/`, so a future writer that hardcodes a born-Delivered order fails a test rather than
     * shipping.
     *
     * @param  mixed  $raw  the `delivered_status` value a writer is about to create the order with
     */
    public static function refusalForBirth($raw): ?string
    {
        $state = self::stateOf($raw);

        if ($state === null || in_array($state, self::BIRTH_PERMITTED, true)) {
            return null;
        }

        return (string) __(self::MESSAGE_NOT_PERMITTED);
    }

    /*
     * ============================================================================================
     * WHAT COUNTS AS A STATUS WORD AT ALL. GAP-135, the `==` clause.
     * ============================================================================================
     *
     * APPENDED, NOT FILED WITH `governs()`, for the reason the block above this one gives: four
     * prose citations elsewhere name lines `:26-32`, `:68` and `:273` of THIS file, and CLAUDE.md
     * records that an absolute line citation goes stale on any insertion above it while only the
     * ones a test covers say so.
     *
     * WHAT WAS WRONG, AND IT IS ONE CHARACTER OF PHP. {@see self::governs()} compares STRICTLY --
     * `in_array($word, [...], true)` -- so for a non-string this machine answers "I do not govern
     * this", applies NO transition rule, and the value falls through to
     * `Order::order_status_change()`'s own branch chain. That chain compares LOOSELY:
     * `if ($order_status == 'cancel')`. Under PHP 8 a string is converted to BOOL when compared
     * with a bool, so `true == 'cancel'` is **TRUE**.
     *
     * Measured, two diverging shapes out of nine:
     *
     *     value                 writer's `== 'cancel'`   `governs()`   the doors' restock gate
     *     'cancel'              MATCHES                  governed      restores
     *     true                  MATCHES                  UNGOVERNED    DOES NOT RESTORE
     *     Stringable('cancel')  MATCHES                  UNGOVERNED    DOES NOT RESTORE
     *     false, 1, 0, null, '', ['a'], 1.0              UNGOVERNED    -- (none matches: PHP 8
     *                                                                  compares `1 == 'cancel'` as
     *                                                                  strings, 'cancel' being
     *                                                                  non-numeric)
     *
     * SO `true` RAN THE CANCEL ARM: `cancel_date` stamped, `delivered_status` 0 -> 2, the save, and
     * `OrderEntitlementReversal::reverseOrLog()` -- the merchant's entitlement walked back. Every
     * door's stock restore is gated on the STRING (`strtolower(trim((string) $x)) === 'cancel'`,
     * `(string) true` being `'1'`), so the money reversed and THE GOODS STAYED OFF THE SHELF: the
     * exact inverse of `P4-F034`, out of one request.
     *
     * TWO DEFINITIONS OF ONE WORD IS THE HAZARD THIS CLASS EXISTS AGAINST, which is why the answer
     * lives here and not in each door. The writer asks this ONCE, before
     * `Order::refuseIllegalTransition()`, and reassigns its own `$date` as well -- the two module
     * arms at the end of that method are handed the ARRAY, not the local -- so the value this
     * machine judged is the value every arm acts on. All five sharers of that writer inherit it,
     * including the vendored `LotteryPrizes` door, which passes `$request->delivered` raw and
     * cannot be given a fix of its own (`packages/workdo/` must not be edited).
     *
     * A SECOND SHAPE, AND IT IS WHY THIS IS `is_string()` AND NOT A `(string)` CAST. An object with
     * `__toString()` returning `'cancel'` diverges the same way -- measured: `$obj == 'cancel'` is
     * TRUE (PHP 8 converts the object), `in_array($obj, [...], true)` is FALSE. It cannot arrive
     * from a request body, since JSON yields no objects, but this writer is a public static method
     * that the whole application and every vendored module can call. A `(string)` cast would have
     * produced the literal `'cancel'` and KEPT the defect for that shape while closing it for the
     * boolean; `is_string()` closes both. (A cast would also have been a fatal on the array shape.)
     *
     * IT REFUSES A TYPE AND DOES NOT TOUCH THE VOCABULARY, and that boundary is the whole design.
     * A real string comes back unchanged -- so all six governed words, and every value the writer
     * already refused, behave exactly as before. It does NOT trim and does NOT fold case, for
     * {@see self::refusalForShopper()}'s own recorded reason: admitting a word the writer then
     * refuses means a worse message for the same refusal, and `' cancel '` / `'CANCEL'` are
     * vocabulary questions rather than type ones. (`TrimStrings` has already trimmed anything that
     * arrived over HTTP, so a route-driven test of that could not fail either way.)
     *
     * THE REFUSAL IS THE WRITER'S OWN ESTABLISHED SENTENCE and no new string is introduced: `''`
     * matches no arm, so a boolean is now answered by F81's *"That order status is not
     * recognised."* -- byte for byte what `''`, `null`, `0` and an array already got. A second
     * sentence here would have been a user-visible string change on a path the merchant web screen
     * renders and two API doors put on the wire.
     *
     * NOTHING A CLIENT DOES CHANGES, AND THAT IS MEASURED IN THE CLIENT RATHER THAN REASONED FROM
     * THE SERVER. Read in `StoreSyria_app98` directly: the status picker is
     * `const statusIds = [0, 1, 2, 3, 4, 5, 6]` (`payment_status_bottom_sheet.dart:367`), the app's
     * only status endpoint is `/orders/update-status` (`base_api.dart:143`) -- the INTEGER door,
     * which never reaches this writer -- and `grep` for a `delivered` request key across the whole
     * app finds only translation strings. So the shipped app does not call the word door at all,
     * and both web controls post a `<select>` value, so no client can produce either of the two
     * values whose behaviour moves. Pinned by `tests/Feature/Security/OrderStatusWordIsNotABooleanTest`, whose premises
     * drive the assigned driver, the store owner and tenant staff landing the real word on a
     * byte-identical fixture -- because a normalisation that refused everything would pass every
     * hostile case and break the product.
     */

    /**
     * The status word a caller supplied, as a string the writer's branch chain and
     * {@see self::governs()} can both judge -- or `''`, which neither recognises.
     *
     * @param  mixed  $raw  the status word exactly as the caller supplied it
     */
    public static function wordOf($raw): string
    {
        return is_string($raw) ? $raw : '';
    }

    /*
     * ============================================================================================
     * WHICH STATUSES A COURIER MAY NOT SET.  `J21`, owner decision 2026-11-30.
     * ============================================================================================
     *
     * APPENDED, NOT FILED WITH `refusalForShopper()`, for the reason the two blocks above give:
     * prose citations elsewhere name lines `:26-32`, `:68` and `:273` of THIS file, and CLAUDE.md
     * records that an absolute line citation goes stale on any insertion above it while only the
     * ones a test covers say so.
     *
     * THE RULING, verbatim from `docs/development/OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30
     * (batch six)* table: **"No -- the courier may not declare a return."** The authorising sentence
     * beside it is *"Remove `return` from the `DeliveryBoy`'s permitted transitions out of
     * `STATE_SHIPPED`"*, and the reason recorded with it is that *"a return credits stock and
     * reverses the merchant's entitlement"* while *"no vocabulary rule and no permission applies to
     * a `DeliveryBoy` on that path -- a third party to the merchant, admitted with no permission at
     * all, holding a Sanctum token that never expires."*
     *
     * THE COST IS THE OWNER'S AND IS ACCEPTED IN THE DECISION ITSELF: *"a genuine doorstep refusal
     * has no path and the courier must contact the merchant."* And the alternative is forbidden by
     * the same entry -- *"the 'record it as the courier's claim' option was offered and not taken,
     * so do not build an intermediate claim state"* -- so nothing anywhere records a courier's
     * return claim. A refusal is the whole behaviour.
     *
     * WHY THIS IS A PRINCIPAL RULE AND NOT AN EDIT TO `PERMITTED`. The decision's `Where` row points
     * at `PERMITTED[STATE_SHIPPED]`, which does hold `return` -- but that row is the ORDER's
     * vocabulary and every principal shares it. Deleting `return` from it would have taken the
     * MERCHANT's return out of SHIPPED, their staff holding `Manage Order` with it, and the platform
     * operator's too; the owner narrowed the COURIER. So the rule has the same shape
     * {@see self::refusalForShopper()} already has for the other third-party principal: one
     * definition here, asked at each door where the principal is known. A model-layer rule reading
     * `auth()` would read the DEFAULT guard -- `web` -- which is null for a driver (CLAUDE.md §1).
     *
     * WHY IT DOES NOT ASK WHICH STATE THE ORDER IS IN. The ruling is "the courier may not declare a
     * return"; the sentence beside it names the state the question was asked about. A refusal scoped
     * to `6 -> return` alone is ONE REQUEST from the same row, and this codebase has measured that
     * composition twice already on the courier webhook (`2 -> 0 -> 1` and `1 -> 0 -> 2`):
     * `PERMITTED[STATE_SHIPPED]` holds `delivered` and `PERMITTED[STATE_DELIVERED]` holds `return`,
     * so a driver refused the one-hop version would land `6 -> delivered -> return` instead.
     * Measured before this rule existed, with the assigned driver's own never-expiring token:
     *
     *     POST api/admin/status-change        delivered=return   200 {"status":1}
     *                                         6 -> 3, return_status 0 -> 1, return_date stamped
     *     POST api/admin/status-change        delivered=return   200 {"status":1}
     *                                         1 -> 3, return_status 0 -> 1, return_date stamped
     *     POST api/{slug}/order-status-change order_status=return 200 {"status":1}
     *                                         6 -> 3, return_status 0 -> 1, return_date stamped
     *     POST api/{slug}/product-return                          200 {"status":1}
     *                                         product_stock 5 -> 7, final_price 100.00 -> 50.00,
     *                                         return_price 0.00 -> 50.00
     *
     * The last of the four is the LINE-level return, and it is the one whose effect is exactly the
     * two the ruling names as its reason. Both readings are disclosed in the task report rather than
     * taken silently: the state-scoped sentence would have left three of those four landing.
     *
     * A REFUSAL LIST OF ONE WORD, AND NOT THE SAFE-SET INVERSION CLAUDE.md PREFERS. That inversion
     * exists because a list of dangerous spellings is always short by the one nobody thought of. It
     * does not apply here and the reason is measurable rather than stylistic: the words are a CLOSED
     * enumeration on this class ({@see self::governs()}), the writer's `return` arm is reached by
     * exactly one value -- `$order_status == 'return'` after {@see self::wordOf()} has already
     * turned every non-string into `''` -- and a default-deny allowlist for the driver would ALSO
     * refuse `pre_order` and the `PartialPayments` vocabulary, which write `delivered_status` 8 and
     * 7 through module arms below the writer's six. The owner's decision says nothing about either,
     * and `ApiOrderFilterStatusCoverageTest` exists because a hand-typed status list had already
     * hidden those two orders once. `J21CourierReturnVocabularyTest::test_the_only_value_the_writers
     * _return_arm_matches_is_the_one_that_is_refused` closes what the inversion would have closed,
     * by driving the arm's own loose comparison over nineteen shapes rather than imagining them.
     *
     * WHAT THIS DOES NOT DO. It does not touch `PERMITTED`, `SHOPPER_PERMITTED`, `FORWARD_ONLY`,
     * `TERMINAL` or any money, stock or date write. It does not change what any status MEANS. It
     * does not reach the courier WEBHOOK (`Api\DeliverySyriaOrderController`), whose principal is
     * whoever holds the merchant's `deliverysyria_secret` rather than a `DeliveryBoy` -- extending a
     * narrowing to a different principal by analogy is what the decision's own *"Why it is yours"*
     * row reserves to the owner, and that door is reported rather than changed. It adds a refusal of
     * one word for one principal at the three doors that admit them.
     */

    /**
     * The status words a COURIER -- a `DeliveryBoy` carrying the parcel -- may NOT set.
     *
     * A refusal list rather than an allowlist, on purpose: the account above says why, and
     * {@see self::refusalForDriver()} is the only reader.
     *
     * @var list<string>
     */
    public const DRIVER_FORBIDDEN = [self::RETURNED];

    /**
     * THE REFUSAL, AND IT IS NOT A NEW STRING ON PURPOSE.
     *
     * `resources/lang/en.json` and `ar.json` already carry it, put there by the GAP-277 permission
     * gate on these same three doors, and it is what `DashboardController::orderPermissionDenied()`
     * and `ApiController::orderStateChangePermissionDenied()` both answer today for a caller who
     * may not change an order. A new sentence would have gone out untranslated to every Arabic
     * driver, which CLAUDE.md puts in the escalate set, and would have made the three doors answer
     * one ruling in two wordings.
     *
     * NOT the shopper's `This action is not available.`: each principal keeps the sentence its own
     * door already uses, which is the rule `refusalForShopper()` followed when it reused the sibling
     * shopper door's wording rather than introducing one.
     */
    public const MESSAGE_DRIVER_NOT_PERMITTED = 'You do not have permission to perform this action.';

    /**
     * Why a COURIER may not set this status, or `null` when they may.
     *
     * Asked with the RAW posted value and normalised through {@see self::wordOf()} -- the same one
     * line `Order::order_status_change()` applies before its own branch chain -- so the value judged
     * here is the value the writer will act on and the two cannot drift. A non-string becomes `''`,
     * which no arm matches, so it is admitted here and refused by the writer's own "not recognised"
     * answer rather than by a second sentence for the same refusal.
     *
     * It says nothing about the ORDER's own state, and nothing about whether this caller is a
     * courier: the caller composes it with {@see self::refusalFor()} -- which the shared writer asks
     * for every door -- and asks it only once the principal is known.
     *
     * @param  mixed  $word  the status word, exactly as the request supplied it
     */
    public static function refusalForDriver($word): ?string
    {
        if (in_array(self::wordOf($word), self::DRIVER_FORBIDDEN, true)) {
            return (string) __(self::MESSAGE_DRIVER_NOT_PERMITTED);
        }

        return null;
    }
}
