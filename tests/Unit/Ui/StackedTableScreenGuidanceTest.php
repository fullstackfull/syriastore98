<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * P02-I3 / P02-I6 residual — the four screens `P2.5-TBL-RESIDUAL` brought into the table system,
 * and what was still wrong with them once they were styled.
 * =================================================================================================
 *
 * `P02-I3` ("helpful empty states") is `VERIFIED COMPLETE`, and correctly: `dataTableEmptyState()`
 * is wired into `buildDataTable()`, so the empty state reaches every table from one shared helper.
 * **THAT HELPER ONLY REACHES TABLES THAT GO THROUGH `<x-datatable>`.** The screens whose tables are
 * hand-written got none of it — which is the same blind spot `P2.5-TBL-RESIDUAL` found for the
 * table STYLING, one layer up, and it is why a styled screen is not a finished one.
 *
 * `P02-I3`'s own requirement is the bar: *"Every list and panel has an empty state saying what to
 * do next, not merely that there is nothing."* Measured against it:
 *
 *   theme_analytic        `<h6 class="text-center">{{ __('No Data found') }}</h6>` in a `<td>`.
 *                         TWO defects in one element. It says only that there is nothing; and it
 *                         is a MESSAGE RENDERED AS A HEADING, so it entered the document outline
 *                         of a reports screen and a screen reader's heading list. That is the
 *                         defect `dashboard.blade.php`'s own comment records being fixed for its
 *                         table cells — *"A TABLE CELL'S VALUE IS NOT A HEADING"* — arriving in
 *                         the empty branch of a different table.
 *   delivery-syria        `No parcels found.` and `No wallet balance is available.`, both bare
 *                         sentences, in a list and a panel respectively.
 *   analytics             `<p>You have no scheduled exports.</p>` — directly ABOVE the form that
 *                         creates one, which is the thing to do next and was not said.
 *   kyc/access-log        ALREADY on `<x-ss.empty>`. Measured before editing anything, and it is
 *                         the reason this file names four screens and changes three.
 *
 * AND THE BIGGER FINDING IS BILINGUAL, NOT VISUAL. `resources/views/delivery-syria/index.blade.php`
 * declares 28 translation keys and **NINE of them were absent from `ar.json`** — `Balance`,
 * `Parcels`, `parcels`, `Awaiting Transfer`, `Transferred`, `Tracking ID`, `Delivery Charge`,
 * `No parcels found.` and `No wallet balance is available.` — so an Arabic merchant read the
 * parcels table's headers, both of its tab labels and its pagination count in English. The other
 * four screens measured 0 missing.
 *
 * **NOTHING CAUGHT IT BECAUSE OF WHERE THE RATCHET LOOKS.** `ArabicUiCoverageTest::SURFACES` is a
 * list of globs, and `delivery-syria/`, `theme_analytic.blade.php` and `analytics/` are not in it.
 * That file's own docblock already records this failure mode twice — once for
 * `product/partials/*`, once for `customer/*` — and says it plainly: *"A coverage test is only as
 * wide as its list, which is the one way this kind of check quietly stops working."* The list is
 * widened by this slice, which is why the premise case below asserts the widening and not only
 * the translations: a test that merely added nine keys would leave the tenth to the same silence.
 */
class StackedTableScreenGuidanceTest extends TestCase
{
    use StripsSourceComments;

    private const ROOT = __DIR__ . '/../../../';

    /** The three empty branches this slice moves onto the component, and the one already there. */
    private const SCREENS = [
        'resources/views/theme_analytic.blade.php',
        'resources/views/delivery-syria/index.blade.php',
        'resources/views/analytics/index.blade.php',
        'resources/views/kyc/access-log.blade.php',
    ];

    /** The nine an Arabic merchant was reading in English, plus this slice's four new sentences. */
    private const REQUIRED_KEYS = [
        'Balance',
        'Parcels',
        'parcels',
        'Awaiting Transfer',
        'Transferred',
        'Tracking ID',
        'Delivery Charge',
        'No parcels found.',
        'No wallet balance is available.',
        'A parcel appears here once an order is handed to Delivery Syria. Use the two tabs above to switch between parcels awaiting transfer and those already transferred.',
        'A balance appears here once Delivery Syria has settled a collected-on-delivery payment to your account.',
        'Visits are recorded once your storefront is published and a shopper opens it. Figures appear here the next time this page is loaded.',
        'Use the form below to have this report e-mailed to you on a schedule.',
    ];

    private function source(string $relative): string
    {
        $path = self::ROOT . $relative;
        $this->assertFileExists($path, "premise: {$relative} exists");

        return $this->sourceWithoutComments($path);
    }

    /** @return array<string,string> */
    private function lang(string $locale): array
    {
        $path = self::ROOT . "resources/lang/{$locale}.json";
        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, "premise: {$locale}.json is valid JSON");

        return $decoded;
    }

    // =============================================================================================
    //  THE EMPTY STATES
    // =============================================================================================

    /** @dataProvider screens */
    public function test_the_screens_empty_branch_is_on_the_design_systems_component(string $view): void
    {
        $source = $this->source($view);

        $this->assertStringContainsString('<x-ss.empty', $source,
            "{$view} renders a list or a panel whose empty branch is hand-written markup. "
            . '`dataTableEmptyState()` reaches only tables that go through `<x-datatable>`, so a '
            . 'hand-written table gets none of P02-I3 — and P02-I3 asks for an empty state that '
            . 'says what to do NEXT, not one that says there is nothing');
    }

    public static function screens(): array
    {
        $out = [];
        foreach (self::SCREENS as $view) {
            $out[$view] = [$view];
        }

        return $out;
    }

    /**
     * AN EMPTY-STATE MESSAGE IS NOT A HEADING, and this is the half a screenshot cannot show.
     * `theme_analytic` rendered `No Data found` as an `<h6>`, which put it in the document outline
     * of a reports screen and in a screen reader's heading list, between the real headings. The
     * component renders the same sentence as `<p class="ss-empty__title">`.
     */
    public function test_no_screen_renders_an_empty_state_message_as_a_heading(): void
    {
        foreach (self::SCREENS as $view) {
            $source = $this->source($view);

            preg_match_all('/<h[1-6]\b[^>]*>(.*?)<\/h[1-6]>/is', $source, $m);

            foreach ($m[1] as $i => $inner) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(No\s|no\s)[^<]*\b(found|available|yet|empty)\b/',
                    $inner,
                    "{$view} renders an absence as a heading ({$m[0][$i]}). A message is not a "
                    . 'heading: it enters the document outline and a screen reader\'s heading '
                    . 'list, which is the defect `dashboard.blade.php` records fixing for its '
                    . 'table cells. Use `<x-ss.empty>`, whose title is a paragraph'
                );
            }
        }
    }

    /**
     * THE COMPONENT'S TITLE AND BODY MUST BE TRANSLATED CALLS, not literals. A literal would
     * render English on the Arabic page while satisfying every assertion above — and would be
     * invisible to `ArabicUiCoverageTest` too, which scans for `__()` keys.
     */
    public function test_every_empty_state_string_goes_through_the_translator(): void
    {
        foreach (self::SCREENS as $view) {
            $source = $this->source($view);

            preg_match_all('/<x-ss\.empty\b.*?(?:\/>|<\/x-ss\.empty>)/s', $source, $m);

            $this->assertNotSame([], $m[0], "premise: {$view} renders no `<x-ss.empty>` to read");

            foreach ($m[0] as $tag) {
                preg_match_all('/\b(?::?)(title|body)="([^"]*)"/', $tag, $attrs, PREG_SET_ORDER);

                $this->assertNotSame([], $attrs,
                    "{$view}: an `<x-ss.empty>` carries neither a title nor a body: {$tag}");

                foreach ($attrs as [, $name, $value]) {
                    $this->assertMatchesRegularExpression('/^\s*__\(/', $value,
                        "{$view}: `<x-ss.empty>`'s `{$name}` is `{$value}`, which does not go "
                        . 'through `__()`, so it renders English under `lang="ar"`');
                }
            }
        }
    }

    // =============================================================================================
    //  THE BILINGUAL HALF
    // =============================================================================================

    public function test_every_string_these_screens_use_is_in_both_language_files(): void
    {
        $en = $this->lang('en');
        $ar = $this->lang('ar');

        foreach (self::REQUIRED_KEYS as $key) {
            $this->assertArrayHasKey($key, $en,
                "`{$key}` is missing from en.json. Laravel falls back to the key, so English "
                . 'renders either way — but `TranslationFileIntegrityTest` requires every Arabic '
                . 'key to exist in English, so a translation with no English entry is refused');

            $this->assertArrayHasKey($key, $ar,
                "`{$key}` is missing from ar.json, so an Arabic merchant reads it in English. "
                . 'Seven of these are the parcels table\'s own headers and tab labels on '
                . '/delivery-syria');

            $this->assertNotSame($key, $ar[$key],
                "`{$key}` is present in ar.json with the ENGLISH string as its value, which "
                . 'passes a key-existence check and renders English on the page');
        }
    }

    /**
     * PREMISE AND POINT: the ratchet that should have caught the nine now covers these screens.
     * Without this the slice fixes nine strings and leaves the tenth to the same silence, which
     * is the failure mode `ArabicUiCoverageTest`'s own docblock records twice already.
     */
    public function test_the_arabic_coverage_ratchet_now_covers_these_screens(): void
    {
        /*
         * THE CONSTANT, NOT THE FILE, AND THE MUTATION HARNESS IS WHY. The first version read
         * `ArabicUiCoverageTest.php` as TEXT and asserted the glob appeared in it — and mutation 5
         * of `tests/Support/bin/mutate-p02i3-stacked-screen-guidance.py`, which COMMENTS THE GLOB
         * OUT, SURVIVED: `// 'resources/views/delivery-syria/*.blade.php',` still contains the
         * string. That is CLAUDE.md's "a census that reads comments can be satisfied by prose
         * about the thing it measures", arriving in the test written to stop the ratchet
         * narrowing. Reflection reads the list the ratchet actually iterates, so a commented-out
         * entry is simply not in it.
         */
        $surfaces = (new \ReflectionClass(\Tests\Unit\Merchant\ArabicUiCoverageTest::class))
            ->getConstant('SURFACES');

        $this->assertIsArray($surfaces,
            'premise: ArabicUiCoverageTest no longer declares a SURFACES constant, so this '
            . 'assertion is about a mechanism that has been replaced');
        $this->assertGreaterThan(20, count($surfaces),
            'premise: SURFACES holds only ' . count($surfaces) . ' globs, so the list has been '
            . 'restructured and the membership test below means something else');

        foreach ([
            'resources/views/delivery-syria/*.blade.php',
            'resources/views/analytics/*.blade.php',
            'resources/views/theme_analytic.blade.php',
            'resources/views/kyc/*.blade.php',
        ] as $glob) {
            $this->assertContains($glob, $surfaces,
                "ArabicUiCoverageTest::SURFACES does not cover `{$glob}`, so an untranslated "
                . 'string added to it tomorrow is invisible — which is exactly how nine of them '
                . 'survived on /delivery-syria');
        }
    }
}
