<?php

namespace App\Support\Orders;

use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Services\PaymentVerificationService;

/**
 * `P04-FL-03` — THE AUTHORITATIVE COD COLLECTION STATE OF ONE ORDER, AS A CLIENT MAY SEE IT.
 * =================================================================================================
 *
 * THE OWNER'S APPROVAL OF 2026-12-05, verbatim, because every decision below is in it:
 *
 *     "Approve the additive public API change. Expose the authoritative COD collection state through
 *      the existing authorized order-detail endpoint. Use the existing Flutter COD model and
 *      repository integration. Complete the full server-to-client round trip. A merchant must be
 *      able to reopen an order and see its actual recorded collection status. Distinguish pending
 *      evidence, verified collection and settlement where applicable. Preserve tenant isolation and
 *      authorization. Do not expose unnecessary sensitive evidence or collector data. Maintain
 *      backward compatibility with existing clients. Do not introduce a 401 response that
 *      incorrectly forces the shipped app to log out."
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS BROKEN, AND THE SHIPPED APP SAID SO IN ITS OWN SOURCE
 * -------------------------------------------------------------------------------------------------
 *
 * The admin app's `OrderController.lastCodCollection` carried this as a disclosure:
 * *"`api/admin/vieworder` carries no key about a cash collection ... so there is nothing to re-read
 * and this is forgotten when the app restarts or the merchant opens another order."* A merchant
 * recorded a collection, closed the order and reopened it to a blank form — and the natural reading
 * of a blank form is that the first attempt did not take. Against the owner's ruling that *"an
 * unconfirmed collection may remain pending, but must not be represented as settled"*, a blank form
 * represents a pending collection as nothing at all.
 *
 * -------------------------------------------------------------------------------------------------
 *  A PROJECTION, NOT A SECOND RULE — AND THAT IS THE WHOLE DESIGN CONSTRAINT
 * -------------------------------------------------------------------------------------------------
 *
 * **NOTHING HERE DECIDES ANYTHING ABOUT MONEY.** `settles` is `CodSettlementRule::refusalForCredit()`
 * answering null, the event is {@see CodCollectionService::verifiedCollectionFor()}'s single read,
 * "is this COD" is `PaymentVerificationService::isCashOnDelivery()` and "is it paid" is that
 * service's own `STATUS_PAID`. Four questions, four existing answers, no copies.
 *
 * That is not tidiness. A second definition of "does this collection settle" on a READ path is the
 * shape this codebase has already been bitten by twice — a read path that allows what the write path
 * forbids (F157/F160), and `CodSettlementRule`'s own note that *"a check that can never disagree
 * with the one before it is a trap, not depth"*. If this class computed `settles` itself, a client
 * could be told the order may be marked paid while the door refuses it, and the merchant would be
 * stuck in a loop the product cannot explain.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY SIX STATES AND NOT A BOOLEAN PAIR
 * -------------------------------------------------------------------------------------------------
 *
 * The owner names three facts — *"pending evidence, verified collection and settlement"* — and the
 * app's next action differs for each, so a boolean cannot carry them. Three more exist because the
 * product really has them and collapsing any one of them into another would make the app lie:
 *
 *   {@see NOT_APPLICABLE}        not a cash-on-delivery order. The gateway holds the money and there
 *                                is no cash to collect. **Not the same as "nothing recorded"**: a
 *                                client that read silence as "awaiting collection" would print a
 *                                cash prompt on a card order.
 *   {@see UNAVAILABLE}           cash on delivery, and this environment has not run the
 *                                `cod_collection_events` migration. The authorisation of 2026-12-04
 *                                says *"No production execution is authorized"*, so production IS
 *                                this state. **Not the same as "awaiting collection"**: there is no
 *                                door to record one, so telling the merchant to record it would be
 *                                the closure-by-disablement `J57` refused, with the refusal moved
 *                                into the client.
 *   {@see AWAITING_COLLECTION}   the owner's *pending evidence*. Nothing recorded, and the door is
 *                                open.
 *   {@see PENDING_CONFIRMATION}  recorded and NOT settling — the owner's *"may remain pending"*. A
 *                                merchant-entered courier collection waiting for that courier's own
 *                                confirmation is the live case.
 *   {@see COLLECTION_VERIFIED}   the owner's *verified collection*. An authoritative event exists
 *                                and the order may now be marked paid.
 *   {@see SETTLED}               the owner's *settlement*. The collection settles AND the order is
 *                                recorded paid. **Not the same as a verified collection**: recording
 *                                a collection is deliberately not a settlement (owner decision
 *                                `D-06`), so the app cannot tell a merchant whether their remaining
 *                                action is "mark paid" or "nothing" unless the two are distinct.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS DELIBERATELY NOT PUBLISHED
 * -------------------------------------------------------------------------------------------------
 *
 * *"Do not expose unnecessary sensitive evidence or collector data."* Three columns of the row are
 * read here and none of them is sent:
 *
 *   `evidence`     FREE TEXT A MERCHANT TYPES, and the field settlement is decided on. The app needs
 *                  to know a collection exists, not what was written on the receipt. It is also the
 *                  one field with an `XSS::PRESERVED_KEYS` exemption, asserted never to be rendered
 *                  raw by `CodEvidenceIsNeverRenderedRawTest` — publishing it to a client would put
 *                  a second renderer outside that assertion's reach, in another repository.
 *   `collector_id` NAMES A PERSON — a `users` row or a `delivery_boys` row. The merchant needs to
 *                  know WHAT KIND of collector took the cash, which is what drives their next step;
 *                  WHICH one is the collector-liability trail, which belongs in the panel and the
 *                  logs rather than on an order-detail payload.
 *   `recorded_by`  the same, for whoever typed it in. Its KIND is published only indirectly, as the
 *                  attribution below, because that is a statement about the EVENT's provenance and
 *                  not about a person.
 *
 * -------------------------------------------------------------------------------------------------
 *  `J410` — THE ATTRIBUTION, WHICH IS THE RESIDUAL THAT RULING NAMED RATHER THAN CLOSED
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's ruling of 2026-12-04 closed the half that code can close: *"Caller-selected strings
 * must not determine which security or evidence policy applies"*, which
 * {@see CodSettlementRule::evidencePolicySubjects()} implements. The register names what remained:
 * *"a merchant whose courier took the cash can still record it as a `merchant` collection ... so the
 * cost is the accuracy of the collector-liability trail. Detecting it needs a second attestation."*
 *
 * **NOTHING CAN DETECT THE MISLABELLING. THE PROVENANCE OF THE LABEL IS NOT A GUESS.** It is
 * {@see CodCollectionService::collectorTypeWasDerived()}, which until now had no reader outside the
 * evidence-policy rule: the pair `(recorded_by_type, collector_type)` says whether the platform
 * WROTE the type or a caller CHOSE it, because the courier door writes both halves as literals and
 * the merchant door takes the type from its request.
 *
 * So the state carries {@see ATTRIBUTION_CONFIRMED} for a collection the platform derived and
 * {@see ATTRIBUTION_REPORTED} for one the merchant labelled — which stops the app presenting a
 * self-attested courier collection as a courier confirmation. It adds no restriction and moves no
 * money; it makes the trail's accuracy visible where it was invisible.
 *
 * IT FAILS CLOSED ON `reported`, matching `collectorTypeWasDerived()`'s own direction: an event whose
 * provenance cannot be established is the merchant's word rather than the platform's finding.
 *
 * @see \App\Http\Controllers\Api\DashboardController::ViewOrder()  the only caller
 * @see \Tests\Contract\CodCollectionStateContractTest              the contract, driven over HTTP
 */
final class CodCollectionState
{
    /** Not a cash-on-delivery order, so there is no cash collection to speak of. */
    public const NOT_APPLICABLE = 'not_applicable';

    /** Cash on delivery, and this environment has not run the collection-events migration. */
    public const UNAVAILABLE = 'unavailable';

    /** The owner's *pending evidence*: nothing recorded, and the recording door is open. */
    public const AWAITING_COLLECTION = 'awaiting_collection';

    /** Recorded and not settling — the owner's *"may remain pending"*. */
    public const PENDING_CONFIRMATION = 'pending_confirmation';

    /** The owner's *verified collection*: an authoritative event, and the order may be marked paid. */
    public const COLLECTION_VERIFIED = 'collection_verified';

    /** The owner's *settlement*: the collection settles and the order is recorded paid. */
    public const SETTLED = 'settled';

    /** `J410`: the platform wrote this collector type; no caller chose it. */
    public const ATTRIBUTION_CONFIRMED = 'confirmed';

    /** `J410`: a caller labelled this collection. The label is their word, not a platform finding. */
    public const ATTRIBUTION_REPORTED = 'reported';

    /**
     * THE MERCHANT-FACING SENTENCE FOR EACH STATE, keyed by state.
     *
     * ENGLISH PHRASES AS TRANSLATION KEYS, which is how `FulfilmentStage::label()` and the rest of
     * this family work: `resources/lang/{en,ar}.json` carry them and `trans()` resolves them in the
     * MERCHANT's own language rather than the application default — this API never runs `SetLocate`,
     * so a bare `__()` would answer in whatever the server's locale happens to be.
     *
     * @var array<string, string>
     */
    private const PHRASES = [
        self::NOT_APPLICABLE => 'This order was not paid in cash on delivery.',
        self::UNAVAILABLE => 'Cash collection recording is not available yet.',
        self::AWAITING_COLLECTION => 'No cash collection has been recorded for this order yet.',
        self::PENDING_CONFIRMATION => 'A cash collection is recorded and is waiting to be confirmed.',
        self::COLLECTION_VERIFIED => 'The cash collection is recorded and confirmed.',
        self::SETTLED => 'The cash collection is confirmed and this order is settled.',
    ];

    /**
     * THE COLLECTOR'S KIND, as a merchant-facing name.
     *
     * The three of `CodCollectionService::COLLECTOR_TYPES` and no fourth: an unrecognised value
     * falls back to the raw string rather than to an invented label, which is what
     * `FulfilmentStage::label()` does for the same reason — a label is a claim and an unknown value
     * is not a thing to make a claim about.
     *
     * @var array<string, string>
     */
    private const COLLECTOR_PHRASES = [
        'merchant' => 'The store',
        'courier' => 'The delivery driver',
        'delivery_company' => 'The delivery company',
    ];

    /**
     * EVERY KEY THIS CLASS PUTS ON A PAYLOAD.
     *
     * Published so a test and a reader can enumerate them without parsing {@see fields()}. The
     * contract test declares its own copy as literals DELIBERATELY and does not read this constant:
     * a list derived from the implementation agrees with it by construction, so an undeclared new
     * key would pass. Two lists is the right number here, and `test_the_added_keys_are_exactly_the
     * _declared_ten` is what keeps them equal.
     *
     * @var list<string>
     */
    public const KEYS = [
        'cod_collection_state',
        'cod_collection_state_label',
        'cod_collection_recording_available',
        'cod_collection_settles',
        'cod_collection_settlement_pending_reason',
        'cod_collection_amount',
        'cod_collection_collected_at',
        'cod_collector_type',
        'cod_collector_type_label',
        'cod_collector_attribution',
    ];

    /**
     * The additive block for an order-detail payload.
     *
     * **THE ORDER IS THE CALLER'S AUTHORISED ONE AND ITS `store_id` IS THE ORDER ROW'S OWN.** There
     * is no `$storeId` parameter and there must not be: a tenant predicate built from caller-supplied
     * input only compares the caller's own two values, which CLAUDE.md records as having produced
     * four separate defects. `CodCollectionService::verifiedCollectionFor()` reads
     * `$order->store_id`, and `DashboardController::ViewOrder()` has already proved the caller owns
     * that store and fetched the order with a `where('store_id', ...)` predicate.
     *
     * **EVERY KEY IS ALWAYS PRESENT**, whatever the state. A client that branched on key presence
     * would read an absent key as a fact — the reason ORD-008's four keys are present for an
     * unstaged order too, and the reason this is a projection of six states rather than a block that
     * appears when there is something to say.
     *
     * @param  \App\Models\Order|object|null  $order
     * @param  string|null  $locale  the merchant's own language; defaults to the request's
     * @return array<string, mixed>
     */
    public static function fields($order, ?string $locale = null): array
    {
        $locale = $locale ?: \App\Support\Api\OrderStatusContract::localeForRequest();

        $state = self::NOT_APPLICABLE;
        $event = null;
        $settles = false;
        $pendingReason = null;

        $verification = app(PaymentVerificationService::class);
        $paymentType = $order === null ? null : ($order->payment_type ?? null);

        $isCod = $order !== null && $verification->isCashOnDelivery(
            $paymentType === null ? null : (string) $paymentType
        );

        /*
         * THE MECHANISM IS ASKED THROUGH THE SAME PREDICATE BOTH DOORS USE, not through a second
         * `Schema::hasTable()`. `GAP-1409`'s authorisation requires recording and enforcement to
         * *"become available coherently"*, and a read surface answering a THIRD predicate is how
         * the three drift apart — `CodMechanismCoherenceTest` asserts the two doors are one switch,
         * and this makes the client's view the same switch rather than a lookalike.
         */
        $recordingAvailable = CodSettlementRule::mechanismIsAvailable();

        if ($isCod) {
            if (! $recordingAvailable) {
                $state = self::UNAVAILABLE;
            } else {
                $event = app(CodCollectionService::class)->verifiedCollectionFor($order);

                if ($event === null) {
                    $state = self::AWAITING_COLLECTION;
                } else {
                    /*
                     * THE SETTLEMENT ANSWER IS THE CREDIT RULE'S OWN, ASKED ONCE. A `null` refusal
                     * is "this order's recorded collection settles it", which is exactly what
                     * `Api\CodCollectionRecordingController::store()` publishes as `settles` — so
                     * the two endpoints answer the same vocabulary about the same order, and a
                     * client needs no second interpretation.
                     */
                    $pendingReason = CodSettlementRule::refusalForCredit($order);
                    $settles = $pendingReason === null;

                    $state = $settles
                        ? (self::isRecordedPaid($order, $verification) ? self::SETTLED : self::COLLECTION_VERIFIED)
                        : self::PENDING_CONFIRMATION;
                }
            }
        }

        $collectorType = $event === null
            ? null
            : strtolower(trim((string) ($event->collector_type ?? '')));

        if ($collectorType === '') {
            $collectorType = null;
        }

        return [
            'cod_collection_state' => $state,
            'cod_collection_state_label' => self::label($state, $locale),
            'cod_collection_recording_available' => $isCod && $recordingAvailable,
            'cod_collection_settles' => $settles,
            'cod_collection_settlement_pending_reason' => $pendingReason,
            /*
             * FORMATTED TO TWO PLACES AS A STRING, matching what `ViewOrder()` already does to
             * `final_price` and its six siblings on this very payload. The app's own
             * `CodCollectionRequest.amount` is a String for the same reason the money fields are:
             * re-rounding money in a client is the client inventing a figure.
             */
            'cod_collection_amount' => $event === null
                ? null
                : number_format((float) ($event->amount ?? 0), 2, '.', ''),
            /*
             * AS STORED, which is `date('Y-m-d H:i:s', ...)` in the application timezone — the same
             * shape `fulfilment_picked_at` and `fulfilment_packed_at` are published in on this
             * payload. NOT re-serialised to ISO-8601 here: the two fulfilment keys set the
             * precedent, the Flutter client already parses that shape for them, and a third
             * datetime format on one payload is a thing for a client to get wrong.
             */
            'cod_collection_collected_at' => $event === null
                ? null
                : ($event->collected_at === null ? null : (string) $event->collected_at),
            'cod_collector_type' => $collectorType,
            'cod_collector_type_label' => $collectorType === null
                ? null
                : self::collectorLabel($collectorType, $locale),
            'cod_collector_attribution' => $event === null
                ? null
                : (CodCollectionService::collectorTypeWasDerived($event)
                    ? self::ATTRIBUTION_CONFIRMED
                    : self::ATTRIBUTION_REPORTED),
        ];
    }

    /**
     * Is this order RECORDED as paid?
     *
     * Asked through `PaymentVerificationService`'s own constant and a case-insensitive comparison,
     * because `orders.payment_status` is free-ish text in this schema and
     * `PaymentStatusNormalizationTest` exists for the spellings it really holds. It is a question
     * about the COLUMN and not about whether money moved — the wallet is
     * `OrderFinancialService`'s business and this class decides nothing about it.
     *
     * @param  \App\Models\Order|object  $order
     */
    private static function isRecordedPaid($order, PaymentVerificationService $verification): bool
    {
        return strcasecmp(
            trim((string) ($order->payment_status ?? '')),
            PaymentVerificationService::STATUS_PAID
        ) === 0;
    }

    /** The merchant-facing sentence for a state, in the merchant's own language. */
    public static function label(string $state, ?string $locale = null): string
    {
        $phrase = self::PHRASES[$state] ?? '';

        if ($phrase === '') {
            return (string) trans(
                'That cash collection state is not recognised.',
                [],
                $locale ?: app()->getLocale()
            );
        }

        $translated = trans($phrase, [], $locale ?: app()->getLocale());

        return is_string($translated) ? $translated : $phrase;
    }

    /** The merchant-facing name of a collector kind, in the merchant's own language. */
    public static function collectorLabel(string $type, ?string $locale = null): string
    {
        $phrase = self::COLLECTOR_PHRASES[$type] ?? '';

        if ($phrase === '') {
            /* An unknown kind is echoed, not labelled. A label would be a claim about it. */
            return $type;
        }

        $translated = trans($phrase, [], $locale ?: app()->getLocale());

        return is_string($translated) ? $translated : $phrase;
    }
}
