<?php

namespace Tests\Feature\Analytics;

use App\Support\Metrics\LedgerCoverage;
use App\Support\Metrics\MerchantAnalyticsFigures;
use App\Support\Metrics\VisitCoverage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shetabit\Visitor\Models\Visit;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-004` (f) / `GAP-227`(a)(3) — VISITS GET A COVERAGE OBJECT, THE SHAPE THE MONEY TILES HAVE.
 * =================================================================================================
 *
 * WHAT WAS ALREADY THERE, AND WHY IT WAS NOT ENOUGH. `MerchantAnalyticsFigures` has disclosed
 * visit coverage in WORDS since `GAP-227`(e): three private helpers measured the first attributed
 * page view, produced a sentence when the chosen window reached back past it, and suppressed the
 * two visit-derived comparisons when the BASELINE window straddled it. That is the disclosure
 * half and it is correct.
 *
 * What did not exist is the thing the money tiles have: an OBJECT. `LedgerCoverage::forStore()`
 * answers `verifiedFrom()`, `hasNothingVerified()`, `isComplete()` and — the one that matters —
 * `window()`, a `MetricWindow` another figure can be read over. Visits had a string baked into a
 * hint, so nothing but that one screen could ask "from when are this store's page views complete?"
 * — not the export, not the scheduled send, not the operator's screen, not a future figure. A
 * sentence is a disclosure; an object is a fact other code can act on. `GAP-227`(a)(3) names the
 * asymmetry in exactly those terms: *"no coverage-start object for visits although the money tiles
 * on the same screen have `LedgerCoverage`"*.
 *
 * THIS IS A REFACTOR PLUS A HANDLE, NOT A NEW MEASUREMENT. The rule, the boundary (whole days,
 * because coverage begins at a clock time while a window begins at midnight) and the two sentences
 * are moved verbatim; `VisitCoverageStartTest` is the behavioural ratchet on all of it and is run
 * unchanged against this change. What is new is that the measurement is reachable and that the
 * figures array carries it beside the ledger's own.
 *
 * TENANCY IS THE PART A MOVE CAN LOSE. `shetabit_visits` carries `store_id` and the model is NOT
 * in `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds no predicate for ANY principal —
 * merchant, operator or guest — and `null_tenant => 'open'` means an unresolved tenant adds
 * nothing either. The store predicate is written by hand in the new class and is asserted here
 * against a second store's longer log, which is the only fixture shape that can tell a real
 * predicate from an absent one.
 */
final class VisitCoverageObjectTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 09:00:00');
    }

    private function logVisit(int $storeId, CarbonImmutable $at, array $attributes = []): void
    {
        $visit = new Visit();
        $visit->timestamps = false;
        $visit->store_id = $storeId;

        foreach ($attributes as $column => $value) {
            $visit->{$column} = $value;
        }

        $visit->created_at = $at;
        $visit->updated_at = $at;
        $visit->save();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The object
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_that_has_never_logged_a_page_view_has_nothing_recorded(): void
    {
        [, $store] = $this->makeTenant();

        $coverage = VisitCoverage::forStore((int) $store->id);

        $this->assertTrue($coverage->hasNothingRecorded(), 'a store with no visit rows claims coverage');
        $this->assertNull($coverage->recordedFrom(), 'a store with no visit rows named a start date');
        $this->assertNull($coverage->window(), 'a store with no visit rows offered a window to read figures over');
    }

    public function test_the_start_is_the_first_page_view_attributed_to_this_store(): void
    {
        [, $store] = $this->makeTenant();

        $this->logVisit((int) $store->id, $this->now()->subDays(9));
        $this->logVisit((int) $store->id, $this->now()->subDays(3));

        $coverage = VisitCoverage::forStore((int) $store->id);

        $this->assertFalse($coverage->hasNothingRecorded(), 'a store with visit rows reported none');
        $this->assertSame(
            $this->now()->subDays(9)->toDateString(),
            $coverage->recordedFrom()?->toDateString(),
            'the coverage start is not the earliest attributed page view'
        );
    }

    /**
     * THE PREDICATE, NOT THE SCOPE. Without the hand-written `store_id` the longer log below would
     * make this store's short one look complete — and a single-tenant fixture cannot see it.
     */
    public function test_another_stores_longer_log_does_not_move_this_stores_start(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $this->logVisit((int) $theirs->id, $this->now()->subDays(300));
        $this->logVisit((int) $mine->id, $this->now()->subDays(5));

        $this->assertSame(
            $this->now()->subDays(5)->toDateString(),
            VisitCoverage::forStore((int) $mine->id)->recordedFrom()?->toDateString(),
            'another tenant\'s page views set this store\'s coverage start'
        );
    }

    /** A visit attributed to NO store is not this store's coverage either. */
    public function test_an_unattributed_visit_does_not_set_a_start(): void
    {
        [, $store] = $this->makeTenant();

        $this->logVisit((int) $store->id, $this->now()->subDays(2));

        $orphan = new Visit();
        $orphan->timestamps = false;
        $orphan->store_id = null;
        $orphan->created_at = $this->now()->subDays(400);
        $orphan->updated_at = $this->now()->subDays(400);
        $orphan->save();

        $this->assertSame(
            $this->now()->subDays(2)->toDateString(),
            VisitCoverage::forStore((int) $store->id)->recordedFrom()?->toDateString(),
            'a visit attributed to no store was counted as this store\'s coverage'
        );
    }

    /** `LedgerCoverage` refuses a store id of zero for the same reason; so does this. */
    public function test_a_non_positive_store_id_is_refused_rather_than_answered(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        VisitCoverage::forStore(0);
    }

    /**
     * THE HANDLE THAT DID NOT EXIST. A caller can now read visit-derived figures over the period
     * the log can vouch for, exactly as `LedgerCoverage::window()` lets the money tiles do.
     */
    public function test_the_window_starts_at_the_first_recorded_day_and_runs_to_now(): void
    {
        [, $store] = $this->makeTenant();

        $this->logVisit((int) $store->id, $this->now()->subDays(11));

        $window = VisitCoverage::forStore((int) $store->id)->window();

        $this->assertNotNull($window, 'a store with page views offered no window');
        $this->assertSame(
            $this->now()->subDays(11)->startOfDay()->toDateTimeString(),
            $window->from()?->toDateTimeString(),
            'the window does not begin at the first recorded day'
        );
        $this->assertNull($window->to(), 'the coverage window is not open-ended, so it excludes today');
    }

    /**
     * THE TWO PREDICATES THE FIGURES ASK, KEPT APART. "Does the window reach back past coverage"
     * and "does it STRADDLE coverage" are different questions with different consequences: the
     * first produces a sentence, the second withholds a comparison. A window lying WHOLLY before
     * coverage straddles nothing — its count is zero and `comparison()` already has a stated
     * answer for that, which a straddle guard firing there would replace with silence.
     */
    public function test_the_two_window_predicates_answer_the_three_cases_differently(): void
    {
        [, $store] = $this->makeTenant();

        $start = $this->now()->subDays(10);
        $this->logVisit((int) $store->id, $start);

        $coverage = VisitCoverage::forStore((int) $store->id);

        // Wholly inside coverage.
        $this->assertFalse($coverage->beginsBeforeCoverage($this->now()->subDays(5)), 'a window inside coverage was called uncovered');
        $this->assertFalse($coverage->straddles($this->now()->subDays(5), $this->now()), 'a window inside coverage was called a straddle');

        // Straddling: begins before the first page view, ends after it.
        $this->assertTrue($coverage->beginsBeforeCoverage($this->now()->subDays(30)), 'a window beginning before coverage was called covered');
        $this->assertTrue($coverage->straddles($this->now()->subDays(30), $this->now()), 'a straddling window was not recognised');

        // Wholly before coverage: begins AND ends before the first page view.
        $this->assertTrue($coverage->beginsBeforeCoverage($this->now()->subDays(60)), 'a window before coverage was called covered');
        $this->assertFalse(
            $coverage->straddles($this->now()->subDays(60), $this->now()->subDays(40)),
            'a window wholly before coverage was called a straddle, which would replace comparison()\'s stated zero-baseline answer with silence'
        );
    }

    /** The boundary: coverage begins at a clock time, a window begins at midnight. */
    public function test_a_window_starting_on_the_coverage_day_itself_is_covered(): void
    {
        [, $store] = $this->makeTenant();

        $this->logVisit((int) $store->id, $this->now()->subDays(10)->setTime(16, 30));

        $coverage = VisitCoverage::forStore((int) $store->id);

        $this->assertFalse(
            $coverage->beginsBeforeCoverage($this->now()->subDays(10)->startOfDay()),
            'a window beginning at midnight on the day coverage started was called uncovered'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * It is the same shape as the ledger's, and the screen carries it
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE REQUIREMENT IS A COMPARISON WITH `LedgerCoverage`, so it is asserted as one rather than
     * described. Both classes answer "is there anything", "from when" and "over what window", and
     * a reader of either can ask the same three questions of the other.
     */
    public function test_it_answers_the_same_three_questions_the_ledgers_coverage_object_answers(): void
    {
        [, $store] = $this->makeTenant();

        $visits = VisitCoverage::forStore((int) $store->id);
        $ledger = LedgerCoverage::forStore((int) $store->id);

        foreach ([
            'the emptiness question' => ['hasNothingRecorded', 'hasNothingVerified'],
            'the start' => ['recordedFrom', 'verifiedFrom'],
            'the window' => ['window', 'window'],
        ] as $question => [$onVisits, $onLedger]) {
            $this->assertTrue(method_exists($visits, $onVisits), "VisitCoverage cannot answer {$question}");
            $this->assertTrue(method_exists($ledger, $onLedger), "premise: LedgerCoverage answers {$question}");
        }

        // And the window really is the same TYPE, so a caller can hand either to a metric.
        $this->logVisit((int) $store->id, $this->now()->subDays(2));

        $this->assertInstanceOf(
            \App\Support\Metrics\MetricWindow::class,
            VisitCoverage::forStore((int) $store->id)->window(),
            'the visit window is not the same kind of object a metric can be read over'
        );
    }

    /**
     * THE FIGURES CARRY IT, beside the ledger's own `coverage` key. Without this the object exists
     * and no surface can reach it, which is the "computed and shown to nobody" failure this
     * requirement's own register records twice.
     */
    public function test_the_figure_set_carries_the_visit_coverage_beside_the_ledgers(): void
    {
        [, $store] = $this->makeTenant();

        $this->logVisit((int) $store->id, $this->now()->subDays(4));

        $figures = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $this->now());

        $this->assertArrayHasKey('coverage', $figures, 'premise: the ledger coverage is carried');
        $this->assertArrayHasKey('visitCoverage', $figures, 'the visit coverage object does not reach any surface');
        $this->assertInstanceOf(VisitCoverage::class, $figures['visitCoverage'], 'the key is not the coverage object');
        $this->assertSame(
            $this->now()->subDays(4)->toDateString(),
            $figures['visitCoverage']->recordedFrom()?->toDateString(),
            'the carried object is not this store\'s own measurement'
        );
    }

    /**
     * AND THE SCREEN STATES IT, because a fact nobody can read is not a disclosure.
     *
     * ITS WORDS ARE DELIBERATELY NOT THE STRADDLE SENTENCE'S, and that is what makes this case a
     * measurement. `VisitCoverage::partialPeriodNote()` already emits *"Page views are recorded against this
     * store from :date, so this period is only partly covered…"* whenever the chosen window
     * reaches back past coverage — which a 30-day default window over a three-day-old log does.
     * A `assertStringContainsString('Page views are recorded against this store from')` would
     * therefore have passed against the code as it stood, with nothing added: the test would have
     * been green on the first run and measured the sentence that was already there. The new
     * statement is worded differently on purpose so the two cannot satisfy each other.
     *
     * AND IT IS A FACT, NOT A WARNING, SAID ONCE. `VisitCoverage::partialPeriodNote()`'s own docblock argues
     * against a permanent "data may be incomplete" note — *"not a disclosure, it is wallpaper:
     * merchants stop reading it, and the real warning loses its meaning"* — and that argument is
     * about a CAUTION repeated on every tile. This is the start date itself, stated once beside
     * the activity figures, which is exactly what the money tiles do with `LedgerCoverage`.
     */
    public function test_the_screen_states_from_when_page_views_are_recorded(): void
    {
        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();

        $recordedFrom = CarbonImmutable::now()->subDays(3);
        $this->logVisit((int) $store->id, $recordedFrom);

        $body = (string) preg_replace(
            '/\s+/',
            ' ',
            (string) $this->actingAs($merchant->fresh())->get('/analytics')->getContent()
        );

        $expected = __('This store\'s page-view record begins on :date; visits before that were not attributed to any store.', [
            'date' => "\u{2066}".$recordedFrom->locale('en')->isoFormat('D MMM YYYY')."\u{2069}",
        ]);

        // `e()` because Blade's `{{ }}` escapes the apostrophe in "store's" to `&#039;`, and the
        // first run of this case failed on exactly that while the sentence WAS on the page.
        $this->assertStringContainsString(
            e($expected),
            $body,
            'the screen never states from when this store\'s page views are recorded'
        );
    }

    /** A store with no page views has no start to state, and must not print an empty sentence. */
    public function test_a_store_with_no_page_views_states_no_start_date(): void
    {
        config(['app.debug' => false]);

        [$merchant] = $this->makeTenant();

        $body = (string) preg_replace(
            '/\s+/',
            ' ',
            (string) $this->actingAs($merchant->fresh())->get('/analytics')->getContent()
        );

        $this->assertStringNotContainsString(
            'page-view record begins on',
            $body,
            'a store that has never logged a page view was told when its record begins'
        );
    }

    /** Both of this slice's user-visible sentences exist in Arabic. */
    public function test_the_coverage_sentence_exists_in_arabic(): void
    {
        $english = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $key = 'This store\'s page-view record begins on :date; visits before that were not attributed to any store.';

        $this->assertArrayHasKey($key, $english, 'the English file has no key for the coverage sentence');
        $this->assertArrayHasKey($key, $arabic, 'an Arabic merchant would be shown English for the coverage sentence');
        $this->assertStringContainsString(':date', (string) $arabic[$key], 'the Arabic sentence drops the date placeholder');
        $this->assertNotSame($english[$key], $arabic[$key], 'the Arabic key is the English string');
    }
}
