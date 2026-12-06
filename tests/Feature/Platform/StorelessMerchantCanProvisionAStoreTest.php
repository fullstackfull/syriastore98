<?php

namespace Tests\Feature\Platform;

use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Support\Accounts\AccountSuspension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * A MERCHANT WHOSE STORE IS GONE CAN GET BACK INTO THEIR OWN PANEL.  `GAP-264`.
 * =================================================================================================
 *
 * `GAP-264`: *"A MERCHANT WITH NO RESOLVABLE STORE CANNOT REACH THE PANEL AT ALL, AND THE LOCKOUT
 * IS TOTAL."* Sign-in succeeds, `/dashboard` signs them out again, `GET /login` answers 200,
 * forever. The row left the behaviour alone and asked what a storeless merchant SHOULD see — a
 * store-creation screen, an explanatory page that keeps the session, or the present sign-out.
 *
 * **THE ANSWER TAKEN HERE IS THE FIRST TWO TOGETHER, and the reason is that the capability already
 * exists.** `StoreController::create()` and `StoreController::store()` both admit a `type`-`admin`
 * merchant: a merchant may create their own store, subject to their plan's store limit. So the
 * product was not missing a feature — the one principal who needs that screen most was being signed
 * out before they could reach it. Keeping the session and sending them there completes a path that
 * was already built, which is why this is not new scope.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LOCKOUT WAS WORSE THAN THE ROW RECORDED, AND THIS IS THE PART THAT MADE THE DECISION EASY
 * -------------------------------------------------------------------------------------------------
 *
 * Measured before anything was changed: `GET /stores/create` as a storeless merchant answered
 * **HTTP 500** — `Attempt to read property "theme_id" on null` in `store/create.blade.php`. The
 * view pre-selects the CURRENT store's theme on a form whose whole purpose is to create a store, so
 * the screen that fixes the lockout was itself unreachable for the only principal in the lockout.
 * **A redirect alone would therefore have moved the merchant from a sign-out loop to an error
 * page.** The null-guard is the other half of this change and `test_the_store_creation_screen_renders_for_a_merchant_with_no_store`
 * is its case; the pre-selection itself is kept for a merchant who HAS a store, because dropping it
 * would be a silent regression of the kind `StorelessChromeRendersTest` records review catching.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DELIBERATELY UNCHANGED
 * -------------------------------------------------------------------------------------------------
 *
 * The merchant dashboard still is not RENDERED for a storeless principal.
 * `StorelessMerchantDashboardTest`'s docblock measured why — `$theme_name` is null there too and the
 * view dies on `Route: theme.pages` — so the handler must still refuse to render. Only the
 * destination of that refusal moves, from `logout()` + `login` to a screen the merchant can act on.
 *
 * SUSPENSION STILL WINS, and the two mechanisms are now TOLD APART BY DESTINATION rather than
 * sharing one. A suspended merchant goes to `/login` whether or not they have a store; a storeless
 * ACTIVE merchant goes to store creation. `SuspendedAccountCannotActTest`'s storeless pin said in
 * terms that the two behaviours shared a destination and that whoever changed this arm should be
 * told by a failing test; it was, and it now pins the new destination.
 */
final class StorelessMerchantCanProvisionAStoreTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function storelessMerchant(array $attributes = []): User
    {
        $merchant = $this->makeMerchant($attributes);
        Cache::forget('admin_details');

        $this->assertNull($merchant->current_store,
            'premise: this fixture must have no resolvable store, or it is not the case being driven.');

        return $merchant->fresh();
    }

    /**
     * A STORELESS MERCHANT WHO HOLDS A READABLE PLAN, which is the shape the recovery path is for.
     *
     * A merchant with NO readable plan is refused at the SAVE with *"Your Store limit is over,
     * Please upgrade plan"* — measured. That refusal is `SAAS-001`'s deliberate decision
     * (`StoreController::store()` states it in terms: no allowance is invented for a planless
     * merchant, and what "no plan" is allowed is the owner's), so this change does not touch it and
     * `test_a_storeless_merchant_with_no_plan_is_refused_with_a_reason` pins that it still holds.
     * It is strictly better than before either way: an explanation and an upgrade path instead of a
     * sign-out loop.
     */
    private function storelessMerchantOnAPlan(): User
    {
        $plan = Plan::create([
            'name' => 'Recovery ' . $this->uniqueFixtureRef(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 5,
            'max_products' => 50,
            'max_users' => 5,
            'storage_limit' => 100,
            'themes' => 'stylique,greentic,techzonix',
            'trial' => 0,
            'trial_days' => 0,
        ]);

        return $this->storelessMerchant(['plan_id' => $plan->id]);
    }

    // =============================================================================================
    //  THE SCREEN THAT FIXES THE LOCKOUT MUST BE REACHABLE BY THE PRINCIPAL IN IT
    // =============================================================================================

    #[Test]
    public function test_the_store_creation_screen_renders_for_a_merchant_with_no_store(): void
    {
        $response = $this->actingAs($this->storelessMerchant())->get('/stores/create');

        $response->assertOk();
        $this->assertAuthenticated();
    }

    /**
     * THE COUNTERWEIGHT TO THAT NULL-GUARD. The pre-selection is a real feature for a merchant who
     * already has a store and is adding another; a guard that simply deleted it would read as a fix.
     */
    #[Test]
    public function test_a_merchant_with_a_store_still_gets_their_theme_preselected(): void
    {
        [$merchant] = $this->makeTenant();
        Store::withoutGlobalScopes()->where('created_by', $merchant->id)
            ->update(['theme_id' => 'greentic']);
        (new Store)->flushCache();
        Cache::forget('admin_details');

        $response = $this->actingAs($merchant->fresh())->get('/stores/create');

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/id="theme_greentic"[^>]*checked/',
            (string) $response->getContent(),
            'the current store\'s theme is no longer marked on the creation form, so the null-guard '
            . 'removed the behaviour instead of guarding it.'
        );
    }

    // =============================================================================================
    //  THE DASHBOARD SENDS THEM THERE AND KEEPS THE SESSION
    // =============================================================================================

    #[Test]
    public function test_the_dashboard_sends_a_storeless_merchant_to_store_creation(): void
    {
        $response = $this->actingAs($this->storelessMerchant())->get('/dashboard');

        $response->assertRedirect(route('stores.create'));

        $this->assertTrue(auth()->check(),
            'the session was ended, so the merchant arrives at the creation screen as a guest and is '
            . 'bounced to /login — which is the lockout `GAP-264` records, one redirect further on.');
    }

    /**
     * THE EXPLANATION IS ON THE PAGE, NOT IN A TOAST THAT VANISHES.
     *
     * A merchant who is diverted here did not ask to create a store; without a sentence saying why,
     * the screen reads as the panel having lost their shop. The notice is rendered from a one-shot
     * session flag, so it appears on the diverted request and NOT when the merchant opens the same
     * screen themselves — asserted in both directions, because a permanent banner on a normal
     * screen is its own defect.
     */
    #[Test]
    public function test_the_creation_screen_explains_why_a_diverted_merchant_is_there(): void
    {
        $merchant = $this->storelessMerchant();

        $diverted = $this->actingAs($merchant)->followingRedirects()->get('/dashboard');

        $diverted->assertOk();
        $diverted->assertSee('ss-storeless-notice', false);
    }

    #[Test]
    public function test_the_notice_is_absent_when_the_merchant_opened_the_screen_themselves(): void
    {
        [$merchant] = $this->makeTenant();
        Cache::forget('admin_details');

        $response = $this->actingAs($merchant->fresh())->get('/stores/create');

        $response->assertOk();
        $response->assertDontSee('ss-storeless-notice', false);
    }

    // =============================================================================================
    //  THE PATH COMPLETES — WHICH IS THE WHOLE POINT OF THE ROW
    // =============================================================================================

    #[Test]
    public function test_a_storeless_merchant_can_create_a_store_and_then_reach_the_dashboard(): void
    {
        $merchant = $this->storelessMerchantOnAPlan();

        $this->actingAs($merchant)->post('/stores', ['storename' => 'Recovered Shop'])
            ->assertRedirect();

        $this->assertTrue(
            Store::withoutGlobalScopes()->where('created_by', $merchant->id)->exists(),
            'the merchant could not create a store, so the destination this guard now uses does not '
            . 'end the lockout and the decision behind it is wrong.'
        );

        /*
         * THE DISCRIMINATOR IS WRITTEN, NOT LEFT TO A FALLBACK. `getCurrentStore()` resolves a
         * store from `created_by` when `users.current_store` is empty, so the panel limps along
         * either way -- and that is exactly why this is asserted separately. With the column empty,
         * `getOrderChart()`'s raw read of it disagreed with every other store resolution on the
         * request and signed the merchant out in the middle of their own dashboard.
         */
        $this->assertSame(
            (int) Store::withoutGlobalScopes()->where('created_by', $merchant->id)->value('id'),
            (int) $merchant->fresh()->current_store,
            'the new store was not selected, so the merchant owns a store that nothing points at.'
        );

        Cache::forget('admin_details');

        $response = $this->actingAs($merchant->fresh())->get('/dashboard');

        $response->assertOk();
        $this->assertNull($response->headers->get('Location'),
            'the dashboard still diverted a merchant who now has a store.');
    }

    // =============================================================================================
    //  WHAT MUST NOT CHANGE
    // =============================================================================================

    /**
     * A MERCHANT WHO OWNS A STORE BUT HAS NONE SELECTED, which is a DIFFERENT principal from the
     * storeless one and was a live HTTP 500 rather than a lockout.
     *
     * `getCurrentStore()` falls back to `Store::where('created_by', $user->id)->first()`, so the
     * diversion above correctly does NOT fire for this merchant -- they have a store. But
     * `getOrderChart()` read `users.current_store` RAW, disagreed with every other store
     * resolution on the request, and signed them out halfway down their own dashboard; the method
     * then carried on with no principal, `getCurrentStore()` answered null, and the request died on
     * `$store->slug`. Two definitions of one fact on one request path, the shape `ADM-001` /
     * `GAP-231` records for the operator in this same file.
     *
     * ASSERTED SEPARATELY FROM THE RECOVERY PATH ON PURPOSE. Writing the discriminator at store
     * creation means the recovery journey no longer reaches this branch, so without this case the
     * fix for it is unasserted -- measured: that mutation SURVIVED the rest of this file.
     */
    #[Test]
    public function test_a_merchant_who_owns_a_store_but_has_none_selected_still_gets_the_dashboard(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $merchant->current_store = null;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertNull($merchant->fresh()->current_store,
            'premise: the discriminator must be empty while the store exists, or this is the '
            . 'storeless case again and not this one.');
        $this->assertTrue(Store::withoutGlobalScopes()->whereKey($store->id)->exists(),
            'premise: the store must still exist.');

        $response = $this->actingAs($merchant->fresh())->get('/dashboard');

        $response->assertOk();
        $this->assertTrue(auth()->check(),
            'the merchant was signed out mid-dashboard by a store question asked differently from '
            . 'the rest of the request.');
    }

    /**
     * THE SECOND STORE GETS ITS OWN NOTIFICATION TEMPLATES, NOT THE FIRST STORE'S.
     *
     * `defaultSetting()` called `Utility::WhatsappMeassage($user->id)` with no store id, so the
     * function took its `$store_id == ''` branch and seeded the templates against
     * `getStoreById($user->current_store)` -- the OLD store. Two defects in one line: a merchant
     * with no store selected hit a read on null AFTER the store row had been written (a
     * half-created store), and a merchant who DID have one got the new store's templates filed
     * under the old store's id.
     *
     * This case drives the second half, because the first is no longer reachable through the
     * recovery journey once the discriminator is written at creation -- and an unreachable
     * mutation is an unasserted fix.
     */
    #[Test]
    public function test_adding_a_second_store_seeds_that_stores_own_notification_templates(): void
    {
        $plan = Plan::create([
            'name' => 'Two shops ' . $this->uniqueFixtureRef(),
            'price' => 100, 'duration' => 'Month', 'max_stores' => 5, 'max_products' => 50,
            'max_users' => 5, 'storage_limit' => 100, 'themes' => 'stylique', 'trial' => 0,
            'trial_days' => 0,
        ]);

        [$merchant, $first] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->actingAs($merchant->fresh())->post('/stores', ['storename' => 'Second Shop']);

        $second = Store::withoutGlobalScopes()->where('created_by', $merchant->id)
            ->whereKeyNot($first->id)->first();

        $this->assertNotNull($second, 'premise: the second store was not created.');

        $this->assertGreaterThan(0,
            \App\Models\WhatsappMessage::withoutGlobalScopes()->where('store_id', $second->id)->count(),
            'the new store has no notification templates, so they were seeded against another '
            . 'store of this merchant instead of the one being created.'
        );

        $this->assertSame((int) $first->id, (int) $merchant->fresh()->current_store,
            'creating a second store moved the merchant\'s active store, which is `changeStore()`\'s '
            . 'job and not a side effect of adding one.');
    }

    #[Test]
    public function test_a_merchant_with_a_store_is_not_diverted(): void
    {
        [$merchant] = $this->makeTenant();
        Cache::forget('admin_details');

        $response = $this->actingAs($merchant->fresh())->get('/dashboard');

        $response->assertOk();
        $this->assertNull($response->headers->get('Location'));
    }

    /**
     * SUSPENSION IS NOT A LOCKOUT BUG AND MUST NOT INHERIT THIS DOOR. A suspended merchant with no
     * store would otherwise be handed a store-creation form by the very change that frees the
     * active one.
     */
    /**
     * THE RESIDUAL, STATED RATHER THAN LEFT IMPLICIT. A storeless merchant with no readable plan
     * reaches the screen and is refused at the save, with a reason and an upgrade path. That is
     * `SAAS-001`'s standing decision and not this change's to take — but it must be VISIBLE, or a
     * later reader concludes the lockout is fully closed for every merchant.
     */
    #[Test]
    public function test_a_storeless_merchant_with_no_plan_is_refused_with_a_reason(): void
    {
        $merchant = $this->storelessMerchant();

        $this->assertNull($merchant->plan_id, 'premise: this fixture must hold no plan.');

        $this->actingAs($merchant)->get('/stores/create')->assertOk();

        $response = $this->actingAs($merchant)->post('/stores', ['storename' => 'No Plan Shop']);

        $this->assertFalse(
            Store::withoutGlobalScopes()->where('created_by', $merchant->id)->exists(),
            'a merchant with no readable plan created a store, so this change invented the '
            . 'allowance `SAAS-001` reserves for the owner.'
        );

        $this->assertNotNull($response->baseResponse->getSession()?->get('error'),
            'the refusal carries no reason, so the merchant is stopped without being told why or '
            . 'what to do — which is the lockout again, one screen further on.');
    }

    #[Test]
    public function test_a_suspended_storeless_merchant_still_goes_to_the_login_route(): void
    {
        $merchant = $this->storelessMerchant();
        $merchant->is_active = 0;
        $merchant->save();
        (new User)->flushCache();

        $this->assertNotNull(AccountSuspension::reasonFor($merchant->fresh()),
            'premise: the fixture must really be suspended, or this case pins nothing.');

        $response = $this->actingAs($merchant->fresh())->get('/dashboard');

        $this->assertStringEndsWith('/login', (string) $response->headers->get('Location'),
            'a suspended merchant reached store creation. The suspension guard must win over the '
            . 'storeless diversion, whatever order the two are written in.');
    }
}
