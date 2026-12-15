<?php

namespace Tests\Feature\Platform;

use App\Models\Setting;
use App\View\Composers\LandingPageOfficialSiteLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P03-C-02` — WHAT DOES A VISITOR TO STORE SYRIA'S FRONT DOOR ACTUALLY GET?
 * =================================================================================================
 *
 * The requirement is one sentence: *"Build the official company/platform website"* — i.e. the site
 * a visitor to Store Syria actually reaches. The matrix records the gap as *"seven well-built,
 * well-tested pages that no visitor path reaches … an unreferenced island reachable only by typing
 * the URL."*
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT WAS MEASURED, AND WHY IT IS A SHARPER FINDING THAN "NOTHING LINKS TO IT"
 * ------------------------------------------------------------------------------------------------
 *
 * `HomeController::Landing()`'s anonymous branch is a **binary** question with **three** possible
 * answers, and the product could express only two:
 *
 *     if (display_landing == 'on')  ->  view('landing-page::layouts.landingpage')   // vendored
 *     else                          ->  redirect('login')
 *
 * So the two things an operator can choose between are **the vendored WorkDo landing page** and
 * **a login form**. NEITHER OF THEM IS THE OFFICIAL STORE SYRIA SITE. Turning the landing page off
 * does not reveal `/platform`; it sends every anonymous visitor to `/login`.
 *
 * **THAT IS THE ENGINEERING GAP, AND IT IS NOT THE SAME THING AS THE DECISION.** The owner's
 * question — *should the official site be the front door?* — could not be answered in the product
 * at all, because there was no setting value that meant "yes". A decision nobody can express is
 * not a decision that is waiting; it is a decision that is impossible. This change makes it
 * expressible and **takes nothing**: with the setting absent or `landing`, every behaviour below is
 * byte-for-byte what it was, which is what `test_the_default_is_unchanged_...` exists to prove.
 *
 * ------------------------------------------------------------------------------------------------
 *  AND THE OTHER HALF OF THE ROW IS AN OPERATOR ACTION, NOT ENGINEERING — A CORRECTION
 * ------------------------------------------------------------------------------------------------
 *
 * The row's second option is *"the LandingPage content links to it"*, and it reads as though that
 * needs code. It does not, and the module is not even editable by us (`packages/workdo/` is
 * vendored). Measured in the module's own source:
 *
 *   - the landing page's header nav comes from `OwnerMenuSetting` — a database entity the operator
 *     manages through `landing-page::landingpage.menubar.index`;
 *   - `OwnerMenuController` creates items of type `page` **and of type `custom`**, where a custom
 *     item's `slug` is the operator's own `$request->url`;
 *   - `layouts/landingpage.blade.php` renders a `page` item as `url('landing-pages/' . $slug)` —
 *     hard-coded to that prefix — but renders every **other** type as a bare
 *     `<a href="{{ $nav->slug }}">`.
 *
 * **So an operator can add a nav link to `/platform` today, through the product, with no code
 * change.** The island is unlinked because nobody configured a link, not because a link cannot
 * exist. This test does not assert that capability — it lives in vendored code and
 * `VendoredModuleRawPrintContainmentTest` is where vendored behaviour is pinned — but the finding
 * belongs beside the fix, because "nothing links to it" invited a code change that would have been
 * the wrong answer.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE FIXTURE HAS TWO TRAPS AND BOTH ARE LOAD-BEARING
 * ------------------------------------------------------------------------------------------------
 *
 * Taken from `AnonymousLandingCacheFlushTest`, which records what they cost:
 *
 *  1. `getSuperAdminAllSetting()` reads the `super admin` row and then only settings whose
 *     `created_by` is THAT user's id and whose `store_id` is THAT user's `current_store`. A
 *     settings row inserted with `created_by => 1, store_id => null` and no platform admin is
 *     invisible, the settings array comes back empty, `Landing()` takes its `redirect('login')`
 *     branch, and a test asserting that redirect PASSES WITHOUT THE SEEDER EVER HAVING RUN.
 *  2. The lookup is memoised as `super_admin_details`, and several handlers read `admin_details`.
 *     Both are forgotten after every write here, or the request sees the pre-fixture user.
 *
 * `test_premise_...` drives the first trap directly: it asserts the fixture's own setting is
 * actually visible to `getSuperAdminAllSetting()`, so a green run below cannot be the empty-array
 * reading in disguise.
 */
class PlatformFrontDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * EVERY SETTINGS KEY THE VENDORED LANDING PAGE READS WITHOUT GUARDING — SIXTEEN OF THEM.
     *
     * `layouts/landingpage.blade.php` reads 28 settings keys and guards 12. The other 16 are bare
     * `$setting['x']` / `$settings['x']` subscripts, so **`/` answers HTTP 500 on any installation
     * missing any one of them** — `Undefined array key "favicon"`, then `"SIGNUP"`, and so on. The
     * production seeder supplies them; a test fixture does not, and chasing them one 500 at a time
     * is why they are enumerated here instead.
     *
     * Seeded so the default branch can be asserted on a real 200 rather than on "not a redirect",
     * which would have been the weaker oracle. **This is a vendored-view requirement, not a defect
     * this change introduces, and nothing here edits `packages/workdo/`** — but it is worth
     * knowing that the platform's front door is one missing settings row away from a 500.
     */
    private const LANDING_PAGE_REQUIRED_SETTINGS = [
        'SIGNUP', 'color', 'favicon', 'footer_text', 'home_banner', 'home_description',
        'home_offer_text', 'home_trusted_by', 'joinus_description', 'joinus_heading',
        'joinus_status', 'plan_description', 'plan_heading', 'site_description', 'site_logo',
        'topbar_notification_msg',
    ];

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();

        /*
         * THE VENDORED LANDING PAGE HARD-REQUIRES ONE SETTING AND GUARDS EVERY OTHER.
         * `layouts/landingpage.blade.php` reads `$setting['favicon']` with NO isset(), while the
         * three meta lines immediately above it all guard theirs -- so an operator fixture without
         * that row answers HTTP 500 (`Undefined array key "favicon"`) instead of rendering. Seeded
         * here so the default branch can be asserted on a real 200 rather than on "not a redirect",
         * which would have been a weaker oracle. The 500 is a vendored-view fixture requirement,
         * not a defect this change introduces, and nothing here edits `packages/workdo/`.
         */
        foreach (self::LANDING_PAGE_REQUIRED_SETTINGS as $name) {
            $this->setting($name, 'x');
        }
    }

    /**
     * Write a platform setting the way `getSuperAdminAllSetting()` can actually see it.
     *
     * THROUGH ELOQUENT, AND THE FIRST VERSION OF THIS HELPER USED `DB::table()` AND READ STALE.
     * `getSuperAdminAllSetting()` reads `Setting::where(...)`, and `Setting` is one of the
     * `Cachable` models. CLAUDE.md records the consequence exactly: a raw `DB::table()` write
     * leaves Eloquent reads serving the pre-write row, and under `CACHE_STORE=array` it lives for
     * the rest of the test. Measured here: seeding `display_landing` as `on` and then as `off`
     * left the handler still reading `on`, so `/` answered 200 where a redirect to login was
     * expected -- a fixture failure that looks exactly like a defect in the branch under test.
     * `updateOrCreate` goes through the model, which flushes.
     */
    private function setting(string $name, string $value): void
    {
        Setting::updateOrCreate(
            [
                'name' => $name,
                'created_by' => $this->operator->id,
                'store_id' => $this->operator->current_store,
            ],
            ['value' => $value],
        );

        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    /**
     * THE PREMISE: the fixture's settings are visible to the reader the handler uses.
     *
     * Without this, every assertion below could be satisfied by an empty settings array — which is
     * exactly how the sibling test's first fixture passed for the wrong reason.
     */
    #[Test]
    public function test_premise_the_fixtures_setting_is_visible_to_the_handlers_own_reader(): void
    {
        $this->setting('display_landing', 'on');

        $settings = getSuperAdminAllSetting();

        $this->assertIsArray($settings);
        $this->assertSame('on', $settings['display_landing'] ?? null,
            'getSuperAdminAllSetting() cannot see this fixture\'s row, so every assertion in this '
            . 'file would be reading an EMPTY settings array and passing for that reason. Check the '
            . 'created_by / store_id pair and the two cache keys.');
    }

    /**
     * THE DEFAULT IS UNCHANGED — the half of this change that matters most.
     *
     * With no front-door setting at all, `/` must still serve the vendored landing page when
     * `display_landing` is on, and still redirect to login when it is off. If either moves, this
     * change took the owner's decision instead of making it expressible.
     */
    #[Test]
    public function test_the_default_is_unchanged_with_no_front_door_setting(): void
    {
        $this->setting('display_landing', 'on');

        $this->get('/')->assertOk();

        $this->setting('display_landing', 'off');

        $this->get('/')->assertRedirect('login');
    }

    /**
     * THE DECISION, ONCE TAKEN, IS EXPRESSIBLE: the official site becomes the front door.
     *
     * Asserted on the DESTINATION and not on the status, because a redirect to login and a
     * redirect to the official site are the same status code and opposite facts — CLAUDE.md's rule
     * about keying a refusal on its reason, applied to a success.
     */
    #[Test]
    public function test_the_official_site_can_be_made_the_front_door(): void
    {
        $this->setting('display_landing', 'on');
        $this->setting('platform_front_door', 'platform');

        $this->get('/')->assertRedirect(route('platform.home'));
    }

    /**
     * AND IT WINS OVER `display_landing`, IN BOTH OF THAT FLAG'S STATES.
     *
     * The two settings are orthogonal: one asks "is the vendored landing page enabled", the other
     * "is the official site the front door". An operator who chose the official site must not have
     * that choice silently overridden by a flag about a different page — and must not have to turn
     * the landing page off to get it, because that flag also governs the login fallback.
     */
    #[Test]
    public function test_the_front_door_choice_is_independent_of_the_landing_page_flag(): void
    {
        $this->setting('platform_front_door', 'platform');

        foreach (['on', 'off'] as $flag) {
            $this->setting('display_landing', $flag);

            $this->get('/')->assertRedirect(route('platform.home'));
        }
    }

    /**
     * AN UNRECOGNISED VALUE FALLS BACK TO TODAY'S BEHAVIOUR, rather than to the new one.
     *
     * Default-deny applied to a front door: a typo, a stale row or a half-finished migration must
     * not silently move what every anonymous visitor sees. Only the exact string opts in.
     */
    #[Test]
    public function test_an_unrecognised_front_door_value_changes_nothing(): void
    {
        $this->setting('display_landing', 'on');

        foreach (['', 'Platform', 'PLATFORM', 'platform ', 'landing', 'yes', '1'] as $value) {
            $this->setting('platform_front_door', $value);

            $response = $this->get('/');

            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'platform_front_door=%s moved the front door. Only the exact string "platform" may '
                . 'opt in; anything else is a typo or a stale row and must leave every anonymous '
                . 'visitor where they were.', var_export($value, true)
            ));
        }
    }

    /**
     * THE OPERATOR CAN REACH THE CHOICE, because a setting only a developer can write is not a
     * decision the owner can take. A screen reachable only by editing the database has already
     * shipped twice on this project as "delivered".
     */
    #[Test]
    public function test_the_choice_is_offered_on_the_operators_own_settings_screen(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/setting/brand_setting.blade.php'
        );

        $this->assertStringContainsString('platform_front_door', $source,
            'the front door cannot be chosen through the product, so the owner cannot take this '
            . 'decision without a developer — which is the shape of the gap, not a fix for it.');

        /*
         * GAP-289 (premium settings, 2026-12): the inline `type == 'super admin'` gate was
         * REFACTORED into `PanelSwitchAuthority`. The view now wraps the switch in
         * `@if ($ssShows('platform_front_door'))`, where `$ssShows` is
         * `PanelSwitchAuthority::shows(BRAND, ...)`, and the field is declared `audience => OPERATOR`.
         * The gate is therefore STRONGER than the old inline one (the save, through `withheld()`,
         * strips the name from a merchant's post too), so this asserts the property BEHAVIOURALLY
         * rather than grepping a spelling that moved: the operator is shown the switch and a merchant
         * is not. A re-introduced inline check would be a different implementation of the same gate,
         * not a regression; what must hold is that a merchant cannot reach this platform-wide switch.
         */
        $this->assertStringContainsString("\$ssShows('platform_front_door')", $source,
            'the platform_front_door switch is no longer gated behind the panel-switch authority in '
            . 'the view, so it may render to whoever the route admits.');

        [$merchant] = $this->makeTenant();

        $this->assertTrue(
            \App\Support\Settings\PanelSwitchAuthority::shows(
                \App\Support\Settings\PanelSwitchAuthority::BRAND, 'platform_front_door', $this->operator
            ),
            'the platform operator is not shown the front-door switch, so the choice cannot be taken.'
        );
        $this->assertFalse(
            \App\Support\Settings\PanelSwitchAuthority::shows(
                \App\Support\Settings\PanelSwitchAuthority::BRAND, 'platform_front_door', $merchant
            ),
            'a merchant IS shown the platform-wide front-door switch, so a platform control is '
            . 'reachable by a tenant -- the exact thing gating it on the operator prevents.'
        );
    }

    /**
     * AND THE CONTROLLER PERSISTS "OFF", which is the trap the switch beside it already carries.
     *
     * An unchecked `<x-ss.switch>` posts NOTHING, so a handler that writes only what it receives
     * can never turn a flag back off — the row stays at its last value and the operator's second
     * decision is silently discarded. `SettingController` does this explicitly for
     * `display_landing`; this asserts the same for the new key rather than trusting the pattern
     * was copied.
     */
    #[Test]
    public function test_the_setting_controller_writes_a_value_even_when_the_switch_is_unchecked(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/app/Http/Controllers/SettingController.php'
        );

        /*
         * GAP-289: the inline `platform_front_door ... : 'landing'` ternary moved into
         * `PanelSwitchAuthority::resolve()` (FIELDS declares `'off' => 'landing'`), which
         * `BusinessSettings()` now calls. Assert the WIRING and then the BEHAVIOUR, rather than a
         * ternary spelling that no longer exists in this controller.
         */
        $this->assertStringContainsString(
            'PanelSwitchAuthority::resolve(',
            $source,
            'SettingController no longer resolves the brand panel switches through '
            . 'PanelSwitchAuthority, so the unchecked-switch default is not written at all.'
        );

        $unchecked = \Illuminate\Http\Request::create('/', 'POST', []);
        $resolved = \App\Support\Settings\PanelSwitchAuthority::resolve(
            \App\Support\Settings\PanelSwitchAuthority::BRAND, $unchecked, $this->operator
        );

        $this->assertSame('landing', $resolved['platform_front_door'] ?? null,
            'an unchecked platform_front_door switch does not resolve to `landing` for the operator, '
            . 'so they could turn the official site ON and never be able to turn it back OFF. An '
            . 'unchecked <x-ss.switch> posts nothing, which is why the default is written here.'
        );
    }

    /* =============================================================================================
     *  THE SECOND BRANCH OF THE ROW: THE LANDING PAGE LINKS TO THE OFFICIAL SITE  (2026-12-03)
     * =============================================================================================
     *
     * Everything above makes the owner's choice EXPRESSIBLE and takes nothing. It does not close
     * the row's gap, which is not about the switch at all: *"seven well-built, well-tested pages
     * that no visitor path reaches … an unreferenced island reachable only by typing the URL."*
     * With `platform_front_door` at its default -- which is every installation, since no row is
     * seeded -- `/` still serves the vendored landing page and that page still links to nothing.
     *
     * THE CORRECTION TO THE DOCBLOCK ABOVE, AND IT IS A CORRECTION TO A TRUE MEASUREMENT.
     * That an operator *can* add a `custom` nav item whose slug is `/platform` is measured and
     * remains true. It answers a different question. A capability nobody configured links to
     * nothing, and the row's gap is about what a visitor reaches, not about what an operator could
     * arrange. So the link ships, host-side, and the operator's nav stays theirs to arrange on top
     * of it.
     *
     * `App\View\Composers\LandingPageOfficialSiteLink` pushes
     * `resources/views/platform/official_site_link.blade.php` into the `@stack('campaignsPage')`
     * the vendored layout already renders. Nothing in `packages/workdo/` is edited and nothing
     * about what `/` serves changes. `PHASE-03-C-FAMILY-DISPOSITIONS.md` §2 records the decision.
     */

    /** The section's own heading, which appears nowhere else on the landing page. */
    private const OFFICIAL_SITE_HEADING = 'The official Store Syria site';

    private const OFFICIAL_SITE_HEADING_AR = 'موقع ستور سوريا الرسمي';

    private const LANDING_LAYOUT =
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php';

    private const LINK_PARTIAL = 'resources/views/platform/official_site_link.blade.php';

    /**
     * THE PREMISE THE WHOLE MECHANISM RESTS ON: the vendored layout still renders that stack.
     *
     * If upstream removes it the link vanishes with no other symptom -- HTTP 200, perfect chrome,
     * an island that is unlinked again -- which is precisely the invisible failure CLAUDE.md
     * records for a layout that does not print what it was handed. This fails with the cause
     * named instead.
     */
    #[Test]
    public function test_premise_the_vendored_layout_still_renders_the_stack_the_link_is_pushed_into(): void
    {
        $layout = dirname(__DIR__, 3) . '/' . self::LANDING_LAYOUT;

        $this->assertFileExists($layout);

        $this->assertStringContainsString(
            "@stack('" . LandingPageOfficialSiteLink::STACK . "')",
            (string) file_get_contents($layout),
            'the vendored landing page no longer renders the stack the official-site link is '
            . 'pushed into, so `/` links to nothing again and no other assertion would say so. '
            . 'Nothing in packages/workdo/ may be edited to put it back -- find the layout\'s '
            . 'current extension point, or an override view, and re-point the composer.'
        );
    }

    /**
     * THE SECOND PREMISE, AND IT IS A CLAIM ABOUT THE LANDED PAGE RATHER THAN ABOUT A STATUS.
     *
     * The link is pushed into a view that belongs to a WORKDO MODULE, so the whole mechanism rests
     * on `LandingPage` resolving with `add_on_managers` empty. It does -- `PackageServiceProvider::register()`
     * line 31 is `$staticAddons = ['LandingPage', 'LynomiaChat'];` followed by `loadAddons()`, in
     * `register()` and before any database read, and `StaticAddonsStayFirstPartyTest` ratchets that
     * pair. This asserts it by OBSERVATION rather than by repeating the claim.
     *
     * **IT CANNOT BE DONE WITH A STATUS CODE, which is why the marker is a string.** CLAUDE.md
     * records the trap exactly: a principal who resolves no active module gets
     * `redirect()->route('dashboard')`, which is HTTP 200 on a different screen, and an
     * `assertOk()` photographs that as the page under test. `content="WorkDo.io"` is the vendored
     * layout's own author meta and is written by no host view, so it is evidence that THIS page is
     * the module's layout. Without it, a day when the module stops resolving would fail the link
     * assertions below and read as a defect in the composer.
     */
    #[Test]
    public function test_premise_the_landing_module_resolves_with_no_addon_row_of_its_own(): void
    {
        $this->assertSame(0, \DB::table('add_on_managers')->where('module', 'LandingPage')->count(),
            'this fixture has an add_on_managers row for LandingPage, so the premise below would be '
            . 'measuring the dynamic loader rather than the static pass in '
            . 'PackageServiceProvider::register().');

        $this->setting('display_landing', 'on');

        $response = $this->get('/');
        $response->assertOk();

        $this->assertStringContainsString('content="WorkDo.io"', (string) $response->getContent(),
            '`/` did not land on the vendored LandingPage layout. Either `display_landing` is not '
            . 'being read, or the module no longer resolves with add_on_managers empty -- and in '
            . 'the second case every link assertion in this file fails for a reason that has '
            . 'nothing to do with the composer under test.');
    }

    /**
     * THE ROW'S GAP, CLOSED: a visitor at the front door reaches the official site.
     *
     * Asserted on the real hrefs rather than on a status, because the page answered 200 before
     * this change too -- 200 was never the question. The documentation centre is asserted
     * alongside the home page because `P03-D-01`'s only recorded gap is this same reachability
     * ("nothing outside resources/views/platform/ links to /platform/docs").
     */
    #[Test]
    public function test_the_front_door_links_to_the_official_site(): void
    {
        $this->setting('display_landing', 'on');

        $response = $this->get('/');
        $response->assertOk();

        $html = $response->getContent();

        $this->assertStringContainsString(self::OFFICIAL_SITE_HEADING, $html,
            'the landing page does not carry the official-site section, so the seven platform '
            . 'pages are an unreferenced island again (P03-C-02).');

        foreach (LandingPageOfficialSiteLink::REQUIRED_ROUTES as $name) {
            $this->assertStringContainsString('href="' . route($name) . '"', $html, sprintf(
                'the landing page does not link to %s. A visitor at the front door cannot reach '
                . 'it by any path, which is the whole of this row\'s gap.', $name
            ));
        }
    }

    /**
     * AND IT IS THERE AT THE DEFAULT, WHICH IS THE ONLY STATE ANY INSTALLATION IS IN.
     *
     * No `platform_front_door` row is seeded anywhere, so "absent" is production. `landing` is the
     * explicit form of the same answer. Both must carry the link -- if the link only appeared
     * after the operator opted in, it would be reachable exactly where it is not needed.
     */
    #[Test]
    public function test_the_link_is_on_the_landing_page_at_the_default_front_door(): void
    {
        $this->setting('display_landing', 'on');

        $this->assertStringContainsString(
            self::OFFICIAL_SITE_HEADING,
            (string) $this->get('/')->getContent(),
            'with no front-door setting at all -- the state every installation is in -- the '
            . 'landing page does not link to the official site.'
        );

        $this->setting('platform_front_door', 'landing');

        $this->assertStringContainsString(
            self::OFFICIAL_SITE_HEADING,
            (string) $this->get('/')->getContent(),
            'with the front door explicitly set to `landing`, the landing page does not link to '
            . 'the official site.'
        );
    }

    /**
     * THE SECTION IS BILINGUAL, ASSERTED ON ABSENT ENGLISH.
     *
     * `PlatformSiteBilingualTest`'s direction, for the reason that file records: `__()` returns its
     * key unchanged when a translation is missing, and the key here IS the English sentence, so a
     * missing entry puts the English back on the page. Asserting only that the Arabic is PRESENT
     * would pass while the translation was gone.
     *
     * The locale goes through the SESSION. `setlocate` re-derives it on every request from the
     * session, then the cookie, then the signed-in user's `language` column, and would simply
     * overwrite an `app()->setLocale()` in the test body.
     */
    #[Test]
    public function test_the_official_site_section_is_translated_and_leaves_no_english_behind(): void
    {
        $this->setting('display_landing', 'on');

        $en = $this->withSession(['LANGUAGE' => 'en'])->get('/');
        $en->assertOk();
        $this->assertStringContainsString(self::OFFICIAL_SITE_HEADING, (string) $en->getContent(),
            'the English control string is not on `/`, so the Arabic assertion below would prove '
            . 'nothing about the translation.');

        $ar = $this->withSession(['LANGUAGE' => 'ar'])->get('/');
        $ar->assertOk();
        $html = (string) $ar->getContent();

        $this->assertStringContainsString(self::OFFICIAL_SITE_HEADING_AR, $html,
            'the Arabic heading for the official-site section is missing from resources/lang/ar.json.');

        $this->assertStringNotContainsString(self::OFFICIAL_SITE_HEADING, $html,
            'the English heading survives an Arabic render, so the translation is missing and '
            . '__() is returning its key.');
    }

    /**
     * THE SECTION'S OWN CSS: EVERY SELECTOR SCOPED, NO PHYSICAL DIRECTION, NO BARE ELEMENT.
     *
     * Three rules, each one load-bearing on this surface rather than a style preference:
     *
     *  - A BARE ELEMENT SELECTOR here restyles the vendored page around it. The design system's
     *    standing rule ("never style a bare element selector") is what makes a globally loaded
     *    stylesheet safe, and this block is loaded on somebody else's page.
     *  - A PHYSICAL direction (`margin-left`, `text-align: right`) is an RTL defect that no HTTP
     *    assertion can see. The landing page takes its direction from the `SITE_RTL` setting, not
     *    from the locale, so an Arabic reader can meet either `dir` value; logical properties are
     *    correct under both.
     *  - The COLOUR DECLARATIONS KEEP THEIR `!important`. The layout loads the module's
     *    `style-dark.css` whenever `cust_darklayout` is on, and that file sets
     *    `h1,h2,h3,h4,h5,h6,p,span { color: var(--bs-white) !important }` on bare elements. Drop
     *    the `!important` here and the heading and the lede inherit white over a white card --
     *    the 1.00:1 failure CLAUDE.md records, invisible to every assertion above.
     */
    #[Test]
    public function test_the_injected_sections_css_is_scoped_logical_and_keeps_its_colour_overrides(): void
    {
        $partial = dirname(__DIR__, 3) . '/' . self::LINK_PARTIAL;
        $this->assertFileExists($partial);

        $source = (string) file_get_contents($partial);

        $this->assertSame(1, preg_match('{<style>(.*?)</style>}s', $source, $m),
            'the official-site partial no longer carries exactly one <style> block, so the rules '
            . 'below are measuring the wrong thing.');

        /* CSS comments are stripped first: this file's own comments NAME the physical properties
           and the vendored `!important` selector they exist to warn about, and a census that reads
           its own prose is the trap CLAUDE.md records eight instances of. */
        $css = (string) preg_replace('{/\*.*?\*/}s', '', $m[1]);

        foreach ([
            'margin-left', 'margin-right', 'padding-left', 'padding-right',
            'border-left', 'border-right', 'text-align: left', 'text-align: right',
            'left:', 'right:',
        ] as $physical) {
            $this->assertStringNotContainsString($physical, $css, sprintf(
                'the official-site section uses the physical property `%s`. It renders on a page '
                . 'whose direction comes from the SITE_RTL setting, so it must lay out correctly '
                . 'under both `dir` values from the same bytes -- use the logical property.',
                $physical
            ));
        }

        $selectors = [];
        foreach (explode('}', $css) as $block) {
            $head = trim(substr($block, 0, strcspn($block, '{')));

            if ($head === '' || ! str_contains($block, '{')) {
                continue;
            }

            $selectors[] = $head;
        }

        $this->assertNotEmpty($selectors, 'no CSS rules were parsed out of the partial.');

        foreach ($selectors as $selector) {
            $this->assertStringContainsString('.ss-ofs', $selector, sprintf(
                'the selector `%s` is not scoped to this component. It renders inside a vendored '
                . 'page, so an unscoped or bare-element selector restyles markup this change does '
                . 'not own -- the one rule that makes the design system safe to load globally.',
                $selector
            ));
        }

        foreach (['--ss-ofs-fg) !important', '--ss-ofs-fg-muted) !important'] as $declaration) {
            $this->assertStringContainsString($declaration, $css, sprintf(
                'the declaration `%s` has lost its !important. The vendored style-dark.css forces '
                . '`color: var(--bs-white) !important` on bare h1-h6/p/span, so without it this '
                . 'section renders white text on a white card in dark mode and every other '
                . 'assertion in this file still passes.',
                $declaration
            ));
        }
    }
}
