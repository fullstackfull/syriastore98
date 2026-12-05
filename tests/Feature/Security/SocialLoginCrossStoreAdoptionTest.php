<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Setting;
use App\Models\Store;
use App\Scopes\StoreScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use PHPUnit\Framework\Attributes\Test;

/**
 * `P4-F101` — THREE VENDORED SOCIAL BUTTONS ADOPT ANOTHER TENANT'S SHOPPER ACCOUNT.
 * =================================================================================================
 *
 * Three of the eight vendored social sign-in modules resolve a returning storefront shopper with no
 * store predicate and log the result straight into the `customers` guard:
 *
 *   `GoogleLogin::handleGoogleCallback()`        `Customer::where('social_id', $user->id)->first()`
 *   `Signinwithgithub::handleGithubCallback()`   `Customer::where('social_id', $user->id)->first()`
 *   `SignInWithSlack::handleSlackCallback()`     `Customer::where('email', $user->email)->first()`
 *
 * followed by `Auth::guard('customers')->login($row)`. Five siblings scope correctly (Bitbucket,
 * Facebook, LinkedIn, Outlook, Twitter), as does the host's own `CustomerLoginController::login()`
 * and even GoogleLogin's OWN new-user branch, whose `attempt()` passes `'store_id' => ...`. So the
 * omission is in the returning-user branch only, and the correct predicate is established from the
 * siblings rather than asserted.
 *
 * **Slack's is the worst of the three**: keyed on `email` alone, it adopts a row that has no
 * `social_type` at all — an ordinary password account, on any store, belonging to somebody else.
 *
 * WHY THE TENANT SCOPE DOES NOT SAVE IT. `Customer` IS in `config/tenancy.php`'s `scoped_models`,
 * so it normally filters. But the callback route is `{slug}/auth/<provider>/call-back` carrying
 * plain `web` with **no `ActiveTheme`**, so `StoreScope::storefrontStoreId()` returns null,
 * `resolveTenant()` is `MODE_UNRESOLVED`, and `null_tenant => 'open'` adds **no predicate**. This
 * is CLAUDE.md's rule exactly: *never let the scope be your only tenant check.*
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FIX IS HOST-SIDE, ON THE `S29` PRECEDENT -- BUT NOT IN `S29`'s PLACE
 * -------------------------------------------------------------------------------------------------
 *
 * `packages/workdo/` is vendored and under a modification guard, so the control cannot be in the
 * modules. `S29` put its control in `CustomerLoginController::login()` — and that cannot work here,
 * because S29's own write-up says why: *"the social button keeps working, because the modules
 * authenticate through `Auth::guard('customers')->attempt()` and never reach this controller."* The
 * same is true of `login()`. So the precedent is the MECHANISM (host-side, modules untouched), not
 * the location.
 *
 * The control is `App\Http\Middleware\RefuseCrossStoreCustomerSession`, appended to the `web`
 * group — the mechanism the tenancy skill prescribes for containing a vendored module, because a
 * group registration survives `route:cache` (the cache stores declared middleware NAMES
 * unexpanded) and a route re-declaration cannot drop it.
 *
 * **AND AN AUTH EVENT LISTENER WOULD NOT HAVE WORKED, which is worth recording because it is the
 * obvious first choice.** `SessionGuard::login()` fires `Illuminate\Auth\Events\Login` and THEN
 * calls `setUser($user)`. A listener that calls `logout()` therefore has its work undone inside the
 * same call: the session is cleared but `$this->user` is re-set and `loggedOut` reset to false, so
 * `auth('customers')->check()` is **true** for the rest of the request and
 * `assertAuthenticated()` would pass against a refused login. Read from the framework source
 * before writing the middleware, not after a red test.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PREMISE, AND A MEASURED CORRECTION TO WHAT THE FINDING ASKED FOR
 * -------------------------------------------------------------------------------------------------
 *
 * `P4-F101`'s step 1 says: *"Insert an `add_on_managers` row for `GoogleLogin` so
 * `PackageServiceProvider` registers its routes, then ASSERT the route exists."* **MEASURED, the row
 * does NOT register the routes.** `PackageServiceProvider::register()` defers
 * `loadDynamicAddons()` into `$this->app->booted(...)`, which has already fired by the time a test
 * body runs — and when it fired, `Schema::hasTable('add_on_managers')` was false, because
 * `RefreshDatabase` migrates AFTER the application boots. Inserting the row afterwards changes
 * nothing anything reads, exactly as CLAUDE.md says of `Module::find()`'s `rememberForever`.
 *
 * So the row is inserted — it is the production premise and this file asserts it — and the routes
 * are registered the way the module's own file registers them: `addPsr4()` in the shape
 * `loadAddons()` uses, then `require` of `packages/workdo/<M>/src/routes/web.php`, which carries its
 * own `Route::middleware(['web'])->group(...)`. That reproduces production's declaration rather
 * than imitating it, and `assertRouteRegistered()` proves it in BOTH directions: the route is absent
 * before and present after.
 *
 * **ONE TRAP COST A MEASUREMENT.** Composer's `ClassLoader` caches NEGATIVE lookups in
 * `missingClasses`, so a single `class_exists()` BEFORE `addPsr4()` poisons it and `findFile()`
 * returns false forever after — with the prefix correctly registered and the file present. The
 * first run of this experiment read *"class autoloadable after addPsr4: false"* for exactly that
 * reason and nearly closed the question the wrong way. Never touch the class before registering the
 * prefix.
 */
final class SocialLoginCrossStoreAdoptionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @var array<string, bool> modules whose PSR-4 prefix this process has registered */
    private static array $loaded = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureSocialColumns();
    }

    /**
     * `customers.social_id` / `social_type` come from a MODULE migration, so they can be absent.
     * Created in the shape the module declares, and asserted — the pattern `CredentialBoundaryTest`
     * already uses, so the test measures the control and not the environment.
     */
    private function ensureSocialColumns(): void
    {
        if (! Schema::hasColumn('customers', 'social_id')) {
            Schema::table('customers', function ($table) {
                $table->string('social_id')->nullable();
            });
        }

        if (! Schema::hasColumn('customers', 'social_type')) {
            Schema::table('customers', function ($table) {
                $table->string('social_type')->nullable();
            });
        }

        $this->assertTrue(Schema::hasColumn('customers', 'social_id'),
            'PREMISE FAILED: customers.social_id is absent, so the module lookup this file is '
            . 'about cannot run and every assertion below would be vacuous.');
        $this->assertTrue(Schema::hasColumn('customers', 'social_type'),
            'PREMISE FAILED: customers.social_type is absent.');
    }

    /**
     * Load a vendored social module the way production does, and prove the route arrived.
     *
     * The `add_on_managers` row is the production premise and is written; see the class docblock for
     * why it is measured to be inert in-process and what is done instead.
     */
    private function loadSocialModule(string $module, string $routeName): void
    {
        $this->assertFalse(
            RouteFacade::has($routeName),
            'PREMISE FAILED: ' . $routeName . ' is already registered before the module was '
            . 'loaded. This assertion is the other direction of the premise -- without it, a test '
            . 'that loads nothing still passes and proves nothing about module code.'
        );

        DB::table('add_on_managers')->updateOrInsert(
            ['module' => $module],
            ['name' => $module, 'is_enable' => 1]
        );

        $this->assertTrue(
            DB::table('add_on_managers')->where('module', $module)->where('is_enable', 1)->exists(),
            'PREMISE FAILED: the add_on_managers row was not written.'
        );

        if (! isset(self::$loaded[$module])) {
            /*
             * PSR-4 BEFORE ANY `class_exists`, for the measured reason in the class docblock:
             * Composer's negative cache makes the first miss permanent. In the shape
             * `loadAddons()` uses -- the prefix and path from the module's own composer.json.
             */
            $loader = require base_path('vendor/autoload.php');
            $loader->addPsr4('Workdo\\' . $module . '\\', base_path('packages/workdo/' . $module . '/src/'));
            self::$loaded[$module] = true;
        }

        require base_path('packages/workdo/' . $module . '/src/routes/web.php');
        RouteFacade::getRoutes()->refreshNameLookups();

        $this->assertTrue(
            RouteFacade::has($routeName),
            'PREMISE FAILED: ' . $routeName . ' is still not registered, so driving it would hit a '
            . '404 and this file would pass against nothing -- the blindness that made '
            . '`test_the_vendored_social_login_literals_remain_unrouted` vacuous.'
        );
    }

    /** The provider's settings for one store, so the callback gets past its own config block. */
    private function writeProviderSettings(Store $store, array $settings): void
    {
        foreach ($settings as $name => $value) {
            Setting::updateOrCreate(
                ['name' => $name, 'created_by' => (int) $store->created_by, 'store_id' => (int) $store->id],
                ['value' => $value]
            );
        }

        /* `getAdminAllSetting()` memoises the owner through `Cache::remember("user_{id}")`, so a
           stale entry would serve the pre-fixture row (CLAUDE.md). */
        Cache::forget('user_' . (int) $store->created_by);
    }

    /**
     * Stub the provider at the FACADE. Never a real provider: the point is the lookup that follows,
     * and a live HTTP call would make this a network test.
     */
    private function stubSocialite(string $driver, string $id, string $email): void
    {
        $user = new \Laravel\Socialite\Two\User();
        $user->id = $id;
        $user->email = $email;
        $user->user = ['given_name' => 'Given', 'family_name' => 'Family', 'name' => 'Given Family'];
        $user->name = 'Given Family';

        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->andReturn($user);
        $provider->shouldReceive('stateless')->andReturnSelf();

        Socialite::shouldReceive('driver')->with($driver)->andReturn($provider);
    }

    /** @var array<int, string|null> the `remember_token` each fixture row was created with */
    private array $rememberTokenBefore = [];

    /**
     * A customer row, written straight through so no scope can hide it.
     *
     * The `remember_token` is seeded and remembered, so `assertNotAdopted()` can prove the control
     * did not WRITE to the foreign tenant's row -- which `SessionGuard::logout()` would do by
     * cycling it. A null token would make that assertion vacuous, so one is set.
     */
    private function makeCustomer(int $storeId, array $attributes = []): int
    {
        $ref = $this->uniqueFixtureRef();

        $id = (int) DB::table('customers')->insertGetId(array_merge([
            'remember_token' => 'remember-' . $ref,
            'first_name' => 'Shopper',
            'last_name' => $ref,
            'email' => 'shopper-' . $ref . '@example.test',
            'password' => bcrypt('a-real-password'),
            'type' => 'customer',
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        $this->rememberTokenBefore[$id] = DB::table('customers')->where('id', $id)->value('remember_token');

        return $id;
    }

    /**
     * PREMISE: THE CALLBACK REACHED THE LOOKUP, rather than bailing out of its own `catch`.
     *
     * ALL THREE CONTROLLERS WRAP EVERYTHING IN `try { ... } catch (Exception $e)` AND REDIRECT TO
     * `customer.login`. So a fixture whose settings keys are wrong — a missing array key is a
     * warning, which Laravel promotes to `ErrorException` — produces a tidy 302 and a test that
     * passes having executed none of the code it is about. **That happened:** the GitHub case was
     * written with `Github_client_secret` where the controller reads `Github_client_secret_key`,
     * and it passed on the unfixed application. GoogleLogin's keys were right by luck.
     *
     * The success path redirects to `landing_page`; the catch redirects to `customer.login`. They
     * are both 302, which is CLAUDE.md's point about keying on the REASON — so this asserts the
     * LANDED PATH -- AND THAT FIRST VERSION BROKE ON THE FIX, WHICH IS THE SECOND TIME IN THIS
     * FILE THAT KEYING ON A STATUS COST A READING. It asserted the redirect target did not contain
     * `login`. Right against the unfixed application; wrong the moment the control shipped, because
     * **the refusal also sends the shopper to `customer.login`** -- so the premise read a working
     * control as a never-reached lookup. Three 302s, three different facts.
     *
     * What separates them is the FLASH. The modules' `catch` arms say *"Login canceled Please try
     * again."* and, in GoogleLogin's config arm, *"Google login is not configured properly."*; the
     * host control says something else entirely. So this refuses exactly those two sentences and
     * nothing else, and it cannot be satisfied by any redirect target.
     */
    private function assertReachedTheLookup($response): void
    {
        $flash = (string) ($response->getSession()?->get('error') ?? '');

        /*
         * SLACK'S CATCH STRING CANNOT BE LISTED, WHICH IS WHY THIS IS NOT A DENY-LIST ANY MORE.
         * Google's and GitHub's catch arms flash fixed sentences; **Slack's is
         * `->with('error', $e->getMessage())`** -- an arbitrary exception message -- so no list of
         * bail strings can cover it. An independent review found that the previous deny-list left
         * the Slack cases non-vacuous only by luck (two mutants happen to filter on them).
         *
         * So this asks the POSITIVE question instead: did the request reach an adjudication at all?
         * Exactly two outcomes mean it did -- a shopper was signed in, or THIS control refused one
         * and said so in its own words. The `catch` produces neither, whatever its message.
         */
        $signedIn = auth('customers')->user() !== null;
        $refusedByTheControl = str_contains($flash, 'belongs to a different store');

        $this->assertTrue(
            $signedIn || $refusedByTheControl,
            'PREMISE FAILED: the request reached no adjudication -- nobody was signed in and the '
            . "host control did not refuse anyone, so the module's social lookup never ran and "
            . 'this case proves nothing. The usual cause is a settings key the controller reads '
            . 'under a different name: a missing array key is a warning, Laravel promotes it, and '
            . "the module's own `catch (Exception)` swallows it. Flash was: " . $flash
        );
    }

    /**
     * A SHOPPER WHO DID NOT SIGN IN ON THIS REQUEST IS LEFT ALONE -- THE FALSE-LOGOUT DIRECTION.
     *
     * This is the OTHER half of F1 and it had no test at all. The control fires on a CHANGE of
     * `customers`-guard identity across the request, so a shopper who was already signed in and
     * merely browses is untouched. Nothing asserted that, because the only case driving the
     * fail-closed branch drives a SIGN-IN -- so an edit that dropped the identity clause would
     * reopen the F1 adoption bypass AND start logging legitimate shoppers out, and only the F1
     * case would have said so, naming the adoption rather than the lockout.
     *
     * -------------------------------------------------------------------------------------------
     *  THE FIRST VERSION OF THIS CASE WAS VACUOUS, AND ITS OWN MUTANT SAID SO.
     * -------------------------------------------------------------------------------------------
     *
     * It drove `/no-such-store-slug/`, `/login` and `/`, and passed -- but
     * `A4-the-identity-clause-is-dropped-and-browsers-are-logged-out` SURVIVED. Measured: there is
     * **no bare `{slug}` route**, so the unknown-slug URL was a 404 and group middleware never ran
     * at all, while `/login` and `/` carry no slug and return at the absent-slug branch before the
     * comparison. The case asserted a shopper was not logged out by a control that had not
     * executed. The reason is worth keeping: the premise that counts 81 slug-first routes STRIPS a
     * leading `api` segment, so those are `api/{slug}/...` API routes -- and the base `web` group,
     * where this middleware actually runs, has **zero** slug-first GET routes. Storefront slug
     * routes arrive from the add-on MODULES.
     *
     * So this drives a module route, with Socialite stubbed to THROW, which is what makes "no
     * sign-in happened on this request" deterministic rather than incidental. The two legs are the
     * two reasons the slug branch is reached with a live session: a slug naming ANOTHER store (the
     * realistic case -- a store-A shopper opening store B's page) and a slug naming no store at
     * all (F2's branch).
     */
    #[Test]
    public function test_a_shopper_browsing_is_not_logged_out_when_no_sign_in_happened(): void
    {
        $this->loadSocialModule('SignInWithSlack', 'slack.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->writeProviderSettings($storeB, [
            'slack_client_id' => 'id',
            'slack_client_secret' => 'secret',
            'slack_redirect' => 'https://example.test/cb',
        ]);

        $shopper = $this->makeCustomer((int) $storeA->id, ['email' => 'browsing@example.test']);

        /* A provider that THROWS: the module's own `catch` runs and nobody is signed in. */
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andThrow(new \RuntimeException('no provider in a test'));
        Socialite::shouldReceive('driver')->with('slack')->andReturn($provider);

        foreach ([
            "another store's slug" => $storeB->slug,
            'a slug that names no store' => 'no-such-store-slug-4k2b',
        ] as $what => $slug) {
            $this->asAShopper(Customer::withoutGlobalScope(StoreScope::class)->find($shopper));

            $this->assertSame($shopper, (int) auth('customers')->id(),
                'PREMISE FAILED (' . $what . '): the shopper is not signed in before the request.');

            $response = $this->get('/' . $slug . '/auth/slack/call-back');

            /* PREMISE: the route MATCHED, so the `web` group -- and this control -- actually ran.
               A 404 here is how the first version of this case proved nothing. */
            $this->assertNotSame(404, $response->getStatusCode(),
                'PREMISE FAILED (' . $what . '): no route matched, so group middleware never ran '
                . 'and this leg cannot see a false logout.');
            $this->assertNotSame(500, $response->getStatusCode(),
                'the control crashed the request for ' . $what . '.');

            $this->assertSame(
                $shopper,
                (int) (auth('customers')->id() ?? 0),
                'FALSE LOGOUT on ' . $what . ': the shopper performed no sign-in on this request, '
                . 'so the control must return at the identity comparison before it reads a slug. '
                . 'If this fails, that clause has been weakened or dropped -- which also reopens '
                . 'the F1 adoption bypass, and that case names the adoption, not this lockout.'
            );
        }
    }

    /**
     * A SHOPPER SESSION WITH THE DEFAULT GUARD LEFT WHERE THE PRODUCT LEAVES IT.
     *
     * `actingAs($c, 'customers')` alone makes `customers` the DEFAULT guard for the rest of the
     * test, which is the hiding trap CLAUDE.md names: `auth()->user()` and `getCurrentStore()`
     * then answer for the shopper, where in production they read `web` and answer null. Benign in
     * these cases -- the control names its guard explicitly on every read -- but a test's
     * principal set should match production's, so the shopper sits BESIDE a `web` default exactly
     * as a real visitor holding both sessions does.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /**
     * THE SLUG RULE IN THE CONTROL AGREES WITH THE PROJECT HELPER, ACROSS THE WHOLE ROUTE TABLE.
     *
     * `RefuseCrossStoreCustomerSession::routeStoreSlug()` duplicates `getRouteStoreId()`'s
     * extraction rule, because the control needs "no slug parameter" and "slug names no store"
     * apart while the helper collapses both into null. A duplicated rule drifts, so this pins it:
     * for every route in the booted table, the control's answer is non-null exactly when the REAL
     * HELPER resolves a store from that route.
     *
     * -------------------------------------------------------------------------------------------
     *  IT USED TO COMPARE THE CONTROL AGAINST A THIRD COPY, AND SO GUARDED THE WRONG PAIR.
     * -------------------------------------------------------------------------------------------
     *
     * Until 2026-12-01 this test never called `getRouteStoreId()`. It re-implemented the rule
     * inline and compared the control to THAT -- so two copies had become three, and the sentence
     * above ("this pins it") was not what was asserted: had the helper changed, this test would
     * have stayed green while the control drifted silently. An independent review found it. The
     * loop now binds the request into the container and calls the real function, which is the only
     * version of this test that can fail for the reason it claims. (The two implementations were
     * verified character-for-character identical at the time of the fix, including the `api`
     * segment strip and the `storeSlug`-before-`slug` order -- so the repair changes no verdict
     * today; it changes which future change is caught.)
     *
     * ONE CAVEAT THIS DOES NOT COVER, STATED RATHER THAN IMPLIED: both premises below are
     * satisfiable from `routes/api.php`'s `{slug}` block alone, so they establish that the route
     * table contains enough `{slug}` routes for the comparison to mean something -- NOT that the
     * `web` group, where this middleware actually runs, has that distribution.
     *
     * AND THAT GAP IS NOT HYPOTHETICAL -- IT IS MEASURED, BY THE CASE BELOW. The base `web` group
     * has **zero** slug-first GET routes; every one of the 81 counted here is `api/{slug}/...`,
     * which this loop sees only because it strips a leading `api` segment exactly as the helper
     * does. Storefront slug routes come from the add-on MODULES. That is why
     * `test_a_shopper_browsing_is_not_logged_out_when_no_sign_in_happened` loads a module instead
     * of driving a bare slug URL, and why its first version proved nothing.
     *
     * AND IT IS WHY THE RULE IS NOT `$route->parameter('slug')`: measured here, **126 routes carry
     * a `{slug}` parameter and 45 do not have it first** -- add-on, product and page slugs. Under
     * the control's fail-closed branch, reading it raw would log a shopper out on a panel page.
     */
    #[Test]
    public function test_the_slug_rule_agrees_with_the_project_helper(): void
    {
        $control = new \ReflectionMethod(
            \App\Http\Middleware\RefuseCrossStoreCustomerSession::class,
            'routeStoreSlug'
        );
        $control->setAccessible(true);
        $middleware = new \App\Http\Middleware\RefuseCrossStoreCustomerSession();

        /*
         * TWO REAL STORES, so the helper's own `Store::where('slug', ...)` can answer non-null.
         * `getRouteStoreId()` returns an id, not a slug, so "the helper read a slug" is only
         * observable when the slug it reads names a store that exists. Set through Eloquent and
         * not `DB::table()`: `Store` is one of the `Cachable` models, and a builder write that
         * never reaches the model layer would leave the helper's own read serving the pre-write
         * row -- the stale-read hazard CLAUDE.md records, which would make this pin answer about
         * a slug no store has.
         */
        [, $slugStore] = $this->makeTenant();
        $slugStore->slug = 'a-slug';
        $slugStore->save();

        [, $storeSlugStore] = $this->makeTenant();
        $storeSlugStore->slug = 'a-store-slug';
        $storeSlugStore->save();

        $withSlugParam = 0;
        $slugNotFirst = 0;
        $disagreements = [];
        $helperAgreedSomewhere = 0;

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $segments = explode('/', ltrim($route->uri(), '/'));

            if (($segments[0] ?? '') === 'api') {
                array_shift($segments);
            }

            $hasSlugParam = in_array('slug', $route->parameterNames(), true);
            $hasStoreSlugParam = in_array('storeSlug', $route->parameterNames(), true);

            if ($hasSlugParam) {
                $withSlugParam++;

                if (! in_array($segments[0] ?? '', ['{slug}', '{slug?}'], true)) {
                    $slugNotFirst++;
                }
            }


            /* The control reads the ROUTE only -- never the request's own path -- so one constant
             * request serves every route here. Building one per route URI instead was a harness
             * fault: the root route's `uri()` is `/`, so `'/' . $route->uri()` is `//`, which
             * Symfony parses as an empty authority and refuses with `Invalid URI` (measured:
             * 1 of 1496 routes). `bind()` is still needed, because `setParameter()` calls
             * `parameters()`, which throws on an unbound route. */
            $request = \Illuminate\Http\Request::create('/');
            $bound = clone $route;
            $bound->bind($request);
            $bound->setParameter('slug', 'a-slug');

            if ($hasStoreSlugParam) {
                $bound->setParameter('storeSlug', 'a-store-slug');
            }

            $request->setRouteResolver(fn () => $bound);

            /*
             * THE REAL HELPER, NOT A RE-IMPLEMENTATION OF ITS RULE. `getRouteStoreId()` reads
             * `request()` out of the container, so the request has to be bound there the way the
             * framework binds it. This is the entire point of the fix: comparing the control to a
             * copy of the rule written here made TWO copies into THREE and pinned the wrong pair --
             * the helper could change and this test would stay green while the control drifted.
             */
            $this->app->instance('request', $request);
            $helperRead = getRouteStoreId() !== null;

            $controlSaw = $control->invoke($middleware, $request) !== null;

            if ($helperRead) {
                $helperAgreedSomewhere++;
            }

            if ($controlSaw !== $helperRead) {
                $disagreements[] = $route->uri() . ' (control: ' . var_export($controlSaw, true)
                    . ', helper: ' . var_export($helperRead, true) . ')';
            }
        }

        $this->assertGreaterThan(50, $withSlugParam,
            'PREMISE FAILED: almost no route carries a {slug} parameter, so this comparison is '
            . 'vacuous. Found ' . $withSlugParam . '.');
        $this->assertGreaterThan(10, $slugNotFirst,
            'PREMISE FAILED: no route has {slug} in a non-first position, so the rule this pins '
            . 'would be equivalent to a raw parameter read and the control could be simplified. '
            . 'Found ' . $slugNotFirst . ' of ' . $withSlugParam . '.');

        $this->assertGreaterThan(50, $helperAgreedSomewhere,
            'PREMISE FAILED: the real helper resolved a store on almost no route, so "they agree" '
            . 'would be two implementations both answering null everywhere and this comparison '
            . 'would pass with the control gutted. Found ' . $helperAgreedSomewhere . '.');

        $this->assertSame([], array_slice($disagreements, 0, 10),
            "The control's slug rule has drifted from `getRouteStoreId()`'s. It is a deliberate "
            . "copy, because the control needs \"no slug parameter\" and \"slug names no store\" "
            . "apart; if the helper changed, change both.\n  "
            . implode("\n  ", array_slice($disagreements, 0, 10)));
    }

    /**
     * The refusal, keyed on the REASON rather than on a status.
     *
     * A 302 from the module's success path and a 302 from its `catch` are the same status and
     * opposite facts, so what is asserted is the SESSION: nobody is authenticated on the
     * `customers` guard, and in particular not the foreign row. `withoutGlobalScope(StoreScope)` on
     * the read-back, because a plain `Customer::find()` answers against whichever tenant happens to
     * be resolved and would pass either way (CLAUDE.md).
     */
    private function assertNotAdopted(int $foreignCustomerId, Store $thisStore): void
    {
        $principal = auth('customers')->user();

        if ($principal !== null) {
            $this->assertNotSame(
                $foreignCustomerId,
                (int) $principal->id,
                'ADOPTED: the social callback signed the shopper in as a customer row belonging to '
                . 'another store. That is a cross-tenant account takeover through a sign-in button.'
            );

            $this->assertSame(
                (int) $thisStore->id,
                (int) $principal->store_id,
                'the authenticated shopper belongs to a different store than the one whose '
                . 'callback was driven.'
            );
        }

        $foreign = Customer::withoutGlobalScope(StoreScope::class)->find($foreignCustomerId);

        $this->assertNotNull($foreign, 'PREMISE FAILED: the foreign row is gone, so this proves nothing.');
        $this->assertNotSame(
            (int) $thisStore->id,
            (int) $foreign->store_id,
            'PREMISE FAILED: the foreign row now belongs to the store under test, so there was no '
            . 'cross-store case to refuse.'
        );

        /*
         * THE MODULE'S SUCCESS FLASH MUST NOT SURVIVE THE REFUSAL. All three callbacks flash
         * "You have successfully logged in." BEFORE this middleware runs, and neither
         * `logoutCurrentDevice()` nor `regenerateToken()` touches the flash bag -- so a refused
         * shopper was shown success beside the refusal. Found by independent review.
         */
        $this->assertStringNotContainsString(
            'successfully logged in',
            (string) (session('success') ?? ''),
            'the refused shopper is still being shown the module\'s success message. The module '
            . 'flashes it before this control runs and `logoutCurrentDevice()` does not clear the '
            . 'flash bag.'
        );

        /*
         * AND THE CONTROL MUST NOT WRITE TO THE FOREIGN TENANT'S ROW. `SessionGuard::logout()`
         * cycles `remember_token`, so an ISOLATION control would mutate the very row it is
         * protecting -- and could be replayed to keep a victim's remember-me cookie permanently
         * dead. `logoutCurrentDevice()` clears this session only. Found by independent review.
         */
        $this->assertSame(
            $this->rememberTokenBefore[$foreignCustomerId] ?? null,
            DB::table('customers')->where('id', $foreignCustomerId)->value('remember_token'),
            'the control changed the foreign tenant\'s remember_token. An isolation control must '
            . 'not write to the row it is isolating: `logout()` cycles that token, '
            . '`logoutCurrentDevice()` does not.'
        );
    }

    // ---------------------------------------------------------------------------------------
    // GoogleLogin -- `social_id` alone
    // ---------------------------------------------------------------------------------------

    #[Test]
    public function test_google_does_not_adopt_another_stores_customer_by_social_id(): void
    {
        $this->loadSocialModule('GoogleLogin', 'google.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'Google_client_id' => 'cid',
            'Google_client_secret_key' => 'secret',
        ]);

        $foreign = $this->makeCustomer((int) $storeA->id, [
            'social_id' => 'shared-sub-1',
            'social_type' => 'google',
            'email' => 'victim@example.test',
        ]);

        $this->stubSocialite('google', 'shared-sub-1', 'victim@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/google/call-back');

        $this->assertReachedTheLookup($response);
        $this->assertNotAdopted($foreign, $storeB);
    }

    /** PRESERVATION: the shopper's OWN store row still signs in. A denial alone is not a fix. */
    #[Test]
    public function test_google_still_signs_in_a_customer_of_this_store(): void
    {
        $this->loadSocialModule('GoogleLogin', 'google.callback');

        [, $storeB] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'Google_client_id' => 'cid',
            'Google_client_secret_key' => 'secret',
            'Google_authorized_url' => 'https://example.test/cb',
        ]);

        $mine = $this->makeCustomer((int) $storeB->id, [
            'social_id' => 'own-sub-9',
            'social_type' => 'google',
            'email' => 'mine@example.test',
        ]);

        $this->stubSocialite('google', 'own-sub-9', 'mine@example.test');

        $this->get('/' . $storeB->slug . '/auth/google/call-back');

        $this->assertNotNull(auth('customers')->user(),
            'the shopper whose own store row carries this social id was refused. The control must '
            . 'refuse an ADOPTION, never a legitimate sign-in.');
        $this->assertSame($mine, (int) auth('customers')->user()->id);
    }

    /**
     * PRESERVATION, THE OTHER HALF: a BRAND-NEW provider identity still creates a customer on this
     * store and signs them in.
     *
     * This is the module's `else` branch — `Customer::create([... 'store_id' => $store->id])` then
     * `attempt([... 'store_id' => $newUser->store_id])`, which is one of the six places the
     * codebase already scopes correctly. A control that refused this would have broken sign-up
     * through the button entirely, and the adoption cases alone cannot see that.
     */
    #[Test]
    public function test_google_still_creates_and_signs_in_a_brand_new_shopper(): void
    {
        $this->loadSocialModule('GoogleLogin', 'google.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'Google_client_id' => 'cid',
            'Google_client_secret_key' => 'secret',
        ]);

        /* A store-A row exists with a DIFFERENT identity, so the fixture has a second tenant to be
           wrongly adopted into and the new-user branch is reached on its merits. */
        $this->makeCustomer((int) $storeA->id, [
            'social_id' => 'someone-else', 'social_type' => 'google',
        ]);

        $this->stubSocialite('google', 'brand-new-sub', 'brand-new@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/google/call-back');

        $this->assertReachedTheLookup($response);

        $created = Customer::withoutGlobalScope(StoreScope::class)
            ->where('social_id', 'brand-new-sub')->first();

        $this->assertNotNull($created,
            'the new-user branch no longer creates the shopper, so sign-up through the button is '
            . 'broken. The control must refuse an ADOPTION and nothing else.');
        $this->assertSame((int) $storeB->id, (int) $created->store_id,
            'the new shopper was created on the wrong store.');
        $this->assertNotNull(auth('customers')->user(),
            'the brand-new shopper was created and then refused a session.');
        $this->assertSame((int) $created->id, (int) auth('customers')->user()->id);
    }

    // ---------------------------------------------------------------------------------------
    // Signinwithgithub -- `social_id` alone, and the directory is spelled `inwith`
    // ---------------------------------------------------------------------------------------

    #[Test]
    public function test_github_does_not_adopt_another_stores_customer_by_social_id(): void
    {
        $this->loadSocialModule('Signinwithgithub', 'github.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        /* `Github_client_secret_key`, NOT `Github_client_secret` -- the key the controller reads.
           MY FIRST VERSION GUESSED AND THE CASE PASSED VACUOUSLY: a missing array key raises a
           warning, Laravel promotes it, the module's own `catch (Exception)` swallows it into a
           redirect to `customer.login`, and the lookup this file is about never ran. The
           `assertReachedTheLookup()` premise below exists because of that, and GoogleLogin's keys
           were right by luck rather than by checking. */
        $this->writeProviderSettings($storeB, [
            'Github_client_id' => 'cid',
            'Github_client_secret_key' => 'secret',
        ]);

        $foreign = $this->makeCustomer((int) $storeA->id, [
            'social_id' => 'gh-shared-1',
            'social_type' => 'github',
            'email' => 'ghvictim@example.test',
        ]);

        $this->stubSocialite('github', 'gh-shared-1', 'ghvictim@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/github/callback');

        $this->assertReachedTheLookup($response);
        $this->assertNotAdopted($foreign, $storeB);
    }

    // ---------------------------------------------------------------------------------------
    // SignInWithSlack -- `email` alone, which adopts a PASSWORD account
    // ---------------------------------------------------------------------------------------

    /**
     * SLACK'S EXTRA ARM, AND IT IS THE WORST CASE IN THE FINDING: the adopted row has **no
     * `social_type` at all**. It is an ordinary password account on another store, and an email
     * match alone hands its session to whoever can authenticate that address at Slack.
     */
    #[Test]
    public function test_slack_does_not_adopt_a_password_account_by_email_alone(): void
    {
        $this->loadSocialModule('SignInWithSlack', 'slack.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        /* Slack reads these three with `?? null`, so unlike the other two its config block cannot
           throw on a missing key -- which is why this case reproduced before the keys were right.
           Written correctly anyway, so the fixture states the real configuration. */
        $this->writeProviderSettings($storeB, [
            'slack_client_id' => 'cid',
            'slack_secret_key' => 'secret',
            'slack_redirect_url' => 'https://example.test/cb',
        ]);

        $foreign = $this->makeCustomer((int) $storeA->id, [
            'email' => 'password-only@example.test',
            'social_id' => null,
            'social_type' => null,
        ]);

        $this->stubSocialite('slack', 'slack-sub-1', 'password-only@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/slack/call-back');

        $this->assertReachedTheLookup($response);
        $this->assertNotAdopted($foreign, $storeB);

        $row = DB::table('customers')->where('id', $foreign)->first();
        $this->assertNull($row->social_type,
            'the refused row gained a social_type, so the callback wrote to another store\'s '
            . 'password account on its way to being refused.');
    }

    /**
     * PRESERVATION FOR SLACK, whose predicate is `email`: a shopper whose OWN store row carries
     * that address still signs in. Slack needs its own preservation arm because its lookup key is
     * different from the other two, so a control that happened to work for `social_id` could still
     * refuse every Slack sign-in.
     */
    #[Test]
    public function test_slack_still_signs_in_a_customer_of_this_store_by_email(): void
    {
        $this->loadSocialModule('SignInWithSlack', 'slack.callback');

        [, $storeB] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'slack_client_id' => 'cid',
            'slack_secret_key' => 'secret',
            'slack_redirect_url' => 'https://example.test/cb',
        ]);

        $mine = $this->makeCustomer((int) $storeB->id, ['email' => 'slack-mine@example.test']);

        $this->stubSocialite('slack', 'slack-sub-2', 'slack-mine@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/slack/call-back');

        $this->assertReachedTheLookup($response);
        $this->assertNotNull(auth('customers')->user(),
            'the shopper whose own store row carries this email was refused.');
        $this->assertSame($mine, (int) auth('customers')->user()->id);
    }

    /**
     * MEASURED AND ESCALATED, NOT FIXED: SLACK STILL ADOPTS A PASSWORD ACCOUNT **WITHIN ONE STORE**.
     *
     * Found by applying the `tenant-authz-reviewer` checklist to the control rather than to the
     * modules, and it is the honest limit of this change. `SignInWithSlack` keys on `email` alone,
     * so a shopper who can authenticate an address at Slack is signed in as whatever `customers`
     * row holds that address — **including an ordinary password account with no `social_type`**.
     * The host control refuses that only when the row belongs to a DIFFERENT store, because the
     * store is the only thing it can judge; when the victim's password account is on the SAME store
     * as the button, `store_id` matches and the control passes it through.
     *
     * `P4-F101`'s own harm statement names both halves — *"adopted into another tenant's account
     * **or into a local password account that is not theirs**"* — so this is in the finding and is
     * deliberately left open.
     *
     * WHY IT IS NOT FIXED HERE. Refusing an email match against a password row would change **who
     * can sign in to an existing account**, not merely refuse an adoption: linking a social
     * identity to an existing account by verified email is a journey many products intend, and
     * Slack's address is verified by Slack. Whether this product intends it is a decision about
     * identity, and the standing rule sends that to the owner rather than to a lane. The five
     * scoped siblings do not answer it either — they scope by store, not by `social_type`, so the
     * codebase has no precedent to copy the way it had one for the store predicate.
     *
     * PINNED AS `MEASURED` SO IT CANNOT BE READ AS COVERAGE, which is the convention `SAAS-005`
     * uses for behaviour that is preserved pending a decision. If the owner decides an email match
     * may not adopt a password row, THIS CASE INVERTS — and it is the one that will say so.
     */
    #[Test]
    public function test_MEASURED_slack_still_adopts_a_same_store_password_account_by_email(): void
    {
        $this->loadSocialModule('SignInWithSlack', 'slack.callback');

        [, $storeB] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'slack_client_id' => 'cid',
            'slack_secret_key' => 'secret',
            'slack_redirect_url' => 'https://example.test/cb',
        ]);

        /* A PASSWORD account on the SAME store: no social_id, no social_type. */
        $victim = $this->makeCustomer((int) $storeB->id, [
            'email' => 'same-store-password@example.test',
            'social_id' => null,
            'social_type' => null,
        ]);

        $this->stubSocialite('slack', 'slack-sub-3', 'same-store-password@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/slack/call-back');

        $this->assertReachedTheLookup($response);

        $principal = auth('customers')->user();

        $this->assertNotNull($principal,
            'MEASURED BEHAVIOUR CHANGED: the same-store email match no longer signs anybody in. '
            . 'If that was deliberate, this case is the pin that should have been inverted.');
        $this->assertSame($victim, (int) $principal->id,
            'MEASURED BEHAVIOUR CHANGED: the same-store email match resolved a different row.');

        /* And the row is still a password account -- the module did not convert it, which is what
           makes this an adoption of somebody else\'s credentials rather than a link. */
        $this->assertNull(
            DB::table('customers')->where('id', $victim)->value('social_type'),
            'the adopted row gained a social_type, so the module rewrote another shopper\'s account.'
        );
    }

    /**
     * F1 — THE BYPASS AN INDEPENDENT REVIEW FOUND, AND THE CASE THAT WAS MISSING.
     *
     * The control's first version tested PRESENCE on the shopper guard
     * (`if ($before !== null) return $response;`) while its own docblock claimed to test
     * IDENTITY — *"no customer on the guard before, one after"*. Those differ, because
     * `SessionGuard::login()` calls `updateSession()` UNCONDITIONALLY: a login **replaces**
     * whoever was there. So a request that starts as shopper X and ends as shopper Y did perform a
     * sign-in, and the old clause returned without comparing anything.
     *
     * **The bypass was one request long**: register at any storefront (registration is open), sign
     * in, click store B's social button. Nothing downstream catches it —
     * `EnsureCustomerAuthenticated` is `auth('customers')->check()`, presence only, with no store
     * predicate.
     *
     * NONE OF THE SIX EXISTING CASES COULD SEE IT, because every one of them starts with nobody on
     * the shopper guard — so `$before` was always null and the clause was never reached. An
     * `if (false)` mutant on it would have survived. **That absence was the signal**, and it is why
     * this case signs in on a THIRD store first: the session principal, the adopted row and the
     * store whose callback is driven are three different stores, so no two of them can be confused.
     */
    #[Test]
    public function test_an_already_signed_in_shopper_cannot_be_adopted_by_another_stores_button(): void
    {
        $this->loadSocialModule('GoogleLogin', 'google.callback');

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        [, $storeC] = $this->makeTenant();

        $this->writeProviderSettings($storeB, [
            'Google_client_id' => 'cid',
            'Google_client_secret_key' => 'secret',
        ]);

        /* The victim: store A's row, carrying the provider identity. */
        $foreign = $this->makeCustomer((int) $storeA->id, [
            'social_id' => 'bypass-sub-1',
            'social_type' => 'google',
            'email' => 'bypass-victim@example.test',
        ]);

        /* The attacker's own account, on a THIRD store, so the live session cannot be mistaken for
           either the victim's row or the store under test. */
        $own = $this->makeCustomer((int) $storeC->id, ['email' => 'attacker@example.test']);

        $this->asAShopper(Customer::withoutGlobalScope(StoreScope::class)->find($own));

        $this->assertSame($own, (int) auth('customers')->id(),
            'PREMISE FAILED: the attacker is not signed in, so this case drives the same path as '
            . 'the other five and cannot see the presence-versus-identity bypass.');

        $this->stubSocialite('google', 'bypass-sub-1', 'bypass-victim@example.test');

        $response = $this->get('/' . $storeB->slug . '/auth/google/call-back');

        $this->assertReachedTheLookup($response);
        $this->assertNotAdopted($foreign, $storeB);
    }

    /**
     * F2 — AN UNKNOWN SLUG MUST FAIL CLOSED, and Slack is the provider that reaches it.
     *
     * `getRouteStoreId()` answers null both for "this route carries no store slug" and for "the
     * slug names no store", and the control's first version returned early on either — which is
     * `null_tenant => 'open'` reappearing inside the control written to contain it.
     *
     * GOOGLE AND GITHUB CANNOT REACH IT: both dereference `$store->slug` while building their
     * redirect config, so an unresolvable slug raises and their own `catch` swallows it. **Slack
     * can**: it reads every setting with `?? null`, and `getAdminAllSetting()` with no arguments
     * falls through to the lowest-id admin's settings platform-wide, so the lookup runs with
     * `$store` null and the control used to be inert.
     *
     * The adopted row here belongs to a real store, so the refusal cannot be an artefact of the row
     * being unreachable — only of the ROUTE's store being unknown.
     */
    #[Test]
    public function test_slack_fails_closed_when_the_route_slug_names_no_store(): void
    {
        $this->loadSocialModule('SignInWithSlack', 'slack.callback');

        [, $storeA] = $this->makeTenant();

        $victim = $this->makeCustomer((int) $storeA->id, [
            'email' => 'unknown-slug-victim@example.test',
            'social_id' => null,
            'social_type' => null,
        ]);

        $this->stubSocialite('slack', 'slack-sub-9', 'unknown-slug-victim@example.test');

        /* A slug that names no store at all. */
        $response = $this->get('/no-such-store-slug-9x7/auth/slack/call-back');

        $this->assertNotSame(500, $response->getStatusCode(),
            'an unknown slug crashed the request rather than being refused.');

        /*
         * WITHOUT THIS LINE THIS CASE CAN ASSERT NOTHING AT ALL. Everything below sits inside
         * `if ($principal !== null)`, and the control's whole job here is to log that principal
         * OUT -- so once the fix works the block is SKIPPED and the case passes having checked
         * only "not a 500". It kills its mutant today purely because the path happens to reach
         * Slack's lookup; a renamed settings key, a Socialite signature change or an earlier
         * `catch` would turn it into a test that CANNOT fail, silently. The premise is satisfiable
         * on the refusal arm because this control's own flash says `belongs to a different store`,
         * which is the positive answer the helper was converted to ask for.
         */
        $this->assertReachedTheLookup($response);

        $principal = auth('customers')->user();

        if ($principal !== null) {
            $this->assertNotSame(
                $victim,
                (int) $principal->id,
                'FAILED OPEN: a callback on a slug that names NO store signed the shopper in as a '
                . 'real store\'s customer. `getRouteStoreId()` returns null for an unknown slug '
                . 'exactly as it does for a route with no slug at all, and the control must not '
                . 'read the two the same way.'
            );
        }
    }
}
