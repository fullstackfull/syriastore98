<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
use App\Support\Commerce\OfferedPaymentRail;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE PLACE A GATEWAY IS ACTUALLY ASKED TO GIVE MONEY BACK — `P04-P6-05`.
 * =================================================================================================
 *
 * Before this class the refund rail was complete except for its middle: {@see RefundDriver} stated
 * the contract, {@see RefundDriverRegistry} decided which gateways have one,
 * {@see RefundOutcome} made *"refunded without evidence"* unexpressible, and
 * `RefundIntegrityService::settlementStatusFor()` was wired as the gate that reads an outcome — and
 * **the live caller passed `null`**, with a comment saying so, because no driver existed. This is
 * what turns that `null` into a provider's answer.
 *
 * IT IS NOT A SECOND REFUND PATH, AND THAT IS A DESIGN CONSTRAINT RATHER THAN A PREFERENCE. The
 * owner's directive forbids a parallel commerce or accounting engine, and everything financial here
 * already exists: the ENTITLEMENT CAP is `RefundIntegrityService::refundEntitlementLimit()` and has
 * already been applied to the figure handed in; the STATUS DECISION is
 * `settlementStatusFor()`'s and is made by the caller after this returns; the LEDGER REVERSAL is
 * `OrderFinancialService`'s, hanging off that status. This class decides nothing about money. It
 * resolves a driver, converts the amount into the provider's unit, derives an idempotency key,
 * asks, and hands back what it was told.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE CALLER STILL DECIDES, AND WHY THAT ORDER MATTERS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `settlementStatusFor()` enforces four conditions, two of which compare the provider's settled
 * figure and currency with what was asked. If this class wrote the status itself, those comparisons
 * would be made by the same code that produced the figures and would be vacuous. So the outcome
 * travels OUT of here and the gate stays where it is — which also means every existing assertion
 * about that gate still describes the live path.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * MINOR UNITS: `GAP-1116`'s PREMISE, CHECKED RATHER THAN INHERITED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The caller computed its expected figure as `(int) round($amount * 100)` and said in a comment
 * that this *"ASSUMES A TWO-DECIMAL CURRENCY, AND THAT IS A PREMISE THE FIRST DRIVER MUST CHECK
 * RATHER THAN INHERIT. ISO 4217 has zero-decimal currencies (JPY, KRW, VND) ... for which this
 * figure is wrong by a factor of 100"*. It was inert while no driver existed. It is not inert now:
 * the figure is compared with what Stripe settled, so on a JPY order a correct refund would have
 * been recorded as a disagreement and left at `Accept`.
 *
 * {@see minorUnitsFor()} is therefore the ONE conversion, used both for the provider call and for
 * the caller's expectation, and for Stripe it is {@see StripeMoney} — which already holds that
 * zero-decimal list for the CHARGING path, so the rail reuses the project's own list rather than
 * restating it. For any other payment type the inherited `* 100` is kept EXACTLY as it was, because
 * changing an untested assumption for a gateway with no driver would be a change nothing can
 * verify.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE IDEMPOTENCY KEY IS DERIVED FROM DURABLE PLATFORM DATA AND NOTHING ELSE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver` rule 2: *"`order_refunds.id` + `order_id` + the amount in minor units is the whole
 * of the identity; nothing in it comes from request input."* So a double-clicked button, a replayed
 * POST and a retry after a timeout are ONE refund at the provider — the only layer that can
 * actually enforce that, because this server cannot undo a call Stripe has already accepted.
 *
 * THE AMOUNT IS IN THE KEY ON PURPOSE, and it is the half a reader is most likely to want removed.
 * Two refunds of DIFFERENT amounts against one refund row are two distinct instructions and must
 * both be able to reach the provider; a key without the amount would silently make the second one
 * return the first one's result. A key WITH it means the same instruction twice is one refund,
 * which is the property rule 2 asks for.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS RECORDED, AND WHERE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `order_refunds` has no column for a provider reference — measured from its model's `$fillable` and
 * its migration — and inventing one for this is not needed: `order_gateway_references` is *"the
 * platform's only durable record of what a gateway said"* and already carries a store, a gateway
 * label, a reference and the order. A settled refund records the provider's reference there under
 * the label {@see refundGatewayLabelFor()} gives for that gateway, bound to the order, with
 * `capture_state = confirmed`, because for a REFUND reference the provider really has confirmed it
 * — that is what `succeeded` means to Stripe and what a named refund or void transaction means to
 * Braintree, and it is the one place in this rail where `confirmed` is a true statement.
 *
 * IT IS A SEPARATE LABEL FROM THE CAPTURE'S, deliberately: `stripe` means *"money came in under
 * this reference"* and `stripe-refund` means *"money went back out under this one"*. One label for
 * both would make the two indistinguishable in a table whose whole purpose is to say what a gateway
 * did. A bound row never reaches `GatewayReference::unreconciled()`, so the merchant's *"a capture
 * produced no order"* queue is unaffected.
 *
 * **THE LABEL IS PER GATEWAY, AND IT WAS A CONSTANT UNTIL THE SECOND RAIL LANDED.** While Stripe
 * was the only driver, {@see REFUND_GATEWAY} was `'stripe-refund'` and that was true by
 * coincidence. With a second driver registered, a hardcoded label would have recorded **a Braintree
 * refund transaction id under `stripe-refund`** — a row stating that money went back through
 * Stripe when it went back through Braintree, in the one table this platform has for saying what a
 * gateway did, and `order_gateway_references`' unique `(store_id, gateway, reference)` would not
 * have objected because the references differ. It is a derived label now, the constant is kept
 * pointing at Stripe's so existing readers and rows are unaffected, and
 * `BraintreeGatewayRefundTest` asserts a Braintree refund is recorded under `braintree-refund` and
 * that NO `stripe-refund` row appears for it.
 */
class GatewayRefundExecutor
{
    /**
     * The suffix a refund's own provider reference is recorded under, after the gateway's own name.
     * See the class note on why this is derived per gateway rather than fixed.
     */
    public const REFUND_LABEL_SUFFIX = '-refund';

    /**
     * Stripe's refund label, kept as a named constant because callers and documents already cite
     * it. It is no longer THE label — see {@see refundGatewayLabelFor()}.
     */
    public const REFUND_GATEWAY = 'stripe' . self::REFUND_LABEL_SUFFIX;

    /**
     * Gateways whose amounts are the currency's ISO 4217 minor units, so the conversion is
     * `StripeMoney`'s rather than the inherited `* 100`.
     *
     * A LIST OF THE ONES THAT ARE RIGHT, not of the ones that are wrong: every payment type with no
     * driver keeps the premise it has always had, and a gateway joins this list in the same change
     * that gives it a driver. Every member has its conversions pinned in both directions by its own
     * test. (This sentence said "Both members" while there were two; the count is deliberately not
     * restated here now, because a figure in prose beside the array it describes is the duplicated
     * figure CLAUDE.md §3 records — the array is the statement.)
     *
     * @var list<string>
     */
    private const ISO_MINOR_UNIT_GATEWAYS = [
        StripeCaptureHandoff::GATEWAY,
        BraintreeCaptureHandoff::GATEWAY,
        MollieCaptureHandoff::GATEWAY,
        XenditCaptureHandoff::GATEWAY,
        AuthorizeNetCaptureHandoff::GATEWAY,
        MidtransCaptureHandoff::GATEWAY,
        IyzipayCaptureHandoff::GATEWAY,
    ];

    public function __construct(private RefundDriverRegistry $registry)
    {
    }

    /**
     * Ask the order's gateway to give `$amount` back, if this platform has a rail for it.
     *
     * @param  mixed   $order   the order being refunded; needs `id`, `store_id`, `payment_type`,
     *                          `currency_code`
     * @param  mixed   $refund  the `order_refunds` row this payout belongs to; needs `id`
     * @param  float   $amount  the payout in major units, ALREADY capped at the entitlement by
     *                          `RefundIntegrityService::settlementAmount()`. This class never
     *                          raises it and never recomputes it.
     * @param  string  $site    a `Class::method` marker for the log
     * @return array{
     *     outcome: ?RefundOutcome,
     *     minor_units: int,
     *     currency: string,
     *     has_driver: bool,
     *     capture_reference_present: bool
     * }  `outcome` is null ONLY when no driver exists for the type, which is the pre-rail
     *    behaviour the caller must keep for every gateway that still has none.
     */
    public function settle($order, $refund, float $amount, string $site): array
    {
        $type = (string) ($order->payment_type ?? '');
        $currency = (string) ($order->currency_code ?? '');
        $minorUnits = $this->minorUnitsFor($type, $amount, $currency);

        $answer = [
            'outcome' => null,
            'minor_units' => $minorUnits,
            'currency' => $currency,
            'has_driver' => false,
            'capture_reference_present' => false,
        ];

        $driver = $this->registry->for($type);

        if ($driver === null) {
            /* NO RAIL FOR THIS GATEWAY. Not an error and not logged: it is the ordinary state of
               every payment type but one, `RefundDriverRegistry::unsupportedReason()` names the
               cause per gateway, and the caller's own gate logs the refusal it produces. */
            return $answer;
        }

        $answer['has_driver'] = true;

        $notOffered = OfferedPaymentRail::refundRefusalFor($driver->paymentType(), $order->store_id ?? null);

        if ($notOffered !== null) {
            /*
             * GAP-1116 — THE RAIL IS NAMED BY A COLUMN THE SHOPPER WROTE, SO IT IS CHECKED HERE.
             *
             * `orders.payment_type` is assigned straight from the request body at both storefront
             * API order writers, and the registry keys on it, so the string above chose which
             * provider's API the call under this block is addressed to. The column is NOT corrected
             * -- an order row is a historical record the owner's ruling preserves, and no checkout
             * changes -- but a store that has never configured a provider cannot have captured
             * through it (the driver could not have authenticated), so this platform has no
             * business constructing a refund against it. CONFIGURED, not switched on: a merchant
             * who has since turned a gateway off still holds its credential and still has to be
             * able to refund what they took through it -- see OfferedPaymentRail::refundRefusalFor()
             * for the 31-failure measurement that settled which question to ask.
             *
             * ABOVE THE REFERENCE LOOKUP ON PURPOSE. The lookup is the control that happens to stop
             * the forged label today, by finding no `order_gateway_references` row under that
             * gateway; this one does not depend on a table that is ABSENT IN PRODUCTION BY OWNER
             * DECISION (`GatewayReference::available()` is `Schema::hasTable()`), nor on a row
             * written by a capture that may be recorded later or by another path. Measured with a
             * reference present: before this block `settle()` reached `$driver->refund()` and
             * constructed the provider call; after it, it does not.
             *
             * `UNAVAILABLE`, NOT `REJECTED`, and for the reason the block below it states: no
             * provider was asked, so nothing is known. It leaves the refund recorded as approved
             * and not settled, which is the pre-rail behaviour for every gateway -- rejecting
             * instead would be a new refusal of a merchant's own refund, which is not what was
             * authorised.
             */
            Log::warning('Gateway refund not attempted: the store has not configured the provider this order names', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'payment_type' => strtolower(trim($type)),
                'driver_payment_type' => $driver->paymentType(),
                'reason' => 'GAP-1116. `orders.payment_type` is written from request input at the '
                    . 'storefront order writers, so it cannot by itself authorise a call to a '
                    . 'provider. This store holds neither the enable flag nor any credential for '
                    . 'it, both read from PaymentSettingController::getPaymentGateways().',
            ]);

            $answer['outcome'] = RefundOutcome::unavailable(__($notOffered));

            return $answer;
        }

        $reference = GatewayReference::referenceFor(
            $order->store_id ?? null,
            $driver->paymentType(),
            $order->id ?? null
        );

        if ($reference === null) {
            /*
             * A DRIVER WITH NOTHING TO ACT ON. This is the ordinary shape for every order paid
             * before the capture reference was being recorded, and for any environment where
             * `order_gateway_references` is absent — which is production by owner decision. It is
             * `UNAVAILABLE` rather than `REJECTED`: no provider was asked, so nothing is known.
             */
            Log::warning('Gateway refund not attempted: no provider capture reference is recorded for this order', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'payment_type' => strtolower(trim($type)),
                'reason' => 'P04-P6-05 / RefundDriver rule 1. A refund names the capture in the '
                    . 'provider\'s own identifier. Without one the refund is recorded as approved '
                    . 'and not settled, which is true, rather than guessing a target.',
            ]);

            $answer['outcome'] = RefundOutcome::unavailable(
                'This order has no payment reference from the gateway, so a refund cannot be sent '
                . 'to it.'
            );

            return $answer;
        }

        $answer['capture_reference_present'] = true;

        if (! $driver->supportsPartialRefund() && ! $this->isWholePayment($order, $amount)) {
            /*
             * RULE 4, ENFORCED AT THE DOOR RATHER THAN BY THE PROVIDER. A gateway that cannot
             * refund part of a capture must refuse the partial request instead of silently
             * refunding the whole thing. Stripe answers true, so this is unreachable for the only
             * driver that exists today — and it is written now because the alternative is that the
             * SECOND driver's author discovers the rail never asked.
             */
            $answer['outcome'] = RefundOutcome::rejected(
                'This gateway can only refund a payment in full, and this refund is for part of it.'
            );

            return $answer;
        }

        $outcome = $driver->refund(
            $reference,
            $minorUnits,
            $currency,
            $this->idempotencyKeyFor($refund, $order, $minorUnits)
        );

        $answer['outcome'] = $outcome;

        $this->recordProviderReference($order, $outcome, $minorUnits, $site);

        Log::info('Gateway refund attempted', [
            'site' => $site,
            'order_id' => $order->id ?? null,
            'store_id' => $order->store_id ?? null,
            'refund_id' => $refund->id ?? null,
            'payment_type' => strtolower(trim($type)),
            'minor_units' => $minorUnits,
            'currency' => $currency,
            'outcome_state' => $outcome->state,
            'outcome_reason' => $outcome->reason,
            'settled_minor_units' => $outcome->settledMinorUnits,
            /* THE REFERENCE IS NOT LOGGED. It is a provider identifier a refund acts on; its
               PRESENCE is the operational fact and is enough to reconcile against the table. */
            'provider_reference_present' => $outcome->providerReference !== null,
        ]);

        return $answer;
    }

    /**
     * The refund amount in the capture currency's smallest unit.
     *
     * PUBLIC because the caller needs the SAME number for its expectation, and two conversions of
     * one amount is how a correct refund becomes a recorded disagreement. See the class note on
     * `GAP-1116`.
     */
    public function minorUnitsFor(string $paymentType, float $amount, string $currency): int
    {
        if (in_array(strtolower(trim($paymentType)), self::ISO_MINOR_UNIT_GATEWAYS, true)) {
            return StripeMoney::toMinorUnits($amount, $currency);
        }

        /* THE INHERITED PREMISE, UNCHANGED for every type with no driver. See the class note. */
        return (int) round($amount * 100);
    }

    /**
     * THE EXACT INVERSE of {@see minorUnitsFor()} — `P04-P6-04`, 2026-12-06.
     *
     * `RefundIntegrityService` has to read back the minor-unit figures this class WROTE onto
     * `order_gateway_references` and subtract them from a cap expressed in the order's major units.
     * It does it through here rather than with a `/ 100` of its own, for the reason `minorUnitsFor()`
     * is public at all: **two conversions of one amount is how a correct refund becomes a recorded
     * disagreement** (`GAP-1116`). A second divisor written elsewhere would be right for every
     * currency with a minor unit and silently wrong for JPY, on the one path whose purpose is to
     * stop an over-refund.
     *
     * Both halves are pinned together, in both directions, by
     * `AsyncRefundDoublePayoutTest::test_the_two_conversions_are_exact_inverses`.
     */
    public function majorUnitsFor(string $paymentType, int $minorUnits, string $currency): float
    {
        if (in_array(strtolower(trim($paymentType)), self::ISO_MINOR_UNIT_GATEWAYS, true)
            && StripeMoney::isZeroDecimal($currency)) {
            /* A zero-decimal currency's minor unit IS its major unit: 1000 JPY is 1000, not 10.00. */
            return (float) $minorUnits;
        }

        return $minorUnits / 100;
    }

    /**
     * `RefundDriver` rule 2's identity, hashed.
     *
     * HASHED RATHER THAN SPELLED OUT because the key goes to the provider in a header, and
     * `refund:7:1204:54000` would tell Stripe this platform's row ids. The hash is deterministic
     * over the same three values, which is the only property the rule needs.
     */
    private function idempotencyKeyFor($refund, $order, int $minorUnits): string
    {
        return 'ss-refund-' . hash('sha256', implode(':', [
            (int) ($refund->id ?? 0),
            (int) ($order->id ?? 0),
            $minorUnits,
        ]));
    }

    /**
     * Is this payout the whole of what the order records as charged?
     *
     * Compared in MINOR UNITS and in the order's own currency, so no float equality is involved.
     * Used only by the partial-refund refusal above.
     */
    private function isWholePayment($order, float $amount): bool
    {
        $type = (string) ($order->payment_type ?? '');
        $currency = (string) ($order->currency_code ?? '');

        return $this->minorUnitsFor($type, $amount, $currency)
            >= $this->minorUnitsFor($type, (float) ($order->final_price ?? 0), $currency);
    }

    /**
     * The `order_gateway_references.gateway` label a refund of this payment type is recorded under.
     *
     * DERIVED FROM THE ORDER'S OWN PAYMENT TYPE, NORMALISED THE WAY THE REGISTRY NORMALISES ITS
     * KEYS — `orders.payment_type` stores `Braintree` with a capital and the capture row is written
     * lower-case by {@see CaptureHandoff::gateway()}, so a label built from the raw column would
     * produce `Braintree-refund` beside a `braintree` capture and split one order's two rows across
     * two spellings. An empty payment type falls back to Stripe's historical label rather than
     * writing a bare `-refund`, because a row whose gateway is a suffix names nothing; that arm is
     * unreachable from `settle()`, which has already resolved a driver by then.
     */
    public function refundGatewayLabelFor(?string $paymentType): string
    {
        $type = strtolower(trim((string) $paymentType));

        return ($type === '' ? 'stripe' : $type) . self::REFUND_LABEL_SUFFIX;
    }

    /**
     * Record a refund the provider has ACTED ON — settled or accepted-and-unconfirmed.
     *
     * A SETTLED REFUND IS RECORDED `confirmed`. See the class note on where and why.
     *
     * A PENDING ONE IS RECORDED `unknown`, AND THAT ARM IS `P04-P6-04`'s FIX FOR A MEASURED DOUBLE
     * PAYOUT. Until 2026-12-06 this method returned early for anything but a settlement, with the
     * reasoning *"a reference without a settlement is not evidence that money went back, and a row
     * saying `confirmed` for one would be the fabrication `I6` forbids"*. The second half of that
     * is still exactly right and is why the state here is `UNKNOWN`: the row does not claim the
     * money arrived. The FIRST half was true of two synchronous rails and became false with the
     * third, because a `PENDING` Mollie refund means the provider has **created a refund and is
     * paying it out** — money in flight is not "no evidence", it is the most important thing this
     * platform can know about the order.
     *
     * WHAT IT WAS COSTING, MEASURED (`AsyncRefundDoublePayoutTest`): an async refund leaves its row
     * `Accept`, so `OrderRefundController::LEGAL_TRANSITIONS` still permits `Accept → Refunded`;
     * a merchant pressing again with a DIFFERENT figure derives a different idempotency key, so the
     * provider makes a SECOND real refund; and
     * `RefundIntegrityService::lessWhatIsAlreadyRefunded()` subtracted nothing for it, because it
     * counts `order_refunds` rows `WHERE refund_status = 'Refunded'` and this one is not. Nor does
     * the provider refuse: Mollie's ceiling is the CAPTURE (540.00) and the order's entitlement was
     * 100.00. Measured: **160.00 asked for against an entitlement of 100.00**, under two distinct
     * keys, by two ordinary presses. This row is what the cap now reads so that cannot happen.
     *
     * NOTHING IS RECORDED FOR REJECTED OR UNAVAILABLE. `REJECTED` is the provider saying it did not
     * and will not move the money; `UNAVAILABLE` names no reference at all, by construction.
     */
    private function recordProviderReference(
        $order,
        RefundOutcome $outcome,
        int $askedMinorUnits,
        string $site
    ): void
    {
        $inFlight = $outcome->state === RefundOutcome::PENDING
            && (string) $outcome->providerReference !== '';

        if (! $outcome->isGenuineSettlement() && ! $inFlight) {
            return;
        }

        $recorded = GatewayReference::recordBoundCapture(
            $order->store_id ?? null,
            $this->refundGatewayLabelFor($order->payment_type ?? null),
            (string) $outcome->providerReference,
            $order->id ?? null,
            /* A pending outcome carries no settled figure -- `RefundOutcome::pending()` takes none,
               deliberately -- so the amount recorded for it is what the provider was ASKED for,
               which is what is in flight and what the cap must subtract. */
            $inFlight
                ? (string) $askedMinorUnits
                : ($outcome->settledMinorUnits === null ? null : (string) $outcome->settledMinorUnits),
            $inFlight ? GatewayReference::UNKNOWN : GatewayReference::CONFIRMED
        );

        if (! $recorded) {
            Log::warning('A gateway refund the provider acted on could not be recorded against its order', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'outcome' => $outcome->state,
                'reason' => 'P04-P6-05 / P04-P6-04. The provider HAS acted — it either confirmed '
                    . 'the refund or accepted one it is paying out — and this platform has no '
                    . 'durable record of that reference. Either the table is absent or the '
                    . 'reference was already recorded. The refund status is unaffected: it follows '
                    . 'the provider\'s answer, not this row. For a PENDING outcome this also means '
                    . 'the entitlement cap cannot see the money in flight, so a second press at a '
                    . 'different figure is not held back by it.',
            ]);
        }
    }
}
