<?php

namespace Tests\Feature\Control;

use App\Models\PlatformFeatureFlagTarget;
use App\Models\Customer;
use App\Models\PlatformMaintenanceAnnouncement;
use App\Models\PlatformPilotGroupMember;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\AnnouncementAudience;
use App\Support\Control\MaintenanceAnnouncements;
use App\Support\Control\PlatformChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `J45` — "authorized audience targeting", AND THE `J47` BOUNDARY THAT CROSSES IT.
 * =================================================================================================
 *
 * > `J45` — Support platform-wide maintenance announcements and authorized audience targeting.
 * > Preserve tenant boundaries and auditability.
 *
 * The shipped behaviour was *"platform-wide with no audience targeting"*, and the engineering
 * recommendation was to keep it. The owner answered the other way, so this file drives the axis.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A TEST OF TARGETING HAS TO DO THAT A TEST OF A BANNER DOES NOT.
 *
 * A targeting test can pass for a reason that has nothing to do with targeting, and this project has
 * paid for every one of them:
 *
 *   (a) **THE BANNER NEVER RENDERS.** Then every "merchant B does not see it" assertion holds. Each
 *       negative case here is paired with a POSITIVE control in the same test — the same
 *       announcement reaching the merchant it IS for — so "not shown" cannot be satisfied by a
 *       component that is broken for everybody. `MaintenanceAnnouncementTest` records the same rule
 *       for the window.
 *   (b) **ONE NUMBER WEARING FOUR HATS.** `PlatformUploaderDoorsTest`'s lesson: when the store under
 *       test is store 1, owned by user 1, then "the store", "its owner", "the first store" and a
 *       hardcoded fallback are one value and four wrong implementations survive. `aTenantWhoseIds`
 *       below gives every tenant a store id that is not its owner's id and is not 1.
 *   (c) **THE SUBJECT NEVER REACHED THE RULE.** A merchant with no store resolves no audience at
 *       all, so a plan-targeted announcement would be refused by the absence of a store rather than
 *       by the plan. Every case asserts its own premise: the store exists, the plan is on the owner,
 *       the pilot row is in the table.
 *
 * -------------------------------------------------------------------------------------------------
 * AND `J47` IS A DISCLOSURE BOUNDARY THAT RUNS THROUGH THIS FEATURE.
 *
 * > `J47` — Keep internal pilot membership details private unless explicitly intended for merchant
 * > disclosure.
 *
 * An operator may aim an announcement at a pilot group. The merchant then reads the operator's
 * words — and must not read the GROUP'S NAME, the axis, or anything else about the targeting. The
 * last two cases assert that the merchant's banner carries none of it, with the pilot slug chosen
 * to be a string that could not plausibly occur in the operator's prose.
 */
class MaintenanceAnnouncementAudienceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Whether the id collisions at store 1 / user 1 have been burned past for this test. */
    private bool $idsBurned = false;

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF: this file asserts on rendered markup, and CLAUDE.md records that the debug
           bar's badges are part of the page with it on. */
        config(['app.debug' => false]);
    }

    // ---------------------------------------------------------------------------------------------
    // fixtures
    // ---------------------------------------------------------------------------------------------

    /**
     * A merchant and a store whose ids collide with nothing — see (b) in the class docblock.
     *
     * @return array{0: User, 1: Store}
     */
    private function aTenantWhoseIds(array $userAttributes = [], array $storeAttributes = []): array
    {
        if (! $this->idsBurned) {
            /* Store 1 is owned by user 1, so "the store", "its owner" and a hardcoded 1 are one
               number there and three wrong implementations survive. One throwaway tenant plus one
               store-less merchant moves every later fixture past that collision.
               `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()` is the pattern. */
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        if ($userAttributes !== []) {
            DB::table('users')->where('id', $merchant->id)->update($userAttributes);
            (new User)->flushCache();
            $merchant = User::find($merchant->id);
        }

        if ($storeAttributes !== []) {
            DB::table('stores')->where('id', $store->id)->update($storeAttributes);
            $store = Store::find($store->id);
        }

        $this->assertNotSame(1, (int) $store->id,
            'Premise: the store under test must not be store 1, or a hardcoded fallback passes.');
        $this->assertNotSame((int) $merchant->id, (int) $store->id,
            'Premise: the store id must differ from its owner id, or the two readings coincide.');

        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function announcement(array $attributes = []): PlatformMaintenanceAnnouncement
    {
        return PlatformMaintenanceAnnouncement::create(array_merge([
            'title_en' => 'Scheduled maintenance tonight',
            'title_ar' => 'صيانة مجدولة الليلة',
            'body_en' => 'Checkout will be unavailable for twenty minutes.',
            'body_ar' => 'سيتوقف الدفع لمدة عشرين دقيقة.',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
            'is_published' => true,
            'starts_at' => null,
            'ends_at' => null,
        ], $attributes));
    }

    /** The banner's markup as this principal sees it on a real panel page, or '' when absent. */
    private function banner(User $principal): string
    {
        $response = $this->actingAs($principal)->get('/dashboard');

        $response->assertOk();

        $body = (string) $response->getContent();
        $from = strpos($body, 'ss-maintenance-notice');
        $to = $from === false ? false : strpos($body, 'ss-maintenance-notice-end', $from);

        if ($from === false || $to === false) {
            return '';
        }

        return substr($body, $from, $to - $from);
    }

    // ---------------------------------------------------------------------------------------------
    // the vocabulary is CTRL-001's, not a second one
    // ---------------------------------------------------------------------------------------------

    /**
     * THE AXES ARE THE FEATURE-CONTROL TARGET TYPES, SPELLED IDENTICALLY, IN BOTH DIRECTIONS.
     *
     * Two vocabularies for one concept is how a `pilot_group` target and a `pilot-group` audience
     * come to mean different things to two resolvers, and the divergence would be invisible until an
     * operator aimed an announcement at a group that the feature plane had spelled the other way.
     */
    #[Test]
    public function test_the_audience_axes_are_exactly_the_feature_control_target_types(): void
    {
        $this->assertSame(
            PlatformFeatureFlagTarget::TARGET_TYPES,
            AnnouncementAudience::AXES,
            'The announcement audience axes and the feature-flag target types have diverged. '
            . 'CTRL-001 names three axes; both tables must spell them the same way.'
        );

        $this->assertSame(
            array_merge([AnnouncementAudience::EVERYONE], PlatformFeatureFlagTarget::TARGET_TYPES),
            AnnouncementAudience::ALL,
            'ALL must be "everyone" plus the three CTRL-001 axes, in that order.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the two deliberately different defaults
    // ---------------------------------------------------------------------------------------------

    /**
     * AN ABSENT OR EMPTY AUDIENCE IS PLATFORM-WIDE, because that is what the row already meant.
     *
     * Every announcement written before `J45` expressed no audience, and the opinion it did not
     * express was "the whole platform". Reading those rows as reaching nobody would silently
     * withdraw every announcement the platform has ever published.
     */
    #[Test]
    public function test_an_announcement_with_no_stored_audience_still_reaches_everybody(): void
    {
        $announcement = $this->announcement();

        /* Written as a pre-`J45` row would be: the columns exist, so they are emptied deliberately
           rather than left to a default that would make this case vacuous. */
        DB::table('platform_maintenance_announcements')
            ->where('id', $announcement->id)
            ->update(['audience_type' => '', 'audience_key' => null]);

        [$merchant] = $this->aTenantWhoseIds();

        $this->assertNotSame('', $this->banner($merchant),
            'An announcement whose audience columns are empty did not reach a merchant. Those rows '
            . 'predate J45 and their meaning was platform-wide; reading them as "nobody" withdraws '
            . 'every announcement the platform has published.');
    }

    /**
     * AN UNRECOGNISED AUDIENCE REACHES NOBODY, which is the opposite default and the safe one.
     *
     * Somebody meant something and we cannot tell what. `PlatformFeatureFlagTarget` already rules
     * that *"an unrecognised type never matches"* in either direction, and the alternative here is a
     * corrupted column shouting at every merchant on the platform.
     */
    #[Test]
    public function test_an_unrecognised_audience_reaches_nobody(): void
    {
        $announcement = $this->announcement();

        DB::table('platform_maintenance_announcements')
            ->where('id', $announcement->id)
            ->update(['audience_type' => 'everybody-ish', 'audience_key' => 'whatever']);

        [$merchant] = $this->aTenantWhoseIds();

        $this->assertSame('', $this->banner($merchant),
            'An announcement with an unrecognised audience_type reached a merchant. A value nobody '
            . 'recognises must not become a platform-wide broadcast.');

        /* THE CONTROL for the assertion above: with the audience repaired, the same row and the
           same merchant DO produce a banner, so the absence was the audience and not the fixture. */
        DB::table('platform_maintenance_announcements')
            ->where('id', $announcement->id)
            ->update(['audience_type' => AnnouncementAudience::EVERYONE, 'audience_key' => null]);

        $this->assertNotSame('', $this->banner($merchant),
            'Control: the same announcement with a recognised audience must reach this merchant, or '
            . 'the assertion above is satisfied by a banner that never renders.');
    }

    // ---------------------------------------------------------------------------------------------
    // the store axis -- the tenant boundary J45 names
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_store_targeted_announcement_reaches_that_store_and_no_other(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs, $theirStore] = $this->aTenantWhoseIds();

        $this->assertNotSame((int) $myStore->id, (int) $theirStore->id, 'Premise: two distinct stores.');

        $this->announcement([
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
        ]);

        $this->assertNotSame('', $this->banner($mine),
            'A store-targeted announcement did not reach the store it names.');

        $this->assertSame('', $this->banner($theirs),
            'A store-targeted announcement reached a DIFFERENT tenant. J45 requires the tenant '
            . 'boundary to be preserved, and this is that boundary.');
    }

    // ---------------------------------------------------------------------------------------------
    // the plan axis
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_plan_targeted_announcement_reaches_only_that_plan(): void
    {
        [$onPlan] = $this->aTenantWhoseIds(['plan_id' => 7]);
        [$offPlan] = $this->aTenantWhoseIds(['plan_id' => 9]);

        $this->assertSame(7, (int) DB::table('users')->where('id', $onPlan->id)->value('plan_id'),
            'Premise: the plan is really on the owner row, or the plan axis is never asked.');

        $this->announcement([
            'audience_type' => AnnouncementAudience::PLAN,
            'audience_key' => '7',
        ]);

        $this->assertNotSame('', $this->banner($onPlan),
            'A plan-targeted announcement did not reach a merchant on that plan.');

        $this->assertSame('', $this->banner($offPlan),
            'A plan-targeted announcement reached a merchant on a different plan.');
    }

    // ---------------------------------------------------------------------------------------------
    // the pilot axis, and the J47 boundary over it
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_pilot_targeted_announcement_reaches_only_the_group(): void
    {
        [$inGroup, $inStore] = $this->aTenantWhoseIds();
        [$outOfGroup] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'early-access',
            'store_id' => $inStore->id,
            'added_by' => null,
        ]);

        $this->assertSame(1, DB::table('platform_pilot_group_members')
            ->where('store_id', $inStore->id)->count(),
            'Premise: the membership row exists, or the pilot axis is never asked.');

        $this->announcement([
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'early-access',
        ]);

        $this->assertNotSame('', $this->banner($inGroup),
            'A pilot-targeted announcement did not reach a member of the group.');

        $this->assertSame('', $this->banner($outOfGroup),
            'A pilot-targeted announcement reached a store that is not in the group.');
    }

    /**
     * `J47`: THE MERCHANT READS THE OPERATOR'S WORDS AND NOTHING ABOUT THE TARGETING.
     *
     * The slug is deliberately a string no operator would type in prose about maintenance, so a hit
     * is the mechanism leaking rather than a coincidence in the fixture text. The axis name is
     * asserted absent too: "pilot" appearing on a merchant's dashboard would tell them there is a
     * pilot programme and that they are in it, which is exactly what `J47` keeps private.
     */
    #[Test]
    public function test_a_pilot_targeted_announcement_tells_the_merchant_nothing_about_the_pilot(): void
    {
        [$inGroup, $inStore] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'zq-internal-ring-7',
            'store_id' => $inStore->id,
            'added_by' => null,
        ]);

        $this->announcement([
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'zq-internal-ring-7',
        ]);

        $banner = $this->banner($inGroup);

        $this->assertNotSame('', $banner,
            'Premise: the announcement reached the merchant, or the absences below are vacuous.');

        $this->assertStringNotContainsString('zq-internal-ring-7', $banner,
            'The pilot group slug reached a merchant. J47 keeps internal pilot membership private.');

        $this->assertStringNotContainsString('pilot', strtolower($banner),
            'The word "pilot" reached a merchant through the announcement banner. A merchant who '
            . 'learns a pilot programme exists and that they are in it has been told exactly what '
            . 'J47 keeps private.');
    }

    // ---------------------------------------------------------------------------------------------
    // a principal with no resolvable subject
    // ---------------------------------------------------------------------------------------------

    /**
     * NO RESOLVED STORE MEANS ONLY THE PLATFORM-WIDE ANNOUNCEMENTS, NEVER ALL OF THEM.
     *
     * `config/tenancy.php` sets `null_tenant => 'open'`, so an unresolved tenant adds NO predicate
     * to a global scope — the trap CLAUDE.md names. This resolver must do the opposite: an
     * unresolved subject matches `everyone` and nothing else, because the alternative hands a
     * targeted announcement to a principal whose audience could not be computed.
     */
    #[Test]
    public function test_an_unresolvable_subject_sees_platform_wide_announcements_only(): void
    {
        [, $store] = $this->aTenantWhoseIds();

        $wide = AnnouncementAudience::reaches(AnnouncementAudience::EVERYONE, null, null);
        $targeted = AnnouncementAudience::reaches(AnnouncementAudience::STORE, (string) $store->id, null);

        $this->assertTrue($wide,
            'A platform-wide announcement must reach a principal with no resolvable store.');

        $this->assertFalse($targeted,
            'A store-targeted announcement reached a principal with no resolvable store. '
            . 'null_tenant => open makes "no predicate" the framework default; a targeting '
            . 'resolver must fail closed instead.');
    }

    /**
     * THE STORE IS THE `web` PRINCIPAL'S, NOT THE DEFAULT GUARD'S — AND THEY CAN DIFFER.
     * =============================================================================================
     *
     * `readerContext()`'s own docblock says *"THE `web` GUARD IS NAMED, NEVER DEFAULTED"*, and that
     * held for the PRINCIPAL and not for the axis derived from it: the method read
     * `auth('web')->user()` and then a bare `getCurrentStore()`, which reads `auth()->user()` — the
     * DEFAULT guard. Two different questions, one of them the one the docblock disclaims.
     *
     * **WHY IT IS NOT LIVE, MEASURED RATHER THAN ASSUMED, because a case that pins hardening has to
     * say so or it reads as a closed exploit.** `CustomAuth`'s tokenable branch logs a principal in
     * with `auth('customers')->login()`, `auth()->login()` or `auth('deliveryboy')->login()` and
     * calls **no `shouldUse()`**, so on every production path the default guard is still `web`; and
     * a non-`User` is refused by the `instanceof` test above before any store is resolved. So this
     * case builds the divergence deliberately — `actingAs($customer, 'customers')` is what makes
     * `customers` the DEFAULT guard, which CLAUDE.md records as its own trap (*"it also calls
     * `shouldUse`"*), and here that trap is the instrument.
     *
     * THE FIXTURE MAKES THE TWO ANSWERS DIFFERENT, which is the whole point. `getCurrentStore()`
     * falls through a `Customer` -- no `current_store` column, `type` not `super admin` -- to
     * `Store::where('created_by', $user->id)`, so a store whose `created_by` happens to equal the
     * SHOPPER's primary key is the one it answers with. CLAUDE.md records exactly that confusion
     * storing a shopper's uploads in a folder no store's id is part of. Without the collision both
     * readings would answer `null` and the case would pass against the unfixed code.
     */
    #[Test]
    public function test_the_reader_context_takes_its_store_from_the_web_principal(): void
    {
        [$merchant, $store] = $this->aTenantWhoseIds();

        /*
         * A SHOPPER WHOSE PRIMARY KEY IS ANOTHER MERCHANT'S, which is the realistic collision.
         *
         * `customers` and `users` are two tables with two id sequences that both start at 1, so a
         * customer and a merchant sharing a number is ordinary rather than contrived -- and
         * `getCurrentStore()` matches on the NUMBER: handed a `Customer` it finds no
         * `current_store` column, reads `type` as not `super admin`, and answers
         * `Store::where('created_by', $user->id)->first()`.
         *
         * **MEASURED WHILE WRITING THIS CASE, because the first draft asserted the opposite:**
         * `stores.created_by` DOES carry a foreign key to `users` (SQLite refused the insert), so
         * the decoy store cannot be owned by a number no user has. That makes the collision
         * narrower than "any id" and no less real -- it needs a USER with the shopper's id, which
         * is the second tenant below.
         */
        [$decoyMerchant, $decoyStore] = $this->aTenantWhoseIds();

        $shopper = Customer::forceCreate([
            'id' => $decoyMerchant->id,
            'first_name' => 'A shopper whose id is',
            'last_name' => 'another merchant\'s',
            'email' => 'shopper-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'type' => 'customer',
        ]);

        $decoyId = (int) $decoyStore->id;

        $this->assertSame(
            $decoyId,
            (int) (Store::withoutGlobalScopes()->where('created_by', $shopper->id)->value('id')),
            'Premise: the shopper\'s id resolves to the decoy store and nothing earlier.'
        );

        $this->assertNotSame((int) $store->id, (int) $decoyId,
            'Premise: the decoy is a DIFFERENT store, or the two readings cannot disagree.');

        /* THE `web` SESSION FIRST, THEN THE SHOPPER'S -- in that order, so `customers` ends up the
           DEFAULT guard while `web` still holds the merchant. */
        $this->actingAs($merchant, 'web');
        $this->actingAs($shopper, 'customers');

        $this->assertSame((int) $decoyId, (int) getCurrentStore(),
            'Premise: a bare getCurrentStore() really does answer for the DEFAULT guard here. If '
            . 'it does not, this case cannot tell the fixed resolver from the broken one.');

        [$readsEveryAudience, $subject] = AnnouncementAudience::readerContext();

        $this->assertFalse($readsEveryAudience, 'Premise: a merchant is not read as the operator.');

        $this->assertSame((int) $store->id, (int) ($subject['store'] ?? 0),
            'readerContext() derived its axes from the DEFAULT guard rather than from the `web` '
            . 'principal it had just resolved. The audience would then be matched against whichever '
            . 'store happens to carry a `created_by` equal to a shopper\'s primary key -- a store '
            . 'the merchant may not own, and an announcement aimed at it reaching them.');
    }

    // ---------------------------------------------------------------------------------------------
    // auditability -- the other half of J45's sentence
    // ---------------------------------------------------------------------------------------------

    // ---------------------------------------------------------------------------------------------
    // the operator's own screen and write path
    // ---------------------------------------------------------------------------------------------

    /** Post the operator's form as the operator, through the real route. */
    private function applyAs(User $operator, array $fields)
    {
        return $this->actingAs($operator)->post('/platform/maintenance', array_merge([
            'action' => 'save',
            'title_en' => 'Scheduled maintenance tonight',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
        ], $fields));
    }

    /**
     * THE OPERATOR CAN AIM AN ANNOUNCEMENT AT A STORE, AND THE STORED ROW SAYS SO.
     *
     * Asserted through `DB::table()` and not through Eloquent: `PlatformMaintenanceAnnouncement` is
     * not `Cachable`, but the surrounding assertions in this file read the table and a mixed habit
     * is how a cached read comes to be believed. CLAUDE.md records three measured false readings of
     * that exact shape.
     */
    #[Test]
    public function test_the_operator_can_aim_an_announcement_at_a_store(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->aTenantWhoseIds();

        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ])->assertRedirect(route('platform.maintenance.index'))
          ->assertSessionHas('success');

        $row = DB::table('platform_maintenance_announcements')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'The operator\'s save stored nothing at all.');
        $this->assertSame(AnnouncementAudience::STORE, $row->audience_type);
        $this->assertSame((string) $store->id, $row->audience_key);
    }

    /**
     * A STORE ID NO ROW CARRIES IS REFUSED, WITH THE REASON, AND NOTHING IS STORED.
     *
     * KEYED ON THE REASON AND NOT ON THE STATUS. CLAUDE.md: *"a gateless handler's own 'not found'
     * branch is also a 302, so a 302 from a missing row and a 302 from a gate are the same status
     * and opposite facts"*. This handler answers 302 for every outcome — success included — so the
     * flash key and the row count are the only things that can tell the three apart.
     */
    #[Test]
    public function test_a_store_id_no_row_carries_is_refused_with_a_reason(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->aTenantWhoseIds();

        $absent = (int) DB::table('stores')->max('id') + 1000;

        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $absent,
        ])->assertSessionHas('error', __('No store has that identifier, so the announcement would reach nobody. Check the number and try again.'));

        $this->assertSame(0, DB::table('platform_maintenance_announcements')->count(),
            'A targeted announcement naming a store that does not exist was stored anyway. It '
            . 'would look configured on the operator\'s screen and reach nobody.');

        /* THE CONTROL: the same form with a real store id goes through, so the refusal above is the
           existence check and not a validator refusing something else about the request. */
        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ])->assertSessionHas('success');

        $this->assertSame(1, DB::table('platform_maintenance_announcements')->count());
    }

    /**
     * A PLAN ID NO ROW CARRIES IS REFUSED TOO, and with its OWN message.
     *
     * The two messages differ on purpose: an operator who mistypes a plan id should not be told to
     * check a store. CLAUDE.md records that giving each refusal a reason only its own rule produces
     * is what lets a test tell *which* rule refused rather than merely *whether*.
     */
    #[Test]
    public function test_a_plan_id_no_row_carries_is_refused_with_its_own_reason(): void
    {
        $operator = $this->makePlatformAdmin();

        $absent = (int) DB::table('plans')->max('id') + 1000;

        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::PLAN,
            'audience_key' => (string) $absent,
        ])->assertSessionHas('error', __('No plan has that identifier, so the announcement would reach nobody. Check the number and try again.'));

        $this->assertSame(0, DB::table('platform_maintenance_announcements')->count());
    }

    /**
     * AN EMPTY PILOT GROUP IS ACCEPTED, AND THE ASYMMETRY WITH STORE AND PLAN IS THE POINT.
     *
     * A store id and a plan id are rows that exist or do not, so an unknown one is a typo. A pilot
     * group is a SLUG THE OPERATOR INVENTS — `FeatureControl::addToPilotGroup()` creates the group
     * by naming it — so "announce to the ring I am about to populate" is a real intention, and
     * refusing it would make the axis unusable in the order an operator actually works.
     */
    #[Test]
    public function test_a_pilot_group_with_no_members_yet_is_accepted(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->assertSame(0, DB::table('platform_pilot_group_members')->where('pilot_group', 'ring-nine')->count(),
            'Premise: the group really has no members, or this case is not the one it claims.');

        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'Ring-Nine',
        ])->assertSessionHas('success');

        $row = DB::table('platform_maintenance_announcements')->orderByDesc('id')->first();

        $this->assertSame('ring-nine', $row->audience_key,
            'The pilot slug was not normalised on the way in. `reaches()` normalises both sides, so '
            . 'a mixed-case stored slug would match under MySQL\'s case-insensitive collation and '
            . 'not under SQLite\'s binary `=` — the divergence CLAUDE.md records as how '
            . 'P01-SEC-13 survived.');
    }

    /**
     * A TARGETED AUDIENCE WITH AN EMPTY KEY IS REFUSED RATHER THAN SILENTLY WIDENED.
     *
     * The alternative readings are both wrong: storing it as targeted-with-no-key makes a published
     * announcement that reaches nobody, and quietly storing it as `everyone` publishes to the whole
     * platform something the operator said was for one store.
     */
    #[Test]
    public function test_a_targeted_audience_with_no_key_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->applyAs($operator, [
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => '   ',
        ])->assertSessionHas('error', __('Choose who the announcement is for, or leave it set to every merchant. A targeted announcement with nothing named reaches nobody.'));

        $this->assertSame(0, DB::table('platform_maintenance_announcements')->count());
    }

    /**
     * THE OPERATOR'S SCREEN PRINTS THE AUDIENCE. That is the other half of `J47`'s boundary: the
     * targeting is visible to exactly one audience, and this asserts the positive side so the
     * merchant-side absence cannot be satisfied by nothing being recorded anywhere.
     */
    #[Test]
    public function test_the_operator_screen_prints_the_audience_the_merchant_never_sees(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'zq-internal-ring-7',
            'store_id' => $store->id,
            'added_by' => null,
        ]);

        $this->announcement([
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'zq-internal-ring-7',
        ]);

        $screen = $this->actingAs($operator)->get('/platform/maintenance');

        $screen->assertOk();

        $body = (string) $screen->getContent();

        $this->assertStringContainsString('zq-internal-ring-7', $body,
            'The operator cannot see which group an announcement is aimed at, so the audience is '
            . 'stored and shown to nobody — which makes it unauditable as well as unusable.');

        $this->assertStringContainsString('One internal group', $body,
            'The operator screen does not name the axis in words, so the slug is printed with no '
            . 'indication of what it is.');
    }

    /**
     * AN UNRECOGNISED AUDIENCE IS FLAGGED ON THE OPERATOR'S SCREEN RATHER THAN READ AS `everyone`.
     *
     * The two defaults meet here, and this is the case that makes the quiet one safe: a row that
     * reaches nobody must be VISIBLE on the one screen where it can be repaired. Reading it as
     * `everyone` on the screen would hide it; reading it as `everyone` in the resolver would
     * broadcast it.
     */
    #[Test]
    public function test_an_unrecognised_audience_is_flagged_on_the_operator_screen(): void
    {
        $operator = $this->makePlatformAdmin();
        $announcement = $this->announcement();

        DB::table('platform_maintenance_announcements')
            ->where('id', $announcement->id)
            ->update(['audience_type' => 'everybody-ish', 'audience_key' => 'whatever']);

        $body = (string) $this->actingAs($operator)->get('/platform/maintenance')->getContent();

        $this->assertStringContainsString(__('Reaches nobody — unrecognised'), $body,
            'An announcement whose audience nobody recognises reaches no merchant and the operator '
            . 'screen does not say so, so the row is invisible on the only surface that could '
            . 'repair it.');
    }

    /**
     * "PRESERVE … AUDITABILITY": CHANGING THE AUDIENCE IS A CHANGE THE RECORD HAS TO CARRY.
     *
     * The change log snapshots severity, publication and the window. If it does not snapshot the
     * audience, then narrowing an announcement from the whole platform to one store leaves a
     * `defined` entry whose before and after are IDENTICAL — a log that records that something
     * changed and not what, which is the one thing `CTRL-003`'s change log exists to prevent.
     */
    #[Test]
    public function test_the_change_log_records_an_audience_change(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->aTenantWhoseIds();

        $row = MaintenanceAnnouncements::save([
            'title_en' => 'Scheduled maintenance tonight',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
        ], $operator);

        MaintenanceAnnouncements::save([
            'title_en' => 'Scheduled maintenance tonight',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ], $operator, (int) $row->getKey());

        $entries = PlatformChangeLog::forSubject(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            (string) $row->getKey()
        );

        $narrowing = $entries->first(fn ($entry) => ($entry->before['audience_type'] ?? null) !== null
            && ($entry->before['audience_type'] ?? null) !== ($entry->after['audience_type'] ?? null));

        $this->assertNotNull($narrowing,
            'No change-log entry records the audience moving from platform-wide to one store. '
            . 'J45 asks for auditability, and a before/after that omits the audience cannot say '
            . 'who an announcement stopped reaching.');

        $this->assertSame(AnnouncementAudience::EVERYONE, $narrowing->before['audience_type']);
        $this->assertSame(AnnouncementAudience::STORE, $narrowing->after['audience_type']);
        $this->assertSame((string) $store->id, $narrowing->after['audience_key']);
    }
}
