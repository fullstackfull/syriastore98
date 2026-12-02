<?php

namespace Tests\Feature\Reports;

use App\Models\Setting;
use App\Support\Analytics\MetricMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `D2` / `GAP-225` — THE TREND, UNUSUAL-FIGURE AND FORECAST CARD, AND WHAT IT REFUSES TO CLAIM.
 * =================================================================================================
 *
 * The owner's `D2`: *"Build configurable infrastructure and truthful indicators."* `MetricMovement`
 * is the infrastructure; without this card it is unreachable by the merchant whose business
 * judgement it is, and the indicators are invisible — and an invisible truthful indicator is worth
 * nothing to the person who needs it.
 *
 * THE CASES ARE MOSTLY ABOUT WHAT THE CARD MUST NOT SAY. With nothing configured it must not print a
 * figure, must not say the store's figures are normal, and must not offer a forecast — and the
 * sentence it prints instead has to say that silence is not reassurance. That is the difference
 * between a truthful indicator and a blank space.
 *
 * `APP_DEBUG` IS OFF, per `CLAUDE.md`.
 */
final class MetricMovementScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/analytics';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function merchantWithStore(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function screen(): string
    {
        [$merchant] = $this->merchantWithStore();

        return $this->actingAs($merchant)->get(self::URI)->assertStatus(200)->getContent();
    }

    /**
     * THE SHIPPED STATE: the card is there, and every reading says it does not know.
     *
     * The anomaly sentence is the one that matters. "Nothing is unusual" and "nobody has said what
     * unusual means" render identically as a blank, so the card has to say which it is — and say
     * explicitly that it is not claiming the figures are normal.
     */
    public function test_the_card_says_what_it_does_not_know(): void
    {
        $html = $this->screen();

        $this->assertStringContainsString(__('Trends, unusual figures and forecasts'), $html);

        $this->assertStringContainsString(
            __('Nothing is called unusual here, because how many earlier periods count as normal and how far from normal is unusual have not been set. This is not a statement that the figure is normal.'),
            $html,
            'the card does not say that silence about unusual figures is not reassurance'
        );

        $this->assertStringContainsString(
            __('No size of change has been set as significant, so a change is shown as it is and nothing is called a drop.'),
            $html
        );

        $this->assertStringContainsString(
            __('No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'),
            $html
        );
    }

    /** AND IT OFFERS THE THREE SETTINGS, or the infrastructure is not configurable by a merchant. */
    public function test_the_card_offers_the_three_settings(): void
    {
        $html = $this->screen();

        foreach (MetricMovement::SETTINGS as $setting) {
            $this->assertStringContainsString(
                'name="' . $setting . '"',
                $html,
                "the [{$setting}] setting has no field, so `D2`'s \"configurable\" is not reachable "
                . 'by the merchant whose judgement it is'
            );
        }
    }

    /** A merchant sets the three and the reader sees them — the configure-and-read round trip. */
    public function test_a_merchant_sets_the_three_settings_and_the_reader_reads_them(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->actingAs($merchant)->post('/analytics/movement', [
            MetricMovement::BASELINE_WINDOWS_SETTING => '4',
            MetricMovement::DEVIATION_PERCENT_SETTING => '30',
            MetricMovement::SIGNIFICANCE_PERCENT_SETTING => '15',
        ])->assertRedirect(route('analytics.index'));

        $this->assertSame(
            '30',
            (string) Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', MetricMovement::DEVIATION_PERCENT_SETTING)
                ->value('value'),
            'the setting was not written for this store'
        );

        $this->assertTrue(
            MetricMovement::anomaly($store->id)->isKnown(),
            'the reader does not see what the form wrote, so the round trip is broken'
        );

        $this->assertSame(15.0, MetricMovement::significance($store->id)->value);
    }

    /** CLEARING A FIELD SWITCHES IT OFF and is not a validation error. */
    public function test_clearing_a_field_switches_it_off(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->actingAs($merchant)->post('/analytics/movement', [
            MetricMovement::BASELINE_WINDOWS_SETTING => '4',
            MetricMovement::DEVIATION_PERCENT_SETTING => '30',
        ]);

        $this->assertTrue(MetricMovement::anomaly($store->id)->isKnown(), 'premise: it was never on');

        $this->actingAs($merchant)->post('/analytics/movement', [
            MetricMovement::BASELINE_WINDOWS_SETTING => '',
            MetricMovement::DEVIATION_PERCENT_SETTING => '',
        ])->assertRedirect(route('analytics.index'));

        $this->assertFalse(
            MetricMovement::anomaly($store->id)->isKnown(),
            'clearing both fields did not switch the unusual-figure check off'
        );
    }

    /**
     * A STAFF MEMBER WITHOUT THE REPORTS PERMISSION CANNOT WRITE THEM.
     *
     * A write that decides what the store calls unusual must not be reachable by somebody who cannot
     * read the figures it is about — the same reasoning the floor's own route notes give. Keyed on
     * the REFUSAL and not merely on a non-200, because a handler's own "no store selected" branch is
     * also a redirect and would read identically.
     */
    public function test_a_staff_member_without_the_permission_cannot_write_them(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $staff = $this->makeStaff($merchant)->fresh();

        $staff->current_store = $store->id;
        $staff->save();
        $staff = $staff->fresh();

        $response = $this->actingAs($staff)->post('/analytics/movement', [
            MetricMovement::DEVIATION_PERCENT_SETTING => '30',
        ]);

        $this->assertTrue(
            $response->status() === 403 || ($response->isRedirect() && ! $response->isRedirect(route('analytics.index'))),
            'a staff member with no reports permission was not refused: HTTP ' . $response->status()
        );

        $this->assertNull(
            Setting::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('name', MetricMovement::DEVIATION_PERCENT_SETTING)
                ->value('value'),
            'the refused request still wrote the setting'
        );
    }

    /**
     * AND A CONFIGURED CARD STOPS SAYING IT DOES NOT KNOW — the other direction.
     *
     * Without this, every sentence above is satisfied by a card that prints the same three
     * "not configured" lines whatever is set.
     */
    public function test_a_configured_card_stops_saying_it_does_not_know(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->actingAs($merchant)->post('/analytics/movement', [
            MetricMovement::BASELINE_WINDOWS_SETTING => '4',
            MetricMovement::DEVIATION_PERCENT_SETTING => '30',
            MetricMovement::SIGNIFICANCE_PERCENT_SETTING => '15',
        ]);

        $html = $this->actingAs($merchant)->get(self::URI)->assertStatus(200)->getContent();

        $this->assertStringNotContainsString(
            __('Nothing is called unusual here, because how many earlier periods count as normal and how far from normal is unusual have not been set. This is not a statement that the figure is normal.'),
            $html,
            'the unusual-figure check is configured and the card still says it is not'
        );

        $this->assertStringContainsString(
            __('No forecast is shown. Predicting a future figure needs a method that somebody has approved, and this product implements none.'),
            $html,
            'the forecast sentence changed when the OTHER two were configured. Nothing a merchant '
            . 'can set makes a forecast possible, and the card must keep saying so.'
        );
    }
}
