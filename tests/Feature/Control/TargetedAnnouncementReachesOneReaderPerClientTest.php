<?php

namespace Tests\Feature\Control;

use App\Models\Customer;
use App\Models\PlatformMaintenanceAnnouncement;
use App\Models\PlatformPilotGroupMember;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\AnnouncementAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J45`'s AUDIENCE HAS THREE READERS, NOT ONE, AND THE OTHER TWO WERE FOUND BY READING.
 * =================================================================================================
 *
 * `J45` says *"Preserve tenant boundaries"*. The targeting was built into
 * `App\Support\Control\MaintenanceAnnouncements::live()`, which is the in-panel BANNER — and
 * `platform_maintenance_announcements` has **three** merchant-facing readers, which the banner's own
 * file does not mention:
 *
 *   1. `MaintenanceAnnouncements::live()`      — the transient banner on every panel page
 *   2. `MerchantAnnouncements::feed()`         — the merchant's durable list at `/announcements`
 *   3. the same `feed()` through `GET api/admin/announcements` — **the shipped Flutter admin app**
 *
 * `MerchantAnnouncements` is a SEPARATE class in a separate namespace, delivered by `SUPPORT-002`
 * as *"the second reader of `CTRL-003`'s"* store — and it held its own `DB::table()` query with no
 * audience predicate. So adding targeting to the banner alone left a notice aimed at one store
 * reaching every merchant on the platform through two other doors, one of them a shipped client.
 *
 * **THIS IS THE DEFECT CLASS CLAUDE.md NAMES AND IT ARRIVED IN MY OWN CHANGE.** *"Before writing a
 * claim about what a change does, list EVERY call site (`grep -rn 'functionName('`) and read how
 * each uses the result."* The leak was found that way rather than by a reviewer, and the
 * containment is a SHARED predicate rather than a second copy of the rule:
 * `AnnouncementAudience::readerContext()` is the one answer both classes ask for, which is the same
 * rule CLAUDE.md states for the storefront — *"the storefront's shared predicate is
 * `ApiController::resolveStoreCustomer()` — reuse it rather than copying the check"*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY EACH CLIENT NEEDS ITS OWN CASE RATHER THAN ONE TEST OF THE RESOLVER.
 *
 * A resolver test proves the predicate. It cannot prove that a given door CALLS the predicate, and
 * the whole defect here was a door that did not. Each of the three doors is driven as its own
 * principal — a session for two of them and a real Sanctum token for the app — and each negative
 * case is paired with a positive control through the SAME door, so "merchant B saw nothing" can
 * never be satisfied by a door that shows nobody anything.
 *
 * AND THE APP'S DOOR NEEDS A `User` TOKEN SPECIFICALLY. `custom.auth` logs a token's owner into
 * whichever guard matches the TOKENABLE CLASS, so a `Customer` token leaves `auth('web')` null and
 * takes the handler's refusal branch — which would make an audience assertion pass for a reason that
 * has nothing to do with the audience. CLAUDE.md: *"A customer-token probe cannot test the trap."*
 */
class TargetedAnnouncementReachesOneReaderPerClientTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private bool $idsBurned = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * A merchant and a store whose ids collide with nothing.
     *
     * @return array{0: User, 1: Store}
     */
    private function aTenantWhoseIds(): array
    {
        if (! $this->idsBurned) {
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        /* `current_store` EXPLICITLY, because `getCurrentStore()` is what resolves the reader's
           axes and a merchant whose column is unset resolves none -- which would make every
           audience assertion here pass by the subject never reaching the rule. CLAUDE.md names
           that as the third way a test passes for the wrong reason. */
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $this->assertGreaterThan(1, (int) $store->id, 'Premise: the store under test is not store 1.');
        $this->assertNotSame((int) $merchant->id, (int) $store->id, 'Premise: store id != owner id.');

        Cache::forget('admin_details');

        return [User::find($merchant->id), $store];
    }

    /**
     * A REAL BEARER TOKEN, not `Sanctum::actingAs()`.
     *
     * `Sanctum::actingAs()` installs a fake principal on the `sanctum` guard and never runs
     * `custom.auth` -- which is the middleware under test here, because it is what decides WHICH
     * guard the token's owner lands in. Measured: with `actingAs` the route answered **401**, so a
     * test written that way would have proved nothing about either the audience or the guard.
     */
    private function asTheApp(\Illuminate\Database\Eloquent\Model $principal): self
    {
        return $this->withHeader('Accept', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . $principal->createToken('app')->plainTextToken);
    }

    private function announcement(array $attributes = []): PlatformMaintenanceAnnouncement
    {
        return PlatformMaintenanceAnnouncement::create(array_merge([
            'title_en' => 'Scheduled maintenance tonight',
            'title_ar' => 'صيانة مجدولة الليلة',
            'body_en' => 'Checkout will be unavailable for twenty minutes.',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
            'is_published' => true,
            'starts_at' => null,
            'ends_at' => null,
        ], $attributes));
    }

    // ---------------------------------------------------------------------------------------------
    // door 2: the merchant's durable list in the panel
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_durable_panel_list_shows_a_targeted_announcement_to_its_store_only(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
        ]);

        $forMe = (string) $this->actingAs($mine)->get(route('merchant.announcements'))->getContent();
        $forThem = (string) $this->actingAs($theirs)->get(route('merchant.announcements'))->getContent();

        $this->assertStringContainsString('Scheduled maintenance tonight', $forMe,
            'The durable list did not show a store-targeted announcement to the store it names, so '
            . 'the absence assertion below would be vacuous.');

        $this->assertStringNotContainsString('Scheduled maintenance tonight', $forThem,
            'The merchant\'s durable list at /announcements showed another tenant\'s targeted '
            . 'announcement. MerchantAnnouncements is a SECOND reader of CTRL-003\'s table and must '
            . 'ask the same audience question the banner asks.');
    }

    /**
     * AND THE ENDED ONES TOO, because `feed()` keeps showing those and `live()` does not.
     *
     * The durable list exists precisely so a merchant who was away during the window can still read
     * what the platform said. A predicate applied only to the live rows would leak exactly the rows
     * this surface was built for.
     */
    #[Test]
    public function test_an_ended_targeted_announcement_is_still_confined_to_its_store(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'title_en' => 'Last night we replaced a disk',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);

        $forMe = (string) $this->actingAs($mine)->get(route('merchant.announcements'))->getContent();
        $forThem = (string) $this->actingAs($theirs)->get(route('merchant.announcements'))->getContent();

        $this->assertStringContainsString('Last night we replaced a disk', $forMe,
            'Premise: an ENDED announcement still reaches its own store through the durable list. '
            . 'That is the whole reason the list exists beside the banner.');

        $this->assertStringNotContainsString('Last night we replaced a disk', $forThem,
            'An ENDED targeted announcement reached another tenant. A predicate applied only to '
            . 'the live rows leaks precisely the rows this surface was built for.');
    }

    // ---------------------------------------------------------------------------------------------
    // door 3: the shipped Flutter admin app
    // ---------------------------------------------------------------------------------------------

    /**
     * THE APP'S ENDPOINT IS DRIVEN WITH A REAL `User` TOKEN, not with a session.
     *
     * `custom.auth` resolves a Sanctum token and logs its owner into the guard matching the tokenable
     * class. A `Customer` token leaves `auth('web')` null and the handler refuses, which would make
     * an audience assertion pass for the wrong reason entirely.
     */
    private function appFeed(User $merchant): array
    {
        $response = $this->asTheApp($merchant)->getJson('/api/admin/announcements');

        $response->assertOk();

        return (array) ($response->json('data.announcements') ?? []);
    }

    #[Test]
    public function test_the_flutter_endpoint_shows_a_targeted_announcement_to_its_store_only(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();
        [$theirs] = $this->aTenantWhoseIds();

        $this->announcement([
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $myStore->id,
        ]);

        $titles = static fn (array $feed): array => array_column($feed, 'title');

        $this->assertContains('Scheduled maintenance tonight', $titles($this->appFeed($mine)),
            'The app endpoint did not serve a store-targeted announcement to the store it names, '
            . 'so the absence below would be vacuous.');

        $this->assertNotContains('Scheduled maintenance tonight', $titles($this->appFeed($theirs)),
            'GET api/admin/announcements served another tenant\'s targeted announcement to the '
            . 'shipped Flutter admin app. That is the third reader of CTRL-003\'s table and the '
            . 'one no panel test can see.');
    }

    /**
     * `J47` ON THE APP'S DOOR: the payload carries no audience key at all.
     *
     * The panel banner was asserted clean in `MaintenanceAnnouncementAudienceTest`; a JSON payload
     * is a different sink with a different failure — a key added "for the app to filter on" would
     * put the group slug on a merchant's device. Asserted over the ENCODED response rather than over
     * the array, so a nested key cannot hide from `array_keys()`.
     */
    #[Test]
    public function test_the_flutter_payload_carries_no_audience_at_all(): void
    {
        [$mine, $myStore] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'zq-internal-ring-7',
            'store_id' => $myStore->id,
            'added_by' => null,
        ]);

        $this->announcement([
            'audience_type' => AnnouncementAudience::PILOT_GROUP,
            'audience_key' => 'zq-internal-ring-7',
        ]);

        $response = $this->asTheApp($mine)->getJson('/api/admin/announcements');

        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertStringContainsString('Scheduled maintenance tonight', $body,
            'Premise: the pilot-targeted announcement reached this merchant\'s app, or the '
            . 'absences below are vacuous.');

        $this->assertStringNotContainsString('zq-internal-ring-7', $body,
            'The pilot group slug was serialised into the Flutter app\'s response. J47 keeps '
            . 'internal pilot membership private, and a JSON key is a different sink from a view.');

        $this->assertStringNotContainsString('audience', $body,
            'The app payload carries an "audience" key. Nothing on a merchant\'s device needs to '
            . 'know how an announcement was targeted, and a key added "for the app to filter on" '
            . 'is how the targeting leaves the platform.');
    }

    /**
     * A SHOPPER'S TOKEN STILL CANNOT READ THE FEED, so the audience work changed no door's gate.
     *
     * The premise this whole file rests on is that `auth('web')` is what each door reads. If a
     * `Customer` token were ever admitted, the audience would be resolved for a principal with no
     * store and the feed would silently narrow to platform-wide — a change in behaviour that would
     * look like working targeting.
     */
    #[Test]
    public function test_a_shopper_token_is_still_refused_by_the_app_endpoint(): void
    {
        [, $store] = $this->aTenantWhoseIds();

        $this->announcement();

        $customer = Customer::create([
            'name' => 'A shopper',
            'email' => 'shopper-' . uniqid() . '@example.com',
            'password' => bcrypt('secret-password'),
            'store_id' => $store->id,
            'type' => 'customer',
        ]);

        $response = $this->asTheApp($customer)->getJson('/api/admin/announcements');

        /* HTTP 200 WITH `status: 0`, NOT 401, and that is deliberate rather than sloppy: CLAUDE.md
           records that the shipped Flutter app forces a logout on ANY 401, so a new 401 on a path a
           client calls is a user-visible regression. */
        $response->assertOk();

        $this->assertSame(0, $response->json('status'),
            'A shopper\'s Sanctum token was admitted to the merchant announcement feed. '
            . 'custom.auth is not an audience check -- it logs a token\'s owner into the guard '
            . 'matching the tokenable class.');
    }

    // ---------------------------------------------------------------------------------------------
    // the predicate is shared, not copied
    // ---------------------------------------------------------------------------------------------

    /**
     * BOTH READERS GO THROUGH ONE PREDICATE, asserted in the source so a third door cannot copy it.
     *
     * This is the half a behavioural test cannot cover: two classes that each compute the audience
     * correctly today will drift, and the drift shows up as one client disagreeing with another
     * about what was announced — which is exactly what `SUPPORT-002` built a single reader to
     * prevent in the first place.
     */
    #[Test]
    public function test_both_readers_call_the_shared_predicate_rather_than_their_own_copy(): void
    {
        $readers = [
            'app/Support/Control/MaintenanceAnnouncements.php',
            'app/Support/Help/MerchantAnnouncements.php',
        ];

        foreach ($readers as $reader) {
            $source = $this->sourceWithoutComments(base_path($reader));

            $this->assertStringContainsString('AnnouncementAudience::readerContext(', $source,
                $reader . ' does not call the shared reader predicate. Two copies of the audience '
                . 'rule drift, and the drift is one client disagreeing with another about what the '
                . 'platform announced.');

            $this->assertStringContainsString('AnnouncementAudience::reaches(', $source,
                $reader . ' does not call the shared audience match.');
        }
    }

    /** AND THE TABLE'S ONLY OTHER READERS ARE THE OPERATOR'S OWN, so the list of three is complete. */
    #[Test]
    public function test_no_other_first_party_file_reads_the_announcement_table(): void
    {
        $declared = [
            // the three merchant doors' two readers
            'app/Support/Control/MaintenanceAnnouncements.php',
            'app/Support/Help/MerchantAnnouncements.php',
            // the operator's own two, which read every audience BY DESIGN: the operator wrote the
            // announcements and `PlatformMaintenanceController` resolves no store at all (its own
            // docblock records that `getCurrentStore()` answers a hardcoded 1 for a super admin).
            'app/Models/PlatformMaintenanceAnnouncement.php',
            'app/Http/Controllers/PlatformMaintenanceController.php',
        ];

        $found = [];

        foreach (['app', 'routes'] as $tree) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($tree), \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
                $source = $this->sourceWithoutComments($file->getPathname());

                if (str_contains($source, 'platform_maintenance_announcements')
                    || str_contains($source, 'PlatformMaintenanceAnnouncement::')) {
                    $found[] = $relative;
                }
            }
        }

        $undeclared = array_values(array_diff(array_unique($found), $declared));

        $this->assertSame([], $undeclared,
            'A file reads the announcement table and is not in this test\'s declared list: '
            . implode(', ', $undeclared) . '. Every reader has to ask the audience question, and a '
            . 'new one that does not is a targeted announcement reaching the whole platform. Add it '
            . 'to the list AND to the predicate -- not to the list alone.');
    }
}
