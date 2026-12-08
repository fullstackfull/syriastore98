<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * A DESIGN-SYSTEM CLASS THAT DOES NOT EXIST, USED EIGHT TIMES, AND MEASURED AT 1.1:1 IN DARK MODE.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-11-30, by the four-combination merchant-admin sweep:
 *
 *     /finance/unreconciled-captures   dark
 *     TEXT  1.1:1 (needs 4.5)  rgb(41,50,64) on rgb(41,42,51)  p.ss-text-muted
 *           "These payments were collected but no ord…"
 *
 * 1.1:1 is not "low contrast", it is INVISIBLE -- the same family as the option names that
 * rendered white-on-white at 1.00:1, which CLAUDE.md records as the reason every UI change must be
 * contrast-checked in dark mode.
 *
 * THE CAUSE IS A NAME, NOT A COLOUR. The design system's muted-foreground class is `.ss-muted`
 * (`store-syria-ds.css`, one line) and its token is `--ss-fg-muted`. `.ss-text-muted` and
 * `--ss-text-muted` DO NOT EXIST -- measured, zero occurrences in the stylesheet -- so the eight
 * sites that spelled it that way styled nothing at all and the text took whatever the cascade gave
 * it. In light mode that is merely "a secondary line at full weight"; in dark mode on this surface
 * it is dark navy on near-black.
 *
 * SOMEBODY HAD ALREADY FOUND THE JS HALF AND FIXED ONLY THAT. `public/js/store-syria-ds.js` builds
 * the notification digest and carries this comment beside `detail.className = 'ss-muted'`:
 *
 *     "`.ss-muted` is the design system's own muted-foreground class; there is no
 *      `.ss-text-muted` in store-syria-ds.css and a class that does not exist renders at full
 *      weight, which is how a 'secondary' line ends up competing with the title it sits beside."
 *
 * The eight Blade sites were never touched, and the consequence in dark mode is worse than the
 * comment's "full weight". That is the argument for this file: the knowledge existed in a comment
 * and nothing asserted it, so the same mistake stayed live in three views.
 *
 * BOTH DIRECTIONS ARE ASSERTED. A census that only forbids the wrong name passes just as happily
 * if the RIGHT name stops existing too, which would make every repair inert -- the
 * "declared and inert" shape this repository has recorded more than once. So the premises below
 * assert that `.ss-muted` and `--ss-fg-muted` ARE in the stylesheet, and that the misspelling is
 * NOT, before anything else is checked.
 */
class MutedTextClassExistsTest extends TestCase
{
    use StripsSourceComments;

    private const SHEET = 'public/css/store-syria-ds.css';

    /**
     * The views that carried the undefined name, with the MEASURED number of sites in each: how
     * many `ss-muted` classes and how many `--ss-fg-muted` tokens.
     *
     * THE COUNTS ARE THE ASSERTION, not a decoration. A first draft of this file asked only
     * whether each repaired view still named SOME muted design-system name, and a mutation that
     * stripped the class from one of `unreconciled-captures.blade.php`'s TWO sites SURVIVED --
     * the other site satisfied it. That is precisely the failure CLAUDE.md records: "a mutation
     * dropping one component's 44px target survived because another component had the same rule."
     * Counting makes a single lost site a failure.
     *
     * @var array<string, array{class: int, token: int}>
     */
    private const REPAIRED = [
        /* 5 -> 13 on 2026-12-06 (`GAP-965`): the first-party branch added the money figure and its
           currency hint, the derived-balance sentence, and five per-movement cause lines -- all
           muted secondary text beside a figure or a badge, which is what this class is for. */
        'resources/views/customer/loyalty-history.blade.php' => ['class' => 13, 'token' => 0],
        'resources/views/finance/unreconciled-captures.blade.php' => ['class' => 2, 'token' => 0],
        'resources/views/order/partials/packing-slip.blade.php' => ['class' => 1, 'token' => 1],
    ];

    private function sheet(): string
    {
        return $this->sourceWithoutComments(self::SHEET);
    }

    public function test_premise_the_design_system_really_does_define_the_muted_class_and_token(): void
    {
        $css = $this->sheet();

        $this->assertMatchesRegularExpression(
            '/\.ss-muted\s*\{[^}]*color\s*:/',
            $css,
            'the design system no longer defines `.ss-muted`, so every repair that points at it is '
            . 'inert and this file is asserting nothing'
        );
        $this->assertStringContainsString(
            '--ss-fg-muted:',
            $css,
            'the muted-foreground TOKEN is gone, so `.ss-muted` resolves to nothing'
        );
    }

    public function test_premise_the_misspelling_is_genuinely_not_a_design_system_name(): void
    {
        $css = $this->sheet();

        $this->assertStringNotContainsString(
            '.ss-text-muted',
            $css,
            'if the stylesheet has started defining `.ss-text-muted`, this whole file is the wrong '
            . 'repair and the eight view sites were right'
        );
        $this->assertStringNotContainsString(
            '--ss-text-muted',
            $css,
            'likewise for the token'
        );
    }

    /**
     * THE CENSUS, over the whole view tree rather than only the three repaired files, because the
     * next person to want a muted line will reach for the same wrong name.
     */
    public function test_no_merchant_view_uses_the_class_that_does_not_exist(): void
    {
        $offenders = [];

        $root = dirname(__DIR__, 3);

        foreach ($this->viewFiles() as $relative) {
            /*
             * RAW FIRST, THEN STRIP. Two reasons, and the second is a measured one.
             *
             * A file whose raw text does not contain the needle cannot contain it after comments
             * are removed, so the strip is only needed for candidates -- and the shared stripper
             * asserts that stripping did not remove the WHOLE file, which legitimately fires on a
             * view that is entirely a `{{-- --}}` comment. Running it over all 300+ views failed
             * on exactly that, which would have read as "a view uses the bad class".
             */
            if (! str_contains((string) file_get_contents($root . '/' . $relative), 'ss-text-muted')) {
                continue;
            }
            if (preg_match('/\bss-text-muted\b/', $this->sourceWithoutComments($relative))) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "`ss-text-muted` is not a design-system name -- `.ss-muted` is, and `--ss-fg-muted` is "
            . "the token. A class that does not exist styles nothing, and on\n"
            . "/finance/unreconciled-captures in dark mode that measured 1.1:1. Files:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * The premise of the census above: it really did read the three files the defect was in. A
     * census whose file list silently went empty reports zero offenders and reads as a pass, which
     * is the silent-guard shape this repository has filed as a green release gate once already.
     */
    public function test_premise_the_census_reads_the_files_the_defect_was_in(): void
    {
        $seen = $this->viewFiles();

        foreach (array_keys(self::REPAIRED) as $file) {
            $this->assertContains(
                $file,
                $seen,
                $file . ' is not in the census list, so the census cannot have checked it'
            );
        }
        $this->assertGreaterThan(
            200,
            count($seen),
            'the view census found implausibly few files; it is not reading the view tree'
        );
    }

    /** Every repaired view now names the class that exists. */
    public function test_each_repaired_view_names_the_class_that_exists(): void
    {
        foreach (self::REPAIRED as $file => $expected) {
            $source = $this->sourceWithoutComments($file);

            $this->assertSame(
                $expected['class'],
                preg_match_all('/\bss-muted\b/', $source),
                $file . ": the number of `.ss-muted` sites has moved. Every one of them was an "
                . '`ss-text-muted` that styled nothing; if a site is genuinely no longer muted, '
                . 'change the count here and say why.'
            );
            $this->assertSame(
                $expected['token'],
                preg_match_all('/--ss-fg-muted\b/', $source),
                $file . ': the number of `--ss-fg-muted` token reads has moved'
            );
        }
    }

    /** @return list<string> every Blade file under resources/views, repository-relative */
    private function viewFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $base = $root . '/resources/views';
        $out = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $out[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }
        sort($out);

        return $out;
    }
}
