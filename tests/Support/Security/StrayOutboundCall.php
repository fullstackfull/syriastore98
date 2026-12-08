<?php

namespace Tests\Support\Security;

/**
 * NO RAW `curl_exec()` IN `app/` MAY LEAVE THIS CONTAINER DURING A TEST, AND ONE THAT TRIES FAILS
 * THE TEST THAT CAUSED IT.
 * =================================================================================================
 *
 * ## WHY THIS EXISTS — IT IS NOT THEORETICAL, IT WAS HAPPENING ON EVERY REQUIRED RUN
 *
 * Measured 2026-12-05 on `ea073f51b` with a zero-egress probe (a namespaced `curl_exec` that
 * recorded and returned `false` instead of calling out), over the five plan-rail Security classes
 * alone — 147 tests, all passing before and after the probe, so not one of the three answers was
 * load-bearing for any assertion:
 *
 *   | host reached on every run                 | from                                | driven by |
 *   |-------------------------------------------|-------------------------------------|-----------|
 *   | `api-checkout.cinetpay.com/v2/payment/check` | `CinetPayController::getPaymentStatus` | `PlanActivationRailguardTest` |
 *   | `khalti.com/api/v2/payment/verify/`       | `App\Khalti\Khalti::verifyPayment`  | `PlanActivationRailguardTest` |
 *   | `api.tap.company/v2/charges/<ref>`        | `App\Package\Payment::getCharge`    | `PlanActivationReplayGuardTest` |
 *
 * Each carried a fabricated credential out of the container — `apikey: not_a_real_key`,
 * `Authorization: Key test_secret_key_not_real`, `authorization: Bearer sk_test_not_a_real_key`.
 * CLAUDE.md §3 records the same class of incident reaching `api.paystack.co`, and records WHY it
 * was possible: a document asserted that *"this environment makes no outbound call"*. This file is
 * the same sentence turned into a control, because the sentence was false — `https_proxy` is set to
 * a local agent proxy and a PHP `curl_exec()` from a test reaches the internet.
 *
 * `PlanActivationReplayGuardTest`'s own comment still says *"no payment provider is reachable from
 * this container"*. It was measurably wrong. It is TRUE NOW, and this class is the only reason.
 *
 * ## WHAT IT DOES
 *
 * `tests/Support/Security/outbound-curl-shims.php`, required from `tests/bootstrap.php`, declares a
 * `curl_exec()` and a `curl_error()` inside each namespace under `app/` that holds a raw curl site.
 * PHP resolves an UNQUALIFIED function call against the current namespace first and only then
 * against the global one, so those declarations shadow the real functions for every `curl_exec(...)`
 * written without a leading backslash in those namespaces. Measured precondition, asserted by
 * {@see \Tests\Unit\Security\NoTestReachesALivePaymentHostTest}: `app/` contains ZERO fully
 * qualified `\curl_` calls, so nothing in a shimmed namespace escapes.
 *
 * Two halves, and they are deliberately different kinds of thing:
 *
 *   - **CONTAINMENT IS UNCONDITIONAL.** `intercept()` records and returns `false` without touching
 *     the handle. No packet leaves, ever, whatever any test declares. A test cannot opt out of
 *     this, which is the point — the declaration below controls NOISE, never egress.
 *   - **DETECTION IS LOUD BY DEFAULT.** `Tests\TestCase::tearDown()` fails the test that caused an
 *     attempt, naming the URL and the call site. A test that must drive an unseamed transport says
 *     so by listing the host in `$outboundHostsThisTestMayAttempt`, which is ratcheted.
 *
 * ## WHY `false` AND A SYNTHETIC ERROR RATHER THAN A THROW
 *
 * A throw changes which branch the handler under test takes — several of these handlers wrap the
 * call in `try`/`catch` and would turn a loud failure into a flash message, which is the silence
 * this file exists to remove. Returning `false` together with a synthetic `curl_error()` is exactly
 * what a refused connection looks like, which is the state every one of those tests already
 * believed it was in. So the blast radius is the difference between "the call failed" and "the call
 * failed", and the loudness comes from `tearDown()`, which no `catch` can swallow.
 *
 * ## WHAT IT CANNOT SEE — STATED BECAUSE A CONTAINMENT CLAIM IS WORTH ONLY ITS EXCEPTIONS
 *
 *   1. **The global namespace.** `app/Helper/helper.php` and `app/Libraries/Easebuzz/*.php` declare
 *      no namespace, and PHP has no way to shadow a global function. They are DECLARED in
 *      `NoTestReachesALivePaymentHostTest::UNSHIMMABLE`, so a new one is read rather than absorbed.
 *   2. **`packages/workdo/`** — out of scope by CLAUDE.md §2, and three vendored `PaymentService`
 *      copies carry the same initiation calls.
 *   3. **`vendor/`** — a provider SDK's own transport (Xendit's static, Paytm's `callAPI()`).
 *   4. **Anything that is not raw curl**: Guzzle, `Illuminate\Support\Facades\Http` (use
 *      `Http::fake()` / `Http::preventStrayRequests()`), `file_get_contents()` over https, a raw
 *      socket, `exec('curl …')`.
 *   5. **A fully qualified `\curl_exec()`** written inside a shimmed namespace. There are none
 *      today and the census asserts that, which is the only reason 1–4 are the whole list.
 */
final class StrayOutboundCall
{
    /**
     * Every intercepted attempt this test has made.
     *
     * @var list<array{namespace: string, url: string, host: string, caller: string}>
     */
    private static array $attempts = [];

    /**
     * `spl_object_id()` of every handle `intercept()` answered for, so `curl_error()` can tell a
     * handle this class refused from one it never saw.
     *
     * @var array<int, true>
     */
    private static array $refusedHandles = [];

    /** What a refused connection reads like to the handler, in libcurl's own wording. */
    public const SYNTHETIC_CURL_ERROR = 'Could not resolve host: the test harness refuses outbound calls';

    /**
     * RECORD AND REFUSE. Called by the namespaced `curl_exec()` shims; never by production code.
     *
     * The URL is read with the REAL `curl_getinfo()` — a read, not a transfer — so the record names
     * the host that would have been reached rather than "something, somewhere". The call site is
     * taken from the first frame outside the shim file, which is the line in `app/` that opened the
     * handle.
     *
     * @param  \CurlHandle|resource  $handle
     */
    public static function intercept(string $namespace, $handle): bool
    {
        $url = '';

        try {
            $url = (string) \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        } catch (\Throwable $theHandleCouldNotBeRead) {
            $url = '(a handle whose URL could not be read)';
        }

        if (is_object($handle)) {
            self::$refusedHandles[\spl_object_id($handle)] = true;
        }

        self::$attempts[] = [
            'namespace' => $namespace,
            'url' => $url,
            'host' => (string) (parse_url($url, PHP_URL_HOST) ?: ''),
            'caller' => self::callerOutsideTheShim(),
        ];

        /*
         * `false` IS WHAT A FAILED TRANSFER RETURNS. Not a throw -- see the class docblock: a throw
         * lands in the handler's own `catch` on several of these rails and becomes a flash message,
         * which is the silence this class exists to remove.
         */
        return false;
    }

    /**
     * The `curl_error()` answer for a handle this class refused, or the real one for any other.
     *
     * WITHOUT THIS HALF THE SHIM IS NOT FAITHFUL. `curl_error()` on a handle that never ran a
     * transfer returns the empty string, so a handler written as
     * `if ($err) { … } else { return $response; }` would take the SUCCESS branch with `$response`
     * set to `false` -- a state no real failure can produce, and a behaviour change this harness
     * has no business causing.
     *
     * @param  \CurlHandle|resource  $handle
     */
    public static function errorFor($handle): string
    {
        if (is_object($handle) && isset(self::$refusedHandles[\spl_object_id($handle)])) {
            return self::SYNTHETIC_CURL_ERROR;
        }

        return (string) \curl_error($handle);
    }

    /** @return list<array{namespace: string, url: string, host: string, caller: string}> */
    public static function attempts(): array
    {
        return self::$attempts;
    }

    /** Called from `Tests\TestCase::setUp()`, so one test's attempt cannot be reported on the next. */
    public static function forget(): void
    {
        self::$attempts = [];
        self::$refusedHandles = [];
    }

    /**
     * THE FAILURE MESSAGE, OR `null` WHEN THE TEST STAYED INSIDE THE CONTAINER.
     *
     * Returned rather than asserted so that both directions can be driven from a test of this class
     * itself -- a guard whose own failure path is never executed is a guard nobody has read.
     *
     * `$allowedHosts` is the escape hatch and it is deliberately keyed on the HOST rather than on
     * the test name: a test that declares `api.example.com` has said something checkable about what
     * it drives, where a bare `true` would say only "somebody was in a hurry".
     *
     * @param  list<string>  $allowedHosts
     */
    public static function describeAttempts(array $allowedHosts = []): ?string
    {
        $undeclared = array_values(array_filter(
            self::$attempts,
            fn (array $attempt): bool => ! in_array($attempt['host'], $allowedHosts, true)
        ));

        if ($undeclared === []) {
            return null;
        }

        $lines = array_map(
            fn (array $a): string => '  - ' . $a['url'] . "\n      opened at " . $a['caller'],
            $undeclared
        );

        return "THIS TEST TRIED TO REACH A HOST OUTSIDE THE CONTAINER.\n\n"
            . implode("\n", $lines) . "\n\n"
            . "No packet left -- `Tests\\Support\\Security\\StrayOutboundCall` refused the transfer "
            . "and the handler saw a failed connection. But the attempt is the defect: on a payment "
            . "rail the request carries a credential (a fabricated one here, a real one on a "
            . "developer's machine with a seeded setting) and the answer is what this application "
            . "believes about whether money moved. CLAUDE.md \xc2\xa73 records a lane sending exactly "
            . "such a probe to `api.paystack.co`.\n\n"
            . "WHAT TO DO, in order of preference:\n"
            . "  1. Bind a double for the transport. If the handler resolves it from the container "
            . "(`app(App\\Services\\CinetPayTransactionVerifier::class)`, `app(App\\Khalti\\Khalti::class)`) "
            . "use `\$this->app->instance(...)`; if it is behind a protected method "
            . "(`TapPaymnetController::tapChargeStatus()`) bind a subclass of the controller.\n"
            . "  2. If the handler has NO seam, add one -- a container-resolved class owning the "
            . "transport, the way `App\\Services\\CinetPayTransactionVerifier` and "
            . "`App\\Services\\PaytmTransactionVerifier` do. That is the fix, not a workaround.\n"
            . "  3. Only if neither is possible, declare the host on the test class:\n"
            . "       protected array \$outboundHostsThisTestMayAttempt = ['the.host'];\n"
            . "     and add the class to `Tests\\Unit\\Security\\NoTestReachesALivePaymentHostTest"
            . "::TESTS_THAT_DECLARE_AN_OUTBOUND_HOST`, which asserts that set in both directions.\n\n"
            . "DO NOT 'fix' this by choosing an input the handler refuses before the call when the "
            . "test's subject IS what happens after it -- that deletes the thing the test measures.";
    }

    /** The first frame that is not this class and not the shim file: the line in `app/`. */
    private static function callerOutsideTheShim(): string
    {
        foreach (\debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
            $file = (string) ($frame['file'] ?? '');

            if ($file === '' || $file === __FILE__ || str_contains($file, 'outbound-curl-shims')) {
                continue;
            }

            return $file . ':' . ($frame['line'] ?? '?');
        }

        return '(call site not recovered)';
    }
}
