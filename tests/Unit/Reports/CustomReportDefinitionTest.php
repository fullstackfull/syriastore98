<?php

namespace Tests\Unit\Reports;

use App\Http\Controllers\HomeController;
use App\Support\Reports\CustomReportDefinition;
use Tests\TestCase;

/**
 * `ANA-003`(b) — THE VOCABULARY IS CLOSED, AND THE TRI-STATE FILTER'S THIRD STATE IS NOT ZERO.
 * =================================================================================================
 *
 * A custom report is the one surface on which a merchant chooses what gets aggregated, so the value
 * object that resolves those choices is where the whole feature is either safe or not. Two
 * properties carry it and both are driven here rather than argued in a comment:
 *
 *   1. **NOTHING OUTSIDE THE VOCABULARY SURVIVES.** A grouping or a measure becomes a column name
 *      and an aggregation; if either could arrive as free text a custom report would be a
 *      merchant-facing query builder over `orders`. `CLAUDE.md` records a live cross-tenant SQL
 *      injection found among fifteen dynamic raw-SQL sites in this repository, so this is a measured
 *      hazard and not a hypothetical one.
 *   2. **`0` IS A REAL ORDER STATE** (`ORDER_STATUS_PENDING`), so "no filter" cannot be written as
 *      zero and cannot be read back with `(int)`. `(int) null`, `(int) ''` and `(int) 'all'` are all
 *      `0`, and any of those read as a filter would turn "every order" into "pending orders only" —
 *      a report that looks right and silently counts a fraction of the rows.
 *
 * A UNIT TEST AND NOT A FEATURE ONE: nothing here touches the database, a request or a session, so
 * there is no store to resolve and no way for the result to depend on one.
 */
final class CustomReportDefinitionTest extends TestCase
{
    /** @return array<string, mixed> */
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Sales by week',
            'dimension' => CustomReportDefinition::DIM_WEEK,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
            'order_state' => null,
        ], $overrides);
    }

    public function test_a_valid_definition_round_trips_through_its_own_stored_shape(): void
    {
        $first = CustomReportDefinition::fromArray($this->valid([
            'order_state' => HomeController::ORDER_STATUS_DELIVERED,
        ]));

        $this->assertNotNull($first);

        $second = CustomReportDefinition::fromArray($first->toArray());

        $this->assertNotNull($second, 'a document this class wrote cannot be read back, so a saved report could never be opened');
        $this->assertSame($first->name(), $second->name());
        $this->assertSame($first->dimension(), $second->dimension());
        $this->assertSame($first->measureKeys(), $second->measureKeys());
        $this->assertSame($first->orderState(), $second->orderState());
    }

    public function test_a_grouping_outside_the_vocabulary_is_refused_outright(): void
    {
        foreach (['', 'orders.store_id', 'day) --', 'customer', 'DAY'] as $hostile) {
            $this->assertNull(
                CustomReportDefinition::fromArray($this->valid(['dimension' => $hostile])),
                "[{$hostile}] was accepted as a grouping"
            );
        }
    }

    public function test_a_measure_outside_the_vocabulary_is_dropped_and_not_merely_ignored(): void
    {
        $definition = CustomReportDefinition::fromArray($this->valid([
            'measures' => [
                'final_price) as x, (select 1',
                CustomReportDefinition::MEASURE_ORDERS,
                'profit',
            ],
        ]));

        $this->assertNotNull($definition);
        $this->assertSame([CustomReportDefinition::MEASURE_ORDERS], $definition->measureKeys());
    }

    public function test_a_definition_with_no_recognised_measure_is_not_a_definition(): void
    {
        foreach ([[], ['profit'], 'orders', null, [['orders']]] as $measures) {
            $this->assertNull(
                CustomReportDefinition::fromArray($this->valid(['measures' => $measures])),
                'a report with no columns was accepted'
            );
        }
    }

    /**
     * THE COLUMN ORDER IS THE VOCABULARY'S AND NOT THE REQUEST'S.
     *
     * `average_order_value` is derived from `order_value`, so a report whose columns followed the
     * posted order could place the average before the figure it is an average of. One canonical
     * order also means the screen, the export and the stored document cannot disagree about which
     * column is which.
     */
    public function test_measures_are_returned_in_the_vocabulary_order_whatever_order_they_arrive_in(): void
    {
        $definition = CustomReportDefinition::fromArray($this->valid([
            'measures' => [
                CustomReportDefinition::MEASURE_AOV,
                CustomReportDefinition::MEASURE_CUSTOMERS,
                CustomReportDefinition::MEASURE_ORDERS,
            ],
        ]));

        $this->assertSame([
            CustomReportDefinition::MEASURE_ORDERS,
            CustomReportDefinition::MEASURE_CUSTOMERS,
            CustomReportDefinition::MEASURE_AOV,
        ], $definition->measureKeys());
    }

    public function test_a_repeated_measure_becomes_one_column(): void
    {
        $definition = CustomReportDefinition::fromArray($this->valid([
            'measures' => array_fill(0, 9, CustomReportDefinition::MEASURE_ORDERS),
        ]));

        $this->assertSame([CustomReportDefinition::MEASURE_ORDERS], $definition->measureKeys());
    }

    public function test_no_definition_can_exceed_the_column_cap(): void
    {
        $definition = CustomReportDefinition::fromArray($this->valid([
            'measures' => array_keys(CustomReportDefinition::measures()),
        ]));

        $this->assertLessThanOrEqual(
            CustomReportDefinition::MAX_MEASURES,
            count($definition->measureKeys())
        );
    }

    /** `0` IS PENDING, so a filter of 0 must be kept as a filter and not read as "no filter". */
    public function test_pending_is_a_filter_and_not_the_absence_of_one(): void
    {
        $definition = CustomReportDefinition::fromArray($this->valid([
            'order_state' => HomeController::ORDER_STATUS_PENDING,
        ]));

        $this->assertSame(HomeController::ORDER_STATUS_PENDING, $definition->orderState());
        $this->assertNotSame(__('Every order, whatever state it is in.'), $definition->filterNote());
    }

    /** AND THE ABSENCE MUST NEVER COLLAPSE ONTO PENDING, whatever shape it arrives in. */
    public function test_an_absent_or_unrecognised_state_is_no_filter_rather_than_pending(): void
    {
        foreach ([null, '', '   ', 'all', 'pending', '99', -1, '0abc'] as $input) {
            $definition = CustomReportDefinition::fromArray($this->valid(['order_state' => $input]));

            $this->assertNotNull($definition);
            $this->assertNull(
                $definition->orderState(),
                'an input of [' . var_export($input, true) . '] became an order-state filter, which '
                . 'would silently narrow every figure in the report'
            );
            $this->assertSame(__('Every order, whatever state it is in.'), $definition->filterNote());
        }
    }

    /** EVERY STATE THE FILTER OFFERS IS ONE `orders.delivered_status` REALLY HOLDS. */
    public function test_the_offered_states_are_the_order_models_own_values(): void
    {
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8], array_keys(CustomReportDefinition::orderStates()));
    }

    public function test_a_name_is_required_and_is_trimmed_of_what_a_merchant_cannot_see(): void
    {
        $this->assertNull(CustomReportDefinition::fromArray($this->valid(['name' => "  \n\t "])));
        $this->assertNull(CustomReportDefinition::fromArray($this->valid(['name' => ['x']])));

        $definition = CustomReportDefinition::fromArray($this->valid([
            'name' => "  Weekly\n\nsales  ",
        ]));

        $this->assertSame('Weekly sales', $definition->name());
    }

    /**
     * AN ARABIC NAME IS COUNTED IN CHARACTERS, NOT BYTES.
     *
     * 60 bytes of Arabic is 30 letters, and a byte truncation can cut a character in half and leave
     * a name that is not valid UTF-8 — which then has to survive a JSON encode, a URL and a CSV.
     */
    public function test_a_name_is_capped_in_characters_so_an_arabic_name_is_not_cut_in_half(): void
    {
        $long = str_repeat('م', CustomReportDefinition::MAX_NAME + 20);

        $definition = CustomReportDefinition::fromArray($this->valid(['name' => $long]));

        $this->assertNotNull($definition);
        $this->assertSame(CustomReportDefinition::MAX_NAME, mb_strlen($definition->name()));
        $this->assertSame($definition->name(), mb_convert_encoding($definition->name(), 'UTF-8', 'UTF-8'));
    }

    /**
     * EVERY GROUPING AND EVERY MEASURE HAS A DEFINITION, because the screen prints one per choice.
     *
     * An empty sentence renders as a blank hint under a checkbox, which reads as "this column has
     * nothing to disclose" — the opposite of what an unwritten definition means.
     */
    public function test_every_offered_choice_states_what_it_means(): void
    {
        foreach (array_keys(CustomReportDefinition::dimensions()) as $dimension) {
            $this->assertNotSame('', trim(CustomReportDefinition::dimensionDefinition($dimension)), $dimension);
        }

        foreach (array_keys(CustomReportDefinition::measures()) as $measure) {
            $this->assertNotSame('', trim(CustomReportDefinition::measureDefinition($measure)), $measure);
        }

        $this->assertNotSame('', trim(CustomReportDefinition::populationNote()));
    }
}
