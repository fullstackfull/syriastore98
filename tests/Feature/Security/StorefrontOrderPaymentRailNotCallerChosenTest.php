<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\RefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Support\Commerce\OfferedPaymentRail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;

/**
 * GAP-1116 — THE SHOPPER CHOSE WHICH PROVIDER'S API A REFUND WOULD BE SENT TO.
 * =================================================================================================
 *
 * `RefundDriverRegistry::for()` keys on `orders.payment_type`, and both storefront API order
 * writers assign that column straight from the request body:
 *
 *     Api\ApiController::place_order()   $order->payment_type = $request->payment_type;
 *     Api\ApiController::ordersave()     $order->payment_type = $request->payment_type;
 *
 * So the string that selects which provider's SDK a refund is constructed against, and which
 * gateway label `GatewayRefundExecutor` then looks a capture reference up under, was chosen by
 * whoever placed the order.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE COLUMN IS NOT THE DEFECT AND IS NOT CORRECTED. THE PROVIDER CALL IS.
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **Both halves of this file are load-bearing and they pull in opposite directions**, which is why
 * they are asserted in one place:
 *
 *   THE ORDER DOORS ARE UNCHANGED, AND THAT IS NOW AN ASSERTED FACT RATHER THAN A DEFECT. An order
 *   row is a historical record the owner's ruling preserves verbatim — *"Existing orders keep their
 *   recorded `payment_type` exactly as it is ... no change to what the API accepts or answers for
 *   existing clients"* — and `payment_list()` advertises the whole gateway catalogue to the
 *   storefront client while `payment_sheet()` is a real Stripe initiation whose order is written by
 *   `place_order()`. The cases below therefore assert that EVERY registered rail is still accepted
 *   and stored verbatim at both doors, capitalisation included.
 *
 *   THE REFUND PATH REFUSES THE PROVIDER CALL. `GatewayRefundExecutor::settle()` is the one place a
 *   provider SDK is actually asked to give money back, and it now asks whether the store offers the
 *   rail the driver names before it looks a capture reference up or constructs anything.
 *
 * **THE FIRST PLACEMENT WAS ON BOTH WRITERS' VALIDATION RULE AND REDDENED AN EXISTING SECURITY
 * CONTROL**, which is recorded here because the next reader will be tempted by it too.
 * `RelayChannelOrderGateTest::test_place_order_still_takes_an_ordinary_cod_checkout` drives
 * `['cod', 'stripe', 'bank_transfer']` against a settings-free store and asserts all three
 * complete, its docblock stating that a checkout on a store with no payment-method rows at all *"is
 * the ordinary storefront journey and must be untouched"*. Measured both ways: that file is 44
 * passed without the rule, and its `stripe` arm fails with
 * `{"status":0,...,"This store does not offer that payment provider."}` with it. Refusing a rail
 * name at a checkout is the general payment-method allowlist that `StoreOffersRelayChannel`'s own
 * docblock records as the unauthorised business change; narrowing it to the types that happen to
 * have refund drivers does not make it a different thing.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THE REFUND MEASUREMENT ACTUALLY SHOWED — and why the capture-reference check is not enough
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * With a capture reference present for `(store, 'stripe', order)` and the store NOT offering
 * Stripe, `settle()` reached `$driver->refund()` and constructed the provider call:
 *
 *     PROVIDER CALLS CONSTRUCTED: 1
 *     payload: {"captureReference":"ch_probe_capture","amountInMinorUnits":10000,"currency":"USD"}
 *
 * and with the guard in place, on the same fixture:
 *
 *     capture reference present? false      <- the guard answers ABOVE the lookup
 *     PROVIDER CALLS CONSTRUCTED: 0
 *     outcome: unavailable / "This order names a payment provider this store does not offer, ..."
 *
 * The reference lookup is what stops a forged label on most trees, because a store that never
 * captured through a provider has no row under that gateway. It is not enough on its own:
 * `order_gateway_references` is ABSENT IN PRODUCTION BY OWNER DECISION, so `referenceFor()` there
 * answers null for every order and the lookup is not a tenancy control at all — it is a
 * capability check that happens to coincide. The offer question does not depend on that table.
 *
 * Measured with a SPY standing in for the provider SDK (`$this->app->instance($driverClass, $spy)`),
 * so the assertion is *"no provider call was constructed"* rather than *"no HTTP request left the
 * box"* — and no credential or provider host is touched by this file at all. CLAUDE.md records a
 * lane that really did send a fabricated bearer token to `api.paystack.co` from a test, and this
 * file is deliberately built so that cannot happen: the spy is bound BEFORE any registry resolves
 * a driver, and `GatewayRefundExecutor` is constructed with a fresh registry so no memoised real
 * driver can be reached.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS DELIBERATELY NOT JUDGED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A payment type the registry serves no driver for never reaches the question: `settle()` has
 * already returned `outcome: null, has_driver: false` by then, which is the pre-rail behaviour for
 * `cod`, `bank_transfer`, both relay spellings and the forty-odd gateways with no driver. That
 * ordering is structural rather than a list, and it is asserted from the method's own source.
 *
 * @see \App\Support\Commerce\OfferedPaymentRail
 * @see \App\Services\Payments\Refunds\GatewayRefundExecutor::settle()
 * @see \Tests\Unit\Commerce\RefundRailIsOfferableTest
 */
class StorefrontOrderPaymentRailNotCallerChosenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const OPENING_STOCK = 50;

    // =============================================================================================
    //  PREMISES — each one a fact a case below depends on, asserted rather than assumed.
    // =============================================================================================

    /**
     * THE TWO WRITERS STILL ASSIGN THE COLUMN FROM REQUEST INPUT, so the cases below are about the
     * live shape rather than a historical one. Comment-stripped, because this very file's prose
     * quotes the assignment and a naive `str_contains` over the source would be satisfied by the
     * docblock that describes it.
     */
    public function test_premise_both_api_writers_assign_payment_type_from_request_input(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/ApiController.php')
        );

        $this->assertSame(
            2,
            substr_count($source, '$order->payment_type = $request->payment_type;'),
            'GAP-1116 is about exactly two writers in this controller. A third would be an '
            . 'unguarded door this file says nothing about.'
        );
    }

    /**
     * THE REGISTRY LOWER-CASES ITS KEY, which is why every guard here asks the registry instead of
     * comparing strings. Driven through the registry rather than read from its source.
     */
    public function test_premise_the_registry_resolves_a_rail_whatever_its_capitalisation(): void
    {
        $registry = app(RefundDriverRegistry::class);
        $rails = $registry->paymentTypes();

        $this->assertNotEmpty($rails, 'With no rail registered this whole file is vacuous.');

        foreach ($rails as $rail) {
            $this->assertTrue(
                $registry->supports(strtoupper($rail)),
                "The registry must resolve {$rail} from an upper-case spelling, or a guard that "
                . 'compares raw strings would be walked past by a capital.'
            );
            $this->assertTrue(
                $registry->supports('  ' . $rail . '  '),
                "The registry must resolve {$rail} with surrounding whitespace."
            );
        }
    }

    /**
     * THE SAFE SET CAN BE READ FOR EVERY RAIL. {@see OfferedPaymentRail} fails CLOSED for a rail the
     * platform's gateway catalogue does not name, so this is the premise that keeps that branch
     * from withholding a real merchant's refund. `Tests\Unit\Commerce\RefundRailIsOfferableTest` is
     * the cheap ratchet; this is the same statement inside the suite that drives the path.
     */
    public function test_premise_every_registered_rail_has_an_enable_flag_in_the_platform_catalogue(): void
    {
        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            $this->assertNotNull(
                OfferedPaymentRail::enableFlagFor($rail),
                "The gateway catalogue names no enable flag for the registered rail {$rail}, so "
                . 'every refund naming it would be withheld. Add the gateway to '
                . 'PaymentSettingController::getPaymentGateways() in the change that registers '
                . 'the driver.'
            );
        }
    }

    /**
     * A FRESH STORE OFFERS NO RAIL, so a withheld provider call below is the gate and not a fixture
     * accident. Only `is_cod_enabled` and `is_bank_transfer_enabled` are on by default and neither
     * names a rail.
     */
    public function test_premise_a_fresh_store_offers_none_of_the_rails(): void
    {
        [, $store] = $this->railTenant();

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            $this->assertFalse(
                OfferedPaymentRail::isOfferedBy($rail, $store->id),
                "A store with no settings rows must not be treated as offering {$rail}."
            );
        }
    }

    /**
     * THE QUESTION IS ASKED AFTER A DRIVER RESOLVED AND BEFORE ANYTHING IS CONSTRUCTED, and the
     * order is what makes the narrowness structural instead of a list of exempt payment types.
     *
     * Read from the method's own source, comment-stripped — this file's prose and the guard's own
     * block both name `refundRefusalFor`, so an un-stripped search would be satisfied by a comment
     * and would prove nothing about where the call sits. CLAUDE.md records eight instances of that
     * exact census fault.
     */
    public function test_premise_the_offer_question_sits_between_the_driver_and_the_reference(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/GatewayRefundExecutor.php')
        );

        $driverResolved = strpos($source, '$driver = $this->registry->for($type);');
        $offerAsked = strpos($source, 'OfferedPaymentRail::refundRefusalFor(');
        $referenceRead = strpos($source, 'GatewayReference::referenceFor(');

        $this->assertNotFalse($driverResolved, 'settle() no longer resolves a driver from the column.');
        $this->assertNotFalse($offerAsked, 'The GAP-1116 guard is gone from the refund executor.');
        $this->assertNotFalse($referenceRead, 'settle() no longer reads a capture reference.');

        $this->assertGreaterThan(
            $driverResolved,
            $offerAsked,
            'The offer question must come AFTER the driver is resolved, or it would judge payment '
            . 'types that can steer no provider at all -- which is the widening this gate is '
            . 'placed to avoid.'
        );
        $this->assertLessThan(
            $referenceRead,
            $offerAsked,
            'The offer question must come BEFORE the capture-reference lookup. order_gateway_'
            . 'references is absent in production by owner decision, so a guard that sat after the '
            . 'lookup would be unreachable exactly where it is needed.'
        );
    }

    // =============================================================================================
    //  THE CONTRACT THAT IS PRESERVED — no checkout changes, and the column keeps the caller's word
    // =============================================================================================

    /**
     * THE ORDER DOOR STORES THE CALLER'S LABEL. Asserted, not tolerated: the owner's ruling
     * preserves the recorded value and the API's answer, and `payment_sheet()` is a real Stripe
     * initiation whose order this door writes.
     */
    public function test_place_order_stores_the_callers_payment_type_verbatim(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'stripe');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'),
            'Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertOrderWasWritten($response, $store, $product, 'stripe');
    }

    /** The `-guest` suffix is the same handler, and it must be the same answer. */
    public function test_place_order_guest_uri_stores_it_verbatim_too(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'stripe', 'place-order-guest');

        $this->assertSame(1, (int) $response->json('status'),
            'Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertOrderWasWritten($response, $store, $product, 'stripe');
    }

    public function test_order_save_stores_the_callers_payment_type_verbatim(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'stripe');

        $this->assertSame(1, (int) $response->json('status'),
            'Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertOrderWasWritten($response, $store, $product, 'stripe');
    }

    /**
     * A CAPITALISED RAIL NAME IS STORED EXACTLY AS POSTED, and the registry still resolves it.
     *
     * Both facts together are the reason the guard asks the DRIVER's own `paymentType()` rather
     * than the column: the record keeps the shopper's spelling, and the rail is identified by the
     * registry's normalisation, so no capital can separate the two.
     */
    public function test_a_capitalised_rail_name_is_stored_as_posted_and_still_resolves(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'MoLLiE');

        $this->assertSame(1, (int) $response->json('status'),
            'Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertOrderWasWritten($response, $store, $product, 'MoLLiE');

        $stored = (string) DB::table('orders')->where('store_id', $store->id)->value('payment_type');

        $this->assertNotNull(
            app(RefundDriverRegistry::class)->for($stored),
            'The registry must still resolve the stored spelling, or the historical record this '
            . 'ruling preserves would be unreadable by the rail that reads it.'
        );
    }

    /**
     * NO REGISTERED RAIL IS REFUSED AT EITHER DOOR — the whole-set statement, and the one that
     * fails if this guard is ever moved back onto the writers' validation.
     */
    public function test_no_registered_rail_is_refused_at_either_door(): void
    {
        $disposition = [];

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            foreach (['place-order', 'order-save'] as $door) {
                [$store, $customer, , $shippingId] = $this->apiCheckout();

                $response = $door === 'place-order'
                    ? $this->postPlaceOrder($store, $customer, $shippingId, $rail)
                    : $this->postOrderSave($store, $customer, $shippingId, $rail);

                $disposition[$rail . ' @ ' . $door] = (int) $response->json('status') === 1
                    ? 'accepted and stored: '
                        . (string) DB::table('orders')->where('store_id', $store->id)->value('payment_type')
                    : 'REFUSED: ' . substr((string) $response->getContent(), 0, 160);
            }
        }

        $expected = [];
        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            foreach (['place-order', 'order-save'] as $door) {
                $expected[$rail . ' @ ' . $door] = 'accepted and stored: ' . $rail;
            }
        }

        $this->assertSame($expected, $disposition,
            'A checkout naming a rail must be accepted and recorded exactly as before. A refusal '
            . 'here is the payment-method allowlist this gate was deliberately moved off the '
            . 'order writers to avoid.');
    }

    // =============================================================================================
    //  THE DEFECT — a provider call constructed for a rail the store does not offer
    // =============================================================================================

    /**
     * THE CASE THE WHOLE ROW IS ABOUT: a forged label, a capture reference present, and no
     * provider call made.
     */
    public function test_the_refund_path_constructs_no_provider_call_for_an_unoffered_rail(): void
    {
        [, $store] = $this->railTenant();
        $order = $this->refundableOrder($store, 'stripe');
        $spy = $this->spyOnRail('stripe');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9001], 100.00, 'Test::unoffered');

        $this->assertSame([], $spy->calls,
            'A provider refund call was constructed for a rail this store does not offer. The '
            . 'payload the provider would have received: ' . json_encode($spy->calls));
        $this->assertTrue($answer['has_driver'], 'The driver must still resolve; only the call is withheld.');
        $this->assertFalse($answer['capture_reference_present'],
            'The guard must answer above the capture-reference lookup.');
        $this->assertSame(RefundOutcome::UNAVAILABLE, $answer['outcome']->state);
        $this->assertSame(OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED, $answer['outcome']->reason);
    }

    /** Every rail, not the one that happens to be first in the map. */
    public function test_every_registered_rail_is_withheld_for_a_store_that_offers_none(): void
    {
        $disposition = [];

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            [, $store] = $this->railTenant();
            $order = $this->refundableOrder($store, $rail);
            $spy = $this->spyOnRail($rail);

            $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9002], 100.00, 'Test::all');

            $disposition[$rail] = count($spy->calls) === 0
                && ($answer['outcome']->reason ?? null) === OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED
                    ? 'withheld'
                    : 'REACHED THE PROVIDER (' . count($spy->calls) . ' call(s))';
        }

        $this->assertSame(
            array_fill_keys(app(RefundDriverRegistry::class)->paymentTypes(), 'withheld'),
            $disposition
        );
    }

    /**
     * AND THE OTHER DIRECTION, which is what stops this from being a gate on the WORD: a store that
     * has switched the provider on reaches it.
     */
    public function test_a_store_that_offers_the_rail_still_reaches_the_provider(): void
    {
        [, $store] = $this->railTenant();
        $order = $this->refundableOrder($store, 'stripe');
        $this->offerRail($store, 'stripe');
        $spy = $this->spyOnRail('stripe');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9003], 100.00, 'Test::offered');

        $this->assertCount(1, $spy->calls,
            'A store that offers Stripe must still be able to refund through it. Outcome: '
            . json_encode($answer['outcome']));
        $this->assertSame('ch_gap1116_capture', $spy->calls[0]['captureReference']);
        $this->assertTrue($answer['capture_reference_present']);
    }

    /**
     * A STORE THAT HOLDS THE CREDENTIAL AND HAS THE GATEWAY SWITCHED OFF STILL REFUNDS — the case
     * that was missing when this guard was first written, and the one the required gate found.
     *
     * Keying the refund on the storefront toggle made **31 cases across all eight gateway-refund
     * suites** fail, and the census of their fixtures said why: every one writes a CREDENTIAL for
     * its provider and not one writes the enable flag. A driver cannot authenticate without the
     * credential, so a store holding one has configured the provider and may have captured through
     * it; a merchant who has since switched the gateway off must still be able to give that money
     * back. This case is that shape exactly: the credential present, the flag explicitly `'off'`.
     */
    public function test_a_store_with_the_credential_but_the_gateway_switched_off_still_refunds(): void
    {
        [, $store] = $this->railTenant();
        $order = $this->refundableOrder($store, 'stripe');

        $this->offerRail($store, 'stripe', 'off');
        $this->writeSetting($store, 'stripe_secret_key', 'sk_test_configured_store');

        $spy = $this->spyOnRail('stripe');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9008], 100.00, 'Test::credential');

        $this->assertCount(1, $spy->calls,
            'A store that configured Stripe and later switched it off must still be able to refund '
            . 'what it captured. Outcome: ' . json_encode($answer['outcome']));
    }

    /**
     * EVERY RAIL, ON ITS OWN CREDENTIAL FIELD, so the union is not proved against Stripe alone —
     * the eight suites that failed cover seven different providers and three different field
     * shapes (`*_api_key`, `*_secret_key`, `*_pay_private_key`).
     */
    public function test_every_rails_own_credential_field_is_enough_on_its_own(): void
    {
        $disposition = [];

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            $fields = OfferedPaymentRail::credentialFieldsFor($rail);

            $this->assertNotEmpty($fields,
                "The catalogue names no credential field for the registered rail {$rail}, so the "
                . 'credential half of this gate can never answer for it and a merchant who '
                . 'switched it off could not refund.');

            [, $store] = $this->railTenant();
            $order = $this->refundableOrder($store, $rail);
            $this->writeSetting($store, $fields[0], 'configured-' . $rail);
            $spy = $this->spyOnRail($rail);

            $this->freshExecutor()->settle($order, (object) ['id' => 9009], 100.00, 'Test::cred-all');

            $disposition[$rail] = count($spy->calls) === 1 ? 'reached the provider' : 'WITHHELD';
        }

        $this->assertSame(
            array_fill_keys(app(RefundDriverRegistry::class)->paymentTypes(), 'reached the provider'),
            $disposition
        );
    }

    /**
     * AND A `_unfo` OR `_mode` ROW IS NOT A CREDENTIAL. Both are present on stores that never
     * configured the provider (`braintree_mode`, `authorizenet_mode` default to a value, and
     * `*_unfo` is the merchant's own description), so counting them would make the credential half
     * answer for every store and the gate would be vacuous.
     */
    public function test_a_mode_or_description_row_is_not_a_credential(): void
    {
        [, $store] = $this->railTenant();
        $order = $this->refundableOrder($store, 'braintree');

        $this->writeSetting($store, 'braintree_mode', 'sandbox');
        $this->writeSetting($store, 'braintree_pay_unfo', 'Pay by card');

        $spy = $this->spyOnRail('braintree');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9010], 100.00, 'Test::mode');

        $this->assertSame([], $spy->calls,
            'A mode or a description is not a credential, so it must not open the provider call. '
            . 'Outcome: ' . json_encode($answer['outcome']));
        $this->assertSame(OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED, $answer['outcome']->reason);
        $this->assertNotContains('braintree_mode', OfferedPaymentRail::credentialFieldsFor('braintree'));
        $this->assertNotContains('braintree_pay_unfo', OfferedPaymentRail::credentialFieldsFor('braintree'));
    }

    /**
     * THE LITERAL `on`. A merchant who switched Stripe OFF has a non-empty `'off'` row, so
     * `!empty()` here would read as an offer — the mutant this case exists for. Measured: with
     * `=== 'on'` replaced by `!empty()` every other case in this file stayed green.
     */
    public function test_a_rail_flag_that_is_not_the_literal_on_is_not_an_offer(): void
    {
        $disposition = [];

        foreach (['off', '0', 'false', 'ON', 'on '] as $value) {
            [, $store] = $this->railTenant();
            $order = $this->refundableOrder($store, 'stripe');
            $this->offerRail($store, 'stripe', $value);
            $spy = $this->spyOnRail('stripe');

            $this->freshExecutor()->settle($order, (object) ['id' => 9004], 100.00, 'Test::flag');

            $disposition[$value] = count($spy->calls) === 0 ? 'withheld' : 'REACHED THE PROVIDER';
        }

        $this->assertSame(
            ['off' => 'withheld', '0' => 'withheld', 'false' => 'withheld', 'ON' => 'withheld', 'on ' => 'withheld'],
            $disposition,
            'Only the literal "on" is an offer; anything else must withhold the provider call.'
        );
    }

    /** ONE STORE'S OFFER IS NOT ANOTHER'S — the flag is read by name AND store id. */
    public function test_one_stores_enabled_rail_does_not_open_anothers(): void
    {
        [, $offering] = $this->railTenant();
        [, $other] = $this->railTenant();

        $this->offerRail($offering, 'stripe');

        $order = $this->refundableOrder($other, 'stripe');
        $spy = $this->spyOnRail('stripe');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9005], 100.00, 'Test::tenant');

        $this->assertSame([], $spy->calls,
            'Another store having Stripe on must not open this one. Outcome: '
            . json_encode($answer['outcome']));
        $this->assertSame(OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED, $answer['outcome']->reason);
    }

    // =============================================================================================
    //  NARROWNESS — what the guard must never reach
    // =============================================================================================

    /**
     * A PAYMENT TYPE WITH NO DRIVER NEVER REACHES THE QUESTION. `settle()` has already returned
     * `outcome: null, has_driver: false` — the pre-rail behaviour for every gateway without a
     * driver — so this is the structural reason the guard cannot widen into a payment-method
     * allowlist even if the store offers nothing.
     */
    public function test_a_payment_type_with_no_driver_is_untouched_by_the_guard(): void
    {
        $disposition = [];

        foreach (['cod', 'payu', 'bank_transfer', 'whatsapp', 'paystack'] as $type) {
            [, $store] = $this->railTenant();
            $order = $this->refundableOrder($store, $type);

            $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9006], 100.00, 'Test::nodriver');

            $disposition[$type] = [
                'has_driver' => $answer['has_driver'],
                'outcome' => $answer['outcome'],
            ];
        }

        foreach ($disposition as $type => $answer) {
            $this->assertFalse($answer['has_driver'], "{$type} must resolve no refund driver.");
            $this->assertNull($answer['outcome'],
                "{$type} must keep the pre-rail answer (outcome null), not gain a refusal from a "
                . 'gate that is about rails.');
        }
    }

    /**
     * `UNAVAILABLE`, NOT `REJECTED`. A merchant's own refund is not newly DENIED: it stays recorded
     * as approved and not settled, which is the answer every gateway without a rail already gets.
     * Rejecting instead would be a new refusal of a merchant action, which was not authorised.
     */
    public function test_the_refusal_is_unavailable_rather_than_a_rejection(): void
    {
        [, $store] = $this->railTenant();
        $order = $this->refundableOrder($store, 'stripe');
        $this->spyOnRail('stripe');

        $answer = $this->freshExecutor()->settle($order, (object) ['id' => 9007], 100.00, 'Test::state');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $answer['outcome']->state);
        $this->assertNotSame(RefundOutcome::REJECTED, $answer['outcome']->state);
    }

    /**
     * THE SENTENCE IS TRANSLATED IN BOTH DIRECTIONS OF THIS BILINGUAL PRODUCT.
     *
     * Asserted HERE because `RefusalReasonsAreTranslatedTest` scans `app/` for STATIC `__()` keys
     * and this one is a class constant handed to `__()`, so that census does not see it. Keyed on
     * the constant, so renaming the sentence without translating it fails.
     */
    public function test_the_refusal_sentence_is_translated_in_both_locales(): void
    {
        $en = json_decode(file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertIsArray($en);
        $this->assertIsArray($ar);

        $key = OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED;

        $this->assertArrayHasKey($key, $en, 'The refusal is missing from resources/lang/en.json.');
        $this->assertArrayHasKey($key, $ar, 'The refusal is missing from resources/lang/ar.json.');
        $this->assertNotSame($en[$key], $ar[$key],
            'The Arabic entry is the English sentence, so the merchant reading Arabic is shown '
            . 'English. Both files having the key is not the same as it being translated.');
    }

    /** The predicate itself, for every rail, on a store that offers nothing. */
    public function test_the_predicate_refuses_every_rail_for_a_store_that_offers_nothing(): void
    {
        [, $store] = $this->railTenant();

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            foreach ([$rail, strtoupper($rail), '  ' . $rail . '  '] as $spelling) {
                $this->assertSame(
                    OfferedPaymentRail::REFUND_RAIL_NOT_OFFERED,
                    OfferedPaymentRail::refundRefusalFor(
                        (string) OfferedPaymentRail::railNamed($spelling),
                        $store->id
                    ),
                    "The predicate must refuse {$rail} spelled '{$spelling}'."
                );
            }
        }
    }

    // =============================================================================================
    //  ASSERTIONS AND FIXTURE
    // =============================================================================================

    /**
     * THE ORDER WAS WRITTEN AND THE STOCK MOVED — the checkout is unchanged, asserted on the shelf
     * as well as on the row, because a status code proves neither.
     */
    private function assertOrderWasWritten($response, $store, Product $product, string $expectedType): void
    {
        $body = (string) $response->getContent();

        $row = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'The order must still be written. Body: ' . $body);
        $this->assertSame($expectedType, (string) $row->payment_type,
            'The recorded payment_type must be exactly what the caller posted: the owner\'s ruling '
            . 'preserves the historical record verbatim.');
        $this->assertSame(
            self::OPENING_STOCK - 2,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'The checkout must still take its stock; nothing about this journey changed.'
        );
    }

    /**
     * AN ORDER WITH A CAPTURE REFERENCE ALREADY RECORDED UNDER THE RAIL IT NAMES.
     *
     * The reference is what makes the measurement honest: without one, `settle()` refuses at the
     * lookup and a "no provider call" assertion would pass whether or not this gate exists. With
     * one, the unguarded method reaches `$driver->refund()` — measured.
     *
     * The row is written for the DRIVER's canonical key (`strtolower(trim(...))`), which is the
     * label `GatewayRefundExecutor` looks a reference up under, while the ORDER keeps the spelling
     * it was given.
     */
    private function refundableOrder($store, string $paymentType)
    {
        $orderId = DB::table('orders')->insertGetId([
            'product_order_id' => 'gap1116-' . uniqid(), 'customer_id' => 0, 'is_guest' => 1,
            'product_id' => 1, 'delivery_id' => 0, 'delivered_status' => 0, 'return_status' => 0,
            'reward_points' => 0, 'order_date' => now(), 'payment_status' => 'Paid',
            'final_price' => 100, 'store_id' => $store->id,
            'payment_type' => $paymentType, 'currency_code' => 'USD',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('order_gateway_references')->insert([
            'store_id' => $store->id,
            'gateway' => strtolower(trim($paymentType)),
            'reference' => 'ch_gap1116_capture',
            'order_id' => $orderId,
            'capture_state' => 'captured',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('orders')->where('id', $orderId)->first();
    }

    /**
     * BIND A SPY IN PLACE OF THE REAL DRIVER, so "the provider call was constructed" is observable
     * without any provider host, credential or egress.
     *
     * THE REAL DRIVER'S CLASS IS LEARNED FROM A THROWAWAY REGISTRY and the spy is bound before the
     * registry the executor uses exists. `RefundDriverRegistry::for()` memoises what it resolved,
     * so asking the executor's own registry first would pin the REAL driver for the rest of the
     * test and the spy would record nothing while the provider was reached — a test that passes
     * for exactly the wrong reason. {@see freshExecutor()} is the other half of that guarantee.
     */
    private function spyOnRail(string $rail): object
    {
        $real = (new RefundDriverRegistry())->for($rail);

        $this->assertNotNull($real, "No driver is registered for {$rail}; this case is vacuous.");

        $spy = new class($rail) implements RefundDriver {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private string $rail)
            {
            }

            public function paymentType(): string
            {
                return $this->rail;
            }

            public function supportsPartialRefund(): bool
            {
                return true;
            }

            public function refund(
                string $captureReference,
                int $amountInMinorUnits,
                string $currencyCode,
                string $idempotencyKey
            ): RefundOutcome {
                $this->calls[] = compact('captureReference', 'amountInMinorUnits', 'currencyCode');

                return RefundOutcome::settled(
                    're_gap1116_spy',
                    $amountInMinorUnits,
                    $currencyCode,
                    'a spy stood in for the provider SDK; no provider was contacted'
                );
            }
        };

        $this->app->instance(get_class($real), $spy);

        return $spy;
    }

    /** A registry with nothing memoised, so the spy bound above is the driver that resolves. */
    private function freshExecutor(): GatewayRefundExecutor
    {
        return new GatewayRefundExecutor(new RefundDriverRegistry());
    }

    /**
     * ONE SETTINGS ROW, written the way the merchant's own screen writes it. Through the model, so
     * the `Cachable` read `Utility::GetValueByName()` performs is flushed by the write — a raw
     * insert would leave the pre-write set in place for the rest of the test under
     * `CACHE_STORE=array`, which CLAUDE.md records as three measured false readings.
     */
    private function writeSetting($store, string $name, string $value): void
    {
        \App\Models\Setting::putForStore($name, $value, $store->id, $store->created_by);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();
    }

    private function offerRail($store, string $rail, string $value = 'on'): void
    {
        $flag = OfferedPaymentRail::enableFlagFor($rail);

        $this->assertNotNull($flag, "No enable flag for {$rail}; the fixture cannot offer it.");

        DB::table('settings')->insert([
            'name' => $flag, 'value' => $value,
            'created_by' => $store->created_by, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function railTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap1116-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$merchant, $store];
    }

    /** @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: int} */
    private function apiCheckout(): array
    {
        [, $store] = $this->railTenant();

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'GAP1116', 'last_name' => 'Shopper',
            'email' => 'gap1116-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'gap1116-' . uniqid(), 'slug' => 'gap1116-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50.00, 'sale_price' => 50.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 100.00, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        return [$store, $customer, $product, $shippingId];
    }

    private function postPlaceOrder(
        $store,
        Customer $customer,
        int $shippingId,
        $paymentType,
        string $uri = 'place-order',
        array $extra = []
    ) {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('gap1116')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $uri, array_merge([
            'customer_id' => $customer->id,
            'billing_info' => $this->apiBilling(),
            'payment_type' => $paymentType,
            'method_id' => $shippingId,
        ], $extra));
    }

    private function postOrderSave($store, Customer $customer, int $shippingId, $paymentType)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('gap1116')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/order-save', [
            'customer_id' => $customer->id,
            'billing_info' => $this->apiBilling(),
            'payment_type' => $paymentType,
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ]);
    }

    /**
     * IDS, NOT NAMES — `order_billing_details`'s six geography columns are strings joined to
     * `countries.id` / `states.id` / `cities.id` (P1-ORD-15), and `railTenant()` seeds exactly
     * these three rows.
     */
    private function apiBilling(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'gap1116@example.test',
            'billing_user_telephone' => '555111222',
            'billing_address' => 'Street', 'billing_postecode' => '11111',
            'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
            'billing_company_name' => '',
            'delivery_address' => 'Street', 'delivery_postcode' => '11111',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }
}
