<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * P1-SEC-97 -- THE MARKETING COOKIE-CONSENT LOG IS KEYED ON A SLUG THE CALLER CHOOSES.
 * ====================================================================================
 *
 * `GET card_cookie_consent` sits inside Marketing's `['auth', 'web', 'PlanModuleCheck:Marketing']`
 * group, and `Workdo\Marketing\app\Http\Controllers\StoreController::cardCookieConsent()` (vendored,
 * not edited) resolves
 *
 *     $data = Store::where('slug', '=', $request->slug)->first();
 *
 * with the host `Store` model ABSENT from `config/tenancy.php` `scoped_models`, so that is the whole
 * of the predicate: none. It then reads that store's `is_gdpr_enabled` and `gdpr_text.cookie_logging`
 * and appends a consent line to `base_path() . '/uploads/sample/' . $data->slug . '.csv'`.
 *
 * THE FINDING'S OWN SEVERITY IS CORRECTED HERE, BY MEASUREMENT, AND IT MOVES DOWN. The queue
 * describes a live cross-tenant append. It is not live, and it is dead TWICE OVER for two unrelated
 * reasons, neither of which any reading of the tenancy question would reveal. The premise case below
 * asserts each one separately, because the severity depends on which of them a future change removes.
 *
 *   (1) THE WRITE GATE CANNOT BE SATISFIED. The handler gates its write on `$data->is_gdpr_enabled`
 *       and `$data->gdpr_text`, and NOTHING IN THIS REPOSITORY CREATES EITHER COLUMN -- the module's
 *       own `stores` migration adds twelve columns and neither is one of them. An absent Eloquent
 *       attribute is null, `null == "on"` is false, and everything below that `if` is unreachable for
 *       every store and every slug. This is the BINDING cause.
 *
 *   (2) THE CALL INSIDE THE GATE IS TO AN UNDEFINED FUNCTION -- a missing static qualifier that the
 *       same controller gets right at three other call sites.
 *
 * So the append, and lead (b)'s path traversal with it, are LATENT: reaching them needs a schema
 * change AND a vendored code change, not one line.
 *
 * WHAT IS REACHABLE TODAY, MEASURED by calling the handler directly with the three inputs:
 *
 *   - a slug that resolves a row (ANY tenant's -- the host `Store` is absent from `scoped_models`)
 *     answers HTTP 200 with the JSON body `"error"`;
 *   - a slug that resolves nothing throws instead, because `$data->slug` is read before anything
 *     else -- lead (a), confirmed;
 *   - without the `cookie` key, `redirect()->back()`.
 *
 * Two distinguishable answers, for ANY slug, from a merchant who holds nothing but their own
 * Marketing entitlement. The signal is slug EXISTENCE and nothing more; there is no
 * GDPR-configuration oracle, because neither configuration is representable. Its confidentiality
 * value is low -- a slug is the storefront's own public identity -- so what makes this worth guarding
 * is stated plainly: an authenticated merchant reached a handler that acts on another tenant's row
 * with no ownership predicate at all, and one of the two answers is a server error.
 *
 * AND THE GUARD MUST NOT DEPEND ON EITHER PREMISE HOLDING. That is the same rule
 * `VendoredMarketingRouteInventory`'s `dead` disposition states for an absent METHOD -- "a
 * disposition must not depend on a method staying absent" -- so both premises are pinned and the
 * severity is re-read rather than inherited.
 *
 * The control is host-side (`packages/workdo/` is not edited): a new `ModuleRouteManifest` rule type
 * `tenant-store-slug:slug` enforced by `ModuleAdministrativeRouteGuard`. It had to be a new type --
 * every other rule in that file keys on a route parameter or a body id, which is precisely why this
 * finding sat open. It asks the question in the two parts the handler splits it into: the slug's
 * SHAPE (a single path segment, refused for everybody INCLUDING THE OPERATOR, because the value is
 * interpolated into a filesystem path) and then its OWNER (every `stores` row the slug matches
 * belongs to the caller's own merchant tenant -- a SET, because `slug` is a varchar under a case-
 * and accent-insensitive collation and the handler takes `->first()` of whatever matches).
 *
 * NO REQUEST IN THIS FILE REACHES THE NETWORK, and that is arranged rather than hoped for.
 * `CLAUDE.md` §3 records a lane sending a fabricated credential to a live payment provider on the
 * strength of a document that said this container had no egress; it has. The vendored handler's
 * `file_get_contents('http://ip-api.com/php/' . $ip)` uses PHP's own HTTP stream wrapper, so
 * `withHttpContained()` unregisters that wrapper for the duration of the request and asserts
 * afterwards whether the local one was opened at all.
 */
final class MarketingConsentLogOwnershipTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;

    /** A browser string the handler's own `GetDeviceType`/WhichBrowser reads; set so an absent key is not what fails. */
    private const AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    /** @var list<string> directories this test created and must remove */
    private array $createdDirectories = [];

    /** @var list<string> files this test may have caused and must remove */
    private array $suspectFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->suspectFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        foreach (array_reverse($this->createdDirectories) as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }

        $this->createdDirectories = [];
        $this->suspectFiles = [];

        parent::tearDown();
    }

    /**
     * THE SHARED LOADER, NOT A SECOND COPY OF IT. `Tests\Support\Security\EnablesWorkdoModules` already
     * inserts the `add_on_managers` row, flushes the cache, drives the PRODUCTION loader
     * (`PackageServiceProvider::loadAddons`) and runs the module's own migrations -- and it does three
     * things a hand-rolled copy here did not: it reads the module's real name and package name from
     * `module.json`, it RETURNS the migrations that threw instead of swallowing them, and it refreshes
     * the router's name and action lookups. This test shipped with that copy until the figures were
     * executed; a second copy of a loader is the same hazard as a second copy of a figure, and the
     * project has a measured case where the duplicate was wrong AND passing.
     */
    private function enableMarketing(): void
    {
        $failed = $this->enableWorkdoModules(['Marketing']);

        $this->assertTrue(
            \Illuminate\Support\Facades\Route::has('card-cookie-consent'),
            'PREMISE: the module route is not registered, so every assertion below would pass for the wrong '
            . 'reason. Failed migrations: ' . (implode('; ', $failed) ?: 'none')
        );

        $this->assertSame([], $failed,
            'A Marketing migration threw, so the schema below is not the one the module defines and an '
            . 'absent column could be this fixture\'s fault rather than the application\'s.');

        // AND AGAIN, BECAUSE ENABLING A MODULE RE-OPENS THE UPDATER GATE FOR THE OPERATOR.
        // `SecurityTestCase::setUp()` records every on-disk migration as run, but it globs the modules
        // `ModuleFacade::allModules()` returns -- and with `add_on_managers` empty at that point,
        // Marketing's own migrations were not among them. Inserting the row and flushing the cache
        // (both above) makes `XSS::handle()`'s gate see them as pending, and that gate fires for
        // `type == 'super admin'` ONLY: the operator case below would be redirected to
        // `LaravelUpdater::welcome` before the guard was ever reached. Harmless for the merchant cases.
        $this->satisfyUpdaterGate();
    }

    private function entitle(User $owner): void
    {
        DB::table('user_active_modules')->insert([
            'user_id' => $owner->id, 'module' => 'Marketing',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->app->forgetInstance('lynomia.activated_modules.owner.' . $owner->id);

        $this->assertContains('Marketing', ActivatedModule($owner->id),
            'PREMISE: without the entitlement PlanModuleCheck refuses every request below.');
    }

    /**
     * A store whose id is neither 1 nor its owner's user id -- `PlatformUploaderDoorsTest`'s shape,
     * and the fixture `MarketingStoreScreenOwnershipTest` shipped WITHOUT once, which left two
     * mutants of the ownership comparison alive.
     *
     * @return array{0: User, 1: Store}
     */
    private function aStoreWhoseIdIsNobodyElses(): array
    {
        $this->makeTenant();                        // store 1, owned by user 1
        $this->makeMerchant();                      // a merchant who owns nothing
        [$merchant, $store] = $this->makeTenant();

        $this->assertGreaterThan(1, (int) $store->id, 'PREMISE: the store under test must not be store 1.');
        $this->assertNotSame((int) $store->id, (int) $merchant->id,
            "PREMISE: the store under test must not share its id with its owner's user id.");

        return [$merchant, $store];
    }

    /**
     * Merchant A (signed in and entitled) and a SECOND tenant's store.
     *
     * This docblock used to say the target store's GDPR logging was turned ON "so that the handler's
     * own gate is satisfied for the target". It cannot be: see
     * assertTheHandlersOwnWriteGateCannotBeSatisfied(), which is called here so that every case below
     * states the premise it really runs under.
     *
     * @return array{0: User, 1: Store, 2: Store}
     */
    private function arrange(): array
    {
        $this->enableMarketing();

        [$a, $storeA] = $this->aStoreWhoseIdIsNobodyElses();
        [, $storeB] = $this->makeTenant();

        $this->entitle($a);

        $a = User::find($a->id);

        $this->assertNotSame((string) $storeA->slug, (string) $storeB->slug, 'PREMISE: two distinct slugs.');
        $this->assertSame((int) $storeA->id, (int) getCurrentStore($a->id),
            "PREMISE: the caller must resolve to its OWN store, or the request's store and the principal's "
            . 'store are one value and no mutation of the rule is visible.');

        $this->assertTheEntitlementAdmitsThisPrincipal($a);
        $this->assertTheHandlersOwnWriteGateCannotBeSatisfied();
        $this->makeConsentDirectory();

        return [$a, $storeA, $storeB];
    }

    /**
     * THE HANDLER'S OWN WRITE GATE CANNOT BE SATISFIED IN THIS APPLICATION, AND THIS IS WHERE THAT IS
     * PINNED. It is the first of the two reasons the append is latent, it is the BINDING one, and the
     * first draft of this file got it wrong in the direction that produces a green test.
     *
     * `cardCookieConsent()` gates its write on
     *
     *     if ($data->is_gdpr_enabled == "on" && $settings->cookie_logging == "on")
     *
     * where `$settings` is `json_decode($data->gdpr_text)`. NOTHING IN THIS REPOSITORY CREATES EITHER
     * COLUMN. Measured: no host migration names them, and the Marketing module's own
     * `2024_07_25_105502_update_stores_table` adds twelve columns to `stores` of which neither is one
     * (`Company`, `industry`, `description`, `banner`, `logo`, `card_theme`, `theme_color`, `password`,
     * `enable_password`, `workspace`, `current_business`, `vcard_type_id`). With every Marketing
     * migration applied and none failing, `stores` has 23 columns and neither of these two. They appear
     * only in that module's controller, model and views.
     *
     * So `$data->is_gdpr_enabled` is an absent Eloquent attribute -- null, with no warning -- `null ==
     * "on"` is false, and the branch holding the undefined `GetDeviceType` call, the `ip-api.com` read
     * and the `file_put_contents` is UNREACHABLE WHATEVER THE SLUG IS. A fixture that writes these
     * columns does not fail: SQLite would take an `update` naming them only if they existed, and the
     * first draft of this file DID write them and was red for exactly that reason -- which is how this
     * was found. Had the column existed and the value been ignored, the oracle case below would have
     * passed while measuring nothing.
     *
     * The consequence for the finding is recorded rather than quietly absorbed: there is no
     * GDPR-configuration oracle, because neither configuration is representable.
     */
    private function assertTheHandlersOwnWriteGateCannotBeSatisfied(): void
    {
        foreach (['is_gdpr_enabled', 'gdpr_text'] as $column) {
            $this->assertFalse(Schema::hasColumn('stores', $column),
                "`stores`.`{$column}` NOW EXISTS. cardCookieConsent()'s write gate is satisfiable again, so "
                . "P1-SEC-97's cross-tenant append and P1-SEC-99's traversal are one vendored typo away from "
                . 'live rather than two causes away: re-read both severities. The host rule '
                . '`tenant-store-slug:slug` already refuses a foreign slug and a slug that is not a single '
                . 'path segment, so nothing is open -- but the write-up must be corrected, not inherited.');
        }
    }

    /**
     * `file_put_contents()` does not create directories, so without this the handler writes nothing
     * for ANYBODY and every absence assertion here would hold whatever the guard does (skill §6.3).
     */
    private function makeConsentDirectory(): void
    {
        $path = base_path('uploads/sample');

        if (! is_dir($path)) {
            mkdir($path, 0775, true);
            $this->createdDirectories[] = $path;
        }

        $this->assertDirectoryExists($path, 'PREMISE: the consent directory does not exist, so no write could land.');
    }

    private function consentFile(string $slug): string
    {
        $path = base_path('uploads/sample/' . $slug . '.csv');
        $this->suspectFiles[] = $path;

        return $path;
    }

    /**
     * PREMISE: this principal is not refused by `PlanModuleCheck` on a Marketing route, so every
     * refusal below is the ownership rule's and not the plan gate's.
     *
     * The flash CANNOT tell them apart -- `resources/lang/en.json` maps `"Permission denied"` to
     * `"Permission denied "`, so after translation the guard's message and the plan gate's are the
     * same 18 bytes (measured; `MarketingStoreScreenOwnershipTest` records it). The discriminator is
     * a POSITIVE CONTROL: a plan-gate refusal is per route and per principal and cannot refuse one
     * request while admitting another on the same route.
     */
    private function assertTheEntitlementAdmitsThisPrincipal(User $a): void
    {
        $response = $this->actingAs($a)->get('marketing/store');

        $this->assertNotSame(404, $response->status(), 'PREMISE: the module route is not registered.');

        // WHAT THIS CONTROL REALLY MEASURES, because it is not a 200 and a reader would assume one.
        // Measured: this screen answers 500. `StoreController::index` reads `$_SERVER['SERVER_ADDR']`
        // directly and a PHPUnit request has no such key, so the module's own handler throws. That is
        // still a demonstration of ADMISSION -- a stronger one than a 200 would be, since an exception
        // raised INSIDE the module's controller can only happen if every middleware on the route
        // admitted the request. The thing it must not be is a REDIRECT: both `PlanModuleCheck` and
        // `ModuleAdministrativeRouteGuard` refuse by redirecting, and the two are indistinguishable by
        // flash text (`resources/lang/en.json` maps "Permission denied" onto itself with a trailing
        // space, so after translation the two messages are the same 18 bytes).
        $this->assertFalse($response->isRedirect(),
            'PREMISE: a Marketing screen redirects this principal away, so a refusal below could be the plan '
            . "gate's rather than the ownership rule's and no ownership rule would be measured. Location: "
            . (string) $response->headers->get('Location') . ' / flash: ' . (string) session('error'));

        $this->assertFalse(
            $response->isRedirect(route('dashboard')) && session('error') === __('Permission denied'),
            'PREMISE: PlanModuleCheck refuses this principal on Marketing routes, so every refusal below '
            . "would be the plan gate's and no ownership rule would be measured."
        );
    }

    private function assertRefusedByTheGuard($response, string $because): void
    {
        $response->assertRedirect(route('dashboard'));
        $this->assertSame(__('Permission denied'), session('error'), $because);
    }

    /**
     * Drive the consent route with PHP's `http://` wrapper replaced by a local one.
     *
     * The vendored handler reads `file_get_contents('http://ip-api.com/php/' . $ip)`. PHP's HTTP
     * stream wrapper ignores `https_proxy`, so that call goes DIRECT; `CLAUDE.md` §3 records what
     * happens when a test drives a vendored handler that talks to a third party. The wrapper is
     * replaced for the duration and restored afterwards, and `$opened` records whether the handler
     * reached it at all -- which is itself a measurement, since the undefined-function `Error`
     * above is thrown BEFORE that line.
     *
     * @return array{0: \Illuminate\Testing\TestResponse, 1: list<string>}
     */
    private function withHttpContained(callable $request): array
    {
        ContainedHttpStream::$opened = [];
        ContainedHttpStream::$body = serialize([
            'country' => 'XX', 'region' => 'X', 'regionName' => 'X',
            'city' => 'X', 'zip' => '0', 'lat' => '0', 'lon' => '0',
        ]);

        // Both halves asserted: a silent failure to replace the wrapper would mean the next request
        // really did go to ip-api.com, and `$opened` would then read `[]` -- i.e. the containment
        // failing would look exactly like the handler not reaching the call.
        $this->assertTrue(stream_wrapper_unregister('http'), 'The http:// wrapper could not be unregistered, so a request below would reach the network.');
        $this->assertTrue(stream_wrapper_register('http', ContainedHttpStream::class), 'The local http:// wrapper could not be registered.');

        try {
            $response = $request();
        } finally {
            stream_wrapper_restore('http');
        }

        return [$response, ContainedHttpStream::$opened];
    }

    private function consent(User $actor, string $slug): array
    {
        return $this->withHttpContained(fn () => $this->actingAs($actor)
            ->withHeaders(['User-Agent' => self::AGENT, 'Accept-Language' => 'en-GB,en'])
            ->get('card_cookie_consent?slug=' . urlencode($slug) . '&cookie[]=necessary&cookie[]=analytics'));
    }

    /**
     * THE TWO PREMISES THAT SET THIS FINDING'S SEVERITY, pinned in the direction each can change.
     *
     * The write leg is dead twice over, and the two causes are independent, so a single one going
     * away does not wake it:
     *
     *   (1) THE GATE. `stores` has no `is_gdpr_enabled` and no `gdpr_text` column -- nothing in this
     *       repository creates either, the module's own `stores` migration included -- so the `if`
     *       that guards the write can never be true. This is the BINDING cause: everything below the
     *       gate, the undefined function included, is unreachable while it holds.
     *
     *   (2) THE CALL. Inside that gate the handler calls `GetDeviceType(...)` as a bare function. The
     *       name exists in this codebase only as a static method on the module's own `Store` model,
     *       which the same controller spells correctly at three other call sites, so the one bare
     *       call is a missing qualifier.
     *
     * Each is asserted separately, because the severity depends on which of them a future change
     * removes, and an inventory that recorded only the second would read "one typo from live" when it
     * is in fact two unrelated changes from live.
     */
    public function test_the_consent_write_is_unreachable_for_two_independent_reasons_and_both_are_pinned(): void
    {
        $this->enableMarketing();

        // (1) THE BINDING CAUSE. Asserted through the same helper every other case here calls, so the
        // premise cannot drift apart from the premise those cases run under.
        $this->assertTheHandlersOwnWriteGateCannotBeSatisfied();

        $this->assertTrue(
            method_exists(\Workdo\Marketing\app\Models\Store::class, 'GetDeviceType'),
            "PREMISE: the module's own static GetDeviceType is gone, so the reading below is about a different file."
        );

        // (2) Measured with the full dependency tree installed, not only against the repository: no
        // `autoload.files` entry of any of the 237 locked packages defines this name either.
        $this->assertFalse(function_exists('GetDeviceType'),
            'GetDeviceType IS NOW A DEFINED FREE FUNCTION, so the second of the two causes is gone. The write '
            . 'is still gated by cause (1), so nothing is open -- but P1-SEC-97 and P1-SEC-99 now stand on ONE '
            . 'premise rather than two and both write-ups must be corrected rather than inherited.');

        $source = (string) file_get_contents(base_path('packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php'));

        $this->assertStringContainsString('GetDeviceType($_SERVER[\'HTTP_USER_AGENT\'])', $source,
            'PREMISE: the handler no longer calls GetDeviceType at all, so this premise no longer explains anything.');
    }

    /**
     * THE HANDLER ITSELF, CALLED DIRECTLY, HAS NO TENANT PREDICATE.
     *
     * The guard redirects rather than `abort()`ing, so an HTTP test does see it -- but a guard test
     * that only drives HTTP never records what the handler would do, and `CLAUDE.md` §1 records two
     * instances in one day of a handler-level claim being invisible to an HTTP test. This drives the
     * vendored method with a FOREIGN slug and no middleware in the way, so the defect is recorded
     * permanently rather than being inferred from the guard's existence.
     */
    public function test_the_vendored_handler_resolves_whatever_slug_it_is_handed(): void
    {
        [, , $storeB] = $this->arrange();

        // The handler answers its own `"error"` for a store whose write gate is not satisfied, and in this
        // application no store's is (assertTheHandlersOwnWriteGateCannotBeSatisfied). That return is reached
        // ONLY after `Store::where('slug', ...)` resolved a row and `$data->is_gdpr_enabled` was read off
        // THAT row -- a slug that resolves nothing throws on `$data->slug` instead, which is the measured
        // difference this case turns on. It is also the shortest path that proves the lookup had no
        // predicate without touching the undefined function, the outbound read, or `redirect()->back()`
        // (which needs a session this direct call does not have).
        $controller = new \Workdo\Marketing\app\Http\Controllers\StoreController;
        $request = \Illuminate\Http\Request::create('/card_cookie_consent', 'GET', [
            'slug' => $storeB->slug,
            'cookie' => ['necessary'],
        ]);

        $outcome = null;

        try {
            $response = $controller->cardCookieConsent($request);
            $outcome = trim((string) $response->getContent());
        } catch (\Throwable $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage();
        }

        $this->assertSame('"error"', $outcome,
            "The vendored handler did not answer from ANOTHER TENANT's row when handed its bare slug, so the "
            . 'premise of the guard has changed and the rule should be re-read. In particular an "Attempt to '
            . 'read property \\"slug\\" on null" here would mean the lookup no longer resolves a foreign row. '
            . 'Got: ' . $outcome);

        // And the model read itself: the host `Store` carries no global scope that would have filtered it.
        $this->assertNotNull(Store::where('slug', '=', $storeB->slug)->first(),
            "PREMISE: `Store::where(slug)` no longer reaches another tenant's row, which would mean the host "
            . 'model gained a predicate and this finding is about something else now.');
    }

    public function test_a_merchant_cannot_drive_the_consent_log_of_another_tenants_store(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $theirs = $this->consentFile((string) $storeB->slug);

        [$response, $opened] = $this->consent($a, (string) $storeB->slug);

        $this->assertFileDoesNotExist($theirs,
            "A merchant's request produced ANOTHER TENANT's consent log file. The write leg is gated twice "
            . 'over today (see the premise case), so this assertion is a ratchet rather than the measurement: '
            . 'the refusal below is what proves the guard acted.');
        $this->assertSame([], $opened,
            'The handler reached its http://ip-api.com read, so the guard did not refuse before the vendored '
            . 'outbound call. (It was contained locally, so nothing left the machine.)');

        $this->assertRefusedByTheGuard($response,
            'No file appeared, but not because the guard refused -- the handler also throws on an undefined '
            . 'function and writes nothing for anybody, which is exactly why this assertion is on the refusal.');

        // POSITIVE CONTROL: the same principal, route and verb must still reach the handler for their OWN
        // store, where it answers its own `"error"` -- a signature only this handler emits -- WITHOUT
        // reaching the undefined function or the outbound read. A bare 302 would also be what the route's
        // own `['auth', 'web', 'PlanModuleCheck:Marketing']` stack gives, which is why the control is keyed
        // on the body and not on the status.
        [$mine, $openedMine] = $this->consent($a, (string) $storeA->slug);

        $this->assertSame(200, $mine->status(),
            'The caller can no longer reach the handler for their OWN card, so the refusal above is not about '
            . 'ownership. Body: ' . substr((string) $mine->getContent(), 0, 200));
        $this->assertSame('"error"', trim((string) $mine->getContent()),
            "The handler was reached but did not answer its own gdpr-off branch, so this control does not prove "
            . 'admission. Body: ' . substr((string) $mine->getContent(), 0, 200));
        $this->assertSame([], $openedMine, 'The gdpr-off branch must return before any outbound read.');
    }

    /**
     * THE CROSS-TENANT SIGNAL THAT IS REACHABLE TODAY, and the one a test looking only for the file
     * would miss.
     *
     * This case replaces one that asserted a GDPR-CONFIGURATION oracle. There is no such oracle:
     * neither configuration is representable (see assertTheHandlersOwnWriteGateCannotBeSatisfied), so
     * both settings answer identically and that test would have passed while measuring nothing. What
     * the handler really distinguishes is whether a slug RESOLVES A ROW AT ALL -- a row it resolves
     * across every tenant, since the host `Store` is absent from `scoped_models`. The two inputs
     * therefore differ in nothing a caller may know, and after the rule they must answer identically.
     *
     * The value of the signal itself is low and is stated rather than inflated: a slug is the
     * storefront's own public identity (`cards/{slug}`), so its existence is not a secret. The finding
     * is that an authenticated merchant drove a handler against another tenant's row with no ownership
     * predicate, and that one of the two answers was a server error.
     */
    public function test_the_answer_cannot_tell_a_foreign_slug_apart_from_one_that_exists_nowhere(): void
    {
        [$a, , $storeB] = $this->arrange();

        [$foreign] = $this->consent($a, (string) $storeB->slug);
        [$absent] = $this->consent($a, 'no-store-has-this-slug-' . uniqid());

        $this->assertRefusedByTheGuard($foreign, "The answer for another tenant's slug is not the guard's refusal.");
        $this->assertRefusedByTheGuard($absent, "The answer for a slug nothing owns is not the guard's refusal.");

        $this->assertSame($absent->status(), $foreign->status(),
            "The two answers differ in status, so the endpoint still tells the caller whether a slug they do "
            . 'not own exists.');
        $this->assertSame(
            trim((string) $absent->getContent()),
            trim((string) $foreign->getContent()),
            'The two bodies differ, so the endpoint still tells the caller whether a slug they do not own exists.'
        );
    }

    /** Lead (a): `$data->slug` on a null row. An unknown slug must be a refusal, not a 500. */
    public function test_an_unknown_slug_is_refused_rather_than_dereferenced(): void
    {
        [$a] = $this->arrange();

        [$response] = $this->consent($a, 'no-store-has-this-slug-' . uniqid());

        $this->assertNotSame(500, $response->status(),
            'An unknown slug still reaches the handler, which dereferences `$data->slug` on null (lead a).');
        $this->assertRefusedByTheGuard($response, 'An unknown slug was not refused by the guard.');
    }

    /**
     * Lead (b), MEASURED AND REAL, AND IT IS A SEPARATE FINDING (`P1-SEC-99`).
     *
     * The filename is built from the STORED slug, and `stores.slug` carries no character rule
     * anywhere in the application while being settable from a merchant-facing screen. So an
     * ownership rule does NOT close this: the caller owns the store whose slug is the problem. The
     * shape limb does, and it is asked before ownership and before the operator.
     *
     * The fixture below sets the column directly rather than driving the product path, because the
     * column half (`P1-SEC-99`) is not fixed in this change and this repository is public: what is
     * asserted is the refusal, which is what the change prevents.
     */
    public function test_a_traversing_stored_slug_cannot_escape_the_consent_directory(): void
    {
        [$a, $storeA] = $this->arrange();

        $traversing = '../p1sec99-' . substr(md5((string) $storeA->id), 0, 8);

        DB::table('stores')->where('id', $storeA->id)->update(['slug' => $traversing]);
        (new Store)->flushCache();

        $this->assertSame($traversing, (string) DB::table('stores')->where('id', $storeA->id)->value('slug'),
            'PREMISE: the traversing slug was not stored, so nothing below is measuring the shape limb. '
            . 'Nothing in the application constrains the characters of this column, so this IS a state the '
            . 'product can reach (P1-SEC-99).');

        $escaped = base_path('uploads/' . ltrim($traversing, './') . '.csv');
        $this->suspectFiles[] = $escaped;

        [$response, $opened] = $this->consent($a, $traversing);

        $this->assertFileDoesNotExist($escaped,
            'A stored slug containing `..` put the consent file OUTSIDE uploads/sample/: the handler '
            . "interpolates it into base_path() . '/uploads/sample/' . \$data->slug . '.csv'.");
        $this->assertSame([], $opened, 'The handler was reached, so the shape limb did not refuse first.');
        $this->assertRefusedByTheGuard($response,
            'The traversing slug was not refused. No file appeared, but the handler writes nothing for '
            . 'anybody today -- its own write gate reads two columns that do not exist -- so only the '
            . 'refusal distinguishes "the guard acted" from "the write leg is dead".');
    }

    /**
     * THE SHAPE LIMB REFUSES THE OPERATOR TOO, and the ordering is the point.
     *
     * `handle()` admits the operator before any ownership rule is asked, so a shape question about a
     * value that becomes a filesystem path has to be settled FIRST. P1-SEC-68 records the same
     * ordering defect on the Helpdesk link segment: the operator was admitted before the segment was
     * read, so a forged one reached `unserialize()` in an operator session.
     */
    public function test_the_operator_is_also_refused_a_slug_that_is_not_a_single_path_segment(): void
    {
        $this->enableMarketing();

        [, $store] = $this->aStoreWhoseIdIsNobodyElses();
        $this->makeConsentDirectory();

        $traversing = '../p1sec99-operator';

        DB::table('stores')->where('id', $store->id)->update(['slug' => $traversing]);
        (new Store)->flushCache();

        $operator = $this->makePlatformAdmin();

        $this->assertSame('super admin', strtolower(trim((string) $operator->type)),
            'PREMISE: the principal is not the operator, so this case measures an ordinary caller.');

        $escaped = base_path('uploads/p1sec99-operator.csv');
        $this->suspectFiles[] = $escaped;

        [$response, $opened] = $this->consent($operator, $traversing);

        $this->assertFileDoesNotExist($escaped, 'An operator session drove a traversing slug to the filesystem.');
        $this->assertSame([], $opened, 'The operator reached the handler, so the shape limb ran after the operator admission.');
        $this->assertRefusedByTheGuard($response,
            'The operator was admitted with a slug that is not a single path segment. The shape limb must be '
            . 'asked BEFORE the operator admission in ModuleAdministrativeRouteGuard::handle().');

        // POSITIVE CONTROL: the operator is not locked out of the route itself -- a store with an ordinary slug
        // is still reachable for them, so the refusal above is about the SHAPE and not about the operator.
        DB::table('stores')->where('id', $store->id)->update(['slug' => 'p1sec99-ordinary']);
        (new Store)->flushCache();

        [$ordinary, $openedOrdinary] = $this->consent($operator, 'p1sec99-ordinary');

        $this->assertSame(200, $ordinary->status(),
            'The operator can no longer reach the route at all, so the refusal above is not about the slug. '
            . 'Body: ' . substr((string) $ordinary->getContent(), 0, 200));
        $this->assertSame([], $openedOrdinary, 'The gdpr-off branch must return before any outbound read.');
    }

    /**
     * THE MULTIPART DIVERGENCE, driven because the rule reads `input('slug')` while the handler reads
     * `$request->slug` -- i.e. `all()`, which is
     * `array_replace_recursive($this->input(), $this->allFiles())`.
     *
     * A file part named like the judged key replaces the value for every reader of `$request->slug`.
     * That is a MEASURED bypass in this codebase on another guard (`CampaignIntentOwnershipGuard`
     * read `return_type` with `input()` while its handler read `$request->return_type`, and one
     * multipart request skipped the whole ownership check -- P1-SEC-69 c), so the ambiguity is
     * refused rather than reasoned about.
     */
    public function test_a_file_part_named_like_the_judged_key_cannot_move_the_consent_write(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $theirs = $this->consentFile((string) $storeB->slug);
        $mine = $this->consentFile((string) $storeA->slug);

        [$response, $opened] = $this->withHttpContained(fn () => $this->actingAs($a)
            ->withHeaders(['User-Agent' => self::AGENT, 'Accept-Language' => 'en-GB,en'])
            ->call('GET', 'card_cookie_consent',
                ['slug' => (string) $storeA->slug, 'cookie' => ['necessary']],
                [],
                ['slug' => \Illuminate\Http\UploadedFile::fake()->create('slug.txt', 1)]
            ));

        $this->assertFileDoesNotExist($theirs, "A file part named `slug` moved the write onto ANOTHER TENANT's log.");
        $this->assertFileDoesNotExist($mine,
            'The request was authorised on the caller\'s own slug and then run with a value the rule never saw, '
            . 'so the rule and the handler disagree about which store is being touched.');
        $this->assertSame([], $opened, 'The handler was reached, so the ambiguity was not refused.');

        $this->assertRefusedByTheGuard($response,
            'The request was not refused, so the rule accepted a key it cannot have read the same way the '
            . 'handler does.');
    }
}

/**
 * A local `http://` stream wrapper, so a vendored `file_get_contents('http://...')` driven by this
 * suite cannot reach the network. `$opened` records every URL the handler asked for, which makes
 * "the handler was reached" an assertion rather than an assumption.
 */
class ContainedHttpStream
{
    /** @var list<string> */
    public static array $opened = [];

    public static string $body = '';

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$opened[] = $path;
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return false;
    }
}
