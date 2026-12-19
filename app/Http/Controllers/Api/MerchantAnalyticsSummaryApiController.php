<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\Setting;
use App\Models\User;
use App\Services\ReportAccess;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Metrics\CaveatedFigure;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `ANA-SUMMARY` — THE MERCHANT ANALYTICS HEADLINE, ON A PHONE. ONE STORE, NO MONEY.
 * =================================================================================================
 *
 * The merchant web panel has had the analytics dashboard since `ANA-002`
 * ({@see \App\Http\Controllers\MerchantAnalyticsController::index()}) — the store's headline figures
 * over a period, each stated with the caveats that keep it honest. The admin API had NO door for it
 * and the admin app NO screen, so a merchant away from a browser could not see how the store was
 * doing. This is that door, and it reuses the web screen's own reader entirely
 * ({@see \App\Support\Metrics\MerchantAnalyticsFigures::forStore()}): the two surfaces call ONE
 * aggregator, so the panel and the phone cannot disagree about a figure.
 *
 * -------------------------------------------------------------------------------------------------
 * THE OPERATIONAL HALF ONLY — AND NO MONEY TRAVELS ON IT
 * -------------------------------------------------------------------------------------------------
 *
 * `MerchantAnalyticsFigures::forStore()` computes money tiles (`payments`, `profit`) and deep
 * breakdowns (devices, channels, campaigns, loyalty) alongside the headline operational counts. This
 * door surfaces ONLY the five operational KPIs — orders, visits, conversion, customers, retention —
 * which are counts and ratios, never a sum of money. `figureSources` in the reader is explicit that
 * an order count "is not a sales figure and must not be divided into one". The money half stays on
 * the web dashboard and on `FinanceLedgerFigures`/`RefundIntegrityService` (`ARCH-002`); surfacing it
 * on a client that must carry no money waits on the owner's deferred financial review (H2). So this
 * envelope carries no currency, no revenue, no refund and no profit, by the construction of the keys
 * it projects.
 *
 * THE CAVEATS TRAVEL AS MACHINE KEYS, NOT AS PROSE. Each figure is a {@see CaveatedFigure}, whose
 * `hint()` and period `label` are translated into the merchant's *web* locale. The admin API does not
 * run `SetLocate`, so — exactly as `ANA-002`'s order-status door sends raw integer statuses and lets
 * the app label them — this projects each figure to its raw `value`, its `caveats` (the machine keys
 * off {@see \App\Support\Metrics\MetricCaveat}) and whether it `authoritative`ly stands, never the
 * web-locale sentence. The app owns the wording and already maps caveat keys elsewhere.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **THE SAME PREDICATE THE WEB TWIN USES.** The door calls {@see ReportAccess::permits()} — the
 *      one predicate `ReportPermission` enforces for the `/analytics` screen's `index` action — so the
 *      phone and the browser answer "may you read this report" identically. Its three limbs, in order:
 *      the platform OPERATOR (`permissions_as_gates => false`, so `isAbleTo()` alone refuses the one
 *      principal who reads every store), THEN the tenant OWNER (`creatorId() === id`, because a
 *      merchant whose seeded `admin` role predates a permission name would otherwise be locked out of
 *      their OWN report), THEN the named permission {@see self::PERMISSION} `Manage Reports` — the SAME
 *      name the web twin requires for `index`. The gate is STORE-UNAWARE, in faithful parity with the
 *      middleware, which is itself store-unaware.
 *   2. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.** {@see AdminApiStore::forPrincipal()}
 *      resolves the merchant's own store (and, for an operator, only a store the operator selected —
 *      never store 1 by a literal; an operator who has selected none is refused `no_store`, exactly as
 *      the web twin's `resolveStore()` refuses them). Every reader query carries this `store_id`.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, OPT-IN PERIOD, AND EVERY REFUSAL IS HTTP 200 + `status: 0`
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing. The period is OPT-IN: with no `ss_period` in the query the figures cover the
 * 30-day window the web screen defaults to ({@see \App\Support\Analytics\AnalyticsPeriod::default()}),
 * byte-identical to what the dashboard shows before its filter is touched. **NEVER A 401 ON ANY
 * PATH** — the shipped app force-clears its session on one. Refusal sentences are the pick-list web
 * twin's own order-read refusals, translated into the merchant's language via
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()}.
 *
 * @see \App\Http\Controllers\MerchantAnalyticsController::index()  the web twin this mirrors
 * @see \App\Support\Metrics\MerchantAnalyticsFigures::forStore()   the one reader both doors call
 */
class MerchantAnalyticsSummaryApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's `index` action requires (`ReportPermission` `REPORTS`). No new name. */
    public const PERMISSION = 'Manage Reports';

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has selected no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /**
     * The operational KPIs this door surfaces, in the web dashboard's display order. Money tiles
     * (`payments`, `profit`) and the deep breakdowns are deliberately absent — see the class note.
     */
    private const OPERATIONAL_FIGURES = ['orders', 'visits', 'conversion', 'customers', 'retention'];

    /**
     * `GET api/admin/merchant-analytics` — the store's headline operational KPIs over a period.
     *
     *     ss_period   optional; an {@see AnalyticsPeriod} key (e.g. `last_30_days`, `this_month`,
     *                 `custom` with `ss_from`/`ss_to`). ABSENT means the 30-day default the screen
     *                 shows with no filter, not all time.
     *     store_id    optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang        optional; the language the refusal sentences come back in.
     *
     * READ ONLY. NO money travels.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        /* The web twin's own predicate, as a boolean — operator, then tenant owner, then
           `Manage Reports`. A `Customer`/`DeliveryBoy` token never reaches here (it is not a `User`
           on the `web` guard), so the `?User` contract of `permits()` is honoured. */
        if (! ReportAccess::permits($principal, self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        /*
         * The store's own currency, read the way the web twin's `resolveStore()` reads it: the
         * `defult_currancy` setting row, vendored misspelling and all, defaulting to USD. The reader
         * needs it to fold a null `currency_code` on an order row when it computes the money tiles —
         * which this door does NOT surface — so it affects nothing that travels, but is passed exactly
         * as the web twin passes it so the two readers run identically.
         */
        $currencyCode = (string) (Setting::where('store_id', $storeId)
            ->where('name', 'defult_currancy')
            ->value('value') ?? 'USD');

        /*
         * OPT-IN PERIOD, EXACTLY AS THE WEB SCREEN. A request that carries `ss_period` chooses the
         * window; otherwise the reader's own `AnalyticsPeriod::default()` (30 days) applies — the
         * figures a merchant sees before touching the filter. `$moneyFollowsThePeriod` mirrors the web
         * twin's `$periodWasAskedFor`; it only governs the money half, which this door drops, but is
         * passed faithfully so the operational figures are computed by the identical call.
         */
        $periodWasAskedFor = $request->query(AnalyticsPeriod::KEY_PERIOD) !== null;
        $chosen = $periodWasAskedFor
            ? AnalyticsPeriod::fromRequest($request->query())
            : AnalyticsPeriod::default();

        $figures = \App\Support\Metrics\MerchantAnalyticsFigures::forStore(
            $storeId,
            $currencyCode,
            null,
            $chosen,
            $periodWasAskedFor,
        );

        $kpis = [];
        foreach (self::OPERATIONAL_FIGURES as $key) {
            $figure = $figures[$key] ?? null;
            $kpis[$key] = $figure instanceof CaveatedFigure
                ? $this->projectFigure($figure)
                : $this->emptyFigure();
        }

        return $this->success([
            'kpis' => $kpis,
            'period' => [
                'key' => $chosen->key(),
                'from' => $chosen->from()->toDateString(),
                'to' => $chosen->to()->toDateString(),
                'days' => $chosen->days(),
                'was_asked_for' => $periodWasAskedFor,
                // Whether the requested span exceeded the clamp, as a fact the client can surface
                // without parsing prose. The web twin shows the note; the app decides how to say it.
                'clamped' => $chosen->clampNote() !== null,
            ],
            'store_id' => $storeId,
            'locale' => AdminApiStore::locale($request, $principal),
        ], 'merchant_analytics');
    }

    /**
     * One KPI as it travels: the raw value, the machine caveat keys, and whether it authoritatively
     * stands. NOT the web-locale `hint`/`period` label — the app owns the wording (see the class note).
     *
     * @return array{value: ?string, caveats: list<string>, authoritative: bool}
     */
    private function projectFigure(CaveatedFigure $figure): array
    {
        return [
            'value' => $figure->value(),
            'caveats' => array_values($figure->caveats()),
            'authoritative' => $figure->isAuthoritative(),
        ];
    }

    /**
     * The fail-closed shape for a KPI the reader did not return — a null value that stands on nothing,
     * never a confident zero. A missing figure is "could not be read", not "is zero".
     *
     * @return array{value: ?string, caveats: list<string>, authoritative: bool}
     */
    private function emptyFigure(): array
    {
        return ['value' => null, 'caveats' => [], 'authoritative' => false];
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
