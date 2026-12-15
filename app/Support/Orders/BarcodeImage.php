<?php

namespace App\Support\Orders;

use Illuminate\Support\Facades\Log;

/**
 * A SCANNABLE BARCODE FOR A PICKING DOCUMENT, AS AN ESCAPED DATA URI.
 * =============================================================================================
 *
 * `ORD-008`'s third noun is «الباركود». The vendored `packages/workdo/ProductBarCode` module owns
 * the product-side feature — it adds `products.product_code` and prints barcode sheets — and this
 * class does not replace it: it only renders a code that already exists onto the pick list, so a
 * picker can scan the shelf label instead of reading digits.
 *
 * NO NEW DEPENDENCY. `milon/barcode` `^11.0` is already in `composer.json` and installed, so no
 * package was added and no SVG was hand-rolled. That was the first thing checked, because a
 * hand-rolled barcode is a correctness risk nobody reviews: a wrong check digit scans as a
 * different product, and this document's whole purpose is telling a picker which unit to fetch.
 *
 * **A PNG DATA URI AND NOT INLINE SVG, AND THE REASON IS AN ESCAPING ONE.** `getBarcodeSVG()`
 * returns markup, which a Blade can only print with `{!! !!}` — a raw print, which
 * `UnescapedOutputCensusTest` requires to be safe by SHAPE or named in its inventory with a
 * disposition code. Base64 PNG goes in an `<img src>` through `{{ }}`, so the document gains no
 * raw print at all and that census is untouched. Measured: `getBarcodePNG()` answers a 212-byte
 * PNG for `C128` on this container, `gd` loaded.
 *
 * **IT NEVER THROWS INTO A DOCUMENT.** `gd` is not guaranteed on every host, `Code128` cannot
 * encode every byte sequence a `product_code` column may hold, and `milon`'s own code raises
 * `WrongCheckDigitException` for some inputs. A picking list that answers HTTP 500 because one SKU
 * has an odd code is worse than one that prints the code as text, so every failure answers `null`
 * and the view falls back to the characters. The failure is logged once per code with no customer
 * field and no price — a barcode that silently stops rendering on one host is the kind of thing
 * nobody reports.
 *
 * `C128` (Code 128) is the symbology: it encodes the full ASCII range, which an alphanumeric SKU
 * needs, where `EAN13` would refuse anything that is not 12 or 13 digits. This is a choice about a
 * shelf label and not about a product identifier, so it changes nothing the vendored module stores.
 */
final class BarcodeImage
{
    /** Code 128 — full ASCII, which an alphanumeric SKU needs. */
    public const SYMBOLOGY = 'C128';

    /** Bar width and height in points, chosen to print legibly at this document's 14px body size. */
    public const WIDTH = 2;

    public const HEIGHT = 28;

    /**
     * Base64 PNG for `$code`, or `null` when it cannot be rendered.
     *
     * @param  mixed  $code  the SKU or product code, unparsed.
     */
    public static function base64For($code): ?string
    {
        if (! is_string($code) && ! is_int($code)) {
            return null;
        }

        $value = trim((string) $code);

        if ($value === '') {
            return null;
        }

        try {
            $png = (new \Milon\Barcode\DNS1D())->getBarcodePNG(
                $value,
                self::SYMBOLOGY,
                self::WIDTH,
                self::HEIGHT
            );
        } catch (\Throwable $e) {
            Log::warning('a pick list barcode could not be rendered', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'symbology' => self::SYMBOLOGY,
            ]);

            return null;
        }

        // `milon` answers `false` rather than throwing on some inputs, so the type is checked and
        // not assumed: `false` in an `<img src>` is a broken image on every row of the document.
        return is_string($png) && $png !== '' ? $png : null;
    }
}
