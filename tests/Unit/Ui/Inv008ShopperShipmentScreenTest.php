<?php

namespace Tests\Unit\Ui;

use App\Models\Order;
use App\Support\Orders\ShipmentState;
use App\Support\Orders\ShopperShipments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * `INV-008` — THE SHOPPER'S PARCELS ON THE STOREFRONT, IN BOTH LANGUAGES AND BOTH DIRECTIONS.
 *
 * The owner's ruling of 2026-12-05 requires partial fulfilment to reach the person waiting for the
 * box, and CLAUDE.md requires any UI change to be checked in Arabic (RTL) and English (LTR). Two
 * files carry it, and they are separate because the storefront's order DETAIL is laid out in
 * Bootstrap 5 cards while its order LIST is in Tailwind utilities — one partial with a branch would
 * be wrong in one of its two homes.
 *
 * Four properties are pinned here that nothing else can see:
 *
 *   1. **NOTHING IS PRINTED WHERE THERE IS NOTHING TO SAY.** Every order placed before this feature,
 *      and every order a merchant has not packed, is in that state. An empty "Shipments" heading on
 *      the whole platform's order history is the alternative.
 *   2. **THE VIEW DECIDES NOTHING.** The detail partial reads only the `customer_shipment*` keys
 *      `ShopperShipments::payloadFor()` puts on `Order::order_detail()`, so the page, the storefront
 *      API and the order list cannot disagree about how many items have left.
 *   3. **NO BARE LITERAL AND NO PHYSICAL DIRECTION**, measured over the COMMENT-STRIPPED source,
 *      because CLAUDE.md records eight occasions on which a census was satisfied or broken by prose
 *      about the thing it measures.
 *   4. **BOTH PARTIALS ARE REACHABLE.** Neither has a route of its own, so reachability IS the
 *      include — the property `DeliveredScreenReachabilityTest` exists for, after five operator
 *      screens were built, gated and tested with nothing naming them.
 */
class Inv008ShopperShipmentScreenTest extends TestCase
{
    /* `RefreshDatabase` for the four `tests/Unit/Ui` siblings' stated reason: `__()` resolves
       against the committed catalogue and the storefront helpers read `settings`. */
    use RefreshDatabase;

    private const DETAIL = 'front_end.sections.order_shipments';
    private const DETAIL_SOURCE = 'views/front_end/sections/order_shipments.blade.php';
    private const LIST_SOURCE = 'views/front_end/sections/order_shipment_summary.blade.php';

    protected function tearDown(): void
    {
        App::setLocale(config('app.locale'));

        parent::tearDown();
    }

    /* ─────────────────────────────────────────────────────── WHAT THE CARD SAYS AND WITHHOLDS */

    public function test_a_part_shipped_order_names_the_parcel_and_what_is_still_to_come(): void
    {
        $html = $this->renderDetail();

        $this->assertStringContainsString('data-shopper-shipments="1"', $html);
        $this->assertStringContainsString('SH-4242-1', $html, 'the parcel reference is not printed');
        $this->assertStringContainsString('TRK-1', $html, 'the tracking number is not printed');
        $this->assertStringContainsString('Syria Post', $html);

        /* THE REMAINDER IN WORDS, which is the question a shopper looking at a part-shipped order
           actually has. "Shipped: 2" alone leaves them to work out what is missing. */
        $this->assertStringContainsString(__('Shipped so far: :shipped. Still to come: :remaining.', [
            'shipped' => 2, 'remaining' => 3,
        ]), $html);

        /* PER LINE, which is the half an order-level figure cannot express. */
        $this->assertStringContainsString('data-shopper-shipment-line="0"', $html);
        $this->assertStringContainsString('data-shopper-line-remaining="1"', $html);
        $this->assertStringContainsString('data-shopper-shipment-line="1"', $html);
        $this->assertStringContainsString('data-shopper-line-remaining="2"', $html);
    }

    public function test_the_tracking_number_is_text_and_never_a_link(): void
    {
        /*
         * The carrier is free text a merchant typed, so there is no trustworthy URL to build from it
         * and guessing one would send a shopper to a stranger's site with their consignment number
         * in the query string.
         */
        $html = $this->renderDetail();

        $this->assertStringContainsString('TRK-1', $html);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*TRK-1/', $html);
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*TRK-1/', $html);
    }

    public function test_an_order_with_no_departed_parcel_prints_nothing_at_all(): void
    {
        $html = $this->renderDetail(ShopperShipments::payloadFor(null));

        $this->assertSame('', trim(strip_tags($html)), 'something was printed for an order with no parcels');
        $this->assertStringNotContainsString('data-shopper-shipments', $html);
    }

    public function test_a_cancelled_parcel_says_so_in_a_full_sentence(): void
    {
        $payload = $this->payload();
        $payload['customer_shipments'][0]['state'] = ShipmentState::CANCELLED;
        $payload['customer_shipments'][0]['state_label'] = __('Cancelled');
        $payload['customer_shipments'][0]['cancelled_in_flight'] = true;

        $html = $this->renderDetail($payload);

        $this->assertStringContainsString('data-shopper-shipment-cancelled="1"', $html);
        $this->assertStringContainsString(
            __('This shipment was cancelled after it left. Its items are back on your order.'),
            $html,
            'the state is carried only by a word in a badge, so a shopper reading at low contrast '
            . 'or with no stylesheet learns nothing'
        );
    }

    public function test_the_card_prints_no_merchant_internal_even_if_one_reaches_the_view(): void
    {
        /*
         * `ShopperShipments::parcel()` withholds the warehouse, the notes, the recorder and the row
         * id, and `Inv008ShopperShipmentsTest` pins that. THIS case is the second line: a payload
         * that somehow carried them — a future key, a hand-built array, a merged merchant payload —
         * must still not print them, because this view reads named keys and never iterates the
         * parcel.
         */
        $payload = $this->payload();
        $payload['customer_shipments'][0] += [
            'warehouse_id' => 1234,
            'notes' => 'left with the neighbour',
            'recorded_by' => 77,
            'id' => 9001,
        ];

        $html = $this->renderDetail($payload);

        $this->assertStringContainsString('SH-4242-1', $html, 'premise: the card really did render');
        $this->assertStringNotContainsString('1234', $html);
        $this->assertStringNotContainsString('neighbour', $html);
        $this->assertStringNotContainsString('9001', $html);
    }

    /* ────────────────────────────────────────────────────────────── BOTH LANGUAGES */

    public function test_the_card_renders_in_arabic_and_in_english_and_the_two_differ(): void
    {
        App::setLocale('en');
        $english = $this->renderDetail();

        App::setLocale('ar');
        $arabic = $this->renderDetail($this->payload('ar'));

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic, 'nothing on the card is in Arabic');
        $this->assertStringContainsString('الشحنات', $arabic, 'the card title is not translated');

        $this->assertNotSame(
            $english,
            $arabic,
            'the two renders are byte-identical, so either nothing is translated or the locale '
            . 'never changed — both of which this case exists to catch'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/\p{Arabic}/u',
            $english,
            'the English page carries Arabic, which is the reverse defect and was found in this '
            . 'codebase the same week'
        );
    }

    /* ────────────────────────────────────────────────────── THE TWO SOURCE-LEVEL CENSUSES */

    /** @return iterable<string, array{0: string}> */
    public static function partialSources(): iterable
    {
        yield 'order detail' => [self::DETAIL_SOURCE];
        yield 'order list' => [self::LIST_SOURCE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('partialSources')]
    public function test_neither_partial_hardcodes_a_display_string(string $source): void
    {
        $stripped = $this->sourceWithoutBladeComments($source);

        preg_match_all('/\{\{\s*(.+?)\s*\}\}/s', $stripped, $echoes);

        /* THE CENSUS IS NOT VACUOUS: it must have found echoes to judge. */
        $this->assertNotEmpty($echoes[1], 'no echo was found in ' . $source . ', so this census read nothing');

        foreach ($echoes[1] as $expression) {
            $this->assertDoesNotMatchRegularExpression(
                '/^[\'"][A-Za-z][^\'"]*[\'"]$/',
                trim($expression),
                'a bare literal is echoed without `__()`, so the Arabic page shows English: ' . $expression
            );
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('partialSources')]
    public function test_neither_partial_names_a_physical_direction(string $source): void
    {
        /*
         * The layout sets `dir` once for the whole page, so a partial that names a PHYSICAL side is
         * correct in one direction and wrong in the other. Measured over the COMMENT-STRIPPED
         * source: both files' headers discuss the very utilities this census forbids, and CLAUDE.md
         * records eight occasions on which such prose satisfied or broke a census.
         */
        $stripped = $this->sourceWithoutBladeComments($source);

        foreach ([
            '/\bclass="[^"]*\b(ml|mr|pl|pr)-[0-9]\b/',
            '/\bclass="[^"]*\btext-(left|right)\b/',
            '/float:\s*(left|right)/',
            '/text-align:\s*(left|right)/',
            '/\bdir="(ltr|rtl)"/',
        ] as $physical) {
            $this->assertDoesNotMatchRegularExpression(
                $physical,
                $stripped,
                $source . ' names a physical direction, so it is correct in one language and wrong '
                . 'in the other: ' . $physical
            );
        }
    }

    public function test_the_stripping_this_census_depends_on_is_load_bearing(): void
    {
        /*
         * THE PREMISE OF THE TWO CENSUSES ABOVE. Both headers really do contain the forbidden
         * spellings in prose — that is what makes the comment-stripping load-bearing rather than
         * ceremony — so the raw source must FAIL the census the stripped source passes. Without
         * this, a change that dropped the stripping would leave the censuses green and a reader
         * would conclude the discipline was unnecessary.
         */
        $raw = (string) file_get_contents(resource_path(self::DETAIL_SOURCE));

        $this->assertMatchesRegularExpression(
            '/\bml-|\btext-left|physical/',
            $raw,
            'the detail partial no longer discusses physical direction in prose, so this premise '
            . 'case is measuring nothing — delete it or re-point it, do not relax it'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/physical/',
            $this->sourceWithoutBladeComments(self::DETAIL_SOURCE),
            'the stripping did not remove the header, so the two censuses above are reading prose'
        );
    }

    /* ───────────────────────────────────────────────────────────────── REACHABILITY */

    public function test_both_partials_are_included_from_the_screens_a_shopper_is_on(): void
    {
        $this->assertStringContainsString(
            "@include('front_end.sections.order_shipments'",
            (string) file_get_contents(resource_path('views/front_end/sections/order_view.blade.php')),
            'the order detail does not include the parcels card, so the feature has no way in'
        );

        $this->assertStringContainsString(
            "@include('front_end.sections.order_shipment_summary'",
            (string) file_get_contents(resource_path('views/front_end/pages/order_list_filter.blade.php')),
            'the order list does not include the summary line'
        );
    }

    public function test_the_list_summary_line_is_silent_until_a_parcel_departs(): void
    {
        /*
         * The list partial takes the MODEL (the list is built from `Order::where(...)`, not from
         * `Order::order_detail()`), so it calls the service directly — the sibling return-window
         * partial's own shape. With no parcel recorded it prints nothing.
         */
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                ['product_id' => 101, 'variant_id' => 0, 'qty' => 3, 'price' => 10, 'final_price' => 10, 'name' => 'Line A'],
            ]),
            'product_id' => '101',
            'final_price' => 30, 'product_price' => 30, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 4,
            'store_id' => 71,
        ]);
        $order->save();

        $html = View::make('front_end.sections.order_shipment_summary', ['order' => $order])->render();

        $this->assertSame('', trim(strip_tags($html)));
        $this->assertStringNotContainsString('data-shopper-shipment-summary', $html);
    }

    /* ──────────────────────────────────────────────────────────────────── FIXTURES */

    /** @param  array<string, mixed>|null  $payload */
    private function renderDetail(?array $payload = null): string
    {
        return View::make(self::DETAIL, [
            'order' => array_merge(['id' => 4242, 'order_id' => '#ORD-4242'], $payload ?? $this->payload()),
        ])->render();
    }

    /**
     * A part-shipped order's payload in `ShopperShipments::payloadFor()`'s own shape.
     *
     * Built by hand rather than from the service ON PURPOSE: this file's subject is the VIEW, and a
     * fixture driven through the service would make a view defect and a service defect
     * indistinguishable. `Inv008ShopperShipmentsTest` drives the service, and
     * `test_the_payload_keys_are_prefixed_...` there pins the key names this fixture copies.
     *
     * @return array<string, mixed>
     */
    private function payload(string $locale = 'en'): array
    {
        return [
            'customer_shipments' => [[
                'reference' => 'SH-4242-1',
                'carrier' => 'Syria Post',
                'tracking_number' => 'TRK-1',
                'state' => ShipmentState::DISPATCHED,
                'state_label' => trans('Dispatched', [], $locale),
                'cancelled_in_flight' => false,
                'dispatched_at' => '2026-12-01 09:00:00',
                'delivered_at' => null,
                'cancelled_at' => null,
                'items' => [
                    ['line_key' => '0', 'product_id' => 101, 'variant_id' => 0, 'quantity' => 2],
                ],
            ]],
            'customer_shipment_count' => 1,
            'customer_shipment_fulfilment' => ShipmentState::ORDER_PARTIALLY_SHIPPED,
            'customer_shipment_fulfilment_label' => trans('Partially shipped', [], $locale),
            'customer_shipment_shipped' => 2,
            'customer_shipment_remaining' => 3,
            'customer_shipment_lines' => [
                ['line_key' => '0', 'name' => 'Line A', 'ordered' => 3, 'shippable' => 3, 'shipped' => 2, 'remaining' => 1],
                ['line_key' => '1', 'name' => 'Line B', 'ordered' => 2, 'shippable' => 2, 'shipped' => 0, 'remaining' => 2],
            ],
        ];
    }

    private function sourceWithoutBladeComments(string $source): string
    {
        return (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(resource_path($source))
        );
    }
}
