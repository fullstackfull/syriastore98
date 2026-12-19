<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SAAS-001` — THE SHAPE REPO B PARSES FOR THE SUBSCRIPTION INVOICES, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/subscription-invoices` (list) and `GET api/admin/subscription-invoice?number=`
 * (one in full) are new, so nothing is installed against them yet — which is exactly when the
 * contract is worth pinning. The admin app reads keys through helpers that do not throw on a missing
 * one, so a server-side rename yields a ZERO, an empty list or a NULL rather than an error: a
 * merchant would be shown an invoice with a blank figure, reading as "paid nothing". This file holds
 * both envelopes so a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE LIST ENVELOPE** — `invoices`, `total`; each row's documented keys.
 *   2. **THE SINGLE ENVELOPE** — `invoice`, with the full-row keys the list row omits.
 *   3. **THE MONEY IS PRESENT AND A TWO-PLACE STRING.** Unlike the catalogue/PII doors, an invoice
 *      intrinsically carries money — the contract here is that it DOES, exactly, so a change that
 *      drops or re-types a figure reddens this file.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 */
class Saas001SubscriptionInvoicesApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const LIST_URI = '/api/admin/subscription-invoices';
    private const SHOW_URI = '/api/admin/subscription-invoice';

    /** The list-row keys repo B reads. A rename of any one reddens this file. */
    private const SUMMARY_KEYS = [
        'number', 'plan_name', 'plan_duration', 'currency_code', 'gross_amount', 'discount_amount',
        'net_amount', 'coupon_code', 'period_start', 'period_end', 'payment_type', 'payment_status',
        'issued_at',
    ];

    /** The extra keys a full (single) invoice carries beyond the summary. */
    private const FULL_EXTRA_KEYS = [
        'plan_id', 'merchant_name', 'merchant_email', 'issuer_name', 'issuer_detail', 'tax_note',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_list_envelope_carries_every_key_the_app_reads(): void
    {
        $this->invoice('SS-2026-000001');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        $this->assertTrue(array_key_exists('invoices', $response->json('data')));
        $this->assertTrue(array_key_exists('total', $response->json('data')));
        $this->assertIsArray($response->json('data.invoices'));
        $this->assertIsInt($response->json('data.total'));

        $row = $response->json('data.invoices.0');
        $this->assertIsArray($row, 'the invoices list carries at least one row');
        $this->assertSame(self::SUMMARY_KEYS, array_keys($row), 'a list row is exactly the documented keys');
    }

    public function test_the_money_is_present_as_a_two_place_string(): void
    {
        $this->invoice('SS-2026-000001');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::LIST_URI);
        $response->assertOk();

        $row = $response->json('data.invoices.0');
        /* An invoice is a statement: each figure is a string quoted to exactly two places, so the
           client renders a figure rather than a driver-dependent float. A change that drops or
           re-types any of these reddens CI, because the app shows money off them. */
        foreach (['gross_amount', 'discount_amount', 'net_amount'] as $money) {
            $this->assertIsString($row[$money], "`$money` must be a string the app can render");
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $row[$money],
                "`$money` must be quoted to exactly two places");
        }
        $this->assertSame('150.00', $row['gross_amount']);
        $this->assertSame('25.00', $row['discount_amount']);
        $this->assertSame('125.00', $row['net_amount']);
        $this->assertIsString($row['currency_code']);
    }

    public function test_the_single_envelope_carries_the_full_row(): void
    {
        $this->invoice('SS-2026-000001');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::SHOW_URI . '?number=SS-2026-000001');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertTrue(array_key_exists('invoice', $response->json('data')));

        $invoice = $response->json('data.invoice');
        $this->assertIsArray($invoice);

        foreach (array_merge(self::SUMMARY_KEYS, self::FULL_EXTRA_KEYS) as $key) {
            $this->assertArrayHasKey($key, $invoice, "the full invoice is missing `$key`");
        }
        $this->assertSame('SS-2026-000001', $invoice['number']);
        $this->assertIsString($invoice['issuer_name']);
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => \App\Http\Controllers\Api\SubscriptionInvoiceApiController::PERMISSION,
            'display_name' => \App\Http\Controllers\Api\SubscriptionInvoiceApiController::PERMISSION,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            'role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class,
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
            'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function invoice(string $number): void
    {
        DB::table('plan_invoices')->insert([
            'number' => $number,
            'plan_order_id' => 9001,
            'user_id' => self::MERCHANT_A,
            'store_id' => self::STORE_A,
            'merchant_name' => 'Merchant',
            'merchant_email' => 'merchant@example.test',
            'issuer_name' => 'Store Syria',
            'issuer_detail' => null,
            'plan_id' => 1,
            'plan_name' => 'Pro',
            'plan_duration' => 'Month',
            'currency_code' => 'USD',
            'gross_amount' => 150,
            'discount_amount' => 25,
            'net_amount' => 125,
            'coupon_code' => null,
            'period_start' => '2026-02-01',
            'period_end' => '2026-03-01',
            'payment_type' => 'stripe',
            'payment_status' => 'succeeded',
            'tax_note' => null,
            'issued_at' => '2026-02-01 10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
