<?php

namespace App\Services;

use App\Support\Payments\PaymentCorrelation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * P1-SEC-22 (b). The answer to a payment that could not be started.
 *
 * Seven gateway handlers ended by flashing the caught exception variable itself into the session error -- the exception OBJECT. The layouts print the session error unescaped,
 * so the shopper was shown the exception's string form (message plus stack trace, with call arguments when `zend.exception_ignore_args` is off:
 * the SEC-17 reviewer printed fifteen characters of a gateway key that way), and the object was serialised into the session row. Midtrans was the
 * worst: `Config::$isProduction = false` is hard-coded, so every production-key merchant took that path on every checkout.
 *
 * A shopper gets a fixed sentence; the operator gets the class and the message in the log (never the trace and never the arguments).
 *
 * AND SINCE OPS-001 / `GAP-368`, THE PLATFORM GETS A ROW. This method is the single answer to a payment that could not be started —
 * TEN call sites across five classes (asserted, not counted by hand; EIGHT until owner decision `J63` routed both Paymera arms in on 2026-12-02) — which is why the integration-failure record is written HERE and nowhere else: `GAP-368`
 * deferred the work on the stated ground that it meant editing five payment controllers' return points, and the funnel this class
 * already is makes that premise false. The record carries the gateway, the exception CLASS, the rail and the time; it carries no
 * message, because a provider's message is provider payload and these rows are rendered on a cross-tenant operator screen (the
 * P1-SEC-17 reviewer printed fifteen characters of a gateway key out of one such message). The write cannot throw and cannot change
 * this method's answer: `PlatformIntegrationFailureLog::record()` catches everything, including its own table check, because the
 * migration is approved for development only and every production deployment today is the table-absent case.
 */
final class PaymentFailure
{
    /** How much of a provider's message the log keeps. */
    private const MESSAGE_LIMIT = 300;

    /**
     * OWNER DECISION `J63` (`GAP-402`) — THE REFUSAL CARRIES A REFERENCE, AND THE LOG IS REDACTED.
     * ============================================================================================
     *
     * > *"Use generic safe shopper-facing payment refusals with a correlation reference. Keep
     * > necessary sanitized diagnostic information in authorized operator logs. Never expose
     * > credentials, sensitive provider payloads or customer payment data."*
     *
     * TWO THINGS CHANGED HERE AND ONE DID NOT.
     *
     *   * **The payer is given a reference.** The sentence is the same generic one; a
     *     `PaymentCorrelation` reference is appended, and the SAME string goes into the log line.
     *     Without it the ruling would take the gateway's diagnostic away from the payer and give
     *     nothing back — which the owner's own cost note for `J63` says is the thing that makes
     *     support contact useless.
     *   * **A credential the caller holds is removed from the logged message.** `$redact`.
     *   * **The diagnostic itself stays**, truncated as before. `J63` keeps the gateway's own words
     *     for the operator; deleting them *"would destroy the only diagnostic a failed Paymera
     *     payment leaves."*
     *
     * WHY REDACTION IS BY VALUE AND NOT BY PATTERN. `GAP-402`'s bound is that the only text that can
     * reach here is whatever the gateway writes into its own error field, *"which cannot be
     * established from this repository"* — so no pattern for it can be anything but a guess. The
     * CALLER, however, is holding the two values that must not appear in it (the Paymera terminal id
     * and the username used as the Bearer token), so it passes them and they are removed by
     * equality. That is a fact about this request rather than a guess about a format.
     *
     * REDACT BEFORE TRUNCATE, AND THE ORDER IS THE WHOLE OF IT. Truncating first can cut a
     * credential in half and leave a prefix no later replacement matches, so a long gateway message
     * would ship part of the secret.
     * `PaymentRefusalCorrelationTest::test_a_credential_is_redacted_even_when_the_message_is_longer_than_the_log_truncation`
     * is that case, with the padding computed so sixteen characters of the credential fall inside
     * the cut; its first form used a round number, landed the credential wholly beyond the cut, and
     * PASSED against unredacted code by measuring the truncation.
     *
     * AN EMPTY SECRET IS NOT A WILDCARD. `Utility::GetValueByName()` answers `''` for a setting with
     * no row, so an unconfigured store passes empty strings here. They are dropped: blanking the
     * message for a store that has no credentials at all would destroy the one diagnostic that
     * explains the failure.
     *
     * THE REFERENCE DOES NOT REACH THE INTEGRATION-FAILURE ROW, and that is a stated residual rather
     * than an oversight: `PlatformIntegrationFailureLog` has no column for it, and adding one is a
     * migration. So a merchant's reference is findable in the log and not on the operator's
     * failure-history screen; that screen already carries no message for the same reason.
     *
     * `#[\SensitiveParameter]` ON `$redact`, AND IT IS A DEFECT THIS FIX INTRODUCED RATHER THAN
     * ONE IT INHERITED. Found by reviewing the `J63` change against
     * `.claude/agents/tenant-authz-reviewer.md`'s defect shape 5. **PHP records function ARGUMENTS
     * in a stack trace; locals are not recorded.** So turning two local variables in
     * `processPaymera()` into two arguments here opened a channel that did not exist before: any
     * throw inside this method — the log channel failing, `random_int()` with no entropy source,
     * the redirect builder — would put the merchant's terminal id and Bearer username into
     * `getTrace()`. **This repository has already been bitten by exactly that**, and this class's own
     * header records it: *"the shopper was shown the exception's string form (message plus stack
     * trace, with call arguments when `zend.exception_ignore_args` is off: the SEC-17 reviewer
     * printed fifteen characters of a gateway key that way)"*. That ini is `0` in
     * `php.ini-development` and in PHP's own built-in default, so "arguments are not recorded" is a
     * claim about one machine. The attribute makes PHP replace the value in the trace itself.
     * `RedactedSecretsAreNotInTraceArgumentsTest` proves the mechanism works on this build before
     * asserting the attribute is present, so it cannot pass by asserting a spelling.
     *
     * `$payerSentence` — THE REFERENCE MUST SURVIVE THE CALL SITE, AND AT ONE OF THE TEN IT DID NOT
     * (`GAP-1184`, found by independent review of the `J63` change).
     *
     * `BenefitPaymentController::initiatePayment()` answered a 4xx with
     * `$failure->with('error', __('Currency Not Supported.Contact To Your Site Admin'))`.
     * `RedirectResponse::with()` calls `session()->flash()` **immediately**, so that second call
     * REPLACED the sentence composed below — reference and all. The merchant got a sentence with no
     * reference while a reference was minted and written to the log: **the exact useless state the
     * owner's cost note for `J63` warns about**, where the diagnostic is taken from the payer and
     * nothing is given back. It was the only overriding call site, which
     * `PaymentRefusalCorrelationTest::test_no_call_site_replaces_the_flash_the_funnel_composed`
     * now measures instead of a reader checking ten of them.
     *
     * A gateway-specific sentence is legitimate under `J63` — generic, translated, naming no
     * provider payload — so the fix is not to forbid one but to compose it HERE, where the
     * reference is composed, so a call site cannot have one without the other. It must be a
     * translated literal the application owns; a provider's own words must never be passed in, and
     * nothing in this method would be able to tell the difference. That is why the parameter is
     * last, optional and documented, and why the call-site census above is the control for it.
     *
     * @param  array<int, mixed>  $redact  values the caller knows are secret — removed from the
     *                                     logged message by equality, never shown to anybody.
     * @param  string|null  $payerSentence  a generic, translated sentence this application owns, in
     *                                      place of the default one. NEVER a provider's message.
     */
    public static function redirectBack(\Throwable $e, string $gateway, #[\SensitiveParameter] array $redact = [], ?string $payerSentence = null): RedirectResponse
    {
        PlatformIntegrationFailureLog::record($gateway, $e);

        $reference = PaymentCorrelation::reference();

        Log::warning('Payment could not be started', [
            'gateway' => $gateway,
            'exception' => get_class($e),
            'reference' => $reference,
            'message' => self::diagnostic($e->getMessage(), $redact),
        ]);

        /*
         * THE SENTENCE IS RESOLVED INTO A VARIABLE BEFORE THE CONCATENATION, AND THAT IS NOT STYLE.
         * `.` binds tighter than `?:`, so an inline ternary here gives the TRUE arm the sentence
         * alone and the FALSE arm the whole `sentence . ' Reference: …'` — i.e. the override would
         * silently lose the reference again, which is the very defect this parameter exists to
         * close. Measured: the first form of this change failed
         * `test_a_gateway_specific_sentence_still_carries_the_reference` with the flash reading
         * exactly `Currency Not Supported.Contact To Your Site Admin`.
         *
         * A blank or whitespace-only override is not an override either: it would hand the payer a
         * reference with no sentence, which is worse than the generic one it replaced.
         */
        $sentence = (is_string($payerSentence) && trim($payerSentence) !== '')
            ? $payerSentence
            : __('The payment could not be started. Please try again or choose another payment method.');

        return redirect()->back()->with(
            'error',
            $sentence
            /*
             * `__('Reference')` — AN EXISTING KEY, DELIBERATELY, AND THE COLON IS OUTSIDE IT.
             *
             * `Reference` is already in all sixteen `resources/lang/*.json` files (`المرجع` in
             * Arabic). Inventing `'Reference:'` would have been a SEVENTEENTH untranslated string
             * on a payer-facing payment path for the sake of one punctuation mark, in a product
             * whose Arabic is maintained.
             *
             * `GAP-843` -- THE GENERIC SENTENCE BESIDE IT IS NOW TRANSLATED, AND THIS NOTE USED TO
             * SAY OTHERWISE. It read *"the generic sentence beside it is in NO lang file, so it
             * renders English for an Arabic shopper"*, which was true when it was written and was
             * the whole of `GAP-843`. It is not true now: the sentence is a key in both
             * `resources/lang/en.json` and `ar.json`, and `__()` resolves it to
             * `لم يتسنَّ بدء عملية الدفع. الرجاء المحاولة مرة أخرى أو اختيار طريقة دفع أخرى.`
             * (measured in both locales, 2026-12-14). Leaving the old wording here would send the
             * next reader hunting a closed defect, which CLAUDE.md §3 records as worse than a
             * wrong claim -- they verify a correct statement in the wrong place and conclude the
             * statement is wrong.
             *
             * WHAT THE MEASUREMENT TURNED UP INSTEAD was the same defect running the other way on
             * the same gateway: `PaymentController::handlePaymeraCallback()`, the routed Paymera
             * arm, flashed two payer-facing sentences as hardcoded ARABIC literals that were keys
             * in no file at all -- so an ENGLISH shopper read Arabic and no locale could change
             * it. Fixed in the same change;
             * `Tests\Unit\Localisation\PaymentRefusalIsLocalisedTest` holds both halves.
             */
            . ' ' . __('Reference') . ': ' . $reference
        );
    }

    /**
     * The provider's message, with the caller's own secrets taken out, then cut to the limit.
     *
     * Longest secret first, so a credential that CONTAINS another one (a terminal id that is a
     * prefix of the username, say) cannot be partly replaced and leave the rest readable.
     *
     * @param  array<int, mixed>  $redact
     */
    private static function diagnostic(string $message, #[\SensitiveParameter] array $redact): string
    {
        $secrets = [];

        foreach ($redact as $secret) {
            if (! is_scalar($secret)) {
                continue;
            }

            $secret = (string) $secret;

            /* An unconfigured setting is `''`, and `str_replace('', ...)` would be meaningless;
               a whitespace-only value is the same case. Neither is a secret. */
            if (trim($secret) === '') {
                continue;
            }

            $secrets[] = $secret;
        }

        usort($secrets, static fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($secrets as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        /*
         * `mb_substr`, NOT `substr` — `GAP-1186`, found by independent review.
         *
         * A byte cut lands in the middle of a multi-byte character and leaves an invalid UTF-8
         * tail. That is not hypothetical here: `PaymentService::processPaymera()` sends
         * `'lang' => 'ar'`, so the provider's own error text can be Arabic, where every character
         * is two bytes or more. An invalid tail is not merely ugly — the log context is JSON
         * encoded, and `json_encode()` fails on malformed UTF-8, so the whole context (gateway,
         * exception class, reference) could be lost from the line that exists to carry it.
         * `PlanPurchaseIntent` uses `mb_substr` everywhere for exactly this reason.
         *
         * The limit stays a count of CHARACTERS rather than bytes; 300 Arabic characters is a
         * longer byte string than 300 Latin ones, which is the correct reading of "how much of the
         * message the log keeps".
         */
        return mb_substr($message, 0, self::MESSAGE_LIMIT);
    }
}
