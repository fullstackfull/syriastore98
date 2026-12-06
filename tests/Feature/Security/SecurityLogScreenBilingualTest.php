<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;

/**
 * `P01-F7` — THE SECURITY LOG SCREEN IN BOTH LANGUAGES AND BOTH DIRECTIONS.
 * =================================================================================================
 *
 * The product is bilingual Arabic (RTL) and English (LTR), so a screen is not delivered until it
 * reads in both. Three things are asserted here and each has produced a real defect somewhere in
 * this repository:
 *
 *   THE ARABIC IS A TRANSLATION, NOT A KEY. A missing catalogue entry renders the English key with
 *   no error at all, so an Arabic page silently reads English. Asserted on real Arabic values from
 *   this screen, including the sentence that says it is a reader rather than an alert — which is the
 *   one an operator must not misread in either language.
 *
 *   THE DIRECTION IS THE DOCUMENT'S AND THE MACHINE TEXT IS PINNED AGAINST IT. `layouts/app.blade.php`
 *   takes `dir` from the `SITE_RTL` SETTING, not from the locale, and this screen prints log
 *   messages, JSON context, timestamps and file names — none of which is prose in either language.
 *   In an RTL document a bidirectional run reorders a host name, an id or a bracket and changes what
 *   the operator reads, so every such run carries `dir="ltr"` and that is asserted on a rendered
 *   RTL page rather than inferred from the source.
 *
 *   SEVERITY IS A WORD, NOT A COLOUR (WCAG 1.4.1). `Critical` and `Warning` are asserted as text in
 *   both catalogues, so the badge's tone only repeats what the row already says.
 */
class SecurityLogScreenBilingualTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/platform/security-log';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/security-log-bilingual-' . bin2hex(random_bytes(6)));
        mkdir($this->directory, 0755, true);

        /* A real pair of records, so the table, the context block and the badges all render. The
           context carries a bracket and a host: exactly the runs that reorder in an RTL document. */
        file_put_contents($this->directory . '/laravel-2026-12-05.log', implode("\n", [
            '[2026-12-05 08:00:00] production.WARNING: Gateway reference refused {"store_id":7,"host":"shop.example.com"}',
            '[2026-12-05 09:30:00] production.CRITICAL: Settlement reconciler failed {"leg":3}',
            '',
        ]));

        config()->set('logging.default', 'stack');
        config()->set('logging.channels.stack.channels', ['daily']);
        config()->set('logging.channels.daily.path', $this->directory . '/laravel.log');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * THE LOCALE COMES FROM `users.language`, NOT FROM `app()->setLocale()`, and the first version
     * of this file got that wrong: `setLocale('ar')` before the request rendered `lang="en"`,
     * because the request passes through `SetLocate`, which resolves the locale from the
     * PRINCIPAL. The mechanism is `OperatorPlatformScreensAreBilingualTest::operator()`'s, reused
     * rather than re-derived — `User` is `Cachable` and several handlers read the operator through
     * `Cache::remember('admin_details', …)`, so a fixture without both flushes is served the
     * pre-fixture row and the page renders in the other language.
     *
     * `APP_DEBUG` OFF: with it on the debug bar injects its own badges into the markup, which is
     * the control `CLAUDE.md` names for any measurement over a rendered admin page.
     *
     * WHITESPACE COLLAPSED AND `strip_tags()` NOT USED: the merchant layout inlines scripts with
     * bare `<` comparisons, each of which `strip_tags()` reads as a tag opening, discarding
     * everything to the next `>` — measured at 80,007 bytes becoming 18,679 and silently inverting
     * an ABSENCE assertion.
     */
    private function render(string $language): string
    {
        config(['app.debug' => false]);

        $operator = $this->makePlatformAdmin(['language' => $language]);
        $this->makeStore($operator, ['default_language' => $language]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $response = $this->actingAs(User::find($operator->id))->get(self::URI);

        $this->assertSame(200, $response->getStatusCode(), 'the screen did not render in ' . $language);

        $body = (string) preg_replace('/\s+/', ' ', (string) $response->getContent());

        $this->assertStringContainsString(
            'lang="' . $language . '"',
            $body,
            'premise: the page did not declare ' . $language . ', so every assertion below is '
            . 'measuring the wrong language. The locale comes from `users.language` through '
            . '`SetLocate`, not from `app()->setLocale()`.'
        );

        return $body;
    }

    #[Test]
    public function test_the_english_page_reads_in_english_and_shows_the_records(): void
    {
        $body = $this->render('en');

        foreach ([
            'Security log',
            'This is a reader, not an alert',
            'Where these lines come from',
            'Gateway reference refused',
            'Settlement reconciler failed',
            'Critical',
            'Warning',
        ] as $expected) {
            $this->assertStringContainsString($expected, $body, 'missing from the English page: ' . $expected);
        }
    }

    #[Test]
    public function test_the_arabic_page_reads_in_arabic_rather_than_rendering_the_english_keys(): void
    {
        $body = $this->render('ar');

        $catalogue = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([
            'Security log',
            'Where these lines come from',
            'Security events',
            'Severity',
            'Critical',
            'Warning',
            'Retention',
            'This is a reader, not an alert: opening this page is the only way anybody learns what is on it. Who is notified, at what threshold and how quickly is still an open decision, so do not treat an empty list as confirmation that somebody would have been told.',
        ] as $key) {
            $this->assertArrayHasKey($key, $catalogue, 'ar.json has no entry for: ' . $key);

            $arabic = (string) $catalogue[$key];

            $this->assertNotSame($key, $arabic, 'ar.json carries the English string for: ' . $key);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic, 'not Arabic: ' . $key);
            $this->assertStringContainsString($arabic, $body, 'the Arabic page did not render: ' . $key);
        }

        /* The English sentence must be GONE, not merely accompanied — an Arabic page carrying both
           is a half-translated screen, which reads as a bug rather than as a language. */
        $this->assertStringNotContainsString('Where these lines come from', $body);
        $this->assertStringNotContainsString('This is a reader, not an alert', $body);
    }

    #[Test]
    public function test_on_a_right_to_left_page_the_machine_text_is_still_pinned_left_to_right(): void
    {
        $body = $this->render('ar');

        $this->assertStringContainsString(
            'dir="rtl"',
            $body,
            'premise: the document did not render right-to-left, so this case proves nothing about '
            . 'direction.'
        );

        /* AND THE ENGLISH PAGE IS NOT RTL, or `dir="rtl"` above is a constant rather than a
           measurement. */
        $this->assertStringNotContainsString('dir="rtl"', $this->render('en'));

        /* THE RUNS, each asserted with the value beside the attribute so a stray `dir="ltr"`
           somewhere else on the page cannot satisfy this. */
        foreach ([
            'Gateway reference refused',
            'Settlement reconciler failed',
            '2026-12-05 09:30:00',
            'laravel-2026-12-05.log',
        ] as $machineText) {
            $this->assertMatchesRegularExpression(
                '/dir="ltr"[^<]*>\s*' . preg_quote($machineText, '/') . '/',
                $body,
                'On an RTL page this is not pinned left-to-right, so a bidirectional run can '
                . 'reorder it and change what the operator reads: ' . $machineText
            );
        }
    }
}
