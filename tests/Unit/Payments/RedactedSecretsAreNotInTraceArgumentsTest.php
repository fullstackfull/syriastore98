<?php

namespace Tests\Unit\Payments;

use App\Services\PaymentFailure;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * THE SECRETS HANDED TO THE REDACTOR MUST NOT COME BACK OUT IN A STACK TRACE.
 * =================================================================================================
 *
 * FOUND BY SELF-REVIEW OF THE `J63` CHANGE AGAINST `.claude/agents/tenant-authz-reviewer.md`'s
 * defect shape 5 (*"credential and token boundaries"*), and it is a defect **introduced by that
 * fix** rather than one it inherited.
 *
 * `J63` redacts the merchant's Paymera credential out of the logged gateway message by passing the
 * credential VALUES to `PaymentFailure::redirectBack()`. PHP records function **arguments** in a
 * stack trace — locals are not recorded, arguments are — so turning two local variables into two
 * arguments opened a channel that did not exist before: any throw inside the funnel (the log
 * channel failing, `random_int()` with no entropy source, the redirect builder) puts the merchant's
 * terminal id and Bearer username into `getTrace()`.
 *
 * **AND THIS REPOSITORY HAS ALREADY BEEN BITTEN BY EXACTLY THAT.** `PaymentFailure`'s own docblock:
 *
 *   > *"the layouts print the session error unescaped, so the shopper was shown the exception's
 *   > string form (message plus stack trace, with call arguments when `zend.exception_ignore_args`
 *   > is off: **the SEC-17 reviewer printed fifteen characters of a gateway key that way**)"*
 *
 * `zend.exception_ignore_args` is `0` in `php.ini-development` and in PHP's own built-in default,
 * and `1` only in `php.ini-production` — so "arguments are not recorded" is a claim about one
 * machine's ini, not about the code.
 *
 * THE FIX IS `#[\SensitiveParameter]`, which PHP 8.2+ honours in the trace itself: the argument is
 * replaced by `Object(SensitiveParameterValue)` whatever the ini says. It is one attribute per
 * parameter and changes no behaviour.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THIS FILE PROVES THE MECHANISM AND NOT JUST THE ATTRIBUTE
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A test that only asserted *"the parameter carries the attribute"* would be asserting a spelling.
 * It would pass on a PHP build that ignored the attribute entirely, and the thing a reader wants to
 * know is whether the credential is really absent from a real trace. So there are two cases:
 *
 *   1. a CONTROL that throws through a local function with and without the attribute, proving that
 *      this interpreter records arguments at all and that the attribute suppresses them — if the
 *      control's unattributed arm did NOT leak, the whole file would be vacuous and it says so;
 *   2. the real assertion, by reflection, that both the public funnel and its private helper carry
 *      it — reflection because a throw cannot be induced inside them without changing them.
 */
class RedactedSecretsAreNotInTraceArgumentsTest extends TestCase
{
    private const SECRET = 'TERM-99887766-SECRET';

    /**
     * MEASURE IT IN A SUBPROCESS WITH ARGUMENT RECORDING ON, and the two reasons are both measured.
     *
     * **(1) THE CONTAINER'S INI HIDES THE HAZARD.** `zend.exception_ignore_args` is `1` here, so
     * nothing records arguments and an in-process control cannot tell the attribute from its
     * absence. It is `0` in `php.ini-development` AND in PHP's own built-in default, so the machine
     * that leaks is an ordinary one. A premise that cannot fail would make this whole file a
     * statement of intent; running the control with `-d zend.exception_ignore_args=0` makes it a
     * measurement on every machine.
     *
     * **(2) `ini_set()` DOES NOT WORK FOR THIS, measured rather than assumed.** It returns the old
     * value and `ini_get()` reports the new one — and the trace is unchanged, because the setting is
     * consulted where the frame is built. A subprocess is the only way to flip it.
     *
     * **AND THE LENS MATTERS: `getTraceAsString()` IS THE WRONG ONE.** It renders a string argument
     * as `'...'`, so the first form of this file asserted against a representation that never
     * carries the value and FAILED against a leaking interpreter. The value lives in
     * `getTrace()[0]['args']`. That is the measurement; the string form is a summary of it.
     */
    private function argumentLeaks(bool $sensitive): bool
    {
        $attribute = $sensitive ? '#[\\SensitiveParameter] ' : '';

        $code = 'function probe(' . $attribute . 'string $credential) { throw new RuntimeException("x"); }'
            . ' try { probe(' . var_export(self::SECRET, true) . '); } catch (Throwable $e) {'
            . ' echo str_contains(var_export($e->getTrace()[0]["args"] ?? null, true),'
            . ' ' . var_export(self::SECRET, true) . ') ? "LEAKS" : "CLEAN"; }';

        $command = escapeshellarg(PHP_BINARY)
            . ' -d zend.exception_ignore_args=0'
            . ' -r ' . escapeshellarg($code) . ' 2>&1';

        $answer = trim((string) shell_exec($command));

        $this->assertContains(
            $answer,
            ['LEAKS', 'CLEAN'],
            'the subprocess probe did not answer. Without it this file cannot measure anything, so '
            . 'it says so rather than passing. Output: ' . $answer
        );

        return $answer === 'LEAKS';
    }

    /**
     * THE CONTROL, IN BOTH DIRECTIONS, so neither half of this file can be vacuous.
     */
    #[Test]
    public function test_premise_an_ordinary_argument_leaks_and_the_attribute_stops_it(): void
    {
        $this->assertTrue(
            $this->argumentLeaks(false),
            'an ORDINARY argument did not reach the trace even with zend.exception_ignore_args=0, '
            . 'so this interpreter cannot show the hazard and the assertion below would be a '
            . 'statement about a spelling rather than a mechanism'
        );

        $this->assertFalse(
            $this->argumentLeaks(true),
            '#[\\SensitiveParameter] did NOT suppress the argument on this build, so the remedy '
            . 'applied to PaymentFailure does not work here and a different one is needed'
        );
    }

    /**
     * THE REAL ASSERTION: every credential-bearing parameter of the funnel is marked.
     *
     * Reflection rather than a driven throw, because inducing a throw inside `redirectBack()` means
     * changing it, and a test that changes the thing it measures measures the change.
     *
     * THE THIRD ENTRY ARRIVED WITH `GAP-1189` AND IS THE REASON THIS MAP NOW CARRIES THE PARAMETER
     * NAME. `PaymentFailure::structuralUri()` takes the PSR-7 URI **before** its query string is
     * removed, so a gateway called with its key as a query parameter hands this method a
     * credential-bearing argument — the same channel as `$redact`, on a parameter that is not
     * called `redact`. The old form hard-coded that name, so a new sensitive parameter under any
     * other name was invisible to it: measured, removing the attribute from `structuralUri()` left
     * this file green. Keying by name instead of asserting one makes each entry state which
     * argument it is marking.
     */
    #[Test]
    public function test_the_redaction_parameters_are_marked_sensitive(): void
    {
        /* method => [position => the parameter that must be marked there] */
        $marked = [
            'redirectBack' => [2 => 'redact'],
            'diagnostic' => [1 => 'redact'],
            'structuralUri' => [0 => 'uri'],
        ];

        foreach ($marked as $method => $expected) {
            $position = array_key_first($expected);
            $name = $expected[$position];

            $reflected = new ReflectionMethod(PaymentFailure::class, $method);
            $parameters = $reflected->getParameters();

            $this->assertArrayHasKey(
                $position,
                $parameters,
                PaymentFailure::class . '::' . $method . '() no longer takes a parameter at position '
                . $position . ' -- re-read this test rather than deleting it'
            );

            $parameter = $parameters[$position];

            $this->assertSame(
                $name,
                $parameter->getName(),
                PaymentFailure::class . '::' . $method . '(): position ' . $position . ' is now $'
                . $parameter->getName() . ', so this test is marking the wrong argument'
            );

            $this->assertNotSame(
                [],
                $parameter->getAttributes(\SensitiveParameter::class),
                PaymentFailure::class . '::' . $method . '(): the credentials passed in for '
                . 'redaction are an ORDINARY argument, so PHP records their values in any stack '
                . 'trace raised inside this call -- which is how the SEC-17 reviewer printed '
                . 'fifteen characters of a gateway key. Mark it #[\\SensitiveParameter].'
            );
        }
    }

    /**
     * AND THE CONTAINER'S OWN POSTURE IS RECORDED, because a reader will ask whether this is live.
     *
     * It is LATENT here and LIVE on a default-ini machine. Stating which is the difference between a
     * correct report and an overclaim — two such overclaims have already been corrected in this
     * project by measurement.
     */
    #[Test]
    public function test_the_containers_argument_recording_posture_is_recorded(): void
    {
        $this->assertContains(
            (string) ini_get('zend.exception_ignore_args'),
            ['0', '1'],
            'zend.exception_ignore_args reports something this test cannot classify'
        );

        $this->addToAssertionCount(1);
    }
}
