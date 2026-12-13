<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * `INV-002` — ONE TRANSLATION KEY CARRIED TWO MEANINGS, AND THE ARABIC COULD ONLY BE RIGHT FOR ONE.
 * =================================================================================================
 *
 * WHAT WAS WRONG. `__('Release')` was rendered in exactly two places in this repository:
 *
 *   `resources/views/platform/release_notes.blade.php`  a table column for a software RELEASE
 *   `resources/views/stock_hold/index.blade.php`        the button that FREES reserved units
 *
 * `resources/lang/ar.json` translates `Release` as **الإصدار**, which is the version/issue sense and
 * is correct on the release-notes table. On the stock button an Arabic-reading merchant was shown
 * the word for *"the version"* on the only control that ends a reservation — so the action a
 * merchant takes to free stock they want to sell was labelled with a noun from a different domain.
 *
 * WHY THE EXISTING INSTRUMENTS COULD NOT SEE IT.
 * `TranslationFileIntegrityTest::test_no_action_label_carries_the_translation_of_a_different_action`
 * compares TWO KEYS whose translations collide. This is the other shape: ONE key, two renderers,
 * two intents — nothing collides, and the translation is right where the key was first used. A
 * census over keys cannot find a defect that lives in a key's SECOND call site.
 *
 * THE FIX IS A SPLIT, NOT A RETRANSLATION. `Release` keeps its meaning and its Arabic for the
 * release-notes table; the stock button renders `Release the units`, whose Arabic is **إلغاء
 * الحجز**. The admin Flutter app prints the same phrase from its own `release_reservation` entry,
 * so the phone and the browser describe one action identically in both languages — which is the
 * reason this is a parity test and not only a localisation one.
 *
 * THE BLADE IS READ WITH ITS COMMENTS STRIPPED, AND THAT IS NOT PRECAUTION: the comment this fix
 * added to that view EXPLAINS the defect and therefore contains the literal `__('Release')`. A
 * naive `str_contains` over the raw file would report the defect as still present — the
 * census-reads-comments trap CLAUDE.md records, arriving inside the change that was documenting it.
 *
 * @see \Tests\Unit\Localisation\TranslationFileIntegrityTest::test_the_repaired_action_labels_hold_their_corrected_values
 */
final class StockHoldReleaseLabelTest extends TestCase
{
    private const STOCK_VIEW = 'resources/views/stock_hold/index.blade.php';

    private const NOTES_VIEW = 'resources/views/platform/release_notes.blade.php';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * A Blade file with every `{{-- --}}` comment removed.
     *
     * NON-GREEDY AND `s`, so a multi-line comment is one match and two comments are not joined
     * into one. The same shape `Tests\Support\StripsSourceComments` uses for PHP, written out here
     * because that trait tokenises PHP and a Blade comment is not a PHP token.
     */
    private function bladeWithoutComments(string $relativePath): string
    {
        $source = file_get_contents($this->root() . '/' . $relativePath);

        $this->assertIsString($source, $relativePath . ' is not readable.');

        $stripped = preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        $this->assertIsString($stripped, 'The Blade comment strip failed on ' . $relativePath);

        return $stripped;
    }

    public function test_the_stock_release_button_does_not_share_a_key_with_the_release_notes_table(): void
    {
        $view = $this->bladeWithoutComments(self::STOCK_VIEW);

        $this->assertStringNotContainsString(
            "__('Release')",
            $view,
            "The reserved-stock release button is back on the shared `Release` key, whose Arabic "
            . "is \"الإصدار\" -- a software VERSION. An Arabic-reading merchant then sees that word "
            . 'on the only control that frees reserved stock. Use `Release the units`.'
        );

        $this->assertStringContainsString(
            "__('Release the units')",
            $view,
            'The reserved-stock release button no longer renders its own key, so whatever it '
            . 'renders now has not been checked in Arabic.'
        );
    }

    /**
     * THE STRIP IS NOT HIDING THE THING IT IS STRIPPING. A comment-blind assertion would pass on a
     * file that still carried the defect, so the premise is asserted: the raw file DOES contain
     * the literal (in the explanatory comment) and the stripped one does not.
     */
    public function test_the_comment_strip_is_what_makes_the_assertion_meaningful(): void
    {
        $raw = file_get_contents($this->root() . '/' . self::STOCK_VIEW);

        $this->assertIsString($raw);
        $this->assertStringContainsString(
            "__('Release')",
            $raw,
            'The explanatory comment that names the shared key has gone from the view, so the '
            . 'next reader has no record of why this button has a key of its own.'
        );
        $this->assertStringNotContainsString(
            "__('Release')",
            $this->bladeWithoutComments(self::STOCK_VIEW)
        );
    }

    /**
     * THE OTHER RENDERER KEEPS THE KEY AND THE MEANING. Splitting a key is only correct if the
     * original still describes its original site; a rename there would have been a second defect.
     */
    public function test_the_release_notes_table_still_uses_the_version_key(): void
    {
        $this->assertStringContainsString(
            "__('Release')",
            $this->bladeWithoutComments(self::NOTES_VIEW),
            'The release-notes column no longer uses `Release`, so the Arabic "الإصدار" that is '
            . 'CORRECT there may now be orphaned.'
        );
    }

    /**
     * BOTH LANGUAGE FILES CARRY THE NEW KEY, and the English one is not optional: `ar.json` may
     * declare no key `en.json` does not, which `TranslationFileIntegrityTest` ratchets at zero.
     *
     * @dataProvider languageFileProvider
     */
    public function test_the_new_key_is_declared_in_both_language_files(string $file, string $expected): void
    {
        $decoded = json_decode(
            (string) file_get_contents($this->root() . '/resources/lang/' . $file),
            true
        );

        $this->assertIsArray($decoded, $file . ' is not valid JSON.');

        $this->assertArrayHasKey(
            'Release the units',
            $decoded,
            $file . ' does not declare the reserved-stock button\'s key, so it renders as the raw '
            . 'English phrase.'
        );

        $this->assertSame($expected, $decoded['Release the units']);

        $this->assertArrayHasKey(
            'Release',
            $decoded,
            $file . ' no longer declares `Release`, which the release-notes table still renders.'
        );
    }

    /** @return array<string, array{string, string}> */
    public static function languageFileProvider(): array
    {
        return [
            'arabic' => ['ar.json', 'إلغاء الحجز'],
            'english' => ['en.json', 'Release the units'],
        ];
    }
}
