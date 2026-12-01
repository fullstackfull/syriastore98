<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE OPERATOR'S SUPPORT-ACCESS DESK IN FOUR COMBINATIONS: ar/rtl and en/ltr, light and dark.
 * =================================================================================================
 *
 * `SUPPORT-005` / `SUPPORT-004`. The brief for every UI change in this repository is *both
 * directions, both themes, contrast-checked.* This file is the part of that which a booted test can
 * answer, and the part it CANNOT is stated here rather than implied by a green run — see *WHAT THIS
 * DOES NOT MEASURE* below. `ADM-002`'s own gap (a) is exactly this distinction: *"bilingual content
 * is asserted, bilingual appearance is not"*, and it is the reason that row is not promoted. The
 * same honesty applies here.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT MEASURES
 * -------------------------------------------------------------------------------------------------
 *
 *  1. THE PAGE RENDERS ITS OWN BODY IN BOTH LANGUAGES, asserted on sentences that exist ONLY in
 *     this view. A status code cannot do this: every module gate in this application answers
 *     `redirect()->route('dashboard')`, which is HTTP 200 on a fully rendered page — the wrong one.
 *  2. THE ARABIC PAGE IS REALLY ARABIC. `__()` returns its own KEY when nothing is declared, so an
 *     undeclared sentence reads correctly in English **on the Arabic page**, with no error and no
 *     log line. Each Arabic case therefore asserts the Arabic text AND the absence of the English.
 *  3. THE DIRECTION FLIPS, and it flips from the PRINCIPAL'S LANGUAGE rather than from the store's
 *     `SITE_RTL` — `layouts/app.blade.php` overrides that whenever the user's `language` is `ar` or
 *     `he`, which is a trap a harness flipping only `SITE_RTL` has already fallen into here (two
 *     byte-identical RTL captures reported as four configurations).
 *  4. THE DARK LAYER IS PRESENT WHEN THE SETTING IS ON. The admin theme is the `cust_darklayout`
 *     SETTING, not `prefers-color-scheme`, so emulating a colour scheme changes nothing and
 *     produces two identical "light" renders. The dark case asserts `data-ss-theme="dark"` really
 *     reached the document, in both languages, which is the premise any contrast run depends on.
 *  5. THE VIEW PINS NO PHYSICAL SIDE. A hard-coded `dir`, a one-sided margin or a `text-left`
 *     utility is what makes a screen correct in one language and wrong in the other, and the layout
 *     already mirrors, so a view that pins a side fights it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS DOES NOT MEASURE, SAID PLAINLY
 * -------------------------------------------------------------------------------------------------
 *
 * **IT IS NOT A CONTRAST MEASUREMENT.** CLAUDE.md is explicit that the instrument is the
 * compositing text-node walk — `tests/Support/bin/measure-superadmin-premium-live.cjs`, with
 * `APP_DEBUG` off and `.phpdebugbar` excluded by ancestor — and that *a quick colour probe is NOT
 * the instrument*: one reported FAIL twice where the real harness read clean. That harness needs
 * Playwright, a Chromium build and a dev server on `database/p2dev.sqlite`; **none of the three
 * exists in the container this slice was built in**, so the run was not taken and is NOT claimed.
 *
 * What was done instead, and it is a weaker claim: every design-system class this view uses was
 * checked to EXIST in `public/css/store-syria-ds.css` (a class that does not exist paints nothing),
 * and the controls are `.ss-btn--primary`/`--secondary`/`--danger-quiet` rather than the host's
 * `.btn btn-primary` — which is not a preference but the merchant consent screen's own measured
 * finding: the host primary read **2.58:1 against a 4.5 floor in BOTH dark combinations**, because
 * the design system carries dark overrides for `.btn-info`, `.btn-warning`, `.btn-success`,
 * `.btn-danger` and `.btn-secondary` and NONE for `.btn-primary`. So this desk reuses a button set
 * that HAS been measured clean on a neighbouring screen, which is the best available evidence and
 * is not the same as measuring this one.
 *
 * THE OUTSTANDING RUN IS NAMED IN THE HANDOVER as the one piece of verification this slice could
 * not take, alongside `ADM-002`'s identical outstanding capture — both on the same instrument and
 * both blocked by the same absent dependency.
 */
class SupportAccessOperatorDeskBilingualScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const VIEW = 'resources/views/support_access/operator.blade.php';

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * APP_DEBUG OFF. With it on, the debug bar is in the body being read and its own badges
         * are measured as part of the page — CLAUDE.md records a harness reporting findings per
         * theme that are not in the product, and the count being however many badges the bar
         * happens to show. The control is the setting, never a number.
         */
        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin();
        $this->makeStore($this->operator, ['default_language' => 'en']);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['name' => 'Aleppo Textiles']);

        /*
         * THE GRANTEE IS A SECOND OPERATOR, NOT THE ONE READING THE PAGE, and that is load-bearing
         * rather than tidiness: `SupportAccessOperatorDesk::isApprovableBy()` refuses the grantee
         * their own request, so a fixture in which the reader asked for the access renders the row
         * with NO approve control and the English and Arabic cases below both fail on a sentence
         * that is correctly absent. That is how this setUp was first written, and the failure read
         * like a missing translation.
         */
        $asker = $this->makePlatformAdmin();

        SupportAccessGrants::request(
            $asker,
            (int) $store->id,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'The storefront is down and the merchant cannot be reached.',
            60
        );

        (new User)->flushCache();
        Cache::forget('admin_details');
    }

    private function body(string $language, bool $dark = false): string
    {
        $this->operator->language = $language;
        $this->operator->save();
        (new User)->flushCache();

        /*
         * THE THEME IS A SETTING ROW, which is how the product chooses it: the layout reads
         * `Utility::GetValueByName('cust_darklayout')`. Written raw and then read through the
         * helper, so the page under test resolves it exactly as a real request does.
         */
        DB::table('settings')->where('name', 'cust_darklayout')->delete();

        if ($dark) {
            DB::table('settings')->insert([
                'name' => 'cust_darklayout',
                'value' => 'on',
                'created_by' => (int) $this->operator->id,
            ]);
        }

        Cache::flush();

        $response = $this->actingAs(User::find($this->operator->id))->get('/platform/support-access');

        $response->assertOk();

        return (string) $response->getContent();
    }

    #[Test]
    public function test_the_desk_renders_its_own_body_in_english(): void
    {
        $body = $this->body('en');

        $this->assertStringContainsString('data-ss-support-access-desk', $body,
            'the desk did not render. A 200 here is also what a gate redirecting to the dashboard '
            . 'produces, so the handle is the assertion and the status is not.');

        foreach ([
            'Ask for access to a store',
            'Approve this emergency access',
            'Refuse it',
            'Emergency access does not ask the merchant',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $body,
                'the desk rendered without "' . $sentence . '".');
        }

        $this->assertStringContainsString('Aleppo Textiles', $body,
            "the store the grant names did not reach the page, so an approver cannot see whose "
            . 'data it is.');
    }

    #[Test]
    public function test_the_desk_renders_its_own_body_in_arabic(): void
    {
        $body = $this->body('ar');

        foreach ([
            'اطلب الوصول إلى متجر',
            'وافق على وصول الطوارئ هذا',
            'ارفضه',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $body,
                'this desk sentence rendered in English on the Arabic page, so its key is not '
                . 'declared in ar.json: ' . $sentence);
        }

        /* THE ENGLISH MUST BE GONE. Its presence is what an undeclared key looks like, and it is
           invisible to an assertion that only looks for Arabic somewhere on the page. */
        foreach ([
            'Ask for access to a store',
            'Approve this emergency access',
        ] as $english) {
            $this->assertStringNotContainsString($english, $body,
                '"' . $english . '" is still on the Arabic page.');
        }
    }

    #[Test]
    public function test_the_direction_follows_the_operators_own_language(): void
    {
        $this->assertStringContainsString('dir="rtl"', $this->body('ar'),
            'the Arabic page is not right-to-left. Direction comes from the PRINCIPAL\'S language '
            . "in layouts/app.blade.php, not from the store's SITE_RTL.");

        $this->assertStringNotContainsString('dir="rtl"', $this->body('en'),
            'the English page is right-to-left, so the two languages render identically and any '
            . 'four-combination claim about this screen is really a two-combination one.');
    }

    /**
     * THE DARK LAYER REALLY REACHES THE DOCUMENT, IN BOTH LANGUAGES.
     *
     * This is the premise every contrast run depends on and it has failed silently here before:
     * byte-identical light/dark pairs were once filed as evidence, because the admin theme is a
     * setting and not `prefers-color-scheme`. Asserting the attribute is not asserting that the
     * colours pass — see the class docblock — but without it a dark run measures a light page.
     */
    #[Test]
    public function test_the_dark_layer_is_present_in_both_languages_and_absent_in_light(): void
    {
        foreach (['en', 'ar'] as $language) {
            $this->assertStringContainsString('data-ss-theme="dark"', $this->body($language, true),
                'the dark layer did not reach the document in ' . $language . ', so a dark '
                . 'capture of this screen would be measuring the light one.');

            $this->assertStringNotContainsString('data-ss-theme="dark"', $this->body($language, false),
                'the light render carries the dark layer in ' . $language . ', so the two themes '
                . 'are the same page.');
        }
    }

    /**
     * THE CONTROLS TAKE THE DESIGN SYSTEM'S BUTTONS AND NOT THE HOST THEME'S.
     *
     * A MEASURED CORRECTION INHERITED RATHER THAN A PREFERENCE. The merchant consent screen's first
     * version used `btn btn-primary` and the real compositing harness read the primary control at
     * 2.58:1 against a 4.5 floor in BOTH dark combinations — rgb(4,34,42) on rgb(51,93,168) — while
     * both light combinations were clean. `public/css/store-syria-ds.css` carries dark host
     * overrides for `.btn-info`, `.btn-warning`, `.btn-success`, `.btn-danger` and `.btn-secondary`
     * and NONE for `.btn-primary`, so the vendored colour paints unaltered.
     *
     * KEYED ON THE SAFE SET, NOT ON A LIST OF DANGEROUS SPELLINGS. CLAUDE.md: *a list of dangerous
     * spellings is always short by the one nobody thought of.* So every `<button>` in this view must
     * carry `ss-btn`, and anything else is a finding by default — `btn-primary`, `btn-info`, a
     * bare unclassed button and a spelling nobody has met yet are all caught by the same rule.
     */
    #[Test]
    public function test_every_button_in_the_view_takes_a_design_system_class(): void
    {
        $source = (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path(self::VIEW))
        );

        preg_match_all('/<button\b[^>]*>/s', $source, $buttons);

        $this->assertNotSame([], $buttons[0],
            'the view has no buttons at all, so this case cannot fail and is not evidence.');

        $offenders = [];

        foreach ($buttons[0] as $tag) {
            if (! str_contains($tag, 'ss-btn')) {
                $offenders[] = preg_replace('/\s+/', ' ', $tag);
            }
        }

        $this->assertSame([], $offenders,
            "A button on this screen does not take a design-system class, so it paints with the "
            . "vendored theme's colour -- which has no dark override for `.btn-primary` and was "
            . "measured at 2.58:1 on the neighbouring consent screen:\n  "
            . implode("\n  ", $offenders));
    }

    /**
     * THE VIEW PINS NO PHYSICAL SIDE.
     *
     * COMMENTS ARE STRIPPED FIRST, and here that is not precautionary: this view's header uses the
     * words `direction` and `dir` while explaining that it contains neither. CLAUDE.md records a
     * census broken by exactly that shape — a CSS comment recording that a draft had used
     * `position: relative`.
     */
    #[Test]
    public function test_the_view_hard_codes_no_direction_or_one_sided_spacing(): void
    {
        $source = (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path(self::VIEW))
        );

        $offenders = [];

        foreach ([
            'dir="ltr"', 'dir="rtl"',
            'text-align: left', 'text-align: right',
            'margin-left', 'margin-right', 'padding-left', 'padding-right',
            'class="ml-', 'class="mr-', 'class="pl-', 'class="pr-',
            ' ml-1', ' mr-1', ' me-1', ' ms-1',
            ' text-left', ' text-right',
        ] as $pinned) {
            if (str_contains($source, $pinned)) {
                $offenders[] = $pinned;
            }
        }

        $this->assertSame([], $offenders,
            "The desk view pins a physical side, so it is correct in one language and wrong in the "
            . "other:\n  " . implode("\n  ", $offenders));
    }

    /** PREMISE for the two source scans: they can really read the file, and it is the right shape. */
    #[Test]
    public function test_premise_the_source_scans_read_the_view(): void
    {
        $source = (string) file_get_contents(base_path(self::VIEW));

        $this->assertNotSame('', $source, self::VIEW . ' is empty or unreadable');
        $this->assertStringContainsString("@extends('layouts.app')", $source,
            self::VIEW . ' is no longer an @extends view, so direction and theme come from '
            . 'somewhere this file does not know about. A `<x-*-layout>` view would render '
            . 'perfect chrome and an EMPTY content area.');
        $this->assertStringNotContainsString('<x-app-layout', $source,
            'the view is in the slot shape, which renders nothing from a $slot in these layouts.');
    }
}
