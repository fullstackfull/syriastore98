<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\StripsSourceComments;

/**
 * P01-LEDGER-SEC-26, CRITERION 1 — "a route that names no store never serves the lowest-id
 * merchant's settings to a caller". IT DOES. PINNED AS IT IS, NOT FIXED, AND THE REASON IS IN §3.
 * =================================================================================================
 *
 * The row (`P1-SEC-26`, issue #99) reads EXTERNALLY BLOCKED with the gap *"the remaining
 * classification work is unfinished"* and the next action *"Run the one read-only query, then
 * classify the remaining callers."* The query is the owner's. The classification is engineering's,
 * and this file is it — plus the measurement the row never had.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. THE DEFECT, MEASURED BY EXECUTION
 * -------------------------------------------------------------------------------------------------
 * `getAdminAllSetting()`'s last branch is reached when there is no principal on the DEFAULT guard
 * and no store resolved from the route, and it reads:
 *
 *     $user = User::where('type', 'admin')->first();
 *     $settings = Setting::where('created_by', $user->id)->pluck('value', 'name')->toArray();
 *
 * `User::where('type','admin')->first()` is the LOWEST-ID MERCHANT ON THE PLATFORM. Driven below
 * with two merchants carrying distinct values: the bag that comes back is merchant A's, including
 * `google_recaptcha_secret` and `storage_setting`. `withoutPageExposedCredentials()` is not a
 * control here — it unsets exactly one key, `password`.
 *
 * NO `store_id` PREDICATE AT ALL on that read, which is the part worth noticing: it is not merely
 * the wrong tenant, it is every row that merchant ever wrote in any of their stores.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. AND THE ONE PUBLIC ROUTE THAT REACHES IT IS HTTP 500 FOR EVERYBODY, so this is LATENT THROUGH
 *    THAT ROUTE AND THE DISTINCTION IS THE POINT
 * -------------------------------------------------------------------------------------------------
 * `GET /pricing` (`apps.pricing` -> `HomeController::Pricing()`) carries no `auth` middleware and
 * calls the helper on its FIRST LINE, before the `auth()->check()` branch — so an anonymous visitor
 * reaches the no-principal state by design. Measured: the helper hands it merchant A's bag and the
 * controller pushes `google_recaptcha_secret` into `config('captcha.secret')`.
 *
 * BUT THE PAGE CANNOT BE READ. Driven with `withoutExceptionHandling()`: it throws
 * `Route [guest.module.selection] not defined` from `marketplace/pricing.blade.php:982`, and that
 * name is defined by NO route file in this repository — the only other reference is the
 * `LandingPage` module's own copy of the view. So the public pricing page is a 500 for every
 * caller, and nobody can read a 500.
 *
 * That makes the pricing instance **latent**, and saying so is the difference between a correct
 * report and an overclaim — the reviewer checklist's own words. The HELPER-level defect is live for
 * any other caller that reaches that state; the dead page is its own finding and is recorded as
 * `GAP-480` (raised as `GAP-410`, renumbered the same day after an id collision).
 *
 * -------------------------------------------------------------------------------------------------
 * 3. WHY THIS PINS RATHER THAN FIXES, which is the row's own reasoning and not caution
 * -------------------------------------------------------------------------------------------------
 * The obvious repair is to fail CLOSED — return `[]` — and the helper already does exactly that one
 * branch above, for staff rooted at the operator, with a comment calling the fall-through to these
 * guest branches *"a worse leak than the one being closed"*. So the direction is already decided
 * for a sibling case.
 *
 * IT IS STILL NOT MINE TO TAKE, because the row says why in terms: `defaultSetting()` seeds
 * `storage_setting` for the super admin only while this merchant-shaped read answers with a store's
 * row, and *"guessing it either breaks every image-existence check on a deployment where the
 * lowest-id merchant held the row, or leaves the defect."* That is criterion 3's read-only owner
 * query. Failing this branch closed without it would turn a disclosure into an outage on every
 * `check_file`/`delete_file`/logo helper, which is the trade the owner has to price.
 *
 * So: the behaviour is pinned AS IT IS, in the shape `AdminApiCustomerCreatePermissionTest` uses for
 * the `AddCustomer` gate — a test that fails the day somebody changes it, deliberately, rather than
 * a test that asserts the defect is absent.
 *
 * -------------------------------------------------------------------------------------------------
 * 4. WHAT THE CENSUS BELOW IS FOR
 * -------------------------------------------------------------------------------------------------
 * The row's criterion is *"Every no-argument `getAdminAllSetting()` caller is classified"*.
 *
 * A RAW GREP SAID 68 ACROSS 30 FILES WHEN THIS WAS WRITTEN and says 71 across 32 on 2026-12-02;
 * THE CODE HAS **33 ACROSS 9** (34 until GAP-480 moved `HomeController::Pricing()` to
 * `getSuperAdminAllSetting()`, dropping HomeController 2 -> 1), and the gap is the census trap:
 * a raw grep counts the MENTIONS in comments — two of them in views whose comments explain that the
 * view calls `getSuperAdminAllSetting()` *instead* — and it counts `resources/views`, where every
 * hit is a Blade template reading the bag the controller already resolved rather than a new entry
 * point. Measured both ways; the figure in `NO_ARGUMENT_CALLERS` is the comment-stripped PHP one,
 * and writing the raw number down would have made this census agree with a list nobody could
 * reproduce.
 *
 * THE RAW PAIR ABOVE IS A DATED MEASUREMENT AND NOTHING ASSERTS IT, which is why it is now written
 * with its date instead of as a present-tense fact: it moved by three while the classified
 * population moved by one, so a reader who treated it as current would have gone looking for two
 * callers that are comments and Blade reads. The pair that IS checked is the array below.
 *
 * Classifying all 34 by hand is not what makes the criterion checkable — a new one arriving
 * unclassified is. So the census pins the population per file and fails when it moves, naming the
 * file, which is the same device the operator-route census uses and the reason that one caught a
 * handler the money lane added without a disposition.
 */
final class Sec26NoPrincipalSettingsBagTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * EVERY FILE HOLDING A NO-ARGUMENT `getAdminAllSetting()` CALL, with its count.
     *
     * Measured 2026-12-01 over `app/`, `routes/`, `resources/` and `database/`, comments stripped
     * for the PHP files — CLAUDE.md records eight censuses satisfied or broken by prose about the
     * thing they measure, and two of this helper's own call sites are MENTIONS inside comments
     * explaining that the view calls `getSuperAdminAllSetting()` instead. A census that counted
     * those would have reported 68 where the code has 66.
     *
     * @var array<string, int>
     */
    private const NO_ARGUMENT_CALLERS = [
        'app/Services/PaymentService.php' => 14,
        'app/Helper/helper.php' => 9,
        'app/Http/Controllers/PosController.php' => 3,
        'app/Http/Controllers/SettingController.php' => 2,
        'app/DataTables/ProductDataTable.php' => 1,
        /* ARRIVED IN `d63a9878d` (`GAP-663`) WITHOUT A DISPOSITION, which is the arrival this
           census exists to catch -- found by the settings lane running the suite, which correctly
           declined to classify a file in a security census it does not own, so the classification
           is the integrator's and it is this: SAFE, because the dangerous branch is unreachable.
           `PanelAppearance::forHandoffPage()` reaches this helper only through
           `($user && (string) $user->type === 'admin')`, so the no-principal case this census is
           about takes the `getSuperAdminAllSetting()` arm instead and never serves a merchant's bag
           to nobody. `Auth::user()` reads the DEFAULT guard, so a shopper answers null and lands on
           that same platform arm; a visitor who also holds a panel login answers as THAT merchant
           and is served THAT merchant's own rows, which is their own tenant and not a crossing.
           The call is a deliberate copy of the panel layout's own derivation rather than a second
           opinion about it, and `Tests\Feature\Ui\PaymentHandoffAppearanceTest` keeps the copy
           from drifting from the layout. */
        'app/Support/Appearance/PanelAppearance.php' => 1,
        'app/Http/Controllers/TaxController.php' => 1,
        'app/Http/Controllers/DPOPayController.php' => 1,
        // GAP-480 moved HomeController::Pricing() to getSuperAdminAllSetting() (2 -> 1). Placed here
        // to match arsort()'s stable order for the 1-valued tie group (the walk order of $measured).
        'app/Http/Controllers/HomeController.php' => 1,
    ];

    public function test_the_helper_with_no_principal_and_no_route_store_serves_the_lowest_id_merchant(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();

        $this->settingsFor($merchantA, $storeA, 'alpha');
        $this->settingsFor($merchantB, $storeB, 'bravo');

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        /* THE PREMISE: A really is the lowest-id merchant, or this measures nothing. */
        $lowest = User::where('type', 'admin')->orderBy('id')->first();
        $this->assertNotNull($lowest, 'premise: no type-`admin` row exists, so the branch under '
            . 'test would dereference null rather than serve anybody');
        $this->assertSame((int) $merchantA->id, (int) $lowest->id,
            'premise: merchant A is not the lowest-id merchant, so "the lowest-id merchant\'s '
            . 'settings" and "merchant A\'s settings" are different claims here');

        $this->assertNull(auth()->user(), 'premise: a principal is signed in, so the branch under '
            . 'test is not the one being reached');

        $bag = getAdminAllSetting();

        /*
         * PINNED AS IT IS. The day this stops being true, read §3 of this class before "fixing"
         * the test: the change is a product decision gated on criterion 3's owner query, and the
         * replacement assertion is `assertSame([], $bag)` with that decision cited.
         */
        $this->assertSame(
            'alpha-RECAPTCHA-SECRET',
            $bag['google_recaptcha_secret'] ?? null,
            'P01-LEDGER-SEC-26 criterion 1 has CHANGED. With no principal and no route store the '
            . 'helper served something other than the lowest-id merchant\'s `google_recaptcha_secret`. '
            . 'If that is a FIX, it is the one the row says needs the owner\'s read-only '
            . '`storage_setting` query first, because failing this branch closed turns a disclosure '
            . 'into an outage on every check_file/delete_file/logo helper. Cite the decision and '
            . 'replace this assertion.'
        );

        $this->assertSame('alpha-storage', $bag['storage_setting'] ?? null,
            'the same branch, on the one name criterion 3 is actually about');

        /* AND IT IS NOT STORE-SCOPED EITHER -- every store that merchant owns, not one. */
        $this->assertArrayNotHasKey('bravo-marker', $bag,
            'sanity: the bag is not simply every settings row on the platform');
        $this->assertSame('alpha-marker-value', $bag['alpha-marker'] ?? null,
            'the read carries NO store_id predicate, so a second store of the same merchant '
            . 'contributes too -- that is the shape of this defect and not an aside');
    }

    /**
     * GAP-480 CLOSED: the public pricing page now RENDERS and discloses no merchant's settings.
     *
     * Before, `GET /pricing` 500'd on the undefined `guest.module.selection` route, which kept the
     * helper-level disclosure latent *through this route*. The fix is ROUTE-LOCAL: both
     * `HomeController::Pricing()` and the view now read `getSuperAdminAllSetting()` (the platform
     * operator — `type = 'super admin'`, with both `created_by` AND `store_id` predicates), and the
     * dead-route block is wrapped in `@if(\Illuminate\Support\Facades\Route::has('guest.module.selection'))`
     * so the page renders and revives the block automatically if a module ever declares the route.
     *
     * The GLOBAL `getAdminAllSetting()` no-principal branch is DELIBERATELY unchanged and still
     * owner-gated on criterion 3's `storage_setting` query — `test_the_helper_with_no_principal...`
     * above still pins it. This test proves the *page* no longer reaches it.
     */
    public function test_the_public_pricing_page_renders_without_disclosing_a_merchants_settings(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->settingsFor($merchantA, $storeA, 'alpha');

        /* The platform operator and its OWN settings bag -- what the page should read, and what
           production always has (defaultSetting seeds it). Seed it on whichever `super admin`
           `getSuperAdminAllSetting()` resolves, carrying a marker so we can prove the page shows
           the platform's values, plus the handful of keys the public marketplace layout reads
           unguarded (SITE_RTL etc.) so the render reflects production rather than an empty bag. */
        Cache::forget('super_admin_details');
        $operator = User::where('type', 'super admin')->orderBy('id')->first() ?: $this->makePlatformAdmin();
        if (empty($operator->current_store)) {
            $operator->current_store = $this->makeStore($operator)->id;
            $operator->save();
        }
        $platformBag = [
            'title_text' => 'PLATFORM-TITLE', 'SITE_RTL' => 'off', 'cust_darklayout' => 'off',
            'color' => '#4361ee', 'enable_cookie' => 'off', 'defult_currancy' => 'USD',
            'defult_currancy_symbol' => '$', 'google_recaptcha_is_on' => 'off',
        ];
        foreach ($platformBag as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['name' => $name, 'created_by' => $operator->id, 'store_id' => $operator->current_store],
                ['value' => $value, 'created_at' => now(), 'updated_at' => now()]
            );
        }

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');
        \Illuminate\Support\Facades\Artisan::call('view:clear'); // compile the GAP-480 guard from live source

        /* premise: the page exists, is public (no `auth`), merchant A is the lowest-id merchant the
           old fail-open branch would have served, and nobody is signed in. */
        $this->assertNotNull(Route::getRoutes()->getByName('apps.pricing'),
            'premise: `GET /pricing` is gone, so this case is about a route that no longer exists');
        $this->assertNotContains('auth',
            Route::getRoutes()->getByName('apps.pricing')->gatherMiddleware(),
            'premise: `GET /pricing` gained `auth`, so it no longer reaches the no-principal state');
        $this->assertNull(auth()->user(), 'premise: a principal is signed in');

        $response = $this->get('/pricing');

        /* IT RENDERS — no longer a 500 on the undefined `guest.module.selection` route. */
        $this->assertNotSame(500, $response->getStatusCode(),
            'GAP-480 REGRESSED: the public pricing page is a 500 again. Either the '
            . "`@if(Route::has('guest.module.selection'))` guard in marketplace/pricing.blade.php was "
            . 'removed, or something else on the page throws — drive it with withoutExceptionHandling().');
        $this->assertSame(200, $response->getStatusCode(),
            'GAP-480: the public pricing page no longer returns 200 for an anonymous visitor.');

        /* IT READS THE PLATFORM OPERATOR'S BAG: the <title> carries the operator's title_text. */
        $response->assertSee('PLATFORM-TITLE');

        /* AND IT DISCLOSES NOTHING OF MERCHANT A — not in the body, not in captcha config. The
           currency marker is the one that bites the view fix end-to-end (the price text renders
           `$currancy_code`): with the vulnerable `getAdminAllSetting()` the view would show
           `alphaCUR`; with the fix it shows the platform operator's `USD`. */
        $response->assertDontSee('alphaCUR');
        $response->assertDontSee('alpha-RECAPTCHA-SECRET');
        $response->assertDontSee('alpha-storage');
        $response->assertDontSee('alpha-marker-value');
        $this->assertNotSame('alpha-RECAPTCHA-SECRET', config('captcha.secret'),
            'GAP-480: the public pricing page configured its captcha from a merchant bag again — the '
            . '`getSuperAdminAllSetting()` swap in HomeController::Pricing() regressed.');
    }

    /**
     * THE CENSUS. A new no-argument caller has to be looked at, because each one is a place the
     * branch above can be reached from.
     */
    public function test_every_no_argument_caller_is_accounted_for(): void
    {
        $measured = [];

        foreach ($this->phpSources() as $relative) {
            $source = str_ends_with($relative, '.blade.php')
                ? (string) file_get_contents(base_path($relative))
                : $this->sourceWithoutComments($relative);

            $hits = preg_match_all('/getAdminAllSetting\(\s*\)/', $source);

            if ($hits > 0) {
                $measured[$relative] = $hits;
            }
        }

        $phpOnly = array_filter($measured, fn (string $k): bool => ! str_ends_with($k, '.blade.php'),
            ARRAY_FILTER_USE_KEY);

        /*
         * COMPARE IN A CANONICAL ORDER, NOT THE FILESYSTEM'S. `$measured` is built in
         * `phpSources()` iteration order, which is the filesystem's and differs between machines;
         * `arsort` is stable (PHP 8.0+) so it PRESERVES that order for the many equal-count ("1")
         * entries, and an order-sensitive `assertSame` against a hand-ordered map then passes on
         * the machine the map was written on and fails on another. Measured: green locally, red in
         * CI's merge-base regression gate (2026-12-08). Sorting BOTH sides by key makes the
         * comparison depend only on which files have how many calls -- the census's actual subject
         * -- and not on directory-entry order. The per-file map's declared order no longer matters.
         */
        $expected = self::NO_ARGUMENT_CALLERS;
        ksort($expected);
        ksort($phpOnly);

        if (getenv('SEC26_DUMP')) {
            foreach ($phpOnly as $f => $n) { fwrite(STDERR, "        '$f' => $n,\n"); }
        }

        $this->assertSame(
            $expected,
            $phpOnly,
            'the no-argument `getAdminAllSetting()` population in PHP has moved. Every one of these '
            . 'is a place where `getAdminAllSetting()` can reach its last branch and serve the '
            . 'lowest-id merchant\'s settings, so a new one is a new place to classify -- which is '
            . 'what `P01-LEDGER-SEC-26` criterion 1 asks for. Classify it: does it run with a '
            . 'principal on the DEFAULT guard, or with a store resolvable from the route? If '
            . 'neither, it discloses.'
        );

        /* A FLOOR, set BELOW the measured 33 rather than at it, so that honest removal of a call
           site does not redden the gate while a collapse of the census still does. The per-file
           map above is what pins the exact population. */
        $this->assertGreaterThanOrEqual(20, array_sum($phpOnly),
            'the census found almost nothing, so it is green for the wrong reason');
    }

    // ---------------------------------------------------------------------------------------------

    private function settingsFor(User $merchant, $store, string $mark): void
    {
        $rows = [
            'google_recaptcha_is_on' => 'on',
            'google_recaptcha_secret' => $mark . '-RECAPTCHA-SECRET',
            'google_recaptcha_key' => $mark . '-RECAPTCHA-SITEKEY',
            'storage_setting' => $mark . '-storage',
            // A cosmetic value the public pricing VIEW renders (currency text). The recaptcha secret
            // only reaches output when the GoogleCaptcha module is active, which it is not for an
            // anonymous /pricing visitor -- so this currency marker is what makes the GAP-480 view
            // fix testable end-to-end: a leak shows `<mark>CUR` in the price text.
            'defult_currancy' => $mark . 'CUR',
        ];

        foreach ($rows as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /* A SECOND STORE OF THE SAME MERCHANT, to show the read has no store predicate. */
        $second = $this->makeStore($merchant);

        DB::table('settings')->insert([
            'name' => $mark . '-marker', 'value' => $mark . '-marker-value',
            'created_by' => $merchant->id, 'store_id' => $second->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<string> */
    private function phpSources(): array
    {
        $out = [];

        foreach (['app', 'routes', 'database', 'resources/views'] as $dir) {
            $base = base_path($dir);

            if (! is_dir($base)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $out[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
                }
            }
        }

        return $out;
    }
}
