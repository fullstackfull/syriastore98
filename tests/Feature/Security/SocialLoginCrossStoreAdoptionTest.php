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

    /** A customer row, written straight through so no scope can hide it. */
    private function makeCustomer(int $storeId, array $attributes = []): int
    {
        $ref = $this->uniqueFixtureRef();

        return (int) DB::table('customers')->insertGetId(array_merge([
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
    private function assertReachedTheLookup($response, Store $store): void
    {
        $flash = (string) ($response->getSession()?->get('error') ?? '');

        foreach (['Login canceled', 'not configured properly'] as $bail) {
            $this->assertStringNotContainsString(
                $bail,
                $flash,
                'PREMISE FAILED: the callback took its own `catch (Exception)` branch, so the '
                . 'social lookup never ran and this case proves nothing. A missing settings key is '
                . 'a warning, which Laravel promotes and that `catch` swallows -- check the keys '
                . 'the controller actually reads. Flash was: ' . $flash
            );
        }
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

        $this->assertReachedTheLookup($response, $storeB);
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

        $this->assertReachedTheLookup($response, $storeB);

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

        $this->assertReachedTheLookup($response, $storeB);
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

        $this->assertReachedTheLookup($response, $storeB);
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

        $this->assertReachedTheLookup($response, $storeB);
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

        $this->assertReachedTheLookup($response, $storeB);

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
}
