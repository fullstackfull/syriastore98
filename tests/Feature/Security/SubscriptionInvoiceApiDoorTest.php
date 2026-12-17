<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\SubscriptionInvoiceApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * `SAAS-001` — WHO MAY READ THE SUBSCRIPTION INVOICES FROM THE PHONE, AND THAT A GET MINTS NONE.
 * =================================================================================================
 *
 * `GET api/admin/subscription-invoices` (list) and `GET api/admin/subscription-invoice?number=`
 * (one in full) are the admin-API doors onto {@see \App\Support\Saas\SubscriptionInvoices}, the
 * immutable repository the web billing screen ({@see \App\Http\Controllers\SubscriptionController})
 * has read since `SAAS-001`. This file asks the questions only an HTTP test can — *who gets through
 * `custom.auth`, whose invoices a principal resolves, that a GET writes nothing, and that the money
 * an invoice intrinsically carries reaches the owner and no one else* — because a `Customer`'s and a
 * `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - list   verdict {@see test_a_staff_member_without_manage_plan_is_refused}
 *            owner   {@see test_the_owning_merchant_lists_their_own_invoices}
 *            tenancy {@see test_a_foreign_merchant_lists_only_their_own_invoices}
 *   - single verdict {@see test_a_staff_member_without_manage_plan_is_refused_on_the_single_door}
 *            owner   {@see test_the_owning_merchant_opens_one_invoice_in_full}
 *            tenancy {@see test_a_foreign_merchant_cannot_open_this_merchants_invoice}
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 */
class SubscriptionInvoiceApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;   // type admin, tenant root, holds Manage Plan
    private const MERCHANT_B = 8;   // type admin, tenant root, holds Manage Plan (other tenant)
    private const STAFF_A = 10;     // staff of A, NO role
    private const STAFF_A_PLAN = 13; // staff of A, holds Manage Plan
    private const OPERATOR = 9;     // super admin

    private const LIST_URI = '/api/admin/subscription-invoices';
    private const SHOW_URI = '/api/admin/subscription-invoice';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- list: the census legs ------------------------------------------------------------------

    public function test_the_owning_merchant_lists_their_own_invoices(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');
        $this->invoice('SS-2026-000002', self::MERCHANT_A, self::STORE_A, 50, 0, 50, '2026-03-01 10:00:00');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);
        $this->assertCount(2, $response->json('data.invoices'));

        /* Newest issued first. */
        $this->assertSame('SS-2026-000002', $response->json('data.invoices.0.number'));
        $this->assertSame('SS-2026-000001', $response->json('data.invoices.1.number'));
    }

    public function test_a_staff_member_without_manage_plan_is_refused(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.invoices'), 'a refusal carries no invoices');
    }

    public function test_a_foreign_merchant_lists_only_their_own_invoices(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        /* A valid token for a REAL merchant of another tenant. The owner predicate lives in the
           service and is keyed on the principal's own tenant root, so merchant B lists THEIR invoices
           — none — and never merchant A's. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertCount(0, $response->json('data.invoices'));
    }

    // ---- single: the census legs ----------------------------------------------------------------

    public function test_the_owning_merchant_opens_one_invoice_in_full(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::SHOW_URI . '?number=SS-2026-000001');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.invoice.number', 'SS-2026-000001');
        /* The full row carries the issuer identity the list row omits. */
        $response->assertJsonPath('data.invoice.issuer_name', 'Store Syria');
        $this->assertArrayHasKey('tax_note', $response->json('data.invoice'));
        $this->assertArrayHasKey('merchant_email', $response->json('data.invoice'));
    }

    public function test_a_staff_member_without_manage_plan_is_refused_on_the_single_door(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::SHOW_URI . '?number=SS-2026-000001');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.invoice'), 'a refusal carries no invoice');
    }

    public function test_a_foreign_merchant_cannot_open_this_merchants_invoice(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        /* Merchant B names merchant A's real invoice number. The service's owner predicate answers
           null for a number that is not in B's account, and the door reports `not_found` rather than
           leaking that the document exists in another tenant. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::SHOW_URI . '?number=SS-2026-000001');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.invoice'));
    }

    // ---- staff holding the permission reads the MERCHANT's invoices -----------------------------

    public function test_a_staff_member_with_manage_plan_reads_their_merchants_invoices(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        /* The subject is the tenant root (`creatorId()`), so a staff member of merchant A holding
           `Manage Plan` reads merchant A's invoices, not a blank set of their own. */
        $response = $this->bearer(User::find(self::STAFF_A_PLAN))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
        $this->assertSame('SS-2026-000001', $response->json('data.invoices.0.number'));
    }

    // ---- the operator: lists their own, is sent to Store 360 for one ----------------------------

    public function test_the_operator_lists_their_own_empty_set(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        /* The operator passes the permission gate (operator-first), and `creatorId()` resolves to
           their OWN row — an empty set, never merchant A's. The web index behaves identically. */
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
    }

    public function test_the_operator_is_refused_on_the_single_door_and_sent_to_store_360(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        /* A merchant invoice is read from that merchant's own account; the operator reads it through
           Store 360, exactly as the web `invoice()` refuses. A null read would otherwise look like
           "no such invoice". */
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::SHOW_URI . '?number=SS-2026-000001');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'operator_use_store_360');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant token alone proves nothing -------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);

        $response = $this->bearer($customer)->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- a GET mints no document ----------------------------------------------------------------

    public function test_a_get_issues_no_invoice_for_an_uninvoiced_payment(): void
    {
        /* A settled plan payment with NO invoice row. The web billing page would backfill one on
           render (`issueMissing: true`); this GET passes `issueMissing: false`, so it reads zero and
           writes nothing. A read that mints a financial document is the thing this asserts against. */
        DB::table('plan_orders')->insert([
            'order_id' => 'PO-UNINVOICED-1', 'plan_name' => 'Pro', 'plan_id' => 1,
            'price' => 100, 'price_currency' => 'USD', 'txn_id' => 'TXN-1',
            'payment_status' => 'succeeded', 'user_id' => self::MERCHANT_A,
            'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $before = DB::table('plan_invoices')->count();

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::LIST_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame($before, DB::table('plan_invoices')->count(),
            'a GET must not mint an invoice — issueMissing is false on this door');
        $this->assertSame(0, DB::table('plan_invoices')->count());
    }

    public function test_an_unknown_number_is_not_found(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::SHOW_URI . '?number=SS-2026-999999');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
    }

    public function test_a_missing_number_is_not_found(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::SHOW_URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
    }

    // ---- the money reaches the owner, to two exact places ---------------------------------------

    public function test_the_invoice_carries_its_money_to_the_owner_as_two_place_strings(): void
    {
        $this->invoice('SS-2026-000001', self::MERCHANT_A, self::STORE_A, 100, 10, 90, '2026-02-01 10:00:00');

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::LIST_URI);
        $response->assertOk();

        $row = $response->json('data.invoices.0');
        /* An invoice is a statement: each figure is quoted to exactly two places, as a string, so the
           document reads identically on every storage driver. */
        $this->assertSame('100.00', $row['gross_amount']);
        $this->assertSame('10.00', $row['discount_amount']);
        $this->assertSame('90.00', $row['net_amount']);
        $this->assertSame('USD', $row['currency_code']);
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
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* Staff of store A, created_by the merchant, holding NO role. */
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* Staff of store A holding the Manage Plan role — reads merchant A's invoices. */
                'id' => self::STAFF_A_PLAN, 'name' => 'Staff A Plan', 'email' => 'staff-plan@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* The platform operator. The operator-first limb lets them past the permission gate;
                   their `creatorId()` is their own row, an empty invoice set. */
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => self::permission(), 'display_name' => self::permission(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::STAFF_A_PLAN, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            [
                'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
                'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STORE_B, 'name' => 'Store B', 'email' => 'store-b@example.test',
                'theme_id' => '1', 'slug' => 'store-b', 'created_by' => self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        (new User())->flushCache();
    }

    private static function permission(): string
    {
        return SubscriptionInvoiceApiController::PERMISSION;
    }

    /**
     * An issued invoice for the given owner. `issued_at` sets the newest-first ordering. Money is
     * stored as the schema's DECIMAL(15,2); the door re-formats it to a two-place string regardless.
     */
    private function invoice(
        string $number,
        int $userId,
        int $storeId,
        float $gross,
        float $discount,
        float $net,
        string $issuedAt
    ): void {
        static $planOrderId = 9000;
        $planOrderId++;

        DB::table('plan_invoices')->insert([
            'number' => $number,
            'plan_order_id' => $planOrderId,
            'user_id' => $userId,
            'store_id' => $storeId,
            'merchant_name' => 'Merchant',
            'merchant_email' => 'merchant@example.test',
            'issuer_name' => 'Store Syria',
            'issuer_detail' => null,
            'plan_id' => 1,
            'plan_name' => 'Pro',
            'plan_duration' => 'Month',
            'currency_code' => 'USD',
            'gross_amount' => $gross,
            'discount_amount' => $discount,
            'net_amount' => $net,
            'coupon_code' => null,
            'period_start' => '2026-02-01',
            'period_end' => '2026-03-01',
            'payment_type' => 'stripe',
            'payment_status' => 'succeeded',
            'tax_note' => null,
            'issued_at' => $issuedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
