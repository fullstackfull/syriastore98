<?php

namespace Tests\Unit\Ui;

use App\Support\Html\DocumentDirection;
use Tests\TestCase;

/**
 * J197 / GAP-662 — the one place this repository answers "which way does this document run".
 * =================================================================================================
 *
 * WHY THIS CLASS IS PINNED AT ALL. Nine standalone payment documents and one storefront layout each
 * write `lang` and `dir` from it, and the repository already held SEVEN different spellings of the
 * same question before it existed. A tenth copy is the duplicated-figure hazard in markup: ten
 * places to get wrong and nothing comparing them.
 *
 * AND THE CASE THIS FILE EXISTS FOR IS THE FALLBACK, because that is the one the captures caught.
 * The first version fell back to the application locale in `lang()` and NOT in `dir()`, so the five
 * documents with no language variable in scope rendered `lang="ar" dir="ltr"` — a page announcing
 * itself Arabic and laying out left to right, which is the exact defect `J197` is about,
 * reintroduced by the fix for it. Measured in `measure-payment-document-mode.cjs`: 5 of 9 Arabic
 * captures computed `direction: ltr` with `htmlLang: ar`. No source assertion about the attributes
 * being PRESENT could have seen it, which is why the owner asked for captures.
 */
class DocumentDirectionTest extends TestCase
{
    /* ============================================================ the language set ============= */

    /**
     * PREMISE: the right-to-left set is exactly the right-to-left languages the PRODUCT SHIPS.
     *
     * `resources/lang/language.json` is the shipped list. If a right-to-left language is added
     * there, this fails until `RTL_LANGUAGES` is updated — which is the whole reason the set is a
     * measured one rather than a list of every right-to-left script in the world. `fa` and `ur` are
     * deliberately absent: a language the application cannot select cannot be the one a page
     * renders in, and a reader of the constant would otherwise not know whether it describes the
     * product or an aspiration.
     */
    public function test_premise_the_rtl_set_is_exactly_the_shipped_rtl_languages(): void
    {
        $shipped = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/resources/lang/language.json'),
            true
        );

        $this->assertIsArray($shipped);
        $this->assertGreaterThan(10, count($shipped),
            'the shipped language list is shorter than the product has, so this premise is '
            . 'measuring something else.');

        /* The right-to-left languages among the shipped ones, by NAME rather than by code, because
           a code is what this test is about and would make the assertion circular. */
        $expected = [];
        foreach ($shipped as $code => $name) {
            if (in_array($name, ['Arabic', 'Hebrew', 'Persian', 'Urdu', 'Farsi'], true)) {
                $expected[] = strtolower((string) $code);
            }
        }

        sort($expected);
        $actual = DocumentDirection::RTL_LANGUAGES;
        sort($actual);

        $this->assertSame($expected, $actual, sprintf(
            'the shipped right-to-left languages are [%s] and DocumentDirection::RTL_LANGUAGES is '
            . '[%s]. A shipped right-to-left language that is not in the constant renders left to '
            . 'right on every payment document; one in the constant that is not shipped is a claim '
            . 'about a language the application cannot select.',
            implode(', ', $expected), implode(', ', $actual)
        ));
    }

    /* ================================================================ dir() ==================== */

    /** @dataProvider rtlCodes */
    public function test_a_right_to_left_language_is_rtl(string $code): void
    {
        $this->assertTrue(DocumentDirection::isRtl($code), $code . ' is not read as right to left.');
        $this->assertSame('rtl', DocumentDirection::dir($code));
    }

    public static function rtlCodes(): array
    {
        return [
            'arabic' => ['ar'],
            'hebrew' => ['he'],
            /* A REGION SUBTAG IS DROPPED, NOT MATCHED, so a region nobody thought of cannot make an
               Arabic page render left to right. Both separators, because a `lang` attribute uses a
               hyphen and a PHP locale an underscore, and this codebase writes both. */
            'arabic with a hyphenated region' => ['ar-SA'],
            'arabic with an underscored region' => ['ar_SY'],
            'hebrew with a region' => ['he-IL'],
            'uppercase' => ['AR'],
            'padded' => ['  ar  '],
        ];
    }

    /** @dataProvider ltrCodes */
    public function test_everything_else_is_ltr(string $code): void
    {
        $this->assertFalse(DocumentDirection::isRtl($code));
        $this->assertSame('ltr', DocumentDirection::dir($code));
    }

    public static function ltrCodes(): array
    {
        return [
            'english' => ['en'],
            'french' => ['fr'],
            'brazilian portuguese' => ['pt-br'],
            /* NEAR MISSES, so the comparison is on the subtag and not a substring: a code that
               merely CONTAINS `ar` or `he` is not Arabic or Hebrew. `he` is a substring of five
               shipped languages' names and `ar` of three codes. */
            'a code containing ar' => ['mar'],
            'a code containing he' => ['zhe'],
            'a code starting with ar but longer' => ['arn'],
            'japanese' => ['ja'],
        ];
    }

    /* ======================================================== the fallback, both halves ======== */

    /**
     * A NULL OR EMPTY LANGUAGE FALLS BACK TO THE APPLICATION LOCALE — IN BOTH ATTRIBUTES.
     *
     * This is the case the captures caught and it is asserted on `dir` and `lang` TOGETHER, because
     * the defect was that the two disagreed. Asserting either alone reproduces the bug: `lang`
     * alone was always right and `dir` alone was always `ltr`.
     *
     * @dataProvider emptyArguments
     */
    public function test_an_absent_language_takes_the_application_locale_in_both_attributes($argument): void
    {
        $was = app()->getLocale();

        try {
            app()->setLocale('ar');

            $this->assertSame('rtl', DocumentDirection::dir($argument), sprintf(
                'with the application locale `ar` and %s passed, dir() answered ltr. That is the '
                . 'defect J197 is about: the five payment documents with no language variable in '
                . 'scope pass exactly this, and they rendered `lang="ar" dir="ltr"`.',
                var_export($argument, true)
            ));
            $this->assertSame('ar', DocumentDirection::lang($argument));

            app()->setLocale('en');

            $this->assertSame('ltr', DocumentDirection::dir($argument));
            $this->assertSame('en', DocumentDirection::lang($argument));
        } finally {
            app()->setLocale($was);
        }
    }

    public static function emptyArguments(): array
    {
        return ['null' => [null], 'empty string' => [''], 'whitespace' => ['   ']];
    }

    /** An EXPLICIT language always wins over the application locale. */
    public function test_an_explicit_language_beats_the_application_locale(): void
    {
        $was = app()->getLocale();

        try {
            app()->setLocale('en');

            $this->assertSame('rtl', DocumentDirection::dir('ar'),
                'an explicit `ar` was overridden by the English application locale, so a document '
                . 'that knows its own language cannot state it.');
            $this->assertSame('ar', DocumentDirection::lang('ar'));

            app()->setLocale('ar');

            $this->assertSame('ltr', DocumentDirection::dir('en'));
            $this->assertSame('en', DocumentDirection::lang('en'));
        } finally {
            app()->setLocale($was);
        }
    }

    /* =============================================================== lang() ==================== */

    /** The `lang` attribute is a BCP-47-shaped tag: underscores become hyphens. */
    public function test_an_underscored_locale_becomes_a_hyphenated_language_tag(): void
    {
        $this->assertSame('pt-BR', DocumentDirection::lang('pt_BR'),
            'an HTML `lang` attribute uses hyphens; a PHP locale may use an underscore, and '
            . '`pt_BR` is not a language tag. The theme layouts do the same replacement.');
        $this->assertSame('pt-br', DocumentDirection::lang('pt-br'),
            'the shipped spelling is already hyphenated and must pass through unchanged.');
        $this->assertSame('ar-SY', DocumentDirection::lang('ar_SY'));
    }

    /**
     * AN EMPTY ANSWER BECOMES `en`, NOT `lang=""`.
     *
     * `lang=""` means "unknown language" to a user agent, which is a different and worse statement
     * than naming the default: a screen reader with no language announced reads with whatever voice
     * it last had, on a card-entry form.
     */
    public function test_an_unresolvable_language_is_named_rather_than_left_empty(): void
    {
        $was = app()->getLocale();

        try {
            app()->setLocale('');

            $this->assertSame('en', DocumentDirection::lang(null));
            $this->assertSame('en', DocumentDirection::lang(''));
            $this->assertSame('ltr', DocumentDirection::dir(null),
                'with no resolvable language the direction must be the browser default rather '
                . 'than an empty attribute.');
        } finally {
            app()->setLocale($was);
        }
    }

    /* ======================================================== the settings-bag variant ========= */

    /**
     * `dirFromSetting()` — for the one document handed the panel's appearance bag rather than a
     * language code (`plans/Powertranz-planpayment`), which picks its STYLESHEET from the same bag.
     *
     * Taking its direction from anywhere else would let the two disagree: a right-to-left
     * stylesheet on a left-to-right document, or the reverse.
     */
    public function test_the_setting_variant_reads_the_flag_the_stylesheet_is_picked_from(): void
    {
        $this->assertSame('rtl', DocumentDirection::dirFromSetting(['SITE_RTL' => 'on']));
        $this->assertSame('ltr', DocumentDirection::dirFromSetting(['SITE_RTL' => 'off']));

        /* `currantLang` is consulted too, so a bag assembled by something other than
           PanelAppearance::forHandoffPage() (which already forces SITE_RTL on for ar/he) still
           answers correctly rather than silently left-to-right. */
        $this->assertSame('rtl', DocumentDirection::dirFromSetting(['currantLang' => 'ar']));
        $this->assertSame('ltr', DocumentDirection::dirFromSetting(['currantLang' => 'en']));

        $this->assertSame('ar', DocumentDirection::langFromSetting(['currantLang' => 'ar']));
    }

    /**
     * A NULL OR EMPTY BAG DOES NOT THROW, AND FALLS BACK THE SAME WAY.
     *
     * The view reads `$setting ?? null`: GAP-663 records that the handler did not always pass the
     * bag at all, and every read in that view is `isset`-guarded for exactly that reason.
     */
    public function test_an_absent_settings_bag_falls_back_to_the_application_locale(): void
    {
        $was = app()->getLocale();

        try {
            app()->setLocale('ar');

            $this->assertSame('rtl', DocumentDirection::dirFromSetting(null),
                'with no settings bag at all the document must still take the locale\'s direction '
                . '-- the handler did not always pass the bag (GAP-663), and an Arabic merchant '
                . 'would otherwise get a left-to-right plan payment form.');
            $this->assertSame('rtl', DocumentDirection::dirFromSetting([]));
            $this->assertSame('ar', DocumentDirection::langFromSetting(null));
        } finally {
            app()->setLocale($was);
        }
    }

    /** Only the exact stored `on` is right to left, as every other reader of the flag has it. */
    public function test_the_flag_is_compared_as_the_database_stores_it(): void
    {
        foreach (['', '0', '1', 'yes', 'ON', 'true'] as $value) {
            $this->assertSame('ltr', DocumentDirection::dirFromSetting(['SITE_RTL' => $value]),
                sprintf('SITE_RTL = %s was read as right to left. Every other reader of this flag '
                    . 'compares it with the exact string `on`, and two readers that disagree about '
                    . 'what the row means is how a stylesheet and a direction drift apart.',
                    var_export($value, true)));
        }
    }
}
