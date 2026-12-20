<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-camp(a)` — THE SHAPE REPO B WILL PARSE FOR THE CAMPAIGNS SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/marketing-campaigns` is new, so nothing parses it yet — when the contract is worth
 * pinning. The sibling of {@see LoyaltyProgrammeApiContractTest}/{@see ReferralProgrammeApiContractTest}.
 *
 * WHAT IS PINNED: the top-level envelope (`store_id`, `available`, `campaigns`, `pagination`); the
 * per-row keys; that `status` is one of the five machine values and travels alongside a label; that
 * NO message body and NO money travel; and that a refusal carries `data.outcome` and never a 401.
 */
class MarketingCampaignApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const OPERATOR = 9;

    private const URI = '/api/admin/marketing-campaigns';

    private const DATA_KEYS = ['store_id', 'available', 'campaigns', 'pagination'];
    private const ROW_KEYS = [
        'id', 'name', 'subject', 'channel', 'status', 'status_label', 'status_tone',
        'segment_name', 'scheduled_at', 'finished_at',
        'eligible_count', 'sent_count', 'excluded_count', 'failed_count',
    ];
    private const PAGINATION_KEYS = ['total', 'per_page', 'current_page', 'last_page', 'has_more'];
    private const STATUS_VALUES = ['draft', 'scheduled', 'sending', 'sent', 'cancelled'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->requireTable('marketing_campaigns');
        $this->requireTable('marketing_campaign_recipients');
        $this->seedOperatorAndStore();

        DB::table('marketing_campaigns')->insert([
            'store_id' => self::STORE_A, 'created_by' => self::OPERATOR,
            'name' => 'Spring sale', 'channel' => 'email', 'subject' => 'Spring is here',
            'body' => 'SECRET BODY that must not travel.', 'segment_name_at_send' => 'Regulars',
            'status' => 'sent', 'eligible_count' => 10, 'sent_count' => 8, 'excluded_count' => 2,
            'failed_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_envelope_and_row_carry_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        $this->assertSame(self::DATA_KEYS, array_keys($response->json('data')));
        $this->assertTrue($response->json('data.available'));
        $this->assertSame(self::ROW_KEYS, array_keys($response->json('data.campaigns.0')));
        $this->assertSame(self::PAGINATION_KEYS, array_keys($response->json('data.pagination')));

        // Types the client parses.
        $this->assertIsInt($response->json('data.campaigns.0.id'));
        $this->assertIsInt($response->json('data.campaigns.0.sent_count'));
        $this->assertIsString($response->json('data.campaigns.0.status'));
    }

    public function test_status_is_one_of_the_five_machine_values_with_a_label(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        $this->assertContains($response->json('data.campaigns.0.status'), self::STATUS_VALUES);
        $this->assertSame('sent', $response->json('data.campaigns.0.status'));
        // The label is the server's English fallback; the app owns its own translated label from the key.
        $this->assertIsString($response->json('data.campaigns.0.status_label'));
        $this->assertNotSame('', $response->json('data.campaigns.0.status_label'));
    }

    public function test_no_message_body_and_no_money_travel(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        $body = json_encode($response->json());

        // READ ONLY and body-free: the composer's message body stays on the web.
        $this->assertStringNotContainsString('SECRET BODY', $body);
        $this->assertStringNotContainsString('"body"', $body);

        // `max_price` is the envelope constant 0; the counts are integers, not currency.
        $this->assertSame(0, $response->json('max_price'));
        $decoded = $response->json();
        $money = [];
        array_walk_recursive($decoded, static function ($value, $key) use (&$money): void {
            if (is_string($key) && $key !== 'max_price'
                && preg_match('/price|amount|cost|currency|balance/i', $key)) {
                $money[] = $key;
            }
        });
        $this->assertSame([], $money, 'a money-shaped key travelled: ' . implode(', ', $money));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-camp-contract@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::OPERATOR,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedOperatorAndStore(): void
    {
        DB::table('users')->insert([
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-camp@example.test',
            'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-camp@example.test',
            'theme_id' => '1', 'slug' => 'store-a-camp', 'created_by' => self::OPERATOR,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }
}
