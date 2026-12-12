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
 * **THAT MIGRATION NOW EXISTS — `P04-COD-01`, 2026-12-04 — AND THIS PARAGRAPH PREDICTED WHAT
 * HAPPENED WHEN IT LANDED.** `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`
 * made the recording surface functional and the same method started refusing an unevidenced
 * assertion, with **no change to either payment-status door** — measured, by inverting
 * `CodPaidAfterCreationTest` in the promoting commit and nothing else. The staging is a property of
 * the rule rather than a flag somebody has to remember to flip, which is why it is expressed as
 * `Schema::hasTable()` and not as configuration — and that is still load-bearing rather than
 * historical, because an environment where the migration has not RUN is production's real state
 * until the owner runs it: *"No production execution is authorized."* So both halves stay tested.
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
 * **WHAT COUNTS AS *SUFFICIENT* EVIDENCE, AS OPPOSED TO TRACEABLE.**
 * `config('cod.authoritative_evidence')` still ships with every cell empty, and an empty cell still
 * means the approved minimum. `J270` IS ANSWERED (owner, 2026-12-03) and deliberately did not fill
 * those cells: it refused *arbitrary text* and approved *collector-specific* validation, which is
 * the `evidence_reference_digits` floor and {@see self::collectorAuthorityRefusal()}. Declaring
 * which KINDS are sufficient for a given provider remains the owner's, because the same ruling says
 * *"Do not invent provider-specific evidence identifiers without the actual provider contract"*.
 * See `config/cod.php`'s two new headers.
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

    /*
     * `J270`, OWNER RULING 2026-12-03 -- FIVE MORE REASONS A RECORDED COLLECTION DOES NOT SETTLE.
     *
     * FIVE AND NOT ONE, deliberately, and the reason is this project's own: a mutant that changes
     * WHICH rule refuses rather than whether is invisible to a test that reads only the status. They
     * are also five different remedies -- type a real reference, reassign and re-confirm, ask the
     * courier to confirm, record it merchant-side instead, or wait for a provider contract -- and a
     * single sentence could name none of them.
     */

    /** The evidence carries no reference a later reader could look anything up with. */
    public const REASON_EVIDENCE_NOT_TRACEABLE = 'the recorded evidence carries no traceable reference, so it is not proof that cash was collected';

    /** A courier collection that the courier themselves did not enter. */
    public const REASON_COURIER_NOT_SELF_CONFIRMED = 'a courier collection must be confirmed by that courier, and this event was entered by somebody else';

    /** A courier collection naming a courier this order is not assigned to. */
    public const REASON_COURIER_NOT_ASSIGNED = 'the courier named by this collection is not the courier this order is assigned to';

    /** A merchant collection entered by a courier rather than from the merchant panel. */
    public const REASON_MERCHANT_NOT_PANEL_CONFIRMED = 'a merchant collection must be confirmed from the merchant panel, and this event was entered by a courier';

    /** This platform has no authoritative settlement evidence for this collector at all. */
    public const REASON_COLLECTOR_CANNOT_SETTLE = 'this platform has no authoritative settlement evidence for this kind of collector yet';

    /** The row does not say what kind of principal entered it, so it is attributable to nobody. */
    public const REASON_RECORDER_UNKNOWN = 'the recorded collection does not say what kind of principal entered it, so it is attributable to nobody';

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

    /**
     * THE SENTENCE FOR A COLLECTION THAT IS RECORDED BUT NOT YET AUTHORITATIVE. `J270`.
     *
     * NEEDED BECAUSE THE RULING MADE THE SENTENCE ABOVE FALSE FOR SIX OF THE NINE REASONS.
     * {@see self::MESSAGE_EVIDENCE_REQUIRED} says *"Record the cash collection"*, which was true
     * while the only refusals were "there is no event" and "the event does not settle this
     * amount". After 2026-12-03 a merchant can record a courier's collection, be refused the
     * settlement because the courier has not confirmed it, and be told to record the thing they
     * have just recorded. A refusal a merchant cannot act on is the same defect as no refusal at
     * all -- `P1-PLT-08` in the mirror.
     *
     * WHAT IT DOES NOT SAY. It names no remedy, because the remedy differs by reason -- ask the
     * courier to confirm, reassign and re-confirm, record it merchant-side, type a real reference,
     * or wait for a provider contract -- and the specific reason is in the log at every refusal
     * site rather than in a sentence shown to a merchant. Naming the wrong remedy would be worse
     * than naming none.
     *
     * THROUGH `__()` AND NOT ADDED TO THE CATALOGUES, which is the sibling's own rule: `__()`
     * answers with the key itself while no entry exists, so it reads as English today and in
     * Arabic the moment somebody adds it. `resources/lang/{en,ar}.json` are shared and the wording
     * is reported for the owner rather than guessed at here.
     */
    public const MESSAGE_CONFIRMATION_PENDING = 'This order has a recorded cash collection that is not yet confirmed, so it cannot be marked paid.';

    /**
     * WHICH REASONS MEAN "recorded, not yet authoritative" RATHER THAN "nothing recorded". `J270`.
     *
     * ENUMERATED, AND THE SAFE SIDE IS THE DEFAULT. An unmapped reason -- a seventh added later --
     * falls back to {@see self::MESSAGE_EVIDENCE_REQUIRED}, which is vaguer but never false:
     * "record the collection" is wrong only for an order that HAS one, and every member of this
     * list is a reason that can only arise once an event exists. So a future reason that belongs
     * here reads slightly off until somebody adds it, instead of actively misinforming a merchant.
     *
     * `REASON_EVENT_DOES_NOT_SETTLE` AND `REASON_EVIDENCE_NOT_AUTHORITATIVE` ARE DELIBERATELY NOT
     * IN THIS LIST, and that is a judgement rather than an oversight. Both also arise only with an
     * event present, so the sentence above is imprecise for them too -- but they PREDATE this
     * ruling, their wording was reviewed as it stands, and the owner's instruction on this work was
     * *"Do not absorb unrelated defects into a single closed row."* Recorded as a separate residual
     * instead: the two older reasons would read better behind a third sentence naming the amount
     * and the kinds, which is a wording change for the owner.
     */
    public const RECORDED_BUT_NOT_AUTHORITATIVE = [
        self::REASON_EVIDENCE_NOT_TRACEABLE,
        self::REASON_COURIER_NOT_SELF_CONFIRMED,
        self::REASON_COURIER_NOT_ASSIGNED,
        self::REASON_MERCHANT_NOT_PANEL_CONFIRMED,
        self::REASON_COLLECTOR_CANNOT_SETTLE,
        self::REASON_RECORDER_UNKNOWN,
    ];

    /** The sentence the recording door shows while the approved mechanism has nowhere to write. */
    public const MESSAGE_MECHANISM_UNAVAILABLE = 'Cash collection recording is not available yet: it is held behind GATE F until the owner promotes the collection-events migration.';

    /**
     * THE SAME REFUSAL FOR A DRIVER'S PHONE, WITHOUT THE INTERNAL DETAIL. `J270` / F7, 2026-12-03.
     *
     * WHY TWO STRINGS RATHER THAN ONE. The sentence above is written for the merchant panel, whose
     * reader can act on *"the owner promotes the collection-events migration"* -- they can ask the
     * owner. It names an internal gate, an internal process and a pending migration, and an
     * independent review flagged it as soon as the courier door began returning it: a
     * `DeliveryBoy` is the least-trusted principal class on this platform (`AccountSuspension`
     * cannot even suspend one, and Sanctum tokens here never expire), and today EVERY legitimate
     * courier confirmation gets this answer, because the table exists in no environment.
     *
     * THE OPERATOR DETAIL IS NOT LOST, it moves: the `Log::warning` beside the refusal in
     * {@see \App\Http\Controllers\Api\CodCourierConfirmationController::confirm()} carries the
     * order, the store, the courier and the gate by name. An operator reading the log learns
     * strictly more than the old sentence told the driver.
     *
     * AND THIS IS NOT A SECOND DEFINITION OF THE RULE -- {@see self::mechanismIsAvailable()} is
     * still the single predicate. Only the wording differs, by audience.
     */
    public const MESSAGE_MECHANISM_UNAVAILABLE_FOR_A_COURIER = 'Cash collection recording is not available yet.';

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
         * about a copy whose status is the one the decision is about. `CodSettlementWorkflowTest`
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

        /*
         * `J270`. THE TWO HALVES OF THE RULING, IN THIS ORDER AND LAST OF ALL.
         *
         * The three questions above are about the EVENT -- does one exist, does it settle this
         * order's amount, is its evidence of a kind the owner declared. These two are about whether
         * the event is PROOF: does its evidence carry a reference at all, and is it attributable to
         * somebody who could attest it.
         *
         * THE ATTRIBUTION QUESTION NEEDS `$order` AND SO COULD NOT HAVE BEEN FOLDED INTO
         * `evidenceIsAuthoritative($event)`: a courier's authority depends on the order's own
         * assignment, which is a property of the two together.
         *
         * ASKED LAST so the cheaper and more specific refusals answer first -- a merchant whose
         * amount is short is told that, rather than being told about attribution.
         */
        if (! self::evidenceCarriesATraceableReference($event)) {
            return self::REASON_EVIDENCE_NOT_TRACEABLE;
        }

        return self::collectorAuthorityRefusal($event, $order);
    }

    /**
     * Does this event's evidence carry a reference a later reader could look something up with?
     * `J270`, OWNER RULING 2026-12-03: *"Do not treat arbitrary non-empty text as sufficient proof
     * of settlement."*
     *
     * THE SAME FLOOR THE WRITE DOOR APPLIES, AND BOTH SIDES ARE NEEDED. `CodCollectionService::
     * rejectionReason()` refuses an untraceable reference at the write, because the draft's unique
     * index on `order_id` means a junk event would occupy the order's one slot for ever. This side
     * exists because the two CAN disagree: a store's floor may be raised after a row was written,
     * and that row must then stop settling. `CodEvidenceDecisionTest` records the identical
     * reasoning for the kinds check.
     *
     * WHAT IT IS NOT: proof. `config/cod.php`'s header at `evidence_reference_digits` states that
     * plainly, with the reason the default is 1.
     *
     * @param  object  $event  a row from `cod_collection_events`
     */
    /**
     * DOES THE EVIDENCE POLICY LET A CALLER CHOOSE A WEAKER RULE? `J410` LIMB 2, 2026-12-04.
     * =============================================================================================
     *
     * OWNER RULING `J410` / `J270`: *"Never trust a caller-selected collector type as authority ...
     * Prevent replay, duplicate collection, cross-tenant attribution and **collector-type
     * substitution**."*
     *
     * THE AUTHORITY HALF IS CLOSED AND THIS IS THE OTHER ONE. Option D means naming a type cannot
     * grant that type's authority -- a merchant cannot self-attest as a courier, and
     * {@see self::collectorAuthorityRefusal()} refuses it. But the type ALSO selects which evidence
     * rule applies, at {@see self::evidenceCarriesATraceableReference()} and
     * {@see self::evidenceIsAuthoritative()}, and at the merchant door the type is request input
     * (`CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES`). So a per-collector policy is only
     * as strong as its weakest self-selectable cell: raise `evidence_reference_digits.courier` to
     * six, leave `merchant` at one, and six digits are not required of anybody, because the same
     * collection can be recorded as `merchant`.
     *
     * WHAT THIS METHOD IS, AND WHAT IT IS NO LONGER. **CHANGED 2026-12-04.** It returns a sentence
     * naming any such weakness, or null, and it is now a CONFIGURATION-HYGIENE report:
     * {@see \Tests\Unit\Commerce\CodEvidencePolicyAsymmetryTest} fails the build on a lopsided
     * configuration so the owner is told their cells do not say what they look like they say.
     *
     * THE RULE ITSELF MOVED INTO THE MONEY PATH, WHICH IS WHAT THE 2026-12-04 RULING ASKED FOR:
     * *"Caller-selected strings must not determine which security or evidence policy applies."*
     * {@see self::evidencePolicySubjects()} is that rule -- a claimed collector type is judged
     * against every type the caller could have claimed, so the substitution this method describes
     * no longer WORKS, whatever the cells say. The paragraph this one replaces argued that a
     * ratchet was the enforcement point *because* a runtime refusal would invent a restriction on a
     * money path. That argument was wrong in one respect and it is worth recording why: a report on
     * a committed file says nothing at all about a row ALREADY IN THE TABLE under a configuration
     * that has since changed, and rows outliving a rule is the stated reason both the floor and the
     * kinds checks exist on each side of this workflow. The restriction worry was answered by
     * measurement instead -- the shipped cells make the new rule byte-identical to the old one.
     *
     * WHAT NOTHING HERE PREVENTS, STATED PLAINLY BECAUSE A GUARD THAT OVERSTATES ITSELF IS WORSE
     * THAN NONE, AND IT IS A DIFFERENT THING FROM THE POLICY ASYMMETRY. A merchant whose courier
     * collected the cash can record the event as a `merchant` collection with themselves as
     * collector, and nothing in this system knows otherwise: the only other signal is
     * `orders.deliveryboy_id`, and an assigned order whose cash the MERCHANT took at the counter is
     * an ordinary, legitimate case. That mislabelling grants no authority the merchant lacked, is
     * now judged by the same evidence policy as any other label, and produces the same money -- so
     * what it costs is the accuracy of the collector-liability trail, not a wallet and no longer a
     * weaker rule. Detecting it would need a second attestation, which is the courier confirmation
     * surface this ruling already provides and cannot be made mandatory without closing the
     * merchant workflow the same ruling preserves.
     *
     * @return string|null a sentence naming the weakest pair, or null when the policy is monotonic
     */
    public static function evidencePolicyAsymmetry(): ?string
    {
        $selectable = CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES;

        if (count($selectable) < 2) {
            // Nothing to substitute BETWEEN. A door that writes one literal type cannot be played.
            return null;
        }

        $findings = [];

        foreach ($selectable as $claimed) {
            $claimedDigits = (int) config('cod.evidence_reference_digits.' . $claimed, 1);
            $claimedKinds = (array) config('cod.authoritative_evidence.' . $claimed, []);

            foreach (CodCollectionService::COLLECTOR_TYPES as $other) {
                if ($other === $claimed) {
                    continue;
                }

                $otherDigits = (int) config('cod.evidence_reference_digits.' . $other, 1);

                if ($claimedDigits < $otherDigits) {
                    $findings[] = sprintf(
                        'evidence_reference_digits.%s is %d while .%s is %d, and a caller may label '
                        . 'an event `%s`, so %d digits are not actually required of anybody',
                        $claimed, $claimedDigits, $other, $otherDigits, $claimed, $otherDigits
                    );
                }

                /*
                 * THE KINDS HALF IS THE SAME WEAKNESS IN A DIFFERENT SHAPE, and the asymmetry that
                 * matters is "a list exists for one and not for the other": an EMPTY cell means no
                 * kind is required at all, so a filled `courier` beside an empty `merchant` is
                 * escapable by relabelling. Two non-empty lists are NOT compared -- their contents
                 * are the owner's vocabulary for two different collectors and neither is weaker in
                 * any sense this code can judge.
                 */
                if ($claimedKinds === [] && (array) config('cod.authoritative_evidence.' . $other, []) !== []) {
                    $findings[] = sprintf(
                        'authoritative_evidence.%s is filled while .%s is empty, and a caller may '
                        . 'label an event `%s`, so that vocabulary is escapable by relabelling',
                        $other, $claimed, $claimed
                    );
                }
            }
        }

        if ($findings === []) {
            return null;
        }

        return 'the cash-collection evidence policy does not read as it is applied, because the '
            . 'collector type is caller-selectable at the merchant door (`J410` limb 2): '
            . implode('; ', $findings)
            . '. The money path is not weaker than the strictest of these cells -- '
            . 'CodSettlementRule::evidencePolicySubjects() judges a caller-chosen label against '
            . 'every label it could have been -- so raise the weaker cell to say what you mean, or '
            . 'accept that the stricter one governs every self-recorded collection.';
    }

    /**
     * WHOSE EVIDENCE POLICY GOVERNS THIS EVENT. `J410` LIMB 2, OWNER RULING 2026-12-04.
     *
     * =============================================================================================
     *  THE RULING, AND WHAT WAS STILL OPEN AFTER OPTION D
     * =============================================================================================
     *
     *     "Collector identity and type must be derived from authoritative authenticated identity,
     *      assignment and authorized collection context. Caller-selected strings must not determine
     *      which security or evidence policy applies. Complete the remaining limb consistently with
     *      `J270`. Preserve legitimate merchant-side pending collection recording without treating
     *      it as confirmed settlement."
     *
     * Option D (2026-12-03) closed the AUTHORITY half: naming a type cannot grant that type's
     * authority, because {@see self::collectorAuthorityRefusal()} reads the stored type and asks the
     * ORDER who the assigned courier is. The type also SELECTS WHICH EVIDENCE RULE APPLIES -- the
     * reference floor and the kinds vocabulary are both keyed on it -- and at the merchant door it
     * is request input. A filled `courier` cell beside an empty or lower `merchant` one therefore
     * required nothing of anybody.
     *
     * ON 2026-12-04 THAT WAS *REPORTED* ({@see self::evidencePolicyAsymmetry()}) AND THAT IS NOT
     * WHAT THE RULING ASKS FOR. A report on a committed file is configuration hygiene: it tells the
     * owner their cells are lopsided, and it says nothing at all about a row already in the table
     * under a configuration that has since changed -- and rows outliving a rule is the explicit
     * reason the kinds and floor checks exist on both sides of this workflow. The rule has to be in
     * the money path, and this method is it.
     *
     * =============================================================================================
     *  THE ANSWER: ONE TYPE WHEN IT WAS DERIVED, THE WHOLE SELECTABLE SET WHEN IT WAS CLAIMED
     * =============================================================================================
     *
     * {@see CodCollectionService::collectorTypeWasDerived()} answers from the (recorder kind,
     * collector type) pair, i.e. from WHICH DOOR wrote the row -- never from request input, since
     * neither door takes its recorder kind from its caller.
     *
     *   DERIVED (a courier confirming their own collection through
     *   `Api\CodCourierConfirmationController`, which reads no type at all)
     *       -> that collector's own cell, and nothing else. This is what preserves `J270`'s own
     *          reasoning that *"the three collectors are not alike"*: per-collector keying survives
     *          exactly where the type is trustworthy, so a merchant cell can never reach a courier.
     *
     *   CLAIMED (the merchant door, where the type is `$validated['collector_type']`)
     *       -> every type the caller could have named ({@see
     *          CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES}). The policy is then
     *          IDENTICAL for every claim, which is the whole of the ruling's second sentence: the
     *          string the caller typed cannot change which rule is applied to them.
     *
     * READ FROM THAT CONSTANT RATHER THAN LISTED AGAIN, so the day a door is narrowed this rule
     * relaxes by itself and cannot go stale in the direction that re-opens the hole -- the
     * duplicated-figure hazard CLAUDE.md records.
     *
     * =============================================================================================
     *  WHAT IT COSTS TODAY: NOTHING, MEASURED
     * =============================================================================================
     * All three `authoritative_evidence` cells ship empty and all three `evidence_reference_digits`
     * cells ship at 1, so the union is empty and the strictest floor is 1 -- byte-identical to the
     * behaviour before this change. The rule bites on the owner's own first asymmetric edit, which
     * is what they asked for, so no restriction is invented on a money path today.
     * `Tests\Unit\Commerce\CodEvidencePolicySubjectTest::
     * test_the_shipped_configuration_is_unchanged_by_this_rule` is that claim, in both directions.
     *
     * AND IT REFUSES TO *RECORD* NOTHING. A merchant may still report that a courier took the cash:
     * the row is written and sits in the collector-liability trail as pending, which is the ruling's
     * *"Preserve legitimate merchant-side pending collection recording without treating it as
     * confirmed settlement."* What changed is which evidence rule that row clears before any wallet
     * is credited.
     *
     * @param  object|array  $event
     * @return array<int, string> the collector types whose policy this event must satisfy
     */
    public static function evidencePolicySubjects($event): array
    {
        if (CodCollectionService::collectorTypeWasDerived($event)) {
            $type = strtolower(trim((string) (
                is_array($event) ? ($event['collector_type'] ?? '') : ($event->collector_type ?? '')
            )));

            return [$type];
        }

        return CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES;
    }

    /**
     * THE REFERENCE FLOOR THIS EVENT MUST CLEAR -- the STRICTEST of its subjects' cells.
     *
     * THE MAX, BECAUSE A FLOOR IS A FLOOR. Each cell says "for this collector, at least N digits".
     * When the caller picks the label, the only requirement that preserves every cell's intent and
     * is independent of their choice is the highest of them. The consequence is honest and is
     * documented at the key: `0` exempts a store only when it is said across the self-selectable
     * set, because exempting one cell while another requires digits IS the asymmetry a caller would
     * have reached for.
     *
     * A collector type with no cell reads the shipped default of 1 through `config()`, which is the
     * same fallback the single-cell version had.
     *
     * @param  object|array  $event
     */
    public static function governingReferenceDigits($event): int
    {
        $digits = [];

        foreach (self::evidencePolicySubjects($event) as $subject) {
            $digits[] = (int) config('cod.evidence_reference_digits.' . $subject, 1);
        }

        return $digits === [] ? 1 : max($digits);
    }

    /**
     * THE KINDS VOCABULARY THIS EVENT MUST MATCH -- the UNION of its subjects' cells.
     *
     * THE UNION AND NOT THE INTERSECTION, AND THE REASON IS MEASURED RATHER THAN ASSUMED.
     * Requiring every filled self-selectable vocabulary at once is unsatisfiable the moment two
     * cells name disjoint vocabularies: `courier: ['waybill']` beside `merchant: ['till receipt']`
     * would refuse every self-recorded collection for ever, which is the closure-by-disablement
     * `J57` refused in terms. The union requires evidence the owner has declared authoritative for
     * SOME collector they authorise, and it is the same requirement whatever the caller typed --
     * which is what the ruling asks for. It closes the asymmetry that mattered, *"a list exists for
     * one and not for the other"*: an empty cell can no longer mean "no kind is required at all"
     * while another cell is filled.
     *
     * TWO FILLED LISTS ARE STILL NOT COMPARED, which is {@see self::evidencePolicyAsymmetry()}'s
     * own reasoning: their contents are the owner's vocabulary for two different collectors and
     * neither is weaker in any sense this code can judge.
     *
     * AND THE ONE DIRECTION IN WHICH THIS *RELAXES* A CLAIMED EVENT, STATED BECAUSE A GUARD THAT
     * ONLY ADVERTISES ITS STRICT SIDE IS THE DOCBLOCK-ASSERTING-A-PROTECTION DEFECT AGAIN. With
     * BOTH cells filled -- `merchant: ['till receipt']`, `courier: ['waybill']` -- an event the
     * caller labelled `merchant` used to need a till receipt and may now be satisfied by a waybill.
     * That is deliberate and it is not a weakening of the control, because the LABEL is what is
     * untrustworthy: an event labelled `merchant` may really be the courier's collection, and
     * refusing a genuine waybill on it would refuse evidence the owner has declared authoritative.
     * What the union removes is the case that WAS a hole -- an empty cell meaning "no kind is
     * required at all" while another cell is filled. The asymmetric case gets strictly stricter,
     * the symmetric case is unchanged, and the both-filled case trades a requirement the caller
     * could choose for one they cannot. The reference floor is the MAX in every case, so a claimed
     * event never faces a lower floor than any collector's.
     * {@see \Tests\Unit\Commerce\CodEvidencePolicySubjectTest::test_two_filled_vocabularies_are_both_satisfiable}
     * is the measurement, and it asserts the refusal half too.
     *
     * @param  object|array  $event
     * @return array<int, string>
     */
    public static function governingEvidenceKinds($event): array
    {
        $kinds = [];

        foreach (self::evidencePolicySubjects($event) as $subject) {
            foreach ((array) config('cod.authoritative_evidence.' . $subject, []) as $kind) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    public static function evidenceCarriesATraceableReference($event): bool
    {
        $digits = self::governingReferenceDigits($event);

        if ($digits <= 0) {
            // The owner has exempted this collector. See that key's own comment.
            return true;
        }

        $evidence = trim((string) ($event->evidence ?? ''));

        return preg_match('/[0-9]{' . $digits . ',}/', $evidence) === 1;
    }

    /**
     * WHY THIS RECORDED COLLECTION IS NOT AUTHORITATIVE FOR SETTLEMENT, or null when it is.
     * `J270`, OWNER RULING 2026-12-03.
     *
     * =============================================================================================
     *  THE RULING, AND WHY IT IS OPTION D
     * =============================================================================================
     *
     *     "Collector identity: approve option D as the target policy, using the actual assigned
     *      courier or delivery company as part of identity resolution. ... Never trust a
     *      caller-selected collector type as authority. An assigned deliveryboy_id establishes
     *      expected assignment, not proof that cash has been collected. Where required, implement
     *      the missing authorized courier confirmation surface. ... An unconfirmed collection may
     *      remain pending, but must not be represented as settled. No wallet credit or financial
     *      settlement without authoritative evidence. Prevent replay, duplicate collection,
     *      cross-tenant attribution and collector-type substitution. Preserve J410."
     *
     * Option D is the fourth row of
     * `docs/development/phase-4/PHASE-04-J410-COD-COLLECTOR-SUBJECT.md`'s table, recorded there as
     * *"the strongest, and the largest: it needs a driver-side recording surface, which is a
     * product increment rather than a rule."* That surface is
     * {@see \App\Http\Controllers\Api\CodCourierConfirmationController}, built in the same change
     * because the ruling says *"Where required, implement the missing authorized courier
     * confirmation surface."*
     *
     * =============================================================================================
     *  WHAT THIS IS NOT: IT IS NOT A REFUSAL TO RECORD
     * =============================================================================================
     *
     * `CodCollectionService::refusalFor()` still accepts a merchant-entered courier event. That is
     * the ruling's *"An unconfirmed collection may remain pending, but must not be represented as
     * settled"*: the event is written, it is in the collector-liability trail the 2026-10-24
     * decision asks to preserve, and it reads as pending because THIS method refuses the credit.
     * Refusing to record it would destroy the trail and close the merchant's only way to report
     * what a courier told them.
     *
     * =============================================================================================
     *  THE THREE ARMS
     * =============================================================================================
     *
     * `merchant` -- *"authorized merchant-side collection confirmation with traceable evidence
     *      reference."* A panel principal attesting their own store's collection is what the owner
     *      authorises, so the recorder must be a `user`; that the collector belongs to this order's
     *      store was already proved at recording by
     *      `CodCollectionService::collectorDoesNotBelongToThisStore()`.
     *
     * `courier` -- *"confirmation attributable to the authenticated and authorized courier actually
     *      assigned to the order."* Three conditions, two refusals: the recorder is a `deliveryboy`
     *      AND is the collector named, and that collector is the courier `orders.deliveryboy_id`
     *      names. The ruling's own caution that an assignment *"establishes expected assignment,
     *      not proof that cash has been collected"* is why the assignment is a NECESSARY condition
     *      here and never a sufficient one: no amount of assignment settles anything without the
     *      courier's own confirmation.
     *
     * `delivery_company` -- *"authoritative collection/settlement evidence from the verified company
     *      or approved integration."* `config('cod.settling_collectors.delivery_company')` ships
     *      false because neither exists; see that key's own comment.
     *
     * =============================================================================================
     *  REASSIGNMENT, WHICH THE RULING NAMES AND WHICH THIS RULE DOES NOT BREAK
     * =============================================================================================
     *
     * *"Preserve legitimate merchant collection, reassignment and delivery-company workflows
     * through explicit audited rules."* The assignment read here is the order's CURRENT one, and
     * this schema keeps no assignment history -- `OrderController`'s assign door DELETES and
     * re-inserts the commission row on a change, so there is nowhere to look up a previous
     * assignment, and inventing a history table would be a schema increment this ruling does not
     * authorise. So the explicit rule is: **a courier confirmation settles while that courier is
     * the assigned one.** Where an order is reassigned after collection, the merchant-side path is
     * open and is the one the owner authorises for exactly this case, and the courier's own event
     * stays in the trail as pending rather than being deleted. Stated here, and pinned, rather than
     * discovered later.
     *
     * =============================================================================================
     *  WHAT PREVENTS THE FOUR THINGS THE RULING NAMES, SINCE NOT ALL OF THEM ARE THIS METHOD
     * =============================================================================================
     *
     *   replay / duplicate collection  the draft's `unique('order_id')`. A second confirmation is a
     *                                  refused write, not a second credit, and both doors report it.
     *   cross-tenant attribution       `collectorDoesNotBelongToThisStore()` at the write, with the
     *                                  `store_id` taken from the policy-vouched ORDER; and the
     *                                  settlement read is keyed on `order_id` AND `store_id`.
     *   collector-type substitution    this method, plus the courier door taking no collector type
     *                                  from its caller at all.
     *
     * @param  object  $event  a row from `cod_collection_events`
     * @param  \App\Models\Order|object|null  $order
     */
    public static function collectorAuthorityRefusal($event, $order): ?string
    {
        $type = strtolower(trim((string) ($event->collector_type ?? '')));

        /*
         * `J410` LIMB 2 IS CLOSED AND NOT BY THIS METHOD -- so what this one answers, and what it
         * does not, is worth stating where the type is first read (F4 of the independent review,
         * 2026-12-03; limb closed 2026-12-04 under the owner's ruling of that date).
         *
         * THIS METHOD ANSWERS AUTHORITY. The type is read from the STORED row and what it unlocks
         * is decided by configuration and by the ORDER, so naming a type cannot grant the authority
         * of that type: a claimed `courier` still has to be the assigned courier's own confirmation
         * and a claimed `delivery_company` still has no implemented arm. `J410` is preserved -- this
         * adds conditions and removes none.
         *
         * THE TYPE ALSO SELECTS WHICH *EVIDENCE RULE* APPLIES, and that was the open limb: at the
         * merchant door the type is request input, so a six-digit `courier` floor beside a
         * one-digit `merchant` one required six digits of nobody (the config header suggested
         * exactly that configuration), and a filled `authoritative_evidence.courier` was escapable
         * the same way. {@see self::evidencePolicySubjects()} closes it: a label the caller chose is
         * judged against every label they could have chosen, so the policy applied is the same
         * whatever they typed -- the ruling's *"Caller-selected strings must not determine which
         * security or evidence policy applies."*
         *
         * WHAT REMAINS, NAMED RATHER THAN DESCRIBED AS CLOSED: a merchant whose courier took the
         * cash may still RECORD it as a `merchant` collection. It grants no authority they lacked,
         * is now judged by the same evidence rule as any other label, and produces the same money,
         * so it costs the accuracy of the collector-liability trail. Detecting it would need a
         * second attestation -- the courier confirmation surface this ruling provides -- which
         * cannot be made mandatory without closing the merchant workflow the same ruling preserves
         * (*"Preserve legitimate merchant-side pending collection recording"*).
         */
        if (! (bool) config('cod.settling_collectors.' . $type, false)) {
            return self::REASON_COLLECTOR_CANNOT_SETTLE;
        }

        $recorder = strtolower(trim((string) ($event->recorded_by_type ?? '')));

        if (! in_array($recorder, CodCollectionService::RECORDER_TYPES, true)) {
            return self::REASON_RECORDER_UNKNOWN;
        }

        if ($type === 'courier') {
            $recordedBy = (int) ($event->recorded_by ?? 0);
            $collectorId = (int) ($event->collector_id ?? 0);

            if ($recorder !== 'deliveryboy' || $recordedBy <= 0 || $recordedBy !== $collectorId) {
                return self::REASON_COURIER_NOT_SELF_CONFIRMED;
            }

            $assigned = (int) ($order->deliveryboy_id ?? 0);

            if ($assigned <= 0 || $assigned !== $collectorId) {
                return self::REASON_COURIER_NOT_ASSIGNED;
            }

            return null;
        }

        /*
         * AND THE REMAINING ARM IS ENUMERATED RATHER THAN FALLEN INTO. THIS WAS A FALL-THROUGH AND
         * AN INDEPENDENT REVIEW CALLED IT (F3, 2026-12-03); IT IS THE ONE DEFECT THAT REVIEW FOUND
         * IN THE MONEY LOGIC, AND IT IS WORTH READING WHY IT WAS INVISIBLE.
         *
         * WHAT IT WAS. The courier arm returned above, and everything else reached `if ($recorder
         * !== 'user')` -- so the merchant rule applied to ANY collector type that had passed the
         * `settling_collectors` gate. Today only `merchant` can, because `delivery_company` ships
         * `false`. **The config file's own header tells the next person to flip exactly that cell**
         * -- *"FLIP THIS CELL, do not special-case it in code"* -- and nothing enforced the other
         * half of that sentence. Flipping only the boolean would have made a MERCHANT-entered
         * `delivery_company` event settle through the merchant arm: `CodCollectionController` takes
         * `collector_type` from the request, `collectorDoesNotBelongToThisStore()` returns null for
         * `delivery_company` by design (there is no table to resolve against), so a merchant could
         * have typed a receipt number and credited their own wallet on an event the ruling requires
         * *"authoritative collection/settlement evidence from the verified company or approved
         * integration"* for. The refusal SENTENCE was wrong in the same arm too: a courier-entered
         * `delivery_company` event would have been told *"a merchant collection must be confirmed
         * from the merchant panel"*.
         *
         * WHY NO TEST WOULD HAVE CAUGHT IT. The hole opens only when a config cell changes, so
         * every assertion against the shipped configuration passes, and the change that opens it is
         * a one-word edit in a file whose comment recommends it. That is a latent defect with a
         * written invitation attached.
         *
         * AND THE ARGUMENT FOR ENUMERATING IS ALREADY IN THIS CODEBASE, THREE METHODS AWAY:
         * `CodCollectionService::collectorDoesNotBelongToThisStore()` says *"the three arms are
         * enumerated rather than fallen through ... the safe set is the thing to enumerate"* and
         * does it. CLAUDE.md states the general rule twice. This method had the reasoning available
         * and did not apply it.
         *
         * A MERCHANT COLLECTION IS A PANEL PRINCIPAL'S ATTESTATION, so a courier cannot enter one.
         * Not currently reachable -- the courier door writes `collector_type = 'courier'` as a
         * literal and takes none from its caller -- but the rule belongs where the authority is
         * decided and not only in the door that happens to be today's only writer. Its own refusal
         * rather than the courier one, because "a courier collection must be confirmed by that
         * courier" would be a false sentence about an event that is not a courier collection.
         */
        if ($type !== 'merchant') {
            return self::REASON_COLLECTOR_CANNOT_SETTLE;
        }

        if ($recorder !== 'user') {
            return self::REASON_MERCHANT_NOT_PANEL_CONFIRMED;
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

        $reason = self::refusalForCredit($order);

        if ($reason === null) {
            return null;
        }

        /*
         * THE SENTENCE FOLLOWS THE REASON -- `J270`. See {@see self::RECORDED_BUT_NOT_AUTHORITATIVE}
         * for why this is an enumeration with the vaguer sentence as the default, and for the two
         * older reasons deliberately left out of it.
         *
         * THE REASON ITSELF IS STILL NOT SHOWN TO THE MERCHANT, which is unchanged and is on
         * purpose: these strings say which rule refused, and at this door that is information
         * about another principal's conduct (which courier is assigned, whether they have
         * confirmed). The reason is logged at every refusal site -- `OrderFinancialService`'s two
         * credit guards both log it with the order and store -- so an operator can answer the
         * merchant's question without the door publishing it.
         */
        return in_array($reason, self::RECORDED_BUT_NOT_AUTHORITATIVE, true)
            ? (string) __(self::MESSAGE_CONFIRMATION_PENDING)
            : (string) __(self::MESSAGE_EVIDENCE_REQUIRED);
    }

    /**
     * Is this event's evidence of a kind the owner has declared authoritative for its collector?
     *
     * TRUE WHEN THE CELL IS EMPTY. An empty cell means the owner has taken no narrowing decision,
     * so the approved minimum applies: the evidence must be present, which
     * `CodCollectionService::rejectionReason()` has already enforced before any row exists.
     * Returning false here instead would make the workflow inert and withhold a credit the
     * 2026-10-24 decision authorises — the closure-by-disablement `J57` refused.
     *
     * **THIS SENTENCE SAID "which is the whole of `J270`" AND IT IS NOT, NOW THAT `J270` IS
     * ANSWERED.** The 2026-12-03 ruling left these cells empty on purpose and answered two other
     * questions instead: whether the evidence is a traceable REFERENCE
     * ({@see self::evidenceCarriesATraceableReference()}) and whether it is ATTRIBUTABLE to someone
     * who could attest it ({@see self::collectorAuthorityRefusal()}). This method is a third,
     * narrower question and is unchanged by the ruling — which is why the ruling's arrival must not
     * be read as making it stricter.
     *
     * THE MATCH IS A SUBSTRING, CASE-FOLDED, because the evidence column is free text by the
     * draft schema's own design ("A photo reference, a signature id, a receipt number, whatever
     * the store uses") and a merchant typing `Signed delivery note 4471` must match a configured
     * kind `signed delivery note`. An exact-equality rule would refuse every real-world value and
     * the owner's decision would arrive already broken.
     */
    public static function evidenceIsAuthoritative($event): bool
    {
        $kinds = self::governingEvidenceKinds($event);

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
