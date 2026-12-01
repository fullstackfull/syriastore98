<?php

namespace Tests\Feature\Security;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\StoreSettingsAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;

/**
 * P01-OWN-12 / OWNER DECISION D10 -- the CONDITIONS attached to preserving the script delegation.
 * =================================================================================================
 *
 * D10 (2026-10-22, docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md), verbatim:
 *
 *   "JS/CSS: PRESERVE the existing delegation -- any holder of `Manage Store Setting` may edit
 *    permitted store JS/CSS and analytics; do not narrow it to the owner or invent a new mandatory
 *    permission; but enforce tenant ownership and authentication, keep CSRF, prevent crossing into
 *    another merchant's or the operator's origin, no access to server-side secrets, and document
 *    the delegation risk."
 *
 * The delegation itself is pinned elsewhere, by
 * `SettingsRestrictedWriteTest::test_script_bearing_names_remain_open_to_manage_store_setting_holders_pending_the_owner_decision`.
 * THIS file pins the five CONDITIONS, which `docs/security/P01-OWN-12-STOREFRONT-SCRIPT-DELEGATION.md`
 * asserted in prose and nothing measured. Each one is verified here as a property of the code.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE CONDITION DID NOT HOLD, and the document said it did. MEASURED, all three installed themes:
 *
 *   viewer                                      page            `storejs` rendered
 *   ------------------------------------------- --------------- ---------------------------------
 *   anonymous shopper                           store B's       store B's   (correct)
 *   shopper signed in on the `customers` guard  store B's       store B's   (correct)
 *   MERCHANT A, holding a panel session         store B's       STORE A's, and store B's NOT AT ALL
 *   the PLATFORM OPERATOR, current_store = A    store B's       STORE A's, and store B's NOT AT ALL
 *
 * The three theme layouts resolved the store with `Utility::GetValueByName('storejs', getCurrentStore())`,
 * and `getCurrentStore()` reads `current_store` off the DEFAULT (`web`) guard. Storefront routes are
 * inside the `web` middleware group and the session cookie path is `/`, so anyone with a panel
 * session is a populated web-guard principal on every storefront request -- including other
 * merchants' storefronts. `GetValueByName`'s own fallback to `getRouteStoreId()` fires only when
 * `getCurrentStore()` is EMPTY, which is why an anonymous shopper was served correctly and the
 * defect was invisible to anyone who only tested one.
 *
 * So one merchant's script ran inside a page served under another merchant's slug, and -- the half
 * that matters for D10's wording -- inside a page loaded by the OPERATOR'S browser while the
 * operator held an operator session. That is "crossing into another merchant's or the operator's
 * origin" by the only route the document had not checked: it checked the ADMIN layout (section 2.3)
 * and took the storefront on trust with the sentence "the storefront renders the visited store's
 * rows", which was false for every principal that had a panel session.
 *
 * THE FIX IS WITHIN D10'S CONSTRAINT and narrows nothing: the three layouts now pass `$store->id`
 * -- the store the storefront controller already resolved from the route slug, which every one of
 * them already dereferences for the PWA manifest -- so the rendered script is a property of the
 * page's store and not of the viewer. Every `Manage Store Setting` holder still edits their own
 * store's script and it still runs on their own storefront. `StorefrontSeoMetaPerStoreTest`
 * records the identical trap being avoided the identical way for the SEO meta tags; this is the
 * same defect in the two names that carry executable script rather than metadata.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO FURTHER MEASUREMENTS THAT CHANGE WHAT THE RESIDUAL IS, both recorded in the document:
 *
 *  - Of the FOUR names D10 names, only `storejs` and `storecss` reach a storefront page at all.
 *    `google_analytic` and `fbpixel_code` are validated, stored, and read by NOTHING: the only
 *    storefront sites that print them are `front_end/jQueryRoute.blade.php`'s `$google_analytic`
 *    and `$fbpixel_code`, and no controller, composer or layout ever sets either variable.
 *    MEASURED: stored on a store, both absent from its rendered page while `storejs` was present.
 *  - `front_end/jQueryRoute.blade.php`'s `$storejs` and the `resources/views` fallback layout's
 *    `$storecss` are dead for the same reason. They are LEFT dead deliberately: an unset variable
 *    renders nothing, which is the safe direction, and `config('theme.active')` means no store
 *    reaches the fallback copy.
 *
 * @see docs/security/P01-OWN-12-STOREFRONT-SCRIPT-DELEGATION.md
 */
class Own12ScriptDelegationConditionsTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_PERMISSION = 'Manage Store Setting';

    private User $merchantA;

    private User $merchantB;

    private Store $storeA;

    private Store $storeB;

    /** staff of merchant A holding only `Manage Store Setting` -- the principal D10 preserves. */
    private User $storeStaffA;

    private User $operator;

    /** Distinct enough that a cross-render is unmistakable, and not valid CSS/JS by accident. */
    private const JS_A = '/*OWN12-JS-STORE-A*/';

    private const JS_B = '/*OWN12-JS-STORE-B*/';

    private const CSS_A = '.own12-css-store-a{}';

    private const CSS_B = '.own12-css-store-b{}';

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchantA, $this->storeA] = $this->makeTenant();
        [$this->merchantB, $this->storeB] = $this->makeTenant();

        $this->storeStaffA = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->storeStaffA, self::STORE_PERMISSION);

        $this->operator = $this->makePlatformAdmin(['current_store' => $this->storeA->id]);

        Setting::putForStore('storejs', self::JS_A, $this->storeA->id, $this->merchantA->id);
        Setting::putForStore('storecss', self::CSS_A, $this->storeA->id, $this->merchantA->id);
        Setting::putForStore('storejs', self::JS_B, $this->storeB->id, $this->merchantB->id);
        Setting::putForStore('storecss', self::CSS_B, $this->storeB->id, $this->merchantB->id);
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    /** Every settings row for a name, read past the global scopes so the TABLE answers, not a tenant. */
    private function storedFor(Store $store, string $name): array
    {
        return Setting::withoutGlobalScopes()
            ->where('store_id', $store->id)
            ->where('name', $name)
            ->pluck('value')
            ->all();
    }

    /** The markup of a storefront page, with both liveness directions stated (a 404 and a 500 satisfy any absence). */
    private function storefront(Store $store, string $page = 'home'): string
    {
        $response = $this->get('/' . $store->slug . '/' . $page);

        $this->assertSame(200, $response->status(),
            "GET /{$store->slug}/{$page} answered {$response->status()} rather than 200, so no "
            . 'assertion about what its markup does or does not contain means anything.');

        return (string) $response->getContent();
    }

    /** @return array<string,array{0:string}> the installed themes. A layout change made in fewer than all of them silently does nothing. */
    public static function installedThemes(): array
    {
        return ['stylique' => ['stylique'], 'greentic' => ['greentic'], 'techzonix' => ['techzonix']];
    }

    private function retheme(string $theme): void
    {
        foreach ([$this->storeA, $this->storeB] as $store) {
            $store->theme_id = $theme;
            $store->save();
        }
    }

    // ---------------------------------------------------------------------------------------------
    // PREMISE. Without this every condition below is a claim about a delegation that no longer exists.
    // ---------------------------------------------------------------------------------------------

    /**
     * D10 forbids narrowing the delegation, so the first thing to establish is that it is still
     * there: a staff member holding ONLY `Manage Store Setting` still saves store script. If a
     * later change narrows it, this reddens first and sends the reader to D10 rather than letting
     * the condition tests pass vacuously against a permission nobody can exercise.
     */
    public function test_d10_premise_the_delegation_is_still_in_force(): void
    {
        $this->assertTrue(StoreSettingsAccess::permitsStoreScreen($this->storeStaffA),
            'a holder of Manage Store Setting may no longer reach the Store Setting screen -- D10 '
            . 'forbids narrowing this delegation.');

        $this->actingAs($this->storeStaffA)
            ->post('/theme-settings', ['storejs' => '/*OWN12-STAFF-WROTE-THIS*/', 'store_city' => 'Homs'])
            ->assertSessionMissing('error');

        $this->assertContains('/*OWN12-STAFF-WROTE-THIS*/', $this->storedFor($this->storeA, 'storejs'),
            'a Manage Store Setting holder could not save store JS. D10 preserves exactly this.');
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 1 -- "enforce tenant ownership"
    // ---------------------------------------------------------------------------------------------

    /**
     * The store the script is filed under comes from the SESSION (`getCurrentStore()`), never from
     * the request. A tenant predicate built from caller-supplied input is not a tenant check, so
     * this drives every spelling of the key a reader might expect the handler to read.
     */
    public function test_d10_c1_the_script_write_takes_its_store_from_the_session_and_never_from_the_request(): void
    {
        $this->actingAs($this->storeStaffA)->post('/theme-settings', [
            'storejs' => '/*OWN12-CROSS-WRITE*/',
            'store_id' => $this->storeB->id,
            'store' => $this->storeB->id,
            'storeId' => $this->storeB->id,
            'current_store' => $this->storeB->id,
        ])->assertSessionMissing('error');

        $this->assertContains('/*OWN12-CROSS-WRITE*/', $this->storedFor($this->storeA, 'storejs'),
            'the write did not land on the writer\'s own store, so this test is not measuring the '
            . 'tenant predicate at all.');
        $this->assertSame([self::JS_B], $this->storedFor($this->storeB, 'storejs'),
            'a Manage Store Setting holder of store A wrote script into store B by naming it in the '
            . 'request. D10: "enforce tenant ownership".');
    }

    /**
     * And as a property of the handler rather than of one request: EVERY `Setting::putForStore()`
     * call in `ThemeSettings` files its row under `getCurrentStore()`.
     *
     * ENUMERATES THE SAFE SHAPE RATHER THAN HUNTING FOR A DANGEROUS ONE, which is this project's
     * rule, and the first draft of this case is why it is restated here: it asserted that the
     * method does not contain `$request->store`, and that matched `$request->store_slug`,
     * `$request->store_address` and `$request->store_city` -- three legitimate form fields. A list
     * of forbidden spellings is wrong in both directions at once: too loose and it fails on
     * innocent code, too tight and it misses the spelling nobody thought of.
     *
     * So the positive property is asserted: the third argument of each `putForStore()` call is the
     * literal `getCurrentStore()`. The remaining needles are kept because they are EXACT (`\b`
     * anchored), and they say that no request-supplied store id is read anywhere in the method.
     */
    public function test_d10_c1_every_setting_write_files_its_row_under_the_session_store(): void
    {
        $body = $this->methodSourceFrom(
            $this->sourceWithoutComments('app/Http/Controllers/AppSettingController.php'),
            'ThemeSettings'
        );

        $stores = $this->argumentsOf($body, 'Setting::putForStore(', 2);

        $this->assertNotEmpty($stores,
            'ThemeSettings no longer calls Setting::putForStore(), so this census reads nothing '
            . 'and the write path has moved.');

        foreach ($stores as $store) {
            $this->assertSame('getCurrentStore()', $store,
                'a Setting write in ThemeSettings files its row under ' . $store . ' rather than '
                . 'getCurrentStore(). A store taken from request input is not a tenant check -- it '
                . 'only compares the caller\'s own two values. D10: "enforce tenant ownership".');
        }

        foreach (['/\$request->store_id\b/', '/\$request->storeId\b/', "/request->input\\('store_id'\\)/"] as $fromInput) {
            $this->assertDoesNotMatchRegularExpression($fromInput, $body,
                'ThemeSettings now reads a store id from the request (' . $fromInput . ').');
        }
    }

    /**
     * The Nth argument (0-based) of every `$needle(...)` call in this source, verbatim.
     *
     * Walks the parentheses rather than splitting on commas, because an inner call's own commas
     * and an array argument's commas are not argument boundaries -- the same instrument, and the
     * same reason, as `GatewayReplayGuardCensusTest`'s.
     *
     * @return list<string>
     */
    private function argumentsOf(string $source, string $needle, int $index): array
    {
        $found = [];
        $at = 0;

        while (($at = strpos($source, $needle, $at)) !== false) {
            $arguments = $this->argumentsAt($source, $at + strlen($needle) - 1);
            $found[] = $arguments[$index] ?? '';
            $at += strlen($needle);
        }

        return $found;
    }

    /**
     * The arguments of the call whose opening parenthesis is at `$openParen`, verbatim and trimmed.
     *
     * SPLIT OUT OF `argumentsOf()` RATHER THAN COPIED. `argumentsOf()` finds its call by a literal
     * needle, which is one spelling; the storefront census finds its calls by a case-insensitive
     * pattern, which is the recognition axis CLAUDE.md §3's withdrawn 13-undriven-routes figure was
     * wrong about. Both then need the same parenthesis walk, and a second copy of a walk is a
     * second place for it to drift -- so there is one, and `argumentsOf()` is now a thin caller of
     * it, which keeps its own premise test covering this code.
     *
     * Walks parentheses and brackets rather than splitting on commas, because an inner call's own
     * commas and an array argument's commas are not argument boundaries.
     *
     * @return list<string>
     */
    private function argumentsAt(string $source, int $openParen): array
    {
        $depth = 1;
        $current = '';
        $parts = [];
        $length = strlen($source);

        for ($i = $openParen + 1; $i < $length && $depth > 0; $i++) {
            $c = $source[$i];

            if ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($c === ',' && $depth === 1) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $c;
        }

        $parts[] = $current;

        return array_map('trim', $parts);
    }

    /** The argument reader, on the shapes that exist here, so it cannot read nothing and pass. */
    public function test_premise_the_argument_reader_survives_inner_commas(): void
    {
        $this->assertSame(
            ['getCurrentStore()'],
            $this->argumentsOf("Setting::putForStore(\$key, \$data, getCurrentStore(), auth()->user()->id);", 'Setting::putForStore(', 2)
        );
        $this->assertSame(
            ['$this->store(1, 2)'],
            $this->argumentsOf("Setting::putForStore(\$key, ['a' => 1, 'b' => 2], \$this->store(1, 2), 1);", 'Setting::putForStore(', 2)
        );
        $this->assertSame([], $this->argumentsOf('nothing here', 'Setting::putForStore(', 2));
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 2 -- "and authentication"
    // ---------------------------------------------------------------------------------------------

    public function test_d10_c2_the_script_writer_route_is_behind_the_auth_middleware(): void
    {
        $this->assertContains(
            \Illuminate\Auth\Middleware\Authenticate::class,
            $this->gatheredMiddleware('theme.settings'),
            'POST theme-settings no longer carries the auth middleware.'
        );
    }

    /**
     * The handler's OWN check, called directly. Behind an authenticating middleware a handler-level
     * check is invisible to an HTTP test -- the middleware answers first and the route refuses
     * whether or not the handler checks anything -- so the predicate is asked in isolation.
     */
    public function test_d10_c2_the_handlers_own_predicate_refuses_an_unauthenticated_principal(): void
    {
        $this->assertFalse(StoreSettingsAccess::permitsStoreScreen(null),
            'the Store Setting predicate admits a null principal, so the only thing standing '
            . 'between an anonymous request and a store script write is the route middleware.');
        $this->assertFalse(StoreSettingsAccess::permits(null));
    }

    /**
     * Keyed on WHERE the refusal lands, not on its status: the handler's own refusal is also a 302,
     * so a status code cannot tell "sent to the login screen" from "refused and sent back".
     */
    public function test_d10_c2_an_unauthenticated_post_writes_nothing_and_is_sent_to_the_login_screen(): void
    {
        $response = $this->post('/theme-settings', ['storejs' => '/*OWN12-ANONYMOUS*/']);

        $this->assertSame(route('login'), $response->headers->get('Location'),
            'an unauthenticated POST to the store script writer did not land on the login screen.');

        $this->assertSame([], Setting::withoutGlobalScopes()
            ->where('name', 'storejs')->where('value', '/*OWN12-ANONYMOUS*/')->pluck('store_id')->all(),
            'an unauthenticated POST wrote store script.');
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 3 -- "keep CSRF"
    // ---------------------------------------------------------------------------------------------

    /**
     * Asserted as the route's gathered middleware rather than by posting without a token, because
     * `ValidateCsrfToken::handle()` self-disables under `runningUnitTests()`: no test in this suite
     * can be refused for a missing token, so a "posting without a token fails" test would be
     * measuring nothing. The companion in the other direction -- that a real `_token` still saves
     * -- is `SettingsRestrictedWriteTest::test_an_honest_browser_post_with_a_csrf_token_still_saves_for_staff_holding_manage_store_setting`,
     * which exists because a sibling control once refused the CSRF token itself as "a change to a
     * secret".
     *
     * All four Store Setting writers, not only the script one: they share a route group, and a
     * group that loses `web` loses CSRF for every route in it.
     *
     * @param  string  $route
     */
    #[DataProvider('storeSettingWriterRoutes')]
    public function test_d10_c3_every_store_setting_writer_route_carries_the_csrf_middleware(string $route): void
    {
        $this->assertContains(
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            $this->gatheredMiddleware($route),
            "POST {$route} no longer carries CSRF verification. D10: \"keep CSRF\"."
        );
    }

    /** @return array<string,array{0:string}> */
    public static function storeSettingWriterRoutes(): array
    {
        return [
            'theme settings (storejs, storecss)' => ['theme.settings'],
            'seo settings' => ['seo.settings'],
            'shipping label settings' => ['shippinglabel.settings'],
            'product page settings' => ['product.page.setting'],
        ];
    }

    /** @return list<class-string> */
    private function gatheredMiddleware(string $name): array
    {
        $route = app('router')->getRoutes()->getByName($name);

        $this->assertNotNull($route, "the route {$name} does not exist, so it carries no middleware "
            . 'and every assertion about its middleware would pass.');

        return app('router')->gatherRouteMiddleware($route);
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 4 -- "prevent crossing into another merchant's or the operator's origin"
    // ---------------------------------------------------------------------------------------------

    /** The baseline: an anonymous shopper gets the visited store's script and no other store's. */
    #[DataProvider('installedThemes')]
    public function test_d10_c4_each_stores_own_script_renders_on_its_own_storefront(string $theme): void
    {
        $this->retheme($theme);

        $pageA = $this->storefront($this->storeA);
        $pageB = $this->storefront($this->storeB);

        $this->assertStringContainsString(self::JS_A, $pageA, "store A's own JS is missing from its own storefront ({$theme}).");
        $this->assertStringContainsString(self::CSS_A, $pageA, "store A's own CSS is missing from its own storefront ({$theme}).");
        $this->assertStringNotContainsString(self::JS_B, $pageA, "store B's JS renders on store A's storefront ({$theme}).");
        $this->assertStringNotContainsString(self::CSS_B, $pageA, "store B's CSS renders on store A's storefront ({$theme}).");

        $this->assertStringContainsString(self::JS_B, $pageB);
        $this->assertStringContainsString(self::CSS_B, $pageB);
        $this->assertStringNotContainsString(self::JS_A, $pageB);
        $this->assertStringNotContainsString(self::CSS_A, $pageB);
    }

    /**
     * THE TRAP, and the condition that did not hold. A merchant with a live panel session is a
     * populated `web`-guard principal on every storefront request, so if a layout resolves the
     * store with `getCurrentStore()` their OWN script is injected into whatever storefront they are
     * looking at -- and the visited store's is not rendered at all.
     */
    #[DataProvider('installedThemes')]
    public function test_d10_c4_a_merchant_browsing_another_store_carries_only_that_stores_script(string $theme): void
    {
        $this->retheme($theme);
        $this->actingAs($this->merchantA);

        // PREMISE: this principal really does resolve store A as the current store, so the defect
        // is available to be made. Without it the test could pass on a null tenant.
        $this->assertSame($this->storeA->id, getCurrentStore(),
            'the fixture merchant does not resolve store A as the current store, so this test is '
            . 'not exercising the getCurrentStore() trap at all.');

        $page = $this->storefront($this->storeB);

        $this->assertStringNotContainsString(self::JS_A, $page,
            "store A's JS ran inside store B's storefront for a merchant signed into store A "
            . "({$theme}). The storefront must take its store from the route, never from "
            . 'getCurrentStore(). D10: "prevent crossing into another merchant\'s ... origin".');
        $this->assertStringNotContainsString(self::CSS_A, $page,
            "store A's CSS rendered inside store B's storefront ({$theme}).");
        $this->assertStringContainsString(self::JS_B, $page,
            "store B's own JS did not render on its own page for this viewer ({$theme}) -- the "
            . 'rendered script must be a property of the page, not of who is looking.');
        $this->assertStringContainsString(self::CSS_B, $page);
    }

    /**
     * The operator half of the same condition, and the one D10 names explicitly. The operator
     * selects a merchant's store in the panel as a matter of course, so `getCurrentStore()` answers
     * with a MERCHANT'S store id for them -- which brought that merchant's script into a page the
     * operator's browser loaded while holding an operator session.
     */
    #[DataProvider('installedThemes')]
    public function test_d10_c4_the_operator_browsing_a_storefront_carries_only_that_stores_script(string $theme): void
    {
        $this->retheme($theme);
        $this->actingAs($this->operator);

        $this->assertSame($this->storeA->id, getCurrentStore(),
            'the fixture operator does not have merchant A\'s store selected, so this test is not '
            . 'exercising the operator case.');

        $page = $this->storefront($this->storeB);

        $this->assertStringNotContainsString(self::JS_A, $page,
            "merchant A's JS ran in the operator's browser on store B's storefront ({$theme}). "
            . 'D10: "prevent crossing into ... the operator\'s origin".');
        $this->assertStringNotContainsString(self::CSS_A, $page);
        $this->assertStringContainsString(self::JS_B, $page);
    }

    /** And from the other side: a signed-in shopper of store A browsing store B. */
    public function test_d10_c4_a_signed_in_shopper_of_one_store_sees_only_the_visited_stores_script(): void
    {
        $customer = \App\Models\Customer::withoutGlobalScopes()->create([
            'first_name' => 'Own12', 'last_name' => 'Shopper',
            'email' => 'own12-shopper@example.test', 'password' => bcrypt('x'),
            'store_id' => $this->storeA->id, 'created_by' => $this->merchantA->id,
        ]);

        $this->actingAs($customer, 'customers');

        $page = $this->storefront($this->storeB);

        $this->assertStringNotContainsString(self::JS_A, $page);
        $this->assertStringContainsString(self::JS_B, $page);
    }

    /**
     * The ADMIN side of the same condition -- section 2.3's second mechanism, which the document
     * checked by reading and which nothing measured. The operator's settings bag is scoped BOTH to
     * their own `created_by` and to their own `current_store`, so even with a merchant's store
     * selected it cannot return that merchant's row. Both directions, because a bag that is empty
     * for everything satisfies the absence half on its own.
     */
    public function test_d10_c4_a_merchants_script_never_reaches_the_operators_settings_bag(): void
    {
        $this->actingAs($this->operator);

        /*
         * `getSuperAdminAllSetting()` memoises the operator it resolves under the cache key
         * `super_admin_details` for an hour, and it takes `User::where('type', 'super admin')
         * ->first()` -- so without this forget it answers for whichever operator row a previous
         * test or a seeder left behind, and the assertions below read a bag belonging to somebody
         * else. CLAUDE.md records the same trap for `admin_details`; this is its sibling and it
         * cost a real red run here.
         */
        \Illuminate\Support\Facades\Cache::forget('super_admin_details');

        // PREMISE: the resolved operator is the fixture's, or the bag below is a different user's.
        $this->assertSame(
            $this->operator->id,
            (int) \App\Models\User::where('type', 'super admin')->first()->id,
            'another `super admin` row resolves first, so getSuperAdminAllSetting() is reading a '
            . 'different operator\'s settings and neither direction below means anything.'
        );

        $bag = getSuperAdminAllSetting();

        $this->assertNotSame(self::JS_A, $bag['storejs'] ?? null,
            'getSuperAdminAllSetting() returned a MERCHANT\'s storejs row for the operator, which '
            . 'the admin layout renders unescaped. D10: "prevent crossing into ... the operator\'s origin".');

        /*
         * THE OTHER DIRECTION, and it needs the operator's OWN store rather than a write into the
         * merchant's. `Setting::putForStore()` keys its row on (name, store) ALONE -- deliberately,
         * because `settings` has no unique index and a second row per name is what P1-PLT-07
         * closed -- so an operator writing `storejs` into store A UPDATES merchant A's existing
         * row and leaves `created_by` as merchant A's. There is no such thing as "the operator's
         * own row in a merchant's store", which is itself part of why the absence above holds.
         *
         * So the control is the operator's own store, which is where their own settings live.
         */
        $operatorStore = $this->makeStore($this->operator);
        $this->operator->current_store = $operatorStore->id;
        $this->operator->save();

        Setting::putForStore('storejs', '/*OWN12-OPERATORS-OWN*/', $operatorStore->id, $this->operator->id);
        \Illuminate\Support\Facades\Cache::forget('super_admin_details');

        $this->assertSame('/*OWN12-OPERATORS-OWN*/', getSuperAdminAllSetting()['storejs'] ?? null,
            'getSuperAdminAllSetting() does not return the operator\'s own row from the operator\'s '
            . 'own store either, so the absence asserted above is not evidence of a working '
            . 'predicate -- it would be satisfied by a bag that is empty for everything.');

        $this->assertNotSame(self::JS_A, getSuperAdminAllSetting()['storejs'] ?? null,
            'and the merchant\'s script still does not reach it.');
    }

    /**
     * And the layout really does choose its source on `users.type`, which is what makes the bag
     * above the one a non-merchant principal renders. Comments stripped: the layout carries prose
     * about both helpers.
     */
    public function test_d10_c4_the_admin_layout_chooses_its_script_source_by_user_type(): void
    {
        $layout = $this->sourceWithoutComments('resources/views/layouts/app.blade.php');

        $this->assertStringContainsString("auth()->user()->type == 'admin'", $layout,
            'the admin layout no longer chooses its settings bag by user type, so a merchant\'s '
            . 'script may now be rendered for a principal who is not that merchant.');
        $this->assertStringContainsString('getSuperAdminAllSetting()', $layout);
        $this->assertStringContainsString("\$setting['storejs']", $layout,
            'the admin layout no longer renders storejs at all -- if that is deliberate this test '
            . 'should be deleted, not loosened, and the document updated with it.');
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 5 -- "no access to server-side secrets"
    // ---------------------------------------------------------------------------------------------

    /**
     * The delegation does not carry a secret with it: the same post that saves script cannot change
     * a restricted name, and the refusal is all-or-nothing, so the script is not saved either.
     */
    public function test_d10_c5_a_script_write_cannot_carry_a_change_to_a_secret_name(): void
    {
        DB::table('settings')->insert([
            'name' => 'MAIL_PASSWORD', 'value' => 'OWN12-ORIGINAL-SMTP',
            'created_by' => $this->merchantA->id, 'store_id' => $this->storeA->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->storeStaffA)->post('/theme-settings', [
            'storejs' => '/*OWN12-WITH-A-SECRET*/',
            'MAIL_PASSWORD' => 'OWN12-ATTACKER-SMTP',
        ])->assertSessionHas('error');

        $this->assertSame(['OWN12-ORIGINAL-SMTP'], $this->storedFor($this->storeA, 'MAIL_PASSWORD'),
            'a Manage Store Setting holder changed the store\'s SMTP password through the script tab.');
        $this->assertNotContains('/*OWN12-WITH-A-SECRET*/', $this->storedFor($this->storeA, 'storejs'),
            'the refusal was not all-or-nothing: the script saved while the secret was refused.');
    }

    /**
     * And the page the script runs in does not hand it one. The script executes in the browser with
     * whatever the page already prints, so "no access to server-side secrets" is a claim about the
     * rendered storefront, not about the write path.
     */
    public function test_d10_c5_the_storefront_page_that_carries_the_script_carries_no_stored_secret(): void
    {
        foreach ([
            'MAIL_PASSWORD' => 'OWN12-SECRET-SMTP-VALUE',
            'stripe_secret_key' => 'OWN12-SECRET-STRIPE-VALUE',
            'bank_transfer' => 'OWN12-SECRET-BANK-VALUE',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $this->merchantA->id, 'store_id' => $this->storeA->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $page = $this->storefront($this->storeA);

        // The premise: the script really is on this page, so an absence below is about the secrets
        // and not about having rendered the wrong page.
        $this->assertStringContainsString(self::JS_A, $page);

        foreach (['OWN12-SECRET-SMTP-VALUE', 'OWN12-SECRET-STRIPE-VALUE', 'OWN12-SECRET-BANK-VALUE'] as $secret) {
            $this->assertStringNotContainsString($secret, $page,
                "a stored server-side secret is printed into the storefront page that also carries "
                . 'the merchant script, so the delegated script can read it.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // CONDITION 6 -- "document the delegation risk"
    // ---------------------------------------------------------------------------------------------

    /**
     * The document is the condition, so its existence is asserted -- and so is the one thing a
     * document like this decays into: citations that no longer resolve. Every render site it names
     * is checked against the file it names, by ANCHOR rather than by line number, because an
     * absolute line citation goes stale on any insertion above it and only the ones a test covers
     * ever say so.
     */
    public function test_d10_c6_the_delegation_risk_document_exists_and_its_render_sites_resolve(): void
    {
        $path = base_path('docs/security/P01-OWN-12-STOREFRONT-SCRIPT-DELEGATION.md');
        $this->assertFileExists($path, 'D10\'s fifth condition is "document the delegation risk" and the document is gone.');

        $document = (string) file_get_contents($path);

        $this->assertStringContainsString('D10', $document);
        $this->assertStringContainsString('checkout', $document,
            'the document no longer states that the delegated script reaches the checkout page, '
            . 'which is the whole of the residual D10 accepted.');

        /*
         * AND THE REFUTED SENTENCE MUST NOT COME BACK. Read RAW, because here the prose IS the
         * subject: section 2.3 asserted "The storefront renders the visited store's rows" with
         * nothing behind it, and that one sentence is why nobody looked for the defect for as long
         * as it existed. Restating it is the decay mode this ratchet guards.
         */
        $this->assertStringNotContainsString('The storefront renders the **visited store\'s** rows', $document,
            'section 2.3\'s refuted sentence is back in the document. The storefront renders the '
            . 'visited store\'s rows only because the layouts now pass $store->id; it did not '
            . 'before, and stating it as a property rather than as a fix is how it went unchecked.');

        foreach (self::renderSites() as [$file, $anchor]) {
            $this->assertStringContainsString($file, $document,
                "the document no longer names {$file} as a place the delegated script is rendered.");
            $this->assertStringContainsString($anchor, (string) file_get_contents(base_path($file)),
                "the document names {$file} as a render site but {$anchor} is no longer in it.");
        }
    }

    /**
     * Every live render site of the two names that reach a page, as (file, anchor) pairs. A new one
     * must be added here and to the document together.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function renderSites(): array
    {
        return [
            ['themes/stylique/views/front_end/layouts/app.blade.php', '$storecss'],
            ['themes/stylique/views/front_end/layouts/app.blade.php', '$admin_js'],
            ['themes/greentic/views/front_end/layouts/app.blade.php', '$admin_css'],
            ['themes/greentic/views/front_end/layouts/app.blade.php', '$admin_js'],
            ['themes/techzonix/views/front_end/layouts/app.blade.php', '$admin_css'],
            ['themes/techzonix/views/front_end/layouts/app.blade.php', '$admin_js'],
            ['resources/views/layouts/app.blade.php', "\$setting['storejs']"],
            ['resources/views/layouts/app.blade.php', "\$setting['storecss']"],
        ];
    }

    /**
     * EVERY STOREFRONT READ OF D10'S FOUR NAMES PASSES `$store->id`.
     * ============================================================================================
     *
     * The per-theme render tests above are the primary evidence. This census is what covers a
     * FOURTH installed theme that nobody drove -- for such a theme it is the only instrument -- so
     * it has to be right about the shape rather than about one spelling of the wrong shape.
     *
     * **IT WAS A DANGEROUS-SPELLINGS LIST AND THE MISSED SPELLING IS ALREADY IN USE HERE.** The
     * first version refused the pattern `GetValueByName('<name>', getCurrentStore()`. Three
     * spellings walk past that and two of them are worse than the one it caught:
     *
     *   `GetValueByName('storejs')` -- ONE argument. The helper then resolves
     *       `getCurrentStore() ?: getRouteStoreId()` internally, so it is the SAME defect with the
     *       viewer's store taking precedence, and the pattern never fires.
     *       `resources/views/front_end/common/checkout/checkout_js.blade.php` already writes
     *       exactly this shape for `payfast_mode`, so it is a spelling in use and not a
     *       hypothetical.
     *   `GetValByName('storejs')` -- the sibling helper, whose default is `getCurrentStore()` with
     *       NO route fallback at all, so it is strictly worse.
     *   any other expression in the second argument -- `auth()->user()->current_store`,
     *       `$request->store_id`, a local variable -- all of which answer for somebody other than
     *       the page.
     *
     * **AND INVERTING THAT AXIS ALONE WAS STILL NOT ENOUGH -- A SAFE-SET CENSUS HAS TWO AXES.**
     * CLAUDE.md §3 records the precedent and it is recent: a route-coverage gate inverted its safe
     * set correctly ("a path some test names") and then keyed RECOGNITION on one spelling of the
     * path, `/api/admin/<x>` literals. It reported **13 undriven routes where there are ZERO**, and
     * that figure reached a requirement row and an owner-facing report before it was withdrawn. A
     * safe set recognised through a dangerous-spellings reader is still a dangerous-spellings list.
     *
     * SO THE SECOND AXIS IS ENUMERATED TOO, in three places, each measured on this repository:
     *
     *   **THE FILE SET.** `glob()` in PHP does NOT implement `**`: it is a single path segment, so
     *       `front_end/ * * / *.blade.php` matched depth 1 and nothing deeper. MEASURED
     *       2026-12-01: the glob found **125** storefront views and a recursive walk finds **132**
     *       -- and **the seven it missed include `common/checkout/checkout_js.blade.php`, the very
     *       file this docblock cites two paragraphs above as carrying the missed spelling.** None
     *       of the seven names one of D10's four today, so the VERDICT was unaffected; the file set
     *       was wrong regardless, and the place a fourth viewer-keyed read would most likely appear
     *       was outside the census that exists to find it. Now a `RecursiveDirectoryIterator` over
     *       every `front_end` tree, with the depth-2 file asserted present as a fixture.
     *
     *   **THE CALL.** `str_contains($source, 'GetValueByName(')` is one spelling. PHP method names
     *       are CASE-INSENSITIVE and whitespace before the parenthesis is legal, so
     *       `getValueByName (` is the same call and was invisible. Recognised now by a
     *       case-insensitive pattern tolerating whitespace, anchored so `MyGetValueByName(` is not
     *       a match. (Measured: all 26 live storefront calls are spelled `GetValueByName(`, so this
     *       widening changes no verdict today. That is the point -- it is the spelling nobody has
     *       written YET that a census has to survive.)
     *
     *   **THE NAME ARGUMENT.** The first version read the first argument and SKIPPED anything that
     *       was not one of the four literals -- so a call whose name is computed
     *       (`GetValueByName($name, getCurrentStore())` inside a `foreach` over the four names)
     *       was not a violation, it was invisible. The safe FORM is now enumerated: a single- or
     *       double-quoted literal. Anything else is reported as UNRESOLVABLE and fails the census,
     *       because a census cannot show that an expression it did not evaluate is not one of the
     *       four names. Measured: zero live calls take that shape, so this costs nothing today.
     *
     *   **THE HELPER ITSELF -- AND THIS ONE IS NOT HYPOTHETICAL EITHER.**
     *       `themes/stylique/views/front_end/layouts/app.blade.php` reads `storecss` through NO
     *       HELPER AT ALL: `Setting::where('store_id', $store->id)->where('name', 'storecss')`.
     *       That site is correct, and a helper-only reader cannot tell it from the same query
     *       keyed on `getCurrentStore()`. So `directQueryFindings()` enumerates the safe form for
     *       that spelling too: every occurrence of one of the four names as a quoted literal that
     *       the helper reader did not account for must sit in a statement that also carries
     *       `$store->id`. Four live sites use the helper and one uses the query; a census that
     *       knew only the first would be blind to a fifth written like the second.
     *
     *   **AND THE OTHER DIRECTION, WHICH IS JUST AS USELESS.** The direct-query reader's first
     *       run reported `<div class="storejs"></div>` -- an HTML CLASS ATTRIBUTE, which carries
     *       `"storejs"` as a perfectly good double-quoted literal. A census that reports a CSS
     *       class is one somebody switches off, and the first failure of the fix is as bad as the
     *       defect. `phpOfView()` therefore removes the markup and reads only the view's PHP
     *       regions (`@php`, the echo forms, raw PHP, and any directive's balanced parenthesis
     *       group, because `@if(Utility::GetValueByName(...))` is a real call site). Six markup and
     *       variable-echo controls pin that direction.
     *
     * A MEASUREMENT MADE WHILE WRITING THOSE CONTROLS, RECORDED AND NOT ACTED ON:
     * `front_end/jQueryRoute.blade.php` prints `$storejs`, `$google_analytic` and `$fbpixel_code`,
     * and `resources/views/front_end/layouts/app.blade.php` prints `$storecss` -- as VARIABLES.
     * **Nothing binds any of the four for a storefront view**: the `front_end.layouts.app`
     * composer's `$data` in `ViewServiceProvider` does not carry them and no controller passes
     * them, so all four render empty. They are DEAD render sites, not viewer-keyed ones; a census
     * over name literals correctly says nothing about them, and deleting dead markup is not this
     * change's business.
     *
     * THE FILE SCOPE IS WIDER THAN THE LAYOUTS, deliberately: today the four names render only
     * from `front_end/layouts/app.blade.php`, but a theme is free to render them from a partial,
     * and a census scoped to the file where the defect happened to be found answers a narrower
     * question than the one it is quoted for.
     *
     * NOT IN SCOPE, and it is a ledger row (`GAP-408`) rather than a silent exemption: OTHER
     * setting names read one-argument under `front_end/` -- `payfast_mode` in `checkout_js` and the
     * currency symbol on two order-view sites -- give a panel-session viewer their OWN store's
     * value on another store's page. Pre-existing, outside D10's four names, and raised as its own
     * row rather than fixed inside a change about script delegation.
     */
    public function test_d10_c4_every_storefront_read_of_the_four_names_passes_the_pages_store(): void
    {
        $views = $this->storefrontViews();

        $this->assertNotEmpty($views, 'no storefront views were found, so this census asserts nothing.');

        /*
         * THE FIXTURE, AND A MUTATION RUN WROTE THE FIRST HALF OF IT. `L6` of
         * `tests/Support/bin/mutate-own12-d10-conditions.py` made the old census's reader unable to
         * find anything, and it SURVIVED: a census with no fixture is satisfied by its own
         * blindness and reads green for ever. So the reader is driven against every spelling that
         * must be REPORTED and every one that must PASS, before it is used on the real files --
         * static controls included, because a reader that reports everything is as useless as one
         * that reports nothing.
         */
        foreach (self::DELEGATED_NAMES as $name) {
            foreach ([
                'the one-argument call' => "@php \\App\\Models\\Utility::GetValueByName('{$name}') @endphp",
                "the viewer's store" => "@php \\App\\Models\\Utility::GetValueByName('{$name}', getCurrentStore()) @endphp",
                'the sibling helper' => "@php \\App\\Models\\Utility::GetValByName('{$name}') @endphp",
                'a request-supplied store' => "@php \\App\\Models\\Utility::GetValueByName('{$name}', \$request->store_id) @endphp",
                'the authenticated user\'s store' => "@php Utility::GetValueByName('{$name}', auth()->user()->current_store) @endphp",
                'a local variable' => "@php Utility::GetValueByName('{$name}', \$id) @endphp",
                'a lowercase spelling of the same method' => "@php Utility::getValueByName('{$name}', getCurrentStore()) @endphp",
                'an UPPERCASE spelling' => "@php Utility::GETVALUEBYNAME('{$name}') @endphp",
                'whitespace before the parenthesis' => "@php Utility::GetValueByName ('{$name}', getCurrentStore()) @endphp",
                'a double-quoted name' => "@php Utility::GetValueByName(\"{$name}\", getCurrentStore()) @endphp",
                'an instance call' => "@php \$utility->GetValueByName('{$name}') @endphp",
                'the sibling helper, lowercase, with whitespace' => "@php Utility::getvalbyname ('{$name}') @endphp",
            ] as $why => $bad) {
                $this->assertNotSame([], $this->delegatedStoreFindings($bad),
                    "the census reader does not report {$why} for '{$name}', so it would read green "
                    . 'against every storefront view whatever they say. Code: ' . $bad);
            }

            foreach ([
                'the correct shape' => "@php \\App\\Models\\Utility::GetValueByName('{$name}', \$store->id) @endphp",
                'the correct shape, lowercase method' => "@php Utility::getvaluebyname('{$name}', \$store->id) @endphp",
                'the correct shape with whitespace' => "@php Utility::GetValueByName ('{$name}', \$store->id) @endphp",
                'the correct shape, double-quoted name' => "@php Utility::GetValueByName(\"{$name}\", \$store->id) @endphp",
                'the correct shape with a trailing comma' => "@php Utility::GetValueByName('{$name}', \$store->id,) @endphp",
            ] as $why => $good) {
                $this->assertSame([], $this->delegatedStoreFindings($good),
                    "the census reader reports {$why} for '{$name}', so it cannot tell the fix from "
                    . 'the defect. Code: ' . $good);
            }
        }

        /*
         * THE STATIC CONTROLS -- shapes that must produce NO finding, so a reader that reports
         * everything fails here rather than passing the assertion above for the wrong reason.
         */
        foreach ([
            'another setting name, read from the viewer' => "@php Utility::GetValueByName('payfast_mode') @endphp",
            'another setting name, correctly scoped' => "@php Utility::GetValueByName('theme_logo', \$store->id) @endphp",
            /*
             * THE MARKUP CONTROLS, AND THE SECOND ONE IS WHY `phpOfView()` EXISTS. An HTML class
             * attribute carries `"storejs"` as a perfectly good double-quoted literal, and the
             * direct-query reader DID report it before the markup was removed. A census that
             * reports a CSS class is one somebody switches off.
             */
            'an HTML class attribute of the same name' => '<div class="storejs"></div>',
            'an element id of the same name' => '<style id="storecss"></style>',
            'a JSON blob in a data attribute' => '<div data-x=\'{"storejs":1}\'></div>',
            /*
             * AND THE VARIABLE ECHOES, which are what `front_end/jQueryRoute.blade.php` and the
             * fallback layout really contain. A `$storejs` VARIABLE is not a name literal and this
             * census has nothing to say about it -- measured 2026-12-01: nothing binds those four
             * variables for any storefront view (the `front_end.layouts.app` composer's `$data`
             * does not carry them), so those sites render empty and are dead markup, recorded
             * rather than touched.
             */
            'a variable echo' => '{{ $storejs ?? \'\' }}',
            'an unescaped variable echo' => '{!! $storecss ?? \'\' !!}',
            'a variable in a directive' => '@if(isset($storejs)) x @endif',
        ] as $why => $control) {
            $this->assertSame([], $this->delegatedStoreFindings($control),
                "the census reader reports {$why}, so it over-reports and its silence on the real "
                . 'files means nothing. Code: ' . $control);
        }

        /*
         * THE THIRD SPELLING: THE DIRECT `Setting` QUERY, which is the one actually in use.
         * stylique reads `storecss` this way and no helper is involved, so a helper-only reader
         * cannot tell the correct form from the viewer-keyed one.
         */
        foreach (self::DELEGATED_NAMES as $name) {
            foreach ([
                'a direct query keyed on the viewer' => "@php \$x = Setting::where('store_id', getCurrentStore())->where('name', '{$name}')->value('value') @endphp",
                'a direct query keyed on the authenticated user' => "@php \$x = Setting::where('store_id', auth()->user()->current_store)->where('name', '{$name}')->first() @endphp",
                'a direct query with no store predicate at all' => "@php \$x = Setting::where('name', '{$name}')->value('value') @endphp",
                'a bare literal in no query' => "@php \$names = ['{$name}'] @endphp",
                'a helper-LOOKALIKE whose name merely ends with the real one' => "@php Utility::MyGetValueByName('{$name}', getCurrentStore()) @endphp",
                'a different helper entirely, reading the same name from the viewer' => "@php Utility::GetStoreByName('{$name}', getCurrentStore()) @endphp",
            ] as $why => $bad) {
                $this->assertNotSame([], $this->delegatedStoreFindings($bad),
                    "the census reader does not report {$why} for '{$name}', so the direct-query "
                    . 'spelling -- the one stylique actually uses -- is invisible to it. Code: ' . $bad);
            }

            foreach ([
                'the direct query stylique really writes' => "@php \$x = \\App\\Models\\Setting::where('store_id', \$store->id)->where('name', '{$name}')->value('value'); @endphp",
                'the same with the predicates in the other order' => "@php \$x = Setting::where('name', '{$name}')->where('store_id', \$store->id)->value('value'); @endphp",
            ] as $why => $good) {
                $this->assertSame([], $this->delegatedStoreFindings($good),
                    "the census reader reports {$why} for '{$name}', so a correct direct query "
                    . 'fails the census and the fix cannot be told from the defect. Code: ' . $good);
            }
        }

        /*
         * AND THE UNRESOLVABLE SHAPES, which must be reported BECAUSE they cannot be shown safe.
         * A first argument the census did not evaluate may be one of the four names; skipping it
         * is the hole the first version had.
         */
        foreach ([
            'a computed name' => "@php Utility::GetValueByName(\$name, getCurrentStore()) @endphp",
            'a concatenated name' => "@php Utility::GetValueByName('store' . 'js', \$store->id) @endphp",
            'a name from an array' => "@php Utility::GetValueByName(\$names['js'], \$store->id) @endphp",
        ] as $why => $unresolvable) {
            $this->assertNotSame([], $this->delegatedStoreFindings($unresolvable),
                "the census reader skips {$why} instead of reporting it. A name it did not evaluate "
                . 'may be one of D10\'s four, so silence here is blindness, not a verdict. Code: '
                . $unresolvable);
        }

        /* THE FILE-SET FIXTURE: the depth-2 file PHP's `glob('**')` could not reach. */
        $this->assertContains(
            base_path('resources/views/front_end/common/checkout/checkout_js.blade.php'),
            $views,
            'the storefront view walk does not reach depth 2 under front_end/, so the seven files '
            . 'there -- including the one this census\'s own docblock cites as carrying the missed '
            . 'spelling -- are outside the census. That is how `glob()` with `**` behaved, measured '
            . 'at 125 files against a real 132.'
        );

        $violations = [];
        $read = 0;

        foreach ($views as $view) {
            $relative = str_replace(base_path() . '/', '', $view);
            $raw = (string) file_get_contents($view);

            /*
             * PRE-FILTERED ON THE RAW TEXT, for two reasons and not as an optimisation.
             * `sourceWithoutComments()` refuses a file whose stripped form is EMPTY -- a guard that
             * exists so a broken stripper cannot turn every absence assertion into a free pass --
             * and `front_end/hooks/cart_sidebar.blade.php` is entirely a comment, so stripping it
             * fails the whole case for a file that could never contain a violation. Filtering on
             * the raw text first also means the stripper only runs on the handful of files that
             * mention one of the four names at all.
             *
             * The filter is on RAW text and the measurement is on STRIPPED text, which is the
             * right way round: a file that merely discusses one of these names in a comment is
             * read and then correctly found to contain no call. This file's own docblock quotes
             * `GetValueByName('storejs', getCurrentStore())`, so a census over raw text would
             * report itself.
             *
             * THE FILTER IS ALSO PART OF THE RECOGNITION AXIS, so it is deliberately WIDER than
             * the measurement: it fires on the four names ANYWHERE in the file, including inside a
             * comment or a CSS class, and the parse then decides. A filter keyed on the call
             * instead would be a third spelling to get wrong.
             */
            if (! $this->mentionsAnyDelegatedName($raw)) {
                continue;
            }

            $read++;

            foreach ($this->delegatedStoreFindings($this->sourceWithoutComments($relative)) as $finding) {
                $violations[] = $relative . ' :: ' . $finding;
            }
        }

        $this->assertGreaterThanOrEqual(3, $read,
            'fewer than three storefront views mention any of D10\'s four names, so this census is '
            . 'reading almost nothing -- the three theme layouts each render two of them. Read: ' . $read);

        $this->assertSame([], $violations,
            'a storefront view reads one of D10\'s four script-bearing names with a store that is '
            . "not the PAGE's, or with a name this census could not resolve.\n\n"
            . "`\$store->id` is the store the controller resolved from the route slug. Anything "
            . "else -- `getCurrentStore()`, no second argument at all (the helper then defaults to "
            . "`getCurrentStore() ?: getRouteStoreId()`), `GetValByName` (which has no route "
            . "fallback), or a request-supplied id -- answers for whoever is LOOKING at the page, "
            . "and a merchant or the operator with a panel session is a populated web-guard "
            . "principal on EVERY storefront request. D10: \"prevent crossing into another "
            . "merchant's or the operator's origin\".\n  "
            . implode("\n  ", $violations));
    }

    /** D10's four script-bearing names, in the owner decision's own order. */
    private const DELEGATED_NAMES = ['storejs', 'storecss', 'google_analytic', 'fbpixel_code'];

    /**
     * The two helper names, as a case-insensitive alternation. `GetValByName` is the sibling whose
     * default store is `getCurrentStore()` with no route fallback, so it is in scope too.
     */
    private const DELEGATED_HELPERS = 'GetValueByName|GetValByName';

    /** Does this raw text mention any of the four names at all? The census's widest filter. */
    private function mentionsAnyDelegatedName(string $raw): bool
    {
        foreach (self::DELEGATED_NAMES as $name) {
            if (str_contains($raw, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every storefront Blade view, by a recursive walk rather than a `glob()` pattern.
     *
     * PHP's `glob()` HAS NO `**`. It is a single path segment, so a `front_end/<star><star>/` glob
     * reads depth 1 and stops -- measured at 125 files against this walk's 132, the seven missing
     * ones all at depth 2 under `common/`.
     *
     * @return list<string>
     */
    private function storefrontViews(): array
    {
        $roots = array_merge(
            (array) glob(base_path('themes/*/views/front_end')),
            [base_path('resources/views/front_end')]
        );

        $views = [];

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $views[] = $file->getPathname();
                }
            }
        }

        sort($views);

        return array_values(array_unique($views));
    }

    /**
     * Every reason this source is NOT a clean read of D10's four names -- empty when it is clean.
     *
     * Enumerates the safe set on BOTH axes. A call of either helper is recognised
     * case-insensitively with optional whitespace before the parenthesis; its first argument is
     * safe to IGNORE only when it is a quoted literal that is not one of the four names; and when
     * it IS one of the four, the second argument must be exactly `$store->id`.
     *
     * @return list<string>
     */
    private function delegatedStoreFindings(string $view): array
    {
        $source = $this->phpOfView($view);
        $findings = [];
        $accountedFor = [];
        $pattern = '/(?<![A-Za-z0-9_$])(' . self::DELEGATED_HELPERS . ')\s*\(/i';

        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] ?? [] as $match) {
            $openParen = $match[1] + strlen($match[0]) - 1;
            $arguments = $this->argumentsAt($source, $openParen);
            $first = $arguments[0] ?? '';

            if (preg_match('/^\'([^\']*)\'$/', $first, $quoted) || preg_match('/^"([^"]*)"$/', $first, $quoted)) {
                /*
                 * This name literal is now ACCOUNTED FOR by the helper reader, so the direct-query
                 * reader below must not report it a second time. Recorded by its offset rather
                 * than by its text, because the same name appears in several calls in one file.
                 */
                $nameAt = strpos($source, $first, $openParen);

                if ($nameAt !== false) {
                    $accountedFor[] = $nameAt;
                }

                if (! in_array($quoted[1], self::DELEGATED_NAMES, true)) {
                    continue; // a literal name that is not one of the four: out of scope, and SHOWN to be.
                }

                $store = $arguments[1] ?? '';

                if ($store !== '$store->id') {
                    $findings[] = $quoted[1] . ' <- ' . ($store === '' ? '(no second argument)' : $store);
                }

                continue;
            }

            /*
             * UNRESOLVABLE, SO REPORTED. The first argument is not a literal, so this census cannot
             * show it is not one of the four names -- and the first version SKIPPED exactly this,
             * which made a `foreach` over the four names invisible to it.
             */
            $findings[] = '(name not a literal, so it cannot be ruled out: '
                . ($first === '' ? '(no arguments)' : $first) . ')';
        }

        return array_merge($findings, $this->directQueryFindings($source, $accountedFor));
    }

    /**
     * THE THIRD SPELLING, AND IT IS THE ONE IN USE RATHER THAN THE HYPOTHETICAL ONE.
     *
     * `themes/stylique/views/front_end/layouts/app.blade.php` does not call the helper at all for
     * `storecss`. It writes the query out:
     *
     *     $storecss = \App\Models\Setting::where('store_id', $store->id)
     *         ->where('name', 'storecss')->value('value');
     *
     * That is correct -- the store is the page's -- and a census that only recognises HELPER CALLS
     * cannot tell it from the same query keyed on `getCurrentStore()`. Measured: it is the only
     * such site today, so this reader changes no verdict; it exists because the spelling is
     * demonstrably one a theme author reaches for, which is the whole content of the recognition
     * axis.
     *
     * SO THE SAFE FORM IS ENUMERATED HERE TOO: every occurrence of one of the four names as a
     * quoted literal that the helper reader did not account for must sit in a STATEMENT that also
     * carries `'store_id', $store->id`. The statement is delimited by the nearest `;`, `{`, `}`,
     * `@php` or `@endphp` on either side -- Blade's own boundaries, since a Blade file has no
     * tokeniser here. Anything else is reported, including a bare literal in no query at all,
     * because this reader cannot show what such a literal is for.
     *
     * @param  list<int>  $accountedFor  offsets of name literals the helper reader already judged
     * @return list<string>
     */
    private function directQueryFindings(string $source, array $accountedFor): array
    {
        $findings = [];

        foreach (self::DELEGATED_NAMES as $name) {
            foreach (["'" . $name . "'", '"' . $name . '"'] as $literal) {
                $at = 0;

                while (($at = strpos($source, $literal, $at)) !== false) {
                    $here = $at;
                    $at += strlen($literal);

                    if (in_array($here, $accountedFor, true)) {
                        continue;
                    }

                    $statement = $this->enclosingStatement($source, $here);

                    if (! str_contains($statement, '$store->id')) {
                        $findings[] = $name . ' <- (not a helper call, and its statement does not '
                            . 'carry $store->id: ' . trim(preg_replace('/\s+/', ' ', $statement) ?? '') . ')';
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * THE VIEW'S PHP, WITH THE MARKUP REMOVED -- the third part of the recognition axis.
     *
     * A BLADE FILE IS NOT PHP, and a census that reads it as a flat string over-reports in a way
     * that looks exactly like under-reporting's opposite and is just as useless. MEASURED while
     * writing the direct-query reader below: `<div class="storejs"></div>` contains `"storejs"` as
     * a perfectly good double-quoted literal, so the reader reported an HTML CLASS ATTRIBUTE as an
     * unscoped setting read. A census that reports markup is one somebody switches off.
     *
     * So the markup is removed and only the view's PHP is read. The regions, in the order they are
     * taken (the order matters -- `@php` must be recognised as a block before `@word(` can treat
     * it as a directive with arguments):
     *
     *   `@php ... @endphp`   the block form, which is where stylique's `Setting` query lives
     *   `@php( ... )`        the one-line form
     *   `{{ ... }}` `{!! ... !!}` `{{{ ... }}}`   echo expressions
     *   `<?php ... ?>` `<?= ... ?>`              raw PHP
     *   `@word( ... )`       any directive's arguments -- `@if(Utility::GetValueByName(...))` is a
     *                        real call site, so the balanced parenthesis group is PHP
     *
     * Newlines inside each region are kept and each region is separated by a `;` and a newline, so
     * `enclosingStatement()` cannot run one region's statement into the next and a reader sent to
     * a line still lands near it.
     */
    private function phpOfView(string $source): string
    {
        $regions = [];

        /* `@php ... @endphp` FIRST, so `@php` is never read as a directive with arguments. */
        $source = (string) preg_replace_callback('/@php\b(?!\s*\()(.*?)@endphp/s',
            function (array $m) use (&$regions): string {
                $regions[] = $m[1];

                return str_repeat("\n", substr_count($m[0], "\n"));
            }, $source);

        foreach ([
            '/<\?(?:php|=)(.*?)(?:\?>|$)/s',
            '/\{!!(.*?)!!\}/s',
            '/\{\{\{(.*?)\}\}\}/s',
            '/\{\{(.*?)\}\}/s',
        ] as $pattern) {
            $source = (string) preg_replace_callback($pattern,
                function (array $m) use (&$regions): string {
                    $regions[] = $m[1];

                    return str_repeat("\n", substr_count($m[0], "\n"));
                }, $source);
        }

        /*
         * THE DIRECTIVE FORM, by the balanced-parenthesis walk and not by a regex: `@if(f(a, b))`
         * closes on the INNER parenthesis under any non-recursive pattern, which would cut the
         * region in half and could leave a call's second argument outside the PHP this reader
         * returns -- i.e. a store argument the census then cannot see.
         */
        $at = 0;

        while (preg_match('/@([A-Za-z][A-Za-z0-9_]*)\s*\(/', $source, $m, PREG_OFFSET_CAPTURE, $at)) {
            $openParen = $m[0][1] + strlen($m[0][0]) - 1;
            $regions[] = implode(', ', $this->argumentsAt($source, $openParen));
            $at = $openParen + 1;
        }

        return implode(";\n", $regions);
    }

    /** The text around `$offset` bounded by the nearest statement or Blade-block delimiter. */
    private function enclosingStatement(string $source, int $offset): string
    {
        $start = 0;
        $end = strlen($source);

        foreach ([';', '{', '}', '@php', '@endphp'] as $delimiter) {
            $before = strrpos(substr($source, 0, $offset), $delimiter);

            if ($before !== false) {
                $start = max($start, $before + strlen($delimiter));
            }

            $after = strpos($source, $delimiter, $offset);

            if ($after !== false) {
                $end = min($end, $after);
            }
        }

        return substr($source, $start, max(0, $end - $start));
    }

    /**
     * One method's body out of already-stripped source, by brace matching from its declaration.
     *
     * It takes SOURCE and not a path on purpose: `sourceWithoutComments()` reads a path and
     * returns code, so the two compose in that order. Passing its OUTPUT to a path-taking helper
     * is the mistake the first draft of this file made, and it failed with "file does not exist"
     * printing the whole layout.
     *
     * Brace matching and not a fixed window: a fixed window is wrong in both directions -- too
     * short and the census never sees the end of a long handler, too long and it reads the next
     * one.
     */
    private function methodSourceFrom(string $source, string $method): string
    {
        $start = strpos($source, 'function ' . $method . '(');

        $this->assertNotFalse($start, "no method {$method}() in the source given, so this census reads nothing.");

        $open = strpos($source, '{', $start);
        $this->assertNotFalse($open);

        $depth = 0;
        for ($i = $open, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        $this->fail("the body of {$method}() is unbalanced, so the census window is wrong.");
    }
}
