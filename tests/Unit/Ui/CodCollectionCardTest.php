<?php

namespace Tests\Unit\Ui;

use App\Services\CodCollectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * `P04-COD-01` — THE CASH-COLLECTION CARD: THE MERCHANT'S ONLY WAY TO RECORD A COLLECTION.
 * =================================================================================================
 *
 * WHY THIS CARD EXISTS AT ALL, which is the whole point of the slice and not a preamble.
 *
 * The owner's decision of 2026-10-24 requires *"a separate verified cash collection event"* before
 * a COD order may be represented as settled, and the authorisation of 2026-12-04 adds that
 * *"recording and settlement must become available coherently"*. As of the `cod_collection_events`
 * migration both halves of that pair were live EXCEPT one: `CodSettlementRule` now REFUSES `Paid`
 * on a COD order with no authoritative collection, and `POST order/cod-collection` was the door to
 * satisfy it — **with nothing anywhere in `resources/views/` posting to it.** Measured before this
 * slice: `grep -rn 'cod.collection'` over `resources/` returned the route declaration and nothing
 * else, and `order/order_show.blade.php` and `order/view.blade.php` between them mentioned COD only
 * inside comments and in the word "Postal Code".
 *
 * So the merchant was refused the status and offered no way to earn it — `J57`'s locked door,
 * reappearing one layer up: the door was built and then not opened by anything.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FIVE "NOTHING TO DO HERE" FACTS EACH SAY WHICH ONE THEY ARE
 * -------------------------------------------------------------------------------------------------
 *
 * A blank card would make five different situations look identical, and four of them are not
 * problems: a non-COD order, an installation without the table, an order whose collection is
 * already recorded, a reader who may not record one, and an order still awaiting collection. The
 * sibling `shipments` card records the same discipline for the same reason, and `Inv008ShipmentScreenTest`
 * records a measured mutant that survived an absence assertion because the block drew nothing anyway.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FIELD NAMES ARE ASSERTED AGAINST THE DOOR'S OWN VALIDATOR, NOT AGAINST A LIST
 * -------------------------------------------------------------------------------------------------
 *
 * Every rule of `CodCollectionController::store()` is `['present', ...]`, so a form that omits ONE
 * key gets 422 for the whole submission and the merchant reads a validation error about a field the
 * screen never showed them. A hand-written list of six names in this test would be a second copy of
 * the door's contract and could drift from it silently, so
 * {@see test_the_form_posts_every_key_the_door_requires_to_be_present} reads the names OUT of the
 * controller and asserts the form carries each one.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE CARD DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * It never decides whether an event is acceptable. `CodCollectionService::refusalFor()` holds every
 * rule of the owner's 2026-10-24 wording and the door reports its sentence; this card offers the
 * fields and shows what is recorded. A second copy of the collector vocabulary or the amount
 * tolerance in Blade is the `SettledOrderRule` duplication `J20` had to collapse.
 */
class CodCollectionCardTest extends TestCase
{
    /* `RefreshDatabase` because the card renders `__()` against the committed catalogue and the
       four `tests/Unit/Ui` siblings take the same position. */
    use RefreshDatabase;

    private const PARTIAL = 'order.partials.cod-collection';
    private const SOURCE = 'views/order/partials/cod-collection.blade.php';

    protected function tearDown(): void
    {
        App::setLocale(config('app.locale'));

        parent::tearDown();
    }

    /* ────────────────────────────────────────── THE FIVE STATES, EACH NAMING ITSELF */

    public function test_an_order_that_is_not_cash_on_delivery_draws_no_card_at_all(): void
    {
        $html = $this->render(['ssCodApplies' => false]);

        $this->assertSame(
            '',
            trim($html),
            'the card must not appear on a card-paid order: there is no cash to collect, and an '
            . 'empty card beside the payment control reads as a missing figure'
        );
    }

    public function test_an_installation_without_the_table_says_so_and_offers_no_form(): void
    {
        $html = $this->render(['ssCodMechanism' => false]);

        $this->assertStringContainsString(
            __('Cash collection recording is not available on this installation yet.'),
            $html
        );
        $this->assertStringNotContainsString('<form', $html);

        /*
         * AND IT MUST NOT READ AS "nothing has been collected". Those are opposite facts: one is a
         * merchant who has not done the work, the other is a platform that cannot accept it.
         */
        $this->assertStringNotContainsString(__('No cash collection is recorded for this order yet.'), $html);
    }

    public function test_an_order_awaiting_collection_offers_the_form_to_a_reader_who_may_record(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('<form', $html);
        $this->assertStringContainsString(route('cod.collection.store'), $html);
        $this->assertStringContainsString(__('Record Cash Collection'), $html);
    }

    public function test_a_reader_who_may_not_record_sees_the_state_and_no_form(): void
    {
        $html = $this->render(['ssCodMayRecord' => false]);

        $this->assertStringContainsString(__('No cash collection is recorded for this order yet.'), $html);
        $this->assertStringNotContainsString('<form', $html);

        /*
         * THE REASON IS NAMED. A mutant that closed the form block unconditionally would otherwise
         * survive: the two absence assertions above would both hold while the card silently stopped
         * offering the control to everybody. This is the measured survivor
         * `Inv008ShipmentScreenTest` records on the sibling card.
         */
        $this->assertStringContainsString(
            __('You do not have permission to record a cash collection on this order.'),
            $html
        );
    }

    public function test_a_recorded_collection_is_shown_with_its_four_approved_facts_and_no_form(): void
    {
        $html = $this->render([
            'ssCodCollection' => (object) [
                'collector_type' => 'courier',
                'collector_id' => 77,
                'amount' => '250.00',
                'collected_at' => '2026-12-04 15:30:00',
                'recorded_by' => 5,
                'recorded_by_type' => 'deliveryboy',
                'evidence' => 'receipt SY-0042',
            ],
        ]);

        // The owner's 2026-10-24 wording: "the collector ..., collection amount, time and
        // supporting evidence". Each of the four is on the screen.
        $this->assertStringContainsString(__('Courier'), $html);
        $this->assertStringContainsString('250.00', $html);
        $this->assertStringContainsString('2026-12-04 15:30:00', $html);
        $this->assertStringContainsString('receipt SY-0042', $html);

        /*
         * AND THE FORM IS GONE, because `cod_collection_events.order_id` is UNIQUE: a second
         * submission is refused at the engine, and an offered control that can only refuse is the
         * `P4-F033` defect the sibling card exists not to repeat.
         */
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString(__('A cash collection is recorded for this order.'), $html);
    }

    public function test_the_card_says_why_paid_is_refused_when_the_rule_refuses_it(): void
    {
        $refusal = 'Record the cash collection before marking this order paid.';

        $html = $this->render(['ssCodSettlementRefusal' => $refusal]);

        /*
         * THE POINT OF THE WHOLE SLICE IN ONE ASSERTION. The payment-status control on this same
         * screen now answers this sentence on a COD order, and before this card there was nothing
         * on the page that could act on it. Reading the refusal beside the form that satisfies it
         * is what makes recording and settlement "available coherently".
         */
        $this->assertStringContainsString(__($refusal), $html);
    }

    /* ────────────────────────────────────── THE DOOR'S CONTRACT, READ FROM THE DOOR */

    public function test_the_form_posts_every_key_the_door_requires_to_be_present(): void
    {
        $controller = (string) file_get_contents(
            base_path('app/Http/Controllers/CodCollectionController.php')
        );

        preg_match('/\$request->validate\(\[(.*?)\]\);/s', $controller, $m);

        $this->assertNotEmpty($m[1] ?? '', 'the door\'s validator could not be read');

        preg_match_all("/'([a-z_]+)' => \[/", $m[1], $keys);

        $required = $keys[1];

        $this->assertContains('order_id', $required, 'the validator was read but looks wrong');
        $this->assertGreaterThanOrEqual(5, count($required));

        $html = $this->render();

        foreach ($required as $key) {
            $this->assertMatchesRegularExpression(
                '/name="' . preg_quote($key, '/') . '"/',
                $html,
                "the door validates `{$key}` as `present`, so a form that omits it gets 422 for "
                . "the WHOLE submission and the merchant reads a validation error about a field "
                . "this screen never showed them. Add the field, or a hidden input carrying it."
            );
        }
    }

    public function test_the_collector_vocabulary_comes_from_the_service_and_is_not_a_second_copy(): void
    {
        $html = $this->render();

        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $type) {
            $this->assertStringContainsString(
                'value="' . $type . '"',
                $html,
                'the select must offer exactly the service\'s own collector vocabulary: a '
                . 'hand-written list in Blade is the duplication `J20` had to collapse for the '
                . 'settled-order predicate, and a type the service refuses is a control that can '
                . 'only produce a refusal'
            );
        }

        $source = $this->source();

        $this->assertStringNotContainsString(
            "'delivery_company'",
            $source,
            'the collector types are written out in Blade. Read '
            . 'CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES instead, so the two cannot '
            . 'disagree.'
        );
    }

    /* ────────────────────────────────────────────────── BILINGUAL AND DIRECTION-FREE */

    public function test_the_card_renders_in_arabic_with_no_untranslated_label(): void
    {
        App::setLocale('ar');

        $html = $this->render();

        foreach ([
            'Record Cash Collection',
            'Collector',
            'Amount Collected',
            'Collected At',
            'Supporting Evidence',
        ] as $english) {
            $this->assertNotSame(
                $english,
                __($english),
                "`{$english}` has no Arabic translation, so the Arabic card shows an English "
                . "label. CLAUDE.md requires any UI change to be checked in both directions."
            );
            $this->assertStringContainsString(__($english), $html);
        }
    }

    public function test_the_card_carries_no_bare_literal_and_no_physical_direction(): void
    {
        $source = $this->sourceWithoutComments();

        /*
         * MEASURED OVER THE COMMENT-STRIPPED SOURCE, because CLAUDE.md records a census being
         * satisfied or broken by prose about the thing it measures eight times -- a Blade comment
         * explaining why `text-left` is wrong would be one.
         */
        foreach (['text-left', 'text-right', 'ml-', 'mr-', 'pl-', 'pr-', 'float-left', 'float-right'] as $physical) {
            $this->assertStringNotContainsString(
                $physical,
                $source,
                'a physical direction does not flip for Arabic (RTL). Use the logical pair '
                . '(`text-start`/`text-end`, `ms-`/`me-`, `ps-`/`pe-`).'
            );
        }

        /*
         * AND EVERY VISIBLE STRING GOES THROUGH `__()`. Keyed on the Blade echo rather than on a
         * list of words: any `{{ 'literal' }}` or `>text<` outside a directive would be invisible
         * to the Arabic assertion above, which can only check the labels it names.
         */
        $this->assertDoesNotMatchRegularExpression(
            '/\{\{\s*[\'"][A-Za-z][^\'"]*[\'"]\s*\}\}/',
            $source,
            'a bare quoted string is echoed without __(), so it cannot be translated'
        );
    }

    /* ───────────────────────────────────────────────────────────────────── FIXTURES */

    /** The partial, rendered over the five variables the controller computes. */
    private function render(array $overrides = []): string
    {
        return View::make(self::PARTIAL, array_merge([
            'order' => ['id' => 4242, 'payment_type' => 'cod'],
            'ssCodApplies' => true,
            'ssCodMechanism' => true,
            'ssCodMayRecord' => true,
            'ssCodCollection' => null,
            'ssCodSettlementRefusal' => null,
            'ssCodCollectorTypes' => CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES,
            'ssCodAmountDue' => '250.00',
        ], $overrides))->render();
    }

    private function source(): string
    {
        return (string) file_get_contents(resource_path(self::SOURCE));
    }

    private function sourceWithoutComments(): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->source());
    }
}
