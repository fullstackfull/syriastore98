<?php

namespace Tests\Unit\Payments;

use App\Services\PaymentFailure;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-1189`, the half that was OUTSIDE the row -- `PaymentService::processBenefit()`.
 *
 * The row is the ten `PaymentFailure` call sites. `processBenefit()` is the STOREFRONT Benefit
 * rail and is not one of them, so neither that row's census nor `IntegrationFailureRecordTest`'s
 * ten-site census covered it -- and it logged `'provider_body' => (string) $e->getResponse()
 * ?->getBody()`, the entire UNTRUNCATED Tap 4xx body, which on this rail can carry the shopper's
 * e-mail and card-holder name. It was the only `getBody()`-into-a-log site in `app/`. Its
 * `ConnectException` arm logged `$e->getMessage()`, which on a connect failure is "cURL error 28:
 * ... for <the full request URL>" with the query string attached, and its `\Throwable` arm did the
 * same for anything the three named arms do not match.
 *
 * WHY THE FUNNEL WAS NOT ADOPTED, which is the part a later reader will want. `P4-F046` narrowed
 * these four arms so each says something TRUE to the shopper, and
 * `IntegrationFailureRecordTest`'s own docblock records that routing an unfunnelled catch through
 * `redirectBack()` "would change the sentence a merchant is shown on a payment path, which is a
 * user-visible change to payment behaviour rather than observability" -- the precedent that made
 * `J63` an owner decision. So the fix changes the LOG VALUE only and every shopper-facing sentence
 * is asserted unchanged below. That distinction is the whole reason this is engineering rather
 * than an owner question.
 *
 * WHY THIS FILE DOES NOT DRIVE THE HANDLER. `processBenefit()` builds `new Client()` inside itself
 * and posts to the hardcoded `https://api.tap.company/v2/charges`; there is no seam. `CLAUDE.md`
 * section 3 records that THIS CONTAINER HAS OUTBOUND EGRESS and that a document claiming otherwise
 * once caused a fabricated bearer token to be sent to a live payment provider, so driving the arm
 * here would mean really calling Tap. The composer is therefore driven directly with PSR-7 objects
 * built in memory -- no network -- and the handler's arms are read from SOURCE WITH COMMENTS
 * STRIPPED, which matters in this very file because the replacement comments name the old key.
 */
class StorefrontBenefitLogCarriesNoProviderBodyTest extends TestCase
{
    use StripsSourceComments;

    private const SERVICE = 'app/Services/PaymentService.php';

    /** The body a rejected Tap charge really returns, with a shopper's details in it. */
    private function rejection(): ClientException
    {
        return new ClientException(
            'Client error',
            new Request('POST', 'https://api.tap.company/v2/charges?api_key=SECRETKEY-MARKER'),
            new Response(400, [], '{"errors":[{"code":"1105","description":"card holder '
                . 'SHOPPER-EMAIL-MARKER@example.com declined"}],"customer":{"email":'
                . '"SHOPPER-EMAIL-MARKER@example.com"}}')
        );
    }

    #[Test]
    public function test_the_composed_diagnostic_carries_no_part_of_the_response_body(): void
    {
        $line = PaymentFailure::safeDiagnostic($this->rejection());

        $this->assertStringNotContainsString('SHOPPER-EMAIL-MARKER', $line,
            'The composed diagnostic still carries the response body. The body is the thing the '
            . "owner's 2026-12-14 ruling names, and on this rail it holds the shopper's e-mail.");
        $this->assertStringNotContainsString('card holder', $line);
        $this->assertStringNotContainsString('1105', $line);

        /* The positive control: without it, a composer that returned '' would pass every
           assertion above. A refusal must be keyed on what it DOES say, not only on what it
           does not -- the repository's own rule, and the reason GAP-1189's own harness needed a
           positive control in the same process. */
        $this->assertStringContainsString('400', $line);
        $this->assertStringContainsString('api.tap.company', $line);
        $this->assertStringContainsString('/v2/charges', $line);
    }

    #[Test]
    public function test_the_composed_diagnostic_drops_the_query_string_that_carries_the_key(): void
    {
        $line = PaymentFailure::safeDiagnostic($this->rejection());

        $this->assertStringNotContainsString('SECRETKEY-MARKER', $line,
            'A credential in the QUERY STRING survived. Guzzle redacts `user:pass@` and nothing '
            . 'from the query, which is why the composer drops the query rather than trusting it.');
        $this->assertStringNotContainsString('api_key', $line);
    }

    #[Test]
    public function test_a_credential_in_the_path_is_redacted_by_value(): void
    {
        $e = new ClientException(
            'Client error',
            new Request('POST', 'https://api.tap.company/v2/SECRETKEY-MARKER/charges'),
            new Response(401, [], '{}')
        );

        $this->assertStringNotContainsString('SECRETKEY-MARKER',
            PaymentFailure::safeDiagnostic($e, ['SECRETKEY-MARKER']),
            'The query is dropped structurally, but a credential in the PATH is removed only by '
            . 'the value list -- which is why the handler still passes its two keys.');
    }

    #[Test]
    public function test_a_connect_failure_keeps_the_errno_without_the_request_url(): void
    {
        /* The handler context is where Guzzle puts `errno`, and a ConnectException built without
           one has no errno to render. The first version of this case omitted it and failed against
           CORRECT code -- the instrument was wrong, not the composer. */
        $e = new ConnectException(
            'cURL error 28: Operation timed out for https://api.tap.company/v2/charges?api_key=SECRETKEY-MARKER',
            new Request('POST', 'https://api.tap.company/v2/charges?api_key=SECRETKEY-MARKER'),
            null,
            ['errno' => 28]
        );

        $line = PaymentFailure::safeDiagnostic($e, ['SECRETKEY-MARKER']);

        $this->assertStringNotContainsString('SECRETKEY-MARKER', $line);
        $this->assertStringContainsString('28', $line,
            'The errno is the diagnostic value of a connect failure and `J63` requires it to '
            . 'survive. A refusal that drops it has over-corrected.');
    }

    #[Test]
    public function test_the_handler_logs_no_response_body_and_no_raw_message(): void
    {
        $source = $this->sourceWithoutComments(self::SERVICE);

        $start = strpos($source, 'function processBenefit');
        $this->assertNotFalse($start, 'processBenefit() was renamed; re-point this case.');
        $end = strpos($source, 'function processCashFree', $start);
        $this->assertNotFalse($end, 'The method after processBenefit() moved; re-point this case.');
        $body = substr($source, $start, $end - $start);

        $this->assertStringNotContainsString('provider_body', $body,
            'The untruncated provider body is being logged again. This assertion reads source '
            . 'WITH COMMENTS STRIPPED on purpose: the comment that records the removal names the '
            . 'old key, so a naive grep over this file reports the defect it is documenting.');
        $this->assertStringNotContainsString("'message' => \$e->getMessage()", $body);
        $this->assertStringNotContainsString("'message' => \$th->getMessage()", $body);
        $this->assertStringNotContainsString('provider_error\' =>', $body,
            'The parsed `errors` array is being logged whole again. Its `description` is free '
            . 'text and has carried a card-holder name on this rail.');

        /*
         * THE SAFE PROPERTY, NOT A LIST OF DANGEROUS SPELLINGS. An earlier version of this case
         * banned `getBody()` anywhere in the method and failed against correct code, because the
         * SUCCESS path legitimately parses the charge with `json_decode($response->getBody())`.
         * A ban on a spelling is always wrong in one of two directions; what matters is that no
         * body reaches a LOG, so each `Log::` call's own argument list is what gets read.
         */
        foreach ($this->logCalls($body) as $call) {
            $this->assertStringNotContainsString('getBody', $call,
                'A response body is being passed into a log call: ' . $call);
            $this->assertStringNotContainsString('getMessage', $call,
                'A raw exception message is being passed into a log call: ' . $call);
        }

        /* Non-vacuity, measured rather than predicted: the slice really is the method, it really
           does log, and every log call really was read. */
        $this->assertSame(3, substr_count($body, 'safeDiagnostic'),
            'Three catch arms call the composer. A different count means an arm changed and this '
            . 'case should be READ, not re-pointed.');
        $this->assertCount(5, $this->logCalls($body),
            'processBenefit() had five log sites when this was written -- four catch arms and one '
            . 'in the SUCCESS path, which is the one neither census saw. A different number means '
            . 'a site was added or removed and must be checked by hand.');
    }

    #[Test]
    public function test_every_shopper_facing_sentence_is_unchanged(): void
    {
        $body = $this->methodBody();

        foreach ([
            'The payment provider could not be reached. Please try again shortly.',
            'Currency Not Supported.Contact To Your Site Admin',
            'The payment provider reported an error. Please try again shortly.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $body, sprintf(
                'The sentence "%s" left processBenefit(). `P4-F046` narrowed these arms so each '
                . 'says something true, and changing the wording is a user-visible change to '
                . 'payment behaviour rather than observability -- the precedent that made `J63` '
                . 'an owner decision. This change was authorised to touch the LOG only.',
                $sentence
            ));
        }

        /* The currency sentence survives on TWO arms by design -- the 4xx arm, where it may really
           be a currency rejection, and the catch-all, which preserves the pre-P4-F046 behaviour. */
        $this->assertSame(2, substr_count($body, 'Currency Not Supported.Contact To Your Site Admin'));
    }

    #[Test]
    public function test_the_success_path_log_keeps_the_error_code_and_drops_the_description(): void
    {
        $codes = (new \ReflectionMethod(\App\Services\PaymentService::class, 'benefitErrorCodes'));
        $codes->setAccessible(true);

        $errors = [
            (object) ['code' => '1105', 'description' => 'card holder SHOPPER-EMAIL-MARKER declined'],
            (object) ['code' => '2001', 'description' => 'SHOPPER-EMAIL-MARKER@example.com'],
        ];

        $this->assertSame(['1105', '2001'], $codes->invoke(null, $errors),
            'The code is the half that identifies the failure and must survive; the description '
            . 'is free text and must not.');
    }

    #[Test]
    public function test_the_error_code_allowlist_discards_every_shape_it_does_not_recognise(): void
    {
        $codes = (new \ReflectionMethod(\App\Services\PaymentService::class, 'benefitErrorCodes'));
        $codes->setAccessible(true);

        /* Allowlist, not denylist: an unanticipated shape must yield nothing rather than leak. */
        $this->assertSame([], $codes->invoke(null, null));
        $this->assertSame([], $codes->invoke(null, 'SHOPPER-EMAIL-MARKER'));
        $this->assertSame([], $codes->invoke(null, [(object) ['description' => 'SHOPPER-EMAIL-MARKER']]));
        $this->assertSame([], $codes->invoke(null, [['code' => 'SHOPPER-EMAIL-MARKER']]));
        $this->assertSame([], $codes->invoke(null, [(object) ['code' => ['SHOPPER-EMAIL-MARKER']]]));
        $this->assertSame([], $codes->invoke(null, [(object) ['code' => '   ']]));

        /* Bounded on both axes. */
        $this->assertCount(10, $codes->invoke(null, array_fill(0, 40, (object) ['code' => 'X'])));
        $this->assertSame(32, mb_strlen($codes->invoke(null, [(object) ['code' => str_repeat('9', 99)]])[0]));
    }

    /** Each `Log::` call's own argument list, so a census reads the call rather than the method. */
    private function logCalls(string $body): array
    {
        $calls = [];
        $offset = 0;

        while (($at = strpos($body, 'Log::', $offset)) !== false) {
            $end = strpos($body, ']);', $at);
            $calls[] = substr($body, $at, $end === false ? 200 : $end - $at);
            $offset = $at + 5;
        }

        return $calls;
    }

    private function methodBody(): string
    {
        $source = $this->sourceWithoutComments(self::SERVICE);
        $start = strpos($source, 'function processBenefit');
        $end = strpos($source, 'function processCashFree', (int) $start);

        return substr($source, (int) $start, (int) $end - (int) $start);
    }
}
