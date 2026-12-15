<?php

namespace App\Support\Orders;

/**
 * `INV-008` — THE SHIPMENT'S OWN STATE, AND THE TWO DERIVED ANSWERS THAT CANNOT DRIFT FROM IT.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05, verbatim in the clauses that shape this file:
 *
 *     "Approve implementing proper recorded shipments with an independent shipment data model. Do
 *      not substitute derived order-status labels for actual partial-shipment functionality. [...]
 *      Support order-line quantities and partial fulfilment. Prevent shipment quantities exceeding
 *      legitimate remaining quantities. Preserve inventory integrity, cancellation, return and
 *      exchange consistency. Derive or reconcile order-level fulfilment status from authoritative
 *      shipment transitions so the two cannot silently disagree. [...] Preserve existing ORD-008
 *      functionality. Use the existing fulfilment architecture. Do not create a parallel order
 *      engine. No production migration authorized."
 *
 * The plan clause is §04-B's «توزيع التنفيذ على عدة مستودعات وشحنات جزئية» (`INV-008` — split
 * fulfilment across warehouses, and partial shipments), repeated in §04-D as «شحنات جزئية
 * ومستودعات متعددة».
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE DECISION THE RULING LEFT OPEN — "DERIVE OR RECONCILE" — AND WHY THIS DOES BOTH, ONCE EACH
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The owner's decision package put two readings side by side: derive shipments FROM
 * `orders.delivered_status` (cheap, cannot disagree, cannot express a partial shipment), or record
 * them beside it (expresses partial fulfilment, "introduces a second source of truth that can
 * disagree with `delivered_status`"). The ruling takes the second and then forbids its cost.
 *
 * There are **two different pairs** that could disagree, and conflating them is how this gets built
 * wrong:
 *
 *   1. **The shipment rows and the ORDER-LEVEL SHIPMENT STATUS.** This pair is made unable to
 *      disagree by CONSTRUCTION: {@see fulfilmentOf()} is a pure function of two integers computed
 *      from the rows on every read, and **no column anywhere stores it**. There is no second
 *      representation to drift, so "they disagree" is not a state the schema can hold.
 *      `Inv008OrderShipmentRecordTest::test_the_order_level_status_cannot_be_made_to_disagree_with_the_shipment_rows`
 *      proves it the only way a derived value can be proved: by writing the rows behind the
 *      service's back and asserting the answer still follows them.
 *   2. **The shipment rows and `orders.delivered_status`.** This pair CAN disagree, because that
 *      column is written by nine other doors, by the shipped Flutter app and by a courier webhook,
 *      and `INV-008` is explicitly not authorised to change what it means (open question `H4`).
 *      So it is RECONCILED rather than derived: {@see reconcile()} classifies every way the two can
 *      drift, the order screen prints the finding, and `OrderShipments` logs it. The ruling's
 *      operative word is **silently** — the same reading `OrderEntitlementReversal` gives to *"never
 *      commit an order as financially accounted for if its necessary financial posting silently
 *      failed"*.
 *
 * **NOTHING HERE OR IN {@see \App\Services\OrderShipments} WRITES `orders`.** Not `delivered_status`,
 * not a date column, not a column at all — which is `ORD-008`'s compatibility property, preserved
 * verbatim because the same argument applies: the shipped Flutter admin app renders
 * `'status_unrecognised'.tr` for any `delivered_status` outside 0..8
 * (`order_status_badge.dart`'s `getOrderLabel` default), so a tenth value is a user-visible
 * regression and a status the shipment engine *moved* would be a parallel order engine, which the
 * ruling forbids in terms.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * `ORD-008` IS PRESERVED AS A SEPARATE ADDITIVE DIMENSION AND IS NOT COLLAPSED INTO THIS ONE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Picking and packing are what the merchant does to a parcel *before* it is handed over;
 * `order_fulfilment_stages` records one stage per ORDER and `order_shipments` records N parcels per
 * order with the lines in each. They answer different questions and neither is the other's
 * precondition: an order may be packed with nothing recorded as shipped, and a shipment may be
 * recorded on an order nobody marked picked (a merchant who ships straight from the shelf).
 * {@see \App\Services\OrderShipments} reads nothing from `OrderFulfilment` and writes nothing to it,
 * and `Inv008OrderShipmentRecordTest::test_recording_a_shipment_leaves_the_ord008_stage_untouched`
 * asserts the row byte-for-byte.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE MACHINE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     draft ──> dispatched ──> delivered
 *       │            │
 *       └──> cancelled <┘
 *
 * FORWARD ONLY, unlike `FulfilmentStage`'s picked/packed pair, and the asymmetry is deliberate: a
 * reopened parcel is legitimate and a *re-collected* one is not. Once a courier has the parcel the
 * merchant no longer holds it, so "un-dispatch" would be a record of something that did not happen;
 * the honest move is `cancelled`, and a replacement parcel is a new shipment with its own reference.
 * A `delivered` shipment is terminal for the same reason, and because a delivery that needs undoing
 * is a RETURN — which has its own doors, its own inspection gate (`J40`) and its own stock movement.
 *
 * **`cancelled` IS THE ONLY STATE THAT RELEASES UNITS** ({@see commitsUnits()}), and that is the
 * fact the over-ship bound rests on. A `draft` holds its units, so two merchants drafting the same
 * two units cannot both be right.
 */
final class ShipmentState
{
    /* ──────────────────────────────────────────────────────────── THE SHIPMENT'S OWN STATES */

    /** Recorded and not yet handed over. Holds its units. */
    public const DRAFT = 'draft';

    /** Handed to the carrier. Holds its units. */
    public const DISPATCHED = 'dispatched';

    /** The customer has it. Holds its units; terminal. */
    public const DELIVERED = 'delivered';

    /** It is not going out. **The only state that releases its units**; terminal. */
    public const CANCELLED = 'cancelled';

    /**
     * Every state this platform records, in sequence order.
     *
     * Asserted as an exact list by `Inv008ShipmentStateTest` so the vocabulary cannot grow without
     * somebody reading what reads it — the ratchet `FulfilmentStage::RECORDED` already carries.
     *
     * @var list<string>
     */
    /**
     * THE STATES IN WHICH A PARCEL HAS PHYSICALLY LEFT.
     *
     * Read by {@see reconcile()} and by nothing else, because it answers a different question from
     * {@see commitsUnits()}: a `draft` parcel COMMITS its units (a merchant must not be able to
     * defeat the over-ship bound by making drafts) and has NOT departed (it is a packed box on a
     * bench). Conflating the two put an amber divergence notice on the happy path.
     *
     * @var list<string>
     */
    public const DEPARTED = [self::DISPATCHED, self::DELIVERED];

    public const RECORDED = [self::DRAFT, self::DISPATCHED, self::DELIVERED, self::CANCELLED];

    /**
     * The legal single steps, `from => [to, ...]`.
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        self::DRAFT => [self::DISPATCHED, self::CANCELLED],
        self::DISPATCHED => [self::DELIVERED, self::CANCELLED],
        self::DELIVERED => [],
        self::CANCELLED => [],
    ];

    /* ───────────────────────────────────────────── THE DERIVED ORDER-LEVEL SHIPMENT STATUS */

    /** Every unit of this order is accounted for by a cancellation, a return or an exchange. */
    public const ORDER_NOTHING_TO_SHIP = 'nothing_to_ship';

    /** Units remain and no live shipment covers any of them. */
    public const ORDER_UNSHIPPED = 'unshipped';

    /** Some units are on a live shipment and some are not. **This is the state the whole slice exists for.** */
    public const ORDER_PARTIALLY_SHIPPED = 'partially_shipped';

    /** Every shippable unit is on a live shipment. */
    public const ORDER_FULLY_SHIPPED = 'fully_shipped';

    /**
     * The rows could not be read, so no figure can be derived from them.
     *
     * **A STATE OF ITS OWN AND NOT A ZERO**, for the reason `OrderExchange::REFUSED_ENTITLEMENT_UNREADABLE`
     * exists: a read failure reported as "nothing shipped" is a positive answer to a question that
     * could not be asked, and here it would widen the over-ship headroom to the whole order.
     */
    public const ORDER_UNREADABLE = 'unreadable';

    /** @var list<string> */
    public const ORDER_FULFILMENTS = [
        self::ORDER_NOTHING_TO_SHIP,
        self::ORDER_UNSHIPPED,
        self::ORDER_PARTIALLY_SHIPPED,
        self::ORDER_FULLY_SHIPPED,
        self::ORDER_UNREADABLE,
    ];

    /* ──────────────────────────────────────────────────────── THE RECONCILIATION VERDICTS */

    /** `orders.delivered_status` and the shipment record say compatible things. */
    public const RECONCILED_AGREES = 'agrees';

    /** The order status says the parcel left and no shipment records it. */
    public const RECONCILED_STATUS_CLAIMS_DISPATCH = 'status_claims_dispatch_without_a_shipment';

    /** The order is marked delivered while shippable units are on no shipment. */
    public const RECONCILED_DELIVERED_WITH_REMAINDER = 'delivered_while_units_remain_unshipped';

    /** Shipments are recorded and the order status has not moved off its pre-dispatch value. */
    public const RECONCILED_STATUS_UNMOVED = 'shipments_recorded_while_the_order_status_has_not_moved';

    /** The order is cancelled or returned and live shipments stand against it. */
    public const RECONCILED_CLOSED_ORDER = 'live_shipments_on_a_closed_order';

    /** The shipment record could not be read, so the two could not be compared. */
    public const RECONCILED_UNREADABLE = 'the_shipment_record_could_not_be_read';

    /** @var list<string> */
    public const RECONCILIATIONS = [
        self::RECONCILED_AGREES,
        self::RECONCILED_STATUS_CLAIMS_DISPATCH,
        self::RECONCILED_DELIVERED_WITH_REMAINDER,
        self::RECONCILED_STATUS_UNMOVED,
        self::RECONCILED_CLOSED_ORDER,
        self::RECONCILED_UNREADABLE,
    ];

    /**
     * The `delivered_status` values that ASSERT the goods have left the merchant.
     *
     * `5 picked_up` is *the courier collecting the parcel* and `6 shipped` is in transit — the
     * vocabulary `OrderStatusContract` publishes and `PackingSlip` measured. `1 delivered` asserts
     * more than either.
     *
     * @var list<int>
     */
    private const STATUS_ASSERTS_DISPATCH = [
        FulfilmentStateMachine::STATE_PICKED_UP,
        FulfilmentStateMachine::STATE_SHIPPED,
        FulfilmentStateMachine::STATE_DELIVERED,
    ];

    /**
     * The `delivered_status` values that assert the goods have NOT left yet.
     *
     * **`7 partially_paid` AND `8 pre_order` ARE DELIBERATELY ABSENT, and this is the judgement
     * this file is most likely to be read as having got wrong.** `OrderStateDimensions` (`ORD-003`)
     * measured that 7 is a PAYMENT state and 8 an order TYPE — neither is a fulfilment claim at all,
     * so neither can contradict a recorded parcel, and treating them as pre-dispatch would print a
     * divergence notice on every pre-order a merchant ships, which is how a real notice gets
     * trained away.
     *
     * @var list<int>
     */
    private const STATUS_ASSERTS_NOT_DISPATCHED = [
        FulfilmentStateMachine::PENDING,
        FulfilmentStateMachine::STATE_CONFIRMED,
    ];

    /* ───────────────────────────────────────────────────────────────────────── PREDICATES */

    /** Is this one of the four states this platform records? */
    public static function isState($state): bool
    {
        return is_string($state) && in_array($state, self::RECORDED, true);
    }

    /**
     * Does a shipment in this state hold its units against the order's remaining quantity?
     *
     * **TRUE FOR EVERYTHING EXCEPT `cancelled`, INCLUDING A STATE THIS CLASS DOES NOT KNOW**, which
     * is the fail-closed direction and the one that matters: a row written by a future door, by a
     * hand-edited database or by a half-finished migration must REDUCE the headroom rather than
     * widen it. The opposite default — "only the states I recognise count" — turns an unknown
     * string into free shipping capacity.
     *
     * @param  mixed  $state
     */
    public static function commitsUnits($state): bool
    {
        return $state !== self::CANCELLED;
    }

    /**
     * Why this move is refused, as a translatable sentence, or `null` when it is legitimate.
     *
     * @param  mixed  $from
     * @param  mixed  $to
     */
    public static function refusalFor($from, $to): ?string
    {
        if (! self::isState($from)) {
            return __('That shipment is in a state this platform does not recognise, so it cannot be moved.');
        }

        if (! self::isState($to)) {
            return __('That is not a shipment state this platform records.');
        }

        if ($from === $to) {
            return __('The shipment is already in that state.');
        }

        if (! in_array($to, self::TRANSITIONS[$from], true)) {
            return __('A shipment cannot go from :from to :to.', [
                'from' => __(self::phraseOf($from)),
                'to' => __(self::phraseOf($to)),
            ]);
        }

        return null;
    }

    /**
     * The states a shipment in this one may legitimately move to, in sequence order.
     *
     * **DERIVED FROM {@see refusalFor()} RATHER THAN FROM {@see TRANSITIONS} DIRECTLY**, so a rule
     * added to the door narrows the screen's buttons in the same change. `P4-F033` found the
     * opposite on this very screen: five hand-written lists of status integers, four of whose
     * controls could only ever answer with a refusal.
     *
     * @param  mixed  $from
     * @return list<string>
     */
    public static function targetsFrom($from): array
    {
        $targets = [];

        foreach (self::RECORDED as $candidate) {
            if (self::refusalFor($from, $candidate) === null) {
                $targets[] = $candidate;
            }
        }

        return $targets;
    }

    /* ────────────────────────────────────────────────────────── THE TWO DERIVED ANSWERS */

    /**
     * THE ORDER-LEVEL SHIPMENT STATUS, derived from two figures and stored nowhere.
     *
     * @param  int  $shippable  legitimate remaining units BEFORE shipments — ordered, less what
     *                          cancellation, return and exchange have withdrawn
     * @param  int  $shipped    units on shipments whose state {@see commitsUnits()}
     */
    public static function fulfilmentOf(int $shippable, int $shipped): string
    {
        if ($shipped <= 0) {
            return $shippable <= 0 ? self::ORDER_NOTHING_TO_SHIP : self::ORDER_UNSHIPPED;
        }

        /*
         * `>=` AND NOT `===`. Shipped-beyond-shippable is a real state the engine will not create
         * but the world can reach — a return recorded after a dispatch withdraws units that have
         * already gone — and it is FULLY shipped, not a fifth value every reader would have to
         * learn. `reconcile()` is what says the pair is odd; this function's job is the figure.
         */
        return $shipped >= $shippable ? self::ORDER_FULLY_SHIPPED : self::ORDER_PARTIALLY_SHIPPED;
    }

    /**
     * HOW THE DERIVED SHIPMENT STATUS AND `orders.delivered_status` STAND TO EACH OTHER.
     *
     * The second half of the ruling's *"so the two cannot silently disagree"*. This changes nothing
     * and writes nothing: it CLASSIFIES, and its caller prints and logs the answer. A reconciliation
     * that repaired one side would be the parallel order engine the ruling forbids — and it would
     * have to choose which side is authoritative, which is open question `H4` and the owner's.
     *
     * **THE RAW COLUMN VALUE, NEVER A `(int)` CAST.** `Api\ApiController` writes the literal `'-'`
     * into `delivered_status`, and CLAUDE.md records that `(int) '-'` is `0` while `'-' == 0` is
     * false under PHP 8 — so a cast here would read every such order as *pending* and report a
     * divergence on the first parcel that legitimately left. A value outside 0..8 makes no claim
     * about shipping and therefore cannot contradict one.
     *
     * @param  string  $derived          one of {@see ORDER_FULFILMENTS}
     * @param  mixed   $deliveredStatus  the RAW `orders.delivered_status`
     * @param  int     $liveShipments    shipments against this order whose state {@see commitsUnits()}
     */
    public static function reconcile(
        string $derived,
        $deliveredStatus,
        int $liveShipments,
        int $departedShipments
    ): string {
        if ($derived === self::ORDER_UNREADABLE) {
            return self::RECONCILED_UNREADABLE;
        }

        $status = self::knownStatus($deliveredStatus);

        if ($status === null) {
            return self::RECONCILED_AGREES;
        }

        /*
         * CLOSED FIRST, because it is the finding that costs money: a cancelled or returned order
         * with a live parcel against it is goods going out on a sale that was unwound, and it is
         * also the only verdict whose remedy is unambiguous — cancel the shipment.
         */
        if (in_array($status, FulfilmentStateMachine::TERMINAL, true)) {
            return $liveShipments > 0 ? self::RECONCILED_CLOSED_ORDER : self::RECONCILED_AGREES;
        }

        if ($status === FulfilmentStateMachine::STATE_DELIVERED && $derived === self::ORDER_PARTIALLY_SHIPPED) {
            return self::RECONCILED_DELIVERED_WITH_REMAINDER;
        }

        if (in_array($status, self::STATUS_ASSERTS_DISPATCH, true) && $derived === self::ORDER_UNSHIPPED) {
            return self::RECONCILED_STATUS_CLAIMS_DISPATCH;
        }

        /*
         * AND THIS ONE COUNTS PARCELS THAT HAVE **LEFT**, NOT PARCELS THAT EXIST — which is the
         * correction a cross-surface test forced, and the reasoning is worth keeping because the
         * first version was defensible and wrong.
         *
         * A `draft` parcel COMMITS its units (otherwise a merchant could defeat the over-ship bound
         * by making drafts) but it has not gone anywhere: it is a packed box on a bench. An order
         * that is `confirmed` with a packed box against it is not two records disagreeing — it is
         * the normal state of an order halfway through being prepared, and flagging it would have
         * put an amber notice on the SCREEN of every order the moment a merchant recorded their
         * first parcel. A notice that fires on the happy path is one nobody reads by the second
         * week, so it would have cost the verdicts that do matter.
         *
         * Once a parcel is DISPATCHED or DELIVERED while the order still says `pending` or
         * `confirmed`, the two really do disagree: goods are with a courier and the order says they
         * are not.
         */
        if (
            $departedShipments > 0
            && in_array($status, self::STATUS_ASSERTS_NOT_DISPATCHED, true)
            && in_array($derived, [self::ORDER_PARTIALLY_SHIPPED, self::ORDER_FULLY_SHIPPED], true)
        ) {
            return self::RECONCILED_STATUS_UNMOVED;
        }

        return self::RECONCILED_AGREES;
    }

    /** Does this verdict describe a disagreement a human should look at? */
    public static function isDivergence(string $verdict): bool
    {
        return $verdict !== self::RECONCILED_AGREES;
    }

    /* ─────────────────────────────────────────────────────────────────────────── PHRASES */

    /**
     * The catalogue KEY for a shipment state. Passed through `__()` by the caller.
     *
     * Keys rather than sentences, so `resources/lang/{en,ar}.json` carries both languages and a
     * screen cannot print an English literal on an Arabic page.
     *
     * @param  mixed  $state
     */
    public static function phraseOf($state): string
    {
        return [
            self::DRAFT => 'Draft',
            self::DISPATCHED => 'Dispatched',
            self::DELIVERED => 'Delivered',
            self::CANCELLED => 'Cancelled',
        ][is_string($state) ? $state : ''] ?? 'Not recognised';
    }

    /** The catalogue key for a derived order-level status. */
    public static function fulfilmentPhrase(string $derived): string
    {
        return [
            self::ORDER_NOTHING_TO_SHIP => 'Nothing left to ship',
            self::ORDER_UNSHIPPED => 'Not shipped',
            self::ORDER_PARTIALLY_SHIPPED => 'Partially shipped',
            self::ORDER_FULLY_SHIPPED => 'Fully shipped',
            self::ORDER_UNREADABLE => 'The shipment record could not be read',
        ][$derived] ?? 'Not recognised';
    }

    /** The catalogue key for a reconciliation verdict — the sentence a merchant reads. */
    public static function reconciliationPhrase(string $verdict): string
    {
        return [
            self::RECONCILED_AGREES => 'The order status and the recorded shipments agree.',
            self::RECONCILED_STATUS_CLAIMS_DISPATCH => 'This order\'s status says it has left, but no shipment is recorded against it.',
            self::RECONCILED_DELIVERED_WITH_REMAINDER => 'This order is marked delivered while some units are on no shipment.',
            self::RECONCILED_STATUS_UNMOVED => 'Shipments are recorded against this order, but its status has not moved.',
            self::RECONCILED_CLOSED_ORDER => 'This order is closed, but shipments against it are still live.',
            self::RECONCILED_UNREADABLE => 'The shipment record could not be read, so it could not be checked against the order status.',
        ][$verdict] ?? 'Not recognised';
    }

    /**
     * `delivered_status` as one of the nine integers, or `null` when it is not one of them.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` and NOT `(int)`: see the note on {@see reconcile()}.
     * `'6'` really is 6 (the column is a string in some writers' hands) and `'-'`, `''` and `null`
     * really are not integers.
     *
     * @param  mixed  $deliveredStatus
     */
    private static function knownStatus($deliveredStatus): ?int
    {
        $status = filter_var($deliveredStatus, FILTER_VALIDATE_INT);

        if ($status === false) {
            return null;
        }

        return in_array($status, [
            FulfilmentStateMachine::PENDING,
            FulfilmentStateMachine::STATE_DELIVERED,
            FulfilmentStateMachine::STATE_CANCELLED,
            FulfilmentStateMachine::STATE_RETURN,
            FulfilmentStateMachine::STATE_CONFIRMED,
            FulfilmentStateMachine::STATE_PICKED_UP,
            FulfilmentStateMachine::STATE_SHIPPED,
            FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            FulfilmentStateMachine::STATE_PRE_ORDER,
        ], true) ? $status : null;
    }
}
