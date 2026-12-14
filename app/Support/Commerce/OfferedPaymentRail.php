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
 * This class is the server-side answer those writers use instead of trusting it outright.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A CONSTRAINT AND NOT A DERIVATION, SAID PLAINLY RATHER THAN DRESSED UP
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The owner's ruling asks for the column to be *"set from the server's own knowledge of which rail
 * actually processed the order"*. **NEITHER WRITER HAS THAT KNOWLEDGE, and that was measured rather
 * than assumed** — so this is the ruling's second branch (*"constrain the value ... and say so,
 * rather than pretending to derive it"*). The three measurements:
 *
 *   1. `place_order()` assigns the LITERAL `'Unpaid'` and consults no payment-status resolver, so
 *      no gateway is asked anything on that path. (`RelayChannelOrderGateTest::
 *      test_premise_place_order_asserts_an_unpaid_status_and_consults_no_resolver` holds this.)
 *   2. `ordersave()` derives its status through `PaymentVerificationService::
 *      resolveOrderPaymentStatus()`, whose evidence is `consumeVerification()` — a SESSION record
 *      written only by the web gateway-return controllers. On a token-authenticated API request
 *      there is none, so a gateway `payment_type` lands `Pending`: measured, not reasoned.
 *   3. **THE GATEWAY LEG THAT DOES EXIST ON THIS API PERSISTS NOTHING.**
 *      `Api\ApiController::payment_sheet()` creates a real Stripe PaymentIntent and its own comment
 *      says *"the order is written later, by `place_order`"* — and it returns the `clientSecret`
 *      and keeps neither the intent id nor a session record. So on the one journey where a rail
 *      genuinely DID run, the server still cannot say so at the write.
 *
 * **MEASUREMENT 3 IS ALSO WHY A RAIL NAME CANNOT SIMPLY BE REFUSED HERE.** `payment_list()`
 * advertises the whole gateway catalogue to the storefront client, store by store, and
 * `payment_sheet()` is a Stripe checkout whose order is written by `place_order()`. A rule that
 * refused every rail-bearing `payment_type` at these two doors would refuse that shipped journey.
 * The honest line is therefore not *"no rail may be named"* but **"a rail may be named only by a
 * store that offers it"** — which is exactly the question the platform already answers.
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
 * this class exists to close. For that to refuse a real customer, a driver would have to be
 * registered for a gateway the platform has no settings entry for;
 * `Tests\Unit\Commerce\RefundRailIsOfferableTest` asserts every registered rail has one, so such a
 * driver fails CI before it can reach a shopper.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IT DELIBERATELY DOES NOT JUDGE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Only payment types `RefundDriverRegistry` can SERVE. `cod`, `bank_transfer`, the two relay
 * spellings and all forty-odd gateways with no refund driver pass through untouched, exactly as
 * before — because none of them can steer a driver, and widening this into a general payment-method
 * allowlist would refuse live payment methods on stores that have them switched on. That is the
 * narrowness `StoreOffersRelayChannel`'s own docblock records as the boundary of what was
 * authorised, and it is kept here for the same reason.
 *
 * The judgement therefore WIDENS ON ITS OWN as rails land: the eighth driver is covered by the day
 * it is registered, with no edit here.
 *
 * @see \App\Rules\StoreOffersRefundRail
 * @see \App\Services\Payments\Refunds\RefundDriverRegistry
 * @see \App\Http\Controllers\PaymentSettingController::getPaymentGateways()
 */
class OfferedPaymentRail
{
    /**
     * THE REASON, AS A CONSTANT, so a test can key a refusal on this gate rather than on a status
     * code. `ApiResponser::error()` answers HTTP **200** with `{status: 0}` and both writers' own
     * success is HTTP 200 too, so the code separates nothing; and both handlers hold a dozen other
     * HTTP-200 refusals a "was it refused" assertion would be satisfied by.
     *
     * DISTINCT FROM `RelayChannel::DISABLED_REFUSAL` ON PURPOSE, although the two gates sit on the
     * same validator line: an identical sentence would make a case unable to tell which gate
     * answered.
     */
    public const NOT_OFFERED_REFUSAL = 'This store does not offer that payment provider.';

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
     * `(string) $paymentType` left all 23 cases of `StorefrontOrderPaymentRailNotCallerChosenTest`
     * and `RefundRailIsOfferableTest` GREEN — a SURVIVING MUTANT, measured — because it changes no
     * behaviour: `supports()` normalises before the lookup and {@see enableFlagFor()} normalises
     * before the catalogue comparison, so the raw string reaches two readers that each lower-case
     * it. The normalisation that IS load-bearing is `enableFlagFor()`'s, and removing THAT is
     * caught in three cases (the catalogue spells `Xendit` with a capital while the registry's key
     * is `xendit`, so a raw comparison makes a registered rail unofferable and the gate then
     * refuses every Xendit checkout). This line stays because it makes the method's contract
     * *"the registry's own key"* true of its return value, which `refusalFor()` hands to
     * `isOfferedBy()`.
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
     * records: `Utility::GetValueByName()` supplies no default, so `!empty()` would admit `'off'`
     * spelled any other way, and a merchant who has never seen the screen would be treated as
     * having switched a provider on.
     *
     * READ BY NAME AND STORE. `getAdminAllSetting()` with no arguments resolves its user from the
     * `web` guard, which is null for every storefront shopper, and falls through to the lowest-id
     * merchant on the platform; `P1-SEC-21 (b)` is that exact defect on a neighbouring read.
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
     * THE WRITERS' GATE IN ONE ANSWER: the reason to refuse, or null.
     *
     * Kept as one call so each order writer gains ONE expression on its EXISTING `payment_type`
     * rule line rather than a refusal block. `app/Http/Controllers/Api/ApiController.php` is named
     * by two of this repository's four `file:line` inventories, and the `payment_type` line of
     * `ordersave()` carries a comment naming two observability rows keyed on line numbers in that
     * method — read it there rather than from a copy here, because a line number repeated in a
     * second file is a figure nothing checks and goes stale on the next insertion above it. An
     * inserted refusal block would move those rows for no behavioural gain.
     */
    public static function refusalFor($paymentType, $storeId): ?string
    {
        $rail = self::railNamed($paymentType);

        if ($rail === null) {
            /* The registry serves no driver for this value, so it can steer none. Unchanged. */
            return null;
        }

        return self::isOfferedBy($rail, $storeId) ? null : self::NOT_OFFERED_REFUSAL;
    }
}
