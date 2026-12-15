<?php

namespace Tests\Feature\Commerce;

use Tests\TestCase;

/**
 * THE PLAN-RAIL BENEFIT CATCH NO LONGER ANSWERS EVERY FAILURE WITH A CURRENCY SENTENCE. AUD-4.
 * =================================================================================================
 *
 * Found by the PR #140 deletion audit. `BenefitPaymentController::initiatePayment()` -- the SaaS PLAN
 * rail, a merchant buying a subscription -- wrapped its Tap charge in a catch that returned
 *
 *     redirect()->back()->with('error', __('Currency Not Supported.Contact To Your Site Admin'))
 *
 * for EVERY `\Throwable`, and recorded nothing. A wrong platform key, an unreachable provider, a 5xx
 * and a malformed body all read as a currency problem, and the log could not say which. The storefront
 * twin (`PaymentService::processBenefit`) had been narrowed in an earlier commit; this rail had not.
 *
 * WHAT IS PINNED, AND WHAT IS DELIBERATELY NOT.
 *
 *   * the failure goes through `PaymentFailure::redirectBack($th, 'benefit')`, which LOGS the gateway,
 *     the exception class and the first 300 characters of its message and answers with a fixed
 *     sentence;
 *   * the currency sentence is attached ONLY to a `ClientException` (every 4xx) and appears exactly
 *     once in the controller's code.
 *
 * NOT PINNED: that a 4xx means "currency". It does not -- a 401 from a wrong key is also a 4xx, and the
 * comment at the catch says so. The condition was left at "any 4xx" because Tap's codes for a rejected
 * currency cannot be verified from here (no credential exists in this container), and a guess would
 * silence the sentence where it IS true. This file therefore claims only that the sentence stopped
 * covering connection failures, 5xx and malformed bodies, and that the reason is now recorded.
 *
 * SOURCE-LEVEL, for the reason `GatewayCallbackDestinationTest` gives: the Guzzle client is constructed
 * inline, so nothing can be intercepted. Comments are stripped, so a sentence quoted in a docblock
 * cannot satisfy or break an assertion.
 */
class BenefitPlanRailFailureReasonTest extends TestCase
{
    private const CONTROLLER = 'app/Http/Controllers/BenefitPaymentController.php';

    private const SENTENCE = "__('Currency Not Supported.Contact To Your Site Admin')";

    /** Whitespace removed from the code AND from the needle, so a string literal compares like the rest. */
    private function squash(string $text): string
    {
        return preg_replace('/\s+/', '', $text);
    }

    /** The code of `initiatePayment()` only, because `call_back()` below it reads the same key. */
    private function initiatePayment(): string
    {
        $code = $this->code();
        $start = strpos($code, 'publicfunctioninitiatePayment(');
        $end = strpos($code, 'publicfunctioncall_back(');

        $this->assertIsInt($start, 'initiatePayment() is gone or renamed -- re-read this test');
        $this->assertIsInt($end, 'call_back() is gone or renamed, so the slice below has no end');
        $this->assertGreaterThan($start, $end);

        return substr($code, $start, $end - $start);
    }

    private function code(): string
    {
        $absolute = base_path(self::CONTROLLER);
        $this->assertFileExists($absolute, self::CONTROLLER.' has moved -- re-read this test');

        $out = '';

        foreach (token_get_all((string) file_get_contents($absolute)) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $this->squash($out);
    }

    public function test_premise_the_charge_request_is_still_wrapped_by_the_catch_this_file_reads(): void
    {
        $code = $this->initiatePayment();

        $this->assertSame(1, substr_count($code, "'https://api.tap.company/v2/charges'"),
            'the Tap charge POST has moved, so the assertions below describe another place');
        $this->assertSame(1, substr_count($code, "['benefit_secret_key']"),
            'initiatePayment() no longer reads the platform key, and the comment at the catch says it does');
    }

    /**
     * REVISED 2026-12-02, `GAP-1184`: BOTH CASES BELOW PINNED THE OLD SPELLING OF A CORRECT
     * PROPERTY, AND THE FIX THAT CORRECTED A `J63` DEFECT BROKE THEM. The reasoning they were
     * written for is kept verbatim in each, because none of it has stopped being true.
     *
     * What changed in the code: the catch used to be two statements —
     * `$failure = PaymentFailure::redirectBack($th,'benefit');` then
     * `return $th instanceof ClientException ? $failure->with('error', …) : $failure;` — and
     * `RedirectResponse::with()` flashes IMMEDIATELY, so that second call REPLACED the funnel's
     * `generic sentence + ' ' + Reference: <ref>` and the merchant got a sentence with no
     * correlation reference. The sentence now goes through the funnel as its fourth argument, so it
     * is composed WITH the reference instead of over it.
     *
     * So the needles are gone and the properties are not: the funnel is still the only thing that
     * answers this catch, and the currency sentence is still conditional on a 4xx. Each case now
     * asserts the property rather than one arrangement of tokens — which is what `CLAUDE.md` says
     * to do when a fix moves a surface a source census pins.
     */
    public function test_the_failure_is_recorded_through_the_shared_helper(): void
    {
        $code = $this->initiatePayment();

        /*
         * > *"the charge catch no longer records the failure through PaymentFailure::redirectBack(),
         * > so a wrong key, an outage and a bad body are again indistinguishable in the log"*
         *
         * Keyed on the call with its gateway argument rather than on the whole expression, so the
         * shape of the answer may change and the funnel may not be bypassed.
         */
        $this->assertSame(
            1,
            preg_match_all('/PaymentFailure::redirectBack\(\$th,\x27benefit\x27/', $code),
            'the charge catch no longer records the failure through PaymentFailure::redirectBack(), '
            .'so a wrong key, an outage and a bad body are again indistinguishable in the log'
        );

        /*
         * AND THE FUNNEL'S ANSWER IS RETURNED, NEVER HELD IN A VARIABLE FIRST — `GAP-1184`.
         *
         * That is the whole mechanism of the defect: the catch used to assign the answer to
         * `$failure` and call `->with('error', …)` on it three lines later, and
         * `RedirectResponse::with()` flashes immediately, so the funnel's `generic sentence + ' ' +
         * Reference: <ref>` was replaced by a sentence with no reference. A `return` cannot be
         * overridden.
         *
         * **AND THE FIRST FORM OF THIS ASSERTION WAS TOO BROAD, which is worth recording.** It
         * counted every `->with('error'` in the method and read 3 — because `initiatePayment()`
         * legitimately refuses an invalid coupon and a deleted plan BEFORE any charge exists, and
         * neither of those goes near the funnel. An assertion that calls a correct refusal a defect
         * is the kind that gets weakened later rather than trusted.
         *
         * The general control is `PaymentRefusalCorrelationTest::test_no_call_site_replaces_the_flash_the_funnel_composed()`,
         * which walks the tokens of every `app/` caller and finds the funnel's answer whether it is
         * chained directly or held in a variable. This is the narrow, local form of the same
         * property, kept here because this file is the one a reader opens about THIS catch.
         */
        $this->assertSame(
            substr_count($code, 'PaymentFailure::redirectBack('),
            substr_count($code, 'return\\App\\Services\\PaymentFailure::redirectBack('),
            'a PaymentFailure::redirectBack() answer in initiatePayment() is held in a variable '
            .'rather than returned. RedirectResponse::with() flashes immediately, so anything that '
            .'then calls ->with(\'error\', …) on it replaces the funnel\'s sentence AND the '
            .'correlation reference (GAP-1184).'
        );
    }

    public function test_the_currency_sentence_is_attached_only_to_a_client_exception(): void
    {
        $code = $this->initiatePayment();
        $sentence = $this->squash(self::SENTENCE);

        $this->assertSame(1, substr_count($code, $sentence),
            'the currency sentence must appear exactly once in initiatePayment()');

        /*
         * > *"the currency sentence is no longer conditional on a 4xx, so every failure reads as a
         * > currency problem again"*
         *
         * The property, not the arrangement: the sentence's only occurrence must sit inside a
         * `$th instanceof ClientException ?` ternary. Measured from the ternary's own text so that
         * an `if`/`else` rewrite, a match expression or a different variable name fails here and
         * gets looked at, rather than a reflow doing it.
         */
        $conditional = $this->squash('$th instanceof \\GuzzleHttp\\Exception\\ClientException ?');

        $this->assertSame(1, substr_count($code, $conditional),
            'the currency sentence is no longer conditional on a 4xx, so every failure reads as a currency problem again');

        $at = strpos($code, $sentence);
        $test = strpos($code, $conditional);

        $this->assertNotFalse($at);
        $this->assertNotFalse($test);

        $this->assertLessThan(
            $at,
            $test,
            'the currency sentence appears BEFORE the 4xx test, so it is not the ternary\'s true '
            .'arm and every failure can still read as a currency problem'
        );
    }
}
