<?php

namespace Tests\Feature\Analytics;

use App\Models\Order;
use App\Support\Metrics\GrossMerchandiseValue;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `DATA-007` — «عدم احتساب الطلبات التاريخية كمبيعات جديدة.»
 * *Historical orders must NOT count as new sales.*
 *
 * The owner-approved requirement is a rule about the SALES FIGURES, not about the importer that
 * will one day produce the rows: an `orders` row that does not represent a sale made in the period
 * must not appear in that period's sales figures. There are two such populations and the first one
 * EXISTS TODAY.
 *
 * (1) A REPLACEMENT ORDER, which is one sale written as two rows.
 *     `OrderReplacement::cancelAndReplace()` cancels the original and creates a second `orders` row whose
 *     every economic value is COPIED from it — `final_price`, `tax_price`, `delivery_price`, the
 *     line json — stamped `replaced_order_id = <original>`. The original keeps its `final_price`
 *     and becomes `delivered_status = 2`.
 *     `GrossMerchandiseValue` defaults to `includeCancelled = true`, so both rows are summed and
 *     the merchant's gross merchandise value reports the sale TWICE. Measured before this change:
 *     `replaced_order_id` appeared in **zero** files under `app/Support/Metrics/` and
 *     `app/Support/Analytics/`, so no figure anywhere excluded it.
 *     It is not the cancellations flag in disguise. Turning cancellations off drops the original
 *     and keeps the replacement, which is right; the defect is that with cancellations INCLUDED —
 *     the default, and the conventional GMV reading — a reissue inflates demand by its own value
 *     every time an address is corrected.
 *
 * (2) AN IMPORTED HISTORICAL ORDER, which `DATA-005` asks for and nothing writes yet.
 *     `Order::SOURCE_IMPORT` is the provenance a historical importer stamps. The rule is enforced
 *     BEFORE the importer exists, deliberately and in that order: the `order_source` migration's
 *     own docblock records why a writer that is not stamped silently claims a provenance nobody
 *     established, and the same argument says a figure that cannot exclude an import must not be
 *     given one to count.
 *
 * WHY THIS IS A PREDICATE ON THE METRIC AND NOT A FILTER AT EACH SURFACE.
 * `Metric::newSales()` is the one place the rule lives, so a metric either asks for new sales or
 * asks for every row and says which. A per-surface filter would have to be remembered by every
 * future reader of the `orders` table, and `EveryMetricProducerTakesItsScopeTest` shows what that
 * costs: the scope predicate needed a test to stay applied, and so does this one.
 */
class SalesFiguresExcludeOrdersThatAreNotNewSalesTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** GMV for one store, over all time, with the DEFAULT cancellations choice. */
    private function gmv(int $storeId): float
    {
        return (new GrossMerchandiseValue)
            ->for(MetricScope::store($storeId), MetricWindow::allTime())
            ->totalIn('USD');
    }

    /**
     * THE LIVE DEFECT: ONE SALE, TWO ROWS, COUNTED TWICE.
     *
     * The fixture is the exact shape `OrderReplacement::cancelAndReplace()` leaves behind rather than a
     * call to it, because that service needs a paid-state, stock-evidence and lock gauntlet to
     * reach its `Order::create` and this test is about the FIGURE, not about the gate. The two
     * properties that matter are copied verbatim from its `Order::create` block: the economic
     * values are the original's, and `replaced_order_id` names the original.
     */
    public function test_a_replacement_order_does_not_count_the_same_sale_a_second_time(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $original = $this->makeOrder($store, ['final_price' => 250.00]);

        /* What `order_status_change(['order_status' => 'cancel'])` leaves on the original. */
        DB::table('orders')->where('id', $original->id)->update(['delivered_status' => 2]);

        /* The replacement, with the original's money and nothing recomputed. */
        $this->makeOrder($store, [
            'final_price' => 250.00,
            'replaced_order_id' => $original->id,
        ]);

        (new Order)->flushCache();

        $this->assertSame(250.00, $this->gmv($store->id),
            'One sale of 250.00 was reissued through the replacement path, which copies every '
            . 'economic value onto a second `orders` row. Gross merchandise value reported '
            . $this->gmv($store->id) . ' — the sale counted twice. `DATA-007` forbids an order '
            . 'that is not a new sale from entering the sales figures, and a reissue is not a new '
            . 'sale: the demand it represents was already counted when the original was placed.');
    }

    /**
     * THE ORIGINAL STILL COUNTS, WHICH IS THE HALF A NAIVE FIX BREAKS.
     *
     * Excluding "orders involved in a replacement" would drop the original too and report ZERO for
     * a sale that really happened. The predicate must exclude the REISSUE and keep the sale.
     */
    public function test_the_original_sale_is_still_counted_when_it_has_been_replaced(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $original = $this->makeOrder($store, ['final_price' => 90.00]);
        DB::table('orders')->where('id', $original->id)->update(['delivered_status' => 2]);
        $this->makeOrder($store, ['final_price' => 90.00, 'replaced_order_id' => $original->id]);

        (new Order)->flushCache();

        $this->assertSame(90.00, $this->gmv($store->id),
            'The original sale must still be counted once. A predicate that excluded both rows '
            . 'would report zero for a sale the customer really made.');
    }

    /** An imported historical order is a record of a past sale, not demand in this period. */
    public function test_an_imported_historical_order_is_not_counted_as_a_new_sale(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $this->makeOrder($store, ['final_price' => 40.00]);

        $imported = $this->makeOrder($store, ['final_price' => 1000.00]);
        DB::table('orders')->where('id', $imported->id)
            ->update(['order_source' => Order::SOURCE_IMPORT]);

        (new Order)->flushCache();

        $this->assertSame(40.00, $this->gmv($store->id),
            'A historical order carried in from another system is a record of a sale that already '
            . 'happened elsewhere. Counting it as new demand is exactly what `DATA-007` forbids, '
            . 'and it is the figure a merchant would read the morning after an import.');
    }

    /**
     * AN ORDER WITH NO SOURCE IS STILL A SALE.
     *
     * `order_source` is NULL on every row written before the column existed, and the migration is
     * explicit that NULL is the ABSENCE of a record rather than a fourth category. A predicate
     * that excluded NULL would erase the entire sales history of the platform.
     *
     * A WRONG-FIX CONTROL, NOT A REVERT DETECTOR. This case reads 17.50 whether or not the
     * exclusion is in place, so reverting DATA-007 does NOT fail it — and that is the point: it
     * fails when somebody writes `NOT IN ('import')` without the null guard. Said plainly here
     * because a coverage claim that counts it among the cases proving the fix would be counting
     * the same evidence twice.
     */
    public function test_an_order_with_no_recorded_source_is_counted(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $order = $this->makeOrder($store, ['final_price' => 17.50]);
        DB::table('orders')->where('id', $order->id)->update(['order_source' => null]);

        (new Order)->flushCache();

        $this->assertSame(17.50, $this->gmv($store->id),
            '`order_source` is NULL for every order older than the column. Excluding NULL would '
            . 'drop the whole pre-column sales history, which is a far larger error than the one '
            . 'this predicate exists to prevent.');
    }

    /**
     * EVERY SELLING CHANNEL STILL COUNTS, AND THE VOCABULARY IS PARTITIONED RATHER THAN SAMPLED.
     *
     * The whole of `Order::SOURCES` is driven, one order of 10.00 per member, and the figure is
     * asserted against `count(SALE_SOURCES) * 10`. So a value added to the vocabulary WITHOUT
     * being classified as a sale or not a sale fails here — which is the point, because the
     * `order_source` migration expects the vocabulary to widen (Phase 04 has "channels" in scope)
     * and the alternative is a money figure that moves silently when it does.
     */
    public function test_the_source_vocabulary_is_partitioned_and_every_selling_channel_counts(): void
    {
        $this->assertSame(
            [],
            array_merge(
                array_diff(Order::SOURCES, Order::SALE_SOURCES, Order::NON_SALE_SOURCES),
                array_diff(array_merge(Order::SALE_SOURCES, Order::NON_SALE_SOURCES), Order::SOURCES),
            ),
            'Every member of `Order::SOURCES` must be in exactly one of `SALE_SOURCES` and '
            . '`NON_SALE_SOURCES`, and neither list may name a value outside the vocabulary. An '
            . 'unclassified source would be counted as a sale by default, which is how a figure '
            . 'moves without anyone deciding that it should.');

        $this->assertSame(
            [],
            array_intersect(Order::SALE_SOURCES, Order::NON_SALE_SOURCES),
            'A source cannot be both a sale and not a sale.');

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        foreach (Order::SOURCES as $source) {
            $order = $this->makeOrder($store, ['final_price' => 10.00]);
            DB::table('orders')->where('id', $order->id)->update(['order_source' => $source]);
        }

        (new Order)->flushCache();

        $this->assertSame(10.00 * count(Order::SALE_SOURCES), $this->gmv($store->id),
            'One order per source: the figure must be exactly the selling channels\' share. '
            . 'Driving the vocabulary whole is what makes this assertion a ratchet rather than a '
            . 'sample of the three values that happened to exist when it was written.');
    }

    /**
     * THE EXCLUSION IS DECLARED IN THE RESULT, NOT APPLIED SILENTLY.
     *
     * The same discipline `GrossMerchandiseValue` already applies to the cancellations choice: a
     * figure whose population was narrowed must say so, or two surfaces disagree and neither
     * knows why.
     */
    public function test_the_figure_records_that_it_excluded_rows_that_are_not_new_sales(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $this->makeOrder($store, ['final_price' => 5.00]);

        $notes = (new GrossMerchandiseValue)
            ->for(MetricScope::store($store->id), MetricWindow::allTime())
            ->notes();

        $this->assertSame('excluded', $notes['not_new_sales'] ?? null,
            'A figure that narrowed its population must carry the fact. `notes()` already carries '
            . 'the cancellations choice for the same reason, and a surface printing the figure '
            . 'without the label is the defect that design exists to make visible.');
    }

    /**
     * THE HISTORY HALF, BEHAVIOURALLY: A CUSTOMER'S LIFETIME SPEND NO LONGER DOUBLE-COUNTS.
     *
     * `Customer::total_spend()` is divided by `Ordercount()` to produce the average order value
     * the merchant sees on the customer list, the customer detail screen and the Flutter admin
     * app, so a reissue was wrong on the numerator AND the denominator at once.
     *
     * AND THE OTHER DIRECTION IS ASSERTED IN THE SAME TEST, because it is the half a careless fix
     * breaks: an IMPORTED historical order must STILL be in a customer's lifetime spend. That is
     * why this path uses `Order::withoutReissues()` and not the sales predicate — a merchant
     * imports their history so the customer's record is complete, and `DATA-007` forbids counting
     * history as a NEW SALE, which a lifetime total is not.
     */
    public function test_a_customers_lifetime_spend_drops_the_reissue_and_keeps_imported_history(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = \App\Models\Customer::withoutGlobalScopes()->create([
            'name' => 'Lifetime Spend',
            'email' => 'lifetime-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        /* A real sale, then the reissue of it: one sale, two rows, same money. */
        $original = $this->makeOrder($store, ['final_price' => 60.00, 'customer_id' => $customer->id]);
        DB::table('orders')->where('id', $original->id)->update(['delivered_status' => 2]);
        $this->makeOrder($store, [
            'final_price' => 60.00,
            'customer_id' => $customer->id,
            'replaced_order_id' => $original->id,
        ]);

        /* And a historical order imported from the merchant's previous system. */
        $imported = $this->makeOrder($store, ['final_price' => 15.00, 'customer_id' => $customer->id]);
        DB::table('orders')->where('id', $imported->id)
            ->update(['order_source' => Order::SOURCE_IMPORT]);

        (new Order)->flushCache();

        $this->assertSame(75.0, (float) $customer->fresh()->total_spend(),
            'Lifetime spend must be 60.00 (the sale, counted once) + 15.00 (the imported history) '
            . '= 75.00. 135.00 means the reissue was counted as a second sale; 60.00 means the '
            . 'imported history was wrongly excluded, which would make importing a backlog look '
            . 'like losing it.');

        /*
         * THE DENOMINATOR, IN THE SAME TEST AND DELIBERATELY NOT IN ITS OWN.
         *
         * The first DATA-007 pass narrowed `total_spend()` and left `Ordercount()` alone, so the
         * assertion above passed while the figure they PRODUCE TOGETHER was newly wrong. Keeping
         * both halves in one case is what makes that impossible to repeat here.
         */
        $this->assertSame(2, $customer->fresh()->Ordercount(),
            'The order COUNT must be 2 -- the sale, counted once, plus the imported history -- '
            . 'not 3. A reissue is not a second order any more than it is a second sale.');
    }

    /**
     * THE FIGURE THE TWO HALVES PRODUCE TOGETHER, WHICH IS THE ONE A MERCHANT ACTUALLY READS.
     *
     * AOV is `total_spend() / Ordercount()`, divided at `CustomerDataTable`'s `aov` column, at
     * `customer/filter.blade.php` and inside `CustomerListFilter` -- where it is a FILTER AXIS, so
     * a wrong AOV does not merely display wrongly, it selects a different set of customers for
     * "AOV between X and Y".
     *
     * MEASURED, for one 60.00 order that was reissued:
     *
     *   before DATA-007        120.00 / 2 = 60.00   right answer, both halves wrong
     *   narrowing only spend    60.00 / 2 = 30.00   a NEW wrong figure, and the row read
     *                                               "2 orders, 60.00", which is self-contradictory
     *   both halves narrowed    60.00 / 1 = 60.00
     *
     * The middle row is why this case exists. A fix that halves a merchant's average order value
     * is not a smaller defect than the one it replaced.
     */
    public function test_the_average_order_value_a_reissue_produces_is_the_orders_real_value(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = \App\Models\Customer::withoutGlobalScopes()->create([
            'name' => 'Average Order Value',
            'email' => 'aov-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        $original = $this->makeOrder($store, ['final_price' => 60.00, 'customer_id' => $customer->id]);
        DB::table('orders')->where('id', $original->id)->update(['delivered_status' => 2]);
        $this->makeOrder($store, [
            'final_price' => 60.00,
            'customer_id' => $customer->id,
            'replaced_order_id' => $original->id,
        ]);

        (new Order)->flushCache();

        $customer = $customer->fresh();

        $spend = (float) $customer->total_spend();
        $orders = $customer->Ordercount();

        $this->assertSame(60.0, $spend, 'PREMISE: the numerator moved, so the AOV below would be '
            . 'measuring something other than the pairing');
        $this->assertSame(1, $orders,
            'the DENOMINATOR still counts the reissue, so the average order value is halved. This '
            . 'is the exact error the narrowed numerator introduced: one wrong figure replaced by '
            . 'a different wrong figure, and the customer row reads "2 orders, 60.00".');

        $this->assertSame(60.0, round($spend / $orders, 2),
            'the merchant sees an average order value of ' . round($spend / max($orders, 1), 2)
            . ' for a customer whose only order was 60.00');
    }

    /**
     * THE EDGE THE DENOMINATOR FIX FORCED A DELIBERATE DECISION ABOUT.
     *
     * `ownStoreOrders()` takes the direct branch when any order carries this customer's id, and
     * otherwise falls through to matching guest orders by billing e-mail. Where the ORIGINAL was a
     * guest order and only the REPLACEMENT carries the id, the direct set is nothing but
     * replacements -- so an unnarrowed probe takes the direct branch and then excludes every row
     * in it, reporting 0.00 for a customer who really spent.
     *
     * The probe now asks the narrowed question, so the e-mail branch finds the original, which is
     * where that money actually is. Asserted because the alternative was defensible and a reader
     * needs to know which way it went -- and because nothing else in the suite reaches this shape.
     */
    public function test_a_customer_whose_only_direct_rows_are_reissues_still_finds_its_money(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $email = 'guest-reissue-' . $this->uniqueFixtureRef() . '@example.test';

        $customer = \App\Models\Customer::withoutGlobalScopes()->create([
            'name' => 'Guest Then Reissued',
            'email' => $email,
            'password' => bcrypt('secret-not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        /* The original was placed as a GUEST -- reachable only through the billing e-mail. */
        $original = $this->makeOrder($store, ['final_price' => 42.00, 'customer_id' => 0]);
        \DB::table('order_billing_details')->insert([
            'order_id' => $original->id,
            'email' => $email,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /* The reissue carries the customer id, so the DIRECT set holds a replacement and nothing else. */
        $this->makeOrder($store, [
            'final_price' => 42.00,
            'customer_id' => $customer->id,
            'replaced_order_id' => $original->id,
        ]);

        (new Order)->flushCache();

        $customer = $customer->fresh();

        $this->assertSame(42.0, (float) $customer->total_spend(),
            'a customer whose only directly-attributed row is a replacement reported 0.00. The '
            . 'probe took the direct branch and then excluded everything in it, so the original '
            . 'guest order -- where the money actually is -- was never looked for.');

        $this->assertSame(1, $customer->Ordercount(),
            'the same customer reported the wrong order count for the same reason');
    }
}
