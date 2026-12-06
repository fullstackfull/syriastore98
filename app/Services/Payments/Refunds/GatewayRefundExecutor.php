<?php

namespace App\Services\Payments\Refunds;

use App\Services\GatewayReference;
use App\Services\Payments\StripeMoney;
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
 * label, a reference and the order. A settled refund records `re_...` there under the label
 * {@see REFUND_GATEWAY}, bound to the order, with `capture_state = confirmed`, because for a REFUND
 * reference Stripe really has confirmed it — that is what `succeeded` means and it is the one place
 * in this rail where `confirmed` is a true statement.
 *
 * IT IS A SEPARATE LABEL FROM THE CAPTURE'S, deliberately: `stripe` means *"money came in under
 * this reference"* and {@see REFUND_GATEWAY} means *"money went back out under this one"*. One
 * label for both would make the two indistinguishable in a table whose whole purpose is to say what
 * a gateway did. A bound row never reaches `GatewayReference::unreconciled()`, so the merchant's
 * *"a capture produced no order"* queue is unaffected.
 */
class GatewayRefundExecutor
{
    /** The label a refund's own provider reference is recorded under. See the class note. */
    public const REFUND_GATEWAY = 'stripe-refund';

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

        $this->recordProviderReference($order, $outcome, $site);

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
        if (strtolower(trim($paymentType)) === StripeCaptureHandoff::GATEWAY) {
            return StripeMoney::toMinorUnits($amount, $currency);
        }

        /* THE INHERITED PREMISE, UNCHANGED for every type with no driver. See the class note. */
        return (int) round($amount * 100);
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
     * Record a SETTLED refund's own provider reference. See the class note on where and why.
     *
     * NOTHING IS RECORDED FOR A PENDING, REJECTED OR UNAVAILABLE OUTCOME. A reference without a
     * settlement is not evidence that money went back, and a row saying `confirmed` for one would
     * be the fabrication `I6` forbids. A pending refund's reference is in the log line above, which
     * is where an operator reconciles it from until this platform has a refund webhook.
     */
    private function recordProviderReference($order, RefundOutcome $outcome, string $site): void
    {
        if (! $outcome->isGenuineSettlement()) {
            return;
        }

        $recorded = GatewayReference::recordBoundCapture(
            $order->store_id ?? null,
            self::REFUND_GATEWAY,
            (string) $outcome->providerReference,
            $order->id ?? null,
            $outcome->settledMinorUnits === null ? null : (string) $outcome->settledMinorUnits,
            GatewayReference::CONFIRMED
        );

        if (! $recorded) {
            Log::warning('A settled gateway refund could not be recorded against its order', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'reason' => 'P04-P6-05. The money HAS gone back — the provider confirmed it and '
                    . 'named it — and this platform has no durable record of that reference. '
                    . 'Either the table is absent or the reference was already recorded. The '
                    . 'refund status is unaffected: it follows the provider\'s answer, not this '
                    . 'row.',
            ]);
        }
    }
}
