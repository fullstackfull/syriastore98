<?php

namespace App\Http\Controllers;

use App\Support\Metrics\MerchantAnalyticsFigures;
use Illuminate\Http\Request;

/**
 * THE MERCHANT ANALYTICS SCREEN. P5-4 / ANA-001…ANA-004.
 *
 * ONE READ AND NO WRITES. The store comes from `getCurrentStore()` and the currency from that
 * store's own row -- NEVER from the request, which is the whole of the tenancy argument here.
 *
 * ANA-002 ADDED THE ONE THING A CALLER DOES CONTROL: the period. This docblock used to say the
 * screen took no request input at all and therefore had nothing to validate; that is no longer
 * true, so it states what is taken and why it is safe instead of repeating a claim that has gone
 * stale. CLAUDE.md's warning is specifically that *a tenant predicate* built from caller-supplied
 * input is not a tenant check, and that has produced four separate defects here. A period is not a
 * tenant predicate: every query still carries the `store_id` resolved above, so what a merchant
 * chooses is only WHICH OF THEIR OWN DAYS to read. `AnalyticsPeriod::fromRequest()` is the only
 * reader of that input and resolves it through an allowlist and two clamps, never into SQL.
 *
 * WHY IT IS NOT A METHOD ON ReportController, AND THE REASON GIVEN HERE WAS TRUE WHEN WRITTEN AND
 * IS NOW HISTORY -- which is the point, because the stale half was the half a reader would act on.
 * This docblock said that class *"cannot run under the Feature suite for MOST of its handlers"* and
 * quoted the dialect census as a standing fact. **Those constructs are GONE as of 2026-12-01**:
 * CLAUDE.md records `MONTH(`, `YEAR(`, `DATE_FORMAT(` and `DAYNAME(` at ZERO in that file once
 * comments are stripped, `ChartReportsSuiteReachabilityTest` drives all three chart handlers on
 * SQLite, and `CouponValueAppliedDivergenceRecordTest` drives `order_reports_chart()` over HTTP to
 * read one of its tiles. So do not quote the figures from here; CLAUDE.md s1 owns them and marks
 * them historical.
 *
 * THE SEPARATION STANDS ON ITS OTHER GROUNDS, which is why nothing moves back. That class is 3,660
 * lines, and a surface whose whole purpose is to state figures honestly keeps its figures in
 * `MerchantAnalyticsFigures` -- Eloquent only, one definition per figure, every caveat carried --
 * rather than beside forty inline `+= (float)` accumulations in five period arms.
 *
 * AUTHORIZATION IS `ReportPermission`, REUSED RATHER THAN RE-DERIVED. It already encodes the
 * ordering this codebase gets wrong by default -- platform operator first (Laratrust has no
 * super-admin bypass, so `isAbleTo()` alone refuses the one principal who reads every store), then
 * the tenant OWNER (`creatorId() === id`, so a merchant created before a permission name existed is
 * not locked out of their own reports), then the named permission. Attached in `routes/web.php`; the
 * action is `index`, which `ReportPermission::ACTIONS` maps to the seeded `Manage Reports`. Nothing
 * new is seeded, because a permission name absent from `Utility::addNewData()` cannot exist as a row
 * and would evaluate false for everybody -- including the owner. That exact lockout has happened in
 * this repository (all six finance names were gated on while none was seeded).
 *
 * EVERY FIGURE HERE HAS A SETTLED LABEL. This docblock previously said the screen showed no
 * retention tile because PHASE-05-FOUR-FIGURE-LABELLING-PROPOSAL.md §3 was still with the owner.
 * Reconciled 2026-11-20: that §3 question IS owner decision D1, answered Option A and already
 * implemented in `LedgerCoverage`, so P5-6 added the `Repeat purchase` tile and nothing was
 * reopened. The screen now shows orders, page views, conversion, buyers and repeat purchase, plus
 * the ledger money tiles it inherits from `/finance` and the P5-5 coupon figure.
 */
class MerchantAnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId, $currencyCode] = $resolved;

        [$period, $periodWasAskedFor] = $this->chosenPeriod($request);

        return view('analytics.index', [
            // P5-R15: the money tiles follow the period only when one was ASKED for -- see
            // `MerchantAnalyticsFigures::forStore()`'s `$moneyFollowsThePeriod`.
            'figures' => MerchantAnalyticsFigures::forStore($storeId, $currencyCode, null, $period, $periodWasAskedFor),
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            'savedPeriods' => \App\Models\SavedView::forCurrentPrincipal(self::SCREEN)->get(),
            'periodKey' => $period->key(),
            'periodFrom' => $period->from()->toDateString(),
            'periodTo' => $period->to()->toDateString(),
            // For the date inputs' `max`: the browser should not offer a day that has not happened.
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            // ANA-003. The employee's own standing requests, with their last run so a schedule
            // that has never fired is visibly different from one that works.
            'schedules' => \App\Models\AnalyticsReportSchedule::forCurrentPrincipal()->get(),
            'scheduleFrequencies' => \App\Models\AnalyticsReportSchedule::frequencies(),
            'scheduleOutcomes' => \App\Models\AnalyticsReportSchedule::outcomes(),
            // ANA-009. The store's own floors, as typed -- see `MetricThreshold::rawFor()` for why
            // the form reads the raw rows rather than the checker's filtered view of them.
            'thresholds' => \App\Support\Analytics\MetricThreshold::rawFor($storeId),
            'thresholdMetrics' => \App\Support\Analytics\MetricThreshold::METRICS,
            /*
             * `D2` / `GAP-225` -- `ANA-009`'s trend, unusual-figure and forecast half.
             *
             * THE READINGS, NOT THE FIGURES. Each says whether it knows anything and why not, and
             * `MetricMovementReading` refuses a value on any state but `computed` -- so there is no
             * path by which a plausible stand-in for an absent measurement reaches this screen. That
             * invariant is the whole of the owner's "truthful indicators".
             *
             * AND THE RAW SETTINGS SEPARATELY, for the reason `MetricThreshold::rawFor()` records:
             * the reader REFUSES a value out of range, so a form showing the reader's filtered view
             * would present an empty field while the row still held the merchant's typo -- which
             * they would then re-save as empty, destroying the evidence of what they meant.
             */
            'movementReadings' => \App\Support\Analytics\MetricMovement::readingsFor($storeId),
            'movementSettings' => \App\Support\Analytics\MetricMovement::rawFor($storeId),
            'exportQuery' => $this->periodAsAsked($request),
        ]);
    }

    /**
     * P5-8 — WHAT THE DOWNLOAD LINK MUST SEND SO THE FILE IS THE SCREEN.
     *
     * `export()` has resolved its period through `chosenPeriod()` since ANA-002, and its comment
     * calls a file that ignores the filter "the worst available outcome". The handler was right and
     * the PAGE never asked: the screen's only download control was the bare export address, so a
     * merchant who filtered to a week and pressed Download got thirty days. Both export tests typed
     * the query string by hand, which is why they passed. Found 2026-11-22 by following the link.
     *
     * THE PERIOD AS IT WAS ASKED FOR, NOT AS IT WAS RESOLVED. Sending the resolved dates would give
     * the right rows and lose a disclosure: when a request is longer than the cap, the screen says
     * the period was shortened, and the file only says so if the export shortens it AGAIN. So the
     * link carries the same inputs `chosenPeriod()` reads -- the three period keys and the saved
     * view's id -- and the export arrives at the same answer by the same route.
     *
     * NOTHING ELSE TRAVELS, and nothing that is not a plain value. This becomes a URL on the page;
     * every key is named here rather than forwarded, and the export re-validates all four exactly
     * as it would had they been typed -- a saved view through its own ownership predicate.
     *
     * @return array<string, string>
     */
    private function periodAsAsked(Request $request): array
    {
        /*
         * THE BODY MOVED TO `AnalyticsPeriod::asAsked()` under `ANA-003`(c), unchanged, because it
         * now has four callers: this screen, the custom-report screen, and the carrier and finance
         * exports that `ANA-003`(c) added. The docblock above is the measurement that produced it
         * and stays here; the reasoning for the key set is in that method. A fourth copy of a
         * four-element list is how one of them ends up with three.
         */
        return \App\Support\Analytics\AnalyticsPeriod::asAsked($request);
    }

    /**
     * ANA-002 — THE SAVED-PERIOD SCREEN NAME, shared by the controller, the view and `SavedView`.
     *
     * A string literal in three files is how a saved view ends up written under one screen name and
     * read under another, which presents to a merchant as "my saved periods vanished".
     */
    public const SCREEN = 'analytics';

    /**
     * The period this request is for: an explicitly chosen one, or a saved one, or the default.
     *
     * PRECEDENCE IS EXPLICIT-BEATS-SAVED, and that ordering is deliberate. A merchant who picks a
     * period in the form means it for this request; a saved period is a starting point, not a lock.
     * The reverse order makes the filter look broken the first time somebody saves one.
     *
     * A SAVED VIEW IS NOT TRUSTED EITHER. `appliedFilters()` re-sanitises on read against the
     * screen's vocabulary -- the row outlives the code that wrote it -- and the result then goes
     * through `AnalyticsPeriod::fromRequest()` exactly as request input does, so a hand-written or
     * stale row cannot reach the window by a path the query string does not have.
     *
     * IT ALSO SAYS WHICH BRANCH IT TOOK, because "which period" and "did anybody ask for one" are
     * different questions and the money tiles turn on the second (P5-R15). `AnalyticsPeriod::
     * default()` is a fallback, not a choice: windowing the money half on it would narrow a figure
     * for every merchant who has never touched the filter. A SAVED VIEW *IS* a choice -- the
     * merchant saved it and selected it -- so it counts as asked for, exactly as the explicit form
     * does. The sibling finance report decides the same question with
     * `$request->filled(KEY_PERIOD)`; it has no saved views to consider.
     *
     * @return array{0: \App\Support\Analytics\AnalyticsPeriod, 1: bool} the period, and whether it was asked for
     */
    private function chosenPeriod(Request $request): array
    {
        $period = \App\Support\Analytics\AnalyticsPeriod::class;

        $input = $request->only([
            $period::KEY_PERIOD,
            $period::KEY_FROM,
            $period::KEY_TO,
        ]);

        if ($input !== [] && ($input[$period::KEY_PERIOD] ?? '') !== '') {
            return [$period::fromRequest($input), true];
        }

        /*
         * `ss_view` NAMES A ROW ID, so it is resolved through the model's OWN ownership predicate
         * (`forCurrentPrincipal` scopes to this store and this employee, and fails closed when either is absent) rather than by `find()`. A
         * `SavedView::find($id)` here would be the exact caller-supplied-identifier shape CLAUDE.md
         * records as the most productive defect pattern in this codebase: saved views are not in
         * `config/tenancy.php`'s `scoped_models`, so no global scope would add a predicate for
         * anybody, and one merchant could read another's saved filters by guessing an id.
         */
        $viewId = (int) $request->input('ss_view', 0);

        if ($viewId > 0) {
            $saved = \App\Models\SavedView::forCurrentPrincipal(self::SCREEN)
                ->where('id', $viewId)
                ->first();

            if ($saved !== null) {
                return [$period::fromRequest($saved->appliedFilters()), true];
            }
        }

        // No choice was made, so the money tiles keep the ledger's own coverage -- see the figures'
        // `$moneyFollowsThePeriod` for why a fallback must not narrow anybody's money.
        return [$period::default(), false];
    }

    /**
     * P5-8 — THE SAME FIGURES AS A FILE, WITH EVERY DISCLOSURE ATTACHED TO ITS OWN ROW.
     *
     * Phase 05's rule for exports is that they carry the same caveats as the screen and that an
     * export which drops one is a defect. This calls the SAME figures class with the SAME arguments
     * as `index()` -- no second query and no second definition -- and `FigureCsv` makes the period
     * and the limits columns rather than a footnote, so a spreadsheet cannot separate a number from
     * what it leaves out.
     *
     * The labels are repeated from `analytics/index.blade.php` on purpose: they are the only strings
     * that view chooses, and a test asserts the file's row set matches the screen's tile set so the
     * two cannot drift. Everything else -- value, period, disclosure -- comes from the figures.
     *
     * SAME GATE AS THE SCREEN, by sharing `resolveStore()` rather than re-deriving it. An export
     * route with a weaker guard than the screen it exports is a classic way to lose a control, and
     * the refusals here are the screen's refusals, including the operator-with-no-store case.
     */
    public function export(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId, $currencyCode] = $resolved;

        /*
         * ANA-002 — THE EXPORT HONOURS THE SAME PERIOD AS THE SCREEN, resolved by the same method.
         *
         * An export that ignored the filter would be the worst available outcome: a merchant
         * filters to one week, presses Download, and gets a thirty-day file whose rows are labelled
         * with the period they really cover -- so nothing is technically false and the figures are
         * still wrong for what was asked. P5-8's rule is that the file and the screen cannot
         * disagree about a number; after ANA-002 that has to include WHICH DAYS the number is for.
         */
        [$period, $periodWasAskedFor] = $this->chosenPeriod($request);

        // THE SAME RULE AS THE SCREEN, because this file IS the screen's download: a merchant who
        // exported an unfiltered page must get the figures that page showed them (P5-R15).
        $figures = MerchantAnalyticsFigures::forStore($storeId, $currencyCode, null, $period, $periodWasAskedFor);

        /*
         * ANA-003 — THE ROW SET MOVED TO `AnalyticsExportRows`, because it now has two callers.
         *
         * The scheduled export (`ScheduledReportRunner`) has to produce the SAME file as this
         * download. Copying the row set would have made two definitions of what the export
         * contains, so a later edit of one could leave a merchant's scheduled file and their
         * clicked file disagreeing -- the same class of defect as a figure and its caveat living in
         * different files. Nothing about the file changed; it is the same labels, the same
         * breakdowns and the same clamp row, in one place.
         */
        $rows = \App\Support\Analytics\AnalyticsExportRows::build($figures);

        return response(\App\Support\Metrics\FigureCsv::render($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="analytics.csv"',
        ]);
    }

    /**
     * ANA-003 — CREATE OR UPDATE A STANDING REQUEST FOR THIS EXPORT.
     *
     * THE PERIOD IS THE ONE ON SCREEN, resolved through `AnalyticsPeriod` exactly as `index()` does,
     * so a merchant saves the window they are looking at rather than a second description of it.
     * A clamped period is saved AS CLAMPED, for the same reason the screen shows the clamp: saving
     * the un-clamped request would store a period the merchant has never actually seen.
     *
     * THE RECIPIENT IS NOT A PARAMETER. It is written from the authenticated user's own account
     * address. An e-mail field here would make this an authenticated mail relay: store figures to
     * any address on the internet, on a timer. Sending to a colleague is a real feature and a real
     * decision -- who may receive another store's figures is the owner's call, not a text input.
     *
     * RE-SAVING A NAME UPDATES, which is the contract `SavedView` already has and the unique index
     * enforces: the merchant's intent is "this is what that schedule means now".
     */
    public function storeSchedule(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId] = $resolved;

        $user = auth('web')->user();

        if ($user === null) {
            return redirect()->route('analytics.index')->with('error', __('Permission denied.'));
        }

        /*
         * `ANA-003`(b) — A SCHEDULE MAY NOW NAME A CUSTOM REPORT, AND THE RESOLUTION IS THE WHOLE
         * OF THE SAFETY ARGUMENT.
         *
         * `custom_report` is OPTIONAL and its absence is the fixed analytics export — which is what
         * every schedule created before this meant and still means, so nothing about those rows
         * changes. When it IS present it is resolved through `CustomReportDefinitions::find()`,
         * i.e. against THIS store's own stored document, so a name belonging to another store's
         * report resolves to nothing and is refused rather than scheduled. A lookup by the posted
         * name alone would be the caller-supplied-identifier shape CLAUDE.md names as the most
         * productive defect class in this codebase.
         *
         * THE RETURN TARGET FOLLOWS THE SCREEN THE MERCHANT IS ON. A merchant scheduling a custom
         * report from `/analytics/reports` must land back on it with that report still selected;
         * sending them to `/analytics` would read as the form having lost their work.
         */
        $customReport = \App\Support\Reports\CustomReportDefinition::cleanName($request->input('custom_report'));

        /*
         * THE PERIOD IS RESOLVED BEFORE THE RETURN TARGET IS BUILT, AND FROM `chosenPeriod()`
         * RATHER THAN FROM `periodAsAsked()`. The latter reads `query()` only -- correct for the GET
         * screens that build their own links with it, and wrong here, because this form posts the
         * three period fields in the BODY. Measured: the merchant was sent back to an unfiltered
         * screen, so the window they had chosen looked lost the moment they scheduled it.
         *
         * Taking it from the RESOLVED period rather than from the raw input also means the screen
         * they land on shows the window that was actually STORED -- clamps included. Echoing the
         * request would send them to a window the row does not hold.
         */
        [$period] = $this->chosenPeriod($request);

        $back = $customReport === ''
            ? route('analytics.index')
            : route('analytics.reports', [
                \App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD => $period->key(),
                \App\Support\Analytics\AnalyticsPeriod::KEY_FROM => $period->from()->toDateString(),
                \App\Support\Analytics\AnalyticsPeriod::KEY_TO => $period->to()->toDateString(),
                'report' => $customReport,
            ]);

        if ($customReport !== ''
            && app(\App\Services\Reports\CustomReportDefinitions::class)->find($storeId, $customReport) === null) {
            return redirect()->route('analytics.reports')
                ->with('error', __('This report is not saved yet, so it cannot be scheduled. Save it first.'));
        }

        $validator = \Validator::make($request->all(), [
            // 60 is the column width. A name is a label, not a note.
            'name' => 'required|string|max:60',
            'frequency' => 'required|string|in:' . implode(',', array_keys(
                \App\Models\AnalyticsReportSchedule::frequencies()
            )),
        ]);

        if ($validator->fails()) {
            return redirect()->to($back)
                ->with('error', $validator->getMessageBag()->first());
        }

        $recipient = trim((string) $user->email);

        if ($recipient === '') {
            return redirect()->to($back)
                ->with('error', __('Your account has no e-mail address, so a report cannot be sent to you.'));
        }

        // The period was resolved above, where the return target needed it. The flag
        // `chosenPeriod()` also returns is discarded on purpose: `period_key` is NOT NULL, so the
        // row cannot record "nothing was chosen" and the runner must decide for itself what a
        // stored period means for money (P5-R15).
        $name = trim((string) $request->input('name'));

        $existing = \App\Models\AnalyticsReportSchedule::forCurrentPrincipal()
            ->where('name', $name)
            ->first();

        $schedule = $existing ?? new \App\Models\AnalyticsReportSchedule();

        $schedule->name = $name;
        /*
         * WRITTEN AS `null` AND NOT AS `''` WHEN THERE IS NO CUSTOM REPORT. The runner branches on
         * a non-empty string, so either would work today — and the COLUMN's meaning is "null is the
         * fixed export", which is what every pre-existing row holds. Writing an empty string would
         * put a second spelling of the same state in the table, and the next reader to compare
         * `=== null` would be wrong about half the rows.
         */
        $schedule->custom_report_name = $customReport === '' ? null : $customReport;
        $schedule->period_key = $period->key();
        $schedule->period_from = $period->from()->toDateString();
        $schedule->period_to = $period->to()->toDateString();
        $schedule->frequency = (string) $request->input('frequency');
        $schedule->is_active = true;

        /*
         * OWNERSHIP AND THE RECIPIENT, SET AS PROPERTIES. None of these four is fillable, so no
         * mass assignment -- from this request or anywhere else -- can place a schedule in another
         * store, under another employee, or pointed at another address.
         */
        $schedule->store_id = $storeId;
        $schedule->created_by = $user->id;
        $schedule->recipient_email = $recipient;

        /*
         * A NEW SCHEDULE IS DUE AT ITS FIRST INTERVAL, NOT IMMEDIATELY. Leaving `next_due_at` null
         * would make it due at once, so pressing Save would send a report the merchant did not ask
         * for yet -- and on a daily schedule they would get two on the first day. An UPDATE leaves
         * the existing due time alone, so renaming or re-pointing a schedule does not reset its
         * cadence.
         */
        if ($existing === null) {
            $schedule->next_due_at = app(\App\Services\Reports\ScheduledReportRunner::class)
                ->nextDue($schedule->frequency, \Carbon\CarbonImmutable::now());
        }

        $schedule->save();

        return redirect()->to($back)->with(
            'success',
            $existing === null ? __('Scheduled report created.') : __('Scheduled report updated.')
        );
    }

    /**
     * ANA-009 — THE MERCHANT SETS THE FLOOR. This is the configuration surface, and without it the
     * feature is not configurable, whatever the engine can do.
     *
     * THERE IS NO DEFAULT AND THIS HANDLER MUST NOT INVENT ONE. `MetricThreshold` ships no number:
     * a store has no floors until a merchant writes one, and nothing fires until then. So a blank
     * field here means "do not watch this metric" and is written as an empty string, NOT as zero --
     * a merchant who types 0 means "tell me if I take nothing at all", which is a real and different
     * instruction. `MetricThreshold::nonNegativeFloat()` makes the same distinction on the read side
     * and the two must not disagree.
     *
     * SAME MIDDLEWARE AS THE SCREEN, for the reason the route notes give: a write that decides what
     * the store gets alerted about must not be reachable by someone who cannot read the figures the
     * alert is about. `ReportPermission::ACTIONS` names this action explicitly rather than leaning
     * on the fail-closed fallback.
     *
     * THE STORE COMES FROM `resolveStore()`, never from the request -- so a merchant can only set
     * their own store's floors, and an operator who has selected no store is refused rather than
     * writing settings onto store 1 (GAP-223(b)).
     */
    public function storeThresholds(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId] = $resolved;

        $user = auth('web')->user();

        if ($user === null) {
            return redirect()->route('analytics.index')->with('error', __('Permission denied.'));
        }

        /*
         * `nullable` ON EVERY FIELD, because clearing a threshold is how a merchant turns the alert
         * off and must not be a validation error. The bounds are the same ones `MetricThreshold`
         * enforces on the read side: a floor is not negative, and a window is 1..365 days. Stating
         * them here as well is not duplication for its own sake -- the reader refuses silently
         * (skips the metric) and a silent refusal of something the merchant just typed would present
         * as "my setting did not save".
         */
        $rules = ['window_days' => 'nullable|integer|min:1|max:365'];

        foreach (\App\Support\Analytics\MetricThreshold::METRICS as $key => $spec) {
            $rules[$key] = 'nullable|numeric|min:0';
        }

        $validator = \Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return redirect()->route('analytics.index')
                ->with('error', $validator->getMessageBag()->first());
        }

        foreach (\App\Support\Analytics\MetricThreshold::METRICS as $key => $spec) {
            $value = $request->input($key);

            // An empty field is "not configured" and is stored as such. `trim` so a field holding
            // only spaces is the same instruction as an empty one.
            $value = ($value === null) ? '' : trim((string) $value);

            \App\Models\Setting::putForStore($spec['setting'], $value, $storeId, $user->id);
        }

        $window = $request->input('window_days');
        $window = ($window === null) ? '' : trim((string) $window);

        \App\Models\Setting::putForStore(
            \App\Support\Analytics\MetricThreshold::WINDOW_SETTING,
            $window,
            $storeId,
            $user->id
        );

        /*
         * THE CONFIRMATION SAYS WHAT WILL HAPPEN, not just that something saved. A merchant who
         * clears every field has switched the alerts off and should be told so plainly rather than
         * reading "updated" and wondering.
         */
        $configured = \App\Support\Analytics\MetricThreshold::configuredFor($storeId);

        return redirect()->route('analytics.index')->with(
            'success',
            $configured === []
                ? __('Metric alerts are off: no threshold is set.')
                : __('Metric alert thresholds updated.')
        );
    }

    /**
     * `D2` / `GAP-225` — THE MERCHANT DEFINES "SIGNIFICANT" AND "UNUSUAL". NOBODY ELSE MAY.
     *
     * The owner's `D2` asked for *"configurable infrastructure and truthful indicators"* and
     * forbade *"unsupported forecasts, business thresholds or default recipients"*. This is the
     * configurable half: without a form, `MetricMovement` is infrastructure the merchant whose
     * business judgement it encodes cannot reach.
     *
     * THERE IS NO DEFAULT AND THIS HANDLER MUST NOT INVENT ONE, exactly as `storeThresholds()`
     * must not. A blank field means "do not judge this" and is written as an empty string, NOT as
     * zero: `MetricMovement` refuses a zero on read because zero baseline windows is no baseline, a
     * zero deviation makes every figure unusual and a zero significance makes every change a drop
     * — each of which produces a surface that cries wolf.
     *
     * THERE IS NO FORECAST FIELD, AND THE ABSENCE IS THE DECISION. `MetricMovement::MODELS` is
     * empty: this product implements no forecasting model, so a field here would offer a merchant a
     * choice between nothing and nothing. The card says so in words instead.
     *
     * THE STORE COMES FROM `resolveStore()`, NEVER FROM THE REQUEST, so a merchant can only define
     * their own store's rules and an operator who has selected no store is refused rather than
     * writing settings onto store 1 (`GAP-223(b)`).
     *
     * SAME MIDDLEWARE AS THE SCREEN AND THE FLOOR: a write that decides what the store calls a drop
     * must not be reachable by somebody who cannot read the figures the judgement is about.
     */
    public function storeMovementSettings(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId] = $resolved;

        $user = auth('web')->user();

        if ($user === null) {
            return redirect()->route('analytics.index')->with('error', __('Permission denied.'));
        }

        /*
         * `nullable` ON EVERY FIELD, because clearing a rule is how a merchant turns the judgement
         * off and must not be a validation error. `min:1` rather than `min:0` on all three, which
         * matches what `MetricMovement` enforces on the read side: the reader refuses a zero
         * SILENTLY (it reads as not configured), and a silent refusal of something the merchant just
         * typed presents as "my setting did not save".
         *
         * THE UPPER BOUNDS ARE UNITS, NOT POLICY. A baseline longer than a year of weekly windows,
         * or a deviation over a thousand per cent, is a typo rather than a judgement; neither number
         * says anything about what a reasonable rule is, and the reader imposes neither.
         */
        $validator = \Validator::make($request->all(), [
            \App\Support\Analytics\MetricMovement::BASELINE_WINDOWS_SETTING => 'nullable|integer|min:1|max:52',
            \App\Support\Analytics\MetricMovement::DEVIATION_PERCENT_SETTING => 'nullable|numeric|min:1|max:1000',
            \App\Support\Analytics\MetricMovement::SIGNIFICANCE_PERCENT_SETTING => 'nullable|numeric|min:1|max:1000',
        ]);

        if ($validator->fails()) {
            return redirect()->route('analytics.index')
                ->with('error', $validator->getMessageBag()->first());
        }

        foreach (\App\Support\Analytics\MetricMovement::SETTINGS as $name) {
            $value = $request->input($name);

            // `trim` so a field holding only spaces is the same instruction as an empty one.
            $value = ($value === null) ? '' : trim((string) $value);

            \App\Models\Setting::putForStore($name, $value, $storeId, $user->id);
        }

        /*
         * THE CONFIRMATION SAYS WHAT WILL HAPPEN rather than that something saved, and it reads the
         * same object the card reads. A merchant who clears every field has switched the judgements
         * off and should be told plainly; one who set the anomaly rule only half way has configured
         * nothing, and the reader is the only thing that knows that.
         */
        $readings = \App\Support\Analytics\MetricMovement::readingsFor($storeId);

        $anyKnown = $readings['significance']->isKnown() || $readings['anomaly']->isKnown();

        return redirect()->route('analytics.index')->with(
            'success',
            $anyKnown
                ? __('Trend and unusual-figure rules updated.')
                : __('No trend or unusual-figure rule is set, so nothing is called a drop and nothing is called unusual.')
        );
    }

    /**
     * ANA-003 (d) — PAUSE OR RESUME A STANDING REQUEST, WITHOUT DESTROYING IT.
     *
     * WHAT WAS WRONG. `is_active` has existed since ANA-003 and `ScheduledReportRunner::runDue()`
     * has always filtered on it, so the engine could stop a schedule from the day it shipped —
     * and nothing after `storeSchedule()` ever wrote the column. The merchant's only control was
     * `destroySchedule()`, which DELETES: silencing a daily report for a week cost the name, the
     * period and the cadence, to be rebuilt from memory afterwards. The requirement row calls that
     * "IMPLEMENTED BUT UNREACHABLE — which for this requirement is ABSENT".
     *
     * THE DESIRED STATE IS SENT, NOT TOGGLED, and that is a correctness choice rather than a
     * stylistic one. A toggle applied twice — a double submit, a re-POST after a back button, two
     * tabs open on the same screen — lands on the opposite of what the merchant pressed, and the
     * screen gives no indication of which state it reached. Sending `active` makes the request
     * idempotent: pressing Pause twice leaves it paused, which is what the second press meant.
     * `boolean` validation rather than a cast, so a value that is neither is refused in words
     * instead of silently reading as `false` and pausing a report somebody tried to resume.
     *
     * THE ID IS RESOLVED THROUGH THE OWNERSHIP PREDICATE, never `find()` — the same reasoning as
     * `destroySchedule()` below it, and the reason is `analytics_report_schedules` being absent
     * from `config/tenancy.php`'s `scoped_models`: no global scope adds a predicate for anybody,
     * so a bare `find()` would let one merchant silence another's report by guessing an id.
     * `forCurrentPrincipal()` scopes to the store AND the employee and fails closed when either is
     * absent.
     *
     * `$id` IS A METHOD ARGUMENT, so it is the ROUTE parameter and a posted `id` cannot change it.
     * `Request::__get` reads `all()` BEFORE route parameters, so `$request->id` would have been
     * the opposite answer — see the skill's "which request key does the handler read?".
     *
     * NOTHING ELSE ON THE ROW IS TOUCHED. `next_due_at` in particular is left alone: a schedule
     * resumed after its due time passes is due at once, which is the honest reading of "resume",
     * and recomputing it here would silently postpone the next report a merchant has just asked
     * to start receiving again.
     */
    public function setScheduleActive(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        $validator = \Validator::make($request->all(), [
            'active' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return redirect()->route('analytics.index')
                ->with('error', $validator->getMessageBag()->first());
        }

        $schedule = \App\Models\AnalyticsReportSchedule::forCurrentPrincipal()
            ->where('id', (int) $id)
            ->first();

        if ($schedule === null) {
            return redirect()->route('analytics.index')->with('error', __('Scheduled report not found.'));
        }

        $active = $request->boolean('active');

        $schedule->is_active = $active;
        $schedule->save();

        return redirect()->to($this->scheduleScreen($schedule))->with(
            'success',
            $active ? __('Scheduled report resumed.') : __('Scheduled report paused.')
        );
    }

    /**
     * ANA-003 — stop a standing request.
     *
     * THE ID IS RESOLVED THROUGH THE OWNERSHIP PREDICATE, never `find()`.
     * `analytics_report_schedules` is not in `config/tenancy.php`'s `scoped_models`, so no global
     * scope adds a predicate for anybody and a bare `find()` would let one merchant delete
     * another's schedule by guessing an id -- the pattern CLAUDE.md names as the most productive
     * defect class in this codebase.
     */
    public function destroySchedule(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        $schedule = \App\Models\AnalyticsReportSchedule::forCurrentPrincipal()
            ->where('id', (int) $id)
            ->first();

        if ($schedule === null) {
            return redirect()->route('analytics.index')->with('error', __('Scheduled report not found.'));
        }

        $screen = $this->scheduleScreen($schedule);

        $schedule->delete();

        return redirect()->to($screen)->with('success', __('Scheduled report stopped.'));
    }

    /**
     * `ANA-003`(b) — WHICH SCREEN A SCHEDULE BELONGS TO, taken from the SCHEDULE and not the request.
     *
     * A merchant who pauses or stops a schedule from the custom-report screen must land back on it;
     * being thrown to `/analytics` reads as the control having done something else. The obvious
     * implementation is a `back` or `redirect` field in the form, and that is an open-redirect
     * surface for the sake of one hop — so the destination is DERIVED from the row that was just
     * changed, which the handler has already resolved through `forCurrentPrincipal()`. There is
     * nothing for a caller to supply and nothing to validate.
     */
    private function scheduleScreen(\App\Models\AnalyticsReportSchedule $schedule): string
    {
        $report = trim((string) ($schedule->custom_report_name ?? ''));

        return $report === ''
            ? route('analytics.index')
            : route('analytics.reports', ['report' => $report]);
    }

    /**
     * ANA-003(b) — THE CUSTOM REPORT SCREEN: define a report, keep it, run it over any window.
     * =============================================================================================
     *
     * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `ANA-003` cell has carried this gap unchanged
     * since 2026-11-22: *"NOT IMPLEMENTED — custom reports. A merchant cannot define a report:
     * choose columns, measures or groupings, anywhere. The only schedulable artefact is the fixed
     * analytics export. This is what keeps the row PARTIAL."* It is the requirement's core, and it
     * is ordinary engineering rather than an owner decision — so it is built.
     *
     * ONE SCREEN, THREE STATES, AND NO SECOND PAGE. The list of saved reports, the form that
     * defines one, and the result of running one all live here, because a merchant defining a
     * report wants to see what it produces immediately and a separate "run" page would make the
     * definition a thing you submit and hope for. `?report=<name>` selects which to run; with no
     * such parameter the screen is the list and the form.
     *
     * THE PERIOD IS `chosenPeriod()`'s, SHARED WITH `/analytics` AND ITS EXPORT. That is why a
     * definition stores no window: the same report reads any period, the period is in the URL so
     * it can be bookmarked and sent, a saved period applies to it, and the clamp disclosure comes
     * through unchanged. One resolver means this screen cannot disagree with the analytics screen
     * about which days a figure covers.
     *
     * THE REPORT NAME IS NOT A TENANT PREDICATE AND IS NOT TRUSTED AS AN IDENTIFIER. It is resolved
     * through `CustomReportDefinitions::find()`, which reads THIS STORE'S OWN document — so a name
     * naming another store's report resolves to nothing rather than to their report. That is the
     * difference CLAUDE.md records as the most productive defect class here: the predicate is the
     * store resolved from the session, and the request only chooses among rows already inside it.
     */
    public function customReports(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId, $currencyCode] = $resolved;

        [$period, ] = $this->chosenPeriod($request);

        $definitions = app(\App\Services\Reports\CustomReportDefinitions::class)->forStore($storeId);

        $selected = null;
        $run = null;

        $asked = \App\Support\Reports\CustomReportDefinition::cleanName($request->query('report'));

        if ($asked !== '' && array_key_exists($asked, $definitions)) {
            $selected = $definitions[$asked];
            $run = \App\Support\Reports\CustomReportRun::compute($storeId, $currencyCode, $selected, $period);
        }

        /*
         * THE SCHEDULES FOR THE REPORT ON SCREEN, so "schedule a report, see what was sent" is one
         * screen rather than two. `forCurrentPrincipal()` scopes to this store AND this employee and
         * fails closed when either is absent -- a schedule is one person's standing request, and the
         * filter is applied in PHP because `custom_report_name` is not indexed and a merchant holds
         * a handful of rows.
         */
        $schedules = [];

        /*
         * AND THE SCHEDULES WHOSE REPORT IS GONE, which is the other half of "see what was sent".
         *
         * A merchant may delete a definition a schedule names -- nothing stops them, and the runner
         * answers `OUTCOME_SKIPPED_NO_REPORT` from then on. If the list of schedules were only ever
         * drawn INSIDE the result card, such a schedule would be invisible on every screen in the
         * product: there is no report to select, so the card never renders, and a standing request
         * that silently sends nothing is exactly the "fails silently" shape this surface exists to
         * prevent. They are collected separately so the screen can name them and offer Stop.
         */
        $orphanSchedules = [];

        foreach (\App\Models\AnalyticsReportSchedule::forCurrentPrincipal()->get() as $row) {
            $named = trim((string) ($row->custom_report_name ?? ''));

            if ($named === '') {
                // A schedule for the fixed export. It belongs to `/analytics`, not to this screen.
                continue;
            }

            if ($selected !== null && $named === $selected->name()) {
                $schedules[] = $row;

                continue;
            }

            if (! array_key_exists($named, $definitions)) {
                $orphanSchedules[] = $row;
            }
        }

        return view('analytics.custom-reports', [
            'schedules' => $schedules,
            'orphanSchedules' => $orphanSchedules,
            'scheduleFrequencies' => \App\Models\AnalyticsReportSchedule::frequencies(),
            'scheduleOutcomes' => \App\Models\AnalyticsReportSchedule::outcomes(),
            'definitions' => $definitions,
            'selected' => $selected,
            'run' => $run,
            'dimensions' => \App\Support\Reports\CustomReportDefinition::dimensions(),
            'measures' => \App\Support\Reports\CustomReportDefinition::measures(),
            'orderStates' => \App\Support\Reports\CustomReportDefinition::orderStates(),
            'maxReports' => \App\Services\Reports\CustomReportDefinitions::MAX_REPORTS,
            'maxMeasures' => \App\Support\Reports\CustomReportDefinition::MAX_MEASURES,
            'periodOptions' => \App\Support\Analytics\AnalyticsPeriod::options(),
            /*
             * `ANA-002`(e) / `ANA-003`(b) — THE SAME SAVED PERIODS AS `/analytics`, UNDER THE SAME
             * SCREEN KEY, AND THAT IS A DECISION RATHER THAN A SHORTCUT.
             *
             * A saved period is a window ("Ramadan campaign", "the 2026 launch"), not a window
             * bound to one screen: the two screens share `AnalyticsPeriod` exactly, share the
             * `Manage Reports` door exactly, and `chosenPeriod()` already resolves `ss_view`
             * against `self::SCREEN` on BOTH of them, so the rows were usable here by URL before
             * this slice offered them. Minting a second screen key would have split one merchant's
             * windows into two lists that cannot see each other, and would have needed matching
             * entries in `ReportSavedPeriod::SCREENS`, `SavedViewPolicy::SCREEN_PERMISSION` and
             * `TableFilterMemory::VOCABULARY` -- three shared maps -- to express nothing new.
             *
             * `forCurrentPrincipal()` and never `find()`: `SavedView` is in no `scoped_models`
             * allowlist, so no global scope adds a predicate for anybody and a bare lookup by id
             * would read another employee's saved filters.
             */
            'savedPeriods' => \App\Models\SavedView::forCurrentPrincipal(self::SCREEN)->get(),
            'periodKey' => $period->key(),
            'periodFrom' => $period->from()->toDateString(),
            'periodTo' => $period->to()->toDateString(),
            'periodLabel' => $period->label(),
            'periodToday' => \Carbon\CarbonImmutable::now()->toDateString(),
            'currencyCode' => $currencyCode,
            'exportQuery' => $this->periodAsAsked($request) + ($selected === null ? [] : ['report' => $selected->name()]),
        ]);
    }

    /**
     * ANA-003(b) — SAVE OR REPLACE A DEFINITION.
     *
     * THE VALIDATION IS THE VOCABULARY'S, NOT A SECOND COPY OF IT.
     * `CustomReportDefinition::fromArray()` is the one place a grouping or a measure is recognised,
     * and it drops anything outside its closed sets. So this handler's job is to report WHY a
     * refusal happened in words a merchant can act on — "choose at least one column" is useful,
     * "the request was invalid" is not — and never to re-derive what is acceptable. A second list
     * here is how the form comes to offer an option the store refuses, or accept one it does not
     * offer.
     *
     * A NAME IS REQUIRED AND RE-SAVING ONE REPLACES IT, which is the contract the sibling writes on
     * `/analytics` already have (`SavedView`, `AnalyticsReportSchedule`): the merchant's intent is
     * "this is what that report means now". The screen says so beside the name field, because a
     * silent replacement of somebody else's shared definition would be a surprise.
     */
    public function storeCustomReport(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId] = $resolved;

        $user = auth('web')->user();

        if ($user === null) {
            return redirect()->route('analytics.reports')->with('error', __('Permission denied.'));
        }

        $definition = \App\Support\Reports\CustomReportDefinition::fromArray([
            'name' => $request->input('name'),
            'dimension' => $request->input('dimension'),
            'measures' => $request->input('measures'),
            'order_state' => $request->input('order_state'),
        ]);

        if ($definition === null) {
            /*
             * THREE CAUSES, NAMED SEPARATELY, because a merchant can only fix the one that applies.
             * `fromArray()` deliberately answers a single null — it is the reader's contract too,
             * and a reader wants one answer — so the distinction is drawn here, from the raw input,
             * rather than by giving the value object a second return shape nobody else needs.
             */
            if (\App\Support\Reports\CustomReportDefinition::cleanName($request->input('name')) === '') {
                return redirect()->route('analytics.reports')
                    ->with('error', __('Give the report a name so you can find it again.'));
            }

            if (! array_key_exists((string) $request->input('dimension'), \App\Support\Reports\CustomReportDefinition::dimensions())) {
                return redirect()->route('analytics.reports')
                    ->with('error', __('Choose what each row of the report should be.'));
            }

            return redirect()->route('analytics.reports')
                ->with('error', __('Choose at least one column for the report.'));
        }

        $reason = app(\App\Services\Reports\CustomReportDefinitions::class)
            ->remember($storeId, $definition, $user->id);

        if ($reason === \App\Services\Reports\CustomReportDefinitions::TOO_MANY) {
            return redirect()->route('analytics.reports')->with('error', __(
                'This store already has :count saved reports, which is the most it can keep. Delete one you no longer use.',
                ['count' => \App\Services\Reports\CustomReportDefinitions::MAX_REPORTS]
            ));
        }

        if ($reason !== '') {
            return redirect()->route('analytics.reports')->with('error', __('The report could not be saved.'));
        }

        /*
         * STRAIGHT TO THE RESULT, carrying the period that was on screen. Saving a report and then
         * being returned to an empty form is the interaction that makes a merchant press Save
         * twice; what they asked for is the report.
         */
        return redirect()->route('analytics.reports', $this->periodAsAsked($request) + ['report' => $definition->name()])
            ->with('success', __('Report saved.'));
    }

    /**
     * ANA-003(b) — DELETE A DEFINITION.
     *
     * THE NAME TRAVELS IN THE BODY AND NOT IN THE PATH, which is a deliberate difference from
     * `destroySchedule()`'s `{id}`. The identifier here is text a merchant typed — it can contain a
     * slash, a question mark, or Arabic letters — and a path segment is the one place those three
     * are each a separate encoding problem. A body field has no such edges, and there is no id to
     * guess in the first place: `CustomReportDefinitions::forget()` reads THIS store's document, so
     * a name belonging to another store's report deletes nothing.
     *
     * `$request->input('name')` IS READ ONCE AND NOTHING ELSE IS. This route takes no route
     * parameter at all, so the `Request::__get` ordering trap CLAUDE.md records — `all()` before
     * route parameters — has nothing to confuse here.
     */
    public function destroyCustomReport(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId] = $resolved;

        $user = auth('web')->user();

        if ($user === null) {
            return redirect()->route('analytics.reports')->with('error', __('Permission denied.'));
        }

        $service = app(\App\Services\Reports\CustomReportDefinitions::class);
        $name = \App\Support\Reports\CustomReportDefinition::cleanName($request->input('name'));

        if ($name === '' || $service->find($storeId, $name) === null) {
            return redirect()->route('analytics.reports')->with('error', __('That report no longer exists.'));
        }

        $service->forget($storeId, $name, $user->id);

        return redirect()->route('analytics.reports')->with('success', __('Report deleted.'));
    }

    /**
     * ANA-003(b) + P5-8 — THE SAME REPORT AS A FILE, WITH EVERY DISCLOSURE IN IT.
     *
     * Phase 05's export rule is that a file carries the same caveats as the screen and that an
     * export dropping one is a defect. This runs the SAME definition through the SAME
     * `CustomReportRun` with the SAME period resolver as `customReports()` — one computation, so
     * there is no second definition of what the file contains — and then writes, in order: the
     * report's name, the period, the population rule, the row filter, every column's own
     * definition, the rows, the total row with what each total MEANS, and the caveats and counts.
     *
     * THE DISCLOSURES ARE ROWS, NOT A FOOTNOTE, for `FigureCsv`'s own reason: a spreadsheet is
     * sorted, filtered and copied out of, and anything that is not a cell beside the number does
     * not survive that. The partial-bucket flag is a CELL on its own row for the same reason — a
     * merchant who sorts this file by order value must still be able to see that the first month is
     * half a month.
     *
     * SAME GATE AS THE SCREEN, by sharing `resolveStore()`. An export route with a weaker guard
     * than the surface it exports is how a control gets lost.
     */
    public function exportCustomReport(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_array($resolved)) {
            return $resolved;
        }

        [$storeId, $currencyCode] = $resolved;

        $definition = app(\App\Services\Reports\CustomReportDefinitions::class)
            ->find($storeId, $request->query('report'));

        if ($definition === null) {
            return redirect()->route('analytics.reports')->with('error', __('That report no longer exists.'));
        }

        [$period, ] = $this->chosenPeriod($request);

        $run = \App\Support\Reports\CustomReportRun::compute($storeId, $currencyCode, $definition, $period);

        return response(
            \App\Support\Metrics\FigureCsv::render(\App\Support\Reports\CustomReportCsv::rows($run)),
            200,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                /*
                 * A FIXED FILENAME, and the report's own name is the FIRST CELL of the file
                 * instead. A merchant-typed name in a `Content-Disposition` header is a header
                 * injection surface and a cross-browser encoding problem at once, and neither is
                 * worth solving to save a reader one glance at row 1.
                 */
                'Content-Disposition' => 'attachment; filename="custom-report.csv"',
            ]
        );
    }

    /**
     * The screen's two refusals, in one place so `index()` and `export()` cannot diverge.
     *
     * @return array{0: int, 1: string}|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore()
    {
        /*
         * AN OPERATOR WHO HAS CHOSEN NO STORE IS REFUSED, not shown store 1. `getCurrentStore()`
         * (helper.php) returns the HARDCODED LITERAL 1 for a `super admin`, so without this check the
         * platform operator would be shown one particular merchant's analytics as though they were
         * "the" figures. The condition and the message are StoreFinanceController's, reused: for an
         * operator who has chosen nothing, no store is in fact selected. `dashboard` rather than
         * `back()` because `back()` on a refused GET resolves to this handler and loops.
         *
         * The operator's own cross-tenant view is `/platform/analytics` (P5-7), which needs no store
         * selected precisely because it is about all of them.
         */
        $caller = auth()->user();

        if ($caller !== null
            && \App\Policies\UserPolicy::isOperator($caller)
            && empty($caller->current_store)) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        $storeId = (int) getCurrentStore();

        /*
         * NO STORE, NO SCREEN -- the same guard and the same reasoning as StoreFinanceController's
         * four null-store refusals. A delegated principal who holds a real report permission but
         * resolves no store would otherwise read figures computed with `where('store_id', 0)`. That
         * discloses nothing (no row in any tenant carries store_id 0) but it renders a page of
         * confident zeroes about nothing, which is precisely what this surface exists not to do.
         */
        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        /*
         * The store's own currency, read the way every other money surface in this application reads
         * it: the `defult_currancy` setting row, vendored misspelling and all, defaulting to USD.
         * It is passed to the figures so `assumingUnknownCurrencyIs()` can fold a null currency_code
         * on an order row into the store's own rather than refuse the tile.
         */
        $currencyCode = \App\Models\Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD';

        return [$storeId, (string) $currencyCode];
    }
}
