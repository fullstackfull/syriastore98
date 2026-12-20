<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\Api\MarketingCampaignApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-camp(a)` — WHO MAY READ THE CAMPAIGNS LIST FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/marketing-campaigns` is the admin-API twin of the web campaigns screen and the
 * sibling of the loyalty/referral doors. This file asks the questions only an HTTP test on the admin
 * API can — who gets through `custom.auth`, which store a principal resolves, that the store is never
 * taken from the request, that the authz has NO tenant-owner pass, and that the door is READ ONLY
 * and carries NO message body.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 */
class MarketingCampaignApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/marketing-campaigns';

    private User $merchantA;
    private User $merchantB;
    private User $ownerNoPermission;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->requireTable('marketing_campaigns');
        $this->requireTable('marketing_campaign_recipients');

        [$merchantA, $storeA] = $this->makeTenant();
        $this->storeA = (int) $storeA->id;
        $this->grantPermission($merchantA, MarketingCampaignApiController::PERMISSION);
        $this->merchantA = User::find($merchantA->id);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->storeB = (int) $storeB->id;
        $this->grantPermission($merchantB, MarketingCampaignApiController::PERMISSION);
        $this->merchantB = User::find($merchantB->id);

        [$ownerNoPermission] = $this->makeTenant();
        $this->ownerNoPermission = User::find($ownerNoPermission->id);

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, MarketingCampaignApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    private function campaign(int $storeId, array $overrides = []): int
    {
        return (int) DB::table('marketing_campaigns')->insertGetId(array_merge([
            'store_id' => $storeId,
            'created_by' => $storeId,
            'name' => 'Spring sale',
            'channel' => 'email',
            'subject' => 'Our spring sale is on',
            'body' => 'SECRET BODY that must not travel on the admin list door.',
            'segment_name_at_send' => 'Regulars',
            'status' => 'sent',
            'eligible_count' => 10,
            'sent_count' => 8,
            'excluded_count' => 2,
            'failed_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    public function test_the_entitled_merchant_reads_their_campaigns_without_the_body(): void
    {
        $this->campaign($this->storeA, ['name' => 'Spring sale', 'status' => 'sent']);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.available', true);
        $response->assertJsonPath('data.campaigns.0.name', 'Spring sale');
        $response->assertJsonPath('data.campaigns.0.status', 'sent');
        $response->assertJsonPath('data.campaigns.0.status_label', 'Sent');
        $this->assertSame(8, $response->json('data.campaigns.0.sent_count'));

        // READ ONLY and body-free: the message body never travels on this door.
        $this->assertStringNotContainsString('SECRET BODY', json_encode($response->json()));
        $this->assertArrayNotHasKey('body', (array) $response->json('data.campaigns.0'));
    }

    public function test_a_staff_member_with_manage_campaigns_is_admitted(): void
    {
        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.available', true);
    }

    public function test_a_staff_member_without_manage_campaigns_is_refused(): void
    {
        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.campaigns'), 'a refusal must carry no campaigns');
    }

    public function test_a_tenant_owner_without_manage_campaigns_is_refused(): void
    {
        $this->assertSame((int) $this->ownerNoPermission->creatorId(), (int) $this->ownerNoPermission->id,
            'premise: the fixture is a tenant owner, so this leg measures the absence of the owner-pass');

        $response = $this->bearer($this->ownerNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_reads_only_their_own_campaigns(): void
    {
        $this->campaign($this->storeA, ['name' => 'Store A only']);

        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame([], $response->json('data.campaigns'), "store B saw store A's campaign");
        $this->assertSame(0, $response->json('data.pagination.total'));
    }

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->campaign($this->storeA);

        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-camp@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-camp@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_read_writes_nothing(): void
    {
        $this->campaign($this->storeA);

        $before = DB::table('marketing_campaigns')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame($before, DB::table('marketing_campaigns')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a campaign — a GET must write nothing');
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
