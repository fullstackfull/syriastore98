<?php

namespace Tests\Feature\Security;

use App\Services\PaymentFailure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * THE OPERATOR LOG KEEPS THE PROVIDER'S STATUS, NOT THE PROVIDER'S BODY.
 * Owner decision 2026-12-14; `GAP-1189`, the residual of `J63` (`GAP-402`).
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim:
 *
 *   > *"Use safe, bounded, allowlisted API logging without sensitive response bodies."*
 *
 * WHAT `J63` LEFT OPEN, AND WHAT THIS MEASURES. `J63` gave `PaymentFailure::redirectBack()` a
 * `$redact` list and routed both Paymera arms through it. `GAP-1189` is the rest of the funnel:
 * **eight of its ten call sites passed no `$redact` at all**, so for those eight the funnel was
 * handed a message and no values, and "redacted by equality" removed nothing. Two separate things
 * were therefore reaching `storage/logs`:
 *
 *   1. **A credential the handler is holding**, if the provider echoes it back in its own error
 *      field. That is `J63`'s mechanism, simply not passed — the eight sites now pass it, and
 *      `test_every_call_site_passes_the_credentials_its_handler_holds` is the census for that.
 *   2. **The provider's RESPONSE BODY and the REQUEST URL**, which no `$redact` list can ever
 *      reach, because they hold values the handler does not have: whatever the provider chose to
 *      write. `GuzzleHttp\Exception\RequestException::create()` composes its message as
 *      `'%s: `%s %s` resulted in a `%s %s` response'` and then appends
 *      `":\n" . BodySummarizer::summarize($response) . "\n"` — **120 characters of the response
 *      body**, per `GuzzleHttp\Psr7\Message::bodySummary()`'s default `$truncateAt`. The URI is
 *      the request's full one; `Utils::redactUserInfo()` removes `user:pass@` and **nothing from
 *      the query string**. This is the half the owner's ruling names, and it is why this file
 *      exists beside `PaymentRefusalCorrelationTest` rather than inside it.
 *
 * WHY THIS IS NOT THE PATTERN `GAP-402` FORBIDS, and the distinction is the whole justification.
 * `GAP-402`'s bound is that *the gateway's own error text* *"cannot be established from this
 * repository"*, so no pattern over it can be anything but a guess — and `PaymentFailure` says so
 * in its own docblock. **The ENVELOPE is a different object.** It is composed by
 * `vendor/guzzlehttp/guzzle/src/Exception/RequestException.php`, which IS in this repository and
 * IS readable, and Guzzle hands the parts out through `getRequest()` and `getResponse()` as
 * STRUCTURE. So the funnel does not pattern-match prose: it reads the status code, the reason
 * phrase, the method and the URI from the accessors and **composes its own line**, and the body is
 * omitted BY DEFAULT because it is never asked for. That is the allowlist shape CLAUDE.md §3
 * requires — enumerate the safe set, not the dangerous spellings — and it is the same inversion
 * the API log took in `e9022ef89`.
 *
 * WHAT IS DELIBERATELY KEPT, so this is not read as deleting the diagnostic. `J63` says the
 * gateway's own words stay, because removing them *"would destroy the only diagnostic a failed
 * Paymera payment leaves."* For a Guzzle failure the diagnostic the operator acts on IS the status
 * line — 401 is a wrong key, 429 is a rate limit, 400 is a malformed body, a connect failure is
 * the network — and `test_the_status_the_operator_acts_on_still_reaches_the_log` asserts every
 * part of it is present. An exception this application or a non-HTTP SDK threw is **not touched at
 * all**: `test_an_application_authored_message_is_not_rewritten` is the other direction, and
 * without it the structural path could swallow every ordinary message and still look correct.
 *
 * THE PREMISE IS ASSERTED BEFORE THE CLAIM IN EVERY CASE HERE. Each test first asserts that the
 * exception Guzzle built really does carry the body (or the query string) in `getMessage()`. A
 * Guzzle upgrade that stopped embedding it would otherwise make these tests pass while measuring
 * nothing — the exact shape CLAUDE.md §3 calls a test that passes for the wrong reason.
 *
 * WHAT THIS CANNOT DRIVE, so the pass is not over-read. None of the ten handlers is reachable from
 * this container: each ends in a live `curl_exec()`, `GuzzleHttp\Client::request()` or provider
 * SDK call, and CLAUDE.md §3 records that this container HAS outbound egress and that a lane
 * really sent a fabricated bearer token to `api.paystack.co` by driving one. So the behaviour is
 * driven at the funnel, which is directly callable, and the wiring at the ten sites is a
 * comment-stripped, method-keyed census — the same division `GAP-1183` settled for the Paymera
 * arms.
 */
class PaymentFailureProviderPayloadTest extends SecurityTestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /**
     * The `message` field of every warning the funnel wrote — **asserted to be non-empty**.
     *
     * THE ASSERTION IS INSIDE THE HELPER BECAUSE EVERY CASE HERE READS IT IN A `foreach`, AND AN
     * EMPTY LIST MAKES A `foreach` BODY VACUOUS. Measured on the first form of this file: with
     * `Log::warning(...)` in `PaymentFailure::redirectBack()` made unreachable, **five of the
     * seven cases still passed** — they had nothing to assert against and reported success.
     * That is CLAUDE.md §3's "a test that passes for the wrong reason" and defect shape 8 of
     * `.claude/agents/tenant-authz-reviewer.md` ("tests that cannot fail") in one, found by
     * reviewing this file's own diff rather than by any of its assertions. The same mutation is
     * now 7 failed.
     */
    private function loggedDiagnostics(): array
    {
        $captured = [];

        try {
            Log::shouldHaveReceived('warning')
                ->withArgs(function ($message, $context = []) use (&$captured) {
                    $captured[] = (string) ($context['message'] ?? '');

                    return true;
                })
                ->atLeast()->once();
        } catch (\Throwable $nothingWasLogged) {
            $captured = [];
        }

        $this->assertNotSame(
            [],
            $captured,
            'PaymentFailure::redirectBack() wrote no warning at all, so every assertion that '
            . 'reads this list would be vacuous. J63 requires the operator to get a diagnostic '
            . 'AND a reference; a funnel that logs nothing fails the ruling in the other '
            . 'direction from the one this file is about.'
        );

        return $captured;
    }

    /**
     * A real Guzzle 4xx, built by Guzzle's own factory so the message format is the live one.
     */
    private function guzzleFailure(string $uri, int $status, string $reason, string $body): RequestException
    {
        return RequestException::create(
            new PsrRequest('POST', $uri),
            new PsrResponse($status, [], $body, '1.1', $reason)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The response body
    |--------------------------------------------------------------------------
    */

    /**
     * THE PROVIDER'S RESPONSE BODY DOES NOT REACH THE OPERATOR LOG.
     */
    #[Test]
    public function test_a_provider_response_body_does_not_reach_the_operator_log(): void
    {
        $body = '{"errors":[{"description":"card holder SHOPPER-EMAIL-MARKER declined","code":"INVALID"}]}';

        $e = $this->guzzleFailure('https://api.tap.company/v2/charges', 400, 'Bad Request', $body);

        /* PREMISE: Guzzle really does put the body in the message. Without this the claim below
           would pass against a Guzzle that had stopped embedding it, measuring nothing. */
        $this->assertStringContainsString(
            'SHOPPER-EMAIL-MARKER',
            $e->getMessage(),
            'premise broken: GuzzleHttp\Exception\RequestException::create() no longer embeds the '
            . 'response body in the message, so this file is measuring nothing. Re-read '
            . 'vendor/guzzlehttp/guzzle/src/Exception/RequestException.php before deleting it.'
        );

        PaymentFailure::redirectBack($e, 'benefit');

        foreach ($this->loggedDiagnostics() as $logged) {
            $this->assertStringNotContainsString(
                'SHOPPER-EMAIL-MARKER',
                $logged,
                'the provider\'s RESPONSE BODY is in the operator log. The owner\'s 2026-12-14 '
                . 'ruling is "safe, bounded, allowlisted API logging without sensitive response '
                . 'bodies"; a response body holds values the handler does not have, so no $redact '
                . 'list can remove it. PaymentFailure must compose its line from the exception\'s '
                . 'structured accessors instead of logging the message Guzzle wrote.'
            );

            $this->assertStringNotContainsString(
                'card holder',
                $logged,
                'part of the provider\'s response body survives in the operator log.'
            );
        }
    }

    /**
     * A CREDENTIAL IN THE REQUEST'S QUERY STRING DOES NOT REACH THE LOG EITHER.
     *
     * `Utils::redactUserInfo()` removes `user:pass@` from the authority and nothing from the
     * query, so a gateway called with its key as a query parameter put that key in the message.
     */
    #[Test]
    public function test_a_query_string_credential_does_not_reach_the_operator_log(): void
    {
        $e = $this->guzzleFailure(
            'https://sandbox.aamarpay.com/request.php?signature_key=SIGKEY-MARKER-9f3a',
            401,
            'Unauthorized',
            'unauthorized'
        );

        $this->assertStringContainsString(
            'SIGKEY-MARKER-9f3a',
            $e->getMessage(),
            'premise broken: Guzzle no longer puts the request query string in the message.'
        );

        PaymentFailure::redirectBack($e, 'aamarpay');

        foreach ($this->loggedDiagnostics() as $logged) {
            $this->assertStringNotContainsString(
                'SIGKEY-MARKER-9f3a',
                $logged,
                'a credential carried in the request URL\'s query string is in the operator log.'
            );
        }
    }

    /**
     * AND THE SAME FOR A CONNECT FAILURE, which carries the URL and no response at all.
     */
    #[Test]
    public function test_a_connect_failure_does_not_log_the_query_string(): void
    {
        $e = new ConnectException(
            'cURL error 28: Operation timed out after 20001 milliseconds for '
            . 'https://www.paytr.com/odeme/api/get-token?merchant_key=PAYTRKEY-MARKER',
            new PsrRequest('POST', 'https://www.paytr.com/odeme/api/get-token?merchant_key=PAYTRKEY-MARKER'),
            null,
            /* Guzzle's own handler context, which is where the one structural diagnostic a
               connect failure leaves actually lives. libcurl's 28 IS "operation timed out",
               documented by libcurl -- an integer rather than its prose, so it is on the
               allowlist while the error STRING is not. Asserted below, because a branch
               nothing drives is a branch nothing measures. */
            ['errno' => 28]
        );

        $this->assertStringContainsString('PAYTRKEY-MARKER', $e->getMessage(), 'premise broken');

        PaymentFailure::redirectBack($e, 'processPayTr');

        foreach ($this->loggedDiagnostics() as $logged) {
            $this->assertStringNotContainsString(
                'PAYTRKEY-MARKER',
                $logged,
                'a connect failure put the request query string in the operator log.'
            );

            $this->assertStringContainsString(
                'www.paytr.com',
                $logged,
                'the host is the diagnostic a connect failure leaves and it must survive: an '
                . 'operator cannot tell a DNS failure from a timeout without knowing what was '
                . 'being reached.'
            );

            $this->assertStringContainsString(
                'errno 28',
                $logged,
                'libcurl\'s errno was dropped. It is the one thing that separates a timeout '
                . 'from a DNS failure from a refused TLS handshake, it is an integer rather '
                . 'than prose, and Guzzle hands it over in getHandlerContext() -- so omitting '
                . 'it costs the operator the diagnostic without protecting anything.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | What must NOT be lost
    |--------------------------------------------------------------------------
    */

    /**
     * `J63` SAYS THE DIAGNOSTIC STAYS. For an HTTP failure that is the status line.
     */
    #[Test]
    public function test_the_status_the_operator_acts_on_still_reaches_the_log(): void
    {
        $e = $this->guzzleFailure('https://api.tap.company/v2/charges', 401, 'Unauthorized', 'nope');

        PaymentFailure::redirectBack($e, 'benefit');

        foreach ($this->loggedDiagnostics() as $line) {
            foreach (['401', 'Unauthorized', 'api.tap.company', '/v2/charges', 'POST'] as $part) {
                $this->assertStringContainsString(
                    $part,
                    $line,
                    'the operator log lost "' . $part . '". J63 keeps the gateway\'s diagnostic: '
                    . '"deleting them would destroy the only diagnostic a failed Paymera payment '
                    . 'leaves." 401 is a wrong key and 429 is a rate limit; without the status an '
                    . 'operator cannot tell them apart.'
                );
            }
        }
    }

    /**
     * AN EXCEPTION THIS APPLICATION THREW IS NOT REWRITTEN.
     *
     * The other direction, and it is the one that stops the structural path from swallowing every
     * ordinary message while still looking correct.
     */
    #[Test]
    public function test_an_application_authored_message_is_not_rewritten(): void
    {
        PaymentFailure::redirectBack(
            new RuntimeException('Paymera API Error: currency SYP is not enabled for this terminal'),
            'paymera'
        );

        foreach ($this->loggedDiagnostics() as $logged) {
            $this->assertSame(
                'Paymera API Error: currency SYP is not enabled for this terminal',
                $logged,
                'the funnel rewrote a message that is not a provider envelope. Only an exception '
                . 'carrying a PSR-7 request or response is summarised; everything else keeps the '
                . 'words it was given, with the caller\'s own secrets removed by equality.'
            );
        }
    }

    /**
     * AND A CREDENTIAL THE CALLER PASSES IS STILL REDACTED OUT OF A STRUCTURAL SUMMARY.
     *
     * The two mechanisms compose: a credential that rides in the URL PATH (rather than the query)
     * survives the structural composition, so `$redact` runs over the composed line too.
     */
    #[Test]
    public function test_the_callers_redact_list_also_runs_over_a_structural_summary(): void
    {
        $e = $this->guzzleFailure(
            'https://api.example-gateway.test/v1/charges/TOKEN-MARKER-7b2c/capture',
            403,
            'Forbidden',
            'denied'
        );

        PaymentFailure::redirectBack($e, 'benefit', ['TOKEN-MARKER-7b2c']);

        foreach ($this->loggedDiagnostics() as $logged) {
            $this->assertStringNotContainsString(
                'TOKEN-MARKER-7b2c',
                $logged,
                'the caller\'s $redact list is not applied to the structural summary, so a '
                . 'credential carried in the URL path reaches the log.'
            );

            $this->assertStringContainsString('403', $logged, 'the status was lost with it');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The ten sites -- eight of which GAP-1189 found passing nothing
    |--------------------------------------------------------------------------
    */

    /**
     * EVERY CALL SITE PASSES THE CREDENTIALS ITS HANDLER HOLDS.
     *
     * `GAP-1189`'s measurement: eight of ten passed none. The expectation is keyed by
     * `Class::method() -> redirectBack(<throwable>, <gateway>)` and by the credential EXPRESSION,
     * never by a line — CLAUDE.md §3's rule, and `GAP-1183` is the case that proves a pattern
     * stopping short of the argument reads as green while the credential goes to the log.
     *
     * AND THE KEY CARRIES THE CALL'S FIRST TWO ARGUMENTS RATHER THAN STOPPING AT THE METHOD,
     * WHICH IS NOT DECORATION — IT IS A MUTATION THIS CENSUS FAILED TO CATCH IN ITS FIRST FORM.
     * `BenefitPaymentController::initiatePayment()` holds **two** of the ten sites. Keyed by the
     * method alone, the two collapsed into one cell, and putting `[]` back at the outer arm while
     * the inner arm still named `$secret_key` left the cell satisfied: measured, that mutant
     * passed 7/7. CLAUDE.md §3 records exactly this — *"a bare method key collapses three
     * citations that say different things into one cell and silently empties two set
     * comparisons"* — and this is that paragraph arriving in the test written while reading it.
     */
    #[Test]
    public function test_every_call_site_passes_the_credentials_its_handler_holds(): void
    {
        /* site => the credential expressions its own $redact list must name. */
        $expected = [
            "app/Http/Controllers/AamarpayController.php::paywithaamarpay() -> redirectBack(\$e, 'aamarpay')"
                => ['$aamarpay_signature_key', '$aamarpay_store_id'],
            "app/Http/Controllers/BenefitPaymentController.php::initiatePayment() -> redirectBack(\$th, 'benefit')"
                => ['$secret_key'],
            "app/Http/Controllers/BenefitPaymentController.php::initiatePayment() -> redirectBack(\$e, 'benefit')"
                => ['$secret_key'],
            "app/Http/Controllers/CashfreeController.php::cashfreePayment() -> redirectBack(\$e, 'cashfree')"
                => ["config('services.cashfree.secret')", "config('services.cashfree.key')"],
            "app/Http/Controllers/YookassaController.php::paywithyookassa() -> redirectBack(\$e, 'yookassa')"
                => ['yookassa_secret_key', 'yookassa_shop_id_key'],
            "app/Services/PaymentService.php::processPaymera() -> redirectBack(\$e, 'paymera')"
                => ['$terminal_id', '$username'],
            "app/Services/PaymentService.php::processPaymera00000() -> redirectBack(\$e, 'paymera')"
                => ['$terminal_id', '$username'],
            "app/Services/PaymentService.php::processAamarPay() -> redirectBack(\$e, 'processAamarPay')"
                => ['$aamarpay_signature_key', '$aamarpay_store_id'],
            "app/Services/PaymentService.php::processPayTr() -> redirectBack(\$e, 'processPayTr')"
                => ['$paytr_merchant_key', '$paytr_salt_key', '$paytr_merchant_id'],
            "app/Services/PaymentService.php::processMidtrans() -> redirectBack(\$e, 'processMidtrans')"
                => ['$midtrans_secret_key'],
        ];

        $sites = $this->funnelCallSites();

        /*
         * EVERY `redirectBack(` IN `app/` IS ONE OF THE SITES BELOW, AND THAT IS THE SAFE-SET
         * INVERSION ONE STEP FURTHER OUT. The census recognises a call by the literal
         * `PaymentFailure::redirectBack(`, which is a SPELLING -- and CLAUDE.md §3 records a
         * route-coverage gate that inverted its safe set correctly and then keyed it on one
         * spelling of the path, reporting 13 undriven routes where there were zero. An aliased
         * import (`use App\Services\PaymentFailure as PF;`) would give `PF::redirectBack(`, which
         * the set assertion below would never see. Counting the bare method name catches that,
         * because every spelling of the call contains it.
         */
        $this->assertSame(
            count($sites),
            $this->bareRedirectBackCalls(),
            'app/ contains a `redirectBack(` that this census did not recognise as a call site. '
            . 'Either it is the funnel reached under an aliased import -- in which case teach '
            . 'funnelCallSites() that spelling -- or it is a different method of that name, in '
            . 'which case say so here. A census that cannot see a call site reads exactly like '
            . 'one that looked and found nothing.'
        );

        /*
         * THE SET IN BOTH DIRECTIONS. A NEW call site must be classified here before it can ship,
         * and a REMOVED one must be deleted from this census rather than left as a claim about
         * nothing -- CLAUDE.md §3: a removal reddens a line-keyed inventory too, and reads as a
         * tidy-up rather than a census edit.
         */
        $this->assertSame(
            array_keys($expected),
            array_column($sites, 'key'),
            'the set of PaymentFailure::redirectBack() call sites has changed. Every site must name '
            . 'the credentials its handler holds (GAP-1189); classify a new one here, and delete a '
            . 'row whose site is gone. THE SAME CHANGE REDDENS A SIBLING: '
            . 'IntegrationFailureRecordTest::'
            . 'test_the_payment_start_failure_funnel_is_complete_as_declared() asserts the TOTAL '
            . '(ten) and the catch-block count per file, and five docblocks quote that figure. '
            . 'Update both, or the one left behind is the stale copy CLAUDE.md warns about.'
        );

        foreach ($sites as $site) {
            $this->assertNotSame(
                '',
                $site['redact'],
                $site['key'] . ' passes no $redact list, so the funnel is handed a provider message '
                . 'and no values and "redacted by equality" removes nothing (GAP-1189).'
            );

            $this->assertNotSame(
                '[]',
                $site['redact'],
                $site['key'] . ' passes an EMPTY $redact list. That is the shape GAP-1189 found at '
                . 'BenefitPaymentController: an empty list is only acceptable as a MEASUREMENT -- '
                . 'the handler genuinely holds no credential, said so in a comment -- and in that '
                . 'case this census is what has to be updated to record it.'
            );

            foreach ($expected[$site['key']] as $credential) {
                $this->assertStringContainsString(
                    $credential,
                    $site['redact'],
                    $site['key'] . ' does not pass ' . $credential . ' to the funnel. Its handler '
                    . 'reads that value and sends it to the provider, so the provider can echo it '
                    . 'back into the error text the funnel logs.'
                );
            }
        }
    }

    /**
     * Every `PaymentFailure::redirectBack(` call in `app/`, as `{key, redact}` — comments
     * stripped, keyed by the enclosing METHOD **and the call's first two arguments**, because one
     * method holds two of the ten sites.
     *
     * @return list<array{key: string, redact: string}>
     */
    private function funnelCallSites(): array
    {
        $sites = [];

        foreach ($this->applicationFiles() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            if (! str_contains($code, 'PaymentFailure::redirectBack(')) {
                continue;
            }

            $offset = 0;

            while (($at = strpos($code, 'PaymentFailure::redirectBack(', $offset)) !== false) {
                $open = $at + strlen('PaymentFailure::redirectBack(') - 1;
                $arguments = $this->argumentsAt($code, $open);
                $offset = $at + 1;

                $method = $this->enclosingMethodAt(
                    $relative,
                    substr_count(substr($code, 0, $at), "\n") + 1
                ) ?? '(file scope)';

                $sites[] = [
                    'key' => $relative . '::' . $method . '() -> redirectBack('
                        . trim($arguments[0] ?? '') . ', ' . trim($arguments[1] ?? '') . ')',
                    'redact' => trim(preg_replace('/\s+/', ' ', $arguments[2] ?? '')),
                ];
            }
        }

        return $sites;
    }

    /** How many times the bare method name `redirectBack(` is CALLED in `app/`, comments out. */
    private function bareRedirectBackCalls(): int
    {
        $calls = 0;

        foreach ($this->applicationFiles() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            /* The declaration itself is not a call. */
            $calls += substr_count($code, 'redirectBack(')
                - substr_count($code, 'function redirectBack(');
        }

        return $calls;
    }

    /**
     * The top-level arguments of the call whose `(` is at `$open`, as raw source.
     *
     * Depth counting over brackets and braces, so a nested call, an array literal or a ternary in
     * one argument does not read as several.
     *
     * @return list<string>
     */
    private function argumentsAt(string $code, int $open): array
    {
        $depth = 0;
        $current = '';
        $arguments = [];
        $length = strlen($code);

        for ($i = $open; $i < $length; $i++) {
            $character = $code[$i];

            if ($character === '(' || $character === '[' || $character === '{') {
                $depth++;

                if ($depth === 1) {
                    continue;
                }
            }

            if ($character === ')' || $character === ']' || $character === '}') {
                $depth--;

                if ($depth === 0) {
                    if (trim($current) !== '') {
                        $arguments[] = trim($current);
                    }

                    return $arguments;
                }
            }

            if ($character === ',' && $depth === 1) {
                $arguments[] = trim($current);
                $current = '';

                continue;
            }

            $current .= $character;
        }

        return $arguments;
    }
}
