<?php

namespace Tests\Unit\Ui;

use App\Support\Orders\ShipmentState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * `INV-008` — THE SHIPMENTS CARD: WHAT IT OFFERS, IN BOTH LANGUAGES, IN BOTH DIRECTIONS.
 *
 * The owner's ruling asks for *"the intended merchant-facing workflow"* and CLAUDE.md requires any
 * UI change to be checked in Arabic (RTL) and English (LTR). Three properties are pinned here that
 * nothing else can see:
 *
 *   1. **THE CARD CANNOT OFFER A MOVE THE DOOR DECLINES.** Every control comes from
 *      `$ssShipmentTargets`, which `OrderController::order_view()` computes from
 *      `ShipmentState::targetsFrom()`. `P4-F033` found the opposite on this very screen: five
 *      hand-written lists of status integers, four of whose controls could only ever refuse.
 *   2. **NO BARE LITERAL AND NO PHYSICAL DIRECTION**, measured over the COMMENT-STRIPPED source,
 *      because CLAUDE.md records eight times a census was satisfied or broken by prose about the
 *      thing it measures — a Blade comment naming `text-left` would be one.
 *   3. **THE FOUR DIFFERENT "there is nothing to do" FACTS EACH SAY WHICH ONE THEY ARE.** A blank
 *      card would make an unauthorised reader, a closed order, a fully shipped order and an
 *      uninstalled migration look identical.
 */
class Inv008ShipmentScreenTest extends TestCase
{
    /* `RefreshDatabase` because `order/view.blade.php`'s reachability case renders nothing but this
       partial, and `__()` resolves against the committed catalogue while `Utility` helpers read
       `settings`. The four `tests/Unit/Ui` siblings take the same position. */
    use RefreshDatabase;

    private const PARTIAL = 'order.partials.shipments';
    private const SOURCE = 'views/order/partials/shipments.blade.php';

    protected function tearDown(): void
    {
        App::setLocale(config('app.locale'));

        parent::tearDown();
    }

    /* ────────────────────────────────────────────────────────── WHAT THE CARD OFFERS */

    public function test_a_draft_parcel_offers_exactly_dispatch_and_cancel(): void
    {
        $html = $this->render(ShipmentState::DRAFT);

        $this->assertStringContainsString('value="' . ShipmentState::DISPATCHED . '"', $html);
        $this->assertStringContainsString('value="' . ShipmentState::CANCELLED . '"', $html);
        $this->assertStringNotContainsString(
            'value="' . ShipmentState::DELIVERED . '"',
            $html,
            'delivery must not be offered on a draft: the door refuses it as not adjacent, and a '
            . 'control that can only refuse is the `P4-F033` defect this card exists not to repeat'
        );
    }

    public function test_a_dispatched_parcel_offers_delivery_and_cancel_and_not_a_second_dispatch(): void
    {
        $html = $this->render(ShipmentState::DISPATCHED);

        $this->assertStringContainsString('value="' . ShipmentState::DELIVERED . '"', $html);
        $this->assertStringContainsString('value="' . ShipmentState::CANCELLED . '"', $html);
        $this->assertStringNotContainsString('value="' . ShipmentState::DISPATCHED . '"', $html);
    }

    public function test_a_delivered_parcel_offers_nothing_and_says_so(): void
    {
        $html = $this->render(ShipmentState::DELIVERED);

        foreach (ShipmentState::RECORDED as $state) {
            $this->assertStringNotContainsString('value="' . $state . '"', $html);
        }

        /*
         * AND THE REASON IS NAMED, which is what makes the case able to fail. MEASURED on the
         * `ORD-008` sibling: a mutant that opened the controls block unconditionally SURVIVED an
         * absence assertion, because the block's own loop then ran over an empty target list and
         * drew nothing anyway.
         */
        $this->assertStringContainsString(__('No further step.'), $html);
    }

    public function test_a_reader_who_may_not_ship_sees_the_figures_and_no_control(): void
    {
        /*
         * THE AFFORDANCE IS NOT THE CONTROL, and this is the half that proves the view asks.
         * `$ssCanShip` is `Gate::allows('updateStatus')`, so a packer holding `Show Order` still
         * reads where the parcels are and nothing is clickable.
         */
        $html = $this->render(ShipmentState::DRAFT, ['canShip' => false]);

        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString('data-ss-shipping-state="' . ShipmentState::ORDER_PARTIALLY_SHIPPED . '"', $html);
        $this->assertStringContainsString(
            /* `e()`, because Blade's `{{ }}` escapes the apostrophe to `&#039;` and the raw
               sentence would never match -- an assertion that silently cannot see its subject. */
            e(__('You do not have permission to record a shipment for this order.')),
            $html
        );
    }

    public function test_the_four_nothing_to_do_states_each_say_which_one_they_are(): void
    {
        /* (a) The migrations are not installed -- which is production until an owner runs them. */
        $this->assertStringContainsString(
            __('Shipments are not available on this installation yet.'),
            $this->render(ShipmentState::DRAFT, ['available' => false])
        );

        /* (b) A POS order, whose lines carry no `product_id` at all. */
        $this->assertStringContainsString(
            e(__('This order\'s lines cannot be shipped item by item.')),
            $this->render(ShipmentState::DRAFT, ['readable' => false])
        );

        /* (c) A read that could not answer. NOT the same fact as (b), and reported differently
               because treating it as "nothing shipped" would hand back used headroom. */
        $this->assertStringContainsString(
            __('The shipment record could not be read, so it could not be checked against the order status.'),
            $this->render(ShipmentState::DRAFT, ['readable' => false, 'fulfilment' => ShipmentState::ORDER_UNREADABLE])
        );

        /* (d) Every unit is on a parcel -- which is a completed order, not a refusal. */
        $this->assertStringContainsString(
            __('Every unit of this order is on a shipment.'),
            $this->render(ShipmentState::DISPATCHED, ['remaining' => 0, 'fulfilment' => ShipmentState::ORDER_FULLY_SHIPPED])
        );

        /* (e) And nothing was ever shippable -- a cancelled or wholly returned order. */
        $this->assertStringContainsString(
            __('Nothing on this order is left to ship.'),
            $this->render(ShipmentState::DISPATCHED, [
                'remaining' => 0, 'shippable' => 0,
                'fulfilment' => ShipmentState::ORDER_NOTHING_TO_SHIP,
            ])
        );
    }

    public function test_the_card_says_the_order_status_is_a_separate_thing(): void
    {
        /*
         * THE SEMANTIC CLAIM, ON THE SCREEN. The whole additive design rests on `delivered_status`
         * not moving, so a merchant must not read this card as a replacement for the order status
         * above — nor read an unchanged "Confirmed" badge as stale once a parcel is out.
         */
        $this->assertStringContainsString(
            __('Shipments are recorded here. They do not change the order status.'),
            $this->render(ShipmentState::DRAFT)
        );
    }

    public function test_a_divergence_from_the_order_status_is_printed_and_an_agreement_is_not(): void
    {
        /*
         * THE OWNER'S *"so the two cannot silently disagree"*, made non-silent. The verdict comes
         * from `ShipmentState::reconcile()` and the card only prints it — it repairs nothing,
         * because choosing which side is authoritative is open question `H4` and the owner's.
         */
        $diverging = $this->render(ShipmentState::DRAFT, [
            'diverges' => true,
            'reconciliation' => ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH,
        ]);

        $this->assertStringContainsString(
            'data-ss-shipping-reconciliation="' . ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH . '"',
            $diverging
        );
        $this->assertStringContainsString(
            e(__($this->reconciliationPhrase(ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH))),
            $diverging
        );

        $agreeing = $this->render(ShipmentState::DRAFT);

        $this->assertStringNotContainsString(
            'data-ss-shipping-reconciliation',
            $agreeing,
            'an agreeing pair draws a warning, so the notice means nothing on the orders that '
            . 'really do disagree'
        );
    }

    public function test_the_per_line_figures_and_the_input_ceiling_are_drawn_from_the_services_answer(): void
    {
        $html = $this->render(ShipmentState::DRAFT);

        // The line table: ordered, withdrawn, shipped, remaining -- the four figures a merchant
        // needs to see WHY only one unit is left.
        $this->assertStringContainsString('data-ss-shipping-line="0"', $html);
        $this->assertStringContainsString('data-ss-shipping-line-remaining="1"', $html);
        $this->assertStringContainsString('data-ss-shipping-line-remaining="2"', $html);

        /*
         * `max` IS AN AFFORDANCE AND NOT THE CONTROL — the door re-reads the remaining units inside
         * a lock and refuses anything over — but it must agree with the figure beside it, because a
         * ceiling that disagrees with the printed remainder is a screen telling a merchant two
         * different things about one line.
         */
        $this->assertStringContainsString('name="shipment_lines[0]"', $html);
        $this->assertStringContainsString('max="1"', $html);
        $this->assertStringContainsString('max="2"', $html);
    }

    public function test_a_line_with_nothing_left_is_not_offered_an_input(): void
    {
        $html = $this->render(ShipmentState::DRAFT, ['lines' => [
            '0' => $this->line('0', 101, 'Line A', 3, 0, 3, 0),
            '1' => $this->line('1', 202, 'Line B', 2, 0, 0, 2),
        ]]);

        $this->assertStringNotContainsString(
            'name="shipment_lines[0]"',
            $html,
            'a fully shipped line is offered a field whose every value the door refuses'
        );
        $this->assertStringContainsString('name="shipment_lines[1]"', $html);

        // And it is still in the READ table, because a merchant needs to see it was shipped.
        $this->assertStringContainsString('data-ss-shipping-line="0"', $html);
    }

    /* ─────────────────────────────────────────────────────── BILINGUAL AND BIDIRECTIONAL */

    public function test_the_arabic_card_is_arabic_and_the_english_card_is_english(): void
    {
        App::setLocale('en');
        $english = $this->render(ShipmentState::DRAFT);

        App::setLocale('ar');
        $arabic = $this->render(ShipmentState::DRAFT);

        /*
         * THE ORDER-LEVEL BADGE, NAMED BY ITS HOOK. Its phrase can appear twice on this card — once
         * here and once inside a reconciliation sentence — so a page-wide search for the Arabic
         * words cannot tell which print produced it. CLAUDE.md: *a test that drives one copy of a
         * print written twice leaves the other open.*
         */
        $this->assertSame(
            1,
            preg_match(
                '/data-ss-shipping-state="' . ShipmentState::ORDER_PARTIALLY_SHIPPED . '">(.*?)<\/span>/s',
                $arabic,
                $badge
            ),
            'the badge carries no `data-ss-shipping-state`, so this case cannot name it'
        );
        $this->assertMatchesRegularExpression(
            '/\p{Arabic}/u',
            $badge[1],
            'the BADGE itself is untranslated: it shows English on the Arabic page'
        );

        /* AND THE PER-PARCEL STATE BADGE, which is a second print of a second vocabulary. */
        $this->assertSame(
            1,
            preg_match('/data-ss-shipment-state="draft">(.*?)<\/span>/s', $arabic, $parcel)
        );
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $parcel[1]);

        $this->assertStringContainsString('الشحنات', $arabic, 'the card title is not translated');
        $this->assertStringContainsString('تسجيل شحنة', $arabic, 'the form legend is not translated');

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

    public function test_the_card_hardcodes_no_display_string(): void
    {
        $source = $this->sourceWithoutBladeComments();

        preg_match_all('/\{\{\s*(.+?)\s*\}\}/s', $source, $echoes);

        foreach ($echoes[1] as $expression) {
            $this->assertDoesNotMatchRegularExpression(
                '/^[\'"][A-Za-z][^\'"]*[\'"]$/',
                trim($expression),
                'a bare literal is echoed without `__()`, so the Arabic page shows English: '
                . $expression
            );
        }
    }

    public function test_the_card_sets_no_physical_direction_so_rtl_and_ltr_both_work(): void
    {
        /*
         * The layout sets `dir` once for the whole page, so a card that names a PHYSICAL side is
         * correct in one direction and wrong in the other. Bootstrap 5's logical utilities
         * (`ms-*`, `me-*`, `ps-*`, `pe-*`, `text-start`, `text-end`) flip with `dir`; their
         * physical predecessors do not.
         */
        $source = $this->sourceWithoutBladeComments();

        foreach ([
            '/\bclass="[^"]*\b(ml|mr|pl|pr)-[0-9]\b/',
            '/\bclass="[^"]*\btext-(left|right)\b/',
            '/float:\s*(left|right)/',
            '/text-align:\s*(left|right)/',
            '/\bdir="(ltr|rtl)"/',
        ] as $physical) {
            $this->assertDoesNotMatchRegularExpression(
                $physical,
                $source,
                'the card names a physical direction, so it is correct in one language and wrong '
                . 'in the other: ' . $physical
            );
        }
    }

    public function test_the_card_is_reachable_from_the_order_screen(): void
    {
        /*
         * `DeliveredScreenReachabilityTest` records what unlinked screens cost: five operator
         * screens built, gated and tested with nothing naming them. This card has no route of its
         * own, so its reachability IS the include.
         */
        $this->assertStringContainsString(
            "@include('order.partials.shipments')",
            (string) file_get_contents(resource_path('views/order/view.blade.php'))
        );
    }

    /* ──────────────────────────────────────────────────────────────────────── FIXTURES */

    /** @param  array<string, mixed>  $overrides */
    private function render(string $parcelState, array $overrides = []): string
    {
        $lines = $overrides['lines'] ?? [
            '0' => $this->line('0', 101, 'Line A', 3, 0, 2, 1),
            '1' => $this->line('1', 202, 'Line B', 2, 0, 0, 2),
        ];

        $shipping = array_merge([
            'available' => true,
            'found' => true,
            'readable' => true,
            'order_status' => 4,
            'lines' => $lines,
            'ordered' => 5,
            'shippable' => 5,
            'shipped' => 2,
            'remaining' => 3,
            'fulfilment' => ShipmentState::ORDER_PARTIALLY_SHIPPED,
            'live_shipments' => 1,
            'reconciliation' => ShipmentState::RECONCILED_AGREES,
            'diverges' => false,
        ], array_intersect_key($overrides, array_flip([
            'available', 'found', 'readable', 'order_status', 'lines', 'ordered', 'shippable',
            'shipped', 'remaining', 'fulfilment', 'live_shipments', 'reconciliation', 'diverges',
        ])));

        $shipment = (object) [
            'id' => 9001,
            'reference' => 'SH-4242-1',
            'carrier' => 'Syria Post',
            'tracking_number' => 'TRK-1',
            'state' => $parcelState,
            'lines' => [
                (object) ['line_key' => '0', 'product_id' => 101, 'variant_id' => 0, 'quantity' => 2],
            ],
        ];

        $canShip = $overrides['canShip'] ?? true;

        return View::make(self::PARTIAL, [
            'order' => ['id' => 4242, 'order_status' => 4],
            'ssShipping' => $shipping,
            'ssShipments' => [$shipment],
            'ssShipmentTargets' => $canShip
                ? [9001 => ShipmentState::targetsFrom($parcelState)]
                : [],
            'ssShipmentWarehouses' => [],
            'ssCanShip' => $canShip,
        ])->render();
    }

    /** @return array<string, mixed> */
    private function line(string $key, int $productId, string $name, int $ordered, int $withdrawn, int $shipped, int $remaining): array
    {
        return [
            'line_key' => $key,
            'product_id' => $productId,
            'variant_id' => 0,
            'name' => $name,
            'ordered' => $ordered,
            'withdrawn' => $withdrawn,
            'shippable' => $ordered - $withdrawn,
            'shipped' => $shipped,
            'remaining' => $remaining,
        ];
    }

    private function reconciliationPhrase(string $verdict): string
    {
        return ShipmentState::reconciliationPhrase($verdict);
    }

    private function sourceWithoutBladeComments(): string
    {
        return (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(resource_path(self::SOURCE))
        );
    }
}
