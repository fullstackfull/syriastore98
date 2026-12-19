<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\Setting;
use App\Models\User;
use App\Services\ReportAccess;
use App\Services\Reports\CustomReportDefinitions;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Metrics\MoneyText;
use App\Support\Reports\CustomReportDefinition;
use App\Support\Reports\CustomReportRun;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * `ANA-003` — CUSTOM REPORT DEFINITIONS, ON A PHONE. METADATA ONLY; NO MONEY, NO PII.
 * =================================================================================================
 *
 * The merchant web panel has let a merchant DEFINE a report since `ANA-003`(b)
 * ({@see \App\Http\Controllers\MerchantAnalyticsController::customReports()}): pick a grouping, one
 * or more measures and an optional order-state filter, give it a name, and keep it. The admin API
 * had NO door for the definition and the admin app NO screen, so a merchant away from a browser
 * could neither see their saved reports nor build one. This is that journey — list, save/replace,
 * delete — and it reuses the web screen's own value object and store entirely
 * ({@see CustomReportDefinition}, {@see CustomReportDefinitions}), so the panel and the phone
 * cannot disagree about what a definition is or where it lives.
 *
 * -------------------------------------------------------------------------------------------------
 * A DEFINITION IS METADATA. NO FIGURE IS COMPUTED HERE, SO NO MONEY TRAVELS AND NOTHING IS PII.
 * -------------------------------------------------------------------------------------------------
 *
 * A definition is three choices and a name — a grouping key, a list of measure keys, an optional
 * order-state integer. {@see CustomReportRun} is what turns a definition into figures (and those
 * figures carry money as the web screen's own composed strings); THIS door never runs it. So the
 * envelope carries no currency, no revenue, no customer — only the closed vocabulary and the
 * store's own saved definitions, which are the shop's agreed ways of measuring, not personal data.
 * Running a definition into figures is a later, separate slice with the money-string contract that
 * {@see MerchantAnalyticsSummaryApiController} documents; keeping it out keeps this journey clean.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **THE SAME PREDICATE THE WEB TWIN USES.** {@see ReportAccess::permits()} — operator first
 *      (`permissions_as_gates => false`, so `isAbleTo()` alone refuses the one principal who reads
 *      every store), THEN the tenant owner (`creatorId() === id`, so a merchant whose seeded role
 *      predates the permission name is not locked out of their own reports), THEN `Manage Reports`,
 *      the SAME name the web `analytics.reports` routes require. Store-unaware, in faithful parity.
 *   2. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.**
 *      {@see AdminApiStore::forPrincipal()} resolves the merchant's own store (and, for an operator,
 *      only one the operator selected — never store 1 by a literal; none selected is refused
 *      `no_store`). Every read and write names this `store_id`; `CustomReportDefinitions` reads no
 *      request input and writes onto `Setting` through its tenant-safe `booted()` hook.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 * The name that may be deleted or replaced travels in the BODY, never a path segment, exactly as
 * the web twin's `destroyCustomReport()` takes it — a merchant-typed name may hold a slash, a
 * question mark or Arabic letters, each a separate path-encoding edge, and a body field has none.
 *
 * -------------------------------------------------------------------------------------------------
 * REFUSALS ARE HTTP 200 + `status: 0`, KEYED ON `data.outcome`. NEVER A 401.
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped app force-clears its session on any 401, so a refusal here is a 200 with `status: 0`
 * and a machine `outcome` the client branches on, never the translated sentence. The save handler's
 * three input refusals are named separately — a merchant can only fix the one that applies — exactly
 * as the web twin names them.
 *
 * @see \App\Http\Controllers\MerchantAnalyticsController::customReports()      the web list twin
 * @see \App\Http\Controllers\MerchantAnalyticsController::storeCustomReport()  the web save twin
 * @see \App\Http\Controllers\MerchantAnalyticsController::destroyCustomReport() the web delete twin
 */
class CustomReportDefinitionApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's report routes require (`ReportPermission` `REPORTS`). No new name. */
    public const PERMISSION = 'Manage Reports';

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has selected no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /** The save was refused because the posted definition is not one. Carries a `field`. */
    private const OUTCOME_INVALID = 'invalid_definition';

    /** The save was refused because the store is already at `MAX_REPORTS`. */
    private const OUTCOME_TOO_MANY = 'too_many_reports';

    /** The delete named a report this store does not hold. */
    private const OUTCOME_NOT_FOUND = 'not_found';

    /** The run named a report this store does not hold. */
    private const OUTCOME_REPORT_NOT_FOUND = 'report_not_found';

    /**
     * `GET api/admin/analytics-custom-reports` — this store's saved report definitions and the
     * closed vocabulary a client needs to build one.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY. No figure is computed, so no money travels.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = $this->authorisedPrincipal($request);

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $definitions = app(CustomReportDefinitions::class)->forStore($storeId);

        return $this->success([
            'reports' => array_values(array_map(
                fn (CustomReportDefinition $d) => $this->projectDefinition($d),
                $definitions,
            )),
            'vocabulary' => $this->vocabulary(),
            'limits' => [
                'max_reports' => CustomReportDefinitions::MAX_REPORTS,
                'max_measures' => CustomReportDefinition::MAX_MEASURES,
                'max_name' => CustomReportDefinition::MAX_NAME,
            ],
            'store_id' => $storeId,
            'locale' => AdminApiStore::locale($request, $principal),
        ], 'analytics_custom_reports');
    }

    /**
     * `POST api/admin/analytics-custom-reports` — save a new definition or replace one of the same
     * name. The web twin's contract exactly: a name is required, re-saving a name replaces it, and
     * the vocabulary that validates is {@see CustomReportDefinition::fromArray()}'s own — never a
     * second copy of it here.
     *
     *     name          required; the merchant's label (<= MAX_NAME chars, control chars stripped).
     *     dimension     required; one grouping key from the vocabulary.
     *     measures       required; a list of measure keys; at least one, at most MAX_MEASURES.
     *     order_state   optional; an order-state integer, or absent for every state.
     */
    public function store(Request $request): JsonResponse
    {
        $principal = $this->authorisedPrincipal($request);

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $definition = CustomReportDefinition::fromArray([
            'name' => $request->input('name'),
            'dimension' => $request->input('dimension'),
            'measures' => $request->input('measures'),
            'order_state' => $request->input('order_state'),
        ]);

        if ($definition === null) {
            /*
             * THREE CAUSES, NAMED SEPARATELY, because a merchant can only fix the one that applies —
             * the same distinction the web twin draws, from the raw input, because `fromArray()`
             * deliberately answers a single null. The `field` is the machine key a client highlights.
             */
            $locale = AdminApiStore::locale($request, $principal);

            if (CustomReportDefinition::cleanName($request->input('name')) === '') {
                return $this->error(
                    ['outcome' => self::OUTCOME_INVALID, 'field' => 'name'],
                    __('Give the report a name so you can find it again.', [], $locale)
                );
            }

            if (! array_key_exists((string) $request->input('dimension'), CustomReportDefinition::dimensions())) {
                return $this->error(
                    ['outcome' => self::OUTCOME_INVALID, 'field' => 'dimension'],
                    __('Choose what each row of the report should be.', [], $locale)
                );
            }

            return $this->error(
                ['outcome' => self::OUTCOME_INVALID, 'field' => 'measures'],
                __('Choose at least one column for the report.', [], $locale)
            );
        }

        $reason = app(CustomReportDefinitions::class)->remember($storeId, $definition, $principal->id);

        if ($reason === CustomReportDefinitions::TOO_MANY) {
            return $this->error(
                ['outcome' => self::OUTCOME_TOO_MANY, 'max_reports' => CustomReportDefinitions::MAX_REPORTS],
                __(
                    'This store already has :count saved reports, which is the most it can keep. Delete one you no longer use.',
                    ['count' => CustomReportDefinitions::MAX_REPORTS],
                    AdminApiStore::locale($request, $principal)
                )
            );
        }

        if ($reason !== '') {
            return $this->error(
                ['outcome' => self::OUTCOME_INVALID],
                __('The report could not be saved.', [], AdminApiStore::locale($request, $principal))
            );
        }

        return $this->success([
            'report' => $this->projectDefinition($definition),
            'store_id' => $storeId,
        ], 'analytics_custom_report_saved');
    }

    /**
     * `DELETE api/admin/analytics-custom-reports` — remove a definition by name.
     *
     *     name   required; read ONCE from the body, never from a path parameter — the name is
     *            merchant-typed text, so it stays out of the URL exactly as the web twin keeps it.
     *
     * A name belonging to another store's report deletes nothing: `find()`/`forget()` read THIS
     * store's document, and `$storeId` is the principal's own resolved value.
     */
    public function destroy(Request $request): JsonResponse
    {
        $principal = $this->authorisedPrincipal($request);

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $service = app(CustomReportDefinitions::class);
        $name = CustomReportDefinition::cleanName($request->input('name'));

        if ($name === '' || $service->find($storeId, $name) === null) {
            return $this->error(
                ['outcome' => self::OUTCOME_NOT_FOUND],
                __('That report no longer exists.', [], AdminApiStore::locale($request, $principal))
            );
        }

        $service->forget($storeId, $name, $principal->id);

        return $this->success([
            'name' => $name,
            'store_id' => $storeId,
        ], 'analytics_custom_report_deleted');
    }

    /**
     * `GET api/admin/analytics-custom-report-run` — RUN a saved definition and return its result.
     *
     *     report     required; the name of a definition this store holds.
     *     ss_period  optional; an {@see AnalyticsPeriod} key. ABSENT means the 30-day default the web
     *                screen shows before its filter is touched, NEVER all time.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the labels, caveats and notes come back in.
     *
     * THE ONE DOOR OF THIS FAMILY THAT CARRIES MONEY, and it does so by the same argument
     * {@see ProductPriceExplanationApiController} makes: a report result with its figures removed
     * explains nothing. Money travels as a SERVER-COMPOSED STRING ({@see MoneyText::amount}), never a
     * float, so a client cannot re-derive or mis-round it; counts travel as integers. The window, the
     * population (`Order::onlyNewSales()`), the currency single-denomination rule and every caveat are
     * {@see CustomReportRun}'s own — one computation, the SAME the web screen and its export run, so
     * the three surfaces cannot disagree about a number.
     *
     * THE PROSE IS RENDERED IN THE REQUEST'S LANGUAGE. Unlike the summary door's machine caveat keys,
     * a custom report's caveats and notes are data-dependent SENTENCES with no stable key, so the
     * locale is set around the computation (the admin API does not run `SetLocate`) and restored
     * after, and the composed strings come back already worded for the merchant.
     *
     * READ ONLY. Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, never a 401.
     */
    public function run(Request $request): JsonResponse
    {
        $principal = $this->authorisedPrincipal($request);

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $definition = app(CustomReportDefinitions::class)->find($storeId, $request->query('report'));

        if ($definition === null) {
            return $this->error(
                ['outcome' => self::OUTCOME_REPORT_NOT_FOUND],
                __('That report no longer exists.', [], AdminApiStore::locale($request, $principal))
            );
        }

        /*
         * The store's own currency, read the way the web twin's `resolveStore()` reads it: the
         * `defult_currancy` setting row, vendored misspelling and all, defaulting to USD. `CustomReportRun`
         * normalises it through `CurrencySymbol::code()` and exposes the result as `currency()`.
         */
        $currencyCode = (string) (Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD');

        $periodWasAskedFor = $request->query(AnalyticsPeriod::KEY_PERIOD) !== null;
        $chosen = $periodWasAskedFor
            ? AnalyticsPeriod::fromRequest($request->query())
            : AnalyticsPeriod::default();

        /*
         * THE LABELS, CAVEATS AND NOTES ARE `__()` SENTENCES, so the locale is set for the whole
         * computation and projection and restored afterwards — the admin API does not run `SetLocate`,
         * and leaving the request locale changed would taint anything built after this handler.
         */
        $locale = AdminApiStore::locale($request, $principal);
        $previousLocale = App::getLocale();
        App::setLocale($locale);

        try {
            $payload = $this->projectRun(
                CustomReportRun::compute($storeId, $currencyCode, $definition, $chosen),
                $definition,
                $chosen,
                $periodWasAskedFor,
                $storeId,
                $locale,
            );
        } finally {
            App::setLocale($previousLocale);
        }

        return $this->success($payload, 'analytics_custom_report_run');
    }

    /**
     * One run as it travels. Money measures as server-composed STRINGS, counts as integers, nulls
     * preserved (a null is "could not be read", not a confident zero).
     *
     * @return array<string, mixed>
     */
    private function projectRun(
        CustomReportRun $run,
        CustomReportDefinition $definition,
        AnalyticsPeriod $period,
        bool $periodWasAskedFor,
        int $storeId,
        string $locale,
    ): array {
        $currency = $run->currency();
        $measureLabels = CustomReportDefinition::measures();

        $columns = [];
        foreach ($definition->measureKeys() as $measure) {
            $columns[] = [
                'key' => $measure,
                'label' => $measureLabels[$measure] ?? $measure,
                'is_money' => CustomReportRun::isMoney($measure),
                'total_meaning' => CustomReportRun::totalMeaning($measure),
            ];
        }

        $rows = [];
        foreach ($run->rows() as $row) {
            $rows[] = [
                'key' => (string) ($row['key'] ?? ''),
                'label' => (string) ($row['label'] ?? ''),
                'partial' => (bool) ($row['partial'] ?? false),
                'values' => $this->projectValues($definition, (array) ($row['values'] ?? []), $currency),
            ];
        }

        return [
            'report' => $this->projectDefinition($definition),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $this->projectValues($definition, $run->totals(), $currency),
            'currency' => $currency,
            'caveats' => array_values($run->caveats()),
            'notes' => array_values($run->notes()),
            'population_note' => CustomReportDefinition::populationNote(),
            'period' => [
                'key' => $period->key(),
                'from' => $period->from()->toDateString(),
                'to' => $period->to()->toDateString(),
                'days' => $period->days(),
                'was_asked_for' => $periodWasAskedFor,
                'clamped' => $period->clampNote() !== null,
            ],
            'store_id' => $storeId,
            'locale' => $locale,
        ];
    }

    /**
     * A measure-keyed value map projected for the wire: a money measure to a composed string, a count
     * to an int, a null left null.
     *
     * @param  array<string, float|int|null>  $values
     * @return array<string, string|int|null>
     */
    private function projectValues(CustomReportDefinition $definition, array $values, string $currency): array
    {
        $out = [];
        foreach ($definition->measureKeys() as $measure) {
            $value = $values[$measure] ?? null;
            if ($value === null) {
                $out[$measure] = null;
            } elseif (CustomReportRun::isMoney($measure)) {
                $out[$measure] = MoneyText::amount((float) $value, $currency);
            } else {
                $out[$measure] = (int) $value;
            }
        }

        return $out;
    }

    /**
     * The web twin's own predicate, applied to the authenticated `web` principal: a non-`User`
     * (a `Customer`/`DeliveryBoy` token that passed `custom.auth`) or a principal `ReportAccess`
     * refuses both answer null, so the caller refuses with one `not_authorised` outcome.
     */
    private function authorisedPrincipal(Request $request): ?User
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return null;
        }

        if (! ReportAccess::permits($principal, self::PERMISSION)) {
            return null;
        }

        return $principal;
    }

    /**
     * One definition as it travels: the name, the grouping key, the measure keys in the vocabulary's
     * canonical order, and the order-state filter (null for every state). Keys only — the client
     * owns the wording, which the vocabulary block supplies once.
     *
     * @return array{name: string, dimension: string, measures: list<string>, order_state: ?int}
     */
    private function projectDefinition(CustomReportDefinition $d): array
    {
        return [
            'name' => $d->name(),
            'dimension' => $d->dimension(),
            'measures' => $d->measureKeys(),
            'order_state' => $d->orderState(),
        ];
    }

    /**
     * The closed vocabulary a client needs to render a builder: each grouping, measure and order
     * state as `{key, label}`, plus each grouping's and measure's own definition sentence and the
     * shared population note — so a figure a merchant DEFINES still carries its inclusion rule
     * (`ANA-008`/`P05-03`), exactly as the web screen renders it beside each column.
     *
     * The labels and sentences are translated into the reader's locale by `__()` at call time, which
     * is faithful to how the web screen builds them; the KEYS are stable and are what a saved
     * definition stores and what `store()` validates against.
     *
     * @return array<string, mixed>
     */
    private function vocabulary(): array
    {
        $dimensions = [];
        foreach (CustomReportDefinition::dimensions() as $key => $label) {
            $dimensions[] = [
                'key' => $key,
                'label' => $label,
                'definition' => CustomReportDefinition::dimensionDefinition($key),
            ];
        }

        $measures = [];
        foreach (CustomReportDefinition::measures() as $key => $label) {
            $measures[] = [
                'key' => $key,
                'label' => $label,
                'definition' => CustomReportDefinition::measureDefinition($key),
            ];
        }

        $orderStates = [];
        foreach (CustomReportDefinition::orderStates() as $key => $label) {
            $orderStates[] = ['key' => $key, 'label' => $label];
        }

        return [
            'dimensions' => $dimensions,
            'measures' => $measures,
            'order_states' => $orderStates,
            'population_note' => CustomReportDefinition::populationNote(),
        ];
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence — a client must not branch on
     * translated prose. The phrase is the pick-list web twin's own generic order-read refusal,
     * translated into the reader's locale. A non-`User` principal is passed as null so no locale is
     * read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
