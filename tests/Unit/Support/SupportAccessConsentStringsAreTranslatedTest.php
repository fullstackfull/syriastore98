<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * EVERY STRING THE CONSENT SCREEN SHOWS A MERCHANT HAS AN ARABIC TRANSLATION.
 * =================================================================================================
 *
 * `SUPPORT-004` / `J30`. The same ratchet as `Tests\Unit\Kyc\KycStringsAreTranslatedTest`, pointed
 * at the surface that answer added, and here for the same reason: **a missing entry in
 * `resources/lang/ar.json` is the quietest possible failure.** `__('Allow this access')` with no
 * translation returns THE ENGLISH STRING, so the Arabic page renders, in the right direction, with
 * English words in it — HTTP 200, no error, no log line. `SupportAccessConsentScreenTest` would not
 * catch it either, because the page it renders is perfectly valid. Only a census of the keys can.
 *
 * AND THE STAKE IS HIGHER ON THIS PARTICULAR SCREEN THAN ON MOST. It is a CONSENT screen: the
 * merchant is being asked to hand over access to their own store's data, and
 * `SupportAccessGrants::request()` refuses a grant with no stated reason precisely because *"a
 * consent prompt with no reason is not informed consent"*. A prompt whose words the reader cannot
 * read is not informed consent either.
 *
 * MEASURED WHEN THIS LANDED: of the 34 `__()` strings across the view and the controller, **6
 * already had an Arabic entry and 28 did not**. All 28 were added in the same change — appended to
 * both maps with the existing order and every existing value left untouched, and the key arithmetic
 * checked in both directions (ar 5418 → 5446, en 5453 → 5481, 0 lost, 0 changed).
 *
 * COMMENTS ARE STRIPPED, and on this feature that is load-bearing rather than ceremonial: the view
 * and the controller both carry long comments quoting the strings and the config key they are
 * about. CLAUDE.md records eight occasions on which a census was satisfied — or broken — by prose
 * about the thing it measures, and this change produced the ninth on its first run (the
 * enforcement census in `SupportAccessConsentScreenTest`).
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that it is the terminology the
 * owner would choose. That is human review, and it is named as such in the handover rather than
 * implied by a green test.
 */
class SupportAccessConsentStringsAreTranslatedTest extends TestCase
{
    use StripsSourceComments;

    private const ARABIC = 'resources/lang/ar.json';

    /** The surfaces a merchant actually reads. */
    private const SOURCES = [
        'resources/views/support_access/consent.blade.php',
        'app/Http/Controllers/SupportAccessConsentController.php',
    ];

    /** @return list<string> */
    private function translatableStrings(): array
    {
        $found = [];

        foreach (self::SOURCES as $relative) {
            $code = $this->sourceWithoutComments($relative);

            preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $matches);

            foreach ($matches[1] as $literal) {
                $found[str_replace("\\'", "'", $literal)] = true;
            }
        }

        return array_keys($found);
    }

    /** @return array<string, string> */
    private function arabic(): array
    {
        $path = dirname(__DIR__, 3) . '/' . self::ARABIC;

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, self::ARABIC . ' is not valid JSON');

        return $decoded;
    }

    /** The census cannot pass by finding nothing. */
    public function test_the_census_finds_the_strings_it_is_about(): void
    {
        $strings = $this->translatableStrings();

        $this->assertGreaterThan(
            25,
            count($strings),
            'the walk found almost no translatable strings, so the assertions below would be vacuous'
        );

        $this->assertContains('Allow this access', $strings);
        $this->assertContains('Support access', $strings);
    }

    public function test_every_string_this_screen_shows_has_an_arabic_entry(): void
    {
        $arabic = $this->arabic();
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
            "These consent-screen strings have no Arabic translation, so the Arabic page renders them\n"
            . "in English with no error and no log line:\n  "
            . implode("\n  ", $missing)
            . "\n\nAdd each one to " . self::ARABIC . '.'
        );
    }

    /** And no entry is an empty string, which renders as nothing at all rather than as English. */
    public function test_no_arabic_entry_for_this_screen_is_empty(): void
    {
        $arabic = $this->arabic();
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
     * `__('last on :date', ['date' => ...])` with a translation that dropped `:date` renders "آخر
     * مرة في" and the date simply vanishes — no error, no empty string, just a missing fact on a
     * screen whose whole subject is when the access was used. The reverse, a translation naming a
     * placeholder the caller never passes, prints the literal `:date` to the reader.
     */
    public function test_placeholders_survive_translation(): void
    {
        $arabic = $this->arabic();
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
                $problems[] = $key . ' — expects ' . json_encode($want) . ', translation has ' . json_encode($have);
            }
        }

        $this->assertSame([], $problems, implode("\n  ", $problems));
    }

    /**
     * THE ARABIC IS ARABIC. A census that only checks a key EXISTS passes against a map whose
     * values were pasted from the English column, which is what an automated "translation" pass
     * produces and which is indistinguishable from no translation at all on the page.
     *
     * `Store Syria` and `:date` are the product name and a placeholder and are expected to remain
     * Latin inside an otherwise Arabic sentence, so the test is "contains Arabic script" rather
     * than "contains no Latin".
     */
    public function test_the_arabic_entries_are_not_the_english_pasted_across(): void
    {
        $arabic = $this->arabic();
        $problems = [];

        foreach ($this->translatableStrings() as $key) {
            if (! array_key_exists($key, $arabic)) {
                continue;
            }

            $value = (string) $arabic[$key];

            if (preg_match('/\p{Arabic}/u', $value) !== 1) {
                $problems[] = $key . ' — the translation "' . $value . '" carries no Arabic script';
            }
        }

        sort($problems);

        $this->assertSame([], $problems, implode("\n  ", $problems));
    }
}
