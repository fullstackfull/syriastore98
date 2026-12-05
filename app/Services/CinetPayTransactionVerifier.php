<?php

namespace App\Services;

/**
 * ASK CINETPAY WHETHER A TRANSACTION WAS PAID — THE ONE PLACE THAT ENDPOINT IS REACHED.
 * =================================================================================================
 *
 * Extracted from `CinetPayController::getPaymentStatus()` on 2026-12-05. The transport is
 * unchanged: the same URL, the same POST body, the same timeout, the same two TLS options passed
 * explicitly and positively. What changed is WHERE it lives, and that is the whole point.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY IT MOVED — A RAW HANDLE INSIDE A HANDLER IS A LIVE CALL ON EVERY CI RUN
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `Http::fake()` cannot see a `curl_init()` and there was nothing in the container to replace, so
 * the one test that reaches this call —
 * `PlanActivationRailguardTest::test_a_first_arrival_is_not_refused_by_the_guard`, whose entire
 * subject is that a FIRST arrival is *not* refused by the replay guard — made a real HTTPS POST to
 * CinetPay on every run of the required Feature gate, carrying `apikey`, `site_id` and
 * `transaction_id` built from test fixtures. Measured 2026-12-05 with a zero-egress probe over the
 * five plan-rail Security classes: once per run, and all 147 tests passed with the answer replaced
 * by a canned string, so nothing asserted anything about it.
 *
 * **THE USUAL REMEDY DOES NOT APPLY TO THAT TEST.** CLAUDE.md §3 says to choose an input the
 * handler refuses BEFORE the outbound call. Here that would delete the thing the test measures —
 * it exists to prove the guard does *not* refuse. So the rail had to become doubleable, which is
 * what this class is for. `PlanActivationRailguardTest`'s own docblock had already named the cause
 * (*"CinetPay opens a raw `curl` handle inside the controller"*) and recorded it as a limitation to
 * work around rather than as the defect.
 *
 * The precedent is in this repository twice over: `KhaltiPaymnetController` resolves
 * `app(Khalti::class)` for exactly this reason, and {@see PaytmTransactionVerifier} owns its
 * transport for this reason and for the stronger one below.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * IT IS A SEAM, NOT A SWAPPABLE TRANSPORT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * No property, no setter, no production binding: the container resolves this concrete class and
 * only a test replaces it. `TapPaymnetController::createTapCharge()` sets the same rule for the
 * same reason — *"a mutable transport on a payment path would be a worse thing than the defect
 * being fixed"* — and `CinetPayVerificationSeamTest` asserts both halves, that a bound double is
 * what the handler asks AND that the real class is what resolves when nobody binds one. A payment
 * verification resolved from a production binding is one provider line away from always answering
 * "paid".
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE AUTHORITATIVE "WAS THIS PAID?" ANSWER, AND IT USED TO ARRIVE OVER AN UNAUTHENTICATED
 * CHANNEL. `#137` AUDIT, 2026-12-04. This reasoning travels with the code it is about.
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `CURLOPT_SSL_VERIFYPEER => 0` meant the certificate chain was never checked, so **anyone able to
 * answer for the host below could write this method's answer** -- a hostile resolver, a DNS or ARP
 * answer, an egress proxy, or a self-signed certificate. And `CinetPayController::return_url()`
 * activates a subscription plan on `$response_body['code'] == '00'` from this call and nothing
 * else: no payment is initiated anywhere on that path, so an attacker who could answer for the
 * host activated the dearest plan for nothing. The credential cost is one registered, verified
 * account, because registration is open and `RegisteredUserController` writes `type = 'admin'`.
 *
 * THE HAZARD CLASS IS THIS REPOSITORY'S OWN, AND THE WORDS ARE {@see PaytmTransactionVerifier}'s:
 * the Paytm SDK disabled the same two options, so *"anyone able to answer for `securegw.paytm.in`
 * ... can return `{"STATUS":"TXN_SUCCESS",...}` and this class would have called it VERIFIED. A
 * verification whose answer the attacker can write is not a verification."*
 *
 * BOTH OPTIONS ARE PASSED EXPLICITLY AND POSITIVELY, for the same reason Paytm's are: a default is
 * not evidence, and `CURLOPT_SSL_VERIFYHOST => 2` is the half that would otherwise accept a
 * validly-chained certificate issued for ANY hostname -- which a free certificate for an
 * attacker-owned domain satisfies. `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads
 * this file's source and asserts both, and that no `CURLOPT_CAINFO` pins a bundle over the
 * operating system's own trust store.
 *
 * WHAT A DEPLOYMENT MUST CONFIRM. Enabling verification can only ever turn a silently-forged
 * answer into a connection error, never the reverse; but if the host's CA bundle cannot build a
 * chain to CinetPay's certificate the rail stops working rather than lying. That check belongs on
 * the live host and is in the closure package's production checklist, not here. **No outbound call
 * was made from this container to test any of this** -- the container has egress, which is the
 * whole reason this class exists.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS DELIBERATELY *NOT* IMPROVED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * **`print($err)` stayed.** Printing a cURL error into the response body is plainly wrong --
 *     it emits raw text before the handler's own redirect -- but the move was allowed on the
 *     condition that production behaviour is unchanged, and `return_url()` then feeds the return
 *     value to `json_decode()`. Fixing it is a behaviour change on a payment return and wants its
 *     own slice.
 *   * **Nothing is classified.** Unlike `PaytmTransactionVerifier`, this returns the provider's raw
 *     body and leaves `return_url()` to read `['code'] == '00'`. Giving CinetPay a
 *     VERIFIED/REFUSED/UNVERIFIABLE contract is the right destination and is a change to when a
 *     plan activates, which is an owner decision.
 *   * **The 25 credential-bearing INITIATION calls** -- `PaymentService`, `AamarpayController`,
 *     `NepalstePaymnetController`, `SSLCommerzPaymentController`, `PaiementProPaymentController`,
 *     `CinetPayController`'s own two initiation arms and `app/Libraries/Easebuzz/*` -- are a
 *     separate, lower-priority sweep recorded in the gap register. A gateway initiation that stops
 *     connecting is a shopper-visible outage and each wants its own production confirmation.
 *
 *     **THIS LINE READ "Measured 2026-12-05: no test reaches any of them" AND IT WAS FALSE.**
 *     Re-measured the same day over the 72 test classes that drive a checkout initiation or a plan
 *     purchase, rather than over the five plan-rail classes the first measurement used: FOUR
 *     classes reach SIX sites, 21 attempts in all — `PaymentService::processPaiementpro` (10),
 *     `PaymentService::processCinetPay` (3), `Khalti::verifyPayment` (4), `Payment::charge` (2),
 *     `Coingate::coingatePayment` (1) and `RazorpayPaymentController::getPaymentStatus` (1). They
 *     are contained (no packet leaves) and declared on those four classes, in both directions, by
 *     `Tests\Unit\Security\NoTestReachesALivePaymentHostTest::TESTS_THAT_DECLARE_AN_OUTBOUND_HOST`.
 *     The sweep is still a separate slice; what changed is that the claim is now the measurement's
 *     and not the other way round. Razorpay's is a VERIFICATION like this one, so it is the next
 *     seam rather than part of the initiation sweep.
 */
class CinetPayTransactionVerifier
{
    /**
     * CinetPay's transaction-status endpoint.
     *
     * A constant so that the string occurs exactly once under `app/`, which is what
     * `CinetPayVerificationSeamTest::test_the_check_endpoint_is_written_in_exactly_one_place_under_app()`
     * asserts -- a second occurrence would be a second transport no test can double.
     */
    public const CHECK_ENDPOINT = 'https://api-checkout.cinetpay.com/v2/payment/check';

    /**
     * What does CinetPay say about this transaction?
     *
     * The body is `CinetPayController::getPaymentStatus()`'s, verbatim, from `ea073f51b`. The
     * caller builds `$data` as `['apikey' => …, 'site_id' => …, 'transaction_id' => …]`.
     *
     * @param  array<string, mixed>  $data
     * @return string|null the provider's raw body, or null when the transfer failed (see the
     *                     `print($err)` note in the class docblock)
     */
    public function check(array $data)
    {
        $curl = curl_init();

        curl_setopt_array($curl, array(
            CURLOPT_URL => self::CHECK_ENDPOINT,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array(
                "content-type:application/json"
            ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if ($err)
            print ($err);
        else
            return ($response);
    }
}
