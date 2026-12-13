<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\CaptureHandoff;
use App\Services\Payments\Refunds\CaptureHandoffRegistry;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — A RAIL HAS TWO HALVES IN TWO FILES, AND NEITHER FILE CAN SEE THE OTHER'S MISTAKE.
 * =================================================================================================
 *
 * A gateway refund rail is a DRIVER (`RefundDriverRegistry::DRIVERS`) that spends a capture
 * reference, and a HANDOFF (`CaptureHandoffRegistry::HANDOFFS`) that records one. Each is a single
 * line in a different array, and the two failure modes are silent in opposite directions:
 *
 *  - **A DRIVER WITH NO HANDOFF** records no reference, so every refund on that gateway answers
 *    *"this platform holds no record of that capture"* — a rail that exists, passes its own unit
 *    tests against a seeded reference, and refuses every real refund. The merchant sees a gateway
 *    the platform claims to support and a refund that never works.
 *  - **A HANDOFF WITH NO DRIVER** writes a provider reference into `order_gateway_references` on
 *    every order, where nothing reads it. Harmless to money and invisible to everybody, which is
 *    why it would survive.
 *
 * Neither is visible at either site: `RefundDriverRegistry` is correct on its own terms and so is
 * `CaptureHandoffRegistry`. Only the comparison states the rail. So this file holds it, in BOTH
 * directions, and `CaptureHandoffRegistry::HANDOFFS`'s own docblock names this test as the thing
 * that keeps it honest rather than claiming to be kept honest by the comment.
 *
 * THE LEGITIMATE EXCEPTION IS NAMED HERE AND NOWHERE ELSE. A rail whose reference comes from
 * `GuardsGatewayReturn::gatewayTransactionIdentity()` — khalti, cinetpay and the Tap/benefit
 * storefront return already record one that way — would have a driver and no handoff, correctly.
 * `EXEMPT_FROM_A_HANDOFF` below is that list, it is EMPTY today, and an addition to it must say
 * which producer records the reference instead. An empty exception list asserted as empty is the
 * `GatewayClassificationInventoryTest` lesson: a set comparison satisfied by two empty arrays
 * states nothing, so the exemption is asserted to be empty rather than merely unused.
 */
class CaptureHandoffCoverageTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * Gateways with a driver that legitimately record their capture reference some other way.
     *
     * @var list<string>
     */
    private const EXEMPT_FROM_A_HANDOFF = [];

    /** EVERY DRIVER HAS A HANDOFF, so a rail can never refuse for want of a reference it should hold. */
    public function test_every_gateway_with_a_driver_records_its_capture_reference(): void
    {
        $drivers = app(RefundDriverRegistry::class)->paymentTypes();
        $handoffs = $this->handoffGateways();

        $this->assertNotSame([], $drivers,
            'PREMISE: there is at least one rail. With none, both directions of this comparison '
            . 'are satisfied by two empty arrays and this file states nothing.');

        foreach ($drivers as $gateway) {
            if (in_array($gateway, self::EXEMPT_FROM_A_HANDOFF, true)) {
                continue;
            }

            $this->assertContains($gateway, $handoffs,
                $gateway . ' has a refund driver and no capture handoff, so no reference is ever '
                . 'recorded for it and EVERY refund on it answers "this platform holds no record '
                . 'of that capture". Add its handoff to CaptureHandoffRegistry::HANDOFFS, or name '
                . 'it in this file\'s EXEMPT_FROM_A_HANDOFF with the producer that records its '
                . 'reference instead.');
        }
    }

    /** AND EVERY HANDOFF HAS A DRIVER, so nothing records a reference nobody can spend. */
    public function test_every_capture_handoff_belongs_to_a_gateway_with_a_driver(): void
    {
        $drivers = app(RefundDriverRegistry::class)->paymentTypes();
        $handoffs = $this->handoffGateways();

        $this->assertNotSame([], $handoffs, 'PREMISE: there is at least one handoff.');

        foreach ($handoffs as $gateway) {
            $this->assertContains($gateway, $drivers,
                $gateway . ' records a capture reference on every order and no driver spends it. '
                . 'Either the driver was lost — which turns every refund on this gateway into an '
                . '"approved, not settled" — or the handoff landed ahead of one.');
        }
    }

    /** The exemption list is EMPTY, asserted, so neither direction above is weakened silently. */
    public function test_no_rail_is_exempt_from_recording_its_capture_reference(): void
    {
        $this->assertSame([], self::EXEMPT_FROM_A_HANDOFF,
            'an entry here removes a gateway from the first comparison above. It is legitimate '
            . 'only for a rail whose reference comes from GuardsGatewayReturn, and the entry must '
            . 'say which. Asserted as empty because a skip list nobody asserts is how a '
            . 'comparison becomes satisfied by its own exceptions.');
    }

    /** The rails, named — so a lost one is a red test and not a quieter platform. */
    public function test_the_platform_has_exactly_these_rails_on_both_halves(): void
    {
        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            app(RefundDriverRegistry::class)->paymentTypes());

        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], $this->handoffGateways(),
            'the SET and the ORDER, on both halves. A rail is two lines in two files and this is '
            . 'the one place that says which rails exist at all.');
    }

    /**
     * ONE ORDER IS TAKEN BY EXACTLY ONE HANDOFF, which is what makes binding them all at one door
     * safe — and it is a property of `CaptureHandoff::bindToOrder()`'s payment-type agreement
     * rather than of the loop.
     */
    public function test_exactly_one_handoff_binds_an_order_and_the_others_refuse(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->orderPaidWith($store, 'mollie');

        /* Every rail's checkout was opened in this session, which is the hazardous case: a shopper
           who abandons a Stripe checkout and pays the same cart with Mollie. */
        foreach (app(CaptureHandoffRegistry::class)->all() as $handoff) {
            $handoff->remember('ref_' . $handoff->gateway(), $store->id, 'one-nonce');
        }

        $bound = app(CaptureHandoffRegistry::class)->bindToOrder($order, 'one-nonce');

        $this->assertSame(
            ['stripe' => false, 'braintree' => false, 'mollie' => true, 'xendit' => false, 'authorizenet' => false, 'midtrans' => false, 'iyzipay' => false],
            $bound,
            'the order was paid with Mollie, so only Mollie\'s handoff may bind it. A second '
            . 'binding would put another gateway\'s reference on this order and a refund would '
            . 'name a payment at a provider the customer never paid.');

        $this->assertSame(
            [['gateway' => 'mollie', 'reference' => 'ref_mollie']],
            DB::table(GatewayReference::TABLE)->where('order_id', $order->id)
                ->orderBy('gateway')->get(['gateway', 'reference'])
                ->map(static fn ($row): array => (array) $row)->all(),
            'and ONE row exists, not three.'
        );
    }

    /** AND THE REFUSED HANDOFFS DISCARD THEIR RECORDS, so none reaches the next order. */
    public function test_a_refused_handoff_does_not_hold_its_record_for_the_next_order(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->orderPaidWith($store, 'mollie');
        $second = $this->orderPaidWith($store, 'stripe');

        foreach (app(CaptureHandoffRegistry::class)->all() as $handoff) {
            $handoff->remember('ref_' . $handoff->gateway(), $store->id, 'one-nonce');
        }

        app(CaptureHandoffRegistry::class)->bindToOrder($first, 'one-nonce');
        $second = app(CaptureHandoffRegistry::class)->bindToOrder($second, 'one-nonce');

        $this->assertSame(
            ['stripe' => false, 'braintree' => false, 'mollie' => false, 'xendit' => false, 'authorizenet' => false, 'midtrans' => false, 'iyzipay' => false],
            $second,
            'the Stripe record was discarded when it was offered the Mollie order and refused, so '
            . 'the next order in the session does not inherit it. That is '
            . 'CaptureHandoff::bindToOrder()\'s single-use rule, and the sequential blocks this '
            . 'loop replaced had it too.');
    }

    /**
     * THE DOOR USES THE REGISTRY AND NOT A PER-RAIL BLOCK, which is the whole reason the registry
     * exists: three copies of a six-line block at a door nobody re-reads is how a fourth rail
     * silently records nothing.
     */
    public function test_the_storefront_return_door_binds_through_the_registry(): void
    {
        $door = $this->sourceWithoutComments(base_path('app/Http/Controllers/PaymentController.php'));

        $this->assertStringContainsString('CaptureHandoffRegistry::class)->bindToOrder(', $door,
            'the one door where a storefront order finally exists must offer it to every handoff '
            . 'through the registry.');

        foreach (['StripeCaptureHandoff', 'BraintreeCaptureHandoff', 'MollieCaptureHandoff'] as $perRail) {
            $this->assertStringNotContainsString($perRail, $door,
                $perRail . ' is named at the door. A per-rail block there is the duplication the '
                . 'registry removed, and the next rail\'s author would copy the ones they can see '
                . 'and miss the one they cannot.');
        }
    }

    /** @return list<string> */
    private function handoffGateways(): array
    {
        return array_map(
            static fn (CaptureHandoff $handoff): string => $handoff->gateway(),
            app(CaptureHandoffRegistry::class)->all()
        );
    }

    private function orderPaidWith(Store $store, string $paymentType): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => $paymentType,
            'payment_status' => 'Paid',
            'currency_code' => 'EUR',
            'final_price' => 540,
        ]);
    }
}
