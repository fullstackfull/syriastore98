<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Support\Metrics\CaveatedFigure;
use App\Support\Metrics\GrossMerchandiseValue;
use App\Support\Metrics\MetricCaveat;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * THE PHASE 02 PREVIEW FIXTURE'S ORDER-VALUE FIGURE IS THE REAL METRIC'S, NOT A LOOKALIKE.
 * =================================================================================================
 *
 * WHY THIS TEST EXISTS. `P01-LEDGER-OWN-05`'s Next action records that `browser-checks-p02.cjs`
 * (159 checks) sat behind `SS_RUN_P02=1` and out of CI because `fixtures/dashboard-after.php`
 * supplied no `$ssRevenueFigure`: `<x-ss.figure>` arrived after the fixture was written and refuses
 * anything that is not a `CaveatedFigure`, so every dashboard preview died with *"Received NULL for
 * Order value"*. The row names the repair AND its one forbidden shortcut in the same sentence --
 * *"a plausible-looking stand-in figure would invent exactly the caveats that class exists to keep
 * attached to a number"*.
 *
 * SO THE FIXTURE BUILDS A REAL `MetricResult` AND FOLDS IT THROUGH THE REAL
 * `DashboardOrderValueFigure::make()`, and the caveat list it hands that result is the duplicate
 * this test exists to guard. `GrossMerchandiseValue::for()` states `[MetricCaveat::FLOAT_PRECISION]`
 * inline, and no accessor exposes it, so a harness with no database and no Composer autoloader
 * cannot read it from the class. Per CLAUDE.md a duplicated figure is only safe if something checks
 * it -- and the check here is not a source scan: it RUNS the shipped metric against a seeded store
 * and compares the two lists as sets, in both directions. If the owner withdraws FLOAT_PRECISION
 * (`DashboardOrderValueFigure`'s own docblock records that its basis is in doubt) or a new caveat is
 * attached, this goes red and names the fixture rather than the preview quietly disagreeing with the
 * product.
 *
 * THE COMPARISON IS NOT VACUOUS, and the last case proves it: a store whose orders carry no
 * `currency_code` produces a LONGER list, so the assertion can distinguish two real populations
 * rather than two empty arrays.
 *
 * `empty` IS THE STATE DRIVEN HERE, deliberately. The fixture declares its caveat list exactly once
 * -- asserted below -- so every state carries the same one, and `empty` is the only state whose
 * `$new_orders` block does not instantiate the harness's `Row` class, which exists only inside
 * `render-preview.php`. Including the fixture from a test is otherwise free: its two helper
 * stand-ins are both behind `function_exists()`, and the real `getCurrentStore()` and
 * `currency_format_with_sym()` answer for the merchant signed in by `setUp()`.
 */
final class DashboardPreviewFigureCarriesTheRealCaveatsTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The shared fixture every one of the twelve dashboard previews requires. */
    private const FIXTURE = 'docs/design-system/tools/fixtures/dashboard-shared.php';

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->merchant = User::find($this->merchant->id);
        $this->actingAs($this->merchant);

        Cache::forget('admin_details');
    }

    /** One order whose currency IS recorded, which is the population the fixture models. */
    private function orderIn(?string $currency, float $amount): void
    {
        $order = $this->makeOrder($this->store, [
            'final_price' => $amount,
            'delivered_status' => \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED,
        ]);

        DB::table('orders')->where('id', $order->id)->update(['currency_code' => $currency]);
        (new Order)->flushCache();
    }

    /**
     * The fixture, executed the way `render-preview.php` executes it.
     *
     * @return array{figure: mixed, result: mixed}
     */
    private function fixtureFigure(string $state): array
    {
        $isRtl = false;

        require base_path(self::FIXTURE);

        return ['figure' => $ssRevenueFigure ?? null, 'result' => $ssRevenueResult ?? null];
    }

    /** The shipped metric's own answer, folded the way `HomeController::index` folds it. */
    private function realCaveats(): array
    {
        $result = (new GrossMerchandiseValue(false))
            ->for(MetricScope::store((int) $this->store->id), MetricWindow::allTime())
            ->assumingUnknownCurrencyIs('SYP');

        return $result->caveats();
    }

    public function test_the_fixture_hands_the_component_a_real_carrier_and_not_a_stand_in(): void
    {
        $built = $this->fixtureFigure('empty');

        $this->assertInstanceOf(CaveatedFigure::class, $built['figure'],
            '<x-ss.figure> refuses anything that is not a CaveatedFigure, so a stand-in object with '
            . 'value()/hint() would render a money figure carrying caveats invented in a harness.');

        $this->assertTrue($built['figure']->isSingleFigure(),
            'a forFigures() disclosure has no value of its own and the component throws for one.');

        $this->assertIsString($built['figure']->value());
        $this->assertNotSame('', trim((string) $built['figure']->value()));

        /* The hint is what the merchant reads, and it is computed from the caveat list rather than
           written beside it -- so an empty hint would mean the caveats reached no pixel, which is
           the whole defect GAP-152 closed. */
        $this->assertNotSame('', trim($built['figure']->hint()));
    }

    public function test_the_fixtures_caveats_are_exactly_the_ones_the_shipped_metric_attaches(): void
    {
        $this->orderIn('SYP', 1284500.00);

        $real = $this->realCaveats();
        $fixture = $this->fixtureFigure('empty')['figure']->caveats();

        sort($real);
        sort($fixture);

        $this->assertSame($real, $fixture,
            'docs/design-system/tools/fixtures/dashboard-shared.php states GrossMerchandiseValue\'s '
            . 'caveat list by hand, because the metric exposes no accessor and the preview harness '
            . 'has no database. The two have drifted. Re-read GrossMerchandiseValue::for() and make '
            . 'the fixture agree -- do NOT relax this assertion, and do not delete a caveat from the '
            . 'fixture to make it pass.');

        /* Named explicitly as well as compared, so the failure above cannot be satisfied by two
           empty arrays if both sides ever stop attaching anything. */
        $this->assertContains(MetricCaveat::FLOAT_PRECISION, $real);
        $this->assertNotSame([], $fixture);
    }

    public function test_the_fixture_states_that_caveat_list_exactly_once(): void
    {
        $source = $this->sourceWithoutComments(self::FIXTURE);

        $this->assertSame(1, substr_count($source, 'MetricResult::make('),
            'the assertion above drives the `empty` state only, which is sound while the fixture '
            . 'builds its result in one place. A second MetricResult::make() would carry a second '
            . 'caveat list that nothing checks.');

        $this->assertSame(1, substr_count($source, 'DashboardOrderValueFigure::make('),
            'the preview must compose the tile the way HomeController::index composes it, once.');
    }

    /**
     * THE CONTROL. Without it, "the two lists agree" could be two copies of the same wrong answer:
     * an unrecorded currency really does add a caveat, so the comparison above is measuring
     * something.
     */
    public function test_a_store_whose_currency_is_unrecorded_carries_a_caveat_the_fixture_does_not(): void
    {
        $this->orderIn(null, 1284500.00);

        $real = $this->realCaveats();
        $fixture = $this->fixtureFigure('empty')['figure']->caveats();

        $this->assertContains(MetricCaveat::CURRENCY_UNRECORDED, $real,
            'assumingUnknownCurrencyIs() folds the `unknown` bucket into the store currency and says '
            . 'so with this caveat; if it stopped, the agreement test above would be comparing a '
            . 'narrower pair of lists than it claims.');

        $this->assertNotContains(MetricCaveat::CURRENCY_UNRECORDED, $fixture,
            'the fixture models a store whose orders all carry a recorded currency, which is why it '
            . 'writes one named bucket rather than an `unknown` one.');

        $this->assertNotSame($real, $fixture);
    }
}
