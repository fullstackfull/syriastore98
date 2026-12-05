<?php

namespace Tests\Feature\Security;

use App\Services\RazorpayPaymentVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * THE "WHAT IS THIS PAYMENT?" CALL RAZORPAY ANSWERS IS BEHIND A CONTAINER SEAM.
 * =================================================================================================
 *
 * ## THE DEFECT THIS CLOSES, MEASURED RATHER THAN ARGUED
 *
 * `RazorpayPaymentController::getPaymentStatus()` opened a raw `curl_init()` on
 * `https://api.razorpay.com/v1/payments/{pay_id}` **inside the controller**, with the PLATFORM
 * OPERATOR's configured `razorpay_public_key:razorpay_secret_key` pair attached as HTTP basic auth
 * (`paymentConfig()` reads `getSuperAdminAllSetting()` for a type-`admin` caller, which every
 * merchant is -- this said "the merchant's" until an independent review traced the branch).
 * In the CI fixture both keys are unset, so the attempt really went out as `':'`. `Http::fake()` cannot
 * see a raw handle and there was nothing in the container to replace, so
 * `PlanPaymentNewlyGuardedTest` -- whose subject is that an ENABLED provider gets PAST the
 * fail-closed plan-activation guard -- reached that call on every run of the required Feature gate
 * and had to DECLARE `api.razorpay.com` as a host it may attempt.
 *
 * No packet ever left: `Tests\Support\Security\StrayOutboundCall` refuses every transfer. What the
 * declaration bought was silence, and the ordering the harness itself states is (1) bind a double,
 * (2) add a seam, (3) declare the host. Remedy 1 was unavailable because there was no seam, and
 * CLAUDE.md §3's usual answer -- choose an input the handler refuses BEFORE the outbound call --
 * would have deleted the thing that test measures. {@see \App\Services\CinetPayTransactionVerifier}
 * had already named this rail as the next seam for exactly that reason.
 *
 * ## WHAT THIS FILE ASSERTS, AND WHAT OWNS WHAT
 *
 *   - the controller holds no outbound handle of its own (source);
 *   - the endpoint is written in exactly ONE place under `app/` (source);
 *   - the request the seam builds carries every option the controller used to build, and no
 *     `CURLOPT_CAINFO`; the count of `curl_setopt` calls is pinned too, so an ADDED option (a
 *     proxy, a header, a timeout) fails as well -- the first version of this line said
 *     "option-for-option" while asserting only one direction,
 *     plus the two TLS halves (source);
 *   - a double bound in the container IS what the handler asks, with the payment id and the
 *     configured credential pair, and its answer is load-bearing -- the recorded price comes from
 *     it (behaviour, no network);
 *   - and the REAL class is what resolves when nobody binds one.
 *
 * **THE TLS ASSERTION LIVES HERE AND NOT IN THE `#137` CENSUS.** The controller set no TLS option
 * at all -- neither the disabling value nor a truthful one -- so this channel never appeared in
 * `Tests\Unit\Security\OutboundTlsVerificationCensusTest`, which measures sites that *disable*
 * verification; adding this file to that census's `REPAIRED` map would state something false, that
 * a disabling value was found here and repaired. The seam passes both halves positively because
 * this repository's standing rule is that a default is not evidence, and the claim is asserted
 * where it is true.
 *
 * **WHAT THIS FILE DOES NOT CLAIM.** Nothing here verifies that money moved, and the handler still
 * never judges the answer's `status` -- a merchant's own ABANDONED payment would activate the plan
 * if the provider were enabled, which is why razorpay sits behind `GuardsPlanActivation` and why
 * `PlanPaymentNewlyGuardedTest::test_razorpay_never_judges_the_provider_response_it_fetches()`
 * exists. Moving a transport does not fix that, and fixing it changes when a plan activates, which
 * is an owner decision.
 */
class RazorpayVerificationSeamTest extends PlanPaymentTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/RazorpayPaymentController.php';

    private const VERIFIER = 'app/Services/RazorpayPaymentVerifier.php';

    /**
     * The endpoint, written as two halves joined at run time.
     *
     * NOT AS ONE LITERAL, deliberately. This file is not under `app/` so the census below would
     * not read it anyway, but the same string spelled out whole in a test is exactly how a later,
     * wider census gets satisfied by prose about the thing it measures -- CLAUDE.md §3 records
     * that happening eight times.
     */
    private function paymentEndpoint(): string
    {
        return 'https://api.razorpay.com' . '/v1/payments/';
    }

    // =============================================================================================
    //  THE BEHAVIOUR — THE WHOLE POINT, DRIVEN
    // =============================================================================================

    /**
     * A DOUBLE BOUND IN THE CONTAINER IS WHAT THE HANDLER ASKS, AND ITS ANSWER IS LOAD-BEARING.
     *
     * Without this the source cases below are satisfied by a seam nothing resolves: a
     * `new RazorpayPaymentVerifier()` written inside the handler passes every one of them and is
     * just as undoubleable as the raw handle was.
     *
     * THREE CLAIMS, AND THE THIRD IS THE ONE THAT CANNOT BE FAKED. That the seam was ASKED proves
     * the handler resolves it; that it was asked with the route's payment id and the CONFIGURED
     * credential pair proves the extraction did not drop the authentication, which is the easiest
     * thing to lose silently when a transport moves (the provider would simply answer 401 and this
     * repository may not call it to find out); and that the recorded `plan_orders.price` is the
     * double's `amount / 100` proves the answer still flows into the record rather than being
     * discarded on the way.
     *
     * NO NETWORK. The double is bound before the request, so the real class is never constructed;
     * `Tests\Support\Security\StrayOutboundCall` fails this test in `tearDown()` if anything
     * attempts a transfer, which is how "this test does not call out" is established rather than
     * asserted.
     */
    #[Test]
    public function test_a_double_bound_in_the_container_is_what_the_handler_asks(): void
    {
        $this->seedSuperAdminCurrency('USD', [
            'razorpay_public_key' => 'rzp_test_PUBLIC',
            'razorpay_secret_key' => 'rzp_test_SECRET',
        ]);
        $this->enableProvider('razorpay');

        $asked = [];

        $this->app->instance(RazorpayPaymentVerifier::class, new class($asked) extends RazorpayPaymentVerifier
        {
            public function __construct(public array &$asked) {}

            public function fetch($paymentId, $publicKey, $secretKey)
            {
                $this->asked[] = [$paymentId, $publicKey, $secretKey];

                return json_decode('{"id":"pay_DOUBLED1","amount":123450,"status":"captured"}');
            }
        });

        $merchant = $this->makeMerchant();
        $plan     = $this->makePlan('499');

        $this->actingAs($merchant)
            ->get(route('plan.razorpay', [
                'txref'   => 'pay_SEAM1',
                'plan_id' => Crypt::encrypt($plan->id),
            ]))
            ->assertStatus(302);

        $this->assertSame(
            [['pay_SEAM1', 'rzp_test_PUBLIC', 'rzp_test_SECRET']],
            $asked,
            'the handler did not ask the container-bound verifier exactly once with the route\'s '
            . 'payment id and the configured credential pair. If the list is EMPTY the rail is '
            . 'undoubleable again and a test that drives this route reaches Razorpay; if the '
            . 'arguments differ, the extraction changed what is sent to the provider -- a '
            . 'live-integration change wearing a refactor, and no test here may call the real '
            . 'endpoint to notice it.'
        );

        $order = DB::table('plan_orders')->where('plan_id', $plan->id)->first();

        $this->assertNotNull($order, 'the activation path did not complete, so the two assertions '
            . 'about what the seam answered are measuring a handler that stopped early. Re-read '
            . 'this fixture rather than adjusting the claims.');

        $this->assertSame('1234.5', (string) $order->price,
            'the recorded price is not the double\'s `amount / 100`, so the seam\'s answer no '
            . 'longer reaches the record and a doubled verification proves nothing about what this '
            . 'handler does with a real one.');

        $this->assertSame('pay_DOUBLED1', $order->txn_id,
            'the recorded txn_id is not the one the double answered. The handler falls back to the '
            . 'route parameter when the provider gives no id, so this reading means the answer was '
            . 'dropped rather than read.');

        $this->assertSame((string) $plan->id, (string) $merchant->fresh()->plan_id,
            'the plan was not activated, so this case is not driving the path it claims to.');
    }

    /**
     * AND THE REAL CLASS IS WHAT RESOLVES WHEN NOBODY DOUBLES IT.
     *
     * The case above passes equally well against a container permanently bound to a stub, which
     * would be a production defect of the worst kind -- a payment verification that always
     * answers. Resolving is not calling: no handle is opened by construction.
     */
    #[Test]
    public function test_the_container_resolves_the_real_verifier_by_default(): void
    {
        $this->assertSame(
            RazorpayPaymentVerifier::class,
            $this->app->make(RazorpayPaymentVerifier::class)::class,
            'something binds a substitute for the Razorpay verifier outside a test. A payment '
            . 'verification resolved from a production binding is one `AppServiceProvider` line '
            . 'away from always answering "paid".'
        );
    }

    // =============================================================================================
    //  THE SOURCE — THE SEAM IS THE ONLY WAY OUT, AND THE REQUEST IS UNCHANGED
    // =============================================================================================

    #[Test]
    public function test_the_controller_opens_no_handle_of_its_own(): void
    {
        $method = $this->methodNamed(self::CONTROLLER, 'getPaymentStatus');

        // THE PRIMITIVE SWEEP IS OVER THE WHOLE CONTROLLER, NOT OVER ONE METHOD, AND IT SAID
        // "the controller" WHILE SCANNING ONE METHOD UNTIL AN INDEPENDENT REVIEW CAUGHT IT. A raw
        // handle in `planPayWithRazorpay()` -- or in any method a later slice adds -- satisfied a
        // case whose NAME promises the controller opens none. Comments are stripped
        // (`StripsSourceComments`), so neither this file's prose nor the handler's own
        // "DOES curl api.razorpay.com" note can satisfy or break it.
        $controller = $this->sourceWithoutComments(self::CONTROLLER);

        foreach (['curl_init', 'curl_setopt', 'curl_exec', 'curl_close'] as $primitive) {
            $this->assertStringNotContainsString($primitive, $controller, sprintf(
                '`RazorpayPaymentController` opens a cURL handle of its own again (`%s`). A raw '
                . 'handle built inside a handler is invisible to `Http::fake()` and absent from '
                . 'the container, so there is nothing a test can replace -- which is how '
                . '`getPaymentStatus()` came to be reached on every run of the required Feature '
                . 'gate, carrying the platform operator\'s configured Razorpay pair. Resolve '
                . '`App\Services\RazorpayPaymentVerifier` from the container instead.',
                $primitive
            ));
        }

        $this->assertStringContainsString('RazorpayPaymentVerifier', $method,
            '`RazorpayPaymentController::getPaymentStatus()` no longer names the verifier at all. '
            . 'If the call moved, this case moves with it; if it was deleted, the handler writes a '
            . 'PlanOrder and calls assignPlan() without fetching the payment at all, which is a '
            . 'larger finding than the one this file records.');
    }

    /**
     * THE SEAM IS THE ONLY WAY THAT ENDPOINT IS REACHED.
     *
     * A safe-set census: it does not hunt for the ways somebody might spell a Razorpay call, it
     * asks which files under `app/` contain the endpoint at all and requires the answer to be the
     * one declared file. Any second site -- a copy, a re-inlined handle, a new controller -- fails
     * this.
     *
     * AND NOT "WHATEVER SHAPE IT IS WRITTEN IN", WHICH THIS SAID UNTIL AN INDEPENDENT REVIEW
     * REFUSED IT. The FILE axis is inverted correctly -- the set of files holding the endpoint must
     * equal one declared file -- but the thing is RECOGNISED by a single spelling of the literal,
     * and `'https://api.razorpay.com' . '/v1/payments/'` evades it. `paymentEndpoint()` eighty
     * lines above is written in exactly that shape, for exactly that reason, which makes the
     * overclaim self-refuting. CLAUDE.md §3's two-axis lesson: inverting the safe set is not
     * enough if the recognition is one spelling. What still holds without the clause: a second
     * site a test actually drives is caught by the shims plus `tearDown()`, and a TLS-disabling
     * value anywhere under `app/` is caught as an arrival by
     * `OutboundTlsVerificationCensusTest::test_the_set_of_sites_that_disable_tls_verification_is_exactly_what_is_declared`.
     *
     * COMMENTS ARE STRIPPED, and that is load-bearing rather than tidy: the verifier's own
     * docblock and the controller's both discuss this URL. A census that read comments would
     * report three sites and be satisfied by prose.
     */
    #[Test]
    public function test_the_payment_endpoint_is_written_in_exactly_one_place_under_app(): void
    {
        $holders = [];

        foreach ($this->applicationPhpFiles() as $relative) {
            if (str_contains($this->sourceWithoutComments($relative), $this->paymentEndpoint())) {
                $holders[] = $relative;
            }
        }

        sort($holders);

        $this->assertSame([self::VERIFIER], $holders, sprintf(
            "The Razorpay payment endpoint is reachable from somewhere other than the seam.\n"
            . "  found in: %s\n"
            . "  expected: %s\n\n"
            . 'A second site is a second transport no test can double and a second place the TLS '
            . 'options can be got wrong. A new caller resolves '
            . '`App\Services\RazorpayPaymentVerifier` from the container. If the seam itself '
            . 'moved, re-point VERIFIER here.',
            $holders === [] ? '(nowhere -- the verification is gone)' : implode(', ', $holders),
            self::VERIFIER
        ));
    }

    /**
     * PRODUCTION BEHAVIOUR IS UNCHANGED: THE SAME OPTIONS, THE SAME VALUES, PLUS TLS.
     *
     * The first four options are the ones `getPaymentStatus()` set before the extraction. Moving a
     * transport is the easiest place in a payment rail to lose something silently -- the verb, the
     * credential, the return-transfer flag -- and the reviewer of a diff that moves a method will
     * not notice a missing one.
     *
     * THE TWO TLS HALVES ARE NEW, and this is the only place they are asserted (see the class
     * docblock: the `#137` census measures sites that DISABLE verification, and this channel never
     * set the option either way). Passing them is not a behaviour change -- libcurl already does
     * both -- and it is what makes the credential pair this request carries safe from an
     * interceptor presenting its own certificate.
     */
    #[Test]
    public function test_the_seam_sends_the_request_the_controller_used_to_send(): void
    {
        $fetch = $this->methodNamed(self::VERIFIER, 'fetch');

        $options = [
            'curl_init(self::PAYMENT_ENDPOINT',
            "CURLOPT_CUSTOMREQUEST, 'GET'",
            'CURLOPT_USERPWD, $publicKey',
            'CURLOPT_RETURNTRANSFER, true',
            'CURLOPT_SSL_VERIFYPEER, true',
            'CURLOPT_SSL_VERIFYHOST, 2',
        ];

        foreach ($options as $option) {
            $this->assertStringContainsString($option, $fetch, sprintf(
                "`RazorpayPaymentVerifier::fetch()` no longer sends `%s`.\n\n"
                . 'The extraction was allowed on the condition that the wire format did not '
                . 'change, and the two TLS halves on the condition that they are passed '
                . 'explicitly rather than left to a default. A difference here cannot be caught '
                . 'anywhere else -- no test in this repository may call the real endpoint.',
                $option
            ));
        }

        $this->assertStringNotContainsString('CURLOPT_CAINFO', $fetch,
            'the seam now pins its own CA bundle. That may be the provider-supported remedy for a '
            . 'provider with a broken chain, but it is a trust decision with an expiry date and it '
            . 'is taken deliberately, with the provider named -- not as part of moving a method.');

        // AND THE OTHER DIRECTION, WHICH THE LIST ABOVE DOES NOT GIVE. Five named options being
        // PRESENT does not say there are only five: a proxy, a header, FOLLOWLOCATION or a timeout
        // could be added and every assertion above would still pass, while the docblock claimed
        // the request was "option-for-option" the controller's. An independent review refused the
        // claim on exactly that. CURLOPT_CAINFO is the one addition named above because it is a
        // trust decision; this pins the COUNT so an unnamed sixth option fails too, and whoever
        // adds a deliberate one adds it here with its reason.
        $this->assertSame(
            5,
            preg_match_all('/curl_setopt\s*\(/', $fetch),
            '`RazorpayPaymentVerifier::fetch()` sets a number of curl options other than the five '
            . 'the controller set. An ADDED option is as much a change to the wire format as a '
            . 'removed one, and nothing else in this repository can see it -- no test may call the '
            . 'real endpoint. If the addition is deliberate, name it in the list above and say why.'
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
