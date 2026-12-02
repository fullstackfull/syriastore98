<?php

namespace App\Services;

/**
 * MAY THIS COD ORDER BE REPRESENTED AS SETTLED? ONE COPY. `J57`.
 * =================================================================================================
 *
 * OWNER RULING `J57`, verbatim:
 *
 *     "COD payment settlement must not be represented as completed without authoritative
 *      cash-collection evidence. Complete the approved collection and settlement workflow rather
 *      than declaring the functionality complete through a disabled door alone. Prevent
 *      inappropriate wallet credit and stock restocking for goods still in transit. Do not invent
 *      the exact cash-collection event or accounting policy where it is not already approved.
 *      Present that narrow decision separately."
 *
 * The owner REFUSED the engineering recommendation, which was to declare COD settlement
 * unavailable and say so at the door. So this class is the requirement, not a sign on a locked
 * door.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE RULE WAS ALREADY WRITTEN AND NOTHING ASKED IT
 * -------------------------------------------------------------------------------------------------
 * The owner's decision of 2026-10-24 is quoted verbatim in {@see CodCollectionService} and
 * implemented in {@see PaymentVerificationService::codMayBeSettled()}: a COD order settles on a
 * verified cash collection event naming the collector, the amount, the time and the evidence, and
 * on nothing else.
 *
 * **MEASURED BEFORE THIS CLASS EXISTED: `codMayBeSettled()` HAD ZERO CALLERS IN `app/`.** A
 * published predicate that no door and no credit consults is a comment. So a merchant holding
 * `Manage Order` moved a `cod`/`Unpaid` order to `Paid` in one request, `OrderObserver::updated()`
 * reached `OrderFinancialService::markFinancialAsPaid()`, and the store wallet rose for a parcel
 * whose cash nobody had recorded collecting (`OWNER-DECISION-PACKAGE.md`, `J57`; `GAP-400`).
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS A CLASS AND NOT A LINE IN EACH DOOR
 * -------------------------------------------------------------------------------------------------
 * `J20`'s own lesson, 2026-11-29, recorded inside `markFinancialAsPaid()`: a rule written twice
 * drifts, and a rule placed in ONE CALLER is bypassable through the other. The settled-order
 * predicate was duplicated across the panel door and the admin API twin and had to be collapsed
 * into {@see SettledOrderRule}. This is that collapsed shape from the start — **FOUR** readers, one
 * definition:
 *
 *     OrderFinancialService::markFinancialAsPaid()       the credit, inherited by BOTH its callers
 *     OrderFinancialService::createForOrder()            the credit at CREATION
 *     OrderController::order_payment_status()            the panel door
 *     Api\DashboardController::updateStatus()            the admin API twin
 *
 * **THIS LIST READ "three readers" AND `createForOrder()` WAS NOT ON IT UNTIL 2026-12-02, so the
 * omission was in the file claiming completeness.** The claim *"both callers of
 * `markFinancialAsPaid()` inherit it"* was true and incomplete: grepping the COLUMN
 * (`available_balance`) rather than following this list finds four credit sites, and
 * `createForOrder()`'s `if ($paymentStatus === 'paid')` branch was the one that did not ask. It was
 * unreachable through every shipped door — each of which refuses `cod` + `Paid` with a DOOR-LEVEL
 * validator, i.e. "one caller deep", twice — and a third creation door would have inherited
 * nothing. Found by an independent review of this very change. The two `manual_deposit` arms in
 * `StoreFinanceController` are the FIFTH and SIXTH credit sites and are deliberately NOT readers:
 * they are the explicit, separately-permissioned route that both `J20` and `J57` nominate as the
 * deliberate one.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TWO METHODS RESTRICT DIFFERENT VOCABULARIES, AND THAT IS NOT A HOLE
 * -------------------------------------------------------------------------------------------------
 * {@see self::refusalForAssertedSettlement()} keys on `strcasecmp($newPaymentStatus, 'Paid')`,
 * while `OrderFinancialService::normalizePaymentStatus()` also maps `success`, `succeeded` and
 * `completed` to `paid`. So a door asked to write `completed` is not stopped by that method. **It
 * is not a bypass of the money**, because both payment-status doors restrict the posted vocabulary
 * in their own validators AND {@see self::refusalForCredit()} is status-agnostic — it asks whether a
 * settling event exists and never what the caller called it. Recorded here so the next reader
 * widens the right one: `refusalForCredit()` is the control, and `refusalForAssertedSettlement()`
 * is the column-write courtesy that `J20` staged behind `Schema::hasTable()`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS REFUSED, AND THE TWO HALVES ARE DIFFERENT ON PURPOSE
 * -------------------------------------------------------------------------------------------------
 * **THE WALLET CREDIT IS REFUSED NOW, UNCONDITIONALLY.** {@see self::refusalForCredit()} answers
 * for every COD order with no settling collection event, whether or not the collection table
 * exists. This is the half `J57` names in terms — *"Prevent inappropriate wallet credit"* — and it
 * needs no schema, because "there is no event" is exactly what an absent table means.
 *
 * **THE COLUMN WRITE IS REFUSED ONLY ONCE THE MECHANISM IS AVAILABLE.**
 * {@see self::refusalForAssertedSettlement()} answers null while `cod_collection_events` has no
 * table. That is not a softer version of the same rule; it is `J20`'s other half plus one extra
 * fact:
 *
 *   - `J20`, in `markFinancialAsPaid()`'s own docblock: *"NOTHING IS REFUSED AT THE DOOR ... a
 *     genuine late payment on a settled order HAS to stay recordable, because refusing it is the
 *     regression the settled-order echo fix exists to close. What is withheld is the WALLET
 *     CREDIT."*
 *   - and while the table is absent a merchant has **no route at all** to record a collection, so
 *     refusing the column write would remove a legitimate action and put nothing in its place.
 *     `OWNER-DECISION-PACKAGE.md`'s `J57` entry measured that trade and called it *"a worse
 *     product than the hole"*.
 *
 * The moment the draft migration is promoted — the owner's single remaining act, and a persistent
 * migration on a money path, so not this lane's — the recording surface becomes functional and the
 * same method starts refusing an unevidenced assertion, with no further code change. The staging is
 * a property of the rule rather than a flag somebody has to remember to flip, which is why it is
 * expressed as `Schema::hasTable()` and not as configuration.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS CLASS DELIBERATELY DOES NOT DECIDE
 * -------------------------------------------------------------------------------------------------
 * **WHICH BALANCE A COLLECTION CREDITS.** Once an event settles an order the credit goes exactly
 * where it has always gone — `store_wallets.available_balance`, through the untouched
 * `markFinancialAsPaid()` body. Routing a courier's collection to `pending_balance` instead is the
 * recovered obligation `DECISION-ID-REGISTER.md` section 04-D bullet 7 states ("الفصل بين التسليم
 * والتحصيل والتحويل للتاجر" — separate delivery, collection, and transfer to the merchant), and
 * `CodCollectionAndRemittanceSeparationTest` already records in terms that *"the repair is not
 * engineering's"*, because it changes which money every merchant on the platform may withdraw
 * today. Open as `J271`.
 *
 * **WHAT COUNTS AS AUTHORITATIVE EVIDENCE.** `config('cod.authoritative_evidence')` ships with
 * every cell empty, and an empty cell means the approved minimum — evidence present and non-empty,
 * the 2026-10-24 wording and not one word more. Open as `J270`. See that file's header.
 *
 * @see \App\Services\CodCollectionService
 * @see \App\Services\PaymentVerificationService::codMayBeSettled()
 * @see \App\Services\SettledOrderRule  the same single-copy shape, taken for `J20`
 */
final class CodSettlementRule
{
    /** The reason a COD order's wallet credit is withheld: no event was recorded at all. */
    public const REASON_NO_EVENT = 'no verified cash collection event is recorded for this order';

    /** The reason: an event exists but does not settle THIS order for THIS amount. */
    public const REASON_EVENT_DOES_NOT_SETTLE = 'the recorded collection event does not settle this order';

    /** The reason: the event's evidence is not of a kind the owner has declared authoritative. */
    public const REASON_EVIDENCE_NOT_AUTHORITATIVE = 'the recorded evidence is not of an authoritative kind for this collector';

    /**
     * The sentence a door shows a merchant when it refuses an unevidenced COD settlement.
     *
     * NEW, so it goes through `__()` and is localisable from the start — the same reasoning
     * {@see \App\Support\Orders\FulfilmentStateMachine::MESSAGE_SETTLED} records: `__()` answers
     * with the key itself while no catalogue entry exists, so it reads as English today and in
     * Arabic the moment somebody adds it to `resources/lang/{en,ar}.json`. Those files are shared
     * and the wording is reported for the owner rather than guessed at here.
     */
    public const MESSAGE_EVIDENCE_REQUIRED = 'Record the cash collection before marking this order paid.';

    /** The sentence the recording door shows while the approved mechanism has nowhere to write. */
    public const MESSAGE_MECHANISM_UNAVAILABLE = 'Cash collection recording is not available yet: it is held behind GATE F until the owner promotes the collection-events migration.';

    /**
     * Is the approved mechanism available at all?
     *
     * Delegated to the service that owns the table so there is one answer and not two.
     */
    public static function mechanismIsAvailable(): bool
    {
        return app(CodCollectionService::class)->isAvailable();
    }

    /**
     * WHY THIS COD ORDER MAY NOT CREDIT A WALLET, or null when it may.
     *
     * Answers null for every order that is not cash on delivery, which is what keeps this a
     * statement about COD rather than about settlement in general — a gateway order's money really
     * is in the platform's hands when it is marked paid.
     *
     * **THE EVENT IS READ FROM THE ORDER AND THERE IS NO WAY TO HAND ONE IN.** A first version of
     * this method took an optional `$collectionEvent`, "so a caller that has already read the event
     * need not read it twice". No caller used it, and the independent review of this change refused
     * it for a better reason than redundancy: a parameter that supplies the EVENT to a method whose
     * question is *"is there a settling event"* lets a future caller answer the question it is
     * asking. `codMayBeSettled()` checks a handed-in event's `order_id` and **not** its `store_id`,
     * so a supplied event was judged LESS strictly than a read one -- and an unused escape hatch on
     * a money rule is the shape CLAUDE.md records as "a check that can never disagree with the one
     * before it is a trap, not depth". The read is keyed on `order_id` AND `store_id` at one site
     * inside {@see CodCollectionService}, and that is the only way in.
     *
     * @param  \App\Models\Order|object|null  $order  anything carrying id, store_id, payment_type,
     *                                                payment_status and final_price
     */
    public static function refusalForCredit($order): ?string
    {
        $verification = app(PaymentVerificationService::class);

        $paymentType = $order === null ? null : ($order->payment_type ?? null);

        if ($order === null || ! $verification->isCashOnDelivery($paymentType === null ? null : (string) $paymentType)) {
            return null;
        }

        $collection = app(CodCollectionService::class);

        $event = $collection->verifiedCollectionForOrder(
            (int) ($order->id ?? 0),
            $order->store_id ?? null
        );

        if ($event === null) {
            return self::REASON_NO_EVENT;
        }

        /*
         * THE APPROVED PREDICATE ANSWERS THE APPROVED QUESTION, AND IT IS NOT RE-IMPLEMENTED HERE.
         *
         * `codMayBeSettled()` is the 2026-10-24 decision in code: the event must be for this order
         * and the amount must settle it, with the tolerance the money columns need. A second copy
         * of that arithmetic here is the duplicated-rule defect this class exists to avoid.
         *
         * IT ALSO REFUSES AN ALREADY-`Paid` ORDER, which is correct for its own question
         * (idempotency: a replay settles once) and WRONG for this one -- by the time the credit
         * runs, the order's `payment_status` has already been written `Paid`, which is what brought
         * us here. So the status is normalised out of the question before it is asked, by asking
         * about a copy whose status is the one the decision is about. `CodSettlementRuleTest`
         * drives both directions, because getting this wrong would refuse EVERY credit including
         * the evidenced ones and would look exactly like the gate working.
         */
        $asAtCollection = clone $order;
        $asAtCollection->payment_status = PaymentVerificationService::STATUS_PENDING;

        if (! $verification->codMayBeSettled($asAtCollection, $event)) {
            return self::REASON_EVENT_DOES_NOT_SETTLE;
        }

        if (! self::evidenceIsAuthoritative($event)) {
            return self::REASON_EVIDENCE_NOT_AUTHORITATIVE;
        }

        return null;
    }

    /**
     * WHY A DOOR MAY NOT WRITE `payment_status = Paid` ON THIS COD ORDER, or null when it may.
     *
     * Null while the approved mechanism is unavailable — see the class docblock for why that is
     * `J20` and the decision package's own measurement rather than a softened rule.
     *
     * @param  \App\Models\Order|object|null  $order
     * @param  mixed  $newPaymentStatus  the status the caller is asking to write, raw
     */
    public static function refusalForAssertedSettlement($order, $newPaymentStatus): ?string
    {
        if (strcasecmp(trim((string) $newPaymentStatus), PaymentVerificationService::STATUS_PAID) !== 0) {
            return null;
        }

        if (! self::mechanismIsAvailable()) {
            return null;
        }

        return self::refusalForCredit($order) === null
            ? null
            : (string) __(self::MESSAGE_EVIDENCE_REQUIRED);
    }

    /**
     * Is this event's evidence of a kind the owner has declared authoritative for its collector?
     *
     * TRUE WHEN THE CELL IS EMPTY, which is the whole of `J270`. An empty cell means the owner has
     * taken no narrowing decision, so the approved minimum applies: the evidence must be present,
     * which `CodCollectionService::rejectionReason()` has already enforced before any row exists.
     * Returning false here instead would make the workflow inert and withhold a credit the
     * 2026-10-24 decision authorises — the closure-by-disablement `J57` refused.
     *
     * THE MATCH IS A SUBSTRING, CASE-FOLDED, because the evidence column is free text by the
     * draft schema's own design ("A photo reference, a signature id, a receipt number, whatever
     * the store uses") and a merchant typing `Signed delivery note 4471` must match a configured
     * kind `signed delivery note`. An exact-equality rule would refuse every real-world value and
     * the owner's decision would arrive already broken.
     */
    public static function evidenceIsAuthoritative($event): bool
    {
        $collectorType = strtolower(trim((string) ($event->collector_type ?? '')));
        $kinds = (array) config('cod.authoritative_evidence.' . $collectorType, []);

        if ($kinds === []) {
            return true;
        }

        $evidence = mb_strtolower(trim((string) ($event->evidence ?? '')));

        if ($evidence === '') {
            return false;
        }

        foreach ($kinds as $kind) {
            $needle = mb_strtolower(trim((string) $kind));

            if ($needle !== '' && str_contains($evidence, $needle)) {
                return true;
            }
        }

        return false;
    }
}
