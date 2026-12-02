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
 * THE CODE HAS **34 ACROSS 9**, and the gap is the census trap:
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
        'app/Http/Controllers/HomeController.php' => 2,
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
     * THE PUBLIC ROUTE THAT REACHES IT IS DEAD, AND BOTH HALVES ARE ASSERTED SEPARATELY so that
     * neither failure can be read as the other. `GAP-480`.
     */
    public function test_the_one_public_route_that_reaches_that_branch_is_a_500_for_everybody(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('apps.pricing'),
            'premise: `GET /pricing` is gone, so this case is about a route that no longer exists');

        $gathered = Route::getRoutes()->getByName('apps.pricing')->gatherMiddleware();

        $this->assertNotContains('auth', $gathered,
            'premise: `GET /pricing` has gained `auth`, so it no longer reaches the helper with no '
            . 'principal and this case is measuring something else');

        /* HALF ONE: the route name the view asks for is defined by nothing. */
        $this->assertNull(Route::getRoutes()->getByName('guest.module.selection'),
            'the route `guest.module.selection` now EXISTS, so `GET /pricing` may render -- and if '
            . 'it does, the helper-level disclosure above stops being latent through this route and '
            . 'becomes live on a public page. Re-measure before touching this assertion.');

        /* HALF TWO: the view really does ask for it. */
        $view = $this->sourceWithoutComments('resources/views/marketplace/pricing.blade.php');

        $this->assertStringContainsString("route('guest.module.selection')", $view,
            'the pricing view no longer calls the undefined route, so the 500 may be gone. That is '
            . 'good news and it changes the reachability finding above: re-drive the page.');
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

        arsort($phpOnly);

        if (getenv('SEC26_DUMP')) {
            foreach ($phpOnly as $f => $n) { fwrite(STDERR, "        '$f' => $n,\n"); }
        }

        $this->assertSame(
            self::NO_ARGUMENT_CALLERS,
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
