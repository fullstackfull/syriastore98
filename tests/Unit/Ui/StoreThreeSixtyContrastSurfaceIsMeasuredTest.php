<?php

namespace Tests\Unit\Ui;

use Tests\TestCase;

/**
 * `ADM-002` — THE TWO STORE 360° SCREENS STAY ON THE OPERATOR CONTRAST HARNESS'S SURFACE LIST.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND IT IS NOT A STYLE RULE. `ADM-002`'s only open verification residual was that
 * the four-combination contrast harness **had never been run** against its two screens. It has now
 * been run — `/platform/stores` and `/platform/stores/1`, light-en, dark-en, light-ar, dark-ar,
 * 8 of 8 measured, 0 premise failures, 0 contrast findings, eight distinct captures, with
 * `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false` per CLAUDE.md.
 *
 * A LIVE HARNESS RUN IS EVIDENCE, NOT A RATCHET: it needs a dev server and a browser, so nothing in
 * CI can re-run it. What CI *can* assert is that the evidence still describes the product — i.e.
 * that the two paths are still on the harness's surface list and still point at the views that were
 * measured. If either entry were dropped, a later run would pass while measuring neither screen,
 * and this row's evidence would quietly become a statement about nothing. That is the vacuity shape
 * this repository keeps paying for, and the cheapest guard against it is this file.
 *
 * THE RUN WAS FALSIFIED BEFORE IT WAS BELIEVED, which is why 0 findings is reported as a fact
 * rather than a hope: a `#b9bcc2`-on-white span injected into `store_360.blade.php` was reported by
 * the same harness, same surface, same combination, at **1.9:1** with an overall FAIL, and the probe
 * was then reverted (`view:clear` either side, per CLAUDE.md's compiled-Blade mtime trap). So the
 * harness really walks these screens' text; it is not answering 0 because it sees nothing.
 *
 * Comments are stripped before the search: CLAUDE.md records eight occasions on which a census was
 * satisfied by prose *about* the thing it measures, and this file's own docblock names both paths.
 * `StripsSourceComments` is deliberately NOT used — it is the PHP tokenizer, and the harness is a
 * `.cjs` file, so the comment syntaxes are stripped the way `ProductActionOverlayTest` strips CSS.
 */
class StoreThreeSixtyContrastSurfaceIsMeasuredTest extends TestCase
{
    private const HARNESS = 'tests/Support/bin/measure-superadmin-premium-live.cjs';

    /** Both screens are still declared, each beside the view that was measured. */
    public function test_the_operator_contrast_harness_still_names_both_store_360_screens(): void
    {
        $source = $this->harnessWithoutComments();

        foreach ([
            "['/platform/stores', 'resources/views/superadmin/store_360_index.blade.php']",
            "['/platform/stores/1', 'resources/views/superadmin/store_360.blade.php']",
        ] as $entry) {
            $this->assertStringContainsString(
                $entry,
                $source,
                'the operator contrast harness no longer measures this ADM-002 screen, so a clean run '
                . 'would say nothing about it'
            );
        }
    }

    /** The views the harness names are the views that exist, so the pairing is not aspirational. */
    public function test_the_named_views_exist(): void
    {
        foreach ([
            'resources/views/superadmin/store_360_index.blade.php',
            'resources/views/superadmin/store_360.blade.php',
        ] as $view) {
            $this->assertFileExists(base_path($view));
        }
    }

    /**
     * THE FOUR COMBINATIONS ARE THE HARNESS'S DEFAULT, so a run with no `--combos` measures all
     * four. `ADM-002`'s residual named the four-combination capture specifically; if the default
     * narrowed, a future reader following the row's own *Next action* would capture fewer.
     */
    public function test_the_four_combinations_are_still_the_default(): void
    {
        $source = $this->harnessWithoutComments();

        $this->assertStringContainsString(
            "arg('combos', 'light-en,dark-en,light-ar,dark-ar')",
            $source,
            'the harness no longer defaults to the four combinations ADM-002 was verified in'
        );
    }

    private function harnessWithoutComments(): string
    {
        $path = base_path(self::HARNESS);

        $this->assertFileExists($path, 'the operator contrast harness has moved or been removed');

        // A `.cjs` file, so the PHP tokenizer is the wrong tool: strip `/* */` and `//` the way
        // `ProductActionOverlayTest` strips CSS and Blade comments.
        $source = (string) file_get_contents($path);
        $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);

        return (string) preg_replace('#^\s*//.*$#m', '', $source);
    }
}
