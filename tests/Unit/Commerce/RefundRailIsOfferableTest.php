<?php

namespace Tests\Unit\Commerce;

use App\Http\Controllers\PaymentSettingController;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Support\Commerce\OfferedPaymentRail;
use Tests\TestCase;

/**
 * GAP-1116 — EVERY REGISTERED REFUND RAIL MUST BE OFFERABLE, or the gate refuses a real customer.
 * =================================================================================================
 *
 * {@see OfferedPaymentRail} decides whether a storefront API order may name a refund rail, and it
 * FAILS CLOSED: a rail the platform's own gateway catalogue does not name is treated as not
 * offered, because passing a rail nobody can check is the defect it exists to close.
 *
 * That branch must stay unreachable for a real shopper, and the only way it becomes reachable is a
 * driver registered for a gateway `PaymentSettingController::getPaymentGateways()` has no entry
 * for. So the eighth rail's author learns it here, in a 0.2-second Unit case, rather than from a
 * merchant whose refund was silently withheld.
 *
 * **THE FLAG NAME IS NOT A FUNCTION OF THE PAYMENT TYPE, and that is why the catalogue is read
 * rather than a string built.** Measured over the whole catalogue: three ids carry a capital in
 * their flag (`is_Xendit_enabled`, `is_Senangpay_enabled`, `is_Paymera_enabled`) and the other
 * forty-nine do not, and `Xendit` is a REGISTERED RAIL — so `'is_' . $type . '_enabled'` would name
 * a settings row that does not exist for it and every Xendit REFUND would be withheld. The second
 * case below asserts that disagreement directly, so the hazard cannot decay into folklore.
 *
 * @see \App\Support\Commerce\OfferedPaymentRail
 * @see \App\Services\Payments\Refunds\GatewayRefundExecutor::settle()
 */
class RefundRailIsOfferableTest extends TestCase
{
    public function test_every_registered_refund_rail_has_an_enable_flag_in_the_gateway_catalogue(): void
    {
        $rails = (new RefundDriverRegistry())->paymentTypes();

        $this->assertNotEmpty($rails, 'With no rail registered this ratchet asserts nothing.');

        $missing = [];

        foreach ($rails as $rail) {
            if (OfferedPaymentRail::enableFlagFor($rail) === null) {
                $missing[] = $rail;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'These refund rails have no entry in PaymentSettingController::getPaymentGateways(), '
            . 'so OfferedPaymentRail fails closed for them and every storefront API order naming '
            . 'one is refused. Add the gateway to that catalogue in the same change that '
            . 'registers the driver.'
        );
    }

    /**
     * THE DERIVED STRING IS WRONG FOR AT LEAST ONE REGISTERED RAIL — asserted, so a later reader
     * cannot "simplify" the catalogue read into a concatenation.
     */
    public function test_a_derived_flag_name_disagrees_with_the_catalogue_for_a_registered_rail(): void
    {
        $disagreements = [];

        foreach ((new RefundDriverRegistry())->paymentTypes() as $rail) {
            $catalogue = OfferedPaymentRail::enableFlagFor($rail);

            if ($catalogue !== null && $catalogue !== 'is_' . $rail . '_enabled') {
                $disagreements[$rail] = $catalogue;
            }
        }

        $this->assertNotSame(
            [],
            $disagreements,
            'No registered rail disagrees with the derived spelling any more. The catalogue read '
            . 'is still correct and still the right thing to do, but this case no longer proves '
            . 'why -- re-measure the catalogue before deleting it.'
        );
    }

    /**
     * A STORE WITH NO SETTING OFFERS NOTHING, and an empty store id offers nothing either — the
     * second half because `Utility::GetValueByName()` falls back to the request's store when the
     * id is empty, which for a storefront shopper is not a tenant check at all.
     */
    public function test_an_absent_flag_and_an_empty_store_id_both_read_as_not_offered(): void
    {
        $rail = (new RefundDriverRegistry())->paymentTypes()[0];

        $this->assertFalse(OfferedPaymentRail::isOfferedBy($rail, 0));
        $this->assertFalse(OfferedPaymentRail::isOfferedBy($rail, null));
        $this->assertFalse(OfferedPaymentRail::isOfferedBy($rail, ''));
    }

    /**
     * THE GATE JUDGES ONLY WHAT THE REGISTRY SERVES. Driven in BOTH directions, because the half
     * that matters commercially is the one that must NOT refuse: `cod`, `bank_transfer`, the relay
     * spellings and every gateway with no driver pass whatever the store has switched on.
     */
    public function test_a_payment_type_with_no_driver_is_never_refused_by_this_gate(): void
    {
        $registry = new RefundDriverRegistry();

        foreach ((new PaymentSettingController())->getPaymentGateways() as $gateway) {
            $id = (string) ($gateway['id'] ?? '');

            if ($id === '' || $registry->supports($id)) {
                continue;
            }

            $this->assertNull(
                OfferedPaymentRail::railNamed($id),
                "This gate must not judge {$id}: the registry serves no refund driver for it, so "
                . 'it can steer none, and withholding a refund for it would be a business change '
                . 'nobody authorised. `GatewayRefundExecutor::settle()` has already returned '
                . '`outcome: null` for such a type before the offer question is reached, and '
                . 'StorefrontOrderPaymentRailNotCallerChosenTest asserts that ordering from the '
                . 'method\'s own source; this is the same statement at the predicate.'
            );
        }

        foreach (['', 'not-a-payment-method', ['stripe'], null, 0] as $value) {
            $this->assertNull(
                OfferedPaymentRail::railNamed($value),
                'A value the registry serves no driver for is not this gate\'s business: '
                . var_export($value, true)
            );
        }
    }

}
