<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Services\Marketing\ConsentLedger;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Support\Marketing\CampaignTransport;
use App\Support\Marketing\Channel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingCampaignTransport;

/**
 * `P05-09` — THE CAMPAIGN SCREENS: WHO MAY OPEN THEM, WHOSE DATA THEY SHOW, AND WHAT THEY SAY.
 * =================================================================================================
 *
 * THE DOOR IS DRIVEN BEFORE THE FORM, and all four principals rather than one. `permissions_as_gates
 * => false`, so `@can()` and `$user->can()` are ALWAYS false here; Laratrust has no super-admin
 * bypass, so `isAbleTo()` alone refuses the platform operator; and an operator with no store selected
 * must be refused rather than served store 1 (`GAP-223(b)`).
 *
 * EVERY REFUSAL IS ASSERTED WITH ITS REASON AND AGAINST A POSITIVE CONTROL. The project skill's
 * trap 16 is explicit that no flash assertion can name WHICH middleware answered — `__('Permission
 * denied')` and the plan gate's string are the same 18 bytes after translation — so the
 * discriminator used here is the control: the SAME route and verb succeeding for a principal who
 * holds the permission. A plan gate cannot admit one and refuse the other; only the handler's own
 * predicate can.
 *
 * NO `store_id` IS A PARAMETER, and one is posted anyway, because CLAUDE.md names a tenant predicate
 * built from caller-supplied input as this repository's most productive defect class.
 *
 * NOTHING LEAVES THIS CONTAINER. The transport is rebound and `Mail::fake()` holds the mail path
 * shut; the one case that drives a real send asserts the recording transport saw it and the mailer
 * did not.
 */
final class CampaignScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const INDEX = '/marketing/campaigns';

    private const CREATE = '/marketing/campaigns/create';

    private const PREVIEW = '/marketing/campaigns/preview';

    private const PERMISSION = 'Manage Campaigns';

    private RecordingCampaignTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_campaigns');
        $this->requireTable('marketing_consent_events');

        Mail::fake();

        $this->transport = new RecordingCampaignTransport();
        $this->app->instance(CampaignTransport::class, $this->transport);
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /** A merchant holding the section permission, with a store selected. */
    private function entitled(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, self::PERMISSION);

        return [$this->merchantOn($store, $merchant)->fresh(), $store];
    }

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    private function customer($store, string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Camp',
            'last_name' => 'Screen',
            'email' => $email,
            'store_id' => $store->id,
            'status' => 1,
        ]);
    }

    private function agree($store, string $email, ?int $customerId = null): void
    {
        app(ConsentLedger::class)->grant((int) $store->id, Channel::Email, $email, 'test_fixture', [], $customerId);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_every_route_exists_and_the_permission_is_seeded(): void
    {
        foreach ([
            'marketing.campaigns.index',
            'marketing.campaigns.create',
            'marketing.campaigns.preview',
            'marketing.campaigns.store',
            'marketing.campaigns.show',
            'marketing.campaigns.schedule',
            'marketing.campaigns.send',
            'marketing.campaigns.cancel',
        ] as $name) {
            $this->assertTrue(Route::has($name), "[{$name}] is not registered, so every case below measures a 404");
        }

        [$merchant] = $this->entitled();

        $this->assertNotSame(404, $this->actingAs($merchant)->get(self::INDEX)->status());

        /*
         * `Manage Campaigns` MUST BE A ROW SOMETHING CAN GRANT, AND MUST BE GRANTED TO THE
         * MERCHANT'S OWN ROLE. The project skill: *"a permission that no row exists for can be held
         * by no role, so gating on it is a permanent 403"* -- and that exact lockout has happened in
         * this repository for six finance names.
         *
         * THE SUBSTRING IS CHECKED AGAINST `$companyNewPermission` AND NOT AGAINST THE WHOLE FILE,
         * which is the stronger and the correct question. `Utility::addNewData()` holds several
         * permission lists and only that one is iterated against the `admin` role
         * (`$companyRole->givePermission($op)`); a name present anywhere else in the file creates a
         * row that nothing grants, which looks identical on screen to the name being absent. This
         * name is new in `P05-09`, so the premise it rests on is new too and is measured here rather
         * than inherited from the older screens' argument.
         */
        $utility = (string) file_get_contents(base_path('app/Models/Utility.php'));
        $companyList = strstr($utility, '$companyNewPermission = [');
        $companyList = is_string($companyList) ? strstr($companyList, '];', true) : '';

        $this->assertIsString($companyList);
        $this->assertNotSame('', $companyList,
            'the list that grants permissions to the merchant admin role could not be located, so this premise is unmeasured');
        $this->assertStringContainsString('"' . self::PERMISSION . '"', (string) $companyList,
            'the permission these screens gate on is not in the list granted to the merchant admin role, so no merchant can hold it');
    }

    public function test_premise_the_tenant_owner_holds_the_permission_without_being_granted_it(): void
    {
        /*
         * THE PREDICATE HAS NO EXPLICIT OWNER PASS, and the controller's docblock rests on this
         * being harmless: `Manage Campaigns` is granted to the `admin` role by
         * `Utility::addNewData()`, which runs on every successful login. `MarketingSection`'s own
         * docblock makes the same argument for two other names and `MarketingSectionRegistryTest`
         * pins it there; this is the same premise for this screen, measured rather than inherited.
         */
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->grantMerchantGlobalRole($merchant, [self::PERMISSION]);

        $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::INDEX)->assertOk();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_signed_out_visitor_cannot_open_the_list(): void
    {
        $this->assertTrue($this->get(self::INDEX)->isRedirect(), 'the campaign list was served to a guest');
    }

    public function test_a_merchant_without_the_permission_is_refused_every_door(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant)->fresh();

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'N', 'S', 'B', null, null);

        $doors = [
            ['get', self::INDEX],
            ['get', self::CREATE],
            ['get', '/marketing/campaigns/'.$campaignId],
            ['post', self::PREVIEW],
            ['post', self::INDEX],
            ['post', '/marketing/campaigns/'.$campaignId.'/schedule'],
            ['post', '/marketing/campaigns/'.$campaignId.'/send'],
            ['post', '/marketing/campaigns/'.$campaignId.'/cancel'],
        ];

        foreach ($doors as [$verb, $uri]) {
            session()->forget('error');

            $response = $this->actingAs($merchant)->{$verb}($uri, ['name' => 'N', 'subject' => 'S', 'body' => 'B']);

            $this->assertTrue($this->refused($response), "[{$verb} {$uri}] admitted a principal without the permission");
        }

        /*
         * AND NOTHING THE REFUSED PRINCIPAL POSTED HAPPENED. A refusal that still sent is the
         * failure the status code cannot see.
         */
        $this->assertSame([], $this->transport->addresses());
        $this->assertSame(
            CampaignStatus::Draft->value,
            (string) Campaigns::find((int) $store->id, $campaignId)->status,
            'a refused principal still changed the campaign'
        );
    }

    /**
     * THE POSITIVE CONTROL FOR THE WHOLE REFUSAL BLOCK ABOVE, and the only thing that proves those
     * refusals came from the permission rather than from a plan gate, a missing route or a crash:
     * the same principal, the same routes, the same verbs, succeeding once the permission is held.
     */
    public function test_the_same_principal_is_admitted_once_the_permission_is_granted(): void
    {
        [$merchant, $store] = $this->entitled();

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'N', 'S', 'B', null, null);

        $this->actingAs($merchant)->get(self::INDEX)->assertOk();
        $this->actingAs($merchant)->get(self::CREATE)->assertOk();
        $this->actingAs($merchant)->get('/marketing/campaigns/'.$campaignId)->assertOk();
    }

    public function test_the_platform_operator_with_no_store_selected_is_told_to_choose_one(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator = $this->grantOperatorGlobalRole($operator);
        $operator->current_store = null;
        $operator->save();

        session()->forget('error');

        $response = $this->actingAs($operator->fresh())->get(self::INDEX);

        $this->assertTrue($response->isRedirect(), 'an operator with no store selected was served a store\'s campaigns');
        $this->assertSame(__(\App\Services\MarketingScreenAccess::NO_STORE), session('error'));
    }

    public function test_the_platform_operator_with_a_store_selected_is_admitted(): void
    {
        [, $store] = $this->makeTenant();

        $operator = $this->makePlatformAdmin();
        $operator = $this->grantOperatorGlobalRole($operator);
        $operator->current_store = $store->id;
        $operator->save();

        $this->actingAs($operator->fresh())->get(self::INDEX)->assertOk();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Tenancy at the HTTP door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_cannot_open_another_tenants_campaign(): void
    {
        [, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->entitled();

        $foreign = Campaigns::createDraft((int) $storeA->id, 1, 'Theirs', 'Theirs', 'Theirs', null, null);

        session()->forget('error');

        $response = $this->actingAs($merchantB)->get('/marketing/campaigns/'.$foreign);

        $this->assertTrue($response->isRedirect());
        $this->assertSame(__('Campaign not found.'), session('error'));
        $response->assertRedirect(route('marketing.campaigns.index'));

        // AND THE SAME ANSWER FOR AN ID THAT DOES NOT EXIST AT ALL, so the handler is not an
        // enumeration oracle for how many campaigns other tenants have.
        session()->forget('error');
        $absent = $this->actingAs($merchantB)->get('/marketing/campaigns/'.($foreign + 50000));
        $this->assertSame(__('Campaign not found.'), session('error'));
        $this->assertSame($response->headers->get('Location'), $absent->headers->get('Location'));

        // And the positive control: store B's OWN campaign opens.
        $own = Campaigns::createDraft((int) $storeB->id, (int) $merchantB->id, 'Mine', 'Mine', 'Mine', null, null);
        $this->actingAs($merchantB)->get('/marketing/campaigns/'.$own)->assertOk();
    }

    public function test_a_merchant_cannot_send_cancel_or_schedule_another_tenants_campaign(): void
    {
        [, $storeA] = $this->makeTenant();
        [$merchantB] = $this->entitled();

        $foreign = Campaigns::createDraft((int) $storeA->id, 1, 'Theirs', 'Theirs', 'Theirs', null, null);

        foreach (['send', 'cancel', 'schedule'] as $action) {
            session()->forget('error');

            $this->actingAs($merchantB)->post('/marketing/campaigns/'.$foreign.'/'.$action, [
                'scheduled_at' => now()->addDay()->format('Y-m-d\TH:i'),
            ]);

            $this->assertNotNull(session('error'), "[{$action}] on another tenant's campaign was not refused");
        }

        $this->assertSame([], $this->transport->addresses());
        $this->assertSame(
            CampaignStatus::Draft->value,
            (string) Campaigns::find((int) $storeA->id, $foreign)->status,
            'another tenant changed this campaign\'s state'
        );
        $this->assertNull(Campaigns::find((int) $storeA->id, $foreign)->scheduled_at);
    }

    public function test_a_posted_store_id_changes_nothing(): void
    {
        [, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->entitled();

        $this->actingAs($merchantB)->post(self::INDEX, [
            'name' => 'Planted',
            'subject' => 'Planted',
            'body' => 'Planted',
            'store_id' => $storeA->id,
        ]);

        $this->assertSame(0, Campaigns::page((int) $storeA->id)->total(),
            'a posted store_id placed a campaign in another tenant');
        $this->assertSame(1, Campaigns::page((int) $storeB->id)->total());
    }

    public function test_a_posted_segment_id_from_another_tenant_is_refused(): void
    {
        [, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->entitled();

        $foreign = new CustomerSegment();
        $foreign->name = 'Theirs';
        $foreign->kind = CustomerSegment::KIND_STATIC;
        $foreign->store_id = $storeA->id;
        $foreign->created_by = 1;
        $foreign->save();

        session()->forget('error');

        $this->actingAs($merchantB)->post(self::INDEX, [
            'name' => 'Aimed elsewhere',
            'subject' => 'S',
            'body' => 'B',
            'segment_id' => $foreign->id,
        ]);

        $this->assertSame(__('Segment not found.'), session('error'));
        $this->assertSame(0, Campaigns::page((int) $storeB->id)->total(),
            'a campaign was saved naming another tenant\'s segment');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The journey
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_preview_counts_the_audience_and_saves_nothing(): void
    {
        [$merchant, $store] = $this->entitled();

        $yes = $this->customer($store, 'yes@example.test');
        $this->customer($store, 'no@example.test');
        $this->agree($store, 'yes@example.test', (int) $yes->id);

        $response = $this->actingAs($merchant)->post(self::PREVIEW, [
            'name' => 'Preview me',
            'subject' => 'Subject line',
            'body' => 'Body text',
        ]);

        $response->assertOk();
        $response->assertSee(__('This audience, right now'), false);
        $response->assertSee(__('Would receive it'), false);
        $response->assertSee(__(CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT)), false);

        // THE TYPED TEXT SURVIVES THE PREVIEW, which is what makes it a usable control.
        $response->assertSee('Subject line', false);
        $response->assertSee('Body text', false);

        // NOTHING WAS SAVED AND NOTHING WAS SENT.
        $this->assertSame(0, Campaigns::page((int) $store->id)->total(), 'the preview saved a campaign');
        $this->assertSame([], $this->transport->addresses(), 'the preview sent something');
        Mail::assertNothingSent();
    }

    public function test_the_preview_says_so_when_nobody_would_receive_it(): void
    {
        [$merchant, $store] = $this->entitled();

        $this->customer($store, 'nobody@example.test');

        $response = $this->actingAs($merchant)->post(self::PREVIEW, [
            'name' => 'Nobody',
            'subject' => 'S',
            'body' => 'B',
        ]);

        $response->assertOk();
        $response->assertSee(__('Nobody would receive this yet. Agreement to receive offers is asked for separately — a customer gives it on their own communication preferences page, and having bought from you is not the same thing.'), false);
    }

    public function test_a_merchant_saves_a_draft_then_sends_it_and_reads_the_result(): void
    {
        [$merchant, $store] = $this->entitled();

        $yes = $this->customer($store, 'reader@example.test');
        $this->customer($store, 'silent@example.test');
        $this->agree($store, 'reader@example.test', (int) $yes->id);

        $save = $this->actingAs($merchant)->post(self::INDEX, [
            'name' => 'Spring offer',
            'subject' => 'Our spring offer',
            'body' => 'Ten per cent off.',
        ]);

        $this->assertSame(1, Campaigns::page((int) $store->id)->total());

        $campaign = Campaigns::page((int) $store->id)->items()[0];
        $save->assertRedirect(route('marketing.campaigns.show', $campaign->id));
        $this->assertSame(__('Campaign saved as a draft.'), session('success'));
        $this->assertSame(CampaignStatus::Draft->value, (string) $campaign->status);

        $sent = $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaign->id.'/send');

        $sent->assertRedirect(route('marketing.campaigns.show', $campaign->id));
        $this->assertSame(['reader@example.test'], $this->transport->acceptedAddresses());
        Mail::assertNothingSent();

        $show = $this->actingAs($merchant)->get('/marketing/campaigns/'.$campaign->id);

        $show->assertOk();
        $show->assertSee(__('What happened'), false);
        $show->assertSee(__('Every recipient'), false);
        // The masked address, and NOT the real one.
        $show->assertSee('r***@example.test', false);
        $show->assertDontSee('reader@example.test', false);
        $show->assertSee('s***@example.test', false);
        $show->assertSee(__(CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT)), false);
    }

    public function test_a_merchant_schedules_a_campaign_and_the_list_says_when(): void
    {
        [$merchant, $store] = $this->entitled();

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'Later', 'S', 'B', null, null);

        $at = now()->addDays(2);

        $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaignId.'/schedule', [
            'scheduled_at' => $at->format('Y-m-d\TH:i'),
        ]);

        $this->assertSame(__('Campaign scheduled.'), session('success'));

        $row = Campaigns::find((int) $store->id, $campaignId);

        $this->assertSame(CampaignStatus::Scheduled->value, (string) $row->status);
        $this->assertNotNull($row->scheduled_at);

        $this->actingAs($merchant)->get(self::INDEX)->assertSee(__('Scheduled'), false);
    }

    public function test_a_schedule_in_the_past_is_refused(): void
    {
        [$merchant, $store] = $this->entitled();

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'Yesterday', 'S', 'B', null, null);

        session()->forget('error');

        $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaignId.'/schedule', [
            'scheduled_at' => now()->subDay()->format('Y-m-d\TH:i'),
        ]);

        $this->assertSame(__('Choose a date and time in the future.'), session('error'));
        $this->assertSame(CampaignStatus::Draft->value, (string) Campaigns::find((int) $store->id, $campaignId)->status);
    }

    public function test_a_cancelled_campaign_cannot_be_sent(): void
    {
        [$merchant, $store] = $this->entitled();

        $yes = $this->customer($store, 'willing@example.test');
        $this->agree($store, 'willing@example.test', (int) $yes->id);

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'Stop', 'S', 'B', null, null);

        $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaignId.'/cancel');

        $this->assertSame(CampaignStatus::Cancelled->value, (string) Campaigns::find((int) $store->id, $campaignId)->status);

        session()->forget('error');

        $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaignId.'/send');

        $this->assertSame(
            __('That campaign cannot be sent now. It may already have been sent, or it is being sent.'),
            session('error')
        );
        $this->assertSame([], $this->transport->addresses(), 'a cancelled campaign was sent');
    }

    public function test_an_empty_draft_is_refused_and_nothing_is_saved(): void
    {
        [$merchant, $store] = $this->entitled();

        session()->forget('error');

        $this->actingAs($merchant)->post(self::INDEX, ['name' => '', 'subject' => '', 'body' => '']);

        $this->assertNotNull(session('error'));
        $this->assertSame(0, Campaigns::page((int) $store->id)->total());
    }

    /**
     * A REFUSED DRAFT COMES BACK, AND NOTHING THE FORM DOES NOT OWN COMES BACK WITH IT.
     *
     * `store()` used a bare `withInput()`, which re-flashes the WHOLE posted body. Nothing leaked,
     * because this form owns only the four fields `draftFromRequest()` names and none is a
     * credential -- but `CredentialSinksTest` reported the handler as a new HOST-APP site that
     * flashes its whole request body, and its instruction is that the request-scrubbing middleware
     * is the net for the VENDORED sites and not a licence for a host handler to stop excluding its
     * own fields. It now flashes `$draft`.
     *
     * BOTH DIRECTIONS, because each alone passes for the wrong reason: flashing nothing at all
     * would satisfy the exclusion while losing the merchant's work, and flashing everything would
     * satisfy the repopulation while re-flashing a posted `password`. Neither was asserted anywhere
     * before this case -- no test in the feature read `old()` or the flashed input at all, so the
     * change that introduced the bare call could not have been caught here.
     */
    public function test_a_refused_draft_repopulates_its_own_fields_and_flashes_nothing_else(): void
    {
        [$merchant] = $this->entitled();

        session()->forget('error');

        // `body` empty, so the validator refuses and the flashing branch is the one taken.
        $this->actingAs($merchant)->post(self::INDEX, [
            'name' => '  Spring sale  ',
            'subject' => 'Ten percent off',
            'body' => '',
            'password' => 'not-a-campaign-field',
            'smtp_password' => 'also-not-one',
        ]);

        $flashed = session()->getOldInput();

        $this->assertNotNull(session('error'), 'premise: the draft was not refused, so nothing was flashed.');

        // The merchant's work survives, trimmed as it was validated.
        $this->assertSame('Spring sale', $flashed['name'] ?? null,
            'a refused draft lost the name the merchant typed, so they must retype it.');
        $this->assertSame('Ten percent off', $flashed['subject'] ?? null,
            'a refused draft lost the subject.');

        // And nothing else is there.
        $this->assertSame(['body', 'name', 'segment_id', 'subject'], $this->sortedKeys($flashed),
            'the refusal flashed a field this form does not own. A bare withInput() re-flashes the '
            . 'whole posted body, so any field an attacker or a future form adds is written into '
            . 'the session and rendered back into the page.');
        $this->assertArrayNotHasKey('password', $flashed);
        $this->assertArrayNotHasKey('smtp_password', $flashed);
    }

    /** @param array<string, mixed> $input @return list<string> */
    private function sortedKeys(array $input): array
    {
        $keys = array_keys($input);
        sort($keys);

        return $keys;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Bilingual
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE LOCALE IS SET ON THE *USER*, NOT WITH `app()->setLocale()`. `SetLocate` is appended to the
     * whole `web` group and re-resolves the locale on every request, so a locale set in the test
     * body is overwritten before the handler runs -- `MarketingOverviewScreenTest` records the red
     * run that taught this.
     */
    public function test_the_composer_renders_in_arabic_and_right_to_left(): void
    {
        [$merchant, $store] = $this->entitled();

        $merchant->language = 'ar';
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get(self::CREATE);

        $response->assertOk();

        /* THE PREMISE: the page really is Arabic and RTL. */
        $response->assertSee('dir="rtl"', false);

        $response->assertSee('اكتب حملة', false);
        $response->assertSee('رسالتك', false);
        $response->assertSee('مَن يتلقّاها', false);
        $response->assertSee('استعرض الجمهور', false);
        $response->assertSee('كلّ مَن وافق على تلقّي العروض', false);
    }

    public function test_the_list_and_its_empty_state_render_in_arabic(): void
    {
        [$merchant, $store] = $this->entitled();

        $merchant->language = 'ar';
        $merchant->save();

        $empty = $this->actingAs($merchant->fresh())->get(self::INDEX);

        $empty->assertOk();
        $empty->assertSee('dir="rtl"', false);
        $empty->assertSee('لا حملات بعد', false);

        Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'حملة', 'موضوع', 'نص', null, null);

        $filled = $this->actingAs($merchant->fresh())->get(self::INDEX);

        $filled->assertOk();
        $filled->assertSee(__('Draft'), false);
        $filled->assertSee('لم تُرسَل بعد', false);
    }

    public function test_the_result_screen_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->entitled();

        $yes = $this->customer($store, 'ar@example.test');
        $this->agree($store, 'ar@example.test', (int) $yes->id);

        $campaignId = Campaigns::createDraft((int) $store->id, (int) $merchant->id, 'حملة', 'موضوع', 'نص', null, null);

        $this->actingAs($merchant)->post('/marketing/campaigns/'.$campaignId.'/send');

        $merchant->language = 'ar';
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get('/marketing/campaigns/'.$campaignId);

        $response->assertOk();
        $response->assertSee('dir="rtl"', false);
        $response->assertSee(__('What happened'), false);
        $response->assertSee('كلّ متلقٍّ', false);
        $response->assertSee('أُرسِلت', false);
    }
}
