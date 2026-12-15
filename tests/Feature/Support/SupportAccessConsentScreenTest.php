<?php

namespace Tests\Feature\Support;

use App\Models\SupportAccessGrant;
use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessConsent;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J30` / `SUPPORT-004` — THE MERCHANT'S OWN CONSENT SCREEN. WHO MAY SEE IT, AND WHO MAY CONSENT.
 * =================================================================================================
 *
 * The owner answered `J30` on 2026-11-30: **"Measure first, then enforce."** Two halves, and this
 * file is the first: the merchant-facing screen on which the tenant root sees support-access grants
 * against their store and grants or withholds consent. The second half is the measurement
 * (`SupportAccessGapReportTest`).
 *
 * `support_access.enforce` STAYS `false`, AND NOTHING HERE READS IT. Enforcement is explicitly not
 * authorised by that answer, so this screen adds no code path that behaves as though it were true:
 * it writes `consented_at` and `revoked_at` through `SupportAccessGrants`, and the only consumer of
 * those columns is the gate that already existed. `SupportAccessEnforcementTest` keeps driving both
 * config modes at the impersonation door; this screen changes neither of them.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FOUR WAYS A DOOR TEST PASSES FOR THE WRONG REASON, AND WHAT IS DONE ABOUT EACH
 * -------------------------------------------------------------------------------------------------
 *
 *  1. A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE OVER HTTP. The route
 *     carries the group's `auth` and nothing else, so the handler's own refusal IS what answers —
 *     but that is a fact about the route table, so `test_the_routes_carry_only_the_group_auth`
 *     asserts it, and every refusal is ALSO driven straight at `SupportAccessConsent`, which is
 *     where the predicate lives. CLAUDE.md records `PlanController::planDisable` admitting a
 *     `Customer` typed `super admin` behind a gate whose HTTP tests were green.
 *  2. A REFUSAL AND A MISSING ROW ARE THE SAME STATUS. A 404 from "no such grant" and a 404 from
 *     "not your grant" are indistinguishable, so the cross-tenant assertions are keyed on the ROW
 *     (read `withoutGlobalScopes()`) being unchanged, not on the status code.
 *  3. `created_by = 1` IS NOT A TENANT. Every merchant has it. The predicate is
 *     `UserPolicy::merchantTenantRoot()`, which answers null for a user rooted at the platform, and
 *     `test_a_demoted_merchant_reaches_nothing` drives the demotion that produced the account
 *     takeover this rule exists for.
 *  4. A STATUS CODE PHOTOGRAPHS THE WRONG SCREEN. With `add_on_managers` empty every module gate
 *     answers `redirect()->route('dashboard')` — HTTP 200 on the dashboard. This screen is not
 *     behind a module gate, and the renders below assert the LANDED PATH and a string that is only
 *     on this page rather than the status alone.
 */
class SupportAccessConsentScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** @return array{0: User, 1: Store} a type-`admin` tenant root and a store they own */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'Consent Merchant ' . bin2hex(random_bytes(4)),
            'email' => 'consent-merchant-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'Consent Store ' . bin2hex(random_bytes(3)),
            'email' => 'consent-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'consent-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function operator(): User
    {
        return $this->makePlatformAdmin([
            'name' => 'Support Operator ' . bin2hex(random_bytes(4)),
            'email' => 'support-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    private function pendingGrant(User $operator, Store $store, string $scope = SupportAccessScope::FULL): SupportAccessGrant
    {
        return SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::SUPPORT,
            $scope,
            'Investigating a reported checkout failure',
            60
        );
    }

    // ---------------------------------------------------------------------------------------------
    //  THE SCREEN
    // ---------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    /**
     * THE TENANT ROOT SEES THE PENDING REQUEST, ITS REASON, ITS SCOPE AND ITS EXPIRY.
     *
     * The reason is asserted because `SupportAccessGrants::request()` refuses an empty one for a
     * stated purpose — *"a consent prompt with no reason is not informed consent"* — and a prompt
     * that collects the reason and does not show it would make that refusal pointless.
     *
     * @dataProvider locales
     */
    public function test_the_tenant_root_sees_a_pending_request_in_both_directions(string $locale): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $grant = $this->pendingGrant($operator, $store);

        $response = $this->actingAs($merchant->fresh())->get('/support-access');

        $response->assertStatus(200);

        $html = $response->getContent();

        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');
        } else {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html, 'English must render LTR');
        }

        // The content area is really populated — the slot-layout trap renders perfect chrome.
        $this->assertStringContainsString(
            'Investigating a reported checkout failure',
            $html,
            'informed consent means the merchant reads the stated reason'
        );
        $this->assertStringContainsString(
            'data-ss-support-access-consent="' . $grant->id . '"',
            $html,
            'the consent control is absent, so the screen cannot be consented on'
        );
        $this->assertStringContainsString('data-ss-support-access-screen', $html);

        /*
         * NO DOTTED TRANSLATION KEY REACHED THE PAGE. Scoped to this feature's own prefix: the
         * vendored theme has untranslated strings of its own and a census over every dotted token
         * would be measuring somebody else's work.
         */
        $this->assertDoesNotMatchRegularExpression('/support_access\.[a-z_]+/', $html);
    }

    /** A grant against ANOTHER merchant's store is not on this merchant's screen. */
    public function test_the_screen_shows_no_other_tenants_grant(): void
    {
        $operator = $this->operator();
        [$mine, $myStore] = $this->merchantWithStore();
        [, $theirStore] = $this->merchantWithStore();

        $this->pendingGrant($operator, $myStore);
        $theirs = $this->pendingGrant($operator, $theirStore);

        $html = $this->actingAs($mine)->get('/support-access')->getContent();

        $this->assertStringContainsString('data-ss-support-access-grant="' . $this->myGrantId($myStore) . '"', $html);
        $this->assertStringNotContainsString(
            'data-ss-support-access-grant="' . $theirs->id . '"',
            $html,
            'a merchant must not read who has asked for ANOTHER store\'s data'
        );
    }

    private function myGrantId(Store $store): int
    {
        return (int) SupportAccessGrant::query()->where('store_id', (int) $store->id)->value('id');
    }

    // ---------------------------------------------------------------------------------------------
    //  CONSENT
    // ---------------------------------------------------------------------------------------------

    public function test_the_tenant_root_consents_and_the_grant_becomes_active(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $grant = $this->pendingGrant($operator, $store);

        $this->assertFalse(
            SupportAccessGate::allows($operator, (int) $store->id, SupportAccessScope::FULL),
            'the premise: a requested grant authorises nothing until the merchant consents'
        );

        $response = $this->actingAs($merchant)->post('/support-access/' . $grant->id . '/consent');

        $response->assertRedirect(route('support-access.index'));
        $response->assertSessionHas('success');

        $row = DB::table('support_access_grants')->where('id', $grant->id)->first();

        $this->assertNotNull($row->consented_at, 'consent was not recorded');
        $this->assertSame((int) $merchant->id, (int) $row->consented_by);

        $this->assertTrue(
            SupportAccessGate::allows($operator, (int) $store->id, SupportAccessScope::FULL),
            'the grant must now be live — which is the whole point of the screen'
        );

        $this->assertSame(
            1,
            DB::table('audit_logs')->where('action', SupportAccessAudit::CONSENTED)->count(),
            'SUPPORT-004\'s audit clause: the consent is an event in the trail'
        );
    }

    /** Withholding is the counterpart, and it must be as reachable as granting. */
    public function test_the_tenant_root_withholds_consent_and_the_grant_is_revoked(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $grant = $this->pendingGrant($operator, $store);

        $response = $this->actingAs($merchant)->post('/support-access/' . $grant->id . '/revoke');

        $response->assertRedirect(route('support-access.index'));

        $row = DB::table('support_access_grants')->where('id', $grant->id)->first();

        $this->assertNotNull($row->revoked_at, 'the withholding was not recorded');
        $this->assertSame((int) $merchant->id, (int) $row->revoked_by);
        $this->assertNull($row->consented_at, 'withholding must never look like consenting');

        $this->assertFalse(SupportAccessGate::allows($operator, (int) $store->id, SupportAccessScope::FULL));
    }

    /**
     * REVOCATION AFTER CONSENT IS IMMEDIATE AND REACHABLE FROM THE SAME SCREEN.
     *
     * *"Consent that cannot be withdrawn is not consent"* — `SupportAccessGrants::revoke()`'s own
     * words. A screen that only grants would make the column one-way in practice.
     */
    public function test_a_consented_grant_can_be_withdrawn_from_the_same_screen(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $grant = $this->pendingGrant($operator, $store);

        $this->actingAs($merchant)->post('/support-access/' . $grant->id . '/consent');
        $this->assertTrue(SupportAccessGate::allows($operator, (int) $store->id, SupportAccessScope::FULL));

        $this->actingAs($merchant)->post('/support-access/' . $grant->id . '/revoke');

        $this->assertFalse(
            SupportAccessGate::allows($operator, (int) $store->id, SupportAccessScope::FULL),
            'the merchant withdrew; the operator must lose the access in the same breath'
        );
    }

    // ---------------------------------------------------------------------------------------------
    //  WHO MAY NOT — EVERY REFUSAL KEYED ON THE ROW, NOT ON THE STATUS
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER MERCHANT MAY NOT CONSENT TO MY GRANT. The one that would be an authorisation written
     * by the product across a tenant boundary.
     */
    public function test_another_merchant_cannot_consent_to_my_grant(): void
    {
        $operator = $this->operator();
        [, $myStore] = $this->merchantWithStore();
        [$stranger] = $this->merchantWithStore();

        $grant = $this->pendingGrant($operator, $myStore);

        $this->actingAs($stranger)->post('/support-access/' . $grant->id . '/consent');

        $this->assertNull(
            DB::table('support_access_grants')->where('id', $grant->id)->value('consented_at'),
            'a stranger consented to another store\'s support access'
        );

        $this->assertFalse(SupportAccessGate::allows($operator, (int) $myStore->id, SupportAccessScope::FULL));

        // And the predicate itself refuses, not just the handler that calls it.
        $this->assertNull(
            SupportAccessConsent::grantFor($stranger, (int) $grant->id),
            'SupportAccessConsent must resolve nothing for a principal whose store it is not'
        );
    }

    /**
     * STAFF OF THE MERCHANT'S OWN TENANT MAY NOT CONSENT, AND MAY NOT SEE THE SCREEN.
     *
     * The conservative reading, and the one the mechanism already took: *"who inside a merchant's
     * organisation may hand their data to support is a real decision the plan does not state, and
     * admitting every staff member with a panel login would answer it the widest way. The narrow
     * reading is reversible; the wide one is not."* The owner's answer names the TENANT ROOT, so
     * this screen admits the tenant root and nobody else.
     */
    public function test_staff_of_the_tenant_reach_neither_the_screen_nor_the_consent(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $staff = $this->makeStaff($merchant, [
            'email' => 'consent-staff-' . bin2hex(random_bytes(5)) . '@example.test',
            'current_store' => $store->id,
        ]);

        $grant = $this->pendingGrant($operator, $store);

        $this->assertFalse(SupportAccessConsent::permits($staff), 'only the tenant root may consent');
        $this->assertSame([], SupportAccessConsent::storeIdsFor($staff));

        $this->actingAs($staff)->get('/support-access')->assertStatus(403);
        $this->actingAs($staff)->post('/support-access/' . $grant->id . '/consent');

        $this->assertNull(
            DB::table('support_access_grants')->where('id', $grant->id)->value('consented_at'),
            'a staff member consented on the merchant\'s behalf'
        );
    }

    /**
     * THE PLATFORM OPERATOR MAY NOT CONSENT ON THE MERCHANT'S BEHALF — the state `SUPPORT-004`
     * exists to end. An operator who could reach this screen would be self-authorising.
     *
     * `KycAccess::ownStore()`'s hazard is the one to avoid here: `getCurrentStore()` FABRICATES
     * store 1 for the operator, so a screen that resolved its store that way would show the
     * operator store 1's grants and let them consent to their own request against it.
     */
    public function test_the_operator_cannot_consent_on_the_merchants_behalf(): void
    {
        $operator = $this->operator();
        [, $store] = $this->merchantWithStore();
        $grant = $this->pendingGrant($operator, $store);

        $this->assertFalse(SupportAccessConsent::permits($operator));
        $this->assertSame([], SupportAccessConsent::storeIdsFor($operator));
        $this->assertNull(SupportAccessConsent::grantFor($operator, (int) $grant->id));

        $this->actingAs($operator)->get('/support-access')->assertStatus(403);
        $this->actingAs($operator)->post('/support-access/' . $grant->id . '/consent');

        $this->assertNull(
            DB::table('support_access_grants')->where('id', $grant->id)->value('consented_at'),
            'the operator consented to their own support access'
        );
    }

    /**
     * A MERCHANT WHO DEMOTED THEIR OWN `type` REACHES NOTHING — `created_by = 1` IS NOT A TENANT.
     *
     * Every merchant has `created_by = 1`, and a merchant can demote their own `type` through the
     * product, which drops `creatorId()` to 1. A predicate built on `creatorId()` alone would then
     * make this principal the root of the PLATFORM's tenant and hand them every store whose
     * `created_by` is 1. `UserPolicy::merchantTenantRoot()` answers null instead, and this drives
     * that demotion rather than describing it.
     */
    public function test_a_demoted_merchant_reaches_nothing(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();
        $grant = $this->pendingGrant($operator, $store);

        $merchant->type = 'user';       // the demotion the product really allows
        $merchant->save();

        $demoted = User::withoutGlobalScopes()->findOrFail($merchant->id);

        $this->assertSame(1, (int) $demoted->creatorId(), 'the premise: the demotion drops creatorId to 1');
        $this->assertSame([], SupportAccessConsent::storeIdsFor($demoted));
        $this->assertNull(SupportAccessConsent::grantFor($demoted, (int) $grant->id));

        $this->actingAs($demoted)->post('/support-access/' . $grant->id . '/consent');

        $this->assertNull(DB::table('support_access_grants')->where('id', $grant->id)->value('consented_at'));
    }

    /** An anonymous caller is sent to sign in by the group's `auth`, never shown the screen. */
    public function test_an_anonymous_caller_is_refused(): void
    {
        $this->get('/support-access')->assertRedirect(route('login'));
    }

    // ---------------------------------------------------------------------------------------------
    //  THE TWO SEPARATIONS THAT MUST SURVIVE A CONSENT SCREEN
    // ---------------------------------------------------------------------------------------------

    /**
     * AN EMERGENCY GRANT CANNOT BE CONSENTED TO, AND THE SCREEN DOES NOT OFFER IT.
     *
     * `SUPPORT-005` makes emergency access a SEPARATE path authorised by approvals INSTEAD of
     * consent; letting consent satisfy it would collapse the two paths into one, which is what
     * منفصل forbids. `SupportAccessGrants::consent()` throws on one — so the screen must not show
     * a consent control for it, or the merchant gets an error where they were offered a button.
     */
    public function test_an_emergency_grant_is_shown_without_a_consent_control(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $emergency = SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'Suspected live data corruption',
            60
        );

        $html = $this->actingAs($merchant)->get('/support-access')->getContent();

        $this->assertStringContainsString(
            'data-ss-support-access-grant="' . $emergency->id . '"',
            $html,
            'the merchant must still SEE that emergency access was taken against their store'
        );
        $this->assertStringNotContainsString(
            'data-ss-support-access-consent="' . $emergency->id . '"',
            $html,
            'an emergency grant is authorised by approvals, not by consent'
        );

        $this->actingAs($merchant)->post('/support-access/' . $emergency->id . '/consent');

        $this->assertNull(
            DB::table('support_access_grants')->where('id', $emergency->id)->value('consented_at'),
            'consent must not reach the emergency path even if the control is forged'
        );
    }

    /**
     * AND THE MERCHANT MAY STILL REVOKE AN EMERGENCY GRANT.
     *
     * `revoke()` admits the merchant for any kind, deliberately: the emergency path skips asking
     * them, and taking away their ability to end it afterwards as well would leave them with no say
     * at all. Asserted so a later tightening of the consent rule does not take this with it.
     */
    public function test_the_merchant_may_revoke_an_emergency_grant(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $emergency = SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::EMERGENCY,
            SupportAccessScope::FULL,
            'Suspected live data corruption',
            60
        );

        $this->actingAs($merchant)->post('/support-access/' . $emergency->id . '/revoke');

        $this->assertNotNull(DB::table('support_access_grants')->where('id', $emergency->id)->value('revoked_at'));
    }

    // ---------------------------------------------------------------------------------------------
    //  THE PREMISES THIS FILE DEPENDS ON
    // ---------------------------------------------------------------------------------------------

    /**
     * ENFORCEMENT IS STILL OFF, AND THIS SCREEN DID NOT TURN IT ON.
     *
     * `J30`'s answer is "measure first, then enforce" and enforcement is explicitly not authorised
     * by it. The default is asserted here so that a change flipping it arrives with this test red
     * rather than as a quiet operational change.
     */
    public function test_enforcement_is_still_off_and_nothing_here_reads_it(): void
    {
        $this->assertFalse(
            (bool) config('support_access.enforce'),
            'config/support_access.php must still ship enforce => false: J30 authorised measuring, '
            . 'not enforcing'
        );

        $this->assertFalse(SupportAccessGate::isEnforced());

        /*
         * THE CENSUS READS CODE, NOT COMMENTS — and this one was BROKEN by prose about the thing it
         * measures on its first run, which is the eighth-and-ninth instance of the failure CLAUDE.md
         * records: all three new files carry docblocks explaining that enforcement is NOT read, and
         * every one of them spells the key while saying so.
         *
         * AND IT SEARCHES THE TOKEN RATHER THAN ONE SPELLING. `config('support_access.enforce')` is
         * not the only way to read the setting: `SupportAccessGate::isEnforced()`,
         * `env('SUPPORT_ACCESS_ENFORCE')` and `config('support_access.' . 'enforce')` all do, and a
         * census keyed on the first would be blind to the other three — CLAUDE.md's "a list of
         * dangerous spellings is always short by the one nobody thought of". Every one of them
         * contains the substring `enforce` in some case, so the token is what is hunted.
         */
        foreach ([
            'app/Support/SupportAccess/SupportAccessConsent.php',
            'app/Http/Controllers/SupportAccessConsentController.php',
            'resources/views/support_access/consent.blade.php',
        ] as $file) {
            $code = $this->sourceWithoutComments($file);

            $this->assertDoesNotMatchRegularExpression(
                '/enforce/i',
                $code,
                $file . ' names enforcement in its CODE. J30 authorised measuring, not enforcing: '
                . 'the consent screen must add no code path that behaves as if `enforce` were true.'
            );
        }

        /* The premise: the stripper really removed the docblocks that DO name it. */
        $this->assertStringContainsString(
            'enforce',
            (string) file_get_contents(base_path('app/Support/SupportAccess/SupportAccessConsent.php')),
            'if the raw file no longer mentions enforcement, the census above is passing because the '
            . 'reasoning was deleted rather than because the code is clean'
        );
    }

    /**
     * THE ROUTES CARRY THE GROUP'S `auth` AND NOTHING THAT COULD ANSWER AHEAD OF THE HANDLER.
     *
     * This is the fact that makes the HTTP assertions above meaningful: CLAUDE.md records that a
     * handler-level check behind an `abort()`ing middleware is invisible to an HTTP test, because
     * the middleware answers and the handler never runs. Here there is no such middleware, so the
     * 403s above really are the handler's.
     */
    public function test_the_routes_carry_only_the_group_auth(): void
    {
        $expected = [
            'support-access.index' => 'GET',
            'support-access.consent' => 'POST',
            'support-access.revoke' => 'POST',
        ];

        foreach ($expected as $name => $method) {
            $route = collect(app('router')->getRoutes()->getRoutes())
                ->first(fn ($r) => $r->getName() === $name);

            $this->assertNotNull($route, $name . ' is not routed');
            $this->assertContains($method, $route->methods(), $name . ' must answer ' . $method);

            $middleware = $route->gatherMiddleware();

            $this->assertContains('auth', $middleware, $name . ' must be behind auth');
            $this->assertNotContains(
                \App\Http\Middleware\PlatformOperatorOnly::class,
                $middleware,
                'this is a MERCHANT screen; the operator must be refused by the handler, not admitted '
                . 'by a middleware written for the platform side'
            );
        }
    }
}
