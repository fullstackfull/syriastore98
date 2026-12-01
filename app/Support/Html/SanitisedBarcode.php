<?php

namespace App\Support\Html;

use Milon\Barcode\DNS1D;

/**
 * `J43` — THE BARCODE BUILDER, WITH THE COLOUR IT IS HANDED JUDGED WHERE THE MARKUP IS BUILT.
 * =================================================================================================
 *
 * `Milon\Barcode\DNS1D::getBarcodeHTML()` builds its bars as
 *
 *     '<div style="background-color:' . $color . ';width:…px;…">&nbsp;</div>'
 *
 * with **no escaping of `$color`**, and `getBarcodeSVG()` does the same into `fill="…"` (and prints
 * `$code` into a `<text>` element when `$showCode` is set). Two call sites in `ProductBarCode` hand
 * it a STORED value:
 *
 *   - `pages/qrcode.blade.php` prints `{!! DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30,
 *     $barcode_color) !!}` on the **storefront cart** — `front_end/pages/cart-list.blade.php`
 *     includes `front_end/hooks/cart_table_body.blade.php`, which includes it;
 *   - `DataTables/ProductBarCodeData::dataTable()` builds the same markup for the merchant's own
 *     barcode list as a `rawColumns` cell.
 *
 * `barcode_color` is a `settings` row written by `POST barcode-settings`
 * (`ProductBarCodeController::BarCodeSettings`, rule `settings:store` in
 * `App\Support\ModuleRouteManifest`) under a bare `required` validator, while the settings SCREEN
 * offers a `<select>` of six colour names. A select is not a control: MEASURED on this tree before
 * this class existed, a stored `black;"></div><img src=x onerror=…><div style="` reached an
 * **anonymous** shopper's cart markup with the handler live
 * (`Tests\Feature\Security\VendoredModuleRawPrintContainmentTest`).
 *
 * ===========================================================================================
 *  WHY HERE AND NOT IN A VIEW
 * ===========================================================================================
 *
 * `packages/workdo/` is vendored and is not edited, and the markup is built in a PACKAGE, so
 * neither the view nor the builder can be changed in place. What CAN be changed is which object the
 * facade resolves: `Milon\Barcode\BarcodeServiceProvider::register()` binds the singleton `'DNS1D'`,
 * package providers register before application providers, and `App\Providers\AppServiceProvider`
 * re-binds that key to this subclass — the same mechanism already used there for `larabug`,
 * `shetabit-visitor` and the Helpdesk DataTables. One binding covers BOTH call sites above, which an
 * override of the one Blade view would not, and it is *"escaped where the value is built"* — the
 * `ProductVariant::variantlist()` precedent, and the reason both sites carry census disposition `E`
 * rather than `M`.
 *
 * WHAT A COLOUR MAY BE: `RichText::cssColor()`, the same rule that already decides whether a stored
 * colour may enter a `style` attribute on the operator's Helpdesk pages (P1-SEC-75) and in
 * `App\Support\Branding\StoreColour` — a hex, a CSS colour name, or `rgb()`/`rgba()`. All six
 * colours `pages/barcode-setting.blade.php` offers are names, so an ordinary store sees no change;
 * a value that is not a colour is REPLACED BY THE DEFAULT rather than dropped, because the
 * declaration it sits in is built by the package and an empty value there would leave
 * `background-color:;` on every bar.
 *
 * WHAT THE RULE ADMITS, MEASURED: the six colour names `pages/barcode-setting.blade.php` offers
 * (in any letter case -- the rule is case-insensitive and lowercases its answer), a hex of 3 to 8
 * digits, any CSS colour name of 3 to 20 letters, and `rgb()`/`rgba()`. It does NOT admit `hsl()`,
 * which therefore collapses to the default: said here rather than left for somebody to discover
 * from a black barcode, and pinned by a case in the test, because a containment that silently
 * changes a merchant's own store is this fix's real failure mode.
 *
 * `$code` IS ESCAPED IN THE SVG AND NOT IN THE HTML, and the asymmetry is the package's: the HTML
 * builder prints the code only when `$showCode` is truthy, and both in-repository call sites leave
 * it at `0`/absent, while the SVG builder's `$showCode` DEFAULTS TO TRUE. Nothing in this
 * repository calls `getBarcodeSVG()` today; it is overridden so that the next caller cannot
 * reintroduce the same defect in the other spelling.
 *
 * AND IT IS ESCAPED **AFTER** THE PARENT RUNS, NOT BEFORE -- a correction to this class, made on
 * 2026-12-01 on reading the package rather than the diff. `getBarcodeSVG()` calls
 * `setBarcode($code, $type)` FIRST and prints `$code` into the `<text>` element LAST, from the same
 * variable, so escaping on the way IN would have encoded `&amp;` into the BARS of any code
 * containing `&`, `<`, `>`, `"` or `'` -- a wrong barcode for a legitimate product code, which is
 * the same class of damage as the corrupting `xss` strip this census exists to end. The override
 * therefore hands the parent the code UNCHANGED and escapes only the bytes the parent printed,
 * replacing the one anchored needle `>` + code + `</text>`. Both halves are asserted: the text
 * element carries the escaped value, and the `<rect>` bars are IDENTICAL to the package's own
 * output for the unescaped code.
 *
 * NOT `DNS2D`. Every `DNS2D::getBarcodeHTML()` call site in this repository passes a server-made
 * argument and no colour at all (the ten `AutomaticOrderPrinting` templates, `ProductsPDF`), so a
 * second subclass would be code nothing exercises. Said here so the omission reads as a measurement
 * rather than an oversight.
 */
final class SanitisedBarcode extends DNS1D
{
    /** What `background-color:` falls back to: the package's own default, and the settings screen's first option. */
    public const DEFAULT_COLOUR = 'black';

    /**
     * {@inheritDoc}
     *
     * The signature is the parent's, untyped, because the parent's is: a typed override would be a
     * fatal error on a caller that passes an int width, which the vendored views do.
     */
    public function getBarcodeHTML($code, $type, $w = 2, $h = 30, $color = 'black', $showCode = 0)
    {
        return self::escapeThePrintedCode(
            parent::getBarcodeHTML($code, $type, $w, $h, self::colour($color), $showCode),
            $code,
            '</div>'
        );
    }

    /**
     * {@inheritDoc}
     *
     * THE CODE IS ESCAPED **AFTER** THE PARENT RUNS, NEVER BEFORE IT, and the distinction is the
     * whole point of this method. `Milon\Barcode\DNS1D::getBarcodeSVG()` calls
     * `setBarcode($code, $type)` as its third statement and only afterwards prints the SAME
     * variable into a `<text>` element. So escaping on the way IN encodes the escaped form into
     * THE BARS: a scanner reads `A&amp;B` where the merchant entered `A&B`, while the printed label
     * still looks correct and every escaping assertion still passes. For a charset-restricted type
     * the extra `&#;` characters can instead make `setBarcode()` return `false`, which the builder
     * then indexes — a promoted warning, i.e. HTTP 500.
     *
     * An independent review found this live on the integration branch after an earlier report had
     * claimed it fixed; it is fixed here, in both builders, by `escapeThePrintedCode()`. The colour
     * still goes through `self::colour()` on the way in, which is correct — it is printed, never
     * encoded.
     */
    public function getBarcodeSVG($code, $type, $w = 2, $h = 30, $color = 'black', $showCode = true, $inline = false)
    {
        return self::escapeThePrintedCode(
            parent::getBarcodeSVG($code, $type, $w, $h, self::colour($color), $showCode, $inline),
            $code,
            '</text>'
        );
    }

    /**
     * Escape the code where the builder PRINTS it, leaving what it ENCODED alone.
     *
     * One helper for both builders because the mistake has two halves and fixing only the one a
     * caller happens to use would leave the other waiting. The needle is anchored on the `>` that
     * opens the text node and on the element's own closing tag, so it cannot match the code
     * wherever else it may appear in the markup; when `$showCode` is falsy the parent prints no
     * such element, the needle is absent, and this is a no-op.
     */
    private static function escapeThePrintedCode(string $markup, mixed $code, string $closingTag): string
    {
        if (! is_string($code) || $code === '') {
            return $markup;
        }

        $printed = '>' . $code . $closingTag;
        $escaped = '>' . e($code) . $closingTag;

        return $printed === $escaped ? $markup : str_replace($printed, $escaped, $markup);
    }

    /** The value as it may be printed inside a CSS declaration, or the default. */
    public static function colour(mixed $color): string
    {
        return is_string($color)
            ? (RichText::cssColor($color) ?? self::DEFAULT_COLOUR)
            : self::DEFAULT_COLOUR;
    }
}
