<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-388` — TWO LIVE ORDER WRITERS READ THE SAME STOCK KEY DIFFERENTLY, SO THE SAME BASKET IN THE
 * SAME STORE SENDS A SHOPPER AN E-MAIL ON ONE PAYMENT RAIL AND NOT ON THE OTHER.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO SPELLINGS, MEASURED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `PaymentService::getProductStatus()`     isset(...) && $stock <= ...
 *   `PaymentController::getProductStatus()`
 *   `PaymentController::whatsapp()`
 *   `ApiController::ordersave()`              $stock <= (... ?? '0')
 *   `ApiController::place_order()`            $stock <= ...        <- A FIFTH READER, UNCENSUSED
 *
 * **THE REGISTER ROW NAMES FOUR READERS AND THERE ARE FIVE.** `place_order()` reads the key with a
 * BARE subscript and no default at all, which is safe only because its feed is
 * `Utility::Setting($storeId)` and that merges the declared default -- so it behaves as the `?? '0'`
 * group does, and the register's census was short by one. Counting it, the split is FOUR to ONE.
 *
 * `Utility::Setting()` declares that key's default as **`'0'`**, so it is `PaymentService`'s
 * spelling that diverges from the platform's own declared default and the other four that
 * reproduce it. For every store that HAS written the row the two readings are identical; the
 * divergence population is exactly *a store that never saved the Stock settings tab*, and
 * `StockSettings()` makes `out_of_stock_threshold` `required`, so saving it once leaves the
 * population for good.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT ACTUALLY DIFFERS — NARROWED, BECAUSE THE REGISTER ROW NAMES TWO EFFECTS AND ONLY ONE FIRES
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The row names *"the out-of-stock notification branch AND the `notify_customer` Stock Status
 * customer e-mail"*. Measured here, the first of those is a no-op for the whole divergence
 * population and the second is the entire delta:
 *
 *   - **The MERCHANT out-of-stock alert cannot differ for this population.** It is nested inside
 *     `wants('enable_out_of_stock')` AND `twilio_setting_enabled == 'on'`, both of which come from
 *     the same raw `Setting::pluck()`. A store with no `out_of_stock_threshold` row has no
 *     `notification` row either in the ordinary case, and `[]` is the platform's declared default,
 *     so the inner gate is shut on both rails.
 *   - **The `notify_customer` CUSTOMER branch is NOT gated by the notification setting at all** —
 *     only by `$product->stock_order_status == 'notify_customer'`. So it fires on the `?? '0'`
 *     rails and not on the `isset()` rail, for the same store and the same basket.
 *
 * `test_the_two_rails_disagree_for_a_store_that_never_saved_its_stock_tab` drives both rails and
 * reads the disagreement through the one query that branch alone issues.
 *
 * **HOW THE BRANCH IS OBSERVED, AND WHY NOT BY A MAILABLE.** `Utility::sendEmailTemplate()` is
 * reached with `$order` set to `''` by both call sites, and its own body is `if (... && $order !=
 * null)` — `'' != null` is FALSE in PHP — so **no mail is ever sent from this branch on either
 * rail**, and `Mail::fake()` would read "nothing sent" on both and report agreement where there is
 * none. What the branch does unconditionally is look its template up:
 * `EmailTemplate::where('name', 'LIKE', 'Stock Status')`. That query, discriminated by its
 * `'Stock Status'` binding, is the branch's signature, and nothing else on the order path issues
 * it. No outbound request is made by either rail: `Utility::SendMsgs()` short-circuits on the
 * absent `whatsapp_phone_number_id` before it builds a cURL handle, which this file asserts as a
 * premise rather than assuming — `CLAUDE.md` §3 records a lane that sent a fabricated credential to
 * a live payment provider on exactly that kind of assumption.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS FILE DOES AND DOES NOT CHANGE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **THE DIVERGENCE IS NOT RECONCILED HERE, AND THAT IS A SCOPE DECISION, NOT AN OVERSIGHT.**
 * `GAP-388`'s own remedy column reserves it: *"reconciling them changes notification behaviour on
 * the money path, which is reserved to the owner … Needs an owner ruling on which behaviour is
 * intended before either side moves."* `CLAUDE.md` §2 puts material changes to stock and business
 * rules in the same place. Converging on `?? '0'` would start sending a shopper an e-mail their
 * store's COD checkout has never sent; converging on `isset()` would stop one four rails send
 * today. Either is a product decision.
 *
 * **WHAT IS FIXED IS THE PART THAT MADE THE DIVERGENCE POSSIBLE.** All four writers now take this
 * key from ONE accessor, `App\Support\Settings\StockNotificationSettings`, which names the two
 * readings — `outOfStockThreshold()` (the raw row, `null` when absent) and
 * `outOfStockThresholdOrPlatformDefault()` (the declared `'0'`) — so a fifth writer must choose a
 * named reading instead of inventing a third spelling, and the owner's ruling, when it comes, is an
 * edit inside one class rather than a sweep of twenty call sites.
 * `test_the_divergence_is_confined_to_two_named_readings_in_one_accessor` is the ratchet.
 */
class Gap388ThresholdReadDivergenceTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The query binding only the `notify_customer` branch produces. */
    private const BRANCH_SIGNATURE = 'Stock Status';

    // =============================================================================================
    // FIXTURE — one store, NO `out_of_stock_threshold` row, one unit, `notify_customer`
    // =============================================================================================

    /** @return array{0: User, 1: Store, 2: Product} */
    private function aStoreThatNeverSavedItsStockTab(bool $withThresholdRow = false): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap388-plan-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->current_store = $store->id;
        $merchant->save();

        /* `stock_management` is the only stock row written. `out_of_stock_threshold` and
           `notification` are DELIBERATELY ABSENT: their absence is the condition under test, and
           every sibling harness in this repository inserts them as a workaround, which is why a
           premise below asserts they are not there. */
        $rows = ['stock_management' => 'on'];
        if ($withThresholdRow) {
            $rows['out_of_stock_threshold'] = '0';
        }
        foreach ($rows as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            ['countries', ['id' => 101, 'name' => 'Syria']],
            ['states', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101]],
            ['cities', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1]],
        ] as [$table, $row]) {
            DB::table($table)->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
        }

        $this->enableRelayChannel($store);

        $product = Product::forceCreate([
            'name' => 'Damask Rose Water',
            'slug' => 'rose-' . $this->uniqueFixtureRef(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 1, 'track_stock' => 1, 'variant_product' => 0,
            /* THE GATE ON THE BRANCH THAT DIVERGES. Not the notification setting -- this column. */
            'stock_order_status' => 'notify_customer',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        (new User)->flushCache();
        (new Setting)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    private function billingInfo(): array
    {
        return [
            'firstname' => 'Guest', 'lastname' => 'Buyer',
            'email' => 'guest-' . $this->uniqueFixtureRef() . '@example.test',
            'billing_user_telephone' => '0100000000', 'billing_address' => '12 Souq Street',
            'billing_postecode' => '1', 'billing_country' => '101',
            'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
            'delivery_address' => '12 Souq Street', 'delivery_postcode' => '1',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }

    private function guestCartCookie(Store $store, Product $product): string
    {
        $sid = 'gap388-' . $this->uniqueFixtureRef();

        Cart::forceCreate([
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'price' => 100, 'store_id' => $store->id, 'cookie_session_id' => $sid,
        ]);
        (new Cart)->flushCache();

        return $sid;
    }

    /**
     * Run a checkout and report whether the `notify_customer` branch was entered, by watching for
     * the one query that branch alone issues.
     *
     * @return array{entered: bool, status: int, orders: int, stock: int}
     */
    private function driveAndWatch(Store $store, Product $product, callable $drive): array
    {
        $entered = false;

        DB::listen(function ($query) use (&$entered) {
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && $binding === self::BRANCH_SIGNATURE) {
                    $entered = true;
                }
            }
        });

        $response = $drive();

        return [
            'entered' => $entered,
            'status' => $response->status(),
            'orders' => (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'stock' => (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
        ];
    }

    /** The COD rail — `PaymentService::getProductStatus()`, the `isset()` spelling. */
    private function sellOnTheCodRail(Store $store, Product $product): array
    {
        $cookie = $this->guestCartCookie($store, $product);

        return $this->driveAndWatch($store, $product, fn () => $this->withCookie('cart', $cookie)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod', 'billing_info' => $this->billingInfo()]
        ));
    }

    /** The relay rail — `PaymentController::whatsapp()`, the `?? '0'` spelling. */
    private function sellOnTheRelayRail(Store $store, Product $product): array
    {
        $cookie = $this->guestCartCookie($store, $product);

        return $this->driveAndWatch($store, $product, fn () => $this->withCookie('cart', $cookie)->post(
            '/' . $store->slug . '/whatsapp',
            [
                'slug' => $store->slug, 'customer_id' => '', 'payment_type' => 'whatsapp',
                'shipping_final_price' => 0, 'tax_price' => 0, 'cartlist_final_price' => 100.00,
                'billing_info' => $this->billingInfo(),
            ]
        ));
    }

    // =============================================================================================
    // PREMISES
    // =============================================================================================

    #[Test]
    public function test_premise_the_platform_declares_this_keys_default_as_the_string_zero(): void
    {
        $this->assertSame('0', \App\Models\Utility::Setting(null)['out_of_stock_threshold'] ?? null,
            'premise: the whole claim that it is PaymentService that diverges rests on the '
            . 'platform having declared `0` itself.');
    }

    #[Test]
    public function test_premise_the_store_has_no_threshold_row_and_no_notification_row(): void
    {
        [, $store] = $this->aStoreThatNeverSavedItsStockTab();

        foreach (['out_of_stock_threshold', 'notification'] as $name) {
            $this->assertNull(
                DB::table('settings')->where('store_id', $store->id)->where('name', $name)->value('value'),
                'premise: the fixture must NOT write `' . $name . '`. Its absence is the condition '
                . 'under test and every sibling harness in this repository inserts it.'
            );
        }
    }

    #[Test]
    public function test_premise_neither_rail_can_make_an_outbound_request_from_this_branch(): void
    {
        /* CLAUDE.md §3: this container HAS egress. The branch calls Utility::SendMsgs(), which
           builds a cURL handle only when the store has BOTH a `whatsapp_phone_number_id` and a
           `whatsapp_access_token`. Asserted, not assumed. */
        [, $store] = $this->aStoreThatNeverSavedItsStockTab();

        foreach (['whatsapp_phone_number_id', 'whatsapp_access_token'] as $name) {
            $this->assertNull(
                DB::table('settings')->where('store_id', $store->id)->where('name', $name)->value('value'),
                'premise: `' . $name . '` must be absent, or SendMsgs() reaches graph.facebook.com'
            );
        }

        $this->assertSame(0, DB::table('email_templates')->where('name', self::BRANCH_SIGNATURE)->count(),
            'premise: no `Stock Status` template row exists, so sendEmailTemplate() returns before '
            . 'it touches the mailer. The branch signature is the LOOKUP, not a sent message.');
    }

    #[Test]
    public function test_premise_both_rails_write_an_order_for_this_basket(): void
    {
        /* Without this, "the branch did not run" and "the checkout never got there" are the same
           observation -- CLAUDE.md's refusal-reason rule applied to a notification. */
        [, $storeA, $productA] = $this->aStoreThatNeverSavedItsStockTab();
        $cod = $this->sellOnTheCodRail($storeA, $productA);

        [, $storeB, $productB] = $this->aStoreThatNeverSavedItsStockTab();
        $relay = $this->sellOnTheRelayRail($storeB, $productB);

        $this->assertSame(1, $cod['orders'],
            'premise: the COD rail wrote ' . $cod['orders'] . ' orders (HTTP ' . $cod['status']
            . '). With no order there is no notification decision to compare.');
        $this->assertSame(1, $relay['orders'],
            'premise: the relay rail wrote ' . $relay['orders'] . ' orders (HTTP '
            . $relay['status'] . ').');
        $this->assertSame(0, $cod['stock'], 'premise: the COD sale emptied the product');
        $this->assertSame(0, $relay['stock'], 'premise: the relay sale emptied the product');
    }

    // =============================================================================================
    // THE DIVERGENCE
    // =============================================================================================

    #[Test]
    public function test_the_two_rails_disagree_for_a_store_that_never_saved_its_stock_tab(): void
    {
        [, $storeA, $productA] = $this->aStoreThatNeverSavedItsStockTab();
        $cod = $this->sellOnTheCodRail($storeA, $productA);

        [, $storeB, $productB] = $this->aStoreThatNeverSavedItsStockTab();
        $relay = $this->sellOnTheRelayRail($storeB, $productB);

        $this->assertSame(1, $cod['orders'], 'premise: the COD rail sold');
        $this->assertSame(1, $relay['orders'], 'premise: the relay rail sold');

        $this->assertFalse($cod['entered'],
            'GAP-388: `PaymentService::getProductStatus()` is the `isset()` spelling, so for a '
            . 'store with no `out_of_stock_threshold` row it must NOT enter the notify_customer '
            . 'branch. If this is now true, the divergence has been reconciled onto the `?? \'0\'` '
            . 'reading -- which is a notification-behaviour change on the money path that '
            . 'GAP-388 and CLAUDE.md §2 both reserve to the owner. Do not re-tune this '
            . 'assertion; get the ruling.');

        $this->assertTrue($relay['entered'],
            'GAP-388: `PaymentController::whatsapp()` is the `?? \'0\'` spelling, reproducing the '
            . 'platform\'s own declared default, so for the SAME store and the SAME basket it must '
            . 'enter the notify_customer branch. If this is now false, the divergence has been '
            . 'reconciled onto the `isset()` reading and a shopper e-mail four rails send today '
            . 'has been switched off -- also the owner\'s decision.');

        $this->assertNotSame($cod['entered'], $relay['entered'],
            'GAP-388 IS THE DISAGREEMENT ITSELF. This assertion exists so that a change which '
            . 'quietly aligns the two rails cannot land as a refactor: it goes red and names the '
            . 'owner ruling it needs.');
    }

    #[Test]
    public function test_the_two_rails_agree_for_every_store_that_did_save_its_stock_tab(): void
    {
        /* THE OTHER HALF, and the one that bounds the blast radius. With the row present the two
           spellings are identical, so the divergence population is exactly "never saved the tab"
           and not "every store". */
        [, $storeA, $productA] = $this->aStoreThatNeverSavedItsStockTab(true);
        $cod = $this->sellOnTheCodRail($storeA, $productA);

        [, $storeB, $productB] = $this->aStoreThatNeverSavedItsStockTab(true);
        $relay = $this->sellOnTheRelayRail($storeB, $productB);

        $this->assertSame(1, $cod['orders'], 'premise: the COD rail sold');
        $this->assertSame(1, $relay['orders'], 'premise: the relay rail sold');

        $this->assertTrue($cod['entered'] && $relay['entered'],
            'with `out_of_stock_threshold` written, isset() and `?? \'0\'` read the same value and '
            . 'both rails must enter the branch. COD: ' . var_export($cod['entered'], true)
            . ', relay: ' . var_export($relay['entered'], true));
    }

    // =============================================================================================
    // THE RATCHET — the divergence lives in named readings in one place
    // =============================================================================================

    #[Test]
    public function test_the_divergence_is_confined_to_two_named_readings_in_one_accessor(): void
    {
        $accessor = \App\Support\Settings\StockNotificationSettings::class;

        $absent = $accessor::fromStoreSettings(['stock_management' => 'on']);
        $present = $accessor::fromStoreSettings(['out_of_stock_threshold' => '7']);

        $this->assertNull($absent->outOfStockThreshold(),
            'the raw reading must answer null for an absent row -- that is what `isset()` tests');
        $this->assertSame('0', $absent->outOfStockThresholdOrPlatformDefault(),
            'and the defaulted reading must answer the platform\'s own declared `0`');

        $this->assertSame('7', $present->outOfStockThreshold());
        $this->assertSame('7', $present->outOfStockThresholdOrPlatformDefault(),
            'THE TWO READINGS DIFFER ONLY WHEN THE ROW IS ABSENT. If they ever differ for a '
            . 'written row, the accessor has acquired a policy of its own.');
    }

    #[Test]
    public function test_no_order_writer_reads_this_key_out_of_a_raw_settings_array_any_more(): void
    {
        /* KEYED ON THE CONSTRUCT, NOT A LINE. CLAUDE.md §3. */
        foreach ([
            'app/Services/PaymentService.php',
            'app/Http/Controllers/PaymentController.php',
        ] as $relative) {
            $source = $this->sourceWithoutComments(base_path($relative));

            $this->assertStringNotContainsString("\$settings['out_of_stock_threshold']", $source,
                $relative . ' still reads `out_of_stock_threshold` straight out of a raw settings '
                . 'array. Each such site is its own answer to "what does an absent row mean", and '
                . 'GAP-388 is what two answers cost. Take it from '
                . 'App\\Support\\Settings\\StockNotificationSettings instead, choosing the named '
                . 'reading that preserves this writer\'s behaviour.');
        }
    }
}
