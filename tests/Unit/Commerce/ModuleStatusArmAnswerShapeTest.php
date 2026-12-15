<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `F81` / `#137` — A MODULE ARM IN `Order::order_status_change()` MAY ONLY ANSWER FOR A STATUS IT
 * ACTUALLY HANDLED.
 * =================================================================================================
 *
 * `F81` closed the unknown-order-status defect with a default arm at the bottom of
 * `Order::order_status_change()` that answers `{status: 'error', message: 'That order status is not
 * recognised.'}`. Its closure note relies on that being a SINGLE POINT OF ENFORCEMENT — "a return
 * rather than three guards, because nothing is written on this path".
 *
 * IT WAS UNREACHABLE ON ANY STORE WITH PARTIALPAYMENTS ENABLED. Two module arms sit above it, and
 * each used to `return` whatever the vendored module handed back:
 *
 *     if (module_is_active('PartialPayments')) { $return = …::ManageOrderStatus($date); return $return; }
 *     if ($order_status == 'pre_order' && module_is_active('PreOrder')) { … return $return; }
 *
 * Both vendored methods `return $return` ONLY inside their own status `if`, with no `else` and no
 * trailing return — so each is `null` for every status it does not recognise (and also when no user
 * is signed in). The first arm is NOT gated on the status word, so it swallowed every unmatched
 * status and returned `null`, and both callers dereference the answer bare:
 * `OrderController::order_status_change()` tests `$responce['status'] == 'success'` and
 * `Api\ApiController::order_status_change()` tests `$date['status'] == 'success'`. An HTTP 500,
 * which is the exact defect `F81` was written to close.
 *
 * IT ALSO SHADOWED A PAID MODULE. With both modules active, `pre_order` could never reach the arm
 * below, so the Pre Order status was dead — against standing principle 2, "preserve existing WorkDo
 * functionality".
 *
 * WHY THE SUITE COULD NOT SEE IT, and why this file is a SOURCE census rather than a request.
 * `OrderStatusUnknownValueTest` is `F81`'s ratchet and inserts no `add_on_managers` row, so
 * `module_is_active()` is false in it and neither arm is ever entered — the structural blindness
 * CLAUDE.md describes at length. Inserting the row does not fix that either: `Module::find()` is
 * `Cache::rememberForever` and `allModules()` runs in `setUp`, so a row written afterwards changes
 * nothing anything reads, and `module_is_active()` resolves its principal from `Auth::check()`
 * first. A census over the vendored source and the host guard cannot be fooled by any of that.
 *
 * BOTH HALVES ARE ASSERTED, because either alone passes for the wrong reason: the premise (the
 * module really can answer `null`) and the repair (the host really asks before returning). If a
 * module release adds a trailing `return`, the premise case says so and this guard becomes
 * belt-and-braces rather than load-bearing — which is a thing to know, not a failure to hide.
 */
class ModuleStatusArmAnswerShapeTest extends TestCase
{
    use ScansPhpMethods;

    /** The vendored methods the two arms call, and the status each one does handle. */
    private const MODULE_ANSWERERS = [
        'packages/workdo/PartialPayments/src/app/Http/Controllers/PartialPaymentsController.php'
            => ['ManageOrderStatus', 'partial_paid'],
        'packages/workdo/PreOrder/src/app/Models/PreOrder.php'
            => ['ManageOrderStatus', 'pre_order'],
    ];

    private const HOST = 'app/Models/Order.php';

    /**
     * THE PREMISE: each vendored answerer returns `null` for a status it does not handle.
     *
     * Asserted as "the only `return` carrying a value is inside the status comparison, and the
     * method body does not end with one" — read off the brace-matched body, so a method that grows
     * a trailing return is detected rather than assumed.
     */
    #[Test]
    public function test_premise_each_module_answerer_falls_off_the_end_for_a_status_it_does_not_handle(): void
    {
        foreach (self::MODULE_ANSWERERS as $file => [$method, $status]) {
            $body = $this->bodyOf($file, $method);

            $this->assertStringContainsString("'" . $status . "'", $body, sprintf(
                '%s::%s() no longer mentions `%s`, so this census is reading the wrong method.',
                $file, $method, $status
            ));

            /*
             * `(?<!\$)` IS LOAD-BEARING. `\breturn\b` alone matches the `return` inside
             * `$return['status']`, because `$` is not a word character -- so this counted 3
             * statements in a method that has 1, and the premise case failed against correct
             * vendored source. Caught on the first run; recorded because the same regex would
             * misread any `$return`-named variable.
             */
            $returns = preg_match_all('/(?<!\$)\breturn\b/', $body);

            $this->assertSame(1, $returns, sprintf(
                '%s::%s() has %d return statements where 1 is expected. The premise of the host '
                . 'guard is that this method answers NOTHING for an unhandled status; if it now '
                . 'returns something, re-read `Order::order_status_change()` -- the guard is still '
                . 'correct but is no longer the only thing standing between an unknown status and '
                . 'an HTTP 500, and the comment there should say so.',
                $file, $method, $returns
            ));

            $this->assertStringNotContainsString('return null', $body,
                $file . '::' . $method . '() now returns null explicitly, which is fine but means '
                . 'the premise above should be restated as an explicit null rather than a fall-off.');

            /*
             * AND THE BODY DOES NOT END WITH THAT RETURN. A method whose last statement is the
             * return cannot fall off the end, and the single-return count above would not notice.
             */
            $tail = trim(substr(rtrim(rtrim($body), '}'), -40));

            $this->assertStringNotContainsString('return', $tail, sprintf(
                '%s::%s() ends with a return, so it can no longer answer null by falling off the '
                . 'end. The premise of the host guard has changed.',
                $file, $method
            ));
        }
    }

    /**
     * THE REPAIR: the host asks whether the module answered before returning its answer.
     *
     * Keyed on the SHAPE of the answer rather than on the status word, deliberately. Keying the
     * host on `'partial_paid'` would put the module's vocabulary in two places and drift the day
     * the module adds a word; asking whether an answer came back cannot drift, and a module that
     * starts handling a second status keeps working with no edit here.
     */
    #[Test]
    public function test_each_module_arm_returns_only_when_the_module_answered(): void
    {
        $body = $this->bodyOf(self::HOST, 'order_status_change');

        $guard = 'if (is_array($return) && isset($return[\'status\'])) {';

        $this->assertSame(2, substr_count($body, $guard), sprintf(
            'expected both module arms in `%s::order_status_change()` to be guarded by `%s`, '
            . 'found %d. An unguarded arm returns the module\'s null for every status it does not '
            . 'handle, which both callers dereference bare -- an HTTP 500, and `F81`\'s default '
            . 'arm below is then unreachable.',
            self::HOST,
            $guard,
            substr_count($body, $guard)
        ));

        /*
         * AND NO ARM RETURNS THE MODULE'S ANSWER WITHOUT ASKING. The count above would still pass
         * if somebody added a THIRD module arm with no guard, which is the regression most likely
         * to happen: this looks for the unguarded shape directly.
         */
        $unguarded = preg_match_all(
            '/ManageOrderStatus\(\$date\);\s*return \$return;/',
            $body
        );

        $this->assertSame(0, $unguarded, sprintf(
            '%d module arm(s) return `$return` directly after calling `ManageOrderStatus()`. '
            . 'Every vendored answerer falls off the end for a status it does not handle, so that '
            . 'returns null.',
            $unguarded
        ));
    }

    /**
     * `F81`'s DEFAULT ARM IS STILL BELOW BOTH MODULE ARMS AND STILL REACHABLE.
     *
     * The whole defect was an arm above it swallowing the status. Asserting the arm EXISTS is not
     * enough -- `F81`'s own ratchet already does that and was green throughout -- so this asserts
     * its POSITION relative to the two module calls, which is what made it unreachable.
     */
    #[Test]
    public function test_the_unknown_status_answer_is_the_last_word(): void
    {
        $body = $this->bodyOf(self::HOST, 'order_status_change');

        $lastModuleCall = strrpos($body, 'ManageOrderStatus(');

        $this->assertIsInt($lastModuleCall,
            '`order_status_change()` no longer calls a module answerer at all, so this census is '
            . 'reading the wrong method or the arms have been removed.');

        $default = strpos($body, 'That order status is not recognised.');

        $this->assertIsInt($default,
            '`F81`\'s default arm is gone from `order_status_change()`. An unknown status now '
            . 'falls out of the method, and both callers dereference the answer bare.');

        $this->assertGreaterThan($lastModuleCall, $default,
            '`F81`\'s default arm now sits ABOVE a module arm, so the module can never answer for '
            . 'the status it owns. That is the Pre Order shadowing defect with the operands '
            . 'swapped.');
    }

    /** One named method's brace-matched body. */
    private function bodyOf(string $file, string $method): string
    {
        $matching = array_values(array_filter(
            $this->methodsIn($file),
            fn (array $entry): bool => $entry['name'] === $method
        ));

        $this->assertCount(1, $matching, sprintf(
            '%s::%s() -- expected exactly one method of that name, found %d.',
            $file, $method, count($matching)
        ));

        return $matching[0]['body'];
    }
}
