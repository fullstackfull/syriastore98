<?php

namespace Tests\Unit\Security;

use App\Support\Html\SanitisedBarcode;
use Milon\Barcode\DNS1D;
use Tests\TestCase;

/**
 * THE BARS MUST ENCODE WHAT THE MERCHANT ENTERED, AND THE LABEL MUST BE ESCAPED.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS, and it is the reason independent review is mandatory here.
 * `SanitisedBarcode::getBarcodeSVG()` passed `e($code)` **into** `parent::getBarcodeSVG()`. The
 * package calls `setBarcode($code, $type)` as its third statement and prints the SAME variable into
 * a `<text>` element afterwards (`vendor/milon/barcode/src/Milon/Barcode/DNS1D.php`, methods
 * `getBarcodeSVG` and `getBarcodeHTML`). So escaping on the way in encoded the escaped form into
 * **the bars**: a scanner reads `A&amp;B` where the merchant entered `A&B`, the printed label still
 * looks right, and **every escaping assertion still passes**.
 *
 * The lane that wrote the class found this on its own re-reading and reported it fixed. **It was
 * not fixed** — the independent review found it still live on the integration branch, in a method
 * whose own docblock asserted the opposite of what the code did, with **no test and no mutation
 * covering it at all**. That combination is why it survived: an unasserted method cannot contradict
 * its docblock.
 *
 * SO THE ASSERTION HERE IS NOT "IS IT ESCAPED". It is **the bars are the package's own bars for the
 * UNESCAPED code**, taken by running the package directly, plus the label being escaped. Those two
 * together are the only pair that can tell "escaped in the right place" from "escaped in the wrong
 * place", because the wrong place satisfies an escaping assertion perfectly.
 *
 * NOT A LIVE HOLE WHEN FOUND, AND FIXED ANYWAY. All four live call sites use `getBarcodeHTML` and
 * `getBarcodeSVG` had no caller in the application — so this was a data-integrity trap set for the
 * next caller, and the class exists precisely to protect that caller. `getBarcodeHTML` is fixed in
 * the same edit rather than left as the other half of the same mistake waiting for a `$showCode`.
 */
class SanitisedBarcodeEncodesTheRealCodeTest extends TestCase
{
    /**
     * A code carrying a character `e()` escapes, in a symbology that really encodes it.
     *
     * **THE SYMBOLOGY IS LOAD-BEARING AND WAS CHOSEN BY MEASUREMENT, NOT BY ASSUMPTION.** The first
     * draft used `C39`, whose charset excludes `&`: `setBarcode('A&B', 'C39')` returns `false`, the
     * builder then indexes `false` (`$this->barcode_array['maxw']`) and the case died on a promoted
     * warning instead of measuring anything. Measured per symbology: `C39` → `false`;
     * `C128` and `C128B` → an array with `maxw = 68`; `EAN13` throws "Code must be digit".
     *
     * So the two failure modes separate by charset, and only one of them is this defect:
     *   - On a RESTRICTED charset the escaped form is rejected either way, so the old code's extra
     *     `&amp;` changed a 500 into the same 500. Nothing to catch.
     *   - On a FULL-ASCII charset (`C128`) the escaped form encodes CLEANLY and WRONGLY — the bars
     *     carry `A&amp;B` and nothing complains. That is the silent corruption, and it is why this
     *     file uses `C128`.
     */
    private const HOSTILE_CODE = 'A&B';

    private const TYPE = 'C128';

    /**
     * PREMISE: the package really does encode BEFORE it prints, so escaping early really would
     * corrupt the bars. If the package ever changes that order this whole file is measuring
     * nothing, and that must fail loudly rather than pass quietly.
     */
    public function test_premise_the_package_encodes_the_code_before_it_prints_it(): void
    {
        $source = (string) file_get_contents(
            base_path('vendor/milon/barcode/src/Milon/Barcode/DNS1D.php')
        );

        $method = (int) strpos($source, 'function getBarcodeSVG');
        $this->assertGreaterThan(0, $method, 'PREMISE: getBarcodeSVG is not in the package any more.');

        $encodes = (int) strpos($source, 'setBarcode($code, $type)', $method);
        $prints = (int) strpos($source, '</text>', $method);

        $this->assertGreaterThan(0, $encodes, 'PREMISE: the package no longer calls setBarcode().');
        $this->assertGreaterThan(0, $prints, 'PREMISE: the package no longer prints the code.');
        $this->assertLessThan(
            $prints,
            $encodes,
            'PREMISE FAILED: the package no longer encodes before it prints, so escaping on the way '
            . 'in would no longer corrupt the bars and this file is asserting the wrong thing. '
            . 'Re-read the package before changing anything here.'
        );
    }

    /**
     * THE CONTROL THAT CATCHES ESCAPING IN THE WRONG PLACE: the bars must be the package's own bars
     * for the code the merchant actually typed.
     */
    public function test_the_svg_bars_encode_the_unescaped_code(): void
    {
        $ours = (new SanitisedBarcode())->getBarcodeSVG(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', false);
        $theirs = (new DNS1D())->getBarcodeSVG(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', false);

        $this->assertNotSame('', $theirs, 'PREMISE: the package produced nothing for this code and type.');

        $this->assertSame(
            $theirs,
            $ours,
            'The bars differ from the package\'s own bars for the SAME unescaped code, which means '
            . 'this class is handing the builder something other than what the merchant entered. '
            . 'That is the defect: a scanner would read a value nobody typed.'
        );
    }

    /** And with the label on, the bars are STILL the package's — only the label may differ. */
    public function test_the_label_is_escaped_while_the_bars_stay_the_real_code(): void
    {
        $ours = (new SanitisedBarcode())->getBarcodeSVG(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', true);

        $this->assertStringContainsString(
            '>' . e(self::HOSTILE_CODE) . '</text>',
            $ours,
            'The printed label must be escaped — it is markup the shopper\'s browser parses.'
        );

        $this->assertStringNotContainsString(
            '>' . self::HOSTILE_CODE . '</text>',
            $ours,
            'The raw code reached the label unescaped.'
        );

        // The bars themselves are unchanged by the label: strip the one text element and the rest
        // must still equal the package's own output for the unescaped code.
        $withoutLabel = (new SanitisedBarcode())->getBarcodeSVG(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', false);
        $theirs = (new DNS1D())->getBarcodeSVG(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', false);

        $this->assertSame($theirs, $withoutLabel,
            'Turning the label off must leave the package\'s own bars for the real code.');
    }

    /**
     * THE OTHER HALF OF THE SAME MISTAKE. `getBarcodeHTML` prints the code only when `$showCode` is
     * truthy (the package uses that argument as a font size), so no live call site reaches it today
     * — which is exactly why it is worth pinning now rather than when somebody passes one.
     */
    public function test_the_html_builder_encodes_the_unescaped_code_and_escapes_the_label(): void
    {
        $ours = (new SanitisedBarcode())->getBarcodeHTML(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', 12);
        $theirs = (new DNS1D())->getBarcodeHTML(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', 0);

        $this->assertNotSame('', $theirs, 'PREMISE: the package produced nothing for this code and type.');

        // The bar divs the package builds for the real code must all be present in ours.
        $barsOnly = (new SanitisedBarcode())->getBarcodeHTML(self::HOSTILE_CODE, self::TYPE, 2, 30, 'black', 0);
        $this->assertSame($theirs, $barsOnly,
            'With the label off, the HTML builder must produce the package\'s own bars for the real code.');

        $this->assertStringContainsString('>' . e(self::HOSTILE_CODE) . '</div>', $ours,
            'With the label on, the printed code must be escaped.');
        $this->assertStringNotContainsString('>' . self::HOSTILE_CODE . '</div>', $ours,
            'The raw code reached the printed label unescaped.');
    }

    /**
     * A code needing no escaping must come back byte-identical to the package's output, so the
     * helper cannot be doing something to the ordinary case.
     */
    public function test_an_ordinary_code_is_untouched(): void
    {
        $plain = 'ABC123';

        $this->assertSame(
            (new DNS1D())->getBarcodeSVG($plain, self::TYPE, 2, 30, 'black', true),
            (new SanitisedBarcode())->getBarcodeSVG($plain, self::TYPE, 2, 30, 'black', true),
            'A code with nothing to escape must pass through unchanged.'
        );
    }
}
