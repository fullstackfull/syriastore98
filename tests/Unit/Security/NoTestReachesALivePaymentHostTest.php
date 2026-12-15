<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Security\StrayOutboundCall;
use Tests\Support\StripsSourceComments;

/**
 * THE HARNESS THAT STOPS A TEST REACHING A LIVE PAYMENT HOST IS INSTALLED, TOTAL, AND WIRED IN.
 * =================================================================================================
 *
 * ## WHAT HAPPENED
 *
 * Measured 2026-12-05 on `ea073f51b` with a zero-egress probe, over the five plan-rail Security
 * classes alone — 147 tests, every one passing before and after, so not one of the four answers was
 * load-bearing for any assertion:
 *
 *   `api-checkout.cinetpay.com/v2/payment/check`   raw curl   `apikey` in the POST body
 *   `khalti.com/api/v2/payment/verify/`            raw curl   `Authorization: Key …`
 *   `api.tap.company/v2/charges/<ref>`             raw curl   `authorization: Bearer sk_test_…`
 *   `api.xendit.co/v2/invoices/<ref>`              Guzzle     HTTP basic auth with the key
 *
 * Four live HTTPS requests to four payment providers, with fabricated credentials, on every run of
 * the required Feature gate. CLAUDE.md §3 records the same class of incident reaching
 * `api.paystack.co`, and records the belief that allowed it: a document asserting that *"this
 * environment makes no outbound call"*. Two of the files above still carried that belief in their
 * own words — *"the provider call, which cannot succeed from this container"* — while making the
 * call. **A sentence is not a control.** This file is the control.
 *
 * ## THE SHAPE: A SAFE SET, NOT A LIST OF HOSTS
 *
 * CLAUDE.md §3 is emphatic that a census hunting for DANGEROUS spellings is always short by the one
 * nobody thought of, and a list of provider hostnames is exactly that — `api.tap.company` and
 * `khalti.com` were not on anybody's list, and the next provider will not be either. So nothing
 * here names a host. The recognition axis is the MECHANISM (`curl_exec` / `curl_init` under `app/`)
 * and the safe set is *"in a namespace the harness shadows"*. Anything else is a hole **by
 * default** and has to be declared, in both directions, so a repair shrinks the list honestly.
 *
 * ## WHAT THE HARNESS CANNOT SEE — MEASURED, NOT GUESSED
 *
 *   1. **The global namespace.** PHP resolves an unqualified function call against the current
 *      namespace first; a file that declares none has nowhere to put a shadow. `UNSHIMMABLE` names
 *      the six such files under `app/` and is asserted in both directions.
 *   2. **Guzzle, and therefore every SDK built on it.** Measured: `GuzzleHttp\Handler\CurlHandler`
 *      calls `\curl_exec($easy->handle)` **fully qualified, with a leading backslash**, which no
 *      namespaced declaration can shadow. This is how `api.xendit.co` above was invisible to the
 *      probe that found the other three, and it is the single biggest gap here. It is contained
 *      today only because `PlanActivationRailguardTest` doubles that rail at
 *      `ApiRequestor::setHttpClient()`; nothing would catch the next one.
 *      `Illuminate\Support\Facades\Http` has its own answer (`Http::fake()`,
 *      `Http::preventStrayRequests()`), which this does not replace.
 *   3. **`packages/workdo/`** — out of scope by CLAUDE.md §2; three vendored `PaymentService`
 *      copies carry the same provider calls.
 *   4. **Anything that is not curl at all**: `file_get_contents()` over https, a raw socket,
 *      `exec('curl …')`.
 *   5. **A test class that does not extend `Tests\TestCase`.** The containment still applies —
 *      the shim is installed per process — but the `tearDown()` that FAILS the test is on that
 *      base class. Such a test boots no application and so reaches no handler; this file is one.
 *
 * ## WHAT IT DOES SEE, AND WHY THAT IS WORTH HAVING ANYWAY
 *
 * Every raw `curl_exec()` written in `app/` outside the global namespace — which is where all
 * fourteen first-party gateway controllers, `PaymentService`, `Utility`, `Khalti`, `Coingate` and
 * the Tap package live. A new controller in an already-declared namespace is covered with no
 * change at all, which is why the key is the NAMESPACE and not the file: the coarser key is the
 * one that cannot go stale.
 */
class NoTestReachesALivePaymentHostTest extends TestCase
{
    use StripsSourceComments;

    /**
     * THE NAMESPACES `tests/Support/Security/outbound-curl-shims.php` DECLARES A `curl_exec()` IN.
     *
     * Compared against the namespaces actually measured under `app/`, in both directions: an
     * unshimmed namespace is a hole, and a shimmed one that no longer holds a curl site is a
     * declaration that has stopped being true.
     *
     * @var list<string>
     */
    private const SHIMMED_NAMESPACES = [
        'App\Coingate',
        'App\Http\Controllers',
        'App\Khalti',
        'App\Models',
        'App\Package',
        'App\Services',
    ];

    /**
     * THE FILES NO SHIM CAN REACH: they declare no namespace, so there is nowhere to put a shadow.
     *
     * Not a tolerated exception list — a statement of the mechanism's limit. Each of these is still
     * a real outbound call if a test ever drives it, and nothing here would say so.
     *
     * @var array<string, string>
     */
    private const UNSHIMMABLE = [
        'app/Helper/helper.php' => 'a global function file, autoloaded by composer `files`; no namespace to shadow',
        'app/Libraries/Easebuzz/payment.php' => 'the Easebuzz SDK copied into `app/`; five files, one `_curlCall` each, all global',
        'app/Libraries/Easebuzz/payout.php' => 'as payment.php',
        'app/Libraries/Easebuzz/refund.php' => 'as payment.php',
        'app/Libraries/Easebuzz/transaction.php' => 'as payment.php',
        'app/Libraries/Easebuzz/transaction_date.php' => 'as payment.php',
    ];

    /**
     * TEST CLASSES THAT DECLARE AN OUTBOUND HOST. FOUR, AND THE EMPTY SET WAS A MEASUREMENT ERROR.
     * =============================================================================================
     *
     * `Tests\TestCase` offers the escape hatch so that a rail with no seam can still be driven.
     * This constant was **empty** when the harness was written, on the strength of the claim that
     * *"the 25 credential-bearing INITIATION calls ... Measured 2026-12-05: no test reaches any of
     * them"* — and that claim was wrong, in the direction that matters: the measurement behind it
     * covered only the five plan-rail Security classes, so the harness it sized was correct about
     * those five and silent about everything else.
     *
     * RE-MEASURED 2026-12-05 over the **72** test classes that drive a checkout initiation or a
     * plan purchase (`process-order`, `plan-pay-with-*`), with the shims installed and the ledger
     * read rather than inferred: **1,056 tests, 16 failures, every one of them a stray-call
     * failure and nothing else.** Four classes reach **six** sites:
     *
     *   `PaymentService::processPaiementpro`         www.paiementpro.net        10 attempts
     *   `PaymentService::processCinetPay`            api-checkout.cinetpay.com   3
     *   `Khalti::verifyPayment`                      khalti.com                  4
     *   `Payment::charge`                            api.tap.company             2
     *   `Coingate::coingatePayment`                  api-sandbox.coingate.com    1
     *   `RazorpayPaymentController::getPaymentStatus` api.razorpay.com           1
     *
     * **SO THE INCIDENT IS LARGER THAN THE BRANCH THAT FOUND IT REPORTED — 21 attempts over six
     * sites, not 4 over four — and the harness is what says so.** That is the argument for the
     * harness and against the sentence it replaced: a claim about a container measured on five
     * files is a claim about five files.
     *
     * **THE TABLE ABOVE IS THE 2026-12-05 MEASUREMENT AS TAKEN, BEFORE THE RAZORPAY SEAM LANDED
     * LATER THE SAME DAY. Its last row's SITE no longer exists**: `getPaymentStatus()` opens no
     * handle, the transport is `RazorpayPaymentVerifier::fetch()`, and the attempt is gone because
     * `PlanPaymentNewlyGuardedTest` now binds a double rather than declaring the host. The row is
     * kept, dated, rather than edited, because it is evidence of the incident's size; an
     * independent review found the paragraph BELOW it still written in the present tense, which is
     * the half that misleads.
     *
     * FOUR OF THE SIX HAVE NO SEAM TO DOUBLE (four initiations written as a raw handle inside the
     * method that builds the payload, one of them a `public static`), which is what the hatch is
     * for. **TWO DO**, and this read "five" and "the sixth" until the seam: `Khalti::verifyPayment`
     * has one and is declared anyway, with the reason written on the class — the honest entry, not
     * the convenient one — and Razorpay now has one and is therefore NOT declared, which is the
     * same rule reaching the opposite answer.
     *
     * Asserted in both directions, so an entry cannot be added without being read, and cannot be
     * left behind once the rail it was for grows a seam.
     *
     * @var list<string>
     */
    private const TESTS_THAT_DECLARE_AN_OUTBOUND_HOST = [
        'tests/Feature/Commerce/CrossRailCheckoutAdoptionTest.php',
        'tests/Feature/Commerce/GatewayReturnTrustBoundaryTest.php',
        'tests/Feature/Security/PlanCouponRefusalPersistsNothingTest.php',
        /*
         * `PlanPaymentNewlyGuardedTest` LEFT THIS SET ON 2026-12-05 and the reason is the one
         * this message asks for. It declared `api.razorpay.com` for a VERIFICATION written as a
         * raw handle inside `RazorpayPaymentController::getPaymentStatus()`; the transport moved
         * to `App\Services\RazorpayPaymentVerifier` and the class now binds a double, so the
         * declaration is gone rather than suppressed. That leaves the four INITIATION rails
         * below, which are the separate sweep.
         */

        /*
         * AND ONE THAT IS NOT A PAYMENT RAIL AT ALL, WHICH IS THE PART THE PAYMENT-SHAPED
         * MEASUREMENT COULD NOT HAVE FOUND. `app/` holds 52 raw `curl_exec()` sites and only 44 of
         * them are gateways; running the 19 classes that drive one of the other eight found
         * `ImportStoreUrlSsrfTest` opening `mystore.myshopify.com` with a token, from
         * `ShopifyAdminApi::request()`. Its positive control's claim IS that a public address gets
         * as far as the dial, so the attempt is the measurement -- and the class's own comment
         * asserted that *"nothing in this container can reach"* that host, which is CLAUDE.md §3's
         * sentence again, in a file nobody would have looked in. 418 of 419 of those tests were
         * clean; this was the one.
         */
        'tests/Feature/Security/ImportStoreUrlSsrfTest.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        /* This class drives the interceptor directly. It extends plain `PHPUnit\Framework\TestCase`
           (it reads source and boots nothing), so the per-test clearing in `Tests\TestCase::setUp()`
           does not apply and the ledger is cleared here instead -- in both hooks, so neither a
           previous test's attempt nor one of this file's own can be read by anything else. */
        StrayOutboundCall::forget();
    }

    protected function tearDown(): void
    {
        StrayOutboundCall::forget();

        parent::tearDown();
    }

    // =============================================================================================
    //  THE CENSUS — IS THE SHADOW TOTAL?
    // =============================================================================================

    /**
     * THE PRECONDITION THE WHOLE MECHANISM RESTS ON.
     *
     * A namespaced declaration shadows only an UNQUALIFIED call. One `\curl_exec(...)` written with
     * a leading backslash inside a shimmed namespace would walk straight past the harness, and
     * nothing else in this file would notice — the namespace would still be declared, the file
     * would still be scanned, and the call would still reach the provider. This is how Guzzle
     * escapes, measured in the class docblock, so it is not hypothetical.
     */
    #[Test]
    public function test_premise_no_curl_call_in_app_is_written_fully_qualified(): void
    {
        $escapes = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            if (preg_match_all('/\\\\\s*curl_[a-z_]+\s*\(/i', $code, $matches) > 0) {
                $escapes[$relative] = implode(', ', array_unique($matches[0]));
            }
        }

        $this->assertSame([], $escapes, sprintf(
            "A cURL call under `app/` is written FULLY QUALIFIED, so the namespaced shim in "
            . "`tests/Support/Security/outbound-curl-shims.php` cannot shadow it and a test that "
            . "reaches it will call the real host.\n\n  %s\n\n"
            . 'Drop the leading backslash. If the call genuinely must be qualified, the file '
            . 'belongs in `UNSHIMMABLE` with a reason, and whatever drives it needs a seam.',
            implode("\n  ", array_map(
                fn (string $f, string $m): string => $f . ' -- ' . $m,
                array_keys($escapes),
                $escapes
            )) ?: '(none)'
        ));
    }

    /**
     * EVERY NAMESPACE THAT OPENS A HANDLE IS SHADOWED, AND NO DECLARED ONE IS IDLE.
     *
     * One `assertSame` over two sorted lists rather than two loops, because an arrival and a
     * departure are different events and both matter: an arrival is an unguarded outbound rail, a
     * departure is a declaration that has stopped being true.
     */
    #[Test]
    public function test_every_namespace_in_app_that_opens_a_curl_handle_is_shimmed(): void
    {
        $measured = $this->namespacesThatOpenAHandle();

        $declared = self::SHIMMED_NAMESPACES;
        sort($declared);

        $this->assertSame($declared, $measured, sprintf(
            "The namespaces under `app/` that open a cURL handle are not the ones the test "
            . "bootstrap shadows.\n\n"
            . "  ARRIVED (unshimmed -- a test that reaches it CALLS THE REAL HOST): %s\n"
            . "  GONE (declared, no longer holds one): %s\n\n"
            . 'An arrival is fixed by adding the namespace to BOTH '
            . '`tests/Support/Security/outbound-curl-shims.php` and `SHIMMED_NAMESPACES` here -- '
            . 'never by adding it to `UNSHIMMABLE`, which is for files that have no namespace at '
            . 'all and is a statement about PHP rather than about effort.',
            implode(', ', array_diff($measured, $declared)) ?: '(none)',
            implode(', ', array_diff($declared, $measured)) ?: '(none)'
        ));
    }

    /** The files with no namespace to shadow are exactly the ones declared, both directions. */
    #[Test]
    public function test_the_files_no_shim_can_reach_are_exactly_the_declared_ones(): void
    {
        $measured = $this->globalNamespaceFilesThatOpenAHandle();

        $declared = array_keys(self::UNSHIMMABLE);
        sort($declared);

        $this->assertSame($declared, $measured, sprintf(
            "The set of `app/` files that open a cURL handle in the GLOBAL namespace has "
            . "changed.\n\n"
            . "  ARRIVED: %s\n"
            . "  GONE: %s\n\n"
            . 'A new one is a new blind spot -- the harness cannot shadow a global function, so a '
            . 'test that reaches it calls the real host and nothing says so. Prefer giving the '
            . 'file a namespace, which is both the fix and the thing that makes it visible here. '
            . 'A departure means one was namespaced or removed: delete the row.',
            implode(', ', array_diff($measured, $declared)) ?: '(none)',
            implode(', ', array_diff($declared, $measured)) ?: '(none)'
        ));
    }

    // =============================================================================================
    //  THE WIRING — IS THE HARNESS ACTUALLY INSTALLED?
    // =============================================================================================

    /**
     * THE CENSUS ABOVE IS SATISFIED BY A SHIM FILE NOBODY LOADS.
     *
     * Both halves of the guard are one line each in a file whose other contents are about something
     * else entirely, which is the easiest kind of line to lose in a merge. A deleted `require`
     * would leave every case above green and every outbound call live again -- the exact silence
     * this whole file exists to remove.
     */
    #[Test]
    public function test_the_bootstrap_installs_the_shims_and_the_base_test_case_reports_them(): void
    {
        $bootstrap = $this->sourceWithoutComments('tests/bootstrap.php');

        $this->assertStringContainsString("Support/Security/outbound-curl-shims.php", $bootstrap,
            '`tests/bootstrap.php` no longer requires the outbound shims, so nothing shadows '
            . "`curl_exec` and every raw call in `app/` reaches the real host again. This is a one-"
            . 'line deletion with no visible symptom: the suite goes green and starts calling '
            . 'payment providers.');

        $base = $this->sourceWithoutComments('tests/TestCase.php');

        $this->assertStringContainsString('StrayOutboundCall::forget()', $base,
            '`Tests\TestCase::setUp()` no longer clears the outbound ledger, so one test\'s '
            . 'attempt is reported against whichever test runs next -- a failure pointing at the '
            . 'wrong file is how a real finding gets written off as flaky.');

        $this->assertStringContainsString('describeAttempts(', $base,
            '`Tests\TestCase` no longer asks whether the test tried to leave the container. '
            . 'Containment would survive -- the shim still refuses the transfer -- but the LOUD '
            . 'half would be gone, and a test calling a payment provider would pass in silence, '
            . 'which is the state this guard was written to end.');
    }

    /**
     * THE ESCAPE HATCH IS NOT QUIETLY BECOMING THE NORMAL WAY.
     *
     * `$usesTheRealThemeDisk` has the same ratchet for the same reason. Declaring a host never
     * permits egress -- the shim refuses the transfer regardless -- but it does silence the
     * failure, and a silenced failure that nobody re-reads is how a rail stays seamless for ever.
     *
     * SCOPED TO TEST CLASSES. `tests/Support/` is excluded because it holds the harness itself and
     * `StrayOutboundCall`'s failure message spells the declaration out as advice; a census that
     * read it would be satisfied by its own instructions, which is CLAUDE.md §3's
     * census-reads-prose trap one turn after reading the paragraph about it. Comments are stripped
     * for the same reason, and this file never writes the declaration in a string.
     */
    #[Test]
    public function test_the_tests_that_declare_an_outbound_host_are_exactly_the_declared_set(): void
    {
        $measured = [];

        foreach ($this->testPhpFiles() as $relative) {
            if ($relative === 'tests/TestCase.php' || str_starts_with($relative, 'tests/Support/')) {
                continue;
            }

            $code = $this->sourceWithoutComments($relative);

            if (preg_match('/\$outboundHostsThisTestMayAttempt\s*=\s*\[\s*[^\]\s]/', $code) === 1) {
                $measured[] = $relative;
            }
        }

        sort($measured);

        $declared = self::TESTS_THAT_DECLARE_AN_OUTBOUND_HOST;
        sort($declared);

        $this->assertSame($declared, $measured, sprintf(
            "The set of test classes that declare an outbound host has changed.\n\n"
            . "  ARRIVED: %s\n"
            . "  GONE: %s\n\n"
            . 'An arrival means a rail was driven without a seam. That is sometimes the honest '
            . 'answer, and it is never the first one: all four leaks found on 2026-12-05 were '
            . 'closed by doubling the transport. Read the new entry and say in the commit why a '
            . 'seam was not available.',
            implode(', ', array_diff($measured, $declared)) ?: '(none)',
            implode(', ', array_diff($declared, $measured)) ?: '(none)'
        ));
    }

    // =============================================================================================
    //  THE PREMISES — DOES THE INTERCEPTOR DO WHAT THE CENSUS ASSUMES?
    // =============================================================================================

    /**
     * THE SHADOW REALLY SHADOWS, THE TRANSFER REALLY DOES NOT HAPPEN, AND IT IS REALLY RECORDED.
     *
     * Driven through one of the declared namespaces rather than asserted about: `function_exists()`
     * alone would pass against a shim that called the real function. The host is a reserved
     * `.invalid` name (RFC 2606) which can never resolve, so even a total failure of the mechanism
     * cannot reach anything — a test of a containment control must not depend on the control.
     */
    #[Test]
    public function test_premise_the_shim_refuses_the_transfer_and_records_the_attempt(): void
    {
        $this->assertTrue(function_exists('App\Services\curl_exec'),
            'the shim is not declared in `App\Services`, so every curl site in that namespace -- '
            . '`PaymentService` among them -- reaches the real host. Is '
            . '`tests/Support/Security/outbound-curl-shims.php` still required from the bootstrap?');

        $handle = curl_init();
        curl_setopt($handle, CURLOPT_URL, 'https://payments.invalid/the-harness-never-connects');
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);

        $answer = ('App\Services\curl_exec')($handle);

        $this->assertFalse($answer,
            'the shim did not answer `false`. A refused transfer is what every handler on these '
            . 'rails already believed it was getting, and anything else changes which branch the '
            . 'code under test takes.');

        $attempts = StrayOutboundCall::attempts();

        $this->assertCount(1, $attempts,
            'the shim ran but recorded nothing, so containment holds and DETECTION does not: a '
            . 'test calling a payment provider would pass in silence.');

        $this->assertSame('App\Services', $attempts[0]['namespace']);
        $this->assertSame('payments.invalid', $attempts[0]['host'],
            'the record does not name the host that would have been reached, so the failure '
            . 'message cannot tell a reader which provider was called.');
        $this->assertStringContainsString(
            basename(__FILE__),
            $attempts[0]['caller'],
            'the record does not name the call site, which is the half of the message that says '
            . 'WHERE to add the seam.'
        );

        $this->assertSame(0.0, (float) curl_getinfo($handle, CURLINFO_TOTAL_TIME),
            'the handle reports time spent on a transfer, so something was attempted after all.');

        curl_close($handle);
    }

    /**
     * AND THE HANDLER SEES A FAILED CONNECTION, NOT A SILENT EMPTY SUCCESS.
     *
     * Without the `curl_error()` half, a handler shaped `if ($err) { … } else { return $response; }`
     * -- which is literally `CinetPayTransactionVerifier::check()` and four more like it -- takes
     * the SUCCESS branch with `$response === false`, a state no real failure produces. The harness
     * would then be changing behaviour under the tests rather than only removing the packet.
     */
    #[Test]
    public function test_premise_curl_error_reads_as_a_refused_connection_for_a_refused_handle(): void
    {
        $refused = curl_init();
        curl_setopt($refused, CURLOPT_URL, 'https://payments.invalid/the-harness-never-connects');
        ('App\Services\curl_exec')($refused);

        $this->assertSame(
            StrayOutboundCall::SYNTHETIC_CURL_ERROR,
            ('App\Services\curl_error')($refused),
            'a handle the harness refused reports no error, so a handler branching on '
            . '`curl_error()` takes its SUCCESS path with a `false` body.'
        );

        $untouched = curl_init();

        $this->assertSame('', ('App\Services\curl_error')($untouched),
            'the shim invents an error for a handle it never refused, which would make every '
            . 'unrelated cURL use in a test look like a failure.');

        curl_close($refused);
        curl_close($untouched);
    }

    /**
     * THE FAILURE PATH AND THE QUIET PATH ARE BOTH DRIVEN.
     *
     * `Tests\TestCase::tearDown()` cannot be made to fail from inside a test, so the decision it
     * takes lives in a function that returns its message instead of asserting it, and both
     * directions are exercised here. A guard whose failure branch has never run is a guard nobody
     * has read.
     */
    #[Test]
    public function test_premise_an_attempt_is_reported_unless_its_host_is_declared(): void
    {
        $this->assertNull(StrayOutboundCall::describeAttempts(),
            'the ledger reports an attempt before this test made one, so the per-test clearing is '
            . 'not working and a failure would land on the wrong file.');

        $handle = curl_init();
        curl_setopt($handle, CURLOPT_URL, 'https://payments.invalid/the-harness-never-connects');
        ('App\Services\curl_exec')($handle);
        curl_close($handle);

        $reported = StrayOutboundCall::describeAttempts();

        $this->assertIsString($reported,
            'an undeclared outbound attempt is not reported, so the LOUD half of the guard is '
            . 'gone and only containment remains.');
        $this->assertStringContainsString('payments.invalid', (string) $reported,
            'the report does not name the host, so a reader cannot tell which provider was '
            . 'called.');

        $this->assertNull(
            StrayOutboundCall::describeAttempts(['payments.invalid']),
            'a host the test class declared is still reported, so the escape hatch does not work '
            . 'and the only way past a seamless rail would be to delete the guard.'
        );

        $this->assertIsString(
            StrayOutboundCall::describeAttempts(['some.other.host']),
            'declaring ONE host silences an attempt on a DIFFERENT one, which would make the '
            . 'declaration a blanket opt-out wearing a hostname.'
        );
    }

    // =============================================================================================
    //  THE SCANNER
    // =============================================================================================

    /** Does this file's code open or run a cURL handle? Comments stripped; see CLAUDE.md §3. */
    private function opensAHandle(string $relative): bool
    {
        return preg_match('/\bcurl_(exec|init)\s*\(/', $this->sourceWithoutComments($relative)) === 1;
    }

    /** @return list<string> sorted namespaces under `app/` that open a handle */
    private function namespacesThatOpenAHandle(): array
    {
        $namespaces = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            if (! $this->opensAHandle($relative)) {
                continue;
            }

            if (preg_match('/^namespace\s+([^;{]+)/m', $this->sourceWithoutComments($relative), $m) === 1) {
                $namespaces[trim($m[1])] = true;
            }
        }

        $namespaces = array_keys($namespaces);
        sort($namespaces);

        return $namespaces;
    }

    /** @return list<string> sorted `app/` files that open a handle and declare no namespace */
    private function globalNamespaceFilesThatOpenAHandle(): array
    {
        $files = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            if (! $this->opensAHandle($relative)) {
                continue;
            }

            if (preg_match('/^namespace\s+/m', $this->sourceWithoutComments($relative)) !== 1) {
                $files[] = $relative;
            }
        }

        sort($files);

        return $files;
    }

    /** @return list<string> every PHP file under `app/`, repository-relative */
    private function applicationPhpFiles(): array
    {
        return $this->phpFilesUnder('app', 300);
    }

    /** @return list<string> every PHP file under `tests/`, repository-relative */
    private function testPhpFiles(): array
    {
        return $this->phpFilesUnder('tests', 300);
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory, int $atLeast): array
    {
        $root = dirname(__DIR__, 3) . '/' . $directory;

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $directory . substr($entry->getPathname(), strlen($root));
            }
        }

        sort($files);

        $this->assertGreaterThan($atLeast, count($files), sprintf(
            'the walk found almost nothing under `%s/`, so every census over it is vacuous.',
            $directory
        ));

        return $files;
    }
}
