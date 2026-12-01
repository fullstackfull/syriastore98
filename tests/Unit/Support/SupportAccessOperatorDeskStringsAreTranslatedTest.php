<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * EVERY STRING THE OPERATOR'S SUPPORT-ACCESS DESK SHOWS HAS AN ARABIC TRANSLATION.
 * =================================================================================================
 *
 * `SUPPORT-005` / `SUPPORT-004`. The same ratchet as `SupportAccessConsentStringsAreTranslatedTest`
 * next door, pointed at the surface that `SUPPORT-005`'s *"still to build: the operator approval
 * screen"* added, and here for the same reason: **a missing entry in `resources/lang/ar.json` is
 * the quietest possible failure.** `__('Approve this emergency access')` with no translation
 * returns THE ENGLISH STRING, so the Arabic page renders, in the right direction, with English
 * words in it — HTTP 200, no error, no log line. `SupportAccessOperatorDeskTest` would not catch it
 * either, because the page it renders is perfectly valid. Only a census of the keys can.
 *
 * A SEPARATE FILE RATHER THAN TWO MORE ENTRIES IN THE CONSENT SCREEN'S `SOURCES`. That test's whole
 * claim is about the MERCHANT's consent prompt — *"a prompt whose words the reader cannot read is
 * not informed consent either"* — and widening its source list would make its name and its
 * docblock describe something they do not. This desk's stake is different and worth stating on its
 * own: the reader is a Store Syria operator deciding whether to reach into somebody else's shop,
 * and `SUPPORT-005`'s control is that a second person can REFUSE. A refusal control whose label the
 * approver cannot read is the one button on this page that must never be ambiguous.
 *
 * MEASURED WHEN THIS LANDED: of the 84 `__()` strings across the view, the controller and the
 * navigation entry, **41 already had an Arabic entry and 43 did not** — the shared vocabulary
 * (`Support access`, `Why`, `Store`, `Orders`) came free from the consent screen and the host. All
 * 43 were added in the same change, appended to both maps with the existing order and every
 * existing value left untouched: ar 5513 → 5556, en 5548 → 5591, 0 keys lost, 0 values changed.
 *
 * COMMENTS ARE STRIPPED, and on this feature that is load-bearing rather than ceremonial: the view
 * and the controller both carry long comments quoting the strings they are about. CLAUDE.md records
 * eight occasions on which a census was satisfied — or broken — by prose about the thing it
 * measures, and this feature's enforcement census produced one on its first run.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that it is the terminology the
 * owner would choose. That is human review, and it is named as such in the handover rather than
 * implied by a green test.
 */
class SupportAccessOperatorDeskStringsAreTranslatedTest extends TestCase
{
    use StripsSourceComments;

    private const ARABIC = 'resources/lang/ar.json';

    private const ENGLISH = 'resources/lang/en.json';

    /**
     * The surfaces an operator actually reads.
     *
     * `SuperAdminMenuListener` IS IN THE LIST, because the navigation entry is part of the screen
     * being delivered: `ADM-001`'s reading is that a built screen nobody can find is not delivered,
     * and a sidebar label that reads in English on an Arabic page is the same defect one step
     * earlier. The listener declares many other entries whose strings came with them; this census
     * only requires that EVERY string in the file has a translation, which is the stronger claim
     * and was already true before this change.
     */
    private const SOURCES = [
        'resources/views/support_access/operator.blade.php',
        'app/Http/Controllers/PlatformSupportAccessController.php',
        'app/Listeners/SuperAdminMenuListener.php',
    ];

    /** @return list<string> */
    private function translatableStrings(): array
    {
        $found = [];

        foreach (self::SOURCES as $relative) {
            $code = $this->sourceWithoutComments($relative);

            /* BLADE COMMENTS TOO. `sourceWithoutComments()` strips PHP comment syntax; a
               `{{-- --}}` block is not PHP, and this feature's view opens with sixty lines of one
               that quote the strings it is about. */
            $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $code);

            preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $matches);

            foreach ($matches[1] as $literal) {
                $found[str_replace("\\'", "'", $literal)] = true;
            }
        }

        return array_keys($found);
    }

    /** @return array<string, string> */
    private function map(string $relative): array
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, $relative . ' is not valid JSON');

        return $decoded;
    }

    /** The census cannot pass by finding nothing, and must really be reading THIS screen. */
    public function test_the_census_finds_the_strings_it_is_about(): void
    {
        $strings = $this->translatableStrings();

        $this->assertGreaterThan(
            40,
            count($strings),
            'the walk found almost no translatable strings, so the assertions below would be vacuous'
        );

        foreach ([
            'Approve this emergency access',
            'Refuse it',
            'Ask for access to a store',
            'Waiting for staff approval',
            'Support access',
        ] as $expected) {
            $this->assertContains($expected, $strings,
                $expected . ' is no longer in the desk\'s source, so this census is reading the '
                . 'wrong files or the screen lost a control.');
        }
    }

    public function test_every_string_this_screen_shows_has_an_arabic_entry(): void
    {
        $arabic = $this->map(self::ARABIC);
        $missing = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $arabic)) {
                $missing[] = $key;
            }
        }

        sort($missing);

        $this->assertSame(
            [],
            $missing,
            "These operator support-access strings have no Arabic translation, so the Arabic page\n"
            . "renders them in English with no error and no log line:\n  "
            . implode("\n  ", $missing)
            . "\n\nAdd each one to " . self::ARABIC . '.'
        );
    }

    /**
     * AND AN ENGLISH ENTRY TOO, which is not redundant.
     *
     * `__()` falling through to its own key makes an undeclared English string read correctly by
     * accident, so nothing ever fails — and the day somebody wants to reword a sentence they edit
     * `en.json` and nothing happens, because the key was never there. The consent screen's own
     * ratchet checks only Arabic; this one checks both, which is the direction that catches a
     * missing declaration rather than a missing translation.
     */
    public function test_every_string_this_screen_shows_is_declared_in_english(): void
    {
        $english = $this->map(self::ENGLISH);
        $missing = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $english)) {
                $missing[] = $key;
            }
        }

        sort($missing);

        $this->assertSame([], $missing,
            "These operator support-access strings are not declared in " . self::ENGLISH . ", so\n"
            . "they read correctly only because __() returns its own key:\n  "
            . implode("\n  ", $missing));
    }

    /** No entry is an empty string, which renders as nothing at all rather than as English. */
    public function test_no_arabic_entry_for_this_screen_is_empty(): void
    {
        $arabic = $this->map(self::ARABIC);
        $empty = [];

        foreach ($this->translatableStrings() as $key) {
            if (array_key_exists($key, $arabic) && trim((string) $arabic[$key]) === '') {
                $empty[] = $key;
            }
        }

        $this->assertSame([], $empty, 'an empty translation renders as a blank, which is worse than English');
    }

    /**
     * A TRANSLATION CARRYING A PLACEHOLDER MUST CARRY THE SAME ONES.
     *
     * `__(':approved of :required staff have approved, and :declined have refused.', [...])` with a
     * translation that dropped `:required` renders a sentence with the approval THRESHOLD missing —
     * no error, no empty string, just the one number an approver needs in order to know whether
     * their own click is the decisive one. The reverse, a translation naming a placeholder the
     * caller never passes, prints the literal `:required` to the reader.
     */
    public function test_placeholders_survive_translation(): void
    {
        $arabic = $this->map(self::ARABIC);
        $problems = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $arabic)) {
                continue;       // reported by the test above
            }

            preg_match_all('/:([a-z_]+)/', $key, $english);
            preg_match_all('/:([a-z_]+)/', (string) $arabic[$key], $translated);

            $want = array_unique($english[1]);
            $have = array_unique($translated[1]);

            sort($want);
            sort($have);

            if ($want !== $have) {
                $problems[] = $key . ' — expects ' . json_encode($want)
                    . ', translation has ' . json_encode($have);
            }
        }

        $this->assertSame([], $problems, implode("\n  ", $problems));
    }

    /**
     * PREMISE FOR THE CASE ABOVE: the desk really does interpolate, so the placeholder case is not
     * vacuous on a screen made entirely of literal sentences.
     */
    public function test_premise_the_desk_interpolates_at_least_one_string(): void
    {
        $interpolating = array_filter(
            $this->translatableStrings(),
            static fn (string $key): bool => (bool) preg_match('/:[a-z_]+/', $key)
        );

        $this->assertNotSame([], $interpolating,
            'no string on this screen carries a placeholder, so test_placeholders_survive_translation '
            . 'cannot fail and is not evidence.');
    }
}
