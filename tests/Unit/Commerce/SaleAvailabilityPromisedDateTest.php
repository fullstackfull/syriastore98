<?php

namespace Tests\Unit\Commerce;

use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\SaleAvailability;
use Tests\TestCase;

/**
 * `INV-006` CLAUSE (i) — THE STORED PROMISED DATE IS CARRIED BY THE AVAILABILITY DECIDER ITSELF,
 * AND ONLY WHERE A BACKORDER IS ACTUALLY PERMITTED.
 * =================================================================================================
 *
 *     INV-006  الطلب المسبق الاختياري والصريح.     optional and EXPLICIT pre-order
 *
 * The date is STORED by {@see BackorderPromises} and shown on the merchant's own inventory screen.
 * What was missing is the WIRING: the one class that decides a line is a backorder
 * ({@see SaleAvailability}) did not carry the date, so every surface that wanted to tell the shopper
 * or the packer WHEN would have had to query `BackorderPromises` on its own — a second place that
 * could show a date on a line the shop will not backorder, show an expired date, or show a date it
 * resolved from the wrong store.
 *
 * THE INVARIANT THESE CASES PIN: a promised date is INFORMATION ABOUT A PERMITTED SALE, never a
 * permission. It appears only in the {@see SaleAvailability::BACKORDER} result, never changes the
 * state, the `sellable` flag or the available figure, and a null / malformed / legacy value is
 * simply "no date" and never an error — which is clause (iii).
 *
 * NO I/O: `forRow()` is handed the date the caller resolved (the `bindingHeld` precedent), so these
 * run without a database.
 */
class SaleAvailabilityPromisedDateTest extends TestCase
{
    /** A stock-tracked, permitted-backorder product that is out of stock. */
    private function backorderRow(): object
    {
        return (object) [
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_order_status' => 'notify_customer',
            'stock_status' => 'out_of_stock',
        ];
    }

    public function test_a_backorder_line_carries_the_future_promised_date(): void
    {
        $date = date('Y-m-d', strtotime('+30 days'));

        $result = SaleAvailability::forRow($this->backorderRow(), true, false, null, $date);

        $this->assertSame(SaleAvailability::BACKORDER, $result['state']);
        $this->assertSame($date, $result['promised'],
            'INV-006 (i): the availability decider does not carry the promised date for a backorder line.');
        $this->assertTrue($result['sellable'], 'the date must not change whether the shop sells.');
    }

    public function test_an_in_stock_line_never_carries_a_promised_date_even_if_one_is_passed(): void
    {
        $row = (object) ['track_stock' => 1, 'product_stock' => 5, 'stock_order_status' => 'allow'];

        $result = SaleAvailability::forRow($row, true, false, null, date('Y-m-d', strtotime('+10 days')));

        $this->assertSame(SaleAvailability::IN_STOCK, $result['state']);
        $this->assertNull($result['promised'],
            'a promised date on an IN STOCK line would tell the shopper to wait for something on the shelf.');
    }

    public function test_an_out_of_stock_unpermitted_line_never_carries_a_promised_date(): void
    {
        $row = (object) [
            'track_stock' => 1, 'product_stock' => 0,
            'stock_order_status' => 'not_allow', 'stock_status' => 'out_of_stock',
        ];

        $result = SaleAvailability::forRow($row, true, false, null, date('Y-m-d', strtotime('+10 days')));

        $this->assertSame(SaleAvailability::OUT_OF_STOCK, $result['state']);
        $this->assertNull($result['promised'],
            'a line the shop will NOT backorder cannot carry a promised date — there is no sale to promise.');
    }

    public function test_a_backorder_line_with_no_promised_date_is_simply_no_date(): void
    {
        $result = SaleAvailability::forRow($this->backorderRow(), true, false, null, null);

        $this->assertSame(SaleAvailability::BACKORDER, $result['state']);
        $this->assertNull($result['promised'],
            'INV-006 (iii): a backorder with no promise is a backorder with no date, never an error.');
    }

    public function test_a_malformed_promised_date_is_dropped_not_rendered(): void
    {
        foreach (['2026-02-31', 'soon', '', '31/12/2026', 0] as $bad) {
            $result = SaleAvailability::forRow($this->backorderRow(), true, false, null, $bad);

            $this->assertNull($result['promised'],
                'INV-006 (iii): a malformed stored date must never reach a surface — got ' . var_export($bad, true));
        }
    }

    public function test_every_result_has_the_promised_key_so_a_caller_can_rely_on_it(): void
    {
        $result = SaleAvailability::forRow((object) ['track_stock' => 1, 'product_stock' => 3], true);

        $this->assertArrayHasKey('promised', $result);
        $this->assertNull($result['promised'], 'a call that passes no date resolves to no date.');
    }

    public function test_for_cart_line_passes_the_date_through_for_the_selling_row(): void
    {
        $date = date('Y-m-d', strtotime('+15 days'));

        // Variant sells the line; the variant is out of stock and permits backorder.
        $product = (object) ['track_stock' => 1, 'product_stock' => 99, 'stock_order_status' => 'not_allow'];
        $variant = (object) ['stock' => 0, 'stock_order_status' => 'allow'];

        $result = SaleAvailability::forCartLine($product, $variant, true, null, $date);

        $this->assertSame(SaleAvailability::BACKORDER, $result['state']);
        $this->assertSame($date, $result['promised']);
    }

    // =============================================================================================
    // The order-record reader — the stored line side.
    // =============================================================================================

    public function test_line_backorder_promise_reads_a_recorded_backorder_line(): void
    {
        $date = date('Y-m-d', strtotime('+20 days'));

        $line = [
            'availability' => SaleAvailability::BACKORDER,
            SaleAvailability::PROMISED_KEY => $date,
        ];

        $this->assertSame($date, SaleAvailability::lineBackorderPromise($line));
    }

    public function test_line_backorder_promise_ignores_a_date_on_a_non_backorder_line(): void
    {
        $line = [
            'availability' => SaleAvailability::IN_STOCK,
            SaleAvailability::PROMISED_KEY => date('Y-m-d', strtotime('+20 days')),
        ];

        $this->assertNull(SaleAvailability::lineBackorderPromise($line),
            'a date recorded against an in-stock line is not a backorder promise.');
    }

    public function test_line_backorder_promise_is_null_for_a_legacy_line(): void
    {
        $this->assertNull(SaleAvailability::lineBackorderPromise(['name' => 'Ordered before this existed']),
            'INV-006 (iii): a line placed before this feature has no promise and must not error.');
        $this->assertNull(SaleAvailability::lineBackorderPromise([
            'availability' => SaleAvailability::BACKORDER,
        ]), 'a backorder line with no recorded date is simply no date.');
    }

    public function test_line_backorder_promise_drops_a_malformed_recorded_date(): void
    {
        $line = [
            'availability' => SaleAvailability::BACKORDER,
            SaleAvailability::PROMISED_KEY => 'whenever',
        ];

        $this->assertNull(SaleAvailability::lineBackorderPromise($line));
    }

    // =============================================================================================
    // The sentence, in one place, bilingual.
    // =============================================================================================

    public function test_the_arrival_sentence_is_empty_for_no_date(): void
    {
        $this->assertSame('', SaleAvailability::orderLinePromisedArrivalNote(null));
        $this->assertSame('', SaleAvailability::orderLinePromisedArrivalNote('nonsense'));
    }

    public function test_the_arrival_sentence_names_the_date(): void
    {
        $date = date('Y-m-d', strtotime('+25 days'));

        $this->assertStringContainsString($date, SaleAvailability::orderLinePromisedArrivalNote($date));
    }

    // =============================================================================================
    // The canonical date helper — one strict parser, shared.
    // =============================================================================================

    public function test_canonical_date_accepts_a_strict_ymd(): void
    {
        $this->assertSame('2027-03-09', BackorderPromises::canonicalDate('2027-03-09'));
    }

    public function test_canonical_date_rejects_an_impossible_or_loose_date(): void
    {
        foreach (['2026-02-31', '2026-13-01', '9/3/2027', 'soon', '', null, 0, []] as $bad) {
            $this->assertNull(BackorderPromises::canonicalDate($bad),
                'a loose or impossible date must not round-trip — got ' . var_export($bad, true));
        }
    }
}
