<?php

namespace App\Support\Commerce;

use App\Http\Controllers\PaymentSettingController;
use App\Models\Utility;
use App\Services\Payments\Refunds\RefundDriverRegistry;

/**
 * WHICH REFUND RAILS A STORE ACTUALLY OFFERS — `GAP-1116`.
 * =================================================================================================
 *
 * `RefundDriverRegistry::for()` keys on `orders.payment_type`, so that column decides WHICH
 * PROVIDER'S API a refund is sent to. At the two storefront API order writers
 * (`Api\ApiController::place_order()` and `::ordersave()`) the column is assigned straight from the
 * request body, so the string that selects the provider was chosen by whoever placed the order.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE GUARD IS ON THE REFUND EXECUTION PATH, NOT ON THE ORDER WRITE — AND THE FIRST ATTEMPT WAS
 * WRONG IN A WAY WORTH KEEPING WRITTEN DOWN
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **The column keeps taking the shopper's label.** An order row is a historical record and the
 * owner's ruling preserves it: *"Existing orders keep their recorded `payment_type` exactly as it
 * is ... no change to what the API accepts or answers for existing clients."* What must be refused
 * is **sending a refund down a provider's API the store does not offer**, so the check belongs
 * where that call is constructed: {@see \App\Services\Payments\Refunds\GatewayRefundExecutor::settle()}.
 *
 * **THE FIRST PLACEMENT PUT THIS ON BOTH WRITERS' `payment_type` VALIDATION RULE AND REDDENED AN
 * EXISTING SECURITY CONTROL.** `RelayChannelOrderGateTest::
 * test_place_order_still_takes_an_ordinary_cod_checkout` loops `['cod', 'stripe', 'bank_transfer']`
 * against a fresh store and asserts all three complete; its docblock states the contract in so many
 * words — *"A `cod` checkout on a store with no payment-method rows at all is the ordinary
 * storefront journey and must be untouched: `RelayChannel::canonicalise()` answers null for `cod`,
 * `stripe`, `payu` and the other forty-nine spellings"*. So by an existing control's own stated
 * contract a `stripe` checkout on a settings-free store IS the ordinary journey, and a rule that
 * refuses it is the general payment-method allowlist that `StoreOffersRelayChannel`'s docblock
 * records as the unauthorised business change — narrowed to the subset of types that happen to have
 * refund drivers, which does not make it a different thing. Measured both ways: that file is 44
 * passed on the integration head without this branch, and the `stripe` arm failed with
 * `{"status":0,...,"This store does not o..."}` with the rule on the line. **The reasoning was
 * right and the placement was wrong.**
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE WRITERS COULD NOT HAVE DERIVED THE RAIL EITHER — measured, and still the reason this is a
 * CONSTRAINT on the refund rather than a correction of the column
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. `place_order()` assigns the LITERAL `'Unpaid'` and consults no payment-status resolver, so
 *      no gateway is asked anything on that path. (`RelayChannelOrderGateTest::
 *      test_premise_place_order_asserts_an_unpaid_status_and_consults_no_resolver` holds this.)
 *   2. `ordersave()` derives its status through `PaymentVerificationService::
 *      resolveOrderPaymentStatus()`, whose evidence is `consumeVerification()` — a SESSION record
 *      written only by the web gateway-return controllers. On a token-authenticated API request
 *      there is none, so a gateway `payment_type` lands `Pending`: measured, not reasoned. **The
 *      GAP-1116 register row says both writers set `Unpaid`; that half is wrong.**
 *   3. **THE GATEWAY LEG THAT DOES EXIST ON THIS API PERSISTS NOTHING.**
 *      `Api\ApiController::payment_sheet()` creates a real Stripe PaymentIntent and its own comment
 *      says *"the order is written later, by `place_order`"* — and it returns the `clientSecret`
 *      and keeps neither the intent id nor a session record. So on the one journey where a rail
 *      genuinely DID run, the server still cannot say so at the write. (That dropped id is the
 *      `REFERENCE_REACHABLE_BUT_UNRECORDED` shape for this API leg, reported separately.)
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE SAFE SET IS READ, NOT RESTATED — and the spelling is why that matters
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentSettingController::getPaymentGateways()` is this platform's own gateway catalogue: 52
 * entries, each an `id` and the `settings` row name that switches it on. It is already the
 * authority the admin API reads (`Api\DashboardController::getActivePaymentMethods()`), so this is
 * one more reader of an existing answer rather than a second list to keep in step.
 *
 * **A HAND-WRITTEN FLAG MAP WOULD HAVE BEEN WRONG, MEASURED:** the enable-flag names are NOT a
 * function of the payment type. `is_Xendit_enabled`, `is_Senangpay_enabled` and
 * `is_Paymera_enabled` carry a capital, the other forty-nine do not, so `'is_' . $type . '_enabled'`
 * answers a row that does not exist for Xendit — a rail the registry serves. Reading the catalogue
 * cannot drift from the merchant's own settings screen; a derived string can, and silently.
 *
 * **IT FAILS CLOSED, AND A RATCHET MAKES THAT UNREACHABLE.** A rail the catalogue does not name is
 * treated as not offered, because the alternative — passing a rail nobody can check — is the defect
 * this class exists to close. For that to withhold a real merchant's gateway refund, a driver would
 * have to be registered for a gateway the platform has no settings entry for;
 * `Tests\Unit\Commerce\RefundRailIsOfferableTest` asserts every registered rail has one, so such a
 * driver fails CI before it can reach an order.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IT DELIBERATELY DOES NOT JUDGE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Nothing about any checkout. No order is refused, no `payment_type` is rewritten and no API
 * response changes: the only behaviour that moves is whether `settle()` constructs a provider call.
 * And it is asked only for a type `RefundDriverRegistry` already served a driver for — `cod`,
 * `bank_transfer`, the two relay spellings and the forty-odd gateways with no refund driver never
 * reach it, because `settle()` has already returned by then with `outcome: null`, the pre-rail
 * behaviour. That ordering is the structural reason this cannot widen, and it is asserted.
 *
 * The judgement therefore WIDENS ON ITS OWN as rails land: the eighth driver is covered by the day
 * it is registered, with no edit here.
 *
 * @see \App\Services\Payments\Refunds\GatewayRefundExecutor::settle()
 * @see \App\Services\Payments\Refunds\RefundDriverRegistry
 * @see \App\Http\Controllers\PaymentSettingController::getPaymentGateways()
 */
class OfferedPaymentRail
{
    /**
     * THE REASON, AS A CONSTANT, so a test can key the refusal on this gate rather than on a state.
     *
     * `RefundOutcome::unavailable()` is also what a missing capture reference answers, two lines
     * further down the same method, so `outcome->state` separates nothing; only the sentence does.
     *
     * Merchant-facing, in the register of its sibling (*"This order has no payment reference from
     * the gateway, so a refund cannot be sent to it."*), and translated in both
     * `resources/lang/en.json` and `resources/lang/ar.json`.
     */
    public const REFUND_RAIL_NOT_OFFERED = 'This order names a payment provider this store has not configured, so a refund cannot be sent to it.';

    /**
     * The registry's own key for this value, or null when the registry serves no driver for it.
     *
     * NORMALISED BY THE REGISTRY ITSELF — `RefundDriverRegistry::for()` lower-cases and trims
     * before it looks a driver up, so `' MoLLiE '` resolves to `MollieRefundDriver` and a check
     * that compared raw strings would be evaded by a capital. Asking `supports()` the same question
     * the attack asks is what makes this impossible to be short by a spelling.
     *
     * **THE `strtolower(trim(...))` ON THIS LINE IS DEFENCE IN DEPTH AND NOT THE CONTROL, AND THAT
     * IS RECORDED RATHER THAN PAPERED OVER WITH A WEAKER MUTATION.** Replacing it with a bare
     * `(string) $paymentType` left every case of the two GAP-1116 suites GREEN — a SURVIVING
     * MUTANT, measured — because it changes no behaviour: `supports()` normalises before the lookup
     * and {@see enableFlagFor()} normalises before the catalogue comparison, so the raw string
     * reaches two readers that each lower-case it. The normalisation that IS load-bearing is
     * `enableFlagFor()`'s, and removing THAT is caught in three cases (the catalogue spells
     * `Xendit` with a capital while the registry's key is `xendit`, so a raw comparison makes a
     * registered rail unofferable and the gate then withholds every Xendit refund).
     */
    public static function railNamed($paymentType): ?string
    {
        if (! is_string($paymentType) && ! is_int($paymentType) && ! is_float($paymentType)) {
            /* An array or an object names no payment method. `(string)` on an array is a PHP
               warning that yields `Array`, which the registry serves no driver for anyway; this
               branch simply declines to provoke it. */
            return null;
        }

        $normalised = strtolower(trim((string) $paymentType));

        return app(RefundDriverRegistry::class)->supports($normalised) ? $normalised : null;
    }

    /**
     * The `settings` row name that switches a payment type on, from the platform's own catalogue.
     *
     * Null when the catalogue does not name it. Compared on the NORMALISED id, because the
     * catalogue spells three of its ids with a capital (`Xendit`, `Senangpay`, `Paymera`) and the
     * registry's keys are lower-case.
     */
    public static function enableFlagFor(string $paymentType): ?string
    {
        $wanted = strtolower(trim($paymentType));

        foreach ((new PaymentSettingController())->getPaymentGateways() as $gateway) {
            if (strtolower(trim((string) ($gateway['id'] ?? ''))) !== $wanted) {
                continue;
            }

            $flag = (string) ($gateway['fields'][0] ?? '');

            return $flag === '' ? null : $flag;
        }

        return null;
    }

    /**
     * Has this store switched the payment type on?
     *
     * THE LITERAL `'on'`, like `RelayChannel::isEnabledFor()` — and for the reason that class
     * records: `Utility::GetValueByName()` supplies no default for a gateway flag, so `!empty()`
     * would admit `'off'` and treat a merchant who has never seen the screen as having switched a
     * provider on. Only `is_cod_enabled` and `is_bank_transfer_enabled` are on by default
     * (`Utility`'s own defaults), and neither names a refund rail.
     *
     * READ BY NAME AND STORE. `getAdminAllSetting()` with no arguments resolves its user from the
     * `web` guard, which is null on a queued or storefront-initiated path, and falls through to the
     * lowest-id merchant on the platform; `P1-SEC-21 (b)` is that exact defect on a neighbouring
     * read. The empty-store-id guard below is what keeps `Utility::GetValueByName()`'s own
     * `getCurrentStore() ?: getRouteStoreId()` fallback out of this answer.
     */
    public static function isOfferedBy(string $paymentType, $storeId): bool
    {
        $flag = self::enableFlagFor($paymentType);

        if ($flag === null || empty($storeId)) {
            return false;
        }

        return Utility::GetValueByName($flag, $storeId) === 'on';
    }

    /**
     * The provider's CREDENTIAL field names from the same catalogue entry.
     *
     * `fields[0]` is the enable flag and is excluded; so are the trailing `*_unfo` (the merchant's
     * own description) and `*_mode` (test or live) entries, neither of which is a credential —
     * `authorizenet_mode` and `braintree_mode` are set on a store that has never been configured.
     * What is left is what the driver authenticates with: `stripe_secret_key`, `mollie_api_key`,
     * `Xendit_api_key`, `braintree_pay_private_key` and their siblings.
     *
     * @return list<string>
     */
    public static function credentialFieldsFor(string $paymentType): array
    {
        $wanted = strtolower(trim($paymentType));

        foreach ((new PaymentSettingController())->getPaymentGateways() as $gateway) {
            if (strtolower(trim((string) ($gateway['id'] ?? ''))) !== $wanted) {
                continue;
            }

            $fields = array_values(array_slice((array) ($gateway['fields'] ?? []), 1));

            return array_values(array_filter($fields, static function ($field) {
                $name = strtolower(trim((string) $field));

                return $name !== ''
                    && ! str_ends_with($name, '_unfo')
                    && ! str_ends_with($name, '_mode');
            }));
        }

        return [];
    }

    /** Does this store hold a credential for the provider? */
    public static function hasCredentialFor(string $paymentType, $storeId): bool
    {
        if (empty($storeId)) {
            return false;
        }

        foreach (self::credentialFieldsFor($paymentType) as $field) {
            if (trim((string) Utility::GetValueByName($field, $storeId)) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * THE REFUND PATH'S GATE IN ONE ANSWER: the reason to withhold the provider call, or null.
     *
     * `$rail` is the DRIVER'S own `paymentType()`, not the order's column — the registry has
     * already resolved one from the other by the time this is asked, and asking about the driver's
     * key is what makes a capitalised or padded column irrelevant here.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE QUESTION IS "HAS THIS STORE CONFIGURED THE PROVIDER", NOT "IS IT SWITCHED ON NOW", AND
     * THIRTY-ONE TESTS ARE WHY
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * The first version of this predicate asked `isOfferedBy()` alone — the storefront's on/off
     * flag. The required Feature gate answered with **31 failures across all eight gateway-refund
     * suites** (`StripeGatewayRefundTest`, `MollieGatewayRefundTest`, `BraintreeGatewayRefundTest`,
     * `XenditGatewayRefundTest`, `MidtransGatewayRefundTest`, `IyzipayGatewayRefundTest`,
     * `AuthorizeNetGatewayRefundTest`, `AsyncRefundDoublePayoutTest`), and the census of their
     * fixtures is the measurement that settled it: **every one of the eight writes a CREDENTIAL
     * row for its provider (`stripe_secret_key`, `mollie_api_key`, `Xendit_api_key`,
     * `braintree_pay_private_key`, …) and NOT ONE writes the enable flag.**
     *
     * That is not a fixture shortcut, it is the product: a driver cannot authenticate without the
     * credential, so a store that never configured a provider can never have captured through it,
     * while a merchant who has since switched a gateway OFF still holds the credential and still
     * has to be able to refund the captures they took through it. Keying a refund on the storefront
     * toggle would withhold those refunds — a new denial of a merchant's own action, which is not
     * what was authorised. Keying it on configuration refuses exactly the case this row is about:
     * a store with NO settings of that provider at all, which is what a forged `payment_type`
     * names.
     *
     * So the answer is the UNION: switched on, or holding a credential. It fails closed only for a
     * store that has neither, and `StorefrontOrderPaymentRailNotCallerChosenTest` asserts both
     * halves — a credential with no flag reaches the provider, and neither does not.
     */
    public static function refundRefusalFor(string $rail, $storeId): ?string
    {
        if (self::isOfferedBy($rail, $storeId) || self::hasCredentialFor($rail, $storeId)) {
            return null;
        }

        return self::REFUND_RAIL_NOT_OFFERED;
    }
}
