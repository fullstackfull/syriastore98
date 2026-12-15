<?php

namespace App\Services\Payments\Refunds;

/**
 * EVERY CAPTURE HANDOFF, AND ONE PLACE THAT BINDS THEM ALL — `P04-P6-05`.
 * =================================================================================================
 *
 * WHY THIS EXISTS AFTER THE THIRD RAIL AND NOT THE SECOND. `PaymentController::getProductStatus()`
 * is the one door where a storefront order finally exists, so every handoff's RETURN leg lands
 * there, and the first two rails each added a six-line block to it. The third would have made three
 * blocks differing in one class name — the duplicated-code hazard this repository keeps re-finding
 * in its own instructions, and the one that bites hardest at a door nobody re-reads: a fourth rail
 * whose author copies two blocks and forgets the third gets a capture reference that is never
 * bound, and the failure is a refund that refuses MONTHS later for want of evidence.
 *
 * SO THE LIST IS DATA AND THE DOOR IS A LOOP. A rail now lands by adding one entry here, exactly as
 * a driver lands by adding one row to `RefundDriverRegistry::DRIVERS`.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * BINDING THEM ALL IS SAFE, AND IT IS SAFE FOR A MEASURED REASON RATHER THAN BY LUCK
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see CaptureHandoff::bindToOrder()} refuses an order whose `payment_type` is not its own gateway
 * — the second of its three agreements — and forgets its record whatever the verdict. So for any
 * one order AT MOST ONE handoff can bind, and the others clear whatever stale record they were
 * holding, which is a property the sequential blocks had and this loop keeps. A shopper who opens a
 * Stripe checkout, abandons it, and then pays the same cart with Mollie leaves two records, and the
 * Stripe one is discarded rather than left for the next order in that session.
 *
 * THE ANSWER IS RETURNED AND THE CALLER IGNORES IT, deliberately. The order on the other side of
 * this call has been PAID for. Each handoff logs its own refusal with a cause, and a reference that
 * could not be written is a refund that refuses later for want of evidence — a far smaller harm
 * than losing the order. The map is returned so a TEST can see which handoff bound, because
 * "exactly one of three" is the property worth asserting and a void method cannot be asked.
 */
class CaptureHandoffRegistry
{
    /**
     * @var list<class-string<CaptureHandoff>>
     *
     * KEPT IN STEP WITH `RefundDriverRegistry`'s driver map BY A TEST, not by this comment:
     * `CaptureHandoffCoverageTest` compares the two sets in both directions. A rail with a driver
     * and no handoff would record no reference and refuse every refund; a rail with a handoff and no
     * driver would record references nothing can use. Both are mistakes a reader cannot see at
     * either site alone.
     *
     * IF A FUTURE RAIL TAKES ITS REFERENCE FROM `GuardsGatewayReturn::gatewayTransactionIdentity()`
     * INSTEAD — which is how khalti, cinetpay and Tap already record one — then it has a driver and
     * legitimately no handoff, and that test is where the exception must be named and justified. It
     * is not a reason to delete the comparison.
     */
    private const HANDOFFS = [
        StripeCaptureHandoff::class,
        BraintreeCaptureHandoff::class,
        MollieCaptureHandoff::class,
        XenditCaptureHandoff::class,
        AuthorizeNetCaptureHandoff::class,
        MidtransCaptureHandoff::class,
        IyzipayCaptureHandoff::class,
    ];

    /**
     * The list, as one overridable read — the same seam shape as `RefundDriverRegistry::drivers()`.
     *
     * @return list<class-string<CaptureHandoff>>
     */
    protected function handoffs(): array
    {
        return self::HANDOFFS;
    }

    /** @return list<CaptureHandoff> */
    public function all(): array
    {
        return array_map(static fn (string $class): CaptureHandoff => app($class), $this->handoffs());
    }

    /**
     * Offer the order to every handoff; at most one can take it.
     *
     * @param  mixed  $order  needs `id`, `store_id`, `payment_type` and `final_price`
     * @return array<string, bool>  gateway => whether it bound
     */
    public function bindToOrder($order, ?string $checkoutNonce = null): array
    {
        $bound = [];

        foreach ($this->all() as $handoff) {
            $bound[$handoff->gateway()] = $handoff->bindToOrder($order, $checkoutNonce);
        }

        return $bound;
    }
}
