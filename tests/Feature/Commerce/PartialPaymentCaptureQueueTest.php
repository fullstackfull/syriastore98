<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Customer;
use App\Models\Product;
use App\Services\GatewayReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `B3` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — A SUCCESSFUL PARTIAL PAYMENT LANDS PERMANENTLY
 * IN THE MERCHANT'S REVIEW QUEUE. **MEASURED AND NAMED, NOT DECIDED.**
 * =================================================================================================
 *
 * `claimGatewayReturn()` sits **above** the partial-payment settlement branch in every handler that
 * has one. That branch settles a balance on an EXISTING order and `return`s — it writes no `Order`
 * — so `OrderObserver::created()` never fires and the capture is never bound. The row therefore
 * stays in `GatewayReference::unreconciled()`, which is the *"captures that produced no order"*
 * queue owner decision **D-29.4** requires, and the merchant **cannot clear it**: `GatewayReference`
 * has no settle method, by that same decision.
 *
 * So every partial payment through a guarded return adds a permanent *"Needs follow-up"* row.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THIS IS MY OWN CLAIM-3 STANDARD TURNED ON MY OWN CHANGE
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `P01-D2`'s slice argued that *a working replay control that breaks a different surface is not a
 * working slice*, and shipped the bind for exactly that reason. This is that defect on a branch the
 * bind cannot reach. The review was right to call it, and right that it is **not a fix**:
 *
 *   - leaving it unbound may be **correct**. A partial payment settled from an unverified gateway
 *     return, against a balance, with no order written, is arguably something a merchant SHOULD
 *     look at — which is what the queue is for.
 *   - binding it to the existing order would assert that this capture produced that order, which
 *     it did not.
 *   - giving `GatewayReference` a way to mark a capture settled is precisely the *"new exceptional
 *     financial authorisation"* D-29.4 reserves to the owner, and
 *     `UnreconciledCaptureReviewTest::test_the_service_still_offers_no_way_to_settle_a_capture`
 *     asserts that absence by name.
 *
 * **SO THIS FILE MEASURES AND PINS. It decides nothing.** The disposition is owner decision `J67`,
 * recorded on `GAP-407` (renumbered from `GAP-403` at integration). If the owner rules, this pin is INVERTED — the same way `J39` inverted two
 * cap-basis pins — rather than deleted, so the behaviour cannot change without the ruling.
 *
 * MEASURED BOTH WAYS by the review and reproduced here: at the durable claim's head a successful
 * easebuzz partial payment leaves `unreconciled($store)` at **1** with **no order written**; at its
 * parent, **0 rows and queue 0**, because nothing claimed at all.
 */
class PartialPaymentCaptureQueueTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const BASKET = 100.00;
    private const OUTSTANDING = 40.00;

    /**
     * THE MEASUREMENT, PINNED.
     *
     * Keyed on the queue and the order count together: "the queue has a row" alone would be
     * satisfied by a return that failed outright, and "no order was written" alone is the ordinary
     * behaviour of this branch.
     */
    public function test_pin_a_settled_partial_payment_leaves_an_unclearable_queue_row(): void
    {
        [$store, $customer] = $this->storeWithPartialPayments();
        $rowId = $this->pendingRow($store, $customer->id);

        $ordersBefore = (int) DB::table('orders')->count();

        $this->assertCount(0, GatewayReference::unreconciled($store->id),
            'PREMISE: the review queue starts empty, or the row below could be the fixture.');

        $state = $this->checkoutState($store, $customer, [
            'partial_payment_type' => 'pending_payment',
            'partial_payment_id' => $rowId,
        ]);

        $this->actingAs($customer, 'customers')
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-easebuzz', [
                'responsecode' => 0,
                'status' => 'success',
            ]);

        /* (1) the branch really was taken: the balance settled and NO order was written. */
        $this->assertSame($ordersBefore, (int) DB::table('orders')->count(),
            'PREMISE: the partial-payment branch writes NO order — that is why the capture is '
            . 'never bound. If an order appeared, this case is driving the ordinary checkout and '
            . 'measures nothing.');

        $settled = DB::table('order_partial_payments')->where('id', $rowId)->first();

        $this->assertNotNull($settled, 'PREMISE: the balance row still exists.');
        $this->assertNotSame('Pending payment', (string) $settled->payment_status,
            'PREMISE: the balance was SETTLED by this return. An unsettled row means the branch '
            . 'refused and the queue row below would be a different fact. Measured status: '
            . (string) $settled->payment_status);

        /* (2) THE MEASUREMENT: the capture is in the queue, with no order, and nothing can clear it. */
        $queue = GatewayReference::unreconciled($store->id);

        $this->assertCount(1, $queue,
            'B3: a SETTLED partial payment leaves exactly one row in GatewayReference::'
            . 'unreconciled() — D-29.4\'s queue for captures that produced NO order. The claim is '
            . 'taken above this branch and the branch writes no Order, so OrderObserver::created() '
            . 'never fires and nothing binds it. This is PINNED, not endorsed: the disposition is '
            . 'owner decision J67 on GAP-407. If this count changes, the ruling has to have '
            . 'happened — invert this pin rather than resync it.');

        $this->assertNull($queue->first()->order_id,
            'and it is unbound, which is what puts it in the queue');

        /* (3) and the merchant has no way to clear it — asserted where it lives, as a capability. */
        $this->assertNotContains('settle', get_class_methods(GatewayReference::class),
            'the merchant cannot clear this row because the SERVICE offers no way to. That is '
            . 'D-29.4 working as intended, and it is also why B3 cannot be fixed without a ruling: '
            . 'adding a settle path is the new exceptional financial authorisation that decision '
            . 'reserves to the owner.');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures — the module, through the production loader
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\Store, 1: Customer} */
    private function storeWithPartialPayments(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'b3-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off',
            /* `module_is_active()` resolves through the STORE OWNER'S PLAN on a slug route. */
            'modules' => 'PartialPayments',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach ([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
            'enable_partial_payment' => 'on',
            'deposit_selection' => 'pay_deposit',
            'deposit_type' => 'percent',
            'deposit_amount' => '10',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        $this->enablePartialPayments();
        $this->migrateModuleTables();

        $customer = Customer::forceCreate([
            'first_name' => 'B', 'last_name' => 'Three',
            'email' => 'b3-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        return [$store, $customer];
    }

    /**
     * The module, enabled through the PRODUCTION loader — an `add_on_managers` row, not a harness
     * poke. Without it no WorkDo module loads in a test run at all, so the branch under test would
     * not exist and this case would pass by never reaching it.
     */
    private function enablePartialPayments(): void
    {
        AddOnManager::create([
            'module' => 'PartialPayments', 'name' => 'Partial Payments',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'partial-payments',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['PartialPayments']);

        $this->assertTrue(\App\Facades\ModuleFacade::has('PartialPayments'),
            'PREMISE: the module is registered with the loader.');
    }

    /** The module's own tables, which `RefreshDatabase` does not create. */
    private function migrateModuleTables(): void
    {
        foreach (glob(base_path('packages/workdo/PartialPayments/src/database/migrations/*.php')) ?: [] as $file) {
            $migration = require $file;

            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }
    }

    private function pendingRow($store, $customerId): int
    {
        return (int) DB::table('order_partial_payments')->insertGetId([
            'order_id' => 'ORD-' . uniqid(),
            'customer_id' => $customerId,
            'payment' => 'Second Payment',
            'payment_type' => '-',
            'order_status' => 'Pending',
            'payment_amount' => self::OUTSTANDING,
            'payment_status' => 'Pending payment',
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function checkoutState($store, Customer $customer, array $overrides = []): array
    {
        return array_merge([
            'slug' => $store->slug,
            'store_id' => $store->id,
            'customer_id' => $customer->id,
            'payment_type' => 'easebuzz',
            'checkout_nonce' => 'nonce-b3-' . uniqid(),
            'shipping_final_price' => 0,
            'tax_price' => 0,
            'cartlist_final_price' => self::OUTSTANDING,
            'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'B', 'lastname' => 'Three', 'email' => 'b3@example.test',
                'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101',
                'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'x', 'delivery_postcode' => '1',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ], $overrides);
    }
}
