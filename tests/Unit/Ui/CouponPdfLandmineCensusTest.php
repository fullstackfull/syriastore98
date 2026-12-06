<?php

namespace Tests\Unit\Ui;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P06-06` — THE jsPDF BLOCK IS GONE FROM BOTH SCREENS, AND THE REASON IT WAS HARMLESS WAS WRONG.
 * =================================================================================================
 *
 * Two screens pushed the jsPDF demo snippet at TOP LEVEL — no button, no handler, no condition — so
 * every view ran the library's constructor, serialised the whole document body and asked for the
 * result in a new window. `PHASE-06-SUPER-ADMIN-UX.md` §17 measured the operator one, reached the
 * right conclusion (it throws and does nothing) and recorded the wrong cause: *"jsPDF is loaded by
 * nothing"*.
 *
 * MEASURED 2026-12-06, AND THE CAUSE IS WRONG IN THE DIRECTION THAT MATTERS. The library is on
 * every admin page: `partision/footerlink.blade.php` loads `public/js/jspdf.umd.min.js` and
 * `layouts/app.blade.php` includes that partial. What actually stopped the block is the UMD build's
 * NAMESPACE — the bundle attaches `jsPDF` to a `window.jspdf` object and creates no bare global —
 * so the only thing between an operator and a PDF window on every page view was the spelling of one
 * identifier, and `window.jsPDF = window.jspdf.jsPDF` is a shim people paste without thinking.
 * "Loaded by nothing" invites someone to add the library; "the global is namespaced" warns them.
 *
 * AND THE OTHER HALF OF THAT NOTE NEEDS CORRECTING TOO: it says a resolved reference *"would pop a
 * PDF in a new window"*. It would not. `fromHTML` was removed in jsPDF 2.x and is absent from the
 * shipped bundle, so a shim would have produced a different thrown error. The block could not work
 * in any configuration reachable from this repository — which is why deleting it is not a behaviour
 * change, and why keeping it was a trap rather than a feature.
 *
 * THE SECOND SITE WAS FOUND BY CENSUSING THE CONSTRUCTOR, NOT BY RE-READING THE NAMED ONE. The
 * identical block sat on `coupon/show.blade.php` — a MERCHANT screen — which §17 never mentions.
 * One site named in a document is never evidence about the population, and this file therefore
 * asserts the population: **no first-party Blade view calls that constructor at all.** Enumerating
 * the safe set (nobody) rather than the dangerous spellings (the two sites someone happened to
 * find) is the discipline `CLAUDE.md` records, and it is what turned a one-screen note into two.
 *
 * EVERY ABSENCE HERE IS MEASURED ON COMMENT-STRIPPED SOURCE. The views now carry a Blade comment
 * explaining what was removed, and the first draft of that comment spelled the constructor — so
 * both files still matched a grep for it, and the "it is gone" check passed for the wrong reason in
 * the one direction it had. The comment was reworded to omit the needle AND this file strips
 * comments, because the cheaper of the two fixes is not to write the needle at all.
 */
final class CouponPdfLandmineCensusTest extends TestCase
{
    private const OPERATOR_VIEW = 'resources/views/plan-coupon/show.blade.php';

    private const MERCHANT_VIEW = 'resources/views/coupon/show.blade.php';

    private const BUNDLE = 'public/js/jspdf.umd.min.js';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function raw(string $rel): string
    {
        $path = $this->root() . '/' . $rel;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Source with `{{-- --}}` comments removed — see the class docblock. */
    private function withoutBladeComments(string $rel): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->raw($rel));
    }

    #[Test]
    public function test_the_library_really_is_loaded_on_every_admin_page(): void
    {
        /* THE PREMISE THAT CORRECTS THE RECORD. If this case is red, "jsPDF is loaded by nothing"
           has become true and the hazard described in the docblock is smaller than stated — but the
           block still should not come back, because of the next two cases. */
        $this->assertFileExists($this->root() . '/' . self::BUNDLE,
            'the shipped jsPDF bundle is gone. §17 of PHASE-06-SUPER-ADMIN-UX.md said the library '
            . 'was loaded by nothing; this file corrected that. If the bundle really has been '
            . 'removed, re-read that section rather than trusting either version.');

        $footer = $this->raw('resources/views/partision/footerlink.blade.php');

        $this->assertStringContainsString("asset('js/jspdf.umd.min.js')", $footer,
            'the footer partial no longer loads the jsPDF bundle, so the correction this file '
            . 'records needs re-measuring');

        $this->assertStringContainsString("@include('partision.footerlink')",
            $this->raw('resources/views/layouts/app.blade.php'),
            'the admin layout no longer includes the footer partial, so the bundle may no longer '
            . 'reach every admin page');
    }

    #[Test]
    public function test_the_bundle_creates_no_bare_global_and_has_no_from_html(): void
    {
        $bundle = $this->raw(self::BUNDLE);

        /* NAMESPACED, not global. The UMD factory ends `t.jsPDF=M`, where `t` is the `window.jspdf`
           object — so `jsPDF` on its own is undefined. This is the real reason the block threw. */
        $this->assertStringContainsString('.jsPDF=', $bundle,
            'the bundle no longer exports jsPDF under a namespace key, so the mechanism recorded '
            . 'here is no longer what it was measured to be');
        $this->assertStringNotContainsString('window.jsPDF=', $bundle,
            'the shipped bundle now sets a bare `window.jsPDF`. That makes the removed block '
            . 'LIVE if it ever returns — it is the exact condition the docblock warns about.');

        /* AND THE METHOD IT CALLED DOES NOT EXIST in 2.x, which is why "it would pop a PDF" was
           wrong even granting a shim. */
        $this->assertStringNotContainsString('fromHTML', $bundle,
            'the shipped bundle now has `fromHTML`, so a shim WOULD make the removed block work '
            . 'and produce a PDF window on every page view. Re-read §17 and this docblock.');
    }

    #[Test]
    public function test_nothing_shims_a_bare_jspdf_global(): void
    {
        /* The shim is one line and extremely common. If it appears, whoever adds it must know that
           two screens used to depend on its absence for safety. */
        $hits = [];

        foreach ($this->firstPartyScriptBearingFiles() as $rel) {
            if (preg_match('/(?:window\s*\.\s*)?\bjsPDF\s*=\s*/', $this->withoutBladeComments($rel))) {
                $hits[] = $rel;
            }
        }

        $this->assertSame([], $hits,
            'something now assigns a bare `jsPDF` global: ' . implode(', ', $hits) . '. That is '
            . 'fine in itself, but the jsPDF demo block removed from the two coupon screens was '
            . 'harmless ONLY because no such global existed. Check it has not come back.');
    }

    #[Test]
    public function test_no_first_party_blade_view_calls_the_constructor(): void
    {
        /* THE SAFE SET IS "NOBODY", enumerated rather than inverted from a list of known sites.
           The two that existed were a copy-paste pair and only one was ever written down. */
        $offenders = [];

        foreach ($this->bladeViews() as $rel) {
            if (str_contains($this->withoutBladeComments($rel), 'new jsPDF(')) {
                $offenders[] = $rel;
            }
        }

        $this->assertSame([], $offenders, sprintf(
            'a first-party Blade view calls the jsPDF constructor again: %s. If it is a real '
            . 'feature it needs a trigger (a button and a handler) and the namespaced global '
            . '(`window.jspdf.jsPDF`), not a top-level call and not the bare name. If it is the '
            . 'demo snippet back by copy-paste, delete it: `fromHTML` does not exist in the '
            . 'shipped bundle, so it cannot work.',
            implode(', ', $offenders),
        ));

        /* THE CENSUS SAW A REAL POPULATION, NOT AN EMPTY GLOB -- the same failure as a regex
           that matches nothing, and the reason an empty `$offenders` above means anything.
           A FLOOR, not the count: 683 first-party views measured 2026-12-06, and a floor well
           below it cannot drift into a false failure the way a duplicated exact figure does.
           (The first draft of this line said 900, from the 1409 of `UnescapedOutputCensus` --
           which counts `packages/workdo/` too, a different population entirely.) */
        $this->assertGreaterThan(600, count($this->bladeViews()),
            'the Blade view census found almost nothing, which is the same failure as a regex '
            . 'that matches nothing -- check the glob before trusting the empty result above. '
            . '683 views were measured on 2026-12-06; if the tree really has shrunk below 600, '
            . 'this floor needs re-taking rather than lowering.');
    }

    #[Test]
    public function test_both_screens_lost_the_block_and_kept_everything_else(): void
    {
        foreach ([self::OPERATOR_VIEW, self::MERCHANT_VIEW] as $rel) {
            $source = $this->withoutBladeComments($rel);

            foreach (['new jsPDF(', 'fromHTML', 'dataurlnewwindow', 'ignorePDF'] as $needle) {
                $this->assertStringNotContainsString($needle, $source, sprintf(
                    '`%s` is back in %s outside a comment. Read this file\'s docblock before '
                    . 'restoring any of it.',
                    $needle, $rel,
                ));
            }

            /* AND THE EXPLANATION STAYED, so the next reader does not re-add the block. */
            $this->assertStringContainsString('P06-06', $this->raw($rel),
                "the note explaining the removal is gone from {$rel}, which is how a deletion gets "
                . 'quietly reverted by someone who thinks a PDF export was lost');
        }

        /* THE OPERATOR SCREEN'S OTHER SCRIPTS WERE IN THE SAME PUSH and must survive: the removal
           took one `<script>` out of a block that also wires the data table. */
        $operator = $this->raw(self::OPERATOR_VIEW);

        $this->assertStringContainsString("@include('layouts.includes.datatable-js')", $operator,
            'the data-table script include went with the jsPDF block. It was a sibling in the '
            . 'same `@push`, so removing the push rather than the one script would take it.');
        $this->assertStringContainsString('$dataTable->scripts()', $operator,
            'the data table\'s own scripts went with the jsPDF block; see the note above');

        /* THE MERCHANT SCREEN'S PUSH HELD NOTHING ELSE, so the whole push went and the view must
           no longer declare an empty one. */
        $this->assertStringNotContainsString("@push('custom-script')",
            $this->withoutBladeComments(self::MERCHANT_VIEW),
            'the merchant coupon screen declares a `custom-script` push again. The jsPDF block was '
            . 'its only content; an empty push is harmless but means something was re-added.');
    }

    #[Test]
    public function test_both_views_still_compile(): void
    {
        /* THE REAL COMPILER, AND `php -l` ON ITS OUTPUT. Neither screen is rendered by any Feature
           test, and a deletion that unbalances a Blade directive produces a 500 at request time
           and nothing at all in a source census. `CLAUDE.md` records four ways this compiler
           surprises you — `storeUncompiledBlocks()` running before `compileComments()`, a comment
           delimiter inside a comment, `storePhpBlocks()` pairing across forms, and a directive
           compiling inside a JS `//` comment — and the fourth produces no fatal error at all. The
           application's own compiler is used rather than a standalone one, because a standalone
           instance lacks `@permission` and misleads. */
        foreach ([self::OPERATOR_VIEW, self::MERCHANT_VIEW] as $rel) {
            $compiled = Blade::compileString($this->raw($rel));

            $this->assertNotSame('', trim($compiled), "{$rel} compiled to nothing");

            $file = tempnam(sys_get_temp_dir(), 'ss-blade-') . '.php';
            file_put_contents($file, $compiled);

            $output = [];
            $status = 0;
            exec('php -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);
            @unlink($file);

            $this->assertSame(0, $status, sprintf(
                "%s no longer compiles to valid PHP after the jsPDF removal:\n%s",
                $rel, implode("\n", $output),
            ));
        }
    }

    /** @return list<string> every first-party Blade view, repository-relative */
    private function bladeViews(): array
    {
        $root = $this->root() . '/resources/views';
        $found = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $found[] = 'resources/views' . substr($file->getPathname(), strlen($root));
            }
        }

        sort($found);

        return $found;
    }

    /** @return list<string> the Blade views plus first-party JavaScript */
    private function firstPartyScriptBearingFiles(): array
    {
        $files = $this->bladeViews();

        foreach (glob($this->root() . '/public/js/*.js') ?: [] as $path) {
            /* The vendored bundles are not ours to police and one of them legitimately contains
               the namespaced assignment; only the hand-written ones are asked. */
            if (! str_contains(basename($path), '.min.')) {
                $files[] = 'public/js/' . basename($path);
            }
        }

        return $files;
    }
}
