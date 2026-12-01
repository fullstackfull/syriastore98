<?php

namespace Tests\Unit\Metrics;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P05-19` — THE ONE-PASS REVIEW OF THE METRIC LAYER, KEPT DISCHARGED.
 * =================================================================================================
 *
 * `P05-19` records the tenant rule as *"enforced by construction"* — `MetricScope` is a REQUIRED
 * typed parameter and the base class applies it in the same expression that names the table — and
 * its outstanding item (2) is that the review clause *"was met per slice, not as one pass over the
 * layer"*. A one-off read would discharge that once. This keeps it discharged.
 *
 * AND THE ONE PASS FOUND THE ROW'S OWN FIGURE SHORT. `P05-19` says *"all eleven metric classes take
 * it — nine through `for(...)`, and `ShippingAndTax` and `UnpaidOrders` through `all(...)`"*.
 * Measured 2026-12-01: **twelve** classes extend the base, ten through `for()` and two through
 * `all()` — and the twelfth, `CustomerLedgerMoney`, has **neither**. It exposes six producing
 * methods of its own (`collected`, `netRetained`, and their `ForCustomers` and `ForOrders`
 * variants), every one of which does take the scope first. **A count keyed on two method names
 * missed an entire class**, which is the census failure CLAUDE.md names, on the axis of how the
 * thing is RECOGNISED rather than what counts as safe.
 *
 * The layer is therefore **24 producing methods across 12 classes**, not eleven entry points — and
 * all 24 take the scope.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. A public method is a producer unless it is
 * declared metadata; a private helper needs the scope unless it builds no query or receives an
 * already-built `Builder`. Anything else is a finding, so a shape nobody anticipated surfaces
 * instead of passing silently. Comments are stripped with the tokenizer first, because prose about
 * `MetricScope $scope` must not read as a signature.
 *
 * WHAT A GREEN RUN HERE DOES NOT MEAN, repeated rather than quietly dropped: it says the scope
 * REACHES every producer, by signature. It does not say the predicate is the right one. `P05-19`
 * makes exactly that point about its own value-source census, and it holds here too.
 */
final class EveryMetricProducerTakesItsScopeTest extends TestCase
{
    /** @return array{classes: array<string, array>, findings: list<string>} */
    private function census(): array
    {
        $script = base_path('tests/Support/bin/census-metric-scope-entry-points.php');

        $this->assertFileExists($script);

        $decoded = json_decode((string) shell_exec('php ' . escapeshellarg($script) . ' --json'), true);

        $this->assertIsArray($decoded,
            'The metric census did not return JSON, so every assertion below is vacuous.');

        return $decoded;
    }

    /**
     * THE PREMISE. `assertSame([], $findings)` is satisfied perfectly by a census that found no
     * classes at all, and this one locates them with a regular expression over tokenised source.
     */
    #[Test]
    public function test_premise_the_census_still_finds_the_metric_layer(): void
    {
        $census = $this->census();

        $this->assertGreaterThanOrEqual(12, count($census['classes']), sprintf(
            'The census found %d metric producers; 12 were measured on 2026-12-01. Either classes '
            . 'were removed or the detection has broken, and in the second case this file guards '
            . 'nothing.',
            count($census['classes'])
        ));

        $producing = 0;
        foreach ($census['classes'] as $class) {
            $producing += count($class['producers']);
        }

        $this->assertGreaterThanOrEqual(24, $producing, sprintf(
            'Only %d producing methods were found; 24 were measured. The layer cannot have shrunk '
            . 'without a row saying so, so the extraction has stopped reading signatures.',
            $producing
        ));
    }

    #[Test]
    public function test_every_producing_method_requires_a_metric_scope(): void
    {
        $census = $this->census();

        $this->assertSame([], $census['findings'], implode("\n", array_merge(
            ['A metric producer does not take its tenant scope, or a private helper builds a query '
                . 'without one. `Order` is not in config/tenancy.php\'s scoped_models, so no global '
                . 'scope will add store_id for any principal, operator included — the scope is the '
                . 'only thing between a figure and another tenant\'s money:'],
            $census['findings']
        )));
    }

    /**
     * THE CLASS THE ROW'S OWN COUNT MISSED, pinned by name so the gap cannot reopen quietly. Its
     * six producers are the reason a count keyed on `for()`/`all()` read eleven where there are
     * twelve.
     */
    #[Test]
    public function test_the_producer_with_neither_standard_entry_point_is_still_covered(): void
    {
        $census = $this->census();

        $this->assertArrayHasKey('CustomerLedgerMoney', $census['classes'],
            'CustomerLedgerMoney is the metric class with neither a `for()` nor an `all()` entry '
            . 'point. If it is gone, remove this test with the reason; if it is merely not found, '
            . 'the census has stopped seeing the class a method-name count already missed once.');

        $ledger = $census['classes']['CustomerLedgerMoney'];

        $this->assertSame('NEITHER', $ledger['entry'],
            'CustomerLedgerMoney now has a standard entry point, which is fine — but this test '
            . 'exists to record that a count keyed on `for()`/`all()` once missed it, so update the '
            . 'reasoning rather than just the expectation.');

        $this->assertCount(6, $ledger['producers'], sprintf(
            'CustomerLedgerMoney exposes %d producing methods; 6 were measured. A new one that does '
            . 'not take the scope would be caught by the findings test, but a new one that does is '
            . 'still worth noticing here.',
            count($ledger['producers'])
        ));
    }
}
