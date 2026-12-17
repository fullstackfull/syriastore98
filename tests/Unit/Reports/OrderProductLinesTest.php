<?php

namespace Tests\Unit\Reports;

use App\Support\Reports\OrderProductLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GAP-1438 -- THE DECODER THAT STOPPED ONE UNREADABLE ORDER TAKING A WHOLE REPORT PAGE DOWN.
 *
 * `verify-report-chart-bodies-on-mysql` went red in CI on `614e9c235`, four of fifteen checks
 * failing with `foreach() argument must be of type array|object, null given` from
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()`. Eight sites did a
 * bare `json_decode($order['product_json'], true)` straight into a `foreach`, and
 * `orders.product_json` is `->nullable()`, so a single order row with an unreadable product list
 * answered HTTP 500 for the whole window.
 *
 * WHY THIS FILE EXISTS BESIDE THE ROUTE CASE, and it is the lesson of the change rather than a
 * formality: the Feature case can only see a STATUS, and a status cannot discriminate the item
 * filter. Both halves of the guard were mutated against that case and BOTH MUTANTS SURVIVED --
 * because every quantity read at all eight call sites is `?? ` or `isset()`, which suppress the
 * array-offset-on-scalar warning the first draft of the helper's docblock claimed was "a second
 * 500". That claim was asserted without measurement and the mutation run refuted it. So the filter
 * is a TYPE CONTRACT for the next caller, and this is where it is actually asserted.
 */
final class OrderProductLinesTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: array<int|string, array<string, mixed>>, 2: string}>
     */
    public static function blobs(): array
    {
        return [
            // --- the shapes that produced the 500
            'SQL NULL' => [null, [], 'the column is nullable, so this is the shipped shape'],
            'empty string' => ['', [], 'json_decode("") is null'],
            'malformed JSON' => ['{"id":1,', [], 'json_decode refuses it and answers null'],

            // --- valid JSON that json_last_error() would have passed through
            'JSON null' => ['null', [], 'valid JSON, decodes to null, foreach raises on it'],
            'JSON integer' => ['5', [], 'valid JSON, decodes to an int'],
            'JSON string' => ['"[]"', [], 'valid JSON, decodes to the STRING "[]", not an array'],
            'JSON bool' => ['true', [], 'valid JSON, decodes to a bool'],

            // --- iterable, scalar items: the filter's own territory
            'list of scalars' => ['[1,2,3]', [], 'iterable, but no line is a line'],
            'object of scalars' => ['{"7":1}', [], 'iterable, keyed, still no line is a line'],
            'mixed list' => [
                '[{"id":1,"qty":2},5,null,{"id":3,"qty":4}]',
                [0 => ['id' => 1, 'qty' => 2], 3 => ['id' => 3, 'qty' => 4]],
                'the two real lines survive and keep their original keys',
            ],

            // --- the shapes the product actually writes
            'storefront list' => [
                '[{"id":1,"qty":2,"price":100}]',
                [['id' => 1, 'qty' => 2, 'price' => 100]],
                'the checkout writes a JSON list',
            ],
            /* `PosController::store()` encodes the till's session cart KEYED BY PRODUCT ID, so this
               is a legitimate order, not a corruption. `OrderFinancialService` records a measured
               defect from refusing exactly this shape -- every till sale reported its whole revenue
               as profit -- so it is pinned here rather than left to be rediscovered. */
            'till object keyed by product id' => [
                '{"41":{"id":41,"qty":3},"42":{"id":42,"qty":1}}',
                ['41' => ['id' => 41, 'qty' => 3], '42' => ['id' => 42, 'qty' => 1]],
                'the till writes a JSON object and its keys are preserved, not re-indexed',
            ],
            'empty list' => ['[]', [], 'an order with no lines is not an error'],
        ];
    }

    /**
     * @param  mixed  $blob
     * @param  array<int|string, array<string, mixed>>  $expected
     */
    #[DataProvider('blobs')]
    public function test_it_answers_only_the_lines_that_are_lines($blob, array $expected, string $why): void
    {
        /* An array, because the call sites hand it an `Order` -- which is `ArrayAccess` -- and the
           read is `$order['product_json']`. The model path is covered by the Feature case driving
           the real route; this file is about the decode, so it uses the cheapest shape that
           exercises the same branch. */
        $this->assertSame($expected, OrderProductLines::of(['product_json' => $blob]), $why);
    }

    /**
     * @param  mixed  $blob
     */
    #[DataProvider('blobs')]
    public function test_every_answer_is_safe_to_iterate_and_index_without_a_null_coalesce($blob): void
    {
        $lines = OrderProductLines::of(['product_json' => $blob]);

        /* THIS IS THE ASSERTION THE ROUTE STATUS COULD NOT MAKE. It is what the call sites would
           need if any of them ever read a quantity WITHOUT `??`, and it is what makes the declared
           return type true. Dropping the item filter fails this and nothing else. */
        foreach ($lines as $line) {
            $this->assertIsArray($line, 'a non-array line escaped: $line[...] would warn here');
        }

        $this->addToAssertionCount(1);
    }

    public function test_it_reads_an_object_that_is_not_array_accessible(): void
    {
        $order = new \stdClass();
        $order->product_json = '[{"id":1,"qty":9}]';

        $this->assertSame([['id' => 1, 'qty' => 9]], OrderProductLines::of($order),
            'a plain object carrying the column still resolves, so a raw `DB::table()` row works');
    }

    public function test_it_answers_empty_for_anything_that_carries_no_column_at_all(): void
    {
        $this->assertSame([], OrderProductLines::of([]), 'no key');
        $this->assertSame([], OrderProductLines::of(new \stdClass()), 'no property');
        $this->assertSame([], OrderProductLines::of(null), 'not a row at all');
        $this->assertSame([], OrderProductLines::of('product_json'), 'a bare string is not a row');
    }
}
