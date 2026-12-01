<?php

namespace Tests\Feature\Ui;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P02-D9` / `P02-I2` / `P02-I4` / `P02-I5` — THE GUIDANCE ON A RENDERED PAGE, IN BOTH LANGUAGES.
 * =================================================================================================
 *
 * `MerchantFormGuidanceCoverageTest` is a census over SOURCE, and a census over source is a census
 * of a different document than the merchant gets (CLAUDE.md §3). It answers "is the association
 * written", which is the coverage question; it cannot answer "does the sentence arrive, in the
 * merchant's own language, bound to the control, on the page the browser builds".
 *
 * So this file drives three of the newly covered forms through a real request as a real merchant,
 * reads the DOM, and asserts:
 *
 *   - the hint element is there with the id the control names, and the control names it — read
 *     from the parsed document, not by substring, because `aria-describedby` written into a
 *     Collective options array and written as a raw attribute are the same thing to a browser and
 *     two different strings to a grep;
 *   - its TEXT is the registry's sentence;
 *   - in Arabic it is the ARABIC sentence, not the English one. A translated label beside an
 *     English description is the half-done shape this slice could most easily have shipped: the
 *     key resolves, the markup is complete, and the description is in a language the merchant may
 *     not read.
 *
 * THE LOCALE IS SET THE WAY THE PRODUCT SETS IT, AND THE FIRST ATTEMPT WAS WRONG. `App::setLocale()`
 * before the request does nothing: `App\Http\Middleware\SetLocate` runs on every panel request and
 * calls `App::setLocale($lang)` itself, resolving `$lang` from the session, then the cookie, then
 * `auth()->user()->language`. So the English sentence came back on a run that claimed to be Arabic
 * -- a false NEGATIVE here, but the same mechanism would have produced a false POSITIVE if the
 * assertion had been the other way round. The merchant's own `language` column is what this sets,
 * because that is what the product reads.
 */
class MerchantFormGuidanceRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** [route, permissions, field, the English sentence] */
    private const SCREENS = [
        'the tag form, newly covered' => [
            '/tag/create',
            ['Create Tag', 'Manage Tag'],
            'name',
            'Used to find this record in lists, filters and reports throughout your admin.',
        ],
        'the tax form, newly covered' => [
            '/taxes/create',
            ['Create Taxes', 'Manage Taxes'],
            'name',
            'Used to find this record in lists, filters and reports throughout your admin.',
        ],
        'the category form, newly covered' => [
            '/category/create',
            ['Create Product Category', 'Manage Product Category'],
            'name',
            'Used to find this record in lists, filters and reports throughout your admin.',
        ],
    ];

    private function open(string $path, array $permissions, string $locale = 'en'): string
    {
        [$merchant] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $merchant->language = $locale;
        $merchant->save();
        Session::forget('LANGUAGE');

        $response = $this->actingAs($merchant)->get($path);

        $this->assertSame(200, $response->getStatusCode(),
            $path . ' must render, or every assertion below is vacuous');

        return $response->getContent();
    }

    /** The control's own `aria-describedby`, and the text of what it points at, from the DOM. */
    private function describedText(string $html, string $field, string $what): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);

        $controls = $xpath->query('//*[@name="' . $field . '"][@aria-describedby]');

        $this->assertGreaterThan(0, $controls->length,
            $what . ': no control named `' . $field . '` carries an `aria-describedby` on this page, so '
            . 'nothing describes it to a screen reader.');

        $target = trim((string) $controls->item(0)->attributes->getNamedItem('aria-describedby')->nodeValue);

        $hints = $xpath->query('//*[@id="' . $target . '"]');

        $this->assertSame(1, $hints->length,
            $what . ': the control points at `' . $target . '`, which is not on the page exactly once. A '
            . 'dangling `aria-describedby` leaves the accessible description empty.');

        return [$target, trim((string) $hints->item(0)->textContent)];
    }

    public function test_the_help_reaches_the_merchant_bound_to_the_control_in_english(): void
    {
        foreach (self::SCREENS as $what => [$path, $permissions, $field, $sentence]) {
            [$target, $text] = $this->describedText($this->open($path, $permissions, 'en'), $field, $what);

            $this->assertSame($field . '-help', $target, $what . ': the id is not the field\'s own.');

            $this->assertStringContainsString($sentence, $text,
                $what . ': the description a screen reader would announce is not the registered '
                . 'sentence.');
        }
    }

    public function test_the_same_help_arrives_in_arabic_for_an_arabic_merchant(): void
    {
        $arabic = 'يُستخدم للعثور على هذا السجل في القوائم والمرشّحات والتقارير في لوحة التحكّم.';

        foreach (self::SCREENS as $what => [$path, $permissions, $field, $english]) {
            [, $text] = $this->describedText($this->open($path, $permissions, 'ar'), $field, $what);

            $this->assertStringContainsString($arabic, $text,
                $what . ': the Arabic sentence did not arrive.');

            $this->assertStringNotContainsString($english, $text,
                $what . ': the English sentence is still what the page shows. A translated label '
                . 'beside an English description names the control in one language for every '
                . 'merchant.');
        }
    }

    /**
     * THE HINT IS A `<p class="ss-field__hint">`, WHICH IS THE CONTRAST-DEFENDED CLASS.
     *
     * `public/css/store-syria-ds.css` carries `.ss-field__hint` in its host-override-defence list
     * precisely because the vendored dark stylesheet forces every paragraph to `#808191` with
     * `!important`, which measures 3.42:1 (`components/ss/field-help.blade.php` records it). This
     * slice adds no CSS and introduces no new hint class, so the contrast question for all 54 new
     * views is the one that class already answers — and this case asserts that premise rather than
     * leaving a reader to assume it.
     */
    public function test_every_new_hint_uses_the_contrast_defended_class(): void
    {
        foreach (self::SCREENS as $what => [$path, $permissions, $field]) {
            $html = $this->open($path, $permissions, 'en');

            $previous = libxml_use_internal_errors(true);
            $document = new \DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            $node = (new \DOMXPath($document))->query('//*[@id="' . $field . '-help"]')->item(0);

            $this->assertNotNull($node, $what . ': the hint is not on the page.');
            $this->assertSame('p', $node->nodeName, $what . ': the hint is not a paragraph.');
            $this->assertStringContainsString(
                'ss-field__hint',
                (string) $node->attributes->getNamedItem('class')->nodeValue,
                $what . ': the hint does not carry `ss-field__hint`, so the design system\'s '
                . 'host-override defence does not reach it and the vendored dark stylesheet wins.'
            );
        }
    }
}
