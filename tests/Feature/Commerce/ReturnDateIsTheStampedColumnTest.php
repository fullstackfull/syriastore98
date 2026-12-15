<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `orders.return_date` — AN ACCESSOR SHADOWED A STAMPED COLUMN, SO "RETURNED ON" PRINTED THE
 * DATE THE ORDER WAS PLACED.
 * =================================================================================================
 *
 * `return_date` is a REAL COLUMN — `$table->date('return_date')->nullable()` in
 * `2024_01_23_061635_create_orders_table.php` — and it is stamped with `now()` at the three sites
 * that record a return:
 *
 *   - `Order::order_status_change()`'s `return` arm, the writer five doors share;
 *   - `Api\DashboardController`'s status door;
 *   - `Api\DeliverySyriaOrderController`'s courier push.
 *
 * It was ALSO in `$appends`, with a `getReturnDateAttribute()` accessor that computed something
 * else entirely: a return WINDOW, from `Shipping::find($this->delivery_id)->return_order_dutation`.
 * In Laravel an accessor wins over a column — `transformModelValue()` asks `hasGetMutator()`
 * BEFORE it looks at casts — and `attributesToArray()` applies it over the column's own value
 * too. So the stamp landed in the database and NOTHING in the product could read it back.
 *
 * What the accessor returned instead, measured rather than reasoned:
 *
 *   1. `Shipping::find($this->delivery_id)` reads the WRONG TABLE. `orders.delivery_id` is a
 *      `shipping_methods` id; `shippings` is a different table with a different id space. It is
 *      also UNSCOPED — `Shipping` is absent from `config/tenancy.php`'s `scoped_models`, so a
 *      matching id reaches any tenant's row.
 *   2. `return_order_dutation` is created by NO MIGRATION ANYWHERE. `shippings` holds
 *      `id, name, description, slug, store_id, timestamps`; `shipping_methods` holds no
 *      return-duration column either. So the attribute is always null, `null * 2` is `0`, and
 *      both branches compute `delivery_date + 0 days`.
 *   3. Both branches are then gated on `$return_date > date('Y-m-d')` — a FUTURE check. A
 *      returned order was delivered in the past, so both fail and the method falls through to its
 *      initialiser: `date('Y-m-d', strtotime($this->order_date))`.
 *
 * The four consumers all label it as the date a return HAPPENED, and all four received the order
 * date: the shopper's own order list (`front_end/pages/order_list_filter.blade.php`, *"Returned
 * on"*), the merchant's customer view (`customer/view.blade.php`, *"Return :"*), the merchant
 * order board (`OrderDataTable`'s `ORDER_STATUS_RETURN` cell) and the Flutter admin app
 * (`Api\DashboardController::ViewOrder` and `Order::order_detail`). The shipped app declares
 * `String? returnDate` in all three of its order models and reads it null-safely, so returning
 * the real column — null when no return happened — breaks no client contract.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS DELIBERATELY NOT DECIDED HERE
 * -------------------------------------------------------------------------------------------------
 * The return WINDOW — how long a shopper has to return an order — was never built: no table has
 * a return-duration column, so it was never configurable and there is no correct value to read.
 * Naming a number is a business decision and is escalated, not invented. This file asserts only
 * that the RECORDED return date is what the product reports, which is a defect fix: three writers
 * stamp it and every consumer labels it as the recorded date.
 */
final class ReturnDateIsTheStampedColumnTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant);
    }

    // =============================================================================================
    //  the defect
    // =============================================================================================

    #[Test]
    public function test_a_stamped_return_date_is_what_the_model_reports(): void
    {
        $order = $this->makeOrder($this->store, [
            'order_date' => '2026-11-01',
            'delivery_date' => '2026-11-15',
            'delivered_status' => 3,
            'return_status' => 1,
        ]);

        // the stamp, written the way the three recording sites write it
        DB::table('orders')->where('id', $order->id)->update(['return_date' => '2026-11-20']);

        $this->assertSame('2026-11-20', (string) DB::table('orders')->where('id', $order->id)->value('return_date'),
            'premise: the column itself holds the stamp.');

        $fresh = Order::find($order->id);

        $this->assertSame('2026-11-20', (string) $fresh->return_date, sprintf(
            'the model reported %s. The order was PLACED on 2026-11-01 and RETURNED on 2026-11-20; '
            . 'an accessor that answers the order date makes every "Returned on" surface print the '
            . 'wrong day, and makes the recorded return date unreadable anywhere in the product.',
            json_encode($fresh->return_date)
        ));
    }

    #[Test]
    public function test_the_stamp_survives_into_array_and_json_output(): void
    {
        // `attributesToArray()` applies a mutator OVER a real column's value, so the array and
        // JSON forms -- which are what the Flutter app and every API consumer receive -- carried
        // the accessor's answer and not the column's.
        $order = $this->makeOrder($this->store, [
            'order_date' => '2026-11-01',
            'delivery_date' => '2026-11-15',
            'delivered_status' => 3,
            'return_status' => 1,
        ]);

        DB::table('orders')->where('id', $order->id)->update(['return_date' => '2026-11-20']);

        $array = Order::find($order->id)->toArray();

        $this->assertArrayHasKey('return_date', $array,
            'the key must not disappear: three Flutter models read `json[\'return_date\']`.');
        $this->assertSame('2026-11-20', (string) $array['return_date'],
            'the array form carried the accessor\'s answer rather than the stamped column.');

        $decoded = json_decode(Order::find($order->id)->toJson(), true);
        $this->assertSame('2026-11-20', (string) $decoded['return_date'],
            'the JSON form is what the shipped app parses.');
    }

    #[Test]
    public function test_an_order_that_was_never_returned_reports_no_return_date(): void
    {
        $order = $this->makeOrder($this->store, [
            'order_date' => '2026-11-01',
            'delivery_date' => '2026-11-15',
            'delivered_status' => 1,   // delivered, not returned
            'return_status' => 0,
        ]);

        $fresh = Order::find($order->id);

        $this->assertNull($fresh->return_date, sprintf(
            'reported %s for an order with no return. A fabricated date here is what let the '
            . 'merchant board and the admin app show a return that never happened; the shipped '
            . 'app declares `String? returnDate` and reads it null-safely.',
            json_encode($fresh->return_date)
        ));

        $this->assertArrayHasKey('return_date', $fresh->toArray(),
            'null, but PRESENT -- removing the key would be the contract change this avoids.');
        $this->assertNull($fresh->toArray()['return_date']);
    }

    #[Test]
    public function test_the_real_writer_stamps_a_date_the_model_can_read_back(): void
    {
        // End to end through `Order::order_status_change()`, the writer five doors share, rather
        // than through a raw update: a fix that only satisfies a hand-written column is not a fix.
        $order = $this->makeOrder($this->store, [
            'order_date' => '2026-11-01',
            'delivery_date' => '2026-11-15',
            'delivered_status' => 1,
            'return_status' => 0,
        ]);

        Order::order_status_change(['order_id' => $order->id, 'order_status' => 'return']);

        $fresh = Order::find($order->id);

        $this->assertSame(3, (int) $fresh->delivered_status, 'premise: the return arm ran.');
        $this->assertSame(1, (int) $fresh->return_status, 'premise: the return arm ran.');

        $this->assertSame(now()->format('Y-m-d'), (string) $fresh->return_date, sprintf(
            'the writer stamped the return and the model reported %s. This is the whole defect in '
            . 'one assertion: the stamp lands and cannot be read back.',
            json_encode($fresh->return_date)
        ));

        // AND IT MUST BE A DATE, NOT A DATETIME. `orders.return_date` is a `date` column, and all
        // three writers assigned `now()` -- a Carbon, which the query builder binds as
        // `'Y-m-d H:i:s'`. MySQL truncates that silently; SQLite keeps the time, so the SAME stamp
        // read back differently on the two engines and the wire format the Flutter app receives
        // depended on which one was serving. SQLite revealed a type mismatch that MySQL papers
        // over -- the reverse of the usual affinity trap, and the reason this assertion is here
        // rather than relaxed to a prefix match.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/',
            (string) DB::table('orders')->where('id', $order->id)->value('return_date'), sprintf(
                'the column holds %s. A time component round-trips differently on MySQL and '
                . 'SQLite; the three writers stamp `now()->toDateString()` for exactly this reason.',
                json_encode(DB::table('orders')->where('id', $order->id)->value('return_date'))
            ));
    }

    // =============================================================================================
    //  premises -- why the old accessor could never have produced a right answer
    // =============================================================================================

    #[Test]
    public function test_no_table_carries_a_return_duration_column(): void
    {
        // The accessor read `return_order_dutation`. If this ever starts failing, somebody has
        // built the return-window feature and the escalated decision has been taken -- at which
        // point the window belongs in its OWN accessor, not over the top of this column.
        foreach (['shippings', 'shipping_methods'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $this->assertFalse(Schema::hasColumn($table, 'return_order_dutation'), sprintf(
                '%s now carries `return_order_dutation`. The return WINDOW was escalated as an '
                . 'owner decision precisely because no table configured it; if it is configured '
                . 'now, add a distinctly-named accessor for the window and leave `return_date` '
                . 'reporting the recorded return.', $table
            ));
        }
    }

    #[Test]
    public function test_return_date_is_a_real_column_and_not_an_appended_attribute(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'return_date'),
            'the premise of the whole file: this is a column, which is why shadowing it lost data.');

        $this->assertNotContains('return_date', (new Order)->getAppends(), sprintf(
            '`return_date` is back in $appends. It is a real column, so it needs no appending; '
            . 'listing it there is what paired it with the accessor that shadowed it.'
        ));
    }
}
