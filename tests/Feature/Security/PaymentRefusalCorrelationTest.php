<?php

namespace Tests\Feature\Security;

use App\Services\PaymentFailure;
use App\Support\Payments\PaymentCorrelation;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\StripsSourceComments;

/**
 * A SHOPPER GETS A GENERIC REFUSAL AND A REFERENCE. THE GATEWAY'S OWN WORDS STAY IN THE LOG.
 * Owner decision `J63` (`GAP-402`).
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim:
 *
 *   > *"Use generic safe shopper-facing payment refusals with a correlation reference. Keep
 *   > necessary sanitized diagnostic information in authorized operator logs. Never expose
 *   > credentials, sensitive provider payloads or customer payment data."*
 *
 * THE DEFECT, MEASURED. Both Paymera arms in `PaymentService` answered a failed payment with
 *
 *     redirect()->back()->with('error', 'Paymera Error: ' . $e->getMessage())
 *
 * and the exception they catch is thrown by this application as
 * `'Paymera API Error: ' . ($responseData['ErrorMessage'] ?? 'Unknown Error')` — so the text is
 * **GATEWAY-AUTHORED and of unknown content**, rendered into a payer's browser. `GAP-402` bounded
 * the exposure rather than guessing it: `Http::post()` is called WITHOUT `->throw()`, so a
 * `RequestException` carrying the response body is never raised here and a `ConnectionException`
 * carries only the URL. What remains is whatever Paymera writes into its own `ErrorMessage` field,
 * and **a gateway that echoes an invalid field back would echo `terminalId`** — which, with the
 * username used as the Bearer token, is the merchant's gateway credential.
 *
 * WHY THE REFERENCE IS THE LOAD-BEARING HALF AND NOT A COURTESY. The owner's own cost line for this
 * ruling is that the payer loses whatever genuine diagnostic the gateway's words carried, *"and each
 * [support] contact is only useful if the reference is a value the merchant can actually find in the
 * log."* So a generic sentence WITHOUT a reference would be strictly worse than the leak for the
 * person trying to get their payment through. Both halves are asserted here, and the reference in
 * the flash is asserted to be THE SAME STRING as the one in the log — not merely present in each.
 *
 * WHY THE FUNNEL AND NOT A SECOND MECHANISM. `PaymentFailure::redirectBack()` already is *"the
 * single answer to a payment that could not be started"*, and `IntegrationFailureRecordTest` already
 * reported the two Paymera catches as unfunnelled — *"routing them through the funnel would change
 * the sentence a merchant is shown on a payment path, which is a user-visible change to payment
 * behaviour rather than observability, so it is reported as a finding instead of taken
 * unilaterally."* `J63` is the owner authorising exactly that change. Building a second
 * generic-refusal path beside the funnel would be the shape `J4` had just finished removing.
 *
 * REDACTION IS BY VALUE, NOT BY PATTERN, and that is the only part of this that can be done without
 * the gateway's documentation. Nobody here knows what Paymera's `ErrorMessage` looks like — but the
 * handler is holding the two values that must not appear in it, so they are passed to the funnel and
 * removed from the logged message by equality. A pattern would be a guess about a format; an
 * equality check against the secret this request is actually using is not.
 *
 * AND THE ORDER OF THE TWO OPERATIONS IS A REAL BUG IF IT IS WRONG. The funnel truncates the message
 * to 300 characters. Truncating FIRST can cut a credential in half, leaving a prefix that the
 * redaction then does not match — so a long gateway message would ship a partial secret.
 * `test_a_credential_is_redacted_even_when_the_message_is_longer_than_the_log_truncation` is that
 * case, and it fails against the obvious implementation.
 *
 * WHAT THIS CANNOT DRIVE, so the pass is not over-read: neither Paymera arm is reachable. Both build
 * a live `Http::post()` to `egate-t.paymera.cc` from inside a private method, and one of them
 * (`processPaymera00000()`) is not called at all — `PaymentPathLoggingTest` already pins that
 * premise. So the behaviour is driven at the funnel, which IS directly callable, and the wiring is a
 * comment-stripped census.
 */
class PaymentRefusalCorrelationTest extends SecurityTestCase
{
    use StripsSourceComments;

    private const GENERIC = 'The payment could not be started. Please try again or choose another payment method.';

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /** Every `warning` the funnel wrote, as `[message, context]` pairs. */
    private function warnings(): array
    {
        $captured = [];

        try {
            Log::shouldHaveReceived('warning')
                ->withArgs(function ($message, $context = []) use (&$captured) {
                    $captured[] = [$message, $context];

                    return true;
                })
                ->atLeast()->once();
        } catch (\Throwable $nothingWasLogged) {
            return [];
        }

        return $captured;
    }

    /*
    |--------------------------------------------------------------------------
    | The shopper's half
    |--------------------------------------------------------------------------
    */

    /**
     * THE PAYER SEES THE GENERIC SENTENCE AND A REFERENCE, AND NOTHING THE GATEWAY WROTE.
     */
    #[Test]
    public function test_the_payer_is_given_the_generic_refusal_and_a_reference(): void
    {
        $response = PaymentFailure::redirectBack(
            new RuntimeException('Paymera API Error: terminal 99887766 is not permitted for currency SYP'),
            'paymera'
        );

        $flash = (string) $response->getSession()?->get('error');

        $this->assertStringContainsString(__(self::GENERIC), $flash,
            'the generic refusal is gone, so a payer is told nothing at all');

        $this->assertStringNotContainsString('99887766', $flash,
            'a value out of the gateway message reached the payer');
        $this->assertStringNotContainsString('Paymera API Error', $flash,
            'the gateway\'s own words reached the payer');
        $this->assertStringNotContainsString('not permitted', $flash,
            'the gateway\'s own words reached the payer');

        $this->assertMatchesRegularExpression(
            '/' . preg_quote(PaymentCorrelation::PREFIX, '/') . '[A-Z0-9]{8,}/',
            $flash,
            'the refusal carries no correlation reference, so the merchant has nothing to quote to '
            . 'support -- which is the half the owner\'s own cost line says the ruling depends on'
        );
    }

    /**
     * THE REFERENCE THE PAYER IS SHOWN IS THE REFERENCE IN THE LOG. Not "one each".
     *
     * Two independently minted references would satisfy "there is a reference in the flash" and
     * "there is a reference in the log" and be useless: support would be handed a value that
     * appears nowhere. This is the assertion that makes the pair load-bearing.
     */
    #[Test]
    public function test_the_reference_shown_to_the_payer_is_the_one_written_to_the_log(): void
    {
        $response = PaymentFailure::redirectBack(new RuntimeException('provider refused'), 'paymera');

        $flash = (string) $response->getSession()?->get('error');

        $this->assertNotSame([], $this->warnings(), 'the funnel logged nothing at all');

        preg_match('/(' . preg_quote(PaymentCorrelation::PREFIX, '/') . '[A-Z0-9]+)/', $flash, $shown);

        $this->assertNotEmpty($shown, 'no reference in the flash to compare');

        $logged = array_values(array_filter(array_map(
            fn ($pair) => $pair[1]['reference'] ?? null,
            $this->warnings()
        )));

        $this->assertContains(
            $shown[1],
            $logged,
            'the reference the payer was shown is in no log line, so quoting it to support finds '
            . 'nothing. Logged: ' . implode(', ', $logged)
        );
    }

    /**
     * A REFERENCE IS NOT GUESSABLE AND CARRIES NOTHING ABOUT THE PAYMENT.
     *
     * It is printed in a browser and read aloud to support, so it must not be derived from an order
     * id, a user id, a time or a credential: a reference that encodes the thing it refers to is a
     * disclosure wearing an identifier's costume.
     */
    #[Test]
    public function test_a_reference_is_random_and_encodes_nothing(): void
    {
        $references = [];

        for ($i = 0; $i < 64; $i++) {
            $references[] = PaymentCorrelation::reference();
        }

        $this->assertCount(64, array_unique($references),
            'two refusals were given the same reference, so the log cannot be searched by it');

        foreach ($references as $reference) {
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote(PaymentCorrelation::PREFIX, '/') . '[A-Z0-9]{' . PaymentCorrelation::LENGTH . '}$/',
                $reference,
                'a reference left its declared shape: ' . $reference
            );

            /* No ambiguous glyphs: this value is read over the phone and typed back in. */
            foreach (['O', '0', 'I', '1', 'L'] as $ambiguous) {
                $this->assertStringNotContainsString(
                    $ambiguous,
                    substr($reference, strlen(PaymentCorrelation::PREFIX)),
                    'a reference carries a glyph a human cannot dictate unambiguously'
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The operator's half
    |--------------------------------------------------------------------------
    */

    /**
     * THE DIAGNOSTIC SURVIVES — this is the half the owner kept, and a test that only asserted
     * absence would pass against a funnel that logged nothing.
     */
    #[Test]
    public function test_the_gateways_own_words_still_reach_the_operator_log(): void
    {
        PaymentFailure::redirectBack(
            new RuntimeException('Paymera API Error: currency SYP is not enabled on this terminal'),
            'paymera'
        );

        $messages = array_map(fn ($pair) => json_encode($pair[1]), $this->warnings());

        $this->assertNotSame([], $messages, 'the funnel logged nothing, so the diagnostic is gone');

        $this->assertStringContainsString(
            'currency SYP is not enabled on this terminal',
            implode(' ', $messages),
            'the gateway\'s diagnostic is in neither the payer\'s message nor the log, so the '
            . 'refusal is now undiagnosable by anybody. `J63` moved it; it did not delete it.'
        );
    }

    /** A credential the handler holds never reaches the log, however the gateway wrapped it. */
    public static function echoedCredentials(): array
    {
        return [
            'the terminal id, alone'        => ['TERM-99887766', 'TERM-99887766'],
            'the terminal id, wrapped'      => ['TERM-99887766', 'Paymera API Error: terminal TERM-99887766 refused'],
            'the bearer username'           => ['paymera_user_live_x7', 'Unauthorized for paymera_user_live_x7'],
            'twice in one message'          => ['TERM-99887766', 'TERM-99887766 / TERM-99887766 mismatch'],
        ];
    }

    #[DataProvider('echoedCredentials')]
    #[Test]
    public function test_a_credential_the_handler_holds_is_redacted_from_the_log(
        string $secret,
        string $gatewayMessage
    ): void {
        PaymentFailure::redirectBack(new RuntimeException($gatewayMessage), 'paymera', [$secret]);

        $logged = implode(' ', array_map(fn ($pair) => json_encode($pair[1]), $this->warnings()));

        $this->assertNotSame('', $logged, 'the funnel logged nothing, so this proves nothing');

        $this->assertStringNotContainsString(
            $secret,
            $logged,
            'the merchant\'s gateway credential reached the log because the gateway echoed it back'
        );
    }

    /**
     * REDACT BEFORE TRUNCATE. This case fails against the obvious implementation.
     *
     * The funnel cuts the logged message at 300 characters. Redacting afterwards cannot match a
     * credential the cut has already split, so a long gateway message would ship the credential's
     * prefix. The secret here straddles the boundary deliberately.
     */
    #[Test]
    public function test_a_credential_is_redacted_even_when_the_message_is_longer_than_the_log_truncation(): void
    {
        /*
         * THE PADDING IS ARITHMETIC, NOT A ROUND NUMBER, AND THE FIRST VERSION OF THIS CASE PASSED
         * AGAINST THE UNFIXED CODE BECAUSE IT WAS NOT.
         *
         * With 290 characters of padding the credential began at offset 309 -- entirely BEYOND the
         * funnel's 300-character cut -- so truncation removed it and the case was green with no
         * redaction anywhere. It was measuring the truncation.
         *
         * The prefix is 19 characters, so 265 of padding puts the credential at offset 284 and
         * leaves its first SIXTEEN characters inside the cut. A truncate-then-redact implementation
         * therefore logs `TERMINALSECRET99`, which is what the second assertion refuses.
         */
        $secret = 'TERMINALSECRET99887766';
        $straddle = 16;
        $prefix = 'Paymera API Error: ';
        $padding = str_repeat('x', 300 - strlen($prefix) - $straddle);
        $message = $prefix . $padding . $secret . ' refused';

        PaymentFailure::redirectBack(new RuntimeException($message), 'paymera', [$secret]);

        $logged = implode(' ', array_map(fn ($pair) => json_encode($pair[1]), $this->warnings()));

        $this->assertNotSame('', $logged, 'the funnel logged nothing, so this proves nothing');

        /*
         * The WHOLE secret is gone, and so is any prefix of it long enough to be the credential.
         * Asserting only on the full string would pass against a truncate-then-redact
         * implementation, which is the defect this case exists for.
         */
        $this->assertStringNotContainsString($secret, $logged, 'the credential reached the log in full');
        $this->assertStringNotContainsString(substr($secret, 0, $straddle), $logged,
            'a ' . $straddle . '-character prefix of the credential reached the log, which is the '
            . 'truncate-before-redact defect');
    }

    /**
     * AN EMPTY OR MISSING SECRET IS NOT A WILDCARD.
     *
     * `Utility::GetValueByName()` returns an empty string for a setting no row exists for, so an
     * unconfigured Paymera store passes `['', '']` here. A naive `str_replace('', ...)` is a no-op
     * in PHP, but a naive `preg_replace` or a loop that redacts "anything containing the secret"
     * would blank the whole message, destroying the diagnostic for exactly the misconfiguration a
     * reader is trying to diagnose.
     */
    #[Test]
    public function test_an_unconfigured_credential_does_not_blank_the_diagnostic(): void
    {
        PaymentFailure::redirectBack(
            new RuntimeException('Paymera API Error: terminalId is required'),
            'paymera',
            ['', null, '   ']
        );

        $logged = implode(' ', array_map(fn ($pair) => json_encode($pair[1]), $this->warnings()));

        $this->assertStringContainsString(
            'terminalId is required',
            $logged,
            'an unconfigured credential blanked the diagnostic, which is the one message an '
            . 'operator needs when the store has no Paymera settings at all'
        );
    }


    /**
     * THE DIAGNOSTIC IS CUT ON A CHARACTER BOUNDARY, NOT A BYTE ONE — `GAP-1186`.
     *
     * `diagnostic()` used `substr()`. `PaymentService::processPaymera()` sends `'lang' => 'ar'`, so
     * the provider's own error text can be Arabic, where every character is two bytes or more — and
     * a byte cut lands mid-character and leaves an invalid UTF-8 tail. That is not cosmetic: the log
     * context is JSON encoded and `json_encode()` FAILS on malformed UTF-8, so the whole context
     * (gateway, exception class, reference) can be lost from the line that exists to carry it.
     * `PlanPurchaseIntent` uses `mb_substr` everywhere for exactly this reason.
     *
     * THE LENGTH IS CHOSEN SO THE CUT FALLS INSIDE A CHARACTER. 300 Arabic letters is 600 bytes, so
     * a 300-BYTE cut lands between the two bytes of the 151st — which is what makes this case able
     * to fail. A round number of characters would be cut cleanly either way and would prove nothing,
     * the same trap the truncation case above records.
     */
    #[Test]
    public function test_an_arabic_provider_message_is_not_cut_mid_character(): void
    {
        Log::spy();

        $message = str_repeat('ش', 400);

        $this->assertSame(800, strlen($message), 'premise broken: the fixture is not two bytes per character');

        PaymentFailure::redirectBack(new RuntimeException($message), 'paymera', []);

        $logged = null;
        Log::shouldHaveReceived('warning')->withArgs(function ($m, $context = []) use (&$logged) {
            if ($m === 'Payment could not be started') {
                $logged = $context['message'] ?? null;
            }

            return $m === 'Payment could not be started';
        })->atLeast()->once();

        $this->assertIsString($logged, 'premise broken: the funnel logged no message to measure');

        $this->assertTrue(
            mb_check_encoding($logged, 'UTF-8'),
            'THE LOGGED DIAGNOSTIC IS NOT VALID UTF-8. A byte cut split an Arabic character, and '
            . 'json_encode() fails on malformed UTF-8 — so the context carrying the gateway, the '
            . 'exception class and the correlation reference can be dropped from the line.'
        );

        $this->assertFalse(
            json_encode(['message' => $logged]) === false,
            'the logged diagnostic cannot be JSON encoded, which is what the log channel does to it'
        );

        $this->assertSame(
            300,
            mb_strlen($logged),
            'the limit is a count of characters; a byte limit keeps a different amount of an Arabic '
            . 'message than of a Latin one'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The wiring
    |--------------------------------------------------------------------------
    */

    /**
     * NEITHER PAYMERA ARM BUILDS A PAYER-FACING STRING OUT OF THE GATEWAY'S MESSAGE.
     *
     * Comment-stripped: this file's own prose quotes the defective expression, and so does the
     * source's. A census that reads comments is satisfiable by the paragraph explaining the fix.
     */
    #[Test]
    public function test_no_paymera_arm_flashes_the_gateways_own_message(): void
    {
        $code = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $this->assertStringNotContainsString(
            "'Paymera Error: ' . \$e->getMessage()",
            $code,
            'a Paymera arm still renders gateway-authored text into a payer\'s browser'
        );

        $this->assertSame(
            0,
            preg_match_all('/Paymera Error/', $code),
            'the Paymera prefix that carried the gateway message is still built somewhere'
        );
    }

    /**
     * AND BOTH ARMS GO THROUGH THE FUNNEL, WITH THE TWO VALUES THAT MUST NOT LEAK.
     *
     * The count is asserted rather than "at least one": there are two arms, and fixing one is how
     * `GAP-402`'s own row describes the hazard ("the dead `processPaymera00000()` does the same").
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE PATTERN STOPPED BEFORE THE ARGUMENT THAT CARRIES THE CREDENTIALS — `GAP-1183`, corrected
     * 2026-12-02 by independent review. The reasoning above is kept verbatim; it was right about
     * the count and silent about the half that matters.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * It read `redirectBack\(\s*\$e,\s*'paymera'` and ended there — **before
     * `, [$terminal_id, $username]`**. Deleting that third argument at `processPaymera()` left this
     * assertion matching and `test_a_credential_the_handler_holds_is_redacted_from_the_log` passing
     * too (it calls the funnel directly and the funnel still redacts whatever it is GIVEN), so
     * **both `J63` tests stayed green while the merchant's terminal id and Bearer username went
     * back into the operator log inside the gateway's own message.** Proved by mutation in both
     * directions below.
     *
     * That matters more here than it would elsewhere: neither Paymera arm can be driven from this
     * container — `processPaymera()` builds a live `GuzzleHttp\Client` against the gateway — so this
     * source census **is** the control for the live half of `J63`, and its own message said
     * *"passing the credentials to redact"* about something it did not check.
     *
     * THE GROUP IS NOT A SPELLING LIST. It requires the third argument to be present and to be an
     * array literal, and the names it must contain are asserted separately below, so renaming a
     * local without updating the funnel call fails here rather than silently narrowing what is
     * redacted.
     */
    #[Test]
    public function test_both_paymera_arms_answer_through_the_redacting_funnel(): void
    {
        $code = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $this->assertSame(
            2,
            preg_match_all(
                '/PaymentFailure::redirectBack\(\s*\$e,\s*\'paymera\'\s*,\s*\[([^\]]*)\]\s*\)/',
                $code,
                $redacted
            ),
            'both Paymera arms must answer through the funnel AND pass the credentials to redact. '
            . 'A call with no third argument leaves the terminal id and the Bearer username in the '
            . 'operator log inside the gateway\'s own message, and the funnel cannot know: it '
            . 'redacts what it is given.'
        );

        foreach ($redacted[1] as $arguments) {
            foreach (['$terminal_id', '$username'] as $credential) {
                $this->assertStringContainsString(
                    $credential,
                    $arguments,
                    'a Paymera arm passes a redaction list that does not name ' . $credential
                    . '. The two values the handler holds are the two that must not appear in the '
                    . 'logged message; a shorter list is a narrower redaction nothing else checks.'
                );
            }
        }

        $this->assertSame(
            0,
            preg_match_all('/PAYMERA DEBUG - Final Error/', $code),
            'the unsanitized Paymera error log is still there beside the funnel, so the credential '
            . 'still reaches a log file by the old route'
        );
    }
    /*
    |--------------------------------------------------------------------------
    | The reference must survive the CALL SITE, not only the funnel — `GAP-1184`
    |--------------------------------------------------------------------------
    */

    /**
     * ONE OF THE TEN CALL SITES THREW THE REFERENCE AWAY, AND NOTHING ASSERTED IT COULD NOT.
     * =============================================================================================
     *
     * `BenefitPaymentController::initiatePayment()` answered a 4xx from the provider with:
     *
     *     $failure = PaymentFailure::redirectBack($th, 'benefit');
     *
     *     return $th instanceof ClientException
     *         ? $failure->with('error', __('Currency Not Supported.Contact To Your Site Admin'))
     *         : $failure;
     *
     * `RedirectResponse::with()` calls `session()->flash()` **immediately**, so the second
     * `with('error', …)` REPLACES the funnel's `generic sentence + ' ' + Reference: <ref>`. The
     * merchant was shown a sentence with no reference while a reference was minted and written to
     * the operator log — **precisely the useless state the owner's own cost note for `J63` warns
     * about**: the diagnostic is taken away from the payer and nothing is given back, so support
     * contact cannot be matched to the log line.
     *
     * Every other call site returns the funnel's answer unchanged. This was the only override —
     * checked by the census below rather than by reading them, which is the point.
     *
     * THE FIX IS IN THE FUNNEL, NOT AT THE CALL SITE. A gateway-specific sentence is legitimate
     * under `J63` (it is generic, translated and names no provider payload); what is not legitimate
     * is composing it anywhere but where the reference is composed. `redirectBack()` now takes an
     * optional payer sentence and does the composition once, so a call site CANNOT have one without
     * the other.
     *
     * WHY THE BEHAVIOURAL CASE CALLS THE FUNNEL DIRECTLY. The arm itself cannot be driven from this
     * container: `initiatePayment()` builds a live `GuzzleHttp\Client` against
     * `api.tap.company`, and what this container produces is a `ConnectException` — the `else` arm —
     * so the `ClientException` branch is unreachable here. That is stated rather than worked around,
     * and it is exactly why the structural census beside it is the real control.
     */
    #[Test]
    public function test_a_gateway_specific_sentence_still_carries_the_reference(): void
    {
        Log::spy();

        $response = PaymentFailure::redirectBack(
            new \RuntimeException('provider said no'),
            'benefit',
            [],
            __('Currency Not Supported.Contact To Your Site Admin')
        );

        $flash = (string) session('error');

        $this->assertStringContainsString(
            'Currency Not Supported.Contact To Your Site Admin',
            $flash,
            'the gateway-specific sentence did not reach the payer, so the parameter does nothing'
        );

        $this->assertMatchesRegularExpression(
            '/' . preg_quote(__('Reference'), '/') . ': [A-Z0-9-]+/',
            $flash,
            'A GATEWAY-SPECIFIC SENTENCE ARRIVED WITHOUT A CORRELATION REFERENCE. That is the state '
            . 'J63 exists to prevent: a reference is minted and logged, and the payer is given a '
            . 'sentence they cannot quote to anybody.'
        );

        $logged = null;
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) use (&$logged) {
            if ($message === 'Payment could not be started') {
                $logged = $context['reference'] ?? null;
            }

            return $message === 'Payment could not be started';
        })->atLeast()->once();

        $this->assertNotNull($logged, 'premise broken: the funnel logged no reference to compare against');

        $this->assertStringContainsString(
            (string) $logged,
            $flash,
            'the reference shown to the payer is not the one in the log, so quoting it finds nothing'
        );

        $this->assertStringNotContainsString(
            'provider said no',
            $flash,
            'the gateway\'s own words reached the payer'
        );
    }

    /**
     * AND NO CALL SITE MAY REPLACE THE FUNNEL'S ANSWER — the assertion whose absence let the one
     * override ship.
     *
     * KEYED ON THE SAFE SET AND ON STRUCTURE, not on a spelling. Every `app/` file that calls the
     * funnel is found first; then, in each, the funnel's own result — whether used directly or
     * through the variable it was assigned to — must never be the receiver of a `->with()` call.
     * `with()` is the only way to replace a flashed key on a `RedirectResponse`, so this is the
     * whole of the hazard rather than one shape of it.
     *
     * A call site that needs its own sentence passes it as the funnel's fourth argument, which is
     * composed WITH the reference instead of over it.
     */
    #[Test]
    public function test_no_call_site_replaces_the_flash_the_funnel_composed(): void
    {
        $callers = [];

        foreach ($this->appFiles() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            if (str_contains($code, 'PaymentFailure::redirectBack(') || str_contains($code, 'self::redirectBack(')) {
                $callers[] = $relative;
            }
        }

        $this->assertGreaterThanOrEqual(
            5,
            count($callers),
            'premise broken: the funnel\'s call sites were not found, so "no override" would be free'
        );

        foreach ($callers as $relative) {
            $code = $this->sourceWithoutComments($relative);

            $this->assertSame(
                [],
                $this->overridesOfTheFunnelsAnswer($code),
                $relative . ' REPLACES the flash the funnel composed. RedirectResponse::with() '
                . 'flashes immediately, so a second with(\'error\', …) overwrites the generic '
                . 'sentence AND the correlation reference with a sentence that has none. Pass the '
                . 'gateway\'s sentence to PaymentFailure::redirectBack() as its fourth argument '
                . 'instead, so the reference is composed in with it.'
            );
        }
    }

    /**
     * Every `->with(` whose receiver is the funnel's answer, as `name -> reason` strings.
     *
     * A TOKEN WALK AND NOT A REGEX, because the two shapes that matter look nothing alike in text:
     * `redirectBack(...)->with(...)` chains directly, while the override that shipped assigned the
     * answer to `$failure` and called `with()` on it three lines later, inside a ternary. A
     * proximity regex would have caught the first and missed the second — which is the one that
     * happened.
     *
     * @return list<string>
     */
    private function overridesOfTheFunnelsAnswer(string $code): array
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE], true)
        ));

        $found = [];
        $holders = [];

        foreach ($tokens as $i => $token) {
            $text = is_array($token) ? $token[1] : $token;

            if ($text !== 'redirectBack') {
                continue;
            }

            /* `$var = … redirectBack(` — walk back to the assignment, if there is one. */
            for ($back = $i - 1; $back >= 0 && $back > $i - 12; $back--) {
                $prev = is_array($tokens[$back]) ? $tokens[$back][1] : $tokens[$back];

                if ($prev === ';' || $prev === '{' || $prev === '}') {
                    break;
                }

                if ($prev === '=' && $back >= 1 && is_array($tokens[$back - 1])
                    && $tokens[$back - 1][0] === T_VARIABLE) {
                    $holders[$tokens[$back - 1][1]] = true;
                    break;
                }
            }

            /* `redirectBack(…)->with(` — the directly chained shape. */
            $depth = 0;
            for ($fwd = $i + 1; $fwd < count($tokens); $fwd++) {
                $next = is_array($tokens[$fwd]) ? $tokens[$fwd][1] : $tokens[$fwd];

                if ($next === '(') {
                    $depth++;
                    continue;
                }

                if ($next === ')') {
                    $depth--;

                    if ($depth === 0) {
                        $after = is_array($tokens[$fwd + 1] ?? '') ? $tokens[$fwd + 1][1] : ($tokens[$fwd + 1] ?? '');
                        $name = is_array($tokens[$fwd + 2] ?? '') ? $tokens[$fwd + 2][1] : ($tokens[$fwd + 2] ?? '');

                        if ($after === '->' && $name === 'with') {
                            $found[] = 'redirectBack(…)->with() chained directly';
                        }

                        break;
                    }
                }
            }
        }

        /* …and every `->with(` on a variable that held the funnel's answer. */
        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_VARIABLE || ! isset($holders[$token[1]])) {
                continue;
            }

            $arrow = is_array($tokens[$i + 1] ?? '') ? $tokens[$i + 1][1] : ($tokens[$i + 1] ?? '');
            $name = is_array($tokens[$i + 2] ?? '') ? $tokens[$i + 2][1] : ($tokens[$i + 2] ?? '');

            if ($arrow === '->' && $name === 'with') {
                $found[] = $token[1] . '->with() on the variable holding the funnel\'s answer';
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> every first-party PHP file under `app/` */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

}
