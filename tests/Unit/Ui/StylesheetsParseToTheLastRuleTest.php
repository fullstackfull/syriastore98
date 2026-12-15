<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EVERY FIRST-PARTY STYLESHEET MUST PARSE TO ITS LAST RULE — THE ONE THING NOTHING CHECKED.
 * =================================================================================================
 *
 * THE MEASURED FAILURE THIS EXISTS FOR, found 2026-12-06 by replacing arithmetic with a browser.
 * A merge resolution (`9f349554b`) left a bare `=======` conflict marker in
 * `public/css/store-syria-ds.css`, on the line after `.ss-maintenance-notice__body {`, and dropped
 * that rule's single declaration. **In CSS an unclosed block swallows everything after it**, so the
 * whole tail of the file stopped applying: **16 top-level rules, measured**, including SUPPORT-002's
 * own announcement styling (`white-space: pre-line`, i.e. the feature that commit was adding) and
 * the POS stepper's contrast repair.
 *
 * **NOTHING REPORTED IT, AND THE REASON IS THE POINT OF THIS FILE.** Dozens of tests read
 * `store-syria-ds.css`, and every one of them was green, because **a text search finds a rule
 * whether or not it parses**. That is "declared somewhere is not declared in a way that applies"
 * at its largest possible scale: not one selector that loses a cascade, but a whole file tail that
 * the browser never sees. `document.styleSheets` in a real browser confirmed the rules were absent
 * from the rule set while `grep` found them four times in the served bytes.
 *
 * It surfaced only because a figure was re-measured instead of quoted. The POS slice had computed
 * the stepper's contrast from the resolved declarations and published 16.88:1 light / 11.81:1 dark;
 * the browser read **1.47:1** in dark. **The arithmetic was exactly right** — once the marker was
 * removed the browser reproduced 16.88 and 11.81 to the digit — and what was wrong was that the
 * rule never reached the page. A computed figure and a measured one disagreeing is therefore not
 * evidence that the computation was careless; here it was the only evidence that the PRODUCT was
 * broken.
 *
 * WHAT IS ASSERTED, and why each limb is separate:
 *
 *   * no VCS conflict marker survives in a shipped stylesheet — checked after comments are
 *     stripped, because this file's own banners are rows of `=` inside `/* *\/` and a naive
 *     line match would be satisfied, or broken, by prose about the thing it measures;
 *   * braces balance at end of file, so no rule is stranded inside an unclosed block;
 *   * depth never goes NEGATIVE, which is a different defect — a stray `}` ends a block early and
 *     the rules after it apply at the wrong nesting, rather than not at all.
 *
 * The parser is exercised on fixtures in both directions, so a green run cannot mean the parser
 * stopped looking.
 */
final class StylesheetsParseToTheLastRuleTest extends TestCase
{
    /** @return list<string> */
    private function stylesheets(): array
    {
        $found = glob(dirname(__DIR__, 3) . '/public/css/*.css');
        sort($found);

        return $found ?: [];
    }

    /** Comments stripped: a banner of `=` signs inside one is not a conflict marker. */
    private function withoutComments(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /** @return array{markers: list<int>, balance: int, negativeAt: int|null} */
    private function parse(string $css): array
    {
        $bare = $this->withoutComments($css);

        $markers = [];
        foreach (explode("\n", $bare) as $i => $line) {
            if (preg_match('/^\s*(<{7}|={7}|>{7})/', $line) === 1) {
                $markers[] = $i + 1;
            }
        }

        $depth = 0;
        $negativeAt = null;
        $line = 1;

        foreach (str_split($bare) as $ch) {
            if ($ch === "\n") {
                $line++;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;

                if ($depth < 0 && $negativeAt === null) {
                    $negativeAt = $line;
                }
            }
        }

        return ['markers' => $markers, 'balance' => $depth, 'negativeAt' => $negativeAt];
    }

    #[Test]
    public function test_premise_the_parser_catches_both_shapes_and_passes_valid_css(): void
    {
        /* A GREEN RUN BELOW MUST NOT BE REACHABLE BY A PARSER THAT STOPPED LOOKING, so both
           failures are reproduced on fixtures and one valid control is parsed clean. The first
           fixture is the real defect, reduced: an opening brace, a conflict marker, and a rule
           after it that the browser would never see. */
        $broken = ".a {\n=======\n/* banner */\n.b { color: red; }\n";
        $parsed = $this->parse($broken);
        $this->assertSame([2], $parsed['markers'], 'the parser missed a bare conflict marker');
        $this->assertSame(1, $parsed['balance'], 'the parser missed an unclosed block');

        $stray = ".a { color: red; }\n}\n.b { color: blue; }\n";
        $this->assertSame(2, $this->parse($stray)['negativeAt'],
            'the parser missed a stray closing brace, which ends a block early rather than not at all');

        /* And a banner of `=` signs inside a comment is NOT a marker -- the shape this very file
           is full of, and the census-reads-comments trap in its CSS syntax. */
        $banner = "/* =======================================\n   A HEADING\n   ==== */\n.a { color: red; }\n";
        $clean = $this->parse($banner);
        $this->assertSame([], $clean['markers'],
            'a row of = signs inside a comment was read as a conflict marker, so this test would '
            . 'refuse the repository\'s own documentation style');
        $this->assertSame(0, $clean['balance']);
        $this->assertNull($clean['negativeAt']);
    }

    #[Test]
    public function test_premise_the_census_reads_a_real_population(): void
    {
        $sheets = $this->stylesheets();

        $this->assertGreaterThanOrEqual(10, count($sheets),
            'fewer than the 14 first-party stylesheets measured on 2026-12-06 were found, so the '
            . 'assertions below are close to vacuous');

        $names = array_map('basename', $sheets);

        $this->assertContains('store-syria-ds.css', $names,
            'the design system stylesheet is not in the population, which is the one file this '
            . 'test was written for');

        foreach ($sheets as $sheet) {
            $this->assertGreaterThan(0, (int) filesize($sheet), basename($sheet) . ' is empty');
        }
    }

    #[Test]
    public function test_no_stylesheet_carries_a_vcs_conflict_marker(): void
    {
        $offenders = [];

        foreach ($this->stylesheets() as $sheet) {
            $markers = $this->parse((string) file_get_contents($sheet))['markers'];

            if ($markers !== []) {
                $offenders[basename($sheet)] = $markers;
            }
        }

        $this->assertSame([], $offenders, sprintf(
            "a shipped stylesheet carries a version-control conflict marker: %s.\n\n"
            . 'This is not cosmetic. A marker left beside an opening brace leaves the block '
            . 'unclosed, and in CSS that swallows every rule after it -- 16 of them, the last time '
            . 'it happened, including the feature the merge was adding. Resolve it against both '
            . "merge parents (`git show <merge>^1:<file>` and `^2:`) rather than deleting the "
            . 'line, because the resolution that leaves a marker usually drops a declaration too.',
            json_encode($offenders),
        ));
    }

    #[Test]
    public function test_every_stylesheet_parses_to_its_last_rule(): void
    {
        $unbalanced = [];
        $early = [];

        foreach ($this->stylesheets() as $sheet) {
            $parsed = $this->parse((string) file_get_contents($sheet));

            if ($parsed['balance'] !== 0) {
                $unbalanced[basename($sheet)] = $parsed['balance'];
            }

            if ($parsed['negativeAt'] !== null) {
                $early[basename($sheet)] = $parsed['negativeAt'];
            }
        }

        $this->assertSame([], $unbalanced, sprintf(
            "a stylesheet's braces do not balance, so some of its rules are stranded inside an "
            . "unclosed block and the browser never applies them: %s (the figure is the depth at "
            . "end of file).\n\n"
            . 'Every test that reads this file as TEXT will stay green while this is true, which '
            . 'is how the last instance survived: a text search finds a rule whether or not it '
            . 'parses. Find the unclosed brace by walking the file, not by reading the diff.',
            json_encode($unbalanced),
        ));

        $this->assertSame([], $early, sprintf(
            'a stylesheet closes a block it did not open, at %s. A stray `}` ends the current rule '
            . 'EARLY, so the declarations after it are applied at the wrong nesting rather than '
            . 'not at all -- a different defect from an unclosed block, and a quieter one.',
            json_encode($early),
        ));
    }
}
