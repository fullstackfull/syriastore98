<?php

namespace Tests\Unit\Payments;

use App\Http\Controllers\CinetPayController;
use App\Services\CinetPayTransactionVerifier;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE "WAS THIS PAID?" CALL CINETPAY ANSWERS IS BEHIND A CONTAINER SEAM, SO A TEST CAN DOUBLE IT.
 * =================================================================================================
 *
 * ## THE DEFECT THIS CLOSES, MEASURED RATHER THAN ARGUED
 *
 * `CinetPayController::getPaymentStatus()` opened a raw `curl_init()` on
 * `https://api-checkout.cinetpay.com/v2/payment/check` **inside the controller**. `Http::fake()`
 * cannot see a raw handle and there was nothing in the container to replace, so the one test that
 * reaches the method -- `PlanActivationRailguardTest::test_a_first_arrival_is_not_refused_by_the_guard`,
 * whose entire subject is that a FIRST arrival is **not** refused -- made a LIVE HTTPS POST to
 * CinetPay on every run of the required Feature gate, carrying `apikey`, `site_id` and
 * `transaction_id` built from test fixtures.
 *
 * Measured 2026-12-05 with a zero-egress probe over the five plan-rail Security classes: the call
 * happened exactly once per run and **all 147 tests passed with the answer replaced by a canned
 * string**, so the response was not load-bearing for a single assertion. Pure leakage and 45
 * seconds of `CURLOPT_TIMEOUT`.
 *
 * ## WHY THE RECORDED REMEDY WAS THE WRONG ONE HERE, WHICH IS THE POINT OF THIS FILE
 *
 * CLAUDE.md §3 says to *"choose an input refused BEFORE the outbound call"*. That is right in
 * general and WRONG for this test: its subject is a first arrival getting PAST the guard, so making
 * it refused would delete the thing it measures. The file's own docblock had already diagnosed the
 * real cause without noticing the consequence --
 *
 * > *"`KhaltiPaymnetController` resolves its provider from the container (`app(Khalti::class)`),
 * > which is the only one of the three that can be doubled: CinetPay opens a raw `curl` handle
 * > inside the controller and Xendit calls a vendor SDK static."*
 *
 * -- and treated "undoubleable" as a limitation to work around rather than as the defect. It is the
 * defect. {@see \App\Services\CinetPayTransactionVerifier} now owns the transport and the handler
 * resolves it from the container, exactly as Khalti's rail does and exactly as
 * {@see \App\Services\PaytmTransactionVerifier} does for the same reason on another provider.
 *
 * ## WHAT THIS FILE ASSERTS, AND WHAT OWNS WHAT
 *
 *   - the controller holds no outbound handle of its own for the verification (source);
 *   - the endpoint is written in exactly ONE place under `app/` (source), which is the
 *     "the seam is the only way that endpoint is reached" requirement;
 *   - the request the seam builds is option-for-option the one the controller used to build
 *     (source), which is the "production behaviour is byte-identical" requirement;
 *   - a double bound in the container IS what the handler asks (behaviour, no network).
 *
 * The TLS halves (`CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`, no
 * `CURLOPT_CAINFO`) are asserted by `Tests\Unit\Security\OutboundTlsVerificationCensusTest`, which
 * owns that population; the option-list case below pins them again only as part of the whole
 * request, because the claim here is about the request being UNCHANGED rather than about TLS.
 *
 * **WHAT THIS FILE CANNOT SEE.** It reads source and drives one method. That a test does not reach
 * the real transport is a different claim, and it belongs to
 * `Tests\Unit\Security\NoTestReachesALivePaymentHostTest` and the harness it documents.
 */
class CinetPayVerificationSeamTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/CinetPayController.php';

    private const VERIFIER = 'app/Services/CinetPayTransactionVerifier.php';

    /**
     * The endpoint, written here as two halves joined at run time.
     *
     * NOT AS ONE LITERAL, deliberately: this test file is not under `app/` so the census below
     * would not read it anyway, but the same string spelled out whole in a test is exactly how a
     * later, wider census gets satisfied by prose about the thing it measures -- CLAUDE.md §3
     * records that happening eight times. Splitting it costs nothing and cannot be copied wrong.
     */
    private function checkEndpoint(): string
    {
        return 'https://api-checkout.cinetpay.com' . '/v2/payment/check';
    }

    #[Test]
    public function test_the_controller_opens_no_handle_of_its_own_for_the_verification(): void
    {
        $method = $this->methodNamed(self::CONTROLLER, 'getPaymentStatus');

        foreach (['curl_init', 'curl_setopt', 'curl_exec', 'curl_close'] as $primitive) {
            $this->assertStringNotContainsString($primitive, $method, sprintf(
                '`CinetPayController::getPaymentStatus()` opens its own cURL handle again (`%s`). '
                . 'A raw handle constructed inside a handler is invisible to `Http::fake()` and '
                . 'absent from the container, so there is nothing a test can replace -- which is '
                . 'how this method came to make a LIVE call to CinetPay on every run of the '
                . 'required Feature gate, carrying a fabricated apikey. Resolve '
                . '`App\Services\CinetPayTransactionVerifier` from the container instead.',
                $primitive
            ));
        }

        $this->assertStringContainsString('CinetPayTransactionVerifier', $method,
            '`CinetPayController::getPaymentStatus()` no longer names the verifier at all. If the '
            . 'call moved somewhere else, this case must move with it; if it was deleted, the '
            . 'return handler can no longer ask CinetPay whether the money moved, and '
            . '`return_url()` activates a plan on `$response_body[\'code\'] == \'00\'` from this '
            . 'call and nothing else.');
    }

    /**
     * THE SEAM IS THE ONLY WAY THAT ENDPOINT IS REACHED.
     *
     * A safe-set census: it does not hunt for the ways somebody might spell a CinetPay call, it
     * asks which files under `app/` contain the endpoint at all and requires the answer to be the
     * one declared file. Any second site -- a copy, a re-inlined handle, a new controller -- fails
     * this, whatever shape it is written in.
     *
     * COMMENTS ARE STRIPPED, and that is load-bearing rather than tidy: the controller's own
     * docblock quotes this URL twice while explaining the `#137` TLS repair, and the verifier's
     * does too. A census that read comments would report three sites and be satisfied by prose,
     * which CLAUDE.md §3 records happening eight times.
     */
    #[Test]
    public function test_the_check_endpoint_is_written_in_exactly_one_place_under_app(): void
    {
        $holders = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            if (str_contains($this->sourceWithoutComments($relative), $this->checkEndpoint())) {
                $holders[] = $relative;
            }
        }

        sort($holders);

        $this->assertSame([self::VERIFIER], $holders, sprintf(
            "The CinetPay verification endpoint is reachable from somewhere other than the seam.\n"
            . "  found in: %s\n"
            . "  expected: %s\n\n"
            . 'A second site is a second transport no test can double and a second place the TLS '
            . 'options can be got wrong. If a new caller needs the answer, it resolves '
            . '`App\Services\CinetPayTransactionVerifier` from the container. If the seam itself '
            . 'moved, re-point VERIFIER here and in '
            . '`Tests\Unit\Security\OutboundTlsVerificationCensusTest`, which asserts the TLS '
            . 'halves at that path.',
            $holders === [] ? '(nowhere -- the verification is gone)' : implode(', ', $holders),
            self::VERIFIER
        ));
    }

    /**
     * PRODUCTION BEHAVIOUR IS BYTE-IDENTICAL: THE SAME OPTIONS, THE SAME VALUES.
     *
     * The option list below is the one `CinetPayController::getPaymentStatus()` set before the
     * extraction, copied from `ea073f51b`. Moving a transport is the easiest place in a payment
     * rail to lose something silently -- a timeout, the POST verb, the content type -- and the
     * reviewer of a diff that moves forty lines will not notice a missing one.
     *
     * The two TLS halves are in the list because they are part of the request, not as a second
     * home for the `#137` ruling: `OutboundTlsVerificationCensusTest` owns that and asserts them at
     * this file's path too.
     */
    #[Test]
    public function test_the_seam_sends_the_request_the_controller_used_to_send(): void
    {
        $check = $this->methodNamed(self::VERIFIER, 'check');

        $options = [
            'CURLOPT_URL => self::CHECK_ENDPOINT',
            'CURLOPT_RETURNTRANSFER => true',
            'CURLOPT_ENCODING => ""',
            'CURLOPT_MAXREDIRS => 10',
            'CURLOPT_TIMEOUT => 45',
            'CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1',
            "CURLOPT_CUSTOMREQUEST => 'POST'",
            'CURLOPT_POSTFIELDS => json_encode($data)',
            'CURLOPT_SSL_VERIFYPEER => true',
            'CURLOPT_SSL_VERIFYHOST => 2',
            '"content-type:application/json"',
        ];

        foreach ($options as $option) {
            $this->assertStringContainsString($option, $check, sprintf(
                "`CinetPayTransactionVerifier::check()` no longer sends `%s`.\n\n"
                . 'The extraction was allowed on the condition that the wire format did not '
                . 'change: the same URL, the same POST body, the same TLS options. A difference '
                . 'here is a live-integration change wearing a refactor, and it cannot be caught '
                . 'anywhere else -- no test in this repository may call the real endpoint.',
                $option
            ));
        }

        $this->assertStringNotContainsString('CURLOPT_CAINFO', $check,
            'the seam now pins its own CA bundle. That may be the provider-supported remedy for a '
            . 'provider with a broken chain, but it is a trust decision with an expiry date and it '
            . 'is taken deliberately, with the provider named -- not as part of moving a method.');
    }

    /**
     * THE WHOLE POINT, DRIVEN: A DOUBLE BOUND IN THE CONTAINER IS WHAT THE HANDLER ASKS.
     *
     * Without this the source cases above are satisfied by a seam nothing resolves -- a `new
     * CinetPayTransactionVerifier()` inside the handler passes every one of them and is just as
     * undoubleable as the raw handle was.
     *
     * NO NETWORK: the double is bound before the call, so the real class is never constructed. The
     * harness in `Tests\Support\Security\StrayOutboundCall` would fail this test in `tearDown()` if
     * it were, which is how "this test does not call out" is established rather than asserted.
     */
    #[Test]
    public function test_a_double_bound_in_the_container_is_what_the_handler_asks(): void
    {
        $asked = null;

        $this->app->instance(CinetPayTransactionVerifier::class, new class($asked) extends CinetPayTransactionVerifier
        {
            public function __construct(public &$asked) {}

            public function check(array $data)
            {
                $this->asked = $data;

                return '{"code":"00","message":"doubled"}';
            }
        });

        $payload = ['apikey' => 'k', 'site_id' => 's', 'transaction_id' => 'T-1'];

        $answer = (new CinetPayController)->getPaymentStatus($payload);

        $this->assertSame('{"code":"00","message":"doubled"}', $answer,
            'the handler did not take its answer from the container-bound verifier, so the rail is '
            . 'still undoubleable and a test that drives it still reaches CinetPay.');

        $this->assertSame($payload, $asked,
            'the handler reached the seam but handed it something other than the payload it was '
            . 'given, so a test that doubles the seam is not measuring the question the handler '
            . 'really asks.');
    }

    /**
     * AND THE REAL CLASS IS WHAT RESOLVES WHEN NOBODY DOUBLES IT.
     *
     * The case above passes equally well against a container permanently bound to a stub, which
     * would be a production defect of the worst kind -- a payment verification that always says
     * yes. Resolving is not calling: no handle is opened by construction.
     */
    #[Test]
    public function test_the_container_resolves_the_real_verifier_by_default(): void
    {
        $this->assertSame(
            CinetPayTransactionVerifier::class,
            $this->app->make(CinetPayTransactionVerifier::class)::class,
            'something binds a substitute for the CinetPay verifier outside a test. A payment '
            . 'verification resolved from a production binding is one `AppServiceProvider` line '
            . 'away from always answering "paid".'
        );
    }

    /** A method's body with comments stripped, named rather than cut by line. */
    private function methodNamed(string $relative, string $name): string
    {
        foreach ($this->methodsIn($relative) as $method) {
            if ($method['name'] === $name) {
                return $method['body'];
            }
        }

        $this->fail(sprintf('PREMISE: `%s` declares no method `%s()`, so this case reads nothing. '
            . 'If it was renamed, rename it here; if it was deleted, say what replaced it.',
            $relative, $name));
    }

    /** @return list<string> every PHP file under `app/`, repository-relative */
    private function applicationPhpFiles(): array
    {
        $root = $this->repositoryRoot() . '/app';

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = 'app' . substr($entry->getPathname(), strlen($root));
            }
        }

        sort($files);

        $this->assertGreaterThan(300, count($files),
            'the file walk found almost nothing under `app/`, so the census above is vacuous.');

        return $files;
    }
}
