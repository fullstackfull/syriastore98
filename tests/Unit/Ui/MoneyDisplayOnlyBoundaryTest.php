<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P2.5-E-03` / D-42.3 — THE CLOSURE RECORD FOR "DISPLAY ONLY", MEASURED RATHER THAN ASSERTED.
 * =================================================================================================
 *
 * The owner's decision, verbatim from `PHASE-2.5-DECISION-REGISTER.md` D-42.3:
 *
 *     money display accuracy — APPROVED for display only. Explicitly not stored amounts,
 *     calculations, wallet balances, settlement, payments or conversion rates. Faithful
 *     representation, not silent rounding.
 *
 * The traceability row's gap was two things, and only the first had been done: "I did not run the
 * money tests, and no single document states the full D-42.3 before/after set with its 'display
 * only' boundary re-verified at closure."
 *
 * THIS FILE IS THE SECOND HALF, AND IT FOLLOWS D-42.4's PATTERN rather than inventing one. D-42.4
 * is the one sibling decision closed by measurement — "The condition is met, and it is measured
 * rather than asserted. The entire change to `CurrencyController.php` across this branch is:"
 * followed by the diff. A diff cannot be a ratchet, so the same claim is made here as a property
 * that holds now and keeps holding: the money-display mechanism is INCAPABLE of reaching a stored
 * or computed amount, and the one behaviour change the ledger names is the only one there is.
 *
 * WHY A PROPERTY AND NOT A GIT CENSUS. Attributing commits to a decision id is guesswork once a
 * branch has been merged forward a dozen times, and a "the diff was clean on 2026-11-06" assertion
 * decays the moment anyone edits the file. CLAUDE.md's rule for a census that hunts for something
 * dangerous is to ENUMERATE THE SAFE SET instead, so each assertion below whitelists what the
 * mechanism may do and lets anything else fail.
 *
 * THE FOUR LIMBS.
 *
 *   1. The mechanism is CSS, and the CSS does three things: tabular figures and two colours.
 *      A rule that cannot change a number cannot round one.
 *   2. No PHP in `app/` names the money classes, so no code path branches on them. The tones
 *      reach the page through Blade markup only.
 *   3. The views that display money persist nothing. A view that writes would be a defect in its
 *      own right; asserting it is what makes "display only" mean something on the screens the
 *      decision was about.
 *   4. The one named behaviour change, IN BOTH DIRECTIONS: `'No. of Orders'` still reads its
 *      threshold as a whole number and the money fields read theirs as money. The ledger records
 *      it as "named rather than folded in"; a test that only checked the money half would pass
 *      just as happily if the order count silently became a float, which is the same class of
 *      silent re-interpretation the correction removed.
 *
 * WHAT THIS FILE DOES NOT CLAIM. It does not re-verify `total_spend()`, `Ordercount()` or the AOV
 * division, all of which predate D-42.3 and compute figures the decision reserves; `CustomerListFilter`'s
 * own docblock states that they are "called exactly as before". Nor does it assert anything about
 * wallet balances, settlement or conversion rates, because the money-display work touched none of
 * them and an assertion over an untouched area would be a claim this workstream cannot evidence.
 */
class MoneyDisplayOnlyBoundaryTest extends TestCase
{
    use StripsSourceComments;

    private const SHEET = 'public/css/store-syria-ds.css';
    private const FILTER = 'app/Support/Customers/CustomerListFilter.php';

    /** The three finance screens `FinanceMoneyFiguresTest` asserts the adoption on. */
    private const MONEY_VIEWS = [
        'resources/views/finance/index.blade.php',
        'resources/views/finance/withdrawals.blade.php',
        'resources/views/finance/unreconciled-captures.blade.php',
    ];

    /**
     * The only declarations a money class may carry. Anything else -- a width, a `content`, a
     * transform -- would be a layout change wearing a money name, and the point of enumerating
     * the safe set is that an unthought-of property fails by default.
     */
    private const ALLOWED_DECLARATIONS = ['font-variant-numeric', 'color'];

    /** @return array<string, string> money selector => its declaration block */
    private function moneyRules(): array
    {
        $css = $this->sourceWithoutComments(self::SHEET);

        preg_match_all('/(\.ss-money[a-z-]*)\s*\{([^}]*)\}/s', $css, $m, PREG_SET_ORDER);

        $out = [];
        foreach ($m as $rule) {
            $out[trim($rule[1])] = trim($rule[2]);
        }

        return $out;
    }

    public function test_the_money_classes_declare_nothing_that_could_change_a_number(): void
    {
        $rules = $this->moneyRules();

        /* MEASURED 2026-12-01: three rules, `.ss-money`, `--credit`, `--debit`. The count is the
           assertion as well as the contents: a fourth money class arriving unexamined is exactly
           what this is here to notice. */
        $this->assertSame(
            ['.ss-money', '.ss-money--credit', '.ss-money--debit'],
            array_keys($rules),
            'the set of money classes in the design system has moved. D-42.3 is approved for '
            . 'DISPLAY ONLY, so a new one needs reading before it is assumed to be presentation.'
        );

        foreach ($rules as $selector => $block) {
            preg_match_all('/([a-z-]+)\s*:/', $block, $props);

            foreach (array_unique($props[1]) as $property) {
                $this->assertContains(
                    $property,
                    self::ALLOWED_DECLARATIONS,
                    "`$selector` declares `$property`, which is not one of "
                    . implode(' / ', self::ALLOWED_DECLARATIONS) . ". D-42.3 permits a faithful "
                    . 'REPRESENTATION of a figure, so a money class may set how digits are drawn '
                    . 'and what colour they are, and nothing else.'
                );
            }
        }

        $this->assertStringContainsString(
            'tabular-nums',
            $rules['.ss-money'],
            '`.ss-money` no longer sets tabular figures, so the decimal points in a column of '
            . 'money stop lining up -- the whole reason the class exists'
        );
    }

    /**
     * NO PHP BRANCHES ON A MONEY CLASS. If no code reads the name, no code path can behave
     * differently because a figure is displayed as credit or debit -- which is the mechanical
     * form of "display only".
     */
    public function test_no_application_code_names_a_money_display_class(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');

            /* RAW FIRST, THEN STRIP: a file whose raw text lacks the needle cannot hold it after
               comments are removed, and the shared stripper refuses a file it would empty. */
            if (! str_contains((string) file_get_contents($file->getPathname()), 'ss-money')) {
                continue;
            }
            if (preg_match('/\bss-money\b/', $this->sourceWithoutComments($relative))) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "a money DISPLAY class is named in application code, so a code path can branch on how\n"
            . "a figure is presented. D-42.3 is approved for display only. Files:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /** The screens the decision was about write nothing. */
    public function test_the_finance_money_views_persist_nothing(): void
    {
        foreach (self::MONEY_VIEWS as $view) {
            $source = $this->sourceWithoutComments($view);

            foreach (['->save(', '->update(', '->delete(', '->increment(', '->decrement(', 'DB::statement'] as $write) {
                $this->assertStringNotContainsString(
                    $write,
                    $source,
                    $view . " contains `$write`. These three screens are where D-42.3's money "
                    . 'display was corrected, and a view that persists is both a defect in its own '
                    . 'right and the one way a display change could reach a stored amount.'
                );
            }
        }
    }

    /**
     * THE ONE NAMED BEHAVIOUR CHANGE, BOTH HALVES. The ledger: "`Total Spend` cast its threshold
     * with `(int)`, so *Total Spend Equal 300.50* silently answered *Equal 300*. A spend is money
     * and its threshold is now read as money. `No. of Orders` keeps `(int)` because an order count
     * genuinely is a whole number. No stored or computed amount changes — only how a typed
     * threshold is read."
     *
     * Cited by METHOD -- `CustomerListFilter::applyNumeric()` -- never by line.
     */
    public function test_the_named_threshold_correction_is_still_exactly_two_sided(): void
    {
        $source = $this->sourceWithoutComments(self::FILTER);

        $this->assertSame(
            1,
            preg_match('/function applyNumeric\(.*?\n    \}/s', $source, $m),
            self::FILTER . ' has no applyNumeric() method, so this assertion measures nothing'
        );
        $body = $m[0];

        $this->assertMatchesRegularExpression(
            "/\\\$threshold\s*=\s*\\\$field\s*===\s*'No\. of Orders'\s*\?\s*\(int\)\s*\\\$value\s*:\s*\(float\)\s*\\\$value/",
            $body,
            "CustomerListFilter::applyNumeric() no longer reads a count as a whole number and\n"
            . "money as money. Both halves matter: with `(int)` on the money fields, \"Equal\n"
            . "300.50\" silently answers \"Equal 300\" -- the defect D-42.3 corrected; with\n"
            . '`(float)` on the order count, a whole-number question acquires decimals it cannot '
            . 'have. A test asserting only the money half would pass through that second change.'
        );

        /* AND THE FIGURES THEMSELVES ARE UNTOUCHED, which is the boundary D-42.3 draws. The class
           says so in its own docblock; this asserts the statement is still there to be read,
           because a boundary nobody restates is a boundary nobody checks. */
        $this->assertStringContainsString(
            'IT DOES NOT CHANGE THE MONEY',
            (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::FILTER),
            self::FILTER . ' no longer states that the money figures are called exactly as before. '
            . 'That sentence is the D-42.3 boundary at the one site that reinterprets a money '
            . 'value, and `total_spend()` / `Ordercount()` are what it is about.'
        );
    }

    /**
     * PREMISE: the two test classes the row's next action named are on disk and were the ones run.
     * This file is the second half of that next action and cites the first rather than copying it.
     */
    public function test_premise_the_two_money_test_classes_this_record_cites_exist(): void
    {
        $root = dirname(__DIR__, 3);

        foreach ([
            'tests/Unit/Ui/FinanceMoneyFigureContrastTest.php',
            'tests/Unit/Ui/FinanceMoneyFiguresTest.php',
        ] as $class) {
            $this->assertFileExists(
                $root . '/' . $class,
                $class . ' is gone. `P2.5-E-03`\'s closure record cites its result (the two '
                . 'classes together: 23 passed, 153 assertions, 2026-12-01), so the citation has '
                . 'to point at something.'
            );
        }

        /* And the adoption census really does read the three finance screens, so "every money
           figure uses the component" is a claim about these views and not an empty set.

           SCOPED TO ITS `VIEWS` LIST, not to the whole file. A first draft searched the file and a
           mutation changing the LIST entry SURVIVED, because a failure MESSAGE further down still
           named `unreconciled-captures` -- prose about the thing satisfying the measurement, which
           CLAUDE.md records eight times and which this file has now hit twice. */
        $adoption = $this->sourceWithoutComments('tests/Unit/Ui/FinanceMoneyFiguresTest.php');

        $this->assertSame(
            1,
            preg_match('/private const VIEWS = \[(.*?)\];/s', $adoption, $m),
            'FinanceMoneyFiguresTest has no VIEWS list, so there is nothing to compare against'
        );

        $this->assertSame(
            self::MONEY_VIEWS,
            array_values(array_map(
                fn (string $line): string => trim($line, " \t'"),
                array_filter(array_map('trim', explode(',', $m[1])))
            )),
            "FinanceMoneyFiguresTest's VIEWS list and this record's MONEY_VIEWS have diverged, so "
            . 'the adoption census and the display-only boundary are about different screens'
        );
    }
}
