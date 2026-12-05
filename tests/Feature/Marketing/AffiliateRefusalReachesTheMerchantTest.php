<?php

namespace Tests\Feature\Marketing;

use App\Http\Middleware\AffiliateSettingsPermissionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-962` (`F-1`, `F-7`) — THE TWO AFFILIATE REFUSALS, RENDERED, ON A REAL MERCHANT PAGE.
 * =================================================================================================
 *
 * The sibling files drive each guard's `handle()` directly, which is the only way to measure a
 * guard over a module whose routes do not exist in a test. That proves what the guard DECIDES and
 * what it flashes. It does not prove the merchant ever sees it — and "sees it" is the whole of
 * `F-1`:
 *
 *   `AffiliateRateRangeGuard` ended in `Validator::make(...)->validate()`. The write was stopped
 *   and the merchant was told **nothing**, because `layouts/app.blade.php` renders exactly two
 *   flash sources — both toasts, `Session::get('success')` and `Session::get('error')` — a
 *   `ValidationException` populates neither, the partial that would render `session('errors')` is
 *   pinned orphaned as an XSS sink, and the vendored destination view renders no `$errors`, no
 *   `@error`, no `invalid-feedback` and no `old(`.
 *
 * So this file closes the loop the only way that is honest: it drives a POST through the REAL
 * `web` middleware stack, follows the refusal to the page the merchant lands on, and reads the
 * rendered HTML for the toast.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STAND-IN ROUTE, AND WHY IT IS NOT A FICTION
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductAffiliate` is not in `PackageServiceProvider::$staticAddons`, so its routes are absent
 * here — asserted below, in case that ever changes. Both guards key on the ROUTE NAME, which is
 * the module's real one (`Route::resource('productaffiliate', …)->names('productaffiliate')`), so
 * a host route carrying that name and the `web` group puts the guards in exactly the position
 * they occupy in production: after `StartSession`, in registration order, ahead of a handler that
 * writes. What the stand-in cannot reproduce is the module's own `auth` and
 * `PlanModuleCheck:ProductAffiliate`, both of which refuse EARLIER than these guards — so this
 * file measures the guards with the earlier gates removed, which is the conservative direction.
 *
 * THE HANDLER ANSWERS WITH A SENTENCE OF ITS OWN, so "the write was stopped" is measured as the
 * handler not being reached rather than as a status code — and the positive control proves the
 * stand-in is reachable at all, without which every refusal here would pass against a dead route.
 */
final class AffiliateRefusalReachesTheMerchantTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = 'ss-test/affiliate-settings-write';

    private const WRITTEN = 'the affiliate settings were written';

    /** The page a refusal is followed to; it extends `layouts.app`, which is where the toast is. */
    private const MARKETING = '/marketing';

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF: the debug bar injects markup that a rendered-output assertion can trip on. */
        config(['app.debug' => false]);
    }

    /**
     * A host route carrying the module's own route NAME and the `web` group.
     *
     * Declared per test rather than in `setUp`, so that the premise case can assert the module's
     * route is absent BEFORE anything of ours exists under that name.
     */
    private function declareTheWriteRouteTheModuleWouldDeclare(): void
    {
        Route::post(self::URI, static fn () => response(self::WRITTEN))
            ->middleware('web')
            ->name('productaffiliate.store');
    }

    /** A merchant on a store, holding the two permissions the surfaces below ask for. */
    private function merchantWho(array $permissions)
    {
        [$merchant, $store] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /**
     * THE PREMISE AND THE POSITIVE CONTROL IN ONE: the module's route is absent, and a principal
     * who is entitled and in range still writes.
     *
     * Without this, every refusal below would be satisfied by a route that refuses everybody — or
     * by one that does not exist, since a 404 is also "the settings were not written".
     */
    public function test_the_premise_the_module_route_is_absent_and_an_entitled_write_still_lands(): void
    {
        $this->assertFalse(Route::has('productaffiliate.store'),
            'the module now declares its routes in tests, so this stand-in would collide with the '
            . 'real one and these cases must be rewritten to drive that route instead');

        $this->declareTheWriteRouteTheModuleWouldDeclare();

        $merchant = $this->merchantWho([AffiliateSettingsPermissionGuard::PERMISSION, 'Manage Marketing']);

        $written = $this->actingAs($merchant)
            ->from(self::MARKETING)
            ->post('/' . self::URI, ['percentage' => '2.5', 'minimum_threshold_amount' => '10.50']);

        $this->assertSame(200, $written->getStatusCode(),
            'the stand-in write was not reachable, so no refusal below measures a guard: '
            . substr((string) $written->getContent(), 0, 300));
        $written->assertSee(self::WRITTEN, false);
    }

    /**
     * `F-1`. AN OUT-OF-RANGE RATE COMES BACK AS A TOAST THE MERCHANT CAN READ.
     *
     * The three things that have to be true together, and each is asserted: the write did not
     * happen, the merchant was sent back to the page they came from, and the reason is RENDERED
     * there — naming the field and the bound, not a bare 302 that `auth`, the plan gate and a
     * missing row all produce too.
     */
    public function test_an_out_of_range_rate_is_rendered_as_a_toast_on_the_page_the_merchant_returns_to(): void
    {
        $this->declareTheWriteRouteTheModuleWouldDeclare();

        $merchant = $this->merchantWho([AffiliateSettingsPermissionGuard::PERMISSION, 'Manage Marketing']);

        $refused = $this->actingAs($merchant)
            ->from(self::MARKETING)
            ->post('/' . self::URI, ['percentage' => '5000', 'minimum_threshold_amount' => '10.50']);

        $refused->assertRedirect(self::MARKETING);
        $refused->assertDontSee(self::WRITTEN, false);

        $landed = $this->actingAs($merchant)->get(self::MARKETING);

        $landed->assertOk();
        $landed->assertSee('show_toastr', false);
        $landed->assertSee('Commission Percentage', false);
        $landed->assertSee('999.99', false);
    }

    /**
     * `F-7`. A PRINCIPAL WITH NO RIGHT TO THE SETTING IS TOLD SO, AND TOLD WHICH RIGHT.
     *
     * The value posted is perfectly legitimate, so only the permission limb can refuse it — and
     * the rendered reason names the permission, which is what separates this refusal from the plan
     * gate's (`resources/lang/en.json` maps `"Permission denied"` onto the same bytes both would
     * flash).
     */
    public function test_a_principal_without_the_permission_is_told_which_permission_refused_them(): void
    {
        $this->declareTheWriteRouteTheModuleWouldDeclare();

        $merchant = $this->merchantWho(['Manage Marketing']);

        $refused = $this->actingAs($merchant)
            ->from(self::MARKETING)
            ->post('/' . self::URI, ['percentage' => '2.5', 'minimum_threshold_amount' => '10.50']);

        $refused->assertRedirect(route('dashboard'));
        $refused->assertDontSee(self::WRITTEN, false);

        $this->assertStringContainsString(
            AffiliateSettingsPermissionGuard::PERMISSION,
            (string) session('error'),
            'the refusal does not name the permission, so it cannot be told apart from the plan gate'
        );

        $landed = $this->actingAs($merchant)->get(route('dashboard'));

        $landed->assertOk();
        $landed->assertSee('show_toastr', false);
        $landed->assertSee(AffiliateSettingsPermissionGuard::PERMISSION, false);
    }
}
