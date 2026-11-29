<?php

namespace Tests\Unit\Ui;

use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * `ORD-008` — THE FULFILMENT STAGE ON THE ORDER SCREEN, IN BOTH LANGUAGES AND BOTH DIRECTIONS.
 *
 * The owner's decision asks for *"navigation, Arabic/English interface"* and the project's own
 * standard is blunter: *"an unreachable screen ... is not complete product delivery"*. The stage is
 * read and written on the order detail screen, which is where a merchant already is when they are
 * looking at a parcel, so there is no separate screen to link — the controls themselves are the
 * navigation, and these cases assert they are drawn.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE PARTIAL IS RENDERED DIRECTLY, AND THAT IS NOT A SHORTCUT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `order/view.blade.php` is 1,200 lines that need a decrypted id, a store, delivery boys, order
 * notes and a module stack; `Ord008FulfilmentStageDoorTest` drives the real route for the handler.
 * What is under test here is the MARKUP's own decisions — which controls appear for which stage,
 * what the Arabic page says, and what an unauthorised merchant is shown — and a partial rendered
 * with explicit data is the only way to drive all of them without a fixture per combination.
 *
 * **NOT in the `<x-app-layout>` shape, and a test enforces that separately.** CLAUDE.md:
 * `layouts/app.blade.php` contains **zero** `$slot` references and emits content with
 * `@yield('content')`, so a view in the component shape renders perfect chrome with an EMPTY body
 * at HTTP 200 — invisible to a status assertion. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on
 * it; this partial is `@include`d by a view that `@extends`.
 */
class Ord008FulfilmentStageScreenTest extends TestCase
{
    /*
     * `RefreshDatabase` because the card prints the pick and pack times through
     * `Utility::dateFormat()`, which reads `site_date_format` out of `settings` -- the merchant's
     * OWN format in the merchant's OWN language (`P2.5-PKG-M`: `date()` is not locale-aware at all,
     * so the Arabic order list used to read `Nov 6, 2026` inside a right-to-left line). Formatting
     * the stamp some other way to avoid a database would be shipping that defect back.
     * `CatalogueFormLabelAssociationTest` and three other `tests/Unit/Ui` cases take the same
     * position.
     */
    use RefreshDatabase;

    private const PARTIAL = 'order.partials.fulfilment-stage';

    protected function tearDown(): void
    {
        App::setLocale(config('app.locale'));

        parent::tearDown();
    }

    public function test_an_order_with_no_stage_offers_exactly_the_first_step(): void
    {
        $html = $this->render(FulfilmentStage::NOT_STARTED, FulfilmentStateMachine::PENDING);

        $this->assertStringContainsString('data-ss-fulfilment-stage="picked"', $html);
        $this->assertStringNotContainsString(
            'data-ss-fulfilment-stage="packed"',
            $html,
            'packing must not be offered before picking: the door refuses it as not adjacent, and '
            . '`P4-F033` is what an offered-and-refused control costs on this very screen'
        );
        $this->assertStringNotContainsString('data-ss-fulfilment-stage="not_started"', $html);
    }

    public function test_a_picked_order_offers_both_the_next_step_and_the_undo(): void
    {
        $html = $this->render(FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertStringContainsString('data-ss-fulfilment-stage="packed"', $html);
        $this->assertStringContainsString('data-ss-fulfilment-stage="not_started"', $html);
        $this->assertStringNotContainsString('data-ss-fulfilment-stage="picked"', $html);

        /*
         * AND THE FORWARD STEP LEADS. `FulfilmentStage::targetsFrom()` answers in SEQUENCE order,
         * which out of `picked` is `[not_started, packed]` — so without the card's own reorder the
         * secondary "Undo picking" was drawn BEFORE the primary "Mark as packed". Seen on the
         * rendered card rather than reasoned about, and pinned here because the ordering is
         * invisible to every other assertion in this file.
         */
        $this->assertLessThan(
            strpos($html, 'data-ss-fulfilment-stage="not_started"'),
            strpos($html, 'data-ss-fulfilment-stage="packed"'),
            'the undo is drawn before the step a merchant came to take'
        );
        $this->assertLessThan(
            strpos($html, 'ss-btn--secondary'),
            strpos($html, 'ss-btn--primary'),
            'and the primary tone follows the forward control, so the two cannot drift apart'
        );
    }

    public function test_a_packed_order_offers_only_the_undo(): void
    {
        $html = $this->render(FulfilmentStage::PACKED, FulfilmentStateMachine::STATE_SHIPPED);

        $this->assertStringContainsString('data-ss-fulfilment-stage="picked"', $html);
        $this->assertStringNotContainsString('data-ss-fulfilment-stage="packed"', $html);
        $this->assertStringNotContainsString('data-ss-fulfilment-stage="not_started"', $html);
    }

    public function test_a_merchant_who_may_not_change_the_order_is_shown_the_stage_and_no_control(): void
    {
        /*
         * THE AFFORDANCE IS NOT THE CONTROL, and this is the half that proves the view asks.
         * `OrderController::order_view()` hands an EMPTY target list when
         * `Gate::allows('updateStatus')` is false, so the stage is still readable — a packer with
         * `Show Order` needs to see where the parcel is — and nothing is clickable.
         */
        $html = $this->render(FulfilmentStage::PICKED, FulfilmentStateMachine::PENDING, []);

        $this->assertStringNotContainsString('data-ss-fulfilment-stage=', $html);
        $this->assertStringContainsString('data-ss-fulfilment-current="picked"', $html,
            'the stage itself is still shown');
        /* `e()`, because Blade's `{{ }}` escapes the apostrophe to `&#039;` and the raw sentence
           would never match -- an assertion that silently cannot see its subject. */
        $this->assertStringContainsString(
            e(__('You do not have permission to change this order\'s fulfilment stage.')),
            $html,
            'a reader with no permission is told that, rather than being shown a card that looks '
            . 'like a closed order\'s'
        );
    }

    public function test_a_settled_order_draws_the_card_with_no_controls(): void
    {
        /*
         * Driven through the real rule rather than an empty list, so this case fails if
         * `targetsFrom()` ever starts offering a step out of a closed order.
         */
        foreach (FulfilmentStateMachine::FORWARD_ONLY as $settled) {
            $targets = FulfilmentStage::targetsFrom(FulfilmentStage::PACKED, $settled);

            $this->assertSame([], $targets, 'premise: the rules offer nothing at status ' . $settled);

            $html = $this->render(FulfilmentStage::PACKED, $settled, $targets);

            $this->assertStringNotContainsString('data-ss-fulfilment-stage=', $html);

            /*
             * AND THE REASON IS NAMED, which is what makes this case able to fail. MEASURED: a
             * mutant that opened the controls block unconditionally survived the absence assertion
             * above, because the block's own `@foreach` then ran over an empty target list and drew
             * nothing anyway — so the mutation was inert for that assertion while removing the
             * `@else` branch entirely. A blank card would also make two different facts look like
             * one: a closed order has nowhere to go, and an unauthorised reader may look and not
             * touch.
             */
            $this->assertStringContainsString(
                __('This order is closed, so its fulfilment stage cannot be changed.'),
                $html,
                'a settled order draws a blank card instead of saying why there is nothing to do'
            );
        }
    }

    public function test_the_card_says_the_order_status_is_a_separate_thing(): void
    {
        /*
         * THE SEMANTIC CLAIM, ON THE SCREEN. The whole additive design rests on
         * `delivered_status` not moving, so a merchant must not read the stage as a replacement for
         * the order status — and must not read the unchanged "Confirmed" badge as stale. The card
         * says it in one sentence rather than leaving it to be inferred.
         */
        $html = $this->render(FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED);

        $this->assertStringContainsString(
            __('Picking and packing are recorded here. They do not change the order status.'),
            $html
        );
    }

    public function test_the_card_is_reachable_from_the_order_screen(): void
    {
        /*
         * NAVIGATION. The project's own standard: *"Backend code, an unreachable screen, or a
         * passing isolated test is not complete product delivery."* `DeliveredScreenReachabilityTest`
         * cannot answer this one — its subject set is GET routes whose action renders a view, and
         * the door is a POST — so the link between the screen and the partial is asserted here,
         * from the comment-stripped source, because CLAUDE.md records eight times a census was
         * satisfied or broken by prose about the thing it measures.
         */
        $source = $this->sourceWithoutBladeComments(
            resource_path('views/order/view.blade.php')
        );

        $this->assertStringContainsString(
            "@include('" . self::PARTIAL . "'",
            $source,
            'the order detail screen does not include the fulfilment card, so the only way to '
            . 'reach the workflow would be to POST the route by hand'
        );

        $this->assertStringContainsString(
            "route('order.fulfilment.stage')",
            $this->sourceWithoutBladeComments(
                resource_path('views/order/partials/fulfilment-stage.blade.php')
            ),
            'the card names no route for the door, so its buttons could not post anywhere'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Arabic and English, RTL and LTR
    |--------------------------------------------------------------------------
    */

    public function test_the_card_hardcodes_no_display_string(): void
    {
        /*
         * EVERY STRING THROUGH `__()`. Measured on the comment-stripped source, because a Blade
         * comment explaining a string is indistinguishable from the string to a text census — the
         * `` `<a>` `` case CLAUDE.md records.
         */
        $source = $this->sourceWithoutBladeComments(
            resource_path('views/order/partials/fulfilment-stage.blade.php')
        );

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

    public function test_the_arabic_card_is_arabic_and_the_english_card_is_english(): void
    {
        App::setLocale('en');
        $english = $this->render(FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED);

        App::setLocale('ar');
        $arabic = $this->render(FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED);

        /*
         * THE BADGE, NAMED. The stage's name is printed twice on this card — the badge and the
         * `picked_at` row's label — and a page-wide search cannot tell them apart. MEASURED: a
         * mutant that printed the badge WITHOUT `__()` survived this case, because the timestamp
         * row's own `__('Picked')` had already put the Arabic on the page. CLAUDE.md: *a test that
         * drives one copy of a print that is written twice leaves the other open.*
         */
        $this->assertSame(
            1,
            preg_match(
                '/data-ss-fulfilment-current="picked">(.*?)<\/span>/s',
                $arabic,
                $badge
            ),
            'the badge carries no `data-ss-fulfilment-current`, so this case cannot name it'
        );
        $this->assertMatchesRegularExpression(
            '/\p{Arabic}/u',
            $badge[1],
            'the BADGE itself is untranslated: it shows English on the Arabic page'
        );

        $this->assertStringContainsString('تم التجهيز', $arabic, 'the stage label is not translated');
        $this->assertStringContainsString('مرحلة التجهيز', $arabic);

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
            . 'codebase the same week (the status descriptions in the Flutter client)'
        );
    }

    public function test_the_card_sets_no_physical_direction_so_rtl_and_ltr_both_work(): void
    {
        /*
         * RTL AND LTR, CHECKED AS A PROPERTY OF THE MARKUP RATHER THAN BY EYE. The layout sets
         * `dir` once for the whole page, so a card that names a PHYSICAL side — `text-left`,
         * `ms-`/`me-` are logical and fine, but `float: right`, `text-align: left`, `pl-`, `pr-`,
         * `ml-`, `mr-` are not — is correct in one direction and wrong in the other. Bootstrap 5's
         * logical utilities (`ms-*`, `me-*`, `ps-*`, `pe-*`, `text-start`, `text-end`) flip with
         * `dir`; their physical predecessors do not.
         */
        $source = $this->sourceWithoutBladeComments(
            resource_path('views/order/partials/fulfilment-stage.blade.php')
        );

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

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<int, string>|null  $targets  null means "whatever the rules permit"
     */
    private function render(string $stage, $deliveredStatus, ?array $targets = null): string
    {
        $row = $stage === FulfilmentStage::NOT_STARTED ? null : (object) [
            'stage' => $stage,
            'warehouse_id' => null,
            'picked_at' => '2026-11-29 09:00:00',
            'packed_at' => $stage === FulfilmentStage::PACKED ? '2026-11-29 11:30:00' : null,
            'recorded_by' => null,
        ];

        return View::make(self::PARTIAL, [
            'order' => ['id' => 4242, 'order_status' => $deliveredStatus],
            'ssFulfilmentAvailable' => true,
            'ssFulfilmentRow' => $row,
            'ssFulfilmentStage' => $stage,
            'ssFulfilmentTargets' => $targets ?? FulfilmentStage::targetsFrom($stage, $deliveredStatus),
            'ssFulfilmentWarehouses' => [],
        ])->render();
    }

    private function sourceWithoutBladeComments(string $path): string
    {
        return (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents($path)
        );
    }
}
