<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Shipping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `P04-RET-01` RESIDUAL — THE THIRTEENTH READER OF `orders.delivery_id`.
 * =================================================================================================
 *
 * Owner Decision 10, 2026-12-05, in its own clause and ordered BEFORE the return window itself:
 * *"Correct the `delivery_id` tenant-ownership validation before introducing any new dependency on
 * delivery settings."*
 *
 * That clause was discharged for the TWELVE order writers
 * ({@see \App\Support\Shipping\OrderShippingMethod::idForStore()}) and the TWO storefront API
 * readers (`::shippingClassForStore()`). `Order::getDeliveredImageAttribute()` is the thirteenth
 * reader and the sweep did not reach it, which is CLAUDE.md's census lesson in miniature: the sweep
 * was keyed on the ASSIGNMENT (`$order->delivery_id = …`) and on the two handlers an earlier commit
 * had named, so an ACCESSOR on the model never appeared in it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A RESIDUAL AND NOT A FINDING, STATED SO NOBODY CLAIMS A DISCLOSURE THAT WAS NOT THERE
 * -------------------------------------------------------------------------------------------------
 *
 * The read was wrong twice over — no store predicate, and the wrong table, since `orders.delivery_id`
 * is a `shipping_methods` id while `Shipping` is `shippings` — and its result was **discarded**:
 * `shippings` declares no `image_path` column and `Shipping` appends no attribute, so
 * `$Shipping->image_path` was always null and the accessor always answered `''`. Both halves are
 * asserted below as the PREMISE of this file, because a claim that the fix is inert is worth exactly
 * as much as the measurement behind it.
 *
 * `delivered_image` reaches `$order_array['delivery']` on EVERY order payload
 * (`Order::order_detail()`), which is the merchant screen, the shipped Flutter admin app and the
 * shopper's own storefront order page — so the day somebody adds an `image_path` column to
 * `shippings`, an unfixed accessor becomes a cross-tenant disclosure on all three at once, with no
 * code change to review. **That is what this slice buys.**
 *
 * -------------------------------------------------------------------------------------------------
 * THE ASSERTION IS THE EMITTED SQL, BECAUSE THE TWO READINGS CANNOT BE TOLD APART BY THE ANSWER
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md's ninth way a test passes for the wrong reason: *"The test cannot tell the two readings
 * apart."* With no `image_path` column the scoped read and the unscoped one BOTH answer `''`, so a
 * value assertion would hold whether or not the fix is present — and a mutation reverting it would
 * be reported as surviving. What differs is the STATEMENT, so that is what is measured: the query
 * log is captured and the `shippings` read must carry a `store_id` predicate. Reverting the one line
 * to `Shipping::find()` reddens `test_the_read_against_shippings_carries_a_store_predicate`, which
 * is the only case here that can fail for the right reason.
 */
class DeliveredImageIsScopedToTheOrdersStoreTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 81;
    private const STORE_B = 82;

    /* ───────────────────────────────────────────────────────────────── THE TWO PREMISES */

    public function test_shippings_declares_no_image_path_so_the_old_read_discarded_its_own_answer(): void
    {
        /*
         * The premise of this whole file's "inert" claim. If this ever fails — somebody added the
         * column — then the accessor WAS a live cross-tenant disclosure for as long as both were
         * true, and this file's header must be rewritten rather than this case relaxed.
         */
        $this->assertTrue(Schema::hasTable('shippings'));
        $this->assertFalse(
            Schema::hasColumn('shippings', 'image_path'),
            'shippings now has an image_path column. The accessor is no longer inert, so re-read '
            . 'this file\'s header: the claim that the unfixed read discarded its answer is void.'
        );

        $this->assertSame(
            ['id', 'name', 'description', 'slug', 'store_id', 'created_at', 'updated_at'],
            array_values(Schema::getColumnListing('shippings')),
            'the shippings columns moved; the header quotes this list'
        );
    }

    public function test_shipping_is_in_no_scoped_models_list_so_nothing_predicates_it_for_free(): void
    {
        /*
         * The premise that makes the fix necessary rather than belt-and-braces. CLAUDE.md:
         * `StoreScope::isActiveFor()` short-circuits for a model absent from
         * `config/tenancy.php`'s `scoped_models`, so `Shipping::find()` adds no predicate for ANY
         * principal — and `getGlobalScopes()` is NOT the question to ask, which is why this reads
         * the config.
         */
        $this->assertNotContains(
            Shipping::class,
            (array) config('tenancy.scoped_models'),
            'Shipping is now a scoped model, so re-read the header: the global scope may be '
            . 'supplying what this fix supplies'
        );
    }

    /* ────────────────────────────────────────────────── THE ASSERTION THAT CAN ACTUALLY FAIL */

    public function test_the_read_against_shippings_carries_a_store_predicate(): void
    {
        $order = $this->makeOrder(self::STORE_A, 7);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $answer = $order->delivered_image;

        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $againstShippings = array_values(array_filter(
            $log,
            fn (array $entry) => str_contains(strtolower((string) $entry['query']), '"shippings"')
                || str_contains(strtolower((string) $entry['query']), '`shippings`')
                || str_contains(strtolower((string) $entry['query']), ' shippings ')
        ));

        /* THE READ REALLY HAPPENED. Without this the predicate assertion below is satisfied by a
           query log containing nothing at all — the vacuous shape CLAUDE.md names second. */
        $this->assertNotEmpty(
            $againstShippings,
            'the accessor issued no statement against `shippings`, so the predicate assertion '
            . 'below would hold vacuously. Statements seen: '
            . implode(' | ', array_column($log, 'query'))
        );

        foreach ($againstShippings as $entry) {
            $this->assertStringContainsString(
                'store_id',
                (string) $entry['query'],
                'the `shippings` read carries no store predicate, so it reaches every tenant: '
                . $entry['query']
            );
        }

        $this->assertSame('', $answer, 'the answer is unchanged by the fix, which is the point');
    }

    public function test_a_foreign_shipping_row_whose_id_matches_is_not_resolved(): void
    {
        /*
         * The behavioural half, asserted on the RESOLVED ROW rather than on the accessor's string —
         * because with no `image_path` column the string is `''` either way and the case would
         * otherwise be the one CLAUDE.md's ninth trap describes. The shared predicate is what the
         * accessor now calls, so this is the same question the accessor asks.
         */
        $foreign = Shipping::forceCreate([
            'name' => 'Store B express',
            'description' => 'another tenant\'s shipping class',
            'slug' => 'store-b-express',
            'store_id' => self::STORE_B,
        ]);

        /* THE PREMISE: the row is really there and is really store B's, read raw because `Shipping`
           is `Cachable` and CLAUDE.md records three measured false readings from a stale row. */
        $raw = DB::table('shippings')->where('id', $foreign->id)->first();
        $this->assertSame(self::STORE_B, (int) $raw->store_id);

        $this->assertNull(
            \App\Support\Shipping\OrderShippingMethod::shippingClassForStore($foreign->id, self::STORE_A),
            'store A resolved store B\'s shipping class'
        );

        /* AND STORE B CAN STILL RESOLVE ITS OWN — without this the case above passes against a
           predicate that refuses everybody. */
        $this->assertSame(
            $foreign->id,
            \App\Support\Shipping\OrderShippingMethod::shippingClassForStore($foreign->id, self::STORE_B)?->id
        );
    }

    public function test_an_order_with_no_carrier_issues_no_read_at_all(): void
    {
        $order = $this->makeOrder(self::STORE_A, \App\Support\Shipping\OrderShippingMethod::NO_CARRIER);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertSame('', $order->delivered_image);

        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(
            [],
            array_values(array_filter(
                $log,
                fn (array $entry) => str_contains(strtolower((string) $entry['query']), 'shippings')
            )),
            'a carrier-less order still queried `shippings`'
        );
    }

    /* ─────────────────────────────────────────────────────────────────────────── FIXTURE */

    private function makeOrder(int $storeId, int $deliveryId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 1, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
            ]),
            'product_id' => '101',
            'final_price' => 10, 'product_price' => 10, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 4,
            'delivery_id' => $deliveryId,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
