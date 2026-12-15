<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * EVERY STRING THE WAREHOUSE SURFACES SHOW A MERCHANT HAS AN ARABIC TRANSLATION.
 * =================================================================================================
 *
 * WHY A CENSUS AND NOT A RENDER. CLAUDE.md: *"Bilingual Arabic (RTL) and English (LTR). Any UI change
 * must be checked in both directions."* A missing entry in `resources/lang/ar.json` is the quietest
 * possible failure: `__('Order of use')` with no translation returns THE ENGLISH STRING, so the
 * Arabic page renders — HTTP 200, right direction, no error, no log line — in the wrong language.
 * `WarehouseScreensRenderBilinguallyTest` cannot catch it, because the page it renders is perfectly
 * valid. Only a census of the keys can.
 *
 * BOTH FILES, AND `en.json` IS NOT CEREMONY. `resources/lang/en.json` maps each key to itself, which
 * is what makes a key visible to the language editor in the product — a key present only in
 * `ar.json` is a string an operator cannot find to change.
 *
 * COMMENTS ARE STRIPPED, and here that is load-bearing rather than tidy: these files carry long
 * comments that quote the strings they explain, and the controller's docblock quotes the refusal
 * sentences while arguing that each refusal must carry its own reason. CLAUDE.md records eight
 * occasions on which a census was satisfied — or broken — by prose about the thing it measures, in
 * three different comment syntaxes.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that it is the terminology the owner
 * would choose. That is human review, and it is named as such in the handover rather than implied by
 * a green test. The vocabulary used is the master plan's own §04-B (المخزون والمستودعات) — مستودع for
 * warehouse, المستودع الافتراضي for the default one, الكمية for a quantity — rather than a freshly
 * invented terminology for an owner-approved requirement.
 */
class WarehouseStringsAreTranslatedTest extends TestCase
{
    use StripsSourceComments;

    private const ENGLISH = 'resources/lang/en.json';

    private const ARABIC = 'resources/lang/ar.json';

    /** Every surface a merchant reads a warehouse string from. */
    private const SOURCES = [
        'resources/views/warehouses/index.blade.php',
        'resources/views/warehouses/edit.blade.php',
        'resources/views/warehouses/stock.blade.php',
        /* `INV-003`'s MOVE form, included once per product and once per variant. A partial is
           exactly the file a SOURCES list forgets, and its strings would then be invisible to this
           census while being perfectly visible to an Arabic merchant. */
        'resources/views/warehouses/partials/transfer-form.blade.php',
        'app/Http/Controllers/WarehouseController.php',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private function translatableStrings(): array
    {
        $found = [];

        foreach (self::SOURCES as $relative) {
            $code = $this->sourceWithoutComments($relative);

            /* Blade comments are not PHP comments, so `sourceWithoutComments()` does not remove
               them — these three views are mostly `{{-- --}}` prose and every one of them quotes a
               string it is explaining. */
            $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $code);

            // `__('...')` and `__("...")`, with escaped quotes allowed inside, and a following `,`
            // for the ones that take replacements.
            preg_match_all(
                '/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*[,).]|__\(\s*"((?:[^"\\\\]|\\\\.)*)"\s*[,).]/',
                $code,
                $matches
            );

            foreach (array_merge($matches[1], $matches[2]) as $literal) {
                if ($literal === '') {
                    continue;
                }

                $found[stripcslashes($literal)] = true;
            }
        }

        /* THE PROMOTED SENTENCES, WHICH THE REGEX ABOVE CANNOT SEE AND WHICH IT STOPPED SEEING
           SILENTLY. `WarehouseController`'s refusal sentences used to be `__('literal')` at each
           call site; seven are now `public const` declarations read as `__(self::CONST)`, which the
           extractor matches as a reference and not as a string. MEASURED 2026-12-15, the day the
           last four were promoted: the regex finds 82 strings and SIX of the seven constants are
           not among them (`REFUSED_NOT_INSTALLED`'s value is also written as a literal elsewhere in
           the file, which is exactly why a spot-check of one constant would have read as clean).
           Nothing went untranslated -- all six were in both language files when this was found --
           but the RATCHET was gone: reword one and `test_every_string_has_an_arabic_translation()`
           would not have noticed, and the anti-vacuity floor of 50 was nowhere near 82, so it could
           not notice either.

           Read through reflection rather than by re-matching the source: a second regex for
           `const X = '...'` would be a second extractor to keep in step, and the constants ARE the
           declaration -- `CLAUDE.md` §3's rule against a second copy of a brace walk is the same
           rule. This is the safe-set direction too: every `REFUSED_` constant is in, so a NEW one
           joins the census by existing rather than by somebody remembering to list it. */
        foreach ((new \ReflectionClass(\App\Http\Controllers\WarehouseController::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REFUSED_') && is_string($value) && $value !== '') {
                $found[$value] = true;
            }
        }

        return array_keys($found);
    }

    private function decoded(string $relative): array
    {
        $path = self::root() . '/' . $relative;

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, $relative . ' is not valid JSON');

        return $decoded;
    }

    /**
     * ANTI-VACUITY. A census that finds nothing passes. 50 was the measured floor when this landed
     * (62 distinct strings across the four files); a number below it means the extractor stopped
     * matching and the assertion below means nothing.
     *
     * RAISED TO 80 ON 2026-12-15, and the reason is the better half of this entry: the floor did
     * NOT catch the regex going blind to seven promoted constants, because 82 is so far above 50
     * that losing six strings was invisible to it. A floor set far below the real figure is a floor
     * that only catches total failure. Measured on that day: 82 from the regex, 88 with the
     * constants reflected in. 80 is under the real figure by enough to survive a deliberate
     * deletion and close enough to say when an extractor stops matching.
     */
    public function test_the_census_finds_the_strings_at_all(): void
    {
        $this->assertGreaterThan(
            80,
            count($this->translatableStrings()),
            'the extractor found almost no translatable strings, so this file asserts nothing'
        );
    }

    /**
     * AND IT MUST NOT BE READING COMMENTS. Both directions, so the strip cannot be loosened into
     * "nothing is ever a string" and cannot drift back either.
     */
    public function test_the_extractor_reads_code_and_not_comments(): void
    {
        $strings = $this->translatableStrings();

        $this->assertContains(
            'Warehouses',
            $strings,
            'a string the index screen really renders was not extracted'
        );

        /* `WarehouseController`'s docblock contains the sentence `__('Manage Products')`? No -- it
           names the permission without the call. What it DOES contain is prose about refusals. This
           asserts the specific shape: the controller's own docblock mentions
           `WarehouseInventory::allocate()` and the views' comments quote `product_stock`, and
           neither may appear as a key. */
        $this->assertNotContains('Manage Products', $strings);

        foreach ($strings as $key) {
            $this->assertStringNotContainsString(
                'product_stock',
                $key,
                'a comment discussing the stock column was read as a translatable string'
            );
        }
    }

    public function test_every_string_has_an_arabic_translation(): void
    {
        $arabic = $this->decoded(self::ARABIC);
        $missing = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $arabic) || trim((string) $arabic[$key]) === '') {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, sprintf(
            "%d warehouse strings have no Arabic translation, so an Arabic merchant reads them in "
            . "English on a right-to-left page:\n  %s",
            count($missing),
            implode("\n  ", $missing)
        ));
    }

    public function test_every_string_is_declared_in_the_english_file(): void
    {
        $english = $this->decoded(self::ENGLISH);
        $missing = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $english)) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, sprintf(
            "%d warehouse strings are absent from %s, so an operator cannot find them in the "
            . "language editor to change:\n  %s",
            count($missing),
            self::ENGLISH,
            implode("\n  ", $missing)
        ));
    }

    /**
     * NO ARABIC TRANSLATION IS JUST THE ENGLISH COPIED ACROSS.
     *
     * A string whose Arabic entry is byte-identical to its English key is an untranslated string
     * with an entry, which is worse than a missing one: it satisfies the two cases above and reads
     * exactly the same to the merchant. Measured as the obvious way the census above gets "fixed"
     * under time pressure.
     *
     * The exemption is a key with no letters to translate — none at present, which is asserted so
     * the list cannot quietly grow.
     */
    public function test_no_arabic_entry_is_the_english_string_copied(): void
    {
        $arabic = $this->decoded(self::ARABIC);
        $copied = [];

        foreach ($this->translatableStrings() as $key) {
            if (($arabic[$key] ?? null) === $key && preg_match('/\p{L}/u', $key) === 1) {
                $copied[] = $key;
            }
        }

        $this->assertSame([], $copied, sprintf(
            "%d warehouse strings have an Arabic entry that is the English string verbatim, which "
            . "reads to a merchant exactly like no translation at all:\n  %s",
            count($copied),
            implode("\n  ", $copied)
        ));
    }
}
