<?php

namespace Tests\Feature\Platform;

use App\Models\Setting;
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

        $this->assertStringContainsString("type == 'super admin'", $source,
            'the brand settings screen no longer gates its platform-wide switches on the operator '
            . 'type, so this control may be reachable by a merchant.');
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

        $this->assertMatchesRegularExpression(
            '{platform_front_door.{0,200}\?.{0,120}:\s*[\'"]landing[\'"]}s',
            preg_replace('{//[^\n]*}', '', $source) ?? $source,
            'SettingController does not write a default for platform_front_door when the switch is '
            . 'absent from the request. An unchecked switch posts nothing, so the operator could '
            . 'turn the official site ON and never be able to turn it back OFF.'
        );
    }
}
