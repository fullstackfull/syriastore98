<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionRule;
use App\Support\Catalogue\CollectionSlot;
use App\Support\Catalogue\CollectionSort;
use App\Support\Catalogue\CustomisationFieldType;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * PRD-003 / PRD-006 — EVERY STRING THESE SCREENS SHOW HAS AN ENTRY IN BOTH LANGUAGE FILES.
 * =================================================================================================
 *
 * WHY A RATCHET AND NOT A ONE-OFF PASS. A missing entry in `resources/lang/ar.json` is the
 * quietest failure this product has: `__('Add Collection')` with no translation returns THE
 * ENGLISH STRING, so the Arabic page renders — in the right direction, with correct markup, at
 * HTTP 200, with no error and no log line — and simply has English words in it. The render cases
 * in `ProductCollectionScreenTest` cannot catch it, because the page they get is perfectly valid.
 * Only a census of the keys can.
 *
 * MEASURED WHEN THIS LANDED: of the 91 strings these surfaces show, **25 already had an entry and
 * 66 did not** — in BOTH files, because `en.json` is a real file here (key => the same English)
 * and not a fallback, so a key absent from it is absent from the product's own vocabulary list.
 * All 66 were added in the same change.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CENSUS HAS TWO SOURCES BECAUSE THE STRINGS ARRIVE BY TWO ROUTES
 * -------------------------------------------------------------------------------------------------
 *
 * 1. `__('…')` literals in the views and controllers — found by reading the source.
 * 2. The four VOCABULARY classes' label maps, which hold raw English with no `__()` anywhere near
 *    them. Those are deliberately container-free so this very test class can call them under a
 *    bare `PHPUnit\Framework\TestCase`; the controllers put them through `__()` at the edge
 *    (`ProductCollectionController::translated()`). A census that read only route 1 would credit
 *    ZERO coverage to 37 strings a merchant reads on every one of these screens — which is the
 *    "dangerous spellings list wearing a safe-set costume" failure CLAUDE.md records, where a
 *    route-coverage gate keyed on one spelling of a path reported 13 undriven routes where there
 *    were none.
 *
 * So the vocabularies are read by CALLING THEM, not by grepping for a shape. There is no spelling
 * to be short by.
 *
 * COMMENTS ARE STRIPPED, and it is load-bearing rather than ceremonial: these files' docblocks
 * quote `__('Permission denied.')` and name strings while explaining which vocabulary used to lack
 * them. CLAUDE.md records eight occasions on which a census was satisfied — or broken — by prose
 * about the thing it measures, four of them on one day.
 *
 * WHAT THIS DOES NOT CLAIM: that the Arabic reads like Arabic, or that it is the terminology the
 * owner would choose. That is human review and is named as such in the handover rather than
 * implied by a green test. What it does claim is that no screen falls back to English in silence.
 */
class CatalogueStringsAreTranslatedTest extends TestCase
{
    use StripsSourceComments;

    private const FILES = [
        'resources/lang/en.json',
        'resources/lang/ar.json',
    ];

    /** Route 1: the surfaces a merchant reads, and the handlers that flash at them. */
    private const SOURCES = [
        'resources/views/product_collection/index.blade.php',
        'resources/views/product_collection/create.blade.php',
        'resources/views/product_collection/edit.blade.php',
        'resources/views/product_collection/_form.blade.php',
        'resources/views/product_customisation/index.blade.php',
        'app/Http/Controllers/ProductCollectionController.php',
        'app/Http/Controllers/ProductCustomisationController.php',
    ];

    /** @return list<string> */
    private function strings(): array
    {
        $found = [];

        foreach (self::SOURCES as $relative) {
            $code = str_ends_with($relative, '.blade.php')
                // `Tests\Support\StripsSourceComments` tokenises PHP; a Blade comment is not a PHP
                // token, so it survives `token_get_all()` inside the template's literal HTML.
                ? preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($this->path($relative)))
                : $this->sourceWithoutComments($relative);

            preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) $code, $matches);

            foreach ($matches[1] as $literal) {
                $found[str_replace("\\'", "'", $literal)] = true;
            }
        }

        // Route 2: the vocabularies, by calling them.
        $vocabularies = [
            CollectionKind::labels(),
            CollectionSort::labels(),
            CollectionSlot::labels(),
            CustomisationFieldType::labels(),
            CollectionRule::fieldLabels(),
            CollectionRule::operatorLabels(),
        ];

        foreach ($vocabularies as $labels) {
            foreach ($labels as $label) {
                $found[$label] = true;
            }
        }

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    /** @return array<string, string> */
    private function entries(string $file): array
    {
        $path = $this->path($file);

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, $file . ' is not valid JSON');

        return $decoded;
    }

    /**
     * THE CENSUS CANNOT PASS BY FINDING NOTHING.
     *
     * Without this, deleting a path from `SOURCES` — or a regex that stops matching after a
     * refactor — turns the two assertions below into a comparison of two empty arrays, which is
     * the failure mode CLAUDE.md records as "silently empties two set comparisons that are
     * satisfied by two empty arrays".
     */
    public function test_the_census_finds_the_strings_it_is_about(): void
    {
        $strings = $this->strings();

        $this->assertGreaterThan(
            70,
            count($strings),
            'the walk found almost nothing, so the assertions below would be vacuous'
        );

        // One from each route, so neither half can go dark unnoticed.
        $this->assertContains('Add Collection', $strings, 'route 1: a `__()` literal in a view');
        $this->assertContains('Smart collection', $strings, 'route 2: a vocabulary label');
        $this->assertContains('Colour', $strings, 'route 2: the field type PRD-003 adds');
    }

    public function test_every_string_these_screens_show_has_an_entry_in_both_language_files(): void
    {
        $strings = $this->strings();

        foreach (self::FILES as $file) {
            $entries = $this->entries($file);
            $missing = [];

            foreach ($strings as $key) {
                if (! array_key_exists($key, $entries)) {
                    $missing[] = $key;
                }
            }

            $this->assertSame(
                [],
                $missing,
                "These catalogue strings have no entry in {$file}, so that language renders them\n"
                . "in English with no error and no log line:\n  "
                . implode("\n  ", $missing)
            );
        }
    }

    /** And no entry is blank, which renders as NOTHING at all rather than as English. */
    public function test_no_entry_for_these_screens_is_empty(): void
    {
        $strings = $this->strings();

        foreach (self::FILES as $file) {
            $entries = $this->entries($file);
            $empty = [];

            foreach ($strings as $key) {
                if (array_key_exists($key, $entries) && trim((string) $entries[$key]) === '') {
                    $empty[] = $key;
                }
            }

            $this->assertSame(
                [],
                $empty,
                "These {$file} entries are blank, so the screen shows an empty label rather than "
                . "an untranslated one:\n  " . implode("\n  ", $empty)
            );
        }
    }

    /**
     * THE ARABIC IS REALLY ARABIC AND NOT A COPY OF THE ENGLISH.
     *
     * The cheapest way to make the census above pass is to paste the English string into
     * `ar.json`, which satisfies every assertion and ships an untranslated page. This refuses it
     * for the strings this change introduced, by requiring an Arabic letter.
     *
     * THE EXCEPTIONS ARE NAMED RATHER THAN TOLERATED. `#1f6feb or a value` is a placeholder whose
     * point is the literal hex colour; it carries Arabic too, which is why even it is not here.
     * The list is empty on purpose: if a future string genuinely has no Arabic form, add it here
     * with the reason, so the next reader sees a decision rather than a gap.
     *
     * @return void
     */
    public function test_the_arabic_entries_are_in_arabic(): void
    {
        $english = $this->entries('resources/lang/en.json');
        $arabic = $this->entries('resources/lang/ar.json');

        /** @var array<string, string> $deliberatelyLatin */
        $deliberatelyLatin = [];

        $untranslated = [];

        foreach ($this->strings() as $key) {
            if (array_key_exists($key, $deliberatelyLatin)) {
                continue;
            }

            $value = (string) ($arabic[$key] ?? '');

            // An Arabic letter anywhere in the value. A string that is only punctuation and digits
            // (an em dash, a hex colour) would otherwise read as untranslated when it is not.
            if (preg_match('/\p{Arabic}/u', $value) === 1) {
                continue;
            }

            if ($value !== '' && $value === (string) ($english[$key] ?? null)) {
                $untranslated[] = $key;
            }
        }

        $this->assertSame(
            [],
            $untranslated,
            "These `ar.json` entries are the English text verbatim, which is an untranslated page\n"
            . "wearing a translated page's green test:\n  " . implode("\n  ", $untranslated)
        );
    }
}
