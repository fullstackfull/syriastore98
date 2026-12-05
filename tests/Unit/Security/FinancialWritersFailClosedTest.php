<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * `P2.5-E-07` / D-42.7 — THE RATCHET OVER THE COUNTED SET. The census is a script; this is the
 * part of it that is a pass/fail.
 * =================================================================================================
 *
 * D-42.7 approved "a narrow financial safety guard: fail closed on the identified financial write
 * paths when no explicit merchant selection exists", and the row's gap was the word IDENTIFIED:
 * "'At least one surface' was never a counted set."
 *
 * It is counted now — `tests/Support/Security/bin/census-financial-writers-operator-limb.php`, with
 * the reading written up in `docs/development/phase-2.5/PHASE-2.5-E-07-FINANCIAL-WRITER-CENSUS.md`:
 *
 *     getCurrentStore( in app/, comments blanked   765 sites across 133 files
 *     financial WRITE methods among them             4   <- D-42.7's scope, all four guarded
 *     financial writers that never read it           9   <- outside the decision's mechanism
 *
 * WHY THE CENSUS IS A SCRIPT AND THIS IS A TEST. Whether a method in the second set is "a financial
 * write path" at all is a judgement — `OrderController::order_assign` writes `DeliveryEarning` and
 * takes its tenant from an `OrderPolicy` check, which is right but is not a `getCurrentStore()`
 * question. A test that encoded today's judgement on nine handlers would freeze it. What IS a
 * pass/fail is narrower and is here: the refusal sites that exist must keep existing, and the size
 * of the money surface must not grow without somebody reading the new member.
 *
 * TWO MEASUREMENT TRAPS, both of which produced the WRONG answer before they were fixed, and both
 * recorded because this file depends on neither happening again:
 *
 *   1. `getCurrentStore(` occurs 1147 times in the raw text and **765** with comments blanked —
 *      382 of the mentions are prose. And `ProductController::update` read as a financial write
 *      path because one line of its 83,795-character body names `store_order_financials` IN A
 *      COMMENT. In a census whose output is "which money paths are unguarded", a false positive is
 *      as damaging as a false negative.
 *   2. Taking a method body as far as the next `"\n    }"` truncates it on this controller, whose
 *      methods are hundreds of lines with nested blocks closing at that indentation. All five
 *      money handlers read as UNGUARDED when every one has a guard at the top.
 */
class FinancialWritersFailClosedTest extends TestCase
{
    private const FINANCE = 'app/Http/Controllers/StoreFinanceController.php';
    private const CENSUS = 'tests/Support/Security/bin/census-financial-writers-operator-limb.php';
    private const REPORT = 'docs/development/phase-2.5/PHASE-2.5-E-07-FINANCIAL-WRITER-CENSUS.md';

    /**
     * EVERY HANDLER THE CENSUS PUT IN SET A, plus the four more that carry the guard anyway. The
     * row recorded four; there are EIGHT refusal sites, so the guard is WIDER than the record.
     */
    private const GUARDED = [
        'updateFinancialPaymentStatus',
        'index',
        'addBalance',
        'deductBalance',
        'requestWithdrawal',
        'approveWithdrawal',
        'rejectWithdrawal',
        'payWithdrawal',
    ];

    private function financeSource(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::FINANCE;
        $this->assertFileExists($path, self::FINANCE . ' is gone');

        return (string) file_get_contents($path);
    }

    /** A method's real body, by counting braces. See trap 2 in the class docblock. */
    private function body(string $source, string $method): string
    {
        $this->assertSame(
            1,
            preg_match('/(?:public|protected|private)\s+(?:static\s+)?function\s+' . $method . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE),
            self::FINANCE . " has no $method() to measure"
        );

        $from = $m[0][1];
        $open = strpos($source, '{', $from);
        $this->assertNotFalse($open, "$method() has no body");

        $depth = 0;
        for ($i = $open, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $from, $i - $from + 1);
                }
            }
        }

        $this->fail("$method()'s body is unbalanced");
    }

    public function test_every_money_handler_that_carries_the_operator_guard_still_carries_it(): void
    {
        $source = $this->financeSource();

        foreach (self::GUARDED as $method) {
            $this->assertStringContainsString(
                'operatorHasChosenNoStore()',
                $this->body($source, $method),
                self::FINANCE . "::$method() no longer asks whether the operator has chosen a "
                . 'store. D-42.7 approved failing CLOSED on a financial write when no explicit '
                . "merchant selection exists; without this, an operator who has chosen nothing is\n"
                . 'served the literal store 1 — which is a real merchant, with real money.'
            );
        }
    }

    /**
     * AND THE REFUSAL IS A REFUSAL, not a silent fallthrough. The guard must RETURN; an `if` whose
     * body logs and carries on is the shape that reads as a guard and is not one.
     */
    public function test_the_guard_returns_rather_than_merely_noting(): void
    {
        $source = $this->financeSource();

        preg_match_all(
            '/if \(\$this->operatorHasChosenNoStore\(\)\) \{\s*return \$this->refuseUnchosenOperatorStore\(/',
            $source,
            $returns
        );
        preg_match_all('/\$this->operatorHasChosenNoStore\(\)/', $source, $asks);

        /* EVERY ASK IS A RETURN. A first draft subtracted one for "the helper's own declaration"
           and failed 8 against 7 -- the declaration is `private function operatorHasChosenNoStore()`
           and carries no `$this->`, so it was never in the count. Measured, not reasoned: the
           arithmetic was wrong and the test said so, which is the right way round. */
        $this->assertSame(
            count($asks[0]),
            count($returns[0]),
            'a `operatorHasChosenNoStore()` call does not immediately RETURN a refusal. An `if` '
            . 'that notes the state and carries on reads exactly like a guard and is not one, and '
            . 'the money write below it still happens against store 1.'
        );

        $this->assertSame(
            count(self::GUARDED),
            count($returns[0]),
            'the number of operator refusal sites in ' . self::FINANCE . ' has moved from '
            . count(self::GUARDED) . '. The traceability row recorded FOUR and there are eight, so '
            . 'the guard is wider than the record — if a handler was added or removed, re-run the '
            . 'census and say which.'
        );
    }

    /**
     * THE CENSUS INSTRUMENT ITSELF, in both directions: it must exist, it must blank comments, and
     * it must count braces. Each of those is one of the two traps that gave the wrong answer, and
     * a census that silently loses one of them reports a clean money surface for the wrong reason.
     */
    public function test_premise_the_census_still_guards_against_both_measurement_traps(): void
    {
        $root = dirname(__DIR__, 3);
        $census = (string) @file_get_contents($root . '/' . self::CENSUS);

        $this->assertNotSame('', $census, self::CENSUS . ' is gone; the counted set has no instrument');

        /* THE CALL, NOT THE FUNCTION. A first draft asserted the string `token_get_all` and a
           mutation that removed the CALL `withoutComments(...)` from the walk SURVIVED it: the
           stripper's own definition still contained the token name. Having the capability is not
           the same as using it, which is the "declared and inert" shape this repository keeps
           recording. */
        $this->assertMatchesRegularExpression(
            '/\$source = withoutComments\(/',
            $census,
            'the census no longer PASSES its source through the comment stripper. 382 of the 1147 '
            . 'raw `getCurrentStore(` mentions are prose, and `ProductController::update` reads as '
            . 'a money path on the strength of one comment.'
        );
        $this->assertStringContainsString(
            'token_get_all',
            $census,
            'the stripper is no longer token-based. A regex stripper is defeated by a `//` inside '
            . 'a string literal and by a `*` inside a regex literal, and this tree has both.'
        );
        $this->assertStringContainsString(
            "=== '{'",
            str_replace('$source[$j] ', '', $census),
            'the census no longer counts braces to find a method body. Taking the body as far as '
            . 'the next "\\n    }" truncates every long handler in StoreFinanceController and '
            . 'reports a guard at the top of the method as absent.'
        );

        $this->assertFileExists(
            $root . '/' . self::REPORT,
            'the census report is gone. The script prints numbers; the report is what says which '
            . 'of them is a verdict and which is a judgement nobody has taken.'
        );
    }
}
