<?php

namespace Tests\Unit\Reports;

use App\Support\Reports\OrderItemCountIntegrity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GAP-1438 residual (ii) -- THE TALLY THAT LETS THE ITEM COUNT DISCLOSE WHAT IT COULD NOT READ.
 *
 * GAP-1438 made `OrderProductLines::of()` answer `[]` for an unreadable `product_json` instead of
 * walking a `foreach` into a null. That stopped the 500, but it also made such an order contribute
 * a SILENT zero to the "Items ordered" tile -- and zero is the undefined answer there, not the
 * honest one. `OrderChartMoneySeries` already tallies the orders it leaves out so the screen can
 * name them; this is the same tally for the count, and this file holds it to the two facts that
 * matter: it counts the right orders, and it is silent when there is nothing to disclose.
 *
 * It extends the framework case ONLY so `note()`'s `__()` resolves against the shipped `en.json`
 * key; the arithmetic underneath needs no boot and is asserted without one.
 */
final class OrderItemCountIntegrityTest extends TestCase
{
    /**
     * The decode taxonomy GAP-1438 drew, here labelled by what the item count may honestly do with
     * each: an order whose list did not decode to an array is UNREADABLE (its item figure is
     * undefined and must be disclosed); any decoded array -- empty, or holding no line-shaped
     * entries -- is READABLE (its item figure is defined, even when it is zero).
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function orders(): array
    {
        return [
            // unreadable -- the exact set that used to answer HTTP 500
            'SQL NULL' => [['product_json' => null], false],
            'empty string' => [['product_json' => ''], false],
            'malformed JSON' => [['product_json' => '{"id":1,'], false],
            'JSON null' => [['product_json' => 'null'], false],
            'JSON integer' => [['product_json' => '5'], false],
            'JSON string' => [['product_json' => '"[]"'], false],
            'JSON bool' => [['product_json' => 'true'], false],
            'no column at all' => [[], false],

            // readable -- a defined item figure, disclosed by nothing
            'empty list' => [['product_json' => '[]'], true],
            'list of scalars' => [['product_json' => '[1,2,3]'], true],
            'storefront list' => [['product_json' => '[{"id":1,"qty":2,"price":100}]'], true],
            'till object keyed by id' => [['product_json' => '{"41":{"id":41,"qty":3}}'], true],
        ];
    }

    /**
     * @param  mixed  $order
     */
    #[DataProvider('orders')]
    public function test_it_counts_an_order_as_unreadable_exactly_when_its_list_cannot_be_read($order, bool $readable): void
    {
        $tally = OrderItemCountIntegrity::make();
        $tally->observe($order);

        $this->assertSame(1, $tally->examined(), 'every observed order is examined');
        $this->assertSame($readable ? 0 : 1, $tally->unreadable(),
            'the unreadable tally must follow OrderProductLines::readable() exactly');
    }

    public function test_a_clean_window_discloses_nothing(): void
    {
        $tally = OrderItemCountIntegrity::make();
        $tally->observe(['product_json' => '[{"id":1,"qty":2}]']);
        $tally->observe(['product_json' => '[]']);

        $this->assertSame(2, $tally->examined());
        $this->assertSame(0, $tally->unreadable());
        $this->assertSame('', $tally->note(),
            'a merchant whose data is clean must not be told about a limitation that did not apply');
    }

    public function test_it_names_the_count_of_unreadable_orders_and_counts_each_once(): void
    {
        $tally = OrderItemCountIntegrity::make();
        $tally->observe(['product_json' => '[{"id":1,"qty":2}]']); // readable
        $tally->observe(['product_json' => null]);                 // unreadable
        $tally->observe(['product_json' => '{"id":1,']);           // unreadable

        $this->assertSame(3, $tally->examined());
        $this->assertSame(2, $tally->unreadable());

        $note = $tally->note();
        $this->assertNotSame('', $note, 'an unreadable order must produce a disclosure');
        $this->assertStringContainsString('2', $note, 'the disclosure names how many orders it excludes');
        $this->assertStringContainsString('could not be read', $note,
            'the shipped en.json key resolves, so the sentence is the product one and not the raw key');
    }
}
