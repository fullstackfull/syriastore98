<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Shetabit\Visitor\Models\Visit;

/**
 * FROM WHEN IS A STORE'S PAGE-VIEW LOG COMPLETE? `ANA-004` (f) / `GAP-227`(a)(3).
 * =================================================================================================
 *
 * THE ASYMMETRY THIS CLOSES. The money tiles on `/analytics` carry `LedgerCoverage`: an object that
 * answers "is anything verified", "from when" and "over what window", so a figure, an export or
 * another screen can ASK. The visit-derived tiles beside them carried the same knowledge as a
 * sentence baked into a hint string -- correct, and reachable only by the one Blade that printed
 * it. `GAP-227`(a)(3) names it: *"no coverage-start object for visits although the money tiles on
 * the same screen have `LedgerCoverage`"*.
 *
 * WHAT IT MEASURES, AND WHY THE WORDING MATTERS. `MIN(created_at)` over this store's attributed
 * visits is the day page views began to be ATTRIBUTED TO THIS STORE, which is not the day logging
 * began: `shetabit_visits` rows carried no `store_id` at all until the attribution fix of
 * 2026-11-20 (`SanitisedVisitor`'s docblock), and nothing backfills them. So every sentence here
 * says "recorded against this store from", never "page views begin on" -- the first version of the
 * disclosure said the second and was wrong about its own date (`GAP-227`(e3)).
 *
 * WHY IT IS COUNTED AND NOT A CONSTANT, the same argument `LedgerCoverage` makes: a hard-coded
 * cut-over date goes stale, says nothing about a store that set its theme later, and is wrong for
 * every store created after it. A store that has never logged a page view has NOTHING recorded,
 * which is a third state and not a zero.
 *
 * WHOLE DAYS ON BOTH PREDICATES. Coverage begins at a clock time and a window begins at midnight,
 * so a window opening at midnight on the day of the first page view is treated as covered. That
 * boundary is `VisitCoverageStartTest`'s
 * `test_a_window_starting_on_the_coverage_day_itself_is_silent` and is moved here unchanged.
 *
 * THE TWO PREDICATES ARE DIFFERENT QUESTIONS AND MUST NOT BE COLLAPSED.
 *
 *   - `beginsBeforeCoverage()` asks whether the window reaches back past the first page view. Its
 *     consequence is a SENTENCE: the count is short by an unknown amount.
 *   - `straddles()` asks whether it reaches back past it AND ends at or after it. Its consequence
 *     is WITHHOLDING a comparison, because such a window's count is a real non-zero number taken
 *     over only part of the window, so a delta against it looks sound and is not.
 *
 * A window lying WHOLLY before coverage begins before it and straddles nothing: its count is zero
 * and `MerchantAnalyticsFigures::comparison()` already has a deliberate stated answer for a zero
 * baseline. A first version of the straddle guard fired there too and reddened seven tests that
 * encode that answer; suppressing it would have replaced a statement with silence.
 *
 * TENANCY IS WRITTEN BY HAND AND NOTHING ELSE WILL DO IT. `shetabit_visits` carries `store_id`
 * and the model is NOT in `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and no predicate is added for ANY principal -- merchant, operator or guest -- and
 * `null_tenant => 'open'` means an unresolved tenant adds nothing either. Without the `where`
 * below, one tenant's long log would make every other tenant's short one look complete, and a
 * single-tenant fixture cannot see the difference.
 *
 * ONE UNBOUNDED AGGREGATE PER CALL, carried rather than fixed. `shetabit_visits` is indexed on
 * `store_id` alone, so this `MIN()` scans the store's whole visit history on every analytics
 * render, export and scheduled send. It is behind `Manage Reports`, so it is not an
 * unauthenticated amplifier; the composite `(store_id, created_at)` index that would fix it is a
 * PERSISTENT MIGRATION and therefore the owner's decision, already recorded against the referrer
 * breakdown (`GAP-227`(f)). This class changes neither the query nor its cost: it is the same
 * single aggregate the figures class used to run in a private helper of its own, moved here whole
 * so a second caller can reach it. That helper is GONE -- `MerchantAnalyticsFigures` no longer
 * declares a method named `visitCoverageStart`, and the name is written apart from its class here
 * because a citation naming a method that does not exist reads as verified and is not.
 */
final class VisitCoverage
{
    private function __construct(
        private readonly int $storeId,
        private readonly ?CarbonImmutable $recordedFrom,
    ) {}

    public static function forStore(int $storeId): self
    {
        // `LedgerCoverage` refuses the same input for the same reason: accepting 0 would answer
        // "nothing recorded, and that is fine" for a store that is not a store.
        if ($storeId <= 0) {
            throw new \InvalidArgumentException('VisitCoverage needs a positive store id, got '.$storeId.'.');
        }

        $first = Visit::query()
            ->where('store_id', $storeId)
            ->min('created_at');

        return new self($storeId, $first === null ? null : CarbonImmutable::parse($first));
    }

    /** This store has never had a page view attributed to it. */
    public function hasNothingRecorded(): bool
    {
        return $this->recordedFrom === null;
    }

    /** The first page view attributed to this store, or null when there is none. */
    public function recordedFrom(): ?CarbonImmutable
    {
        return $this->recordedFrom;
    }

    /**
     * Does this window reach back past the first attributed page view?
     *
     * False when nothing is recorded: that is the no-page-views case, which the figures already
     * answer by refusing the division outright, and a coverage sentence on top of it would answer
     * the same question a second time and differently.
     */
    public function beginsBeforeCoverage(CarbonInterface $from): bool
    {
        if ($this->recordedFrom === null) {
            return false;
        }

        return $this->recordedFrom->startOfDay()->greaterThan(CarbonImmutable::parse($from)->startOfDay());
    }

    /** Does this window BEGIN before coverage and END at or after it? See the class docblock. */
    public function straddles(CarbonInterface $from, CarbonInterface $to): bool
    {
        if ($this->recordedFrom === null) {
            return false;
        }

        return $this->beginsBeforeCoverage($from)
            && $this->recordedFrom->startOfDay()->lessThanOrEqualTo(CarbonImmutable::parse($to)->startOfDay());
    }

    /**
     * The window a visit-derived figure may be read over, or null when there is none.
     *
     * Open-ended, exactly as `LedgerCoverage::window()` is: the recorded period runs from its
     * start to now. Nothing reads figures over it yet -- the screen deliberately keeps the window
     * the merchant asked for and says which part of it has data, rather than silently narrowing
     * their period -- and it exists because that is the choice this object makes available. Which
     * of the two a surface wants is a product question; having no way to ask was the defect.
     */
    public function window(): ?MetricWindow
    {
        if ($this->recordedFrom === null) {
            return null;
        }

        return MetricWindow::since($this->recordedFrom->startOfDay());
    }

    /**
     * THE STATEMENT OF FACT, said once on a screen that has a start to state.
     *
     * NOT THE SAME SENTENCE AS `partialPeriodNote()` AND DELIBERATELY WORDED APART. That one is a
     * WARNING attached to a figure whose window is short; this is the date itself, which is what
     * the money tiles state unconditionally through their own period. Two sentences that could
     * satisfy a search for each other would make either test vacuous.
     *
     * Empty when nothing is recorded: there is no date, and an empty sentence is not a disclosure.
     */
    public function recordedFromStatement(): string
    {
        if ($this->recordedFrom === null) {
            return '';
        }

        return __('This store\'s page-view record begins on :date; visits before that were not attributed to any store.', [
            'date' => $this->day($this->recordedFrom),
        ]);
    }

    /**
     * The sentence a figure carries when ITS window reaches back past coverage -- EMPTY when it
     * does not, which is most of the time and is the point.
     *
     * THREE WAYS THIS RETURNS NOTHING, each for its own reason:
     *
     *   - NOTHING RECORDED. The figures already answer that by refusing the division outright.
     *   - THE WINDOW STARTS AT OR AFTER COVERAGE. Nothing is missing, so there is nothing to say.
     *     A permanent "data may be incomplete" note on every render is not a disclosure, it is
     *     wallpaper: merchants stop reading it and the real warning loses its meaning.
     *   - NO VISITS IN THIS WINDOW even though the store has logged some. Same reason as the
     *     first: the refusal already covers it.
     *
     * IT DOES NOT RE-SCOPE THE FIGURES. The window stays exactly as the merchant asked for it and
     * the sentence says which part of it has data. Silently narrowing the period to the covered
     * one would answer a question they did not ask and would make the visits tile disagree with
     * the Orders tile beside it.
     *
     * The leading space is the caller's old behaviour, kept so the composed hints are byte-identical.
     */
    public function partialPeriodNote(CarbonInterface $from, int $visits): string
    {
        if ($this->recordedFrom === null || $visits <= 0 || ! $this->beginsBeforeCoverage($from)) {
            return '';
        }

        return ' '.__('Page views are recorded against this store from :date, so this period is only partly covered. Earlier visits were not attributed to any store and cannot be counted here.', [
            'date' => $this->day($this->recordedFrom),
        ]);
    }

    /**
     * Said when the EARLIER window is the one outside coverage, so its figure is understated and
     * the delta is withheld. Separate from the note above because the two describe different
     * windows and a merchant who sees one must not be told the other.
     */
    public static function baselineUncoveredNote(): string
    {
        return __('No change against the earlier period is shown: that period reaches back before page views were recorded against this store, so its figure would be understated and the comparison would report a trend that did not happen.');
    }

    /**
     * `isoFormat` over `format` so the month name is translated, with the locale passed explicitly
     * rather than relying on Carbon's global one being in step with the app's; and U+2066..U+2069
     * because an unwrapped Western-digit date reorders itself inside an Arabic sentence.
     */
    private function day(CarbonImmutable $date): string
    {
        return "\u{2066}".$date->locale(app()->getLocale())->isoFormat('D MMM YYYY')."\u{2069}";
    }
}
