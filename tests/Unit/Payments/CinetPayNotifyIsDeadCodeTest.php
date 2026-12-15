<?php

namespace Tests\Unit\Payments;

use App\Http\Controllers\CinetPayController;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P4-F053` — PINNED AS MEASURED, NOT FIXED, AND THE PIN IS THE WRONG WAY ROUND ON PURPOSE.
 * =================================================================================================
 *
 * INVERT THESE CASES WHEN THE NOTIFY PATH IS BUILT; DO NOT DELETE THEM.
 *
 * `CinetPayController`'s `notify_url` handler is vendor sample code that cannot record a capture,
 * and the finding's own reviewer corrected it in two directions worth keeping. Everything below is
 * measured on this tree:
 *
 *   IT DOES NOT "DO NOTHING WHEN REACHED" — IT RAISES. `$this->getPayStatus($cinetpay_check)` is
 *   called at `:257` and is defined nowhere in `app/` or `packages/`, so the base controller's
 *   `__call` throws `BadMethodCallException` and the handler 500s **before** the dead
 *   `$VerifyStatusCmd == '00'` guard at `:243` ever matters. The guard is not the first thing that
 *   is broken; it is the second.
 *
 *   THE CAPTURE WRITE IS COMMENTED OUT, at `:271` (`/* $order->update(); *''/`), so even a reached,
 *   non-throwing handler would reconcile nothing.
 *
 *   IT READS CREDENTIALS FROM `env()` — and there are TWO names, not the one the finding records.
 *   `P4-F053` names `env("APIKEY")`. Censusing the SET rather than grepping that one spelling found
 *   `env("SITE_ID")` beside it. Three sites, two names: `APIKEY` at `:183` and `:252`, `SITE_ID` at
 *   `:184`. With config caching both are null in production. That widening is the reason this is a
 *   census and not a sentence.
 *
 *   AND THE SEVERITY IS BOUNDED BY A CURRENCY GATE. `planPayWithCinetpay()` refuses any initiation
 *   unless the platform currency is exactly `XOF` (`:73-77`), and the shipped default is `USD`
 *   (`Utility.php`'s default setting array). So **at the shipped configuration no CinetPay plan
 *   capture can exist to go unreconciled.** That is the measurement that moves this from "money is
 *   being lost" to "a path that cannot currently be taken is unbuilt", and it is asserted below so
 *   the bound cannot quietly lapse.
 *
 * WHY PINNED AND NOT FIXED. Building the notify path means implementing a provider verification and
 * then recording a capture — deciding when a payment is considered received, which is the owner's
 * and the money lane's, not this lane's. The arm's outcome is a `PlanOrder` plus `assignPlan()`,
 * i.e. a SaaS subscription, so the reviewer also re-phases this finding to **06**, not 04. This
 * file therefore records the state and fails the moment somebody changes it, which is the only
 * honest disposition available to a lane that may not build it.
 *
 * EVERY CASE CARRIES ITS OWN INVERSION INSTRUCTION, because a pin whose failure message does not
 * say "this is expected to become false" reads as a regression to whoever trips it.
 */
final class CinetPayNotifyIsDeadCodeTest extends TestCase
{
    use StripsSourceComments;

    private const FILE = 'Http/Controllers/CinetPayController.php';

    private function code(): string
    {
        return $this->sourceWithoutComments(app_path(self::FILE));
    }

    /**
     * Every `$this->someMethod(` the controller calls, from comment-stripped source.
     *
     * @return list<string>
     */
    private function selfCalls(): array
    {
        preg_match_all('/\$this->([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $this->code(), $m);

        $names = array_values(array_unique($m[1]));
        sort($names);

        return $names;
    }

    // =============================================================================================
    //  THE DETECTOR MUST WORK IN BOTH DIRECTIONS FIRST
    // =============================================================================================

    /**
     * A census that cannot find a method that IS there proves nothing about one that is not. This is
     * the positive control for the two cases below.
     */
    #[Test]
    public function test_premise_the_self_call_census_finds_calls_and_the_class_resolves_them(): void
    {
        $calls = $this->selfCalls();

        $this->assertNotEmpty($calls, 'PREMISE: the census found no `$this->…()` calls at all, so '
            . 'the cases below would pass against an empty set.');

        $reflection = new ReflectionClass(CinetPayController::class);
        $defined = array_filter($calls, fn ($name) => $reflection->hasMethod($name));

        $this->assertNotEmpty($defined, sprintf(
            'PREMISE: not one of the %d methods the controller calls on itself is defined on the '
            . "class, which means the census or the reflection is wrong rather than the code.\n  %s",
            count($calls),
            implode("\n  ", $calls)
        ));
    }

    // =============================================================================================
    //  THE PINS — each one is expected to become FALSE when the path is built
    // =============================================================================================

    #[Test]
    public function test_pin_the_notify_handler_still_calls_a_method_that_does_not_exist(): void
    {
        $this->assertContains('getPayStatus', $this->selfCalls(),
            'PIN: the `getPayStatus` call is gone from `CinetPayController`. If the notify path has '
            . 'been built, INVERT this case — assert the method exists and that the handler records '
            . 'exactly one capture — and take `P4-F053` off the undisposed list. If the call was '
            . 'merely deleted without the path being built, the handler now fails silently instead '
            . 'of loudly, which is worse: say so in the change.');

        $this->assertFalse(
            (new ReflectionClass(CinetPayController::class))->hasMethod('getPayStatus'),
            'PIN: `getPayStatus` is now DEFINED, so the notify handler no longer raises '
            . '`BadMethodCallException` at `:257`. That is the first half of `P4-F053` closing. '
            . 'Invert this case and check the second half too: the capture write at `:271` is '
            . 'commented out, so a reachable, non-throwing handler still reconciles nothing.'
        );
    }

    #[Test]
    public function test_pin_the_capture_write_is_still_commented_out(): void
    {
        $raw = (string) file_get_contents(app_path(self::FILE));

        /*
         * READ FROM THE RAW FILE, NOT THE STRIPPED ONE, and that is the whole trick of this case:
         * the thing being asserted IS a comment, so stripping comments would make it unfindable and
         * this pin would read as "already fixed". The inverse of the usual rule, for the same
         * reason — a census must read the document its subject actually lives in.
         */
        $this->assertMatchesRegularExpression(
            '/\/\*\s*\$order->update\(\);\s*\*\//',
            $raw,
            'PIN: the commented-out `$order->update();` is gone from `CinetPayController`. If a real '
            . 'capture write replaced it, INVERT this case to assert the write happens exactly once '
            . 'per provider-confirmed transaction. If the comment was merely tidied away, the '
            . 'finding is unchanged and this pin should name the new line instead.'
        );
    }

    #[Test]
    public function test_pin_credentials_are_still_read_from_env_in_this_controller(): void
    {
        preg_match_all('/env\(\s*["\']([A-Z_]+)["\']/', $this->code(), $m);

        $names = array_values(array_unique($m[1]));
        sort($names);

        /*
         * TWO NAMES, NOT ONE — AND THE CENSUS FOUND THE SECOND, NOT THE FINDING. `P4-F053` records
         * `env("APIKEY")` and stops there. Enumerating the SET rather than grepping for the one
         * spelling somebody had already noticed turned up `env("SITE_ID")` beside it: a CinetPay
         * site identifier, read the same broken way, at the same two sites. CLAUDE.md's rule about
         * censusing the safe set rather than the dangerous spellings, earning its keep on a finding
         * nobody expected to widen.
         */
        $this->assertSame(['APIKEY', 'SITE_ID'], $names,
            'PIN: the `env()` credential reads in `CinetPayController` have changed. There were '
            . 'THREE sites across two names — `env("APIKEY")` twice and `env("SITE_ID")` once — '
            . 'and with config '
            . 'caching both are null in production. If they now come from a setting bag, INVERT '
            . 'this case to assert `env(` appears nowhere in the file. If a NEW name appeared, '
            . 'another credential has been added the same broken way.');
    }

    // =============================================================================================
    //  THE BOUND — why this is low severity, asserted rather than asserted-in-prose
    // =============================================================================================

    #[Test]
    public function test_the_plan_arm_is_still_gated_to_a_currency_the_platform_does_not_ship(): void
    {
        $code = $this->code();

        $this->assertStringContainsString('XOF', $code,
            'PIN: the CinetPay plan arm no longer mentions `XOF`. The currency gate at `:73-77` is '
            . 'what bounds `P4-F053` to "a path that cannot currently be taken": if it is gone, a '
            . 'plan capture CAN now exist at the shipped configuration and the unreconciled notify '
            . 'path stops being theoretical. Re-assess the severity before changing this case.');

        $defaults = (string) file_get_contents(app_path('Models/Utility.php'));

        $this->assertStringContainsString("'CURRENCY_NAME' => 'USD'", $defaults,
            'the shipped default platform currency is no longer `USD`. If it is now `XOF`, the '
            . 'CinetPay plan arm is reachable out of the box and `P4-F053` is no longer bounded by '
            . 'configuration — which is the one measurement its severity rests on.');
    }
}
