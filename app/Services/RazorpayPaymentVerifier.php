<?php

namespace App\Services;

/**
 * ASK RAZORPAY WHAT A PAYMENT IS — THE ONE PLACE THAT ENDPOINT IS REACHED.
 * =================================================================================================
 *
 * Extracted from `RazorpayPaymentController::getPaymentStatus()` on 2026-12-05. The transport is
 * unchanged: the same URL, the same GET verb, the same basic-auth credential pair, the same
 * `json_decode()` of the body. What changed is WHERE it lives, and that is the whole point.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY IT MOVED — A RAW HANDLE INSIDE A HANDLER IS A LIVE CALL ON EVERY CI RUN
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `Http::fake()` cannot see a `curl_init()` and there was nothing in the container to replace, so
 * `PlanPaymentNewlyGuardedTest` -- whose subject is that an ENABLED provider gets PAST the
 * fail-closed guard -- reached this call on every run of the required Feature gate and had to
 * DECLARE `api.razorpay.com` as a host it may attempt. Measured 2026-12-05 over the 72 classes that
 * drive a checkout initiation or a plan purchase: one attempt per run.
 *
 * TWO CORRECTIONS AN INDEPENDENT REVIEW MADE TO THAT SENTENCE, both of which this file had wrong
 * and the second of which overstated a leak:
 *
 *   WHOSE KEYS. Not the merchant's. `RazorpayPaymentController::paymentConfig()` branches on
 *   `Auth::user()->type == 'admin'` and reads `getSuperAdminAllSetting()` -- and every merchant IS
 *   type `admin` in this codebase -- so the pair on this rail is the PLATFORM OPERATOR's configured
 *   Razorpay pair, shared across every tenant. (The `else` limb calls
 *   `Utility::getCompanyPaymentSetting()`, which is declared nowhere in the repository: six call
 *   sites, zero declarations, and `Utility extends Model`, so it is a 500, not a fallback.) That
 *   runs in the direction that makes the seam MORE worth having, not less.
 *
 *   WHAT THE MEASURED RUN ACTUALLY SENT. `':'`. The only case that reaches the call is
 *   `PlanPaymentNewlyGuardedTest::test_an_enabled_provider_gets_past_the_guard()`, and it calls
 *   `seedSuperAdminCurrency()` with no `$extra`, so the sole `settings` row is `CURRENCY_NAME` and
 *   both keys fell back to `''`. So no credential VALUE left this container on that path -- the
 *   defect is the ATTEMPT, with a caller-shaped payment id, once per required run, and on any
 *   installation that has saved its Razorpay settings it is the operator's real pair.
 *
 * Both halves matter for the same reason: a sentence that overstates what leaked is the kind of
 * claim an incident response acts on.
 *
 * **THE USUAL REMEDY DOES NOT APPLY TO THAT TEST**, for the same reason it did not apply to
 * CinetPay's: CLAUDE.md §3 says to choose an input the handler refuses BEFORE the outbound call,
 * and here that would delete the thing the test measures -- it exists to prove the guard does
 * *not* refuse an enabled provider. So the rail had to become doubleable.
 *
 * {@see CinetPayTransactionVerifier} is the immediate precedent and named this one as the next:
 * *"Razorpay's is a VERIFICATION like this one, so it is the next seam rather than part of the
 * initiation sweep."* {@see PaytmTransactionVerifier} owns its transport for the same reason and
 * for the stronger one below, and `KhaltiPaymnetController` resolves `app(Khalti::class)`.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * IT IS A SEAM, NOT A SWAPPABLE TRANSPORT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * No property, no setter, no production binding: the container resolves this concrete class and
 * only a test replaces it. `RazorpayVerificationSeamTest` asserts both halves -- that a bound
 * double is what the handler asks AND that the real class is what resolves when nobody binds one.
 * A payment verification resolved from a production binding is one `AppServiceProvider` line away
 * from always answering "paid".
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * TLS VERIFICATION IS NOW PASSED EXPLICITLY, AND IT WAS NOT A `#137` FINDING
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The controller set NO TLS option at all -- neither the disabling value nor a truthful one -- so
 * this channel never appeared in `Tests\Unit\Security\OutboundTlsVerificationCensusTest`, which
 * measures sites that *disable* verification. It was relying on libcurl's defaults, and this
 * repository's standing rule is that **a default is not evidence**: `CURLOPT_SSL_VERIFYHOST` is
 * the half that would otherwise accept a validly-chained certificate issued for ANY hostname, which
 * a free certificate for an attacker-owned domain satisfies. Both halves are therefore passed
 * positively here, which is not a behaviour change -- libcurl already does both -- and no
 * `CURLOPT_CAINFO` is set, so the trust anchor stays the operating system's own store, the
 * provider-supported configuration and the one thing a deployment can manage without a code change.
 *
 * It matters on this channel in particular because the request carries the merchant's credential
 * pair in the clear to whoever answers for the host, and because `getPaymentStatus()` writes a
 * `PlanOrder` and calls `assignPlan()` from this answer.
 *
 * **The assertion lives in `RazorpayVerificationSeamTest`, not in the `#137` census.** Adding this
 * file to that census's `REPAIRED` map would state something false -- that a disabling value was
 * found here and repaired. The claim being made is narrower and it is made where it is true.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS DELIBERATELY *NOT* IMPROVED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * **The answer is still never judged.** `getPaymentStatus()` reads `$response->amount` and
 *     `$response->id` and nothing else: the payment's `status` is not tested, so a merchant's own
 *     ABANDONED or FAILED payment -- which Razorpay returns happily, with an amount -- activates
 *     the plan. That is why razorpay sits in `config('payments.plan_activation')` behind
 *     `GuardsPlanActivation`, which fails closed, and it is asserted by
 *     `PlanPaymentNewlyGuardedTest::test_razorpay_never_judges_the_provider_response_it_fetches()`.
 *     Adding the missing `status` check changes when a plan activates, which is an owner decision
 *     and a separate slice; moving the transport does not touch it.
 *   * **Nothing is classified.** Like CinetPay's and unlike `PaytmTransactionVerifier`, this hands
 *     back the provider's decoded body rather than a VERIFIED/REFUSED/UNVERIFIABLE verdict. Giving
 *     it one is the right destination and is the same owner decision as above.
 *   * **No `curl_close()` was added.** The controller never called one; the handle is now freed
 *     when this method returns instead of at the end of the handler, which is strictly earlier and
 *     changes nothing a provider can see.
 */
class RazorpayPaymentVerifier
{
    /**
     * Razorpay's payment-fetch endpoint, with the payment id appended.
     *
     * A constant so that the string occurs exactly once under `app/`, which is what
     * `RazorpayVerificationSeamTest::test_the_payment_endpoint_is_written_in_exactly_one_place_under_app()`
     * asserts -- a second occurrence would be a second transport no test can double.
     */
    public const PAYMENT_ENDPOINT = 'https://api.razorpay.com/v1/payments/';

    /**
     * What does Razorpay say this payment is?
     *
     * The body is `RazorpayPaymentController::getPaymentStatus()`'s, verbatim, plus the two TLS
     * options the class docblock explains.
     *
     * @param  string  $paymentId    the provider's payment id (a route parameter at the caller)
     * @param  string  $publicKey    `razorpay_public_key`, the basic-auth user
     * @param  string  $secretKey    `razorpay_secret_key`, the basic-auth password
     * @return mixed the provider's decoded body, or null when the transfer failed -- which is what
     *               `json_decode(false)` has always returned here, so an unreachable provider
     *               behaves exactly as it did before the extraction
     */
    public function fetch($paymentId, $publicKey, $secretKey)
    {
        $ch = curl_init(self::PAYMENT_ENDPOINT . $paymentId . '');
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
        curl_setopt($ch, CURLOPT_USERPWD, $publicKey . ':' . $secretKey);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        return json_decode(curl_exec($ch));
    }
}
